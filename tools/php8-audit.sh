#!/usr/bin/env bash
#
# tools/php8-audit.sh — PHP 8 兼容性审计（面板自有代码）
#
# 目的：在真正切换运行时之前，先量化 PHP 7.4 -> 8.x 的阻塞点。
# 只覆盖「可静态 grep」的确定性构造，动态问题仍需 PHPStan / 运行期回归。
#
# 用法：
#   ./tools/php8-audit.sh            # 报告模式（始终退出 0）
#   ./tools/php8-audit.sh --strict   # 发现高危项则退出 1（用于迁移门禁）
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TARGET="${ROOT}/data/kangle/nodewww/webftp"
STRICT=0
[[ "${1:-}" == "--strict" ]] && STRICT=1

# 排除第三方 vendored 代码（Smarty / phpMyAdmin），只审面板自有代码
mapfile -t FILES < <(
  find "$TARGET" \
    \( -path '*/smarty/*' -o -path '*/dbadmin/*' -o -path '*/templates_c/*' \) -prune -o \
    -name '*.php' -print | sort
)

if [[ ${#FILES[@]} -eq 0 ]]; then
  echo "未找到待审计的 PHP 文件：$TARGET" >&2
  exit 2
fi

# 规则表：名称|级别(high/medium)|说明|扩展正则
# 注意：正则必须放在最后一个字段——read 会把剩余内容整体赋给最后一个变量，
# 这样正则里的 `|` 不会被 IFS 拆坏。
RULES=(
  'each|high|PHP 8.0 移除 each()|(^|[^a-zA-Z0-9_])each[[:space:]]*\('
  'create_function|high|PHP 8.0 移除 create_function()|(^|[^a-zA-Z0-9_])create_function[[:space:]]*\('
  'ereg|high|PHP 8.0 移除 ereg*()|(^|[^a-zA-Z0-9_])ereg(i)?[[:space:]]*\('
  'split|high|PHP 8.0 移除 split()|(^|[^a-zA-Z0-9_])split[[:space:]]*\('
  'mysql_|high|PHP 7.0 已移除 mysql_* 扩展|(^|[^a-zA-Z0-9_])mysql_[a-z_]+[[:space:]]*\('
  'magic_quotes|high|PHP 8.0 移除 magic quotes 相关函数|(get_magic_quotes_gpc|get_magic_quotes_runtime|set_magic_quotes_runtime)[[:space:]]*\('
  '__autoload|high|PHP 8.0 移除 __autoload()|(^|[^a-zA-Z0-9_])__autoload[[:space:]]*\('
  'raw_post|high|PHP 7.0 移除 $HTTP_RAW_POST_DATA|\$HTTP_RAW_POST_DATA'
  'preg_e|high|/e 修饰符 PHP 7.0 移除|preg_replace[[:space:]]*\([^;]*/e[[:space:]]'
  'string_assert|high|PHP 8.0 字符串 assert 不再求值（需人工确认）|(^|[^a-zA-Z0-9_])assert[[:space:]]*\('
  'unquoted_define|high|define() 常量名未加引号（PHP 8 将报错）|define[[:space:]]*\([[:space:]]*[A-Z_][A-Z0-9_]*[[:space:]]*,'
  'dollar_brace|medium|PHP 8.2 弃用 ${var} 插值|\$\{[a-zA-Z_][a-zA-Z0-9_]*\}'
  'utf8_encode|medium|PHP 8.2 弃用 utf8_encode/decode|(^|[^a-zA-Z0-9_])(utf8_encode|utf8_decode)[[:space:]]*\('
  'strftime|medium|PHP 8.1 弃用 strftime()|(^|[^a-zA-Z0-9_])strftime[[:space:]]*\('
  'filter_string|medium|PHP 8.1 弃用 FILTER_SANITIZE_STRING|FILTER_SANITIZE_STRING'
  'curly_offset|medium|PHP 8.0 移除 $str{0} 下标语法|\$[a-zA-Z_][a-zA-Z0-9_]*\{[^}]*\}'
)

total=0
high=0
printf '%-16s %-8s %s\n' '规则' '计数' '说明'
printf '%s\n' '------------------------------------------------------------------'

for rule in "${RULES[@]}"; do
  IFS='|' read -r name level desc regex <<<"$rule"
  # 过滤整行注释（// * /* #），避免把“原写法说明”误判为代码
  matches=$(grep -E -n -H -- "$regex" "${FILES[@]}" 2>/dev/null \
    | grep -vE ':[0-9]+:[[:space:]]*(//|\*|/\*|#)' || true)
  if [[ -z "$matches" ]]; then
    count=0
  else
    count=$(printf '%s\n' "$matches" | wc -l | tr -d ' ')
  fi
  if [[ "$count" -gt 0 ]]; then
    printf '%-16s %-8s %s\n' "$name" "$count" "$desc"
    total=$((total + count))
    [[ "$level" == "high" ]] && high=$((high + count))
    echo "  示例："
    printf '%s\n' "$matches" | head -3 | sed 's#^#    #'
  fi
done

printf '%s\n' '------------------------------------------------------------------'
echo "扫描文件: ${#FILES[@]}  命中总数: ${total}  高危: ${high}"

if [[ "$STRICT" -eq 1 && "$high" -gt 0 ]]; then
  echo "FAIL: 存在 PHP 8 高危不兼容项" >&2
  exit 1
fi
echo "OK: 未发现高危项（报告模式）"
