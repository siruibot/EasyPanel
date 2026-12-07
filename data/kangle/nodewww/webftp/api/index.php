<?php
function verificationSkey()
{
	$r = (isset($_REQUEST['r']) && is_scalar($_REQUEST['r'])) ? strval($_REQUEST['r']) : '';
	$a = (isset($_REQUEST['a']) && is_scalar($_REQUEST['a'])) ? strval($_REQUEST['a']) : '';
	$s = (isset($_REQUEST['s']) && is_scalar($_REQUEST['s'])) ? strval($_REQUEST['s']) : '';

	if ($r === '' || $a === '' || $s === '') {
		return false;
	}

	$skey = daocall('setting', 'get', array('skey'));

	if (!is_scalar($skey) || strval($skey) === '') {
		return false;
	}

	$urls = $a . strval($skey) . $r;

	/* 恒定时间比较，避免 == 的逐字节短路与 0e 魔术哈希类型混淆。 */
	return hash_equals(md5($urls), $s);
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
	if ($_REQUEST['json'] == 1 || $_REQUEST['fmt'] == 'json') {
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
	$whm_call = $_REQUEST['a'];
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