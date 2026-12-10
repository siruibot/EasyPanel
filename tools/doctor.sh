#!/usr/bin/env bash
#
# tools/doctor.sh — 部署体检（只读，不修改任何数据）
#
# 覆盖：Docker/Compose、.env 完整性、容器健康、端口探活、磁盘余量、
#       最近一次备份的完整性与新鲜度。
#
# 用法：./tools/doctor.sh
# 退出码：0=无 FAIL；1=存在 FAIL
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1

case "${1:-}" in
  -h|--help|help)
    sed -n '2,/^set -uo pipefail/p' "$0" | sed '$d; s/^# \{0,1\}//'
    exit 0 ;;
esac
[[ "$#" -eq 0 ]] || { echo "未知参数: $*（用法: ./tools/doctor.sh）" >&2; exit 2; }

PASS=0
WARN=0
FAIL=0

ok()   { printf '\033[1;32m[ OK ]\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
warn() { printf '\033[1;33m[WARN]\033[0m %s\n' "$*"; WARN=$((WARN + 1)); }
bad()  { printf '\033[1;31m[FAIL]\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }
sec()  { printf '\n\033[1;36m== %s ==\033[0m\n' "$*"; }

MODE="full"
if [[ -f .install_mode ]]; then
  MODE="$(tr -d '[:space:]' < .install_mode 2>/dev/null | tr '[:upper:]' '[:lower:]')"
elif [[ -f .env ]]; then
  # 老部署可能没有 .install_mode；与 lib/common.sh 的 mode_detect 口径保持一致，
  # 回落到 .env 的 KANGLE_MODE，避免 CDN-only 部署被当成全量模式误报。
  # 同时去掉单/双引号：.env 写成 KANGLE_MODE="cdn" 或 'cdn' 时，
  # 只去双引号会得到 "'cdn'" 而被判成 full（随后误报 mysql8 不存在）。
  MODE="$(sed -n 's/^[[:space:]]*KANGLE_MODE=//p' .env 2>/dev/null | tail -1 \
    | tr -d "\"'" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')"
fi
case "$MODE" in
  cdn) ;;
  *) MODE="full" ;;
esac

COMPOSE_FILE="docker-compose.yml"
[[ "$MODE" == "cdn" ]] && COMPOSE_FILE="docker-compose.cdn.yml"

# ───────────────────────── Docker / Compose ─────────────────────────
sec "运行时"
if command -v docker >/dev/null 2>&1; then
  ok "docker: $(docker --version 2>/dev/null | cut -d, -f1)"
else
  bad "未找到 docker"
fi

DAEMON_OK=0
if command -v docker >/dev/null 2>&1; then
  if docker info >/dev/null 2>&1; then
    DAEMON_OK=1
    ok "docker daemon 运行中"
  else
    # daemon 未启动时后续 docker inspect 全部失败，若不先区分，
    # 会把「Docker 停机」误报成「kangle/mysql 容器不存在」，误导排查方向。
    bad "docker daemon 未运行（容器检查将跳过，请先 systemctl start docker）"
  fi
fi

DC=""
if docker compose version >/dev/null 2>&1; then
  DC="docker compose"
  ok "compose: $(docker compose version --short 2>/dev/null || echo v2)"
elif command -v docker-compose >/dev/null 2>&1; then
  DC="docker-compose"
  ok "compose: $(docker-compose version --short 2>/dev/null || echo v1)"
else
  bad "未找到 docker compose"
fi

# ───────────────────────── .env 完整性 ─────────────────────────
sec ".env 配置"
if [[ -f .env ]]; then
  ok ".env 存在"
  if [[ -f .env.example ]]; then
    missing="$(comm -23 \
      <(grep -oE '^[A-Z_]+=' .env.example | tr -d '=' | sort -u) \
      <(grep -oE '^[A-Z_]+=' .env | tr -d '=' | sort -u) || true)"
    if [[ -n "$missing" ]]; then
      warn "缺少 .env 变量（新版可能新增，按需补充）：$(echo "$missing" | tr '\n' ' ')"
    else
      ok ".env 变量与模板一致"
    fi
  fi
else
  bad ".env 不存在（未安装或目录不正确）"
fi

