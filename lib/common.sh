#!/usr/bin/env bash
#
# lib/common.sh — install.sh / upgrade.sh / uninstall.sh / dns.sh / mirror.sh 的共享函数库
#
# 提供：
#   - 统一日志（log / ok / warn / die / info）
#   - 命令与工具前置检查（need_cmd / ensure_json_tool）
#   - HTTP 探测（http_code / http_ok）
#   - /etc/docker/daemon.json 的**安全合并**写入（daemon_json_set / daemon_json_del / daemon_json_get）
#   - 备份与还原原语（backup_path / restore_latest）
#   - docker 重启需求标记（mark_restart_docker / consume_restart_docker）
#   - 安装模式识别（mode_detect / mode_compose_file / mode_write）
#
# 设计约束：
#   - 兼容 bash 4.2（CentOS 7），不使用 bash 5 特性
#   - 被 source，不直接执行任何副作用
#   - daemon.json 只允许"合并"，绝不整体覆盖（宿主机常已有 registry-mirrors / log-driver 等配置）
#
# shellcheck shell=bash

# 防止重复 source
[[ -n "${_KANGLE_COMMON_LOADED:-}" ]] && return 0
_KANGLE_COMMON_LOADED=1

# ───────────────────────── 日志 ─────────────────────────
# 各调用脚本可通过设置 LOG_TAG 改变前缀
LOG_TAG="${LOG_TAG:-net}"

if ! declare -F log >/dev/null 2>&1; then
  # 重要：状态日志必须写到 stderr，绝不能写 stdout。
  # 否则任何 `$(func)` 命令替换都会把日志行吞进返回值，导致下游解析出错
  # （实测：select_registry_mirror 内部调用 ok/info 打到 stdout，被 `m="$(...)"` 捕获，
  #  使 daemon_json_set 拿到形如 "[ ok ] ...\nhttps://..." 的非法 JSON，registry 加速写入被静默跳过）。
  log()  { echo -e "\033[1;36m[$LOG_TAG]\033[0m $*" >&2; }
  ok()   { echo -e "\033[1;32m[ ok ]\033[0m $*" >&2; }
  warn() { echo -e "\033[1;33m[warn]\033[0m $*" >&2; }
  info() { echo -e "       $*" >&2; }
  die()  { echo -e "\033[1;31m[error]\033[0m $*" >&2; exit 1; }
fi

# info 必须单独判断，不能塞进上面的整块：install.sh 等入口脚本会先自行定义
# log/ok/warn/die 再 source 本文件，使整块被跳过，info 随之缺失；lib/panel.sh
# 在「管理员口令含特殊字符」分支调用 info 时会报 "info: command not found"。
# 已有自定义 info 时不覆盖。
if ! declare -F info >/dev/null 2>&1; then
  info() { echo -e "       $*" >&2; }
fi

# ───────────────────────── 状态目录 ─────────────────────────
STATE_DIR="${STATE_DIR:-/var/lib/nextpanel}"
RESTART_FLAG="$STATE_DIR/.need-docker-restart"

ensure_state_dir() { mkdir -p "$STATE_DIR" 2>/dev/null || true; }

# ───────────────────────── 命令检查 ─────────────────────────
need_cmd() {
  # $1=命令；缺失则返回 1（不退出，交由调用方决定）
  command -v "$1" >/dev/null 2>&1
}

require_root() {
  [[ "${EUID:-$(id -u)}" -eq 0 ]] || die "请以 root 运行本脚本（需要修改系统级配置）。"
}

# 解析容器内的 PHP 可执行文件。
# 镜像只提供 /usr/bin/php74（没有通用的 php 命令）：宿主脚本若固定写 `php`，
# docker exec 会直接 "executable file not found"，表现为 np.sh / cdn.sh 全部功能不可用。
# 与 kangle/entrypoint.sh、lib/panel.sh 的探测顺序保持一致；可用 NEXPANEL_PHP_BIN（兼容旧 KANGLE_PHP_BIN）覆盖。
container_php_bin() {
  local container="${1:-nextpanel}" cand
  local _pb="${NEXPANEL_PHP_BIN:-${KANGLE_PHP_BIN:-}}"
  if [[ -n "$_pb" ]]; then
    printf '%s' "$_pb"
    return 0
  fi
  for cand in /usr/bin/php74 /usr/bin/php; do
    if docker exec "$container" test -x "$cand" >/dev/null 2>&1; then
      printf '%s' "$cand"
      return 0
    fi
  done
  # 兜底：容器不可用时仍返回 php，调用方会在执行时报出明确错误
  printf 'php'
}

