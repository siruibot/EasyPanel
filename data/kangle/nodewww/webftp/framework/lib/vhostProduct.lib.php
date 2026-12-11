<?php
class VhostProduct extends Product
{
	public function __construct()
	{
	}

	public function __destruct()
	{
	}

	public function getEntKey()
	{
		return 'rZnBhc2prZHBmb2tzYXBkZmtwYXNkb2tmcGFza2RmcG9rYXNkZnNk';
	}

	/**
	 * 得到产品信息
	 * @param $product_id 产品ID
	 * @return array(产品价格,是否支持月付<true|false>,是否支持试用<true|false>)
	 */
	public function getInfo($product_id, $susername = null)
	{
		// 产品数据在 product 表（ProductDAO），本仓库没有 vhostproduct DAO。
		$info = daocall('product', 'getProduct', array($product_id));

		if ($info) {
			$info['node'] = 'localhost';
		}

		return $info;
	}

	public function addExpireTime($vhost, $month)
	{
		$expire_time = $month;

		if (daocall('vhost', 'addMonth', array($vhost, $expire_time))) {
			return true;
		}

		return false;
	}

	/**
	 * 给付产品,这一步只插入数据库
	 * @param  $susername
	 * @param  $params
	 * @param  $product_info
	 */
	protected function create($susername, &$params = array(), $product_info = array())
	{
		if (!apicall('vhost', 'checkVhostname', array($params['name']))) {
			trigger_error('注册失败：保留账号');
			return false;
		}

		$params['node'] = $product_info['node'];
		/* 入口只提交部分字段时（DA API 建站），这些键可能不存在。
		 * 用 !empty() 取默认值与原来的「null 视为假」完全一致，同时消除
		 * PHP 8 的 Undefined array key 告警。 */
		$params['create_time'] = !empty($params['create_time']) ? $params['create_time'] : time();

		if (!empty($params['month'])) {
			$params['expire_time2'] = time() + daocall('vhost', 'getExpireTime', array($params['month']));
		}

		if (isset($params['edit']) && $params['edit'] == 1) {
			$arr = $params;
			unset($arr['passwd']);

			if ($arr['uid'] == '') {
				unset($arr['uid']);
			}

			if (daocall('vhost', 'updateVhost', array($params['name'], $arr))) {
				return true;
			}
		}

		$params['db_name'] = (isset($params['db_type']) && $params['db_type'] == 'sqlsrv') ? 'sq_' . $params['name'] : $params['name'];
		$params['doc_root'] = !empty($params['doc_root']) ? $params['doc_root'] : $this->getDocRoot($params['name']);
		$params['gid'] = !empty($params['gid']) ? $params['gid'] : $this->getNodeGroup($product_info['node']);
		$uid = daocall('vhost', 'insertVhost', array($params));

		if (!$uid) {
			return false;
		}

		$params['uid'] = !empty($params['uid']) ? $params['uid'] : $uid;
		return true;
	}

	/**
	 * 同步额外信息，比如域名绑定
	 * @param unknown_type $suser
	 */
	public function syncExtraInfo($suser, $node)
	{
		return true;
	}

