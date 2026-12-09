# 架构总览

本文档描述 NextPanel（下一代智能面板）当前（3.3.x）的部署架构、请求链路、数据流向与安全边界，
其中 CDN 模块称为「下一代智能CDN」、DNS 模块称为「下一代智能DNS」、
网站引擎（原 Kangle）称为「下一代智能引擎核心」、Docker 容器层称为
「下一代智能虚拟化容器」；PHP、MySQL、phpMyAdmin 保持通用基础设施命名。
作为迭代与排障的入口。迁移路线见 [migration-plan.md](migration-plan.md)。

---

## 1. 分层总览

```mermaid
flowchart TB
    subgraph Host["宿主机"]
        I[install.sh / upgrade.sh]
        L[lib: common / os / compose]
        ENV[.env]
        DATA[./data 持久化目录]
        SOCK[/var/run/docker.sock/]
    end

    subgraph Net["nextpanel_net"]
        K[NextPanel 主容器<br/>引擎核心 + 面板]
        M[(mysql8)]
        P[php-fpm 容器<br/>按版本生成]
    end

    U1[管理员浏览器] -->|3311 / 3312| K
    U2[站点访客] -->|80 / 443| K
    K -->|站点 PHP| P
    K -->|面板数据| SQLITE[(vhs.db SQLite)]
    P -->|站点数据库| M
    I --> L
    L --> ENV
    L --> DATA
    K -. 容器/宿主管理 .-> SOCK
```

| 层 | 组成 | 职责 |
|---|---|---|
| 入口编排 | `install.sh` `upgrade.sh` `uninstall.sh` `add_php.sh` | 检测、换源、编排、备份、回滚 |
| 能力层 | `lib/common.sh` `lib/os.sh` `lib/compose.sh` | 日志、状态、发行版、Docker、Compose、端口/健康等待 |
| 运行时 | `docker-compose.yml` / `docker-compose.cdn.yml` | full 与 CDN-only 两种形态 |
| 面板 | `data/kangle/nodewww/webftp` | runtime / dispatch / control / api / dao / 模板 |
| 质量 | `tools/*-audit.sh` `tests/smoke.sh` `.github/workflows` | 静态门禁与冒烟 |

---

## 2. 安装与升级流程

```mermaid
sequenceDiagram
    participant Ops as 运维
    participant I as install/upgrade
    participant L as lib/*
    participant D as Docker
    Ops->>I: 执行
    I->>L: 检测发行版 / Compose / 模式
    alt 首次安装
        I->>D: 安装 Docker、写 .env、构建并启动
    else 升级
        I->>I: 磁盘预检 + 停容器 + 离线备份(tar+sha256)
        I->>D: git 更新后 up -d --build
        I->>D: 等引擎核心 healthcheck healthy
        alt 健康失败
            I->>D: 回滚到原镜像/提交
        end
    end
```

- 升级基线提交与回滚逻辑在 `upgrade.sh`；备份产物在 `backups/`。
- 健康判定：优先 `docker inspect` 的 healthcheck，旧镜像回退端口探测（`lib/compose.sh::wait_healthy`）。
- 自动更新：`np-auto-update.sh` 每日由 systemd timer（无 systemd 时用 cron）触发，只做
  fast-forward 检查；发现新提交后复用 `upgrade.sh --yes` 完成备份、重建、健康检查与回滚。
  工作区脏、分叉、远端不可达、同版本上次失败时均跳过。互斥由 `flock`
  （`auto-update.lock` + `upgrade.lock`）保证，状态写入 `$STATE_DIR/auto-update.status`。

---

## 3. 请求链路

**管理面（3312 面板）**
```
浏览器 → kangle(3312) → php-cgi(PHP 7.4) → runtime.php
      → dispatch.php → control/*.ctl.php → api/*.api.php → dao/*.dao.php
      → SQLite vhs.db（面板配置/站点元数据）
```

**业务面（站点）**
```
访客 → kangle(80/443) → 站点目录或 php-fpm(9000) → MySQL(3306)
```

**管理面（3311 引擎核心原生）** 与面板相互独立，健康检查以 3311 为准。

**运行时内核**
```
PHP 请求 → runtime.php
  ├─ X-Request-Id（响应头 + 日志前缀）
  ├─ 未捕获异常 / fatal → /vhs/kangle/var/log/php-error.log（500 泛化页）
  ├─ 会话：use_strict_mode + HttpOnly/SameSite + 空闲超时（EP_SESSION_IDLE）
  └─ 审计：audit.api.php（角色、目标、结果、详情）
```

**界面层**
```
admin/view/default + vhost/view/default
  ├─ common/head.html   静态 <link> 主题（mtime 版本）+ 侧栏 / 顶栏
  ├─ login.html         左右分栏登录页（品牌叙事 + 表单）
  ├─ style/ep-theme.css 唯一主题来源（Signature 2026：纸感 / 深空墨蓝 / 香槟金，深色墨夜，admin/vhost 共用）
  └─ style/js/ep-chart.js 轻量 SVG 图表（替代 Highcharts）
```

