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
		/* 原实现调用了 WhmClient 中已不存在的方法，且 WhmCall 少传 package 参数：
		 * 只要节点配置存在就必然抛「Call to undefined method」或
		 * ArgumentCountError，刷新模板请求直接 500。统一改走 makeWhm()
		 * （内部设置 URL 与 Basic 认证），并按当前 API 补齐 package。 */
		$whm = apicall('nodes', 'makeWhm', array($host));

		if (!$whm) {
			return false;
		}

		$call = new WhmCall('core.whm', 'list_tvh');

		return $whm->call($call, 5) ? true : false;
	}
}

?>