<?php
date_default_timezone_set('Asia/Shanghai');
header('Cache-Control: no-cache, must-revalidate');
define('APPLICATON_ROOT', dirname(__FILE__));
define('SYS_ROOT', dirname(dirname(__FILE__)) . '/framework');
define('VHOST_PATH', 1);
include SYS_ROOT . '/runtime.php';
// 直接使用 dispatch() 而不走 __dispatch_init()，这里需自行兜底默认值与类型，
// 否则缺省 c/a 或传入数组会在 PHP 8 下产生未定义索引告警并导致控制器解析异常。
$c = ep_request_str('c', '', null, false);
$a = ep_request_str('a', '', null, false);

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

/* common/head.html 侧栏会读取 $user.name / $user.product_name，并以 $vhost 兜底。
 * 会话缺少 user 行或直接深链打开子页面时，这两个变量此前未定义，模板取 null 属性
 * 会在 PHP 8 反复告警。$GLOBALS['user'] 仍保持「有行=数组、无行=null」的既有语义，
 * 只给模板变量补上默认键，避免改变文件管理等依赖 is_array($GLOBALS['user']) 的路径。 */
$GLOBALS['user'] = ($vhost && isset($_SESSION['user'][$vhost]) && is_array($_SESSION['user'][$vhost]))
	? $_SESSION['user'][$vhost] : null;
$tpl_user = is_array($GLOBALS['user']) ? $GLOBALS['user'] : array();
$tpl_user += array('name' => '', 'product_name' => '', 'cdn' => 0);
$tpl->assign('vhost', $vhost);
$tpl->assign('user', $tpl_user);

header('Content-Type: text/html; charset=utf-8');
$main = dispatch($c, $a);
echo $main;

?>