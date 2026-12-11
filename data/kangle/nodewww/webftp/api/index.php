<?php
/**
 * 把 application/json 请求体并入 $_REQUEST。
 *
 * 必须在 v2 验签之前调用：v2 的签名负载来自 $_REQUEST 中的业务参数，
 * 若先验签、后由控制器（如 cert.ctl::mergeJsonBody）把正文并入，正文参数
 * 就不参与 HMAC，攻击者截获一条明文 HTTP 请求后改正文即可绕过签名
 * （原样改查询串会被 HMAC 拦下，但正文当时完全不受保护）。
 *
 * 合并语义与 cert.ctl::mergeJsonBody 保持一致：标量转字符串，数组编码为
 * JSON 字符串；保留键（a/c/r/s/s2/json/fmt/PHPSESSID）与下划线开头的键
 * 一律不允许由正文覆盖，防止正文改写签名要素。
 *
 * @param bool $had_body 出参：请求是否携带 JSON 正文
 * @return bool false = 正文超限或不是合法 JSON 对象（调用方应直接拒绝）
 */
function ep_api_merge_json_body(&$had_body)
{
	$had_body = false;
	$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(strval($_SERVER['REQUEST_METHOD'])) : '';

	if (!in_array($method, array('POST', 'PUT', 'PATCH', 'DELETE'), true)) {
		return true;
	}

	$ctype = isset($_SERVER['CONTENT_TYPE'])
		? strval($_SERVER['CONTENT_TYPE'])
		: (isset($_SERVER['HTTP_CONTENT_TYPE']) ? strval($_SERVER['HTTP_CONTENT_TYPE']) : '');

	if (stripos($ctype, 'application/json') === false) {
		return true;
	}

	$raw = @file_get_contents('php://input');

	if ($raw === false || $raw === '') {
		return true;
	}

	$had_body = true;
	// 标记正文已由入口统一并入，控制器不得再二次合并（避免绕过验签时序）。
	$GLOBALS['ep_api_json_body_merged'] = true;

	if (strlen($raw) > 2097152) {
		return false;
	}

	$body = json_decode($raw, true);

	// 声明了 JSON 却无法解析：不能当成空正文放行，否则可借畸形内容绕过。
	if (!is_array($body)) {
		return false;
	}

	$reserved = array('a', 'c', 'r', 's', 's2', 'json', 'fmt', 'phpsessid');

	foreach ($body as $k => $v) {
		if (!is_string($k) || $k === '' || substr($k, 0, 1) === '_') {
			continue;
		}

		if (in_array(strtolower($k), $reserved, true)) {
			continue;
		}

		if (is_scalar($v)) {
			$_REQUEST[$k] = strval($v);
		}
		else if (is_array($v)) {
			$_REQUEST[$k] = json_encode($v);
		}
	}

	return true;
}

function verificationSkey()
{
	$had_body = false;

	if (!ep_api_merge_json_body($had_body)) {
		return false;
	}

	$r = ep_request_str('r', '', null, false);
	$a = ep_request_str('a', '', null, false);
	$s = ep_request_str('s', '', null, false);
	$s2 = ep_request_str('s2', '', null, false);
	$c = ep_request_str('c', '', null, false);

	// 与客户端 buildEpanelUrl() 的默认值保持一致。
	if ($c === '') {
		$c = 'whm';
	}

	if ($r === '' || $a === '' || ($s === '' && $s2 === '')) {
		return false;
	}

	// 可选的 HTTPS 强制：部署 TLS 后通过 EP_API_REQUIRE_HTTPS=1 打开。
	if (function_exists('ep_api_https_required') && ep_api_https_required() && !ep_api_is_https()) {
		return false;
	}

	/* 防重放：请求 ID（r）必须是「10 位 Unix 时间戳 + 随机串」。
	 * 时间戳参与签名，攻击者无法改写；窗口外的重放直接拒绝。 */
	if (!preg_match('/^([0-9]{10})([A-Za-z0-9]{6,64})$/', $r, $m)) {
		return false;
	}

	$ts = intval($m[1]);

	if (abs(time() - $ts) > 300) {
		return false;
	}

	$skey = daocall('setting', 'get', array('skey'));

	if (!is_scalar($skey) || strval($skey) === '') {
		return false;
	}

	if ($s2 !== '') {
		/* v2：HMAC-SHA256 覆盖方法 / 控制器 / 动作 / 请求 ID / 全部业务参数，
		 * 截获后改 c、改参数都会导致签名失效。 */
		$params = array();

		foreach ($_REQUEST as $k => $v) {
			if (in_array($k, array('a', 'c', 'r', 's', 's2'), true)) {
				continue;
			}

			if (!is_scalar($v)) {
				return false;
			}

			$params[$k] = strval($v);
		}

		$method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(strval($_SERVER['REQUEST_METHOD'])) : 'POST';
		$expect = ep_api_sig2($skey, $a, $c, $r, $method, $params);

		if ($expect === '' || !hash_equals($expect, $s2)) {
			return false;
		}
	}
	else {
		/* v1 仅作为滚动升级兼容窗口：默认拒绝。先升级主控再升级节点时，
		 * 新主控会同时发送 v1 + v2，旧节点仍可用 v1 校验。 */
		if (!ep_api_legacy_sig_allowed()) {
			return false;
		}

		/* v1 只签 a+skey+r，无法覆盖业务参数。若请求携带 JSON 正文，
		 * 正文参数就完全不受签名保护，必须 fail-closed 拒绝；v1 客户端
		 * 应改用查询串/form 表单（这两者同样不被 v1 覆盖，但兼容窗口仅
		 * 用于节点滚动升级，节点通道本来就不发 JSON 正文）。 */
		if ($had_body) {
			return false;
		}

		$urls = $a . strval($skey) . $r;

		/* 恒定时间比较，避免 == 的逐字节短路与 0e 魔术哈希类型混淆。 */
		if (!hash_equals(md5($urls), $s)) {
			return false;
		}
	}

	// 同一请求 ID 在窗口内只能成功一次，挡掉「截获后原样重发」。
	if (function_exists('ep_api_nonce_consume') && ep_api_nonce_consume($r, 600)) {
		return false;
	}

	return true;
}

