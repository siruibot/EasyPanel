#!/usr/bin/env bash
#
# lib/os.sh — 发行版识别、版本门禁、Docker Engine 安装与宿主预检
#
# 从 install.sh 下沉的「系统与宿主环境」能力，供安装脚本复用；
# 行为与原 install.sh 内联实现逐字保持一致（严格向后兼容）。
#
# 提供：
#   - os_load                 —— 读取 /etc/os-release（可用 OS_RELEASE_FILE 覆盖），设置 OS_ID/OS_NAME/OS_VERSION/OS_MAJOR
#   - detect_pkg_manager      —— 设置 FAMILY(deb|rhel|suse|arch|alpine|unknown) 与 PKG_MGR
#   - check_version_gate      —— 设置 DEPRECATED / UNTESTED / UNSUPPORTED
#   - install_docker_debian   —— deb 系安装 Docker CE
#   - install_docker_rhel     —— rhel 系安装 Docker CE
#   - install_docker_distro   —— 发行版仓库兜底（国产/衍生系统）
#   - ensure_docker           —— 幂等确保 Docker + Compose 可用
#   - os_preflight            —— 架构 / 容器内 / 内核 / 内存 / 磁盘 / 端口 预检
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
  OS_ID_LIKE=""

  # OS_RELEASE_FILE 可覆盖，便于用夹具在任意机器上测试发行版识别
  local osr="${OS_RELEASE_FILE:-/etc/os-release}"

  if [[ -f "$osr" ]]; then
    # shellcheck source=/dev/null
    . "$osr"
    OS_ID="${ID:-}"
    OS_NAME="${NAME:-}"
    OS_VERSION="${VERSION_ID:-}"
    OS_ID_LIKE="${ID_LIKE:-}"
    OS_MAJOR="${OS_VERSION%%.*}"
    [[ "$OS_MAJOR" =~ ^[0-9]+$ ]] || OS_MAJOR=0
  fi
}

# 基于已 source 的 ID / ID_LIKE / VERSION_ID 推断家族与包管理器。
# 先按 ID/ID_LIKE 关键词归类，再按实际存在的包管理器兜底，覆盖国内外衍生发行版。
detect_pkg_manager() {
  FAMILY="unknown"
  PKG_MGR="unknown"

  local hay
  hay=" $(echo "${ID:-} ${ID_LIKE:-}" | tr '[:upper:]' '[:lower:]') "

  # Debian 系（含 Deepin / UOS / Mint 等衍生）
  case "$hay" in
    *debian*|*ubuntu*|*linuxmint*|*raspbian*|*kali*|*deepin*|*uniontech*|*uos*)
      FAMILY="deb"
      PKG_MGR="apt"
      return 0
      ;;
  esac

  # SUSE 系
  case "$hay" in
    *suse*|*sles*|*sled*)
      FAMILY="suse"
      PKG_MGR="zypper"
      return 0
      ;;
  esac

  # Arch 系
  case "$hay" in
    *arch*|*manjaro*|*endeavouros*|*garuda*)
      FAMILY="arch"
      PKG_MGR="pacman"
      return 0
      ;;
  esac

  # Alpine（宿主可用，但容器仍为 glibc 镜像）
  case "$hay" in
    *alpine*)
      FAMILY="alpine"
      PKG_MGR="apk"
      return 0
      ;;
  esac

  # RHEL 系：包含国际发行版与国内主流衍生版。
  # 顺序：具体关键词在前，`*ol*`（Oracle Linux 的 ID=ol）放最后，
  # 避免短模式抢先匹配、使后面的具体模式永远不可达（SC2221/SC2222）。
  case "$hay" in
    *rhel*|*tencentos*|*centos*|*fedora*|*oracle*|*amzn*|*alma*|*rocky*|\
    *anolis*|*opencloudos*|*openeuler*|*euleros*|*alinux*|*alibaba*|\
    *neokylin*|*kylin*|*bclinux*|*hce*|*ol*)
      FAMILY="rhel"
      if command -v dnf >/dev/null 2>&1; then
        PKG_MGR="dnf"
      else
        PKG_MGR="yum"
      fi
      return 0
      ;;
  esac

  # 兜底：按实际存在的包管理器判定（适配未写明 ID_LIKE 的国产/定制系统）
  if command -v apt-get >/dev/null 2>&1; then
    FAMILY="deb"; PKG_MGR="apt"; return 0
  elif command -v dnf >/dev/null 2>&1; then
    FAMILY="rhel"; PKG_MGR="dnf"; return 0
  elif command -v yum >/dev/null 2>&1; then
    FAMILY="rhel"; PKG_MGR="yum"; return 0
  elif command -v zypper >/dev/null 2>&1; then
    FAMILY="suse"; PKG_MGR="zypper"; return 0
  elif command -v pacman >/dev/null 2>&1; then
    FAMILY="arch"; PKG_MGR="pacman"; return 0
  elif command -v apk >/dev/null 2>&1; then
    FAMILY="alpine"; PKG_MGR="apk"; return 0
  fi
}

