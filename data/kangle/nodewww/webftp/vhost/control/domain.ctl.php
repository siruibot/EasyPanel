<?php
needRole('vhost');
class DomainControl extends Control
{
	public function __construct()
	{
		parent::__construct();
	}

	public function __destruct()
	{
		parent::__destruct();
	}

	public function show()
	{
		$vhost = getRole('vhost');
		/* 用户可能直接打开域名页（未先经过首页），缺失会话时回落数据库。 */
		$user = ep_vhost_user($vhost);
		$cname_host = daocall('setting', 'get', array('cname_host'));

		if ($cname_host) {
			$domain_note = 'CNAME解析到：' . str_replace('*', isset($user['name']) ? $user['name'] : '', $cname_host);
		}
		else {
			// Host 头不可信：不能解析时回退为提示文案，而不是把原始 Host
			// 直接写进页面。统一按 A + AAAA 解析，IPv6 字面量/方括号 Host
			// 也能显示成真实 IP（gethostbyname('[::1]') 只会原样返回）。
			$request_host = ep_request_host();
			$resolve_ips = ep_resolve_host_ips($request_host);

			if (!empty($resolve_ips)) {
				$resolve_ip = implode(', ', $resolve_ips);
			}
			else {
				$resolve_ip = $request_host === '' ? '服务器IP' : $request_host;
			}

			$domain_note = 'A记录到IP：' . $resolve_ip;
		}

		$this->_tpl->assign('domain_note', $domain_note);
		/* 模板的「增加域名」输入框读取 $domain.domain；直接深链打开本页时该变量
		 * 未定义，{{$domain.domain}} 会在 PHP 8 告警并渲染空值。 */
		$this->_tpl->assign('domain', array('domain' => ''));
		/* CDN 站点会用到 $ssl 决定是否展示 SSL 入口；非 CDN 站点模板因短路
		 * 不会读，但 CDN 且端口不带 s 时此前取未定义变量。统一先给 0。 */
		$this->_tpl->assign('ssl', 0);
		$list = daocall('vhostinfo', 'getDomain', array($vhost));

		// getDomain 在没有任何绑定域名时返回空数组；若直接沿用可能得到 false，
		// 后面的 count() 在 PHP 8 下会抛 TypeError，导致域名页白屏 500。
		if (!is_array($list)) {
			$list = array();
		}

		if (!empty($user['cdn'])) {
			$domains = array();
			$id = 0;

			foreach ($list as $domain) {
				$isSsl = 0;
				$proto = null;
				$value = isset($domain['value']) ? strval($domain['value']) : '';

				if(substr($value, 0, 9) == 'server://'){
					$npos = strpos($value, 'nodes=');
					$start = $npos === false ? false : $npos + 6;
					$end = $start === false ? false : strpos($value, ':', $start);
					$end2 = $end === false ? false : strpos($value, ':', $end + 1);

					/* 回源串不完整（如 server://nodes=1.2.3.4 缺端口）时 $end / $end2
					 * 为 false，原实现用它们算 substr 长度会得到空子目录并把端口
					 * 拼成「:」；此时直接展示原始值。 */
					if ($start === false || $end === false || $end2 === false) {
						$dir = $value;
					} else {
						$dir = substr($value, $start, $end - $start);
						$port = substr($value, $end+1, $end2 - $end - 1);

						if($port != '443s' && $port != '80'){
							$dir .= ':' . $port;
						}
					}

					if(strpos($value, 'proto=tcp')){
						$proto = 'tcp';
					}elseif(strpos($value, 'proto=https')){
						$proto = 'https';
					}elseif(strpos($value, '|') && strpos($value, ':443s:')){
						$proto = 'follow';
					}
					if(strpos($value,';') && strpos($value,'.crt') && strpos($value,'.key')){
						$isSsl = 1;
					}
				}else{
					$dir = substr($value, 7, strlen($value));
					$dir = trim($dir, '/');
				}
				$domain['value'] = $dir;
				$domain['id'] = $id;
				$domain['ssl'] = $isSsl;
				$domain['proto'] = $proto;
				$domains[] = $domain;
				++$id;
			}

			$list = $domains;
			$this->_tpl->assign('subdir_flag', 1);
		}
		else {
			$id = 0;
			$li = array();

			foreach ($list as $domain) {
				$domain['id'] = $id;
				// 普通站点没有 CDN 的 ssl/proto 字段，模板对两者均有直接取值。
				$domain['ssl'] = 0;
				$domain['proto'] = '';
				$li[] = $domain;
				++$id;
			}

			$list = $li;
			$this->_tpl->assign('subdir_flag', isset($user['subdir_flag']) ? $user['subdir_flag'] : 0);
			$this->_tpl->assign('default_subdir', isset($user['subdir']) ? $user['subdir'] : '');
		}

		if (isset($user['port']) && strpos($user['port'], 's') !== false) {
			$this->_tpl->assign('ssl', 1);
		}

		$sum = count($list);
		$this->_tpl->assign('sum', $sum);
		$this->_tpl->assign('list', $list);
		return $this->fetch('domain/show.html');
	}

