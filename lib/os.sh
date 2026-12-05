#!/usr/bin/env bash
#
# lib/os.sh — 发行版识别、版本门禁、Docker Engine 安装与 BBR
#
# 从 install.sh 下沉的「系统与宿主环境」能力，供安装脚本复用；
# 行为与原 install.sh 内联实现逐字保持一致（严格向后兼容）。
#
# 提供：
#   - os_load                 —— 读取 /etc/os-release，设置 OS_ID/OS_NAME/OS_VERSION/OS_MAJOR
#   - detect_pkg_manager      —— 设置 FAMILY(deb|rhel|unknown) 与 PKG_MGR
#   - check_version_gate      —— 设置 DEPRECATED / UNTESTED / UNSUPPORTED
#   - install_docker_debian   —— deb 系安装 Docker CE
#   - install_docker_rhel     —— rhel 系安装 Docker CE
#   - ensure_docker           —— 幂等确保 Docker + Compose 可用
#   - kernel_supports_bbr     —— 内核是否 >= 4.9
#   - enable_bbr              —— 启用 TCP BBR
#
# 设计约束：被 source，不直接执行副作用；依赖 lib/common.sh 的 log/ok/warn/die。
# shellcheck shell=bash

[[ -n "${_KANGLE_OS_LOADED:-}" ]] && return 0
_KANGLE_OS_LOADED=1

# ───────────────────────── 发行版检测 ─────────────────────────
os_load() {
  OS_ID=""
  OS_NAME=""
  OS_VERSION=""
  OS_MAJOR=0

  if [[ -f /etc/os-release ]]; then
    # shellcheck source=/dev/null
    . /etc/os-release
    OS_ID="${ID:-}"
    OS_NAME="${NAME:-}"
    OS_VERSION="${VERSION_ID:-}"
    OS_MAJOR="${OS_VERSION%%.*}"
  fi
}

# 基于已 source 的 ID / ID_LIKE / VERSION_ID 推断家族与包管理器。
detect_pkg_manager() {
  FAMILY="unknown"
  PKG_MGR="unknown"

  local hay
  hay="$(echo "${ID:-} ${ID_LIKE:-}" | tr '[:upper:]' '[:lower:]')"

  case "$hay" in
    *debian*|*ubuntu*|*linuxmint*|*raspbian*|*kali*)
      FAMILY="deb"
      PKG_MGR="apt"
      return 0
      ;;
  esac

  case "$hay" in
    *rhel*|*centos*|*fedora*|*ol*|*oracle*|*amzn*|*alma*|*rocky*)
      FAMILY="rhel"
      if command -v dnf >/dev/null 2>&1; then
        PKG_MGR="dnf"
      else
        PKG_MGR="yum"
      fi
      return 0
      ;;
  esac

  FAMILY="unknown"
  PKG_MGR="unknown"
}