/**
 * XML 文本转义。
 *
 * 节点 API 的返回值来自站点名、域名、错误消息、重写规则等，可能含 & < > 等
 * 字符；直接拼进 XML 会让主节点的 SimpleXMLElement 解析失败，整次同步中断。
 * ENT_SUBSTITUTE 保证非法 UTF-8 字节被替换而不是让整段内容变成空串。
 *
 * @param mixed $v
 * @return string
 */
function whm_xml_escape($v)
{
	if (!is_scalar($v)) {
		return '';
	}

	return htmlspecialchars(strval($v), ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * 合法 XML 标签名；非法或数字键回退为 item（`<0>` 这类标签无法被解析）。
 *
 * @param mixed $k
 * @return string
 */
function whm_xml_tag($k)
{
	$k = is_string($k) ? $k : '';

	return preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $k) ? $k : 'item';
}

function whm_dump($ret)
{
	if (is_array($ret)) {
		$str = '';
		foreach ($ret as $k => $v) {
			$tag = whm_xml_tag($k);
			$str .= '<' . $tag . '>' . whm_dump($v) . '</' . $tag . ">\n";
		}

		return $str;
	}

	return whm_xml_escape($ret);
}

/**
 * 输出 WHM 响应（JSON/XML）并以 exit() 终止请求，永不返回调用方。
 *
 * @return never
 */
function whm_return($status, $ret = null)
{
	$json_mode = ep_request_str('json') === '1' || ep_request_str('fmt') === 'json';

	if ($json_mode) {
		$json['result'] = $status;

		if ($ret) {
			if (is_array($ret)) {
				foreach ($ret as $k => $v) {
					$json[$k] = $v;
				}
			}
			else {
				$json['msg'] = $ret;
			}
		}

		$out = json_encode($json, defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0);

		/* 站点名/错误消息可能含非法 UTF-8：json_encode 返回 false 时 exit(false)
		 * 会输出空响应，主节点无法解析。退化为只带状态码的最小 JSON。 */
		if ($out === false) {
			$out = json_encode(array('result' => intval($status)));
		}

		exit($out);
	}

	header('Content-Type: text/xml; charset=utf-8');
	$str = '<?xml version="1.0" encoding="utf-8"?>';
	$whm_call = whm_xml_tag(ep_request_str('a', '', null, false));
	$str .= '<' . $whm_call . ' whm_version="1.0">';
	$str .= '<result status=\'' . intval($status) . '\'>';

	if (is_array($ret)) {
		foreach ($ret as $k => $v) {
			$tag = whm_xml_tag($k);

			if (is_array($v)) {
				foreach ($v as $sv) {
					$str .= '<' . $tag . '>' . whm_dump($sv) . '</' . $tag . ">\n";
				}
			}
			else {
				$str .= '<' . $tag . '>' . whm_xml_escape($v) . '</' . $tag . ">\n";
			}
		}
	}

	$str .= '</result>';
	$str .= '</' . $whm_call . '>';
	exit($str);
}

date_default_timezone_set('Asia/Shanghai');
define('APPLICATON_ROOT', dirname(__FILE__));
define('SYS_ROOT', dirname(dirname(__FILE__)) . '/framework');
define('DEFAULT_CONTROL', 'index');
define('API_PATH', 1);
include SYS_ROOT . '/runtime.php';

if (!verificationskey()) {
	whm_return(403, '权限错误,请检查通信安全码是否正确');
	exit();
}

$tpl = TPL::singleton();
$tpl->assign('title', getTitle());
startFramework();

?>