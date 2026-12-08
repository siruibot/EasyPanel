<?php
require_once dirname(dirname(dirname(__FILE__))) . '/framework/login_guard.php';
function da_list($attr)
{
	$msg = '';

	foreach ($attr as $a) {
		if ($msg) {
			$msg .= '&';
		}

		$msg .= 'list[]=' . $a;
	}

	return $msg;
}

class DaControl extends Control
{
	public function CMD_API_SHOW_ADMINS()
	{
		$this->checkAuth();
		exit(da_list(array('admin')));
	}

	public function CMD_API_MANAGE_RESELLER_PACKAGES()
	{
		$this->checkAuth();
		exit('error=0 text=Saved');
	}

	public function CMD_ACCOUNT_RESELLER()
	{
		$this->checkAuth();
		exit('error=0 created successfully');
	}

	public function CMD_LOGIN()
	{
		ep_session_start();

		/* 与面板用户端共用 IP 节流计数：同一账号在任意入口失败都会累计，
		 * 防止攻击者改走 API 入口绕过登录锁定。 */
		$guard_wait = ep_login_guard_check('vhost');

		if ($guard_wait > 0) {
			header('Content-Type: text/plain; charset=utf-8');
			exit('登录错误：尝试过于频繁，请 ' . $guard_wait . ' 秒后再试');
		}

		$username = ep_request_str('username', '', null, false);
		$password = ep_request_str('password', '', null, false);
		$user = apicall('vhost', 'checkPassword', array(filterParam($username), filterParam($password)));

		if (!$user) {
			ep_login_guard_fail('vhost');
			header('Content-Type: text/plain; charset=utf-8');
			exit('登录错误');
		}

		ep_login_guard_clear('vhost');
		registerRole('vhost', $user['name']);
		$_SESSION['login_from'] = 'vhost';
		header('Location: /vhost/');
		exit();
	}

	public function CMD_API_MANAGE_USER_PACKAGES()
	{
		$this->checkAuth();

		$delete = ep_request_str('delete');

		if ($delete !== '') {
			$product = daocall('product', 'getProductByName', array(ep_request_str('delete1')));

			if (!$product) {
				exit('delect product failed product not found');
			}

			if (!daocall('product', 'delProduct', array($product['id']))) {
				exit('delect product failed');
			}

			exit('error=0 text=Deleted');
		}

		$arr['product_name'] = ep_request_str('packagename');
		$arr['web_quota'] = ep_request_str('quota');
		$arr['domain'] = ep_request_str('nsubdomains');

		if (0 < intval(ep_request_str('mysql'))) {
			$arr['db_type'] = 'mysql';
			$arr['db_quota'] = ep_request_str('quota');
		}

		$arr['ftp'] = ep_request_str('ftp');

		if (ep_request_str('php') === 'ON') {
			$arr['templete'] = 'php';
		}
		else {
			$arr['templete'] = 'all_in_one';
		}

		$arr['htaccess'] = '.htaccess';
		$arr['access'] = 'access.xml';
		$arr['log_file'] = 'logs/access.log';
		$arr['log_handle'] = 1;

		if (apicall('vhostproduct', 'add', array($arr))) {
			exit('error=0 text=Saved');
		}

		exit('error');
	}

	public function CMD_API_ACCOUNT_USER()
	{
		$this->checkAuth();
		$arr = $_REQUEST;
		$package = ep_request_str('package');

		if ($package === '') {
			$package = ep_request_str('quota');
		}

		$arr['product_name'] = $package;
		$arr['name'] = ep_request_str('username');
		$arr['vhost_domains'] = ep_request_str('domain');

		// 原实现忽略建站结果，外部计费/迁移系统会收到「创建成功」但站点实际不存在。
		if (!apicall('vhost', 'addVhost', array($arr))) {
			exit('error=1&text=' . rawurlencode('创建站点失败'));
		}

		exit('error=0 created successfully');
	}

	public function CMD_API_USER_PASSWD()
	{
		$this->checkAuth();

		if (apicall('vhost', 'changePassword', array('localhost', ep_request_str('username'), ep_request_str('passwd', '', null, false)))) {
			exit('error=0 Password Changed');
		}

		exit('changed failed');
	}

