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
	return apicall('crontab', 'runDay');
}

if ($action == 'hour') {
	return apicall('crontab', 'runHour');
}

usage();

?>