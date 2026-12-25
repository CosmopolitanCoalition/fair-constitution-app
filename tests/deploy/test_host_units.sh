#!/usr/bin/env bash
#
# test_host_units.sh - the two optional host services of get-started.sh (setup flow W-0771) and
# the addresses it writes (W-0770).
#
# Runs the REAL get-started.sh in a temp folder with every outside program stubbed on PATH:
# docker, git, uname (Linux), systemctl, sudo, install, ip, curl, sleep and xdg-open. The stubs
# log each call. HOME points into the temp folder, so the user service is written there. No
# Docker, no systemd, no network and no file outside the temp folder is touched.
#
#   (1) --print-host-units  prints both unit texts: the program runner runs
#                           bundle_supervisor.py --report-every 60 in the app folder as this user,
#                           after docker.service, Restart=always; the device control runs
#                           device_control.py from the real app folder, not %h/statecraft-voice.
#   (2) a full run, desktop  one question; the runner is installed and enabled as a system
#                           service; the device control is written as a user service and enabled.
#   (3) no desktop session  the device control is written but not enabled; the line says how.
#   (4) --no-host-units     nothing is installed and nothing is asked.
#   (5) answer No           CGA_SYSTEM_CHANGES=no: nothing is installed; the line says how later.
#   (6) a second run        the same unit text again; never fatal.
#   (7) the addresses       CGA_LAN_URL=http://<lan-ip>:<port> (no path) in .env, DB_PASSWORD and
#                           APP_KEY filled, both /setup addresses printed.
#   (8) no systemctl        the step is skipped, never fatal.
#   (9) a new address       an address written by the boot check (or by --rederive) reaches the
#                           config cache: the boot check builds it, or the next plain run does.
#  (10) print modes         --print-host-units and --print-boot-unit in a folder with no .env make
#                           no .env, call no docker and print the units.
#  (11) light install       the light path offers the two services after the light installer ends;
#                           a failed light install offers nothing and keeps its exit code.
#  (12) a later run         restarts the program runner when the code changed (the commit differs
#                           from CGA_HOST_RUNNER_CODE) or its unit text changed; never when nothing
#                           changed. enable --now alone left a running runner on the old code.
#
# Run from the repo:  bash tests/deploy/test_host_units.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
# The installer waits for the web app, reads the database changes with retries and watches for
# restart loops. With the stubs of this file nothing starts, so the waits are zero here.
export CGA_APP_WAIT_SECONDS=0 CGA_APP_WAIT_STEP_SECONDS=0 CGA_LOOP_WATCH_SECONDS=0
SCRIPT="$REPO/get-started.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: get-started.sh not found at $SCRIPT" >&2; exit 2; }

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_contains() { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent()   { grep -Fq -- "$3" "$2" 2>/dev/null && fail "$1 (present but should be absent: $3)" || pass "$1"; }
assert_eq()       { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }
assert_file()     { [[ -f "$2" ]] && pass "$1" || fail "$1 (no file $2)"; }
assert_no_file()  { [[ ! -e "$2" ]] && pass "$1" || fail "$1 (file present: $2)"; }

# make_workspace: a code folder with a .env, the device unit and the stubs.
make_workspace() {
  local ws; ws="$(mktemp -d)"
  cp "$SCRIPT" "$ws/get-started.sh"
  : > "$ws/docker-compose.yml"
  mkdir -p "$ws/.git" "$ws/config" "$ws/routes" "$ws/bin" "$ws/home" "$ws/units" \
    "$ws/scripts/install" "$ws/scripts/ops" "$ws/device-control"
  cp "$REPO/config/horizon.php" "$ws/config/horizon.php"
  cp "$REPO/routes/console.php" "$ws/routes/console.php"
  cp "$REPO/scripts/install/setup_text.env" "$ws/scripts/install/setup_text.env"
  cp "$REPO/scripts/install/light_lib.sh" "$ws/scripts/install/light_lib.sh"
  cp "$REPO/device-control/statecraft-device.service" "$ws/device-control/statecraft-device.service"
  : > "$ws/scripts/ops/bundle_supervisor.py"
  printf 'APP_KEY=   # run: php artisan key:generate\nDB_PASSWORD=   # chosen per box\nCGA_LAN_URL=\n' > "$ws/.env.example"
  {
    printf 'APP_KEY=   # run: php artisan key:generate\n'
    printf 'DB_PASSWORD=   # chosen per box\n'
    printf 'CGA_LAN_URL=\n'
    printf 'ARCHIVE_PATH=/srv/archive\n'
    printf 'CGA_MEM_PROFILE=serving\n'
    printf 'NGINX_HOST_PORT=8081\n'
  } > "$ws/.env"

  cat > "$ws/bin/git" <<'STUB'
#!/usr/bin/env bash
echo "$*" >> "$STUB_LOG"
case "$1" in rev-parse) echo "${STUB_HEAD:-deadbeef}";; esac
exit 0
STUB
  cat > "$ws/bin/docker" <<'STUB'
#!/usr/bin/env bash
echo "docker $*" >> "$STUB_LOG"
case "$*" in
  "info --format {{.MemTotal}}") echo $(( 16384 * 1048576 )); exit 0;;
  "info --format {{.NCPU}}")     echo 8; exit 0;;
  *"ps --services --status running"*) echo app; exit 0;;
  *psql*)                         exit 1;;