	/**
	 * 同步产品到磁盘或者远程
	 * @param  $user
	 * @param  $param
	 */
	public function sync($user, $params, $product_info)
	{
		unset($GLOBALS['last_error']);

		/* DA API 建站可以不带产品（package 为空），此时 $params/$product_info
		 * 缺少配额与站点目录等键；下面按缺失键的隐式值归一，避免 PHP 8 告警，
		 * 判定（0 配额 / 空模板目录）与原行为一致。 */
		foreach (array('web_quota' => 0, 'subdir' => '', 'db_quota' => 0, 'db_type' => '', 'module' => '') as $key => $default) {
			if (!isset($params[$key])) {
				$params[$key] = $default;
			}
		}

		if (!isset($product_info['db_quota'])) {
			$product_info['db_quota'] = 0;
		}

		if (!isset($product_info['subdir'])) {
			$product_info['subdir'] = '';
		}

		$this->addDomains($params, $product_info);
		$module = isset($params['module']) ? $params['module'] : '';

		if ($module) {
			$result = modcall($module, $module . '_precreate', array($params));
		}

		$param = $params['name'];
		$whm = apicall('nodes', 'makeWhm', array($params['node']));

		// 节点配置缺失时 makeWhm() 返回 false，直接 ->call() 在 PHP 8 致命，
		// 站点创建会在真正开始前中断且调用方拿不到可读错误。
		if (!$whm) {
			setLastError('节点配置缺失或不可用，无法重载站点');
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'reload_vh');
		$whmCall->addParam('name', $params['name']);

		if (!$module) {
			$this->initCommonParams($whmCall, $params);
		}

		if (0 < $params['db_quota'] && $params['db_type'] != 'sqlsrv') {
			$this->createMysqlDb($params, $product_info);
		}

		if (!$whm->call($whmCall)) {
			/* 进入 sync() 时刚清空 last_error，失败分支直接拼接该全局会触发
			 * PHP 8 未定义下标，提示只剩 "error=" 尾巴。 */
			$detail = isset($GLOBALS['last_error']) && $GLOBALS['last_error']
				? strval($GLOBALS['last_error']) : 'whm 调用无返回';
			setLastError('sync whm->call result failed error=' . $detail);
			return false;
		}

		$this->createWebalizerDir($params);
		$this->callModule($params);
		if ((0 < $product_info['db_quota'] || 0 < $params['db_quota']) && $params['db_type'] == 'sqlsrv') {
			$this->createSqlserverDb($params, $product_info);
		}

		return true;
	}

	/**
	 * 模块调用(新)
	 * @param unknown_type $params
	 */
	private function callModule($params)
	{
		if (!empty($params['module'])) {
			$whm = apicall('nodes', 'makeWhm', array($params['node']));

			if (!$whm) {
				return;
			}

			$module = $params['module'];
			$whmCall = new WhmCall('vhost.whm', 'init_vh');
			$this->initCommonParams($whmCall, $params);

			if ($whm->call($whmCall)) {
				$result = modcall($module, $module . '_postcreate', array($params));
			}
		}
	}

	/**
	 * 创建webalizer日志分析目录
	 * @param unknown_type $params
	 */
	private function createWebalizerDir($params)
	{
		if (daocall('setting', 'get', array('webalizer'))) {
			$webalizer_dir = $params['doc_root'] . '/webalizer';
			@mkdir($webalizer_dir, 0700);
		}
	}

	/**
	 * 处理域名域名绑定,以及赠送域名
	 * 虚拟主机才执行.CDN不处理
	 * @param unknown_type $params
	 * @param unknown_type $product_info
	 */
	private function addDomains($params, $product_info)
	{
		if (!isset($params['cdn']) || $params['cdn'] == 0) {
			$type = 0;
			$domain_dir_value = $product_info['subdir'];
			$vhost_domain = daocall('setting', 'get', array('vhost_domain'));

			if ($vhost_domain) {
				$domain_name = $params['name'] . '.' . $vhost_domain;
				apicall('vhost', 'addInfo', array($params['name'], $domain_name, $type, $domain_dir_value, false));
				apicall('record', 'addDnsdunRecord', array($params['name']));
			}

			/* 重新同步（编辑站点 / 恢复 / DA 改套餐）传入的是 vhost 行，
			 * 该行没有 vhost_domains 键；直接取下标在 PHP 8 会告警。 */
			if (!empty($params['vhost_domains'])) {
				$vhost_domains = explode(',', $params['vhost_domains']);

				foreach ($vhost_domains as $vhost_domain) {
					apicall('vhost', 'addInfo', array($params['name'], trim($vhost_domain), $type, $domain_dir_value, false));
				}
			}
		}
	}

	/**
	 * 创建mysql数据库
	 * @param unknown_type $params
	 * @param unknown_type $product_info
	 */
	private function createMysqlDb($params, $product_info)
	{
		$db = apicall('nodes', 'makeDbProduct', array($params['node'], $product_info['db_type']));

		if (is_object($db)) {
			$db->create($params);
		}
	}

	/**
	 * 创建sql server 数据库
	 * @param unknown_type $params
	 * @param unknown_type $product_info
	 */
	private function createSqlserverDb($params, $product_info)
	{
		$db = apicall('nodes', 'makeDbProduct', array($params['node'], $product_info['db_type']));

		if (is_object($db)) {
			$db->create($params);
		}
	}

