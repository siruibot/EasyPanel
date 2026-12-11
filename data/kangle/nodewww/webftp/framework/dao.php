<?php
class DAO
{
	protected $MAP_ARR = null;
	protected $MAP_TYPE = null;
	protected $_TABLE = null;
	protected $_DBFILE = 'vhs';

	public function __construct()
	{
		load_lib('pub:db');
	}

	public function __destruct()
	{
	}

	public function selectPage($fields, $where, $order_field, $desc, $page, $page_count, &$count)
	{
		if ($where && $where != '') {
			$where = ' WHERE ' . $where;
		}

		$count_sql = 'SELECT COUNT(*) AS count FROM ' . $this->_TABLE . $where;
		$ret = $this->executex($count_sql, 'row');
		// 查询失败时 executex() 返回 false；直接取下标会在 PHP 8 告警并把
		// $count 置空，分页器随后按空值计算页数。
		$count = (is_array($ret) && isset($ret['count'])) ? intval($ret['count']) : 0;

		// 分页参数兜底：page/page_count 来自控制器，可能为 0 或负数
		// （空列表时 ceil(0/N)=0 会被上游回填成 page=0），
		// 负数会让 LIMIT 偏移变成负值，SQLite 行为不确定，统一夹到 >=1。
		$page = intval($page);
		$page_count = intval($page_count);

		if ($page < 1) {
			$page = 1;
		}

		if ($page_count < 1) {
			$page_count = 1;
		}

		$sql = 'SELECT ' . ($fields ? $this->queryFields($fields) : $this->AllQueryFields()) . ' FROM ' . $this->_TABLE . $where;

		// 排序字段白名单：$order_field 可能直接来自请求参数（如 ?order=xxx），
		// 若不在 MAP_ARR 中，拼接出空标识符 `ORDER BY ``` 会让整条 SQL 语法错误；
		// 数组值还会触发「Illegal offset type」。只接受映射表中的字符串键。
		if (is_string($order_field) && $order_field !== ''
			&& is_array($this->MAP_ARR) && isset($this->MAP_ARR[$order_field])
			&& is_string($this->MAP_ARR[$order_field]) && $this->MAP_ARR[$order_field] !== '') {
			$sql .= ' ORDER BY `' . $this->MAP_ARR[$order_field] . '`';

			if ($desc) {
				$sql .= ' DESC';
			}
		}

		$sql .= ' LIMIT ' . ($page - 1) * $page_count . ',' . $page_count;
		return $this->executex($sql, 'rows');
	}

	protected function connect()
	{
		global $default_db;
		global $dbs;

		if (!isset($dbs[$this->_DBFILE]) || $dbs[$this->_DBFILE] === null) {
			$dsn = 'sqlite:' . $GLOBALS['safe_dir'] . $this->_DBFILE . '.db';
			$dbs[$this->_DBFILE] = db_connect($dsn);
		}

		/* 默认库全局变量只服务少量历史接口。DNS DAO（domains/records/...）可能
		 * 先于 vhs 建立连接，此时 $dbs['vhs'] 尚不存在：直接取下标会触发未定义
		 * 键告警并把 null 写进全局。缺失时保持 null，等 vhs 首次连接再补齐。 */
		$default_db = isset($dbs['vhs']) ? $dbs['vhs'] : null;
		return $dbs[$this->_DBFILE];
	}

	protected function getPdo()
	{
		return $this->connect();
	}

	public function begin()
	{
		return $this->connect()->beginTransaction();
	}

	public function commit()
	{
		return $this->connect()->commit();
	}

	public function rollback()
	{
		return $this->connect()->rollBack();
	}

	protected function executex($sql, $type = 'result')
	{
		$row = db_query($this->connect(), $sql, $type);
		return $row;
	}

	/**
	 * 执行sql语句
	 * @param String host 	          主机
	 * @param String dbname 	数据库名称
	 * @param String sql		sql语句
	 * @param String type		执行类型。row:单条查询；rows:多条查询；result:执行动作
	 */
	protected function execute($host, $dbname, $sql, $type = 'result')
	{
		$row = db_query($this->connect(), $sql, $type);
		return $row;
	}

	public function getTable()
	{
		return $this->_TABLE;
	}

	public function getCols()
	{
		return $this->MAP_ARR;
	}

	public function delData($where)
	{
		$sql = 'DELETE FROM ' . $this->_TABLE;
		if ($where && $where != '') {
			$sql .= ' WHERE ' . $where;
		}

		return $this->executex($sql);
	}

	public function export()
	{
		$tbl = $this->_TABLE;
		$sql = 'SELECT ';
	}

