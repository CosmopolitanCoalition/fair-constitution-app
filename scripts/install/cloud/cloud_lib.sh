# cloud_lib.sh - the part that azure.sh, gcp.sh and aws.sh share (W-1040, W-1041, W-1042).
# A provider script sets PROVIDER, REGION, MACHINE_X86, MACHINE_ARM, ACCOUNT and COST_X86 / COST_ARM,
# defines the functions p_login, p_create, p_open, p_owner, p_status and p_remove, and calls cloud_main "$@".
#
# Each step goes through step (or make, which first looks whether the part is already there). A dry
# run prints every step with its exact command and calls no program of the provider.
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*' # Git for Windows: a name such as /dev/sdf is not a Windows path
CLOUD_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

NAME=box; HOST=""; ARCH=amd64; MACHINE=""; DATA_GB=128; OS_GB=32; KEY=""; OWNER_IP=""; EMAIL=""
REPO=https://github.com/CosmopolitanCoalition/fair-constitution-app.git; REF=main; MAP_BUILDER=no
DNS_MINUTES=30; READY_MINUTES=60; DRY=0; YES=0; FORCE=0; PROJECT=""; COMMAND=""; ADDRESS=""; N=0; STEPS_FILE=""; WORK=""
POLL="${CLOUD_POLL_SECONDS:-15}"

say() { printf '%s\n' "$*"; }
die() { printf '\n%s\n' "$*" >&2; exit 1; }
usage() {
  cat <<TEXT
$PROVIDER: make a Statecraft box at this provider, from nothing to the first start screen.

  bash scripts/install/cloud/$(basename "$0") create --host earth.example.org   make the box
  bash scripts/install/cloud/$(basename "$0") open   --host earth.example.org   let everybody in, after your account exists
  bash scripts/install/cloud/$(basename "$0") owner                             your own network address changed: let the new one in
  bash scripts/install/cloud/$(basename "$0") status                            show the parts of the box
  bash scripts/install/cloud/$(basename "$0") remove                            delete the box, its disk and its address

  --dry-run         print every step and its command; change nothing, sign in to nothing
  --yes             do not ask before create or remove
  --name NAME       the name of the box at the provider (default box)
  --region REGION   where it runs (default $REGION)
  --arch TYPE       amd64 or arm64 (default amd64)
  --machine TYPE    the machine type (default $MACHINE_X86, or $MACHINE_ARM for arm64)
  --data-gb N       the size of the data disk (default 128)
  --ssh-key FILE    your public SSH key (default: the one in ~/.ssh)
  --owner-ip IP     the address you work from (default: looked up)
  --email ADDRESS   where the certificate service writes to (default admin@ the domain)
  --ref BRANCH      the branch or tag of the code (default main)
  --map-builder     also start the part that builds map data from the public sources
  --dns-minutes N   how long to wait for the three address records (default 30)
  --force           open the box although it has no owner yet
  ${USAGE_MORE:-}
TEXT
}

