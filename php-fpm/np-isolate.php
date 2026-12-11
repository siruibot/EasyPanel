<?php
/**
 * NP-08（可选，默认关闭）：独立 phpXX-fpm 容器的请求级 open_basedir 收紧。
 *
 * 背景：kangle 的 per-site ini（/vhs/kangle/phpini/php-<vhost>.ini）依赖
 * cmd: 模式下的 pre_event + PHPRC，仅对主容器内置 php74 生效；add_php.sh 注册的
 * 远程 <server> 模式没有等价通道，因此 phpXX 站点之间可互相读写 /home/ftp，
 * 也可读取同容器共享 /tmp 下其它站点的 session 文件（同为 www-data）。
 *
 * 机制：本文件经 auto_prepend_file 在每个请求最前面执行，用 FastCGI 传入的
 * DOCUMENT_ROOT 推导站点根，ini_set('open_basedir', "<站点根>:/tmp") 收紧。
 * PHP 允许运行时收紧 open_basedir，放宽会被拒绝（已实测）。
 *
 * 只有在容器环境变量 NP_PHP_BASEDIR_ISOLATE=1 时才由 90-np-opt.sh 挂上
 * auto_prepend_file；默认关闭，开启前请确认站点不依赖站点根之外的共享文件。
 */

/**
 * 从 DOCUMENT_ROOT 推导站点根。
 * 默认托管目录为 <doc_root>/wwwroot（见 cert.ctl 的 doc_root + subdir 约定），
 * 这里向上还原一级站点根，与内置 php74 的 doc_root:/tmp 口径一致；
 * 异常输入一律返回空串（不启用，宁可保持原状也不设错路径导致整站 500）。
 */
function np_isolate_site_root($docRoot)
{
	$doc = trim((string) $docRoot);

	if ($doc === '' || $doc[0] !== '/') {
		return '';
	}

	// 控制字符 / 换行 / 冒号（ini 多值分隔符）与路径穿越一律拒绝
	if (strpos($doc, "\0") !== false || preg_match('/[\x00-\x1F\x7F:]/', $doc)) {
		return '';
	}

	if (preg_match('#(^|/)\.\.(/|$)#', $doc)) {
		return '';
	}

	$root = rtrim($doc, '/');

	if ($root === '') {
		return '';
	}

	$suffix = '/wwwroot';

	if (strlen($root) > strlen($suffix) && substr($root, -strlen($suffix)) === $suffix) {
		$root = substr($root, 0, -strlen($suffix));
	}

	return ($root !== '' && $root[0] === '/') ? $root : '';
}

if (PHP_SAPI === 'fpm-fcgi' || PHP_SAPI === 'cgi-fcgi') {
	$enabled = getenv('NP_PHP_BASEDIR_ISOLATE');

	if (($enabled === '1' || $enabled === 'true') && (string) ini_get('open_basedir') === '') {
		$site = np_isolate_site_root(isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '');

		if ($site !== '') {
			@ini_set('open_basedir', $site . ':/tmp');
		}
	}
}
