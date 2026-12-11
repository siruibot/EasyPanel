<?php
/**
 * 静态资源版本号计算。
 *
 * 面板站点对所有 css/js 设置了 1 年 max-age（见 kangle etc/config.xml 的
 * mark_cache_control）。模板里的资源地址若不带版本号，升级后浏览器会继续
 * 使用缓存里的旧脚本，表现为「代码已修复、页面行为仍旧」。
 *
 * 因此把「可能被模板引用的资源目录」整体纳入版本号：目录中的
 * .js / .css 取最大 mtime，任文件更新都会让所有资源地址换新，
 * 无需在每次新增脚本时同步维护白名单。
 */
function ep_asset_version(array $dirs, array $files = array())
{
	$ver = 0;

	foreach ($files as $file) {
		if (!is_string($file) || $file === '' || !is_file($file)) {
			continue;
		}

		$mtime = @filemtime($file);

		if ($mtime !== false && (int) $mtime > $ver) {
			$ver = (int) $mtime;
		}
	}

	foreach ($dirs as $dir) {
		if (!is_string($dir) || $dir === '' || !is_dir($dir)) {
			continue;
		}

		$entries = @scandir($dir);

		if (!is_array($entries)) {
			continue;
		}

		foreach ($entries as $name) {
			if ($name === '.' || $name === '..' || !preg_match('/\.(js|css)$/i', $name)) {
				continue;
			}

			$path = $dir . '/' . $name;

			// 同名目录（如 x.js/）也会命中扩展名规则，filemtime 对目录同样
			// 返回时间戳；不排除会让「新建资源目录」意外改变全局版本号。
			if (!is_file($path)) {
				continue;
			}

			$mtime = @filemtime($path);

			if ($mtime !== false && (int) $mtime > $ver) {
				$ver = (int) $mtime;
			}
		}
	}

	return $ver;
}

?>
