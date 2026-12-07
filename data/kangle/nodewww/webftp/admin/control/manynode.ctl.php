<?php
needRole('admin');
class ManynodeControl extends control
{
	private $daoname = 'manynode';

	/**
	 * 增加from
	 * Enter description here ...
	 */
	public function addFrom()
	{
		$local_cdn_name = daocall('setting', 'get', array('local_cdn_name'));

		if (!$local_cdn_name) {
			return $this->_tpl->fetch('manynode/addlocal.html');
		}

		if ($_REQUEST['name']) {
			$node = daocall($this->daoname, 'get', array($_REQUEST['name']));
			$this->_tpl->assign('edit', 1);
			$this->_tpl->assign('node', $node);
		}else{
			$this->_tpl->assign('node', ['port'=>3312]);
		}

		return $this->_tpl->display('manynode/addfrom.html');
	}

	public function getNode()
	{
		$nodes = daocall('manynode', 'get', array());
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError，节点列表接口 500。
		$nodes = is_array($nodes) ? $nodes : array();
		$count = count($nodes);
		$status = '200';

		if ($count <= 0) {
			$status = '404';
		}

		$ret['status'] = $status;
		$ret['count'] = $count;
		$ret['nodes'] = $nodes;
		echo json_encode($ret);
	}

	public function testNode()
	{
		$this->require_post();
		$nodename = $_REQUEST['name'];
		$node = daocall('manynode', 'get', array($nodename));

		if (!$node) {
			exit('404');
		}

		if (apicall('cdn', 'test_node', array($node))) {
			exit('200');
		}

		exit('500');
	}

	/**
	 * @deprecated
	 * Enter description here ...
	 */
	public function addLocalNameFrom()
	{
		$local_cdn_name = daocall('setting', 'get', array('local_cdn_name'));

		if ($local_cdn_name) {
			$this->_tpl->assign('local_cdn_name', $local_cdn_name);
		}

		return $this->_tpl->fetch('manynode/addlocal.html');
	}

	/**
	 * 增加主节点名称
	 * @deprecated
	 * Enter description here ...
	 */
	public function addLocalname()
	{
		$this->require_post();
		$name = trim((isset($_REQUEST['local_cdn_name']) && is_scalar($_REQUEST['local_cdn_name'])) ? strval($_REQUEST['local_cdn_name']) : '');
		// 名称会写入设置并回显到页面，收敛掉引号/尖括号等可闭合 HTML 上下文的字符。
		$name = filterParam(ep_strip_html_chars($name), 'param');

		if ($name === '') {
			exit('主节点名称不能为空');
		}

		if (daocall('setting', 'add', array('local_cdn_name', $name))) {
			return $this->addFrom();
		}

		exit('增加主节点名称失败');
	}

	public function sync()
	{
		$this->require_post();
		// 原实现忽略同步结果直接刷新列表：节点不可达或推送失败时页面无任何提示，
		// 管理员以为配置已同步到辅节点。
		if (apicall('cdnPrimary', 'sync_node', array($_REQUEST['name'])) === false) {
			$this->_tpl->assign('msg', '同步节点失败：节点不可达或配置推送异常，请检查节点状态。');
		}

		return $this->pageList();
	}

	/**
	 * 增加
	 * 修改 REPLACE
	 * Enter description here ...
	 */
	public function add()
	{
		$this->require_post();
		if (!daocall('setting', 'get', array('local_cdn_name'))) {
			// 5.1.2 #1：原为硬 exit，无引导，用户会卡在「请先增加主节点名称」。
			// 改为渲染主节点名称设置页并提示，使其能继续完成配置。
			$this->_tpl->assign('msg', '请先设置主节点名称，再添加辅节点。');
			return $this->_tpl->fetch('manynode/addlocal.html');
		}

		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$name = trim((isset($_REQUEST['name']) && is_scalar($_REQUEST['name'])) ? strval($_REQUEST['name']) : '');

		if (!preg_match('/^[0-9a-z]{2,15}$/', $name)) {
			exit('节点名称请用数字和字母的集合');
		}

		$host = trim((isset($_REQUEST['host']) && is_scalar($_REQUEST['host'])) ? strval($_REQUEST['host']) : '');
		$port = intval($_REQUEST['port']);
		$skey = trim((isset($_REQUEST['skey']) && is_scalar($_REQUEST['skey'])) ? strval($_REQUEST['skey']) : '');
		$mem = $_REQUEST['mem'];
		if (!$name || !$host) {
			return $this->pageList();
		}

		$return = daocall($this->daoname, 'add', array($name, $host, $port, $skey, $mem));

		if (!$return) {
			$this->_tpl->assign('msg', '增加失败');
			return $this->_tpl->fetch('msg.html');
		}

		apicall('cdnPrimary', 'sync_node', array($name));
		/* 新增辅节点后立即落地自动同步 cron（首次即可持续推送，不必等容器重启） */
		$cron_ok = apicall('cdnPrimary', 'install_cron', array());
		/* 审计入口：辅节点新增/替换（detail 不含 skey 原文） */
		audit('manynode', 'add', $name, 'success', array('host' => $host, 'port' => $port));

		// 只写日志不提示时，/etc/cron.d 不可写会让自动同步静默失效；
		// 模板已渲染 $msg。
		if ($cron_ok === false) {
			$this->_tpl->assign('msg', '辅节点已添加，但自动同步计划任务安装失败（/etc/cron.d 不可写），请稍后在本页重新开启自动同步。');
		}

		return $this->pageList();
	}

