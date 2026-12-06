#!/usr/bin/env bash
#
# tests/os-detect.sh — 发行版识别 / 版本门禁夹具测试（无需 root、无需 Docker）
#
# 覆盖国内外主流发行版与国产衍生的 ID / ID_LIKE 组合，防止适配层回归。
#
# shellcheck shell=bash
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PASS=0
FAIL=0

ok()  { printf '\033[1;32m[PASS]\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
bad() { printf '\033[1;31m[FAIL]\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }

# 输出：FAMILY|DEPRECATED|UNTESTED|UNSUPPORTED
probe() {
  local id="$1" like="$2" ver="$3" major="$4"
  (
    ID="$id"
    ID_LIKE="$like"
    OS_ID="$id"
    OS_ID_LIKE="$like"
    OS_NAME="$id"
    OS_VERSION="$ver"
    OS_MAJOR="$major"
    # shellcheck source=/dev/null
    . "$ROOT/lib/os.sh"
    detect_pkg_manager
    check_version_gate
    printf '%s|%s|%s|%s' "$FAMILY" "$DEPRECATED" "$UNTESTED" "$UNSUPPORTED"
  )
}

expect() {
  local desc="$1" want="$2" got="$3"
  if [[ "$got" == "$want" ]]; then
    ok "$desc -> $got"
  else
    bad "$desc -> got=$got want=$want"
  fi
}

# ── 家族识别 ─────────────────────────────────────────────
expect "Ubuntu 22.04"        "deb|0|0|0"   "$(probe ubuntu debian 22.04 22)"
expect "Debian 12"           "deb|0|0|0"   "$(probe debian '' 12 12)"
expect "Linux Mint"          "deb|0|0|0"   "$(probe linuxmint ubuntu 21.3 21)"
expect "Deepin 23"           "deb|0|1|0"   "$(probe deepin debian 23 23)"
expect "UOS 20"              "deb|0|1|0"   "$(probe uos debian 20 20)"
expect "Ubuntu 18.04 已 EOL" "deb|1|0|0"   "$(probe ubuntu debian 18.04 18)"

expect "CentOS 7 已 EOL"     "rhel|1|0|0"  "$(probe centos '' 7 7)"
expect "CentOS 6 不支持"     "rhel|0|0|1"  "$(probe centos '' 6 6)"
expect "Rocky 9"             "rhel|0|0|0"  "$(probe rocky rhel 9.4 9)"
expect "Alma 9"              "rhel|0|0|0"  "$(probe almalinux rhel 9.4 9)"
expect "Fedora 40"           "rhel|0|0|0"  "$(probe fedora '' 40 40)"
expect "Amazon Linux 2023"   "rhel|0|0|0"  "$(probe amzn fedora 2023 2023)"
expect "Oracle Linux 8"      "rhel|0|0|0"  "$(probe ol rhel 8.9 8)"
expect "Anolis 8"            "rhel|0|1|0"  "$(probe anolis '' 8.8 8)"
expect "OpenCloudOS 9"       "rhel|0|1|0"  "$(probe opencloudos '' 9.0 9)"
expect "TencentOS 3"         "rhel|0|1|0"  "$(probe tencentos '' 3.1 3)"
expect "openEuler 22.03"     "rhel|0|1|0"  "$(probe openeuler '' 22.03 22)"
expect "openEuler 24.03"     "rhel|0|1|0"  "$(probe openeuler '' 24.03 24)"
expect "Kylin V10"           "rhel|0|1|0"  "$(probe kylin 'rhel centos fedora' V10 0)"
expect "NeoKylin 7"          "rhel|0|1|0"  "$(probe neokylin rhel 7.6 7)"

expect "openSUSE Leap 15.5"  "suse|0|0|0"  "$(probe opensuse-leap suse 15.5 15)"
expect "openSUSE Leap 15.3"  "suse|1|0|0"  "$(probe opensuse-leap suse 15.3 15)"
expect "SLES 15"             "suse|0|1|0"  "$(probe sles suse 15 15)"
expect "Arch"                "arch|0|1|0"  "$(probe arch '' rolling 0)"
expect "Manjaro"             "arch|0|1|0"  "$(probe manjaro arch rolling 0)"
expect "Alpine 3.20"         "alpine|0|1|0" "$(probe alpine '' 3.20 3)"

# ── os_load 夹具 ─────────────────────────────────────────
fixture="$(mktemp)"
cat > "$fixture" <<'EOF'
ID=opencloudos
NAME="OpenCloudOS 9"
VERSION_ID="9.2"
ID_LIKE="rhel centos fedora"
EOF
got="$(
  OS_RELEASE_FILE="$fixture"
  # shellcheck source=/dev/null
  . "$ROOT/lib/os.sh"
  os_load
  printf '%s|%s|%s' "$OS_ID" "$OS_MAJOR" "$OS_ID_LIKE"
)"
expect "os_load 夹具" "opencloudos|9|rhel centos fedora" "$got"
rm -f "$fixture"

# ── 静态契约：Debian 代号回退与 keyring 幂等 ──
if grep -Fq '${UBUNTU_CODENAME:-${VERSION_CODENAME:-}}' "$ROOT/lib/os.sh"; then
  ok "Debian 代号回退 VERSION_CODENAME"
else
  bad "最小化 Debian 缺 lsb-release 时无法获取代号并中止安装"
fi
if grep -Fq 'rm -f /etc/apt/keyrings/docker.gpg' "$ROOT/lib/os.sh"; then
  ok "Docker keyring 重跑幂等"
else
  bad "重装时 gpg 覆盖确认会失败并退化为旧版 Docker"
fi

printf '\n----------------------------------------------\n'
printf 'PASS=%d FAIL=%d\n' "$PASS" "$FAIL"
[[ "$FAIL" -eq 0 ]] || exit 1
