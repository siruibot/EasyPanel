<?php
function verificationSkey()
{
	$r = (isset($_REQUEST['r']) && is_scalar($_REQUEST['r'])) ? strval($_REQUEST['r']) : '';
	$a = (isset($_REQUEST['a']) && is_scalar($_REQUEST['a'])) ? strval($_REQUEST['a']) : '';
	$s = (isset($_REQUEST['s']) && is_scalar($_REQUEST['s'])) ? strval($_REQUEST['s']) : '';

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

function whm_dump($ret)
{
	if (is_array($ret)) {
		$str = '';
		foreach ($ret as $k => $v) {
			$str .= '<' . $k . '>' . whm_dump($v) . '</' . $k . ">\n";
		}

		return $str;
	}

	return $ret;
}

function whm_return($status, $ret = null)
{
	$json_mode = (isset($_REQUEST['json']) && is_scalar($_REQUEST['json']) && strval($_REQUEST['json']) === '1')
		|| (isset($_REQUEST['fmt']) && is_scalar($_REQUEST['fmt']) && strval($_REQUEST['fmt']) === 'json');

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

		exit(json_encode($json));
	}

	header('Content-Type: text/xml; charset=utf-8');
	$str = '<?xml version="1.0" encoding="utf-8"?>';
	$whm_call = (isset($_REQUEST['a']) && is_scalar($_REQUEST['a'])) ? strval($_REQUEST['a']) : '';
	$str .= '<' . $whm_call . ' whm_version="1.0">';
	$str .= '<result status=\'' . $status . '\'>';

	if (is_array($ret)) {
		foreach ($ret as $k => $v) {
			if (is_array($v)) {
				foreach ($v as $sv) {
					$str .= '<' . $k . '>' . whm_dump($sv) . '</' . $k . ">\n";
				}
			}
			else {
				$str .= '<' . $k . '>' . $v . '</' . $k . ">\n";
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