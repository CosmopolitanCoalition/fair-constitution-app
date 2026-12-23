#!/usr/bin/env bash
# test_cloud_box.sh - the cloud templates for Azure, Google Cloud and AWS (W-1040, W-1041, W-1042).
# The real scripts run against stand-ins for the provider programs, which keep what was made in a
# folder. No account, no network and no machine is used.
#   A  a dry run prints every step and calls no program, for each provider and each command
#   B  create makes every part in order, records the time of each step, and a second run makes nothing twice
#   C  nothing but the certificate check and the calls is open to everybody before "open"
#   D  open needs an owner on the box; owner moves the rules to a new address
#   E  remove deletes every part that was made; a read that fails stops it; a foreign part is kept
#   F  the first-boot file: settings, size, no secret; its steps, its marks, its disk rule
#   G  deploy.sh on a fresh clone makes the chat config files; --tls-internal
# Run:  bash tests/deploy/test_cloud_box.sh
set -uo pipefail
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
C="$ROOT_DIR/scripts/install/cloud"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
FAILS=0
ok() { if [ "$2" = 0 ]; then echo "  PASS: $1"; else echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); fi; }
has() { grep -Fq -- "$3" "$2"; ok "$1" $?; }
hasnt() { ! grep -Fq -- "$3" "$2"; ok "$1" $?; }
BIN="$T/bin"; mkdir -p "$BIN" "$T/home/.ssh"
echo "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestKeyOnly test@example.org" > "$T/home/.ssh/id_ed25519.pub"
stub() { cat > "$BIN/$1"; chmod +x "$BIN/$1"; }

# One stand-in for the three provider programs. $MADE holds one file for each part.
stub provider <<'S'
#!/bin/bash
prog="$(basename "$0")"; all="$*"; echo "$prog $all" >> "$CALLS"
opt() { local n="$1" p=""; shift; for a in "$@"; do [ "$p" = "$n" ] && { echo "$a"; return; }; p="$a"; done; }
if [ -n "${FAIL_ON:-}" ] && [[ "$all" == *"$FAIL_ON"* ]]; then echo "AuthorizationFailed: you have no right to do that" >&2; exit 1; fi
missing() { echo "ERROR: The resource was not found" >&2; exit 3; }
case "$prog" in
az)
  name="$(opt --name "$@")"; kind="${all%% --*}"; verb="${kind##* }"; kind="${kind% *}"; f="$MADE/${kind// /-}.$name"
  case "$verb" in
    create) if [ "$kind" = group ]; then opt --tags "$@" > "$f"; else : > "$f"; fi
            [ -z "$(opt --custom-data "$@")" ] || cp "$(opt --custom-data "$@")" "$MADE/../booted" ;;
    show) if [ "$kind" = account ]; then exit 0; fi; [ -f "$f" ] || missing
          case "$all" in *ipAddress*) echo 203.0.113.50 ;; *statecraft-box*) sed 's/^statecraft-box=//' "$f" ;; esac ;;
    delete) rm -f "$MADE"/* ;; esac ;;
gcloud)
  case "$all" in "auth list"*) echo me@example.org; exit ;; "services enable"*) exit ;; esac
  f="$MADE/$2.$4"
  case "$3" in
    create) : > "$f"
      if [ "$2" = instances ]; then : > "$MADE/disks.$4-data"; m="$(opt --metadata-from-file "$@")"; m="${m#startup-script=}"; cp "${m%%,ssh-keys=*}" "$MADE/../booted"; cp "${m##*ssh-keys=}" "$MADE/../keys"; fi ;;
    describe) [ -f "$f" ] || missing; case "$all" in *"value(address)"*) echo 203.0.113.50 ;; *"value(labels"*) echo "${FOREIGN:-box}" ;; esac ;;
    delete) [ -f "$f" ] || missing; rm -f "$f" ;; esac ;;
aws)
  tagged="$(printf '%s' "$all" | sed -n 's/.*ResourceType=\([a-z-]*\),Tags=\[{Key=statecraft-box,Value=[a-z-]*},{Key=Name,Value=\([a-z-]*\)}\].*/\1.\2/p')"
  first() { local x; x="$(ls "$MADE" | grep "$1" | head -n 1)"; if [ -n "$x" ]; then echo "$2"; else echo None; fi; }
  case "$2" in
    get-parameter) echo ami-0abc123 ;; describe-vpcs) echo vpc-1 ;; describe-images) echo /dev/xvda ;;
    describe-security-groups) first '^security-group\.' sg-1 ;;
    describe-security-group-rules) n="$(printf '%s' "$all" | sed -n 's/.*tag:Name,Values=\([a-z-]*\).*/\1/p')"; if [ -f "$MADE/security-group-rule.$n" ]; then echo "sgr-$n"; else echo None; fi ;;
    describe-addresses) case "$all" in *AllocationId*) first '^elastic-ip' eip-1 ;; *) first '^elastic-ip' 203.0.113.50 ;; esac ;;
    describe-instances) first '^instance' i-1 ;; describe-volumes) [ ! -f "$MADE/volume" ] || printf 'vol-1\n' ;;
    describe-key-pairs) first '^key-pair' key-1 ;;
    run-instances) : > "$MADE/instance.x"; : > "$MADE/volume"; u="$(opt --user-data "$@")"; cp "${u#file://}" "$MADE/../booted" ;;
    authorize-security-group-ingress|create-security-group|allocate-address|import-key-pair) : > "$MADE/$tagged" ;;
    revoke-security-group-ingress) r="$(opt --security-group-rule-ids "$@")"; rm -f "$MADE/security-group-rule.${r#sgr-}" ;;
    terminate-instances) rm -f "$MADE"/instance.* ;; delete-volume) rm -f "$MADE/volume" ;; release-address) rm -f "$MADE"/elastic-ip.* ;;
    delete-security-group) rm -f "$MADE"/security-group* ;; delete-key-pair) rm -f "$MADE"/key-pair.* ;; esac ;;
