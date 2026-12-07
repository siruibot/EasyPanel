<?php
class ProductAPI extends API
{
	public function __construct()
	{
		load_lib('pub:product');
		parent::__construct();
	}

	/**
	 * 析构函数 **/
	public function __destruct()
	{
		parent::__destruct();
	}

	/**
	 * 后续版本将用db_name取代uid为数据库账号
	 * Enter description here ...
	 * @param unknown_type $array
	 */
	public function getDbName($array)
	{
		if ($array['db_name'] != '') {
			return $array['db_name'];
		}

		if (substr($array['uid'], 0, 1) == 'a') {
			return $array['uid'];
		}

		return 'a' . $array['uid'];
	}

	protected function getVhostProducts(&$products)
	{
		$products[] = array('name' => '--虚拟主机产品--', 'type' => '', 'id' => 0);
		// 本仓库产品数据在 product 表（ProductDAO），没有 vhostproduct DAO。
		$data = daocall('product', 'getProducts', array());

		// 查询失败时 DAO 可能返回 false：原实现直接 count() 在 PHP 8 抛 TypeError，
		// 产品下拉框整页 500。降级为仅含分组头，其余产品列表为空。
		if (!is_array($data)) {
			return;
		}

		foreach ($data as $row) {
			if (!is_array($row)) {
				continue;
			}

			$products[] = array(
				'name' => isset($row['product_name']) ? $row['product_name'] : '',
				'type' => 'vhost',
				'id' => isset($row['id']) ? $row['id'] : 0,
			);
		}
	}

	/**
	 * @deprecated 请使用product.lib.php接口
	 * @param unknown_type $id
	 */
	public function getVhostProduct($id)
	{
		$product = daocall('product', 'getProduct', array($id));

		if (!is_array($product)) {
			return false;
		}

		if (!isset($product['name']) && isset($product['product_name'])) {
			$product['name'] = $product['product_name'];
		}

		return $product;
	}

	public function getProducts()
	{
		$products = array();
		$this->getVhostProducts($products);
		return $products;
	}

	/**
	 * 依据$product_type产生一个Product类
	 */
	public function newProduct($product_type)
	{
		$className = $product_type . 'Product';
		$lib = 'pub:' . $className;
		load_lib($lib);
		$className[0] = strtoupper($className[0]);
		return new $className();
	}
}

?>