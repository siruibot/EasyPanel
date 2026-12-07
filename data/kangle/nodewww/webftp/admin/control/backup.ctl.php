<?php
needRole('admin');
class BackupControl extends control
{
	public function resetTime()
	{
		$this->require_post();
		// 原实现忽略写入结果仍重新渲染表单：数据库异常时备份计时未清零，
		// 定时备份会认为本轮已执行而跳过，用户以为重置成功。
		if (!daocall('setting', 'add', array('last_all_time', 0))
			|| !daocall('setting', 'add', array('backup_last_time', 0))) {
			exit('重置备份计时失败（数据库写入异常）');
		}

		return $this->addForm();
	}

	public function restore()
	{
		$setting = daocall('setting', 'getAll', array());
		$ftp_dir = daocall('setting', 'get', array('ftp_dir'));
		$backup_dir = !empty($setting['backup_dir']) ? $setting['backup_dir'] : '/backup/';

		if ($setting['backup_save_place'] == 'r') {
			$listdir = apicall('restore', 'listFtpDirFile', array($ftp_dir));
		}
		else {
			if (!is_dir($backup_dir)) {
				@mkdir($backup_dir, 0755, true);
			}
			$listdir = apicall('restore', 'listLocalDirFile', array($backup_dir));
		}

		if ($listdir === false) {
			$listdir = array();
		}

		$this->_tpl->assign('listdir', $listdir);
		$this->_tpl->assign('backup_dir', $backup_dir);
		$this->_tpl->assign('backup_save_place', $setting['backup_save_place']);

		if (!empty($_REQUEST['dir'])) {
			// 该值会同时写入模板的 JS 字符串与展示用的 shell 命令：
			// 先按路径白名单收敛（拒绝 .. 与 shell 元字符），命令里再用
			// escapeshellarg 包裹，避免反射型 XSS 或复制执行时被注入。
			$dir = filterParam(ep_strip_html_chars($_REQUEST['dir']), 'path');

			if ($dir === '') {
				return $this->fetch('backup/restore.html');
			}

			$vhost_arg = '';

			if (!empty($_REQUEST['vhost']) && is_scalar($_REQUEST['vhost'])
				&& preg_match('/^[A-Za-z0-9._-]+$/', $_REQUEST['vhost'])) {
				$vhost_arg = ' ' . escapeshellarg($_REQUEST['vhost']);
			}

			$cmd = '<font color=\'red\'>由于恢复数据时运行时间超过PHP限制，请在命令行下运行以下命令来恢复<a href=javascript:show_vhost()>恢复单个网站</a><br>';

		if (strncasecmp(PHP_OS, 'WIN', 3) != 0) {
			$cmd .= 'nohup ';
		}
		else {
			$cmd .= '"';
		}

		$cmd .= '/usr/bin/php74';

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			$cmd .= '.exe';
			$cmd .= '"';
		}

		$cmd .= ' -c "/vhs/kangle/ext/tpl_php74/php-templete.ini" ';

			$cmd .= ' -f "';
			$cmd .= dirname(dirname(dirname(__FILE__))) . '/framework/shell.php"' . ' restore ' . escapeshellarg($dir) . $vhost_arg;

			$cmd .= '</font>';
			$this->_tpl->assign('dir', $dir);
			$this->_tpl->assign('cmd', $cmd);
		}

