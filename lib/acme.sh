#!/usr/bin/env bash
#
# lib/acme.sh — acme.sh 供应链校验安装与续期任务注册
#
# 固定版本 + sha256 校验后再执行（fail-closed），绝不 `curl | sh`。
# 版本与校验值变更时必须同步更新 ACME_SHA256，否则安装会因校验失败而中止。
#
# 设计约束：
#   - 被 source，不直接执行副作用
#   - 依赖 lib/common.sh 的 log/ok/warn
#
# shellcheck shell=bash

[[ -n "${_KANGLE_ACME_LOADED:-}" ]] && return 0
_KANGLE_ACME_LOADED=1

# GitHub 国内加速：acme.sh 的 tarball 在 codeload.github.com，直连常被重置。
# 复用统一候选链（NP_GIT_MIRRORS 可覆盖，置空 = 仅直连），避免每处各写一套。
if [[ -f "${BASH_SOURCE[0]%/*}/github_mirror.sh" ]]; then
  # shellcheck source=github_mirror.sh
  . "${BASH_SOURCE[0]%/*}/github_mirror.sh"
fi

# [Verified 2026-08-30，双来源交叉一致]
#   版本      acme.sh 3.1.4（2026-07-17 发布，当前最新稳定版）
#   tarball   https://codeload.github.com/acmesh-official/acme.sh/tar.gz/3.1.4
#   sha256    e5f8e187bbf5251e0cd8891f2622daab9850366bd17bea9f92c2fe2ee091fd32（439109 字节）
#   交叉验证  FreeBSD ports security/acme.sh 的 distinfo 记录值与之逐字符一致
ACME_VERSION="3.1.4"
ACME_SHA256="e5f8e187bbf5251e0cd8891f2622daab9850366bd17bea9f92c2fe2ee091fd32"
ACME_URL="https://codeload.github.com/acmesh-official/acme.sh/tar.gz/${ACME_VERSION}"

# 输出下载候选源（每行一个）：默认 URL + 各镜像前缀拼接。
# NP_ACME_URL 可整体覆盖下载地址（自建镜像 / 内网），此时不再追加镜像。
acme_download_urls() {
  local u m
  if [[ -n "${NP_ACME_URL:-}" ]]; then
    printf '%s\n' "$NP_ACME_URL"
    return 0
  fi
  printf '%s\n' "$ACME_URL"
  if declare -F np_github_mirrors >/dev/null 2>&1; then
    for m in $(np_github_mirrors); do
      printf '%s/%s\n' "$m" "$ACME_URL"
    done
  fi
}

# 是否已安装（PATH 未包含 /root/.acme.sh 时按绝对路径兜底）
acme_installed() {
  local container="${1:-nextpanel}"
  docker exec "$container" sh -c \
    'command -v acme.sh >/dev/null 2>&1 || [ -x /root/.acme.sh/acme.sh ]' 2>/dev/null
}

