<?php
class SlavesDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('server' => 'server', 'slave' => 'slave', 'ns' => 'ns', 'skey' => 'skey');
		$this->MAP_TYPE = array();
		$this->_TABLE = 'slaves';
		$this->_DBFILE = 'dns';
	}

	public function slaveAdd($arr)
	{
		return $this->insert($arr);
	}

	public function slaveDel($server, $slave = null)
	{
		$where = $this->getFieldValue2('server', $server);

		if ($slave) {
			$where .= ' and ' . $this->getFieldValue2('slave', $slave);
		}

		return $this->delData($where);
	}

	public function slaveUpdate($server, $slave, $arr)
	{
		return $this->update($arr, $this->getFieldValue2('server', $server) . ' and ' . $this->getFieldValue2('slave', $slave));
	}

	public function slavePageList($page, $page_count, &$count, $where_arr = null)
	{
		$fields = array('server', 'slave', 'skey', 'ns');

		// count 必须按引用回传，否则控制器拿到的总数恒为 0，分页永远停在 0/0。
		$where_arr = is_array($where_arr) ? $where_arr : array();
		$where = null;
		$order_field = 'slave';

		if (isset($where_arr['server']) && $where_arr['server']) {
			$where = $this->getFieldValue2('server', $where_arr['server']);
		}

		return $this->selectPage($fields, $where, $order_field, true, $page, $page_count, $count);
	}

	public function slavesGet($where_arr = null)
	{
		$where_arr = is_array($where_arr) ? $where_arr : array();
		$where = null;
		$type = 'rows';
		$fields = array('server', 'slave', 'ns', 'skey');

		if (isset($where_arr['server']) && $where_arr['server']) {
			$where = $this->getFieldValue2('server', $where_arr['server']);
			$type = 'rows';

			if (isset($where_arr['slave']) && $where_arr['slave']) {
				$where .= ' and ' . $this->getFieldValue2('slave', $where_arr['slave']);
				$type = 'row';
			}
		}

		return $this->select($fields, $where, $type);
	}
}

?>