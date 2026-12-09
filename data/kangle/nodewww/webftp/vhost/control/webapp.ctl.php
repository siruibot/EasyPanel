<?php
needRole('vhost');
class WebappControl extends Control
{
	public function index()
	{
		$list = daocall('vhostwebapp', 'getAll', array(getRole('vhost')));
		// DAO 失败返回 false：count(false) 在 PHP 8 抛 TypeError，应用列表页 500。
		$list = is_array($list) ? $list : array();
		$sum = count($list);
		$this->_tpl->assign('sum', $sum);
		$this->_tpl->assign('list', $list);
		return $this->_tpl->fetch('webapp/show.html');
	}

	public function browse()
	{
		$result = apicall('webapp', 'getDomainInfo', array(getRole('vhost')));

		if (!$result) {
			exit('不能连接节点，请联系管理员');
		}

		$https = isset($_SERVER['HTTPS']) ? strval($_SERVER['HTTPS']) : '';
		$url = strcasecmp($https, 'ON') == 0 ? 'https://' : 'http://';
		$url .= ep_request_host();
		$url .= $_SERVER['PHP_SELF'];
		$url .= '?c=webapp';
		$webapp_url = daocall('setting', 'get', array('webapp_url'));

		if (!$webapp_url) {
			$webapp_url = 'webapp.kanglesoft.com';
		}

		$gourl = 'http://' . $webapp_url . '/admin/?c=webapp&a=pageApp';
		$gourl .= '&url=' . urlencode($url);
		$file_exts = $result->getAll('file_ext');

		foreach ((array) $file_exts as $file_ext) {
			// file_ext 来自节点响应，含 CR/LF 会截断 Location 头（响应头注入）。
			$gourl .= '&file_ext[]=' . rawurlencode(str_replace(array("\r", "\n"), '', strval($file_ext)));
		}

		// 配置中的主机名同样不允许控制字符进入响应头。
		$gourl = str_replace(array("\r", "\n"), '', $gourl);
		header('Location: ' . $gourl);
		exit();
	}

	public function install()
	{
		$step = intval(ep_request_str('step'));

		// step=0 只展示域名选择表单（允许 GET）；step>=1 会复制文件/写库，
		// 必须 POST，避免 <img src="…a=install&step=1…"> 借会话安装应用。
		if ($step !== 0) {
			$this->require_post();
		}
		$this->_tpl->assign('id', filterParam(isset($_REQUEST['id']) ? $_REQUEST['id'] : '', 'int'));

		/* 这些值会回显到模板的 HTML 属性与 JS 字符串里；先剥离引号/尖括号/
		   反斜杠/控制字符，避免 ?appname=';alert(1)// 之类的反射型 XSS。 */
		$appid = ep_strip_html_chars(isset($_REQUEST['appid']) ? $_REQUEST['appid'] : '');
		$appname = ep_strip_html_chars(isset($_REQUEST['appname']) ? $_REQUEST['appname'] : '');
		$appver = ep_strip_html_chars(isset($_REQUEST['appver']) ? $_REQUEST['appver'] : '');
		$req_dir = ep_strip_html_chars(isset($_REQUEST['dir']) ? $_REQUEST['dir'] : '');
		$req_domain = ep_strip_html_chars(isset($_REQUEST['domain']) ? $_REQUEST['domain'] : '');

		if ($step == 0) {
			$this->_tpl->assign('appid', $appid);
			$this->_tpl->assign('appname', $appname);
			$this->_tpl->assign('appver', $appver);
			$this->_tpl->assign('dir', $req_dir);
			$result = apicall('webapp', 'getDomainInfo', array(getRole('vhost')));

			if (!$result) {
				exit('不能连接节点，请联系管理员');
			}

			$this->_tpl->assign('domain', $result->getAll('domain'));
			return $this->_tpl->fetch('webapp/step0.html');
		}

		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$node = apicall('nodes', 'getInfo', array($node_name));

		if (!$node) {
			exit('得到节点信息错误，请联系管理员');
		}

		if ($step == 1) {
			$this->require_post();
			$domain = $req_domain;
			$dir = $req_dir;
			$force = intval(ep_request_str('force'));

			// 仅当某一路径段精确等于 '..' 才拒绝：strstr 子串匹配会误伤
			// .../..x/a..b 等合法目录名，反而让正常安装失败。
			if (path_has_traversal($dir)) {
				exit('安装目录不合法');
			}

			$this->_tpl->assign('appid', $appid);
			$this->_tpl->assign('appname', $appname);
			$this->_tpl->assign('appver', $appver);
			$this->_tpl->assign('dir', $dir);
			$this->_tpl->assign('domain', $domain);

			if ($force == 0) {
				/* 节点地址可能是 IPv6 字面量或多 IP 主机，gethostbyname() 在
				 * 解析失败时原样返回输入，拿单个值跟域名比较会把「域名确实
				 * 解析到本节点」误判成 wrongdomain。这里按 A + AAAA 集合求交。 */
				$node_host = $node['host'] == 'localhost' ? ep_request_host() : $node['host'];
				$node_ips = ep_resolve_host_ips($node_host);
				$this->_tpl->assign('node_ip', empty($node_ips) ? strval($node_host) : implode(', ', $node_ips));

				if (!ep_host_ips_match($node_host, $domain)) {
					return $this->_tpl->fetch('webapp/wrongdomain.html');
				}
			}

			$appinfo = $this->fetchAppInfo($appid);

			if (!$appinfo) {
				exit('不能得到程序信息，请联系管理员。');
			}

			// 下载 URL 来自远程应用商店：被篡改时可能指向内网或 file://，
			// 必须在转发给节点前收敛为公网 http(s)。
			if (!ep_is_public_http_url(isset($appinfo['url']) ? $appinfo['url'] : '')) {
				exit('程序下载地址不合法，请联系管理员。');
			}

			$whm = apicall('nodes', 'makeWhm', array($node_name));

			if (!$whm) {
				exit('不能连接节点，请联系管理员。');
			}

			$whmcall = new WhmCall('webapp.whm', 'download');
			$whmcall->addParam('appid', $appid);
			$whmcall->addParam('url', $appinfo['url']);
			$whmcall->addParam('md5', $appinfo['md5']);
			$result = $whm->call($whmcall, 10);
			if (!$result || $result->getCode() != 200) {
				exit('不能下载程序，请联系管理员。');
			}

			return $this->_tpl->fetch('webapp/downinstall.html');
		}
	}

