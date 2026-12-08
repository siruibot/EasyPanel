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
		if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
			return false;
		}

		/* IPv6 没有 ip2long 表示，私有/保留/链路本地已由上面的 FILTER_FLAG_*
		 * 覆盖，直接放行；下面的 100.64/10、0.0.0.0/8 只针对 IPv4。 */
		if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
			continue;
		}

		$long = ip2long($ip);

		if ($long === false) {
			return false;
		}

		// 100.64.0.0/10（运营商级 NAT）与 0.0.0.0/8 不在 PHP 的私有/保留段判定内。
		if (($long & 0xFFC00000) === 0x64400000 || ($long & 0xFF000000) === 0) {
			return false;
		}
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
