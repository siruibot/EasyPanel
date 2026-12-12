# mysql/Dockerfile
# MySQL 8 容器，与 引擎核心 + NextPanel 配合。
# 关键点：NextPanel 使用的旧版 PHP mysql 驱动不支持 caching_sha2_password，
# 因此 root 与专用用户统一改为 mysql_native_password（见 init/01-init.sh）。
# 固定 8.4 LTS 系列线：与 kangle 内置的 MySQL 8.4.10 客户端及面板备份参数
# （mysqldump --master-data/--source-data）保持同系列——8.4 客户端连 8.0 服务器
# 会在取 binlog 坐标时执行 SHOW BINARY LOG STATUS（8.0 不认识）导致备份失败
# （MySQL 官方 bug #115752：客户端须与服务器同系列，不保证向后兼容）。
# 注意：8.4 默认禁用 mysql_native_password，必须由 compose 以 --mysql-native-password=ON
# 显式启用，NextPanel 旧驱动才能连接（见 docker-compose.yml 与 init/01-init.sh）。
FROM mysql:8.4

# 初始化脚本：在首次建库后执行，按 MYSQL_ROOT_PASSWORD 设置 native 密码并建专用用户。
COPY init/01-init.sh /docker-entrypoint-initdb.d/01-init.sh
RUN chmod +x /docker-entrypoint-initdb.d/01-init.sh

EXPOSE 3306
