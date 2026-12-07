<?php
needRole('admin');
class ServersControl extends Control
{
	public function serverAdd()
	{
		$this->require_post();
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$arr['server'] = trim((isset($_REQUEST['server']) && is_scalar($_REQUEST['server'])) ? strval($_REQUEST['server']) : '');
		$arr['master'] = intval($_REQUEST['master']);
		$arr['ns'] = trim((isset($_REQUEST['ns']) && is_scalar($_REQUEST['ns'])) ? strval($_REQUEST['ns']) : '');
		if ($arr['server'] == '' || $arr['ns'] == '') {
			exit('名称,ns/不能为空');
		}

		if (substr($arr['ns'], 0 - 1) != '.') {
			exit('NS最后请加上.,如ns.kanglesoft.com.');
		}

		if (!daocall('servers', 'serverAdd', array($arr))) {
			exit('添加失败');
		}

		exit('成功');
	}

	public function dig()
	{
		$ret = apicall('bind', 'domainDig', array($_REQUEST['domain'], $_REQUEST['node'], $_REQUEST['view']));
		$this->assign('dig', $ret);
		return $this->tools();
	}

	public function tools()
	{
		/* 这些值会回显到 form action / input value 的 HTML 属性里，先剥离
		   引号、尖括号、反斜杠与控制字符，避免反射型 XSS 与属性注入。 */
		$server = ep_strip_html_chars(isset($_REQUEST['server']) ? $_REQUEST['server'] : '');
		$domain = ep_strip_html_chars(isset($_REQUEST['domain']) ? $_REQUEST['domain'] : '');
		$view = ep_strip_html_chars(isset($_REQUEST['view']) ? $_REQUEST['view'] : '');
		$node = ep_strip_html_chars(isset($_REQUEST['node']) ? $_REQUEST['node'] : '');

		$this->assign('server', $server);
		$this->assign('domain', $domain);
		$views = daocall('views', 'viewsList', array());
		$slaves = daocall('slaves', 'slavesGet', array(
	array('server' => $server)
	));
		$nodes = array('localhost');
		// DAO 失败返回 false，foreach(false) 在 PHP 8 触发告警且节点下拉缺失。
		$slaves = is_array($slaves) ? $slaves : array();

		foreach ($slaves as $slave) {
			$nodes[] = $slave['slave'];
		}

		$this->assign('nodes', $nodes);
		$this->assign('views', $views);
		$this->assign('view', $view);
		$this->assign('node', $node);
		return $this->fetch('servers/tools.html');
	}

	public function getServers()
	{
		$servers = daocall('servers', 'serverGet', array());
		// DAO 失败返回 false：count(false) 在 PHP 8 抛 TypeError，DNS 工具页 JS 拿不到数据。
		$servers = is_array($servers) ? $servers : array();
		$count = count($servers);
		$info['count'] = $count;
		$info['servers'] = $servers;
		$info = json_encode($info);
		exit($info);
	}

	public function serverUpdate()
	{
		$this->require_post();
		$arr['ns'] = trim((isset($_REQUEST['ns']) && is_scalar($_REQUEST['ns'])) ? strval($_REQUEST['ns']) : '');
		$oldserver = trim((isset($_REQUEST['oldserver']) && is_scalar($_REQUEST['oldserver'])) ? strval($_REQUEST['oldserver']) : '');

		if ($_REQUEST['newserver']) {
			$arr['server'] = trim((isset($_REQUEST['newserver']) && is_scalar($_REQUEST['newserver'])) ? strval($_REQUEST['newserver']) : '');
		}

		if (!$arr['ns']) {
			exit('ns不能为空');
		}

		if (!$oldserver) {
			exit('服务器名称不能为空');
		}

		if (apicall('server', 'serverUpdate', array($oldserver, $arr))) {
			exit('成功');
		}

		exit('修改失败');
	}

	public function serverPageList()
	{
		$page = intval(filterParam(isset($_REQUEST['page']) ? $_REQUEST['page'] : '', 'int'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$list = daocall('servers', 'serverPageList', array($page, $page_count, &$count));
		$slaves = daocall('slaves', 'slavesGet', array());

		// 空结果集时 select() 可能返回 false：直接 foreach / count 会触发 PHP 8 告警。
		$list = is_array($list) ? $list : array();
		$slaves = is_array($slaves) ? $slaves : array();

		if (!empty($slaves)) {
			foreach ($list as &$li) {
				foreach ($slaves as $sl) {
					if ($li['server'] == $sl['server']) {
						$li['slaves'][] = $sl;
					}
				}
			}

			// 及时断开引用，避免后续复用 $li 变量时意外改写最后一个元素
			unset($li);
		}

		$total_page = (int)ceil($count / $page_count);

		if ($total_page < 1) {
			$total_page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
		}

		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);
		return $this->_tpl->fetch('servers/pagelist.html');
	}

	public function serverDel()
	{
		$this->require_post();
		$server = trim((isset($_REQUEST['server']) && is_scalar($_REQUEST['server'])) ? strval($_REQUEST['server']) : '');

		if ($server == '') {
			exit('error');
		}

		if (!apicall('server', 'serverDel', array($server))) {
			exit('删除失败');
		}

		exit('成功');
	}
}

?>