	public function syncDelNodeCdn()
	{
		if ($_REQUEST['name'] == '' || $_REQUEST['host'] == '' || $_REQUEST['skey'] == '') {
			return false;
		}

		$node['name'] = $_REQUEST['name'];
		$node['skey'] = $_REQUEST['skey'];
		$node['host'] = $_REQUEST['host'];
		$node['port'] = $_REQUEST['port']?$_REQUEST['port']:3312;
		apicall('cdn', 'del_node', array($node));
	}

	/**
	 * 删除
	 * Enter description here ...
	 */
	public function del()
	{
		$this->require_post();
		$name = $_REQUEST['name'];
		$node = daocall('manynode', 'get', array($name));
		$return = daocall($this->daoname, 'del', array($name));

		if (!$return) {
			$this->_tpl->assign('msg', '增加失败');
			return $this->_tpl->fetch('msg.html');
		}

		/* B5（上游 manynode.ctl.php:164 对齐）：删除辅节点后回显的同步脚本 URL 各参数
		 * 必须 rawurlencode。库里的 name/host/skey/port 是历史自由输入（DAO 无字符集
		 * 约束），含空格/&/#/引号时会截断查询串或提前闭合 <script src='...'>，
		 * 既破坏 syncDelNodeCdn 收到的参数，也可能造成 HTML/JS 注入。
		 * 同时照抄上游守卫：仅在删除成功且节点记录存在时回显。
		 * syncDelNodeCdn 端 $_REQUEST 由 PHP 自动 urldecode，协议兼容。 */
		if ($return && is_array($node)) {
			echo '<script language=\'javascript\' src=\'?c=manynode&a=syncDelNodeCdn&name=' . rawurlencode($node['name']) . '&skey=' . rawurlencode($node['skey']) . '&host=' . rawurlencode($node['host']) . '&port=' . rawurlencode($node['port']) . '\'></script>';
		}

		/* 删除最后一个辅节点后回收 cron，避免每 10 分钟空转失败 */
		$cron_ok = true;

		if ($return) {
			$cron_ok = apicall('cdnPrimary', 'install_cron', array());
		}

		/* 审计入口：辅节点删除。host 以 rawurlencode 后的形态入日志
		 * （与回显 script URL 一致，验收可 grep '%20' 等转义段），不记录 skey 原文 */
		audit('manynode', 'del', rawurlencode($name), $return ? 'success' : 'error', array('host' => is_array($node) ? rawurlencode($node['host']) : ''));

		// 回收 cron 失败时旧任务仍在，会在节点已删除后每轮空转失败；
		// 原实现忽略返回值，管理员只能靠日志发现。
		if ($return && $cron_ok === false) {
			$this->_tpl->assign('msg', '辅节点已删除，但自动同步计划任务回收失败（/etc/cron.d 不可写），任务可能继续空转，请手动检查。');
		}

		return $this->pageList();
	}

