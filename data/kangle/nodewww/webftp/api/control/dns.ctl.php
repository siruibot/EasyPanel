<?php
define('NOT_RELOAD', '201');
define('SUCCESS', '200');
define('RECORD_EMPTY', '404');
define('DATA_ERROR', '501');
define('RUN_ERROR', '500');
class DnsControl extends Control
{
	private $bind_dir = '/vhs/bind/';
	private $ip_file = '/vhs/bind/etc/ip.conf';

	public function sync_record()
	{
		$raw = (isset($_REQUEST['info']) && is_scalar($_REQUEST['info']))
			? base64_decode(strval($_REQUEST['info']), true) : false;
		$info = is_string($raw) ? json_decode($raw, true) : null;
		$domains = is_array($info) && isset($info['domains']) && is_array($info['domains'])
			? $info['domains'] : null;

		// 原实现直接 base64_decode/访问 domains，数组参数或畸形 JSON 会在
		// PHP 8 触发 TypeError，非法域名列表也可能进入 named.conf 生成链路。
		if (!is_array($domains)) {
			whm_return(400);
		}

		if (!apicall('bind', 'writeDomainConfig', array($_SERVER['REMOTE_ADDR'], $domains))) {
			whm_return(500);
		}

		whm_return(200);
	}

	public function test_dns()
	{
		$bind_dir = apicall('bind', 'getBindDir', array());
		$t = $_REQUEST['t'];
		$lt = time();

		if (300 < abs($t - $lt)) {
			$json['error'] = '服务器时间相差超过5分钟';
			whm_return(200, $json);
		}

		$json = null;

		if (file_exists($bind_dir)) {
			if (!apicall('bind', 'checkBind', array())) {
				$json['error'] = 'named没启动';
				whm_return(200, $json);
			}

			whm_return(200);
		}

		$json['error'] = 'bind没有安装';
		whm_return(200, $json);
	}

	public function domain_update()
	{
		$json['status'] = 400;
		$name = (isset($_REQUEST['name']) && is_scalar($_REQUEST['name'])) ? trim(strval($_REQUEST['name'])) : '';

		if (!$name) {
			$json['msg'] = 'params(name) empty';
			exit(json_encode($json));
		}

		unset($_REQUEST['c']);
		unset($_REQUEST['a']);
		unset($_REQUEST['r']);
		unset($_REQUEST['s']);
		unset($_REQUEST['PHPSESSID']);
		unset($_REQUEST['name']);

		if (daocall('domains', 'domainUpdate', array($name, $_REQUEST))) {
			$json['status'] = 200;
		}

		exit(json_encode($json));
	}

	/**
	 * name,server不能为空
	 * 其他可为空
	 * name ,server为空会返回错误信息，
	 * 200为成功,400为参数错误,500为程序创建错误
	 */
	public function domain_add()
	{
		$json['status'] = 400;
		$arr['name'] = (isset($_REQUEST['name']) && is_scalar($_REQUEST['name'])) ? trim(strval($_REQUEST['name'])) : '';

		if (!$arr['name']) {
			$json['msg'] = 'name 域名不能为空';
			exit(json_encode($json));
		}

		$arr['passwd'] = (isset($_REQUEST['passwd']) && is_scalar($_REQUEST['passwd']) && $_REQUEST['passwd'] !== '') ? trim(strval($_REQUEST['passwd'])) : $this->get_salt(6);
		$arr['max_record'] = !empty($_REQUEST['max_record']) ? intval($_REQUEST['max_record']) : 10;
		$arr['status'] = !empty($_REQUEST['status']) ? intval($_REQUEST['status']) : '0';
		$arr['server'] = (isset($_REQUEST['server']) && is_scalar($_REQUEST['server'])) ? trim(strval($_REQUEST['server'])) : '';

		if (!$arr['server']) {
			$json['msg'] = 'server 解析服务器不能为空';
			exit(json_encode($json));
		}

		$arr['salt'] = (isset($_REQUEST['salt']) && is_scalar($_REQUEST['salt']) && $_REQUEST['salt'] !== '') ? trim(strval($_REQUEST['salt'])) : $this->get_salt();
		$result = apicall('domain', 'domainAdd', array($arr));

		if ($result) {
			$json['status'] = 200;
			exit(json_encode($json));
		}

		$json['status'] = 500;
		exit(json_encode($json));
	}