	public function uninstall()
	{
		$this->require_post();
		$id = filterParam(isset($_REQUEST['id']) ? $_REQUEST['id'] : '', 'int');
		$app = daocall('vhostwebapp', 'getapp', array($id, getRole('vhost')));

		if (!$app) {
			exit('没有该程序');
		}

		$appinfo = $this->fetchAppInfo($app['appid']);

		if (!$appinfo) {
			exit('不能得到程序信息，请联系管理员');
		}

		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$whm = apicall('nodes', 'makeWhm', array($node_name));

		if (!$whm) {
			exit('不能连接节点，请联系管理员。');
		}

		$whmcall = new WhmCall('webapp.whm', 'uninstall');
		$whmcall->addParam('appid', $app['appid']);
		$whmcall->addParam('appdir', $appinfo['appdir']);
		$whmcall->addParam('vh', getRole('vhost'));
		$whmcall->addParam('phy_dir', $app['phy_dir']);
		$result = $whm->call($whmcall);
		if (!$result || $result->getCode() != 200) {
			exit('删除程序错误，请联系管理员.');
		}

		$this->_tpl->assign('app', $app);
		$this->_tpl->assign('appinfo', $appinfo);
		return $this->_tpl->fetch('webapp/uninstall.html');
	}

	public function ajaxInstall()
	{
		$this->require_post();
		header('Content-Type: text/xml; charset=utf-8');
		echo '<?xml version="1.0" encoding="utf-8"?>';
		/* 走请求层统一取参：?appid[]=x 这类数组直接 strval() 会触发
		 * 「Array to string conversion」告警，告警文本混进 text/xml 响应会破坏 XML。 */
		$appid = ep_request_str('appid');
		$appname = ep_request_str('appname');
		$appver = ep_request_str('appver');
		$domain = ep_request_str('domain');
		$dir = ep_request_str('dir');

		// 与 install() 的 step=1 保持同一约束：仅当某一路径段精确等于 '..'
		// 才拒绝；strstr 子串匹配会误伤 .../..x/a..b 等合法目录名，而真正
		// 的穿越（../）靠段匹配同样能拦住，getPhyDir() 不会越出站点根。
		if (path_has_traversal($dir)) {
			exit('<result code=\'400\' msg=\'安装目录不合法\'/>');
		}

		$phy_dir = apicall('webapp', 'getPhyDir', array(getRole('vhost'), $domain, $dir));

		if (!$phy_dir) {
			exit('<result code=\'500\' msg=\'不能得到物理路径\'/>');
		}

		$appinfo = $this->fetchAppInfo($appid);

		if (!$appinfo) {
			exit('<result code=\'500\' msg=\'不能得到程序信息，请联系管理员\'/>');
		}

		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$whm = apicall('nodes', 'makeWhm', array($node_name));

		/* makeWhm 在节点配置缺失/握手失败时返回 false，原实现随后直接
		 * $whm->call() 会在 PHP 8 抛致命错误，前端只得到截断的 XML。 */
		if (!$whm) {
			exit('<result code=\'500\' msg=\'节点连接失败\'/>');
		}

		$whmcall = new WhmCall('webapp.whm', 'install');
		$whmcall->addParam('appid', $appid);
		$whmcall->addParam('appdir', $appinfo['appdir']);
		$whmcall->addParam('vh', getRole('vhost'));
		$whmcall->addParam('phy_dir', $phy_dir);
		$id = intval(ep_request_str('id'));

		if ($id == 0) {
			$id = daocall('vhostwebapp', 'add', array(getRole('vhost'), $appid, $appname, $appver, $domain, $dir, $phy_dir));
		}

		$result = $whm->call($whmcall);

		// call() 连接失败返回 false，原实现直接 ->getCode() 致命。
		if (!$result) {
			exit('<result code=\'500\' msg=\'节点未响应\'/>');
		}

		$install = $appinfo['install'];
		$str = '<result code=\'' . $result->getCode() . '\'';

		if ($install != '') {
			$url = 'http://' . $domain;

			if ($dir === '' || $dir[0] !== '/') {
				$url .= '/';
			}

			$url .= $dir;
			$url .= $install;
			$str .= ' install=\'' . $this->xmlAttr($url) . '\'';
		}

		$str .= ' id=\'' . intval($id) . '\' ';
		$str .= ' phy_dir=\'' . $this->xmlAttr($phy_dir) . '\' ';
		$str .= '/>';
		exit($str);
	}

