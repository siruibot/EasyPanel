<?php
needRole('admin');
class RecordControl extends Control
{
	public function recordDel()
	{
		$arr['id'] = intval($_REQUEST['id']);
		$arr['domain'] = trim($_REQUEST['domain']);
		$arr['name'] = trim($_REQUEST['name']);

		if (!$arr['name']) {
			$arr['name'] = '@';
		}

		if (!apicall('record', 'recordDel', array($arr))) {
			exit('删除失败');
		}

		exit('成功');
	}

	public function domainDig()
	{
		$domain = $_REQUEST['name'] . '.' . $_REQUEST['domain'];
		$json['code'] = 404;

		if (!$domain) {
			exit(json_encode($json));
		}

		$dig = apicall('bind', 'domainDig', array($domain));

		if ($dig === false) {
			$json['code'] = 400;
			exit(json_encode($json));
		}

		$json['code'] = 200;
		$json['dig'] = $dig;
		exit(json_encode($json));
	}

	public function recordPageList()
	{
		$page = intval(filterParam(isset($_REQUEST['page']) ? $_REQUEST['page'] : '', 'int'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$where = null;
		$mode = filterParam(isset($_REQUEST['mode']) ? $_REQUEST['mode'] : '', 'word');
		$mode_value = isset($_REQUEST['mode_value']) ? $_REQUEST['mode_value'] : '';

		if ($mode) {
			switch ($mode) {
			case 'id':
				$where['id'] = intval(filterParam($mode_value, 'int'));
				break;

			case 'domain':
				$where['domain'] = filterParam($mode_value, 'param');
				break;

			case 'view':
				$where['view'] = filterParam($mode_value, 'param');
				break;

			default:
				break;
			}
		}

		// 参数名为 order（与模板分页链接一致）；历史拼写 roder 从未被任何页面提交。
		$order = filterParam(isset($_REQUEST['order']) ? $_REQUEST['order'] : '', 'word');
		$list = daocall('records', 'recordPageList', array($page, $page_count, &$count, $where, $order !== '' ? $order : null));
		$total_page = (int)ceil($count / $page_count);

		if ($total_page < 1) {
			$total_page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
		}

		$this->_tpl->assign('order', $order);

		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);
		return $this->_tpl->fetch('record/pagelist.html');
	}
}

?>