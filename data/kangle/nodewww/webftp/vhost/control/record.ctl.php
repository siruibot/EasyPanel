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
		$domain = ep_request_str('domain');

		if (!$domain) {
			$domain = ep_request_str('name');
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
		$domain = ep_request_str('domain');
		$name = ep_request_str('name');

		if (!$name) {
			$name = '@';
		}

		$type = ep_request_str('type');
		$value = ep_request_str('value');
		$view = ep_request_str('view');
		$ttl = intval(ep_request_str('ttl'));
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
