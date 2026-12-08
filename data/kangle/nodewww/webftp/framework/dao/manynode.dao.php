<?php
class ManynodeDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('name' => 'name', 'host' => 'host', 'port' => 'port', 'mem' => 'mem', 'skey' => 'skey', 'synctime' => 'synctime', 'syncstatus' => 'syncstatus', 'region' => 'region', 'backup_host' => 'backup_host', 'version' => 'version');
		$this->MAP_TYPE = array('syncstatus' => FIELD_TYPE_INT, 'version' => FIELD_TYPE_INT);
		$this->_TABLE = DBPRE . 'manynode';
	}

	/**
	 * 历史库的 manynode 只有 name/host/port/skey/mem 等基础列。
	 * 新增的 region/backup_host/version 采用请求内惰性迁移，避免既未跑
	 * upgrade.sql、又直接查询新列导致整页 SQL 报错；迁移只做一次。
	 */
	private function ensureColumns()
	{
		static $done = false;

		if ($done) {
			return;
		}

		$done = true;
		$rows = $this->executex('PRAGMA table_info(' . $this->_TABLE . ')', 'rows');

		if (!is_array($rows) || count($rows) <= 0) {
			return;
		}

		$have = array();

		foreach ($rows as $row) {
			if (is_array($row) && isset($row['name'])) {
				$have[strval($row['name'])] = true;
			}
		}

		$columns = array(
			'region' => 'TEXT NULL',
			'backup_host' => 'TEXT NULL',
			'version' => 'INTEGER NOT NULL DEFAULT 0',
		);

		foreach ($columns as $column => $definition) {
			if (isset($have[$column])) {
				continue;
			}

			$this->executex('ALTER TABLE ' . $this->_TABLE . ' ADD COLUMN ' . $column . ' ' . $definition, 'result');
		}
	}

	public function add($name, $host, $port, $skey, $mem, $region = '', $backup_host = '', $version = 0)
	{
		$this->ensureColumns();
		$arr = array('name' => $name, 'host' => $host, 'port' => $port, 'skey' => $skey, 'mem' => $mem, 'region' => $region, 'backup_host' => $backup_host, 'version' => intval($version));
		return $this->insert($arr, 'REPLACE');
	}

	public function del($name)
	{
		$this->ensureColumns();
		return $this->delData($this->getFieldValue2('name', $name));
	}

	public function getCount()
	{
		$this->ensureColumns();
		$sql = 'SELECT count(*) as c FROM ' . $this->_TABLE;
		$result = $this->executex($sql, 'row');

		if (!$result) {
			return 0;
		}

		return intval($result['c']);
	}

	public function get($name = null)
	{
		$this->ensureColumns();
		$where = '';
		$type = 'rows';

		if ($name != null) {
			$where = $this->getFieldValue2('name', $name);
			$type = 'row';
		}

		return $this->select(null, $where, $type);
	}

	public function updateManynode($name, $arr)
	{
		$this->ensureColumns();
		return $this->update($arr, $this->getFieldValue2('name', $name));
	}

	public function pageList($page, $page_count, &$count, $region = '')
	{
		$this->ensureColumns();
		$where = null;

		if (is_string($region) && $region !== '') {
			$where = $this->getFieldValue2('region', $region);
		}

		$order_field = 'name';
		$desc = true;
		return $this->selectPage(array('name', 'host', 'port', 'skey', 'mem', 'synctime', 'syncstatus', 'region', 'backup_host', 'version'), $where, $order_field, $desc, $page, $page_count, $count);
	}

	/**
	 * 已有节点使用的区域列表（供筛选/按区同步下拉）
	 */
	public function regions()
	{
		$this->ensureColumns();
		$sql = 'SELECT DISTINCT region FROM ' . $this->_TABLE . " WHERE region IS NOT NULL AND region <> '' ORDER BY region ASC";
		$rows = $this->executex($sql, 'rows');

		if (!is_array($rows)) {
			return array();
		}

		$out = array();

		foreach ($rows as $row) {
			if (is_array($row) && isset($row['region']) && strval($row['region']) !== '') {
				$out[] = strval($row['region']);
			}
		}

		return $out;
	}
}

?>