	public function select($fields, $where = '', $type = 'rows', $order = '')
	{
		$tbl = $this->_TABLE;
		$sql = 'SELECT ';

		if ($fields) {
			$sql .= $this->queryFields($fields);
		}
		else {
			$sql .= $this->AllQueryFields();
		}

		$sql .= ' FROM ' . $this->_TABLE;

		if ($where != '') {
			$sql .= ' WHERE ' . $where;
		}

		if ($order) {
			$safe = $this->safeOrder($order);
			if ($safe !== '') {
				$sql .= ' ORDER BY ' . $safe;
			}
		}

		return $this->executex($sql, $type);
	}

	public function isok()
	{
		$sql = 'PRAGMA integrity_check(1)';
		return $this->executex($sql, 'row');
	}

	/**
	 * @deprecated use select
	 * Enter description here ...
	 * @param unknown_type $where
	 * @param unknown_type $type
	 */
	public function getData($where = '', $type = 'rows')
	{
		$tbl = $this->_TABLE;
		$sql = 'SELECT ' . $this->AllQueryFields() . ' FROM ' . $this->_TABLE;

		if ($where != '') {
			$sql .= ' WHERE ' . $where;
		}

		return $this->executex($sql, $type);
	}

	/**
	 * @deprecated use select
	 * Enter description here ...
	 * @param unknown_type $fields
	 * @param unknown_type $where
	 * @param unknown_type $type
	 */
	public function getData2($fields, $where = '', $type = 'rows')
	{
		$tbl = $this->_TABLE;
		$sql = 'SELECT ';

		if ($fields) {
			$sql .= $this->queryFields($fields);
		}
		else {
			$sql .= $this->AllQueryFields();
		}

		$sql .= ' FROM ' . $this->_TABLE;

		if ($where != '') {
			$sql .= ' WHERE ' . $where;
		}

		return $this->executex($sql, $type);
	}

	public function update($arr, $where)
	{
		$fields_str = '';

		foreach ($arr as $field => $value) {
			if (!array_key_exists($field, $this->MAP_ARR)) {
				continue;
			}

			// MAP_TYPE 只登记非字符串字段；未登记的字段按字符串处理，直接取下标
			// 会在 PHP 8 报 Undefined array key（例如产品名的 product_name）。
			if ($this->MAP_TYPE != null && isset($this->MAP_TYPE[$field]) && $this->MAP_TYPE[$field] & FIELD_TYPE_AUTO) {
				continue;
			}

			if ($fields_str != '') {
				$fields_str .= ',';
			}

			$fields_str .= $this->getFieldValue2($field, $value);
		}

		$sql = 'UPDATE ' . $this->_TABLE . ' SET ' . $fields_str;

		if ($where != '') {
			$sql .= ' WHERE ' . $where;
		}

		return $this->executex($sql);
	}

	public function insert($arr, $cmd = 'INSERT')
	{
		$fields = '';
		$values = '';

		foreach ($arr as $key => $value) {
			if (!array_key_exists($key, $this->MAP_ARR)) {
				continue;
			}

			if ($this->MAP_TYPE != null && isset($this->MAP_TYPE[$key]) && $this->MAP_TYPE[$key] & FIELD_TYPE_AUTO) {
				continue;
			}

			if ($fields != '') {
				$fields .= ',';
				$values .= ',';
			}

			$fields .= '`' . $this->MAP_ARR[$key] . '`';
			$values .= $this->getFieldValue($key, $value);
		}

		if (empty($fields) || empty($values)) {
			return false;
		}

		$sql = $cmd . ' INTO ' . $this->_TABLE . (' (' . $fields . ') VALUES (' . $values . ')');
		return $this->executex($sql);
	}

	/**
	 * @deprecated use insert
	 * Enter description here ...
	 * @param unknown_type $arr
	 */
	public function insertData($arr)
	{
		$fields = '';
		$values = '';

		foreach ($arr as $key => $value) {
			if (!array_key_exists($key, $this->MAP_ARR)) {
				continue;
			}

			if ($this->MAP_TYPE != null && isset($this->MAP_TYPE[$key]) && $this->MAP_TYPE[$key] & FIELD_TYPE_AUTO) {
				continue;
			}

			if ($fields != '') {
				$fields .= ',';
				$values .= ',';
			}

			$fields .= '`' . $this->MAP_ARR[$key] . '`';
			$values .= $this->getFieldValue($key, $value);
		}

		if (empty($fields) || empty($values)) {
			return false;
		}

		$sql = 'INSERT INTO ' . $this->_TABLE . (' (' . $fields . ') VALUES (' . $values . ')');
		return $this->executex($sql);
	}

	/**
	 * 插入数据库语句组装
	 * @param table 表名
	 * @param Array 插入数据
	 * @param Array 映射数组
	 */
	protected function insertSql($table, &$infoAry, $mapArr)
	{
		return $this->insertData($infoAry);
	}

	protected function AllQueryFields()
	{
		$fieldstr = '';

		foreach ($this->MAP_ARR as $field) {
			if ($fieldstr != '') {
				$fieldstr .= ',';
			}

			$fieldstr .= '`' . $this->MAP_ARR[$field] . '` AS `' . $field . '`';
		}

		return $fieldstr;
	}

