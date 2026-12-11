<?php
class CronAPI extends API
{
	public function add($vhost, $params)
	{
		$max_cron = 0 - 1;
		$user = null;

		if (!is_array($params)) {
			return false;
		}

		if ($vhost) {
			$user = daocall('vhost', 'getVhost', array($vhost));

			if (!$user) {
				trigger_error('cannot get vhost');
				return false;
			}

			$max_cron = $user['cron'];
		}

		if ($max_cron == 0) {
			trigger_error('vhost not support cron');
			return false;
		}

		if (isset($params['t'])) {
			if (!is_scalar($params['t'])) {
				trigger_error('time format is error(like crontab)');
				return false;
			}

			$t = preg_split('/\\s+/', trim(strval($params['t'])));

			if (count($t) != 5) {
				trigger_error('time format is error(like crontab)');
				return false;
			}

			$params['min'] = $t[0];
			$params['hour'] = $t[1];
			$params['day'] = $t[2];
			$params['month'] = $t[3];
			$params['mday'] = $t[4];
		}

		if (!isset($params['min']) || !isset($params['hour']) || !isset($params['day']) || !isset($params['month']) || !isset($params['mday'])) {
			trigger_error('min hour day month mday is missing');
			return false;
		}

		// 每一段都必须能安全地写进 time='...' 这个 XML 属性。
		// 不加校验时，站点用户提交 min="*' runas='system" 即可闭合属性，
		// 向 kangle 的 cron XML 注入 runas='system'（以 root 执行），
		// 从普通站点用户越权到系统命令执行。
		foreach (array('min', 'hour', 'day', 'month', 'mday') as $field) {
			if (!$this->validCronField($params[$field])) {
				trigger_error('time format is error(like crontab)');
				return false;
			}

			$params[$field] = trim(strval($params[$field]));
		}

		if (!isset($params['cmd']) || !is_scalar($params['cmd'])) {
			trigger_error('cron command is missing');
			return false;
		}

		if (daocall('cron', 'add', array($vhost, $params, $max_cron))) {
			return $this->sync($user);
		}

		return false;
	}

	/**
	 * 校验单个 crontab 字段（分/时/日/月/周）
	 *
	 * 只放行 crontab 语法会用到的字符：数字、* , - / ? 与英文月/周缩写。
	 * 单引号、空格、尖括号等一律拒绝，避免闭合 XML 属性或注入新节点。
	 *
	 * @param mixed $v
	 * @return bool
	 */
	private function validCronField($v)
	{
		if (!is_scalar($v)) {
			return false;
		}

		$v = trim(strval($v));

		if ($v === '' || strlen($v) > 32) {
			return false;
		}

		return (bool) preg_match('/^[0-9A-Za-z*,\/?\-]+$/', $v);
	}

	public function del($vhost, $id)
	{
		if (daocall('cron', 'del', array($vhost, $id))) {
			return $this->sync($vhost);
		}

		return false;
	}

	public function delAll($vhost)
	{
		daocall('cron', 'delAll', array($vhost));
		return $this->unlinkCronFile($vhost);
	}

	/**
	 * 删除站点 cron XML 并回读：只读挂载 / 权限异常时 unlink 会静默失败，
	 * 残留文件会让「已删除」的计划任务继续被 kangle 执行。
	 */
	private function unlinkCronFile($vhost)
	{
		$file = $this->getFilename($vhost);

		if (is_file($file)) {
			@unlink($file);

			if (is_file($file)) {
				setLastError('无法删除计划任务文件 ' . $file);
				return false;
			}
		}

		return true;
	}