esac
exit 0
S
for p in az gcloud aws; do cp "$BIN/provider" "$BIN/$p"; done
stub nslookup <<'S'
#!/bin/bash
printf 'Server: x\nAddress: 1.1.1.1#53\n\nName: %s\nAddress: 203.0.113.50\n' "$1"
S
stub curl <<'S'
#!/bin/bash
echo "curl $*" >> "$CALLS"
case "$*" in *checkip*) echo 203.0.113.9 ;; *start-point/state*) echo "{\"owner_exists\":${OWNER:-false}}" ;; *) printf 200 ;; esac
S
stub sleep <<< $'#!/bin/bash\nexit 0'

export MADE CALLS
run() { # run PROVIDER COMMAND ARGS...: rc in RC, output in $OUT
  local s="$1"; shift; OUT="$T/out"; ( cd "$T" && HOME="$T/home" PATH="$BIN:$PATH" CLOUD_STEPS_FILE="$T/steps.tsv" bash "$C/$s.sh" "$@" ) > "$OUT" 2>&1 < /dev/null; RC=$?; }
fresh() { rm -rf "$T/made" "$T/booted" "$T/steps.tsv"; mkdir -p "$T/made"; MADE="$T/made"; CALLS="$T/calls"; : > "$CALLS"; }
H="--host earth.example.org --project demo-project"