	/**
	 * 取应用信息并补全可选字段。
	 *
	 * 远端应用商店的 XML 可能缺少 appdir/install/md5/url 中的任意节点，
	 * 调用方直接索引会触发 PHP 8 未定义下标告警；告警文本混进 text/xml
	 * 响应还会破坏 XML 解析。这里统一补空串。
	 *
	 * @param string $appid
	 * @return array|false
	 */
	private function fetchAppInfo($appid)
	{
		$appinfo = apicall('webapp', 'getInfo', array($appid));

		if (!is_array($appinfo)) {
			return false;
		}

		return array_merge(array('appdir' => '', 'install' => '', 'md5' => '', 'url' => ''), $appinfo);
	}

	/**
	 * XML 属性转义：请求参数会回显到 text/xml 响应里，
	 * 未转义的单引号可闭合属性、注入伪造节点。
	 */
	private function xmlAttr($v)
	{
		return htmlspecialchars(strval($v), ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
	}

	public function ajaxCheckAppinstall()
	{
		header('Content-Type: text/xml; charset=utf-8');
		$str = '<?xml version="1.0" encoding="utf-8"?>';
		$str .= '<result code=\'';
		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$whm = apicall('nodes', 'makeWhm', array($node_name));

		if (!$whm) {
			$str .= '500\'/>';
			exit($str);
		}

		$op = isset($_REQUEST['op']) && $_REQUEST['op'] === 'install' ? 'install' : 'uninstall';
		$phy_dir = ep_request_str('phy_dir', '', null, false);
		$whmcall = new WhmCall('webapp.whm', $op == 'install' ? 'query_install' : 'query_uninstall');
		$whmcall->addParam('vh', getRole('vhost'));
		$whmcall->addParam('phy_dir', $phy_dir);
		$result = $whm->call($whmcall, 10);

		if (!$result) {
			$str .= '500';
		}
		else {
			$str .= $result->getCode();
		}

		$str .= '\'/>';
		exit($str);
	}

	public function ajaxCheckDownload()
	{
		header('Content-Type: text/xml; charset=utf-8');
		$str = '<?xml version="1.0" encoding="utf-8"?>';
		$appid = ep_request_str('appid');
		$str .= '<result appid=\'' . $this->xmlAttr($appid) . '\' code=\'';
		$node_name = apicall('vhost', 'getNode', array(getRole('vhost')));
		$whm = apicall('nodes', 'makeWhm', array($node_name));

		if (!$whm) {
			$str .= '500\'/>';
			exit($str);
		}

		$whmcall = new WhmCall('webapp.whm', 'query_download');
		$whmcall->addParam('appid', $appid);
		$result = $whm->call($whmcall, 10);

		if (!$result) {
			$str .= '500';
		}
		else {
			$str .= $result->getCode();
		}

		$str .= '\' ';

		/* 上面失败分支只把 code 记为 500，这里必须一并判空：否则 call() 返回
		 * false 时会执行 false->getCode()，PHP 8 致命中断，XML 永远闭合不了。 */
		if ($result && $result->getCode() == 201) {
			$str .= ' total=\'' . $result->get('total');
			$str .= '\' finished=\'' . $result->get('finished');
			$str .= '\'';
		}

		$str .= '/>';
		exit($str);
	}

	public function installComplete()
	{
		$this->require_post();
		daocall('vhostwebapp', 'updateApp', array(intval(ep_request_str('id')), getRole('vhost')));
		return $this->index();
	}

	public function uninstallComplete()
	{
		$this->require_post();
		daocall('vhostwebapp', 'remove', array(intval(ep_request_str('id')), getRole('vhost')));
		return $this->index();
	}
}

?>