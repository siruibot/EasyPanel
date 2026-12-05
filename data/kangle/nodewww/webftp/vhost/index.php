<?php
date_default_timezone_set('Asia/Shanghai');
header('Cache-Control: no-cache, must-revalidate');
define('APPLICATON_ROOT', dirname(__FILE__));
define('SYS_ROOT', dirname(dirname(__FILE__)) . '/framework');
define('VHOST_PATH', 1);
include SYS_ROOT . '/runtime.php';
// 直接使用 dispatch() 而不走 __dispatch_init()，这里需自行兜底默认值与类型，
// 否则缺省 c/a 或传入数组会在 PHP 8 下产生未定义索引告警并导致控制器解析异常。
$c = (isset($_REQUEST['c']) && is_scalar($_REQUEST['c'])) ? strval($_REQUEST['c']) : '';
$a = (isset($_REQUEST['a']) && is_scalar($_REQUEST['a'])) ? strval($_REQUEST['a']) : '';

if ($c == '') {
	$_REQUEST['c'] = $c = 'index';
	$_REQUEST['a'] = $a = 'main';
}

if ($a == '') {
	$a = 'index';
}

$tpl = TPL::singleton();
loadSetting($tpl);
$tpl->assign('geo_supported', apicall('geo', 'isSupported', array()));
$vhost = getRole('vhost');

if ($vhost) {
	$GLOBALS['user'] = $_SESSION['user'][$vhost];

	if ($GLOBALS['user']) {
		$tpl->assign('user', $GLOBALS['user']);
	}
}

header('Content-Type: text/html; charset=utf-8');
$main = dispatch($c, $a);
echo $main;

?>