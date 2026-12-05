#!/usr/bin/env bash
#
# tests/platform-test.sh — 平台控制面回归（离线）
#
# 覆盖：
#   - ep.sh 语法 / 子命令接线
#   - status --json 输出可解析，且包含 kangle/panel/cdn/dns/auto_update
#   - 无 Docker 环境下优雅降级（不崩溃，关键项标记 critical）
#   - common.sh 的 json_escape / atomic_write / dotenv_get
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PASS=0
FAIL=0

ok()  { printf '\033[1;32m[PASS]\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
bad() { printf '\033[1;31m[FAIL]\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }
has() { grep -q -- "$2" "$ROOT/$1"; }

if bash -n "$ROOT/ep.sh" 2>/dev/null; then ok "ep.sh 语法通过"; else bad "ep.sh 语法错误"; fi

for pat in 'status)' 'reconcile)' 'doctor)' 'version)'; do
  has ep.sh "$pat" && ok "ep.sh 子命令: $pat" || bad "ep.sh 缺子命令: $pat"
done

has data/kangle/nodewww/webftp/crontab/platform_ctl.php 'function platform_status' \
  && ok "platform_ctl 提供 status 聚合" || bad "platform_ctl 缺 status"
has ep.sh 'platform_ctl.php' && ok "ep.sh 复用容器内 platform_ctl" || bad "ep.sh 未接线 platform_ctl"
has lib/common.sh 'atomic_write' && ok "common 提供 atomic_write" || bad "common 缺 atomic_write"
has lib/common.sh 'dotenv_get' && ok "common 提供 dotenv_get" || bad "common 缺 dotenv_get"

# ── dotenv_get：引号 / CRLF（Windows 编辑过的 .env）──
tmpd="$(mktemp -d 2>/dev/null || echo /tmp/ep-dotenv-test)"
mkdir -p "$tmpd"
printf 'A="x y"\r\nB=\x27z\x27\r\nC=plain\r\n' > "$tmpd/env"
(
  # shellcheck source=lib/common.sh
  . "$ROOT/lib/common.sh"
  [[ "$(dotenv_get A "$tmpd/env")" == "x y" ]]
) && ok "dotenv_get 解析双引号 + CRLF" || bad "dotenv_get 双引号/CRLF 解析异常"
(
  . "$ROOT/lib/common.sh"
  [[ "$(dotenv_get B "$tmpd/env")" == "z" ]]
) && ok "dotenv_get 解析单引号" || bad "dotenv_get 单引号解析异常"
rm -rf "$tmpd"
has lib/compose.sh 'dotenv_get "\$1" .env' && ok ".env 读取统一走 dotenv_get" || bad ".env 读取仍重复实现"

# ── 真实执行：无 Docker 时应优雅降级，JSON 仍合法 ──
if command -v python3 >/dev/null 2>&1; then
  out="$(mktemp 2>/dev/null)"
  err="$(mktemp 2>/dev/null)"
  "$ROOT/ep.sh" status --json >"$out" 2>"$err"
  rc=$?

  if python3 - "$out" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
assert set(["components", "mode", "critical", "host"]).issubset(d)
for k in ["kangle", "panel", "cdn", "dns", "auto_update", "mysql"]:
    assert k in d["components"], k
dns = d["components"]["dns"]
assert dns.get("resolv"), "dns.resolv missing"
PY
  then
    ok "status --json 结构合法"
  else
    bad "status --json 结构非法"
  fi

  if [[ "$rc" -eq 0 || "$rc" -eq 1 ]]; then
    ok "无 Docker 时退出码可预期（$rc）"
  else
    bad "status 意外退出码: $rc"
  fi

  rm -f "$out" "$err"
else
  printf '\033[1;33m[SKIP]\033[0m 无 python3，跳过 JSON 结构校验\n'
fi

# ── 共享能力收敛 / 备份与写入安全 ──────────────────────────
has lib/common.sh 'help_header()' && ok "common 提供统一 help_header" || bad "common 缺 help_header"
has lib/common.sh 'atomic_write "$MODE_FILE"' && ok "mode_write 原子写" || bad "mode_write 非原子"
has lib/common.sh 'atomic_write "$DAEMON_JSON"' && ok "daemon.json 原子写" || bad "daemon.json 非原子"
for f in upgrade.sh uninstall.sh auto-update.sh; do
  has "$f" 'LOG_TAG=' && ok "$f 复用 common 日志" || bad "$f 未设置 LOG_TAG"
  has "$f" 'help_header "$0"' && ok "$f 统一 help" || bad "$f 未统一 help"
done
for f in upgrade.sh uninstall.sh Makefile; do
  has "$f" 'umask 077' && ok "$f 备份创建即 0600" || bad "$f 备份权限未收紧"
done
if grep -q 'chmod 777 /vhs/kangle' "$ROOT/kangle/entrypoint.sh"; then
  bad "会话目录仍为 777（应加 sticky）"
else
  has kangle/entrypoint.sh 'chmod 1777' && ok "会话目录 sticky 1777" || bad "会话目录权限缺失"
fi

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1
