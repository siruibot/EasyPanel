<?php
needRole('admin');
class NodesControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function testDnsdun()
	{
		$this->require_post();
		$json['code'] = 400;
		$domain = $_REQUEST['domain'] ? $_REQUEST['domain'] : null;
		$domainkey = $_REQUEST['domainkey'] ? $_REQUEST['domainkey'] : null;

		if (apicall('record', 'test', array($domain, $domainkey))) {
			$json['code'] = 200;
		}
		else {
			$json['msg'] = $GLOBALS['last_error'];
		}

		exit(json_encode($json));
	}

	public function checkEnt()
	{
		$json['code'] = 10;

		if (!isEnt()) {
			$json['message'] = '没有授权信息';
			exit(json_encode($json));
		}

		$ret = apicall('access', 'checkEntAccess', array());

		if (!$ret) {
			$json['message'] = $GLOBALS['last_error'];
			exit(json_encode($json));
		}

		$json['code'] = 1;
		$json['expire'] = EP_ENT_EXPIRE;
		$file = $GLOBALS['safe_dir'] . '/index.html';

		if (!file_exists($file)) {
			$json['warning'] = $file . '不存在';
		}

		exit(json_encode($json));
	}

	/**
	 * 虚拟主机设置
	 */
	public function virtualhost()
	{
		$this->_tpl->display('virtualhost/virtualhost.html');
	}

	/**
	 * 验证状态,ajax
	 * @return string
	 */
	public function ajaxCheckNode()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$node = isset($_REQUEST['node']) ? trim((isset($_REQUEST['node']) && is_scalar($_REQUEST['node'])) ? strval($_REQUEST['node']) : '') : '';

		// 缺少 node 参数时返回 JSON 错误，避免裸 500
		if ($node === '') {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode(array('code' => 400, 'msg' => '缺少 node 参数')));
		}

		// 防御性捕获检测过程中可能出现的异常（如节点配置缺失导致 WhmCall 未加载），
		// 统一以 JSON 错误返回，避免裸 500
		try {
			$result = apicall('nodes', 'checkNode', array($node));
		} catch (\Throwable $e) {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode(array('code' => 500, 'msg' => '节点检测失败: ' . $e->getMessage())));
		}

		if (!is_array($result)) {
			header('Content-Type: application/json; charset=utf-8');
			exit(json_encode(array('code' => 500, 'msg' => '节点检测返回异常')));
		}

		header('Content-Type: text/xml; charset=utf-8');
		/* node 来自请求参数，必须转义后再拼进 XML 属性，避免引号截断 / XML 注入；
		 * whm/db/sqlsrv 缺键时按 0 处理，避免 PHP 8 未定义键告警。 */
		$node_xml = htmlspecialchars($node, ENT_QUOTES | ENT_XML1, 'UTF-8');
		$whm = isset($result['whm']) ? intval($result['whm']) : 0;
		$db = isset($result['db']) ? intval($result['db']) : 0;
		$sqlsrv = isset($result['sqlsrv']) ? intval($result['sqlsrv']) : 0;
		$str = '<?xml version="1.0" encoding="utf-8"?>';
		$str .= '<result node=\'' . $node_xml . '\' whm=\'' . $whm
			. '\' db=\'' . $db . '\' sqlsrv=\'' . $sqlsrv . '\'/>';
		return $str;
	}

	/**
	 * 服务器设置界面
	 */
	public function editForm()
	{
		$name = isset($_REQUEST['name']) ? trim((isset($_REQUEST['name']) && is_scalar($_REQUEST['name'])) ? strval($_REQUEST['name']) : '') : '';
		$node = (isset($GLOBALS['node_cfg'][$name]) && is_array($GLOBALS['node_cfg'][$name])) ? $GLOBALS['node_cfg'][$name] : array();

		// 未提供有效节点名称时，给出友好提示并渲染默认表单，避免裸 500
		if ($name === '') {
			$this->assign('msg', '请选择要编辑的节点');
		}
		elseif (!is_array($node) || empty($node)) {
			$this->assign('msg', '没有这个节点,请重开浏览器再试');
		}

		switch ($_REQUEST['e']) {
		case 'dev':
			$this->assign('msg', '磁盘不能为空');
			break;

		case 'mysql':
			$this->assign('msg', 'mysql连接错误,请确认账号密码是否正确<br>如果不需要mysql,可不填写账号密码');
			break;

		case 'flushconfig':
			$this->assign('msg', '更新配置文件失败' . $GLOBALS['last_error']);
			break;

		default:
			break;
		}

		if ($_REQUEST['success'] == 1) {
			$this->assign('msg', '更新成功,需要重新初始化服务器,<a href=?c=nodes&a=initForm&name=localhost><b class=red>点击进入</b></a>');
		}

		// 仅当存在有效节点时才调用 whm 检测磁盘，避免未传/错误 name 时
		// makeWhm 返回非对象，进而 new WhmCall 触发 "Class not found" 导致 500
		if ($name !== '' && isset($GLOBALS['node_cfg'][$name]) && is_array($GLOBALS['node_cfg'][$name])) {
			$whm = apicall('nodes', 'makeWhm', array($name));
			$whmCall = new WhmCall('vhost.whm', 'list_dev');
			$result = $whm->call($whmCall, 10);

			if ($result) {
				$this->assign('devs', $result->getAll('dev'));
			}
		}

		$viewdir = dirname(__FILE__) . '/../../vhost/view/';
		$op = opendir($viewdir);

		while (($dir = readdir($op)) !== false) {
			if ($dir == '.' || $dir == '..') {
				continue;
			}

			if (is_dir($viewdir . $dir)) {
				$view_dir[] = $dir;
			}
		}

		$view_dir_count = count($view_dir);

		if ($view_dir_count < 0) {
			$view_dir[] = 'default';
		}

		$phpversions = modcall('php', 'php_get_version');

		$setting = daocall('setting', 'getAll');
		if(!isset($setting['phpcli_version'])){
			$setting['phpcli_version'] = modcall('php', 'php_get_cli_version');
		}

		// CLI 只取主容器内置的 php7.4；额外容器版本无容器内 CLI
		$phpcli_versions = array();
		if (isset($phpversions['php74'])) {
			$phpcli_versions['php74'] = $phpversions['php74'];
		}

		$this->_tpl->assign('view_dir_count', $view_dir_count);
		$this->_tpl->assign('view_dir', $view_dir);
		$this->_tpl->assign('phpversions', $phpversions);
		$this->_tpl->assign('phpcli_versions', $phpcli_versions);
		$os = substr(php_uname('s'), 0, 3);
		$this->_tpl->assign('os', $os);
		$this->_tpl->assign('action', 'edit');
		$this->_tpl->assign('node', $node);
		$this->assign('setting', $setting);
		return $this->display('nodes/addnode.html');
	}

	/**
	 * 服务器初始化界面
	 */
	public function initForm()
	{
		$this->_tpl->assign('name', ep_strip_html_chars(isset($_REQUEST['name']) ? $_REQUEST['name'] : ''));
		$dev = $GLOBALS['node_cfg']['localhost']['dev'];
		$this->_tpl->assign('dev', $dev);
		$this->_tpl->display('nodes/init.html');
	}

	/**
	 * 服务器设置
	 */
	public function edit()
	{
		$this->require_post();
		// name 会拼进多个 Location 头：数组参数在 PHP 8 下 trim 触发 TypeError，
		// 含 CR/LF 的值可注入响应头；这里强制标量并剔除控制字符，空值直接回表单。
		$name = (isset($_REQUEST['name']) && is_scalar($_REQUEST['name'])) ? trim(strval($_REQUEST['name'])) : '';
		$name = preg_replace('/[\x00-\x1F\x7F]/', '', $name);

		if ($name === '') {
			header('Location:?c=nodes&a=editForm&e=name');
			exit();
		}

		if (!isset($_REQUEST['dev']) || !$_REQUEST['dev']) {
			header('Location:?c=nodes&a=editForm&e=dev&name=' . $name);
			exit();
		}

		// 逐项检查写入结果：原实现忽略所有 daocall 返回值，数据库异常时仍跳转
		// 「更新成功」，实际设置仍是旧值。
		$settings = array(
			'logs_day' => intval($_REQUEST['logs_day']),
			'view_dir' => trim((isset($_REQUEST['view_dir']) && is_scalar($_REQUEST['view_dir'])) ? strval($_REQUEST['view_dir']) : ''),
			'domain_note' => $_REQUEST['domain_note'],
			'footer' => $_REQUEST['footer'],
			'ftp_port' => trim((isset($_REQUEST['ftp_port']) && is_scalar($_REQUEST['ftp_port'])) ? strval($_REQUEST['ftp_port']) : ''),
			'ftp_pasv_port' => trim((isset($_REQUEST['ftp_pasv_port']) && is_scalar($_REQUEST['ftp_pasv_port'])) ? strval($_REQUEST['ftp_pasv_port']) : ''),
			'no_del_data' => intval($_REQUEST['no_del_data']),
			'webalizer' => $_REQUEST['webalizer'],
			'vhost_domain' => trim((isset($_REQUEST['vhost_domain']) && is_scalar($_REQUEST['vhost_domain'])) ? strval($_REQUEST['vhost_domain']) : ''),
			'dnsdundomain' => $_REQUEST['dnsdundomain'],
			'dnsdundomainkey' => $_REQUEST['dnsdundomainkey'],
			'cname_host' => $_REQUEST['cname_host'],
			'domain_bind' => $_REQUEST['domain_bind'],
			'default_version' => $_REQUEST['default_version'],
			'phpcli_version' => $_REQUEST['phpcli_version'],
			'file_encoding' => $_REQUEST['file_encoding'],
		);

		if ($_REQUEST['skey']) {
			$settings['skey'] = trim((isset($_REQUEST['skey']) && is_scalar($_REQUEST['skey'])) ? strval($_REQUEST['skey']) : '');
		}

		foreach ($settings as $setting_name => $setting_value) {
			if (!daocall('setting', 'add', array($setting_name, $setting_value))) {
				$GLOBALS['last_error'] = '：' . $setting_name . ' 保存失败';
				header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
				exit();
			}
		}

		// 原实现忽略切换结果：/usr/bin 只读时软链未建立，界面仍提示更新成功。
		if (!modcall('php', 'php_set_cli_version', array($_REQUEST['phpcli_version']))) {
			$GLOBALS['last_error'] = '：PHP CLI 版本切换失败（/usr/bin 不可写或 php74 缺失）';
			header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
			exit();
		}

		if (daocall('setting', 'get', array('kangle_type')) == 'enterprise') {
			if (!daocall('setting', 'add', array('title', $_REQUEST['title']))) {
				$GLOBALS['last_error'] = '：title 保存失败';
				header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
				exit();
			}
		}

		$GLOBALS['node_cfg'][$name]['db_user'] = trim((isset($_REQUEST['db_user']) && is_scalar($_REQUEST['db_user'])) ? strval($_REQUEST['db_user']) : '');
		$GLOBALS['node_cfg'][$name]['dev'] = trim((isset($_REQUEST['dev']) && is_scalar($_REQUEST['dev'])) ? strval($_REQUEST['dev']) : '');
		$GLOBALS['node_cfg'][$name]['ep_port'] = $_REQUEST['ep_port'] ? trim((isset($_REQUEST['ep_port']) && is_scalar($_REQUEST['ep_port'])) ? strval($_REQUEST['ep_port']) : '') : '3312';
		$GLOBALS['node_cfg'][$name]['port'] = $_REQUEST['port'] ? trim((isset($_REQUEST['port']) && is_scalar($_REQUEST['port'])) ? strval($_REQUEST['port']) : '') : '3311';
		$GLOBALS['node_cfg'][$name]['db_port'] = $_REQUEST['db_port'] ? trim((isset($_REQUEST['db_port']) && is_scalar($_REQUEST['db_port'])) ? strval($_REQUEST['db_port']) : '') : '3306';
		$GLOBALS['node_cfg'][$name]['db_host'] = $_REQUEST['db_host'] ? trim((isset($_REQUEST['db_host']) && is_scalar($_REQUEST['db_host'])) ? strval($_REQUEST['db_host']) : '') : 'localhost';
		$db_result = apicall('utils', 'fixPriv', array($_REQUEST['db_host'], trim((isset($_REQUEST['db_user']) && is_scalar($_REQUEST['db_user'])) ? strval($_REQUEST['db_user']) : ''), $GLOBALS['node_cfg'][$name]['db_passwd'], $_REQUEST['db_passwd']));

		if ($db_result) {
			$GLOBALS['node_cfg'][$name]['db_passwd'] = $_REQUEST['db_passwd'];
		}
		else {
			// 填了数据库账号却连不上：口令并未变更，继续写配置并跳转「更新成功」
			// 会让用户以为新密码已生效。
			header('Location:?c=nodes&a=editForm&e=mysql&name=' . $name);
			exit();
		}

		if ($_REQUEST['db_user'] && $_REQUEST['db_passwd'] && $_REQUEST['del_test_database']) {
			apicall('nodes', 'delMysqlTestDatabase', array('localhost'));
		}

		$GLOBALS['node_cfg'][$name]['sqlsrv_user'] = trim((isset($_REQUEST['sqlsrv_user']) && is_scalar($_REQUEST['sqlsrv_user'])) ? strval($_REQUEST['sqlsrv_user']) : '');
		$GLOBALS['node_cfg'][$name]['sqlsrv_passwd'] = $_REQUEST['sqlsrv_passwd'];
		$GLOBALS['node_cfg'][$name]['sqlsrv_port'] = $_REQUEST['sqlsrv_port'] ? trim((isset($_REQUEST['sqlsrv_port']) && is_scalar($_REQUEST['sqlsrv_port'])) ? strval($_REQUEST['sqlsrv_port']) : '') : '1433';
		$result = apicall('utils', 'writeConfig', array($GLOBALS['node_cfg'], 'name', 'node', $GLOBALS['safe_dir']));

		if (!$result) {
			header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
			exit();
		}

		if ($GLOBALS['node_cfg'][$name]['db_user'] != '') {
			$db = apicall('nodes', 'makeDbProduct', array('localhost'));

			if (!$db) {
				header('Location:?c=nodes&a=editForm&e=mysql&name=' . $name);
				exit();
			}
		}

		$tpl = tpl::template_config(dirname(dirname(__FILE__)) . '/template_config/');
		$node = $GLOBALS['node_cfg'][$name];
		/* 该模板直接生成 PHP 源码：host 非白名单字符 / 非数字端口会破坏语法，
		 * 甚至被拼成额外 PHP 语句。写入前统一收敛。 */
		if (isset($node['db_host'])) {
			$node['db_host'] = preg_replace('/[^A-Za-z0-9_.:\-]/', '', strval($node['db_host']));
		}
		if (isset($node['db_port'])) {
			$node['db_port'] = intval($node['db_port']);
		}
		$tpl->assign('node', $node);
		$tpl->assign('db_skey', getRandPasswd(29));
		$tpl->assign('auth_type', extension_loaded('mcrypt') ? 'cookie' : 'http');
		$phpmyadmin_config = $tpl->fetch('phpmyadmin_config.html');
		$phpmyadmin_cfg = dirname($GLOBALS['safe_dir']) . '/nodewww/dbadmin/mysql/config.inc.php';
		$fp = fopen($phpmyadmin_cfg, 'wb');
		$write_ok = false;

		if ($fp) {
			// 该文件包含 MySQL 账号与 blowfish secret：短写会让 phpMyAdmin 直接
			// 解析失败，原实现只判 fopen 并照常跳转「更新成功」。
			$written = fwrite($fp, $phpmyadmin_config);
			$closed = fclose($fp);
			$write_ok = ($written === strlen($phpmyadmin_config) && $closed);

			if ($write_ok) {
				/* 含 MySQL 账号与 blowfish secret，仅属主可读。 */
				@chmod($phpmyadmin_cfg, 0600);
			}
			else {
				@unlink($phpmyadmin_cfg);
			}
		}

		if (!$write_ok) {
			$GLOBALS['last_error'] = '无法写入 phpMyAdmin 配置（目录权限或磁盘空间不足）';
			header('Location:?c=nodes&a=editForm&e=flushconfig&name=' . $name);
			exit();
		}

		if ($_SESSION['setup_wizard'] == 1) {
			return $this->initForm();
		}

		header('Location:?c=nodes&a=editForm&success=1&name=' . $name);
		exit();
	}

	/**
	 * 初始化服务器
	 * @return Ambigous <string, void, unknown>
	 */
	public function init()
	{
		$this->require_post();
		if (apicall('nodes', 'init', array($_REQUEST['name'], $_REQUEST['config_flag'], $_REQUEST['init_flag'], $_REQUEST['reboot_flag']))) {
			if ($_REQUEST['reboot_flag'] == 1) {
				$msg = '<script>(function(){var f=new FormData();f.append("name","' . htmlspecialchars(isset($_REQUEST['name']) && is_scalar($_REQUEST['name']) ? strval($_REQUEST['name']) : '', ENT_QUOTES, 'UTF-8') . '");f.append("_csrf","' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '");fetch("?c=nodes&a=reboot",{method:"POST",body:f,credentials:"same-origin"}).catch(function(){});})();</script>';
			}

			if ($_SESSION['setup_wizard'] == 1) {
				$_SESSION['setup_wizard'] = 0;
				$this->assign('msg', '设置成功，<a href="?c=product&a=sellForm&product=vhost">点这里现在可以增加网站了</a>.' . $msg);
			}
			else {
				$this->_tpl->assign('msg', '初始化成功,现在可以在新增网站里开通网站了' . $msg);
			}
		}
		else {
			$this->_tpl->assign('msg', '初始化失败');
		}

		return $this->fetch('msg.html');
	}

	/**
	 * 重启kangle
	 */
	public function reboot()
	{
		$this->require_post();
		apicall('nodes', 'reboot', array($_REQUEST['name']));
		header('Cache-Control: no-cache');
		exit();
	}
}

?>