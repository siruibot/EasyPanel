#!/usr/bin/env bash
#
# lib/netcheck.sh — 网络可达性探测（供 mirror.sh / install.sh / 诊断复用）
#
# 只做「真实请求 + 超时」的轻量探测，不猜测地域：
#   - 每个资源单独判断，避免「一刀切国内/海外」误判（代理、专线、云厂商内网差异很大）
#   - fail-closed：探测失败只影响「是否切换」，绝不影响安装主流程
#
# 被 source，不直接执行副作用。
#
# shellcheck shell=bash

[[ -n "${_KANGLE_NETCHECK_LOADED:-}" ]] && return 0
_KANGLE_NETCHECK_LOADED=1

# np_url_stat <url> [timeout] → "HTTP_CODE TIME_TOTAL"（失败为 "000 0"）
np_url_stat() {
  local url="$1" t="${2:-5}" out=""
  if command -v curl >/dev/null 2>&1; then
    out="$(curl -s -o /dev/null -m "$t" -w '%{http_code} %{time_total}' "$url" 2>/dev/null || true)"
  elif command -v wget >/dev/null 2>&1; then
    if wget -q --spider -T "$t" "$url" >/dev/null 2>&1; then
      out="200 0"
    else
      out="000 0"
    fi
  fi
  [[ "$out" == *' '* ]] || out="000 0"
  printf '%s' "$out"
}

# np_url_alive <url> [timeout]
# 1xx-4xx 均视为「主机可达」：仓库根路径常返回 301/401/403，不代表不可用。
np_url_alive() {
  local st code
  st="$(np_url_stat "$1" "${2:-5}")"
  code="${st%% *}"
  [[ "$code" =~ ^[1-4][0-9][0-9]$ ]]
}

# np_url_host_root <url> → scheme://host
np_url_host_root() {
  local scheme="${1%%://*}" rest="${1#*://}"
  [[ "$scheme" != "$1" ]] || { printf '%s' "$1"; return 0; }
  printf '%s://%s' "$scheme" "${rest%%/*}"
}

# 输出当前系统包管理器已配置的源 URL（apt 单行 / deb822 / yum·zypper baseurl）
np_os_source_urls() {
  local f
  for f in /etc/apt/sources.list /etc/apt/sources.list.d/*.list; do
    [[ -r "$f" ]] || continue
    awk '$1=="deb" {
           for (i=2; i<=NF; i++) {
             if ($i ~ /^\[/) continue
             if ($i ~ /^https?:\/\//) { print $i; break }
           }
         }' "$f" 2>/dev/null || true
  done
  for f in /etc/apt/sources.list.d/*.sources; do
    [[ -r "$f" ]] || continue
    awk -F': *' 'tolower($1)=="uris" {
                   n=split($2, a, " ")
                   for (i=1; i<=n; i++) if (a[i] ~ /^https?:\/\//) print a[i]
                 }' "$f" 2>/dev/null || true
  done
  for f in /etc/yum.repos.d/*.repo /etc/zypp/repos.d/*.repo; do
    [[ -r "$f" ]] || continue
    sed -n 's/^[[:space:]]*baseurl[[:space:]]*=[[:space:]]*//p' "$f" 2>/dev/null \
      | tr ' ' '\n' | grep -E '^https?://' || true
  done
}

# 当前配置的系统软件源是否全部不可达。
# 未解析到任何 URL（如只配了 mirrorlist）时返回 1（未知，不触发切换）。
np_os_source_unreachable() {
  local t="${1:-5}" u found=0
  while IFS= read -r u; do
    [[ -n "$u" ]] || continue
    found=1
    np_url_alive "$(np_url_host_root "$u")" "$t" && return 1
  done < <(np_os_source_urls)
  (( found == 1 ))
}

