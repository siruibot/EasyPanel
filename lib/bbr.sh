#!/usr/bin/env bash
#
# lib/bbr.sh — TCP BBR 自动检测 / 自适应 / 自动优化
#
# 目标：
#   - 自动判断内核、模块、虚拟化与写入权限，能力不足时明确说明原因而不是硬写
#   - 自动选择可用的队列算法（fq -> fq_codel），按内存自适应缓冲区
#   - 配置写入 /etc/sysctl.d 与 /etc/modules-load.d，重启后仍生效
#   - 保留首次优化前的参数，支持一键回滚
#
# 被 source，不直接执行副作用。依赖 lib/common.sh 的日志与 atomic_write。
#
# shellcheck shell=bash

# 允许测试或调用方覆盖路径（默认系统路径）
BBR_SYSCTL_FILE="${BBR_SYSCTL_FILE:-/etc/sysctl.d/99-easypanel-bbr.conf}"
BBR_MODULE_FILE="${BBR_MODULE_FILE:-/etc/modules-load.d/easypanel-bbr.conf}"
BBR_PREV_FILE="${BBR_PREV_FILE:-${STATE_DIR:-/var/lib/kangle-net}/bbr.prev}"
BBR_STATUS_FILE="${BBR_STATUS_FILE:-${STATE_DIR:-/var/lib/kangle-net}/bbr.status}"

# 比较内核版本：bbr_kernel_ge <release> <major> <minor>
bbr_kernel_ge() {
  local rel="${1:-$(uname -r)}" want_major="${2:-4}" want_minor="${3:-9}"
  local major minor rest
  major="${rel%%.*}"
  rest="${rel#*.}"
  minor="${rest%%.*}"
  minor="${minor%%-*}"
  [[ "$major" =~ ^[0-9]+$ ]] || major=0
  [[ "$minor" =~ ^[0-9]+$ ]] || minor=0
  (( major > want_major || (major == want_major && minor >= want_minor) ))
}

# 内核 >= 4.9 才支持 BBR（保留旧函数名，兼容已有调用）
bbr_kernel_supported() { bbr_kernel_ge "$(uname -r)" 4 9; }
kernel_supports_bbr() { bbr_kernel_supported; }

bbr_virt() {
  local v=""
  if command -v systemd-detect-virt >/dev/null 2>&1; then
    v="$(systemd-detect-virt 2>/dev/null || true)"
  fi
  if [[ -z "$v" || "$v" == "none" ]]; then
    [[ -e /proc/user_beancounters ]] && v="openvz" || v="${v:-none}"
  fi
  printf '%s' "$v"
}

bbr_cc_available() {
  cat /proc/sys/net/ipv4/tcp_available_congestion_control 2>/dev/null || true
}

bbr_module_available() {
  grep -qw 'bbr' /proc/sys/net/ipv4/tcp_available_congestion_control 2>/dev/null && return 0
  # modinfo 不需要 root，可判断模块是否随内核提供；历史上直接 `modprobe -n`，
  # 非 root 执行 security.sh --check 时必然失败，会把「可用但未加载」误报为不可用。
  command -v modinfo >/dev/null 2>&1 && modinfo tcp_bbr >/dev/null 2>&1 && return 0
  command -v modprobe >/dev/null 2>&1 && modprobe -n tcp_bbr >/dev/null 2>&1
}

bbr_sysctl_writable() {
  [[ -w /proc/sys/net/ipv4/tcp_congestion_control ]]
}

# 按内存自适应缓冲区上限（KB）。返回整数，便于单测。
bbr_buffer_max_kb() {
  local mb="${1:-0}"
  [[ "$mb" =~ ^[0-9]+$ ]] || mb=0
  if (( mb < 1024 )); then
    echo 16384
  elif (( mb < 4096 )); then
    echo 32768
  else
    echo 65536
  fi
}

