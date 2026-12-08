<?php
class ServerAPI extends API
{
	public function serverDel($server)
	{
		if (daocall('servers', 'serverDel', array($server))) {
			$arr['server'] = $server;
			$slave = daocall('slaves', 'slavesGet', array($arr));
			// DAO 失败返回 false，count(false) 在 PHP 8 抛 TypeError。
			$slave = is_array($slave) ? $slave : array();

			/* 删除服务器后必须重建 bind 配置；原实现在该服务器有辅服务器
			 * （slaves）时直接 return slaveDel 的结果，跳过了 bindInit，
			 * 已删除的 slave 声明仍留在 named 配置里，而调用方收到成功。 */
			if (0 < count($slave)) {
				if (!daocall('slaves', 'slaveDel', array($server))) {
					return false;
				}
			}

			return apicall('bind', 'bindInit', array());
		}

		return false;
	}

	public function serverUpdate($oldserver, $arr)
	{
		if (daocall('servers', 'serverUpdate', array($oldserver, $arr))) {
			return apicall('bind', 'bindInit', array());
		}

		return false;
	}

	public function getEntKey()
	{
		return 'Bka2ZwYXNkamY7YXNkZjtsYXNkbDtmamFzZDtsZmFzZGZwJ2FzZGp';
	}
}

?>