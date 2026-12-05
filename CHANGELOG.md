# Changelog

本项目遵循 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/) 与
[语义化版本](https://semver.org/lang/zh-CN/)。发布由 `vX.Y.Z` 标签触发，
并校验 `runtime.php` 中的 `EASYPANEL_VERSION` 与标签一致。

## [Unreleased]

### Added
- `auto-update.sh`：每日自动同步 `origin` 当前分支（systemd timer / cron），只做
  fast-forward，复用 `upgrade.sh` 的备份、健康检查与回滚；脏工作区、分叉、远端不可达、
  同版本失败自动跳过。安装默认启用，可用 `AUTO_UPDATE=0` 或 `--no-auto-update` 关闭。
- `upgrade.sh` 增加 `flock` 升级互斥锁，避免自动更新与手动升级并发停机。
- `Makefile`：`install / upgrade / uninstall / add-php / backup / lint / smoke` 统一入口。
- `tests/smoke.sh`：静态校验（`--static`）与真实起容器冒烟（`--up`）。
- `tools/doctor.sh`：只读部署体检（运行时 / .env / 容器健康 / 端口 / 磁盘 / 备份完整性）。
- `tools/sql-audit.sh`：SQL 注入面静态审计，`--strict` 作为 CI 门禁。
- `tools/exec-audit.sh`：命令 / 文件 / 反序列化攻击面审计，含 shell 拼接人工复核清单。
- `docs/architecture.md`：分层架构、请求链路、数据与安全边界总览。
- `docs/compatibility.md`：国际 + 国产发行版兼容矩阵与新增适配指引。
- `tests/os-detect.sh`：发行版识别 / 版本门禁夹具测试，`make os-test`。
- `upgrade.sh`：升级后优先等待容器 healthcheck 变为 healthy，旧镜像自动回退端口探测。
- `tools/php8-audit.sh`：PHP 8 兼容性静态审计，`--strict` 可作为迁移门禁。
- CI：`bash -n`、`shellcheck(error)`、`php -l`、`compose config`、PHP 8 审计。
- Release 工作流：标签发布 + 版本一致性校验。
- 可选 `docker-compose.socket-proxy.yml`：Docker Socket API 白名单代理。
- CI 增加 PHP 8.2 语法矩阵，与 7.4 并行验证。

### Changed
- `upgrade.sh` 增加备份前磁盘空间预检，并对备份做 `tar -tzf` 完整性校验 + sha256 留存。
- `make backup` 改为停容器后的离线一致性备份，同样做完整性校验与 sha256。
- `add_php.sh` 生成的 php-fpm 服务增加 9000 端口健康检查。
- `install.sh` 拆分为编排入口，系统/Docker/BBR 下沉到 `lib/os.sh`，Compose 能力下沉到 `lib/compose.sh`。
- `upgrade.sh / uninstall.sh / add_php.sh` 复用统一 Compose 逻辑。
- kangle / php-fpm 增加 `no-new-privileges`；kangle 增加 3311 健康检查。
- php-fpm 镜像加入 OPcache 基线并关闭 `expose_php`。
- 固定基础镜像小版本：`centos:7.9.2009`、`mysql:8.0`。

### Fixed
- `entrypoint.sh` 使用 `curl | sh` 安装 acme.sh → 固定版本 + sha256 校验。
- 面板 38 处 `define(CONST, ...)` 未加引号（PHP 8 会致命）统一修正。
- 会话启用 `use_strict_mode`；口令/流水号改用 CSPRNG。
- SQLite 连接设置 `busy_timeout=5000`。
- 修复 `dispatch` / `checkIfActive` / `is_mobile_request` / `out_error` 未定义索引。
- `db_escape()` 由「无返回值的 HTML 转义」修正为「返回单引号翻倍的 SQL 转义」。
- DAO `FIELD_TYPE_DATETIME` 仅放行数据库时间表达式，其余按字符串转义。
- `ORDER BY` 增加 `safeOrder()` 白名单，非法排序回落到默认值。
- 修复审计脚本分隔符缺陷：正则内含 `|` 导致高危规则被截断（php8/sql/exec 三处）。
- `utils.api.php` 的 WINDIR 命令拼接统一 `escapeshellarg`。
- `sysinfo.lib.php` 用动态属性访问替代 `eval`，并对属性名做标识符校验。
- zip 解压增加 zip-slip 预校验与解压后符号链接检测；上传导入增加 `is_uploaded_file` 校验。
- 面板全局增加 `X-Content-Type-Options` / `X-Frame-Options` / `Referrer-Policy` 安全响应头。
- 系统适配层扩展至 deb / rhel / suse / arch / alpine，覆盖麒麟、统信、龙蜥、
  OpenCloudOS、openEuler、TencentOS、阿里云 Linux 等国产衍生。
- Docker 官方仓库不可用时自动回退发行版仓库；Compose 门禁兼容 `docker-compose` v1。
- `mirror.sh` 复用 `lib/os.sh` 家族识别，消除两份检测逻辑；国产衍生 Docker 源
  按兼容大版本映射到 `centos/{7,8,9}`。
- 安装前新增宿主预检：架构、容器内环境、内核、内存、磁盘、init 与端口占用。
- 修正 `define(TPL_ROOT)` 常量名与重复拼接的页面标题。

## [2.6.30]

- 基线版本（见仓库历史提交）。
