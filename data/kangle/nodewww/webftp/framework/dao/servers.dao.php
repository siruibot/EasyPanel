<?php
class ServersDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('server' => 'server', 'ns' => 'ns');
		$this->MAP_TYPE = array();
		$this->_TABLE = 'servers';
		$this->_DBFILE = 'dns';
	}

	public function serverAdd($arr)
	{
		return $this->insert($arr);
	}

	public function serverUpdate($server, $arr)
	{
		$where = $this->getFieldValue2('server', $server);
		return $this->update($arr, $where);
	}

	public function serverDel($server)
	{
		return $this->delData($this->getFieldValue2('server', $server));
	}

	public function serverPageList($page, $page_count, &$count)
	{
		$fields = array('server', 'ns');
		$order_field = 'server';

		$where = '';
		return $this->selectPage($fields, $where, $order_field, true, $page, $page_count, $count);
	}

	public function serverGet($where_arr = null, $fields = null)
	{
		$where = null;
		$type = 'rows';

		/* 管理页多处以 array() 调用（列出全部 DNS 服务器），
		 * 直接取 ['server'] 在 PHP 8 会报未定义下标。 */
		$where_arr = is_array($where_arr) ? $where_arr : array();

		if (!empty($where_arr['server'])) {
			$where = $this->getFieldValue2('server', $where_arr['server']);
			$type = 'row';
		}

		return $this->select($fields, $where, $type);
	}
}

?>