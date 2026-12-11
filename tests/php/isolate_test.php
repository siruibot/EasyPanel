<?php
/**
 * tests/php/isolate_test.php —— 额外 PHP-FPM 请求级隔离纯函数测试
 *
 * 直接加载 php-fpm/np-isolate.php 会执行其顶层 SAPI 判断；CLI 下不会设置
 * open_basedir，因此可安全 require，只调用 np_isolate_site_root()。
 *
 * 运行：php tests/php/isolate_test.php（失败退出非 0）
 */

$root = dirname(__DIR__, 2);
require_once $root . '/php-fpm/np-isolate.php';

$pass = 0;
$fail = 0;

function iso_check($label, $actual, $expected)
{
	global $pass, $fail;
	if ($actual === $expected) {
		$pass++;
		printf("[PASS] %s\n", $label);
	} else {
		$fail++;
		printf("[FAIL] %s\n  expected: %s\n  actual:   %s\n",
			$label, var_export($expected, true), var_export($actual, true));
	}
}

/* 标准站点根：/home/ftp/<首字母>/<站点>[/wwwroot] */
iso_check('wwwroot 还原到站点根', np_isolate_site_root('/home/ftp/e/example.com/wwwroot'), '/home/ftp/e/example.com');
iso_check('子目录仍限制在站点根', np_isolate_site_root('/home/ftp/e/example.com/wwwroot/sub'), '/home/ftp/e/example.com');
iso_check('缺少 wwwroot 也能识别', np_isolate_site_root('/home/ftp/e/example.com'), '/home/ftp/e/example.com');
iso_check('深层路径不越界', np_isolate_site_root('/home/ftp/e/example.com/wwwroot/a/b/c'), '/home/ftp/e/example.com');

/* 非默认 doc_root 前缀：只在结尾去掉 wwwroot，绝不向上多退 */
iso_check('自定义前缀去 wwwroot', np_isolate_site_root('/data/www/example.com/wwwroot'), '/data/www/example.com');
iso_check('自定义前缀无 wwwroot 原样返回', np_isolate_site_root('/data/www/example.com'), '/data/www/example.com');

/* 异常输入：宁可不启用，也不能设错 basedir 导致整站 500 或放宽到全局 */
iso_check('空串不限制', np_isolate_site_root(''), '');
iso_check('相对路径不限制', np_isolate_site_root('home/ftp/e/example.com'), '');
iso_check('FTP 根不限制', np_isolate_site_root('/home/ftp'), '');
iso_check('首字母层不限制', np_isolate_site_root('/home/ftp/e'), '');
iso_check('穿越段拒绝', np_isolate_site_root('/home/ftp/e/../other.com/wwwroot'), '');
iso_check('冒号拒绝（ini 多值分隔符）', np_isolate_site_root("/home/ftp/e/a.com/wwwroot:/etc"), '');
iso_check('换行拒绝', np_isolate_site_root("/home/ftp/e/a.com/wwwroot\n"), '');
iso_check('NUL 拒绝', np_isolate_site_root("/home/ftp/e/a.com/wwwroot\0"), '');
iso_check('数组输入不报错', np_isolate_site_root(array('/home/ftp/e/a.com')), '');

printf("\nPASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