	/**
	 * 同步计划任务
	 * @param  $vhost 可以为数组，也可以为网站名
	 * @return boolean
	 */
	public function sync($vhost)
	{
		if (is_array($vhost)) {
			$user = $vhost;
			$vhost = $user['name'];
		}
		else {
			$user = daocall('vhost', 'getVhost', array($vhost));

			if (!$user) {
				return $this->unlinkCronFile($vhost);
			}
		}

		$crons = daocall('cron', 'get', array($vhost));

		// 查询失败返回 false，必须与「确实没有任务」区分：否则数据库短暂异常
		// 就会把磁盘上的 cron XML 删掉，导致该站点所有计划任务停摆。
		if ($crons === false) {
			setLastError('读取计划任务失败（数据库异常）');
			return false;
		}

		if (!$crons) {
			return $this->unlinkCronFile($vhost);
		}

		$str = "<config>\r\n";
		$wget = dirname($GLOBALS['safe_dir']) . '/bin/wget';

		if (is_win()) {
			$wget .= '.exe -O -';
		}

		// 属性值统一做 XML 转义：$vhost / doc_root 来自数据库，历史脏数据
		// 仍可能带引号；转义后即便被篡改也只会成为字面量，无法闭合属性。
		$runas = apicall('utils', 'xmlencode', array(strval($vhost)));
		$stdout = apicall('utils', 'xmlencode', array(strval($user['doc_root']) . '/logs/cron.log'));

		foreach ($crons as $cron) {
			switch ($cron['cmd_type']) {
			case 0:
				// 老数据可能是在校验上线前写入的，渲染时再兜一层：
				// 任一时间字段非法就跳过该行，绝不把可疑内容写进 kangle XML。
				$ok = true;

				foreach (array('min', 'hour', 'day', 'month', 'mday') as $field) {
					if (!$this->validCronField($cron[$field])) {
						$ok = false;
						break;
					}
				}

				if (!$ok || !isset($cron['cmd']) || !is_scalar($cron['cmd'])) {
					trigger_error('skip invalid cron row id=' . intval($cron['id']));
					break;
				}

				$str .= '	<cron time=\'';
				$str .= trim(strval($cron['min'])) . ' ';
				$str .= trim(strval($cron['hour'])) . ' ';
				$str .= trim(strval($cron['day'])) . ' ';
				$str .= trim(strval($cron['month'])) . ' ';
				$str .= trim(strval($cron['mday']));
				$str .= '\' stdout=\'+';
				$str .= $stdout;
				$str .= '\' runas=\'' . $runas . "'>\r\n";
				$str .= '		<command stderr_as_out=\'1\'>' . $wget . ' ' . apicall('utils', 'xmlencode', array($cron['cmd'])) . "</command>\r\n";
				$str .= "\t</cron>\r\n";
			default:
			}
		}

		$str .= "</config>\r\n<!--cron_file_is_ok-->";
		$file = $this->getFilename($vhost);
		/* 先写同目录临时文件再 rename：直接 'wb' 截断后若短写（磁盘满），
		 * cron.d 会留下半截 XML，kangle 无法解析，该站点全部计划任务停摆；
		 * 原子替换失败时旧文件原样保留。 */
		$tmpfile = $file . '.tmp.' . getmypid();
		$fp = @fopen($tmpfile, 'wb');

		if ($fp === false) {
			@mkdir($GLOBALS['safe_dir'] . 'cron.d');
			$fp = @fopen($tmpfile, 'wb');
		}

		if ($fp === false) {
			// 写不进去时任务不会生效；原实现仍返回 true，面板显示保存成功。
			setLastError('无法写入计划任务文件 ' . $file);
			return false;
		}

		$written = @fwrite($fp, $str);
		$closed = @fclose($fp);

		// 短写（磁盘满）时 fwrite 返回字节数而非 false，必须比对长度。
		if ($written !== strlen($str) || !$closed || !@rename($tmpfile, $file)) {
			@unlink($tmpfile);
			setLastError('计划任务文件写入不完整 ' . $file);
			return false;
		}

		return true;
	}

	/**
	 * 安装系统计划任务
	 */
	public function install_system_cron()
	{
		$cron = array('circle' => 'min', 'step' => 5, 'type' => 'php', 'cmd' => SYS_ROOT . '/shell.php sync_flow');
		return $this->system_add('ep_sync_flow', null, $cron);
	}

	/**
	 * 增加 系统计划任务
	 * @param string $name 计划任务名称
	 * @param array $vh 运行身份(null为系统身份)
	 * @param array $commands 命令 array('type'=>'php|cmd',command=>'command',circle=>'min|hour|day|week',step=>'step','start_time'=>'start_time')
	 */
	public function system_add($name, $vh, $cron)
	{
		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			return $this->winadd($name, $vh, $cron);
		}