parse_args() {
  COMMAND="${1:-}"; [ $# -eq 0 ] || shift
  case "$COMMAND" in create|open|owner|status|remove) ;; -h|--help|"") usage; exit 0 ;; *) usage >&2; die "Unknown command: $COMMAND" ;; esac
  while [ $# -gt 0 ]; do
    case "$1" in
      --dry-run) DRY=1 ;; --yes) YES=1 ;; --force) FORCE=1 ;; --map-builder) MAP_BUILDER=yes ;;
      -h|--help) usage; exit 0 ;;
      --name|--host|--region|--arch|--machine|--data-gb|--ssh-key|--owner-ip|--email|--ref|--dns-minutes|--project)
        [ $# -ge 2 ] || die "$1 needs a value."
        case "$1" in
          --name) NAME="$2" ;; --host) HOST="$2" ;; --region) REGION="$2" ;; --arch) ARCH="$2" ;; --machine) MACHINE="$2" ;;
          --data-gb) DATA_GB="$2" ;; --ssh-key) KEY="$2" ;; --owner-ip) OWNER_IP="$2" ;; --email) EMAIL="$2" ;; --ref) REF="$2" ;;
          --dns-minutes) DNS_MINUTES="$2" ;; --project) PROJECT="$2" ;;
        esac; shift ;;
      *) die "Unknown option: $1" ;;
    esac
    shift
  done
  [[ $NAME =~ ^[a-z][a-z0-9-]{0,38}[a-z0-9]$ ]] || die "--name takes small letters, digits and hyphens (2 to 40)."
  [[ $REGION =~ ^[a-z0-9-]{3,40}$ ]] || die "--region is not a region name."
  [[ $ARCH =~ ^(amd64|arm64)$ ]] || die "--arch is amd64 or arm64."
  [[ $MACHINE =~ ^[A-Za-z0-9._-]{0,40}$ ]] || die "--machine is not a machine type."
  [[ $DATA_GB =~ ^[0-9]{1,5}$ ]] && [ "$DATA_GB" -ge 64 ] || die "--data-gb is a number, 64 or more."
  [ "$DATA_GB" != "$OS_GB" ] || die "The data disk needs another size than the system disk ($OS_GB GB)."
  [[ $DNS_MINUTES =~ ^[0-9]{1,4}$ ]] || die "--dns-minutes is a number."
  [[ $REF =~ ^[A-Za-z0-9._/-]{1,100}$ ]] || die "--ref is not a branch or tag name."
  [[ $EMAIL =~ ^([A-Za-z0-9._+-]+@[A-Za-z0-9.-]+)?$ ]] || die "--email is not an email address."
  [[ $PROJECT =~ ^[a-z0-9:.-]{0,60}$ ]] || die "--project is not a project id."
  if [ -z "$MACHINE" ]; then if [ "$ARCH" = arm64 ]; then MACHINE="$MACHINE_ARM"; else MACHINE="$MACHINE_X86"; fi; fi
  case "$COMMAND" in create|open)
    HOST="${HOST#https://}"; HOST="${HOST%/}"
    [ -n "$HOST" ] || die "Name the address of the box, a name you own: --host earth.example.org"
    [[ $HOST =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || die "--host is a full name in small letters, such as earth.example.org (not a number address)." ;;
  esac
}

# show CMD...: the command as a person can paste it.
show() { local a out=""; for a in "$@"; do out="$out $(printf '%q' "$a")"; done; printf '     %s\n' "${out# }"; }
record() { [ "$DRY" = 1 ] || [ -z "$STEPS_FILE" ] || printf '%s\t%s\t%s\n' "$N" "$1" "$2" >> "$STEPS_FILE"; }
# step TEXT CMD...: one numbered step, with its time in the steps file.
step() {
  local text="$1" t rc; shift
  N=$((N + 1)); say "[$N] $text"; show "$@"
  [ "$DRY" = 0 ] || return 0
  t=$(date +%s); "$@" > "$WORK/out" 2> "$WORK/err"; rc=$?
  if [ "$rc" != 0 ]; then
    cat "$WORK/err" >&2
    die "Step $N did not work. Nothing more was done. Run the same command again to go on, or remove to delete what was made."
  fi
  t=$(( $(date +%s) - t )); say "     done in $t seconds"; record "$t" "$text"
}
# make TEXT LOOK CMD...: a step that makes a part. LOOK is a function (one word) that succeeds when the part is there.
make() {
  local text="$1" look="$2"; shift 2
  if [ "$DRY" = 0 ] && "$look" >/dev/null 2>&1; then N=$((N + 1)); say "[$N] $text"; say "     already there"; return 0; fi
  step "$text" "$@"
}
# gone TEXT LOOK CMD...: a step that deletes a part, when it is there. "not there" is said only when
# the provider says so: a look that failed for another reason stops the run, because a part that is
# still there still costs money.
gone() {
  local text="$1" look="$2"; shift 2
  if [ "$DRY" = 0 ] && ! "$look" >/dev/null 2> "$WORK/look"; then
    look_ok; N=$((N + 1)); say "[$N] $text"; say "     not there"; return 0
  fi
  step "$text" "$@"
}
LOOK_FAILED=0
look_ok() {
  [ "$DRY" = 0 ] || return 0
  [ "$LOOK_FAILED" = 0 ] && { [ ! -s "$WORK/look" ] || grep -Eqi 'not ?found|could not be found|does not exist' "$WORK/look"; } && return 0
  cat "$WORK/look" >&2; die "The provider did not say whether a part is there. Nothing more was deleted. Run remove again; look at the account when it stays like this."
}
# value VAR PLACEHOLDER CMD...: reads one value of the provider. A dry run shows the placeholder.
value() {
  local var="$1" hold="$2" got; shift 2
  if [ "$DRY" = 1 ]; then printf -v "$var" '%s' "$hold"; return 0; fi
  if ! got="$("$@" 2> "$WORK/value")"; then got=""; [ "${LIST_READS:-0}" = 0 ] || { LOOK_FAILED=1; cp "$WORK/value" "$WORK/look"; }; fi
  got="$(printf '%s\n' "$got" | tr -d '\r' | head -n 1)"
  [ "$got" != None ] || got=""
  printf -v "$var" '%s' "$got"
}

need_program() {
  [ "$DRY" = 1 ] || command -v "$1" >/dev/null 2>&1 || die "The program $1 of the provider is not installed. How to install it: $2"
}
find_key() {
  local f
  if [ -z "$KEY" ]; then for f in "$HOME/.ssh/id_ed25519.pub" "$HOME/.ssh/id_rsa.pub"; do [ ! -f "$f" ] || { KEY="$f"; break; }; done; fi
  if [ -z "$KEY" ] && [ "$DRY" = 1 ]; then KEY="$HOME/.ssh/id_ed25519.pub"; return 0; fi
  [ -n "$KEY" ] && [ -f "$KEY" ] || die "No public SSH key was found. Make one with: ssh-keygen -t ed25519   or name one with --ssh-key FILE"
  grep -Eq '^(ssh-(ed25519|rsa)|ecdsa-sha2-[a-z0-9]+) ' "$KEY" || die "$KEY is not a public SSH key. Name the file that ends with .pub"
}
find_owner_ip() {
  if [ -z "$OWNER_IP" ]; then
    if [ "$DRY" = 1 ]; then OWNER_IP=YOUR-ADDRESS; return 0; fi
    OWNER_IP="$(curl -fsS -4 --max-time 15 https://checkip.amazonaws.com 2>/dev/null | tr -d '[:space:]')"
  fi
  [[ $OWNER_IP =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "Your own network address could not be read. Give it with --owner-ip"
}
# A file name the provider program can open (a Windows program needs a Windows path).
native() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

# render FILE: the first-boot file with the settings of this box.
render() {
  awk -v host="$HOST" -v address="$ADDRESS" -v account="$ACCOUNT" -v data="$DATA_GB" -v email="$EMAIL" -v repo="$REPO" -v ref="$REF" -v map="$MAP_BUILDER" '
    { sub(/\r$/, "") }
    /^# --- settings/ { inside = 1 } /^# --- end of settings/ { inside = 0 }
    inside && /^HOST=/ { $0 = "HOST=" host } inside && /^ADDRESS=/ { $0 = "ADDRESS=" address }
    inside && /^ACCOUNT=/ { $0 = "ACCOUNT=" account } inside && /^DATA_GB=/ { $0 = "DATA_GB=" data }
    inside && /^EMAIL=/ { $0 = "EMAIL=" email } inside && /^REPO=/ { $0 = "REPO=" repo }
    inside && /^REF=/ { $0 = "REF=" ref } inside && /^MAP_BUILDER=/ { $0 = "MAP_BUILDER=" map }
    { print }' "$CLOUD_DIR/first-boot.sh" > "$1"
}
prepare_first_boot() {
  N=$((N + 1)); say "[$N] Fill in the first-boot file (no password and no key is in it)"
  FIRST_BOOT="$(native "$WORK/first-boot.sh")"
  if [ "$DRY" = 1 ]; then FIRST_BOOT=first-boot.sh; say "     $CLOUD_DIR/first-boot.sh with HOST=$HOST ADDRESS=$ADDRESS DATA_GB=$DATA_GB"; return 0; fi
  render "$WORK/first-boot.sh"
  [ "$(wc -c < "$WORK/first-boot.sh")" -lt 16384 ] || die "The first-boot file is larger than a provider takes (16 KB)."
}

resolved() { nslookup "$1" 1.1.1.1 2>/dev/null | tr -d '\r' | awk '/^Name:/ { seen = 1 } seen && /^Address/ { print $NF }' | grep -Fxq "$ADDRESS"; }
wait_for_names() {
  local names="$HOST auth.$HOST rtc.$HOST" n left waited=0 t
  N=$((N + 1)); say "[$N] Point three names at the box. Make these records where your domain is managed:"
  for n in $names; do say "     $n   A   $ADDRESS"; done
  if [ "$DRY" = 1 ]; then say "     then wait at most $DNS_MINUTES minutes until they answer (the machine is made after this, so waiting costs almost nothing)"; return 0; fi
  t=$(date +%s)
  while :; do
    left=""; for n in $names; do resolved "$n" || left="$left $n"; done
    [ -n "$left" ] || { say "     all three names answer"; break; }
    [ "$waited" -lt $(( DNS_MINUTES * 60 )) ] || { say "     not yet:$left. The install goes on. The certificate comes by itself after the records answer."; break; }
    [ $(( waited % 60 )) -ge "$POLL" ] || say "     waiting for:$left ($(( waited / 60 )) of $DNS_MINUTES minutes)"
    sleep "$POLL"; waited=$((waited + POLL))
  done
  record "$(( $(date +%s) - t ))" "Three names point at the box"
}
wait_for_screen() {
  local t code=""
  N=$((N + 1)); say "[$N] Wait until the first start screen answers (20 to 40 minutes: the machine installs and builds everything)"
  show curl -s -o /dev/null -w '%{http_code}' "https://$HOST/first-start"
  [ "$DRY" = 0 ] || return 0
  t=$(date +%s)
  while [ $(( $(date +%s) - t )) -lt $(( READY_MINUTES * 60 )) ]; do
    code="$(curl -s -o /dev/null --max-time 20 -w '%{http_code}' "https://$HOST/first-start" || true)"
    [ "$code" != 200 ] || break
    say "     not yet, $(( ($(date +%s) - t) / 60 )) minutes"; sleep $(( POLL * 4 ))
  done
  [ "$code" = 200 ] || die "The screen does not answer yet. See what the machine does:
  ssh $ACCOUNT@$ADDRESS sudo journalctl -u statecraft-first-boot -n 40
The machine keeps working. It costs money until you remove it."
  t=$(( $(date +%s) - t )); say "     done in $t seconds"; record "$t" "The first start screen answers"
}
confirm() {
  local ans=""
  [ "$DRY" = 0 ] && [ "$YES" = 0 ] || return 0
  printf '%s\nType the name of the box (%s) to go on: ' "$1" "$NAME"
  read -r ans || true
  [ "$ans" = "$NAME" ] || die "Stopped. Nothing was changed."
}
show_cost() {
  local cost="$COST_X86" default="$MACHINE_X86"
  [ "$ARCH" = amd64 ] || { cost="$COST_ARM"; default="$MACHINE_ARM"; }
  if [ "$MACHINE" = "$default" ] && [ "$DATA_GB" = 128 ] && [ "$REGION" = "$COST_REGION" ]; then
    say "Cost: about US\$$cost a month when it runs all the time (list price, read $COST_DATE; the parts are in docs/guides/install/cloud.md)."
  else
    say "Cost: you chose another size or region than the default. Read the price at $PRICE_PAGE"
  fi
  say "It costs money from the first step until you remove it."
}

cloud_main() {
  parse_args "$@"
  WORK="$(mktemp -d)"; trap 'rm -rf "$WORK"' EXIT
  [ "$DRY" = 0 ] || say "DRY RUN. Nothing is changed and nobody signs in."
  case "$COMMAND" in
    create)
      say "$PROVIDER: a Statecraft box for https://$HOST ($MACHINE, $DATA_GB GB of data, $REGION)"; show_cost
      find_key; p_login; confirm "This makes a machine that costs money in your account."
      find_owner_ip
      STEPS_FILE="${CLOUD_STEPS_FILE:-$PWD/statecraft-cloud-$NAME-steps.tsv}"
      p_create
      say ""; say "Open https://$HOST/first-start and make your account. Only your own network address ($OWNER_IP) gets in until you do this:"
      say "  bash $0 open --host $HOST --name $NAME --region $REGION${PROJECT:+ --project $PROJECT}"
      say "The steps on the machine and their times:  ssh $ACCOUNT@$ADDRESS cat /var/lib/statecraft-cloud/steps.tsv"
      [ "$DRY" = 1 ] || say "The steps here and their times:  $STEPS_FILE" ;;
    open)
      p_login
      if [ "$DRY" = 0 ] && [ "$FORCE" = 0 ]; then
        curl -fsS --max-time 20 "https://$HOST/first-start/start-point/state" 2>/dev/null | grep -Eq '"owner_exists" *: *true' \
          || die "The box has no owner yet, or it does not answer. The first person who opens a box with no owner becomes its owner, so make your account first: https://$HOST/first-start"
      fi
      p_open; [ "$DRY" = 1 ] || say "Everybody can reach https://$HOST now." ;;
    owner) p_login; find_owner_ip; p_owner; [ "$DRY" = 1 ] || say "The address $OWNER_IP gets in now." ;;
    status) p_login; p_status ;;
    remove)
      p_login; confirm "This deletes the box $NAME, its disk with all its data, and its address. It cannot be undone."
      p_remove; [ "$DRY" = 1 ] || say "The box $NAME is removed. The three address records of your domain can go too." ;;
  esac
  [ "$DRY" = 0 ] || say "DRY RUN. $N steps shown. Nothing was changed."
}
