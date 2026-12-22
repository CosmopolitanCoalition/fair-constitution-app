#!/usr/bin/env bash
#
# test_light_install.sh - the light install harness (light-install lane, W-0722).
#
# Runs the REAL scripts/install/light-install.sh and get-started.sh in temp folders with
# `docker` stubbed on PATH and a release served from a local folder (file://). No Docker,
# no network, no board. Nothing leaves this computer.
#
#   (1) choice by memory  1 GB, 2 GB and 4 GB hosts get the light install; 8 GB and 16 GB hosts
#                         get the full one (the bound is the full set's need over the budget).
#                         Until 2026-12-16 an 8 GB host got the light install: the plan gave the
#                         clock a need of 3 GB and more. The clock now holds one live tick and
#                         its true need is 832 MB, so the full set fits an 8 GB host.
#   (2) override          CGA_INSTALL_MODE=full|light decides.
#   (3) checksums         a listed file with the right checksum passes; a changed file and an
#                         unlisted file are refused.
#   (4) wrong download    the installer refuses a download whose checksum is wrong, deletes
#                         it, and starts nothing.
#   (5) good release      the installer writes the light settings and CGA_LAN_URL, prints both
#                         /setup addresses, names the image by its
#                         checksum, unpacks the interface files and starts with --no-build.
#   (6) dry run           prints every step and download and changes nothing: no file, no
#                         .env line, no docker command.
#   (7) SD card           an SD card is named in plain words and the write settings are lowered.
#   (8) get-started       `get-started.sh --dry-run` on a 1 GB host chooses light by itself,
#                         says so, and changes nothing.
#
# Run from the repo:  bash tests/deploy/test_light_install.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
# The installer waits for the web app, reads the database changes with retries and watches for
# restart loops. With the stubs of this file nothing starts, so the waits are zero here.
export CGA_APP_WAIT_SECONDS=0 CGA_APP_WAIT_STEP_SECONDS=0 CGA_LOOP_WATCH_SECONDS=0
FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_eq() { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }
assert_contains() { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent() { grep -Fq -- "$3" "$2" && fail "$1 (present: $3)" || pass "$1"; }

# shellcheck source=../../scripts/install/light_lib.sh
. "$REPO/scripts/install/light_lib.sh"

echo "(1) the choice by memory (6 supervisors, 6 clock entries with a process of their own, budget 80%)"
for mb in 1024 2048 4096; do
  assert_eq "$mb MB host" "$(CGA_INSTALL_MODE='' cga_install_mode "$mb" 80 6 6)" light
done
for mb in 8192 16384; do
  assert_eq "$mb MB host" "$(CGA_INSTALL_MODE='' cga_install_mode "$mb" 80 6 6)" full
done
need=$(cga_full_need_mb 8192 6 6)
# postgres 1024, queue 128 + 17 x 64 + 384, app 465 (the 4 workers php-fpm starts with: 4 x 64 MB
# and a code cache of 116 MB in 80% of the limit), etl 96, cache 256, queue store 480,
# matrix 160, clock 64 + 12 x 64, login 128, web server 32.
assert_eq "the full need of an 8 GB host" "$need" "5073"
assert_eq "the bound is the need over the budget" "$(cga_light_bound_mb 8192 80 6 6)" "$(( need * 100 / 80 ))"
assert_eq "the counts read from the code give the same choice" "$(cd "$REPO" && CGA_INSTALL_MODE='' cga_install_mode 8192 80)" full

echo "(2) the override"
assert_eq "CGA_INSTALL_MODE=full on 1 GB" "$(CGA_INSTALL_MODE=full cga_install_mode 1024 80 6 6)" full
assert_eq "CGA_INSTALL_MODE=light on 16 GB" "$(CGA_INSTALL_MODE=light cga_install_mode 16384 80 6 6)" light

echo "    the light caps fit a 1 GB board"
caps="$(cga_light_caps 1024 80)"
sum=0
for k in POSTGRES_MEM_LIMIT MEM_APP MEM_WORKER MEM_SCHEDULER MEM_REDIS_CACHE MEM_NGINX; do
  v="$(printf '%s\n' "$caps" | awk -F= -v k="$k" '$1==k{print $2}')"; v="${v%m}"
  [[ -n "$v" && "$v" -ge 8 ]] && pass "$k is set ($v m)" || fail "$k is set"
  sum=$(( sum + ${v:-0} ))
done
(( sum <= 1024 * 80 / 100 )) && pass "the caps sum to the budget or less ($sum m)" || fail "the caps fit ($sum m)"

echo "(3) checksums"
T="$(mktemp -d)"
printf 'hello\n' > "$T/a.txt"
printf '%s  a.txt\n' "$(cga_sha256_of "$T/a.txt")" > "$T/SUMS"
cga_verify_file "$T/a.txt" "$T/SUMS" a.txt && pass "a listed file with its checksum passes" || fail "a listed file passes"
printf 'changed\n' > "$T/a.txt"
cga_verify_file "$T/a.txt" "$T/SUMS" a.txt && fail "a changed file is refused" || pass "a changed file is refused"
cga_verify_file "$T/a.txt" "$T/SUMS" b.txt && fail "an unlisted file is refused" || pass "an unlisted file is refused"
rm -rf "$T"

# make_release <dir> <version>: a release folder like the one the release script publishes.
make_release() {
  local d="$1" v="$2" s
  mkdir -p "$d/download/v$v" "$d/src/public/build/assets" "$d/src/public/i18n"
  printf '{"resources/js/app.js":{"file":"assets/app.js"}}\n' > "$d/src/public/build/manifest.json"
  printf '{}\n' > "$d/src/public/i18n/en.json"
  tar -czf "$d/download/v$v/cga-assets-$v.tar.gz" -C "$d/src" public
  s="$(printf 'a%.0s' $(seq 1 64))"
  printf 'app=registry.example.test/cga/app@sha256:%s\n' "$s" > "$d/download/v$v/images-$v.txt"
  ( cd "$d/download/v$v" && sha256sum "cga-assets-$v.tar.gz" "images-$v.txt" > SHA256SUMS )
}

# make_ws: a code folder with the light installer, the compose file and the counts.
make_ws() {
  local ws; ws="$(mktemp -d)"
  mkdir -p "$ws/scripts/install" "$ws/config" "$ws/routes" "$ws/bin"
  cp "$REPO/scripts/install/light_lib.sh" "$REPO/scripts/install/light-install.sh" "$ws/scripts/install/"
  cp "$REPO/get-started.sh" "$ws/get-started.sh"
  cp "$REPO/docker-compose.light.yml" "$ws/"
  : > "$ws/docker-compose.yml"
  cp "$REPO/config/horizon.php" "$ws/config/"
  cp "$REPO/routes/console.php" "$ws/routes/"
  printf 'APP_KEY=base64:dGVzdA==\nDB_PASSWORD=test\n' > "$ws/.env.example"
  cat > "$ws/bin/docker" <<'STUB'
#!/usr/bin/env bash
echo "docker $*" >> "$DOCKER_LOG"
case "$1" in info) exit 1 ;; esac
exit 0
STUB
  chmod +x "$ws/bin/docker"
  printf '%s' "$ws"
}