# 尽力探测本机公网 IPv4，仅用于安装摘要展示可直接点击的地址。
# NP_PUBLIC_IP 可显式指定；失败返回非 0，调用方回退为占位符。
np_public_ip() {
  local timeout="${1:-2}" u ip=""
  if [[ -n "${NP_PUBLIC_IP:-}" ]]; then
    printf '%s' "$NP_PUBLIC_IP"
    return 0
  fi
  for u in https://ip.3322.net https://api.ipify.org https://ifconfig.me/ip; do
    ip="$(curl -fsS -m "$timeout" "$u" 2>/dev/null | tr -d '[:space:]' || true)"
    [[ "$ip" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || continue
    # 排除 999.1.1.1 这类格式合法但取值非法的返回（部分镜像会回显 HTML/错误页）。
    awk -F. '{ for (i = 1; i <= 4; i++) if ($i > 255) exit 1 }' <<< "$ip" || continue
    printf '%s' "$ip"
    return 0
  done
  return 1
}

# 是否存在**任一**配置的软件源不可达。
# 仅用于「全部为官方源」时的自动切换：官方 archive 可达但 security 被墙时，
# apt-get update 同样会整体失败，此时换国内镜像才是正确动作。
# 存在第三方源时不要调用——那会把无关仓库的抖动误判成系统源故障。
np_os_source_any_unreachable() {
  local t="${1:-5}" u
  while IFS= read -r u; do
    [[ -n "$u" ]] || continue
    np_url_alive "$(np_url_host_root "$u")" "$t" || return 0
  done < <(np_os_source_urls)
  return 1
}

# 当前配置的软件源是否**全部**为 Debian / Ubuntu 官方域名。
# 只有全部为官方源时才允许「较慢自动换源」：避免把第三方源（PPA / 厂商仓库）
# 一起停用或改写，造成用户环境被意外破坏。
np_os_sources_all_official() {
  local u host n=0
  while IFS= read -r u; do
    [[ -n "$u" ]] || continue
    n=$((n + 1))
    host="${u#*://}"
    host="${host%%/*}"
    case "$host" in
      deb.debian.org|archive.debian.org|security.debian.org|ftp.debian.org) ;;
      archive.ubuntu.com|security.ubuntu.com|old-releases.ubuntu.com|ports.ubuntu.com) ;;
      *) return 1 ;;
    esac
  done < <(np_os_source_urls)
  (( n > 0 ))
}

# 当前软件源是否「可达但较慢」（最优延迟 > 阈值秒数）。
# 仅在 np_os_sources_all_official 为真时使用，阈值可用 NP_OS_SOURCE_SLOW_SECS 覆盖。
np_os_source_slow() {
  local max="${1:-2.5}" u st code t best=""
  while IFS= read -r u; do
    [[ -n "$u" ]] || continue
    st="$(np_url_stat "$(np_url_host_root "$u")" 5)"
    code="${st%% *}"
    t="${st##* }"
    [[ "$code" =~ ^[1-4][0-9][0-9]$ ]] || continue
    if [[ -z "$best" ]] || awk -v a="$t" -v b="$best" 'BEGIN{exit !(a<b)}'; then
      best="$t"
    fi
  done < <(np_os_source_urls)
  [[ -n "$best" ]] || return 1
  awk -v t="$best" -v m="$max" 'BEGIN{exit !(t>m)}'
}

# Docker Hub registry 端点是否可直连（401 属正常，说明主机可达）
np_dockerhub_alive() {
  np_url_alive "https://registry-1.docker.io/v2/" "${1:-5}"
}

# 一行网络摘要（诊断用，不做决策）
np_net_summary() {
  local gh dh src
  if np_url_alive "https://github.com" 4; then gh="GitHub 直连可达"; else gh="GitHub 直连不可达"; fi
  if np_dockerhub_alive 4; then dh="Docker Hub 直连可达"; else dh="Docker Hub 直连不可达"; fi
  if np_os_source_unreachable 4; then src="系统软件源不可达"; else src="系统软件源可达"; fi
  printf '%s；%s；%s' "$gh" "$dh" "$src"
}
