<?php
/**
 * bin/geo_csv2ipdata.php —— MaxMind Country CSV → kangle <mark_geo> 文本库
 *
 * 背景：framework/api/geo.api.php 的提示历史指向 bin/geo_qqwry2ipdata.php，
 * 但仓库从未提供该转换器，用户即使拿到 qqwry.dat 也无法生成全量地区库，
 * 「一键屏蔽洲域 / 归属国」只能命中 etc/geo-ipdata.txt 里的 17 行种子网段。
 *
 * 这里改用 MaxMind GeoLite2-Country-CSV（免费、字段稳定、可直接下载）：
 *   GeoLite2-Country-Blocks-IPv4.csv
 *   GeoLite2-Country-Locations-zh-CN.csv
 *
 * 输出格式与 kangle mark_geo 文本库一致：
 *   *洲*国家
 *   起始IP-结束IP
 *   ...
 * 同一标签连续出现时只写一次标签行；IPv6 行忽略（内核文本库实测为 IPv4 范围）。
 * 生成后执行 kangle -r（或重启容器）生效。
 *
 * 用法：
 *   php bin/geo_csv2ipdata.php \
 *     --blocks=GeoLite2-Country-Blocks-IPv4.csv \
 *     --locations=GeoLite2-Country-Locations-zh-CN.csv \
 *     --output=data/kangle/etc/geo-ipdata.txt
 *
 * 退出码：0 成功；1 参数 / IO / 数据错误；2 用法错误。
 */

if (PHP_SAPI !== 'cli') {
	fwrite(STDERR, "geo_csv2ipdata.php 仅支持 CLI 运行\n");
	exit(2);
}

$opts = array('blocks' => '', 'locations' => '', 'output' => '');

foreach (array_slice($argv, 1) as $arg) {
	if ($arg === '-h' || $arg === '--help') {
		fwrite(STDOUT, "用法: php geo_csv2ipdata.php --blocks=IPv4.csv --locations=Locations.csv --output=geo-ipdata.txt\n");
		exit(0);
	}

	if (strpos($arg, '--') !== 0) {
		fwrite(STDERR, "未知参数: $arg\n");
		exit(2);
	}

	$kv = explode('=', substr($arg, 2), 2);

	if (count($kv) !== 2 || !isset($opts[$kv[0]])) {
		fwrite(STDERR, "未知参数: $arg\n");
		exit(2);
	}

	$opts[$kv[0]] = $kv[1];
}

foreach (array('blocks', 'locations', 'output') as $k) {
	if ($opts[$k] === '') {
		fwrite(STDERR, "缺少 --$k\n");
		exit(2);
	}

	if (!is_readable($opts[$k]) && $k !== 'output') {
		fwrite(STDERR, "无法读取 --$k: " . $opts[$k] . "\n");
		exit(1);
	}
}

/* 大洲代码 → 中文名（与 geo.api.php regionTree 的顶层键一致） */
$continents = array(
	'AS' => '亚洲', 'EU' => '欧洲', 'AF' => '非洲', 'NA' => '北美洲',
	'SA' => '南美洲', 'OC' => '大洋洲', 'AN' => '南极洲',
);

/* 少数国家/地区名称与 regionTree 不一致，做归一化（其余直接用 zh-CN 名称） */
$country_alias = array(
	'CN' => '中国大陆', 'HK' => '中国香港', 'TW' => '中国台湾', 'MO' => '中国澳门',
);

/**
 * 读取 locations CSV，返回 geoname_id → array(continent, country)
 * 优先 zh-CN / zh 行，缺失时回退英文行，保证不会因语言文件不全丢国家。
 */