# 打印脚本头部注释作为 --help 内容（截止到 set -euo pipefail 之前）。
# 各入口脚本统一用它，避免 sed 行号范围随注释增删而失准。
help_header() {
  local file="${1:-$0}"
  awk 'NR>2 { if ($0 ~ /^set -euo pipefail/) exit; sub(/^# ?/, ""); print }' "$file"
}

# ───────────────────────── HTTP 探测 ─────────────────────────
http_code() {
  # $1=URL, $2=超时秒数(默认 8)；输出 HTTP 状态码，失败输出 000
  #
  # -L（跟随重定向）是**必需**的，不是可选项。实测（CentOS 7 真机，2026-09）：
  #   探测归档源时传入的是**目录 URL 且不带尾斜杠**（如
  #   https://vault.centos.org/7.9.2009/os/x86_64 ），绝大多数 http 服务器会返回
  #   301 → 目标目录。原实现不带 -L，拿到 301 后 ^2xx$ 判定失败，导致
  #   mirror.sh 在所有候选源**实际都可用**的情况下误报"未能定位可用的 yum 归档源"，
  #   使 EOL 换源（v3 的 P0 能力）在 centos/centos-stream/rhel/epel 上全部失效。
  #   加 -L 后同一 URL 返回 200，候选可被正确选中。
  local url="$1" to="${2:-8}" code
  # curl 失败时可能仍向 stdout 写了部分内容（如 "000"），这里先收集再兜底，
  # 避免 `curl ... || printf 000` 把失败输出与兜底值拼成 "000000"。
  code="$(curl -sL -o /dev/null -m "$to" -w "%{http_code}" "$url" 2>/dev/null)" || code=""
  printf '%s' "${code:-000}"
}

http_ok() {
  # 2xx 视为成功
  local c; c="$(http_code "$1" "${2:-8}")"
  [[ "$c" =~ ^2[0-9][0-9]$ ]]
}

http_body() {
  # 输出响应体（用于探测 manifest 是否非空）
  curl -s -m "${2:-10}" "$1" 2>/dev/null || true
}

# ───────────────────────── 通用文本 / 文件原语 ─────────────────────────
# JSON 字符串字段转义（不用于构造整个文档；仅用于 printf 拼装小对象）
json_escape() {
  local s="${1:-}"
  s="${s//\\/\\\\}"
  s="${s//\"/\\\"}"
  s="${s//$'\n'/\\n}"
  s="${s//$'\r'/\\r}"
  s="${s//$'\t'/\\t}"
  printf '%s' "$s"
}

# 原子写文件：stdin -> 同目录临时文件 -> chmod -> rename
# 用法：printf '%s\n' "$content" | atomic_write /path/file 0644
atomic_write() {
  local path="$1" mode="${2:-0644}" dir tmp
  dir="$(dirname "$path")"
  mkdir -p "$dir" 2>/dev/null || return 1
  tmp="$(mktemp "$dir/.tmp.XXXXXX" 2>/dev/null)" || return 1
  if ! cat >"$tmp"; then
    rm -f "$tmp"
    return 1
  fi
  chmod "$mode" "$tmp" 2>/dev/null || true
  if ! mv -f "$tmp" "$path" 2>/dev/null; then
    rm -f "$tmp"
    return 1
  fi
  return 0
}

# 读取 .env 中的键（只读，不执行文件内容）
dotenv_get() {
  local key="$1" file="${2:-.env}" line
  [[ -f "$file" ]] || return 0
  line="$(grep -E "^[[:space:]]*${key}=" "$file" 2>/dev/null | tail -1 || true)"
  [[ -n "$line" ]] || return 0
  line="${line#*=}"
  line="${line%$'\r'}"
  line="${line%\"}"
  line="${line#\"}"
  line="${line%\'}"
  line="${line#\'}"
  printf '%s' "$line"
}