	public function addForm()
	{
		$vhost = getRole('vhost');
		$this->_tpl->assign('action', 'add');
		/* 同 show()：会话缺少 user 行时回落数据库，避免未定义下标。 */
		$user = ep_vhost_user($vhost);
		$this->_tpl->assign('subdir_flag', isset($user['subdir_flag']) ? $user['subdir_flag'] : 0);
		$this->_tpl->assign('default_subdir', isset($user['subdir']) ? $user['subdir'] : '');
		$this->_tpl->assign('domain', array('domain' => ''));
		return $this->_tpl->fetch('domain/add.html');
	}

	private function get_main_domain($domain){
		if(!strpos($domain,'.')) return null;
		if(filter_var($domain, FILTER_VALIDATE_IP))return $domain;
		$top_domain_list = @file_get_contents(dirname(__FILE__) . '/domain_root.txt');

		// 文件缺失/不可读时原实现 explode(false) 在 PHP 8 触发 TypeError，
		// 整个「添加域名」流程直接 500；降级为空列表仍按普通域名解析。
		if ($top_domain_list === false) {
			$top_domain_list = '';
		}

		$top_domain_list = explode("\n", $top_domain_list);
		$data = explode('.', $domain);
		$co_ta = count($data);
		$domain_name = $data[$co_ta-2].'.'.$data[$co_ta-1];
		if(in_array('.'.$domain_name, $top_domain_list)){
			// 形如 a.cn（仅两段）时不存在 $data[-1]；原实现读取未定义下标并
			// 与 null 比较，PHP 8 下告警且返回错误的主域。
			if ($co_ta < 3) return null;
			if($data[$co_ta-3] === '' || $data[$co_ta-3] === null) return null;
			$domain_name = $data[$co_ta-3].'.'.$domain_name;
		}
		return $domain_name;
	}

