<?php
header('Content-Type: text/html; charset=utf-8');
date_default_timezone_set('Asia/Shanghai');
define('APPLICATON_ROOT', dirname(__FILE__));
define('SYS_ROOT', dirname(dirname(__FILE__)) . '/framework');
define('DEFAULT_CONTROL', 'index');
define('ADMIN_PATH', 1);
include SYS_ROOT . '/runtime.php';
$tpl = TPL::singleton();
$tpl->assign('title', getTitle());
/*
 * 管理面板的 MySQL 管理入口固定带 pma_admin=1：
 * phpMyAdmin 侧据此切换为自带 cookie 登录页（管理员输入 MySQL 账号密码），
 * 并清除可能残留的用户面板 SSO 令牌，避免被 signon 模式重定向到 /vhost。
 *
 * 仅当 phpMyAdmin 组件实体存在时才给入口：cdn 模式不装该组件，留下 :3313
 * 死链只会让用户打开空白页。同时改用 ep_request_host() 取 Host，避免直接
 * 使用 $_SERVER['SERVER_NAME'] 受 Host 头影响。
 */
$dbadmin_url = '';

if (ep_phpmyadmin_available()) {
	// 面板可能以 host:3312 访问，HTTP_HOST 带端口；这里必须先剥离，
	// 否则拼出 host:3312:3313 的非法地址。
	$request_host = ep_request_hostname();

	if ($request_host === '') {
		$request_host = 'localhost';
	}

	$dbadmin_url = 'http://' . $request_host . ':3313/?pma_admin=1';
	if (function_exists('is_https') && is_https()) {
		$dbadmin_url = 'https://' . $request_host . ':4413/?pma_admin=1';
	}
}

$tpl->assign('dbadmin_url', $dbadmin_url);
loadSetting($tpl);
startFramework();

?>