# env_truthy <value>：1/true/yes/on（不区分大小写）视为开启，其余（0/false/no/off/空）视为关闭。
# 统一 install.sh / np.sh / np-auto-update.sh 对 AUTO_UPDATE 等开关的判定口径，
# 避免 AUTO_UPDATE=false 在某个入口被当成「开启」。
env_truthy() {
  case "${1:-}" in
    1|[Tt][Rr][Uu][Ee]|[Yy][Ee][Ss]|[Oo][Nn]) return 0 ;;
  esac
  return 1
}

# 原子写入 / 更新 .env 中的键（保留其它行；值按原样写入，用于 0/1、HH:MM 等简单值）
dotenv_set() {
  local key="$1" val="$2" file="${3:-.env}" dir tmp
  [[ -f "$file" ]] || return 1
  dir="$(dirname "$file")"
  tmp="$(mktemp "$dir/.env.tmp.XXXXXX" 2>/dev/null)" || return 1
  {
    grep -v -E "^[[:space:]]*${key}[[:space:]]*=" "$file" 2>/dev/null || true
    printf '%s=%s\n' "$key" "$val"
  } >"$tmp" || {
    rm -f "$tmp"
    return 1
  }
  # .env 含口令，临时文件与最终文件都保持 0600
  chmod 600 "$tmp" 2>/dev/null || true
  if ! mv -f "$tmp" "$file" 2>/dev/null; then
    rm -f "$tmp"
    return 1
  fi
  return 0
}

# ───────────────────────── JSON 工具保障 ─────────────────────────
# daemon.json 必须"合并"写入，因此需要 jq 或 python3。
# 两者皆无时尝试安装（此时系统源应已由 mirror.sh 修好）；仍失败则 fail-closed。
ensure_json_tool() {
  need_cmd jq && { echo jq; return 0; }
  need_cmd python3 && { echo python3; return 0; }
  # CentOS 7 等老系统默认只有 python2（命令名 python，无 python3）。json 标准库自 2.6 起即存在，
  # 下方 heredoc 在 py2 / py3 下均可用，故这里也认 python2，避免在仅有 python2 的机器上
  # daemon.json 写入被静默跳过（Bug C：原实现只认 python3，导致 CentOS 7 上 registry-mirrors 写不进去）。
  need_cmd python && { echo python; return 0; }

  warn "未检测到 jq / python3 / python，尝试安装（用于安全合并 /etc/docker/daemon.json）..."
  if need_cmd apt-get; then
    apt-get install -y jq >/dev/null 2>&1 && need_cmd jq && { echo jq; return 0; }
    apt-get install -y python3 >/dev/null 2>&1 && need_cmd python3 && { echo python3; return 0; }
  elif need_cmd dnf; then
    dnf install -y jq >/dev/null 2>&1 && need_cmd jq && { echo jq; return 0; }
    dnf install -y python3 >/dev/null 2>&1 && need_cmd python3 && { echo python3; return 0; }
  elif need_cmd yum; then
    yum install -y jq >/dev/null 2>&1 && need_cmd jq && { echo jq; return 0; }
    yum install -y python3 >/dev/null 2>&1 && need_cmd python3 && { echo python3; return 0; }
  fi
  return 1
}

# ───────────────────────── daemon.json 安全合并 ─────────────────────────
DAEMON_JSON="${DAEMON_JSON:-/etc/docker/daemon.json}"

daemon_json_init() {
  mkdir -p "$(dirname "$DAEMON_JSON")" 2>/dev/null || return 1
  if [[ ! -s "$DAEMON_JSON" ]]; then
    printf '{}\n' > "$DAEMON_JSON" 2>/dev/null || return 1
  fi
  return 0
}

daemon_json_backup() {
  [[ -s "$DAEMON_JSON" ]] || return 0
  local ts; ts="$(date '+%Y%m%d-%H%M%S')"
  # cp 失败必须回传：调用方需要据此决定是继续写 daemon.json（之后无法还原原配置）
  # 还是中止；历史实现无论成败都返回 0。
  if ! cp -a "$DAEMON_JSON" "${DAEMON_JSON}.bak.$ts" 2>/dev/null; then
    return 1
  fi
  echo "${DAEMON_JSON}.bak.$ts"
}

