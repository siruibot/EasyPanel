<?php
class SsoControl extends Control
{
	public function hello()
	{
		ep_session_start();
		session_unset();
		/* 轮换会话 ID：SSO 入口是新的认证上下文，避免被预先固定的会话续用。 */
		if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
			@session_regenerate_id(true);
		}
		$base_passwd = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_0123456789';
		$base_len = strlen($base_passwd);
		$len = 32;
		$sess_key = '';
		$i = 0;

		/* rand() 可预测，SSO 临时密钥必须用 CSPRNG 生成。 */
		while ($i < $len) {
			$sess_key .= $base_passwd[random_int(0, $base_len - 1)];
			++$i;
		}

		/* T05-M3：开放重定向防护。$_REQUEST['url'] 直接进 Location 头，必须白名单校验。 */
		$safe = $this->_safeSsoRedirect(ep_request_str('url', '', null, false));
		$sep = (strpos($safe, '?') !== false) ? '&' : '?';
		$url = $safe . $sep . 'r=' . $sess_key;
		/* NP-01：sess_key 分端存储（admin 端专用键），与 vhost 端的 sess_key_vhost
		 * 隔离。两端共享同一 PHP 会话，若沿用通用键，vhost 签名可在本端复用，
		 * 验签通过后 registerRole('admin') 造成普通站点用户越权提权。
		 * 分键后跨端重放读不到本端 sess_key，直接拒绝。签名公式不变。 */
		$_SESSION['sess_key_admin'] = $sess_key;
		header('Location: ' . $url);
		exit();
	}

	public function login()
	{
		$sess_key = isset($_SESSION['sess_key_admin']) && is_string($_SESSION['sess_key_admin']) ? $_SESSION['sess_key_admin'] : '';

		if ($sess_key === '') {
			exit('error,sess_key is empty');
		}

		/* 仅强转标量、不 trim：admin 端历史上签名用原始 $_REQUEST['name']，
		 * 保持签名语义不变（vhost 端本就 trim，维持其原语义） */
		$name = ep_request_str('name', '', null, false);
		$skey = daocall('setting', 'get', array('skey'));

		if (!$skey) {
			exit('skey error');
		}

		$r = ep_request_str('r', '', null, false);
		$str = $r . $name . $sess_key . $skey;
		$md5str = md5($str);
		/* B6（上游 sso.ctl.php:52 对齐）：签名比较改用 hash_equals 恒定时间，
		 * 原 `===` 逐字节短路返回，耗时差可被时序侧信道利用逐字节爆破 s。
		 * 容器 PHP 7.4 原生带 hash_equals（>=5.6），无需 ep_hash_equals 回退壳；
		 * 签名/参数强转字符串，防 ?s[]= 数组注进比较造成类型错误。
		 * 两侧统一 strtolower：上游与 dnsmgr 客户端均产小写 md5，兼容不变。 */
		$sign = ep_request_str('s', '', null, false);
		if ($sign !== '' && hash_equals(strtolower($md5str), strtolower($sign))) {
			/* 一次性令牌：原实现验签后保留 sess_key，同一签名链接在会话存活期内
			 * 可反复登录（日志/Referer 泄露即等于长期免密凭据）；成功即作废。 */
			unset($_SESSION['sess_key_admin']);
			registerRole('admin', 'admin');
			/* 审计入口：SSO 免密登录成功（target 用 rawurlencode 归一，防伪造日志换行） */
			audit('sso', 'login', rawurlencode($name), 'success', array('entry' => 'admin'));
			/* B5 同款：跳转参数 rawurlencode，防空格/&/# 截断 Location 查询串与头注入 */
			header('Location: ?c=vhost&a=showVhost&name=' . rawurlencode($name));
			exit();
			return NULL;
		}

		audit('sso', 'login', rawurlencode($name), 'deny', array('entry' => 'admin', 'reason' => 'bad_sign'));
		exit('login failed');
	}

	private function _safeSsoRedirect($url)
	{
		/* 仅允许同源相对路径或 setting sso_allowed_hosts 配置的受信主机；
		 * 其余一律回退到面板首页，杜绝任意外部跳转（钓鱼）。 */
		if (!is_string($url) || $url === '') {
			return 'index.php';
		}

		/* 控制字符可截断响应头；反斜杠在部分浏览器中等价于斜杠，可绕过前缀判断。 */
		if (preg_match('#[\x00-\x1F\x7F]#', $url) || strpos($url, '\\') !== false) {
			return 'index.php';
		}

		/* 仅放行 ? / # 相对路径与单斜杠路径；//host 是协议相对绝对 URL，必须走主机白名单。 */
		if (preg_match('/^[?#]/', $url) || preg_match('#^/(?!/)#', $url)) {
			return $url;
		}

		$parts = parse_url($url);

		/* parse_url 解析失败（畸形 URL）一律拒绝，避免 false 被 empty() 误判为“无 host”而放行。 */
		if ($parts === false || !is_array($parts)) {
			return 'index.php';
		}

		/* 含非 http/https 协议（javascript:/data:/mailto: 等）一律拒绝。 */
		if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
			return 'index.php';
		}

		/* 无 host：仅允许无协议的相对路径；http:/evil.com 这类畸形绝对 URL 必须拒绝。 */
		if (empty($parts['host'])) {
			return isset($parts['scheme']) ? 'index.php' : $url;
		}

		$host = strtolower($parts['host']);
		$allowed = array();

		if ($cfg = daocall('setting', 'get', array('sso_allowed_hosts'))) {
			foreach (explode("\n", $cfg) as $h) {
				$h = trim($h);

				if ($h !== '') {
					$allowed[] = strtolower($h);
				}
			}
		}

		$allowed[] = (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']))
			? strtolower($_SERVER['HTTP_HOST']) : '';

		if (in_array($host, $allowed, true)) {
			return $url;
		}

		return 'index.php';
	}
}

?>