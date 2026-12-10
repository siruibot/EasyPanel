#!/usr/bin/env bash
#
# lib/mysql.sh — MySQL 口令幂等处理（带持久化数据的重装场景）
#
# 背景：./data/mysql 已存在时，MySQL 只在首次初始化设置 root 口令；而 .env
# 里的 MYSQL_ROOT_PASSWORD 是本次安装新生成的，两者可能脱节，表现为
# phpMyAdmin / easypanel 连库失败（Access denied）。
#
# 处理：能连上则直接通过；连不上则用 --init-file 临时实例重置
# root@localhost / root@% / easypanel@% 口令，再恢复常驻容器。
#
# 设计约束：
#   - 口令经 stdin + MYSQL_PWD 传入，不进入 argv / ps
#   - 重置 SQL 落盘权限 0600，用完即删
#   - 兼容 bash 4.2；依赖 lib/common.sh 与 lib/compose.sh 的日志 / $DC
#
# shellcheck shell=bash

[[ -n "${_KANGLE_MYSQL_LOADED:-}" ]] && return 0
_KANGLE_MYSQL_LOADED=1

# MySQL 单引号字符串转义（用于 --init-file 中的 SQL 字面量）
sql_escape() {
  local s="${1:-}"
  s="${s//\\/\\\\}"
  s="${s//\'/\'\'}"
  printf '%s' "$s"
}

# 以 stdin 传口令探测连接；$1=口令 [$2=容器名]
mysql_probe() {
  local pass="$1" container="${2:-mysql8}"
  [[ -n "$pass" ]] || return 1
  printf '%s' "$pass" | docker exec -i "$container" sh -c '
    pw="$(cat)"
    MYSQL_PWD="$pw" mysql -uroot -N -B -e "SELECT 1" >/dev/null 2>&1
  ' 2>/dev/null
}

# 恢复常驻 mysql 容器（重置流程失败时的兜底）。
# 重置会把常驻容器先停掉；任何失败路径若不恢复，数据库会一直停机，
# 面板 / 站点随之整体不可用——后果比「口令不一致」严重得多。
mysql_resume_resident() {
  "${DC[@]+"${DC[@]}"}" "${COMPOSE_ARGS[@]+"${COMPOSE_ARGS[@]}"}" up -d mysql >/dev/null 2>&1 \
    || docker start mysql8 >/dev/null 2>&1 || true
  # 回读真实状态：调用方会根据返回值决定是否宣称「已恢复常驻容器」。
  # 数据目录被占用 / 镜像缺失时 up -d 与 docker start 都可能返回非 0，
  # 只看命令退出码会让数据库一直停机却报「已恢复」。
  local i st
  for i in 1 2 3 4 5; do
    st="$(docker inspect --format '{{.State.Running}}' mysql8 2>/dev/null || echo false)"
    [[ "$st" == "true" ]] && return 0
    sleep 1
  done
  warn "常驻 MySQL 容器未能恢复运行，请手动执行: ${DC[*]:-} ${COMPOSE_ARGS[*]:-} up -d mysql"
  return 1
}

