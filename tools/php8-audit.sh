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

# 参数门禁：未知 / 多余参数必须报错。早期只判断第一个参数是否为 --strict，
# 把 --strcit 这类拼写错误静默当成报告模式（退出 0），CI 门禁会被悄悄绕过。
STRICT=0
case "$#:${1:-}" in
  0:) ;;
  1:--strict) STRICT=1 ;;
  *)
    echo "参数错误：$*（仅支持 --strict）" >&2
    echo "用法: $0 [--strict]" >&2
    exit 2
    ;;
esac

# 排除第三方 vendored 代码（Smarty / phpMyAdmin），只审面板自有代码。
# find 失败（目录不可读 / 权限异常）时必须中止：否则只扫到部分文件仍会
# 打印「未发现高危项」，把漏检伪装成通过。
LIST_FILE="$(mktemp 2>/dev/null || echo "/tmp/ep-php8-audit-$$.list")"
trap 'rm -f "$LIST_FILE"' EXIT
if ! find "$TARGET" \
      \( -path '*/smarty/*' -o -path '*/dbadmin/*' -o -path '*/templates_c/*' \) -prune -o \
      -name '*.php' -print >"$LIST_FILE" 2>/dev/null; then
  echo "审计中止：无法完整遍历 $TARGET（权限或路径异常），避免漏检" >&2
  exit 2
fi
mapfile -t FILES < <(sort "$LIST_FILE")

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
  # 过滤整行注释（// * /* #），避免把“原写法说明”误判为代码。
  # grep 退出码 >1 表示扫描本身出错（参数过长 / 文件不可读），此时不能
  # 当作 0 命中，否则 --strict 门禁会静默放行。
  raw=$(grep -E -n -H -- "$regex" "${FILES[@]}" 2>/dev/null)
  grc=$?
  if [[ "$grc" -gt 1 ]]; then
    echo "审计中止：规则 $name 扫描出错（grep 退出码 $grc），避免漏检" >&2
    exit 2
  fi
  matches=""
  if [[ -n "$raw" ]]; then
    matches=$(printf '%s\n' "$raw" | grep -vE ':[0-9]+:[[:space:]]*(//|\*|/\*|#)' || true)
  fi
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
if [[ "$STRICT" -eq 1 ]]; then
  echo "OK: 未发现高危项（门禁通过）"
else
  echo "OK: 未发现高危项（报告模式）"
fi
