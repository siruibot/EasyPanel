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
		$region = $this->normalizeRegion(ep_request_str('region'));

		if ($region === false) {
			exit('区域名称不合法（限 1-32 位字母/数字/中文/_-）');
		}

		$backup_host = $this->normalizeBackupHost(ep_request_str('backup_host'));

		if ($backup_host === false) {
			exit('备用节点 IP 格式不正确（逗号分隔，最多 8 个）');
		}

		if (!$name || !$host) {
			return $this->pageList();
		}

		/* 编辑已有节点走 UPDATE：REPLACE 会整行重写，把版本、同步状态和
		 * 同步时间一起清空，页面立刻显示「失败/未检查」。 */
		$old = daocall($this->daoname, 'get', array($name));

		if (is_array($old)) {
			$return = daocall($this->daoname, 'updateManynode', array($name, array(
				'host' => $host,
				'port' => $port,
				'skey' => $skey,
				'mem' => $mem,
				'region' => $region,
				'backup_host' => $backup_host,
			)));
			// UPDATE 未改动任何行时返回 0，不是失败；只有 SQL 异常才是 false。
			$return = ($return !== false);
		}
		else {
			$version = 0;
			$return = daocall($this->daoname, 'add', array($name, $host, $port, $skey, $mem, $region, $backup_host, $version));
		}

		if (!$return) {
			$this->_tpl->assign('msg', '增加失败');
			return $this->_tpl->fetch('msg.html');
		}

		apicall('cdnPrimary', 'sync_node', array($name));
		/* 新增辅节点后立即落地自动同步 cron（首次即可持续推送，不必等容器重启） */
		$cron_ok = apicall('cdnPrimary', 'install_cron', array());
		/* CDNBEST 行为：新增节点自动创建一个监控条目。这里同步创建 tcp 探测，
		 * 目标名固定为 cdn_<节点名>，与列表页的健康列/事件联动使用同一份数据。 */
		$probe_ok = $this->ensureNodeProbes($name, $host, $port, $backup_host);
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
	 * 区域名称：允许中英文/数字/下划线/连字符，空串表示未分组。
	 * @return string|false
	 */
	private function normalizeRegion($region)
	{
		$region = trim(is_scalar($region) ? strval($region) : '');

		if ($region === '') {
			return '';
		}

		if (!preg_match('/^[A-Za-z0-9\x{4e00}-\x{9fa5}_-]{1,32}$/u', $region)) {
			return false;
		}

		return $region;
	}

	/**
	 * 备用 IP 列表：逗号/空白分隔，去重，最多 8 个；空串表示无备用。
	 * @return string|false 归一化后的逗号分隔列表
	 */
	private function normalizeBackupHost($raw)
	{
		$raw = trim(is_scalar($raw) ? strval($raw) : '');

		if ($raw === '') {
			return '';
		}

		$parts = preg_split('/[\s,;]+/', $raw);
		$out = array();

		if (!is_array($parts)) {
			return '';
		}

		foreach ($parts as $part) {
			$part = trim(strval($part));

			if ($part === '' || in_array($part, $out, true)) {
				continue;
			}

			if (!preg_match('/^[A-Za-z0-9_.\-:]{1,253}$/', $part)) {
				return false;
			}

			$out[] = $part;

			if (count($out) > 8) {
				return false;
			}
		}

		return implode(',', $out);
	}

	/**
	 * 为新增/修改的辅节点创建（或刷新）默认 tcp 探测目标。
	 * 对齐 CDNBEST「每增加一个节点自动创建监控条目」：主 IP 目标名
	 * cdn_<节点名>，备用 IP 依次为 cdn_<节点名>_2/_3…；同时清理已从
	 * 备用列表移除的旧目标。节点已有同名目标时由 saveTarget 保留判抖历史。
	 */
	private function ensureNodeProbes($name, $host, $port, $backup_host = '')
	{
		$port = intval($port);

		if ($port <= 0) {
			$port = 3312;
		}

		$hosts = array(trim(strval($host)));
		$backups = explode(',', strval($backup_host));

		foreach ($backups as $backup) {
			$backup = trim($backup);

			if ($backup !== '' && !in_array($backup, $hosts, true)) {
				$hosts[] = $backup;
			}
		}

		$ok = true;
		$desired = array();
		$index = 0;

		foreach ($hosts as $target_host) {
			$probe_name = $index === 0 ? 'cdn_' . $name : 'cdn_' . $name . '_' . ($index + 1);
			$desired[$probe_name] = true;

			if (!apicall('healthprobe', 'saveTarget', array(array(
				'name' => $probe_name,
				'type' => 'tcp',
				'host' => $target_host,
				'port' => $port,
				'node' => $name,
				'cycle' => 1,
				'timeout' => 3,
				'enabled' => 1,
			)))) {
				$ok = false;
			}

			$index++;
		}

		$targets = daocall('healthnode', 'listAll', array());

		if (is_array($targets)) {
			foreach ($targets as $target) {
				if (!is_array($target) || !isset($target['name'], $target['node'])) {
					continue;
				}

				if (strval($target['node']) !== $name) {
					continue;
				}

				$target_name = strval($target['name']);

				/* 只清理本函数自动生成的 cdn_<节点名>[_N]；管理员手工为该节点
				 * 建的探测目标（node 字段相同但名字不同）必须保留。 */
				if (!preg_match('/^cdn_' . preg_quote($name, '/') . '(_[0-9]+)?$/', $target_name)
					|| isset($desired[$target_name])) {
					continue;
				}

				if (!daocall('healthnode', 'del', array($target_name))) {
					$ok = false;
				}
			}
		}

		return $ok;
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
		$filter_region = $this->normalizeRegion(ep_request_str('region'));

		if ($filter_region === false) {
			$filter_region = '';
		}

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$list = daocall($this->daoname, 'pageList', array($page, $page_count, &$count, $filter_region));
		$total_page = (int)ceil($count / $page_count);

		/* 页码越界时原实现只把 $page 改成最后一页，列表却是按越界页查出来的
		 * 空数组：URL 手工改成 page=999 会看到「999→3/3」但一条记录都没有。
		 * 这里先回写页码再重查一次；无记录时统一按 1/1 展示。 */
		if ($total_page < 1) {
			$total_page = 1;
			$page = 1;
		}
		elseif ($page > $total_page) {
			$page = $total_page;
			$list = daocall($this->daoname, 'pageList', array($page, $page_count, &$count, $filter_region));
		}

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

				if (!isset($health[$node_name])) {
					$health[$node_name] = array('status' => 0, 'latency' => 0, 'lastcheck' => 0, 'up' => false);
				}

				$status = intval($target['status']);
				$latency = intval($target['latency']);
				$lastcheck = intval($target['lastcheck']);

				if ($status === 1) {
					$health[$node_name]['up'] = true;

					/* 主备 IP 取更优（更低）的延迟展示 */
					if ($health[$node_name]['latency'] === 0 || ($latency > 0 && $latency < $health[$node_name]['latency'])) {
						$health[$node_name]['latency'] = $latency;
					}
				}

				if ($lastcheck > $health[$node_name]['lastcheck']) {
					$health[$node_name]['lastcheck'] = $lastcheck;
				}
			}

			foreach ($health as $node_name => $agg) {
				$health[$node_name]['status'] = $agg['up'] ? 1 : 0;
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

		$this->_tpl->assign('local_cdn_name', $local_cdn_name);
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);
		$this->_tpl->assign('filter_region', $filter_region);
		$regions = daocall($this->daoname, 'regions', array());
		$this->_tpl->assign('regions', is_array($regions) ? $regions : array());
		$this->_tpl->assign('master_version', get_number_version());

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
	 * 按区域同步：只把站点推送到指定区域内的辅节点（CDNBEST 区域分组语义）。
	 */
	public function syncRegion()
	{
		$this->require_post();
		$region = $this->normalizeRegion(ep_request_str('region'));

		if ($region === false || $region === '') {
			$this->_tpl->assign('msg', '请选择要同步的区域。');
			return $this->pageList();
		}

		ob_start();
		$result = apicall('cdnPrimary', 'sync_region', array($region));
		$noise = ob_get_clean();

		if (!is_array($result)) {
			audit('manynode', 'syncRegion', $region, 'error');
			$this->_tpl->assign('msg', '区域同步失败：CDN 同步接口返回异常。');
			return $this->pageList();
		}

		if (!empty($result['skipped'])) {
			$this->_tpl->assign('msg', '区域「' . $region . '」下没有可用辅节点，未同步。');
			return $this->pageList();
		}

		$ok = isset($result['ok']) ? intval($result['ok']) : 0;
		$failed = isset($result['failed']) ? intval($result['failed']) : 0;
		$msg = '区域「' . $region . '」同步完成：成功 ' . $ok . ' 个节点，失败 ' . $failed . ' 个节点。';

		if (!empty($result['errors']) && is_array($result['errors'])) {
			$msg .= ' ' . implode('；', array_slice($result['errors'], 0, 3));
		}

		audit('manynode', 'syncRegion', $region, $failed === 0 ? 'success' : 'error', array(
			'ok' => $ok,
			'failed' => $failed,
			'noise' => substr($noise, 0, 256),
		));
		$this->_tpl->assign('msg', $msg);
		return $this->pageList();
	}

	/**
	 * 检查全部辅节点版本（主备 IP 自动选择可用线路）。
	 */
	public function checkVersions()
	{
		$this->require_post();
		ob_start();
		$result = apicall('cdnPrimary', 'check_versions', array());
		ob_end_clean();

		if (!is_array($result)) {
			$this->_tpl->assign('msg', '版本检查失败：接口返回异常。');
			return $this->pageList();
		}

		$ok = isset($result['ok']) ? intval($result['ok']) : 0;
		$failed = isset($result['failed']) ? intval($result['failed']) : 0;
		$outdated = isset($result['outdated']) ? intval($result['outdated']) : 0;
		$msg = '版本检查完成：可达 ' . $ok . ' 个，不可达 ' . $failed . ' 个，落后 ' . $outdated . ' 个。';

		if (!empty($result['errors']) && is_array($result['errors'])) {
			$msg .= ' ' . implode('；', array_slice($result['errors'], 0, 3));
		}

		audit('manynode', 'checkVersions', 'all', $failed === 0 ? 'success' : 'error', array(
			'ok' => $ok,
			'failed' => $failed,
			'outdated' => $outdated,
		));
		$this->_tpl->assign('msg', $msg);
		return $this->pageList();
	}

	/**
	 * 一键升级：触发各辅节点执行数据库结构升级并回写新版本。
	 * 节点代码本身仍随镜像更新；本动作补上 CDNBEST 的「一键升级节点」闭环。
	 */
	public function upgradeNodes()
	{
		$this->require_post();
		ob_start();
		$result = apicall('cdnPrimary', 'upgrade_nodes', array());
		ob_end_clean();

		if (!is_array($result)) {
			$this->_tpl->assign('msg', '一键升级失败：接口返回异常。');
			return $this->pageList();
		}

		if (!empty($result['skipped'])) {
			$this->_tpl->assign('msg', '未配置辅节点，无需升级。');
			return $this->pageList();
		}

		$ok = isset($result['ok']) ? intval($result['ok']) : 0;
		$failed = isset($result['failed']) ? intval($result['failed']) : 0;
		$upgraded = isset($result['upgraded']) ? intval($result['upgraded']) : 0;
		$msg = '一键升级完成：成功 ' . $ok . ' 个节点（其中 ' . $upgraded . ' 个执行了结构升级），失败 ' . $failed . ' 个。';

		if (!empty($result['errors']) && is_array($result['errors'])) {
			$msg .= ' ' . implode('；', array_slice($result['errors'], 0, 3));
		}

		audit('manynode', 'upgradeNodes', 'all', $failed === 0 ? 'success' : 'error', array(
			'ok' => $ok,
			'failed' => $failed,
			'upgraded' => $upgraded,
		));
		$this->_tpl->assign('msg', $msg);
		return $this->pageList();
	}

	/**
	 * 解析主机名为全部 IP（A + AAAA）；主机本身是 IP 字面量时原样返回。
	 *
	 * 原解析检查只认 IPv4：IPv6 节点地址 `filter_var(..., FILTER_FLAG_IPV4)`
	 * 判假后交给 gethostbynamel()，而该函数对 IPv6 字面量恒返回 false，
	 * 于是纯 IPv6 节点会被误判为「没有可用的辅节点 IP」。
	 *
	 * @param mixed $host
	 * @return array
	 */
	private function resolveHostIps($host)
	{
		$host = is_scalar($host) ? trim(strval($host)) : '';

		if ($host === '') {
			return array();
		}

		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return array($host);
		}

		$ips = array();
		$resolved = @gethostbynamel($host);

		if (is_array($resolved)) {
			$ips = $resolved;
		}

		if (function_exists('dns_get_record')) {
			$aaaa = @dns_get_record($host, DNS_AAAA);

			if (is_array($aaaa)) {
				foreach ($aaaa as $record) {
					if (is_array($record) && isset($record['ipv6']) && $record['ipv6'] !== '') {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}

		return array_values(array_unique($ips));
	}

	/**
	 * 检查 CDN 站点域名解析：域名应指向至少一个辅节点 IP（CDNBEST 检查解析）。
	 * 节点与域名均按 A + AAAA 解析，IPv4/IPv6 统一比对，结果只读展示。
	 */
	public function checkResolution()
	{
		$this->require_post();
		@set_time_limit(180);
		$ips = array();
		$nodes = daocall($this->daoname, 'get');

		if (is_array($nodes)) {
			foreach ($nodes as $node) {
				if (!is_array($node)) {
					continue;
				}

				$hosts = array();

				if (!empty($node['host'])) {
					$hosts[] = trim(strval($node['host']));
				}

				if (!empty($node['backup_host'])) {
					foreach (explode(',', strval($node['backup_host'])) as $host) {
						$hosts[] = trim($host);
					}
				}

				foreach ($hosts as $host) {
					foreach ($this->resolveHostIps($host) as $ip) {
						$ips[$ip] = true;
					}
				}
			}
		}

		if (count($ips) === 0) {
			$this->_tpl->assign('msg', '没有可用的辅节点 IP，无法检查解析。请先添加节点或确认节点 IP 可解析。');
			return $this->pageList();
		}

		/* IPv6 存在多种等价写法（2001:db8::1 / 2001:0db8:0:0::1），
		 * 直接字符串比较会漏判；统一转成 inet_pton 的二进制形式再比对。 */
		$ip_keys = array();

		foreach (array_keys($ips) as $ip) {
			$bin = @inet_pton($ip);
			$ip_keys[$bin === false ? $ip : $bin] = true;
		}

		$vhosts = daocall('vhost', 'listVhost', array(null, 'rows', array('name', 'cdn')));
		$report = array();
		$checked = 0;
		$matched = 0;
		$mismatched = 0;
		$failed = 0;

		/* 先筛出需要检查的站点，再一次性批量取域名，避免逐站点查询的 N+1。 */
		$candidates = array();

		if (is_array($vhosts)) {
			foreach ($vhosts as $vhost) {
				if (!is_array($vhost) || empty($vhost['name']) || empty($vhost['cdn'])
					|| strpos(strval($vhost['name']), '@') === 0) {
					continue;
				}

				$candidates[strval($vhost['name'])] = true;
			}
		}

		$domain_map = count($candidates) > 0
			? daocall('vhostinfo', 'getDomainMap', array(array_keys($candidates)))
			: array();
		$domain_map = is_array($domain_map) ? $domain_map : array();

		foreach ($candidates as $vhost_name => $unused) {
			if (!isset($domain_map[$vhost_name]) || !is_array($domain_map[$vhost_name])) {
				continue;
			}

			$domains = $domain_map[$vhost_name];

			foreach ($domains as $domain) {
				if (!is_array($domain) || !isset($domain['name'])) {
					continue;
				}

				$name = strval($domain['name']);

				if (!preg_match('/^[A-Za-z0-9*_.\-]{1,253}$/', $name)) {
					continue;
				}

				/* 泛解析域名（*.example.com）无法直接做 A 记录查询：
				 * gethostbynamel('*.example.com') 恒为 false，原实现会把
				 * 每个泛域名都计成「解析失败」，误导管理员。直接跳过。 */
				if (strpos($name, '*') !== false) {
					continue;
				}

				$checked++;
				/* 同时查 A/AAAA：IPv6-only 的 CDN 站点原实现恒判「解析失败」。 */
				$resolved = $this->resolveHostIps($name);

				if (count($resolved) === 0) {
					$status = 'fail';
					$failed++;
					$resolved_text = '解析失败';
				}
				else {
					$hit = array();

					foreach ($resolved as $ip) {
						$bin = @inet_pton($ip);

						if (isset($ip_keys[$bin === false ? $ip : $bin])) {
							$hit[] = $ip;
						}
					}

					if (count($hit) > 0) {
						$status = 'ok';
						$matched++;
						$resolved_text = implode(', ', $hit);
					}
					else {
						$status = 'bad';
						$mismatched++;
						$resolved_text = implode(', ', $resolved);
					}
				}

				$report[] = array(
					'vhost' => strval($vhost_name),
					'domain' => $name,
					'status' => $status,
					'resolved' => $resolved_text,
				);

				if ($checked >= 200) {
					break 2;
				}
			}
		}

		$this->_tpl->assign('resolve_report', $report);
		$this->_tpl->assign('resolve_summary', array(
			'checked' => $checked,
			'ok' => $matched,
			'bad' => $mismatched,
			'fail' => $failed,
			'ips' => count($ips),
		));
		$this->_tpl->assign('msg', '解析检查完成：共检查 ' . $checked . ' 个域名，指向 CDN 节点 ' . $matched
			. ' 个，指向其他 IP ' . $mismatched . ' 个，解析失败 ' . $failed . ' 个。');
		audit('manynode', 'checkResolution', 'all', 'success', array('checked' => $checked, 'bad' => $mismatched, 'fail' => $failed));
		return $this->pageList();
	}

	/**
	 * 升级单个辅节点（行内「升级」按钮）。
	 */
	public function upgradeNode()
	{
		$this->require_post();
		$name = ep_request_str('name');
		ob_start();
		$result = apicall('cdnPrimary', 'upgrade_node', array($name));
		ob_end_clean();

		if (!is_array($result) || empty($result['ok'])) {
			$error = is_array($result) && isset($result['error']) ? $result['error'] : '接口返回异常';
			audit('manynode', 'upgradeNode', $name, 'error', array('error' => $error));
			$this->_tpl->assign('msg', '节点「' . $name . '」升级失败：' . $error);
			return $this->pageList();
		}

		$upgraded = isset($result['upgraded']) ? intval($result['upgraded']) : 0;
		$msg = '节点「' . $name . '」升级完成' . ($upgraded ? '（已执行结构升级）' : '（已是当前版本）') . '。';
		audit('manynode', 'upgradeNode', $name, 'success', array('upgraded' => $upgraded));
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