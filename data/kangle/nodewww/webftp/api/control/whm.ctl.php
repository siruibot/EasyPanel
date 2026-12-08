<?php
function whm_return2($whmResult, $info = null)
{
	if ($whmResult === true) {
		$status = 200;
		$ret = array();
	}
	/* callWhm() 在连接失败时返回 false、XML 解析失败时返回 null；两者都不是
	 * WhmResult。原实现只判 false，null 会落入对象分支并解引用 ->status，
	 * PHP 8 抛致命错误，接口只得到截断响应。 */
	else if (!is_object($whmResult)) {
		$status = 500;
		$ret = array();
	}
	else {
		$status = $whmResult->status;
		$ret = $whmResult->getResult();
	}

	if (is_array($info)) {
		$ret = array_merge($ret, $info);
	}

	whm_return((int) $status, $ret);
}

function proxy_call($whm_package = 'core.whm', $info = null)
{
	$whm_call = ep_request_str('a');
	$whm = apicall('nodes', 'makeWhm', array('localhost'));

	/* 本地节点配置缺失时 makeWhm() 返回 false，原实现随后 ->call() 在 PHP 8
	 * 抛致命错误，代理接口直接 500 且没有可读结果。 */
	if (!$whm) {
		whm_return(500, array());
	}

	$whmCall = new WhmCall($whm_package, $whm_call);

	foreach ($_REQUEST as $name => $value) {
		if ($name === 'a' || $name === 'c') {
			continue;
		}

		/* 参数名会直接拼进发往 kangle 的表单体：请求键名可用 %26 注入
		 * `x&whm_call=...` 这类额外参数，只放行标识符字符；数组值会让
		 * WhmCall::buildPostData() 的 urlencode() 在 PHP 8 抛 TypeError。 */
		if (!is_string($name) || !preg_match('/^[A-Za-z0-9_.\-]+$/', $name) || !is_scalar($value)) {
			continue;
		}

		$whmCall->addParam($name, strval($value));
	}

	$result = $whm->call($whmCall);
	whm_return2($result, $info);
}

/**
 * 站点名白名单（与 vhost.api checkName 的 [0-9a-z_] 超集，含 . -）：
 * 账号名会直接拼进迁移临时文件/压缩包路径，含 / \ .. 即目录穿越。
 */
function whm_safe_vhost_name($name)
{
	$name = trim(is_scalar($name) ? strval($name) : '');
	return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) ? $name : '';
}

define('TMP_FILE_DIR', $GLOBALS['safe_dir'] . '../tmp/');
class WhmControl extends Control
{
	public function change_password()
	{
		$result = apicall('vhost', 'changePassword', array('localhost', ep_request_str('name'), ep_request_str('passwd', '', null, false)));
		whm_return($result ? 200 : 500);
	}

	public function update_vh()
	{
		$result = apicall('vhost', 'changeStatus', array('localhost', ep_request_str('name'), intval(ep_request_str('status'))));
		whm_return($result ? 200 : 500);
	}

	public function check_vh_db()
	{
		$ret = apicall('nodes', 'checkNode');
		whm_return('200', $ret);
	}

	public function list_gtvh()
	{
		proxy_call();
	}

	public function list_tvh()
	{
		proxy_call();
	}

	public function is_name()
	{
		$name = daocall('vhost', 'getVhost', array(ep_request_str('name')));
		whm_return($name ? 200 : 500);
	}

	public function getVh()
	{
		$vh = daocall('vhost', 'getVhost', array(ep_request_str('name')));

		if ($vh) {
			if (empty($_REQUEST['showpasswd'])) {
				unset($vh['passwd']);
				unset($vh['gid']);
			}

			whm_return(200, $vh);
		}

		whm_return(500);
	}

	public function listVh()
	{
		$list = daocall('vhost', 'listVhost', array());

		if ($list) {
			if (empty($_REQUEST['showpasswd'])) {
				foreach ($list as $key => $row) {
					unset($row['passwd']);
					unset($row['gid']);
					$newlist[$key] = $row;
				}
			}
			else {
				$newlist = $list;
			}
		}

		whm_return(200, array('rows' => isset($newlist) ? $newlist : array()));
	}