	private function get_salt($leng = 8)
	{
		$str = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
		$str_len = strlen($str);
		$salt = '';
		$i = 0;

		while ($i < $leng) {
			// 原实现 rand(0, strlen($str)) 会取到越界下标：PHP 8 下产生
			// Uninitialized string offset 警告且该位补空，削弱 salt 随机性。
			$round = rand(0, $str_len - 1);
			$salt .= $str[$round];
			++$i;
		}

		return $salt;
	}

	/**
	 * 400有返回信息，500没有返回信息
	 * 200为成功
	 */
	public function domain_del()
	{
		$name = (isset($_REQUEST['name']) && is_scalar($_REQUEST['name'])) ? trim(strval($_REQUEST['name'])) : '';
		$json['status'] = 400;

		if (!$name) {
			$json['msg'] = 'name 域名不能为空';
			exit(json_encode($json));
		}

		$result = apicall('domain', 'domainDel', array($name));

		if ($result) {
			$json['status'] = 200;
			exit(json_encode($json));
		}

		$json['status'] = 500;
		exit(json_encode($json));
	}

	public function view_list()
	{
		$view = daocall('views', 'viewsList', array());

		if ($view) {
			$json['status'] = 200;
			$json['view'] = $view;
			exit(json_encode($json));
		}

		$json['status'] = 500;
		exit(json_encode($json));
	}

	/**
	 * 400有返回信息，500没有返回信息
	 * 200为成功
	 */
	public function record_get()
	{
		$json['status'] = 400;
		$arr = array();

		foreach (array('id', 'domain', 'name') as $field) {
			// 非法数组必须显式拒绝，不能在删除接口里忽略 domain 后退化成
			// 仅按 id 删除，否则畸形参数会扩大操作范围。
			if (isset($_REQUEST[$field]) && !is_scalar($_REQUEST[$field])) {
				exit(json_encode($json));
			}
		}

		if (!empty($_REQUEST['id'])) {
			$arr['id'] = intval($_REQUEST['id']);
		}

		if (isset($_REQUEST['domain']) && strval($_REQUEST['domain']) !== '') {
			$arr['domain'] = trim(strval($_REQUEST['domain']));
		}

		if (isset($_REQUEST['name']) && strval($_REQUEST['name']) !== '') {
			$arr['name'] = trim(strval($_REQUEST['name']));
		}

		if (!$arr) {
			exit(json_encode($json));
		}

		$result = daocall('records', 'recordGet', array($arr));

		if (!$result) {
			$json['status'] = 500;
			exit(json_encode($json));
		}

		$json['status'] = 200;
		$json['record'] = $result;
		exit(json_encode($json));
	}

	/**
	 *
	 * Enter description here ...
	 */
	public function record_del()
	{
		$json['status'] = 400;
		$arr = array();

		foreach (array('id', 'domain', 'name') as $field) {
			// 非法数组必须显式拒绝，不能在删除接口里忽略 domain 后退化成
			// 仅按 id 删除，否则畸形参数会扩大操作范围。
			if (isset($_REQUEST[$field]) && !is_scalar($_REQUEST[$field])) {
				exit(json_encode($json));
			}
		}

		if (!empty($_REQUEST['id'])) {
			$arr['id'] = intval($_REQUEST['id']);
		}

		if (isset($_REQUEST['domain']) && strval($_REQUEST['domain']) !== '') {
			$arr['domain'] = trim(strval($_REQUEST['domain']));
		}

		if (isset($_REQUEST['name']) && strval($_REQUEST['name']) !== '') {
			$arr['name'] = trim(strval($_REQUEST['name']));
		}

		if (!$arr) {
			exit(json_encode($json));
		}

		$result = apicall('record', 'recordDel', array($arr));

		if (!$result) {
			$json['status'] = 500;
			exit(json_encode($json));
		}

		$json['status'] = 200;
		exit(json_encode($json));
	}