esac
exit 0
STUB
  # id: a plain user with a desktop, even when the harness runs as root.
  cat > "$ws/bin/id" <<'STUB'
#!/usr/bin/env bash
case "$*" in
  -u)  echo 1000;;
  -un) echo cga-tester;;
  -Gn) echo "cga-tester docker";;
  *)   echo "uid=1000(cga-tester) gid=1000(cga-tester)";;
esac
STUB
  cat > "$ws/bin/uname" <<'STUB'
#!/usr/bin/env bash
case "${1:-}" in -m) echo x86_64;; *) echo Linux;; esac
STUB
  cat > "$ws/bin/systemctl" <<'STUB'
#!/usr/bin/env bash
echo "systemctl $*" >> "$STUB_LOG"
case "$*" in
  *pipewire*) [[ "${STUB_DESKTOP:-1}" == "1" ]] && exit 0 || exit 3;;
esac
exit 0
STUB
  cat > "$ws/bin/sudo" <<'STUB'
#!/usr/bin/env bash
echo "sudo $*" >> "$STUB_LOG"
[[ "$1" == "-n" ]] && shift
exec "$@"
STUB
  # install -m MODE SRC DEST: the system unit lands in $WS/units, never in /etc.
  cat > "$ws/bin/install" <<'STUB'
#!/usr/bin/env bash
echo "install $*" >> "$STUB_LOG"
src="${@: -2:1}"; dest="${@: -1}"
cp "$src" "$STUB_UNITS/$(basename "$dest")"
STUB
  # ip: the address is read from $STUB_LAN_IP so a case can move the box to a new address.
  cat > "$ws/bin/ip" <<'STUB'
#!/usr/bin/env bash
echo "1.1.1.1 via 192.168.7.1 dev eth0 src ${STUB_LAN_IP:-192.168.7.42} uid 1000"
STUB
  printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/python3"
  printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/curl"
  printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/sleep"
  printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/xdg-open"
  chmod +x "$ws/bin/"*
  echo "$ws"
}