for p in azure gcp aws; do
  echo "== $p =="
  fresh
  for c in create open owner status remove; do
    # shellcheck disable=SC2086
    run "$p" "$c" $H --dry-run; [ "$RC" = 0 ] && grep -q '^\[1\]' "$OUT" && grep -Eq '^DRY RUN\. [0-9]+ steps shown' "$OUT"; ok "A dry run of $c prints its steps" $?
  done
  [ ! -s "$CALLS" ] && [ -z "$(ls "$MADE")" ] && [ ! -f "$T/steps.tsv" ]; ok "A a dry run calls no program and writes nothing" $?
  run "$p" create --project demo-project; [ "$RC" != 0 ]; ok "A create with no name is refused" $?
  run "$p" create --host 203.0.113.1 --project demo-project; [ "$RC" != 0 ] && [ ! -s "$CALLS" ]; ok "A a number address is refused before any call" $?
  # shellcheck disable=SC2086
  run "$p" create $H; [ "$RC" != 0 ] && [ -z "$(ls "$MADE")" ]; ok "B create with no typed name of the box makes nothing" $?

  : > "$CALLS"
  # shellcheck disable=SC2086
  run "$p" create $H --yes; ok "B create ends well" "$RC"
  [ -s "$T/booted" ] && grep -qx 'HOST=earth.example.org' "$T/booted" && grep -qx 'ADDRESS=203.0.113.50' "$T/booted" && grep -qx 'DATA_GB=128' "$T/booted"; ok "B the machine gets the shared first-boot file with its settings" $?
  diff <(sed '/^# --- settings/,/^# --- end of settings/d' "$C/first-boot.sh") <(sed '/^# --- settings/,/^# --- end of settings/d' "$T/booted") >/dev/null; ok "B the rest of the file is the same for every provider" $?
  has "B the time of the machine step is recorded" "$T/steps.tsv" "Make the machine with its data disk"
  has "B the time to the first start screen is recorded" "$T/steps.tsv" "The first start screen answers"
  for r in earth auth.earth rtc.earth; do has "B the record $r is named" "$OUT" "$r.example.org   A   203.0.113.50"; done
  # C: every line that opens something to everybody names only 80, 7881 and 7882
  open_lines="$(grep -E "0\.0\.0\.0/0|source-address-prefixes \*" "$CALLS")"
  [ -n "$open_lines" ] && ! grep -Eq '(tcp:|=|[[:space:]])(443|22|8448|5432|8080)([,[:space:]]|$)' <<< "$open_lines"; ok "C pages and SSH are closed to everybody before open" $?
  grep -q '203.0.113.9/32' "$CALLS"; ok "C the owner's own address is let in" $?
  before="$(ls "$MADE" | sort)"; : > "$CALLS"
  # shellcheck disable=SC2086
  run "$p" create $H --yes; [ "$RC" = 0 ] && [ "$before" = "$(ls "$MADE" | sort)" ]; ok "B a second create goes on with the same parts" $?
  ! grep -Eq ' (create|run-instances|allocate-address|create-security-group|import-key-pair) ' "$CALLS"; ok "B a second create makes nothing twice" $?

  # shellcheck disable=SC2086
  run "$p" open $H; [ "$RC" != 0 ] && [ "$before" = "$(ls "$MADE" | sort)" ]; ok "D open is refused while the box has no owner" $?
  # shellcheck disable=SC2086
  OWNER=true run "$p" open $H; [ "$RC" = 0 ] && [ "$before" != "$(ls "$MADE" | sort)" ]; ok "D open lets everybody in when the owner exists" $?
  # shellcheck disable=SC2086
  : > "$CALLS"; run "$p" owner $H --owner-ip 198.51.100.7; [ "$RC" = 0 ] && grep -q '198.51.100.7/32' "$CALLS"; ok "D owner moves the rules to the new address" $?
  # shellcheck disable=SC2086
  run "$p" status $H; ok "D status answers" "$RC"

  held="$(ls "$MADE")"
  # shellcheck disable=SC2086
  run "$p" remove $H; [ "$RC" != 0 ] && [ "$held" = "$(ls "$MADE")" ]; ok "E remove with no typed name deletes nothing" $?
  case "$p" in azure) F='group show' ;; gcp) F='instances describe' ;; aws) F=describe-instances ;; esac
  # shellcheck disable=SC2086
  FAIL_ON="$F" run "$p" remove $H --yes; [ "$RC" != 0 ] && [ "$held" = "$(ls "$MADE")" ] && ! grep -q 'is removed' "$OUT"; ok "E a provider that does not answer is never read as removed" $?
  # shellcheck disable=SC2086
  run "$p" remove $H --yes; [ "$RC" = 0 ] && [ -z "$(ls "$MADE")" ]; ok "E remove leaves no part behind" $?
  # shellcheck disable=SC2086
  run "$p" remove $H --yes; ok "E a second remove finds nothing and ends well" "$RC"
done
fresh; echo "statecraft-box=somebody" > "$MADE/group.statecraft-box"; run azure remove --yes; [ "$RC" != 0 ] && [ -f "$MADE/group.statecraft-box" ]; ok "E a group of somebody else is kept" $?
fresh; : > "$MADE/instances.statecraft-box"; FOREIGN=other run gcp remove --project demo-project --yes; [ "$RC" != 0 ] && [ -f "$MADE/instances.statecraft-box" ]; ok "E a machine of somebody else is kept" $?

