#!/usr/bin/env bash
#
# lib/github_mirror.sh — GitHub 国内网络加速：镜像候选链 + URL 改写 + 带超时 fetch
#
# 背景：
#   github.com / raw.githubusercontent.com / codeload.github.com 在国内常被 RST
#   （curl 56 / Connection reset by peer），单次直连几乎必然失败。本模块提供与
#   mirror.sh 一致的「候选链 + 实时回退」策略，供 install.sh / upgrade.sh /
#   np-auto-update.sh / lib/acme.sh 复用，避免每个入口各写一套、行为漂移。
#
# 设计约束：
#   - 被 source，不直接产生副作用
#   - 兼容 bash 4.2（CentOS 7）：只用空格分隔字符串迭代，不展开可能为空的数组
#   - 镜像前缀可由环境变量或 .env 的 NP_GIT_MIRRORS 覆盖；显式置空 = 只用直连
#   - 只做临时改写（git -c url.<base>.insteadOf），绝不修改用户的 origin 配置
#
# shellcheck shell=bash

[[ -n "${_NP_GITHUB_MIRROR_LOADED:-}" ]] && return 0
_NP_GITHUB_MIRROR_LOADED=1

# 默认镜像前缀（按常用程度排序）。直连始终是首选，只有直连失败才会使用这里的前缀。
# 与 install.sh 自举克隆的默认候选链保持一致。
NP_GITHUB_MIRROR_DEFAULT="https://ghfast.top/ https://ghproxy.net/ https://gh-proxy.com/"

# 输出镜像前缀列表（空格分隔、已去尾斜杠）。
# 优先级：环境变量 NP_GIT_MIRRORS > 项目 .env > 内置默认值。
# 注意：环境变量或 .env 中显式写成空值时表示「只用直连」，不回落默认值。
np_github_mirrors() {
  local list="" m out=""
  if [[ -n "${NP_GIT_MIRRORS+set}" ]]; then
    list="$NP_GIT_MIRRORS"
  elif [[ -f .env ]] && grep -qE '^[[:space:]]*NP_GIT_MIRRORS[[:space:]]*=' .env 2>/dev/null; then
    if declare -F dotenv_get >/dev/null 2>&1; then
      list="$(dotenv_get NP_GIT_MIRRORS .env 2>/dev/null || true)"
    else
      list="$(sed -n 's/^[[:space:]]*NP_GIT_MIRRORS[[:space:]]*=[[:space:]]*//p' .env 2>/dev/null | tail -1)"
      list="${list%$'\r'}"
      list="${list%\"}"; list="${list#\"}"
      list="${list%\'}"; list="${list#\'}"
    fi
  else
    list="$NP_GITHUB_MIRROR_DEFAULT"
  fi
  for m in $list; do
    m="${m%/}"
    [[ -n "$m" ]] || continue
    out="$out $m"
  done
  printf '%s' "${out# }"
}

# 把 GitHub URL 改写到镜像前缀；非 GitHub URL 原样返回。
np_github_url() {
  local prefix="${1%/}" url="$2"
  case "$url" in
    https://github.com/*|https://raw.githubusercontent.com/*|https://codeload.github.com/*)
      printf '%s/%s' "$prefix" "$url"
      ;;
    *)
      printf '%s' "$url"
      ;;
  esac
}

# 输出「直连 + 各镜像」候选 URL（每行一个）。
# 仅对 GitHub URL 生成镜像变体；非 GitHub URL 只输出自身。
np_github_candidates() {
  local url="$1" m
  printf '%s\n' "$url"
  case "$url" in
    https://github.com/*|https://raw.githubusercontent.com/*|https://codeload.github.com/*) ;;
    *) return 0 ;;
  esac
  for m in $(np_github_mirrors); do
    np_github_url "$m" "$url"
    printf '\n'
  done
}

# 带超时的 git 调用（参数原样传给 git，可用于 -c 等全局选项）。
# 超时秒数可用 GIT_FETCH_TIMEOUT 覆盖（默认 180）。
np_git_timeout() {
  local secs="${GIT_FETCH_TIMEOUT:-180}"
  [[ "$secs" =~ ^[0-9]+$ ]] || secs=180
  if command -v timeout >/dev/null 2>&1; then
    timeout "$secs" git "$@"
  else
    git "$@"
  fi
}