# run_case <workspace> [VAR=val ...] -- <args...> ; echoes the exit code.
run_case() {
  local ws="$1"; shift
  local -a envs=()
  while [[ $# -gt 0 && "$1" != "--" ]]; do envs+=("$1"); shift; done
  [[ "${1:-}" == "--" ]] && shift
  : > "$ws/stub.log"
  ( cd "$ws" && env CGA_SYSTEM_CHANGES=yes "${envs[@]}" PATH="$ws/bin:$PATH" HOME="$ws/home" XDG_CONFIG_HOME="$ws/home/.config" \
      STUB_LOG="$ws/stub.log" STUB_UNITS="$ws/units" CGA_SYSTEMD_DIR="$ws/units" \
      bash "$ws/get-started.sh" --no-pull --no-boot-unit "$@" > "$ws/out.log" 2>&1 < /dev/null )
  echo $?
}

USER_UNIT_REL="home/.config/systemd/user/statecraft-device.service"

echo "== (1) --print-host-units prints both unit texts =="
WS="$(make_workspace)"
RC="$(run_case "$WS" -- --print-host-units)"
assert_eq       "exit 0"                                   "$RC" "0"
assert_contains "the runner unit is named"                 "$WS/out.log" "cga-bundle-supervisor.service"
assert_contains "the runner runs after Docker"             "$WS/out.log" "After=docker.service"
assert_contains "the runner runs the program runner"       "$WS/out.log" "scripts/ops/bundle_supervisor.py --report-every 60"
assert_contains "the runner runs in the app folder"        "$WS/out.log" "WorkingDirectory=$WS"
assert_contains "the runner runs as the installing user"   "$WS/out.log" "User=cga-tester"
assert_contains "the runner restarts always"               "$WS/out.log" "Restart=always"
assert_contains "the device unit is named"                 "$WS/out.log" "statecraft-device.service"
assert_contains "the device unit runs from the app folder" "$WS/out.log" "ExecStart=/usr/bin/python3 $WS/device-control/device_control.py"
assert_contains "the firewall unit is named"               "$WS/out.log" "cga-box-firewall.service"
assert_contains "a stopped firewall helper ends a trial"   "$WS/out.log" "ExecStopPost=/usr/bin/env python3 $WS/scripts/ops/box_firewall.py settle"
assert_absent   "no fixed statecraft-voice path"           "$WS/out.log" "%h/statecraft-voice"
assert_absent   "nothing installed"                        "$WS/stub.log" "install -m"
assert_absent   "no git pull"                              "$WS/stub.log" "pull"
rm -rf "$WS"

echo "== (2) a full run with a desktop session installs both =="
WS="$(make_workspace)"
RC="$(run_case "$WS" --)"
assert_eq       "exit 0"                                   "$RC" "0"
assert_file     "the runner unit is written"               "$WS/units/cga-bundle-supervisor.service"
assert_contains "the runner unit text"                     "$WS/units/cga-bundle-supervisor.service" "ExecStart=/usr/bin/env python3 $WS/scripts/ops/bundle_supervisor.py --report-every 60"
assert_contains "the runner is enabled and started"        "$WS/stub.log" "systemctl enable --now cga-bundle-supervisor.service"
assert_file     "the device unit is written for this user" "$WS/$USER_UNIT_REL"
assert_contains "the device unit has the real path"        "$WS/$USER_UNIT_REL" "$WS/device-control/device_control.py"
assert_contains "the device unit is enabled as a user unit" "$WS/stub.log" "systemctl --user enable --now statecraft-device.service"
assert_contains "the person is told it runs"               "$WS/out.log" "The device control runs"
assert_file     "the firewall unit is written"             "$WS/units/cga-box-firewall.service"
assert_contains "the firewall unit runs from the app folder" "$WS/units/cga-box-firewall.service" "ExecStart=/usr/bin/env python3 $WS/scripts/ops/box_firewall.py"
assert_absent   "the firewall helper runs as root"         "$WS/units/cga-box-firewall.service" "User="
assert_contains "the firewall helper is started"           "$WS/stub.log" "systemctl enable --now cga-box-firewall.service"
assert_absent   "no package is installed for another system" "$WS/stub.log" "apt-get"
assert_contains "the person is told where the page is"     "$WS/out.log" "/node/exposed"
echo "== (7) the addresses =="
assert_contains "CGA_LAN_URL has no path"                  "$WS/.env" "CGA_LAN_URL=http://192.168.7.42:8081"
assert_absent   "CGA_LAN_URL is not the /setup address"     "$WS/.env" "CGA_LAN_URL=http://192.168.7.42:8081/setup"
assert_eq       "one CGA_LAN_URL line"                     "$(grep -c '^CGA_LAN_URL=' "$WS/.env")" "1"
DBP="$(grep -E '^DB_PASSWORD=' "$WS/.env" | tail -1 | cut -d= -f2-)"
[[ "$DBP" =~ ^[0-9a-f]{48}$ ]] && pass "DB_PASSWORD is a random value" || fail "DB_PASSWORD is a random value (got '$DBP')"
KEY="$(grep -E '^APP_KEY=' "$WS/.env" | tail -1 | cut -d= -f2-)"
[[ "$KEY" =~ ^base64:[A-Za-z0-9+/=]{44}$ ]] && pass "APP_KEY is set" || fail "APP_KEY is set (got '$KEY')"
assert_contains "the local /setup address is printed"      "$WS/out.log" "Ready! Open http://localhost:8081/setup"
assert_contains "the LAN /setup address is printed"        "$WS/out.log" "From another device on this network: http://192.168.7.42:8081/setup"
echo "== (6) a second run is safe =="
FIRST_KEY="$KEY"; FIRST_DBP="$DBP"
cp "$WS/units/cga-bundle-supervisor.service" "$WS/runner.first"
RC="$(run_case "$WS" --)"
assert_eq       "exit 0"                                   "$RC" "0"
assert_eq       "the same runner unit text"                "$(cat "$WS/units/cga-bundle-supervisor.service")" "$(cat "$WS/runner.first")"
assert_eq       "APP_KEY is kept"                          "$(grep -E '^APP_KEY=' "$WS/.env" | tail -1 | cut -d= -f2-)" "$FIRST_KEY"
assert_eq       "DB_PASSWORD is kept"                      "$(grep -E '^DB_PASSWORD=' "$WS/.env" | tail -1 | cut -d= -f2-)" "$FIRST_DBP"
assert_eq       "still one CGA_LAN_URL line"               "$(grep -c '^CGA_LAN_URL=' "$WS/.env")" "1"
assert_absent   "no restart when nothing changed"          "$WS/stub.log" "systemctl restart cga-bundle-supervisor.service"
assert_contains "the code of the runner is recorded"       "$WS/.env" "CGA_HOST_RUNNER_CODE=deadbeef"
echo "== (12) a later run restarts the program runner when the code or its unit changed =="
RC="$(run_case "$WS" STUB_HEAD=cafe0001 --)"
assert_eq       "new code: exit 0"                         "$RC" "0"
assert_contains "new code: the runner is restarted"        "$WS/stub.log" "systemctl restart cga-bundle-supervisor.service"
assert_contains "new code: the firewall helper is restarted" "$WS/stub.log" "systemctl restart cga-box-firewall.service"
assert_contains "new code: the person is told"             "$WS/out.log" "The program runner was restarted with the new code"
assert_contains "new code: the new code is recorded"       "$WS/.env" "CGA_HOST_RUNNER_CODE=cafe0001"
RC="$(run_case "$WS" STUB_HEAD=cafe0001 --)"
assert_absent   "same code again: no restart"              "$WS/stub.log" "systemctl restart cga-bundle-supervisor.service"
assert_absent   "same code again: the firewall helper goes on" "$WS/stub.log" "systemctl restart cga-box-firewall.service"
printf '# an older unit text\n' >> "$WS/units/cga-bundle-supervisor.service"
RC="$(run_case "$WS" STUB_HEAD=cafe0001 --)"
assert_contains "changed unit file: the runner is restarted" "$WS/stub.log" "systemctl restart cga-bundle-supervisor.service"
assert_eq       "changed unit file: the unit text is written again" "$(cat "$WS/units/cga-bundle-supervisor.service")" "$(cat "$WS/runner.first")"
rm -rf "$WS"

echo "== (3) no desktop session: the device control waits =="
WS="$(make_workspace)"
RC="$(run_case "$WS" STUB_DESKTOP=0 --)"
assert_eq       "exit 0"                                   "$RC" "0"
assert_file     "the runner is still installed"            "$WS/units/cga-bundle-supervisor.service"
assert_file     "the device unit is written"               "$WS/$USER_UNIT_REL"
assert_absent   "the device unit is not enabled"           "$WS/stub.log" "enable --now statecraft-device.service"
assert_contains "the line says how to turn it on"          "$WS/out.log" "systemctl --user enable --now statecraft-device.service"
rm -rf "$WS"

echo "== (3b) no desktop session and no terminal: the room voice answer is a stated default =="
if ( : < /dev/tty ) 2>/dev/null; then
  echo "  SKIP: this run has a terminal, so the no-terminal answer cannot be tested"
else
  WS="$(make_workspace)"
  printf '#!/bin/sh\necho "room-headless ran ROOM_YES=${ROOM_YES:-}" >> "$STUB_LOG"\nexit 0\n' > "$WS/scripts/install/room-headless.sh"
  RC="$(run_case "$WS" STUB_DESKTOP=0 --)"
  assert_eq       "exit 0"                                 "$RC" "0"
  assert_contains "the default answer is said"             "$WS/out.log" "No terminal to ask. The room voice is set up, because that is the default answer. To skip it, run with CGA_ROOM_VOICE=no."
  assert_contains "the room voice setup runs with no question" "$WS/stub.log" "room-headless ran ROOM_YES=1"
  assert_absent   "no terminal error line"                 "$WS/out.log" "No such device or address"
  RC="$(run_case "$WS" STUB_DESKTOP=0 CGA_ROOM_VOICE=no --)"
  assert_eq       "CGA_ROOM_VOICE=no: exit 0"              "$RC" "0"
  assert_contains "CGA_ROOM_VOICE=no: the answer is said"  "$WS/out.log" "No terminal to ask. The room voice is not set up (CGA_ROOM_VOICE=no)."
  assert_absent   "CGA_ROOM_VOICE=no: the setup does not run" "$WS/stub.log" "room-headless ran"
  assert_absent   "CGA_ROOM_VOICE=no: no terminal error line" "$WS/out.log" "No such device or address"
  rm -rf "$WS"
fi

echo "== (4) --no-host-units installs nothing =="
WS="$(make_workspace)"
RC="$(run_case "$WS" -- --no-host-units)"
assert_eq       "exit 0"                                   "$RC" "0"
assert_no_file  "no runner unit"                           "$WS/units/cga-bundle-supervisor.service"
assert_no_file  "no firewall unit"                         "$WS/units/cga-box-firewall.service"
assert_no_file  "no device unit"                           "$WS/$USER_UNIT_REL"
assert_absent   "no systemctl enable"                      "$WS/stub.log" "enable --now"
rm -rf "$WS"

echo "== (5) the answer No installs nothing =="
WS="$(make_workspace)"
RC="$(run_case "$WS" CGA_SYSTEM_CHANGES=no --)"
assert_eq       "exit 0"                                   "$RC" "0"
assert_no_file  "no runner unit"                           "$WS/units/cga-bundle-supervisor.service"
assert_no_file  "no firewall unit"                         "$WS/units/cga-box-firewall.service"
assert_no_file  "no device unit"                           "$WS/$USER_UNIT_REL"
assert_contains "the line says how to install later"       "$WS/out.log" "The optional services are not installed"
rm -rf "$WS"

echo "== (8) no systemctl: skipped, never fatal =="
WS="$(make_workspace)"
rm -f "$WS/bin/systemctl"
if ! command -v systemctl >/dev/null 2>&1; then
  RC="$(run_case "$WS" --)"
  assert_eq       "exit 0"                                 "$RC" "0"
  assert_no_file  "no runner unit"                         "$WS/units/cga-bundle-supervisor.service"
else
  pass "skipped: this host has its own systemctl"
fi
rm -rf "$WS"

cache_calls() { grep -c 'artisan config:cache' "$1/stub.log" || true; }

echo "== (9) a new home network address reaches the config cache =="
WS="$(make_workspace)"
RC="$(run_case "$WS" -- --no-host-units)"
assert_eq       "first run: exit 0"                        "$RC" "0"
assert_contains "first run: the cached address is recorded" "$WS/.env" "CGA_LAN_URL_CACHED=http://192.168.7.42:8081"
RC="$(run_case "$WS" STUB_LAN_IP=192.168.7.99 -- --boot)"
assert_eq       "boot check: exit 0"                       "$RC" "0"
assert_contains "boot check: the new address is written"   "$WS/.env" "CGA_LAN_URL=http://192.168.7.99:8081"
[[ "$(cache_calls "$WS")" -ge 1 ]] && pass "boot check: the config cache is built" || fail "boot check: the config cache is built (0 calls)"
assert_contains "boot check: the cached address is recorded" "$WS/.env" "CGA_LAN_URL_CACHED=http://192.168.7.99:8081"
RC="$(run_case "$WS" STUB_LAN_IP=192.168.7.99 -- --boot)"
assert_contains "boot check, same address: nothing to do"  "$WS/out.log" "Host unchanged: nothing to re-derive."
assert_eq       "boot check, same address: no cache build" "$(cache_calls "$WS")" "0"
RC="$(run_case "$WS" STUB_LAN_IP=192.168.7.77 -- --rederive)"
assert_eq       "--rederive: exit 0"                       "$RC" "0"
assert_contains "--rederive: the new address is written"   "$WS/.env" "CGA_LAN_URL=http://192.168.7.77:8081"
assert_contains "--rederive: the cache still holds the old address" "$WS/.env" "CGA_LAN_URL_CACHED=http://192.168.7.99:8081"
RC="$(run_case "$WS" STUB_LAN_IP=192.168.7.77 -- --no-host-units)"
assert_eq       "next plain run: exit 0"                   "$RC" "0"
[[ "$(cache_calls "$WS")" -ge 1 ]] && pass "next plain run: the config cache is built" || fail "next plain run: the config cache is built (0 calls)"
assert_contains "next plain run: the cached address is recorded" "$WS/.env" "CGA_LAN_URL_CACHED=http://192.168.7.77:8081"
RC="$(run_case "$WS" STUB_LAN_IP=192.168.7.77 -- --no-host-units)"
assert_eq       "a plain run with no change: no cache build" "$(cache_calls "$WS")" "0"
rm -rf "$WS"

echo "== (10) the print modes change nothing =="
for mode in --print-host-units --print-boot-unit; do
  WS="$(make_workspace)"
  rm -f "$WS/.env"
  RC="$(run_case "$WS" -- "$mode")"
  assert_eq       "$mode: exit 0"                          "$RC" "0"
  assert_no_file  "$mode: no .env is made"                 "$WS/.env"
  assert_absent   "$mode: no docker call"                  "$WS/stub.log" "docker "
  assert_absent   "$mode: no download"                     "$WS/stub.log" "clone"
  rm -rf "$WS"
done
WS="$(make_workspace)"; rm -f "$WS/.env"
RC="$(run_case "$WS" -- --print-boot-unit)"
assert_contains "--print-boot-unit prints the boot unit"   "$WS/out.log" "get-started.sh --boot"
rm -rf "$WS"

echo "== (11) the light install offers the two services =="
WS="$(make_workspace)"
printf '#!/usr/bin/env bash\necho "LIGHT INSTALLER RAN"\nexit 0\n' > "$WS/scripts/install/light-install.sh"
RC="$(run_case "$WS" -- --light)"
assert_eq       "exit 0"                                   "$RC" "0"
assert_contains "the light installer ran"                  "$WS/out.log" "LIGHT INSTALLER RAN"
assert_file     "the runner unit is written"               "$WS/units/cga-bundle-supervisor.service"
assert_file     "the device unit is written"               "$WS/$USER_UNIT_REL"
rm -rf "$WS"
WS="$(make_workspace)"
printf '#!/usr/bin/env bash\necho "LIGHT INSTALLER FAILED"\nexit 3\n' > "$WS/scripts/install/light-install.sh"
RC="$(run_case "$WS" -- --light)"
assert_eq       "a failed light install keeps its exit code" "$RC" "3"
assert_no_file  "a failed light install offers nothing"     "$WS/units/cga-bundle-supervisor.service"
rm -rf "$WS"
WS="$(make_workspace)"
printf '#!/usr/bin/env bash\nexit 0\n' > "$WS/scripts/install/light-install.sh"
RC="$(run_case "$WS" -- --light --no-host-units)"
assert_eq       "--no-host-units on light: exit 0"         "$RC" "0"
assert_no_file  "--no-host-units on light: no runner unit" "$WS/units/cga-bundle-supervisor.service"
rm -rf "$WS"

echo ""
if [[ "$FAILS" -eq 0 ]]; then
  echo "ALL HOST UNIT CASES PASSED"
  exit 0
else
  echo "$FAILS ASSERTION(S) FAILED"
  exit 1
fi