echo "== first boot =="
FB="$C/first-boot.sh"
[ "$(wc -c < "$FB")" -lt 15000 ]; ok "F the file fits the smallest limit of the providers (16 KB)" $?
[ "$(head -n 1 "$FB")" = '#!/bin/bash' ] && ! grep -q $'\r' "$FB"; ok "F the machine can run the file" $?
! grep -Eiq '(password|token|secret|api_key)=' "$FB"; ok "F no password, token or key is in the file" $?

B="$T/box"; SB="$T/sbin"; mkdir -p "$SB"
BIN="$SB"
for x in systemctl udevadm mount apt-get usermod useradd install-nothing; do stub "$x" <<< "#!/bin/bash
echo \"$x \$*\" >> \"\$CALLS\"
exit 0"; done
stub mkfs.ext4 <<< $'#!/bin/bash\necho "mkfs.ext4 $*" >> "$CALLS"'
stub mountpoint <<< $'#!/bin/bash\nexit 1'
stub nproc <<< $'#!/bin/bash\necho 4'
stub id <<< $'#!/bin/bash\nexit 0'
stub runuser <<< $'#!/bin/bash\nshift 3; exec "$@"'
stub blkid <<'S'
#!/bin/bash
case "$1" in -L) [ -n "${KEPT:-}" ] ;; -p) [ "$2" = /dev/usedfs ] ;; esac
S
stub lsblk <<'S'
#!/bin/bash
case "$*" in
  "-bdnro NAME,SIZE,TYPE") cat "$DISKS" ;;
  "-nro NAME /dev/parted") printf 'parted\nparted1\n' ;;
  "-nro NAME "*) echo one ;;
esac
S
stub git <<'S'
#!/bin/bash
echo "git $*" >> "$CALLS"; : > docker-compose.yml
printf '#!/bin/bash\necho "deploy.sh $*" >> "$CALLS"; [ -z "${DEPLOY_FAILS:-}" ]\n' > deploy.sh
printf '#!/bin/bash\necho "get-started.sh $*" >> "$CALLS"\n' > get-started.sh
S
stub curl <<< $'#!/bin/bash\nprintf 200'
stub sleep <<< $'#!/bin/bash\nexit 0'
stub install <<'S'
#!/bin/bash
if [ "$1" = -d ]; then mkdir -p "${@: -1}"; else cp "$3" "$4"; fi
S
GB128=137438953472
boot() { # boot SED...: the file with settings, run as the service runs it
  sed -e 's/^HOST=$/HOST=earth.example.org/' -e 's/^ADDRESS=$/ADDRESS=203.0.113.50/' -e 's/^DATA_GB=0$/DATA_GB=128/' "$@" "$FB" > "$T/fb.sh"
  OUT="$T/out"; CLOUD_ROOT="$B" CLOUD_POLL_SECONDS=0 PATH="$SB:$PATH" bash "$T/fb.sh" run > "$OUT" 2>&1; RC=$?; }
new_box() { rm -rf "$B"; mkdir -p "$B/etc/default"; CALLS="$T/calls"; : > "$CALLS"; export DISKS="$T/disks"; printf 'sda 34359738368 disk\nsdb %s disk\n' "$GB128" > "$DISKS"; }
S="$B/var/lib/statecraft-cloud"

