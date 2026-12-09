<?php
require_once dirname(dirname(dirname(__FILE__))) . '/framework/login_guard.php';

class SessionControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function loginForm()
	{
		// login.html 读取 $img 决定是否展示验证码；未配置时未赋值会产生告警。
		$this->_tpl->assign('img', 0);

		if (daocall('setting', 'get', array('vhost_login_img'))) {
			$this->_tpl->assign('img', 1);
		}

		return $this->_tpl->fetch('login.html');
	}

	public function sso()
	{
		$name = getRole('vhost');

		if ($name) {
			$r = ep_request_str('r', '', null, false);
			$raw = ep_request_str('url');

			/* 目标地址来自查询串：必须限定为同源相对路径或 setting sso_allowed_hosts
			 * 配置的受信主机。原实现只校验「是 http(s) 绝对地址」，任意主机都能通过，
			 * 等于开放重定向——会把带签名（md5(name.r.skey)）的登录参数送到攻击者站点。
			 * 统一走 ep_sso_safe_redirect()，与 admin/vhost 的 sso 控制器同一白名单口径。 */
			$url = ep_sso_safe_redirect($raw);

			if ($url === '') {
				exit('invalid url');
			}

			$sign_key = daocall('setting', 'get', array('skey'));

			if (!is_scalar($sign_key) || strval($sign_key) === '') {
				exit('skey error');
			}

			$sign = md5($name . $r . strval($sign_key));

			if (strchr($url, '?')) {
				$url .= '&';
			}
			else {
				$url .= '?';
			}

			$url .= 'action=login&name=' . rawurlencode($name) . '&s=' . $sign;
			header('Location: ' . $url);
			exit();
		}

		exit('no login');
	}

	/**
	 *2013-5-21
	 *生成验证图片
	 */
	public function initImg()
	{
		$img_height = 40;
		$setting = daocall('setting', 'getAll', array());
		/* 与管理员端同样收敛：非数字字符串参与 `* 25` 在 PHP 8 抛 TypeError，
		 * 0/负数会让 imageCreate() 抛 ValueError，过大则耗尽内存。 */
		$number = !empty($setting['vhost_login_img_sum']) ? intval($setting['vhost_login_img_sum']) : 6;

		if ($number < 1 || $number > 20) {
			$number = 6;
		}

		$img_width = $number * 25;
		$display_str = '123456789abcdefghijkmnpqrstuvwxyz';

		if (ep_request_str('action') === 'init') {
			if (!function_exists('imageCreate')) {
				exit();
			}

			$i = 0;
			$str = '';

			while ($i < $number) {
				// 验证码字符同样使用 CSPRNG，避免可预测随机序列
				$str .= $display_str[function_exists('random_int') ? random_int(0, strlen($display_str) - 1) : rand() % strlen($display_str)];
				++$i;
			}

			$_SESSION['vhost_img_number'] = $str;
			$aimg = imageCreate($img_width, $img_height);
			$i = 1;

			while ($i <= 100) {
				imageString($aimg, 1, mt_rand(1, $img_width), mt_rand(1, $img_height), '*', imageColorAllocate($aimg, mt_rand(200, 255), mt_rand(200, 255), mt_rand(200, 255)));
				++$i;
			}

			$i = 0;

			while ($i < $number) {
				imageString($aimg, mt_rand(3, 5), $i * $img_width / $number + mt_rand(1, 10), mt_rand(1, $img_height / 2), $_SESSION['vhost_img_number'][$i], imageColorAllocate($aimg, mt_rand(0, 100), mt_rand(0, 150), mt_rand(0, 200)));
				++$i;
			}

			Header('Content-type: image/png');
			ImagePng($aimg);
		}
	}

	public function login()
	{
		/* 只接受 POST：避免口令出现在 URL/访问日志，并阻断跨站 GET 触发登录（登录 CSRF）。 */
		$this->require_post();
		ep_session_start();
		$setting = daocall('setting', 'getAll', array());

		/* 用户端同样按来源 IP 节流，防会话丢弃绕过与撞库。 */
		$guard_wait = ep_login_guard_check('vhost');

		if ($guard_wait > 0) {
			$tpl = tpl::singleton();
			$tpl->assign('errormsg', '登录尝试过于频繁，请 ' . $guard_wait . ' 秒后再试');
			exit($tpl->fetch('loginerror.html'));
		}

		if (!empty($setting['vhost_login_img'])) {
			/* 严格字符串比较：避免 "0123" == "123" 的数值比较与数组入参告警。 */
			$img_input = ep_request_str('imgnumber', '', null, false);
			$img_expected = isset($_SESSION['vhost_img_number']) ? (string) $_SESSION['vhost_img_number'] : '';
			/* 一次性使用：无论校验成败都作废，避免解出一次验证码后被反复重放。 */
			unset($_SESSION['vhost_img_number']);
			if ($img_expected === '' || $img_input === '' || $img_input !== $img_expected) {
				$tpl = tpl::singleton();
				$tpl->assign('errormsg', '验证码错误');
				$html = $tpl->fetch('loginerror.html');
				exit($html);
			}
		}

		$user = apicall('vhost', 'checkPassword', array(
			filterParam(ep_request_str('username')),
			filterParam(ep_request_str('passwd', '', null, false))
		));

		if (!$user) {
			ep_login_guard_fail('vhost');
			$tpl = tpl::singleton();
			$tpl->assign('errormsg', '账号密码错误');
			$html = $tpl->fetch('loginerror.html');
			exit($html);
		}

		ep_login_guard_clear('vhost');
		registerRole('vhost', $user['name']);
		$_SESSION['login_from'] = 'vhost';
		header('Location: index.php');
	}

	public function foot2()
	{
		$setting = daocall('setting', 'getAll', array());
		$this->assign('setting', $setting);
		return $this->_tpl->fetch('common/foot.html');
	}

	public function logout()
	{
		session_unset();
		session_destroy();
		return $this->loginForm();
	}

	public function changePasswordForm()
	{
		needRole('vhost');
		$vhost = getRole('vhost');
		// 直接打开该页时会话里可能还没有 quota（未先经过首页），避免未定义索引告警
		$db_limit = isset($_SESSION['quota'][$vhost]['db_limit']) ? $_SESSION['quota'][$vhost]['db_limit'] : 0;
		$this->_tpl->assign('db_limit', $db_limit);
		return $this->_tpl->fetch('changePassword.html');
	}

	public function changePassword()
	{
		$this->require_post();
		needRole('vhost');
		$passwd = filterParam(ep_request_str('passwd', '', null, false));
		$strlen = strlen($passwd);
		if (16 < $strlen || $strlen < 4) {
			exit('失败:密码长度不对，4-16');
		}

		if (apicall('vhost', 'changePassword', array('localhost', getRole('vhost'), $passwd))) {
			// 不在响应里回显新密码：它会被浏览器历史/代理日志留存，且直接访问该
			// URL 时明文口令会以 HTML 呈现。
			exit('修改密码成功');
			return NULL;
		}

		exit('修改密码失败');
	}

	public function changeDbPassword()
	{
		$this->require_post();
		needRole('vhost');
		$vhost = getRole('vhost');
		// 会话缺失（直接请求 / 会话被裁剪）时回落到数据库，避免 null 下标告警
		$user = isset($_SESSION['user'][$vhost]) && is_array($_SESSION['user'][$vhost])
			? $_SESSION['user'][$vhost] : daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($user) || empty($user['db_quota'])) {
			exit('该产品没有数据库');
			return NULL;
		}

		$passwd = filterParam(ep_request_str('passwd', '', null, false));
		$strlen = strlen($passwd);
		if ($strlen < 4 || 16 < $strlen) {
			exit('密码长度不对，长度4-16');
		}

		$db = apicall('nodes', 'makeDbProduct', array('localhost', $user['db_type']));
		if ($db && $db->password($user['db_name'], $passwd)) {
			exit('修改数据库密码成功');
			return NULL;
		}

		exit('修改数据库密码失败');
	}
}

?>