# 设置版本门禁标志：DEPRECATED / UNTESTED / UNSUPPORTED。
check_version_gate() {
  DEPRECATED=0
  UNTESTED=0
  UNSUPPORTED=0
  UNSUPPORTED_REASON=""

  local major="${OS_MAJOR:-0}"
  [[ "$major" =~ ^[0-9]+$ ]] || major=0

  if [[ "$FAMILY" == "deb" ]]; then
    local is_ubuntu=0
    case " $(echo "${ID:-} ${ID_LIKE:-}" | tr '[:upper:]' '[:lower:]') " in
      *ubuntu*) is_ubuntu=1 ;;
    esac

    if [[ "$is_ubuntu" -eq 1 ]]; then
      local minor ver
      minor="$(echo "${OS_VERSION:-}" | cut -d. -f2)"
      minor="${minor:-0}"
      ver=$(( major * 100 + minor ))
      if (( ver < 1604 )); then
        UNSUPPORTED=1
        UNSUPPORTED_REASON="Ubuntu ${OS_VERSION}：Docker CE 官方 apt 仓库最早支持 16.04，本版本无可用源"
      elif (( ver < 2004 )); then
        DEPRECATED=1
      elif (( ver > 2604 )); then
        UNTESTED=1
      fi
    elif [[ "${ID:-}" == "debian" ]]; then
      if (( major < 9 )); then
        UNSUPPORTED=1
        UNSUPPORTED_REASON="Debian ${major}：Docker CE 官方 apt 仓库最早支持 Debian 9(stretch)，本版本无可用源"
      elif (( major < 11 )); then
        DEPRECATED=1
      elif (( major > 13 )); then
        UNTESTED=1
      fi
    else
      # Deepin / UOS 等 Debian 衍生：版本号与 Debian 不对应，按测试矩阵外处理
      UNTESTED=1
    fi
  elif [[ "$FAMILY" == "rhel" ]]; then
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
    elif [[ "$OS_ID" =~ ^(anolis|opencloudos|tencentos|openeuler|euleros|kylin|neokylin|bclinux|hce)$ ]]; then
      # 国产 RHEL 衍生：版本号体系各异（如 TencentOS 3、Kylin V10），
      # 不按 major 推断可用性，统一标记为测试矩阵外，由发行版仓库兜底安装。
      UNTESTED=1
    elif (( major <= 6 )) && [[ "$OS_ID" != "ol" && "$OS_ID" != "oracle" && "$OS_ID" != "amzn" && "$OS_ID" != "alinux" && "$OS_ID" != "alinux3" ]]; then
      UNSUPPORTED=1
      UNSUPPORTED_REASON="${OS_NAME} ${OS_VERSION}：Docker CE 官方无对应仓库，无法自动安装 Docker"
    elif (( major < 8 )); then
      DEPRECATED=1
    elif (( major > 10 )) && [[ "$OS_ID" != "fedora" && "$OS_ID" != "amzn" ]]; then
      UNTESTED=1
    fi
  elif [[ "$FAMILY" == "suse" ]]; then
    if [[ "$OS_ID" == "opensuse-leap" || "$OS_ID" == "opensuse" ]]; then
      local minor
      minor="$(echo "${OS_VERSION:-}" | cut -d. -f2)"
      minor="${minor:-0}"
      if (( major < 15 || (major == 15 && minor < 4) )); then
        DEPRECATED=1
      fi
    else
      # SLES / SLED 等商业版本差异较大，按测试矩阵外处理
      UNTESTED=1
    fi
  elif [[ "$FAMILY" == "arch" ]]; then
    UNTESTED=1
  elif [[ "$FAMILY" == "alpine" ]]; then
    # Alpine 可作为宿主，但容器仍是 glibc 镜像，属实验性支持
    UNTESTED=1
  fi
}

