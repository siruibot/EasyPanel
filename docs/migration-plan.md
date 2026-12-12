# 架构演进与迁移方案

本文档承接当前仓库状态，给出 **CentOS 7 → 新基座**、**PHP 7.4 → 8.x**、
**编排去重** 与 **安全边界** 四条主线的可执行路径。原则：**灰度、可回滚、
每步有验收标准**，不做一次性大爆炸迁移。

---

## 0. 现状与风险评级

| 项 | 现状 | 风险 | 说明 |
|---|---|---|---|
| kangle 基础镜像 | `centos:7.9.2009`（已 EOL） | 高 | 依赖旧 glibc / yum（已走 vault）；无官方安全更新 |
| 面板运行时 | 内置 PHP 7.4（已 EOL） | 高 | 无安全补丁；PHP 8 不兼容点已开始清理 |
| 站点运行时 | php-fpm 多版本（8.x） | 中 | 与面板运行时解耦，可独立升级 |
| 编排 | `full` / `cdn` 两份主文件 | 中 | 重复维护，易漂移 |
| Docker Socket | kangle 直挂宿主 socket | 高 | 等价宿主 root；已有可选代理 overlay |
| 数据层 | SQLite（面板）+ MySQL 8.0 | 中 | SQLite 已加 busy_timeout；备份需一致性校验 |
| 可观测性 | 端口探活 | 中 | 已有 kangle healthcheck；缺请求级指标 |

---

## 1. CentOS 7 退出策略

### 1.1 约束
kangle 为闭源二进制，依赖 CentOS 7 的 glibc / libstdc++ / OpenSSL 组合；
面板内置 PHP 7.4 来自 Remi 打包。**不能直接换基础镜像**，否则动态链接失败。

### 1.2 分阶段路线

**阶段 A：冻结与隔离（当前可做）**
- 固定 `centos:7.9.2009`（已完成）。
- 锁定 yum 源为 vault（`mirror.sh` 已实现），避免 EOL 后 404。
- 镜像内只保留运行必需包，减少攻击面。
- 验收：连续构建 3 次产物行为一致；断网环境可复用构建缓存。

**阶段 B：兼容层验证（独立 spike）**
- 在 `centos:8/9` 或 `rocky:9` 上尝试运行 kangle 二进制，补齐缺失 so
  （`libstdc++`、`libnsl`、`openssl` 兼容包）。
- 用 `ldd` + 启动日志 + 3311/3312 探活作为通过标准。
- 产出：依赖清单、可复现 Dockerfile、失败点记录。
- 验收：同一套站点配置在新基座完成「建站 → 访问 → 重启 → 证书续期」。

**阶段 C：迁移或静态化（二选一）**
- 路线 C1：新基座 + 兼容库正式替换，保留旧镜像 tag 一个版本用于回滚。
- 路线 C2：推动 kangle 静态编译/容器化改造；成本高，仅在 C1 不可行时启动。

**回滚**：镜像 tag 固定为 `kangle-centos7-<version>` 与 `kangle-rocky9-<version>`，
`docker-compose.yml` 只改 `image/build`，数据目录格式不变。

---

## 2. PHP 7.4 → 8.x

### 2.1 已完成的准备
- 新增 `tools/php8-audit.sh`，静态扫描高危函数/语法，`--strict` 可作为门禁。
- 已修复 38 处 `define(CONST, ...)` 未加引号（PHP 8 下会致命）。
- 已修复 `define(TPL_ROOT)`、未定义索引等噪声。

### 2.2 迁移步骤
1. **基线**：CI 固定 PHP 7.4 跑 `php -l` + 审计，保证现状可回归。
2. **静态**：引入 PHPStan（level 1，仅面板自有代码，排除 smarty/dbadmin），
   先只报告不阻断；清理 `dynamic properties`、`null to non-nullable`、
   字符串与数字比较等 8.x 语义变化。
3. **运行时**：在独立分支把面板 PHP 切到 8.2，跑真实站点回归清单：
   建站 / 文件管理 / FTP / 数据库 / 证书 / 计划任务 / 备份恢复。
4. **扩展**：核对 `mysqli`、`gd`、`zip`、`openssl`、`sodium` 等扩展版本；
   已移除 `mysql_native_password` 依赖：全栈（compose / init / 重置 / 建站 /
   改密）统一沿用服务器默认认证插件（8.4 = `caching_sha2_password`），面板
   PHP 7.4 的 mysqlnd 自 7.2 起支持该握手，真实容器冒烟有连库断言。
5. **切换**：镜像内置 PHP 版本作为 build arg，默认保持 7.4，验证通过后切默认。

### 2.3 验收
- 审计 `--strict` 高危为 0。
- 回归清单全部通过，且 PHP error_log 无 deprecated/fatal。
- 回滚只需改 build arg，不改数据。

---

## 3. 编排去重（full / cdn）

### 3.1 目标
用 **Compose profiles** 合并为一份主文件：
- 基础服务：`nextpanel`、网络、公共卷。
- `full` profile：`mysql`。
- 站点 PHP 由 `add_php.sh` 生成的 override 保持现状。

### 3.2 兼容策略
- 保留 `docker-compose.cdn.yml` 一个版本作为过渡，内部标注 deprecated。
- `lib/compose.sh::compose_mode_args` 先支持两种入口，v4 再收敛。
- 验收：`full` 与 `cdn` 两种模式 `config` 输出与旧文件等价（diff 结构）。

---

## 4. 安全边界

| 措施 | 状态 | 说明 |
|---|---|---|
| acme.sh 校验 | 已完成 | 固定版本 + sha256，失败 fail-closed |
| `no-new-privileges` | 已完成 | kangle / php-fpm |
| Socket 代理 | 可选 | `docker-compose.socket-proxy.yml`，收敛 CLI 调用面 |
| Socket 直挂移除 | 待评估 | 需确认面板全部功能仅经 CLI 访问 |
| 面板鉴权/审计 | 已有 | 宿主级操作已有审计；建议补失败登录限速 |
| 依赖供应链 | 部分 | 基础镜像已锁小版本；vendored 组件待补 SBOM/校验 |

---

## 5. 迭代节奏建议

- 每次发布只推进一条主线，且必须带上对应冒烟用例。
- `main` 常绿：`bash -n` + `shellcheck(error)` + `php -l` + `php8-audit --strict` + `compose config`。
- 每周定时跑 `integration`（真实起容器）；失败即阻断当周发布。
- 迁移类改动走独立分支与独立镜像 tag，验证通过再合入。
