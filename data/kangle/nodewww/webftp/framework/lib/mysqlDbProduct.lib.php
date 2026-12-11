<?php
class MysqlDbProduct extends DbProduct
{
	public function connect($node)
	{
		$db_host = $node['db_host'];

		if ($db_host == '') {
			$db_host = 'localhost';
		}

		$dsn = 'mysql:host=' . $db_host;

		if ($node['db_port']) {
			$dsn .= ';port=' . $node['db_port'];
		}

		try {
			/* 本类 create()/remove()/password()/used()/dumpOutPassword() 全部按
			 * exec()/query() 返回 false 判错。PHP 8 的 PDO 默认 ERRMODE_EXCEPTION，
			 * SQL 失败（重复用户、权限不足等）会以 PDOException 击穿建站/删站，
			 * 而非返回 false 走友好失败，故显式设为静默模式。 */
			$this->pdo = new PDO($dsn, $node['db_user'], $node['db_passwd'], array(
				PDO::ATTR_TIMEOUT => 10,
				PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT,
			));
		}
		catch (Exception $e) {
			return false;
		}

		return true;
	}

	public function create($vhost)
	{
		$user = $vhost['db_name'];
		$passwd = $vhost['passwd'];
		if ($user == 'mysql' || $user == 'root') {
			return false;
		}

		$grant = 'GRANT ALL PRIVILEGES ON ' . $this->quoteIdent($user) . '.* TO '
			. $this->quoteStr($user) . '@' . $this->quoteStr('%');

		/* 本站栈以 mysql_native_password 为统一口径（init / grantPma / 改密均如此）：
		 * MySQL 8.4 默认插件是 caching_sha2，旧版 PHP mysqli 无法握手，站点建好后
		 * 应用会连不上库。先按 native 创建；外部库未启用该插件时退回默认插件，
		 * 避免建站直接失败。 */
		$sqls = array(
			'CREATE USER ' . $this->quoteStr($user) . '@' . $this->quoteStr('%')
				. ' IDENTIFIED WITH mysql_native_password BY ' . $this->quoteStr($passwd),
			'CREATE DATABASE IF NOT EXISTS ' . $this->quoteIdent($user),
			$grant
		);

		if (!$this->query($sqls)) {
			$sqls = array(
				'CREATE USER ' . $this->quoteStr($user) . '@' . $this->quoteStr('%')
					. ' IDENTIFIED BY ' . $this->quoteStr($passwd),
				'CREATE DATABASE IF NOT EXISTS ' . $this->quoteIdent($user),
				$grant
			);

			return $this->query($sqls);
		}

		return true;
	}

	public function change_quota($vhost)
	{
		return true;
	}

	public function delTestDatabase()
	{
		$sqls = array('DROP DATABASE `test`');
		return $this->query($sqls);
	}

	/**
	 * 标识符（库名/用户名）转义：用反引号包裹并把内部反引号翻倍。
	 * 标识符无法用预处理参数替代，必须在这里收敛，避免变量直接拼进 SQL 结构。
	 */
	private function quoteIdent($name)
	{
		return '`' . str_replace('`', '``', (string) $name) . '`';
	}

	/**
	 * 字符串字面量转义：优先交给 PDO::quote()（按当前连接字符集转义），
	 * 连接不可用时回退到「反斜杠 + 单引号」双转义，保证 ALTER USER 等
	 * 无法使用预处理语句的位置也不会被引号闭合注入。
	 */
	private function quoteStr($value)
	{
		$value = (string) $value;

		if ($this->pdo) {
			$quoted = $this->pdo->quote($value);
			if ($quoted !== false) {
				return $quoted;
			}
		}

		return '\'' . str_replace(array('\\', '\''), array('\\\\', '\'\''), $value) . '\'';
	}

	public function remove($uid)
	{
		$user = $uid;
		if ($user == 'mysql' || $user == 'root') {
			return false;
		}

		$sqls = array(
			'DROP USER ' . $this->quoteStr($user) . '@' . $this->quoteStr('%'),
			'DROP DATABASE ' . $this->quoteIdent($user)
		);
		return $this->query($sqls);
	}

