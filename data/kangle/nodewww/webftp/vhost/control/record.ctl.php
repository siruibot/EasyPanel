<?php
needRole('vhost');
class RecordControl extends Control
{
	/**
	 * 显示添加解析记录表单。
	 * 表单所需的域名优先取请求参数(domain/name)，其次取当前登录站点，
	 * 若仍无法确定则给出友好提示，避免直接渲染不存在的模板导致 500。
	 *
	 * @return string 渲染后的表单 HTML
	 */
	public function recordAddFrom()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$domain = trim((isset($_REQUEST['domain']) && is_scalar($_REQUEST['domain'])) ? strval($_REQUEST['domain']) : '');

		if (!$domain) {
			$domain = trim((isset($_REQUEST['name']) && is_scalar($_REQUEST['name'])) ? strval($_REQUEST['name']) : '');
		}

		if (!$domain) {
			$domain = getRole('vhost');
		}

		if (!$domain) {
			exit('请先选择站点/域名');
		}

		$this->_tpl->assign('domain', $domain);
		return $this->_tpl->fetch('record/from.html');
	}

	public function recordAdd()
	{
		$this->require_post();
		$domain = trim((isset($_REQUEST['domain']) && is_scalar($_REQUEST['domain'])) ? strval($_REQUEST['domain']) : '');
		$name = trim((isset($_REQUEST['name']) && is_scalar($_REQUEST['name'])) ? strval($_REQUEST['name']) : '');

		if (!$name) {
			$name = '@';
		}

		$type = trim((isset($_REQUEST['type']) && is_scalar($_REQUEST['type'])) ? strval($_REQUEST['type']) : '');
		$value = trim((isset($_REQUEST['value']) && is_scalar($_REQUEST['value'])) ? strval($_REQUEST['value']) : '');
		$view = trim((isset($_REQUEST['view']) && is_scalar($_REQUEST['view'])) ? strval($_REQUEST['view']) : '');
		$ttl = intval($_REQUEST['ttl']);
	}

	public function recordDel()
	{
		$this->require_post();
	}

	public function recordUpdate()
	{
		$this->require_post();
	}
}
?>
