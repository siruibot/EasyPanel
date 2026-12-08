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
			/* addlocal.html 直接输出 {{$local_cdn_name}}；未配置主节点名时不赋值
			 * 会触发 PHP 8 未定义变量告警。 */
			$this->_tpl->assign('local_cdn_name', '');
			return $this->_tpl->fetch('manynode/addlocal.html');
		}

		$name = ep_request_str('name');

		if ($name !== '') {
			$node = daocall($this->daoname, 'get', array($name));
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
		$nodename = ep_request_str('name');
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
		// addlocal.html 直接输出该变量；未配置时也要给空串，避免 PHP 8 告警。
		$this->_tpl->assign('local_cdn_name', $local_cdn_name ? $local_cdn_name : '');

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
		$name = ep_request_str('local_cdn_name');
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
		if (apicall('cdnPrimary', 'sync_node', array(ep_request_str('name'))) === false) {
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
		$name = ep_request_str('name');

		if (!preg_match('/^[0-9a-z]{2,15}$/', $name)) {
			exit('节点名称请用数字和字母的集合');
		}

		$host = ep_request_str('host');
		$port = intval(ep_request_str('port'));
		$skey = ep_request_str('skey');
		$mem = ep_request_str('mem');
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
		/* CDNBEST 行为：新增节点自动创建一个监控条目。这里同步创建 tcp 探测，
		 * 目标名固定为 cdn_<节点名>，与列表页的健康列/事件联动使用同一份数据。 */
		$probe_ok = $this->ensureNodeProbe($name, $host, $port);
		/* 审计入口：辅节点新增/替换（detail 不含 skey 原文） */
		audit('manynode', 'add', $name, 'success', array('host' => $host, 'port' => $port));

		// 只写日志不提示时，/etc/cron.d 不可写会让自动同步静默失效；
		// 模板已渲染 $msg。
		$warnings = array();

		if ($cron_ok === false) {
			$warnings[] = '自动同步计划任务安装失败（/etc/cron.d 不可写），请稍后在本页重新开启自动同步。';
		}

		if ($probe_ok === false) {
			$warnings[] = '自动健康探测目标创建失败，可在「健康探测」页手动添加。';
		}

		if (count($warnings) > 0) {
			$this->_tpl->assign('msg', '辅节点已添加，但' . implode(' ', $warnings));
		}

		return $this->pageList();
	}

	public function syncDelNodeCdn()
	{
		$node['name'] = ep_request_str('name');
		$node['skey'] = ep_request_str('skey', '', null, false);
		$node['host'] = ep_request_str('host');
		$node['port'] = ep_request_str('port') ?: 3312;

		if ($node['name'] === '' || $node['host'] === '' || $node['skey'] === '') {
			return false;
		}
		apicall('cdn', 'del_node', array($node));
	}

	/**
	 * 为新增/修改的辅节点创建（或刷新）默认 tcp 探测目标。
	 * 对齐 CDNBEST「每增加一个节点自动创建监控条目」：目标名 cdn_<节点名>，
	 * 主机/端口取节点连接参数；节点已有同名目标时由 saveTarget 保留判抖历史。
	 */
	private function ensureNodeProbe($name, $host, $port)
	{
		$port = intval($port);

		if ($port <= 0) {
			$port = 3312;
		}

		return apicall('healthprobe', 'saveTarget', array(array(
			'name' => 'cdn_' . $name,
			'type' => 'tcp',
			'host' => $host,
			'port' => $port,
			'node' => $name,
			'cycle' => 1,
			'timeout' => 3,
			'enabled' => 1,
		)));
	}

	/**
	 * 删除与辅节点关联的全部探测目标（节点已不存在，保留目标只会持续报 down）。
	 */
	private function removeNodeProbes($name)
	{
		$targets = daocall('healthnode', 'listAll', array());

		if (!is_array($targets)) {
			return true;
		}

		$ok = true;

		foreach ($targets as $target) {
			if (!is_array($target) || !isset($target['name'], $target['node'])) {
				continue;
			}

			if (strval($target['node']) !== $name) {
				continue;
			}

			if (!daocall('healthnode', 'del', array($target['name']))) {
				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * 删除
	 * Enter description here ...
	 */
	public function del()
	{
		$this->require_post();
		$name = ep_request_str('name');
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
		$probe_ok = true;

		if ($return) {
			$cron_ok = apicall('cdnPrimary', 'install_cron', array());
			// 节点已删除，关联的自动/手工探测目标继续保留只会持续报 down。
			$probe_ok = $this->removeNodeProbes($name);
		}

		/* 审计入口：辅节点删除。host 以 rawurlencode 后的形态入日志
		 * （与回显 script URL 一致，验收可 grep '%20' 等转义段），不记录 skey 原文 */
		audit('manynode', 'del', rawurlencode($name), $return ? 'success' : 'error', array('host' => is_array($node) ? rawurlencode($node['host']) : ''));

		// 回收 cron 失败时旧任务仍在，会在节点已删除后每轮空转失败；
		// 原实现忽略返回值，管理员只能靠日志发现。
		$warnings = array();

		if ($return && $cron_ok === false) {
			$warnings[] = '自动同步计划任务回收失败（/etc/cron.d 不可写），任务可能继续空转，请手动检查。';
		}

		if ($return && $probe_ok === false) {
			$warnings[] = '关联健康探测目标清理失败，请在「健康探测」页手动删除。';
		}

		if (count($warnings) > 0) {
			$this->_tpl->assign('msg', '辅节点已删除，但' . implode(' ', $warnings));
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
			$name = ep_request_str('local_cdn_name');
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
		$page = intval(ep_request_str('page'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$list = daocall($this->daoname, 'pageList', array($page, $page_count, &$count));
		$total_page = ceil($count / $page_count);

		/* 对齐 CDNBEST 的集中节点监控：多节点列表直接展示健康探测结果。
		 * health_node 以「探测目标名」为主键、node 字段关联辅节点名；同一节点
		 * 可能配了多个目标，优先展示 down 的那条（更能反映节点可用性）。 */
		$health = array();
		$targets = daocall('healthnode', 'listAll', array());

		if (is_array($targets)) {
			foreach ($targets as $target) {
				if (!is_array($target) || empty($target['node'])) {
					continue;
				}

				$node_name = strval($target['node']);

				if (!isset($health[$node_name])
					|| (intval($health[$node_name]['status']) === 1 && intval($target['status']) === 0)) {
					$health[$node_name] = $target;
				}
			}
		}

		if (is_array($list)) {
			foreach ($list as $key => $row) {
				$node_name = isset($row['name']) ? strval($row['name']) : '';
				$h = ($node_name !== '' && isset($health[$node_name])) ? $health[$node_name] : null;
				$list[$key]['health_status'] = $h ? intval($h['status']) : -1;
				$list[$key]['health_latency'] = $h ? intval($h['latency']) : 0;
				$list[$key]['health_lastcheck'] = $h ? intval($h['lastcheck']) : 0;
			}
		}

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
	 * 一键同步全部辅节点（CDNBEST 集中管控：规则改完一次触发所有节点生效）。
	 * sync_all() 内部会对不可达/旧版本节点 echo 警告，先缓冲避免混进页面 HTML。
	 */
	public function syncAll()
	{
		$this->require_post();
		ob_start();
		$result = apicall('cdnPrimary', 'sync_all', array());
		$noise = ob_get_clean();

		if (!is_array($result)) {
			audit('manynode', 'syncAll', 'all', 'error', array('noise' => substr($noise, 0, 256)));
			$this->_tpl->assign('msg', '全量同步失败：CDN 同步接口返回异常。');
			return $this->pageList();
		}

		if (!empty($result['skipped'])) {
			$this->_tpl->assign('msg', '未配置辅节点，无需同步。');
			return $this->pageList();
		}

		$ok = isset($result['ok']) ? intval($result['ok']) : 0;
		$failed = isset($result['failed']) ? intval($result['failed']) : 0;
		$msg = '全量同步完成：成功 ' . $ok . ' 个节点，失败 ' . $failed . ' 个节点。';

		if (!empty($result['errors']) && is_array($result['errors'])) {
			$msg .= ' ' . implode('；', array_slice($result['errors'], 0, 3));
		}

		audit('manynode', 'syncAll', 'all', $failed === 0 ? 'success' : 'error', array(
			'ok' => $ok,
			'failed' => $failed,
			'noise' => substr($noise, 0, 256),
		));
		$this->_tpl->assign('msg', $msg);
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
				// 与单节点删除保持一致：清掉关联探测目标，避免停用后持续报 down。
				$this->removeNodeProbes($node['name']);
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