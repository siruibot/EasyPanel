#!/usr/bin/env bash
#
# tools/sql-audit.sh — 面板数据访问层静态审计
#
# 目标：把「不能被 daddslashes 覆盖」的注入面写成可重复检查的规则，防止回归。
# 只做确定性的 grep 级检查；复杂拼接仍需人工复核（报告模式会列出示例）。
#
#   ./tools/sql-audit.sh            # 报告模式（始终退出 0）
#   ./tools/sql-audit.sh --strict   # 存在高危项则退出 1（用于 CI 门禁）
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET="${ROOT}/data/kangle/nodewww/webftp"
STRICT=0
[[ "${1:-}" == "--strict" ]] && STRICT=1

mapfile -t FILES < <(
  find "$TARGET" \
    \( -path '*/smarty/*' -o -path '*/dbadmin/*' -o -path '*/templates_c/*' \) -prune -o \
    -name '*.php' -print | sort
)

if [[ ${#FILES[@]} -eq 0 ]]; then
  echo "未找到待审计的 PHP 文件：$TARGET" >&2
  exit 2
fi

# 规则表：名称|级别(high/medium)|说明|扩展正则（正则必须放最后，避免被 IFS 拆坏）
RULES=(
  'raw_superglobal_sql|high|SQL 字符串直接拼接超全局变量|(SELECT|INSERT|UPDATE|DELETE)[^\n]*\$_(GET|POST|REQUEST|COOKIE)'
  'raw_superglobal_where|high|WHERE 子句直接拼接超全局变量|WHERE[^\n]*\$_(GET|POST|REQUEST|COOKIE)'
  'eval_input|high|eval 执行外部输入|eval[[:space:]]*\([^;]*\$_(GET|POST|REQUEST|COOKIE)'
  'extract_input|high|extract 外部输入（变量覆盖）|extract[[:space:]]*\([[:space:]]*\$_(GET|POST|REQUEST|COOKIE)'
  'include_input|high|文件包含外部输入（RFI）|(include|require)(_once)?[[:space:]]*\(?[[:space:]]*\$_(GET|POST|REQUEST|COOKIE)'
  'order_by_concat|medium|ORDER BY 拼接变量，需确认白名单|ORDER[[:space:]]+BY[^\n]*\$'
  'limit_concat|medium|LIMIT 拼接变量，需确认 intval/数值运算|(^|[^A-Z_])LIMIT[[:space:]][^\n]*\$'
)

total=0
high=0
printf '%-20s %-8s %s\n' '规则' '计数' '说明'
printf '%s\n' '--------------------------------------------------------------------'

for rule in "${RULES[@]}"; do
  IFS='|' read -r name level desc regex <<<"$rule"
  matches=$(grep -E -n -H -- "$regex" "${FILES[@]}" 2>/dev/null \
    | grep -vE ':[0-9]+:[[:space:]]*(//|\*|/\*|#)' || true)
  if [[ -z "$matches" ]]; then count=0; else count=$(printf '%s\n' "$matches" | wc -l | tr -d ' '); fi
  if [[ "$count" -gt 0 ]]; then
    printf '%-20s %-8s %s\n' "$name" "$count" "$desc"
    total=$((total + count))
    [[ "$level" == "high" ]] && high=$((high + count))
    printf '%s\n' "$matches" | head -3 | sed 's#^#    #'
  fi
done

# 历史遗留：db_escape() 若被调用，需确认它是 SQL 转义而不是 HTML 转义
escape_calls=$(grep -E -n -H -- 'db_escape[[:space:]]*\(' "${FILES[@]}" 2>/dev/null \
  | grep -v 'function[[:space:]]*db_escape' || true)
if [[ -n "$escape_calls" ]]; then
  count=$(printf '%s\n' "$escape_calls" | wc -l | tr -d ' ')
  printf '%-20s %-8s %s\n' 'db_escape_calls' "$count" '调用 db_escape()，确认语义为 SQL 转义'
  total=$((total + count))
  printf '%s\n' "$escape_calls" | head -3 | sed 's#^#    #'
fi

printf '%s\n' '--------------------------------------------------------------------'
echo "扫描文件: ${#FILES[@]}  命中总数: ${total}  高危: ${high}"

if [[ "$STRICT" -eq 1 && "$high" -gt 0 ]]; then
  echo "FAIL: 存在 SQL 注入高危项" >&2
  exit 1
fi
echo "OK: 未发现高危项（报告模式）"