# snapshot <dir>: every file with its checksum, to prove a dry run changed nothing.
snapshot() { ( cd "$1" && find . -type f ! -name docker.log ! -name out.log -print0 | sort -z | xargs -0 sha256sum ); }

# file_url <dir>: a file:// address curl can open (Git Bash on Windows needs the drive path).
file_url() {
  local p="$1"
  if command -v cygpath >/dev/null 2>&1; then p="/$(cygpath -m "$p")"; fi
  printf 'file://%s' "$p"
}

echo "(4) a download with a wrong checksum is refused"
WS="$(make_ws)"; REL="$(mktemp -d)"; make_release "$REL" 9.9.9
printf 'tampered' >> "$REL/download/v9.9.9/cga-assets-9.9.9.tar.gz"
( cd "$WS" && PATH="$WS/bin:$PATH" DOCKER_LOG="$WS/docker.log" CGA_HOST_MB=1024 CGA_VERSION=9.9.9 \
  CGA_RELEASE_BASE="$(file_url "$REL")" CGA_DISK_SOURCE=/dev/sda1 bash scripts/install/light-install.sh > "$WS/out.log" 2>&1 )
rc=$?
[[ $rc -ne 0 ]] && pass "the installer stops (exit $rc)" || fail "the installer stops"
assert_contains "it says the file was refused" "$WS/out.log" "REFUSED: cga-assets-9.9.9.tar.gz does not match"
[[ ! -f "$WS/release/9.9.9/cga-assets-9.9.9.tar.gz" ]] && pass "the bad file is deleted" || fail "the bad file is deleted"
touch "$WS/docker.log"
assert_absent "nothing is started" "$WS/docker.log" "compose"
rm -rf "$WS" "$REL"

