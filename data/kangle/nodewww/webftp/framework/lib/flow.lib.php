<?php
class Flow
{
	private $pdo;

	public function __construct($db)
	{
		$file = $GLOBALS['safe_dir'] . $db;
		$exsit = file_exists($file);
		$dsn = 'sqlite:' . $file;
		// 流量库损坏 / 目录不可写时 new PDO 抛异常，原实现让统计页直接 500。
		// 本类各方法已按 is_object($this->pdo) 判空，这里降级为「无流量数据」。
		$this->pdo = false;

		try {
			$this->pdo = new PDO($dsn);
			/* 本类 upgrade()/getMonthFlow() 等全按 prepare()/query() 返回 false
			 * 判错（`$st === false`）。PHP 8 的 PDO 默认 ERRMODE_EXCEPTION，
			 * flow.db 内容损坏（file is not a database）或表缺失时，构造函数里的
			 * upgrade() 会先抛 PDOException，统计页/用户首页直接 500，false 分支
			 * 永远走不到。显式静默，按「无流量数据」降级。 */
			$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
		}
		catch (Exception $e) {
			$GLOBALS['last_error'] = '流量数据库不可用：' . $e->getMessage();
			return;
		}

		if (!$exsit) {
			$this->init();
			return NULL;
		}

		$this->upgrade();
	}

	/**
	 * 流量排名
	 * @param  $table
	 * @param  $t
	 * @param $count 查询条数
	 */
	public function getAll($table, $t, $count)
	{
		$sql = 'SELECT flow/1024 as flow,flow_cache/1024 as flow_cache ,name as name , t as t from ';

		switch ($table) {
		case 'flow_day':
			$sql .= 'flow_day where t';
			break;

		case 'flow_month':
			$sql .= 'flow_month where t';
			break;

		case 'flow_hour':
			$sql .= 'flow_hour where t';
			break;

		default:
			break;
		}

		if (!($t = intval($t))) {
			trigger_error('时间格式不正确');
			return false;
		}

		$sql .= ' = ' . $t . ' order by flow desc limit 0';
		$count = intval($count);

		if ($count < 1) {
			$count = 25;
		}

		$sql .= ' ,' . $count;

		if (!is_object($this->pdo)) {
			return false;
		}

		if ($result = $this->pdo->query($sql)) {
			return $result->fetchAll(PDO::FETCH_ASSOC);
		}

		return false;
	}

	/**
	 * 取得流量,流量图
	 * @param  $table (flow_hour,flow_day,flow_month)
	 * @param  $name
	 * @param  $t
	 */
	public function getFlow($table, $name, $t)
	{
		static $tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);

		if (!isset($tables[$table]) || !is_object($this->pdo)) {
			return false;
		}

		// 表名走白名单（SQL 结构不可参数化），name/t 一律预处理，避免引号注入。
		$sql = 'SELECT flow as flow,flow_cache as flow_cache , t as t from ' . $table . ' WHERE name=?';
		$params = array((string) $name);

		switch ($table) {
		case 'flow_day':
			$sql .= ' AND t>=? order by t desc limit 31';
			$params[] = (string) $t;
			break;

		case 'flow_month':
			$sql .= ' order by t desc limit 12';
			break;

		case 'flow_hour':
			$sql .= ' AND t>=? order by t desc limit 24';
			$params[] = (string) $t;
			break;
		}

		$st = $this->pdo->prepare($sql);

		if ($st === false) {
			return false;
		}

