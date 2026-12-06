<?php
class DomainAPI extends API
{
	public function checkPasswd($name, $passwd)
	{
		$arr['name'] = $name;
		$domain = daocall('domains', 'getDomain', array($arr));

		if (!$domain) {
			return false;
		}

		if ($domain['passwd'] != md5($passwd)) {
			return false;
		}

		return true;
	}

	public function domainAdd($arr)
	{
		// 原实现忽略数据库写入结果：插入失败仍写 zone 并返回成功，面板里看不到
		// 该域名但 DNS 已存在区域，之后无从管理。
		if (!daocall('domains', 'domainAdd', array($arr))) {
			return false;
		}

		if (!apicall('bind', 'domainAdd', array($arr['name']))) {
			// 区域文件失败时回滚数据库记录，避免面板出现一个永远不解析的域名。
			daocall('domains', 'domainDel', array($arr['name']));
			return false;
		}

		return true;
	}

	public function domainDel($name)
	{
		$name = apicall('checkparam', 'checkParam', array($name));

		if (!$name) {
			return false;
		}

		if (daocall('domains', 'domainDel', array($name))) {
			$arr['domain'] = $name;
			daocall('records', 'recordDel', array($arr));
			return apicall('bind', 'domainDel', array($name));
		}

		return false;
	}

	public function domainUpdate($name, $arr)
	{
		// 原实现忽略数据库更新结果，写库失败仍按旧数据重写 zone 并返回成功，
		// 界面显示已保存但配置实际未变。
		if (!daocall('domains', 'domainUpdate', array($name, $arr))) {
			return false;
		}

		return apicall('bind', 'writeZoneFile', array($name));
	}

	public function changePasswd($domain, $passwd)
	{
		$arr['passwd'] = $passwd;
		return daocall('domains', 'domainUpdate', array($domain, $arr));
	}
}

?>