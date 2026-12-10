<?php
class SsoControl extends Control
{
	public function hello()
	{
		header('p3p: CP="CAO DSP COR CUR ADM DEV TAI PSA PSD IVAi IVDi CONi TELo OTPi OUR DELi SAMi OTRi UNRi PUBi IND PHY ONL UNI PUR FIN COM NAV INT DEM CNT STA POL HEA PRE GOV"');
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

		/* rand() 可预测，SSO 临时密钥必须用 CSPRNG 生成（与 admin 端一致）。 */
		while ($i < $len) {
			$sess_key .= $base_passwd[random_int(0, $base_len - 1)];
			++$i;
		}

		/* T05-M3：开放重定向防护。$_REQUEST['url'] 直接进 Location 头，必须白名单校验。 */
		$safe = $this->_safeSsoRedirect(ep_request_str('url', '', null, false));
		$sep = (strpos($safe, '?') !== false) ? '&' : '?';
		$url = $safe . $sep . 'r=' . $sess_key;
		/* NP-01：sess_key 分端存储（vhost 端专用键）。与 admin 端共用同一 PHP 会话
		 * （同 PHPSESSID / save_path），若沿用通用 'sess_key' 键，vhost 签发的签名
		 * 可在 admin 端复用提权；分键后 admin login 读不到 vhost 的 sess_key，
		 * 跨端重放直接以 'sess_key is empty' 拒绝。签名公式不变，外部系统零改动。 */
		$_SESSION['sess_key_vhost'] = $sess_key;
		header('Cache-Control: no-cache,no-store');
		header('Location: ' . $url);
		exit();
	}

	public function login()
	{
		$sess_key = isset($_SESSION['sess_key_vhost']) && is_string($_SESSION['sess_key_vhost']) ? $_SESSION['sess_key_vhost'] : '';

		if ($sess_key === '') {
			exit('error,sess_key is empty');
		}

		$name = ep_request_str('name');

		if ($name === '') {
			exit('param error');
		}

		$skey = daocall('setting', 'get', array('skey'));

		if (!$skey) {
			exit('skey error');
		}

		$r = ep_request_str('r', '', null, false);
		$str = $r . $name . $sess_key . $skey;
		$md5str = md5($str);
		/* B6（上游 vhost/control/sso.ctl.php:59 对齐）：签名比较改用 hash_equals 恒定时间，
		 * 原 `===` 逐字节短路，耗时差可用于时序爆破 s。dnsmgr 侧 kangle.php:148 仍按
		 * md5(r.name.sess_key.skey) 小写签名，协议不变，兼容不受影响。
		 * 强转字符串防 ?s[]= 数组注进比较；两侧统一 strtolower。 */
		$sign = ep_request_str('s', '', null, false);
		if ($sign !== '' && hash_equals(strtolower($md5str), strtolower($sign))) {
			/* 一次性令牌：与 admin 端一致，验签成功即作废 sess_key，
			 * 避免同一签名链接在会话存活期内被反复使用。 */
			unset($_SESSION['sess_key_vhost']);
			/* 注册名与参与签名的 $name（已 trim）保持一致，防尾空格造成签名主体与会话主体错位 */
			registerRole('vhost', $name);
			$_SESSION['login_from'] = 'vhost';
			/* 审计入口：SSO 免密登录成功（target 用 rawurlencode 归一，防伪造日志换行） */
			audit('sso', 'login', rawurlencode($name), 'success', array('entry' => 'vhost'));
			header('Location: index.php');
			exit();
		}

		audit('sso', 'login', rawurlencode($name), 'deny', array('entry' => 'vhost', 'reason' => 'bad_sign'));
		exit('login failed');
	}

	private function _safeSsoRedirect($url)
	{
		/* 仅允许同源相对路径或 setting sso_allowed_hosts 配置的受信主机；
		 * 其余一律回退到面板首页，杜绝任意外部跳转（钓鱼）。
		 * 与 admin/control/sso.ctl.php 保持同一口径（含 //host 与反斜杠绕过）。 */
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