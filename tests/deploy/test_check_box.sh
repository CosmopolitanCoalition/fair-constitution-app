#!/usr/bin/env bash
#
# test_check_box.sh: lane sec-box (W-0659). Runs the REAL scripts/security/check_box.sh with
# ss, ip, docker, getent, id and stat replaced by stubs on PATH. No Docker, no network, no
# real account is touched. It asserts:
#   (1) a database published on every address is a CHECK line; on 127.0.0.1 it is OK
#   (2) a privileged container, a Docker socket mount and an added capability are CHECK lines
#   (3) the environment file readable by others is a CHECK line; mode 660 is OK
#   (4) a display account with a shell, or in the group docker, is a CHECK line
#   (5) no value from the environment file ever appears in the output
#   (6) the exit code is 1 when a line says CHECK, and 0 when every line is OK or INFO
#
# Run from the repository:  bash tests/deploy/test_check_box.sh
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$(cd "$HERE/../.." && pwd)/scripts/security/check_box.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: check_box.sh not found at $SCRIPT" >&2; exit 2; }

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
has()    { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
hasnot() { grep -Fq -- "$3" "$2" && fail "$1 (present: $3)" || pass "$1"; }

# A secret-looking value built from pieces, so no scanner reads it as a real key.
SECRET_VALUE="sbx$(printf '%s' 'TestOnly')$(printf '%s' 'Value')42"

# make_case <dir> <bad|good>
make_case() {
  local dir="$1" kind="$2"
  mkdir -p "$dir/bin" "$dir/app" "$dir/home/alice" "$dir/home/statecraft-kiosk"
  printf 'NGINX_HOST_PORT=8080\nDB_PASSWORD=%s\n' "$SECRET_VALUE" > "$dir/app/.env"

  if [[ "$kind" == bad ]]; then
    cat > "$dir/ss.out" <<'EOF'
tcp LISTEN 0 4096 0.0.0.0:5432 0.0.0.0:*
tcp LISTEN 0 4096 0.0.0.0:8080 0.0.0.0:*
tcp LISTEN 0 4096 0.0.0.0:6379 0.0.0.0:*
EOF
    cat > "$dir/modes" <<EOF
$dir/app/.env root:root 644
$dir/home/alice alice:alice 755
$dir/home/statecraft-kiosk statecraft-kiosk:statecraft-kiosk 755
EOF
    echo "statecraft-kiosk:x:1001:1001::$dir/home/statecraft-kiosk:/bin/bash" > "$dir/passwd"
    echo "statecraft-kiosk video docker" > "$dir/groups"
    echo "true|<no value>|<no value>|<no value>" > "$dir/rights"   # privileged, no secopt, root
    echo "SYS_ADMIN" > "$dir/caps"
    echo "bind|/var/run/docker.sock|/var/run/docker.sock|true" > "$dir/mounts"
    echo "5432/tcp -> 0.0.0.0:5432" > "$dir/ports"
  else
    cat > "$dir/ss.out" <<'EOF'
tcp LISTEN 0 4096 127.0.0.1:5432 0.0.0.0:*
tcp LISTEN 0 4096 0.0.0.0:8080 0.0.0.0:*
tcp LISTEN 0 4096 [::1]:6379 [::]:*
EOF
    cat > "$dir/modes" <<EOF
$dir/app/.env www-data:operator 660
$dir/home/alice alice:alice 750
$dir/home/statecraft-kiosk statecraft-kiosk:statecraft-kiosk 700
EOF
    echo "statecraft-kiosk:x:1001:1001::$dir/home/statecraft-kiosk:/usr/sbin/nologin" > "$dir/passwd"
    echo "statecraft-kiosk video render audio" > "$dir/groups"
    echo "false|no-new-privileges:true|999" > "$dir/rights"
    echo "" > "$dir/caps"
    echo "volume|/var/lib/docker/volumes/x/_data|/data|true" > "$dir/mounts"
    echo "5432/tcp -> 127.0.0.1:5432" > "$dir/ports"
    mkdir -p "$dir/policy"
    printf '{\n  "DeveloperToolsAvailability": 2,\n  "PrintingEnabled": false\n}\n' > "$dir/policy/statecraft-kiosk.json"
  fi

  cat > "$dir/bin/ss" <<EOF
#!/bin/sh
cat "$dir/ss.out"
EOF
  cat > "$dir/bin/ip" <<'EOF'
#!/bin/sh
echo "3: docker0    inet 172.17.0.1/16 brd 172.17.255.255 scope global docker0"
EOF
  cat > "$dir/bin/getent" <<EOF
#!/bin/sh
grep "^\$2:" "$dir/passwd"
EOF
  cat > "$dir/bin/id" <<EOF
#!/bin/sh
case "\$1" in
  -u) echo 1000 ;;
  -nG) cat "$dir/groups" ;;
  *) echo "uid=1000" ;;
