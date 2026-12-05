#!/usr/bin/env bash
#
# tools/exec-audit.sh — 命令 / 文件 / 反序列化攻击面静态审计
#
# 与 sql-audit.sh 互补：SQL 之外的 RCE / 任意文件读写 / 对象注入入口。
# 只做确定性检查；变量拼接的命令仍建议配合白名单与 escapeshellarg。
#
#   ./tools/exec-audit.sh            # 报告模式
#   ./tools/exec-audit.sh --strict   # 存在高危项则退出 1（CI 门禁）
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

# 裸 shell sink：排除 PDO->exec() / $obj->system() 这类方法调用
SINK='(^|[^>A-Za-z0-9_])(exec|system|shell_exec|passthru|popen|proc_open)[[:space:]]*\('
# 文件 sink
FSINK='(unlink|rmdir|file_put_contents|fopen|readfile|copy|rename|move_uploaded_file|file_get_contents)[[:space:]]*\('
# 外部输入
INPUT='\$_(GET|POST|REQUEST|COOKIE|SERVER|FILES)'

# 规则表：名称|级别|说明|扩展正则（正则必须放最后，避免被 IFS 拆坏）
RULES=(
  "shell_input|high|shell 执行拼接外部输入|${SINK}[^;]*${INPUT}"
  "file_input|high|文件操作拼接外部输入|${FSINK}[^;]*${INPUT}"
  "unserialize_input|high|unserialize 外部输入（对象注入）|unserialize[[:space:]]*\\([^;]*${INPUT}"
  "include_input|high|文件包含外部输入|(include|require)(_once)?[[:space:]]*\\(?[[:space:]]*${INPUT}"
  "eval_dynamic|medium|动态 eval，需确认参数来源|eval[[:space:]]*\\([^;]*\\\$"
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

# 命令拼接人工复核清单：含变量且同一行未见 escapeshellarg / intval
sink_lines=$(grep -E -n -H -- "$SINK" "${FILES[@]}" 2>/dev/null \
  | grep -vE ':[0-9]+:[[:space:]]*(//|\*|/\*|#)' || true)
review=$(printf '%s\n' "$sink_lines" | grep -E '\$' 2>/dev/null \
  | grep -vE 'escapeshellarg|escapeshellcmd|intval' || true)
if [[ -n "$review" ]]; then
  count=$(printf '%s\n' "$review" | wc -l | tr -d ' ')
  printf '%-20s %-8s %s\n' 'shell_review' "$count" '命令含变量且未同行转义，需人工复核'
  total=$((total + count))
  printf '%s\n' "$review" | head -5 | sed 's#^#    #'
fi

esc_count=$(grep -E -h -- 'escapeshellarg|escapeshellcmd' "${FILES[@]}" 2>/dev/null | wc -l | tr -d ' ')
echo "escapeshellarg/cmd 使用次数: ${esc_count}"

printf '%s\n' '--------------------------------------------------------------------'
echo "扫描文件: ${#FILES[@]}  命中总数: ${total}  高危: ${high}"

if [[ "$STRICT" -eq 1 && "$high" -gt 0 ]]; then
  echo "FAIL: 存在命令/文件/反序列化高危项" >&2
  exit 1
fi
echo "OK: 未发现高危项（报告模式）"
