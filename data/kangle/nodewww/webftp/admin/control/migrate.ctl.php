<?php
needRole('admin');
define('MYSQL_FILE_EXT', '.sql.7z');
define('WEB_FILE_EXT', '.web.7z');
class MigrateControl extends Control
{
	private $migrate_skey;
	private $migrate_host;
	private $migrate_port;
	private $setting;
	private $migrate_nolog;

	public function __construct()
	{
		parent::__construct();
		/* index.html 直接读取 $smarty.session.migrate_host / skey / prefix，
		 * 首次进入时这些键尚不存在，htmlspecialchars(null) 在 PHP 8.1+ 弃用。
		 * 预置空串，渲染结果与「未填写」一致。migrate_change_uid / migrate_nolog
		 * 同样由模板直接读取，未预置时 PHP 8 报 Undefined array key。 */
		foreach (array('migrate_host', 'migrate_skey', 'migrate_prefix', 'migrate_change_uid', 'migrate_nolog') as $__migrate_key) {
			if (!isset($_SESSION[$__migrate_key])) {
				$_SESSION[$__migrate_key] = '';
			}
		}
		$setting = daocall('setting', 'getAll', array());
		// getAll 只含已配置键；迁移主机/端口/密钥/前缀/改UID 仅在会话中有时才写入，
		// 会话未初始化时缺失，后续方法直接取值会触发 PHP 8 "Undefined array key"。
		// 补齐 null 默认（随后的会话赋值仍会覆盖）：取值仍为 null，行为与旧代码一致。
		$setting = array_merge(array(
			'migrate_host' => null, 'migrate_port' => null, 'migrate_skey' => null,
			'migrate_change_uid' => null, 'migrate_prefix' => null,
		), is_array($setting) ? $setting : array());

		if (isset($_SESSION['migrate_host']) && $_SESSION['migrate_host'] != '') {
			$this->migrate_host = $setting['migrate_host'] = $_SESSION['migrate_host'];
		}

		if (isset($_SESSION['migrate_port']) && $_SESSION['migrate_port'] != '') {
			$this->migrate_port = $setting['migrate_port'] = $_SESSION['migrate_port'];
		}else{
			$_SESSION['migrate_port'] = 3312;
		}

		if (isset($_SESSION['migrate_skey']) && $_SESSION['migrate_skey'] != '') {
			$this->migrate_skey = $setting['migrate_skey'] = $_SESSION['migrate_skey'];
		}

		if (isset($_SESSION['migrate_change_uid']) && $_SESSION['migrate_change_uid'] != '') {
			$setting['migrate_change_uid'] = $_SESSION['migrate_change_uid'];
		}

		$setting['migrate_prefix'] = isset($_SESSION['migrate_prefix']) ? $_SESSION['migrate_prefix'] : '';
		$this->migrate_nolog = isset($_SESSION['migrate_nolog']) ? intval($_SESSION['migrate_nolog']) : 0;
		$this->setting = $setting;
	}

	public function index()
	{
		$this->_tpl->assign('session', $_SESSION);
		return $this->_tpl->fetch('migrate/index.html');
	}

	public function addFrom()
	{
		/* addfrom.html 直接 foreach $vhs；未配置迁移主机或连接失败时
		 * $vhs 不会赋值，PHP 8 会告警。先给空数组兜底。 */
		$this->_tpl->assign('vhs', array());

		if ($this->migrate_host != '' && $this->migrate_skey != '') {
			$result = $this->callWhm('list_vhost');

			/* callWhm() 连接失败返回 false、XML 解析失败返回 null，只有对象
			 * 才能解引用；原实现用 `!= 500` 比较对象恒为真，null 会直接致命。 */
			if (is_object($result) && $result->getCode() != 500) {
				$vhs = json_decode((string) $result->get('vh'), true);
				$this->_tpl->assign('vhs', is_array($vhs) ? $vhs : array());
			}
		}

		return $this->_tpl->fetch('migrate/addfrom.html');
	}

	private function migrate_result($code, $msg = null)
	{
		$ret['code'] = $code;
		$ret['out'] = $msg;
		exit(json_encode($ret));
	}