esac
EOF
  cat > "$dir/bin/stat" <<EOF
#!/bin/sh
for last in "\$@"; do :; done
line=\$(grep -F "\$last " "$dir/modes" | head -1)
[ -n "\$line" ] || { [ -e "\$last" ] && echo "operator:operator 600" && exit 0; exit 1; }
echo "\${line#* }"
EOF
  cat > "$dir/bin/docker" <<EOF
#!/bin/sh
case "\$1" in
  info) exit 0 ;;
  ps) echo abc123 ;;
  port) cat "$dir/ports" ;;
  inspect)
    case "\$3" in
      *Mounts*) cat "$dir/mounts" ;;
      *)
        IFS='|' read -r priv sec user < "$dir/rights"
        echo "/fc_postgres|\$priv|fc_network|\$(cat "$dir/caps")|\$user|\$sec|false" ;;
    esac ;;
esac
EOF
  chmod +x "$dir/bin/"*
}

run_case() {   # run_case <dir> <out>
  local dir="$1"
  PATH="$dir/bin:$PATH" APP_DIR="$dir/app" HOME_ROOT="$dir/home" KIOSK_USER=statecraft-kiosk \
    KIOSK_CONF="$dir/none.conf" POLICY_DIRS="$dir/policy" sh "$SCRIPT" > "$2" 2>&1
}

T="$(mktemp -d)"
trap 'rm -rf "$T"' EXIT

echo "== a box that breaks the rules =="
make_case "$T/bad" bad
run_case "$T/bad" "$T/bad.out"; rc=$?
has    "(1) the database on every address is a CHECK" "$T/bad.out" "0.0.0.0:5432 is open to the network; this port is for this node only"
has    "(1) the cache on every address is a CHECK" "$T/bad.out" "0.0.0.0:6379 is open to the network"
has    "(1) the published database port is a CHECK" "$T/bad.out" "publishes 5432/tcp as 0.0.0.0:5432 is open to the network"
has    "(1) the web port is open by design" "$T/bad.out" "0.0.0.0:8080 is open to the network by design"
has    "(2) privileged is a CHECK" "$T/bad.out" "runs privileged"
has    "(2) the Docker socket mount is a CHECK" "$T/bad.out" "mounts the container socket /var/run/docker.sock"
has    "(2) an added capability is a CHECK" "$T/bad.out" "added capabilities: SYS_ADMIN"
has    "(2) root is a CHECK" "$T/bad.out" "runs as root"
has    "(3) the environment file readable by others is a CHECK" "$T/bad.out" "the environment file .env owner root:root mode 644: others can read it"
has    "(4) a display account with a shell is a CHECK" "$T/bad.out" "statecraft-kiosk has the shell /bin/bash"
has    "(4) the group docker is a CHECK" "$T/bad.out" "is in the group docker"
has    "(4) a home others can open is a CHECK" "$T/bad.out" "home/alice mode 755: other accounts"
has    "(4) missing browser rules are a CHECK" "$T/bad.out" "no browser rules of the display"
hasnot "(5) no secret value in the output" "$T/bad.out" "$SECRET_VALUE"
[[ "$rc" == 1 ]] && pass "(6) exit 1 with CHECK lines" || fail "(6) exit 1 with CHECK lines (got $rc)"

