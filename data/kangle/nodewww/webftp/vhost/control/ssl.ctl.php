<?php
needRole('vhost');
class SslControl extends Control
{
	private $access;

	public function __construct()
	{
		parent::__construct();
		load_lib('pub:access');
		$this->access = new Access(getRole('vhost'));
	}

	public function sslForm()
	{
		$vhost = getRole('vhost');
		/* getVhost 查询失败返回 false，下标访问会告警并误报「账号不支持 SSL」。 */
		$user = ep_vhost_user($vhost);

		if (empty($user)) {
			exit("<script language='javascript'>alert('站点信息读取失败，请刷新后重试');history.go(-1);</script>");
		}

		if (!isset($user['port']) || strpos(strval($user['port']), 's') === false) {
			exit("<script language='javascript'>alert('您的账号不支持设置SSL证书');history.go(-1);</script>");
		}
		change_to_user($user['uid'], $user['gid']);

		// ssl.html 的证书/私钥 textarea 无条件输出；站点尚未设置时上面不会赋值，
		// 未定义会触发空属性告警（并让 textarea 显示 null）。
		$this->_tpl->assign('certificate', '');
		$this->_tpl->assign('certificate_key', '');

		if ($user['certificate']) {
			$file = $user['doc_root'] . '/' . $user['certificate'];

			if (is_link($file)) {
				unlink($file);
			}
			else {
				$fp = @fopen($file, 'rb');

				if ($fp) {
					$certificate = fread($fp, 1024000);
					fclose($fp);
					$this->_tpl->assign('certificate', $certificate);
				}
			}
		}

		if ($user['certificate_key']) {
			$keyfile = $user['doc_root'] . '/' . $user['certificate_key'];

			if (is_link($keyfile)) {
				unlink($keyfile);
			}
			else {
				$fp = @fopen($keyfile, 'rb');

				if ($fp) {
					$certificate_key = fread($fp, 1024000);
					fclose($fp);
					$this->_tpl->assign('certificate_key', $certificate_key);
				}
			}
		}

		$ssl = apicall('vhost', 'check_ssl', array($vhost));
		$this->_tpl->assign('ssl', $ssl);
		// ssl.html 在条件里直接比较 $ssl_rewrite / $http2；未开启 SSL 时
		// 两者不会被赋值，补 0 与原「未开启」分支一致。
		$this->_tpl->assign('ssl_rewrite', 0);
		$this->_tpl->assign('http2', 0);
		if($ssl){
			$this->_tpl->assign('http2', $user['http2']);
		}

		$find_result = $this->access->findChain('BEGIN', '!ssl_rewrite');
		if ($find_result) {
			// check_ssl 在 kangle 不可达时返回 null：既不能当作“已关闭 SSL”
			// 删除跳转链，也不能当作“已开启”显示跳转状态，保持原状最安全。
			if ($ssl !== null && $ssl == 0) {
				$this->access->delChainByName('BEGIN', '!ssl_rewrite');
			}
			else if ($ssl) {
				$this->_tpl->assign('ssl_rewrite', 1);
			}
		}

		change_to_super();
		return $this->_tpl->fetch('ssl.html');
	}

	public function ssl()
	{
		$this->require_post();
		$certificate = ep_request_str('certificate', '', null, false);
		$certificate_key = ep_request_str('certificate_key', '', null, false);
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);

		if (!empty($certificate) && !empty($certificate_key)){
			$check = $this->check_cert($certificate, $certificate_key);
			if($check !== true){
				exit("<script language='javascript'>alert('{$check}');history.go(-1);</script>");
			}
		}

		// 证书与私钥必须同时填写或同时留空，否则会写入半套文件却仍提示成功。
		if (empty($certificate) !== empty($certificate_key)) {
			exit("<script language='javascript'>alert('证书与私钥需要同时填写或同时留空');history.go(-1);</script>");
		}

		if (empty($certificate) && empty($certificate_key) && ($user['certificate'] || $user['certificate_key'])){
			$arr = array('certificate' => null, 'certificate_key' => null);
			// 清空证书必须先确认配置已解绑：写库失败仍删除站点文件时，vhost 会
			// 继续指向已不存在的 .crt/.key，443 端口直接握手失败且无法回滚。
			if (!daocall('vhost', 'updateVhost', array($vhost, $arr))) {
				exit("<script language='javascript'>alert('更新虚拟主机证书配置失败（数据库写入异常），证书未改动');history.go(-1);</script>");
			}
		}
		elseif (!$user['certificate'] || !$user['certificate_key']) {
			$user['certificate'] = 'ssl.crt';
			$user['certificate_key'] = 'ssl.key';
			$arr = array('certificate' => $user['certificate'], 'certificate_key' => $user['certificate_key']);
			if (!daocall('vhost', 'updateVhost', array($vhost, $arr))) {
				exit("<script language='javascript'>alert('更新虚拟主机证书配置失败（数据库写入异常），证书未改动');history.go(-1);</script>");
			}
		}

