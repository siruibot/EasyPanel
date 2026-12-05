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

			// 主题只保留一份：webftp/style/ep-theme.css。
			// admin / vhost 共用，避免两份 58KB CSS 漂移；自定义视图仍可放
			// view/<dir>/common/ep-theme.css 覆盖。
			$shared_theme = dirname(APPLICATON_ROOT) . '/style/ep-theme.css';
			$local_theme = APPLICATON_ROOT . '/view/' . $view_dir . '/common/ep-theme.css';
			$theme_url = '';

			if (file_exists($shared_theme)) {
				$theme_ver = @filemtime($shared_theme);
				$theme_base = dirname(TPL_ROOT);
				if ($theme_base === '/' || $theme_base === '\\' || $theme_base === '.') {
					$theme_base = '';
				}
				$theme_url = rtrim($theme_base, '/') . '/style/ep-theme.css' . ($theme_ver ? '?v=' . $theme_ver : '');
			}
			else if (file_exists($local_theme)) {
				$theme_ver = @filemtime($local_theme);
				$theme_url = $static . 'common/ep-theme.css' . ($theme_ver ? '?v=' . $theme_ver : '');
			}

			if ($theme_url) {
				// 以静态资源 + mtime 版本号输出，交给浏览器/CDN 缓存：
				// 之前把整份 CSS 内联进每个页面（约 50KB/请求），既无法缓存也拖慢首屏。
				self::$instance->assign('ep_theme_url', $theme_url);
			}

			// 静态资源统一版本号：只取会被模板直接引用的少量文件，避免每请求全目录扫描。
			// Kangle 对 css/js 设置 1 年 max-age，没有版本号时升级后浏览器会长期用旧文件。
			$asset_files = array(
				dirname(APPLICATON_ROOT) . '/style/jquery.js',
				dirname(APPLICATON_ROOT) . '/style/jq.cookie.js',
				dirname(APPLICATON_ROOT) . '/style/public.js',
				dirname(APPLICATON_ROOT) . '/style/lucide.min.js',
				dirname(APPLICATON_ROOT) . '/style/artdialog/artDialog.js',
				dirname(APPLICATON_ROOT) . '/style/artdialog/skins/twitter.css',
				dirname(APPLICATON_ROOT) . '/style/js/ep-chart.js',
				$shared_theme,
				APPLICATON_ROOT . '/view/' . $view_dir . '/common/csrf.js',
				APPLICATON_ROOT . '/view/' . $view_dir . '/common/reauth.js'
			);
			$asset_ver = 0;
			foreach ($asset_files as $asset_file) {
				if (file_exists($asset_file)) {
					$asset_ver = max($asset_ver, (int) @filemtime($asset_file));
				}
			}
			self::$instance->assign('ep_asset_ver', $asset_ver ? $asset_ver : '1');
		}

		return self::$instance;
	}
}

?>