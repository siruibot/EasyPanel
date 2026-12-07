<?php
needRole('admin');
class ViewsControl extends Control
{
	public function viewsAddFrom()
	{
		return $this->_tpl->fetch('views/from.html');
	}

	// 处理「增加 DNS 线路」表单：views 表的 id 为 UNIQUE NOT NULL 且非自增，
	// 手工新增需自行分配一个未占用的 id，否则 SQLite 会因 NOT NULL 拒绝写入。
	public function viewsAdd()
	{
		$name = isset($_REQUEST['name']) && is_scalar($_REQUEST['name']) ? trim(strval($_REQUEST['name'])) : '';
		$desc = isset($_REQUEST['desc']) && is_scalar($_REQUEST['desc']) ? trim(strval($_REQUEST['desc'])) : '';
		$key = isset($_REQUEST['key']) && is_scalar($_REQUEST['key']) ? trim(strval($_REQUEST['key'])) : '';

		if ($name === '' || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
			exit('线路名称只能包含字母、数字或下划线');
		}

		// key 会写进 named.conf 的 secret 字符串；只接受标准 Base64，
		// 同时避免数组参数在 PHP 8 的 trim() 中触发 TypeError。
		if (!preg_match('/^[A-Za-z0-9+\/=]{16,512}$/', $key)) {
			exit('key 必须是 16-512 位 Base64 字符');
		}

		$list = daocall('views', 'viewsList', array());
		$next_id = 1;

		if (is_array($list)) {
			foreach ($list as $row) {
				$id = intval(isset($row['id']) ? $row['id'] : 0);

				if ($id >= $next_id) {
					$next_id = $id + 1;
				}
			}
		}

		$arr = array('id' => $next_id, 'name' => $name, 'desc' => $desc, 'key' => $key);

		if (!daocall('views', 'viewsAdd', array($arr))) {
			exit('添加失败');
		}

		exit('成功');
	}

	public function getViewVersion()
	{
		$json = apicall('dnssync', 'getVersion', array());
		exit(json_encode($json));
	}

	public function viewsSync()
	{
		$step = intval($_REQUEST['step']);
		$bind_dir = apicall('bind', 'getBindDir', array());

		if (!file_exists($bind_dir . 'sbin/named')) {
			exit('请先安装bind');
		}

		$server = daocall('servers', 'serverGet', array());
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError，同步入口直接 500。
		$server = is_array($server) ? $server : array();

		if (count($server) <= 0) {
			exit('未添加DNS服务器');
		}

		switch ($step) {
		case 1:
			if (@!apicall('dnssync', 'syncViewAndIp', array())) {
				exit('失败');
			}

			break;

		case 2:
			if (@!apicall('bind', 'bindInit', array(false))) {
				exit('失败');
			}

			break;

		case 3:
			if (@!apicall('dnssync', 'syncAllInit', array())) {
				exit('失败');
			}

			break;

		default:
			break;
		}

		exit('成功');
	}

	public function viewsPageList()
	{
		$page = intval(filterParam(isset($_REQUEST['page']) ? $_REQUEST['page'] : '', 'int'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$list = daocall('views', 'viewsPageList', array($page, $page_count, &$count));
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
		return $this->_tpl->fetch('views/pagelist.html');
	}
}

?>