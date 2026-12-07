<?php
/**
 * 路径段安全解析（pathguard）
 *
 * 无外部依赖的纯函数库，专供 PHP 单元测试直接覆盖（tests/php/path_test.php）。
 * 全仓库所有「判断路径是否含穿越段 / 解析路径段」的逻辑统一收敛到这里，避免
 * 各接口各写一套 preg_split 而易遗漏、易回退到子串匹配的老 bug。
 *
 * 核心约定：只按整段精确匹配 '..'，..x / a..b / ... 等 Linux 合法目录名
 * 一律不视为穿越。
 */

/**
 * 把路径按 / 或 \ 拆成段，丢弃空段；遇到精确等于 '..' 的段弹出上一段。
 *
 * 与 splitdir() 行为一致：合法目录名 .../..x/a..b 不会被误判为回溯。
 *
 * @param string $path
 * @return array
 */
function path_segments($path)
{
	if (!is_string($path)) {
		return array();
	}

	$out = array();

	foreach (preg_split('/[\/\\\\]+/', $path) as $seg) {
		if ($seg === '') {
			continue;
		}

		if ($seg === '..') {
			array_pop($out);
			continue;
		}

		$out[] = $seg;
	}

	return $out;
}

/**
 * 路径是否包含会跳出基准目录的回溯段。
 *
 * 只按整段精确匹配 '..'：..x / a..b 返回 false。用于在拼接物理路径前快速
 * 拒绝穿越输入，比 path_segments() 更轻（不构造结果数组）。
 *
 * @param string $path
 * @return bool
 */
function path_has_traversal($path)
{
	if (!is_string($path)) {
		return false;
	}

	foreach (preg_split('/[\/\\\\]+/', $path) as $seg) {
		if ($seg === '..') {
			return true;
		}
	}

	return false;
}

/**
 * 站点内「子路径」是否可安全拼接（伪静态目录、域名绑定子目录、复制落点等）。
 *
 * 与 path_has_traversal() 的区别：这是面向「会拼进 doc_root 的相对片段」的
 * 组合校验，额外拒绝 NUL、反斜杠与绝对 URL（`scheme://`）。允许空串与首尾
 * 斜杠（`/`、`/wwwroot`、`wwwroot/` 都是历史合法写法），但仍按整段判定
 * `..`，不误伤 `a..b` / `..x` 这类合法目录名。
 *
 * 注意：本函数只做「词法层」收敛，不解析软链；最终读写前仍需结合
 * realpath / 逐段 is_link 校验（见 webftp 的 getphyfile）。
 *
 * @param mixed $path
 * @return bool
 */
function path_is_safe_subpath($path)
{
	if (!is_string($path)) {
		return false;
	}

	if (strpos($path, "\0") !== false) {
		return false;
	}

	// 统一要求 POSIX 风格分隔符：反斜杠在 Linux 是普通字符，在 Windows 是分隔符，
	// 放行会让同一字符串在不同平台指向不同层级。
	if (strpos($path, '\\') !== false) {
		return false;
	}

	// 子路径不应携带协议：`http://host/x` 拼进 doc_root 会得到无意义路径，
	// 也常用于绕过只查 `..` 的旧校验。
	if (strpos($path, '://') !== false) {
		return false;
	}

	return !path_has_traversal($path);
}
