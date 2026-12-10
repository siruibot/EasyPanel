#!/usr/bin/env bash
# lib/dns.sh — DNS 预设 / 校验 / 渲染 / 探测（纯函数，供 dns.sh 与测试复用）
#
# 设计约定：
#   - 本文件不执行任何修改，不依赖 lib/common.sh，可在测试中单独 source。
#   - 所有函数只读写 stdout / 调用方变量，便于离线夹具覆盖。

# 预设：名称 → IPv4 / IPv6 / 说明。IPv6 为空表示该服务未提供或未验证。
dns_preset_v4() {
  case "$1" in
    alidns)     echo "223.5.5.5 223.6.6.6" ;;
    dnspod)     echo "119.29.29.29 119.28.28.28" ;;
    cloudflare) echo "1.1.1.1 1.0.0.1" ;;
    google)     echo "8.8.8.8 8.8.4.4" ;;
    quad9)      echo "9.9.9.9 149.112.112.112" ;;
    114)        echo "114.114.114.114 114.114.115.115" ;;
    mixed)      echo "223.5.5.5 1.1.1.1" ;;
    *)          echo "" ;;
  esac
}

dns_preset_v6() {
  case "$1" in
    alidns)     echo "2400:3200::1 2400:3200:baba::1" ;;
    dnspod)     echo "2402:4e00::" ;;
    cloudflare) echo "2606:4700:4700::1111 2606:4700:4700::1001" ;;
    google)     echo "2001:4860:4860::8888 2001:4860:4860::8844" ;;
    quad9)      echo "2620:fe::fe 2620:fe::9" ;;
    114)        echo "" ;;
    mixed)      echo "2400:3200::1 2606:4700:4700::1111" ;;
    *)          echo "" ;;
  esac
}

dns_preset_desc() {
  case "$1" in
    alidns)     echo "阿里 AliDNS（国内推荐）" ;;
    dnspod)     echo "腾讯 DNSPod" ;;
    cloudflare) echo "Cloudflare" ;;
    google)     echo "Google Public DNS" ;;
    quad9)      echo "Quad9（隐私/恶意域名拦截）" ;;
    114)        echo "114 DNS（国内备用）" ;;
    mixed)      echo "混合：国内优先 + 境外兜底" ;;
    *)          echo "" ;;
  esac
}

dns_preset_names() {
  echo "alidns dnspod cloudflare google quad9 114 mixed"
}