	protected function queryFields(&$fields)
	{
		$fieldstr = '';

		foreach ($fields as $field) {
			if ($fieldstr != '') {
				$fieldstr .= ',';
			}

			$fieldstr .= '`' . $this->MAP_ARR[$field] . '` AS `' . $field . '`';
		}

		return $fieldstr;
	}

	protected function getFields($fields, $array)
	{
		$fields_str = '';
		$i = 0;

		while ($i < count($fields)) {
			if ($fields_str != '') {
				$fields_str .= ',';
			}

			$fields_str .= $this->getFieldValue2($fields[$i], $array[$fields[$i]]);
			++$i;
		}

		return $fields_str;
	}

	/**
	 *  DEPRICATED
	 * 更新数据库字段组装
	 * @param Array updateAry	更新数组
	 * @param Array mapArr	映射数组
	 */
	protected function updateFields(&$updateAry, &$mapArr)
	{
		$fields_str = '';

		foreach ($updateAry as $field => $value) {
			if (!array_key_exists($field, $mapArr) || $mapArr[$field][2] === 0) {
				continue;
			}

			$fields_str .= $mapArr[$field] . ' = ' . $this->getFieldValue($field, $value) . ',';
		}

		$fields_str = trim($fields_str, ',');
		return $fields_str;
	}

	protected function daddslashes($string)
	{
		// 可空字段（如 vhost.passwd）在库里是 NULL，直接传给 str_replace()
		// 在 PHP 8.1+ 触发 "Passing null to parameter" 弃用告警；null 与 ''
		// 拼出的 SQL 完全一致，这里统一归一为字符串。
		$string = is_scalar($string) ? strval($string) : '';
		return str_replace('\'', '\'\'', $string);
	}

	/**
	 * ORDER BY 白名单：只允许 列名 [ASC|DESC]，多项以逗号分隔。
	 * 不合法时返回空串，由调用方回落到默认排序，避免标识符位置被注入。
	 */
	protected function safeOrder($order)
	{
		$order = trim((string) $order);
		if ($order === '') {
			return '';
		}
		if (!preg_match('/^[A-Za-z0-9_]+([[:space:]]+(ASC|DESC))?([[:space:]]*,[[:space:]]*[A-Za-z0-9_]+([[:space:]]+(ASC|DESC))?)*$/i', $order)) {
			return '';
		}
		return $order;
	}

	protected function getFieldValue2($name, $value)
	{
		return '`' . $this->MAP_ARR[$name] . '`' . '=' . $this->getFieldValue($name, $value);
	}

	protected function getFieldValue($name, $value)
	{
		if ($this->MAP_TYPE == null) {
			return '\'' . $this->daddslashes($value) . '\'';
		}

		// MAP_TYPE 只声明非字符串字段（字符串字段不登记），未登记的字段即字符串。
		// 直接取下标会在 PHP 8 报 Undefined array key，虽然结果同为字符串分支。
		if (!isset($this->MAP_TYPE[$name])) {
			return '\'' . $this->daddslashes($value) . '\'';
		}

		switch ($this->MAP_TYPE[$name] & 255) {
		case FIELD_TYPE_INT:
			return intval($value);
		case FIELD_TYPE_MD5:
			// md5(null) 在 PHP 8.1+ 是弃用调用；md5('') 与原结果一致。
			return '\'' . md5(is_scalar($value) ? strval($value) : '') . '\'';
		case FIELD_TYPE_DATETIME:
			// 仅放行 now() 产生的数据库表达式；其余一律按字符串转义，
			// 防止未来把外部输入写进 DATETIME 字段时形成注入点。
			$v = (string) $value;
			if (in_array($v, array('NOW()', 'CURRENT_TIMESTAMP', 'datetime(\'now\')'), true)) {
				return $v;
			}
			return '\'' . $this->daddslashes($v) . '\'';
		}

		return '\'' . $this->daddslashes($value) . '\'';
	}

	protected function now()
	{
		if (defined('DAO_MYSQL_DRIVER')) {
			return 'NOW()';
		}

		if (defined('DAO_SQLITE_DRIVER')) {
			return 'datetime(\'now\')';
		}

		return time();
	}
}

function select_db($dbname)
{
	$GLOBALS['db_cfg']['default'] = array('dsn' => 'sqlite:' . $GLOBALS['safe_dir'] . $dbname);
}

function close_all_db()
{
	global $default_db;
	global $dbs;
	$default_db = null;
	$dbs = null;
}

define('FIELD_TYPE_STRING', 0);
define('FIELD_TYPE_INT', 1);
define('FIELD_TYPE_MD5', 2);
define('FIELD_TYPE_DATETIME', 4);
define('FIELD_TYPE_AUTO', 1 << 28);

?>