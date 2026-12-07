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

if (!verificationskey()) {
	exit('access denied');
}

class MigrateControl extends control
{
	public function list_vhost()
	{
		$vhs = daocall('vhost', 'listVhost', array());

		if (!is_array($vhs)) {
			exit();
		}

		$vhs_name = '';

		foreach ($vhs as $vh) {
			$vhs_name .= $vh['name'] . ';';
		}

		exit($vhs_name);
	}

	public function migrate_domain()
	{
		exit('ccc.com=>wwwroot');

		if (!$vh = $_REQUEST['vh']) {
			return false;
		}

		$domain = daocall('vhostinfo', 'getDomain', array($vh));

		if (!is_array($domain)) {
			exit();
		}

		$domain_str = '';

		foreach ($domain as $d) {
			$domain_str .= $d['name'] . '=>' . $d['value'] . ';';
		}

		exit($domain_str);
	}

	public function migrate_hello_vh_web()
	{
		$vh = $_REQUEST['vh'];
		$nolog = intval($_REQUEST['nolog']);
		$save_dir = $GLOBALS['safe_dir'] . '../nodewww/webftp/';

		if ($session = apicall('migrate', 'zipVhWeb', array($vh, $save_dir, $nolog))) {
			exit($session);
		}

		exit();
	}

	public function migrate_hello_vh_sql()
	{
		$vh = $_REQUEST['vh'];
		$save_dir = $GLOBALS['safe_dir'] . '../nodewww/webftp/';

		if ($session = apicall('migrate', 'zipVhSql', array($vh, $save_dir))) {
			exit($session);
		}

		exit();
	}
}

?>