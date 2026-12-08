<?php
function db_connectx($dsn)
{
	try {
		$link = new PDO($dsn);
		// SQLite 并发优化：面板 Web 请求与 crond（sync_flow / admincron / 证书任务）
		// 会同时访问 vhs.db。默认 busy_timeout=0 时一旦遇到写锁立即返回
		// "database is locked"，表现为后台偶发保存失败。这里统一退避 5s，
		// 只影响锁等待，不改变数据语义与事务边界。
		if (stripos($dsn, 'sqlite:') === 0) {
			$dbfile = substr($dsn, 7);

			// vhs.db 含口令哈希、站点与远程备份凭据，限制为仅属主可读写。
			if (basename($dbfile) === 'vhs.db' && is_file($dbfile)) {
				@chmod($dbfile, 0600);
			}

			try {
				$link->exec('PRAGMA busy_timeout = 5000');
				// 面板 Web、crond、FTP 会并发访问 vhs.db：WAL 让读不阻塞写，
				// 减少高并发下的 database is locked 与请求排队。
				$link->exec('PRAGMA journal_mode = WAL');
				// 删除记录后覆盖空闲页，避免凭据/口令哈希残留在数据库空闲页中。
				$link->exec('PRAGMA secure_delete = ON');
			}
			catch (Exception $e) {
				// 只读挂载 / 受限环境：忽略，保持原有可用性
			}
		}
		return $link;
	}
	catch (Exception $e) {
		return false;
	}
}

function db_connect($dsn = null)
{
	global $db_cfg;
	$dsn = $dsn ? $dsn : $db_cfg['default']['dsn'];
	$dlink = db_connectx($dsn);

	if (!$dlink) {
		exit('无法连接数据库,请联系管理员000!');
	}

	return $dlink;
}

function db_query(PDO $db, $sql, $ret_type = 'result')
{
	/* PHP 8 起 PDO 默认 ERRMODE_EXCEPTION，SQL 错误（缺表/缺列/锁超时）会
	 * 直接抛 PDOException，而全项目数十处调用都按「失败返回 false」写了
	 * if (!$rows) 守卫（PHP 5/7 的默认 SILENT 行为）。不捕获就会把可降级
	 * 的查询失败放大成整页 500。这里恢复原契约，异常只记录错误信息。 */
	try {
		if ($ret_type == 'result') {
			$result = $db->exec($sql);
		}
		else {
			$result = $db->query($sql);
		}
	}
	catch (PDOException $e) {
		error_log('db_query failed: ' . $e->getMessage());
		return false;
	}

	if (!$result && $db->errorCode() != '00000') {
		return false;
	}

	switch ($ret_type) {
	case 'result':
		return $result;
	case 'row':
		if ($result) {
			return $result->fetch(PDO::FETCH_ASSOC);
		}

		return false;
	case 'rows':
		if ($result) {
			return $result->fetchAll(PDO::FETCH_ASSOC);
		}

		return false;
	default:
		trigger_error('db_query' . ' unknowd query type');
	}

	return false;
}

function db_pages($sql, $page = 1, $page_size = 10, $total = null)
{
	$retval = array(
		'total' => 0,
		'pages' => 1,
		'page'  => $page,
		'rows'  => array()
		);
	$dbenv = &db_get_env();
	$db = &$dbenv['dbconf'][$dbenv['host']];

	if (preg_match('/^([\\s]*SELECT[\\s]+)([\\s\\S]+)([\\s]+FROM[\\s]+[\\s\\S]+[\\s]+WHERE[\\s]+[\\s\\S]+[\\s]*)$/i', $sql, $matches)) {
		$parsesql = array();
		$parsesql['cmd'] = 'SELECT';
		$parsesql['begin'] = $matches[1];
		$parsesql['body'] = $matches[3];
		$parsesql['end'] = '';
	}
	else {
		trigger_error('SQL语法解析失败<br/>SQL: ' . $sql . '<br/>');
		return false;
	}

	if (is_null($total) || !is_numeric($total)) {
		$tmp_body = preg_replace('/[\\s]+ORDER[\\s]+BY[\\s\\S]+$/i', '', $parsesql['body']);
		$sql2 = $parsesql['begin'] . 'COUNT(*)' . $tmp_body . $parsesql['end'];
		$ret = db_query($sql2, 'value');
		if ($ret === false && is_numeric($ret)) {
			trigger_error('记录总数统计失败<br/>SQL: ' . $sql . '<br/>');
			return false;
		}

		$retval['total'] = $ret;
	}
	else {
		$retval['total'] = $total;
	}

	$retval['pages'] = ceil($retval['total'] / $page_size);

	if (0 < $retval['total']) {
		$sql2 = $sql . ' LIMIT ' . ($retval['page'] - 1) * $page_size . ', ' . $page_size;
		$retval['rows'] = db_query($sql2, 'rows');
		unset($sql);
		unset($sql2);
	}

	return $retval;
}

function db_debug()
{
}

/**
 * SQL 字符串转义：返回转义后的值，调用方需自行加引号。
 *
 * 历史实现只做 HTML 转义且没有返回值，任何调用都会得到 null，属于典型地雷。
 * 这里按「单引号翻倍」收敛，与 DAO::daddslashes() 口径一致，MySQL / SQLite 通用。
 * 注意：表名 / 列名 / ORDER BY 等标识符无法靠本函数转义，必须使用白名单。
 */
function db_escape($text)
{
	return str_replace('\'', '\'\'', (string) $text);
}

function db_close($host = null)
{
}

function db_closeall()
{
}

function db_closeHostServer($host)
{
}

define('DB_DISCONNECT', 0);
define('DB_CONNECT', 1);
define('DB_ERROR', 2);
define('DBPRE', '');

?>