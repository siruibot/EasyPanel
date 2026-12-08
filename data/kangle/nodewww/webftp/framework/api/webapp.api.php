<?php
class WebappAPI extends API
{
	// 远端 Whm 交互失败时写入错误信息。未声明会在 PHP 8.2+ 触发
	// "Creation of dynamic property" 弃用告警（getInfo 的失败分支必走）。
	public $err_msg = '';

	public function getDomainInfo($vhost)
	{
		$node = apicall('vhost', 'getNode', array($vhost));

		if (!$node) {
			return false;
		}

		$whm = apicall('nodes', 'makeWhm', array($node));

		// 节点配置缺失时 makeWhm() 返回 false，直接 ->call() 在 PHP 8 致命。
		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'info_domain');
		$whmCall->addParam('name', $vhost);
		return $whm->call($whmCall, 10);
	}

	public function getPhyDir($vhost, $domain, $dir)
	{
		$node = apicall('vhost', 'getNode', array($vhost));

		if (!$node) {
			return false;
		}

		$whm = apicall('nodes', 'makeWhm', array($node));

		if (!$whm) {
			return false;
		}

		$whmCall = new WhmCall('core.whm', 'info_vh');
		$whmCall->addParam('name', $vhost);
		$result = $whm->call($whmCall, 10);

		if (!$result) {
			return false;
		}

		$add_dir = $result->get('add_dir');
		// get() 在节点缺失时返回 false，直接 explode() 会拿到 bool；
		// 统一转成字符串再拆分，避免 PHP 8 类型告警污染 JSON/XML 响应。
		$hosts = (string) $result->get('host');
		$host = explode("\n", $hosts);
		$finded = false;

		foreach ($host as $h) {
			$hi = explode('|', $h);

			// 远端 host 行格式为「域名|目录」；缺分隔符时 $hi[1] 未定义，
			// PHP 8 读未定义下标会告警，且 $subdir 为空会让安装目录算错。
			if (isset($hi[0]) && trim($hi[0]) == $domain) {
				$finded = true;
				$subdir = isset($hi[1]) ? $hi[1] : '';
				break;
			}
		}

		if (!$finded) {
			return false;
		}

		$phy_dir = $subdir . $add_dir;

		// $dir 可能为空串：$dir[0] 在 PHP 8 会告警「Uninitialized string offset」。
		if ($dir !== '' && substr($dir, 0, 1) != '/') {
			$phy_dir .= '/';
		}

		$phy_dir .= $dir;
		return $phy_dir;
	}

	public function getInfo($appid)
	{
		// appid 来自请求：不编码时 & / # 会截断查询串，请求到错误的远端动作。
		$url = 'http://webapp.kanglesoft.com/admin/?c=webapp&a=info&appid=' . urlencode(strval($appid));
		$opts = array(
			'http' => array('method' => 'GET', 'timeout' => 10)
			);
		$msg = @file_get_contents($url, false, stream_context_create($opts));

		if ($msg === FALSE) {
			$this->err_msg = 'cann\'t connect to host';
			return false;
		}

		$whm = new DOMDocument();

		if (!$whm->loadXML($msg)) {
			$this->err_msg = 'cann\'t parse whm xml';
			return false;
		}

		$result_node = $whm->getElementsByTagName('result')->item(0);

		// 远端返回缺少 <result> 时直接解引用会致命错误，改为明确失败。
		if (!$result_node) {
			$this->err_msg = 'invalid whm xml: no result node';
			return false;
		}

		$status_node = $result_node->attributes->getNamedItem('status');

		if (!$status_node) {
			$this->err_msg = 'invalid whm xml: no status';
			return false;
		}

		$status = $status_node->nodeValue;

		if (intval($status) != 200) {
			$this->err_msg = $status;
			return false;
		}

		$nodes = $result_node->childNodes;
		$result = array();
		$i = 0;

		while (true) {
			$node = $nodes->item($i);
			// 先自增：下方遇到空白文本节点会 continue，原实现不推进下标，
			// 带格式化的 XML 会让本接口在 while(true) 中无限循环。
			++$i;

			if (!$node) {
				break;
			}

			if ($node->nodeType != 1) {
				continue;
			}

			$result[$node->nodeName] = $node->nodeValue;
		}

		return $result;
	}
}

?>