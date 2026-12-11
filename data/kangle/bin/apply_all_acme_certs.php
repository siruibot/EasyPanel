<?php
/**
 * acme.sh 证书自动部署脚本
 *
 * 遍历 /root/.acme.sh 下所有证书，把每个证书同步到绑定该域名的 vhost 站点目录，
 * 并更新 vhost 表的 certificate / certificate_key / port 字段，最后 reload kangle。
 *
 * 推荐通过 crond 每天调用一次：
 *   /vhs/kangle/bin/renew_ssl.sh
 */
if (php_sapi_name() !== 'cli') {
    exit('CLI only');
}

define('SYS_ROOT', '/vhs/kangle/nodewww/webftp/framework');
require_once SYS_ROOT . '/runtime.php';

$acmeHome = '/root/.acme.sh';
$changed = false;
/* 部署失败会写入这里，脚本结束前统一通知；同一错误 24 小时内只发一次，
 * 避免每日 cron 反复刷屏。 */
$notify_failures = array();

/**
 * 发送证书部署失败通知（按消息内容去重 24 小时）。
 * 状态文件存放在 safe_dir（/vhs/kangle/etc），随面板数据持久化。
 */
function cert_notify_failures($failures)
{
    if (empty($failures) || !is_array($failures)) {
        return;
    }

    $base = isset($GLOBALS['safe_dir']) ? rtrim($GLOBALS['safe_dir'], '/\\') : '';
    if ($base === '') {
        return;
    }

    $state_file = $base . '/cert_notify_state.json';
    $state = array();

    if (is_file($state_file)) {
        $raw = @file_get_contents($state_file);
        $tmp = json_decode((string) $raw, true);
        if (is_array($tmp)) {
            $state = $tmp;
        }
    }

    $now = time();
    $fresh = array();

    foreach ($failures as $msg) {
        $msg = (string) $msg;
        $key = md5($msg);
        $last = isset($state[$key]) ? intval($state[$key]) : 0;

        if ($last > 0 && $now - $last >= 86400) {
            unset($state[$key]);
            $last = 0;
        }

        if ($last === 0) {
            $fresh[$key] = $msg;
        }
    }

    if (empty($fresh)) {
        return;
    }

    $ret = apicall('notify', 'send', array('证书续期部署失败', implode("\n", $fresh)));
    $sent = is_array($ret) && !empty($ret['success']);

    /* 发送成功才记时间：渠道暂时不可用时下一次 cron 仍会重试；
     * 未配置渠道时也保持每次尝试，开销仅为查询渠道表。 */
    if ($sent) {
        foreach ($fresh as $key => $msg) {
            $state[$key] = $now;
        }

        // 顺手清理 7 天前的旧状态，避免文件无限增长。
        foreach ($state as $key => $ts) {
            if ($now - intval($ts) > 7 * 86400) {
                unset($state[$key]);
            }
        }

        @file_put_contents($state_file, json_encode($state), LOCK_EX);
        @chmod($state_file, 0600);
    }
}

if (!is_dir($acmeHome)) {
    echo "[apply_all_acme_certs] acme.sh home not found: {$acmeHome}\n";
    exit(0);
}

$dh = opendir($acmeHome);
if (!$dh) {
    echo "[apply_all_acme_certs] cannot open acme home\n";
    exit(1);
}

function getDomainFromConf($confFile)
{
    $conf = @parse_ini_file($confFile);
    if (!empty($conf['Le_Domain'])) {
        return $conf['Le_Domain'];
    }
    return basename(dirname($confFile));
}

function findVhostByDomain($domain)
{
    $domain = strtolower(trim($domain));
    $vhosts = daocall('vhost', 'listVhostNotcdn', array());
    if (empty($vhosts) || !is_array($vhosts)) {
        return null;
    }
    foreach ($vhosts as $v) {
        $domains = daocall('vhostinfo', 'getDomain', array($v['name']));
        if (is_array($domains)) {
            foreach ($domains as $d) {
                if (strtolower($d['name']) === $domain) {
                    return $v;
                }
            }
        }
    }
    return null;
}

function ensureDocRoot($docRoot, $uid, $gid)
{
    $uid = intval($uid);
    $gid = intval($gid);
    if (!is_dir($docRoot)) {
        if (!@mkdir($docRoot, 0750, true)) {
            return false;
        }
    }
    @chown($docRoot, $uid);
    @chgrp($docRoot, $gid);
    return true;
}

