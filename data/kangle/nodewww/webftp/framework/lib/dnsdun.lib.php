<?php
/**
 * DNSDUN 记录 API 客户端。
 *
 * 加固点：
 *   - 默认 HTTPS(443)，并依赖 Curl 的证书校验；
 *   - 所有请求参数走 http_build_query，避免子域名/记录值里的 & = 破坏请求；
 *   - 统一状态码解析，异常响应返回 false 并带明确错误；
 *   - 保持 addRecord/delRecord/updateRecord/test 的既有签名与返回语义。
 */
class Dnsdun
{
	private $domain;
	private $domainkey;
	private $host;
	private $port;
	private $obj;
	private $http;
	private $apidir;

	public function __construct($domain, $domainkey)
	{
		load_lib('pub:curl');
		$this->domain = $domain;
		$this->domainkey = $domainkey;

		if (!defined('DNSDUN_DOMAIN')) {
			define('DNSDUN_DOMAIN', 'api.dnsdun.com');
		}

		if (!defined('DNSDUN_PORT')) {
			define('DNSDUN_PORT', 443);
		}

		if (!defined('DNSDUN_HTTP')) {
			define('DNSDUN_HTTP', 'https://');
		}

		if (!defined('DNSDUN_APIDIR')) {
			define('DNSDUN_APIDIR', '/');
		}

		$this->http = DNSDUN_HTTP;
		$this->apidir = DNSDUN_APIDIR;
		$this->port = DNSDUN_PORT;
		$this->host = DNSDUN_DOMAIN;
	}

	/**
	 * DNSDUN 成功状态码固定返回字符串 '1'，这里兼容数值 1。
	 */
	private function is_ok($ret)
	{
		return is_array($ret) && isset($ret['status']) && isset($ret['status']['code'])
			&& strval($ret['status']['code']) === '1';
	}

	private function get_list()
	{
		$obj = new Curl($this->getInterface('list'), $this->port);

		if (!$obj->init()) {
			setLastError('DNSDUN init failed: ' . $obj->getError());
			return false;
		}

		$param = http_build_query(array(
			'domain' => $this->domain,
			'domain_key' => $this->domainkey,
			'offset' => 0,
			'length' => 9999,
		));
		$obj->addParam(CURLOPT_POSTFIELDS, $param);
		$ret = $obj->call();

		if ($this->is_ok($ret)) {
			return isset($ret['records']) && is_array($ret['records']) ? $ret['records'] : array();
		}

		$msg = is_array($ret) && isset($ret['status']['message']) ? $ret['status']['message'] : '';
		setLastError(trim($msg . ' ' . $obj->getError()));
		return false;
	}

	public function ifset($name, $value, $type = 'A')
	{
		$rows = $this->get_list();

		if ($rows === false) {
			return false;
		}

		foreach ($rows as $row) {
			if (isset($row['name'], $row['value'], $row['type'])
				&& $row['name'] == $name && $row['value'] == $value && $row['type'] == $type) {
				return true;
			}
		}

		return false;
	}

	public function addRecord($name, $value, $view = '默认', $type = 'A', $ttl = 600)
	{
		if ($this->ifset($name, $value, $type)) {
			return true;
		}

		$obj = new Curl($this->getInterface('add'), $this->port);

		if (!$obj->init()) {
			setLastError('DNSDUN init failed: ' . $obj->getError());
			return false;
		}

		$param = http_build_query(array(
			'domain' => $this->domain,
			'domain_key' => $this->domainkey,
			'sub_domain' => $name,
			'record_type' => $type,
			'value' => $value,
			'record_line' => $view,
			'ttl' => intval($ttl),
		));
		$obj->addParam(CURLOPT_POSTFIELDS, $param);
		$ret = $obj->call();

		if ($this->is_ok($ret)) {
			return isset($ret['record']['id']) ? $ret['record']['id'] : true;
		}

		$msg = is_array($ret) && isset($ret['status']['message']) ? $ret['status']['message'] : '';
		setLastError(trim($msg . ' ' . $obj->getError()));
		return false;
	}

	private function getInterface($a, $c = 'record')
	{
		return $this->http . $this->host . $this->apidir . 'index.php?c=' . rawurlencode($c) . '&a=' . rawurlencode($a);
	}

	public function delRecord($recordid)
	{
		$obj = new Curl($this->getInterface('del'), $this->port);

		if (!$obj->init()) {
			setLastError('DNSDUN init failed: ' . $obj->getError());
			return false;
		}

		$param = http_build_query(array(
			'domain' => $this->domain,
			'domain_key' => $this->domainkey,
			'record_id' => $recordid,
		));
		$obj->addParam(CURLOPT_POSTFIELDS, $param);
		$ret = $obj->call();

		if ($this->is_ok($ret)) {
			return isset($ret['record']['id']) ? $ret['record']['id'] : true;
		}

		$msg = is_array($ret) && isset($ret['status']['message']) ? $ret['status']['message'] : '';
		setLastError(trim($msg . ' ' . $obj->getError()));
		return false;
	}

	public function test()
	{
		$obj = new Curl($this->getInterface('test'), $this->port);

		if (!$obj->init()) {
			setLastError('DNSDUN init failed: ' . $obj->getError());
			return false;
		}

		$param = http_build_query(array(
			'domain' => $this->domain,
			'domain_key' => $this->domainkey,
		));
		$obj->addParam(CURLOPT_POSTFIELDS, $param);
		$ret = $obj->call();

		if ($this->is_ok($ret)) {
			return true;
		}

		setLastError($obj->getError());
		return false;
	}

	/**
	 * @deprecated 仅保留兼容，DNSDUN 实际不提供记录修改
	 */
	public function updateRecord($recordid, $name, $type, $value, $view, $ttl)
	{
		$obj = new Curl($this->getInterface('modify'), $this->port);

		if (!$obj->init()) {
			setLastError('DNSDUN init failed: ' . $obj->getError());
			return false;
		}

		$param = http_build_query(array(
			'domain' => $this->domain,
			'domain_key' => $this->domainkey,
			'sub_domain' => $name,
			'record_type' => $type,
			'value' => $value,
			'record_line' => $view,
			'ttl' => intval($ttl),
			'record_id' => $recordid,
		));
		$obj->addParam(CURLOPT_POSTFIELDS, $param);
		$ret = $obj->call();

		if ($this->is_ok($ret)) {
			return true;
		}

		$msg = is_array($ret) && isset($ret['status']['message']) ? $ret['status']['message'] : '';
		setLastError(trim($msg . ' ' . $obj->getError()));
		return false;
	}
}

?>
