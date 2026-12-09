#!/usr/bin/env bash
#
# cdn.sh — 宿主侧 CDN 运维入口
#
# 把容器内的 crontab/cdn_ctl.php 包装成一条命令，避免记忆容器路径：
#   ./cdn.sh status [--json]
#   ./cdn.sh nodes
#   ./cdn.sh sync [节点名]
#   ./cdn.sh purge https://example.com/a.js
#   ./cdn.sh health [节点名]
#   ./cdn.sh autosync [on|off|status]   每 10 分钟自动把主节点配置推送到辅节点
#   ./cdn.sh version
#
# 容器名 / PHP 路径可用环境变量覆盖：NEXPANEL_CONTAINER、KANGLE_PHP_BIN。
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT" || exit 1

LOG_TAG="cdn"
# shellcheck source=lib/common.sh
. "$ROOT/lib/common.sh"

CONTAINER="${NEXPANEL_CONTAINER:-${KANGLE_CONTAINER:-nextpanel}}"
PHP_BIN="${NEXPANEL_PHP_BIN:-${KANGLE_PHP_BIN:-}}"
CTL_SCRIPT="/vhs/kangle/nodewww/webftp/crontab/cdn_ctl.php"

usage() {
  cat <<'EOF'
用法: ./cdn.sh <status|nodes|sync|purge|health|autosync|version> [--json] [参数]

  status [--json]     主/辅节点状态、最近同步时间
  nodes  [--json]     列出辅节点
  sync [节点名]        全量同步；指定节点名则只同步该节点
  purge <url> [...]   清理各节点缓存
  health [节点名]      节点连通性探测
  autosync [on|off]   查看 / 开关自动同步（默认开启，每 10 分钟）
  version            面板版本与 CDN 节点标识

环境变量:
  NEXPANEL_CONTAINER   容器名（默认 nextpanel）
  KANGLE_PHP_BIN     容器内 PHP 可执行文件（默认自动探测 /usr/bin/php74）
EOF
}

case "${1:-}" in
  -h|--help|help)
    usage
    exit 0
    ;;
esac

need_cmd docker || die "未找到 docker 命令"
docker inspect "$CONTAINER" >/dev/null 2>&1 || die "容器 $CONTAINER 不存在，请先启动 NextPanel"

state="$(docker inspect --format '{{.State.Running}}' "$CONTAINER" 2>/dev/null || echo false)"
[[ "$state" == "true" ]] || die "容器 $CONTAINER 未运行"

# 镜像只有 /usr/bin/php74，固定写 php 会让所有子命令报 "executable file not found"
[[ -n "$PHP_BIN" ]] || PHP_BIN="$(container_php_bin "$CONTAINER")"

exec docker exec "$CONTAINER" "$PHP_BIN" "$CTL_SCRIPT" "$@"