echo "(5) a good release"
WS="$(make_ws)"; REL="$(mktemp -d)"; make_release "$REL" 9.9.9
( cd "$WS" && PATH="$WS/bin:$PATH" DOCKER_LOG="$WS/docker.log" CGA_HOST_MB=1024 CGA_VERSION=9.9.9 CGA_LAN_IP=192.168.5.9 \
  CGA_RELEASE_BASE="$(file_url "$REL")" CGA_DISK_SOURCE=/dev/sda1 bash scripts/install/light-install.sh > "$WS/out.log" 2>&1 )
rc=$?
assert_eq "the installer ends well" "$rc" 0
# Setup flow W-0770: the two /setup addresses, and CGA_LAN_URL with no path.
assert_contains "the local /setup address is printed" "$WS/out.log" "The node answers. Open http://localhost:8080/setup"
assert_contains "the LAN /setup address is printed" "$WS/out.log" "From another device on this network: http://192.168.5.9:8080/setup"
assert_contains "CGA_LAN_URL is written with no path" "$WS/.env" "CGA_LAN_URL=http://192.168.5.9:8080"
assert_absent "CGA_LAN_URL holds no path" "$WS/.env" "CGA_LAN_URL=http://192.168.5.9:8080/setup"
assert_contains "the compose file is the light one" "$WS/.env" "COMPOSE_FILE=docker-compose.light.yml"
assert_contains "the profile is light" "$WS/.env" "COMPOSE_PROFILES=light"
assert_contains "the community engines are off" "$WS/.env" "CGA_ENGINE_PUMPS=false"
assert_contains "the image is named by its checksum" "$WS/.env" "CGA_APP_IMAGE=registry.example.test/cga/app@sha256:"
assert_contains "the postgres cap is written" "$WS/.env" "POSTGRES_MEM_LIMIT="
[[ -f "$WS/release/9.9.9/public/build/manifest.json" ]] && pass "the interface files are unpacked" || fail "the interface files are unpacked"
assert_contains "the start builds nothing" "$WS/docker.log" "up -d --no-build"
assert_absent "no build command" "$WS/docker.log" " build"
assert_absent "no interface build" "$WS/docker.log" "npm"
assert_contains "the plain words say why" "$WS/out.log" "This computer gets the light install"
assert_contains "an existing database password is kept" "$WS/.env" "DB_PASSWORD=test"
rm -rf "$WS" "$REL"

echo "(5b) a first install from the real .env.example chooses a database password"
WS="$(make_ws)"; REL="$(mktemp -d)"; make_release "$REL" 9.9.9
cp "$REPO/.env.example" "$WS/.env.example"
( cd "$WS" && PATH="$WS/bin:$PATH" DOCKER_LOG="$WS/docker.log" CGA_HOST_MB=1024 CGA_VERSION=9.9.9 \
  CGA_RELEASE_BASE="$(file_url "$REL")" CGA_DISK_SOURCE=/dev/sda1 bash scripts/install/light-install.sh > "$WS/out.log" 2>&1 )
assert_eq "the installer ends well" "$?" 0
grep -qE '^DB_PASSWORD=[0-9a-f]{48}$' "$WS/.env" && pass "DB_PASSWORD is set to a random value" || fail "DB_PASSWORD is set to a random value"
rm -rf "$WS" "$REL"

echo "(6) the dry run changes nothing"
WS="$(make_ws)"; printf 'APP_KEY=base64:dGVzdA==\nDB_PASSWORD=test\n' > "$WS/.env"
before="$(snapshot "$WS")"
( cd "$WS" && PATH="$WS/bin:$PATH" DOCKER_LOG="$WS/docker.log" CGA_HOST_MB=1024 CGA_VERSION=9.9.9 \
  CGA_RELEASE_BASE="file:///nowhere" CGA_DISK_SOURCE=/dev/mmcblk0p2 bash scripts/install/light-install.sh --dry-run > "$WS/out.log" 2>&1 )