daemon_json_set() {
  # $1=键名（如 dns / registry-mirrors）
  # $2=**合法 JSON 值**（如 '["223.5.5.5","1.1.1.1"]'）
  # 语义：合并。已有其它键保持不变。成功返回 0，失败返回 1（不改动原文件）。
  local key="$1" val="$2" tool tmp

  daemon_json_init || return 1
  # 备份失败则不写：daemon.json 可能已有用户自定义配置，写入后无法还原。
  if ! daemon_json_backup >/dev/null 2>&1; then
    warn "备份 $DAEMON_JSON 失败（磁盘/权限），已跳过写入以避免无法还原原配置"
    return 1
  fi

  tool="$(ensure_json_tool)" || return 1

  if [[ "$tool" == "jq" ]]; then
    tmp="$(mktemp)" || return 1
    if jq --argjson v "$val" ". + {(\$k): \$v}" --arg k "$key" "$DAEMON_JSON" >"$tmp" 2>/dev/null \
       && [[ -s "$tmp" ]] && jq -e . "$tmp" >/dev/null 2>&1; then
      local mode="644"
      mode="$(stat -c '%a' "$DAEMON_JSON" 2>/dev/null || echo 644)"
      if atomic_write "$DAEMON_JSON" "$mode" < "$tmp"; then
        rm -f "$tmp"; return 0
      fi
    fi
    rm -f "$tmp"
    return 1
  fi

  # python 路径（python3 或 python2，由 ensure_json_tool 返回的工具名决定）
  if "$tool" - "$DAEMON_JSON" "$key" "$val" <<'PY'
import json, sys, os, io
path, key, raw = sys.argv[1], sys.argv[2], sys.argv[3]
try:
    val = json.loads(raw)
except Exception:
    sys.exit(1)
# 读取既有配置必须 fail-closed：语法错误若被当成 {} 处理，会把用户手写的
# data-root / insecure-registries 等配置整体覆盖掉，docker 直接起不来。
try:
    with io.open(path, 'r', encoding='utf-8') as f:
        data = json.load(f) if os.path.getsize(path) else {}
except Exception:
    sys.exit(1)
if not isinstance(data, dict):
    sys.exit(1)
data[key] = val
try:
    mode = os.stat(path).st_mode & 0o777
except OSError:
    mode = 0o644
tmp = path + '.tmp'
try:
    # io.open 在 python2 / python3 下都支持 encoding：
    # python2 的内置 open 不认 encoding，旧写法会抛异常并走到 data={} 分支。
    with io.open(tmp, 'w', encoding='utf-8') as f:
        json.dump(data, f, indent=2, ensure_ascii=False)
        f.write(u'\n')
    os.chmod(tmp, mode)
    # python2 没有 os.replace；同分区 os.rename 覆盖既有文件即为原子替换。
    os.rename(tmp, path)
except Exception:
    try:
        os.unlink(tmp)
    except OSError:
        pass
    sys.exit(1)
PY
  then
    return 0
  fi
  return 1
}

daemon_json_del() {
  # 删除指定键（用于 --restore）
  local key="$1" tool tmp
  [[ -s "$DAEMON_JSON" ]] || return 0
  tool="$(ensure_json_tool)" || return 1

  if [[ "$tool" == "jq" ]]; then
    tmp="$(mktemp)" || return 1
    if jq "del(.[\"$key\"])" "$DAEMON_JSON" >"$tmp" 2>/dev/null && [[ -s "$tmp" ]]; then
      local mode="644"
      mode="$(stat -c '%a' "$DAEMON_JSON" 2>/dev/null || echo 644)"
      if atomic_write "$DAEMON_JSON" "$mode" < "$tmp"; then
        rm -f "$tmp"; return 0
      fi
    fi
    rm -f "$tmp"; return 1
  fi

  "$tool" - "$DAEMON_JSON" "$key" <<'PY'
import json, sys, os, io
path, key = sys.argv[1], sys.argv[2]
# 解析失败时 fail-closed：既不能假装删除成功，也不能用空对象覆盖原文件。
try:
    with io.open(path, 'r', encoding='utf-8') as f:
        data = json.load(f) if os.path.getsize(path) else {}
except Exception:
    sys.exit(1)
if not isinstance(data, dict):
    sys.exit(1)
if key in data:
    data.pop(key)
    try:
        mode = os.stat(path).st_mode & 0o777
    except OSError:
        mode = 0o644
    tmp = path + '.tmp'
    try:
        with io.open(tmp, 'w', encoding='utf-8') as f:
            json.dump(data, f, indent=2, ensure_ascii=False)
            f.write(u'\n')
        os.chmod(tmp, mode)
        os.rename(tmp, path)
    except Exception:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        sys.exit(1)
PY
}