	public function password($uid, $passwd)
	{
		$user = $uid;
		if ($user == 'mysql' || $user == 'root') {
			return false;
		}

		/* MySQL 8.0.11 起已移除 PASSWORD() 函数，旧语句在 8.4 上必然报错，
		 * 站点「修改数据库密码」会一直失败。改用 ALTER USER，并按本栈初始化
		 * 口径固定 mysql_native_password（compose 以 --mysql-native-password=ON
		 * 启用），与 grantPma() 保持一致，兼容旧版 PHP mysqli 驱动。 */
		return $this->query(array(
			'ALTER USER ' . $this->quoteStr($user) . '@' . $this->quoteStr('%')
			. ' IDENTIFIED WITH mysql_native_password BY ' . $this->quoteStr($passwd)
		));
	}

	/**
	 * 为 phpMyAdmin 单点登录创建/授权专用账号，并授予指定 vhost 数据库的完整权限。
	 * 由 vhost 面板 dbadmin() 调用（已通过节点特权账号连接），幂等可重复执行。
	 *
	 * @param string $dbName   vhost 数据库名
	 * @param string $pmaUser  SSO 账号名
	 * @param string $pmaPass  SSO 账号密码
	 * @return bool
	 */
	public function grantPma($dbName, $pmaUser, $pmaPass)
	{
		if (!$this->pdo) {
			return false;
		}
		if ($dbName == 'mysql' || $dbName == 'root' || $dbName == '') {
			return false;
		}
		if ($pmaUser == '' || $pmaPass == '') {
			return false;
		}

		$sqls = array(
			'CREATE DATABASE IF NOT EXISTS ' . $this->quoteIdent($dbName),
			/* 显式 mysql_native_password：与 mysqld --mysql-native-password=ON 及
			 * easypanel 旧驱动生态一致，规避 MySQL 8.4 默认 caching_sha2_password
			 * 在定制 php74 mysqlnd 上的兼容性不确定。CREATE 与 ALTER 同口径。 */
			'CREATE USER IF NOT EXISTS ' . $this->quoteStr($pmaUser) . '@' . $this->quoteStr('%')
				. ' IDENTIFIED WITH mysql_native_password BY ' . $this->quoteStr($pmaPass),
			/* NP-02：密钥轮换后已存在账号的密码必须同步，CREATE USER IF NOT EXISTS
			 * 不会更新密码，缺少本句会导致 SSO 凭据与 MySQL 侧不一致而登录失败。 */
			'ALTER USER ' . $this->quoteStr($pmaUser) . '@' . $this->quoteStr('%')
				. ' IDENTIFIED WITH mysql_native_password BY ' . $this->quoteStr($pmaPass),
			'GRANT ALL PRIVILEGES ON ' . $this->quoteIdent($dbName) . '.* TO '
				. $this->quoteStr($pmaUser) . '@' . $this->quoteStr('%'),
			'FLUSH PRIVILEGES',
		);
		return $this->query($sqls);
	}

	/**
	 * NP-03：回收账号的全部权限（用于清理旧共享 SSO 账号 easypanel_pma 的
	 * 历史累积授权）。REVOKE ALL 幂等，账号不存在时返回错误由调用方忽略。
	 *
	 * @param string $pmaUser 待回收的 MySQL 账号名
	 * @return bool
	 */
	public function revokePma($pmaUser)
	{
		if (!$this->pdo) {
			return false;
		}
		if ($pmaUser == '' || $pmaUser == 'root') {
			return false;
		}
		$sqls = array(
			'REVOKE ALL PRIVILEGES, GRANT OPTION FROM ' . $this->quoteStr($pmaUser)
				. '@' . $this->quoteStr('%'),
			'FLUSH PRIVILEGES',
		);
		return $this->query($sqls);
	}

