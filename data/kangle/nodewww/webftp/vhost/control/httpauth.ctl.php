<?php
needRole('vhost');
class HttpauthControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function index()
	{
		$httpusers = daocall('httpauth', 'getAll', array(getRole('vhost')));
		$this->assign('httpusers', $httpusers);
		return $this->_tpl->fetch('httpauth/index.html');
	}

	public function add()
	{
		$this->require_post();
		$user = filterParam(isset($_REQUEST['httpuser']) ? $_REQUEST['httpuser'] : '');
		$passwd = filterParam(isset($_REQUEST['passwd']) ? $_REQUEST['passwd'] : '');

		/* 用户名会按 `user:hash` 写进 htpasswd：若含 ':' 会被解析成另一个用户名，
		 * 含 '#' 则整行被当注释；这里按单段可见字符收敛，密码另有长度上限。 */
		if (!$this->validUser($user) || strlen($passwd) < 8 || 128 < strlen($passwd)) {
			exit('用户名或密码不合法（密码至少 8 位）');
		}

		apicall('httpauth', 'add', array(getRole('vhost'), $user, $passwd));
		return $this->index();
	}

	public function del()
	{
		$this->require_post();
		$user = filterParam(isset($_REQUEST['httpuser']) ? $_REQUEST['httpuser'] : '');

		if (!$this->validUser($user)) {
			exit('用户名不合法');
		}

		apicall('httpauth', 'del', array(getRole('vhost'), $user));
		return $this->index();
	}

	public function changePassword()
	{
		$this->require_post();
		$user = filterParam(isset($_REQUEST['httpuser']) ? $_REQUEST['httpuser'] : '');
		$passwd = filterParam(isset($_REQUEST['passwd']) ? $_REQUEST['passwd'] : '');

		if (!$this->validUser($user) || strlen($passwd) < 8 || 128 < strlen($passwd)) {
			exit('用户名或密码不合法（密码至少 8 位）');
		}

		apicall('httpauth', 'changePassword', array(getRole('vhost'), $user, $passwd));
		return $this->index();
	}

	/**
	 * htpasswd 用户名白名单：任意语言字母/数字/下划线/点/@/短横线，1~32 位。
	 * 不允许 ':'（字段分隔）、'#'（注释行）与空白/控制字符。
	 */
	private function validUser($user)
	{
		return is_string($user) && preg_match('/^[\p{L}\p{N}_.@\-]{1,32}$/u', $user);
	}

	public function sync()
	{
		$this->require_post();
		apicall('httpauth', 'sync', array(getRole('vhost')));
		return $this->index();
	}
}

?>