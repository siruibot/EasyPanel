<?php
function verificationSkey()
{
	$r = ep_request_str('r', '', null, false);
	$a = ep_request_str('a', '', null, false);
	$s = ep_request_str('s', '', null, false);

	if ($r === '' || $a === '' || $s === '') {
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

	$urls = $a . strval($skey) . $r;

	/* 恒定时间比较，避免 == 的逐字节短路与 0e 魔术哈希类型混淆。 */
	if (!hash_equals(md5($urls), $s)) {
		return false;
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