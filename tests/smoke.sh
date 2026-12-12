#!/usr/bin/env bash
#
# tests/smoke.sh — NextPanel 冒烟测试
#
#   ./tests/smoke.sh --static   静态校验（无 Docker 也可跑；CI 默认）
#   ./tests/smoke.sh --up       真实起容器：构建 → 健康等待 → HTTP 探活 → SQLite 校验
#
# 设计原则：
#   - --static 不做任何破坏性操作，可在任意开发机运行
#   - --up 会创建 ./data 下的运行时数据；结束时只 down，不删数据卷
#   - 不修改已存在的 .env（仅临时生成用于 compose config）
#
# shellcheck shell=bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

MODE="${1:---static}"
PASS=0
FAIL=0

ok()   { echo -e "\033[1;32m[PASS]\033[0m $*"; PASS=$((PASS + 1)); }
bad()  { echo -e "\033[1;31m[FAIL]\033[0m $*"; FAIL=$((FAIL + 1)); }
info() { echo -e "\033[1;36m[ .. ]\033[0m $*"; }

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || { bad "缺少命令: $1"; return 1; }
}

static_check() {
  info "1/4 shell 语法"
  local f
  for f in install.sh upgrade.sh uninstall.sh add_php.sh mirror.sh dns.sh cdn.sh np.sh security.sh np-auto-update.sh lib/*.sh tools/*.sh mysql/init/*.sh kangle/entrypoint.sh kangle/healthcheck.sh php-fpm/np-entrypoint.sh php-fpm/90-np-opt.sh; do
    if bash -n "$f" 2>/dev/null; then ok "bash -n $f"; else bad "bash -n $f"; fi
  done

  info "2/4 shellcheck（error 级）"
  if [[ -x np-auto-update.sh ]]; then ok "np-auto-update.sh 可执行"; else bad "np-auto-update.sh 不可执行"; fi
  if command -v shellcheck >/dev/null 2>&1; then
    if shellcheck -x -S error install.sh upgrade.sh uninstall.sh add_php.sh \
        mirror.sh dns.sh cdn.sh np.sh security.sh np-auto-update.sh lib/*.sh tools/*.sh mysql/init/*.sh kangle/entrypoint.sh kangle/healthcheck.sh php-fpm/np-entrypoint.sh php-fpm/90-np-opt.sh; then
      ok "shellcheck"
    else
      bad "shellcheck"
    fi
  else
    info "跳过：shellcheck 未安装"
  fi

  info "3/4 PHP 8 兼容审计"
  if [[ -x tools/php8-audit.sh ]]; then
    if tools/php8-audit.sh --strict >/tmp/php8-audit.log 2>&1; then
      ok "PHP 8 高危项为 0"
    else
      bad "PHP 8 存在高危不兼容项（见 /tmp/php8-audit.log）"
    fi
  else
    bad "tools/php8-audit.sh 缺失或不可执行"
  fi

  info "4/4 compose 编排解析"
  if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then
    local tmp_env=0
    if [[ ! -f .env ]]; then cp .env.example .env; tmp_env=1; fi
    if docker compose -f docker-compose.yml config >/dev/null 2>&1; then ok "full 编排"; else bad "full 编排"; fi
    if docker compose -f docker-compose.cdn.yml config >/dev/null 2>&1; then ok "cdn 编排"; else bad "cdn 编排"; fi
    [[ "$tmp_env" -eq 1 ]] && rm -f .env
  else
    info "跳过：docker compose 不可用"
  fi
}

integration_check() {
  require_cmd docker || exit 1
  docker compose version >/dev/null 2>&1 || { bad "docker compose 不可用"; exit 1; }

  if [[ ! -f .env ]]; then
    cp .env.example .env
    info "已临时生成 .env（来自 .env.example）"
  fi

  COMPOSE=(docker compose -f docker-compose.yml)
  # 失败时先导出 mysql8 日志再 down：容器一旦被移除，workflow 里的事后
  # `docker compose logs` 只能拿到空输出，真实起容器冒烟的失败原因会永久丢失
  # （历史上曾因此只能看到「container mysql8 is unhealthy」而无法定位）。
  cleanup() {
    local rc=$?
    if [ "$rc" -ne 0 ]; then
      info "失败：导出容器状态与引擎数据库日志"
      "${COMPOSE[@]}" ps -a 2>&1 | tail -20 || true
      docker logs --tail 300 mysql8 2>&1 || true
      docker logs --tail 120 nextpanel 2>&1 || true
    fi
    info "清理容器（保留 ./data）"
    "${COMPOSE[@]}" down >/dev/null 2>&1 || true
    return "$rc"
  }
  trap cleanup EXIT

  info "构建并启动（首次构建耗时较长）"
  "${COMPOSE[@]}" up -d --build

  info "等待 NextPanel 健康状态"
  local i status
  for i in $(seq 1 90); do
    status="$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}' nextpanel 2>/dev/null || echo missing)"
    [[ "$status" == "healthy" ]] && break
    [[ "$status" == "unhealthy" ]] && break
    sleep 2
  done
  [[ "$status" == "healthy" ]] && ok "NextPanel healthy" || bad "NextPanel 健康状态: $status"

  info "HTTP 探活"
  # 不使用 -f：面板登录页可能返回 302/401，只要 HTTP 栈有响应即视为存活
  if curl -sS -m 5 -o /dev/null http://127.0.0.1:3311/; then ok "3311 引擎核心管理端口"; else bad "3311"; fi
  if curl -sS -m 5 -o /dev/null http://127.0.0.1:3312/; then ok "3312 NextPanel 后台"; else bad "3312"; fi

  # 面板安全响应头与会话 Cookie：runtime.php 在输出前统一 header()，但只要有任何
  # 文件先吐出字节（BOM、多余空行、调试 echo），headers_sent() 变真，整组安全头
  # 会静默丢失而页面照常渲染——静态 grep 只能证明「代码里写了」，这里证明「真的发出来了」。
  # 注意必须跟随跳转：`/` 由引擎 rewrite 直接 302 到 /vhost/?c=session&a=loginForm，
  # 那个响应是 kangle 自己生成的，只有 /vhost/index.php 才 include runtime.php。
  info "面板安全响应头"
  local sec_hdr="" sec_meta=""
  sec_meta="$(curl -sSL --max-redirs 5 -m 15 -D /tmp/np-hdr.$$ -o /dev/null \
    -w '%{http_code} %{url_effective}' http://127.0.0.1:3312/ 2>/dev/null || true)"
  sec_hdr="$(tr -d '\r' < "/tmp/np-hdr.$$" 2>/dev/null || true)"
  rm -f "/tmp/np-hdr.$$"
  local miss_hdr=""
  local -a want_hdrs=(
    'X-Content-Type-Options:[[:space:]]*nosniff'
    'X-Frame-Options:[[:space:]]*SAMEORIGIN'
    "Content-Security-Policy:[[:space:]]*frame-ancestors 'self'"
    'Referrer-Policy:[[:space:]]*same-origin'
    'Cache-Control:.*no-store'
  )
  local want
  for want in "${want_hdrs[@]}"; do
    grep -Eqi "^${want}" <<<"$sec_hdr" || miss_hdr="${miss_hdr} [${want%%:*}]"
  done
  if [[ -z "$miss_hdr" ]]; then
    ok "面板响应实际携带 nosniff/SAMEORIGIN/CSP-frame-ancestors/Referrer-Policy/no-store"
  else
    bad "面板响应缺失安全头:${miss_hdr}（最终响应: ${sec_meta}；常见原因：有文件在 header() 前输出字节）"
    printf '%s\n' "$sec_hdr" | tail -20 | sed 's/^/    /'
  fi

  local set_cookie=""
  set_cookie="$(grep -i '^Set-Cookie:' <<<"$sec_hdr" || true)"
  if grep -qi 'HttpOnly' <<<"$set_cookie" && grep -qi 'SameSite=Strict' <<<"$set_cookie"; then
    ok "会话 Cookie 实际带 HttpOnly + SameSite=Strict"
  else
    bad "会话 Cookie 缺少 HttpOnly/SameSite=Strict（最终响应: ${sec_meta}）"
    printf '%s\n' "${set_cookie:-（无 Set-Cookie）}" | sed 's/^/    /'
  fi

  # phpMyAdmin（full 模式 3313）：必须能真正渲染出登录页，才能证明替换后的
  # 整套 PHP 文件、vendor 与 config.inc.php 在该运行时下可加载（仅端口可连
  # 不代表应用正常，缺失类/语法错误同样会返回 500 且有响应）。
  # :3313/ 先 302 到 mysql/（dbadmin/index.php 的入口重定向），必须 -L 跟随，
  # 否则拿到的只是空 302 响应。首次请求要拉起 php-cgi 并加载整套 vendor，
  # 比静态页慢，故最多重试 5 次（约 20 秒）；失败时打印状态码与响应前缀。
  local pma_body="" pma_code="" i
  for i in 1 2 3 4 5; do
    pma_code="$(curl -sSL -m 10 -o /tmp/pma_body.$$ -w '%{http_code}' http://127.0.0.1:3313/ 2>/dev/null || true)"
    pma_body="$(cat /tmp/pma_body.$$ 2>/dev/null || true)"
    rm -f "/tmp/pma_body.$$"
    grep -qi 'phpmyadmin' <<<"$pma_body" && break
    sleep 2
  done
  if grep -qi 'phpmyadmin' <<<"$pma_body"; then
    ok "3313 phpMyAdmin 页面"
  else
    bad "3313 phpMyAdmin 页面（HTTP ${pma_code:-超时}）"
    printf '%s\n' "${pma_body:0:300}" | sed 's/^/    /' || true
  fi

  info "SQLite 主库"
  if docker exec nextpanel sh -c 'test -s /vhs/kangle/etc/vhs.db'; then ok "vhs.db 存在且非空"; else bad "vhs.db 缺失/为空"; fi

  info "面板模板引擎"
  # 不只检查 HTTP 有响应：直接在生产 PHP 7.4 运行时加载 Smarty 5，并执行
  # upper 修饰器以覆盖 mbstring 依赖、自动加载、编译与渲染整条链路。
  local smarty_out
  if smarty_out="$(docker exec nextpanel /usr/bin/php74 -r '
      require "/vhs/kangle/nodewww/webftp/framework/smarty/libs/Smarty.class.php";
      if (!extension_loaded("mbstring")) { exit(1); }
      $s = new \Smarty\Smarty();
      $s->setCompileDir("/tmp/np-smarty-smoke");
      $s->setLeftDelimiter("{{");
      $s->setRightDelimiter("}}");
      $s->assign("name", "NextPanel");
      echo $s->fetch("string:{{if true}}{{\$name|upper}}{{/if}}");
    ' 2>&1)" && [[ "$smarty_out" == "NEXTPANEL" ]]; then
    ok "生产 PHP 7.4 + mbstring 实际渲染 Smarty 5"
  else
    bad "生产 PHP 7.4 + mbstring 渲染 Smarty 5 失败"
    printf '%s\n' "$smarty_out" | sed 's/^/    /' || true
  fi

  info "Docker CLI 与宿主 API 协商"
  # 构建时的 --version 只能证明二进制能启动；真实请求一次宿主 daemon，才能
  # 覆盖新客户端与现有 Docker API 的协议协商，以及只读 socket 挂载可用性。
  local docker_versions
  if docker_versions="$(docker exec nextpanel docker version \
      --format '{{.Client.Version}} {{.Server.Version}}' 2>&1)" \
      && [[ "$docker_versions" == 29.10.2\ * ]]; then
    ok "Docker CLI 29.10.2 与宿主 daemon 实际协商"
  else
    bad "Docker CLI 29.10.2 与宿主 daemon 协商失败"
    printf '%s\n' "$docker_versions" | sed 's/^/    /' || true
  fi

  info "pure-ftpd 服务"
  # 同时覆盖版本、extauth 构建产物与真实监听：仅检查进程启动日志会漏掉
  # 启动失败只告警的历史行为，导致 webftp 文件管理已不可用但冒烟仍全绿。
  local ftp_out
  if ftp_out="$(docker exec nextpanel timeout 8 bash -c '
      version="$(/vhs/pure-ftpd/sbin/pure-ftpd -h 2>&1 | head -1)"
      [[ "$version" == "pure-ftpd v1.0.54"* ]] || { echo "$version"; exit 1; }
      exec 3<>/dev/tcp/127.0.0.1/21
      IFS= read -r banner <&3
      exec 3>&- 2>/dev/null || true
      [[ "$banner" == 220* ]] || { echo "$banner"; exit 1; }
      printf "%s\n%s\n" "$version" "$banner"
    ' 2>&1)"; then
    ok "pure-ftpd 1.0.54 与 FTP 220 响应"
  else
    bad "pure-ftpd 1.0.54 / FTP 220 响应失败"
    printf '%s\n' "$ftp_out" | sed 's/^/    /' || true
  fi

  info "内置二进制依赖完整"
  # 仓里随旧发行版带进来的 webalizer / wcmgr 依赖 libdb-4.7，而 CentOS 7 只有
  # libdb-5.3，直到运行时才炸；这里对镜像内所有 ELF 逐个 ldd，任何 "not found"
  # 都算缺陷。同时验证备份用的 busybox mkdir 真的能建目录（shell.whm 依赖它）。
  local elf_out
  if elf_out="$(docker exec nextpanel sh -c '
      rc=0
      for f in /vhs/kangle/bin/* /vhs/pure-ftpd/sbin/*; do
        [ -f "$f" ] || continue
        [ "$(head -c 4 "$f" | od -An -tx1 | tr -d " \n")" = "7f454c46" ] || continue
        miss="$(ldd "$f" 2>/dev/null | grep "not found")"
        if [ -n "$miss" ]; then echo "$(basename "$f"): $miss"; rc=1; fi
      done
      cd /tmp && rm -rf np-mk && mkdir np-mk && cd np-mk || exit 1
      /vhs/kangle/bin/busybox mkdir backup || { echo "busybox mkdir 失败"; exit 1; }
      [ -d backup ] || { echo "busybox 未建出 backup 目录"; exit 1; }
      rm -rf /tmp/np-mk
      exit $rc
    ' 2>&1)"; then
    ok "镜像内 ELF 依赖完整且 busybox mkdir 可用"
  else
    bad "镜像内存在依赖缺失的二进制或 busybox mkdir 失败"
    printf '%s\n' "$elf_out" | sed 's/^/    /' || true
  fi

  info "静态资源缓存策略"
  # 面板站点 _webftp 在 admin/template_config/php_config.xml 里是 inherit='off'，
  # 不继承全局 vhs 的 mime_type/mark_cache_control，所以面板自己的 js/css
  # 不会被 1 年缓存——这正是「面板升级即时生效」的前提（实测响应头无
  # max-age=31536000；早期断言误以为应命中，属对 inherit 语义的误解）。
  # 用户站点继承全局 config.xml，白名单扩展才走长期缓存，由 platform-test
  # 锁定配置；这里只验证面板站点与动态页都不得被长期缓存。
  local static_hdr="" page_hdr=""
  static_hdr="$(curl -sS -m 5 -D - -o /dev/null http://127.0.0.1:3312/style/jquery.js 2>/dev/null | tr -d '\r' || true)"
  if grep -qi '^Cache-Control:.*max-age=31536000' <<<"$static_hdr"; then
    bad "面板静态资源被长期缓存（升级后脚本会陈旧）"
  else
    ok "面板静态资源未被长期缓存"
  fi

  page_hdr="$(curl -sS -m 10 -D - -o /dev/null http://127.0.0.1:3312/ 2>/dev/null | tr -d '\r' || true)"
  if grep -qi '^Cache-Control:.*max-age=31536000' <<<"$page_hdr"; then
    bad "动态面板页被长期缓存（升级后页面会陈旧）"
  else
    ok "动态面板页未被长期缓存"
  fi

  info "MySQL 就绪"
  local mysql_pass
  mysql_pass="$(grep -E '^MYSQL_ROOT_PASSWORD=' .env | head -1 | cut -d= -f2- | tr -d '"')"
  # 口令经 docker 客户端环境变量传递（-e VAR 不带值），不要写进 argv：
  # 本脚本在真实主机上运行，`ps` 对同机其他用户可见。
  if MYSQL_PWD="$mysql_pass" docker exec -e MYSQL_PWD mysql8 mysqladmin ping -h127.0.0.1 -uroot >/dev/null 2>&1; then
    ok "mysql ping"
  else
    bad "mysql ping"
  fi

  info "MySQL 认证插件"
  # 面板 PHP 7.4 走 mysqlnd，自 7.2 起支持 caching_sha2_password 完整握手（含
  # 明文 TCP 下的 RSA 公钥交换）。这里用面板同一运行时真实连库并读回
  # mysql.user.plugin：compose 不再传 --mysql-native-password=ON 之后，若握手
  # 失败，面板会整站连不上库，而离线门禁看不出来。
  local mysql_auth_out
  mysql_auth_out="$(MYSQL_PWD="$mysql_pass" docker exec -i -e MYSQL_PWD nextpanel php74 <<'PHPEOF' 2>&1
<?php
$pdo = @new PDO('mysql:host=mysql;dbname=easypanel', 'easypanel', getenv('MYSQL_PWD'), array(PDO::ATTR_TIMEOUT => 10));
$row = $pdo->query("SELECT plugin FROM mysql.user WHERE user='easypanel' LIMIT 1")->fetch(PDO::FETCH_NUM);
echo 'connected plugin=' . ($row ? $row[0] : 'unknown');
PHPEOF
)"
  if [[ "$mysql_auth_out" == *"plugin=caching_sha2_password"* ]]; then
    ok "面板运行时 mysqlnd 连通 caching_sha2_password 账号"
  else
    bad "面板运行时认证失败：${mysql_auth_out//$'\n'/ }"
  fi

  info "备份客户端"
  # 面板备份走镜像内 mysqldump（data/kangle/bin/mysqldump 软链）。只校验
  # --version 不够：客户端与服务端的握手/参数兼容性才是真实风险（历史上
  # 8.0 客户端对 8.4 服务器 --master-data 直接 1064）。这里做一次真实导出。
  if MYSQL_PWD="$mysql_pass" docker exec -e MYSQL_PWD nextpanel \
      mysqldump -h mysql -uroot --databases easypanel >/dev/null 2>&1; then
    ok "mysqldump 实际连库导出"
  else
    bad "mysqldump 实际连库导出"
  fi

  info "归档工具"
  # 备份/恢复/文件管理都依赖镜像内 7z（data/kangle/bin/7z）。这里按面板的
  # 实际参数跑一次「加密 + 分卷创建 → 解压比对」：新版 7-Zip 若改变分卷
  # 命名或 -mhe 行为，备份能生成却无法恢复，只有这一步能提前发现。
  if docker exec nextpanel sh -c '
      cd /tmp && rm -rf np7z np7z.7z* && printf "nextpanel-7z\n" > np7z.txt &&
      /vhs/kangle/bin/7z a -pNp7zPass -mhe -v1m np7z.7z np7z.txt >/dev/null &&
      rm np7z.txt &&
      /vhs/kangle/bin/7z x -y -pNp7zPass np7z.7z.001 -o./np7z >/dev/null &&
      [ "$(cat np7z/np7z.txt)" = "nextpanel-7z" ]
    ' 2>/dev/null; then
    ok "7z 加密分卷创建/解压往返"
  else
    bad "7z 加密分卷创建/解压往返"
  fi

  # 可选 overlay：Docker Socket 代理。它本身是安全边界（面板经代理访问宿主
  # Docker API），而 compose config 只能证明 YAML 可解析，无法证明镜像标签
  # 仍存在、环境变量名仍被上游识别。这里真实起一次代理并请求两个端点。
  if [[ "${SMOKE_SOCKET_PROXY:-0}" == "1" ]]; then
    info "Docker Socket 代理 overlay"
    local proxy_img
    proxy_img="$(grep -E '^\s+image: tecnativa/docker-socket-proxy' docker-compose.socket-proxy.yml \
      | head -1 | awk '{print $2}')"

    if [[ -z "$proxy_img" ]] || ! docker pull -q "$proxy_img" >/dev/null 2>&1; then
      bad "socket-proxy 镜像不可拉取（$proxy_img）"
    else
      ok "socket-proxy 镜像可拉取（$proxy_img）"
      local proxy_port="" proxy_cid=""
      # 让 Docker 分配空闲宿主端口，避免固定端口与宿主已有服务冲突
      proxy_cid="$(docker run -d --rm --name np-proxy-smoke-$$ \
        -p '127.0.0.1::2375' \
        -v /var/run/docker.sock:/var/run/docker.sock:ro \
        -e INFO=1 -e VERSION=1 -e PING=1 -e CONTAINERS=1 -e POST=1 \
        "$proxy_img" 2>/dev/null)" || true

      if [[ -n "$proxy_cid" ]]; then
        proxy_port="$(docker port "$proxy_cid" 2375/tcp 2>/dev/null | head -1 | sed 's/.*://')"
      fi

      if [[ -z "$proxy_cid" || -z "$proxy_port" ]]; then
        bad "socket-proxy 容器启动失败"
        [[ -n "$proxy_cid" ]] && docker rm -f "$proxy_cid" >/dev/null 2>&1 || true
      else
        local ready=0 i=0
        while [[ "$i" -lt 15 ]]; do
          if curl -fsS -m 2 "http://127.0.0.1:${proxy_port}/_ping" >/dev/null 2>&1; then
            ready=1
            break
          fi
          i=$((i + 1))
          sleep 1
        done

        if [[ "$ready" -eq 1 ]] \
            && curl -fsS -m 5 "http://127.0.0.1:${proxy_port}/version" 2>/dev/null | grep -q '"ApiVersion"' \
            && curl -fsS -m 5 "http://127.0.0.1:${proxy_port}/containers/json" >/dev/null 2>&1; then
          ok "socket-proxy 代理 /version 与 /containers/json"
        else
          bad "socket-proxy 代理端点不可用（环境变量或标签不兼容）"
        fi

        docker rm -f "$proxy_cid" >/dev/null 2>&1 || true
      fi
    fi
  fi

  # 额外 PHP-FPM 镜像构建较慢（编译 gd/intl/zip 等），默认不在每次冒烟里跑；
  # integration 工作流显式 SMOKE_PHP_FPM=1 开启。它验证的是静态断言无法覆盖
  # 的部分：官方 php 入口行为、扩展可编译、加固脚本真的被执行。
  if [[ "${SMOKE_PHP_FPM:-0}" == "1" ]]; then
    info "额外 PHP-FPM 8.4 镜像（SMOKE_PHP_FPM=1，首次构建需数分钟）"
    local php_img="nextpanel-php84-smoke:$$"
    if docker build --build-arg PHP_VERSION=8.4 -t "$php_img" php-fpm \
        >/tmp/np-php-fpm-build.log 2>&1; then
      ok "php-fpm 8.4 镜像构建"

      if docker run --rm "$php_img" php -r '
        $need = array("pdo_mysql","mysqli","gd","zip","intl","mbstring","exif","Zend OPcache");
        $miss = array();
        foreach ($need as $e) { if (!extension_loaded($e)) { $miss[] = $e; } }
        // soap 按设计预编译但默认不启用（面板扩展开关写 zz-panel ini 后加载），
        // 因此只能断言模块文件存在，不能断言 extension_loaded。
        $soap = ini_get("extension_dir");
        if ($soap === "" || !is_file($soap . "/soap.so")) { $miss[] = "soap.so"; }
        if ($miss) { fwrite(STDERR, "missing: " . implode(",", $miss) . "\n"); exit(2); }
        if (strpos(PHP_VERSION, "8.4.") !== 0) { fwrite(STDERR, PHP_VERSION . "\n"); exit(3); }
        echo ini_get("auto_prepend_file");
      ' >/tmp/np-php-default.out 2>/tmp/np-php-default.err \
        && grep -q '^/usr/local/etc/php/np-isolate.php$' /tmp/np-php-default.out; then
        ok "php-fpm 默认执行站点隔离 auto_prepend"
      else
        bad "php-fpm 默认未加载站点隔离（入口未执行生成器）"
        cat /tmp/np-php-default.err /tmp/np-php-default.out 2>/dev/null || true
      fi

      if docker run --rm -e NP_PHP_DISABLE_EXEC=1 -e NP_PHP_URL_FOPEN=0 "$php_img" php -r '
        if (function_exists("exec")) { fwrite(STDERR, "exec still enabled\n"); exit(4); }
        if (ini_get("allow_url_fopen")) { fwrite(STDERR, "allow_url_fopen on\n"); exit(5); }
        echo "ok";
      ' >/tmp/np-php-opt.out 2>/tmp/np-php-opt.err; then
        ok "php-fpm 禁 exec / 关 URL fopen 经入口生效"
      else
        bad "php-fpm 可选加固未生效"
        cat /tmp/np-php-opt.err 2>/dev/null || true
      fi
      docker image rm -f "$php_img" >/dev/null 2>&1 || true
    else
      bad "php-fpm 8.4 镜像构建（末尾日志）"
      tail -40 /tmp/np-php-fpm-build.log || true
    fi
  fi
}

echo "=============================================="
echo " NextPanel smoke test ($MODE)"
echo "=============================================="

case "$MODE" in
  --static) static_check ;;
  --up)     integration_check ;;
  *)
    echo "用法: $0 [--static|--up]" >&2
    exit 2
    ;;
esac

echo "----------------------------------------------"
echo " PASS=$PASS FAIL=$FAIL"
if [[ "$FAIL" -gt 0 ]]; then
  echo "结果：失败"
  exit 1
fi
echo "结果：通过"