daemon_json_get() {
  # 输出指定键的 JSON 值（不存在则空）
  [[ -s "$DAEMON_JSON" ]] || return 0
  if need_cmd jq; then
    jq -c --arg k "$1" '.[$k] // empty' "$DAEMON_JSON" 2>/dev/null || true
    return 0
  fi
  # python3 / python2 皆可（json 标准库自 2.6 起存在）
  local py=
  if need_cmd python3; then py=python3
  elif need_cmd python; then py=python
  else return 0
  fi
  "$py" - "$DAEMON_JSON" "$1" <<'PY'
import json, sys, os, io
path, key = sys.argv[1], sys.argv[2]
try:
    # 必须用 io.open：python2 的内置 open 不接受 encoding 关键字，
    # 会抛 TypeError 被下面 except 吞掉 → CentOS 7 上此处永远返回空。
    with io.open(path, 'r', encoding='utf-8') as f:
        data = json.load(f) if os.path.getsize(path) else {}
    if isinstance(data, dict) and key in data:
        print(json.dumps(data[key], ensure_ascii=False))
except Exception:
    pass
PY
}

# ───────────────────────── docker 重启标记 ─────────────────────────
# 多个脚本都可能写 daemon.json，但只允许重启一次：
# 各脚本只"打标记"，由 install.sh 统一消费。
mark_restart_docker() {
  ensure_state_dir
  # 标记写不进去时（STATE_DIR 只读 / 磁盘满）必须告警：调用方随后会打印「已标记待重启」，
  # 而 install.sh 统一消费标记时会直接跳过，daemon.json 的改动永远不生效。
  if ! : > "$RESTART_FLAG" 2>/dev/null; then
    warn "无法写入 Docker 重启标记 $RESTART_FLAG（磁盘/权限）；daemon.json 变更可能不会自动生效，请手动重启 docker"
    return 1
  fi
  return 0
}

consume_restart_docker() {
  # 若被标记则重启 docker 一次，并清除标记。返回 0=已重启/无需重启，1=重启失败
  if [[ ! -f "$RESTART_FLAG" ]]; then
    return 0
  fi
  rm -f "$RESTART_FLAG" 2>/dev/null || true
  log "应用 Docker 配置变更（重启 docker 守护进程，将中断容器）..."
  if need_cmd systemctl && systemctl restart docker >/dev/null 2>&1; then
    ok "docker 已重启"
    return 0
  fi
  if service docker restart >/dev/null 2>&1; then
    ok "docker 已重启（service）"
    return 0
  fi
  # 重启失败时把标记写回：daemon.json 的改动尚未生效，后续 install.sh / reconcile
  # 重试时仍应消费该标记，否则「改了配置却没重启」会被永久遗忘。
  mark_restart_docker
  warn "docker 重启失败，已保留重启标记，请手动执行: systemctl restart docker"
  return 1
}

# ───────────────────────── 备份 / 还原原语 ─────────────────────────
backup_path() {
  # $1=路径；备份到 ${STATE_DIR}，回显备份文件路径
  #
  # 幂等：同一路径只保留「首次修改前」的一份备份。mirror.sh 可在重装 / 升级 /
  # 多次换源时重复执行，若每次都以当前（已修改）内容覆盖备份，--restore 会把
  # 系统源还原成上一次的镜像源，而不是用户最初的原始源。
  local src="$1"
  [[ -e "$src" ]] || return 1
  ensure_state_dir
  local base ts dst existing
  base="$(basename "$src")"
  existing="$(ls -1tr "$STATE_DIR/${base}.bak."* 2>/dev/null | head -1 || true)"
  if [[ -n "$existing" ]]; then
    echo "$existing"
    return 0
  fi
  ts="$(date '+%Y%m%d-%H%M%S')"
  dst="$STATE_DIR/${base}.bak.$ts"
  cp -a "$src" "$dst" 2>/dev/null || return 1
  echo "$dst"
}