echo "== a box that follows the rules =="
make_case "$T/good" good
run_case "$T/good" "$T/good.out"; rc=$?
has    "(1) the database on the local address is OK" "$T/good.out" "OK     ports      tcp 127.0.0.1:5432 binds the local address"
has    "(1) the cache on the local IPv6 address is OK" "$T/good.out" "::1:6379 binds the local address"
has    "(1) the published database port on the local address is OK" "$T/good.out" "publishes 5432/tcp as 127.0.0.1:5432 binds the local address"
has    "(3) mode 660 is OK" "$T/good.out" "mode 660 (others cannot read it)"
has    "(4) no login shell is OK" "$T/good.out" "has no login shell"
has    "(4) the browser rules are found" "$T/good.out" "the browser rules of the display are in place"
hasnot "(5) no secret value in the output" "$T/good.out" "$SECRET_VALUE"
# The good box still runs one container as a numbered user with no-new-privileges: no CHECK lines at all.
if grep -q '^CHECK' "$T/good.out"; then fail "(6) no CHECK line on the good box"; grep '^CHECK' "$T/good.out" >&2; else pass "(6) no CHECK line on the good box"; fi
[[ "$rc" == 0 ]] && pass "(6) exit 0 with no CHECK line" || fail "(6) exit 0 with no CHECK line (got $rc)"

has    "(7) port empty and tools off is OK" "$T/good.out" "OK     kiosk      the developer tools of the browser are off"

echo "== the lock rule and the desk tool port (operator ruling 2026-12-23) =="
# lock_case NAME TOOLS-VALUE PORT-LINE: the good box with one rules value and one settings file.
lock_case() {
  make_case "$T/$1" good
  printf '{\n  "DeveloperToolsAvailability": %s,\n  "PrintingEnabled": false\n}\n' "$2" > "$T/$1/policy/statecraft-kiosk.json"
  printf 'KIOSK_USER=statecraft-kiosk\n%s\n' "$3" > "$T/$1/kiosk.conf"
  PATH="$T/$1/bin:$PATH" APP_DIR="$T/$1/app" HOME_ROOT="$T/$1/home" KIOSK_USER=statecraft-kiosk \
    KIOSK_CONF="$T/$1/kiosk.conf" POLICY_DIRS="$T/$1/policy" sh "$SCRIPT" > "$T/$1.out" 2>&1
}
lock_case on_port 1 "KIOSK_DRIVE_PORT=9222"; rc=$?
has    "(7) port set and tools allowed is a notice" "$T/on_port.out" "INFO   kiosk      the desk tool port 9222 is set, so the developer tools of the browser are allowed"
[[ "$rc" == 0 ]] && pass "(7) a notice is not a fault (exit 0)" || fail "(7) a notice is not a fault (got $rc)"
lock_case on_none 1 "KIOSK_DRIVE_PORT="; rc=$?
has    "(7) port empty and tools allowed is a CHECK" "$T/on_none.out" "CHECK  kiosk      the developer tools of the browser are not off and no desk tool port is set"
[[ "$rc" == 1 ]] && pass "(7) the fault gives exit 1" || fail "(7) the fault gives exit 1 (got $rc)"
lock_case on_bad 1 "KIOSK_DRIVE_PORT=0.0.0.0:9222"; rc=$?
has    "(7) a port that is not valid counts as no port: CHECK" "$T/on_bad.out" "CHECK  kiosk      the developer tools of the browser are not off and no desk tool port is set"
lock_case on_low 0 "KIOSK_DRIVE_PORT=80"; rc=$?
has    "(7) a port below 1024 counts as no port, value 0 is not off: CHECK" "$T/on_low.out" "CHECK  kiosk      the developer tools of the browser are not off and no desk tool port is set"
lock_case off_port 2 "KIOSK_DRIVE_PORT=9222"; rc=$?
has    "(7) port set and tools still off: a notice to restart the screen" "$T/off_port.out" "INFO   kiosk      the desk tool port 9222 is set and the developer tools are still off"
[[ "$rc" == 0 ]] && pass "(7) that notice is not a fault (exit 0)" || fail "(7) that notice is not a fault (got $rc)"

echo
if [[ "$FAILS" -eq 0 ]]; then echo "ALL CHECK_BOX CASES PASSED"; exit 0; fi
echo "$FAILS CHECK_BOX CASE(S) FAILED" >&2
exit 1