dns_is_ipv4() {
  local ip="${1:-}" o
  [[ "$ip" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || return 1
  local IFS=.
  # shellcheck disable=SC2206
  o=($ip)
  [[ ${#o[@]} -eq 4 ]] || return 1
  for i in "${o[@]}"; do
    [[ "$i" =~ ^[0-9]+$ ]] || return 1
    (( i >= 0 && i <= 255 )) || return 1
    [[ "$i" == "0" || "$i" != 0* ]] || return 1
  done
}

dns_is_ipv6() {
  local ip="${1:-}" rest head tail g groups=0 has_v4=0 compressed=0
  [[ "$ip" == *:* ]] || return 1
  [[ "$ip" =~ ^[0-9A-Fa-f:.]+$ ]] || return 1
  [[ "$ip" =~ [0-9A-Fa-f] ]] || return 1      # 排除单独的 ":"
  # ":::" 永远非法；"::" 只允许出现一次
  [[ "$ip" == *:::* ]] && return 1
  rest="${ip/::/}"
  [[ "$rest" == *::* ]] && return 1

  # 末尾 IPv4（IPv4-mapped，如 ::ffff:1.2.3.4）：校验后从 IPv6 部分剥离
  if [[ "$ip" == *.* ]]; then
    dns_is_ipv4 "${ip##*:}" || return 1
    has_v4=1
    ip="${ip%:*}"
  fi

  [[ "$ip" == *::* ]] && compressed=1
  if [[ "$compressed" -eq 1 ]]; then
    head="${ip%%::*}"
    tail="${ip#*::}"
    # 压缩符两侧不允许残留孤立冒号（如 ":1::2" / "1::2:"）
    [[ -z "$head" || ( "$head" != :* && "$head" != *: ) ]] || return 1
    [[ -z "$tail" || ( "$tail" != :* && "$tail" != *: ) ]] || return 1
  else
    head="$ip"; tail=""
    [[ "$head" != :* && "$head" != *: ]] || return 1
  fi

  # 逐组校验：1-4 位十六进制；同时统计组数，拒绝 "12345::1" 这类越界写法
  # shellcheck disable=SC2086
  for g in ${head//:/ }; do
    [[ "$g" =~ ^[0-9A-Fa-f]{1,4}$ ]] || return 1
    groups=$((groups + 1))
  done
  # shellcheck disable=SC2086
  for g in ${tail//:/ }; do
    [[ "$g" =~ ^[0-9A-Fa-f]{1,4}$ ]] || return 1
    groups=$((groups + 1))
  done

  # IPv4 尾部等价两个 16 位组；压缩形式至少省略一组，因此最多 7 组
  [[ "$has_v4" -eq 1 ]] && groups=$((groups + 2))
  if [[ "$compressed" -eq 1 ]]; then
    (( groups <= 7 ))
  else
    (( groups == 8 ))
  fi
}

dns_valid_server() {
  dns_is_ipv4 "${1:-}" || dns_is_ipv6 "${1:-}"
}

# 宿主是否具备可用的全局 IPv6（有地址且有默认路由）
dns_has_ipv6() {
  [[ -s /proc/net/if_inet6 ]] || return 1
  if command -v ip >/dev/null 2>&1; then
    # 先取全量再 grep，避免 pipefail 下 ip 命令被 SIGPIPE 判假。
    local _ip6_route _ip6_addr
    _ip6_route="$(ip -6 route show default 2>/dev/null || true)"
    grep -q 'default' <<<"$_ip6_route" || return 1
    _ip6_addr="$(ip -6 addr show scope global 2>/dev/null || true)"
    grep -q 'inet6' <<<"$_ip6_addr" || return 1
    return 0
  fi
  return 0
}

# $1=preset $2=auto|4|6|both  → 输出服务器列表
dns_preset_servers() {
  local name="$1" family="${2:-auto}" v4 v6 out=""
  v4="$(dns_preset_v4 "$name")"
  v6="$(dns_preset_v6 "$name")"
  case "$family" in
    4) out="$v4" ;;
    6) out="$v6" ;;
    both) out="$v4 $v6" ;;
    auto|"")
      out="$v4"
      dns_has_ipv6 && out="$out $v6" ;;
  esac
  # 去重并压缩空白
  printf '%s\n' $out | awk 'NF && !seen[$0]++' | tr '\n' ' ' | sed 's/ *$//'
}

# 从现有 resolv.conf 提取 search/domain（只保留安全字符，最多 6 个）
dns_current_search() {
  local file="${1:-/etc/resolv.conf}" line="" out=""
  [[ -r "$file" ]] || { echo ""; return; }
  # 优先保留 search；仅在缺失时回退到旧式 domain 指令
  line="$(grep -E '^[[:space:]]*search[[:space:]]' "$file" 2>/dev/null \
    | tail -1 | sed -E 's/^[[:space:]]*search[[:space:]]+//')"
  if [[ -z "$line" ]]; then
    line="$(grep -E '^[[:space:]]*domain[[:space:]]' "$file" 2>/dev/null \
      | tail -1 | sed -E 's/^[[:space:]]*domain[[:space:]]+//')"
  fi
  for d in $line; do
    [[ "$d" =~ ^[A-Za-z0-9._-]+$ ]] || continue
    out="$out $d"
  done
  printf '%s' "${out# }"
}

dns_render_resolv() {
  local servers="$1" search="${2:-}" s
  echo "# 由 NextPanel dns.sh 管理（$(date '+%Y-%m-%d %H:%M:%S')）"
  echo "# 修改前请先解锁： ./dns.sh --unlock"
  for s in $servers; do echo "nameserver $s"; done
  [[ -n "$search" ]] && echo "search $search"
  echo "options timeout:2 attempts:2 rotate"
}

dns_supports_dot() {
  command -v systemd-resolved >/dev/null 2>&1 || return 1
  local v
  v="$(systemd-resolved --version 2>/dev/null | head -1 | awk '{print $2}')"
  [[ "$v" =~ ^[0-9]+$ ]] && (( v >= 239 ))
}

# $1=servers $2=dot(no|opportunistic|yes)
dns_render_resolved() {
  local servers="$1" dot="${2:-opportunistic}" s
  echo "# 由 NextPanel dns.sh 生成（$(date '+%Y-%m-%d %H:%M:%S')）"
  echo "[Resolve]"
  printf 'DNS='
  for s in $servers; do printf '%s ' "$s"; done
  echo
  echo "FallbackDNS=1.1.1.1 8.8.8.8 2606:4700:4700::1111 2001:4860:4860::8888"
  echo "# 关闭 127.0.0.53 stub：否则 /etc/resolv.conf 只是指针，锁定无意义"
  echo "DNSStubListener=no"
  echo "Cache=yes"
  [[ "$dot" != "no" ]] && echo "DNSOverTLS=$dot"
}

# 生成守护脚本：完整比对 nameserver 集合 + rotate 选项，避免只校验首选
# $1=servers $2=alert|enforce $3=日志路径 $4=search 域（可选，enforce 还原时必须保留）
dns_render_guard() {
  local servers="$1" mode="${2:-alert}" log="${3:-/var/log/nextpanel-dns-guard.log}" search="${4:-}" s d safe_search="" n=0
  # search 会写进生成的脚本，只接受安全字符并限制数量，避免注入。
  for d in $search; do
    [[ "$d" =~ ^[A-Za-z0-9._-]+$ ]] || continue
    n=$((n + 1))
    (( n > 6 )) && break
    safe_search="$safe_search $d"
  done
  safe_search="${safe_search# }"
  cat <<EOF
#!/usr/bin/env bash
# nextpanel-dns-guard — 由 dns.sh 生成（$(date '+%Y-%m-%d %H:%M:%S')）
# 模式: $mode（alert=只告警；enforce=检测并原子还原）
WANT=($servers)
MODE="$mode"
LOG="$log"
SEARCH="$safe_search"
cur="\$(awk '/^[[:space:]]*nameserver/{print \$2}' /etc/resolv.conf 2>/dev/null | sort | tr '\n' ' ')"
cur_search="\$(awk '/^[[:space:]]*search[[:space:]]/ || /^[[:space:]]*domain[[:space:]]/{for(i=2;i<=NF;i++) print \$i; exit}' /etc/resolv.conf 2>/dev/null | tr '\n' ' ')"
want="\$(printf '%s\n' "\${WANT[@]}" | sort | tr '\n' ' ')"
# 同时比对 search/domain：DHCP 重写 resolv.conf 时可能保留 nameserver 却丢掉
# 内网搜索域，只比对 nameserver 会让守护静默放过，短域名解析随之失效。
if [ "\$cur" = "\$want" ] && [ "\${SEARCH// /}" = "\${cur_search// /}" ] && grep -q 'rotate' /etc/resolv.conf 2>/dev/null; then
  exit 0
fi
echo "[\$(date '+%F %T')] DNS 已变更: \${cur:-空}（期望: \$want）" >> "\$LOG" 2>/dev/null
if [ "\$MODE" = "enforce" ]; then
  command -v chattr >/dev/null 2>&1 && chattr -i /etc/resolv.conf 2>/dev/null
  tmp="\$(mktemp /etc/resolv.conf.nextpanel.XXXXXX 2>/dev/null)" || {
    # /etc 只读或空间不足时无法创建临时文件：必须留痕，否则守护日志只有
    # 「DNS 已变更」却没有任何还原失败的记录，运维无法判断自愈是否生效。
    echo "[\$(date '+%F %T')] 还原失败：/etc 不可写，无法创建临时文件" >> "\$LOG" 2>/dev/null
    exit 0
  }
  {
    echo '# 由 nextpanel-dns-guard 还原'
    for s in "\${WANT[@]}"; do echo "nameserver \$s"; done
    [ -n "\$SEARCH" ] && echo "search \$SEARCH"
    echo 'options timeout:2 attempts:2 rotate'
  } > "\$tmp" 2>/dev/null || { rm -f "\$tmp"; exit 0; }
  chmod 644 "\$tmp" 2>/dev/null
  # 还原必须回读结果：chattr 缺失但文件已被 +i 锁定时 mv 会失败，
  # 历史实现无论成败都记「已还原」，自动化会以为自愈成功而实际仍在漂移。
  if mv -f "\$tmp" /etc/resolv.conf 2>/dev/null; then
    command -v chattr >/dev/null 2>&1 && chattr +i /etc/resolv.conf 2>/dev/null
    echo "[\$(date '+%F %T')] 已还原 DNS" >> "\$LOG" 2>/dev/null
  else
    rm -f "\$tmp" 2>/dev/null
    echo "[\$(date '+%F %T')] 还原失败：/etc/resolv.conf 不可写（只读/被锁定）" >> "\$LOG" 2>/dev/null
  fi
fi
exit 0
EOF
}

dns_json_escape() {
  local s="$1"
  s="${s//\\/\\\\}"
  s="${s//\"/\\\"}"
  s="${s//$'\n'/\\n}"
  s="${s//$'\t'/\\t}"
  printf '%s' "$s"
}