	public function del_vh()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$name = ep_request_str('name');
		$result = apicall('vhost', 'del', array('localhost', $name));
		whm_return($result ? 200 : 500);
	}

	public function info_vh()
	{
		proxy_call();
	}

	public function getDbUsed()
	{
		$name = ep_request_str('name');
		$db = apicall('nodes', 'makeDbProduct', array('localhost'));

		if (!$db) {
			whm_return(500);
		}

		$db_used = $db->used($name, true);

		if ($db_used !== false) {
			whm_return(200, array('used' => $db_used));
		}

		whm_return(500);
	}

	public function dump_flow()
	{
		proxy_call();
	}

	public function info()
	{
		$info['easypanel_version'] = EASYPANEL_VERSION;
		proxy_call('core.whm', $info);
	}

	public function get_quota()
	{
		proxy_call('vhost.whm');
	}

	public function reload_vh()
	{
		proxy_call();
	}

	public function add_vh()
	{
		if (ep_request_str('name') == '') {
			whm_return('500 name is empty or Presence');
			return false;
		}

		unset($_REQUEST['doc_root']);
		$_REQUEST['htaccess'] = intval(ep_request_str('htaccess')) === 1 ? '.htaccess' : null;
		$_REQUEST['access'] = intval(ep_request_str('access')) === 1 ? 'access.xml' : null;
		$_REQUEST['log_file'] = intval(ep_request_str('log_file')) === 1 ? 'logs/access.log' : null;
		$result = apicall('vhost', 'addVhost', array($_REQUEST));
		whm_return($result ? 200 : 500);
	}

	public function list_vhost()
	{
		$vhs = daocall('vhost', 'listVhost', array());

		if (!is_array($vhs)) {
			whm_return(500);
		}

		$v = array();

		foreach ($vhs as $vh) {
			$v[] = $vh['name'];
		}

		$v = json_encode($v);
		whm_return(200, array('vh' => $v));
	}

	public function migrate_domain()
	{
		if (empty($_REQUEST['vh'])) {
			whm_return(500);
		}

		$ret = array();
		$vh_info = daocall('vhost', 'getVhost', array(whm_safe_vhost_name(ep_request_str('vh'))));

		if (!$vh_info) {
			whm_return(400);
		}

		if (0 < $vh_info['db_quota'] && $vh_info['db_type'] != 'sqlsrv') {
			$db = apicall('nodes', 'makeDbProduct', array('localhost', $vh_info['db_type']));

			if (is_object($db)) {
				$password = $db->dumpOutPassword($vh_info['db_name']);
				$ret['db_password'] = $password;
			}
		}

		$ret['vh'] = $vh_info;
		$info = daocall('vhostinfo', 'getInfo', array(whm_safe_vhost_name(ep_request_str('vh'))));
		$ret['info'] = $info;
		$ret = base64_encode(json_encode($ret));
		whm_return(200, array('vh' => $ret));
	}

	public function migrate_hello_vh_web()
	{
		$vh = whm_safe_vhost_name(isset($_REQUEST['vh']) ? $_REQUEST['vh'] : '');

		if (!$vh) {
			whm_return(500);
		}

		$result = apicall('migrate', 'zipVhWeb', array($vh, TMP_FILE_DIR));
		whm_return2($result);
	}

	public function migrate_hello_vh_sql()
	{
		$vh = whm_safe_vhost_name(isset($_REQUEST['vh']) ? $_REQUEST['vh'] : '');

		if (!$vh) {
			whm_return(500);
		}

		$result = apicall('migrate', 'zipVhSql', array($vh, TMP_FILE_DIR));
		whm_return2($result);
	}

	public function migrate_query()
	{
		$session = ep_request_str('session');
		$vh = whm_safe_vhost_name(isset($_REQUEST['vh']) ? $_REQUEST['vh'] : '');
		$result = apicall('migrate', 'query', array($session, $vh));
		whm_return2($result);
	}

	public function migrate_complete()
	{
		$vh = whm_safe_vhost_name(isset($_REQUEST['vh']) ? $_REQUEST['vh'] : '');

		if (!$vh) {
			whm_return(500);
		}

		$result = apicall('migrate', 'migrateComplete', array($vh, TMP_FILE_DIR));
		whm_return2($result);
	}

	public function migrate_product()
	{
		$id = intval(ep_request_str('id'));
		$product_info = daocall('product', 'getProduct', array($id));

		if (!$product_info) {
			whm_return(500);
		}

		$result = base64_encode(json_encode($product_info));
		whm_return(200, array('product' => $result));
	}

	public function migrate_list_product()
	{
		$products = daocall('product', 'getProducts', array());

		if (!is_array($products)) {
			whm_return(204);
		}

		$result = base64_encode(json_encode($products));
		whm_return(200, array('products' => $result));
	}

	public function migrate_down()
	{
		// 仅允许取 tmp 目录下的单层文件名：basename 折叠 ../ 与绝对路径，
		// 再显式拒绝空名/点目录/NUL，避免 f=../../etc/passwd 读取任意文件。
		$file_name = basename(str_replace('\\', '/', ep_request_str('f')));
		$fp = ($file_name === '' || $file_name === '.' || $file_name === '..' || strpos($file_name, "\0") !== false) ? false : fopen(TMP_FILE_DIR . $file_name, 'rb');

		if (!$fp) {
			header('Status: 404');
			exit();
		}

		Header('Content-type:application/octet-stream ');
		/* 文件名来自请求：去掉引号与 CR/LF，避免头注入。 */
		$safe_name = str_replace(array('"', "\r", "\n"), '', basename($file_name));
		Header('Content-Disposition: attachment; filename=' . $safe_name);

		while (true) {
			$str = fread($fp, 8192);

			if ($str == FALSE) {
				break;
			}

			echo $str;
			flush();
		}

		fclose($fp);
		exit();
	}
}

?>