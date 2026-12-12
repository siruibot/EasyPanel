# mysql/Dockerfile
# MySQL 8 容器，与 引擎核心 + NextPanel 配合。
# 关键点：认证插件统一使用服务器默认值（MySQL 8.4 = caching_sha2_password）。
# mysql_native_password 自 8.4 起弃用且默认关闭、9.x 移除，因此不再以
# --mysql-native-password=ON 开启它（见 init/01-init.sh、docker-compose.yml）；
# 面板运行时 PHP 7.4 使用 mysqlnd，可完成 caching_sha2 的完整握手。
# 固定 8.4 LTS 系列线：与 kangle 内置的 MySQL 8.4.10 客户端及面板备份参数
# （mysqldump --master-data/--source-data）保持同系列——8.4 客户端连 8.0 服务器
# 会在取 binlog 坐标时执行 SHOW BINARY LOG STATUS（8.0 不认识）导致备份失败
# （MySQL 官方 bug #115752：客户端须与服务器同系列，不保证向后兼容）。
# 认证插件：账号一律沿用服务器默认（8.4 = caching_sha2_password），不显式
# 指定 mysql_native_password，也不依赖已弃用的 --mysql-native-password 开关。
FROM mysql:8.4

# 初始化脚本：在首次建库后执行，按 MYSQL_ROOT_PASSWORD 设定口令并建专用用户
# （认证插件保持服务器默认）。
COPY init/01-init.sh /docker-entrypoint-initdb.d/01-init.sh
RUN chmod +x /docker-entrypoint-initdb.d/01-init.sh

EXPOSE 3306
