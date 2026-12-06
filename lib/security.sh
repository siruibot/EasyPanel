#!/usr/bin/env bash
#
# lib/security.sh — 服务器安全一键配置（宿主侧）
#
# 设计原则：
#   - 默认只读体检；--apply 才修改系统
#   - 只做可回滚、低风险项：网络内核加固、BBR 自动优化、fail2ban
#   - 不自动改 SSH 认证方式（避免把用户锁在门外），只做风险审计
#   - 防火墙必须显式 --firewall，且只用系统已有 ufw / firewalld，不擅自安装
#
# 被 source，不直接执行副作用。依赖 lib/common.sh 与 lib/bbr.sh。
#
# shellcheck shell=bash

SECURITY_SYSCTL_FILE="${SECURITY_SYSCTL_FILE:-/etc/sysctl.d/99-easypanel-security.conf}"
SECURITY_FAIL2BAN_FILE="${SECURITY_FAIL2BAN_FILE:-/etc/fail2ban/jail.d/easypanel.local}"
SECURITY_STATUS_FILE="${SECURITY_STATUS_FILE:-${STATE_DIR:-/var/lib/kangle-net}/security.status}"

# 网络安全基线（保守值：rp_filter=2 为宽松模式，避免多线 / CDN 非对称路由被误杀）
security_sysctl_body() {
  cat <<'EOF'
# 由 EasyPanel security.sh 生成；删除本文件并执行 sysctl --system 即可还原
# 说明：rp_filter 使用 2（宽松），兼顾多线 / CDN 非对称路由
net.ipv4.tcp_syncookies = 1
net.ipv4.conf.all.rp_filter = 2
net.ipv4.conf.default.rp_filter = 2
net.ipv4.conf.all.accept_redirects = 0
net.ipv4.conf.default.accept_redirects = 0
net.ipv4.conf.all.send_redirects = 0
net.ipv4.conf.default.send_redirects = 0
net.ipv4.conf.all.accept_source_route = 0
net.ipv4.conf.default.accept_source_route = 0
net.ipv4.conf.all.log_martians = 1
net.ipv4.icmp_echo_ignore_broadcasts = 1
net.ipv4.icmp_ignore_bogus_error_responses = 1
net.ipv6.conf.all.accept_redirects = 0
net.ipv6.conf.default.accept_redirects = 0
net.ipv6.conf.all.accept_source_route = 0
net.ipv6.conf.default.accept_source_route = 0
fs.protected_hardlinks = 1
fs.protected_symlinks = 1
kernel.dmesg_restrict = 1
kernel.kptr_restrict = 2
EOF
}

security_sysctl_applied() {
  [[ -f "$SECURITY_SYSCTL_FILE" ]] && [[ "$(sysctl -n net.ipv4.tcp_syncookies 2>/dev/null || echo 0)" == "1" ]]
}

security_apply_sysctl() {
  security_sysctl_body | atomic_write "$SECURITY_SYSCTL_FILE" 0644 || {
    warn "写入 $SECURITY_SYSCTL_FILE 失败"
    return 1
  }
  # sysctl --system 会一并加载其它 drop-in；失败不阻断（个别键可能被内核裁剪）
  sysctl --system >/dev/null 2>&1 || sysctl -p "$SECURITY_SYSCTL_FILE" >/dev/null 2>&1 || true
  if [[ "$(sysctl -n net.ipv4.tcp_syncookies 2>/dev/null || echo 0)" == "1" ]]; then
    ok "网络安全基线已生效（syncookies / rp_filter / 重定向 / 资源保护）"
    return 0
  fi
  warn "网络安全基线已写入，但当前未完全生效（部分内核可能不支持个别键）"
  return 1
}

# 包管理器安装（只用于 fail2ban；失败时软降级）
security_pkg_install() {
  local pkg="$1"
  if command -v apt-get >/dev/null 2>&1; then
    DEBIAN_FRONTEND=noninteractive apt-get install -y "$pkg"
  elif command -v dnf >/dev/null 2>&1; then
    dnf install -y "$pkg"
  elif command -v yum >/dev/null 2>&1; then
    yum install -y "$pkg"
  elif command -v zypper >/dev/null 2>&1; then
    zypper -n install "$pkg"
  elif command -v pacman >/dev/null 2>&1; then
    pacman -Sy --noconfirm "$pkg"
  elif command -v apk >/dev/null 2>&1; then
    apk add --no-cache "$pkg"
  else
    return 1
  fi
}

