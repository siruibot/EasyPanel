<?php
needRole('admin');
define('DENY_IP_TABLE', '!deny_ip_table');
define('DENY_FILTER_TABLE', '!deny_filter');
define('ACTION', 'table:!deny_filter');
define('BEGIN', 'BEGIN');
define('PROT', '80|443');
class AccessControl extends Control
{
	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
	}

	public function saveFile()
	{
		header('Content-Disposition: attachment; filename=filter.txt');
		header('Content-Type: application/octet-stream');
		$list = daocall('filter', 'listFilter', array());

		foreach ($list as $key) {
			echo $key['value'] . "\r\n";
		}

		exit();
	}

	public function readFile()
	{
		if (!isset($_FILES['upfile']['tmp_name']) || !is_uploaded_file($_FILES['upfile']['tmp_name'])) {
			exit('非法的上传来源');
		}

		$lines = file($_FILES['upfile']['tmp_name']);

		if (!$lines) {
			exit('导入失败');
		}

		// 建表/建链只需一次；放在循环里会随导入行数线性放大 WHM 调用。
		$this->filterr();

		foreach ($lines as $key) {
			$key = trim($key);
			$this->insertResponse($key);
		}

		header('Location: ?c=access&a=filterFrom');
		exit();
	}

	public function emptyFilter()
	{
		// 清空关键字失败时原实现仍删除访问链并跳转，用户以为已清空，但旧关键字
		// 仍在库中，下次编辑会重建过滤链；delData 返回 0 表示本来就没有记录，不算失败。
		if (daocall('filter', 'clear') === false) {
			$this->assign('msg', '清空失败：过滤关键字删除异常');
			return $this->fetch('msg.html');
		}

		$access = new Access(null, 'response');
		$access->emptyTable(BEGIN);
		$access->emptyTable(DENY_FILTER_TABLE);

		if (!$access->delTable(DENY_FILTER_TABLE)) {
			$this->assign('msg', '清空失败');
			return $this->fetch('msg.html');
		}

		header('Location: ?c=access&a=filterFrom');
		exit();
	}

	public function startFilter()
	{
		$access = new Access(null, 'response');
		$chain = $access->findChain(BEGIN, DENY_FILTER_TABLE);
		$status = intval($_REQUEST['status']);

		switch ($status) {
		case 0:
			$access->delChainByName(BEGIN, DENY_FILTER_TABLE);
			header('Location: ?c=access&a=filterFrom');
			exit();
		case 1:
			if ($chain == false) {
				$access->addTable(DENY_FILTER_TABLE);
				$models['acl_self_ports'] = array('v' => PROT, 'split'=>'|');
				$access->addChain(BEGIN, array('action' => ACTION, 'name' => DENY_FILTER_TABLE), $models);
				header('Location: ?c=access&a=filterFrom');
				exit();
			}
		default:
			header('Location: ?c=access&a=filterFrom');
			exit();
		}
	}

	private function insertResponse($filter)
	{
		daocall('filter', 'add', array($filter));
		$keyword = daocall('filter', 'listFilter', array());
		$content = apicall('utils', 'mergeKeyword', array($keyword));
		$arr['action'] = 'deny';
		$models['acl_header'] = array('header' => 'content-type', 'val' => 'text/*', 'regex' => 1);
		$models['mark_content'] = array('content' => $content, 'charset' => 'utf-8');
		$access = new Access(null, 'response');
		$access->delChain(DENY_FILTER_TABLE, 0);
		$access->addChain(DENY_FILTER_TABLE, $arr, $models);
	}

	public function addfilter()
	{
		$this->filterr();
		$filter = $_REQUEST['filter'];
		$filter = trim($filter, '(');
		$filter = trim($filter, ')');
		$this->insertResponse($filter);
		header('Location: ?c=access&a=filterFrom');
		exit();
	}

	public function filterFrom()
	{
		$access = new Access(null, 'response');
		$keywords = daocall('filter', 'listFilter', array());
		$keyword = apicall('utils', 'mergeKeyword', array($keywords));
		$chain = $access->findChain(BEGIN, DENY_FILTER_TABLE);

		if ($chain) {
			foreach ($chain->children() as $ch) {
				if ($ch['name']) {
					$name = $ch['name'];
				}
			}
		}

		$this->assign('key', $keyword);
		$this->assign('name', $name);
		return $this->fetch('filter/filter.html');
	}

	private function filterr()
	{
		$access = new Access(null, 'response');
		$tables = $access->listTable();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == DENY_FILTER_TABLE) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$access->addTable(DENY_FILTER_TABLE)) {
				exit('不能增加表');
			}

			$models['acl_self_ports'] = array('v' => PROT, 'split'=>'|');

			if (!$access->addChain(BEGIN, array('action' => ACTION, 'name' => DENY_FILTER_TABLE), $models)) {
				exit('不能增加链');
			}
		}
	}

	public function ip()
	{
		$access = new Access();
		$tables = $access->listTable();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == DENY_IP_TABLE) {
				$table_finded = true;
				break;
			}
		}

		if (!$table_finded) {
			if (!$access->addTable(DENY_IP_TABLE)) {
				exit('不能增加表');
			}

			if (!$access->addChain('BEGIN', array('action' => 'table:' . DENY_IP_TABLE, 'name' => DENY_IP_TABLE))) {
				exit('不能增加链');
			}
		}
		else {
			$result = $access->listChain(DENY_IP_TABLE, 1);
			$id = 0;

			foreach ($result->children() as $chain) {
				$ips[] = array('expire' => $chain['expire'], 'ip' => (string) $chain->children(), 'id' => $id++);
			}

			$this->assign('ips', $ips);
		}

		return $this->fetch('access/ip.html');
	}

	public function addip()
	{
		$ip = isset($_REQUEST['ip']) ? trim(strval($_REQUEST['ip'])) : '';

		// ACL 目标是 kangle 的源地址表，必须只接受合法 IP / CIDR；
		// 否则任意文本会原样进入访问控制配置，既可能破坏解析也可能误封。
		if (!$this->validIpOrCidr($ip)) {
			$this->_tpl->assign('msg', 'IP 地址格式不正确（示例：192.168.0.1 或 192.168.0.1/24）');
			return $this->fetch('msg.html');
		}

		$arr['begin_sub_form'] = 'acl_src';
		$arr['ip'] = $ip;
		$arr['end_sub_form'] = 1;
		$life_time = intval($_REQUEST['life_time']);

		if (0 < $life_time) {
			$arr['expire'] = time() + $life_time * 60;
		}

		$arr['action'] = 'deny';
		$access = new Access();
		$access->addChain(DENY_IP_TABLE, $arr);
		header('Location: ?c=access&a=ip');
		exit();
	}

	/**
	 * 校验单个 IP 或 CIDR（IPv4 / IPv6）
	 *
	 * @param string $ip
	 * @return bool
	 */
	private function validIpOrCidr($ip)
	{
		if ($ip === '') {
			return false;
		}

		$parts = explode('/', $ip);

		if (count($parts) > 2 || !filter_var($parts[0], FILTER_VALIDATE_IP)) {
			return false;
		}

		if (count($parts) === 2) {
			if (!preg_match('/^[0-9]{1,3}$/', $parts[1])) {
				return false;
			}

			$max = strpos($parts[0], ':') !== false ? 128 : 32;

			if (intval($parts[1]) > $max) {
				return false;
			}
		}

		return true;
	}

	public function delip()
	{
		$access = new Access();
		$id = intval($_REQUEST['id']);

		if (!$access->delChain(DENY_IP_TABLE, $id)) {
			$this->_tpl->assign('msg', '删除失败!');
			return $this->fetch('msg.html');
		}

		header('Location: ?c=access&a=ip');
		exit();
	}
}

?>