# 设置版本门禁标志：DEPRECATED / UNTESTED / UNSUPPORTED。
check_version_gate() {
  DEPRECATED=0
  UNTESTED=0
  UNSUPPORTED=0
  UNSUPPORTED_REASON=""

  if [[ "$FAMILY" == "deb" ]]; then
    local is_ubuntu=0
    case " $(echo "${ID:-} ${ID_LIKE:-}" | tr '[:upper:]' '[:lower:]') " in
      *ubuntu*) is_ubuntu=1 ;;
    esac

    if [[ "$is_ubuntu" -eq 1 ]]; then
      local major minor ver
      major="$(echo "${OS_VERSION:-}" | cut -d. -f1)"
      minor="$(echo "${OS_VERSION:-}" | cut -d. -f2)"
      major="${major:-0}"; minor="${minor:-0}"
      ver=$(( major * 100 + minor ))
      if (( ver < 1604 )); then
        UNSUPPORTED=1
        UNSUPPORTED_REASON="Ubuntu ${OS_VERSION}：Docker CE 官方 apt 仓库最早支持 16.04，本版本无可用源"
      elif (( ver < 2004 )); then
        DEPRECATED=1
      elif (( ver > 2604 )); then
        UNTESTED=1
      fi
    else
      local major="${OS_MAJOR:-0}"
      major="${major:-0}"
      if (( major < 9 )); then
        UNSUPPORTED=1
        UNSUPPORTED_REASON="Debian ${major}：Docker CE 官方 apt 仓库最早支持 Debian 9(stretch)，本版本无可用源"
      elif (( major < 11 )); then
        DEPRECATED=1
      elif (( major > 13 )); then
        UNTESTED=1
      fi
    fi
  elif [[ "$FAMILY" == "rhel" ]]; then
    local major="${OS_MAJOR:-0}"
    major="${major:-0}"
    if [[ "$OS_ID" == "centos" || "$OS_ID" == "centos-linux" ]]; then
      if (( major <= 6 )); then
        UNSUPPORTED=1
        UNSUPPORTED_REASON="CentOS Linux ${OS_VERSION}：Docker CE 官方无 centos/6 仓库（实测 404），无法自动安装 Docker"
      else
        DEPRECATED=1
      fi
    elif [[ "$OS_ID" == "centos-stream" || "$OS_ID" == "centos_stream" ]] && (( major <= 8 )); then
      DEPRECATED=1
    elif [[ "$OS_ID" == "alinux" || "$OS_ID" == "alinux3" ]]; then
      :
    elif (( major <= 6 )) && [[ "$OS_ID" != "ol" && "$OS_ID" != "oracle" && "$OS_ID" != "amzn" && "$OS_ID" != "alinux" && "$OS_ID" != "alinux3" ]]; then
      UNSUPPORTED=1
      UNSUPPORTED_REASON="${OS_NAME} ${OS_VERSION}：Docker CE 官方无对应仓库，无法自动安装 Docker"
    elif (( major < 8 )); then
      DEPRECATED=1
    elif (( major > 10 )) && [[ "$OS_ID" != "fedora" && "$OS_ID" != "amzn" ]]; then
      UNTESTED=1
    fi
  fi
}

# ───────────────────────── Docker 安装 ─────────────────────────
install_docker_debian() {
  local repo="$1"
  local codename
  codename="$(lsb_release -cs 2>/dev/null || echo "")"
  [[ -z "$codename" ]] && die "无法获取 Debian/Ubuntu 发行版代号（lsb_release 失败）。"

  apt-get update
  apt-get install -y ca-certificates curl gnupg lsb-release

  install -m 0755 -d /etc/apt/keyrings
  curl -fsSL "https://download.docker.com/linux/${repo}/gpg" \
    | gpg --dearmor -o /etc/apt/keyrings/docker.gpg
  chmod a+r /etc/apt/keyrings/docker.gpg

  echo \
    "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] \
    https://download.docker.com/linux/${repo} ${codename} stable" \
    > /etc/apt/sources.list.d/docker.list

  apt-get update
  apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
}

install_docker_rhel() {
  local pkg_manager="dnf"
  command -v dnf >/dev/null 2>&1 || pkg_manager="yum"

  # Docker 官方 repo 必须按发行版推导（实测 2026-09，见 v3更新方案.md §2.5）：
  #   centos/{7,8,9,10} = 200；centos/6 = 404；centos/2023 = 404；
  #   centos/{39,40,41} = 404（Fedora 必须走 fedora）；rhel/7 = 404（映射 centos/7）。
  # 推导值由 mirror.sh 写入 $STATE_DIR/mirror.env（DOCKER_REPO / DOCKER_RELEASEVER）；
  # 缺失时回退到按 OS_ID 的静态判断，保证行为不劣化。
  local repo="${DOCKER_REPO:-}" rel="${DOCKER_RELEASEVER:-}"
  if [[ -z "$repo" ]]; then
    if [[ "$OS_ID" == "fedora" ]]; then repo="fedora"; else repo="centos"; fi
  fi
  [[ -z "$rel" ]] && rel="${OS_MAJOR:-7}"
  if [[ "$repo" == "amzn2023" ]]; then
    repo="centos"; rel="9"
  fi

  local docker_repo_url="https://download.docker.com/linux/${repo}/docker-ce.repo"
  log "Docker 官方仓库: ${repo} (releasever=${rel})"

  if [[ "$pkg_manager" == "yum" ]]; then
    yum install -y yum-utils
    yum-config-manager --add-repo "$docker_repo_url"
  else
    $pkg_manager -y install dnf-plugins-core
    $pkg_manager config-manager --add-repo "$docker_repo_url"
  fi

  # repo 文件里的 $releasever 会展开成本机版本号，可能与所选仓库目录不同
  # （AL2023: 2023→9）。不改写就会 404。用 [$] 避免 shell 展开。
  local repofile="/etc/yum.repos.d/docker-ce.repo"
  if [[ -f "$repofile" ]]; then
    sed -i "s/[\$]releasever/${rel}/g" "$repofile" 2>/dev/null || true
  fi

  if [[ "$pkg_manager" == "yum" ]]; then
    yum install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  else
    $pkg_manager install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
  fi
}