security_fail2ban_state() {
  if ! command -v fail2ban-client >/dev/null 2>&1; then
    echo absent
  elif systemctl is-active --quiet fail2ban 2>/dev/null \
    || pgrep -x fail2ban-server >/dev/null 2>&1 \
    || service fail2ban status >/dev/null 2>&1; then
    echo active
  else
    echo installed
  fi
}

# 生成 sshd jail 配置。port 必须是 SSH 实际监听端口：写死 `port = ssh` 时，
# 自定义端口的服务器会被 fail2ban 封禁 22 端口，真正的 SSH 端口完全不受保护。
# $1=端口（默认读取 sshd 有效配置）
security_fail2ban_body() {
  local port="${1:-$(security_ssh_port)}"
  cat <<EOF
# 由 EasyPanel security.sh 生成
[sshd]
enabled = true
port = ${port:-22}
backend = auto
maxretry = 5
findtime = 10m
bantime = 1h
EOF
}

security_fail2ban_apply() {
  if ! command -v fail2ban-client >/dev/null 2>&1; then
    log "安装 fail2ban..."
    if ! security_pkg_install fail2ban >/dev/null 2>&1; then
      warn "fail2ban 安装失败（可能缺少 EPEL 或离线），已跳过；可稍后手动安装。"
      return 1
    fi
  fi

  local body
  body="$(security_fail2ban_body)"
  printf '%s\n' "$body" | atomic_write "$SECURITY_FAIL2BAN_FILE" 0644 || {
    warn "写入 fail2ban jail 失败"
    return 1
  }

  if command -v systemctl >/dev/null 2>&1; then
    systemctl enable fail2ban >/dev/null 2>&1 || true
    systemctl restart fail2ban >/dev/null 2>&1 || systemctl start fail2ban >/dev/null 2>&1 || true
  elif command -v rc-service >/dev/null 2>&1; then
    rc-update add fail2ban default >/dev/null 2>&1 || true
    rc-service fail2ban restart >/dev/null 2>&1 || rc-service fail2ban start >/dev/null 2>&1 || true
  else
    service fail2ban restart >/dev/null 2>&1 || service fail2ban start >/dev/null 2>&1 || true
  fi

  if [[ "$(security_fail2ban_state)" == "active" ]]; then
    ok "fail2ban 已启用（sshd：5 次失败封禁 1 小时）"
    return 0
  fi
  warn "fail2ban 已配置但服务未运行，请检查 journalctl -u fail2ban"
  return 1
}

security_firewall_state() {
  if command -v firewall-cmd >/dev/null 2>&1 && firewall-cmd --state >/dev/null 2>&1; then
    echo "firewalld/active"
  elif command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -qi '^Status: active'; then
    echo "ufw/active"
  elif command -v firewall-cmd >/dev/null 2>&1 || command -v ufw >/dev/null 2>&1; then
    echo "installed/inactive"
  else
    echo "none"
  fi
}

# 读取 SSH 实际端口，避免自定义端口在启用防火墙后被误封
security_ssh_port() {
  local p=""
  if command -v sshd >/dev/null 2>&1; then
    p="$(sshd -T 2>/dev/null | awk 'tolower($1)=="port" {print $2; exit}')"
  fi
  if [[ -z "$p" ]]; then
    p="$(grep -rhiE '^[[:space:]]*Port[[:space:]]+[0-9]+' /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf 2>/dev/null \
      | tail -1 | awk '{print $2}')"
  fi
  [[ "$p" =~ ^[0-9]+$ ]] && echo "$p" || echo 22
}

