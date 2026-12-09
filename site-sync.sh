#!/usr/bin/env bash
#
# site-sync.sh — 将仓库内的官网静态页发布到网站根目录
#
# 设计目标：
#   - 源与目标都可配置，默认发布仓库 official-web/；
#   - 发布前完整备份，失败自动回滚；
#   - 默认保留 .well-known（ACME HTTP 校验）与 .git；
#   - 单实例锁，可与 np-auto-update.sh 串联，也可手动/定时执行。
#
# 用法：
#   ./site-sync.sh                          # 按 .env 配置发布
#   ./site-sync.sh --check                  # 只显示差异，不修改
#   ./site-sync.sh --target=/var/www/site   # 临时覆盖目标目录
#   ./site-sync.sh --source=official-web    # 临时覆盖源目录
#   ./site-sync.sh --status                 # 查看最近一次结果
#
# 配置（写在项目 .env）：
#   SITE_SYNC_ENABLED=1
#   SITE_SYNC_SOURCE=official-web
#   SITE_SYNC_TARGET=/home/ftp/t/example/wwwroot
#   SITE_SYNC_KEEP=3                         # 保留备份份数
#
# 安全边界：拒绝发布到 /、/etc、/usr、项目根等目录；目标非空且没有 index.html
# 时需显式 --force，避免误删其他站点内容。目标目录必须已存在。
#
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PROJECT_DIR"

LOG_TAG="site-sync"
if [[ -f lib/common.sh ]]; then
  # shellcheck source=lib/common.sh
  . lib/common.sh
else
  log()  { echo -e "\033[1;36m[$LOG_TAG]\033[0m $*" >&2; }
  ok()   { echo -e "\033[1;32m[ ok ]\033[0m $*" >&2; }
  warn() { echo -e "\033[1;33m[warn]\033[0m $*" >&2; }
  die()  { echo -e "\033[1;31m[error]\033[0m $*" >&2; exit 1; }
  help_header() { awk 'NR>2 { if ($0 ~ /^set -euo pipefail/) exit; sub(/^# ?/, ""); print }' "${1:-$0}"; }
fi

STATE_DIR="${STATE_DIR:-/var/lib/nextpanel}"
# 回落到项目内 .state 时必须真正创建：否则后面 exec 9> 打不开锁文件，
# set -e 会让脚本静默退出，表现为「执行了却什么都没发布」。
if ! { mkdir -p "$STATE_DIR" 2>/dev/null && [[ -w "$STATE_DIR" ]]; }; then
  STATE_DIR="$PROJECT_DIR/.state"
  mkdir -p "$STATE_DIR" 2>/dev/null || true
fi
LOCK_FILE="$STATE_DIR/site-sync.lock"
STATUS_FILE="$STATE_DIR/site-sync.status"
BACKUP_DIR="$STATE_DIR/site-sync-backups"

ACTION="sync"
QUIET=0
FORCE=0
TARGET_ARG=""
SOURCE_ARG=""

for a in "$@"; do
  case "$a" in
    --check)       ACTION="check" ;;
    --status)      ACTION="status" ;;
    --target=*)    TARGET_ARG="${a#*=}" ;;
    --source=*)    SOURCE_ARG="${a#*=}" ;;
    --force)       FORCE=1 ;;
    --quiet)       QUIET=1 ;;
    -h|--help)     help_header "$0"; exit 0 ;;
    *) die "未知参数: $a（可用 --help 查看全部参数）" ;;
  esac
done

say() { [[ "$QUIET" -eq 1 ]] || log "$*"; }

write_status() {   # $1=state $2=message
  # 原子写：监控 / np.sh status 可能并发读取，直接覆盖会读到半截内容。
  local tmp="$STATUS_FILE.tmp.$$"
  {
    echo "TIME=$(date -Is 2>/dev/null || date '+%Y-%m-%dT%H:%M:%S%z')"
    echo "STATE=$1"
    echo "MESSAGE=$2"
    echo "SOURCE=${SOURCE_DIR:-}"
    echo "TARGET=${TARGET_DIR:-}"
    echo "HEAD=$(git -C "$PROJECT_DIR" rev-parse --short HEAD 2>/dev/null || echo '')"
  } > "$tmp" 2>/dev/null && mv -f "$tmp" "$STATUS_FILE" 2>/dev/null || rm -f "$tmp" 2>/dev/null
}

show_status() {
  if [[ -f "$STATUS_FILE" ]]; then
    cat "$STATUS_FILE"
  else
    echo "尚未执行过站点同步"
  fi
}

