<?php
define('MYSQL_FILE_EXT', '.sql.7z');
define('WEB_FILE_EXT', '.web.7z');
class MigrateAPI extends API
{
	private $setting;
	private $os;
	private $save_dir;

	public function __construct()
	{
		$setting = daocall('setting', 'getAll', array());
		// getAll 只含已配置键；迁移主机/密钥为可选配置，缺失时 PHP 8 报缺键告警。
		// 补齐 null 默认：取值仍为 null，与旧代码隐式行为一致，不改变迁移逻辑。
		$this->setting = array_merge(array(
			'migrate_host' => null, 'migrate_skey' => null,
		), is_array($setting) ? $setting : array());

		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			$this->os = 'win';
			return NULL;
		}

		$this->os = 'lin';
	}

	public function migrate()
	{
		$setting = $this->setting;
		if (!$setting['migrate_host'] || !$setting['migrate_skey']) {
			return false;
		}

		$save_dir = $GLOBALS['safe_dir'] . '../tmp/';
		$this->save_dir = $save_dir;
		$vh = daocall('vhost', 'getVhost', array('phptt'));

		if (!$this->zipvh($vh, $save_dir)) {
			return false;
		}
	}

	public function zipVh($vh, $save_dir)
	{
		// 迁移导出暂未启用（历史实现保留空返回）；以下语句不可达，已删除。
		return true;
	}

	public function migrateComplete($vh, $save_dir)
	{
		// $vh 会拼进临时目录后 unlink，拒绝空值与穿越，避免删到站点目录外的文件。
		if (!path_is_safe_subpath($vh) || $vh === '') {
			return false;
		}

		@unlink($save_dir . $vh . MYSQL_FILE_EXT);
		@unlink($save_dir . $vh . WEB_FILE_EXT);
		return true;
	}

	public function zipVhWeb($vh, $save_dir, $nolog = 1)
	{
		if (!path_is_safe_subpath($vh) || $vh === '') {
			return false;
		}

		$attr['file'] = $save_dir . $vh . WEB_FILE_EXT;

		if ($nolog == 1) {
			$attr['ext_arg'] = '-xr0!logs';
		}

		$call = 'backup_web_system';
		return $this->whmShell($call, $vh, $attr);
	}

	public function zipVhSql($vh, $save_dir)
	{
		if (!path_is_safe_subpath($vh) || $vh === '') {
			return false;
		}

		$G = $GLOBALS['node_cfg']['localhost'];
		$attr['passwd'] = $G['db_passwd'];
		$attr['dbname'] = $vh;
		$attr['user'] = $G['db_user'];
		$attr['file'] = $save_dir . $vh . MYSQL_FILE_EXT;
		$call = 'mysql_dumpout_sql_system';
		return $this->whmShell($call, $vh, $attr);
	}

	public function whmShell($call, $vh, $attr)
	{
		$result = apicall('shell', 'whmshell', array($call, $vh, $attr));

		// whmshell() 连接失败返回 false、XML 解析失败返回 null；只判 false
		// 会让 null 继续传给调用方，后续 ->getCode() 在 PHP 8 致命。
		if (!is_object($result)) {
			trigger_error('调用shell失败');
			return false;
		}

		return $result;
	}

	public function query($session, $vh)
	{
		$attr['session'] = $session;
		$call = 'query';
		return $this->whmShell($call, $vh, $attr);
	}

	/**
	 * 控制错误信息处理，显示
	 * Enter description here ...
	 * @param $msg
	 */
	private function error_msg($msg)
	{
		echo $msg;
	}
}

?>