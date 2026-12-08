<?php
abstract class DbProduct
{
	protected $pdo;

	static public function getUser($name)
	{
		$vhost_info = daocall('vhost', 'getVhost', array($name));

		/* getVhost 失败返回 false，取下标在 PHP 8 会告警；行缺失时回落用站点名作库名。 */
		if (is_array($vhost_info) && isset($vhost_info['db_name']) && $vhost_info['db_name'] != '') {
			return $vhost_info['db_name'];
		}

		return $name;
	}

	abstract public function connect($node);

	public function add($uid, $passwd)
	{
		$vhost['db_name'] = $uid;
		$vhost['passwd'] = $passwd;
		return $this->create($vhost);
	}

	abstract public function create($vhost);

	abstract public function change_quota($vhost);

	abstract public function remove($uid);

	abstract public function password($uid, $passwd);

	abstract public function dumpOutPassword($user);

	abstract public function dumpInPassword($user, $passwd);

	abstract public function used($uid);
}


?>