while (($entry = readdir($dh)) !== false) {
    if ($entry === '.' || $entry === '..' || $entry === 'account.conf' || $entry === 'ca') {
        continue;
    }
    $domainDir = $acmeHome . '/' . $entry;
    if (!is_dir($domainDir)) {
        continue;
    }
    $confFile = $domainDir . '/' . $entry . '.conf';
    $crtFile  = $domainDir . '/fullchain.cer';
    $keyFile  = $domainDir . '/' . $entry . '.key';
    if (!file_exists($confFile) || !file_exists($crtFile) || !file_exists($keyFile)) {
        continue;
    }

    $domain = getDomainFromConf($confFile);
    $user = findVhostByDomain($domain);
    if (empty($user) || empty($user['doc_root'])) {
        echo "[apply_all_acme_certs] skip {$domain}: no matching vhost\n";
        continue;
    }

    $certificate = @file_get_contents($crtFile);
    $certificate_key = @file_get_contents($keyFile);
    if (!$certificate || !$certificate_key) {
        echo "[apply_all_acme_certs] skip {$domain}: cannot read cert/key\n";
        $notify_failures[] = "{$domain}: 无法读取 acme 证书/私钥文件";
        continue;
    }

    $docRoot = rtrim($user['doc_root'], '/');
    if (!ensureDocRoot($docRoot, $user['uid'], $user['gid'])) {
        echo "[apply_all_acme_certs] skip {$domain}: cannot ensure doc_root\n";
        $notify_failures[] = "{$domain}: 无法准备站点目录 {$docRoot}";
        continue;
    }

    $crt_target = $docRoot . '/ssl.crt';
    $key_target = $docRoot . '/ssl.key';

    // 先写临时文件再 rename：历史实现先 unlink 旧证书/私钥再写入，若写入失败
    // （磁盘满 / 目录只读），站点会立刻变成「证书没了 / 私钥没了」而 HTTPS 中断，
    // 且旧文件已不可恢复。临时文件写完整、权限设好后再原子替换。
    $crt_tmp = $crt_target . '.tmp.' . getmypid();
    $key_tmp = $key_target . '.tmp.' . getmypid();
    if (false === @file_put_contents($crt_tmp, $certificate)
        || false === @file_put_contents($key_tmp, $certificate_key)) {
        @unlink($crt_tmp);
        @unlink($key_tmp);
        echo "[apply_all_acme_certs] skip {$domain}: write temp cert/key failed\n";
        $notify_failures[] = "{$domain}: 写入证书临时文件失败（磁盘或权限）";
        continue;
    }

    @chown($crt_tmp, intval($user['uid']));
    @chgrp($crt_tmp, intval($user['gid']));
    @chown($key_tmp, intval($user['uid']));
    @chgrp($key_tmp, intval($user['gid']));
    /* 证书私钥落在站点根目录下，必须与面板侧部署（vhost.api::setSystemFile 的 0600）
     * 保持一致。此处若沿用 file_put_contents 的默认 0644（受 umask 影响），
     * 每日续期都会把私钥重新变成同机其它站点用户可读，属于权限回退。 */
    @chmod($crt_tmp, 0644);
    @chmod($key_tmp, 0600);

    // 成对切换：证书与私钥必须同时生效。逐个 rename 时若第二次失败（磁盘 / 权限），
    // 会留下「新私钥 + 旧证书」，TLS 握手直接失败直到下一次续期。先备份旧文件，
    // 全部替换成功才清理备份；任一步失败立即恢复原证书对。
    // 旧文件不存在（首次部署 / 文件被手工删除）时备份 rename 会失败，不能因此
    // 判定整次替换失败，否则首次签发永远部署不上证书。
    $crt_bak = $crt_target . '.bak.' . getmypid();
    $key_bak = $key_target . '.bak.' . getmypid();
    $have_crt = @rename($crt_target, $crt_bak);
    $have_key = @rename($key_target, $key_bak);
    $ok_crt = @rename($crt_tmp, $crt_target);
    $ok_key = @rename($key_tmp, $key_target);
    $swapped = $ok_crt && $ok_key;
    if ($swapped) {
        @unlink($crt_bak);
        @unlink($key_bak);
    } else {
        @unlink($crt_target);
        @unlink($key_target);
        @unlink($crt_tmp);
        @unlink($key_tmp);
        if ($have_crt) {
            @rename($crt_bak, $crt_target);
        }
        if ($have_key) {
            @rename($key_bak, $key_target);
        }
        echo "[apply_all_acme_certs] skip {$domain}: replace cert/key failed\n";
        $notify_failures[] = "{$domain}: 替换证书/私钥失败（已回滚旧证书）";
        continue;
    }

    $arr = array('certificate' => 'ssl.crt', 'certificate_key' => 'ssl.key');
    $port = isset($user['port']) ? trim($user['port']) : '';
    if ($port === '') {
        $arr['port'] = '80,443s';
    } else {
        // 按逗号分词：站点端口里若有普通 "443"（未带 s），直接追加 ",443s" 会生成
        // "80,443,443s" 两个 443 条目，kangle 可能绑定失败或只认明文监听。
        // 这里把已有的 443 原地升级为 443s，缺失时才追加。
        $parts = array_map('trim', explode(',', $port));
        $has443 = false;
        foreach ($parts as $i => $p) {
            if ($p === '443' || $p === '443s') {
                $parts[$i] = '443s';
                $has443 = true;
            }
        }
        if (!$has443) {
            $parts[] = '443s';
        }
        $arr['port'] = implode(',', $parts);
    }
    daocall('vhost', 'updateVhost', array($user['name'], $arr));

    echo "[apply_all_acme_certs] applied {$domain} -> {$user['name']}\n";
    $changed = true;
}
closedir($dh);

if ($changed) {
    echo "[apply_all_acme_certs] reloading kangle...\n";
    // 必须回读 sync_all_vhost 的结果：历史实现忽略返回值，reload 失败时脚本仍
    // 以 0 退出，cron 日志看起来一切正常，实际新证书没有加载、站点继续用旧证书。
    $reload_out = array();
    $reload_rc = 0;
    exec('/vhs/kangle/bin/sync_all_vhost.sh 2>&1', $reload_out, $reload_rc);
    if ($reload_rc !== 0) {
        echo "[apply_all_acme_certs] WARN: sync_all_vhost 失败(rc={$reload_rc})，证书已写入但 kangle 未重载：\n";
        echo implode("\n", array_slice($reload_out, -20)) . "\n";
        $notify_failures[] = 'kangle 重载失败（rc=' . $reload_rc . '）：新证书已写入但未生效';
        cert_notify_failures($notify_failures);
        exit(1);
    }
    echo "[apply_all_acme_certs] kangle reloaded\n";
} else {
    echo "[apply_all_acme_certs] no cert changed\n";
}

cert_notify_failures($notify_failures);
exit(0);
