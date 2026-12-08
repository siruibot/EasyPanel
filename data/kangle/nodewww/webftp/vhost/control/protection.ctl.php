<?php
needRole('vhost');
define('DENY_PATH_TABLE', '!deny_referer');
define('ACTION', 'table:!deny_referer');
define('BEGIN', 'BEGIN');
class ProtectionControl extends Control
{
	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
	}

	public function addProtectionTableFrom()
	{
		$check_result = apicall('access', 'checkAccess', array());

		if ($check_result !== true) {
			return $this->show_msg($check_result);
		}

		$this->addProtectionTable();
		$access = new Access(getRole('vhost'));
		$access->addTable(BEGIN);
		$result = $access->listChain(DENY_PATH_TABLE, 1);
		$id = 0;
		/* 无规则或读取失败时模板仍会遍历该变量，未初始化会触发 PHP 8 告警。 */
		$paths = array();

		if ($result) {
			foreach ($result->children() as $chain) {
				foreach ($chain as $ch) {
					if ($ch->getName() == 'acl_reg_path') {
						$paths[] = array('path' => (string) $ch['path'], 'referer' => (string) $ch['referer'], 'id' => $id++);
					}
				}
			}
		}

		$chains = $access->findChain(BEGIN, DENY_PATH_TABLE);

		if ($chains) {
			$this->assign('name', DENY_PATH_TABLE);
		}

		$this->assign('paths', $paths);
		return $this->fetch('protection/add.html');
	}

	private function addProtectionTable()
	{
		$access = new Access(getRole('vhost'));
		$tables = $access->listTable();
		$table_finded = false;

		if ($tables) {
			foreach ($tables as $table) {
				/* 原实现先判断 $table == BEGIN 再在其中判断 $table == DENY_PATH_TABLE，
				 * 两个常量不相等，嵌套条件永远为假：每次打开防盗链页都会重复
				 * addTable(BEGIN) / addTable(DENY_PATH_TABLE) 两次，向 access
				 * 配置反复追加同名表。这里直接判断目标表是否存在。 */
				if ($table == DENY_PATH_TABLE) {
					$table_finded = true;
					break;
				}
			}
		}

		if (!$table_finded) {
			$access->addTable(BEGIN);
			$access->addTable(DENY_PATH_TABLE);
			return true;
		}

		return false;
	}

	public function delPath()
	{
		$this->require_post();
		$access = new Access(getRole('vhost'));
		$id = intval(ep_request_str('id'));

		if (!$access->delChain(DENY_PATH_TABLE, $id)) {
			exit('删除规则失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function addPath()
	{
		$this->require_post();
		$path = filterParam(ep_request_str('path'), 'path');

		if ($path == '') {
			return $this->show_msg('目录不能为空');
		}

		$models['acl_reg_path'] = array('path' => $path);

		$referer = ep_request_str('referer');

		if ($referer === '') {
			$models['acl_referer'] = array('referer' => 'EqHost', 'revers' => 1);
		}
		else {
			$models['acl_header'] = array('header' => 'Referer', 'val' => $referer, 'regex' => 1, 'revers' => 1);
		}

		$redirect = ep_request_str('redirect');

		if ($redirect !== '') {
			$models['mark_redirect'] = array('dst' => $redirect, 'internal' => 0, 'code' => 302);
		}

		$arr['action'] = 'deny';
		$access = new Access(getRole('vhost'));

		if (!$access->addChain(DENY_PATH_TABLE, $arr, $models)) {
			exit('增加规则失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function emptyAllSettin()
	{
		$this->require_post();
		$access = new Access(getRole('vhost'));
		$access->emptyTable(DENY_PATH_TABLE);

		// 原实现忽略删链结果直接提示成功：删除失败时防盗链规则仍挂在 BEGIN 上，
		// 「清空」后站点继续拦截外链，用户无从察觉。
		if (!$access->delChainByName(BEGIN, DENY_PATH_TABLE)) {
			exit('清空失败：访问链删除异常');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function startHotlinking()
	{
		$this->require_post();
		$this->addProtectionTable();
		$access = new Access(getRole('vhost'));
		$status = intval(ep_request_str('status'));

		switch ($status) {
		case 0:
			// 同 emptyAllSettin：关闭防盗链时删链失败不能报成功，否则规则继续生效。
			if (!$access->delChainByName(BEGIN, DENY_PATH_TABLE)) {
				exit('关闭防盗链失败：访问链删除异常');
			}

			break;

		case 1:
			if ($access->findChain(BEGIN, DENY_PATH_TABLE) == false) {
				$arr['action'] = ACTION;
				$arr['name'] = DENY_PATH_TABLE;

				if (!$access->addChain(BEGIN, $arr)) {
					exit('不能增加链');
				}

				break;
			}

		default:
			break;
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	private function show_msg($msg)
	{
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>