<?php
/**
 * 远程 URL 安全校验（urlguard）
 *
 * 无外部依赖的纯函数库，专供 PHP 单元测试直接覆盖（tests/php/url_test.php）。
 * 面板把站点下载、应用安装等地址转发给节点执行真实网络请求，若不收敛协议与
 * 目标网段，站点用户可借 `file://` 读取节点本地文件，或访问 127.0.0.1、
 * 169.254.169.254 等内部服务（SSRF）。此处统一判定「是否允许发起请求」。
 */

/**
 * 判定一组解析结果是否全部为公网地址（纯函数，供离线单测直接覆盖）。
 *
 * 为什么单独抽出来：原实现只在 A 记录为空时才查 AAAA。若域名同时有公网 A
 * 记录与私网 AAAA 记录（如 10.0.0.1 的 IPv6 映射或内网服务），校验只看到
 * 公网 A 就放行；而 curl 默认优先使用 AAAA，实际连接会落到内网，构成 SSRF
 * 绕过。这里要求「所有」解析结果都是公网才允许，调用方负责把 A 与 AAAA
 * 一并收集进来。
 *
 * @param array $ips 解析出的 IP 列表（IPv4 / IPv6 混合）
 * @return bool
 */
function ep_url_ips_are_public(array $ips)
{
	if (count($ips) === 0) {
		return false;
	}

	foreach ($ips as $ip) {
		if (!ep_ip_is_public($ip)) {
			return false;
		}
	}

	return true;
}

/**
 * 单个 IP 是否公网（IPv4 / IPv6 统一判定，纯函数）。
 *
 * PHP 的 FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE 只看 IPv6 字面量本身，
 * 不会解析「内嵌 IPv4」的过渡前缀。实测 `[64:ff9b::a00:1]`（NAT64 →
 * 10.0.0.1）、`[::7f00:1]`（IPv4-compatible → 127.0.0.1）、
 * `[2002:c0a8:101::1]`（6to4 → 192.168.1.1）都会被放行，构成 SSRF 绕过。
 * 这里先做前缀过滤，再把内嵌的 IPv4 解出来按 IPv4 规则复核。
 *
 * @param mixed $ip
 * @return bool
 */
function ep_ip_is_public($ip)
{
	if (!is_string($ip) || $ip === '') {
		return false;
	}

	if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
		return false;
	}

	$bin = @inet_pton($ip);

	if ($bin === false) {
		return false;
	}

	if (strlen($bin) === 4) {
		return ep_ipv4_bin_is_public($bin);
	}

	if (strlen($bin) !== 16) {
		return false;
	}

	$embedded = ep_ipv6_embedded_ipv4($bin);

	// false = 不含内嵌 IPv4，普通公网 IPv6；null = 无法安全解码，直接拒绝。
	if ($embedded === false) {
		return true;
	}

	if ($embedded === null) {
		return false;
	}

	return ep_ipv4_bin_is_public($embedded);
}

/**
 * 解出 IPv6 地址中内嵌的 IPv4（4 字节二进制）。
 *
 * @param string $bin inet_pton 的 16 字节结果
 * @return string|false|null 4 字节 = 内嵌 IPv4；false = 无内嵌；null = 无法解码应拒绝
 */
function ep_ipv6_embedded_ipv4($bin)
{
	if (!is_string($bin) || strlen($bin) !== 16) {
		return false;
	}

	// ::ffff:0:0/96（IPv4-mapped）
	if (substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
		return substr($bin, 12, 4);
	}

	// 64:ff9b::/96（NAT64 well-known prefix）
	if (substr($bin, 0, 12) === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
		return substr($bin, 12, 4);
	}

	// 64:ff9b:1::/48（RFC 8215 本地 NAT64）：IPv4 位不固定，无法安全解码。
	if (substr($bin, 0, 6) === "\x00\x64\xff\x9b\x00\x01") {
		return null;
	}

	// ::/96（IPv4-compatible，已废弃）：低 32 位即 IPv4。
	if (substr($bin, 0, 12) === str_repeat("\0", 12)) {
		return substr($bin, 12, 4);
	}

	// 2002::/16（6to4）：第 3-6 字节为 IPv4。
	if (substr($bin, 0, 2) === "\x20\x02") {
		return substr($bin, 2, 4);
	}

	// 2001:0::/32（Teredo）：内嵌地址需异或解码且实际已废弃，整体拒绝。
	if (substr($bin, 0, 4) === "\x20\x01\x00\x00") {
		return null;
	}

	return false;
}

/**
 * 4 字节二进制 IPv4 是否公网。
 *
 * @param mixed $bin
 * @return bool
 */
function ep_ipv4_bin_is_public($bin)
{
	if (!is_string($bin) || strlen($bin) !== 4) {
		return false;
	}

	$ip = @inet_ntop($bin);

	if ($ip === false) {
		return false;
	}

	if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
		return false;
	}

	$long = ip2long($ip);

	if ($long === false) {
		return false;
	}

	// 100.64.0.0/10（运营商级 NAT）与 0.0.0.0/8 不在 PHP 的私有/保留段判定内。
	if (($long & 0xFFC00000) === 0x64400000 || ($long & 0xFF000000) === 0) {
		return false;
	}

	return true;
}

/**
 * 是否为可安全请求的公网 HTTP(S) 地址。
 *
 * 规则：仅 http/https；拒绝 `user:pass@host` 混淆写法；主机必须是公网 IP 或
 * 能解析出公网 IP；拒绝私有 / 保留 / 回环 / 链路本地 / 100.64.0.0/10（运营商
 * 级 NAT）/ 0.0.0.0/8 网段。
 *
 * 注意：本函数只做「发起前」校验，不防 DNS 重绑定与目标站点的重定向；对不可信
 * 来源仍应在节点侧限制协议与出口网络。
 *
 * @param mixed $url
 * @return bool
 */
function ep_is_public_http_url($url)
{
	if (!is_string($url) || $url === '') {
		return false;
	}

	$parts = @parse_url($url);

	if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
		return false;
	}

	if (!in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
		return false;
	}

	// user:pass@host 常用于混淆真实主机，下载场景无此需求。
	if (isset($parts['user']) || isset($parts['pass'])) {
		return false;
	}

	$host = $parts['host'];

	/* parse_url 对 IPv6 字面量保留方括号（https://[2001:db8::1]/ 的 host
	 * 是 "[2001:db8::1]"），直接交给 filter_var 会判为非法，导致所有 IPv6
	 * 公网地址被静默拒绝。先去掉方括号再按 IP 校验。 */
	if (strlen($host) > 2 && $host[0] === '[' && substr($host, -1) === ']') {
		$host = substr($host, 1, -1);
	}

	$ips = array();

	if (filter_var($host, FILTER_VALIDATE_IP)) {
		$ips[] = $host;
	}
	else {
		$resolved = @gethostbynamel($host);

		if (is_array($resolved)) {
			$ips = $resolved;
		}

		/* 必须无条件同时查 AAAA：只查 A 会漏掉「公网 A + 私网 AAAA」的
		 * 混合解析，而 curl 优先走 AAAA，等于放行了一次内网访问。 */
		if (function_exists('dns_get_record')) {
			$aaaa = @dns_get_record($host, DNS_AAAA);

			if (is_array($aaaa)) {
				foreach ($aaaa as $record) {
					if (is_array($record) && isset($record['ipv6']) && $record['ipv6'] !== '') {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}
	}

	$ips = array_values(array_unique($ips));

	return ep_url_ips_are_public($ips);
}
