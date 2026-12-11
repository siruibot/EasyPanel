<?php
needRole('vhost');
define('BEGIN', 'BEGIN');
define('CACHE_TABLE', '!cache_control');
define('ACTION', 'table:!cache_control');
class CacheControl extends Control
{
	/**
	 * 缓存优先模式默认缓存的静态资源后缀（对齐 CDNBEST：开启缓存即自动缓存
	 * 静态文件，默认 3600 秒）。html 不放入默认集合：动态页面一旦被默认缓存，
	 * 用户很难第一时间发现内容不更新；需要缓存 html 时按规则显式添加。
	 */
	const DEFAULT_STATIC_EXTS = 'jpg|jpeg|png|gif|bmp|webp|svg|ico|css|js|woff|woff2|ttf|otf|eot|mp4|mp3|flv|txt|xml|pdf';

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
		$this->require_post();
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

		/* CDNBEST 的「缓存优先」：开启缓存后会自动缓存静态文件，默认 3600 秒。
		 * 本仓库原实现只把 !cache_control 挂到 BEGIN，没有规则时内核不会命中
		 * 任何请求——用户看到「已开启」但静态资源仍全部回源。这里在规则为空时
		 * 补一条默认静态规则；已有自定义规则则保持原样。 */
		if (!$this->cacheAddDefaultRule()) {
			exit('开启失败：默认静态缓存规则写入失败');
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
	 * 规则为空时写入默认静态缓存规则（CDNBEST 缓存优先：常见静态资源 3600 秒）。
	 * 已有任意规则时不改动，避免覆盖用户配置。
	 */
	private function cacheAddDefaultRule()
	{
		$this->cacheAddTable();
		$result = $this->access->listChain(CACHE_TABLE, 1);

		if ($result && count($result->children()) > 0) {
			return true;
		}

		$arr = array('action' => 'continue');
		$models = array(
			// split='|' 明确按竖线拆分多个后缀，不依赖内核默认值。
			'acl_file_ext' => array('v' => self::DEFAULT_STATIC_EXTS, 'split' => '|', 'icase' => 1),
			'mark_cache_control' => array('max_age' => '3600', 'static' => '1'),
		);

		return $this->access->addChain(CACHE_TABLE, $arr, $models);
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
