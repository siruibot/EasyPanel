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