	/**
	 * 列表
	 * Enter description here ...
	 */
	public function pageList()
	{
		// 兼容历史表单：仅 POST 时才允许写入设置，GET 打开列表页不得改配置。
		if (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'POST') {
			$name = trim((isset($_REQUEST['local_cdn_name']) && is_scalar($_REQUEST['local_cdn_name'])) ? strval($_REQUEST['local_cdn_name']) : '');
			$name = filterParam(ep_strip_html_chars($name), 'param');

			if ($name !== '') {
				// 原实现忽略写入结果：数据库异常时页面照常渲染列表，看起来已保存，
				// 实际 local_cdn_name 仍是旧值，后续 add() 的「是否已设置主节点」判断
				// 与同步标识都基于旧名称。
				if (!daocall('setting', 'add', array('local_cdn_name', $name))) {
					$this->_tpl->assign('msg', '主节点名称保存失败（数据库写入异常），设置未生效。');
				}
			}
		}

		$local_cdn_name = daocall('setting', 'get', array('local_cdn_name'));
		$page = intval($_REQUEST['page']);

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$list = daocall($this->daoname, 'pageList', array($page, $page_count, &$count));
		$total_page = ceil($count / $page_count);

		if ($total_page <= $page) {
			$page = $total_page;
		}

		$this->_tpl->assign('local_cdn_name', $local_cdn_name);
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);

		/* 自动同步状态：模板据此渲染「一键开启 / 关闭」按钮 */
		$sync = apicall('cdnPrimary', 'autoSyncStatus', array());

		if (!is_array($sync)) {
			$sync = array();
		}

		$this->_tpl->assign('auto_sync', !empty($sync['enabled']) ? 1 : 0);
		$this->_tpl->assign('auto_sync_cron', !empty($sync['cron_installed']) ? 1 : 0);
		$this->_tpl->assign('auto_sync_interval', isset($sync['interval_minutes']) ? intval($sync['interval_minutes']) : 10);
		return $this->_tpl->display('manynode/pagelist.html');
	}

	/**
	 * 一键开关 CDN 自动同步（POST status=1|0）
	 *
	 * 开关写入 setting，并立即调用 install_cron / uninstall_cron 收敛
	 * /etc/cron.d/ep_cdn_sync；容器重建后由 cronresync 自动恢复。
	 */
	public function autoSync()
	{
		$this->require_post();
		$status = isset($_REQUEST['status']) ? intval($_REQUEST['status']) : -1;

		if ($status !== 0 && $status !== 1) {
			exit('参数错误');
		}

		// 开关持久化失败时不能继续装/卸 cron 并提示成功：容器重建后 cronresync
		// 会按 setting 旧值恢复，开关看似生效、重启即回退（静默少跑同步）。
		if (!daocall('setting', 'add', array('cdn_auto_sync', $status === 1 ? '1' : '0'))) {
			audit('manynode', 'autoSync', $status === 1 ? 'on' : 'off', 'error');
			$this->_tpl->assign('msg', '自动同步开关保存失败（数据库写入异常），设置未生效。');
			return $this->pageList();
		}

		$ok = $status === 1
			? apicall('cdnPrimary', 'install_cron', array())
			: apicall('cdnPrimary', 'uninstall_cron', array());

		audit('manynode', 'autoSync', $status === 1 ? 'on' : 'off', $ok ? 'success' : 'error');

		if (!$ok) {
			$this->_tpl->assign('msg', '自动同步设置失败，请检查容器内 /etc/cron.d 是否可写。');
		}

		return $this->pageList();
	}

	/**
	 * 停用多节点（5.1.2 #3）
	 *
	 * 停用 = 移除全部辅节点（节点数回到 0，CDN 同步按 cdn.api 的 skipped 分支自动跳过）。
	 * 重新启用只需再次添加辅节点即可，不破坏「主节点名称」等基础配置。
	 * 前端「停用多节点」按钮需先确认，避免误清空全部节点。
	 */
	public function toggle()
	{
		$this->require_post();
		$nodes = daocall($this->daoname, 'get', array());

		if (!empty($nodes)) {
			foreach ($nodes as $node) {
				daocall($this->daoname, 'del', array($node['name']));
			}
			/* 节点清零后回收自动同步 cron，避免每 10 分钟空转 */
			$cron_ok = apicall('cdnPrimary', 'install_cron', array());
			$this->_tpl->assign('msg', '已停用多节点：' . count($nodes) . ' 个辅节点已移除。'
				. ($cron_ok === false ? ' 但自动同步计划任务回收失败（/etc/cron.d 不可写），请手动检查。' : ''));
		}
		else {
			$this->_tpl->assign('msg', '当前没有辅节点，多节点已处于停用状态。');
		}

		return $this->pageList();
	}
}

?>