# restore_latest <path>
# 把 backup_path 保存的**最早**一份备份还原回原路径（首次修改前的原始内容）。
# 不能取最新：重复执行换源 / 修改会堆积多份备份，最新那份可能已是修改后的内容。
# 先复制到同目录临时名，成功后再替换原路径：避免复制失败（磁盘满/权限）时
# 原文件/目录已被删除，导致 apt/yum 等立即不可用。
restore_latest() {
  local src="${1:-}" base bak tmp
  [[ -n "$src" ]] || return 1
  base="$(basename "$src")"
  bak="$(ls -1tr "$STATE_DIR/${base}.bak."* 2>/dev/null | head -1 || true)"
  [[ -n "$bak" ]] || return 1
  tmp="${src}.ep-restore.$$"
  rm -rf "$tmp" 2>/dev/null || true
  cp -a "$bak" "$tmp" 2>/dev/null || { rm -rf "$tmp" 2>/dev/null || true; return 1; }
  if [[ -d "$src" && ! -L "$src" ]]; then
    # 目录无法被 mv 直接覆盖：先改名挪走旧目录，新目录落位失败时再挪回，
    # 避免「先 rm -rf 原目录、随后 mv 失败」把原内容彻底删除。
    local old="${src}.ep-old.$$"
    rm -rf "$old" 2>/dev/null || true
    if ! mv "$src" "$old" 2>/dev/null; then
      rm -rf "$tmp" 2>/dev/null || true
      return 1
    fi
    if mv "$tmp" "$src" 2>/dev/null; then
      rm -rf "$old" 2>/dev/null || true
    else
      mv "$old" "$src" 2>/dev/null || true
      rm -rf "$tmp" 2>/dev/null || true
      return 1
    fi
  else
    # 文件 / 软链：同目录 mv 是原子替换，失败时原路径保持不变。
    if ! mv -f "$tmp" "$src" 2>/dev/null; then
      rm -rf "$tmp" 2>/dev/null || true
      return 1
    fi
  fi
  return 0
}

# prune_backups <dir> <keep> [pattern]
# 按修改时间仅保留最近 keep 个匹配文件，并同步删除同名 .sha256。
# 用于升级备份与站点发布备份，避免定时自动更新把磁盘累积占满。
prune_backups() {
  local dir="$1" keep="$2" pattern="${3:-upgrade-backup-*.tar.gz}" f
  [[ -d "$dir" ]] || return 0
  [[ "$keep" =~ ^[0-9]+$ ]] || return 0
  (( keep > 0 )) || return 0
  # 备份文件名由脚本生成（无空格/换行），ls -1t 可安全按 mtime 倒序。
  while IFS= read -r f; do
    [[ -n "$f" ]] || continue
    rm -f -- "$f" "$f.sha256"
  done < <(ls -1t "$dir"/$pattern 2>/dev/null | tail -n +$((keep + 1)))
}

# ───────────────────────── 版本比较 ─────────────────────────
# 带超时的 git fetch：网络黑洞/DNS 挂起时，避免定时任务或升级流程长时间阻塞。
# 超时秒数可用 GIT_FETCH_TIMEOUT 覆盖（默认 180）。
git_fetch_timeout() {
  local secs="${GIT_FETCH_TIMEOUT:-}"
  if [[ -z "$secs" ]] && declare -F dotenv_get >/dev/null 2>&1; then
    secs="$(dotenv_get GIT_FETCH_TIMEOUT .env 2>/dev/null || true)"
  fi
  secs="${secs:-180}"
  [[ "$secs" =~ ^[0-9]+$ ]] || secs=180
  if need_cmd timeout; then
    timeout "$secs" git fetch "$@"
  else
    git fetch "$@"
  fi
}

ver_major() { # 取版本号主版本
  printf '%s' "${1%%.*}"
}

