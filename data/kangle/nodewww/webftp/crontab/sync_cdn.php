<?php
/* 与 framework/crontab.php 一致：先按 SAPI 拒绝 Web，再保留历史 argv 兜底，
 * 不依赖 register_argc_argv / $_REQUEST 的具体取值。 */
if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit('crontab cann\'t run in web model.please run in cli.');
}

if ($_SERVER['argv'] == null || $_REQUEST != null) {
	exit('crontab cann\'t run in web model.please run in cli.');
}

date_default_timezone_set('Asia/Shanghai');
define('APPLICATON_ROOT', dirname(__FILE__));
define('SYS_ROOT', dirname(dirname(__FILE__)) . '/framework');
define('DEFAULT_CONTROL', 'index');
include SYS_ROOT . '/runtime.php';

if ($_SERVER['argc'] < 2) {
	exit('Usage: sync_cdn.php host [host...]');
}

/* 历史用法写作 host [filename]，但 cdn.api::sync() 只接收 host，
 * 落盘文件名由 host 自身推导（<name>.xml，URL 形式固定 cdn.xml）。
 * 旧实现把第二个参数（filename）也当作主机同步，同时 $filename 从未被使用，
 * 结果 `sync_cdn.php 1.2.3.4 cdn.xml` 会去同步一个名为 cdn.xml 的节点。
 * 这里统一按「一个或多个主机」处理，并对失败聚合退出码，供 cron 判读。 */
$ok = true;
$i = 1;

while ($i < $_SERVER['argc']) {
	$host = trim(strval($_SERVER['argv'][$i]));
	++$i;

	if ($host === '') {
		continue;
	}

	if (!apicall('cdn', 'sync', array($host))) {
		$ok = false;
		fwrite(STDERR, 'sync failed: ' . $host . "\n");
	}
}

apicall('vhost', 'noticeChange', array('localhost', false));

exit($ok ? 0 : 1);

?>