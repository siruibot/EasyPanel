<?php
include_once SYS_ROOT . '/smarty/Smarty.class.php';

class TPL
{
	static private $instance;

	static public function template_config($dir)
	{
		$tpl = new Smarty();
		$tpl->compile_dir = SYS_ROOT . '/templates_c/';
		$tpl->caching = false;
		$tpl->left_delimiter = '{{';
		$tpl->right_delimiter = '}}';
		$tpl->template_dir = $dir;
		return $tpl;
	}

	static public function singleton()
	{
		if (!(self::$instance instanceof Smarty)) {
			self::$instance = new Smarty();
			self::$instance->use_sub_dirs = true;
			$view_dir = daocall('setting', 'get', array('view_dir'));

			if (!$view_dir) {
				$view_dir = 'default';
			}

			if (defined('VHOST_PATH')) {
				if (is_mobile_request()) {
					$view_dir = 'ws';

					if (!file_exists(APPLICATON_ROOT . '/view/' . $view_dir)) {
						$view_dir = 'default';
					}
				}
			}
			else {
				$view_dir = 'default';
			}

			self::$instance->template_dir = APPLICATON_ROOT . '/view/' . $view_dir;
			self::$instance->compile_dir = SYS_ROOT . '/templates_c/' . $view_dir;

			if (!defined('TPL_ROOT')) {
				// 注意：define() 的第一个参数必须是字符串常量名。
				// 原写法 define(TPL_ROOT, ...) 在未定义常量时会触发 notice 并退化为
				// 字符串 'TPL_ROOT'（PHP 7 兼容行为），这里显式写字符串。
				define('TPL_ROOT', dirname($_SERVER['PHP_SELF']));
			}

			$static = TPL_ROOT;

			if (substr($static, 0 - 1) != '/') {
				$static .= '/';
			}

			$static .= 'view/' . $view_dir . '/';
			self::$instance->assign('STATIC', $static);
			self::$instance->assign('role', getRoles());
			self::$instance->left_delimiter = '{{';
			self::$instance->right_delimiter = '}}';

			$theme_css_file = APPLICATON_ROOT . '/view/' . $view_dir . '/common/ep-theme.css';
			if (file_exists($theme_css_file)) {
				// 以静态资源 + mtime 版本号输出，交给浏览器/CDN 缓存：
				// 之前把整份 CSS 内联进每个页面（约 50KB/请求），既无法缓存也拖慢首屏。
				$theme_ver = @filemtime($theme_css_file);
				self::$instance->assign('ep_theme_url', $static . 'common/ep-theme.css' . ($theme_ver ? '?v=' . $theme_ver : ''));
				self::$instance->assign('ep_theme_css', '');
			}
		}

		return self::$instance;
	}
}

?>