<?php
$GLOBALS['lock_file'] = dirname(__FILE__) . '/../install.lock';
class InstallAPI extends API
{
	public function writeVersion()
	{
		$fp = @fopen($GLOBALS['lock_file'], 'wt');

		if (!$fp) {
			return false;
		}

		// install.lock 记录已安装版本。短写会留下空/截断的版本号，
		// getInstallVersion() 读不到版本时会认为「尚未安装」，于是每次请求都
		// 重放安装 SQL 与升级流程；原实现忽略 fwrite/fclose 结果仍返回 true。
		$ok = (@fwrite($fp, EASYPANEL_VERSION) === strlen(EASYPANEL_VERSION));

		if (!@fclose($fp) || !$ok) {
			$GLOBALS['last_error'] = '写入 install.lock 失败';
			return false;
		}

		return true;
	}

	public function executeSql($pdo, $sqlfile)
	{
		$files = file($sqlfile);

		if (!$files || count($files) <= 0) {
			trigger_error('无法打开' . $sqlfile . '文件');
			return false;
		}

		$sql = '';
		$i = 0;
		$failed = 0;

		while ($i < count($files)) {
			if (strncmp($files[$i], '-- ', 3) == 0) {
				// 原实现 continue 前未自增，SQL 文件一旦出现注释行会死循环卡住安装。
				++$i;
				continue;
			}

			$sql .= $files[$i];

			if (substr($files[$i], 0 - 2) == ";\n" || substr($files[$i], 0 - 3) == ";\r\n") {
				// schema-version-bump：失败落 error_log 便于排查（重放的裸 ALTER duplicate column 属预期噪声，不作验收判据）
				$r = $this->execOne($pdo, $sql, $msg);

				if ($r === false) {
					error_log('[upgrade.sql] ' . $msg);

					// 原实现无论成败都返回 true，建表失败也会被当作初始化成功；
					// 重复列/键/已存在属重放噪声，其余失败必须上报。
					if (!preg_match('/Duplicate (column|key|entry)|already exists/i', $msg)) {
						++$failed;
					}
				}

				$sql = '';
			}

			++$i;
		}

		if ($sql != '') {
			$r = $this->execOne($pdo, $sql, $msg);

			if ($r === false) {
				error_log('[upgrade.sql] ' . $msg);

				if (!preg_match('/Duplicate (column|key|entry)|already exists/i', $msg)) {
					++$failed;
				}
			}
		}

		// 逐条统计真实失败数，让安装/升级流程能感知并中止，而不是静默继续。
		return $failed === 0;
	}

	/**
	 * 执行单条 SQL 并把失败原因写入 $msg。
	 *
	 * PHP 8 起 PDO 默认 ERRMODE_EXCEPTION，exec() 前的 @ 只能抑制
	 * 告警、不能吞掉 PDOException：升级脚本里重复列/表已存在这类「预期噪声」
	 * 会直接抛异常击穿安装页（500），下面的失败分类与计数根本无法执行。
	 * 统一捕获异常并按 false 返回，语义与 SILENT 模式下的 exec() 一致。
	 */
	private function execOne($pdo, $sql, &$msg)
	{
		$msg = '';

		try {
			return $pdo->exec($sql);
		}
		catch (PDOException $e) {
			$msg = $e->getMessage();
			return false;
		}
	}

	public function getInstallVersion()
	{
		$line = @file($GLOBALS['lock_file']);

		/* 首次安装时 install.lock 尚不存在，file() 返回 false；直接取 $line[0]
		 * 会触发未定义下标，再 trim(null) 在 PHP 8.1+ 产生弃用提示。 */
		if (!is_array($line) || !isset($line[0])) {
			return '';
		}

		return trim($line[0]);
	}
}

?>