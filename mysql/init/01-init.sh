#!/bin/bash
# mysql/init/01-init.sh
# 由 mysql 官方镜像在首次初始化后执行（docker-entrypoint-initdb.d）。
# 目标：初始化 root 与 NextPanel 专用用户（easypanel），认证插件沿用服务器
#       默认（MySQL 8.4 = caching_sha2_password）。mysql_native_password 自 8.4
#       起默认关闭、9.x 移除，面板 PHP 7.4 的 mysqlnd 支持 caching_sha2 完整握手。
set -e

# 官方镜像没有该变量时本就不会进入初始化阶段；这里显式失败，避免回落到
# 弱口令 'kangle' 悄悄把 root 设成可猜测密码（自定义编排场景）。
if [ -z "${MYSQL_ROOT_PASSWORD:-}" ]; then
  echo "[init] MYSQL_ROOT_PASSWORD 未设置，拒绝以弱口令初始化 root" >&2
  exit 1
fi
PASS="$MYSQL_ROOT_PASSWORD"
# SQL 字符串转义：先处理反斜杠（MySQL 字面量里 \ 有转义语义），再把单引号翻倍
PASS_SQL="${PASS//\\/\\\\}"
PASS_SQL="${PASS_SQL//"'"/"''"}"

MYSQL_PWD="$PASS" mysql -u root <<SQL
-- root 本地与远程均按服务器默认插件（8.4 = caching_sha2_password）
CREATE USER IF NOT EXISTS 'root'@'%' IDENTIFIED BY '${PASS_SQL}';
GRANT ALL PRIVILEGES ON *.* TO 'root'@'%' WITH GRANT OPTION;
ALTER USER 'root'@'localhost' IDENTIFIED BY '${PASS_SQL}';
ALTER USER 'root'@'%' IDENTIFIED BY '${PASS_SQL}';

-- NextPanel 专用库与用户（默认插件，允许从 compose 网络任意主机连接）
CREATE DATABASE IF NOT EXISTS easypanel DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS 'easypanel'@'%' IDENTIFIED BY '${PASS_SQL}';
GRANT ALL PRIVILEGES ON *.* TO 'easypanel'@'%' WITH GRANT OPTION;

FLUSH PRIVILEGES;
SQL

echo "[init] mysql default auth plugin + easypanel user ready"