# 只使用已有防火墙；端口按安装模式（CDN-only 不开放 3313）
security_firewall_apply() {
  local mode ports port ssh_port
  mode="$(mode_detect 2>/dev/null || echo full)"
  ssh_port="$(security_ssh_port)"
  ports="${ssh_port:-22} 80 443 3311 3312"
  [[ "$mode" != "cdn" ]] && ports="$ports 3313"

  if command -v firewall-cmd >/dev/null 2>&1 && firewall-cmd --state >/dev/null 2>&1; then
    for port in $ports; do
      firewall-cmd --permanent --add-port="${port}/tcp" >/dev/null 2>&1 || true
    done
    firewall-cmd --reload >/dev/null 2>&1 || true
    ok "firewalld 已放行: ${ports// /, }/tcp"
    info "提示：Docker 发布端口走 DOCKER-USER 链，防火墙规则不替代容器端口管理"
    return 0
  fi

  if command -v ufw >/dev/null 2>&1; then
    for port in $ports; do
      ufw allow "${port}/tcp" >/dev/null 2>&1 || true
    done
    ufw --force enable >/dev/null 2>&1 || true
    ok "ufw 已启用并放行: ${ports// /, }/tcp"
    info "提示：Docker 发布端口走 DOCKER-USER 链，防火墙规则不替代容器端口管理"
    return 0
  fi

  warn "未检测到 ufw / firewalld；为避免与现有规则冲突，不自动安装防火墙。"
  return 1
}

# 读取 SSH 有效配置（优先 sshd -T），只审计不修改
security_ssh_value() {
  local key="$1" v=""
  if command -v sshd >/dev/null 2>&1; then
    v="$(sshd -T 2>/dev/null | awk -v k="$key" 'tolower($1)==k {print $2; exit}')"
  fi
  if [[ -z "$v" ]]; then
    v="$(grep -rhiE "^[[:space:]]*${key}[[:space:]]+" /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf 2>/dev/null \
      | tail -1 | awk '{print $2}')"
  fi
  printf '%s' "$v"
}

security_apply() {
  local with_firewall="${1:-0}" with_fail2ban="${2:-1}"
  local failed=0 bbr_rc=0 f2b_state fw_state bbr_word="跳过"

  require_root
  log "1/3 网络安全基线（sysctl）"
  security_apply_sysctl || failed=$((failed + 1))

  log "2/3 BBR 自动检测 / 自适应 / 优化"
  if bbr_optimize; then
    bbr_rc=0
  else
    bbr_rc=$?
    warn "BBR 未启用；其余安全项继续。"
  fi

  log "3/3 fail2ban 与防火墙"
  if [[ "$with_fail2ban" -eq 1 ]]; then
    security_fail2ban_apply || failed=$((failed + 1))
  else
    info "已跳过 fail2ban（--no-fail2ban）"
  fi
  if [[ "$with_firewall" -eq 1 ]]; then
    security_firewall_apply || failed=$((failed + 1))
  else
    info "未修改防火墙（如需放行面板端口请加 --firewall）"
  fi

  f2b_state="$(security_fail2ban_state)"
  fw_state="$(security_firewall_state)"
  ensure_state_dir
  {
    printf 'TIME=%s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
    printf 'SYSCTL=%s\n' "$(security_sysctl_applied && echo applied || echo failed)"
    printf 'BBR=%s\n' "$([[ "$bbr_rc" -eq 0 ]] && echo active || echo skipped)"
    printf 'FAIL2BAN=%s\n' "$f2b_state"
    printf 'FIREWALL=%s\n' "$fw_state"
  } | atomic_write "$SECURITY_STATUS_FILE" 0644

  if [[ "$failed" -gt 0 ]]; then
    warn "安全配置完成，$failed 项未完全成功；详见上方告警。"
    return 1
  fi
  [[ "$bbr_rc" -eq 0 ]] && bbr_word="已启用"
  ok "服务器安全一键配置完成（BBR：${bbr_word}）。"
}

