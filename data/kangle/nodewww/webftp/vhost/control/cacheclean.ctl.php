<?php
needRole('vhost');
class CachecleanControl extends Control
{
	public function cachecleanFrom()
	{
		$list = daocall('vhostinfo', 'getDomain', array(getRole('vhost')));
		$li = array();

		// getDomain 在无记录或查询失败时返回 false / null，直接 foreach 在 PHP 8
		// 会告警，且未初始化的 $li 传给模板触发未定义变量。
		if (is_array($list)) {
			foreach ($list as $domain) {
				if (strpos($domain['name'], '.') && strpos($domain['name'], '*') === false) {
					$li[] = $domain['name'];
				}
			}
		}

		$this->_tpl->assign('list', $li);
		return $this->_tpl->fetch('cacheclean/cachecleanfrom.html');
	}

	public function cacheclean()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$url = trim((isset($_REQUEST['url']) && is_scalar($_REQUEST['url'])) ? strval($_REQUEST['url']) : '');
		$url = rtrim($url, ',');

		if ($url == '') {
			exit('url不能为空');
		}

		$result = apicall('vhost', 'cleanCache', array($url, getRole('vhost'), true));

		if (!$result) {
			exit('清除失败');
		}

		$count = $result->get('count');
		if (!$count || $count < 0) {
			$count = 0;
		}

		exit('成功:清除缓存数 ' . $count);
	}
}

?>