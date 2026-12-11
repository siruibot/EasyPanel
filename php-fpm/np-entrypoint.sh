#!/bin/sh
# NextPanel 额外 PHP-FPM 容器入口。
#
# 官方 php:*-fpm 入口（/usr/local/bin/docker-php-entrypoint）只负责把以 "-"
# 开头的参数补成 php 命令，然后 `exec "$@"`；它不会执行 /docker-entrypoint.d。
# 因此必须在这里显式 source 加固配置生成器，再转交官方入口。
#
# 生成器以「被 source」方式编写（不能 exit / 不能改 set -e），
# 这里在任何 exec 之前执行；生成失败不应静默继续：配置写不进去时，
# 误以为隔离已开启比容器起不来更危险。
set -e

# shellcheck source=90-np-opt.sh
. /usr/local/bin/np-opt.sh

exec /usr/local/bin/docker-php-entrypoint "$@"