	/**
	 * 400为参数或者其他错误
	 * 500为执行错误
	 * 200为成功
	 * Enter description here ...
	 */
	public function record_add()
	{
		$json['status'] = 400;
		$arr['domain'] = (isset($_REQUEST['domain']) && is_scalar($_REQUEST['domain'])) ? trim(strval($_REQUEST['domain'])) : '';

		if (!$arr['domain']) {
			$json['msg'] = 'domain 域名不能为空';
			exit(json_encode($json));
		}

		$arr['name'] = (isset($_REQUEST['name']) && is_scalar($_REQUEST['name']) && $_REQUEST['name'] !== '') ? trim(strval($_REQUEST['name'])) : '@';
		$arr['type'] = (isset($_REQUEST['type']) && is_scalar($_REQUEST['type']) && $_REQUEST['type'] !== '') ? trim(strval($_REQUEST['type'])) : 'A';
		$arr['value'] = (isset($_REQUEST['value']) && is_scalar($_REQUEST['value'])) ? trim(strval($_REQUEST['value'])) : '';

		if (!$arr['value']) {
			$json['msg'] = 'value 解析值不能为空';
			exit(json_encode($json));
		}

		$arr['ttl'] = !empty($_REQUEST['ttl']) ? intval($_REQUEST['ttl']) : 3600;
		$arr['view'] = (isset($_REQUEST['view']) && is_scalar($_REQUEST['view']) && $_REQUEST['view'] !== '') ? trim(strval($_REQUEST['view'])) : 'any';

		if (!empty($_REQUEST['prio'])) {
			$arr['prio'] = intval($_REQUEST['prio']);
		}

		$attr['name'] = $arr['domain'];
		$fields = array('max_record');
		$max = daocall('domains', 'getDomain', array($attr, $fields));

		// 原实现把 getDomain 的 false 当成 max_record=0（不限条数）：域名不存在时
		// 配额校验被跳过，随后仍可写入解析记录。这里直接拒绝未知域名。
		if (!is_array($max)) {
			$json['msg'] = '域名不存在';
			exit(json_encode($json));
		}

		if (intval($max['max_record']) != 0) {
			$max_re = daocall('records', 'recordGetCount', array($arr['domain']));

			// 计数查询失败时不能当作 0 条：否则达到上限的域名仍可继续添加记录。
			if (!is_array($max_re)) {
				$json['status'] = 500;
				exit(json_encode($json));
			}

			if ($max['max_record'] <= $max_re['max_record']) {
				$json['msg'] = '已达到最多解析条数';
				exit(json_encode($json));
			}
		}

		$result = apicall('record', 'recordAdd', array($arr));

		if (!$result) {
			$json['status'] = 500;
			exit(json_encode($json));
		}

		$json['status'] = 200;
		exit(json_encode($json));
	}

	public function sync_init()
	{
		$info_b64 = (isset($_REQUEST['info']) && is_scalar($_REQUEST['info'])) ? base64_decode(strval($_REQUEST['info'])) : false;
		$info = is_string($info_b64) ? (array) json_decode($info_b64) : array();
		// views 缺失时原实现直接 count(null)（PHP 8 TypeError）且 $info['ip'] 未定义告警。
		$views = isset($info['views']) ? (array) $info['views'] : array();

		if (0 < count($views)) {
			foreach ($views as $view) {
				$view = (array) $view;
				daocall('views', 'viewsAdd', array($view));
			}
		}

		// $info['ip'] 缺失时原实现会告警且跳过 IP 配置同步，这里显式判空。
		$ip = isset($info['ip']) && is_scalar($info['ip']) ? strval($info['ip']) : '';

		if ($ip !== '') {
			$ip_tmp_file = $this->ip_file . '.tmp';

			if (file_exists($this->ip_file)) {
				$fp = fopen($ip_tmp_file, 'wt');

				if (!$fp) {
					whm_return(500);
				}

				// 磁盘满时 fwrite 返回已写字节数而非 false；原实现忽略返回值，
				// 残缺 IP 配置经 rename 上位后仍报同步成功，解析记录指向错误地址。
				if (fwrite($fp, $ip) !== strlen($ip) || !fclose($fp)) {
					@unlink($ip_tmp_file);
					whm_return(500);
				}

				$check = apicall('bind', 'checkConf', array($ip_tmp_file));

				if ($check !== true) {
					@unlink($ip_tmp_file);
					whm_return(500);
				}

				@unlink($this->ip_file);

				if (!rename($ip_tmp_file, $this->ip_file)) {
					@unlink($ip_tmp_file);
					whm_return(500);
				}
			}
			else {
				$fp = fopen($this->ip_file, 'wt');

				if (!$fp) {
					whm_return(500);
				}

				// 同上：短写必须删掉残缺文件并如实返回失败，否则 bindInit 用坏配置报成功。
				if (fwrite($fp, $info['ip']) !== strlen($info['ip']) || !fclose($fp)) {
					@unlink($this->ip_file);
					whm_return(500);
				}
			}
		}

		if (apicall('bind', 'bindInit', array(false, false))) {
			whm_return(200);
		}

		whm_return(500);
	}
}

?>