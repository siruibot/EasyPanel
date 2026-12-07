<?php
needRole('vhost');
define('VHOST_INFO_ENV_TYPE', 100);
class TplenvControl extends Control
{
	public function index()
	{
		$vhost = getRole('vhost');
		$user = $_SESSION['user'][$vhost];
		$this->assign('env', apicall('tplenv', 'getEnv', array($user['templete'], $user['subtemplete'])));
		$info = daocall('vhostinfo', 'getInfo', array($vhost, VHOST_INFO_ENV_TYPE));
		$i = 0;
		$val = array();

		if (!is_array($info)) {
			$info = array();
		}

		while ($i < count($info)) {
			$val[$info[$i]['name']] = $info[$i]['value'];
			++$i;
		}

		$this->assign('val', $val);
		return $this->fetch('tplenv.html');
	}

	public function setEnv()
	{
		$this->require_post();
		$vhost = getRole('vhost');
		$user = $_SESSION['user'][$vhost];

		// name 既作为环境变量键，又作为取值字段名；必须是标量字符串，
		// 否则数组形式的 name 会造成「Illegal offset type」并把请求打挂。
		$name = isset($_REQUEST['name']) && is_string($_REQUEST['name']) ? trim($_REQUEST['name']) : '';

		if ($name === '') {
			$this->assign('msg', '参数错误');
			return $this->index();
		}

		$value = isset($_REQUEST[$name]) && !is_array($_REQUEST[$name]) ? strval($_REQUEST[$name]) : '';
		$ret = apicall('tplenv', 'setEnv', array($vhost, $user['templete'], $user['subtemplete'], $name, $value));

		if ($ret) {
			$this->assign('msg', '设置成功');
		}
		else {
			$this->assign('msg', '设置失败');
		}

		return $this->index();
	}
}

?>