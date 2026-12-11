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
 * 只有在容器环境变量 NP_PHP_BASEDIR_ISOLATE 显式为假（0/false/no/off）时才跳过；
 * 默认开启（与内置 php74 站点长期生效的 open_basedir 对齐）。若站点依赖 include
 * 站点根之外的共享文件，请在 .env 设 0 关闭后再重建容器。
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

	/* 站点根 = /home/ftp/<首字母>/<站点名>（vhostProduct::getDocRoot 规则），
	 * 与内置 php74 强制的 doc_root:/tmp 完全一致；不依赖 subdir 是否叫 wwwroot。 */
	if (preg_match('#^(/home/ftp/[^/]+/[^/]+)(/|$)#', $root, $m)) {
		return $m[1];
	}

	/* 非默认前缀时退回：去掉默认子目录 wwwroot 后即为站点根。 */
	$suffix = '/wwwroot';

	if (strlen($root) > strlen($suffix) && substr($root, -strlen($suffix)) === $suffix) {
		$root = substr($root, 0, -strlen($suffix));
	}

	/* 退化到 FTP 根或仅一级目录时不做限制：避免把整个宿主站点目录当成单站点放行。 */
	if ($root === '' || preg_match('#^/home/ftp(/[^/]+)?$#', $root)) {
		return '';
	}

	return ($root[0] === '/') ? $root : '';
}

$np_flag = getenv('NP_PHP_BASEDIR_ISOLATE');
$np_disabled = ($np_flag !== false && in_array(strtolower(trim($np_flag)), array('0', 'false', 'no', 'off'), true));

if (PHP_SAPI === 'fpm-fcgi' || PHP_SAPI === 'cgi-fcgi') {
	if (!$np_disabled && (string) ini_get('open_basedir') === '') {
		$site = np_isolate_site_root(isset($_SERVER['DOCUMENT_ROOT']) ? $_SERVER['DOCUMENT_ROOT'] : '');

		if ($site !== '') {
			@ini_set('open_basedir', $site . ':/tmp');
		}
	}
}