# ───────────────────────── 编排解析 ─────────────────────────
sec "编排解析"
if (( ${#DC[@]} > 0 )) && [[ -f "$COMPOSE_FILE" ]]; then
  if "${DC[@]}" -f "$COMPOSE_FILE" config >/dev/null 2>&1; then
    ok "$COMPOSE_FILE 可解析（$MODE 模式）"
  else
    bad "$COMPOSE_FILE 解析失败"
  fi
else
  warn "跳过：compose 或编排文件缺失"
fi

# ───────────────────────── 容器健康 ─────────────────────────
sec "容器状态"
if [[ -n "$DC" ]] && command -v docker >/dev/null 2>&1 && [[ "$DAEMON_OK" -eq 1 ]]; then
  CONTAINERS="nextpanel mysql8"
  [[ "$MODE" == "cdn" ]] && CONTAINERS="nextpanel"
  # add_php.sh 生成的额外 PHP 容器（phpfpm-phpXX）不体检时，
  # 会出现「引擎核心/MySQL 全绿，但部分站点 PHP 502」的漏报。
  EXTRA_PHP="$(docker ps -a --format '{{.Names}}' 2>/dev/null \
    | grep -E '^phpfpm-php[0-9]+$' || true)"
  [[ -n "$EXTRA_PHP" ]] && CONTAINERS="$CONTAINERS $EXTRA_PHP"
  for c in $CONTAINERS; do
    [[ "$c" == "mysql8" && "$MODE" == "cdn" ]] && continue
    if ! docker inspect "$c" >/dev/null 2>&1; then
      bad "$c 容器不存在"
      continue
    fi
    status="$(docker inspect --format '{{.State.Status}} {{if .State.Health}}{{.State.Health.Status}}{{else}}-{{end}}' "$c" 2>/dev/null)"
    case "$status" in
      "running healthy") ok "$c: running / healthy" ;;
      "running -")       ok "$c: running（无 healthcheck）" ;;
      "running unhealthy") bad "$c: running / unhealthy" ;;
      *) warn "$c: $status" ;;
    esac
  done
else
  warn "跳过：docker daemon 不可用"
fi

# ───────────────────────── 面板运行时 ─────────────────────────
sec "面板运行时"
if [[ "$DAEMON_OK" -eq 1 ]] && docker inspect nextpanel >/dev/null 2>&1 \
   && [[ "$(docker inspect --format '{{.State.Running}}' nextpanel 2>/dev/null)" == "true" ]]; then
  # 镜像内置 PHP 可能是 /usr/bin/php74 或 /usr/bin/php（历史镜像 / 自定义构建），
  # 与 entrypoint、healthcheck 的探测口径保持一致，避免误报。
  if docker exec nextpanel sh -c 'test -x /usr/bin/php74 || test -x /usr/bin/php' >/dev/null 2>&1; then
    ok "容器内 PHP 运行时存在"
  else
    bad "容器内未找到 PHP 运行时（/usr/bin/php74 或 /usr/bin/php）"
  fi

  INTEG="$(docker exec nextpanel sqlite3 /vhs/kangle/etc/vhs.db 'PRAGMA integrity_check;' 2>/dev/null | head -1 || true)"
  if [[ "$INTEG" == "ok" ]]; then
    ok "vhs.db integrity_check=ok"
  elif [[ -n "$INTEG" ]]; then
    bad "vhs.db 完整性异常: $INTEG"
  else
    warn "无法执行 vhs.db integrity_check（sqlite3 缺失或数据库被占用）"
  fi

  ERR_COUNT="$(docker exec nextpanel sh -c \
    'tail -n 500 /vhs/kangle/var/log/php-error.log 2>/dev/null | grep -cE "FATAL|UNCAUGHT"' 2>/dev/null || true)"
  # grep -c 无匹配时本身会打印 0 但退出码为 1；原先再 `|| echo 0` 会得到 "0\n0"，
  # 正则校验失败后静默走「无 fatal」分支，数值也失去意义。这里只保留纯数字。
  [[ "$ERR_COUNT" =~ ^[0-9]+$ ]] || ERR_COUNT=0
  if [[ "$ERR_COUNT" =~ ^[0-9]+$ ]] && [[ "$ERR_COUNT" -gt 0 ]]; then
    warn "最近 500 行面板错误日志含 $ERR_COUNT 条 FATAL/UNCAUGHT，见 /vhs/kangle/var/log/php-error.log"
  else
    ok "面板错误日志无近期 fatal（或尚未产生日志）"
  fi

  if docker exec nextpanel sh -c 'test -w /vhs/kangle/nodewww/tmp && test -w /vhs/kangle/var/log' >/dev/null 2>&1; then
    ok "会话/日志目录可写"
  else
    bad "会话或日志目录不可写"
  fi
else
  warn "跳过：nextpanel 容器未运行"
fi

# ───────────────────────── 端口探活 ─────────────────────────
sec "端口探活"
if ! command -v curl >/dev/null 2>&1; then
  # 缺少 curl 时探测必然失败，会把每个端口都误报成「无响应」；
  # 这种情况应明确跳过，而不是给出 4 条误导性 WARN。
  warn "未找到 curl，跳过端口探活（安装 curl 后重试）"