	public function info()
	{
		$vhost = getRole('vhost');
		$user = ep_vhost_user($vhost);
		// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
		$domain = strtolower(ep_request_str('domain'));
		$ret = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));
		/* 查询失败返回 false / 无记录时为空数组，$ret[0] 在 PHP 8 会告警。 */
		if (is_array($ret) && !empty($ret[0])) {
			$result['code'] = 0;
			$value = isset($ret[0]['value']) ? strval($ret[0]['value']) : '';
			if (!empty($user['cdn'])) {
				$result['cdn'] = 1;
				$proto = 'http';
				if(substr($value, 0, 9) == 'server://'){
					/* 与 show() 同口径：回源串不完整（如 server://nodes=1.2.3.4
					 * 缺端口）时 strpos 返回 false，直接参与 substr 长度会把
					 * 编辑框填充成「:erver」之类的乱码；此时回显原始值。 */
					$npos = strpos($value, 'nodes=');
					$start = $npos === false ? false : $npos + 6;
					$end = $start === false ? false : strpos($value, ':', $start);
					$end2 = $end === false ? false : strpos($value, ':', $end + 1);

					if($start === false || $end === false || $end2 === false){
						$dir = $value;
					}else{
						$dir = substr($value, $start, $end - $start);
						$port = substr($value, $end+1, $end2 - $end - 1);
						if($port != '443s' && $port != '80'){
							$port = rtrim($port, 's');
							$dir .= ':' . $port;
						}
					}
					if(strpos($value, 'proto=tcp')){
						if(!getRole('admin')){
							exit(json_encode(array('code'=>-1, 'msg'=>'tcp回源协议只能由管理员修改')));
						}
						$proto = 'tcp';
					}elseif(strpos($value, 'proto=https')){
						$proto = 'https';
					}elseif(strpos($value, '|') && strpos($value, ':443s:')){
						$proto = 'follow';
					}
				}else{
					$dir = substr($value, 7, strlen($value));
					$dir = trim($dir, '/');
				}
				$result['proto'] = $proto;
				$result['subdir'] = $dir;
			}else{
				$result['cdn'] = 0;
				$result['subdir'] = $value;
			}
			exit(json_encode($result));
		}else{
			exit(json_encode(array('code'=>-1, 'msg'=>'该域名不存在')));
		}
	}

	public function add()
	{
		$this->require_post();
		$domain = strtolower(ep_request_str('domain'));
		$subdir = ep_request_str('subdir');
		$proto = ep_request_str('proto');
		$vhost = getRole('vhost');
		$replace = intval(ep_request_str('replace'));
		$isreplace = false;
		if(!$domain)exit('域名不能为空');
		$domain_bind = daocall('setting', 'get', array('domain_bind'));

		if ($domain != '*') {
			$ret = daocall('vhostinfo', 'findDomain', array($domain));

			if ($ret) {
				if (($ret['vhost'] != $vhost)) {
					$vhostinfo = daocall('vhost', 'getVhost', array($ret['vhost']));
					if(!is_array($vhostinfo) || !isset($vhostinfo['status'])) {
						exit('该域名已被他人绑定，请联系管理员');
					}

					if($vhostinfo['status']==1){
						//如果是已暂停的用户，可以强制取消绑定域名
						if (!apicall('vhost', 'delInfo', array($ret['vhost'], $domain, 0, null))) {
							exit('该域名已被他人绑定，请联系管理员(del)');
						}
						$isreplace = false;
					}else{
						exit('该域名已被他人绑定，请联系管理员');
					}
				}else{
					$isreplace = true;
				}
			}
			
			//当绑定xx.www.com的时候判断*.www.com是否被别的用户绑定
			if(strpos($domain, '.')!=strrpos($domain, '.') && substr($domain, 0 ,1)!='*' && !getRole('admin')){
				/* 只把最左侧标签替换为 *。原实现用 str_replace() 全局替换首段，
				 * 首段在域名中重复出现时（a.a.com / www.www.com）会算成
				 * `*.*.com`，检查的泛域名根本不存在，从而绕过 *.a.com 的占用校验。 */
				$domain2 = '*' . substr($domain, strpos($domain, '.'));
				$ret = daocall('vhostinfo', 'findDomain', array($domain2));

				if ($ret) {
					if (($ret['vhost'] != $vhost)) {
						$vhostinfo = daocall('vhost', 'getVhost', array($ret['vhost']));
						if(!is_array($vhostinfo) || !isset($vhostinfo['status'])) {
							exit('该域名已被他人绑定，请联系管理员');
						}

						if($vhostinfo['status']==1){
							/* 这里解除的是被暂停用户占用的泛域名 $domain2；
							 * 原实现误传精确域名 $domain，delInfo 删除 0 行返回
							 * false，分支直接报错，泛域名永远无法释放。 */
							if (!apicall('vhost', 'delInfo', array($ret['vhost'], $domain2, 0, null))) {
								exit('该域名已被他人绑定，请联系管理员(del)');
							}
							$isreplace = false;
						}else{
							exit('该域名已被他人绑定，请联系管理员');
						}
					}
				}
			}
		}

		$is_vhost_domain = false;

		if ($vhost_domain = daocall('setting', 'get', array('vhost_domain'))) {
			$find_vhost_domain = strstr($domain, $vhost_domain);

			if ($find_vhost_domain) {
				$is_vhost_domain = true;

				if ($domain != $vhost . '.' . $vhost_domain) {
					exit('该域名为赠送域名,不能绑定其他的二级域名');
				}
			}
		}

		if($domain_bind == 1){ //允许泛绑定域名
			$maindomain = $this->get_main_domain($domain);
			if ($domain == '*' || $domain == '*.' || $maindomain==null || strpos($maindomain,'*')!==false) {
				if (!getRole('admin')) {
					exit('域名不合法');
				}
			}elseif (!checkDomain($domain)) {
				exit('域名不合法');
			}
		}else{
			if ($domain == '*' || strpos($domain, '*') !== false) {
				if (!getRole('admin')) {
					exit('域名不合法,泛绑定只能由管理员添加');
				}
			}elseif (!checkDomain($domain)) {
				exit('域名不合法');
			}
		}

		@load_conf('pub:reserv_domain');

		// 保留域名配置文件在全新安装时不存在，直接读取全局变量会触发未定义变量告警。
		if (isset($GLOBALS['reserv_domain']) && is_array($GLOBALS['reserv_domain'])) {
			$i = 0;

			while ($i < count($GLOBALS['reserv_domain'])) {
				if (strcasecmp($domain, $GLOBALS['reserv_domain'][$i]) == 0) {
					exit('该域名为保留域名,不允许绑定,请联系管理员');
				}

				++$i;
			}
		}

		$user = ep_vhost_user($vhost);
		if (!empty($user['cdn']) && strncasecmp($subdir, 'http://', 7) != 0 && strncasecmp($subdir, 'https://', 8) != 0 && strncasecmp($subdir, 'server://', 9) != 0) {
			if(strpos($subdir,':')!==false){
				$port = substr($subdir, strpos($subdir,':')+1);
				$subdir = substr($subdir, 0, strpos($subdir,':'));
			}else{
				$port = $proto == 'https' ? '443' : '80';
			}
			if(checkIp($subdir)==false || strpos($subdir,'.')==false){
				exit('源站IP填写错误');
			}
			if(!is_numeric($port) || $port<0 || $port>65535){
				exit('源站端口填写错误');
			}
			if($proto == 'tcp'){
				$subdir = 'server://nodes=' . $subdir . ':' . $port . ':0:1/proto=tcp/error_count=1/error_try_time=30';
			}elseif($proto == 'https'){
				$subdir = 'server://proto=https/nodes=' . $subdir . ':' . $port . 's:0:1';
			}elseif($proto == 'follow'){
				$subdir = 'server://nodes=' . $subdir . ':' . $port . ':0:1|/nodes=' . $subdir . ':443s:0:1';
			}else{
				$subdir = 'server://nodes=' . $subdir . ':' . $port . ':0:1';
			}
			if($isreplace){
				$ret = daocall('vhostinfo', 'getInfo', array($vhost, 0, $domain));
				// 查询失败返回 false / 空数组：`$ret[0]` 与 `['value']` 都需判空。
				if(is_array($ret) && !empty($ret[0]) && isset($ret[0]['value'])){
					if (strncasecmp($ret[0]['value'], 'server://', 9) == 0 && strpos($ret[0]['value'], ';' . $domain . '.crt|' . $domain . '.key')!==false){
						$subdir .= ';' . $domain . '.crt|' . $domain . '.key';
					}
				}
			}
		}

		if (!isset($user['domain']) || $user['domain'] == 0) {
			exit('该空间不允许绑定域名');
		}

		if (0 < intval($user['domain'])) {
			$count = daocall('vhostinfo', 'getDomainCount', array($vhost));
			if ($count && $user['domain'] <= $count) {
				exit('该空间绑定域名数限制为:' . $user['domain'] . '个');
			}
		}

		if (!empty($user['cdn'])){
			if(($proto=='tcp' || strpos($subdir, 'proto=tcp')) && !getRole('admin')){
				exit('tcp回源协议只能由管理员添加');
			}
		}
		elseif (isset($user['subdir_flag']) && $user['subdir_flag'] == 1) {
			if (!daocall('vhostinfo', 'checkDomainSubdir', array($vhost, $subdir, isset($user['max_subdir']) ? $user['max_subdir'] : 0))) {
				exit('最多绑定子目录限制为:' . (isset($user['max_subdir']) ? $user['max_subdir'] : 0));
			}
		}
		else {
			$subdir = $user['subdir'];
		}

		/* 非 CDN 站点的子目录会参与 doc_root 拼接（copyIndexForUser、伪静态
		 * .htaccess 的读写删）。此前只校验数量，`..` 可把落点带出站点根目录；
		 * 统一走 path_is_safe_subpath() 收敛。 */
		if (!$user['cdn'] && !path_is_safe_subpath(strval($subdir))) {
			exit('子目录不合法');
		}

		if (!$isreplace) {
			$ret = apicall('vhost', 'addInfo', array($vhost, $domain, 0, $subdir));
		}
		else {
			$arr['value'] = $subdir;
			$ret = apicall('vhost', 'updateInfo', array($vhost, $domain, $arr));
		}

		if (!$ret) {
			exit('绑定域名失败');
		}

		if ($is_vhost_domain && !$isreplace) {
			apicall('record', 'addDnsdunRecord', array($vhost));
		}

		if (!$user['cdn']) {
			apicall('vhost', 'copyIndexForUser', array($vhost, $subdir));
		}

		notice_cdn_changed();
		exit('成功');
	}

	public function del()
	{
		$this->require_post();
		/* domain 会拼进 doc_root 下的证书文件名并 unlink，必须与绑定时的校验口径
		 * 一致：否则 ?domain=../../xxx 可让 CDN 站点用户删除站点目录外、以
		 * .crt/.key 结尾的任意文件。'*' 为管理员可绑定的通配符占位，单独放行。 */
		$domain = strtolower(ep_request_str('domain'));

		if ($domain === '' || ($domain !== '*' && !checkDomain($domain))) {
			exit('域名不合法');
		}

		$vhost = getRole('vhost');

		if ($vhost_domain = daocall('setting', 'get', array('vhost_domain'))) {
			$find_vhost_domain = strstr($domain, $vhost_domain);

			if ($find_vhost_domain) {
				$vhostinfo = daocall('vhost', 'getVhost', array($vhost));

				// getVhost 失败返回 false，取 ['recordid'] 在 PHP 8 告警。
				if (is_array($vhostinfo) && 0 < $vhostinfo['recordid']) {
					@apicall('record', 'delDnsdunRecord', array($vhostinfo['recordid']));
				}
			}
		}

		if (!apicall('vhost', 'delInfo', array($vhost, $domain, 0, null))) {
			exit('删除域名失败');
		}

		$user = ep_vhost_user($vhost);
		if (!empty($user['cdn'])){
			$doc_root = isset($user['doc_root']) ? strval($user['doc_root']) : '';
			$file = $doc_root . '/' . $domain . '.crt';
			$keyfile = $doc_root . '/' . $domain . '.key';
			if(file_exists($file)){
				unlink($file);
			}
			if(file_exists($keyfile)){
				unlink($keyfile);
			}
		}

		notice_cdn_changed();
		exit('成功');
	}

}

?>