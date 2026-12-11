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
		$raw = base64_decode(ep_request_str('info', '', null, false), true);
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
		// 缺少 t 或 t 为非数字时，'' - int 在 PHP 8 直接抛 TypeError 变成 500；
		// 统一转 int 后由下面的时间窗判断给出「时间相差过大」。
		$t = intval(ep_request_str('t'));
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
		$name = ep_request_str('name');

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
		$arr['name'] = ep_request_str('name');

		if (!$arr['name']) {
			$json['msg'] = 'name 域名不能为空';
			exit(json_encode($json));
		}

		$passwd = ep_request_str('passwd');
		$arr['passwd'] = $passwd !== '' ? $passwd : $this->get_salt(6);
		$max_record = ep_request_str('max_record');
		$domain_status = ep_request_str('status');
		$arr['max_record'] = !empty($max_record) ? intval($max_record) : 10;
		$arr['status'] = !empty($domain_status) ? intval($domain_status) : '0';
		$arr['server'] = ep_request_str('server');

		if (!$arr['server']) {
			$json['msg'] = 'server 解析服务器不能为空';
			exit(json_encode($json));
		}

		$salt = ep_request_str('salt');
		$arr['salt'] = $salt !== '' ? $salt : $this->get_salt();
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
		$name = ep_request_str('name');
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

		$id = ep_request_str('id');
		$domain = ep_request_str('domain');
		$name = ep_request_str('name');

		if ($id !== '') {
			$arr['id'] = intval($id);
		}

		if ($domain !== '') {
			$arr['domain'] = $domain;
		}

		if ($name !== '') {
			$arr['name'] = $name;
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

		$id = ep_request_str('id');
		$domain = ep_request_str('domain');
		$name = ep_request_str('name');

		if ($id !== '') {
			$arr['id'] = intval($id);
		}

		if ($domain !== '') {
			$arr['domain'] = $domain;
		}

		if ($name !== '') {
			$arr['name'] = $name;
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
		$arr['domain'] = ep_request_str('domain');

		if (!$arr['domain']) {
			$json['msg'] = 'domain 域名不能为空';
			exit(json_encode($json));
		}

		$rec_name = ep_request_str('name');
		$rec_type = ep_request_str('type');
		$arr['name'] = $rec_name !== '' ? $rec_name : '@';
		$arr['type'] = $rec_type !== '' ? $rec_type : 'A';
		$arr['value'] = ep_request_str('value');

		if (!$arr['value']) {
			$json['msg'] = 'value 解析值不能为空';
			exit(json_encode($json));
		}

		$ttl = ep_request_str('ttl');
		$arr['ttl'] = !empty($ttl) ? intval($ttl) : 3600;
		$rec_view = ep_request_str('view');
		$arr['view'] = $rec_view !== '' ? $rec_view : 'any';

		$prio = ep_request_str('prio');

		if (!empty($prio)) {
			$arr['prio'] = intval($prio);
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
		$info_b64 = base64_decode(ep_request_str('info', '', null, false));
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
				$written = fwrite($fp, $ip);
				$closed = fclose($fp);

				if ($written !== strlen($ip) || !$closed) {
					@unlink($ip_tmp_file);
					whm_return(500);
				}

				$check = apicall('bind', 'checkConf', array($ip_tmp_file));

				if ($check !== true) {
					@unlink($ip_tmp_file);
					whm_return(500);
				}

				// 不能先删旧配置再 rename：中途失败会留下「旧 IP 配置已消失、新配置
				// 未上位」的空窗，named 重载/重启直接失败。rename 覆盖是原子的，
				// 失败时旧文件原样保留，解析仍可用。
				if (!@rename($ip_tmp_file, $this->ip_file)) {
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
				$written = fwrite($fp, $ip);
				$closed = fclose($fp);

				if ($written !== strlen($ip) || !$closed) {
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