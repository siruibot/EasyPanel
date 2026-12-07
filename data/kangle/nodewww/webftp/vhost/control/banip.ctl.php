<?php
needRole('vhost');
define('DENY_BANIP_TABLE', '!deny_vhost_ip');
define('DENY_BANURL_TABLE', '!deny_url');
define('ACTION', 'table:!deny_vhost_ip');
define('ACTION2', 'table:!deny_url');
define('BEGIN', 'BEGIN');
class BanipControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function addTableFrom()
	{
		$check_result = apicall('access', 'checkAccess', array());

		if ($check_result !== true) {
			return $this->show_msg($check_result);
		}

		$this->addTable(DENY_BANIP_TABLE);
		$this->addTable(DENY_BANURL_TABLE);
		$result = $this->access->listChain(DENY_BANIP_TABLE, 1);
		$result2 = $this->access->listChain(DENY_BANURL_TABLE, 1);

		if ($this->access->findChain(BEGIN, DENY_BANIP_TABLE) != false) {
			$this->assign('banip', 1);
		}

		if ($this->access->findChain(BEGIN, DENY_BANURL_TABLE) != false) {
			$this->assign('banurl', 1);
		}

		$id = 0;
		// 查询失败返回 false：原实现直接 ->children() 会整页 500，且 $ips 未初始化。
		$ips = array();

		if ($result) {
			foreach ($result->children() as $chain) {
				$ips[] = array('expire' => $chain['expire'], 'ip' => (string) $chain->children(), 'id' => $id++);
			}
		}

		$this->assign('ips', $ips);

		$id = 0;
		$urls = array();

		if ($result2) {
			foreach ($result2->children() as $chain) {
				$meth = '全部';
				$url = null;
				foreach ($chain->children() as $name=>$ch) {
					if($name == 'acl_url'){
						$url = $ch;
					}elseif($name == 'acl_meth'){
						$meth = $ch[0];
						if((string)$ch['revers'] == '1')$meth = '!'.$meth;
					}
				}
				if($url){
					$urls[] = array('url' => $url, 'meth' => $meth, 'id' => $id++);
				}
			}
		}

		$this->assign('urls', $urls);
		return $this->_tpl->fetch('banip/addFrom.html');
	}

	private function addTable($tablename)
	{
		$tables = $this->access->listTable();
		$table_finded = false;

		foreach ($tables as $table) {
			if ($table == $tablename) {
				$table_finded = true;
				break;
			}
		}

		if ($table_finded === false) {
			if (!$this->access->addTable($tablename)) {
				return $this->show_msg('不能增加表');
			}
		}

		return true;
	}

	public function switchIp()
	{
		$this->require_post();
		$status = intval($_REQUEST['status']);

		switch ($status) {
		case 1:
			$this->addTable(DENY_BANIP_TABLE);
			$this->addTable(BEGIN);

			if ($this->access->findChain(BEGIN, DENY_BANIP_TABLE) == false) {
				$arr['action'] = ACTION;
				$arr['name'] = DENY_BANIP_TABLE;

				if (!$this->access->addChain(BEGIN, $arr)) {
					return $this->show_msg('不能增加链');
				}
			}

			break;

		case 2:
			// 链仍挂着却删除失败时，原实现直接报「成功」，用户以为已关闭封禁但规则继续生效。
			if ($this->access->findChain(BEGIN, DENY_BANIP_TABLE)
				&& !$this->access->delChainByName(BEGIN, DENY_BANIP_TABLE)) {
				return $this->show_msg('取消IP封禁失败：不能删除链');
			}

			break;

		default:
			break;
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function addBanip()
	{
		$this->require_post();
		$ip = (isset($_REQUEST['ip']) && is_scalar($_REQUEST['ip'])) ? trim(strval($_REQUEST['ip'])) : '';

		if (!$ip) {
			exit('IP地址不能为空');
		}

		if (!$this->checkIp($ip)) {
			exit('IP格式错误：请输入 192.168.0.1 或 192.168.0.1/24 形式');
		}

		$lifetime = isset($_REQUEST['life_time']) ? intval($_REQUEST['life_time']) : 0;
		$expire = 0;

		if (0 < $lifetime) {
			$expire = time() + $lifetime * 60;
		}

		$models['acl_src'] = array('ip' => $ip);
		$arr['action'] = 'deny';
		$arr['expire'] = 0 < $expire ? $expire : 0;

		if (!$this->access->addChain(DENY_BANIP_TABLE, $arr, $models)) {
			exit('增加失败');
		}

		/* 新增规则后必须让 kangle 重新加载 access 链，否则面板显示已拉黑但实际不生效 */
		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	/**
	 * 一键批量导入 IP / 网段到黑名单。
	 *
	 * 支持换行、逗号、分号、空格分隔；自动去重并跳过非法项，单次上限 500 条，
	 * 避免粘贴大段日志/情报列表时产生过多链导致 kangle 重载超时。
	 * 导入即自动启用黑名单表（BEGIN 挂载），无需再点开关。
	 */
	public function addBanipBatch()
	{
		$this->require_post();
		$raw = (isset($_REQUEST['ips']) && is_scalar($_REQUEST['ips'])) ? strval($_REQUEST['ips']) : '';
		$items = preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY);

		if (empty($items)) {
			exit('请粘贴至少一个 IP 或网段');
		}

		if (count($items) > 500) {
			exit('单次最多导入 500 条，请分批操作');
		}

		$this->addTable(DENY_BANIP_TABLE);
		$this->addTable(BEGIN);

		if ($this->access->findChain(BEGIN, DENY_BANIP_TABLE) == false) {
			// BEGIN 挂载失败时规则只写进表、永不生效，原实现继续导入并谎报「成功导入 N 条」。
			if (!$this->access->addChain(BEGIN, array('action' => ACTION, 'name' => DENY_BANIP_TABLE))) {
				audit('banip', 'addBanipBatch', getRole('vhost'), 'error', array('reason' => '不能增加链'));
				exit('启用IP黑名单失败：不能增加链，未导入任何规则');
			}
		}

		$ok = 0;
		$bad = array();
		$seen = array();

		foreach ($items as $ip) {
			if (isset($seen[$ip])) {
				continue;
			}
			$seen[$ip] = true;

			if (!$this->checkIp($ip)) {
				$bad[] = $ip;
				continue;
			}

			$models = array('acl_src' => array('ip' => $ip));
			$arr = array('action' => 'deny', 'expire' => 0);

			if ($this->access->addChain(DENY_BANIP_TABLE, $arr, $models)) {
				$ok++;
			}
			else {
				$bad[] = $ip;
			}
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		audit('banip', 'addBanipBatch', getRole('vhost'), $ok > 0 ? 'success' : 'error', array(
			'ok' => $ok,
			'bad' => count($bad),
		));

		$msg = '成功导入 ' . $ok . ' 条';

		if (!empty($bad)) {
			$msg .= '，失败 ' . count($bad) . ' 条：' . implode(' ', array_slice($bad, 0, 10));

			if (count($bad) > 10) {
				$msg .= ' ...';
			}
		}

		exit($msg);
	}

	public function delBanip()
	{
		$this->require_post();
		$id = intval($_REQUEST['id']);

		if (!$this->access->delChain(DENY_BANIP_TABLE, $id)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function delBanipAll()
	{
		$this->require_post();
		if (!$this->access->emptyTable(DENY_BANIP_TABLE)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function switchUrl()
	{
		$this->require_post();
		$status = intval($_REQUEST['status']);

		switch ($status) {
		case 1:
			$this->addTable(DENY_BANURL_TABLE);
			$this->addTable(BEGIN);

			if ($this->access->findChain(BEGIN, DENY_BANURL_TABLE) == false) {
				$arr['action'] = ACTION2;
				$arr['name'] = DENY_BANURL_TABLE;

				if (!$this->access->addChain(BEGIN, $arr)) {
					return $this->show_msg('不能增加链');
				}
			}

			break;

		case 2:
			// 同 IP 封禁：删除挂载链失败却提示成功，URL 封禁规则实际仍在拦截。
			if ($this->access->findChain(BEGIN, DENY_BANURL_TABLE)
				&& !$this->access->delChainByName(BEGIN, DENY_BANURL_TABLE)) {
				return $this->show_msg('取消URL封禁失败：不能删除链');
			}

			break;

		default:
			break;
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function addBanurl()
	{
		$this->require_post();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$url = trim((isset($_REQUEST['url']) && is_scalar($_REQUEST['url'])) ? strval($_REQUEST['url']) : '');
		$meth = trim((isset($_REQUEST['meth']) && is_scalar($_REQUEST['meth'])) ? strval($_REQUEST['meth']) : '');

		if (!$url) {
			exit('URL不能为空');
		}
		
		if(!empty($meth)){
			if(substr($meth,0,1)=='!'){
				$meth = substr($meth,1);
				$models['acl_meth'] = array('revers' => 1, 'meth' => $meth);
			}else{
				$models['acl_meth'] = array('meth' => $meth);
			}
		}
		$models['acl_url'] = array('url' => $url, 'nc' => 1);
		$arr['action'] = 'deny';

		if (!$this->access->addChain(DENY_BANURL_TABLE, $arr, $models)) {
			exit('增加失败');
		}

		/* 同 IP 黑名单：新增 URL 规则后立即让 kangle 重载 */
		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function delBanurl()
	{
		$this->require_post();
		$id = intval($_REQUEST['id']);

		if (!$this->access->delChain(DENY_BANURL_TABLE, $id)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function delBanurlAll()
	{
		$this->require_post();
		if (!$this->access->emptyTable(DENY_BANURL_TABLE)) {
			exit('删除失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	private function checkIp($ip)
	{
		$parts = explode('/', trim(strval($ip)), 2);
		$flag = (strpos($parts[0], ':') !== false) ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
		$max = ($flag === FILTER_FLAG_IPV6) ? 128 : 32;

		if (isset($parts[1]) && (!ctype_digit($parts[1]) || intval($parts[1]) > $max)) {
			return false;
		}

		return filter_var($parts[0], FILTER_VALIDATE_IP, $flag) !== false;
	}

	private function show_msg($msg)
	{
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>