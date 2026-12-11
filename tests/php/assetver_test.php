<?php
/**
 * tests/php/assetver_test.php —— 静态资源版本号纯函数测试
 *
 * 版本号只需保证「任一资源更新 → 版本变化」，同时不被非资源文件
 * （模板、日志）干扰，否则每次请求都会换 URL、缓存完全失效。
 */

$root = dirname(__DIR__, 2);
require_once $root . '/data/kangle/nodewww/webftp/framework/lib/assetver.php';

$pass = 0;
$fail = 0;

function av_check($label, $actual, $expected)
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

$tmp = sys_get_temp_dir() . '/np-assetver-' . getmypid();
@mkdir($tmp . '/a', 0777, true);
@mkdir($tmp . '/b', 0777, true);

file_put_contents($tmp . '/a/one.js', 'x');
file_put_contents($tmp . '/a/two.css', 'x');
file_put_contents($tmp . '/a/readme.txt', 'x');
file_put_contents($tmp . '/b/three.js', 'x');

touch($tmp . '/a/one.js', 1000);
touch($tmp . '/a/two.css', 3000);
touch($tmp . '/a/readme.txt', 9000);
touch($tmp . '/b/three.js', 2000);

av_check('取目录内 js/css 的最大 mtime', ep_asset_version(array($tmp . '/a')), 3000);
av_check('跨目录取最大值', ep_asset_version(array($tmp . '/a', $tmp . '/b')), 3000);
av_check('非 js/css 文件不参与', ep_asset_version(array($tmp . '/a', $tmp . '/b')), 3000);

touch($tmp . '/a/two.css', 100);
av_check('资源变旧后按当前最大值计算', ep_asset_version(array($tmp . '/a')), 1000);

av_check('不存在的目录被忽略', ep_asset_version(array($tmp . '/nope')), 0);
av_check('空输入返回 0', ep_asset_version(array()), 0);

file_put_contents($tmp . '/extra.js', 'x');
touch($tmp . '/extra.js', 5000);
av_check('显式文件参与版本计算', ep_asset_version(array(), array($tmp . '/extra.js')), 5000);
av_check('缺失的显式文件被忽略', ep_asset_version(array(), array($tmp . '/missing.js')), 0);
av_check('非字符串输入被忽略', ep_asset_version(array(null, 123), array(null)), 0);

/* 目录名里带 .js 但不是文件时不应改变版本（同名目录常见于源码树） */
@mkdir($tmp . '/a/weird.js', 0777, true);
av_check('同名目录不被当作文件读取', ep_asset_version(array($tmp . '/a')), 1000);

@rmdir($tmp . '/a/weird.js');
array_map('unlink', glob($tmp . '/a/*'));
array_map('unlink', glob($tmp . '/b/*'));
unlink($tmp . '/extra.js');
@rmdir($tmp . '/a');
@rmdir($tmp . '/b');
@rmdir($tmp);

printf("\nPASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
