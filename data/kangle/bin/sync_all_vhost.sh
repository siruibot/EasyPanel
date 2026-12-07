#!/bin/sh
# 同步所有虚拟主机到 kangle（兼容仅安装 php74 的容器）
PHP_BIN="/usr/bin/php74"
[ -x "$PHP_BIN" ] || PHP_BIN="/usr/bin/php"
INI="/vhs/kangle/ext/tpl_php74/php-templete.ini"

# 自定义构建可能没有 tpl_php74 的 ini：硬传不存在的 -c 路径会让 php 直接失败，
# 证书续期后的重载步骤随之报错。存在才传，否则用运行时默认配置。
if [ -f "$INI" ]; then
    exec "$PHP_BIN" -c "$INI" -f /vhs/kangle/nodewww/webftp/framework/shell.php sync_all_vhost
fi

exec "$PHP_BIN" -f /vhs/kangle/nodewww/webftp/framework/shell.php sync_all_vhost