else
  for p in 80 443 3311 3312; do
    # 443 只跑 TLS：对 TLS 端口先发明文 HTTP 会一直等到超时才失败，
    # 服务异常时多个端口串起来会把巡检拖长十几秒。其余端口都是 HTTP。
    case "$p" in
      443) url="https://127.0.0.1:443/" ;;
      *)   url="http://127.0.0.1:${p}/" ;;
    esac
    if curl -sk -o /dev/null -m 3 "$url"; then
      ok "端口 $p 有响应"
    else
      warn "端口 $p 无响应"
    fi
  done
fi

# ───────────────────────── 磁盘余量 ─────────────────────────
sec "磁盘余量"
DATA_KB=0
for d in data/kangle data/mysql data/homeftp data/acme; do
  [[ -d "$d" ]] || continue
  # du 失败时输出为空，直接塞进算术会打印 "syntax error in expression"，
  # 让只读巡检报告出现莫名其妙的报错；按 0 处理即可（余量检查会因此偏保守）。
  _kb="$(du -sk "$d" 2>/dev/null | awk '{print $1}' || true)"
  [[ "$_kb" =~ ^[0-9]+$ ]] || _kb=0
  DATA_KB=$((DATA_KB + _kb))
done
AVAIL_KB="$(df -Pk . | awk 'NR==2{print $4}')"
if [[ "$AVAIL_KB" =~ ^[0-9]+$ ]]; then
  if [[ "$AVAIL_KB" -lt $((DATA_KB * 12 / 10)) ]]; then
    warn "可用 $((AVAIL_KB / 1024))MB，低于数据量 $((DATA_KB / 1024))MB 的 1.2 倍，升级备份可能失败"
  else
    ok "可用 $((AVAIL_KB / 1024))MB"
  fi
else
  # df 缺失（精简镜像）或路径异常时原先整段静默跳过，巡检结论看起来「全绿」，
  # 但磁盘余量实际上从未检查；必须明确标注跳过原因。
  warn "无法读取磁盘余量（df 不可用或输出异常），已跳过余量检查"
fi

# ───────────────────────── 备份完整性 ─────────────────────────
sec "备份"
LATEST="$(ls -1t backups/*.tar.gz 2>/dev/null | head -1 || true)"
if [[ -z "$LATEST" ]]; then
  warn "backups/ 下没有备份文件"
else
  # 属主 / 权限不同（backups 目录 700、备份 600）时应报「不可读」而不是「损坏」，
  # 否则以非 root 巡检会拿到误导性的 FAIL，掩盖真正需要处理的备份损坏。
  if [[ ! -r "$LATEST" ]]; then
    warn "最新备份不可读（权限不足，无法校验）: $(basename "$LATEST")"
  elif tar -tzf "$LATEST" >/dev/null 2>&1; then
    ok "最新备份可解包: $(basename "$LATEST")"
  else
    bad "最新备份损坏: $(basename "$LATEST")"
  fi
  # 不可读时跳过后续校验，避免再报一次「sha256 校验失败 / 缺少校验文件」的误导信息。
  if [[ -r "$LATEST" ]]; then
    if [[ -f "${LATEST}.sha256" ]]; then
      # 备份与校验文件中的路径均相对仓库根目录生成
      SHACMD=()
      if command -v sha256sum >/dev/null 2>&1; then
        SHACMD=(sha256sum -c)
      elif command -v shasum >/dev/null 2>&1; then
        SHACMD=(shasum -a 256 -c)
      else
        # 两个工具都没有时不能直接判「校验失败」：那是工具缺失，不是备份损坏。
        warn "缺少 sha256sum / shasum，无法校验备份完整性"
      fi
      if [[ ${#SHACMD[@]} -gt 0 ]]; then
        if "${SHACMD[@]}" "${LATEST}.sha256" >/dev/null 2>&1; then
          ok "sha256 校验通过"
        else
          bad "sha256 校验失败"
        fi
      fi
    else
      warn "备份缺少 .sha256 校验文件"
    fi
    AGE_OUT="$(find "$LATEST" -mtime +7 -print 2>/dev/null)"
    AGE_RC=$?
    AGE_DAYS="$(printf '%s\n' "$AGE_OUT" | head -1)"
    if [[ "$AGE_RC" -ne 0 ]]; then
      # find 失败（路径异常 / 权限）时原先输出为空，被当成「备份很新」，
      # 陈旧备份无人处理；要求明确告警。
      warn "无法读取备份修改时间（find 失败），已跳过新鲜度检查"
    elif [[ -n "$AGE_DAYS" ]]; then
      warn "最新备份超过 7 天，建议重新备份"
    fi
  fi
fi

# ───────────────────────── 汇总 ─────────────────────────
printf '\n----------------------------------------------\n'
printf ' OK=%d WARN=%d FAIL=%d\n' "$PASS" "$WARN" "$FAIL"
if [[ "$FAIL" -gt 0 ]]; then
  echo "结论：存在失败项"
  exit 1
fi
echo "结论：通过"