		return $this->fetch('backup/restore.html');
	}

	public function getVhosts()
	{
		$vhs = apicall('vhost', 'get', array(
	null,
	'rows',
	array('name')
	));

		// apicall 失败返回 false，原实现 count(false) 在 PHP 8 抛 TypeError，
		// 恢复页站点下拉框请求直接 500。
		if (!is_array($vhs)) {
			$vhs = array();
		}

		$json['vhs'] = $vhs;
		$json['count'] = count($vhs);
		exit(json_encode($json));
	}

	public function addForm()
	{
		$setting = daocall('setting', 'getAll', array());
		$ftp_dir = daocall('setting', 'get', array('ftp_dir'));
		$dir = '/backup/';

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			$dir = $GLOBALS['node_cfg']['localhost']['dev'] . '/backup/';
		}

		$volumn_size = array('200', '650', '1800');
		$backup_save_place = array(
			array('l', '本地'),
			array('r', '远程'),
			array('lr', '本地和远程')
			);
		$this->_tpl->assign('backup_save_place', $backup_save_place);
		$this->_tpl->assign('volumn_size', $volumn_size);
		$this->_tpl->assign('dir', $dir);
		$this->_tpl->assign('setting', $setting);
		return $this->_tpl->fetch('backup/index.html');
	}

	public function add()
	{
		$this->require_post();
		// 先完成全部校验再落库：原实现边存边校验，目录含空格等错误发生在中途，
		// 已经写入了大半设置却直接 exit，形成「部分保存」且没有任何提示。
		$backup_hour = intval($_REQUEST['backup_hour']);

		if ($backup_hour < 0 || 23 < $backup_hour) {
			$backup_hour = 0;
		}

		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$backsavedir = trim((isset($_REQUEST['backup_dir']) && is_scalar($_REQUEST['backup_dir'])) ? strval($_REQUEST['backup_dir']) : '');

		if (substr($backsavedir, 0 - 1) == '\\') {
			$len = strlen($backsavedir);
			$backsavedir[$len - 1] = '/';
		}

		if (substr($backsavedir, 0 - 1) != '/') {
			$backsavedir .= '/';
		}

		if (stripos($backsavedir, ' ') !== false) {
			exit('目录中不能包含空格');
		}

		if ($_REQUEST['ftp_host'] && $_REQUEST['ftp_dir'] == '') {
			exit('远程目录未设置');
		}

		$ftp_dir = trim((isset($_REQUEST['ftp_dir']) && is_scalar($_REQUEST['ftp_dir'])) ? strval($_REQUEST['ftp_dir']) : '');
		$ftp_dir = trim($ftp_dir);
		$ftp_dir = trim($ftp_dir, '/');
		$ftp_dir = trim($ftp_dir, '\\');

		if (stripos($ftp_dir, ' ') !== false) {
			exit('目录中不能包含空格');
		}

		$settings = array(
			'backup' => trim((isset($_REQUEST['backup']) && is_scalar($_REQUEST['backup'])) ? strval($_REQUEST['backup']) : ''),
			'ftp_host' => trim((isset($_REQUEST['ftp_host']) && is_scalar($_REQUEST['ftp_host'])) ? strval($_REQUEST['ftp_host']) : ''),
			'ftp_port' => trim((isset($_REQUEST['ftp_port']) && is_scalar($_REQUEST['ftp_port'])) ? strval($_REQUEST['ftp_port']) : ''),
			'ftp_user' => trim((isset($_REQUEST['ftp_user']) && is_scalar($_REQUEST['ftp_user'])) ? strval($_REQUEST['ftp_user']) : ''),
			'ftp_passwd' => trim((isset($_REQUEST['ftp_passwd']) && is_scalar($_REQUEST['ftp_passwd'])) ? strval($_REQUEST['ftp_passwd']) : ''),
			'backup_all_date' => intval($_REQUEST['backup_all_date']),
			'backup_date' => intval($_REQUEST['backup_date']),
			'volumn_size' => $_REQUEST['volumn_size'] ? $_REQUEST['volumn_size'] : '200',
			'backup_save_place' => $_REQUEST['backup_save_place'] ? $_REQUEST['backup_save_place'] : 'l',
			'backup_lowrun' => intval($_REQUEST['backup_lowrun']),
			'backup_mysql_single' => intval($_REQUEST['backup_mysql_single']),
			'backup_hour' => $backup_hour,
			'backup_dir' => $backsavedir,
			'ftp_dir' => $ftp_dir,
			'backup_mysql' => intval($_REQUEST['backup_mysql']),
			'backup_passwd' => trim((isset($_REQUEST['backup_passwd']) && is_scalar($_REQUEST['backup_passwd'])) ? strval($_REQUEST['backup_passwd']) : ''),
			'backup_save_day' => trim((isset($_REQUEST['backup_save_day']) && is_scalar($_REQUEST['backup_save_day'])) ? strval($_REQUEST['backup_save_day']) : ''),
			'backup_web' => intval($_REQUEST['backup_web']),
		);

		// 逐项检查写入结果：数据库异常时原实现仍重新渲染表单，用户以为已保存，
		// 实际备份开关 / 目录 / 口令仍是旧值。
		foreach ($settings as $name => $value) {
			if (!daocall('setting', 'add', array($name, $value))) {
				exit('保存备份设置失败：' . $name . '（数据库写入异常）');
			}
		}

		return $this->addForm();
	}

	public function testFtp()
	{
		$this->require_post();
		$user = trim((isset($_REQUEST['user']) && is_scalar($_REQUEST['user'])) ? strval($_REQUEST['user']) : '');
		$host = trim((isset($_REQUEST['host']) && is_scalar($_REQUEST['host'])) ? strval($_REQUEST['host']) : '');
		$passwd = trim((isset($_REQUEST['passwd']) && is_scalar($_REQUEST['passwd'])) ? strval($_REQUEST['passwd']) : '');
		$port = trim((isset($_REQUEST['port']) && is_scalar($_REQUEST['port'])) ? strval($_REQUEST['port']) : '');

		// 连接失败时 ftp_connect 返回 false，原实现继续把 false 传给 ftp_login，
		// PHP 8 直接抛 TypeError（500），前端只能显示异常而不是「failed」。
		$ftpcon = @ftp_connect($host, $port ? $port : 21, 10);

		if (!$ftpcon) {
			exit('failed');
		}

		$ftplogin = @ftp_login($ftpcon, $user, $passwd);
		@ftp_close($ftpcon);

		if ($ftplogin) {
			exit('success');
		}

		exit('failed');
	}

	public function backupNow()
	{
		$this->require_post();
		$cmd = apicall('process', 'get_easypanel_shell');
		$cmd .= ' backup all';

		if (strncasecmp(PHP_OS, 'WIN', 3) != 0) {
			$cmd .= ' &';
		}

		$cmd .= '</font>';
		$cmd .= '<script>$("#backup").hide();$("#hid").html("显示");$("#xsnazzy").css(\'display\',\'block\');$("#cmdt").html("\\<font color=\'red\'>请在命令行下运行以下命令备份\\<br\\>");</script>';
		exit($cmd);
	}

	/**
 	 * Enter description here ...
 	 */
	public function check_mysql()
	{
		$G = $GLOBALS['node_cfg']['localhost'];
		$user = $G['db_user'];
		$passwd = $G['db_passwd'];
		$port = $G['db_port'];
		if (!$user || !$passwd) {
			return false;
		}

		$dsn = 'mysql:host=localhost;port=' . $port;
		// MySQL 未启动 / 口令错误时 new PDO 会抛异常，原实现直接 500，
		// 备份页的 bin-log 检测连「未开启」提示都显示不出来。
		try {
			$pdo = new PDO($dsn, $user, $passwd);
		}
		catch (Exception $e) {
			exit('falied');
		}

		$result = $pdo->query('SHOW VARIABLES');

		if (!$result) {
			exit('falied');
		}

		foreach ($result as $ret) {
			if ($ret['Variable_name'] == 'log_bin') {
				if ($ret['Value'] == 'ON') {
					exit('success');
				}
			}
		}

		exit('falied');
	}
}

?>