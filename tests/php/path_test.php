<?php
/**
 * tests/php/path_test.php —— 路径段安全解析（pathguard）单元测试
 *
 * 零依赖：只 require 被测纯函数库本身，不引入框架 / Smarty / 数据库。
 * 运行：php tests/php/path_test.php   （失败时退出码非 0，供 Makefile / CI 捕获）
 *
 * 覆盖目标（用户明确要求回归保护的名字）：
 *   ..  /  ../  /  ./x  /  a..b  /  ...  /  ..x  /  a/../b  /  a\..\b
 * 以及空串、单段 "."、非字符串输入（null / array）。
 *
 * 为什么需要这层单测：仓库原有测试全是 Shell 脚本，只做静态 grep 断言，
 * 路径段解析这种纯逻辑一旦被后人改回 strpos 子串匹配（老 bug 会误伤
 * ..x / a..b 等合法目录名），静态断言抓不到语义回归。这里直接执行函数，
 * 用真实输入 / 真实返回值锁死行为。
 */

$root = dirname(__DIR__, 2);
require_once $root . '/data/kangle/nodewww/webftp/framework/lib/pathguard.php';
// splitdir() 是 path_segments() 的薄封装；include 它以断言两者行为一致。
// webftp.lib.php 只有类/函数定义、无顶层可执行代码，可独立加载。
require_once $root . '/data/kangle/nodewww/webftp/framework/lib/webftp.lib.php';

$pass = 0;
$fail = 0;

function check($label, $actual, $expected)
{
	global $pass, $fail;
	if ($actual === $expected) {
		$pass++;
		printf("[PASS] %s\n", $label);
	} else {
		$fail++;
		printf("[FAIL] %s\n  expected: %s\n  actual:   %s\n",
			$label,
			var_export($expected, true),
			var_export($actual, true));
	}
}

/* ── path_has_traversal：只按整段精确匹配 '..' ─────────────── */
// 应当判定为穿越（true）
foreach (array('..', '../', '..\\', './..', '/../', 'a/../b', 'a\\..\\b', 'a/b/../../c') as $p) {
	check("path_has_traversal('$p') === true", path_has_traversal($p), true);
}
// 合法目录名 / 输入，绝不误伤（false）
foreach (array('', '.', './x', 'a..b', '...', '..x', 'x..', '..y', 'a/b/c', 'a..b/c', 'a/.../b') as $p) {
	check("path_has_traversal('$p') === false", path_has_traversal($p), false);
}
// 非字符串输入安全返回 false（不抛 TypeError）
check('path_has_traversal(null) === false', path_has_traversal(null), false);
check('path_has_traversal(array()) === false', path_has_traversal(array()), false);

/* ── path_segments：解析段 + 弹 '..'，不误伤合法段 ──────────── */
check("path_segments('')", path_segments(''), array());
check("path_segments('.')", path_segments('.'), array('.'));
check("path_segments('./x')", path_segments('./x'), array('.', 'x'));
check("path_segments('a..b')", path_segments('a..b'), array('a..b'));
check("path_segments('...')", path_segments('...'), array('...'));
check("path_segments('..x')", path_segments('..x'), array('..x'));
check("path_segments('..')", path_segments('..'), array());
check("path_segments('../')", path_segments('../'), array());
check("path_segments('a/../b')", path_segments('a/../b'), array('b'));
check("path_segments('a\\..\\b')", path_segments('a\\..\\b'), array('b'));
check("path_segments('a/b/../c')", path_segments('a/b/../c'), array('a', 'c'));
check("path_segments('a/../../b')", path_segments('a/../../b'), array('b'));
check("path_segments('a//b')", path_segments('a//b'), array('a', 'b'));
// 非字符串输入安全返回空数组
check('path_segments(null)', path_segments(null), array());
check('path_segments(array())', path_segments(array()), array());

/* ── splitdir() 与 path_segments() 行为一致（薄封装不漂移）──── */
foreach (array('', '.', '..', '../', './x', 'a..b', '...', '..x', 'a/../b', 'a\\..\\b', 'a/b/../c') as $p) {
	check("splitdir('$p') === path_segments('$p')", splitdir($p), path_segments($p));
}

/* ── path_is_safe_subpath：可拼进 doc_root 的子路径 ─────────── */
// 合法：空串、首尾斜杠、普通相对目录、含 .. 但不是独立段的名字
foreach (array('', '/', '/wwwroot', 'wwwroot/', 'a/b', 'a/b.c', '.hidden', 'a..b', '..x', '中文/子目录') as $p) {
	check("path_is_safe_subpath('$p') === true", path_is_safe_subpath($p), true);
}
// 非法：穿越段、反斜杠、协议、NUL
foreach (array('..', '../', 'a/../b', 'a\\b', '..\\x', 'http://x/y', "a\0b") as $p) {
	check("path_is_safe_subpath(" . var_export($p, true) . ") === false", path_is_safe_subpath($p), false);
}
check('path_is_safe_subpath(null) === false', path_is_safe_subpath(null), false);
check('path_is_safe_subpath(array()) === false', path_is_safe_subpath(array()), false);

/* ── 汇总 ─────────────────────────────────────────────────── */
printf("\n----------------------------------------------\n");
printf("PHP path_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
