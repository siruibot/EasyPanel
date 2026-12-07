<?php
class WhmAPI extends API
{
	public function __construct()
	{
		load_lib('pub:whm');
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function refreshTemplete($host)
	{
		/* 节点来自 node.cfg.php；本仓库没有 nodes / vhosttemplete DAO，
		 * 原实现会对不存在的数据表调用 daocall 并直接致命。这里只做节点连通性校验。 */
		$node = (isset($GLOBALS['node_cfg'][$host]) && is_array($GLOBALS['node_cfg'][$host]))
			? $GLOBALS['node_cfg'][$host] : null;

		if (!$node) {
			return false;
		}

		$whm = new WhmClient();

		if (!isset($node['user'], $node['passwd'], $node['host'], $node['port'])) {
			return false;
		}

		$whm->setAuth($node['user'], $node['passwd']);
		$whm->setWhmUrl('http://' . $node['host'] . ':' . $node['port'] . '/core.whm');
		$call = new WhmCall('list_tvh');

		return $whm->call($call) ? true : false;
	}
}

?>