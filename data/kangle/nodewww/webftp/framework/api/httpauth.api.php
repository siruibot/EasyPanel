<?php
class HttpauthAPI extends API
{
	public function add($vhost, $user, $passwd)
	{
		if (daocall('httpauth', 'add', array($vhost, $user, $passwd))) {
			return $this->sync($vhost);
		}

		return false;
	}

	public function del($vhost, $user)
	{
		if (daocall('httpauth', 'del', array($vhost, $user))) {
			return $this->sync($vhost);
		}

		return false;
	}

	public function changePassword($vhost, $user, $passwd)
	{
		if (daocall('httpauth', 'changePassword', array($vhost, $user, $passwd))) {
			return $this->sync($vhost);
		}

		return false;
	}

	public function delAll($vhost)
	{
		// 数据库删除失败 / 文件删不掉时都必须如实返回失败：残留的 .txt 会让
		// 已删除站点的认证继续生效，残留的数据库行会在同名站点重建后复活。
		$db_ok = daocall('httpauth', 'delAll', array($vhost));
		$filename = $this->getFileName($vhost);
		$file_ok = true;

		if (file_exists($filename) || is_link($filename)) {
			$file_ok = @unlink($filename);
		}

		if ($db_ok === false || !$file_ok) {
			$GLOBALS['last_error'] = '删除 HTTP 认证用户失败：' . $filename;
			return false;
		}

		return true;
	}

	public function sync($vhost)
	{
		$users = daocall('httpauth', 'getAll', array($vhost));

		// 查询失败返回 false：若继续写成空文件，会把该站点全部认证用户清空。
		if (!is_array($users)) {
			$GLOBALS['last_error'] = '读取 HTTP 认证用户失败';
			return false;
		}

		$str = '';

		foreach ($users as $user) {
			$str .= $user['user'] . ':' . $user['passwd'] . "\r\n";
		}

		$filename = $this->getFileName($vhost);
		$fp = @fopen($filename, 'wb');

		if ($fp === false) {
			mkdir($GLOBALS['safe_dir'] . 'httpauth');
			$fp = @fopen($filename, 'wb');
		}

		if ($fp === false) {
			return false;
		}

		// 磁盘满时 fwrite 会短写但不会返回 false，截断的 .htpasswd 会让部分
		// 用户被锁在站点外，而面板仍显示保存成功；现校验完整写入。
		$written = @fwrite($fp, $str);
		$closed = @fclose($fp);

		if ($written !== strlen($str) || !$closed) {
			$GLOBALS['last_error'] = '写入 ' . $filename . ' 不完整';
			return false;
		}

		return true;
	}

	public function getFileName($vhost)
	{
		return $GLOBALS['safe_dir'] . 'httpauth/' . $vhost . '.txt';
	}
}

?>