#!/usr/bin/env bash
#
# lib/compose.sh — Compose 命令 / 编排文件 / 就绪探测的单一事实来源
#
# 提供：
#   - compose_detect / compose_require —— 统一 Docker Compose（plugin 优先，v1 回退）
#   - compose_available / docker_ready —— 安装前可用的 Compose / Docker 判定
#   - compose_mode_args              —— 按 full / cdn 模式生成 COMPOSE_ARGS 数组
#   - read_env_var                   —— 读取 .env 变量（去引号，绝不回显敏感值）
#   - wait_port                      —— 端口 HTTP 就绪等待
#
# 设计约束：
#   - 被 source，不直接执行任何副作用
#   - 兼容 bash 4.2（CentOS 7）
#   - 依赖 lib/common.sh 的日志函数（log/ok/warn/die）；未加载时调用方需自行定义
#
# shellcheck shell=bash

[[ -n "${_KANGLE_COMPOSE_LOADED:-}" ]] && return 0
_KANGLE_COMPOSE_LOADED=1

# ───────────────────────── Compose 命令检测 ─────────────────────────
# 设置全局 DC 数组（(docker compose) 或 (docker-compose)）。
# 返回值：0=找到可用 Compose；1=未找到
# 设计为数组而非字符串：避免 `$DC` 依赖 word splitting + glob 展开风险，
# 且让 shellcheck SC2086 清零。所有执行调用必须用 `"${DC[@]}"`。
compose_detect() {
  DC=()
  if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
    DC=(docker compose)
  elif command -v docker-compose >/dev/null 2>&1; then
    DC=(docker-compose)
  fi
  (( ${#DC[@]} > 0 ))
}

compose_require() {
  compose_detect && return 0
  die "未检测到可用的 Docker Engine 与 Compose 插件，请先安装并启动 Docker。"
}

# 仅判断 Compose 是否可用（不依赖 daemon，供安装前门禁使用）
compose_available() {
  command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1 && return 0
  command -v docker-compose >/dev/null 2>&1 && return 0
  return 1
}

# Docker daemon + Compose 均可用（兼容 docker-compose v1 的老系统）
docker_ready() {
  command -v docker >/dev/null 2>&1 \
    && docker info >/dev/null 2>&1 \
    && compose_available
}

# ───────────────────────── 编排文件解析 ─────────────────────────
# 根据安装模式（full / cdn）设置全局：
#   INSTALL_MODE    full | cdn
#   MAIN_COMPOSE    主编排文件名
#   COMPOSE_ARGS    (-f 主编排 [-f override]) 数组
#
# 依赖 lib/common.sh 的 mode_detect / mode_compose_file；缺失时回落 full，
# 与 common.sh 的「缺失回落 full」口径一致（避免 CDN 部署升级后丢失 MySQL）。
compose_mode_args() {
  local mode="full" main="docker-compose.yml"

  if declare -F mode_detect >/dev/null 2>&1; then
    mode="$(mode_detect)"
  fi
  if declare -F mode_compose_file >/dev/null 2>&1; then
    main="$(mode_compose_file)"
  fi

  # 编排文件缺失时：full 模式回落到全量主文件；但 cdn 模式绝不能回落——
  # 那会在「仅 CDN」部署里意外拉起 MySQL / php-fpm，而调用方仍按 cdn 跳过
  # MySQL 口令初始化，双口径错位。这里直接失败，提示仓库不完整。
  if [[ ! -f "$main" ]]; then
    if [[ "$mode" == "cdn" ]]; then
      die "缺少 CDN 模式编排文件 $main，仓库不完整；请先 git checkout -- $main 后重试"
    fi
    main="docker-compose.yml"
  fi

  INSTALL_MODE="$mode"
  MAIN_COMPOSE="$main"
  COMPOSE_ARGS=(-f "$main")

  # 额外 PHP 编排仅在非 CDN 模式纳入：CDN 模式无网站环境，
  # 加载 override 会意外拉起 php-fpm 容器。
  if [[ -f docker-compose.override.yml && "$mode" != "cdn" ]]; then
    COMPOSE_ARGS+=(-f docker-compose.override.yml)
  elif [[ -f docker-compose.override.yml ]]; then
    warn "CDN-only 模式：检测到 docker-compose.override.yml（额外 PHP 容器），本次不加载。"
  fi
}

# ───────────────────────── .env 读取 ─────────────────────────
# 统一委托 lib/common.sh 的 dotenv_get，避免两套解析在引号/CRLF 上分叉。
# 不打印任何日志，避免泄密。
read_env_var() {
  [[ -f .env ]] || return 1
  dotenv_get "$1" .env
}

# ───────────────────────── 端口就绪等待 ─────────────────────────
# $1=端口；$2=最大尝试次数（默认 60，每次间隔 2s）。
wait_port() {
  local port="$1" tries="${2:-60}" i
  # 无 curl 时退回 bash 内建 /dev/tcp：否则每个端口都空等满 120 秒后判失败，
  # upgrade.sh 会因此触发不必要的回滚（主机上 curl 被精简掉并不罕见）。
  if ! command -v curl >/dev/null 2>&1; then
    for ((i = 1; i <= tries; i++)); do
      if (exec 3<>"/dev/tcp/127.0.0.1/${port}") 2>/dev/null; then
        return 0
      fi
      sleep 2
    done
    return 1
  fi
  for ((i = 1; i <= tries; i++)); do
    if curl -s -o /dev/null -m 2 "http://localhost:${port}/"; then
      return 0
    fi
    sleep 2
  done
  return 1
}

# ───────────────────────── 容器健康等待 ─────────────────────────
# $1=容器名；$2=最大尝试次数（默认 45，每次间隔 2s）。
# 返回：0=healthy；1=unhealthy/超时；2=容器无 healthcheck 或不存在（调用方回退 wait_port）。
wait_healthy() {
  local name="$1" tries="${2:-45}" i status
  command -v docker >/dev/null 2>&1 || return 2
  for ((i = 1; i <= tries; i++)); do
    status="$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' "$name" 2>/dev/null || echo missing)"
    case "$status" in
      healthy) return 0 ;;
      unhealthy) return 1 ;;
      none | missing) return 2 ;;
    esac
    sleep 2
  done
  return 1
}
