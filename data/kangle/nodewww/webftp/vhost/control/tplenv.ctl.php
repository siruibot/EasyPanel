<?php
needRole('vhost');
define('VHOST_INFO_ENV_TYPE', 100);
class TplenvControl extends Control
{
	public function index()
	{
		$vhost = getRole('vhost');
		/* 直接打开该页时会话里可能还没有 user 行；缺失时回落数据库，
		 * 避免未定义下标与 getEnv(null, null)。 */
		$user = (isset($_SESSION['user'][$vhost]) && is_array($_SESSION['user'][$vhost]))
			? $_SESSION['user'][$vhost] : daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($user)) {
			$user = array();
		}

		$this->assign('env', apicall('tplenv', 'getEnv', array(
			isset($user['templete']) ? $user['templete'] : '',
			isset($user['subtemplete']) ? $user['subtemplete'] : ''
		)));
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
		$user = (isset($_SESSION['user'][$vhost]) && is_array($_SESSION['user'][$vhost]))
			? $_SESSION['user'][$vhost] : daocall('vhost', 'getVhost', array($vhost));

		if (!is_array($user)) {
			$user = array();
		}

		// name 既作为环境变量键，又作为取值字段名；必须是标量字符串，
		// 否则数组形式的 name 会造成「Illegal offset type」并把请求打挂。
		$name = isset($_REQUEST['name']) && is_string($_REQUEST['name']) ? trim($_REQUEST['name']) : '';

		if ($name === '') {
			$this->assign('msg', '参数错误');
			return $this->index();
		}

		$value = isset($_REQUEST[$name]) && !is_array($_REQUEST[$name]) ? strval($_REQUEST[$name]) : '';
		$ret = apicall('tplenv', 'setEnv', array(
			$vhost,
			isset($user['templete']) ? $user['templete'] : '',
			isset($user['subtemplete']) ? $user['subtemplete'] : '',
			$name,
			$value
		));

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