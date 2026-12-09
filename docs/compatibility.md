# 系统兼容矩阵

NextPanel 面向 Linux 宿主机部署。系统适配层位于 `lib/os.sh`，
通过 `ID` / `ID_LIKE` 归类 + 包管理器探测兜底；可用
`tests/os-detect.sh` 在任意机器上离线验证识别结果。

图例：**✅ 支持**（已在实际环境验证） · **🟡 可用未测**（逻辑已适配，需真机反馈） ·
**🟠 旧版/EOL**（可装但仅告警） · **⛔ 不支持**

## 国际发行版

| 家族 | 发行版 | 版本 | 状态 | 说明 |
|---|---|---|---|---|
| deb | Debian | 11 / 12 / 13 | ✅ | 官方 Docker CE apt 源 |
| deb | Debian | 9 / 10 | 🟠 | 已 EOL，仅告警 |
| deb | Debian | ≤ 8 | ⛔ | 无 Docker CE 源 |
| deb | Ubuntu | 20.04 / 22.04 / 24.04 / 26.04 | ✅ | 官方 Docker CE apt 源 |
| deb | Ubuntu | 16.04 – 18.04 | 🟠 | 已 EOL，仅告警 |
| deb | Ubuntu | ≤ 14.04 | ⛔ | 无 Docker CE 源 |
| deb | Linux Mint | 20+ | 🟡 | 走 Ubuntu 源/发行版仓库兜底 |
| rhel | RHEL | 7 – 10 | 🟡 | 7 已 EOL，仅告警 |
| rhel | CentOS Linux | 7 | 🟠 | EOL，依赖 vault 换源 |
| rhel | CentOS Linux | 6 | ⛔ | 无 Docker CE 仓库 |
| rhel | CentOS Stream | 8 / 9 / 10 | ✅ | 8 标记 EOL 告警 |
| rhel | Rocky / AlmaLinux | 8 / 9 | ✅ | |
| rhel | Oracle Linux | 7 – 9 | ✅ | |
| rhel | Fedora | 当前版本 | ✅ | 走 `fedora` Docker 源 |
| rhel | Amazon Linux | 2 / 2023 | ✅ | 2023 映射 centos/9 |
| suse | openSUSE Leap | 15.4+ | 🟡 | `zypper` 安装 |
| suse | openSUSE Leap | < 15.4 | 🟠 | 仅告警 |
| suse | SLES / SLED | 15 | 🟡 | 商业版本差异大 |
| arch | Arch / Manjaro | rolling | 🟡 | `pacman` 安装 |
| alpine | Alpine（宿主机） | 3.16+ | 🟡 | 实验性：容器仍是 glibc 镜像 |

## 国内发行版

| 家族 | 发行版 | 版本 | 状态 | 说明 |
|---|---|---|---|---|
| rhel | 银河麒麟 Kylin | V10 / V11 | 🟡 | 版本号为 V10 类，走发行版仓库兜底 |
| rhel | 中标麒麟 NeoKylin | 7 | 🟡 | |
| deb | 统信 UOS | 20 / 23 | 🟡 | Debian 衍生 |
| deb | Deepin | 20 / 23 | 🟡 | Debian 衍生 |
| rhel | OpenCloudOS | 8 / 9 | 🟡 | |
| rhel | Anolis OS（龙蜥） | 7 / 8 | 🟡 | |
| rhel | TencentOS Server | 2 / 3 | 🟡 | 版本号与 RHEL 不对应，不按 major 推断 |
| rhel | openEuler | 20.03 / 22.03 / 24.03 | 🟡 | |
| rhel | EulerOS | 2.0+ | 🟡 | |
| rhel | Alibaba Cloud Linux | 2 / 3 | 🟡 | |
| rhel | BClinux / HCE | 对应版本 | 🟡 | |

## 适配机制

1. **识别**：`os_load` 读取 `/etc/os-release`（`OS_RELEASE_FILE` 可覆盖），
   `detect_pkg_manager` 先按 `ID`/`ID_LIKE` 关键词归类，再按实际存在的
   `apt-get` / `dnf` / `yum` / `zypper` / `pacman` / `apk` 兜底。
2. **门禁**：`check_version_gate` 只对明确无源的版本判 `UNSUPPORTED`；
   EOL 与国产衍生统一走 `DEPRECATED` / `UNTESTED` 告警，不阻断。
3. **Docker 安装**：优先官方 Docker CE 仓库；失败或发行版不覆盖时，
   回退到发行版仓库（`docker.io` / `docker` / `docker-compose`）。
   Compose 同时支持 plugin 与 `docker-compose` v1，兼容老系统。
4. **预检**：`os_preflight` 检查架构、容器内环境、内核、内存、磁盘、
   init 系统与端口占用，只告警不阻断。

## 已知限制

- **架构**：nextpanel 镜像当前仅验证 `x86_64`；`aarch64` 可能无法启动。
- **Alpine 宿主**：Docker 可用，但项目容器基于 glibc，属实验性支持。
- **Docker-in-Docker**：不支持在容器内再安装本面板。
- **Windows / macOS 宿主**：不支持，仅支持 Linux。
- **国产系统**：依赖发行版仓库提供的 Docker 版本，功能以实际镜像为准；
  遇到问题请附 `ID`/`ID_LIKE`/`VERSION_ID` 与 `docker version` 反馈。

## 新增发行版适配

1. 在 `tests/os-detect.sh` 增加一行 `probe` 夹具（ID / ID_LIKE / 版本 / 期望）。
2. 若为新的包管理器家族，在 `lib/os.sh::detect_pkg_manager` 增加归类，
   并在 `install_docker_distro` 增加安装分支。
3. 运行 `make os-test` 与 `make lint`。