function geo_load_locations($file, $continents, $alias)
{
	$fh = @fopen($file, 'rb');

	if (!$fh) {
		return false;
	}

	$header = fgetcsv($fh);
	if (!is_array($header)) {
		fclose($fh);
		return false;
	}
	$header = array_map('trim', $header);
	$idx = array_flip($header);
	$need = array('geoname_id', 'locale_code', 'continent_code', 'country_iso_code', 'country_name');

	foreach ($need as $n) {
		if (!isset($idx[$n])) {
			fwrite(STDERR, "locations 缺少列: $n\n");
			fclose($fh);
			return false;
		}
	}

	$rows = array();

	while (($row = fgetcsv($fh)) !== false) {
		if (count($row) < count($header)) {
			continue;
		}

		$id = trim($row[$idx['geoname_id']]);

		if ($id === '' || !ctype_digit($id)) {
			continue;
		}

		$locale = strtolower(trim($row[$idx['locale_code']]));
		$cid = strtoupper(trim($row[$idx['continent_code']]));
		$iso = strtoupper(trim($row[$idx['country_iso_code']]));
		$name = trim($row[$idx['country_name']]);
		$continent = isset($continents[$cid]) ? $continents[$cid] : $cid;

		if ($name === '') {
			$name = $iso;
		}

		if (isset($alias[$iso])) {
			$name = $alias[$iso];
		}

		$cand = array($continent, $name);

		// zh 优先，其次 en，最后任意行兜底
		if (!isset($rows[$id])) {
			$rows[$id] = $cand;
		}
		else if ($locale === 'zh-cn' || $locale === 'zh') {
			$rows[$id] = $cand;
		}
	}

	fclose($fh);
	return $rows;
}

/** CIDR → "start-end"（仅 IPv4）；非法返回 false */
function geo_cidr_range($cidr)
{
	$p = explode('/', trim($cidr), 2);

	if (count($p) !== 2 || filter_var($p[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
		return false;
	}

	// 前缀长度必须是纯数字：否则 "1.2.3.0/abc" 会被 intval 成 0，
	// 进而生成 0.0.0.0-255.255.255.255，把整段公网都划进某个国家。
	if (!ctype_digit($p[1])) {
		return false;
	}

	$bits = intval($p[1]);

	if ($bits < 0 || $bits > 32) {
		return false;
	}

	$long = ip2long($p[0]);

	if ($long === false) {
		return false;
	}

	$mask = $bits === 0 ? 0 : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
	$start = $long & $mask;
	$end = $start | (~$mask & 0xFFFFFFFF);

	return long2ip($start) . '-' . long2ip($end);
}

$locations = geo_load_locations($opts['locations'], $continents, $country_alias);

if ($locations === false) {
	exit(1);
}

$in = @fopen($opts['blocks'], 'rb');

if (!$in) {
	fwrite(STDERR, "无法读取 --blocks: " . $opts['blocks'] . "\n");
	exit(1);
}

$header = fgetcsv($in);

if (!is_array($header)) {
	fclose($in);
	fwrite(STDERR, "blocks CSV 为空\n");
	exit(1);
}

$header = array_map('trim', $header);
$bidx = array_flip($header);

if (!isset($bidx['network']) || !isset($bidx['geoname_id'])) {
	fclose($in);
	fwrite(STDERR, "blocks 缺少列: network / geoname_id\n");
	exit(1);
}

$tmp = $opts['output'] . '.tmp.' . getmypid();
$out = @fopen($tmp, 'wb');

if (!$out) {
	fclose($in);
	fwrite(STDERR, "无法写入临时文件: $tmp\n");
	exit(1);
}

$last_label = '';
$ranges = 0;
$skipped = 0;

while (($row = fgetcsv($in)) !== false) {
	if (count($row) <= max($bidx['network'], $bidx['geoname_id'])) {
		$skipped++;
		continue;
	}

	$range = geo_cidr_range($row[$bidx['network']]);
	$gid = trim($row[$bidx['geoname_id']]);

	if (isset($bidx['registered_country_geoname_id']) && ($gid === '' || !isset($locations[$gid]))) {
		$gid = trim($row[$bidx['registered_country_geoname_id']]);
	}

	if ($range === false || !ctype_digit($gid) || !isset($locations[$gid])) {
		$skipped++;
		continue;
	}

	$label = '*' . $locations[$gid][0] . '*' . $locations[$gid][1];

	if ($label !== $last_label) {
		fwrite($out, $label . "\n");
		$last_label = $label;
	}

	fwrite($out, $range . "\n");
	$ranges++;
}

fclose($in);
fclose($out);

if ($ranges === 0) {
	@unlink($tmp);
	fwrite(STDERR, "没有生成任何 IPv4 范围（检查 CSV 是否为 Blocks-IPv4 / 国家 ID 是否匹配）\n");
	exit(1);
}

@chmod($tmp, 0644);

if (!@rename($tmp, $opts['output'])) {
	@unlink($tmp);
	fwrite(STDERR, "替换输出文件失败: " . $opts['output'] . "\n");
	exit(1);
}

fwrite(STDERR, "已生成 " . $opts['output'] . "：$ranges 个 IPv4 范围，跳过 $skipped 行\n");
exit(0);
