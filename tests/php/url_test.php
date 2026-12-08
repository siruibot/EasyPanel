<?php
/**
 * tests/php/url_test.php —— 远程 URL 安全校验（urlguard）单元测试
 *
 * 零依赖：只 require 被测纯函数库本身，不引入框架 / Smarty / 数据库。
 * 运行：php tests/php/url_test.php   （失败时退出码非 0，供 Makefile / CI 捕获）
 *
 * 为什么需要这层单测：仓库原有测试以静态 grep 断言为主，只能证明「代码里有
 * 校验函数」，抓不到语义回归——例如有人把内网段判断里的 FILTER_FLAG_*
 * 删掉，静态断言仍可能通过。这里直接用真实返回值锁死行为。
 *
 * 用例全部使用 IP 字面量或畸形 URL，不依赖 DNS，离线 / CI 均可稳定运行。
 */

$root = dirname(__DIR__, 2);
require_once $root . '/data/kangle/nodewww/webftp/framework/lib/urlguard.php';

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

/* ── 应拒绝：非 HTTP(S) 协议 / 畸形地址 / 非字符串 ───────────── */
foreach (array(
	'',
	'file:///etc/passwd',
	'ftp://8.8.8.8/x',
	'gopher://8.8.8.8/',
	'//8.8.8.8/x',
	'http://',
	'not a url',
	'8.8.8.8',
) as $u) {
	check('ep_is_public_http_url(' . var_export($u, true) . ') === false',
		ep_is_public_http_url($u), false);
}
check('ep_is_public_http_url(null) === false', ep_is_public_http_url(null), false);
check('ep_is_public_http_url(array()) === false', ep_is_public_http_url(array()), false);

/* ── 应拒绝：user:pass@ 混淆写法 ────────────────────────────── */
check('userinfo 混淆被拒绝', ep_is_public_http_url('http://user:pass@8.8.8.8/'), false);

/* ── 应拒绝：私有 / 保留 / 回环 / 链路本地 / CGNAT / 0.0.0.0 ── */
foreach (array(
	'http://127.0.0.1/',
	'http://127.1.2.3/',
	'http://10.1.2.3/',
	'http://172.16.0.1/',
	'http://172.31.255.254/',
	'http://192.168.1.1/',
	'http://169.254.169.254/latest/meta-data/',
	'http://100.64.0.1/',
	'http://100.127.255.255/',
	'http://0.0.0.0/',
	'http://0.1.2.3/',
	'http://[::1]/',
	'http://[fe80::1]/',
	'http://[fc00::1]/',
	'http://[::ffff:127.0.0.1]/',
	// 内嵌私网 IPv4 的过渡前缀：PHP 过滤器不解析，需由 urlguard 复核。
	'http://[64:ff9b::a00:1]/',
	'http://[64:ff9b::c0a8:101]/',
	'http://[64:ff9b:1::a00:1]/',
	'http://[::7f00:1]/',
	'http://[::a00:1]/',
	'http://[2002:c0a8:101::1]/',
	'http://[2001:0:4136:e378:8000:63bf:7f00:1]/',
) as $u) {
	check('内网/保留地址被拒绝: ' . $u, ep_is_public_http_url($u), false);
}

/* ── 应放行：公网 IP 字面量，http / https / 大小写混合 ───────── */
foreach (array(
	'http://8.8.8.8/',
	'https://1.1.1.1/x',
	'HTTP://8.8.8.8/',
	'https://8.8.4.4:8443/path?q=1',
	'https://[2606:4700:4700::1111]/',
	'http://[2001:4860:4860::8888]/x',
	// 内嵌公网 IPv4 的过渡前缀应放行（只拒绝内嵌私网）。
	'http://[64:ff9b::808:808]/',
	'http://[2002:808:808::1]/',
	'http://[::808:808]/',
) as $u) {
	check('公网地址放行: ' . $u, ep_is_public_http_url($u), true);
}

/* ── 解析结果集校验：A/AAAA 混合时必须全部为公网 ─────────────── */
/* 真实 DNS 无法离线构造「公网 A + 私网 AAAA」的域名，这里直接覆盖被抽出的
 * 纯函数，锁死「任一结果非公网即拒绝」的语义，防止将来又改回「A 为空才查
 * AAAA」。 */
check('解析结果为空被拒绝', ep_url_ips_are_public(array()), false);
check('公网 IPv4 结果放行', ep_url_ips_are_public(array('8.8.8.8')), true);
check('公网 IPv6 结果放行', ep_url_ips_are_public(array('2606:4700:4700::1111')), true);
check('公网 IPv4 + 私网 IPv4 混合被拒绝',
	ep_url_ips_are_public(array('8.8.8.8', '10.0.0.1')), false);
check('公网 IPv4 + 私网 IPv6 混合被拒绝（SSRF 绕过）',
	ep_url_ips_are_public(array('8.8.8.8', 'fc00::1')), false);
check('公网 IPv6 + 回环 IPv6 混合被拒绝',
	ep_url_ips_are_public(array('2606:4700:4700::1111', '::1')), false);
check('CGNAT 地址被拒绝', ep_url_ips_are_public(array('100.64.0.1')), false);
check('0.0.0.0/8 地址被拒绝', ep_url_ips_are_public(array('0.1.2.3')), false);
check('NAT64 内嵌私网 IPv4 被拒绝',
	ep_url_ips_are_public(array('64:ff9b::a00:1')), false);
check('NAT64 内嵌公网 IPv4 放行',
	ep_url_ips_are_public(array('64:ff9b::808:808')), true);
check('6to4 内嵌私网 IPv4 被拒绝',
	ep_url_ips_are_public(array('2002:c0a8:101::1')), false);
check('IPv4-compatible 回环被拒绝',
	ep_url_ips_are_public(array('::7f00:1')), false);
check('本地 NAT64 前缀整体拒绝',
	ep_url_ips_are_public(array('64:ff9b:1::808:808')), false);
check('Teredo 前缀整体拒绝',
	ep_url_ips_are_public(array('2001:0:4136:e378:8000:63bf:3fff:fdd2')), false);

/* ── 汇总 ─────────────────────────────────────────────────── */
printf("\n----------------------------------------------\n");
printf("PHP url_test: PASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
