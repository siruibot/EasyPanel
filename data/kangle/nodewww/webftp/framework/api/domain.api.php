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

		// 恒定时间比较：`!=` 的逐字节短路会泄露前缀匹配长度，且 0e 魔术哈希在
		// 松散比较下可能被绕过。与 vhost.api.php 的口令校验保持同一口径。
		$stored = isset($domain['passwd']) && is_string($domain['passwd']) ? $domain['passwd'] : '';

		if ($stored === '' || !hash_equals($stored, md5((string) $passwd))) {
			return false;
		}

		return true;
	}

	public function domainAdd($arr)
	{
		// 域名会拼进 zone 文件名与 named.conf，必须拒绝空白/控制字符/引号/斜杠，
		// 否则换行可注入配置指令、斜杠可造成文件路径穿越。
		$arr['name'] = isset($arr['name']) ? $this->validDomainName($arr['name']) : false;

		if ($arr['name'] === false) {
			return false;
		}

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

	/**
	 * 严格校验域名：允许通配符、点、连字符与 IDN 字符，但禁止空白/控制字符、
	 * 引号、反斜杠、斜杠和分号——这些字符会破坏 zone/named.conf 结构或穿越路径。
	 * @return string|false 合法时返回原域名，否则 false
	 */
	private function validDomainName($name)
	{
		if (!is_string($name)) {
			return false;
		}

		$name = trim($name);

		if ($name === '' || strlen($name) > 253) {
			return false;
		}

		if (preg_match('/[\s\x00-\x1F\x7F"\'\\\\\/;]/', $name)) {
			return false;
		}

		return $name;
	}

	public function domainDel($name)
	{
		// checkParam 不会去掉斜杠/换行，domain 含 ../ 时 bind::domainDel 的
		// unlink 会穿越到 zone 目录之外；统一走严格校验。
		$name = $this->validDomainName($name);

		if ($name === false) {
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
		// name 参与 zone 路径/内容，更新前同样做严格校验。
		$name = $this->validDomainName($name);

		if ($name === false) {
			return false;
		}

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