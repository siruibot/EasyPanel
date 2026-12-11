<?php
abstract class Product
{
	/**
	 * 计算金额
	 * @param $price 每年的价格
	 * @param $month 月份
	 */
	public function caculatePrice($price, $month)
	{
		if ($this->isYears($month)) {
			return $price * $month / 12;
		}

		$price = $price / 12;
		$price *= $month;

		if ($month == 1) {
		}

		return $price;
	}

	public function isYears($month)
	{
		return $month / 12 * 12 == $month;
	}

	/**
	 * 购买产品
	 * @param $username 用户名	@deprecate 
	 * @param $product_id 产品ID
	 * @param $suser 产品参数
	 * @$suser['init'] =1 表示新建,否则为重建
	 */
	public function sell($username, $product_id, $suser)
	{
		global $default_db;
		/* 控制器/DA API 传入的参数不一定带全配额键；先归一，避免下面读取
		 * db_type / db_quota 时产生 PHP 8 未定义下标告警。 */
		foreach (array('name' => '', 'db_quota' => 0, 'db_type' => '') as $key => $default) {
			if (!isset($suser[$key])) {
				$suser[$key] = $default;
			}
		}
		$username = $suser['name'];

		if (!$this->checkParam($username, $suser)) {
			return false;
		}

		$info = $suser;
		$info['node'] = 'localhost';

		if (!empty($suser['module'])) {
			$suser['templete'] = 'easypanel';
			unset($suser['subtemplete']);
		}

		if (isset($suser['edit']) && $suser['edit'] == 1) {
			$vhost = daocall('vhost', 'getVhost', array($suser['name']));
		}

		if (!$this->create($username, $suser, $info)) {
			return false;
		}

		daocall('vhostinfo', 'addBind', array(
			$suser['name'],
			isset($suser['ip']) ? $suser['ip'] : '',
			isset($suser['port']) ? $suser['port'] : ''
		));
		notice_cdn_changed($username);

		if (isset($suser['edit']) && $suser['edit'] == 1) {
			$sync_db = false;

			// getVhost 查询失败返回 false，直接取 db_quota/db_type/db_name 在
			// PHP 8 会连续告警；站点行缺失时跳过数据库重建判定。
			if (is_array($vhost) && 0 < $vhost['db_quota']) {
				if ($vhost['db_type'] != $suser['db_type'] || $suser['db_quota'] == 0) {
					$db = apicall('nodes', 'makeDbProduct', array('localhost', $vhost['db_type']));

					if (is_object($db)) {
						$db->remove($vhost['db_name']);
						$db->change_quota($vhost);
					}

					if (0 < $suser['db_quota']) {
						$sync_db = true;
					}
				}
			}
			else {
				if (0 < $suser['db_quota']) {
					$sync_db = true;
				}
			}

			return apicall('vhost', 'resync', array($suser['name'], $sync_db, false));
		}

		$synced = $this->sync($username, $suser, $info);

		if (!$synced) {
			/* create() 已把站点行写入库，随后 sync() 才重载 kangle。重载失败
			 * （节点配置缺失 / kangle 不可达）时若不回滚，面板会留下一个
			 * kangle 从未加载的站点；更糟的是同名重试会撞上 checkName 的
			 * 「该用户名已使用」，用户无法自愈。这里只清理本次新建的站点行
			 * 与绑定信息（含 addDomains 刚写入的域名）；数据库不自动删除，
			 * 避免误删迁移/重装场景下同名的历史数据。 */
			daocall('vhostinfo', 'delAllInfo', array($username));
			daocall('vhost', 'delVhost', array($username));

			return false;
		}

		return true;
	}

	/**
	 * @deprecated
	 * 续费操作
	 * @param $username
	 * @param $susername
	 * @param $month
	 */
	public function renew($username, $susername, $month)
	{
	}

	/**
	 * 产品升级。
	 * @deprecated
	 * @param  $username
	 * @param  $susername
	 * @param  $new_product_id
	 */
	public function upgrade($username, $susername, $new_product_id)
	{
	}

	/**
	 * 得到产品信息
	 * @param $product_id 产品ID
	 */
	abstract public function getInfo($product_id, $susername = null);

	/**
	 * 给付产品,这一步只插入数据库
	 * @param  $user
	 * @param  $product_id
	 * @param  $month
	 * @param  $param
	 * @param  $params
	 */
	abstract protected function create($username, &$suser = array(), $product_info = array());

	/**
	 * 
	 * 更新用户数据
	 * @param $susername  用户名
	 * @param $month      月份
	 * @param $product_id 新产品ID,如果是0，则不更新
	 */
	abstract protected function addMonth($susername, $month);

	/**
	 * 
	 * 更改产品类型
	 * @param $susername
	 * @param $product_id
	 */
	abstract protected function changeProduct($susername, $product_id);

	/**
	 * 同步产品到磁盘或者远程
	 * @param  $user
	 * @param  $param
	 */
	abstract public function sync($username, $suser, $product_info);

	abstract protected function resync($username, $suser, $oproduct, $nproduct = null);

	abstract public function getSuser($susername);

	abstract public function checkParam($username, $suser);
}


?>