# ───────────────────────── Docker 安装 ─────────────────────────
install_docker_debian() {
  local repo="$1"
  # 衍生版的 ID（linuxmint / raspbian / kali / deepin …）在 Docker 官方仓库里
  # 没有对应目录，直接拼 URL 必然 404；按其兼容的上游仓库映射。
  case "$repo" in
    ubuntu|debian) ;;
    *)
      case " ${ID_LIKE:-} ${ID:-} " in
        *ubuntu*|*linuxmint*|*zorin*|*pop*|*elementary*) repo="ubuntu" ;;
        *debian*|*raspbian*|*kali*|*deepin*|*uos*|*uniontech*) repo="debian" ;;
      esac
      ;;
  esac

  local codename=""
  # Mint / Pop!_OS 等衍生版的 lsb_release -cs 返回自身代号，Docker 官方仓库
  # 只认上游代号；os-release 的 UBUNTU_CODENAME 才是正确值。
  # Debian 的 os-release 没有 UBUNTU_CODENAME，只有 VERSION_CODENAME；此前只读前者，
  # 最小化 Debian（未装 lsb-release）会在下面 lsb_release 兜底前直接 die。
  codename="$(
    # shellcheck disable=SC1091
    . /etc/os-release 2>/dev/null
    printf '%s' "${UBUNTU_CODENAME:-${VERSION_CODENAME:-}}"
  )"
  [[ -n "$codename" ]] || codename="$(lsb_release -cs 2>/dev/null || echo "")"
  [[ -z "$codename" ]] && die "无法获取 Debian/Ubuntu 发行版代号（lsb_release 失败）。"

  apt-get update
  apt-get install -y ca-certificates curl gnupg lsb-release

  # Docker CE 软件源：mirror.sh 会按国内镜像站探测并写入 DOCKER_CE_BASE；
  # 此处再校验一次，镜像不可用时回退官方源，避免一次探测后站点失效导致安装中断。
  local docker_base="${DOCKER_CE_BASE:-https://download.docker.com}"
  if [[ "$docker_base" != "https://download.docker.com" ]] \
     && ! curl -fsSL -o /dev/null --connect-timeout 5 -m 10 \
            "${docker_base}/linux/${repo}/gpg" 2>/dev/null; then
    warn "Docker CE 镜像源不可用：${docker_base}，回退官方源"
    docker_base="https://download.docker.com"
  fi
  log "Docker CE 软件源: ${docker_base}/linux/${repo}"

  install -m 0755 -d /etc/apt/keyrings
  # 重跑 / 断点续装时旧 keyring 已存在：`gpg --dearmor -o` 会弹出覆盖确认并读到 EOF
  # 而失败，pipefail 让整条管道判失败，最终退化成发行版仓库的旧版 Docker。先删保证幂等。
  rm -f /etc/apt/keyrings/docker.gpg
  curl -fsSL "${docker_base}/linux/${repo}/gpg" \
    | gpg --dearmor -o /etc/apt/keyrings/docker.gpg
  chmod a+r /etc/apt/keyrings/docker.gpg

  echo \
    "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] \
    ${docker_base}/linux/${repo} ${codename} stable" \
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

  # Docker CE 软件源：mirror.sh 探测出的国内镜像优先；不可用时回退官方源。
  local docker_base="${DOCKER_CE_BASE:-https://download.docker.com}"
  if [[ "$docker_base" != "https://download.docker.com" ]] && command -v curl >/dev/null 2>&1 \
     && ! curl -fsSL -o /dev/null --connect-timeout 5 -m 10 \
            "${docker_base}/linux/${repo}/docker-ce.repo" 2>/dev/null; then
    warn "Docker CE 镜像源不可用：${docker_base}，回退官方源"
    docker_base="https://download.docker.com"
  fi
  local docker_repo_url="${docker_base}/linux/${repo}/docker-ce.repo"
  log "Docker CE 仓库: ${repo} (releasever=${rel})"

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

