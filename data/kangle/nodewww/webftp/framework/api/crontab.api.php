<?php
class CrontabAPI extends API
{
	/**
	 * 每日运行
	 */
	public function runDay()
	{
		daocall('vhost', 'expireUser');
		/* 节点清单来自 node.cfg.php（$GLOBALS['node_cfg']），本仓库没有 nodes DAO；
		 * 原 daocall 会因 Class not found 让每日任务整体致命退出。 */
		$nodes = (isset($GLOBALS['node_cfg']) && is_array($GLOBALS['node_cfg'])) ? $GLOBALS['node_cfg'] : array();

		if (!is_array($nodes)) {
			return true;
		}

		$ok = true;

		foreach ($nodes as $node) {
			// 单个节点失败不应中断其余节点，但必须让 cron 看到失败。
			if ($this->reloadNode($node) === false) {
				$ok = false;
			}
		}

		return $ok;
	}

	public function runHour()
	{
		return true;
	}

	private function reloadNode($node)
	{
		$whm = apicall('nodes', 'makeWhm2', array($node['host'], $node['port'], $node['user'], $node['passwd']));
		$whmCall = new WhmCall('core.whm', 'reload_all_vh');
		return $whm->call($whmCall, 10);
	}
}

?>