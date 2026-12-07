<?php
needRole('admin');
class DnsdomainControl extends Control
{
	public function dnsdomainAddFrom()
	{
		return $this->_tpl->fetch('dnsdomain/from.html');
	}

	public function domainAdd()
	{
		$this->require_post();
		$json['code'] = 400;
		/* 表单字段为 domain；直接读取未提交的键在 PHP 8 会抛 Undefined array key 警告 */
		$arr['name'] = isset($_REQUEST['domain']) && is_scalar($_REQUEST['domain'])
			? trim(strval($_REQUEST['domain'])) : '';

		if ($arr['name'] == '') {
			$json['msg'] = '域名不能为空';
			exit(json_encode($json));
		}

		if (!preg_match('/^[0-9a-zA-Z][0-9a-zA-Z_-.]+?[.][a-z0-9]{1,5}$/', $arr['name'])) {
			$json['msg'] = '域名不合法';
			exit(json_encode($json));
		}

		$arr['passwd'] = isset($_REQUEST['passwd']) && is_scalar($_REQUEST['passwd'])
			? trim(strval($_REQUEST['passwd'])) : '';
		$arr['max_record'] = isset($_REQUEST['max_record']) ? intval($_REQUEST['max_record']) : 0;
		$arr['status'] = 0;

		if (!empty($_REQUEST['server']) && is_scalar($_REQUEST['server'])) {
			$arr['server'] = trim(strval($_REQUEST['server']));
		}

		if (!empty($_REQUEST['salt']) && is_scalar($_REQUEST['salt'])) {
			$arr['salt'] = trim(strval($_REQUEST['salt']));
		}

		if (@apicall('domain', 'domainAdd', array($arr))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function imLoginDomain()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$domain = trim((isset($_REQUEST['domain']) && is_scalar($_REQUEST['domain'])) ? strval($_REQUEST['domain']) : '');
		registerRole('dns', $domain);
		header('Location:/dns/index.php');
		exit();
	}

	public function domainInit()
	{
		$domain = trim((isset($_REQUEST['domain']) && is_scalar($_REQUEST['domain'])) ? strval($_REQUEST['domain']) : '');
		$json['code'] = 400;

		if (@apicall('bind', 'writeZoneFile', array($domain))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function domainDel()
	{
		$this->require_post();
		$domain = trim((isset($_REQUEST['domain']) && is_scalar($_REQUEST['domain'])) ? strval($_REQUEST['domain']) : '');
		$json['code'] = 400;

		if (@apicall('domain', 'domainDel', array($domain))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function dnsdomainPageList()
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
			case 'name':
				$where['name'] = filterParam($mode_value, 'param');
				break;

			case 'server':
				$where['server'] = filterParam($mode_value, 'param');
				break;

			default:
				break;
			}
		}

		$order = filterParam(isset($_REQUEST['order']) ? $_REQUEST['order'] : '', 'word');
		$list = daocall('domains', 'domainPageList', array($page, $page_count, &$count, $where, $order !== '' ? $order : null));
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
		return $this->_tpl->fetch('dnsdomain/pagelist.html');
	}
}

?>