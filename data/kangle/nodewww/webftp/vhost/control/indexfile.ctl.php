<?php
needRole('vhost');
class IndexfileControl extends Control
{
	private $whm;

	public function __construct()
	{
		parent::__construct();
		$this->whm = apicall('nodes', 'makeWhm', array('localhost'));
	}

	public function indexfileFrom()
	{
		$result = $this->indexfileList();
		$in = daocall('vhostinfo', 'getInfo', array(getRole('vhost'), 2));
		$this->_tpl->assign('in', $in);
		return $this->_tpl->fetch('indexfile/indexfilefrom.html');
	}

	/**
	 * 文件名必需有个.
	 * Enter description here ...
	 */
	public function indexfileAdd()
	{
		$this->require_post();
		$id = intval(isset($_REQUEST['id']) ? $_REQUEST['id'] : 0);
		$file = filterParam(isset($_REQUEST['file']) ? $_REQUEST['file'] : '', 'dir');

		if (!$id) {
			$id = 100;
		}

		// 首页文件名是单个文件名，不允许带路径分隔符（'..' 已被 dir 过滤拦下）。
		if ($file == '' || strpos($file, '/') !== false || strpos($file, '\\') !== false) {
			exit('文件名不合法');
		}

		if (apicall('vhost', 'addInfo', array(getRole('vhost'), $file, 2, $id))) {
			exit('成功');
		}

		exit('添加失败');
	}

	public function indexfileDel()
	{
		$this->require_post();
		$file = filterParam(isset($_REQUEST['file']) ? $_REQUEST['file'] : '', 'dir');

		if ($file == '' || strpos($file, '/') !== false || strpos($file, '\\') !== false) {
			exit('文件名不合法');
		}

		if (apicall('vhost', 'delInfo', array(getRole('vhost'), $file, 2, null))) {
			exit('成功');
		}

		exit('删除失败');
	}

	private function indexfileList()
	{
		if (!$this->whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'list_index');
		$whmCall->addParam('vh', getRole('vhost'));
		return $this->whm->call($whmCall);
	}
}

?>