# 安装 acme.sh 到容器（幂等）。返回 0=可用，1=安装失败。
acme_install() {
  local container="${1:-nextpanel}"
  if acme_installed "$container"; then
    ok "acme.sh 已存在，跳过安装"
    return 0
  fi

  log "安装 acme.sh $ACME_VERSION 到 $container（用于 SSL 证书申请 / 续期）..."
  # acme.sh 主目录挂载在 ./data/acme（持久化）；官方安装器写入 /root/.acme.sh
  # 候选源在宿主机算好再传进容器：容器内的 sh 没有镜像库，无法自行推导。
  local urls=() u
  while IFS= read -r u; do
    [[ -n "$u" ]] && urls+=("$u")
  done < <(acme_download_urls)

  if docker exec -i "$container" sh -s -- "$ACME_VERSION" "$ACME_SHA256" "${urls[@]}" <<'ACME_INSTALL_EOF'
set -e
v="$1"; want="$2"; shift 2
# 容器内以 root 执行：临时路径必须是随机名。固定路径（/tmp/acme-<版本>.tar.gz）
# 可被站点用户预置符号链接，curl 会跟随链接把内容写到容器内任意文件（如 config.xml）。
work="$(mktemp -d /tmp/acme-src.XXXXXX)" || exit 1
tmp="$(mktemp /tmp/acme.XXXXXX.tar.gz)" || { rm -rf "$work"; exit 1; }
trap 'rm -rf "$work" "$tmp"' EXIT

# 校验工具缺失时不静默放行——没有校验的“固定版本”只剩版本号固定，形同虚设
if ! command -v sha256sum >/dev/null 2>&1; then
  echo "容器内缺少 sha256sum，无法完成校验，已中止安装" >&2
  exit 1
fi

# 直连 GitHub 失败 / 校验不通过时依次尝试镜像；只有 sha256 与固定值一致才继续。
got=""
for url in "$@"; do
  echo "[acme] 下载 $url"
  if ! curl -fsSL --connect-timeout 10 --max-time 180 -o "$tmp" "$url"; then
    echo "[acme] 下载失败，尝试下一个源" >&2
    continue
  fi
  got="$(sha256sum "$tmp" | cut -d' ' -f1)"
  if [ "$got" = "$want" ]; then
    break
  fi
  echo "[acme] sha256 校验失败（got=$got），尝试下一个源" >&2
  got=""
done
if [ "$got" != "$want" ]; then
  echo "[acme] 所有下载源均失败或校验不通过，已中止安装（绝不执行未校验的远程代码）" >&2
  echo "[acme]   期望: $want" >&2
  exit 1
fi
echo "[acme] sha256 校验通过: $got"

mkdir -p "$work"
tar xzf "$tmp" -C "$work"
cd "$work/acme.sh-${v}"

# --home 指向持久化挂载点 ./data/acme；--nocron 是因为续期任务由本脚本统一注册
./acme.sh --install --home /root/.acme.sh --nocron >/dev/null 2>&1

rm -rf "$work" "$tmp"
echo "[acme] acme.sh ${v} 安装完成"
ACME_INSTALL_EOF
  then
    ok "acme.sh $ACME_VERSION 安装完成（sha256 校验通过）"
    return 0
  fi
  warn "acme.sh 安装失败（需容器可访问外网，或 sha256 校验未通过）。请检查上方错误信息后再重试。"
  return 1
}

# 注册每日续期任务（容器 crontab 不持久化，entrypoint 每次启动也会重放）
# 返回：0=任务已就绪；3=acme.sh 未安装（跳过）；1=写入失败。
# 写入后必须回读：容器内 crontab 写失败时旧实现仍打印「已就绪」，
# 证书到期前没有任何告警可查（续期任务根本不存在）。
acme_register_cron() {
  local container="${1:-nextpanel}" rc=0
  docker exec "$container" sh -c '
    if ! command -v acme.sh >/dev/null 2>&1 && [ ! -x /root/.acme.sh/acme.sh ]; then
      exit 3
    fi
    # renew_ssl.sh 的每日任务内部就调用 acme.sh --cron；entrypoint 启动时已写入，
    # 这里若只认 "acme.sh" 会再插一条 03:00 任务，同一分钟重复续期、重复请求 CA。
    # 容器内 crontab 可能为空（输出 stderr），先取全量再 grep 避免管道返回非零：
    _ct="$(crontab -l 2>/dev/null || true)"
    if ! printf "%s\n" "$_ct" | grep -qE "acme\.sh|renew_ssl\.sh"; then
      ( ( printf "%s\n" "$_ct"; echo "0 3 * * * \"/root/.acme.sh/acme.sh\" --cron --home \"/root/.acme.sh\" > /dev/null 2>&1" ) | crontab - ) || exit 1
    fi
    _ct="$(crontab -l 2>/dev/null || true)"
    printf "%s\n" "$_ct" | grep -qE "acme\.sh|renew_ssl\.sh" || exit 1
  ' 2>/dev/null || rc=$?
  if [[ "$rc" -eq 0 ]]; then
    ok "acme.sh 续期任务已就绪"
    return 0
  fi
  if [[ "$rc" -eq 3 ]]; then
    log "acme.sh 未安装，跳过续期任务注册"
    return 3
  fi
  warn "acme.sh 续期任务注册失败（容器 crontab 不可写或容器异常），证书可能无法自动续期，请手动检查 crontab -l"
  return 1
}

# 输出版本号（acme.sh 3.x 首行是仓库 URL，版本号在后续行）
acme_report_version() {
  local container="${1:-nextpanel}" av
  av="$(docker exec "$container" /root/.acme.sh/acme.sh --version 2>/dev/null \
    | grep -oE '^v?[0-9]+\.[0-9]+\.[0-9]+' | head -1 || true)"
  [[ -n "$av" ]] && ok "acme.sh: $av"
  return 0
}
