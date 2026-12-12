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
		// backup_save_place 为可选配置（与 backupremote.ctl.php 一致缺省 'l' 本地），
		// getAll 缺键时直接取值 PHP 8 告警；缺省 'l' 使恢复页默认选中本地存储。
		$backup_save_place = isset($setting['backup_save_place']) ? $setting['backup_save_place'] : 'l';

		if ($backup_save_place == 'r') {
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
		$this->_tpl->assign('backup_save_place', $backup_save_place);
		/* backup/restore.html 直接输出 {{$dir}} 与 {{$cmd}}。从 backup/index.html
		 * 的「自动恢复向导」进入时不带 dir 参数，或 dir 被过滤为空直接返回时，
		 * 原实现都不会赋值，PHP 8 报 Undefined array key / property on null。
		 * 先给空串兜底，携带 dir 的分支再覆盖。 */
		$this->_tpl->assign('dir', '');
		$this->_tpl->assign('cmd', '');

		if (!empty($_REQUEST['dir'])) {
			// 该值会同时写入模板的 JS 字符串与展示用的 shell 命令：
			// 先按路径白名单收敛（拒绝 .. 与 shell 元字符），命令里再用
			// escapeshellarg 包裹，避免反射型 XSS 或复制执行时被注入。
			$dir = filterParam(ep_strip_html_chars(ep_request_str('dir')), 'path');

			if ($dir === '') {
				return $this->fetch('backup/restore.html');
			}

			$vhost_arg = '';

			$vhost_req = ep_request_str('vhost');

			if ($vhost_req !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $vhost_req)) {
				$vhost_arg = ' ' . escapeshellarg($vhost_req);
			}

			$cmd = '<span class="ep-text-danger">由于恢复数据时运行时间超过PHP限制，请在命令行下运行以下命令来恢复<button type="button" class="ep-linklike" data-ep-call="show_vhost">恢复单个网站</button></span><br>';

		if (strncasecmp(PHP_OS, 'WIN', 3) != 0) {
			$cmd .= 'nohup ';
		}
		else {
			$cmd .= '"';
		}

		$cmd .= ep_php_cli_binary();

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			$cmd .= '.exe';
			$cmd .= '"';
		}

		$php_ini = ep_php_cli_ini();

		if ($php_ini !== '') {
			$cmd .= ' -c "' . $php_ini . '" ';
		}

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

		// getAll() 只返回已配置键；模板用 $setting.backup_hour == $i 选默认小时，
		// 未配置时每个循环项都会触发 Undefined array key（null==0 的渲染结果不变）。
		if (!is_array($setting)) {
			$setting = array();
		}

		/* 模板在 foreach 内直接与 $setting.backup_hour / backup_save_place /
		 * volumn_size 比较，未配置时逐项告警；默认空值渲染结果与原 null 一致。 */
		$setting += array(
			'backup_hour' => 0,
			'backup_save_place' => '',
			'volumn_size' => '',
			'ftp_host' => '', 'ftp_port' => '', 'ftp_user' => '', 'ftp_passwd' => '', 'ftp_dir' => ''
		);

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
		$backup_hour = intval(ep_request_str('backup_hour'));

		if ($backup_hour < 0 || 23 < $backup_hour) {
			$backup_hour = 0;
		}

		$backsavedir = ep_request_str('backup_dir');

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

		$ftp_host = ep_request_str('ftp_host');
		$ftp_dir = ep_request_str('ftp_dir');

		if ($ftp_host !== '' && $ftp_dir === '') {
			exit('远程目录未设置');
		}

		$ftp_dir = trim($ftp_dir, '/');
		$ftp_dir = trim($ftp_dir, '\\');

		if (stripos($ftp_dir, ' ') !== false) {
			exit('目录中不能包含空格');
		}

		$settings = array(
			'backup' => ep_request_str('backup'),
			'ftp_host' => $ftp_host,
			'ftp_port' => ep_request_str('ftp_port'),
			'ftp_user' => ep_request_str('ftp_user'),
			'ftp_passwd' => ep_request_str('ftp_passwd'),
			'backup_all_date' => intval(ep_request_str('backup_all_date')),
			'backup_date' => intval(ep_request_str('backup_date')),
			'volumn_size' => ep_request_str('volumn_size') ?: '200',
			'backup_save_place' => ep_request_str('backup_save_place') ?: 'l',
			'backup_lowrun' => intval(ep_request_str('backup_lowrun')),
			'backup_mysql_single' => intval(ep_request_str('backup_mysql_single')),
			'backup_hour' => $backup_hour,
			'backup_dir' => $backsavedir,
			'ftp_dir' => $ftp_dir,
			'backup_mysql' => intval(ep_request_str('backup_mysql')),
			'backup_passwd' => ep_request_str('backup_passwd'),
			'backup_save_day' => ep_request_str('backup_save_day'),
			'backup_web' => intval(ep_request_str('backup_web')),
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
		$user = ep_request_str('user');
		$host = ep_request_str('host');
		$passwd = ep_request_str('passwd');
		$port = ep_request_str('port');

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

		/* 旧实现把命令与 <script> 一起 echo 回前端，靠 jQuery .html() 执行脚本
		   去显示隐藏块；现在统一返回 JSON，由弹层负责渲染。 */
		exit(json_encode(array(
			'result' => true,
			'code' => 'OK',
			'msg' => '请在容器内命令行执行以下命令开始一次全量备份：<pre>' . htmlspecialchars($cmd) . '</pre>',
		)));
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