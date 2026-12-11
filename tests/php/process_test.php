<?php
/**
 * tests/php/process_test.php —— Process::result 管道排空 / 超时回归
 *
 * 背景：备份与恢复用 proc_open 跑 `mysqldump | 7z` / `7z -so | mysql` 管道。
 * 旧实现先读 stdout 到 EOF 再读 stderr，当子进程先写满 stderr（约 64KB）
 * 时双方互相阻塞，请求永久挂死。这里用真实子进程锁死「并发排空」，并用
 * 短超时验证 result() 不会无休止等待。
 *
 * 运行：php tests/php/process_test.php（失败退出码非 0）
 */

/* process.lib.php 依赖的运行时桩：仅定义被测路径用到的符号。 */
function change_to_super()
{
}

function change_to_user($uid, $gid)
{
}

function daocall($name, $method, $args = array())
{
	return false;
}

function is_win()
{
	return false;
}

require_once dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp/framework/lib/process.lib.php';

$pass = 0;
$fail = 0;

function check($label, $cond, $detail = '')
{
	global $pass, $fail;

	if ($cond) {
		$pass++;
		printf("[PASS] %s\n", $label);
	}
	else {
		$fail++;
		printf("[FAIL] %s%s\n", $label, $detail !== '' ? "\n  " . $detail : '');
	}
}

if (!function_exists('proc_open') || !is_executable('/bin/sh')) {
	echo "[SKIP] proc_open 或 /bin/sh 不可用，跳过\n";
	exit(0);
}

/* ── 1) stderr 先写满（>64KB）后仍持续写 stdout：必须并发排空不阻塞 ── */
$process = new Process();
$script = 'i=0; while [ $i -lt 4000 ]; do '
	. 'echo "E$i-padding-padding-padding-padding" >&2; '
	. 'echo "O$i"; i=$((i+1)); done';
$handle = $process->run(array(array('sh', '-c', $script)), null, $pipes);

check('proc_open 成功', is_resource($handle));

$err = '';
$start = microtime(true);
$code = $process->result($handle, $pipes, null, null, 'capture', $err, 30);
$elapsed = microtime(true) - $start;

check('大 stderr + stdout 并发输出不阻塞', $code === 0 && $elapsed < 20,
	sprintf('code=%s elapsed=%.1fs', var_export($code, true), $elapsed));
check('stderr 被完整捕获', strlen($err) > 100000,
	sprintf('strlen=%d', strlen($err)));

/* ── 2) 退出码原样返回 ── */
$process = new Process();
$handle = $process->run(array(array('sh', '-c', 'exit 7')), null, $pipes);
$code = $process->result($handle, $pipes);
check('退出码透传', $code === 7, 'code=' . var_export($code, true));

/* ── 3) 子进程卡死时按超时回收，返回 124 ── */
$process = new Process();
$handle = $process->run(array(array('sh', '-c', 'exec sleep 30')), null, $pipes);
$err = '';
$start = microtime(true);
$code = $process->result($handle, $pipes, null, null, 'capture', $err, 1);
$elapsed = microtime(true) - $start;

check('超时回收返回 124', $code === 124, 'code=' . var_export($code, true));
check('超时回收在限期内完成', $elapsed < 10, sprintf('elapsed=%.1fs', $elapsed));
check('超时原因写入 $err', strpos($err, 'timed out') !== false, 'err=' . $err);

printf("\nPASS=%d FAIL=%d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