install_docker_suse() {
  zypper --non-interactive --gpg-auto-import-keys refresh >/dev/null 2>&1 || true
  zypper --non-interactive install docker docker-compose
}

install_docker_arch() {
  pacman -Sy --noconfirm docker docker-compose
}

install_docker_alpine() {
  apk add --no-cache docker docker-cli-compose 2>/dev/null \
    || apk add --no-cache docker docker-compose
}

# 发行版仓库兜底：官方 Docker CE 仓库不覆盖的国产/衍生系统走这里
install_docker_distro() {
  case "$FAMILY" in
    deb)
      apt-get update || true
      apt-get install -y docker.io docker-compose-v2 2>/dev/null \
        || apt-get install -y docker.io docker-compose
      ;;
    rhel)
      if [[ "$PKG_MGR" == "dnf" ]]; then
        dnf install -y docker docker-compose-plugin 2>/dev/null \
          || dnf install -y docker docker-compose
      else
        yum install -y docker docker-compose-plugin 2>/dev/null \
          || yum install -y docker docker-compose
      fi
      ;;
    suse) install_docker_suse ;;
    arch) install_docker_arch ;;
    alpine) install_docker_alpine ;;
    *) return 1 ;;
  esac
}

ensure_docker() {
  if command -v docker >/dev/null 2>&1; then
    if docker info >/dev/null 2>&1; then
      ok "Docker 已安装且运行"
      return 0
    fi
    # 已安装但守护进程没起来：先尝试启动，避免把时间花在"重装 Docker"上
    # （常见于刚开机 / 手工 stop / 升级内核后未启动；重装既慢又可能失败）。
    log "检测到 Docker 已安装但未运行，尝试启动守护进程..."
    if command -v systemctl >/dev/null 2>&1; then
      systemctl start docker >/dev/null 2>&1 || true
    elif command -v rc-service >/dev/null 2>&1; then
      rc-service docker start >/dev/null 2>&1 || true
    elif command -v service >/dev/null 2>&1; then
      service docker start >/dev/null 2>&1 || true
    fi
    if docker info >/dev/null 2>&1; then
      ok "Docker 守护进程已启动"
      return 0
    fi
    warn "Docker 已安装但无法启动，继续尝试安装 / 修复 Docker 包"
  fi

  if [[ "${SKIP_DOCKER_INSTALL:-0}" -eq 1 ]]; then
    # 跳过安装的前提是 Docker 真实存在；原实现无条件返回成功，
    # 在完全没有 Docker 的机器上会让安装继续跑到 compose 阶段才以晦涩错误失败。
    if command -v docker >/dev/null 2>&1; then
      docker info >/dev/null 2>&1 \
        || warn "SKIP_DOCKER_INSTALL=1：docker 命令存在但守护进程不可用，后续步骤可能失败"
      ok "跳过 Docker 自动安装（SKIP_DOCKER_INSTALL=1）"
      return 0
    fi
    die "SKIP_DOCKER_INSTALL=1 但未找到 docker 命令；请先手动安装 Docker 或去掉该变量"
  fi

  log "开始安装 Docker Engine + Compose 插件..."
  local installed=0
  case "$FAMILY" in
    deb)
      if install_docker_debian "$OS_ID"; then installed=1; fi
      ;;
    rhel)
      if install_docker_rhel; then installed=1; fi
      ;;
    suse | arch | alpine)
      : # 直接走发行版仓库
      ;;
    *)
      die "当前发行版未实现自动安装 Docker，请手动安装后重试。"
      ;;
  esac

  if [[ "$installed" -ne 1 ]]; then
    warn "官方 Docker 仓库安装不可用，改用发行版仓库（版本可能较旧）..."
    if ! install_docker_distro; then
      die "Docker 自动安装失败。请参考 https://docs.docker.com/engine/install/ 手动安装后重试。"
    fi
  fi

  # 服务管理：systemd 为主，Alpine 走 OpenRC
  if command -v systemctl >/dev/null 2>&1; then
    systemctl enable --now docker >/dev/null 2>&1 || true
  elif command -v rc-update >/dev/null 2>&1; then
    rc-update add docker default >/dev/null 2>&1 || true
    service docker start >/dev/null 2>&1 || true
  fi

  if ! docker info >/dev/null 2>&1; then
    die "Docker 安装后无法启动，请检查系统日志。"
  fi
  ok "Docker 安装完成并已启动"
}