# 从可用队列列表中选择：fq > fq_codel > pfifo_fast
bbr_choose_qdisc() {
  local avail=" $* " q
  for q in fq fq_codel pfifo_fast; do
    [[ "$avail" == *" $q "* ]] && { echo "$q"; return 0; }
  done
  echo pfifo_fast
}

# 采集当前状态，结果放在 BBR_* 变量中（只读）
bbr_detect() {
  BBR_KERNEL="$(uname -r)"
  BBR_VIRT="$(bbr_virt)"
  BBR_CC_CURRENT="$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null || echo unknown)"
  BBR_QDISC_CURRENT="$(sysctl -n net.core.default_qdisc 2>/dev/null || echo unknown)"
  BBR_CC_AVAILABLE="$(bbr_cc_available)"
  BBR_MEM_MB="$(awk '/^MemTotal:/{printf "%d", $2/1024}' /proc/meminfo 2>/dev/null || echo 0)"
  BBR_BUFFER_KB="$(bbr_buffer_max_kb "$BBR_MEM_MB")"
  BBR_SUPPORTED=0
  BBR_REASON=""

  if ! bbr_kernel_supported; then
    BBR_REASON="内核 ${BBR_KERNEL} 低于 4.9，不支持 TCP BBR"
  elif [[ "$BBR_VIRT" == "openvz" ]]; then
    BBR_REASON="OpenVZ 宿主机不允许容器修改拥塞控制算法"
  elif ! bbr_sysctl_writable; then
    BBR_REASON="当前环境不允许修改 net.ipv4.tcp_congestion_control（非 root / 容器 / 只读 sysctl）"
  elif ! bbr_module_available; then
    BBR_REASON="tcp_bbr 模块不可用（内核未编译且无法加载）"
  else
    BBR_SUPPORTED=1
  fi
}

bbr_effective() {
  [[ "$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null || true)" == "bbr" ]]
}

bbr_persisted() {
  [[ -f "$BBR_SYSCTL_FILE" ]] && grep -q 'tcp_congestion_control[[:space:]]*=[[:space:]]*bbr' "$BBR_SYSCTL_FILE" 2>/dev/null
}

# 生成 BBR 持久化配置：$1=缓冲上限 KB，$2=队列算法
bbr_sysctl_body() {
  local max_kb="${1:-32768}" qdisc="${2:-fq}" bytes
  [[ "$max_kb" =~ ^[0-9]+$ ]] || max_kb=32768
  # 队列算法只接受已知值：设置失败时调用方可能把 "unknown" 传进来，
  # 直接写进 sysctl 文件会让开机 sysctl -p 报错并丢掉整块配置。
  case "$qdisc" in
    fq|fq_codel|pfifo_fast) ;;
    *) qdisc="fq" ;;
  esac
  bytes=$(( max_kb * 1024 ))
  cat <<EOF
# 由 EasyPanel security.sh / bbr.sh 自动生成（可删除后执行 --bbr --revert）
# 实测内核: $(uname -r)
net.core.default_qdisc = ${qdisc}
net.ipv4.tcp_congestion_control = bbr
net.core.rmem_max = ${bytes}
net.core.wmem_max = ${bytes}
net.ipv4.tcp_rmem = 4096 87380 ${bytes}
net.ipv4.tcp_wmem = 4096 65536 ${bytes}
net.ipv4.tcp_mtu_probing = 1
net.ipv4.tcp_slow_start_after_idle = 0
EOF
  # 老内核可能没有 tcp_notsent_lowat，存在才写入
  if [[ -e /proc/sys/net/ipv4/tcp_notsent_lowat ]]; then
    echo 'net.ipv4.tcp_notsent_lowat = 131072'
  fi
}

