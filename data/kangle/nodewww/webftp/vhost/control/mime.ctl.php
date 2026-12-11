<?php
needRole('vhost');
class MimeControl extends Control
{
	public function mimeFrom()
	{
		$mimes = daocall('vhostinfo', 'getInfo', array(getRole('vhost'), 5));
		// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError，MIME 页 500。
		$mimes = is_array($mimes) ? $mimes : array();
		/* 没有任何 MIME 规则时模板仍 foreach $mime，未初始化会告警。 */
		$mime = array();

		foreach ($mimes as $m) {
			$exp = explode(',', isset($m['value']) ? strval($m['value']) : '');
			$mime[] = array(
				'file_ext' => isset($m['name']) ? $m['name'] : '',
				'mime_type' => isset($exp[0]) ? $exp[0] : '',
				'cache_time' => isset($exp[2]) ? $exp[2] : '',
				'gzip' => isset($exp[1]) ? $exp[1] : ''
			);
		}

		$this->_tpl->assign('mime', $mime);

		return $this->_tpl->fetch('mime/mimefrom.html');
	}

	/**
	 * 文件扩展名长度不能大于12
	 * mime类型长度不能大于32
	 * Enter description here ...
	 */
	public function mimeAdd()
	{
		$this->require_post();
		/* 扩展名会写进 kangle 的 MIME 配置：filterParam 只挡控制字符，这里再
		 * 剥离引号/尖括号/反斜杠，防止闭合配置属性注入其他节点。 */
		$file_ext = ep_strip_html_chars(filterParam(ep_request_str('file_ext')));

		if (12 < strlen($file_ext)) {
			exit('文件扩展名输入错误');
		}

		$mime_type = filterParam(ep_request_str('mime_type'), 'mime');

		if (64 < strlen($mime_type)) {
			exit('mime类型输入错误');
		}

		if ($file_ext == '' || $mime_type == '') {
			exit('error:文件扩展名和类型不能为空');
		}

		$cache_time = intval(ep_request_str('cache_time'));
		$gzip = intval(ep_request_str('gzip'));
		$type = 5;
		$value = $mime_type . ',' . $gzip . ',' . $cache_time;
		$result = apicall('vhost', 'addInfo', array(getRole('vhost'), $file_ext, $type, $value, false));

		if (!$result) {
			exit('添加失败');
		}

		exit('成功');
	}

	public function mimeDel()
	{
		$this->require_post();
		$vhost = getRole('vhost');
		$type = 5;
		$file_ext = ep_strip_html_chars(filterParam(ep_request_str('file_ext')));

		if (!$file_ext) {
			exit('错误:文件扩展名不能为空');
		}

		if (apicall('vhost', 'delInfo', array($vhost, $file_ext, $type))) {
			exit('成功');
		}

		exit('删除失败');
	}

	public function mimeUpdate()
	{
		$this->require_post();
		$type = 5;
		$file_ext = ep_strip_html_chars(filterParam(ep_request_str('file_ext')));
		$mime_type = filterParam(ep_request_str('mime_type'), 'mime');
		if ($file_ext == '' || $mime_type == '') {
			exit('error:文件扩展名和类型不能为空');
		}

		$cache_time = intval(ep_request_str('cache_time'));
		$gzip = intval(ep_request_str('gzip'));
		$arr['name'] = $file_ext;
		$arr['value'] = $mime_type . ',' . $gzip . ',' . $cache_time;

		if (apicall('vhost', 'updateInfo', array(getRole('vhost'), $file_ext, $arr, $type))) {
			exit('成功');
		}

		exit('更新失败');
	}
}

?>