rc=$?
assert_eq "the dry run ends well" "$rc" 0
assert_eq "no file changed" "$(snapshot "$WS")" "$before"
[[ ! -d "$WS/release" ]] && pass "no release folder" || fail "no release folder"
touch "$WS/docker.log"
assert_absent "no docker compose command ran" "$WS/docker.log" "compose"
assert_contains "it prints each download" "$WS/out.log" "[dry run] would download file:///nowhere/download/v9.9.9/cga-assets-9.9.9.tar.gz"
assert_contains "it prints the checksum list download" "$WS/out.log" "[dry run] would download file:///nowhere/download/v9.9.9/SHA256SUMS"
assert_contains "it prints the start" "$WS/out.log" "docker compose --env-file"
assert_contains "it prints the settings it would write" "$WS/out.log" "[dry run] would set COMPOSE_FILE=docker-compose.light.yml"

echo "(7) an SD card is named in plain words and writes are lowered"
assert_contains "the SD card is named" "$WS/out.log" "The data is on an SD card (/dev/mmcblk0p2)"
assert_contains "the database commits without waiting for the card" "$WS/out.log" "would set PG_SYNC_COMMIT=off"
assert_contains "checkpoints are further apart" "$WS/out.log" "would set PG_CHECKPOINT_TIMEOUT=30min"

echo "(7b) a blank Raspberry Pi: the Docker data folder is absent and the SD card is still seen"
# The stub findmnt answers as the real one: nothing for a path that is absent, the card for one that exists.
cat > "$WS/bin/findmnt" <<'STUB'
#!/usr/bin/env bash
t=""; while [ $# -gt 0 ]; do case "$1" in --target) t="$2"; shift ;; esac; shift; done
[ -e "$t" ] || exit 1
echo /dev/mmcblk0p2
STUB
chmod +x "$WS/bin/findmnt"
assert_eq "an absent folder is read through its parent" "$(PATH="$WS/bin:$PATH" cga_disk_source "$WS/no/such/docker")" "/dev/mmcblk0p2"
assert_eq "a folder that exists is read itself" "$(PATH="$WS/bin:$PATH" cga_disk_source "$WS/bin")" "/dev/mmcblk0p2"
assert_eq "a name that is not a full path gives nothing" "$(PATH="$WS/bin:$PATH" cga_disk_source "docker")" ""
( cd "$WS" && PATH="$WS/bin:$PATH" DOCKER_LOG="$WS/docker.log" CGA_HOST_MB=1024 CGA_VERSION=9.9.9 \
  CGA_RELEASE_BASE="file:///nowhere" CGA_DOCKER_ROOT="$WS/no/such/docker" bash scripts/install/light-install.sh --dry-run > "$WS/out7b.log" 2>&1 )
assert_eq "the dry run ends well" "$?" 0
assert_contains "the SD card is named with no Docker data folder" "$WS/out7b.log" "The data is on an SD card (/dev/mmcblk0p2)"
assert_contains "the database commits without waiting for the card" "$WS/out7b.log" "would set PG_SYNC_COMMIT=off"
rm -rf "$WS"

echo "(8) get-started.sh --dry-run chooses light on a 1 GB host by itself"
WS="$(make_ws)"
before="$(snapshot "$WS")"
( cd "$WS" && PATH="$WS/bin:$PATH" DOCKER_LOG="$WS/docker.log" CGA_HOST_MB=1024 CGA_VERSION=9.9.9 \
  CGA_RELEASE_BASE="file:///nowhere" CGA_DISK_SOURCE=/dev/sda1 bash get-started.sh --dry-run > "$WS/out.log" 2>&1 )
rc=$?
assert_eq "the dry run ends well" "$rc" 0
assert_contains "it says the choice" "$WS/out.log" "This computer gets the light install. The dry run of it follows."
assert_eq "no file changed" "$(snapshot "$WS")" "$before"
( cd "$WS" && PATH="$WS/bin:$PATH" DOCKER_LOG="$WS/docker.log" CGA_HOST_MB=16384 bash get-started.sh --dry-run > "$WS/out2.log" 2>&1 )
assert_contains "a 16 GB host gets the full install" "$WS/out2.log" "This computer gets the full install."
rm -rf "$WS"

echo
if (( FAILS > 0 )); then echo "FAILED: $FAILS"; exit 1; fi
echo "ALL PASS"