bbr_save_prev() {
  [[ -f "$BBR_PREV_FILE" ]] && return 0
  ensure_state_dir
  {
    printf 'TIME=%s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
    printf 'CC=%s\n' "${BBR_CC_CURRENT:-unknown}"
    printf 'QDISC=%s\n' "${BBR_QDISC_CURRENT:-unknown}"
    printf 'RMEM_MAX=%s\n' "$(sysctl -n net.core.rmem_max 2>/dev/null || echo 0)"
    printf 'WMEM_MAX=%s\n' "$(sysctl -n net.core.wmem_max 2>/dev/null || echo 0)"
    printf 'TCP_RMEM=%s\n' "$(sysctl -n net.ipv4.tcp_rmem 2>/dev/null | tr ' ' ',')"
    printf 'TCP_WMEM=%s\n' "$(sysctl -n net.ipv4.tcp_wmem 2>/dev/null | tr ' ' ',')"
    # 优化时还会改这三个键；不记录就无法真正回滚（--revert 后仍残留优化值）。
    printf 'MTU_PROBING=%s\n' "$(sysctl -n net.ipv4.tcp_mtu_probing 2>/dev/null || echo "")"
    printf 'SLOW_START=%s\n' "$(sysctl -n net.ipv4.tcp_slow_start_after_idle 2>/dev/null || echo "")"
    printf 'NOTSENT=%s\n' "$(sysctl -n net.ipv4.tcp_notsent_lowat 2>/dev/null || echo "")"
  } | atomic_write "$BBR_PREV_FILE" 0600
}

# 自动检测 -> 自适应队列/缓冲 -> 写入并立即生效
bbr_optimize() {
  bbr_detect
  if [[ "$BBR_SUPPORTED" -ne 1 ]]; then
    warn "跳过 BBR：${BBR_REASON}"
    return 1
  fi

  # 先保存原参数：保存失败则不继续，避免改了内核参数却无法回滚。
  if ! bbr_save_prev; then
    warn "无法保存原始网络参数到 $BBR_PREV_FILE（磁盘/权限），已跳过 BBR 以避免无法回滚。"
    return 1
  fi
  if ! printf 'tcp_bbr\n' | atomic_write "$BBR_MODULE_FILE" 0644; then
    warn "无法写入模块加载配置 $BBR_MODULE_FILE，跳过 BBR（重启后无法自动加载 tcp_bbr）。"
    return 1
  fi

  # 队列算法逐个尝试，内核不支持 fq 时自动退到 fq_codel
  local qdisc="" q
  for q in fq fq_codel; do
    if sysctl -w "net.core.default_qdisc=$q" >/dev/null 2>&1; then
      qdisc="$q"
      break
    fi
  done
  if [[ -z "$qdisc" ]]; then
    warn "无法设置 fq / fq_codel 队列算法，保留当前 ${BBR_QDISC_CURRENT}"
    qdisc="$BBR_QDISC_CURRENT"
  fi

  modprobe tcp_bbr >/dev/null 2>&1 || true
  if ! sysctl -w net.ipv4.tcp_congestion_control=bbr >/dev/null 2>&1; then
    warn "写入 BBR 拥塞控制失败（内核模块未就绪？），已保留原配置。"
    return 1
  fi

  # 持久化失败必须让调用方看到：历史上忽略 atomic_write 返回值，
  # 结果本次运行生效、重启后 BBR 消失，却仍报告“已启用”。
  if ! printf '%s\n' "$(bbr_sysctl_body "$BBR_BUFFER_KB" "$qdisc")" | atomic_write "$BBR_SYSCTL_FILE" 0644; then
    warn "无法持久化 BBR 配置到 $BBR_SYSCTL_FILE（当前已生效，重启后会丢失）。"
    return 1
  fi
  sysctl -p "$BBR_SYSCTL_FILE" >/dev/null 2>&1 || warn "sysctl -p $BBR_SYSCTL_FILE 有告警（个别键可能不被内核支持）"

  local cc qc
  cc="$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null || echo unknown)"
  qc="$(sysctl -n net.core.default_qdisc 2>/dev/null || echo unknown)"
  if [[ "$cc" == "bbr" ]]; then
    ok "BBR 已启用：congestion=${cc} qdisc=${qc} buffer=${BBR_BUFFER_KB}KB"
    {
      printf 'TIME=%s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
      printf 'STATUS=active\n'
      printf 'CC=%s\n' "$cc"
      printf 'QDISC=%s\n' "$qc"
      printf 'BUFFER_KB=%s\n' "$BBR_BUFFER_KB"
      printf 'KERNEL=%s\n' "$BBR_KERNEL"
      printf 'VIRT=%s\n' "$BBR_VIRT"
    } | atomic_write "$BBR_STATUS_FILE" 0644 || warn "写入 BBR 状态文件失败：$BBR_STATUS_FILE（监控可能读到陈旧状态）"
    return 0
  fi

  warn "配置已写入，但当前未生效（${cc}/${qc}），重启后可能生效。"
  return 1
}