# 上次成功使用的镜像前缀持久化位置（与 np-auto-update / upgrade 共用 STATE_DIR）。
# 国内直连 GitHub 往往必然失败，记住可用镜像可避免每次自动更新都先空等一轮直连超时。
_np_github_state_file() {
  printf '%s/git-mirror' "${STATE_DIR:-/var/lib/nextpanel}"
}

_np_github_save_mirror() {
  local m="$1" f dir
  f="$(_np_github_state_file)"
  dir="${f%/*}"
  [[ -d "$dir" ]] || mkdir -p "$dir" 2>/dev/null || return 0
  printf '%s\n' "$m" > "$f" 2>/dev/null || true
}

_np_github_forget_mirror() {
  rm -f "$(_np_github_state_file)" 2>/dev/null || true
}

# np_git_fetch <remote> <branch>
# 直连优先；失败后依次用镜像前缀临时改写该 remote 的 GitHub URL 重试。
# 曾通过镜像成功过时，下次会先试该镜像（避免每天重复直连超时）；直连恢复后自动清除。
# 成功返回 0；全部失败返回 1。
np_git_fetch() {
  local remote="$1" branch="$2" url="" m="" pref="" mirrors="" sf=""
  [[ -n "$remote" && -n "$branch" ]] || return 1
  url="$(git remote get-url "$remote" 2>/dev/null || true)"
  [[ -n "$url" ]] || return 1

  # 复用 .env 中的超时设置（不污染调用方环境以外的语义）
  if [[ -z "${GIT_FETCH_TIMEOUT:-}" ]] && declare -F dotenv_get >/dev/null 2>&1; then
    GIT_FETCH_TIMEOUT="$(dotenv_get GIT_FETCH_TIMEOUT .env 2>/dev/null || true)"
  fi

  # 非 GitHub 仓库无法镜像改写：直连失败即失败。
  case "$url" in
    https://github.com/*) ;;
    *)
      np_git_timeout -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=30 \
        fetch --prune --quiet "$remote" "$branch" 2>/dev/null
      return $?
      ;;
  esac

  mirrors="$(np_github_mirrors)"
  # 读取上次成功的镜像；只接受仍在当前候选链中的 https 前缀，避免陈旧/异常值。
  sf="$(_np_github_state_file)"
  if [[ -r "$sf" ]]; then
    IFS=' ' read -r pref _ < "$sf" 2>/dev/null || true
  fi
  pref="${pref%$'\r'}"
  [[ "$pref" == https://* ]] || pref=""
  if [[ -n "$pref" ]]; then
    case " $mirrors " in
      *" $pref "*) ;;
      *) pref="" ;;
    esac
  fi

  # 已记录可用镜像时优先使用：国内直连 GitHub 通常必失败，避免每天空等超时。
  if [[ -n "$pref" ]] && np_git_timeout \
      -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=30 \
      -c "url.${pref}/https://github.com/.insteadOf=https://github.com/" \
      fetch --prune --quiet "$remote" "$branch" 2>/dev/null; then
    return 0
  fi

  if np_git_timeout \
      -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=30 \
      fetch --prune --quiet "$remote" "$branch" 2>/dev/null; then
    # 直连可用：清除可能已过期的镜像偏好，恢复「直连优先」。
    [[ -n "$pref" ]] && _np_github_forget_mirror
    return 0
  fi

  for m in $mirrors; do
    [[ "$m" == "$pref" ]] && continue
    # -c 必须在 fetch 之前（git 全局选项），故不能复用普通 git fetch 包装。
    if np_git_timeout \
        -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=30 \
        -c "url.${m}/https://github.com/.insteadOf=https://github.com/" \
        fetch --prune --quiet "$remote" "$branch" 2>/dev/null; then
      _np_github_save_mirror "$m"
      if declare -F warn >/dev/null 2>&1; then
        warn "GitHub 直连失败，已通过镜像 ${m} 拉取（origin 配置未改动，已记住该镜像）"
      fi
      return 0
    fi
  done
  return 1
}
