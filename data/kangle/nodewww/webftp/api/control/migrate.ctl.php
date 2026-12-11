<?php
/* verificationSkey() 已在 api/index.php 入口（dispatch 之前）统一执行：
 * 本文件能被执行，前提就是入口验签已通过。此处不要再调用一次——
 * ep_api_nonce_consume() 在同一请求内用 static 记录已消费的 nonce，
 * 二次验签必然被判为重放并 exit('access denied')，迁移 API 全部失效。
 * （原先还整段复制过该函数，会触发 Cannot redeclare，已删除。） */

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