	public function used($uid, $failedreturnfalse = false)
	{
		$user = $uid;
		if ($user == 'mysql' || $user == 'root') {
			return false;
		}

		$sql = 'SELECT sum(Data_length ) + sum( Index_length ) FROM information_schema.`TABLES` WHERE TABLE_SCHEMA = ' . $this->quoteStr($user);
		$result = $this->pdo->query($sql);

		if (!$result) {
			if ($failedreturnfalse) {
				return false;
			}

			return 0;
		}

		$row = $result->fetch();
		return $row[0] / 1048576;
	}

	private function query(array $sqls)
	{
		// 与 connect() 的静默模式保持一致：即便 pdo 来自其他注入路径，失败也按
		// exec() 返回 false + errorCode() 判错，不得抛 PDOException。
		$this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
		$i = 0;

		while ($i < count($sqls)) {
			$result = $this->pdo->exec($sqls[$i]);
			if (!$result && $this->pdo->errorCode() != '00000') {
				return false;
			}

			++$i;
		}

		return true;
	}

	public function dumpOutPassword($user)
	{
		/* MySQL 5.7.6+ / 8.x 已用 authentication_string 取代 Password 列；
		 * 仍查 Password 会让迁移拿不到密码哈希，目标站数据库口令随机化。 */
		$sql = 'SELECT authentication_string AS Password FROM user WHERE User=' . $this->quoteStr($user) . ' LIMIT 1';
		$this->pdo->exec('USE mysql');
		$result = $this->pdo->query($sql);

		// MySQL 5.6 只有 Password 列；5.7.6+/8.x 只有 authentication_string。
		// 先查新列，失败再退回旧列，保证新旧源库都能导出哈希。
		if (!$result) {
			$result = $this->pdo->query('SELECT Password FROM user WHERE User=' . $this->quoteStr($user) . ' LIMIT 1');
		}

		// query() 失败返回 false，直接 ->fetch() 在 PHP 8 抛致命 TypeError；fetch 无
		// 结果返回 false 时取 ['Password'] 下标也会告警。失败降级为 false：调用方
		// 仅把结果写入迁移 JSON，不二次解引用，false 可被安全编码。
		if (!$result) {
			return false;
		}

		$ret = $result->fetch(PDO::FETCH_ASSOC);

		return is_array($ret) && isset($ret['Password']) ? $ret['Password'] : false;
	}

	public function dumpInPassword($user, $passwd)
	{
		if ($user == 'mysql' || $user == 'root') {
			return false;
		}

		$passwd = (string) $passwd;

		if ($passwd === '') {
			return false;
		}

		/* 迁移传入的是 mysql.user 里的哈希：必须用 IDENTIFIED WITH ... AS 回填，
		 * 否则 SET PASSWORD/IDENTIFIED BY 会把哈希本身当成明文口令。插件名由
		 * 哈希形态白名单判定，不取自外部输入。 */
		if (preg_match('/^\*[0-9A-Fa-f]{40}$/', $passwd)) {
			$plugin = 'mysql_native_password';
		}
		else if (strpos($passwd, '$A$') === 0) {
			$plugin = 'caching_sha2_password';
		}
		else {
			$plugin = '';
		}

		if ($plugin === '') {
			return $this->query(array(
				'ALTER USER ' . $this->quoteStr($user) . '@' . $this->quoteStr('%')
				. ' IDENTIFIED BY ' . $this->quoteStr($passwd)
			));
		}

		return $this->query(array(
			'ALTER USER ' . $this->quoteStr($user) . '@' . $this->quoteStr('%')
			. ' IDENTIFIED WITH ' . $plugin . ' AS ' . $this->quoteStr($passwd)
		));
	}

	public function getAllUsed()
	{
		$sql = 'SELECT TABLE_SCHEMA as name,sum(Data_length ) + sum( Index_length ) as size FROM information_schema.`TABLES` group by TABLE_SCHEMA';
		$result = $this->pdo->query($sql);

		if (!$result) {
			return false;
		}

		return $result->fetchAll();
	}
}

?>