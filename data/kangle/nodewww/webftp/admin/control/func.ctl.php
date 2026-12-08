<?php
needRole('admin');
class FuncControl extends control
{
	/**
	 * 本节点数据导入到主控vhms
	 * 只使用在vhms第一次安装时
	 */
	public function syncVhostFrom()
	{
		$this->require_post();
		return $this->_tpl->fetch('func/syncvhost.html');
	}

	public function syncVhost()
	{
		$this->require_post();
		$db_host = ep_request_str('db_host');
		$db_user = ep_request_str('db_user');
		$db_passwd = ep_request_str('db_passwd', '', null, false);
		$db_name = ep_request_str('db_name');
		$username = ep_request_str('username');
		@apicall('utils', 'syncVhost', array($db_host, $db_user, $db_passwd, $db_name, $username));
	}

	public function resetCrontab()
	{
		$this->require_post();
		$json['code'] = 200;
		unset($GLOBALS['cmd_run_error']);
		@apicall('cron', 'system_del', array('ep_sync_flow'));

		if (@!apicall('cron', 'install_system_cron', array())) {
			$json['code'] = 400;
			// 上面刚 unset 了该全局，失败时直接读取在 PHP 8 会报未定义下标，
			// 错误详情反而被吞掉；先取安全默认值。
			$err = isset($GLOBALS['cmd_run_error']) ? $GLOBALS['cmd_run_error'] : '';

			if (is_win()) {
				$json['msg'] = $err . '请到控制面板的计划任务中删除名称为ep_sync_flow的计划任务,再执行本次操作';
			}
			else {
				$json['msg'] = $err . '请删除/etc/cron.d/ep_sync_flow的计划任务,再执行本次操作';
			}
		}

		exit(json_encode($json));
	}

	public function delSmartyCache()
	{
		$this->require_post();
		// 删除失败时旧编译模板仍会被命中，升级后页面可能继续显示旧内容；
		// 原实现无论结果如何都返回 200，用户无从发现。
		if (apicall('utils', 'delTempleteFile', array()) === false) {
			$json['code'] = 400;
			$json['msg'] = '模板缓存清理失败，请检查 templates_c 目录权限';
		}
		else {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	/**
	 * 修改所有日志分析
	 */
	public function changeLoghandle()
	{
		$this->require_post();
		$log = intval(ep_request_str('log_handle'));
		$where_arr['log_handle'] = $log == 1 ? 0 : 1;
		$arr['log_handle'] = $log;
		$json['code'] = 400;

		if (@apicall('vhost', 'updateAll', array($arr, $where_arr))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function changeFtp()
	{
		$this->require_post();
		$ftp = intval(ep_request_str('ftp'));
		$where_arr = [];
		$arr['ftp'] = $ftp;
		$json['code'] = 400;

		if (@apicall('vhost', 'updateAll', array($arr, $where_arr))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function changeFtpConnect()
	{
		$this->require_post();
		$ftp_connect = intval(ep_request_str('ftp_connect'));
		$arr['ftp_connect'] = $ftp_connect;
		$where_arr = null;
		$json['code'] = 400;

		if (@apicall('vhost', 'updateAll', array($arr, $where_arr))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function changeFtpusl()
	{
		$this->require_post();
		$ftp_usl = intval(ep_request_str('ftp_usl'));
		$arr['ftp_usl'] = $ftp_usl;
		$where_arr = null;
		$json['code'] = 400;

		if (@apicall('vhost', 'updateAll', array($arr, $where_arr))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function changeFtpdsl()
	{
		$this->require_post();
		$ftp_dsl = intval(ep_request_str('ftp_dsl'));
		$arr['ftp_dsl'] = $ftp_dsl;
		$where_arr = null;
		$json['code'] = 400;

		if (@apicall('vhost', 'updateAll', array($arr, $where_arr))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}

	public function changeHtaccess()
	{
		$this->require_post();
		$htaccess = intval(ep_request_str('htaccess')) == 1 ? '.htaccess' : null;
		$arr['htaccess'] = $htaccess;
		$where_arr = null;
		$json['code'] = 400;

		if (@apicall('vhost', 'updateAll', array($arr, $where_arr))) {
			$json['code'] = 200;
		}

		exit(json_encode($json));
	}
}

?>