# 幂等确保 MySQL root 口令与 .env 一致。
# 依赖全局 MYSQL_PASS / DC / PROJECT_DIR；返回 0=一致或已重置，1=失败。
mysql_ensure_root_password() {
  local pass="${MYSQL_PASS:-}"
  [[ -n "$pass" ]] || { log "MYSQL_PASS 为空，跳过 MySQL 口令幂等处理"; return 0; }

  log "校验 MySQL root 口令与 .env 是否一致..."
  local i
  for i in $(seq 1 60); do
    if mysql_probe "$pass" mysql8; then
      ok "MySQL root 口令与 .env 一致"
      return 0
    fi
    sleep 2
  done

  warn "MySQL root 口令与 .env 不一致，将以 .env 口令重置（临时 --init-file 实例）..."

  # 停止常驻 mysql8，避免与临时实例争用同一数据目录
  # compose 服务名是 mysql（container_name=mysql8），两者都兜底一次。
  "${DC[@]+"${DC[@]}"}" "${COMPOSE_ARGS[@]+"${COMPOSE_ARGS[@]}"}" stop mysql >/dev/null 2>&1 \
    || docker stop mysql8 >/dev/null 2>&1 || true
  docker rm -f mysql_reset_tmp >/dev/null 2>&1 || true

  local reset_sql esc reset_dir reset_image
  reset_dir="$(mktemp -d "$PROJECT_DIR/data/.mysql-reset.XXXXXX" 2>/dev/null)" \
    || { warn "无法创建临时重置目录"; mysql_resume_resident; return 1; }
  reset_sql="$reset_dir/reset.sql"
  # mysqld 以镜像内的 mysql 用户运行（官方 entrypoint 会 gosu），0600 的 root 文件
  # 它读不到 → --init-file 被拒绝、重置必然失败。目录 711（可进入、不可列目录）、
  # 文件 644：容器内 mysql 用户可读，同机普通用户又无法枚举到随机文件名。
  chmod 711 "$reset_dir" 2>/dev/null || true
  esc="$(sql_escape "$pass")"
  # 写失败（磁盘满/权限）时脚本处于 set -e，若不拦截会直接退出，
  # 而此时常驻 mysql8 已被 stop —— 数据库会一直停机。必须清理并拉回常驻容器。
  if ! cat >"$reset_sql" <<SQL
ALTER USER 'root'@'localhost' IDENTIFIED WITH mysql_native_password BY '$esc';
CREATE USER IF NOT EXISTS 'root'@'%' IDENTIFIED WITH mysql_native_password BY '$esc';
GRANT ALL PRIVILEGES ON *.* TO 'root'@'%' WITH GRANT OPTION;
ALTER USER 'root'@'%' IDENTIFIED WITH mysql_native_password BY '$esc';
CREATE DATABASE IF NOT EXISTS easypanel DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS 'easypanel'@'%' IDENTIFIED WITH mysql_native_password BY '$esc';
ALTER USER 'easypanel'@'%' IDENTIFIED WITH mysql_native_password BY '$esc';
GRANT ALL PRIVILEGES ON *.* TO 'easypanel'@'%' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL
  then
    rm -rf "$reset_dir" 2>/dev/null || true
    warn "无法写入重置 SQL（磁盘空间不足或权限异常），已中止口令重置"
    mysql_resume_resident
    return 1
  fi
  chmod 644 "$reset_sql" 2>/dev/null || true

  # 重置实例必须复用本项目编排里的 MySQL 镜像：本仓库 mysql 服务是本地构建的
  # <项目>-mysql（FROM mysql:8.4）。硬编码 mysql:8 在离线 / 精简主机上并不存在，
  # docker run 直接失败，口令永远无法重置。
  reset_image="$("${DC[@]+"${DC[@]}"}" "${COMPOSE_ARGS[@]+"${COMPOSE_ARGS[@]}"}" config --images 2>/dev/null | grep -m1 'mysql' || true)"
  [[ -n "$reset_image" ]] || reset_image="mysql:8.4"

  # 与 compose 一致：镜像为 mysql:8.4，默认禁用 native 插件，重置实例同样需
  # --mysql-native-password=ON 才能加载，否则重置 SQL 里的 ALTER USER ... WITH
  # mysql_native_password 会因插件未加载而失败。
  docker run --rm -d --name mysql_reset_tmp \
    -v "$PROJECT_DIR/data/mysql:/var/lib/mysql" \
    -v "$reset_sql:/reset.sql:ro" \
    "$reset_image" mysqld --mysql-native-password=ON --init-file=/reset.sql >/dev/null 2>&1 || true

  # 镜像缺失 / 数据目录被占用时 docker run 会立即失败；不提前退出会白等 80 秒，
  # 期间数据库一直停机。这里先探测临时容器是否真的创建成功，失败立刻恢复常驻容器。
  if ! docker inspect mysql_reset_tmp >/dev/null 2>&1; then
    docker rm -f mysql_reset_tmp >/dev/null 2>&1 || true
    rm -rf "$reset_dir" 2>/dev/null || true
    if mysql_resume_resident; then
      warn "临时 MySQL 实例启动失败（镜像缺失或数据目录被占用），已恢复常驻容器"
    else
      warn "临时 MySQL 实例启动失败（镜像缺失或数据目录被占用），且常驻容器未能恢复，数据库当前不可用"
    fi
    return 1
  fi

  local reset_ok=0
  for i in $(seq 1 40); do
    if mysql_probe "$pass" mysql_reset_tmp; then reset_ok=1; break; fi
    sleep 2
  done
  docker stop mysql_reset_tmp >/dev/null 2>&1 || true
  docker rm -f mysql_reset_tmp >/dev/null 2>&1 || true
  rm -rf "$reset_dir" 2>/dev/null || true

  if [[ "$reset_ok" -ne 1 ]]; then
    warn "MySQL 口令重置失败，请手动检查 ./data/mysql"
    # 常驻容器仍处于 stop 状态，先拉起来保证服务可用；口令问题留给人工处理。
    mysql_resume_resident
    return 1
  fi

  # 按 compose 定义重启常驻 mysql8（mysql:8.4 需 --mysql-native-password=ON 启用 native 插件）
  # 启动失败时不能继续等 120 秒再报「口令仍无法连接」：那是误导，
  # 实际是容器没起来，排查方向完全不同。
  if ! mysql_resume_resident; then
    warn "口令已重置，但常驻 MySQL 容器未能启动，数据库当前不可用"
    return 1
  fi
  for i in $(seq 1 60); do
    if mysql_probe "$pass" mysql8; then
      ok "MySQL root 口令已重置为 .env 口令"
      return 0
    fi
    sleep 2
  done
  warn "MySQL 口令重置后仍无法连接（请手动检查 ./data/mysql）"
  return 1
}
