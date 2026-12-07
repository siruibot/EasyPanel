<?php
/* verificationSkey() 已在 api/index.php 入口定义并执行过一次校验。
 * 这里原先整段复制了一份，dispatch 加载本文件时会触发
 * "Cannot redeclare verificationSkey()"，使迁移 API 直接 fatal；
 * 删除重复定义，仅保留兜底校验。 */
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

		$vh = ep_request_str('vh');

		if ($vh === '') {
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
		$vh = ep_request_str('vh');
		$nolog = intval(ep_request_str('nolog'));
		$save_dir = $GLOBALS['safe_dir'] . '../nodewww/webftp/';

		if ($session = apicall('migrate', 'zipVhWeb', array($vh, $save_dir, $nolog))) {
			exit($session);
		}

		exit();
	}

	public function migrate_hello_vh_sql()
	{
		$vh = ep_request_str('vh');
		$save_dir = $GLOBALS['safe_dir'] . '../nodewww/webftp/';

		if ($session = apicall('migrate', 'zipVhSql', array($vh, $save_dir))) {
			exit($session);
		}

		exit();
	}
}

?>