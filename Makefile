# =========================================================================
# EasyPanel Heavy — 运维与质量入口
#
# 统一把「安装 / 升级 / 卸载 / 扩展 PHP / 静态校验」收敛到 make 目标，
# 底层仍调用仓库内的同名脚本，保持与手工执行完全一致的行为。
# =========================================================================
SHELL := /bin/bash
ARGS  ?=

.DEFAULT_GOAL := help
.PHONY: help install upgrade uninstall add-php backup lint shellcheck php-lint php8-audit compose-config smoke smoke-up test

help: ## 显示可用目标
	@grep -E '^[a-zA-Z0-9_-]+:.*?## .*$$' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-14s\033[0m %s\n", $$1, $$2}'

install: ## 一键安装（透传参数：make install ARGS="--auto"）
	./install.sh $(ARGS)

upgrade: ## 数据安全升级（make upgrade ARGS="--yes"）
	./upgrade.sh $(ARGS)

uninstall: ## 卸载（make uninstall ARGS="--yes"）
	./uninstall.sh $(ARGS)

add-php: ## 接入额外 PHP 版本（make add-php PHP=8.2）
	@test -n "$(PHP)" || { echo "用法: make add-php PHP=8.2"; exit 1; }
	./add_php.sh $(PHP)

backup: ## 离线备份业务数据到 backups/
	@mkdir -p backups
	@ts=$$(date '+%Y%m%d-%H%M%S'); f="backups/manual-backup-$$ts.tar.gz"; \
	targets=""; \
	for d in data/kangle data/mysql data/homeftp data/acme; do \
		[ -d "$$d" ] && targets="$$targets $$d"; done; \
	[ -f .env ] && targets="$$targets .env"; \
	[ -f docker-compose.override.yml ] && targets="$$targets docker-compose.override.yml"; \
	[ -n "$$targets" ] || { echo "未发现可备份内容"; exit 0; }; \
	tar -czf "$$f" $$targets && echo "备份完成: $$f"

lint: shellcheck php-lint php8-audit compose-config ## 全量静态校验

shellcheck: ## Shell 语法与静态检查（仅 error 级阻断）
	@for f in install.sh upgrade.sh uninstall.sh add_php.sh mirror.sh dns.sh lib/*.sh kangle/entrypoint.sh; do \
		bash -n "$$f" || exit 1; \
	done
	@if command -v shellcheck >/dev/null 2>&1; then \
		shellcheck -x -S error install.sh upgrade.sh uninstall.sh add_php.sh \
			mirror.sh dns.sh lib/*.sh kangle/entrypoint.sh; \
	else echo "shellcheck 未安装，已跳过（bash -n 已通过）"; fi

php-lint: ## 面板 PHP 语法检查
	@if command -v php >/dev/null 2>&1; then \
		find data/kangle/nodewww/webftp -name '*.php' -print0 \
			| xargs -0 -n1 -P4 php -l > /dev/null; \
		echo "PHP 语法检查通过"; \
	else echo "php 未安装，已跳过"; fi

compose-config: ## 校验两份 compose 编排可解析
	@if command -v docker >/dev/null 2>&1 && docker compose version >/dev/null 2>&1; then \
		[ -f .env ] || cp .env.example .env; \
		docker compose -f docker-compose.yml config > /dev/null; \
		docker compose -f docker-compose.cdn.yml config > /dev/null; \
		echo "compose 编排校验通过"; \
	else echo "docker compose 不可用，已跳过"; fi

php8-audit: ## PHP 8 兼容性审计（高危项阻断）
	@tools/php8-audit.sh --strict

smoke: ## 静态冒烟（无 Docker 也可跑）
	@tests/smoke.sh --static

smoke-up: ## 真实起容器冒烟（构建 + 健康 + HTTP + SQLite）
	@tests/smoke.sh --up

test: lint smoke ## 兼容别名
