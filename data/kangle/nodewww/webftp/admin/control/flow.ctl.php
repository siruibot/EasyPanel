<?php
needRole('admin');
load_lib('pub:flow');
class FlowControl extends control
{
	public function flowSort()
	{
		$flowobj = new flow('global.db');

		if (!is_object($flowobj)) {
			trigger_error('没有这个库文件');
			return false;
		}

		$time = date('YmdH', time());
		$t_type = filterParam(isset($_REQUEST['t']) ? $_REQUEST['t'] : '', 'word');

		switch ($t_type) {
		case 'day':
			$t = substr($time, 0, 8);
			$table = 'flow_day';
			$data = '当天';
			break;

		case 'month':
			$t = substr($time, 0, 6);
			$table = 'flow_month';
			$data = '当月';
			break;

		default:
			$t_type = 'day';
			$t = substr($time, 0, 8);
			$table = 'flow_day';
			$data = '当天';
			break;
		}

		$page = intval(ep_request_str('page')) ?: 1;
		$count = intval(filterParam(isset($_REQUEST['count']) ? $_REQUEST['count'] : '', 'int'));

		if ($count < 1) {
			$count = 25;
		}

		$flows = $flowobj->getAll($table, $t, $count);

		if (!is_array($flows)) {
			$flows = array();
		}

		$this->_tpl->assign('data', $data);
		$this->_tpl->assign('t', $t_type);
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('flows', $flows);
		$this->_tpl->assign('date', isset($flows[0]['t']) ? $flows[0]['t'] : '');
		return $this->_tpl->display('flow/sort.html');
	}
}

?>