		change_to_user($user['uid'], $user['gid']);
		$crt_file = $user['doc_root'] . '/' . $user['certificate'];
		$key_file = $user['doc_root'] . '/' . $user['certificate_key'];

		if (is_link($crt_file)) {
			unlink($crt_file);
		}

		if (is_link($key_file)) {
			unlink($key_file);
		}

		if (empty($certificate) && empty($certificate_key)){
			@unlink($crt_file);
			@unlink($key_file);
		}else{

			// fopen 失败 / 磁盘满短写原先被静默跳过，旧证书残留或新证书被截断，
			// 页面仍提示「保存成功」，443 端口实际握手失败。
			$write_ok = true;
			$fp = @fopen($crt_file, 'wb');

			if (!$fp) {
				$write_ok = false;
			}
			else if (fwrite($fp, $certificate) !== strlen($certificate) || !fclose($fp)) {
				$write_ok = false;
			}
			else {
				@chmod($crt_file, 0644);
			}

			$fp2 = @fopen($key_file, 'wb');

			if (!$fp2) {
				$write_ok = false;
			}
			else if (fwrite($fp2, $certificate_key) !== strlen($certificate_key) || !fclose($fp2)) {
				$write_ok = false;
			}
			else {
				// 私钥位于站点根目录且可能被 Web 直接访问，必须仅属主可读；
				// chmod 失败会保持默认 0644，原实现忽略后仍提示保存成功。
				if (!@chmod($key_file, 0600)) {
					$write_ok = false;
				}
			}

			if (!$write_ok) {
				@unlink($crt_file);
				@unlink($key_file);
				change_to_super();
				exit("<script language='javascript'>alert('证书写入失败（目录权限或磁盘空间不足），已清理残片，请重试');history.go(-1);</script>");
			}

			apicall('vhost', 'setSystemFile', array(
		$vhost,
		$user['doc_root'],
		array($user['certificate'], $user['certificate_key'])
		));
		}
		change_to_super();

