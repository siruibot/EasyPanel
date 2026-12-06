<?php
function Usage()
{
	exit('Usage: ' . $_SERVER['argv'][0] . " <hour|day>\n");
}

@set_time_limit(0);
/* 先于 runtime.php 拒绝 Web SAPI：不依赖 register_argc_argv / $_REQUEST 语义。 */
if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit('crontab cann\'t run in web model.please run in cli.');
}
$dir = dirname(__FILE__);
define('SYS_ROOT', $dir);
define('APPLICATON_ROOT', '');
include SYS_ROOT . '/runtime.php';
if ($_SERVER['argv'] == null || $_REQUEST != null) {
	exit('crontab cann\'t run in web model.please run in cli.');
}

if ($_SERVER['argc'] != 2) {
	usage();
}

$action = $_SERVER['argv'][1];

if ($action == 'day') {
	// 退出码必须反映调度结果：原实现直接 return，cron / 监控永远看到 0。
	$ret = apicall('crontab', 'runDay');
	exit($ret === false ? 1 : 0);
}

if ($action == 'hour') {
	$ret = apicall('crontab', 'runHour');
	exit($ret === false ? 1 : 0);
}

usage();

?>