security_status_json() {
  bbr_detect
  local bbr_eff=0 bbr_pers=0 warnings=() w jw="" f2b fw ssh_pw ssh_root
  bbr_effective && bbr_eff=1
  bbr_persisted && bbr_pers=1
  f2b="$(security_fail2ban_state)"
  fw="$(security_firewall_state)"
  ssh_pw="$(security_ssh_value passwordauthentication)"
  ssh_root="$(security_ssh_value permitrootlogin)"

  [[ "$BBR_SUPPORTED" -ne 1 ]] && warnings+=("BBR 不可用：$BBR_REASON")
  [[ "$bbr_pers" -ne 1 && "$BBR_SUPPORTED" -eq 1 ]] && warnings+=("BBR 未持久化")
  [[ "$ssh_pw" == "yes" ]] && warnings+=("SSH 密码登录开启，建议改用密钥")
  [[ "$ssh_root" == "yes" ]] && warnings+=("SSH 允许 root 密码登录，建议改为 prohibit-password")
  [[ "$f2b" == "absent" ]] && warnings+=("未安装 fail2ban")

  # bash 4.2（CentOS 7）在 set -u 下对空数组展开 "${arr[@]}" 会报 unbound variable，
  # 因此先判断长度再遍历（与 install.sh 的 EXTRA_PHP 处理保持一致）。
  if (( ${#warnings[@]} > 0 )); then
    for w in "${warnings[@]}"; do
      jw="${jw}${jw:+,}\"$(json_escape "$w")\""
    done
  fi

  printf '{"time":"%s","bbr_supported":%s,"bbr_effective":%s,"bbr_persisted":%s,"cc":"%s","qdisc":"%s","kernel":"%s","virt":"%s","buffer_kb":%s,"sysctl_baseline":%s,"fail2ban":"%s","firewall":"%s","ssh_password_auth":"%s","ssh_root_login":"%s","warnings":[%s]}\n' \
    "$(date '+%Y-%m-%d %H:%M:%S')" \
    "$([[ "$BBR_SUPPORTED" -eq 1 ]] && echo true || echo false)" \
    "$([[ "$bbr_eff" -eq 1 ]] && echo true || echo false)" \
    "$([[ "$bbr_pers" -eq 1 ]] && echo true || echo false)" \
    "$(json_escape "$BBR_CC_CURRENT")" "$(json_escape "$BBR_QDISC_CURRENT")" \
    "$(json_escape "$BBR_KERNEL")" "$(json_escape "$BBR_VIRT")" "$BBR_BUFFER_KB" \
    "$(security_sysctl_applied && echo true || echo false)" \
    "$(json_escape "$f2b")" "$(json_escape "$fw")" \
    "$(json_escape "${ssh_pw:-unknown}")" "$(json_escape "${ssh_root:-unknown}")" \
    "$jw"
}

security_status() {
  local json=0
  [[ "${1:-}" == "--json" ]] && json=1
  if [[ "$json" -eq 1 ]]; then
    security_status_json
    return 0
  fi

  bbr_detect
  local f2b fw ssh_pw ssh_root bbr_note
  bbr_note="不可用（$BBR_REASON）"
  [[ "$BBR_SUPPORTED" -eq 1 ]] && bbr_note="支持"
  f2b="$(security_fail2ban_state)"
  fw="$(security_firewall_state)"
  ssh_pw="$(security_ssh_value passwordauthentication)"
  ssh_root="$(security_ssh_value permitrootlogin)"

  echo "EasyPanel 服务器安全体检"
  echo "  网络安全基线 : $(security_sysctl_applied && echo 已启用 || echo 未启用)  ($SECURITY_SYSCTL_FILE)"
  echo "  BBR          : $(bbr_effective && echo 已生效 || echo 未启用)  ${bbr_note}"
  echo "  当前网络参数 : congestion=${BBR_CC_CURRENT:-unknown} qdisc=${BBR_QDISC_CURRENT:-unknown}  缓冲=${BBR_BUFFER_KB}KB"
  echo "  fail2ban     : $f2b"
  echo "  防火墙       : $fw"
  echo "  SSH 密码登录 : ${ssh_pw:-unknown}    root 登录: ${ssh_root:-unknown}"

  local risky=0
  [[ "$ssh_pw" == "yes" ]] && { warn "SSH 密码登录开启，建议改用密钥登录。"; risky=1; }
  [[ "$ssh_root" == "yes" ]] && { warn "SSH 允许 root 密码登录，建议 sshd 设置 PermitRootLogin prohibit-password。"; risky=1; }
  [[ "$BBR_SUPPORTED" -eq 1 ]] && ! bbr_effective && { info "BBR 可用但未启用：./security.sh --bbr"; }
  [[ "$f2b" == "absent" ]] && info "未安装 fail2ban：./security.sh --apply"

  if [[ "$risky" -eq 1 ]]; then
    return 1
  fi
  return 0
}