	public function copyIndexForUser($name)
	{
		if (!isEnt()) {
			return false;
		}

		if (!apicall('access', 'checkEntAccess', array())) {
			return false;
		}

		$docroot = $this->getDocRoot($name);
		$file = dirname(__FILE__) . '/../../../../etc/index.html';
		$filename = $docroot . '/index.html';
		/* 悬空软链在 file_exists() 下返回 false，copy() 却会跟随链接，
		 * 以 root 覆盖宿主文件；目标本身是链接（含悬空）时直接跳过。 */
		if (is_link($filename) || file_exists($filename)) {
			return true;
		}

		// 修复：copy() 返回 bool，原 @exec(copy(...)) 把布尔值当 shell 命令执行，恒返回空串（falsy），
		// 导致复制成功也被判定为失败；直接返回 copy() 的布尔结果。
		return copy($file, $filename);
	}

	public function checkParam($username, $suser)
	{
		/* checkName() 校验失败时返回的是错误文案（非空字符串），直接作为
		 * 布尔值返回会被 sell() 的 if (!$this->checkParam(...)) 判为通过，
		 * 非法/重复站点名会继续落库。这里按其余调用方的 `!== true` 契约收敛，
		 * 同时保留错误文案供迁移等入口写日志。 */
		$msg = apicall('vhost', 'checkName', array(isset($suser['name']) ? $suser['name'] : ''));

		if ($msg !== true) {
			if (is_string($msg) && $msg !== '') {
				setLastError($msg);
			}

			return false;
		}

		return true;
	}

	public function getDocRoot($name)
	{
		$name = (string) $name;
		$prefix = apicall('vhost', 'getPrefix');
		$first = substr($name, 0, 1);

		if (strtoupper(substr(PHP_OS, 0, 3)) != 'WIN') {
			return $prefix . $first . '/' . $name;
		}

		/* dev 仅 Windows 路径使用；Linux 下不再读取，避免 node.cfg 缺 dev 键时
		 * 每次推导站点目录都触发未定义下标告警。 */
		$dev = isset($GLOBALS['node_cfg']['localhost']['dev']) ? $GLOBALS['node_cfg']['localhost']['dev'] : '';
		return $dev . $prefix . $first . '/' . $name;
	}

	private function initCommonParams(&$whmCall, $params)
	{
		$whmCall->addParam('name', $params['name']);
		$whmCall->addParam('vh', $params['name']);
		/* 单站恢复等场景以 init=false 重新同步，站点行没有 init 键；
		 * addParam() 本就把非标量归一为空串，这里先判空只为消除告警。 */
		$whmCall->addParam('init', isset($params['init']) ? $params['init'] : '');
		$whmCall->addParam('quota_limit', $params['web_quota']);
		$whmCall->addParam('wwwroot', $params['subdir']);
		if (0 < $params['db_quota'] && $params['db_type'] == 'sqlsrv') {
			$whmCall->addParam('sqlsrv_dir', 'database');
		}
	}

	private function getNodeGroup($node)
	{
		if (is_win()) {
			return getRandPasswd(12);
		}

		return '1100';
	}

	protected function addMonth($susername, $month)
	{
		return daocall('vhost', 'addMonth', array($susername, $month));
	}

	protected function changeProduct($susername, $product)
	{
		/* vhost DAO 并无 changeProduct 方法：原实现的 daocall 会命中不存在的方法，
		 * 被 BaseCall 静默吞成 false——看似调用成功，实则未改任何数据。此方法当前
		 * 无调用方，先显式返回 false 去掉这个假调用，避免日后接入时误判成功。 */
		return false;
	}

	protected function resync($username, $suser, $oproduct, $nproduct = null)
	{
		if ($nproduct == null) {
			return true;
		}

		$suser['resync'] = '1';
		$suser['init'] = '1';
		$suser['templete'] = $nproduct['templete'];
		$suser['product_id'] = $nproduct['id'];
		return $this->sync($username, $suser, $nproduct);
	}

	public function getSuser($susername)
	{
		$ret = daocall('vhost', 'getVhost', array($susername));

		if ($ret) {
			$ret['node'] = 'localhost';
		}

		return $ret;
	}
}

?>