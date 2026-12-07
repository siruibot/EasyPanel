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

	$ips = array();

	if (filter_var($parts['host'], FILTER_VALIDATE_IP)) {
		$ips[] = $parts['host'];
	}
	else {
		$resolved = @gethostbynamel($parts['host']);

		if (is_array($resolved)) {
			$ips = $resolved;
		}
	}

	if (empty($ips)) {
		return false;
	}

	foreach ($ips as $ip) {
		if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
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
	}

	return true;
}
