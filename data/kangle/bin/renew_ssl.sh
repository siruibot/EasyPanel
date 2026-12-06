#!/bin/sh
# renew_ssl.sh —— 每天由 crond 调用一次
# 1. 让 acme.sh 检查并续签即将到期的证书
# 2. 把 /root/.acme.sh 下所有证书同步到对应 vhost，并 reload kangle

export HOME=/root
ACME_BIN=/root/.acme.sh/acme.sh
APPLY_SCRIPT=/vhs/kangle/bin/apply_all_acme_certs.php
# 镜像只提供 /usr/bin/php74；自定义构建可能是 /usr/bin/php。
# 写死其一会让证书续期后的部署步骤静默失败（证书已续但站点未更新）。
PHP_BIN=/usr/bin/php74
[ -x "$PHP_BIN" ] || PHP_BIN=/usr/bin/php

acme_rc=0
if [ -x "$ACME_BIN" ]; then
    # acme.sh 的输出必须留痕：续期失败（DNS 校验失败 / CA 限流 / 网络）时
    # 历史实现直接丢进 /dev/null，证书到期前没有任何告警可查。正常时只丢弃，
    # 失败时把尾部输出打到 cron 日志（本脚本的 stdout 已被 cron 重定向）。
    _acme_out="$(mktemp /tmp/renew_ssl.XXXXXX 2>/dev/null || echo /tmp/renew_ssl.$$.log)"
    if ! "$ACME_BIN" --cron --home /root/.acme.sh >"$_acme_out" 2>&1; then
        # 仅打印 WARN 不够：脚本随后仍以 apply 脚本的 0 退出，cron 侧看不到失败，
        # 证书会在无人察觉的情况下过期。记下失败，最终以非 0 退出。
        acme_rc=1
        echo "[renew_ssl] WARN: acme.sh --cron 失败，输出尾部如下："
        tail -n 50 "$_acme_out" 2>/dev/null
    fi
    rm -f "$_acme_out" 2>/dev/null || true
else
    echo "[renew_ssl] acme.sh not found, skip renewal"
fi

apply_rc=0
if [ -f "$APPLY_SCRIPT" ] && [ -x "$PHP_BIN" ]; then
    "$PHP_BIN" "$APPLY_SCRIPT" || apply_rc=$?
else
    # 证书已生成却无法部署到站点，同样属于失败（否则新证书永远不生效）。
    echo "[renew_ssl] apply script or php runtime not found: $APPLY_SCRIPT"
    apply_rc=1
fi

if [ "$acme_rc" -ne 0 ] || [ "$apply_rc" -ne 0 ]; then
    exit 1
fi
exit 0
