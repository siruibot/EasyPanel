<?php
needRole('admin');
class SlaveControl extends Control
{
	public function checkSlave()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$arr['slave'] = trim((isset($_REQUEST['slave']) && is_scalar($_REQUEST['slave'])) ? strval($_REQUEST['slave']) : '');
		$arr['server'] = trim((isset($_REQUEST['server']) && is_scalar($_REQUEST['server'])) ? strval($_REQUEST['server']) : '');
		$slave = daocall('slaves', 'slavesGet', array($arr));
		$json['code'] = 400;

		if (!$slave) {
			$json['msg'] = '该节点不存在';
			exit(json_encode($json));
		}

		$node['host'] = $arr['slave'];
		$node['skey'] = $slave['skey'];
		if (!$node['host'] || !$node['skey']) {
			$json['msg'] = '主节和安全码不能为空';
			exit(json_encode($json));
		}

		if ($check_result = apicall('dnssync', 'test_dns', array($node))) {
			$json['code'] = $check_result->getCode();
			$json['msg'] = (string) $check_result->get('error');
		}

		exit(json_encode($json));
	}

	public function slaveGetAll()
	{
		$slaves = daocall('slaves', 'slavesGet', array());

		// 查询失败时 DAO 可能返回 false：原实现 count(false) 在 PHP 8 抛 TypeError，
		// 联动下拉直接 500。降级为空列表并保持统一 JSON 结构。
		if (!is_array($slaves)) {
			$slaves = array();
		}

		$json['count'] = count($slaves);
		$json['slaves'] = $slaves;
		exit(json_encode($json));
	}

	public function slaveAdd()
	{
		$this->require_post();
		$arr['server'] = trim((isset($_REQUEST['server']) && is_scalar($_REQUEST['server'])) ? strval($_REQUEST['server']) : '');
		$arr['slave'] = trim((isset($_REQUEST['slave']) && is_scalar($_REQUEST['slave'])) ? strval($_REQUEST['slave']) : '');
		$arr['ns'] = trim((isset($_REQUEST['ns']) && is_scalar($_REQUEST['ns'])) ? strval($_REQUEST['ns']) : '');
		$arr['skey'] = trim((isset($_REQUEST['skey']) && is_scalar($_REQUEST['skey'])) ? strval($_REQUEST['skey']) : '');
		if ($arr['server'] == '' || $arr['slave'] == '' || $arr['ns'] == '' || $arr['skey'] == '') {
			exit('参数错误');
		}

		if (substr($arr['ns'], 0 - 1) != '.') {
			exit('域名服务器最后需要加上.(点),如ns.kanglesoft.com.');
		}

		if (!daocall('slaves', 'slaveAdd', array($arr))) {
			exit('添加失败');
		}

		exit('成功');
	}

	public function slavePageList()
	{
		$page = intval(filterParam(isset($_REQUEST['page']) ? $_REQUEST['page'] : '', 'int'));

		if ($page <= 0) {
			$page = 1;
		}

		$page_count = 20;
		$count = 0;
		$server = ep_strip_html_chars(filterParam(isset($_REQUEST['server']) ? $_REQUEST['server'] : '', 'param'));

		if ($server === '') {
			exit('请先添加主服务器');
		}

		$where_arr['server'] = $server;
		$list = daocall('slaves', 'slavePageList', array($page, $page_count, &$count, $where_arr));
		$total_page = (int)ceil($count / $page_count);

		if ($total_page < 1) {
			$total_page = 1;
		}

		if ($page > $total_page) {
			$page = $total_page;
		}

		$this->_tpl->assign('server', $server);
		$this->_tpl->assign('count', $count);
		$this->_tpl->assign('total_page', $total_page);
		$this->_tpl->assign('page', $page);
		$this->_tpl->assign('page_count', $page_count);
		$this->_tpl->assign('list', $list);
		return $this->_tpl->fetch('slave/pagelist.html');
	}

	public function slaveDel()
	{
		$this->require_post();
		$server = trim((isset($_REQUEST['server']) && is_scalar($_REQUEST['server'])) ? strval($_REQUEST['server']) : '');
		$slave = trim((isset($_REQUEST['slave']) && is_scalar($_REQUEST['slave'])) ? strval($_REQUEST['slave']) : '');
		if ($server == '' || $slave == '') {
			exit('值不能为空');
		}

		if (!daocall('slaves', 'slaveDel', array($server, $slave))) {
			exit('删除失败');
		}

		exit('成功');
	}

	public function slaveUpdate()
	{
		$this->require_post();
		$arr['server'] = trim((isset($_REQUEST['server']) && is_scalar($_REQUEST['server'])) ? strval($_REQUEST['server']) : '');
		$arr['slave'] = trim((isset($_REQUEST['slave']) && is_scalar($_REQUEST['slave'])) ? strval($_REQUEST['slave']) : '');
		$arr['ns'] = trim((isset($_REQUEST['ns']) && is_scalar($_REQUEST['ns'])) ? strval($_REQUEST['ns']) : '');
		$arr['skey'] = trim((isset($_REQUEST['skey']) && is_scalar($_REQUEST['skey'])) ? strval($_REQUEST['skey']) : '');
		$oldslave = $_REQUEST['oldslave'];

		if (!$oldslave) {
			exit('参数错误');
		}

		if ($arr['server'] == '' || $arr['slave'] == '' || $arr['ns'] == '' || $arr['skey'] == '') {
			exit('参数错误');
		}

		if (substr($arr['ns'], 0 - 1) != '.') {
			exit('域名服务器最后需要加上.(点),如ns.kanglesoft.com.');
		}

		if (apicall('slave', 'slaveUpdate', array($arr['server'], $oldslave, $arr))) {
			exit('成功');
		}

		exit('修改失败');
	}

	/**
	 * ajax
	 * Enter description here ...
	 */
	public function slaveGet()
	{
		$arr['server'] = trim((isset($_REQUEST['server']) && is_scalar($_REQUEST['server'])) ? strval($_REQUEST['server']) : '');

		if (!$arr['server']) {
			exit('请输入服务器名称');
		}

		$slaves = daocall('slaves', 'slavesGet', array($arr));
		$json['count'] = count($slaves);
		exit(json_encode($json));
	}
}

?>