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

if [ -x "$ACME_BIN" ]; then
    "$ACME_BIN" --cron --home /root/.acme.sh >/dev/null 2>&1
else
    echo "[renew_ssl] acme.sh not found, skip renewal"
fi

if [ -f "$APPLY_SCRIPT" ] && [ -x "$PHP_BIN" ]; then
    "$PHP_BIN" "$APPLY_SCRIPT"
else
    echo "[renew_ssl] apply script or php runtime not found: $APPLY_SCRIPT"
fi
