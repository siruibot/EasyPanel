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
		$arr['url'] = filterParam(ep_request_str('url', '', null, false), 'url');

		if ($arr['url'] === '' || !ep_is_public_http_url($arr['url'])) {
			exit('请输入合法的 http/https 下载地址');
		}

		/* filename 会拼成站点内的落盘路径：必须限制为单段文件名，
		 * 否则 ../ 可让站点用户把下载内容写到站点目录之外。 */
		$filename = ep_request_str('filename');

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
		$attr['passwd'] = $this->shellSafePassword(ep_request_str('passwd', '', null, false));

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
		$arr['rehost'] = filterParam(ep_request_str('rehost'));
		$arr['reuser'] = filterParam(ep_request_str('reuser'));
		$arr['repasswd'] = $this->shellSafePassword(ep_request_str('repasswd', '', null, false));
		$arr['redate'] = filterParam(ep_request_str('redate'));
		$arr['passwd'] = $this->shellSafePassword(ep_request_str('passwd', '', null, false));

		/* 这些字段会被 WHM 的 ${url:...} 直接替换进 shell 命令。filterParam
		 * 默认只去控制字符，`;`、`$()`、反引号等仍可注入；主机/账号/库名
		 * 改用白名单，口令由 shellSafePassword 拒绝 shell 元字符。 */
		if (!preg_match('/^[A-Za-z0-9._:\-\[\]]+$/', $arr['rehost'])
			|| !preg_match('/^[A-Za-z0-9_.\-]+$/', $arr['reuser'])
			|| !preg_match('/^[A-Za-z0-9_$.\-]+$/', $arr['redate'])) {
			return false;
		}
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
		$attr['passwd'] = $this->shellSafePassword(isset($_REQUEST['passwd']) ? $_REQUEST['passwd'] : '');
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
		$backup_logs = ep_request_str('backup_logs');

		if ($backup_logs) {
			$attr['ext_arg'] = '-xr0!logs';
		}

		$password = ep_request_str('password', '', null, false);

		if ($password !== '') {
			$password = $this->shellSafePassword($password);

			if ($password === '') {
				return false;
			}

			$attr['password'] = '-p' . $password;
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
		$attr['file'] = filterParam(ep_request_str('file'), 'dir');

		if ($attr['file'] == '') {
			return false;
		}

		$password = ep_request_str('password', '', null, false);

		if ($password !== '') {
			$password = $this->shellSafePassword($password);

			if ($password === '') {
				return false;
			}

			$attr['password'] = '-p' . $password;
		}

		if (ep_request_str('coverfile') === '1') {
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
		$session = filterParam(ep_request_str('session', '', null, false));
		$result = apicall('shell', 'query', array($session, $vh));

		// 连接失败返回 false，XML 解析失败返回 null；只判 false 会让 null
		// 落到 else 分支，$result->getCode() 在 PHP 8 致命。
		if (!is_object($result)) {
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
	 * 口令类字段会进入节点 WHM 的 shell 命令模板（${url:passwd} 是字符串
	 * 直接替换，不经 escapeshellarg）。这里在保留正常符号的前提下拒绝
	 * 空白与 shell 元字符，避免站点用户借口令注入额外命令。
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function shellSafePassword($value)
	{
		$value = filterParam($value, 'param');

		if ($value === '') {
			return '';
		}

		if (preg_match('/[\s;|&$`\\\\"\'<>*?(){}\[\]!]/', $value)) {
			return '';
		}

		return $value;
	}

	/**
	 * @param  $call
	 * @param  $attr
	 */
	private function whmshell($call, $attr)
	{
		$result = apicall('shell', 'whmshell', array($call, getRole('vhost'), $attr));

		if (!is_object($result)) {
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