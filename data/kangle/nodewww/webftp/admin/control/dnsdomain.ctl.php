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
		/* 域名大小写不敏感，统一小写后再落库/写 zone 文件。 */
		$arr['name'] = strtolower(ep_request_str('domain'));

		if ($arr['name'] == '') {
			$json['msg'] = '域名不能为空';
			exit(json_encode($json));
		}

		/* 原字符类把连字符放在点号之前，构成倒序区间，preg_match 直接编译失败
		 * 返回 false，任何域名都被判「不合法」。改为把连字符放到末尾；
		 * 顶级域长度放宽到 63（museum/accountant 等已远超 5 位）。 */
		if (!preg_match('/^[0-9a-z][0-9a-z_.-]*\.[0-9a-z]{2,63}$/', $arr['name'])) {
			$json['msg'] = '域名不合法';
			exit(json_encode($json));
		}

		$arr['passwd'] = ep_request_str('passwd');
		$arr['max_record'] = intval(ep_request_str('max_record'));
		$arr['status'] = 0;
		$server = ep_request_str('server');
		$salt = ep_request_str('salt');

		if ($server !== '') {
			$arr['server'] = $server;
		}

		if ($salt !== '') {
			$arr['salt'] = $salt;
		}

		if (@apicall('domain', 'domainAdd', array($arr))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function imLoginDomain()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$domain = ep_request_str('domain');

		/* 缺少 domain 时 registerRole('dns','') 会因 isRole() 判空失败抛异常，
		 * 直接变成 500；这里先拒绝非法入口。 */
		if ($domain === '') {
			exit('参数错误');
		}

		registerRole('dns', $domain);
		header('Location:/dns/index.php');
		exit();
	}

	public function domainInit()
	{
		$this->require_post();
		$domain = ep_request_str('domain');
		$json['code'] = 400;

		if (@apicall('bind', 'writeZoneFile', array($domain))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function domainDel()
	{
		$this->require_post();
		$domain = ep_request_str('domain');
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