	/**
	 * B5/migrate（上游 ep_safe_name 差集对齐）：迁移账号名白名单化。
	 * 本仓库 runtime.php 没有 ep_* 系列辅助函数（属共享文件，不动），
	 * 按上游 framework/runtime.php:102 ep_safe_name 的等价逻辑在本控制器内落地：
	 * 拒绝 '' / '.' / '..' / 含 '/' '\' / NUL 的名字——$vh 会进
	 * migrateWget 拼接的下载 URL（&f=）、system_wget 的落盘路径
	 * （doc_root . '/' . $vh . $file_ext）与 shell 参数，非法字符必须挡在最外层。
	 */
	private function _safeMigrateName($vh)
	{
		$vh = trim(is_scalar($vh) ? strval($vh) : '');

		if ($vh === '' || $vh === '.' || $vh === '..') {
			return '';
		}

		if (strpos($vh, '/') !== false || strpos($vh, '\\') !== false || strpos($vh, "\0") !== false) {
			return '';
		}

		return $vh;
	}

	/* 迁移目标主机同时用于 URL 与 WhmCall，限制为 IPv4/IPv6/域名允许字符，
	 * 拒绝空白、CRLF、@、/、?、# 等可改变 URL 语义的字符。 */
	private function _safeMigrateHost($host)
	{
		$host = trim(is_scalar($host) ? strval($host) : '');

		if ($host === '' || strlen($host) > 255) {
			return '';
		}

		return preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $host) ? $host : '';
	}

	/* 迁移前缀会拼进数据库名与站点目录，限制为短字母数字下划线。 */
	private function _safeMigratePrefix($prefix)
	{
		$prefix = trim(is_scalar($prefix) ? strval($prefix) : '');

		if ($prefix === '') {
			return '';
		}

		return preg_match('/^[A-Za-z0-9_]{1,16}$/', $prefix) ? $prefix : '';
	}

	public function add()
	{
		$this->require_post();
		ep_session_start();
		$migrate_host = $this->_safeMigrateHost(isset($_REQUEST['migrate_host']) ? $_REQUEST['migrate_host'] : '');
		$migrate_port = isset($_REQUEST['migrate_port']) ? intval($_REQUEST['migrate_port']) : 0;

		if (!$migrate_host) {
			exit('目标服务器IP未设置或格式非法');
		}
		if ($migrate_port < 1 || $migrate_port > 65535) {
			$migrate_port = 3312;
		}

		$_SESSION['migrate_host'] = $migrate_host;
		$_SESSION['migrate_port'] = $migrate_port;
		$migrate_skey = ep_request_str('migrate_skey');

		if (!$migrate_skey) {
			exit('目标服务器安全码未设置');
		}
		if (preg_match('/[\x00-\x1F\x7F]/', $migrate_skey)) {
			exit('目标服务器安全码格式非法');
		}

		$_SESSION['migrate_skey'] = $migrate_skey;
		$_SESSION['migrate_temp_del'] = isset($_REQUEST['migrate_temp_del']) ? intval($_REQUEST['migrate_temp_del']) : 0;
		$_SESSION['migrate_change_uid'] = isset($_REQUEST['migrate_change_uid']) ? intval($_REQUEST['migrate_change_uid']) : 0;
		$raw_prefix = isset($_REQUEST['migrate_prefix']) ? $_REQUEST['migrate_prefix'] : '';
		$migrate_prefix = $this->_safeMigratePrefix($raw_prefix);

		if ($raw_prefix !== '' && $migrate_prefix === '') {
			exit('账号前缀只能包含字母、数字与下划线，且不超过 16 位');
		}

		$_SESSION['migrate_prefix'] = $migrate_prefix;
		$this->migrate_nolog = $_SESSION['migrate_nolog'] = isset($_REQUEST['migrate_nolog']) ? intval($_REQUEST['migrate_nolog']) : 0;

		if (isset($_REQUEST['type']) && $_REQUEST['type'] == 1) {
			header('Location:?c=migrate&a=migrateProductFrom');
			exit();
		}

		header('Location:?c=migrate&a=addFrom');
		exit();
	}

	public function migrate()
	{
		$this->require_post();
		/* B5：入口先做账号名白名单（上游 :108 ep_safe_name 等价），
		 * $vh 会流向 URL 拼接、落盘路径与 shell 参数 */
		$vh = $this->_safeMigrateName(ep_request_str('vh'));

		if (!$vh) {
			$this->migrate_result(500, '账号不能为空');
		}

		switch (intval(ep_request_str('step'))) {
		case 1:
			return $this->migrateWeb($vh);
		case 2:
			return $this->migrateSql($vh);
		case 3:
			return $this->migrateWebWget($vh);
		case 4:
			return $this->migrateSqlWget($vh);
		case 5:
			return $this->migrateWebRestore($vh);
		case 6:
			return $this->migrateSqlRestore($vh);
		case 7:
			return $this->migrateComplete($vh);
		default:
			break;
		}
	}

	public function migrateWebRestore($vh = null)
	{
		$this->require_post();
		/* B5（上游 :136 对齐）：restore 步骤同样挡非法账号名（可被直接请求） */
		$vh = $this->_safeMigrateName($vh);

		if ($vh === '') {
			$this->migrate_result(500, '账号不能为空');
		}

		$vh_info = daocall('vhost', 'getVhost', array($this->setting['migrate_prefix'] . $vh));

		if (!$vh_info) {
			$this->migrate_result(500, '该账号没有在本地创建');
		}

		$arr['file'] = $vh . WEB_FILE_EXT;
		$call = 'restore_web';
		$result = apicall('shell', 'whmshell', array($call, $this->setting['migrate_prefix'] . $vh, $arr));

		if (!$result) {
			$this->migrate_result(500, 'shell返回错误');
		}

		// 原实现只判对象是否存在：远端 shell 返回非 200/201 时仍回 200 并带一个
		// 无效 session，前端会当作恢复已开始，实际站点文件并未恢复。
		$code = $result->getCode();

		if ($code != 200 && $code != 201) {
			$this->migrate_result(500, 'shell返回错误');
		}

		$this->migrate_result(200, (string) $result->get('session'));
	}

	public function migrateSqlRestore($vh = null)
	{
		$this->require_post();
		/* B5（上游 :162 对齐） */
		$vh = $this->_safeMigrateName($vh);

		if ($vh === '') {
			$this->migrate_result(500, '账号不能为空');
		}

		$G = $GLOBALS['node_cfg']['localhost'];
		if (!$G['db_passwd'] || !$G['db_user']) {
			$this->migrate_result(500, '数据库账号和密码错误');
		}

		$vh_info = daocall('vhost', 'getVhost', array($this->setting['migrate_prefix'] . $vh));

		if (!$vh_info) {
			$this->migrate_result(500, '该账号没有在本地创建');
		}

		if ($vh_info['db_quota'] <= 0) {
			$this->migrate_result(200, '没有数据库');
		}

		$arr['host'] = 'localhost';
		$arr['user'] = $G['db_user'];
		$arr['passwd'] = $G['db_passwd'];
		$arr['file'] = $vh . MYSQL_FILE_EXT;
		$arr['dbname'] = $this->setting['migrate_prefix'] . $vh;
		$call = 'system_mysql_dumpin_compress_sql';
		$result = apicall('shell', 'whmshell', array($call, $this->setting['migrate_prefix'] . $vh, $arr));

		if (!$result) {
			$this->migrate_result(500, 'shell返回错误');
		}

		// 同 migrateWebRestore：远端返回非 200/201 时不能回 200，否则数据导入失败
		// 却让前端以为 SQL 恢复已开始。
		$code = $result->getCode();

		if ($code != 200 && $code != 201) {
			$this->migrate_result(500, 'shell返回错误');
		}

		$this->migrate_result(200, (string) $result->get('session'));
	}

	public function migrateWebWget($vh = null)
	{
		$this->require_post();
		$this->migrateWget($vh, WEB_FILE_EXT);
	}

	private function migrateWget($vh, $file_ext)
	{
		/* B5（上游 :205 对齐 + URL 转义差集）：
		 * ① 账号名白名单后再进 URL；
		 * ② `&f=` 参数 rawurlencode —— 原实现直接拼接，$vh 含空格会截断 URL
		 *   （file_get_contents/wget 语义下查询串被断开），含 &/# 可注入额外
		 *   参数或片段；$file_ext 是常量不受影响。接收端 api/control/whm.ctl.php
		 *   migrate_down() 读 $_REQUEST['f'] 时 PHP 已自动 urldecode，协议兼容。 */
		$vh = $this->_safeMigrateName($vh);

		if ($vh === '') {
			$this->migrate_result(500, '账号不能为空');
		}

		load_lib('pub:whm');
		$call = new WhmCall('api/', 'migrate_down');
		// 开启 EP_API_REQUIRE_HTTPS 后，节点间迁移也必须走 TLS，避免签名请求被中间人截获。
		$scheme = (function_exists('ep_api_https_required') && ep_api_https_required()) ? 'https' : 'http';
		$url = $scheme . '://' . $this->migrate_host . ':'.$this->migrate_port.'/' . $call->buildEpanelUrl($this->migrate_skey);
		$url .= '&f=' . rawurlencode($vh . $file_ext);
		$vh_info = daocall('vhost', 'getVhost', array($this->setting['migrate_prefix'] . $vh));

		if (!$vh_info) {
			$this->migrate_result(500, '该账号没有在本地创建');
		}

		if ($file_ext == MYSQL_FILE_EXT && $vh_info['db_quota'] <= 0) {
			$this->migrate_result(200, '该空间没有数据库');
		}

		$call = 'system_wget';
		$arr['ext_arg'] = '-c';
		$arr['url'] = $url;
		$arr['file'] = $vh_info['doc_root'] . '/' . $vh . $file_ext;

		if ($result = apicall('shell', 'whmshell', array($call, $vh, $arr))) {
			$this->migrate_result(200, (string) $result->get('session'));
		}

		$this->migrate_result(500, 'shell返回错误');
	}

	public function migrateSqlWget($vh = null)
	{
		$this->require_post();
		$this->migrateWget($vh, MYSQL_FILE_EXT);
	}

	public function migrateWeb($vh = null)
	{
		$this->require_post();
		/* 可被直接请求，进入远程调用前必须先过账号名白名单。 */
		$vh = $this->_safeMigrateName($vh);

		if ($vh === '') {
			$this->migrate_result(500, '账号不能为空');
		}

		$arr['vh'] = $vh;
		$arr['nolog'] = $this->migrate_nolog;
		$result = $this->callWhm('migrate_domain', $arr);

		if (!$result) {
			$this->migrate_result(500, 'shell返回错误');
		}

		$code = $result->getCode();

		if ($code != 200) {
			$this->migrate_result(500, 'shell返回错误');
		}

		$vhs = json_decode(base64_decode((string) $result->get('vh')), true);

		// 远端返回体缺失/损坏时不再继续：原实现让 $vhs['vh'] 为未定义下标，
		// 拼出的空站点名会一路传到建站与 unlink，产生难以定位的副作用。
		if (!is_array($vhs) || !isset($vhs['vh']) || !is_array($vhs['vh'])
			|| !isset($vhs['vh']['name']) || (string) $vhs['vh']['name'] === '') {
			$this->migrate_result(500, '远端返回数据不完整');
		}

		$vh_info = $vhs['vh'];
		$vh_info['name'] = $this->setting['migrate_prefix'] . (string) $vh_info['name'];

		if ($this->setting['migrate_change_uid'] == 1) {
			$vh_info['uid'] = null;
		}

		$whm = apicall('nodes', 'makeWhm', array('localhost'));

		if (!$whm) {
			$this->migrate_result(500, '获取模板失败');
		}

		$whmCall = new WhmCall('core.whm', 'list_gtvh');
		$result = $whm->call($whmCall);

		// call() 连接失败返回 false，原实现直接 ->getAll() 在 PHP 8 致命，
		// 迁移流程中断且前端只得到空的 500。
		if (!$result) {
			$this->migrate_result(500, '获取模板失败');
		}

		$templete_name = (array) $result->getAll('name');
		$templete_check = false;
		$vh_info_templete = isset($vh_info['templete']) ? strval($vh_info['templete']) : '';

		foreach ($templete_name as $t_name) {
			if ($vh_info_templete == $t_name) {
				$templete_check = true;
			}
		}

		if ($templete_check != true) {
			$this->migrate_result(500, '本地没有该模板' . $vh_info_templete . ',请先增加该模板');
		}

		load_lib('pub:product');
		load_lib('pub:vhostProduct');
		$vp = new vhostProduct();
		$vh_info['doc_root'] = $vp->getDocRoot($vh_info['name']);
		$vh_info['init'] = 1;
		$product = apicall('product', 'newProduct', array('vhost'));

		if (!$product->sell(getRole('admin'), intval(isset($vh_info['product_id']) ? $vh_info['product_id'] : 0), $vh_info)) {
			$this->migrate_result(500, '账号创建失败');
		}

		daocall('vhost', 'setPasswd', array($vh_info['name'], isset($vh_info['passwd']) ? $vh_info['passwd'] : ''));
		$db_password = isset($vhs['db_password']) ? $vhs['db_password'] : '';

		if ($db_password) {
			$db_type = isset($vh_info['db_type']) ? $vh_info['db_type'] : 'mysql';
			$db = apicall('nodes', 'makeDbProduct', array('localhost', $db_type));

			if (is_object($db)) {
				$db->dumpInPassword($vh_info['name'], $db_password);
			}
		}

		$domain_info = isset($vhs['info']) ? (array) $vhs['info'] : array();

		foreach ($domain_info as $domain) {
			$domain = (array) $domain;

			// 远端数据可能缺字段，缺了继续拼进 daocall 只会产生告警与半条绑定。
			if (!isset($domain['name'], $domain['type'], $domain['value'])) {
				continue;
			}

			if (!daocall('vhostinfo', 'findDomain', array($domain['name'], $this->setting['migrate_prefix'] . $vh))) {
				apicall('vhost', 'addInfo', array($this->setting['migrate_prefix'] . $vh, $domain['name'], $domain['type'], $domain['value']));
			}
		}

		unset($result);
		unset($code);
		$result = $this->callWhm('migrate_hello_vh_web', $arr);
		// callWhm 连接失败返回 false、XML 解析失败返回 null；原实现不判空直接
		// getCode()，网络异常时抛致命错误，前端只得到 500 而非可读的失败码。
		if (!$result) {
			$this->migrate_result(500, 'shell返回错误');
		}
		$code = $result->getCode();
		if ($code != 200 && $code != 201) {
			$this->migrate_result(500, 'shell返回错误');
		}

		$this->migrate_result(200, (string) $result->get('session'));
	}

	public function migrateSql($vh = null)
	{
		$this->require_post();
		/* B5（上游 :346 对齐）：本方法可被直接请求，原实现无条件重读 $_REQUEST['vh']
		 * 绕过 migrate() 入口校验，改为参数优先 + 白名单 */
		if ($vh === null || $vh === '') {
			$vh = ep_request_str('vh');
		}

		$vh = $this->_safeMigrateName($vh);
		$arr['vh'] = $vh;
		$vh_info = daocall('vhost', 'getVhost', array($this->setting['migrate_prefix'] . $vh));

		if (!$vh_info) {
			$this->migrate_result(500, '该账号没有在本地创建');
		}

		if ($vh_info['db_quota'] <= 0) {
			$this->migrate_result(200, '该空间没有数据库');
		}

		$result = $this->callWhm('migrate_hello_vh_sql', $arr);
		// 同 migrateWeb：连接失败 / XML 解析失败时 callWhm 返回 false/null，需先判空。
		if (!$result) {
			$this->migrate_result(500, 'shell返回错误');
		}
		$code = $result->getCode();
		if ($code != 200 && $code != 201) {
			$this->migrate_result(500, 'shell返回错误');
		}

		$this->migrate_result(200, (string) $result->get('session'));
	}

	public function whmQuery()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$arr['session'] = $session = ep_request_str('session');
		/* B5（上游 :375 对齐）：$vh 进 callWhm 参数与 shell query，白名单化 */
		$arr['vh'] = $vh = $this->_safeMigrateName(ep_request_str('vh'));
		$step = ep_request_str('step');
		if ($step == 1 || $step == 2 || $step == 7) {
			$result = $this->callWhm('migrate_query', $arr);
		}
		else {
			$result = apicall('shell', 'query', array($session, $vh));
		}

		// 连接失败返回 false、XML 解析失败返回 null；只判 false 会让 null
		// 落到 else 分支，$result->getCode() 在 PHP 8 致命。
		if (!is_object($result)) {
			$ret['code'] = '500';
			$ret['out'] = null;
		}
		else {
			$ret['code'] = $result->getCode();
			$ret['out'] = (string) $result->get('out');
		}

		exit(json_encode($ret));
	}

	private function callWhm($callName, $arr = null)
	{
		$whm = apicall('nodes', 'makeEpanelWhm', array($this->migrate_host, $this->migrate_port, $this->migrate_skey));
		$whmCall = new WhmCall('api/', $callName);

		if ($arr) {
			foreach ($arr as $k => $v) {
				$whmCall->addParam($k, $v);
			}
		}

		return $whm->callEpanel($whmCall);
	}

	public function migrateComplete($vh = null)
	{
		$this->require_post();
		/* 可被直接请求；先白名单化，再进远程调用与本地清理。 */
		$vh = $this->_safeMigrateName($vh);

		if ($vh === '') {
			$this->migrate_result(500, '账号不能为空');
		}

		$arr['vh'] = $vh;
		$result = $this->callWhm('migrate_complete', $arr);

		// callWhm() 连接失败返回 false、XML 解析失败返回 null，二者都必须中止。
		if (!is_object($result)) {
			$this->migrate_result(500);
		}

		// 远端确认完成后再删本地中转包：原实现先删，远端调用失败时源包已丢失，
		// 用户无法重试迁移。
		$this->migrateDelFile($vh);

		$this->migrate_result(200, $result->getCode());
	}

	private function migrateDelFile($vh = null)
	{
		/* B5（上游 :430 对齐）：unlink 路径含 $vh，必须先过白名单防目录穿越 */
		$vh = $this->_safeMigrateName($vh);

		if ($vh === '') {
			return false;
		}

		$vh_info = daocall('vhost', 'getVhost', array($this->setting['migrate_prefix'] . $vh));

		if (!$vh_info) {
			return false;
		}

		@unlink($vh_info['doc_root'] . '/' . $vh . WEB_FILE_EXT);
		@unlink($vh_info['doc_root'] . '/' . $vh . MYSQL_FILE_EXT);
	}

	public function migrateProductFrom()
	{
		/* product.html 用 {{foreach from=$products}}；未配置迁移主机或远端
		 * 返回 204 时不会赋值，PHP 8 报 Undefined array key。空数组渲染
		 * {{foreachelse}} 的「暂无数据」，与旧行为一致。 */
		$this->_tpl->assign('products', array());
		$result = $this->callWhm('migrate_list_product');

		// 原实现用 `$result != 204` 比较对象（恒为真），且 null 会直接解引用。
		if (is_object($result) && $result->getCode() != 204) {
			$products = json_decode(base64_decode((string) $result->get('products')), true);
			$p = array();

			if (is_array($products)) {
				foreach ($products as $product) {
					$p[] = (array) $product;
				}
			}

			$this->_tpl->assign('products', $p);
		}

		return $this->_tpl->fetch('migrate/product.html');
	}

	public function migrateProduct()
	{
		$this->require_post();
		$arr['id'] = ep_request_str('id');

		if (!$arr['id']) {
			$this->migrate_result(500, '产品ID不能为空');
		}

		$result = $this->callWhm('migrate_product', $arr);

		if (!is_object($result)) {
			$this->migrate_result(500, 'shell返回失败');
		}

		$product = (array) json_decode(base64_decode($result->get('product')));

		if (apicall('vhostproduct', 'add', array($product, 1))) {
			$this->migrate_result(200, '迁移成功');
		}

		$this->migrate_result(500, '迁移失败');
	}
}

?>