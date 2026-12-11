<?php

class Process
{
	/**
	 * 同步运行命令,此函数设计非常安全，抛弃php的exec的安全隐患，也可以指定运行身份。
	 * windows需要借助runas.exe(vhsnode中的项目)，辅助实现。
	 * @param $cmds 命令组，每个命令一个array,包含各个参数，个命令之间，用管道串接
	 * @param $vh 运行的虚拟主机身份，可以为array,也可以为string指令名字
	 * @param $pipes 输入输出管道
	 * @param $stdin_file 标准输入文件名
	 * @param $stdout_file 标准输出文件名,以+开头的，为追加方式打开
	 * @param $stderr_file 错误输出文件名,以+开头的，为追加方式打开
	 * @return 返回proc_open的句柄，注意要用proc_close关闭。
	 */
	public function run(array $cmds, $vh, &$pipes, $stdin_file = null, $stdout_file = null, $stderr_file = null)
	{
		if ($vh && !is_array($vh)) {
			$vh = daocall("vhost", "getVhost", array($vh, array("uid", "gid")));
			if (!$vh) {
				trigger_error("cann't getVhost for " . $vh);
				return false;
			}
		}
		change_to_super();
		if (is_win()) {
			return $this->winrun($cmds, $vh, $pipes, $stdin_file, $stdout_file, $stderr_file);
		}
		return $this->unixrun($cmds, $vh, $pipes, $stdin_file, $stdout_file, $stderr_file);
	}

	/**
	 * 同步处理run的结果
	 * @param $rs     run的返回值
	 * @param $pipes  run的pipes
	 * @param $stdin  标准输入内容
	 * @param $stdout 输出内容
	 * @param $stderr 错误输出；"-" 表示直接回显
	 * @param $err    错误输出引用，供调用方展示
	 * @param $timeout 兜底超时秒数，0 = 取 EP_PROC_TIMEOUT（默认 7200）
	 * @return 返回code（超时返回 124）
	 */
	/* $err 必须带默认值：可选参数出现在必填参数之前时，PHP 7.1+ 会把前面
	 * 这些带默认值的参数一并视为必填，少传一个即抛 ArgumentCountError。
	 * 旧调用点（backupMysqlSingleInc 只传 2 个参数、mysqlIncOne 传 5 个）
	 * 在 PHP 7.4/8 下都会直接致命，备份/恢复中断且无任何提示。 */
	public function result($rs, &$pipes, $stdin = null, $stdout = "-", $stderr = "-", &$err = null, $timeout = 0)
	{
		if (!is_resource($rs)) {
			/* 失败原因必须写回引用参数 $err，原实现只改了局部拷贝 $stderr，
			 * 调用方展示的 stderr 恒为空，proc_open 失败时看不到任何原因。 */
			if ($stderr) {
				$err = 'rs is not resource';
			}

			return 1;
		}

		/* stdin 即使没有内容也要关闭：rdonly 管道长期不关闭会让子进程
		 * 误以为还有输入，同时每次调用泄漏一个 fd。 */
		if (isset($pipes[0]) && is_resource($pipes[0])) {
			if ($stdin && 0 < strlen($stdin)) {
				fwrite($pipes[0], $stdin);
			}

			fclose($pipes[0]);
		}

		/* stdout / stderr 必须**并发**读空：先前按 stdout→stderr 顺序读，
		 * 当子进程先写满 stderr（管道缓冲区约 64KB）再写 stdout 时，双方互相
		 * 等待，请求被永久挂死（备份/恢复大数据库时 mysqldump / mysql 的告警
		 * 输出即可触发）。这里改为非阻塞 + stream_select 同时排空两个管道。 */
		$open = array();

		foreach (array(1, 2) as $idx) {
			if (isset($pipes[$idx]) && is_resource($pipes[$idx])) {
				stream_set_blocking($pipes[$idx], false);
				$open[$idx] = $pipes[$idx];
			}
		}

		/* 外部命令兜底超时：备份/恢复走的是管道（无法套 coreutils timeout），
		 * 数据库锁等待或 7z 卡住时子进程可能永不退出，进而永久占住一个
		 * FPM/CLI 进程。默认 2 小时，可用 EP_PROC_TIMEOUT 覆盖（秒）。 */
		$timeout = intval($timeout);

		if ($timeout <= 0) {
			$env_timeout = getenv('EP_PROC_TIMEOUT');
			$timeout = ($env_timeout !== false && intval($env_timeout) > 0) ? intval($env_timeout) : 7200;
		}

		$deadline = microtime(true) + $timeout;
		$out = '';
		$errbuf = '';
		$timedout = false;

		while (!empty($open)) {
			$remain = $deadline - microtime(true);

			if ($remain <= 0) {
				$timedout = true;
				@proc_terminate($rs, 9);
				break;
			}

			$read = array_values($open);
			$write = null;
			$except = null;
			$sec = intval($remain);
			$usec = intval(($remain - $sec) * 1000000);
			$ready = @stream_select($read, $write, $except, $sec, $usec);

			if ($ready === false) {
				break;
			}

			if ($ready === 0) {
				continue;
			}

			foreach ($read as $fh) {
				$idx = array_search($fh, $open, true);

				if ($idx === false) {
					continue;
				}

				$chunk = fread($fh, 65536);

				if ($chunk === false) {
					fclose($fh);
					unset($open[$idx]);
					continue;
				}

				if ($chunk === '') {
					if (feof($fh)) {
						fclose($fh);
						unset($open[$idx]);
					}

					continue;
				}

				if ($idx === 1) {
					if ($stdout == "-") {
						echo $chunk;
					}
					elseif ($stdout) {
						$out .= $chunk;
					}
				}
				else {
					if ($stderr == "-") {
						echo $chunk;
					}
					elseif ($stderr) {
						$errbuf .= $chunk;
					}
				}
			}
		}

		foreach ($open as $fh) {
			fclose($fh);
		}

		/* 管道 EOF 不等价于进程已退出（例如仅关闭了 stdout 仍继续运行）。
		 * proc_close() 会一直等到子进程结束，因此这里同样按 deadline 等待，
		 * 超时先 SIGKILL 再回收，避免最后一步再次无界阻塞。 */
		if (!$timedout) {
			while (true) {
				$status = proc_get_status($rs);

				if (!$status['running']) {
					break;
				}

				if (microtime(true) >= $deadline) {
					$timedout = true;
					@proc_terminate($rs, 9);
					$status = proc_get_status($rs);
					break;
				}

				usleep(20000);
			}
		}
		else {
			$status = proc_get_status($rs);
		}

		$code = $status["exitcode"];
		proc_close($rs);

		if ($timedout) {
			if ($stderr) {
				$err = trim($errbuf . "\ncommand timed out after " . $timeout . "s");
			}

			return 124;
		}

		if ($stdout && $stdout != "-") {
			$stdout = $out;
		}

		if ($stderr && $stderr != "-") {
			$err = $stderr = $errbuf;
		}

		return $code;
	}