# 兼容旧入口：直接把 enable_bbr 映射到自动优化
enable_bbr() { bbr_optimize; }

bbr_revert() {
  local prev_cc="" prev_qdisc="" prev_rmem="" prev_wmem="" prev_trmem="" prev_twmem="" line k v
  local prev_mtu="" prev_ss="" prev_ns="" had_prev=0
  if [[ -f "$BBR_PREV_FILE" ]]; then
    had_prev=1
    while IFS='=' read -r k v; do
      case "$k" in
        CC) prev_cc="$v" ;;
        QDISC) prev_qdisc="$v" ;;
        RMEM_MAX) prev_rmem="$v" ;;
        WMEM_MAX) prev_wmem="$v" ;;
        TCP_RMEM) prev_trmem="${v//,/ }" ;;
        TCP_WMEM) prev_twmem="${v//,/ }" ;;
        MTU_PROBING) prev_mtu="$v" ;;
        SLOW_START) prev_ss="$v" ;;
        NOTSENT) prev_ns="$v" ;;
      esac
    done <"$BBR_PREV_FILE"
  fi

  rm -f "$BBR_SYSCTL_FILE" "$BBR_MODULE_FILE" 2>/dev/null || true
  # 回读持久化文件删除结果：/etc 只读或权限异常时 rm 会静默失败，重启后
  # sysctl.d / modules-load.d 仍会重新启用 BBR，此时宣称「已回滚」会误导用户。
  local persist_left=0
  [[ -e "$BBR_SYSCTL_FILE" || -e "$BBR_MODULE_FILE" ]] && persist_left=1
  # 回读每个参数的恢复结果：sysctl -w 可能因模块缺失/内核拒绝而失败，
  # 历史实现用 `|| true` 吞掉后仍打印「已回滚」，用户以为网络参数已恢复原值。
  local restore_fail=0
  if [[ -n "$prev_cc" && "$prev_cc" != "unknown" ]]; then
    sysctl -w "net.ipv4.tcp_congestion_control=$prev_cc" >/dev/null 2>&1 || restore_fail=1
  fi
  if [[ -n "$prev_qdisc" && "$prev_qdisc" != "unknown" ]]; then
    sysctl -w "net.core.default_qdisc=$prev_qdisc" >/dev/null 2>&1 || restore_fail=1
  fi
  [[ -n "$prev_rmem" && "$prev_rmem" != "0" ]] && { sysctl -w "net.core.rmem_max=$prev_rmem" >/dev/null 2>&1 || restore_fail=1; }
  [[ -n "$prev_wmem" && "$prev_wmem" != "0" ]] && { sysctl -w "net.core.wmem_max=$prev_wmem" >/dev/null 2>&1 || restore_fail=1; }
  [[ -n "$prev_trmem" ]] && { sysctl -w "net.ipv4.tcp_rmem=$prev_trmem" >/dev/null 2>&1 || restore_fail=1; }
  [[ -n "$prev_twmem" ]] && { sysctl -w "net.ipv4.tcp_wmem=$prev_twmem" >/dev/null 2>&1 || restore_fail=1; }
  # 仅恢复数值型原值；空值代表采集失败，保持现状而不是写入非法内容
  [[ "$prev_mtu" =~ ^[0-9]+$ ]] && { sysctl -w "net.ipv4.tcp_mtu_probing=$prev_mtu" >/dev/null 2>&1 || restore_fail=1; }
  [[ "$prev_ss" =~ ^[0-9]+$ ]] && { sysctl -w "net.ipv4.tcp_slow_start_after_idle=$prev_ss" >/dev/null 2>&1 || restore_fail=1; }
  [[ "$prev_ns" =~ ^[0-9]+$ ]] && { sysctl -w "net.ipv4.tcp_notsent_lowat=$prev_ns" >/dev/null 2>&1 || restore_fail=1; }

  [[ -f "$BBR_PREV_FILE" ]] && mv -f "$BBR_PREV_FILE" "$BBR_PREV_FILE.restored" 2>/dev/null || true
  if [[ "$persist_left" -eq 1 ]]; then
    warn "持久化配置未能删除（只读/权限）：$BBR_SYSCTL_FILE 或 $BBR_MODULE_FILE 仍存在，重启后 BBR 会再次生效，请手动删除"
    return 1
  fi
  if [[ "$had_prev" -eq 0 ]]; then
    # 从未优化过也会走到这里（例如 --bbr --revert 重复执行）；此时没有原始参数可恢复，
    # 报「已回滚」会让人误以为网络参数被改动过。
    warn "未找到优化前参数记录（$BBR_PREV_FILE），已移除持久化配置，当前内核参数保持不变"
    return 0
  fi
  if [[ "$restore_fail" -eq 1 ]]; then
    warn "持久化配置已移除，但部分内核参数未能恢复为优化前值（旧值可能不被当前内核接受），请检查: sysctl net.ipv4.tcp_congestion_control net.core.default_qdisc"
    return 1
  fi
  ok "BBR 配置已回滚（congestion=$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null || echo -) qdisc=$(sysctl -n net.core.default_qdisc 2>/dev/null || echo -)）"
}