		return $this->unixadd($name, $vh, $cron);
	}

	/**
	 * 删除系统计划任务
	 * @param string $name 计划任务名称
	 */
	public function system_del($name)
	{
		if (strncasecmp(PHP_OS, 'WIN', 3) == 0) {
			return $this->windel($name);
		}

		return $this->unixdel($name);
	}

	private function getFilename($vhost)
	{
		return $GLOBALS['safe_dir'] . 'cron.d/cron_' . $vhost . '.xml';
	}

	private function winadd($name, $vh, $cron)
	{
		$map_circle = array('min' => 'MINUTE', 'hour' => 'HOURLY', 'day' => 'DAILY', 'week' => 'WEEKLY');
		$cmd = 'schtasks /create /RU ';

		if (!$vh) {
			$cmd .= 'SYSTEM';
		}
		else {
			$cmd .= $vh['uid'] . ' /RP ' . $vh['gid'];
		}

		$cmd .= ' /TN ' . $name;
		$cmd .= ' /SC ' . $map_circle[$cron['circle']];
		$cmd .= ' /MO ' . $cron['step'];
		$cmd .= ' /TR "';

		if ($cron['type'] == 'php') {
			$cmd .= '\\"' . $GLOBALS['safe_dir'] . '../bin/phpcron.bat\\"';
		}

		$cmd .= '"';
		exec($cmd, $out, $status);
		if ($status != 0 && $status != 0 - 1) {
			$GLOBALS['cmd_run_error'] = 'cmd=' . $cmd . ' exec status=' . $status;
			return false;
		}

		return true;
	}

	private function unixadd($name, $vh, $cron)
	{
		/* T05-M4：cron 行文注入防护。$step 必须为纯数字；$cmd 禁止换行，
		 * 否则攻击者可写入额外 cron 行以 root 执行任意命令。 */
		$cron['step'] = preg_replace('/[^0-9]/', '', (string) $cron['step']);
		$cron['cmd'] = str_replace(array("\r", "\n"), '', $cron['cmd']);

		$cron_dir = '/etc/cron.d/';

		if (!file_exists($cron_dir)) {
			mkdir($cron_dir);
		}

		$cronfile = $cron_dir . $name;
		/* 先写同目录临时文件再 rename：直接 'wt' 截断后若短写，/etc/cron.d
		 * 会留下半截文件，cron 仍可能按残缺行执行或漏执行。 */
		$tmpfile = $cronfile . '.tmp.' . getmypid();
		$fp = @fopen($tmpfile, 'wb');

		if ($fp === false) {
			setLastError('无法写入系统计划任务 ' . $cronfile);
			return false;
		}

		$msg = "SHELL=/bin/bash\n";
		$msg .= "PATH=/sbin:/bin:/usr/sbin:/usr/bin\n";
		$msg .= "HOME=/\n";
		$php_cmd = escapeshellarg(ep_php_cli_binary());
		$ini = ep_php_cli_ini();

		if ($ini !== '') {
			$php_cmd .= ' -c ' . escapeshellarg($ini);
		}

		$msg .= '*/' . $cron['step'] . ' * * * * root ' . $php_cmd . ' ' . $cron['cmd'];
		$msg .= "\n";
		// 短写同样要让调用方知道：残缺的 cron 行不会执行任务。
		$written = @fwrite($fp, $msg);
		$closed = @fclose($fp);

		if ($written !== strlen($msg) || !$closed || !@rename($tmpfile, $cronfile)) {
			@unlink($tmpfile);
			setLastError('系统计划任务写入不完整 ' . $cronfile);
			return false;
		}

		@chmod($cronfile, 0644);
		return true;
	}

	private function windel($name)
	{
		$cmd = 'schtasks /delete ';
		$cmd .= '/tn ' . $name;
		$cmd .= ' /f';
		exec($cmd);
	}

	private function unixdel($name)
	{
		$file = '/etc/cron.d/ep_sync_flow';

		if (is_file($file)) {
			@unlink($file);

			// 回读：残留的 ep_sync_flow 会继续按 5 分钟周期执行流量同步。
			if (is_file($file)) {
				setLastError('无法删除系统计划任务 ' . $file);
				return false;
			}
		}

		return true;
	}
}

?>