**平台控制面（宿主 `np.sh`）**
```
./np.sh status [--json]
  ├─ 宿主：docker 容器状态/健康、80/443/3311/3312、磁盘、auto-update 状态
  ├─ 容器：platform_ctl.php（站点/CDN 节点/证书任务/cron/DNS 记录/日志/磁盘）
  ├─ CDN：cdn.sh status --json（节点总数/失败数/最近同步）
  ├─ DNS：dns.sh --status --json（nameserver/锁定/守护/双栈/管理器）
  └─ 安全：security.sh --check --json（BBR/fail2ban/防火墙/基线/SSH 风险）
./np.sh reconcile
  ├─ cronresync.php（重建 /etc/cron.d）
  ├─ np-auto-update.sh --install-schedule（幂等）
  ├─ DNS 守护只读检查
  └─ platform_ctl health（DB/目录/cron/CDN 失败计数）
./np.sh security [args] → security.sh（安全体检 / 一键加固 / BBR 优化与回滚）
./np.sh autoupdate on|off|status → np-auto-update.sh（写 .env + 立即装/卸 systemd timer / cron）
```

**容器健康**
```
docker HEALTHCHECK → kangle/healthcheck.sh
  ├─ /proc/*/comm 中 kangle 存在
  ├─ HTTP 3311 / 80 可建立连接（不要求 2xx，空站点 404 属正常）
  ├─ config.xml 良构（simplexml）
  └─ nodewww/tmp、sessions、var 可写
```

**DNS 两层**
```
宿主层： dns.sh → lib/dns.sh（预设/校验/渲染）
        → systemd-resolved | NetworkManager | ifcfg | ifupdown | SUSE | cloud-init
        → /etc/resolv.conf（chattr+i 或守护脚本） + /etc/docker/daemon.json

面板层：  *.api.php → dnsdun.lib.php（HTTPS 记录 API） / dnssync.api.php（历史同步）
        → domains / records / views / slaves（SQLite）
```

**CDN 主从**
```
主节点  vhost.* → cdnPrimary.sync/del/url（JSON）
        → WhmCall('api/','sync') → 辅节点 cdn.ctl.sync → cdnSlave.sync
        → SQLite（@<主节点>_<站点>） + /vhs/kangle/cdn/{xml,crt,key}
        → kangle reload_vh

运维入口：宿主 ./cdn.sh → docker exec → crontab/cdn_ctl.php
```

---

## 4. 数据与状态

| 路径 | 内容 | 备份方式 |
|---|---|---|
| `.env` | 口令、镜像站、模式 | 随离线备份归档（权限 600） |
| `data/kangle` | kangle 配置、面板、`vhs.db` | 停容器后 tar |
| `data/mysql` | MySQL 数据文件 | 停容器后 tar；面板内支持逻辑备份 |
| `data/homeftp` | 站点家目录 | 停容器后 tar |
| `data/acme` | 证书与账户 | 停容器后 tar |
| `docker-compose.override.yml` | 额外 PHP 版本 | 随备份归档 |

原则：**不在容器运行时热拷 `data/mysql`**；`make backup` 与 `upgrade.sh` 都会先停容器。

---

## 5. 安全边界

| 边界 | 现状 | 位置 |
|---|---|---|
| 会话 | `use_strict_mode`、HttpOnly、SameSite=Lax、HTTPS 下 Secure | `runtime.php` |
| 响应头 | `nosniff`、`SAMEORIGIN`、`Referrer-Policy` | `runtime.php` |
| 认证 | 登录限速 / 锁定（acmethrottle）、审计日志 | `framework/api` |
| CSRF | control 动作分级（NONE/REAUTH 等） | `runtime.php` CSRF 映射 |
| SQL | DAO `daddslashes`、`safeOrder` 白名单、`FIELD_TYPE_INT` 强转 | `framework/dao.php` |
| 文件 | `guardRead/guardWrite`、ROOT 边界、软链与受保护目录校验、zip-slip 校验 | `filemanager.api.php` |
| 命令 | `escapeshellarg` + 参数白名单 | 各 `*.api.php` |
| 宿主 | docker.sock 只读挂载；可选 API 代理 | `docker-compose.yml` / `docker-compose.socket-proxy.yml` |

注意：持有 docker.sock 仍等价宿主 root，后台管理员账号本身就是最高权限边界。

---

## 6. 扩展点

- **新增 PHP 版本**：`./add_php.sh 8.3` → 生成 `docker-compose.override.yml` 与 php-fpm 服务。
- **CDN-only**：使用 `docker-compose.cdn.yml`，无 MySQL / 3313。
- **Docker API 收敛**：叠加 `docker-compose.socket-proxy.yml`（可选，非默认）。
- **镜像加速**：`mirror.sh` 探测并写入 `.env`，构建期由 `MIRROR_BASE` 传入。

---

## 7. 质量门禁

| 门禁 | 内容 |
|---|---|
| `make lint` | `bash -n`、`shellcheck(error)`、`php -l`、PHP8/SQL/命令文件审计、`compose config` |
| `tests/smoke.sh --static` | 静态冒烟汇总 |
| `tests/dns-test.sh` / `make dns-test` | DNS 预设、IPv4/IPv6 校验、resolv/resolved/守护脚本渲染 |
| `tests/security-test.sh` / `make security-test` | BBR 内核/队列/缓冲自适应、安全基线内容、只读性 |
| `tests/smoke.sh --up` / integration | 真实起容器：健康、HTTP、SQLite、MySQL |
| `tools/doctor.sh` | 线上只读体检：容器、端口、磁盘、备份完整性 |

---

## 8. 已知技术债

1. **CentOS 7 基座 EOL**：kangle 二进制绑定旧 glibc，迁移需独立 spike。
2. **面板 PHP 7.4 EOL**：运行时为 vendored `php74.tar.gz`，升 8.x 需重建依赖包。
3. **full / cdn 编排重复**：两份 kangle 定义存在漂移风险，合并为 profiles 需真机回归。
4. **docker.sock 信任模型**：代理只是收敛调用面，不改变「管理员=宿主 root」的本质。