	private function winrun(array $cmds, $vh, &$pipes, $stdin_file = null, $stdout_file = null, $stderr_file = null)
	{
		$command = "";
		$env = $_SERVER;
		if ($vh) {
			$env["__KRUNAS_USER"] = $vh["uid"];
			$env["__KRUNAS_GROUP"] = $vh["gid"];
		}
		$descriptorspec = array();
		if ($stdin_file) {
			$env["__KRUNAS_STDIN"] = $stdin_file;
		} else {
			$descriptorspec[0] = array("pipe", "r");
		}
		if ($stdout_file) {
			$env["__KRUNAS_STDOUT"] = $stdout_file;
		} else {
			$descriptorspec[1] = array("pipe", "w");
		}
		if ($stderr_file) {
			$env["__KRUNAS_STDERR"] = $stderr_file;
		} else {
			$descriptorspec[2] = array("pipe", "w");
		}
		$env["__KRUNAS_CMD_COUNT"] = count($cmds);
		$index = 0;
		foreach ($cmds as $cmd) {
			$c = "";
			foreach ($cmd as $arg) {
				if ($c) {
					$c .= " ";
				}
				$c .= $this->escapeWindowsCommand($arg);
			}
			$env_name = "__KRUNAS_CMD_" . $index++;
			$env[$env_name] = $c;
		}
		$command = dirname($GLOBALS["safe_dir"]) . "/bin/runas.exe";
		return proc_open($command, $descriptorspec, $pipes, null, $env, array("bypass_shell" => true));
	}

	private function unixrun(array $cmds, $vh, &$pipes, $stdin_file = null, $stdout_file = null, $stderr_file = null)
	{
		if ($vh) {
			change_to_user($vh["uid"], $vh["gid"]);
		}
		$command = "";
		foreach ($cmds as $cmd) {
			$c = "";
			foreach ($cmd as $arg) {
				if ($c) {
					$c .= " " . escapeshellarg($arg);
				} else {
					$c = escapeshellcmd($arg);
				}
			}
			if ($command) {
				$command .= " | ";
			}
			$command .= $c;
		}
		if ($stdin_file) {
			$stdin_ds = array("file", $stdin_file, "r");
		} else {
			$stdin_ds = array("pipe", "r");
		}
		if ($stdout_file) {
			if ($stdout_file[0] == "+") {
				$stdout_file = substr($stdout_file, 1);
				$stdout_ds = array("file", $stdout_file, "a");
			} else {
				$stdout_ds = array("file", $stdout_file, "w");
			}
		} else {
			$stdout_ds = array("pipe", "w");
		}
		if ($stderr_file) {
			if ($stderr_file[0] == "+") {
				$stderr_file = substr($stderr_file, 1);
				$stderr_ds = array("file", $stderr_file, "a");
			} else {
				$stderr_ds = array("file", $stderr_file, "w");
			}
		} else {
			$stderr_ds = array("pipe", "w");
		}
		$descriptorspec = array($stdin_ds, $stdout_ds, $stderr_ds);
		/* T05-M7：与 winrun() 统一启用 bypass_shell（Windows 下阻止 cmd.exe 二次解析，
		 * 防止参数注入；Unix 下该选项为 no-op，但保持两分支行为一致）。 */
		$rs = proc_open($command, $descriptorspec, $pipes, null, null, array("bypass_shell" => true));
		if ($vh) {
			change_to_super();
		}
		return $rs;
	}
	
	private function escapeWindowsCommand($str)
	{
		$msg = "\"";
		$len = strlen($str);
		$slash_count = 0;
		$char = 0;
		$i = 0;
		while ($i < $len) {
			$char = $str[$i];
			if ($char == "\\") {
				++$slash_count;
			} else {
				if ($char == "\"") {
					$j = 0;
					while ($j < $slash_count) {
						$msg .= "\\";
						++$j;
					}
					$msg .= "\\";
				} else {
					if ($char == "<" || $char == ">") {
					}
				}
				$slash_count = 0;
			}
			$msg .= $char;
			++$i;
		}
		if ($char == "\\") {
			$j = 0;
			while ($j < $slash_count) {
				$msg .= "\\";
				++$j;
			}
		}
		$msg .= "\"";
		return $msg;
	}
}