# ───────────────────────── 宿主预检 ─────────────────────────
# 非致命检查：架构、容器内环境、内核、内存、磁盘、init 系统与端口占用。
# 只告警不阻断，避免在定制系统上误杀可用环境。
os_preflight() {
  HOST_ARCH="$(uname -m)"
  case "$HOST_ARCH" in
    x86_64 | amd64) ;;
    aarch64 | arm64) warn "当前架构 ${HOST_ARCH}：nextpanel 镜像当前仅验证 x86_64，可能无法启动" ;;
    *) warn "当前架构 ${HOST_ARCH} 未经验证，如启动失败请换用 x86_64" ;;
  esac

  if [[ -f /.dockerenv || -f /run/.containerenv ]]; then
    warn "检测到当前环境本身运行在容器内，Docker-in-Docker 不受支持"
  fi

  local k_major k_minor
  k_major="$(uname -r | cut -d. -f1)"
  k_minor="$(uname -r | cut -d. -f2)"
  k_major="${k_major:-0}"; k_minor="${k_minor:-0}"
  if (( k_major < 3 || (k_major == 3 && k_minor < 10) )); then
    warn "内核 $(uname -r) 低于 Docker 建议的 3.10，可能无法运行"
  fi

  local mem_kb
  mem_kb="$(awk '/MemTotal/{print $2}' /proc/meminfo 2>/dev/null || echo 0)"
  if [[ "$mem_kb" =~ ^[0-9]+$ ]] && (( mem_kb > 0 && mem_kb < 1048576 )); then
    warn "可用内存不足 1GB（当前 $((mem_kb / 1024))MB），面板与 MySQL 可能 OOM"
  fi

  local avail_kb
  avail_kb="$(df -Pk /var/lib/docker 2>/dev/null | awk 'NR==2{print $4}' || true)"
  [[ "$avail_kb" =~ ^[0-9]+$ ]] || avail_kb="$(df -Pk / 2>/dev/null | awk 'NR==2{print $4}' || true)"
  if [[ "$avail_kb" =~ ^[0-9]+$ ]] && (( avail_kb < 5242880 )); then
    warn "可用磁盘不足 5GB（当前 $((avail_kb / 1024))MB），镜像构建与备份可能失败"
  fi

  if ! command -v systemctl >/dev/null 2>&1 && ! command -v rc-update >/dev/null 2>&1; then
    warn "未检测到 systemd / OpenRC，Docker 服务需手动启动"
  fi

  if command -v ss >/dev/null 2>&1; then
    local p listening
    # 先取全量再匹配：`ss | awk | grep -q` 在 pipefail 下可能因 grep 提前退出、
    # 上游收到 SIGPIPE 而返回非 0，导致「端口已占用」被漏报。
    listening="$(ss -ltn 2>/dev/null | awk '{print $4}')"
    for p in 80 443 3311 3312 3313; do
      if grep -qE "[:.]${p}$" <<< "$listening"; then
        warn "端口 ${p} 已被占用，安装后可能无法启动"
      fi
    done
  fi

  return 0
}
