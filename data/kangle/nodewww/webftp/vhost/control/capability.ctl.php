<?php
needRole('vhost');
class CapabilityControl extends Control
{
	private $whm;

	public function __construct()
	{
		parent::__construct();
		$this->whm = apicall('nodes', 'makeWhm', array('localhost'));
	}

	public function capabilityFrom()
	{
		$check_result = apicall('access', 'checkAccess', array('ent'));

		if ($check_result !== true) {
			$this->_tpl->assign('msg', $check_result);
			return $this->_tpl->fetch('msg.html');
		}

		return $this->_tpl->fetch('capability/capabilityfrom.html');
	}

	public function capabilityGet()
	{
		header('Content-Type: application/json; charset=utf-8');

		if (!$this->whm) {
			exit(json_encode(array('error' => 1)));
		}

		$whmCall = new WhmCall('core.whm', 'get_load');
		$whmCall->addParam('vh', getRole('vhost'));
		$result = $this->whm->call($whmCall);

		// Kangle 短暂不可达时 call() 返回 false；直接 ->getCode() 会致命 500，
		// 前端 AJAX 拿到 HTML 错误页导致图表静默停更。这里统一返回 JSON。
		if (!is_object($result) || $result->getCode() != '200') {
			exit(json_encode(array('error' => 1)));
		}

		$speed = (string) $result->get('speed');
		$connect = (string) $result->get('connect');

		$ret = array('speed' => intval($speed), 'connect' => intval($connect));
		exit(json_encode($ret));
	}
}

?>