		// kangle 重载失败时新证书尚未生效，原实现仍提示「保存成功」。
		if (apicall('vhost', 'noticeChange', array('localhost', $vhost)) === false) {
			exit("<script language='javascript'>alert('证书已保存，但 kangle 重载失败，请稍后重试或重启 kangle');history.go(-1);</script>");
		}
		notice_cdn_changed();
		exit("<script language='javascript'>alert('保存成功');history.go(-1);</script>");
	}

	public function sslRewrite()
	{
		$this->require_post();
		$find_result = $this->access->findChain('BEGIN', '!ssl_rewrite');
		$status = intval(ep_request_str('status'));

		// 原 switch 的 break 写在 if 内部：status=1 且跳转链已存在时会贯穿到 case 2，
		// 把刚被判定「已开启」的 !ssl_rewrite 链删掉——再次点击开启反而关闭了跳转。
		// $result 预置 true 表示「已是目标状态」无需变更。
		$result = true;
		switch ($status) {
		case 1:
			if ($find_result == false) {
				$arr['action'] = 'continue';
				$arr['name'] = '!ssl_rewrite';
				$models['mark_url_rewrite'] = array('url' => '^http://(.*)$', 'dst' => 'https://$1', 'nc' => '1', 'code' => '301');
				$result = $this->access->addChain('BEGIN', $arr, $models);
			}
			break;
		case 2:
			if ($find_result != null) {
				$result = $this->access->delChainByName('BEGIN', '!ssl_rewrite');
			}
			break;
		default:
			break;
		}
		if($result){
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}else{
			exit('失败');
		}
	}

	public function domainSslForm()
	{
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$domain = strtolower(trim((isset($_GET['domain']) && is_scalar($_GET['domain'])) ? strval($_GET['domain']) : ''));
		$vhost = getRole('vhost');
		$info = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));
		if(!$info){
			exit("<script language='javascript'>alert('域名不存在');history.go(-1);</script>");
		}
		$info = $info[0];
		/* 站点已被删除或数据库异常时 getVhost 返回 false，直接下标访问在 PHP 8
		 * 会告警，且 strpos(null,'s') 会把「读取失败」误报成「账号不支持设置SSL」。
		 * 统一走 ep_vhost_user 归一为数组（与 domainSsl() 同口径）。 */
		$user = ep_vhost_user($vhost);

		if (empty($user)) {
			exit("<script language='javascript'>alert('站点信息读取失败，请刷新后重试');history.go(-1);</script>");
		}

		if (!isset($user['port']) || strpos(strval($user['port']), 's') === false) {
			exit("<script language='javascript'>alert('您的账号不支持设置SSL证书');history.go(-1);</script>");
		}
		if (empty($user['cdn'])) {
			exit("<script language='javascript'>alert('虚拟主机不支持设置单域名SSL证书');history.go(-1);</script>");
		}

		$doc_root = isset($user['doc_root']) ? strval($user['doc_root']) : '';
		if(strpos($info['value'], 'proto=tcp')){
			exit("<script language='javascript'>alert('TCP回源协议的不支持设置SSL证书');history.go(-1);</script>");
		}
		$this->_tpl->assign('domain', $domain);

		$ssl = 0;

		if (strncasecmp($info['value'], 'server://', 9) == 0 && strpos($info['value'],';') && strpos($info['value'],'.crt') && strpos($info['value'],'.key')){
			$ssl = 1;

			$file = $doc_root . '/' . $info['name'] . '.crt';

			if (is_link($file)) {
				unlink($file);
			}
			else {
				$fp = @fopen($file, 'rb');

				if ($fp) {
					$certificate = fread($fp, 1024000);
					fclose($fp);
					$this->_tpl->assign('certificate', $certificate);
				} else {
					$ssl = 0;
				}
			}

			$keyfile = $doc_root . '/' . $info['name'] . '.key';

			if (is_link($keyfile)) {
				unlink($keyfile);
			}
			else {
				$fp = @fopen($keyfile, 'rb');

				if ($fp) {
					$certificate_key = fread($fp, 1024000);
					fclose($fp);
					$this->_tpl->assign('certificate_key', $certificate_key);
				} else {
					$ssl = 0;
				}
			}
		}

		$this->_tpl->assign('ssl', $ssl);
		if($ssl){
			$this->_tpl->assign('http2', isset($user['http2']) ? $user['http2'] : 0);
		}

		$table_name = '!ssl_rewrite_'.substr(md5($domain),0,6);

		$find_result = $this->access->findChain('BEGIN', $table_name);
		if ($find_result) {
			if($ssl==0){
				$this->access->delChainByName('BEGIN', $table_name);
			}else{
				$this->_tpl->assign('ssl_rewrite', 1);
			}
		}

		return $this->_tpl->fetch('domainSsl.html');
	}

	public function domainSsl()
	{
		$this->require_post();
		$domain = strtolower(trim((isset($_POST['domain']) && is_scalar($_POST['domain'])) ? strval($_POST['domain']) : ''));
		$vhost = getRole('vhost');
		$info = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));
		if(!$info){
			exit("<script language='javascript'>alert('域名不存在');history.go(-1);</script>");
		}
		$info = $info[0];
		$certificate = ep_request_str('certificate', '', null, false);
		$certificate_key = ep_request_str('certificate_key', '', null, false);
		$user = ep_vhost_user($vhost);

		if (!empty($certificate) && !empty($certificate_key)){
			$check = $this->check_cert($certificate, $certificate_key);
			if($check !== true){
				exit("<script language='javascript'>alert('{$check}');history.go(-1);</script>");
			}
		}

		// 证书与私钥必须同时填写或同时留空：只填一项时若继续写入，会留下空的
		// .key / .crt 并仍提示「保存成功」，站点 HTTPS 实际已不可用且难以排查。
		if (empty($certificate) !== empty($certificate_key)) {
			exit("<script language='javascript'>alert('证书与私钥需要同时填写或同时留空');history.go(-1);</script>");
		}
		
		if (empty($certificate) && empty($certificate_key) && strncasecmp($info['value'], 'server://', 9) == 0 && strpos($info['value'],';') && strpos($info['value'],'.crt') && strpos($info['value'],'.key')){
			$temp = explode(';',$info['value']);
			$arr['value'] = $temp[0];
			apicall('vhost', 'updateInfo', array($vhost, $domain, $arr));
		}
		elseif (strncasecmp($info['value'], 'server://', 9) == 0 && strpos($info['value'],';')===false && strpos($info['value'],'.crt')===false && strpos($info['value'],'.key')===false) {
			$arr['value'] = $info['value'] . ';' . $domain . '.crt|' . $domain . '.key';
			apicall('vhost', 'updateInfo', array($vhost, $domain, $arr));
		}
		elseif (strncasecmp($info['value'], 'server://', 9) != 0 && strncasecmp($info['value'], 'http://', 7) == 0) {
			$ip = substr($info['value'], 7);
			$ip = trim($ip, '/');
			$arr['value'] = 'server://proto=http/nodes=' . $ip . ':80:0:1' . ';' . $domain . '.crt|' . $domain . '.key';
			apicall('vhost', 'updateInfo', array($vhost, $domain, $arr));
		}

		change_to_user($user['uid'], $user['gid']);
		$crt_file = $user['doc_root'] . '/' . $info['name'] . '.crt';
		$key_file = $user['doc_root'] . '/' . $info['name'] . '.key';

		if (is_link($crt_file)) {
			unlink($crt_file);
		}

		if (is_link($key_file)) {
			unlink($key_file);
		}

		if (empty($certificate) && empty($certificate_key)){
			@unlink($crt_file);
			@unlink($key_file);
		}else{

			// fopen 失败 / 磁盘满短写原先被静默跳过，旧证书残留或新证书被截断，
			// 页面仍提示「保存成功」，443 端口实际握手失败。
			$write_ok = true;
			$fp = @fopen($crt_file, 'wb');

			if (!$fp) {
				$write_ok = false;
			}
			else if (fwrite($fp, $certificate) !== strlen($certificate) || !fclose($fp)) {
				$write_ok = false;
			}
			else {
				@chmod($crt_file, 0644);
			}

			$fp2 = @fopen($key_file, 'wb');

			if (!$fp2) {
				$write_ok = false;
			}
			else if (fwrite($fp2, $certificate_key) !== strlen($certificate_key) || !fclose($fp2)) {
				$write_ok = false;
			}
			else {
				// 私钥位于站点根目录且可能被 Web 直接访问，必须仅属主可读；
				// chmod 失败会保持默认 0644，原实现忽略后仍提示保存成功。
				if (!@chmod($key_file, 0600)) {
					$write_ok = false;
				}
			}

			if (!$write_ok) {
				@unlink($crt_file);
				@unlink($key_file);
				change_to_super();
				exit("<script language='javascript'>alert('证书写入失败（目录权限或磁盘空间不足），已清理残片，请重试');history.go(-1);</script>");
			}

			apicall('vhost', 'setSystemFile', array(
		$vhost,
		$user['doc_root'],
		array($info['name'] . '.crt', $info['name'] . '.key')
		));
		}
		change_to_super();

		// 单域名证书保存同样要确认 kangle 已重载，否则页面显示已保存、443 仍在用旧证书。
		if (apicall('vhost', 'noticeChange', array('localhost', $vhost)) === false) {
			exit("<script language='javascript'>alert('证书已保存，但 kangle 重载失败，请稍后重试或重启 kangle');history.go(-1);</script>");
		}
		notice_cdn_changed();
		exit("<script language='javascript'>alert('保存成功');history.go(-1);</script>");
	}

	public function domainSslRewrite()
	{
		$this->require_post();
		$domain = strtolower(trim((isset($_POST['domain']) && is_scalar($_POST['domain'])) ? strval($_POST['domain']) : ''));
		$vhost = getRole('vhost');
		$info = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));
		if(!$info){
			exit('域名不存在');
		}
		$table_name = '!ssl_rewrite_'.substr(md5($domain),0,6);
		$find_result = $this->access->findChain('BEGIN', $table_name);
		$status = intval(ep_request_str('status'));

		// 与 sslRewrite 同类贯穿问题：break 写在 if 内部，status=1 且单域名跳转链
		// 已存在时会落入 case 2 将其删除——重复点击「开启」反而关闭跳转。
		$result = true;
		switch ($status) {
		case 1:
			if ($find_result == false) {
				$arr['action'] = 'continue';
				$arr['name'] = $table_name;
				$models['acl_wide_host'] = array('v' => $domain.'|');
				$models['mark_url_rewrite'] = array('url' => '^http://(.*)$', 'dst' => 'https://$1', 'nc' => '1', 'code' => '301');
				$result = $this->access->addChain('BEGIN', $arr, $models);
			}
			break;
		case 2:
			if ($find_result != null) {
				$result = $this->access->delChainByName('BEGIN', $table_name);
			}
			break;
		default:
			break;
		}
		if($result){
			apicall('vhost', 'updateVhostSyncseq', array(getRole('vhost')));
			exit('成功');
		}else{
			exit('失败');
		}
	}

	public function http2()
	{
		$this->require_post();
		$status = intval(ep_request_str('status'));

		$vhost = getRole('vhost');
		$arr = array('http2' => $status);
		$result = daocall('vhost', 'updateVhost', array($vhost, $arr));

		if($result){
			// 与证书保存一致：重载失败时 HTTP/2 开关并未真正生效，不能提示成功。
			if (apicall('vhost', 'noticeChange', array('localhost', $vhost)) === false) {
				exit('配置已保存，但 kangle 重载失败，请稍后重试');
			}
			notice_cdn_changed();
			exit('成功');
		}else{
			exit('失败');
		}
	}

	private function check_cert($cert, $key){
		if(!openssl_x509_read($cert)) return 'SSL证书填写错误，请检查！';
		if(!openssl_get_privatekey($key)) return 'SSL证书密钥填写错误，请检查！';
		if(!openssl_x509_check_private_key($cert, $key)) return 'SSL证书与密钥不匹配！';
		return true;
	}
}

?>