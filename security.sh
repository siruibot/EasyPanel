#!/usr/bin/env bash
#
# security.sh — 服务器安全一键配置 / BBR 自动优化（宿主侧）
#
# 用法：
#   ./security.sh                     只读体检（安全基线 / BBR / fail2ban / SSH 风险）
#   ./security.sh --check [--json]    同上；--json 供监控/编排使用
#   ./security.sh --apply             一键：网络安全基线 + BBR 自动优化 + fail2ban
#   ./security.sh --apply --firewall  额外用系统已有 ufw / firewalld 放行面板端口
#   ./security.sh --apply --no-fail2ban
#   ./security.sh --apply --strict    强制启用严格基线（生产部署默认自动启用）
#   ./security.sh --apply --no-strict 即使检测为生产部署也不追加严格项
#   ./security.sh --bbr               仅做 BBR 自动检测 / 自适应 / 优化
#   ./security.sh --bbr --revert      回滚 BBR（恢复首次优化前的参数）
#
# 安全边界：
#   - 不自动修改 SSH 认证方式，只审计并提示（避免把用户锁在门外）
#   - 防火墙必须显式 --firewall，且只使用已有防火墙，不擅自安装
#   - BBR 在 OpenVZ / 只读 sysctl / 内核 < 4.9 时自动跳过并说明原因
#
# 退出码：体检发现 SSH 风险或 apply 有失败项时返回 1，其余 0。
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$ROOT" || exit 1

LOG_TAG="security"
# shellcheck source=lib/common.sh
. "$ROOT/lib/common.sh"
for _lib in bbr security; do
  # shellcheck source=/dev/null
  . "$ROOT/lib/${_lib}.sh" || die "缺少 lib/${_lib}.sh，仓库不完整。"
done

ACTION="check"
JSON=0
WITH_FIREWALL=0
WITH_FAIL2BAN=1
WANT_BBR=0
WANT_REVERT=0
STRICT_OVERRIDE=""   # 空=自动（生产部署启用）；1=强制；0=关闭

while [[ $# -gt 0 ]]; do
  case "$1" in
    --apply) ACTION="apply" ;;
    --check|--status) ACTION="check" ;;
    --bbr) WANT_BBR=1 ;;
    --revert) WANT_REVERT=1 ;;
    --firewall) WITH_FIREWALL=1 ;;
    --no-fail2ban) WITH_FAIL2BAN=0 ;;
    --strict) STRICT_OVERRIDE=1 ;;
    --no-strict) STRICT_OVERRIDE=0 ;;
    --json) JSON=1 ;;
    --yes|-y) : ;;   # 兼容自动化调用；--apply 本身即为显式确认
    -h|--help) help_header "$0"; exit 0 ;;
    *) die "未知参数: $1（可用 --help 查看全部参数）" ;;
  esac
  shift
done

if [[ "$WANT_REVERT" -eq 1 ]]; then
  [[ "$WANT_BBR" -eq 1 ]] || die "--revert 需与 --bbr 一起使用"
  require_root
  bbr_revert
  exit $?
fi

if [[ "$WITH_FIREWALL" -eq 1 && "$ACTION" != "apply" ]]; then
  die "--firewall 需与 --apply 一起使用"
fi

# 显式 --strict / --no-strict 覆盖自动检测结果（lib/security.sh 读取 SECURITY_STRICT）
[[ -n "$STRICT_OVERRIDE" ]] && SECURITY_STRICT="$STRICT_OVERRIDE"

if [[ "$ACTION" == "apply" ]]; then
  security_apply "$WITH_FIREWALL" "$WITH_FAIL2BAN"
  exit $?
fi

if [[ "$WANT_BBR" -eq 1 ]]; then
  if [[ "$JSON" -eq 1 ]]; then
    bbr_status --json
    exit 0
  fi
  require_root
  bbr_optimize
  rc=$?
  # 内核不支持 / OpenVZ / 只读 sysctl 属于预期跳过而非失败，与 security_apply 同口径；
  # 否则 CI / 编排里的 `./security.sh --bbr` 在不支持 BBR 的机器上恒为非 0。
  if [[ "$rc" -ne 0 && "${BBR_SUPPORTED:-0}" -ne 1 ]]; then
    rc=0
  fi
  exit "$rc"
fi

security_status "$([[ "$JSON" -eq 1 ]] && echo --json)"