		$st->execute($params);
		return $st->fetchAll(PDO::FETCH_ASSOC);
	}

	/**
	 * 得到一个虚拟主机的月流量,返回M
	 * @param $name
	 * @param $t
	 * @return mixed|boolean
	 */
	public function getMonthFlow($name, $t)
	{
		if (!is_object($this->pdo)) {
			return false;
		}

		$st = $this->pdo->prepare('select flow/1024 as flow ,flow_cache/1024 as flow_cache,name as name from flow_month where name=? AND t=?');

		if ($st === false) {
			return false;
		}

		$st->execute(array((string) $name, intval($t)));
		return $st->fetch(PDO::FETCH_ASSOC);
	}

	/**
	 * 取得所有时间为本月的流量
	 * Enter description here ...
	 * @param unknown_type $table
	 * @param unknown_type $t
	 */
	public function getListflow($table, $t)
	{
		$sql = 'select flow/1024 as flow ,flow_cache/1024 as flow_cache,name as name from ' . $table . ' where t=' . $t;
		/* 流量库打开失败（pdo=false）时 $result 从未赋值，下面 if ($result)
		 * 在 PHP 8 会报未定义变量；先初始化为 false。 */
		$result = false;

		if (is_object($this->pdo)) {
			$result = $this->pdo->query($sql);
		}

		if ($result) {
			return $result->fetchAll(PDO::FETCH_ASSOC);
		}

		return false;
	}

	/**
	 * 增加流量
	 * @param $table (flow_hour,flow_day,flow_month)
	 * @param $name
	 * @param $t
	 * @param $flow
	 */
	public function addFlow($table, $name, $t, $flow, $flow_cache = 0)
	{
		// 表名是 SQL 结构的一部分，不能参数化，必须白名单；其余值全部走预处理。
		static $tables = array('flow_hour' => true, 'flow_day' => true, 'flow_month' => true);
		$table = (string) $table;

		if (!isset($tables[$table])) {
			return false;
		}

		$flow = intval($flow);
		$flow_cache = intval($flow_cache);

		/* 与本类其它方法同一契约：flow.db 打不开时构造函数把 pdo 置为 false，
		 * 直接解引用会在 PHP 8 抛 Error（Call to a member function prepare()
		 * on false）。addFlow() 由 CDN 同步 / 流量 cron 调用，这类请求不应
		 * 因流量库不可用而 500，按「本轮无流量可写」静默返回。 */
		if (!is_object($this->pdo)) {
			return false;
		}

		$st = $this->pdo->prepare('UPDATE ' . $table . ' SET flow=flow+?,flow_cache=flow_cache+? WHERE name=? AND t=?');
		if ($st === false) {
			return false;
		}
		$st->execute(array($flow, $flow_cache, (string) $name, (string) $t));

		if ($st->rowCount() > 0) {
			return true;
		}

		$st = $this->pdo->prepare('INSERT INTO ' . $table . ' (name,t,flow,flow_cache) VALUES (?,?,?,?)');
		if ($st === false) {
			return false;
		}

		return $st->execute(array((string) $name, (string) $t, $flow, $flow_cache));
	}

	private function init()
	{
		$init_sql = array("CREATE TABLE [flow_hour] (\r\n\t\t\t\t[name] VARCHAR(255)  NULL,\r\n\t\t\t\t[t] VARCHAR(10)  NULL,\r\n\t\t\t\t[flow] INTEGER  NULL,\r\n\t\t\t\t[flow_cache] INTEGER  NULL,\r\n\t\t\t\tPRIMARY KEY ([name],[t])\r\n\t\t);", "CREATE TABLE [flow_day] (\r\n\t\t\t\t[name] VARCHAR(255)  NULL,\r\n\t\t\t\t[t] VARCHAR(8)  NULL,\r\n\t\t\t\t[flow] INTEGER  NULL,\r\n\t\t\t\t[flow_cache] INTEGER  NULL,\r\n\t\t\t\tPRIMARY KEY ([name],[t])\r\n\t\t);", "CREATE TABLE [flow_month] (\r\n\t\t\t\t[name] VARCHAR(255)  NULL,\r\n\t\t\t\t[t] VARCHAR(6)  NULL,\r\n\t\t\t\t[flow] INTEGER  NULL,\r\n\t\t\t\t[flow_cache] INTEGER  NULL,\r\n\t\t\t\tPRIMARY KEY ([name],[t])\r\n\t\t);");

		foreach ($init_sql as $sql) {
			$this->pdo->exec($sql);
		}

		return true;
	}

	private function upgrade()
	{
		/* 原实现每次构造都无条件 ALTER ADD COLUMN flow_cache：
		 * init() 建表时已经包含该列，第二次打开页面起就会抛
		 * "duplicate column name: flow_cache"（PDO 8.0 起默认抛异常），
		 * 流量统计与用户首页（getCurrentMonthFlow）随之 500。
		 * 这里按 PRAGMA 结果只补真正缺失的列，保持对旧库的升级能力。 */
		$tables = array('flow_hour', 'flow_day', 'flow_month');

		foreach ($tables as $table) {
			$st = $this->pdo->query('PRAGMA table_info(' . $table . ')');

			if ($st === false) {
				continue;
			}

			$has_cache = false;

			foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
				if (isset($row['name']) && $row['name'] === 'flow_cache') {
					$has_cache = true;
					break;
				}
			}

			if (!$has_cache) {
				$this->pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN flow_cache INTEGER NULL DEFAULT 0');
			}
		}

		return true;
	}

	/**
	 * 清除60天以前的数据
	 * @return boolean
	 */
	public function clean()
	{
		// 同 addFlow()：pdo=false 时 exec() 解引用会抛 Error，清理旧数据失败
		// 不应中断 CDN 同步/流量写入，按「无可清理数据」降级。
		if (!is_object($this->pdo)) {
			return false;
		}

		$t = date('YmdH', time() - 60 * 86400);
		$month = substr($t, 0, 6);
		$day = substr($t, 0, 8);
		$hour = $t;
		$clean_sql = array('BEGIN', 'DELETE FROM flow_hour WHERE t<\'' . $hour . '\'', 'DELETE FROM flow_day  WHERE t<\'' . $day . '\'', 'DELETE FROM flow_month WHERE t<\'' . $month . '\'', 'COMMIT');

		foreach ($clean_sql as $sql) {
			$this->pdo->exec($sql);
		}

		return true;
	}

	public function getPdo()
	{
		return $this->pdo;
	}
}


?>