	public function CMD_API_SELECT_USERS()
	{
		$this->daSelectUser();
	}

	public function CMD_SELECT_USERS()
	{
		$this->daSelectUser();
	}

	public function CMD_API_DOMAIN_POINTER()
	{
		$this->bindDomain();
	}

	public function CMD_DOMAIN_POINTER()
	{
		$this->bindDomain();
	}

	public function CMD_API_MODIFY_USER()
	{
		$this->checkAuth();
		/* package 是「产品名」而不是产品 ID：同文件的 CMD_API_ACCOUNT_USER 以及
		 * CMD_API_MANAGE_USER_PACKAGES 都以 product_name 字符串落库。原实现在这里
		 * 套了一层 intval()，非数字产品名（如默认的「默认产品」）会被转成 0，
		 * 查询必然落空，DA 客户端改套餐永远收到 product not found。 */
		$product_name = ep_request_str('package');
		$product_info = daocall('product', 'getProductByName', array($product_name));

		if (!$product_info) {
			exit('product not found');
		}

		$vhost = ep_request_str('user');

		if (!$vhost) {
			exit('param error');
		}

		if (daocall('vhost', 'updateVhost', array($vhost, $product_info))) {
			exit('error=0 change successfuly');
		}

		exit(' change failed');
	}

	private function checkAuth()
	{
		$skey = strval(daocall('setting', 'get', array('skey')));

		if ($skey === '') {
			exit('skey cann\'t be empty');
		}

		/* 恒定时间比较，避免 == / === 逐字节短路造成时序侧信道；
		 * AUTH_PASSWORD 与 PHP_AUTH_PW 都可能由网关注入，逐一比较。 */
		$candidates = array();
		if (isset($_SERVER['AUTH_PASSWORD'])) {
			$candidates[] = trim(strval($_SERVER['AUTH_PASSWORD']));
		}
		if (isset($_SERVER['PHP_AUTH_PW'])) {
			$candidates[] = trim(strval($_SERVER['PHP_AUTH_PW']));
		}

		foreach ($candidates as $given) {
			if ($given !== '' && hash_equals($skey, $given)) {
				return NULL;
			}
		}

		exit('skey is error');
	}

	private function daSelectUser()
	{
		$this->checkAuth();

		$failed = array();

		foreach ($_REQUEST as $k => $v) {
			if (strncasecmp($k, 'select', 6) == 0) {
				/* 站点名必须是标量；select0[]=x 这类嵌套数组直接跳过，
				 * 避免把数组传进 changeStatus/del。 */
				if (!is_scalar($v)) {
					continue;
				}

				$v = strval($v);
				$ok = true;

				if (ep_request_str('dounsuspend') !== '') {
					$ok = apicall('vhost', 'changeStatus', array('localhost', $v, 0));
				}
				else if (ep_request_str('dosuspend') !== '') {
					$ok = apicall('vhost', 'changeStatus', array('localhost', $v, 1));
				}
				else {
					if (ep_request_str('delete') === 'yes') {
						$ok = apicall('vhost', 'del', array('localhost', $v));
						apicall('cdn', 'del_cdn', array($v));
					}
				}

				if (!$ok) {
					$failed[] = $v;
				}
			}
		}

		// 原实现无论成败都回 error=0，外部计费/迁移系统会误以为批量暂停、解封或删除已生效。
		if (!empty($failed)) {
			exit('error=1&text=' . rawurlencode('操作失败: ' . implode(',', $failed)));
		}

		exit('error=0 done');
	}

	private function bindDomain()
	{
		$user = isset($_SERVER['PHP_AUTH_USER']) ? strval($_SERVER['PHP_AUTH_USER']) : '';
		$passwd = isset($_SERVER['PHP_AUTH_PW']) ? strval($_SERVER['PHP_AUTH_PW']) : '';

		/* 与用户端登录共用 IP 节流，防止 Basic Auth 绕过登录锁定。 */
		if (ep_login_guard_check('vhost') > 0) {
			exit('login failed');
		}

		if ($user === '' || !apicall('vhost', 'checkPassword', array(filterParam($user), filterParam($passwd)))) {
			ep_login_guard_fail('vhost');
			exit('login failed');
		}

		ep_login_guard_clear('vhost');
		exit('not support');
	}
}

?>