bbr_status() {
  local json=0
  [[ "${1:-}" == "--json" ]] && json=1
  bbr_detect

  local effective=0 persisted=0
  bbr_effective && effective=1
  bbr_persisted && persisted=1

  if [[ "$json" -eq 1 ]]; then
    local reason
    reason="$(json_escape "$BBR_REASON")"
    printf '{"kernel":"%s","virt":"%s","supported":%s,"effective":%s,"persisted":%s,"cc":"%s","qdisc":"%s","buffer_kb":%s,"reason":"%s"}\n' \
      "$(json_escape "$BBR_KERNEL")" "$(json_escape "$BBR_VIRT")" \
      "$([[ "$BBR_SUPPORTED" -eq 1 ]] && echo true || echo false)" \
      "$([[ "$effective" -eq 1 ]] && echo true || echo false)" \
      "$([[ "$persisted" -eq 1 ]] && echo true || echo false)" \
      "$(json_escape "$BBR_CC_CURRENT")" "$(json_escape "$BBR_QDISC_CURRENT")" \
      "$BBR_BUFFER_KB" "$reason"
    return 0
  fi

  echo "BBR 自动优化"
  echo "  内核    : ${BBR_KERNEL}  (>=4.9: $(bbr_kernel_supported && echo 是 || echo 否))  虚拟化: ${BBR_VIRT}"
  echo "  当前    : congestion=${BBR_CC_CURRENT:-unknown} qdisc=${BBR_QDISC_CURRENT:-unknown}"
  echo "  内存    : ${BBR_MEM_MB}MB -> 缓冲上限 ${BBR_BUFFER_KB}KB"
  if [[ "$BBR_SUPPORTED" -eq 1 ]]; then
    echo "  结论    : 支持 BBR；当前$( [[ "$effective" -eq 1 ]] && echo '已生效' || echo '未启用' )"
  else
    echo "  结论    : 不可用（${BBR_REASON}）"
  fi
  echo "  持久化  : $( [[ "$persisted" -eq 1 ]] && echo "$BBR_SYSCTL_FILE" || echo '未写入' )"
}