# 读取配置；命令行参数优先
env_get() { # $1=key $2=default
  local key="$1" def="$2" v=""
  if declare -F dotenv_get >/dev/null 2>&1; then
    v="$(dotenv_get "$key" "$PROJECT_DIR/.env")"
  fi
  [[ -n "$v" ]] && printf '%s' "$v" || printf '%s' "$def"
}

if [[ "$ACTION" == "status" ]]; then
  show_status
  exit 0
fi

if [[ "$(env_get SITE_SYNC_ENABLED 1)" == "0" && -z "$TARGET_ARG" ]]; then
  say "站点同步未启用（SITE_SYNC_ENABLED=0），跳过"
  exit 0
fi

SOURCE_DIR="${SOURCE_ARG:-$(env_get SITE_SYNC_SOURCE official-web)}"
TARGET_DIR="${TARGET_ARG:-$(env_get SITE_SYNC_TARGET "")}"
KEEP="${SITE_SYNC_KEEP:-$(env_get SITE_SYNC_KEEP 3)}"

[[ -n "$TARGET_DIR" ]] || { warn "未配置 SITE_SYNC_TARGET，跳过站点同步"; exit 0; }
[[ "$KEEP" =~ ^[0-9]+$ ]] || KEEP=3

# 源目录：相对路径按项目根解析，且必须位于项目内
if [[ "$SOURCE_DIR" != /* ]]; then
  SOURCE_DIR="$PROJECT_DIR/$SOURCE_DIR"
fi
[[ -d "$SOURCE_DIR" ]] || die "源目录不存在：$SOURCE_DIR"
SOURCE_DIR="$(cd "$SOURCE_DIR" && pwd -P)"
case "$SOURCE_DIR/" in
  "$PROJECT_DIR"/*) ;;
  *) die "源目录必须位于项目内：$SOURCE_DIR" ;;
esac
# 源等于项目根时会把 .env（含数据库口令）、backups/、data/ 等一并发布到站点根，
# 等于把服务器凭据暴露到公网。默认源 official-web 不受影响，这里显式拒绝。
[[ "$SOURCE_DIR" != "$PROJECT_DIR" ]] \
  || die "源目录不能是项目根目录（会把 .env 等敏感文件发布到公网）"
[[ -f "$SOURCE_DIR/index.html" ]] || die "源目录缺少 index.html：$SOURCE_DIR"

# 目标目录：必须是已存在的绝对路径，并拒绝系统关键目录
[[ "$TARGET_DIR" == /* ]] || die "目标目录必须是绝对路径：$TARGET_DIR"
[[ -d "$TARGET_DIR" ]] || die "目标目录不存在：$TARGET_DIR（请先创建网站根目录）"
TARGET_DIR="$(cd "$TARGET_DIR" && pwd -P)"

# 先判「目标包含项目目录 / 位于项目内」：项目常部署在 /opt、/home 等
# 系统目录之下，若先走系统目录规则，得到的提示会是“拒绝发布到系统目录”，
# 与用户实际做错的事（把父目录当站点根）不符。
[[ "$TARGET_DIR" != "$PROJECT_DIR" ]] || die "目标目录不能是项目根目录"
[[ "$TARGET_DIR" != "$SOURCE_DIR" ]] || die "源目录与目标目录不能相同"
case "$PROJECT_DIR/" in
  "$TARGET_DIR"/*) die "目标目录不能包含项目目录：$TARGET_DIR" ;;
esac
case "$TARGET_DIR/" in
  "$PROJECT_DIR"/*) die "目标目录不能位于项目内：$TARGET_DIR" ;;
esac

case "$TARGET_DIR" in
  /|/root|/root/*|/etc|/etc/*|/usr|/usr/*|/bin|/bin/*|/sbin|/sbin/*|/lib|/lib/*|/lib64|/lib64/*|/boot|/boot/*|/dev|/dev/*|/proc|/proc/*|/sys|/sys/*|/var/lib|/var/lib/*|/var/log|/var/log/*|/var/run|/var/run/*|/var/spool|/var/spool/*|/home|/home/ftp|/srv|/opt|/var|/tmp|/mnt|/media|/run)
    die "拒绝发布到系统目录：$TARGET_DIR" ;;
esac

# 记录目标目录属主：以 root 执行时 rsync/cp 新建的文件会变成 root:root，
# 站点用户之后无法通过面板「在线文件管理」/ 网页 FTP 修改自己的站点，
# 所以发布成功后要把属主还原成目录本身的属主。
TARGET_OWNER="$(stat -c '%u:%g' "$TARGET_DIR" 2>/dev/null \
  || stat -f '%u:%g' "$TARGET_DIR" 2>/dev/null || true)"

# 目标非空且没有 index.html 时，需 --force，避免清空其他站点。
# 仅约束真正的发布动作：--check 是只读差异检查，不应因目标状态被拒绝。
if [[ "$ACTION" == "sync" && "$FORCE" -ne 1 \
      && -n "$(ls -A "$TARGET_DIR" 2>/dev/null)" && ! -f "$TARGET_DIR/index.html" ]]; then
  die "目标目录非空且不含 index.html；确认要覆盖请加 --force"
fi

# ── 差异检查 ────────────────────────────────────────────────
show_diff() {
  if command -v rsync >/dev/null 2>&1; then
    rsync -ani --delete \
      --exclude='.git/' --exclude='.DS_Store' --exclude='.well-known/' \
      "$SOURCE_DIR/" "$TARGET_DIR/" 2>/dev/null
    return $?
  fi
  local rc=0
  # diff 退出码：0=无差异，1=有差异（正常），>1=比较失败（权限不足 / 目录消失）。
  # 历史实现用 `|| true` 把 >1 也吞成 0，目标不可读时会被误判成「已是最新」：
  # --check 永远报最新，sync 直接跳过发布（静默不更新）。
  diff -qr \
    -x '.git' -x '.DS_Store' -x '.well-known' \
    "$SOURCE_DIR" "$TARGET_DIR" 2>/dev/null || rc=$?
  (( rc <= 1 )) || return "$rc"
  return 0
}

if [[ "$ACTION" == "check" ]]; then
  if ! out="$(show_diff)"; then
    die "无法比较站点差异（请检查 rsync 与目标目录权限）"
  fi
  if [[ -z "$out" ]]; then
    ok "站点已是最新：$TARGET_DIR"
  else
    say "检测到以下差异："
    printf '%s\n' "$out"
  fi
  exit 0
fi

# ── 单实例锁 ────────────────────────────────────────────────
if command -v flock >/dev/null 2>&1; then
  exec 9>"$LOCK_FILE"
  flock -n 9 || die "已有站点同步任务在运行"
else
  # 无 flock（精简系统）时退回 mkdir 原子锁：自动化与手动同时发布时，
  # 两个进程会交替清空 / 复制同一个站点目录，产出缺文件或新旧混杂的站点。
  LOCK_DIR="$LOCK_FILE.d"
  if ! mkdir "$LOCK_DIR" 2>/dev/null; then
    # 清理崩溃残留的陈旧锁（超过 2 小时），避免永久阻塞每日发布
    if [[ -n "$(find "$LOCK_DIR" -maxdepth 0 -mmin +120 2>/dev/null)" ]]; then
      rm -rf "$LOCK_DIR"
    fi
    mkdir "$LOCK_DIR" 2>/dev/null || die "已有站点同步任务在运行"
  fi
  trap 'rmdir "$LOCK_DIR" 2>/dev/null || true' EXIT
fi

# 无差异且未强制时直接返回：避免每日自动更新产生无意义的备份与写入。
if [[ "$FORCE" -ne 1 ]]; then
  if ! diff_out="$(show_diff)"; then
    die "无法比较站点差异（请检查 rsync 与目标目录权限）"
  fi
  if [[ -z "$diff_out" ]]; then
    say "站点已是最新：$TARGET_DIR"
    write_status "up-to-date" "no changes"
    exit 0
  fi
fi

mkdir -p "$BACKUP_DIR" 2>/dev/null || die "无法创建备份目录：$BACKUP_DIR"
umask 022

# ── 发布前备份 ──────────────────────────────────────────────
BK_FILE="$BACKUP_DIR/$(date '+%Y%m%d-%H%M%S').tar.gz"
if ! tar -C "$TARGET_DIR" -czf "$BK_FILE" . 2>/dev/null; then
  rm -f "$BK_FILE"
  die "目标目录备份失败，已中止发布"
fi
if ! tar -tzf "$BK_FILE" >/dev/null 2>&1; then
  rm -f "$BK_FILE"
  die "备份校验失败，已中止发布（目标目录未改动）"
fi
chmod 600 "$BK_FILE" 2>/dev/null || true

restore_backup() {
  warn "发布失败，正在从备份回滚：$BK_FILE"
  local restore_tmp
  restore_tmp="$(mktemp -d "$BACKUP_DIR/restore.XXXXXX" 2>/dev/null)" || {
    warn "无法创建回滚临时目录，请手动从 $BK_FILE 恢复"
    return 1
  }
  # 先完整解压并验证，成功后再替换目标，避免备份损坏时把现有目录清空。
  if ! tar -C "$restore_tmp" -xzf "$BK_FILE" 2>/dev/null; then
    rm -rf "$restore_tmp"
    warn "备份解压失败，目标目录保持原状；请手动从 $BK_FILE 恢复"
    return 1
  fi
  # 清空失败时不能继续复制并宣称「已回滚」：残留文件会与新备份混合，
  # 站点处于新旧混杂状态，比明确失败更难排查。
  if ! find "$TARGET_DIR" -mindepth 1 -maxdepth 1 -exec rm -rf -- {} + 2>/dev/null; then
    rm -rf "$restore_tmp"
    warn "清空目标目录失败，目标可能处于部分删除状态；请手动从 $BK_FILE 恢复"
    return 1
  fi
  if ! cp -a "$restore_tmp/." "$TARGET_DIR/" 2>/dev/null; then
    warn "回滚复制不完整，请手动从 $BK_FILE 恢复"
  else
    ok "已回滚到发布前状态"
  fi
  rm -rf "$restore_tmp"
}

say "发布 $SOURCE_DIR -> $TARGET_DIR"

if command -v rsync >/dev/null 2>&1; then
  if ! rsync -a --delete --delay-updates \
      --exclude='.git/' --exclude='.DS_Store' --exclude='.well-known/' \
      --chmod=D755,F644 "$SOURCE_DIR/" "$TARGET_DIR/"; then
    restore_backup
    write_status "failed" "rsync failed"
    exit 1
  fi
else
  # 无 rsync 的兜底：备份 -> 清空 -> 复制 -> 还原 .well-known
  # .well-known 里是 ACME HTTP 校验文件，下面清空目标前必须先完整暂存。
  # 暂存失败要立即中止（此时目标尚未改动），不能静默丢弃，否则证书续期会失败。
  WELL_TMP=""
  if [[ -d "$TARGET_DIR/.well-known" ]]; then
    WELL_TMP="$(mktemp -d 2>/dev/null)" \
      || WELL_TMP="$(mktemp -d "$BACKUP_DIR/well.XXXXXX" 2>/dev/null)" \
      || WELL_TMP=""
    [[ -n "$WELL_TMP" ]] || die "无法创建 .well-known 暂存目录，已中止发布（目标目录未改动）"
    if ! cp -a "$TARGET_DIR/.well-known/." "$WELL_TMP/" 2>/dev/null; then
      rm -rf "$WELL_TMP"
      die "暂存 .well-known 失败，已中止发布（目标目录未改动）"
    fi
  fi
  # 清理目标（保留 .git，与 rsync 分支 --exclude='.git/' 的保护语义一致）：
  # 历史实现在这里连 .git 一起删除，导致未装 rsync 的机器上「git 部署站点」的
  # 版本库被清空，与脚本头部「默认保留 .git」的承诺相反。
  if ! find "$TARGET_DIR" -mindepth 1 -maxdepth 1 ! -name '.git' -exec rm -rf -- {} + 2>/dev/null; then
    restore_backup
    write_status "failed" "clean target failed"
    exit 1
  fi
  if ! cp -a "$SOURCE_DIR/." "$TARGET_DIR/"; then
    restore_backup
    write_status "failed" "cp failed"
    exit 1
  fi
  if [[ -n "$WELL_TMP" && -d "$WELL_TMP" ]]; then
    # 回写失败说明 ACME 校验目录没保住，按发布失败回滚，避免留下缺文件的站点根。
    if ! cp -a "$WELL_TMP/." "$TARGET_DIR/.well-known/" 2>/dev/null; then
      rm -rf "$WELL_TMP"
      restore_backup
      write_status "failed" "restore .well-known failed"
      exit 1
    fi
    rm -rf "$WELL_TMP"
  fi
fi

if [[ ! -f "$TARGET_DIR/index.html" ]]; then
  restore_backup
  write_status "failed" "index.html missing after publish"
  exit 1
fi

# 还原属主（仅 root 有意义；非 root 时文件本就属于执行者）。
if [[ -n "$TARGET_OWNER" && "$(id -u)" -eq 0 ]]; then
  if chown -R "$TARGET_OWNER" "$TARGET_DIR" 2>/dev/null; then
    say "已还原站点文件属主：$TARGET_OWNER"
  else
    warn "无法还原站点文件属主（$TARGET_OWNER），站点用户可能无法写入"
  fi
fi

# 清理旧备份，只保留最近 KEEP 份
if [[ "$KEEP" -gt 0 ]]; then
  # shellcheck disable=SC2012
  ls -1t "$BACKUP_DIR"/*.tar.gz 2>/dev/null | tail -n +$((KEEP + 1)) | while read -r old; do
    [[ -n "$old" ]] && rm -f "$old"
  done
fi

write_status "success" "published to $TARGET_DIR"
say "站点已同步：$TARGET_DIR（备份：$BK_FILE）"
