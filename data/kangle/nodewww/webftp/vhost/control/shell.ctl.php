<?php
needRole('vhost');
class ShellControl extends Control
{
	/**
	 * index
	 * @see nodewww/webftp/framework/Control::index()
	 */
	public function index()
	{
		return $this->_tpl->fetch('shell/index.html');
	}

	/**
	 * wget 
	 */
	public function wget()
	{
		$this->require_post();
		$arr['url'] = filterParam(isset($_REQUEST['url']) ? $_REQUEST['url'] : '', 'url');

		if ($arr['url'] == '') {
			exit('请输入下载地址');
		}

		/* filename 会拼成站点内的落盘路径：必须限制为单段文件名，
		 * 否则 ../ 可让站点用户把下载内容写到站点目录之外。 */
		$filename = (isset($_REQUEST['filename']) && is_scalar($_REQUEST['filename'])) ? trim(strval($_REQUEST['filename'])) : '';

		if ($filename === '') {
			exit('请输入存放文件名');
		}

		if (basename($filename) !== $filename || strpos($filename, '..') !== false || preg_match('#[\\\\/]#', $filename)) {
			exit('文件名不合法');
		}

		$dir = filterParam(isset($_REQUEST['dir']) ? $_REQUEST['dir'] : '', 'dir');

		if ($dir === '') {
			exit('目录不合法');
		}

		$arr['file'] = $dir . '/' . $filename;

		if (isset($_REQUEST['-c']) && $_REQUEST['-c']) {
			$arr['ext_arg'] = '-c';
		}

		return $this->whmshell('wget', $arr);
	}

	/**
	 * 数据库导出
	 * Enter description here ...
	 */
	public function mysqldumpout()
	{
		$this->require_post();
		$attr['passwd'] = filterParam($_REQUEST['passwd']);

		if ($attr['passwd'] == '') {
			return false;
		}

		$attr['file'] = '/backup/' . getRole('vhost') . '_' . date('YmdHis', time()) . '.sql.7z';
		$attr['host'] = 'localhost';
		return $this->whmshell('mysql_dump_out', $attr);
	}

	/**
	 * 数据库远程导入
	 */
	public function remotemysqldumpin()
	{
		$this->require_post();
		$arr['rehost'] = filterParam($_REQUEST['rehost']);
		$arr['reuser'] = filterParam($_REQUEST['reuser']);
		$arr['repasswd'] = filterParam($_REQUEST['repasswd']);
		$arr['redate'] = filterParam($_REQUEST['redate']);
		$arr['passwd'] = filterParam($_REQUEST['passwd']);
		if ($arr['rehost'] == '' || $arr['reuser'] == '' || $arr['repasswd'] == '' || $arr['redate'] == '' || $arr['passwd'] == '') {
			return false;
		}

		$arr['host'] = 'localhost';
		return $this->whmshell('remote_mysql_dumpin_sql', $arr);
	}

	/**
	 * 数据库导入
	 * Enter description here ...
	 */
	public function mysqldumpin()
	{
		$this->require_post();
		$attr['passwd'] = filterParam(isset($_REQUEST['passwd']) ? $_REQUEST['passwd'] : '');
		// file 用于定位服务器上的备份包，按路径类型收敛（拒绝 '..'），
		// 避免站点用户借用 .. 读取/导入站点目录之外的压缩包。
		$attr['file'] = filterParam(isset($_REQUEST['file']) ? $_REQUEST['file'] : '', 'path');
		if ($attr['passwd'] == '' || $attr['file'] == '') {
			return false;
		}

		$attr['host'] = 'localhost';
		if (substr($attr['file'], 0 - 3) == '.7z' || substr($attr['file'], 0 - 4) == '.zip') {
			return $this->whmshell('mysql_dump_in_compress', $attr);
		}

		return $this->whmshell('mysql_dump_in', $attr);
	}

	/**
	 * 网站备份
	 * file 
	 * backup_logs
	 */
	public function bakupweb()
	{
		$this->require_post();
		if ($_REQUEST['backup_logs']) {
			$attr['ext_arg'] = '-xr0!logs';
		}

		if ($_REQUEST['password']) {
			$attr['password'] = '-p' . filterParam($_REQUEST['password']);
		}

		$attr['file'] = '/backup/' . getRole('vhost') . '_' . date('Ymd_His', time()) . '.web.7z';
		return $this->whmshell('backup_web', $attr);
	}

	/**
	 * 恢复网站
	 * input file
	 */
	public function restoreweb()
	{
		$this->require_post();
		$attr['file'] = filterParam($_REQUEST['file'], 'dir');

		if ($attr['file'] == '') {
			return false;
		}

		if ($_REQUEST['password']) {
			$attr['password'] = '-p' . filterParam($_REQUEST['password']);
		}

		if ($_REQUEST['coverfile'] == 1) {
			$attr['ext_arg'] = '-aoa';
		}
		else {
			$attr['ext_arg'] = '-aos';
		}

		return $this->whmshell('restore_web', $attr);
	}

	/**
	 * 备份所有，数据库和网站
	 */
	public function baupall()
	{
	}

	/**
	 * 恢复所有
	 * Enter description here ...
	 */
	public function restoreall()
	{
	}

	/**
	 * 
	 * Enter description here ...
	 */
	public function query()
	{
		$vh = getRole('vhost');
		$session = filterParam($_REQUEST['session']);
		$result = apicall('shell', 'query', array($session, $vh));

		if ($result === false) {
			$ret['code'] = '500';
			$ret['out'] = null;
		}
		else {
			$ret['code'] = $result->getCode();
			$ret['out'] = (string) $result->get('out');
		}

		echo json_encode($ret);
		exit();
	}

	/**
	 * @param  $call
	 * @param  $attr
	 */
	private function whmshell($call, $attr)
	{
		$result = apicall('shell', 'whmshell', array($call, getRole('vhost'), $attr));

		if ($result === false) {
			trigger_error('调用shell失败');
			return false;
		}

		$this->assign('code', $result->getCode());
		$this->assign('session', $result->get('session'));
		$this->display('shell.html');
		exit();
	}
}

?>