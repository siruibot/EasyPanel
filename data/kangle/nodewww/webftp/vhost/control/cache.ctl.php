<?php
needRole('vhost');
define('BEGIN', 'BEGIN');
define('CACHE_TABLE', '!cache_control');
define('ACTION', 'table:!cache_control');
class CacheControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	private function cacheGetChain(&$file, &$url, &$header)
	{
		$this->cacheAddTable();
		$result = $this->access->listChain(CACHE_TABLE, 1);
		$id = 0;

		if ($result) {
			foreach ($result->children() as $k => $chain) {
				foreach ($chain->children() as $key => $ch) {
					/* kangle 把缓存条件写在元素属性里（acl_header 的 val、
					 * acl_url 的 url、acl_file_ext 的 v），原实现统一用
					 * (string)$ch 取文本，属性节点没有文本，列表里条件值恒为空。 */
					switch ($key) {
					case 'acl_header':
						$header[$id]['name'] = 'header';
						$header[$id]['val'] = (string) $ch['val'];
						break;

					case 'acl_url':
						$header[$id]['name'] = 'url';
						$header[$id]['val'] = (string) $ch['url'];
						break;

					case 'acl_file_ext':
						$header[$id]['name'] = 'file_ext';
						$header[$id]['val'] = (string) $ch['v'];
						break;

					case 'mark_cache_control':
						$header[$id]['max_age'] = (string) $ch['max_age'];
						$header[$id]['static'] = (string) $ch['static'];
						break;
					}
				}

				if (isset($header[$id])) {
					$header[$id]['id'] = $id;
				}

				++$id;
			}
		}
	}

	public function cacheFrom()
	{
		/* 引用参数必须先初始化：没有缓存链时 $header 保持 null，
		 * 模板 foreach 未赋值变量会产生 PHP 8 告警。 */
		$file = array();
		$url = array();
		$header = array();
		$this->cacheGetChain($file, $url, $header);
		if ($file && 0 < count($file)) {
			$this->_tpl->assign('file', $file);
		}

		if ($url && 0 < count($url)) {
			$this->_tpl->assign('url', $url);
		}

		$this->_tpl->assign('header', $header);

		if ($this->access->findChain(BEGIN, CACHE_TABLE)) {
			$this->_tpl->assign('at', 1);
		}

		return $this->_tpl->fetch('cache/cachefrom.html');
	}

	/**
	 * ajax
	 * Enter description here ...
	 */
	public function cacheAdd()
	{
		$this->require_post();
		$mode = ep_request_str('mode');
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$cache_value = ep_request_str('cache_value');

		if ($cache_value == '') {
			exit('值不能为空');
		}

		switch ($mode) {
		case 'content-type':
			$mode = 'header';
			$acl_mode = array('header' => 'content-Type', 'val' => $cache_value, 'regex' => 1);
			break;

		case 'url':
			$mode = 'url';
			$acl_mode = array('url' => $cache_value);
			break;

		case 'file_ext':
			$mode = 'file_ext';
			$acl_mode = array('v' => $cache_value);
			break;

		default:
			exit('error');
		}

		$max_age = ep_request_str('max_age');
		$arr['action'] = 'continue';
		$modeles['acl_' . $mode] = $acl_mode;
		$modeles['mark_cache_control'] = array('max_age' => $max_age, 'static' => ep_request_str('static'));

		if ($this->access->addChain(CACHE_TABLE, $arr, $modeles)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('失败');
	}

	public function cacheCheckOn()
	{
		$status = intval(ep_request_str('status'));

		if ($status == 2) {
			// 原实现忽略删链结果直接提示成功：删除失败时缓存链仍挂在 BEGIN 上，
			// 用户以为已关闭，实际仍在按旧规则缓存响应。
			if (!$this->access->delChainByName(BEGIN, CACHE_TABLE)) {
				exit('关闭失败：访问链删除异常');
			}

			exit('成功');
		}

		// addChain 失败（表不存在 / 写配置失败）时原实现仍提示「成功」，
		// 缓存实际未启用。同步到其它节点的结果不作判据：单机部署下
		// updateVhostSyncseq 本就会返回 false。
		if (!$this->cacheAddChain()) {
			exit('开启失败');
		}

		apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
		exit('成功');
	}

	public function cacheDel()
	{
		$this->require_post();
		$id = intval(ep_request_str('id'));

		if ($this->access->delChain(CACHE_TABLE, $id)) {
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}

		exit('删除失败');
	}

	/**
	 * 在BEGIN表里启用,增加链
	 * Enter description here ...
	 */
	private function cacheAddChain()
	{
		if ($this->access->findChain(BEGIN, CACHE_TABLE)) {
			return true;
		}

		$arr = array('action' => ACTION, 'name' => CACHE_TABLE);
		return $this->access->addChain(BEGIN, $arr);
	}

	/**
	 * 创建表
	 * Enter description here ...
	 */
	private function cacheAddTable()
	{
		$tables = $this->access->listTable();
		$table_finded = false;

		if ($tables && is_array($tables)) {
			foreach ($tables as $table) {
				if ($table == CACHE_TABLE) {
					$table_finded = true;
					break;
				}
			}
		}

		if (!$table_finded) {
			if (!$this->access->addTable(CACHE_TABLE)) {
				return $this->show_msg('不能增加表');
			}
		}
	}

	private function show_msg($msg)
	{
		$this->_tpl->assign('msg', $msg);
		return $this->_tpl->fetch('msg.html');
	}
}

?>
