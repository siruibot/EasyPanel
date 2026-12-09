<?php
class HttpauthDAO extends DAO
{
	public function __construct()
	{
		parent::__construct();
		$this->MAP_ARR = array('vhost' => 'vhost', 'user' => 'user', 'passwd' => 'passwd');
		$this->MAP_TYPE = array();
		$this->_TABLE = 'httpauth';
	}

	public function add($vhost, $user, $passwd)
	{
		return $this->insert(array('vhost' => $vhost, 'user' => $user, 'passwd' => $this->getPassword($passwd)));
	}

	public function del($vhost, $user)
	{
		$where = $this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('user', $user);
		return $this->delData($where);
	}

	public function changePassword($vhost, $user, $passwd)
	{
		$where = $this->getFieldValue2('vhost', $vhost) . ' AND ' . $this->getFieldValue2('user', $user);
		return $this->update(array('passwd' => $this->getPassword($passwd)), $where);
	}

	public function getAll($vhost)
	{
		$where = $this->getFieldValue2('vhost', $vhost);
		return $this->select(null, $where, 'rows');
	}

	/**
	 * 删除某站点的全部 HTTP 认证用户。
	 *
	 * 原先 API 直接调用 daocall('httpauth','delAll')，但本 DAO 并未实现该方法，
	 * BaseCall 在 method_exists 失败时静默返回 false，于是删除站点只删了 .txt
	 * 而数据库行一直残留；同名站点重建后 sync() 会把这些旧用户重新写回，
	 * 旧凭据对新站点仍然有效。此处补齐真正的批量删除。
	 */
	public function delAll($vhost)
	{
		$where = $this->getFieldValue2('vhost', $vhost);
		return $this->delData($where);
	}

	private function getPassword($passwd)
	{
		/* 存储格式由外部 Kangle httpauth 模块解析：md5(password . salt) . salt。
		 * 不能直接换成 password_hash()/bcrypt，否则模块无法校验、既有站点会
		 * 全部认证失败；盐由 getRandPasswd() 的 CSPRNG 生成，弱口令在 API 层
		 * 以「至少 8 位」拦截。升级哈希算法需先确认模块支持并做协议版本化。 */
		$salt = getRandPasswd(8);
		$src = $passwd . $salt;
		return md5($src) . $salt;
	}
}

?>