# ───────────────────────── 输入校验 ─────────────────────────
is_ipv4() {
  local ip="$1" IFS=. a b c d o
  [[ "$ip" =~ ^[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}$ ]] || return 1
  read -r a b c d <<< "$ip"
  for o in "$a" "$b" "$c" "$d"; do
    # 前导零必须四个字节一起拒绝：不仅与 dns.sh 的校验口径一致，
    # 也避免后续算术把 017 当八进制（=15）导致网段判定错误。
    [[ "$o" == 0* && ${#o} -gt 1 ]] && return 1
    (( 10#$o >= 0 && 10#$o <= 255 )) || return 1
  done
  return 0
}

# 私网 / 保留地址判定（用于"锁定前二次确认"，避免锁死内网 DNS）
is_private_ipv4() {
  local ip="$1" IFS=. a b
  is_ipv4 "$ip" || return 1
  read -r a b _ _ <<< "$ip"
  case "$a" in
    10) return 0 ;;
    192) [[ "$b" == 168 ]] && return 0 ;;
    172) (( b >= 16 && b <= 31 )) && return 0 ;;
    127) return 0 ;;
    169) [[ "$b" == 254 ]] && return 0 ;;   # link-local
  esac
  # CGNAT 100.64.0.0/10
  [[ "$a" == 100 ]] && (( b >= 64 && b <= 127 )) && return 0
  return 1
}

# ───────────────────────── 安装模式（full / cdn）─────────────────────────
#   full：全量 —— 引擎核心 + NextPanel + MySQL + 网站环境（默认，与 v2 行为一致）
#   cdn ：仅 CDN —— 保留面板与 CDN 全部能力，不安装 MySQL / php-fpm / phpMyAdmin
#
# 判定顺序：项目根 .install_mode 文件 → .env 中的 KANGLE_MODE → 回落 full。
#
# ⚠️ 为什么缺失时回落 full 而不是 cdn：v3 之前的所有存量部署都没有模式标记，
#    若回落为 cdn，upgrade.sh 会加载 docker-compose.cdn.yml 而不含 mysql，
#    导致升级后数据库容器消失 —— 这是不可逆的数据可用性事故。
#    回落 full 的最坏情况是"多装了网站环境"，属于可恢复的一侧。
#
# 注意：以下函数依赖当前工作目录为项目根（调用方均先 cd 到 PROJECT_DIR）。
MODE_FILE="${MODE_FILE:-.install_mode}"

mode_detect() {
  local m=""
  if [[ -f "$MODE_FILE" ]]; then
    # 大小写归一：手工编辑 / Windows 编辑保留的 "CDN" 若按原样比较会回落 full，
    # 升级时错误拉起 MySQL，属于数据可用性风险，故统一转小写。
    m="$(tr -d '[:space:]' < "$MODE_FILE" 2>/dev/null | tr '[:upper:]' '[:lower:]' || true)"
  fi
  if [[ -z "$m" && -f .env ]]; then
    m="$(dotenv_get KANGLE_MODE .env | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')"
  fi
  case "$m" in
    full|cdn) printf '%s\n' "$m" ;;
    *) printf 'full\n' ;;
  esac
}

# 输出该模式对应的 compose 主文件名（不带 -f，便于调用方用数组拼接）
mode_compose_file() {
  if [[ "$(mode_detect)" == "cdn" ]]; then
    printf 'docker-compose.cdn.yml\n'
  else
    printf 'docker-compose.yml\n'
  fi
}

# 持久化模式标记（install.sh 切换模式时使用）
mode_write() {
  local m="$1"
  case "$m" in
    full|cdn) ;;
    *) warn "未知安装模式: $m（仅支持 full / cdn）"; return 1 ;;
  esac
  printf '%s\n' "$m" | atomic_write "$MODE_FILE" 0644
}

# ───────────────────────── 交互 ─────────────────────────
confirm_yn() {
  # $1=提示语, $2=默认值(y/N)，返回 0 表示确认
  local prompt="$1" def="${2:-N}" ans
  if [[ "${ASSUME_YES:-0}" -eq 1 ]]; then return 0; fi
  read -r -p "$prompt [${def}]: " ans || true
  ans="${ans:-$def}"
  [[ "$ans" =~ ^[Yy]$ ]]
}
