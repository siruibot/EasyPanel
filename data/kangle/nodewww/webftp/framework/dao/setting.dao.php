<?php
class SettingDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('name' => 'name', 'value' => 'value');
		$this->MAP_TYPE = array();
		$this->_TABLE = DBPRE . 'setting';
	}

	public function add($name, $value)
	{
		$arr['name'] = $name;
		$arr['value'] = $value;
		return $this->insert($arr, 'REPLACE');
	}

	public function get($name)
	{
		$ret = $this->getData2(array('value'), $this->getFieldValue2('name', $name), 'row');

		if (!$ret) {
			return null;
		}

		return $ret['value'];
	}

	/**
	 * 插入值需要叠加的字段
	 * $value int
	 * @param string $name
	 * @param int $value
	 */
	public function _setStackValue($name, $value)
	{
		// value 语义是整数增量；name 拼入字符串条件，统一转义/取整，避免调用方
		// 传入未过滤数据形成注入或把非数字写入计数列。
		$value = intval($value);
		$name_sql = '\'' . $this->daddslashes((string) $name) . '\'';
		$sql = 'select name as name ,value as value from ' . $this->_TABLE . ' where name=' . $name_sql;
		$result = $this->executex($sql, 'row');

		if (!$result) {
			$sql = 'insert into ' . $this->_TABLE . ' (`name`,`value`) values (' . $name_sql . ',' . $value . ')';
			return $this->executex($sql);
		}

		$sql = 'update ' . $this->_TABLE . ' set `value`=`value`+' . $value . ' where name=' . $name_sql;
		return $this->executex($sql);
	}

	public function getAll()
	{
		$list = $this->getData();
		$arr = array();

		/* 设置表为空（全新安装、升级首次请求）时返回空数组而不是 null：
		 * 29 处调用方都直接 $setting['x'] 取值，null 会在 PHP 8 触发
		 * "Trying to access array offset on null"，登录页/备份页等入口白屏告警。 */
		if (!$list) {
			return $arr;
		}

		foreach ($list as $item) {
			$arr[$item['name']] = $item['value'];
		}

		return $arr;
	}
}

?>