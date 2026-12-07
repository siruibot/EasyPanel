<?php
needRole('admin');
class SecurityControl extends Control
{
	/**
	 *2013-5-21
	 */
	public function addFrom()
	{
		if ($_REQUEST['success'] == 1) {
			$this->_tpl->assign('msg', '更新设置成功');
		}
		else if (!empty($_REQUEST['error'])) {
			$this->_tpl->assign('msg', '保存安全设置失败：' . htmlspecialchars(strval($_REQUEST['error'])) . '（数据库写入异常）');
		}

		if (!function_exists('imageCreate')) {
			$this->_tpl->assign('msg', 'php的gd扩展未打开,不能使用图片码验证功能');
		}

		$setting = daocall('setting', 'getAll', array());
		$this->_tpl->assign('setting', $setting);
		return $this->_tpl->fetch('security/add.html');
	}

	/**
	 *2013-5-21
	 */
	public function add()
	{
		$this->require_post();
		$settings = array(
			// trim() 参数加 is_scalar 守卫：PHP 8 下 $_* 可能为数组，trim(array) 抛 TypeError，未定义或数组时降级为空串。
			'allow_login_ip' => trim((isset($_REQUEST['allow_login_ip']) && is_scalar($_REQUEST['allow_login_ip'])) ? strval($_REQUEST['allow_login_ip']) : ''),
			'allow_login_time' => trim((isset($_REQUEST['allow_login_time']) && is_scalar($_REQUEST['allow_login_time'])) ? strval($_REQUEST['allow_login_time']) : ''),
			'admin_login_img' => trim((isset($_REQUEST['admin_login_img']) && is_scalar($_REQUEST['admin_login_img'])) ? strval($_REQUEST['admin_login_img']) : ''),
			'admin_login_img_sum' => trim((isset($_REQUEST['admin_login_img_sum']) && is_scalar($_REQUEST['admin_login_img_sum'])) ? strval($_REQUEST['admin_login_img_sum']) : ''),
			'vhost_login_img' => trim((isset($_REQUEST['vhost_login_img']) && is_scalar($_REQUEST['vhost_login_img'])) ? strval($_REQUEST['vhost_login_img']) : ''),
			'vhost_login_img_sum' => trim((isset($_REQUEST['vhost_login_img_sum']) && is_scalar($_REQUEST['vhost_login_img_sum'])) ? strval($_REQUEST['vhost_login_img_sum']) : ''),
		);

		// 逐项检查写入结果：原实现忽略全部 daocall 返回值，数据库异常时仍提示
		// 「更新设置成功」，登录 IP 白名单 / 验证码等安全设置实际未生效。
		foreach ($settings as $name => $value) {
			if (!daocall('setting', 'add', array($name, $value))) {
				header('Location:?c=security&a=addFrom&error=' . rawurlencode($name));
				exit();
			}
		}

		header('Location:?c=security&a=addFrom&success=1');
		exit();
	}

	public function sslForm()
	{
		$crtfile = $GLOBALS['safe_dir'] . 'server.crt';
		$keyfile = $GLOBALS['safe_dir'] . 'server.key';
		$crt = file_exists($crtfile) ? file_get_contents($crtfile) : '';
		$key = file_exists($keyfile) ? file_get_contents($keyfile) : '';

		$ssl = 0;
		if($crt && $key) {
			$ssl = 1;
		}
		$this->_tpl->assign('ssl', $ssl);
		$this->_tpl->assign('crt', $crt);
		$this->_tpl->assign('key', $key);

		return $this->_tpl->fetch('security/ssl.html');
	}

	public function ssl()
	{
		$this->require_post();
		$crt = $_REQUEST['crt'];
		$key = $_REQUEST['key'];

		if(empty($crt) || empty($key)){
			exit("<script language='javascript'>alert('SSL证书不能为空');history.go(-1);</script>");
		}

		$check = $this->check_cert($crt, $key);
		if($check !== true){
			exit("<script language='javascript'>alert('{$check}');history.go(-1);</script>");
		}

		$crtfile = $GLOBALS['safe_dir'] . 'server.crt';
		$keyfile = $GLOBALS['safe_dir'] . 'server.key';

		// 磁盘满时 file_put_contents 返回已写字节数而非 false，截断的证书/私钥
		// 会让面板 TLS 直接失效；原实现只判 false 仍提示保存成功。
		$crt_ok = (file_put_contents($crtfile, $crt) === strlen($crt));
		$key_ok = (file_put_contents($keyfile, $key) === strlen($key));

		if (!$crt_ok || !$key_ok) {
			exit("<script language='javascript'>alert('证书写入失败，请检查目录权限或磁盘空间');history.go(-1);</script>");
		}
		/* 面板级私钥收紧为 0600：safe_dir 默认 755，0644 会被同机站点用户读取。 */
		@chmod($crtfile, 0644);
		@chmod($keyfile, 0600);

		// 证书已落盘但 kangle 没重启时，新证书不会生效；原实现无条件提示保存成功。
		$reboot_ok = apicall('nodes', 'reboot', array('localhost'));

		if ($reboot_ok === false) {
			exit("<script language='javascript'>alert('证书已保存，但面板重启失败，请手动重启容器使新证书生效');history.go(-1);</script>");
		}

		exit("<script language='javascript'>alert('保存成功');history.go(-1);</script>");
	}

	private function check_cert($cert, $key){
		if(!openssl_x509_read($cert)) return 'SSL证书填写错误，请检查！';
		if(!openssl_get_privatekey($key)) return 'SSL证书密钥填写错误，请检查！';
		if(!openssl_x509_check_private_key($cert, $key)) return 'SSL证书与密钥不匹配！';
		return true;
	}
}

?>