new_box; CLOUD_ROOT="$B" PATH="$SB:$PATH" bash "$FB" > "$T/out" 2>&1; ok "F the provider's start ends at once" $?
[ -f "$B/opt/statecraft-cloud/first-boot.sh" ] && grep -q 'start --no-block statecraft-first-boot.service' "$CALLS" && [ ! -f "$S/done" ]; ok "F the work goes to a service that outlives a restart" $?
new_box; boot; ok "F a first start goes to its end" "$RC"
[ "$(cut -f1 "$S/steps.tsv" | tr '\n' ' ')" = "check disk packages code start sizes answer total " ]; ok "F the time of each step is recorded" $?
grep -q 'mkfs.ext4 -q -L statecraft-data /dev/sdb' "$CALLS" && [ "$(grep -c '^mkfs' "$CALLS")" = 1 ]; ok "F only the ordered disk is prepared" $?
has "F Docker keeps its data on the data disk" "$B/etc/fstab" "/srv/statecraft/docker /var/lib/docker none bind"
has "F Docker waits for the data disk" "$B/etc/systemd/system/docker.service.d/statecraft-disk.conf" "RequiresMountsFor=/srv/statecraft"
has "F deploy.sh gets the public address" "$CALLS" "deploy.sh --public-url https://earth.example.org --media-ip 203.0.113.50"
[ "$(grep -n '^deploy.sh' "$CALLS" | cut -d: -f1)" -lt "$(grep -n 'get-started.sh --rederive --no-pull' "$CALLS" | cut -d: -f1)" ]; ok "F the sizes are set after the parts start" $?
[ ! -e "$B/etc/sudoers.d/statecraft-first-boot" ]; ok "F the open sudo right leaves with the script" $?
: > "$CALLS"; boot; [ "$RC" = 0 ] && [ ! -s "$CALLS" ]; ok "F a finished box does nothing at the next start" $?
new_box; DEPLOY_FAILS=1 boot; [ "$RC" = 1 ] && [ ! -f "$S/start.done" ] && [ -f "$S/code.done" ]; ok "F a failed build stops with its step open" $?
[ ! -e "$B/etc/sudoers.d/statecraft-first-boot" ]; ok "F the open sudo right leaves after a failure too" $?
: > "$CALLS"; boot; [ "$RC" = 0 ] && ! grep -Eq '^(mkfs|git|apt-get)' "$CALLS"; ok "F the next start goes on after the last finished step" $?
new_box; KEPT=1 boot; [ "$RC" = 0 ] && ! grep -q '^mkfs' "$CALLS"; ok "F a disk with Statecraft data is never formatted" $?
new_box; printf 'usedfs %s disk\nparted %s disk\n' "$GB128" "$GB128" > "$DISKS"; boot; [ "$RC" = 1 ] && ! grep -q '^mkfs' "$CALLS"; ok "F a disk with a file system or partitions is never formatted" $?
new_box; printf 'sdb %s disk\nsdc %s disk\n' "$GB128" "$GB128" > "$DISKS"; boot; [ "$RC" = 1 ] && ! grep -q '^mkfs' "$CALLS"; ok "F two equal empty disks stop the run" $?
new_box; boot -e 's/^HOST=.*/HOST=box/'; [ "$RC" = 1 ] && [ ! -s "$CALLS" ]; ok "F a name that is not a name stops the run" $?

echo "== deploy.sh on a fresh clone =="
W="$T/ws"; mkdir -p "$W/scripts/ops" "$W/docker/matrix/mas"
cp "$ROOT_DIR/deploy.sh" "$W/"; printf 'APP_KEY=x\nDB_PASSWORD=\n' > "$W/.env.example"
mkdir -p "$W/docker/matrix/mas/config.yaml"
printf 'import os\nprint("seeded", os.path.exists(".env"), os.path.exists("docker/matrix/mas/config.yaml"))\n' > "$W/scripts/ops/seed_node_config.py"
stub docker <<< $'#!/bin/bash\necho "docker $*" >> "$CALLS"\ncase "$*" in *"up -d"*) exit 7 ;; esac\nexit 0'
: > "$T/calls"
( cd "$W" && CALLS="$T/calls" PATH="$SB:$PATH" bash deploy.sh --public-url https://earth.example.org --media-ip 203.0.113.50 --tls-internal ) > "$T/out" 2>&1
has "G the chat config files are made before the first part starts" "$T/out" "seeded True False"
has "G --tls-internal: the box signs its own certificates" "$W/.env" "EDGE_TLS_MODE=local_certs"
( cd "$W" && CALLS="$T/calls" PATH="$SB:$PATH" bash deploy.sh --public-url https://earth.example.org --media-ip 203.0.113.50 ) > "$T/out" 2>&1
grep -qx 'EDGE_TLS_MODE=' "$W/.env"; ok "G a later run without it goes to real certificates" $?
has "G the edge reads the setting" "$ROOT_DIR/docker/caddy/Caddyfile" '{$EDGE_TLS_MODE}'
! grep -Eq '^:8448|^[[:space:]]*tls [^{]*@|tls \{\$ACME' "$ROOT_DIR/docker/caddy/Caddyfile"; ok "G port 8448 of the edge names its host and no part sets its own account (Caddy refuses that beside local_certs)" $?
has "G the edge container gets the setting" "$ROOT_DIR/docker-compose.public.yml" 'EDGE_TLS_MODE: ${EDGE_TLS_MODE:-}'

echo; if [ "$FAILS" = 0 ]; then echo "ALL CLOUD BOX CASES PASSED"; else echo "$FAILS CASES FAILED" >&2; exit 1; fi