ensure_docker() {
  if command -v docker >/dev/null 2>&1; then
    if docker info >/dev/null 2>&1; then
      ok "Docker 已安装且运行"
      return 0
    fi
  fi

  if [[ "${SKIP_DOCKER_INSTALL:-0}" -eq 1 ]]; then
    ok "检测到可用 Docker，跳过自动安装"
    return 0
  fi

  log "开始安装 Docker Engine + Compose 插件..."
  case "$FAMILY" in
    deb)
      install_docker_debian "$OS_ID"
      ;;
    rhel)
      install_docker_rhel
      ;;
    *)
      die "当前发行版未实现自动安装 Docker，请手动安装后重试。"
      ;;
  esac

  systemctl enable --now docker

  if ! docker info >/dev/null 2>&1; then
    die "Docker 安装后无法启动，请检查系统日志。"
  fi
  ok "Docker 安装完成并已启动"
}

# ───────────────────────── BBR ─────────────────────────
# 内核 >= 4.9 才支持 TCP BBR；返回 0 表示支持
kernel_supports_bbr() {
  local k_major k_minor
  k_major="$(uname -r | cut -d. -f1)"
  k_minor="$(uname -r | cut -d. -f2)"
  k_major="${k_major:-0}"; k_minor="${k_minor:-0}"
  if (( k_major > 4 )) || { (( k_major == 4 )) && (( k_minor >= 9 )); }; then
    return 0
  fi
  return 1
}

enable_bbr() {
  local kernel_major kernel_minor
  kernel_major="$(uname -r | cut -d. -f1)"
  kernel_minor="$(uname -r | cut -d. -f2)"

  if [[ "$kernel_major" -lt 4 || ( "$kernel_major" -eq 4 && "$kernel_minor" -lt 9 ) ]]; then
    warn "当前内核 $(uname -r) 不支持 BBR（需 >= 4.9），跳过。"
    return 1
  fi

  if ! modprobe tcp_bbr >/dev/null 2>&1; then
    warn "无法加载 tcp_bbr 模块，跳过 BBR。"
    return 1
  fi

  if ! grep -qxF 'net.core.default_qdisc = fq' /etc/sysctl.conf && ! grep -qxF 'net.ipv4.tcp_congestion_control = bbr' /etc/sysctl.conf; then
    cat >> /etc/sysctl.conf <<'EOF'

# 启用 TCP BBR（由 install.sh 添加）
net.core.default_qdisc = fq
net.ipv4.tcp_congestion_control = bbr
EOF
  else
    log "BBR 配置已存在 /etc/sysctl.conf，跳过重复追加"
  fi
  sysctl -p >/dev/null 2>&1

  if [[ "$(sysctl -n net.ipv4.tcp_congestion_control 2>/dev/null)" == "bbr" ]]; then
    ok "BBR 已启用"
    return 0
  fi

  warn "BBR 配置已写入，但当前未生效（可能需要重启）。"
}
