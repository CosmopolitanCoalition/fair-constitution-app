# cloud_lib.sh - the part that azure.sh, gcp.sh and aws.sh share (W-1040, W-1041, W-1042).
# A provider script sets PROVIDER, REGION, MACHINE_X86, MACHINE_ARM, ACCOUNT and COST_X86 / COST_ARM,
# defines the functions p_login, p_create, p_open, p_owner, p_status and p_remove, and calls cloud_main "$@".
#
# Each step goes through step (or make, which first looks whether the part is already there). A dry
# run prints every step with its exact command and calls no program of the provider.
set -uo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*' # Git for Windows: a name such as /dev/sdf is not a Windows path
CLOUD_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# The words of these scripts (scripts/install/setup_text*.env), in the language CGA_SETUP_LANG.
SETUP_TXT_DIR="$CLOUD_DIR/.."; SETUP_TXT_ENV="$CLOUD_DIR/../../../.env"
# shellcheck source=scripts/install/setup_txt.sh
. "$CLOUD_DIR/../setup_txt.sh"

NAME=box; HOST=""; ARCH=amd64; MACHINE=""; DATA_GB=128; OS_GB=32; KEY=""; OWNER_IP=""; EMAIL=""
REPO=https://github.com/CosmopolitanCoalition/fair-constitution-app.git; REF=main; MAP_BUILDER=no
DNS_MINUTES=30; READY_MINUTES=60; DRY=0; YES=0; FORCE=0; PROJECT=""; COMMAND=""; ADDRESS=""; N=0; STEPS_FILE=""; WORK=""
POLL="${CLOUD_POLL_SECONDS:-15}"

say() { printf '%s\n' "$*"; }
die() { printf '\n%s\n' "$*" >&2; exit 1; }
# The help of a script. The name of an option and an example of a command are not translated; what
# they do is. A provider script with an option of its own defines usage_more.
opt() { printf '  %-18s%s\n' "$1" "$2"; }
usage() {
  local self; self="$(basename "$0")"
  example() { printf '  bash scripts/install/cloud/%s %-34s%s\n' "$self" "$1" "$2"; }
  say "$(txt S0_1_cloud_usage_head "{PROVIDER}: make a Statecraft box at this provider, from nothing to the first start screen." '{PROVIDER}' "$PROVIDER")"
  say ""
  example "create --host earth.example.org" "$(txt S0_1_cloud_usage_create "make the box")"
  example "open   --host earth.example.org" "$(txt S0_1_cloud_usage_open "let everybody in, after your account exists")"
  example "owner" "$(txt S0_1_cloud_usage_owner "your own network address changed: let the new one in")"
  example "status" "$(txt S0_1_cloud_usage_status "show the parts of the box")"
  example "remove" "$(txt S0_1_cloud_usage_remove "delete the box, its disk and its address")"
  say ""
  opt "--dry-run" "$(txt S0_1_cloud_usage_dry_run "print every step and its command; change nothing, sign in to nothing")"
  opt "--yes" "$(txt S0_1_cloud_usage_yes "do not ask before create or remove")"
  opt "--name NAME" "$(txt S0_1_cloud_usage_name "the name of the box at the provider (default box)")"
  opt "--region REGION" "$(txt S0_1_cloud_usage_region "where it runs (default {REGION})" '{REGION}' "$REGION")"
  opt "--arch TYPE" "$(txt S0_1_cloud_usage_arch "amd64 or arm64 (default amd64)")"
  opt "--machine TYPE" "$(txt S0_1_cloud_usage_machine "the machine type (default {MACHINE_X86}, or {MACHINE_ARM} for arm64)" '{MACHINE_X86}' "$MACHINE_X86" '{MACHINE_ARM}' "$MACHINE_ARM")"
  opt "--data-gb N" "$(txt S0_1_cloud_usage_data_gb "the size of the data disk (default 128)")"
  opt "--ssh-key FILE" "$(txt S0_1_cloud_usage_ssh_key "your public SSH key (default: the one in ~/.ssh)")"
  opt "--owner-ip IP" "$(txt S0_1_cloud_usage_owner_ip "the address you work from (default: looked up)")"
  opt "--email ADDRESS" "$(txt S0_1_cloud_usage_email "where the certificate service writes to (default admin@ the domain)")"
  opt "--ref BRANCH" "$(txt S0_1_cloud_usage_ref "the branch or tag of the code (default main)")"
  opt "--map-builder" "$(txt S0_1_cloud_usage_map_builder "also start the part that builds map data from the public sources")"
  opt "--dns-minutes N" "$(txt S0_1_cloud_usage_dns_minutes "how long to wait for the three address records (default 30)")"
  opt "--force" "$(txt S0_1_cloud_usage_force "open the box although it has no owner yet")"
  if declare -F usage_more >/dev/null; then usage_more; else say "  "; fi
}

parse_args() {
  COMMAND="${1:-}"; [ $# -eq 0 ] || shift
  case "$COMMAND" in create|open|owner|status|remove) ;; -h|--help|"") usage; exit 0 ;; *) usage >&2; die "$(txt S0_1_cloud_unknown_command "Unknown command: {COMMAND}" '{COMMAND}' "$COMMAND")" ;; esac
  while [ $# -gt 0 ]; do
    case "$1" in
      --dry-run) DRY=1 ;; --yes) YES=1 ;; --force) FORCE=1 ;; --map-builder) MAP_BUILDER=yes ;;
      -h|--help) usage; exit 0 ;;
      --name|--host|--region|--arch|--machine|--data-gb|--ssh-key|--owner-ip|--email|--ref|--dns-minutes|--project)
        [ $# -ge 2 ] || die "$(txt S0_1_cloud_needs_value "{NAME} needs a value." '{NAME}' "$1")"
        case "$1" in
          --name) NAME="$2" ;; --host) HOST="$2" ;; --region) REGION="$2" ;; --arch) ARCH="$2" ;; --machine) MACHINE="$2" ;;
          --data-gb) DATA_GB="$2" ;; --ssh-key) KEY="$2" ;; --owner-ip) OWNER_IP="$2" ;; --email) EMAIL="$2" ;; --ref) REF="$2" ;;
          --dns-minutes) DNS_MINUTES="$2" ;; --project) PROJECT="$2" ;;
        esac; shift ;;
      *) die "$(txt S0_1_cloud_unknown_option "Unknown option: {NAME}" '{NAME}' "$1")" ;;
    esac
    shift
  done
  [[ $NAME =~ ^[a-z][a-z0-9-]{0,38}[a-z0-9]$ ]] || die "$(txt S0_1_cloud_name_takes_small_letters "--name takes small letters, digits and hyphens (2 to 40).")"
  [[ $REGION =~ ^[a-z0-9-]{3,40}$ ]] || die "$(txt S0_1_cloud_region_not_region_name "--region is not a region name.")"
  [[ $ARCH =~ ^(amd64|arm64)$ ]] || die "$(txt S0_1_cloud_arch_amd64_or_arm64 "--arch is amd64 or arm64.")"
  [[ $MACHINE =~ ^[A-Za-z0-9._-]{0,40}$ ]] || die "$(txt S0_1_cloud_machine_not_machine_type "--machine is not a machine type.")"
  [[ $DATA_GB =~ ^[0-9]{1,5}$ ]] && [ "$DATA_GB" -ge 64 ] || die "$(txt S0_1_cloud_data_gb_number_64 "--data-gb is a number, 64 or more.")"
  [ "$DATA_GB" != "$OS_GB" ] || die "$(txt S0_1_cloud_data_disk_needs_another "The data disk needs another size than the system disk ({OS_GB} GB)." '{OS_GB}' "$OS_GB")"
  [[ $DNS_MINUTES =~ ^[0-9]{1,4}$ ]] || die "$(txt S0_1_cloud_dns_minutes_number "--dns-minutes is a number.")"
  [[ $REF =~ ^[A-Za-z0-9._/-]{1,100}$ ]] || die "$(txt S0_1_cloud_ref_not_branch_or "--ref is not a branch or tag name.")"
  [[ $EMAIL =~ ^([A-Za-z0-9._+-]+@[A-Za-z0-9.-]+)?$ ]] || die "$(txt S0_1_cloud_email_not_email_address "--email is not an email address.")"
  [[ $PROJECT =~ ^[a-z0-9:.-]{0,60}$ ]] || die "$(txt S0_1_cloud_project_not_project_id "--project is not a project id.")"
  if [ -z "$MACHINE" ]; then if [ "$ARCH" = arm64 ]; then MACHINE="$MACHINE_ARM"; else MACHINE="$MACHINE_X86"; fi; fi
  case "$COMMAND" in create|open)
    HOST="${HOST#https://}"; HOST="${HOST%/}"
    [ -n "$HOST" ] || die "$(txt S0_1_cloud_name_address_box_name "Name the address of the box, a name you own: --host earth.example.org")"
    [[ $HOST =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || die "$(txt S0_1_cloud_host_full_name_in "--host is a full name in small letters, such as earth.example.org (not a number address).")" ;;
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
    die "$(txt S0_1_cloud_step_did_not_work "Step {N} did not work. Nothing more was done. Run the same command again to go on, or remove to delete what was made." '{N}' "$N")"
  fi
  t=$(( $(date +%s) - t )); say "     $(txt S0_1_cloud_done_in_seconds "done in {SECONDS} seconds" '{SECONDS}' "$t")"; record "$t" "$text"
}
# make TEXT LOOK CMD...: a step that makes a part. LOOK is a function (one word) that succeeds when the part is there.
make() {
  local text="$1" look="$2"; shift 2
  if [ "$DRY" = 0 ] && "$look" >/dev/null 2>&1; then N=$((N + 1)); say "[$N] $text"; say "     $(txt S0_1_cloud_already_there "already there")"; return 0; fi
  step "$text" "$@"
}
# gone TEXT LOOK CMD...: a step that deletes a part, when it is there. "not there" is said only when
# the provider says so: a look that failed for another reason stops the run, because a part that is
# still there still costs money.
gone() {
  local text="$1" look="$2"; shift 2
  if [ "$DRY" = 0 ] && ! "$look" >/dev/null 2> "$WORK/look"; then
    look_ok; N=$((N + 1)); say "[$N] $text"; say "     $(txt S0_1_cloud_not_there "not there")"; return 0
  fi
  step "$text" "$@"
}
LOOK_FAILED=0
look_ok() {
  [ "$DRY" = 0 ] || return 0
  [ "$LOOK_FAILED" = 0 ] && { [ ! -s "$WORK/look" ] || grep -Eqi 'not ?found|could not be found|does not exist' "$WORK/look"; } && return 0
  cat "$WORK/look" >&2; die "$(txt S0_1_cloud_provider_did_not_say "The provider did not say whether a part is there. Nothing more was deleted. Run remove again; look at the account when it stays like this.")"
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
  [ "$DRY" = 1 ] || command -v "$1" >/dev/null 2>&1 || die "$(txt S0_1_cloud_program_provider_not_installed "The program {NAME} of the provider is not installed. How to install it: {NAME_2}" '{NAME}' "$1" '{NAME_2}' "$2")"
}
find_key() {
  local f
  if [ -z "$KEY" ]; then for f in "$HOME/.ssh/id_ed25519.pub" "$HOME/.ssh/id_rsa.pub"; do [ ! -f "$f" ] || { KEY="$f"; break; }; done; fi
  if [ -z "$KEY" ] && [ "$DRY" = 1 ]; then KEY="$HOME/.ssh/id_ed25519.pub"; return 0; fi
  [ -n "$KEY" ] && [ -f "$KEY" ] || die "$(txt S0_1_cloud_no_public_ssh_key "No public SSH key was found. Make one with: ssh-keygen -t ed25519   or name one with --ssh-key FILE")"
  grep -Eq '^(ssh-(ed25519|rsa)|ecdsa-sha2-[a-z0-9]+) ' "$KEY" || die "$(txt S0_1_cloud_not_public_ssh_key "{KEY} is not a public SSH key. Name the file that ends with .pub" '{KEY}' "$KEY")"
}
find_owner_ip() {
  if [ -z "$OWNER_IP" ]; then
    if [ "$DRY" = 1 ]; then OWNER_IP=YOUR-ADDRESS; return 0; fi
    OWNER_IP="$(curl -fsS -4 --max-time 15 https://checkip.amazonaws.com 2>/dev/null | tr -d '[:space:]')"
  fi
  [[ $OWNER_IP =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || die "$(txt S0_1_cloud_your_own_network_address "Your own network address could not be read. Give it with --owner-ip")"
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
  N=$((N + 1)); say "[$N] $(txt S0_1_cloud_fill_in_first_boot "Fill in the first-boot file (no password and no key is in it)")"
  FIRST_BOOT="$(native "$WORK/first-boot.sh")"
  if [ "$DRY" = 1 ]; then FIRST_BOOT=first-boot.sh; say "     $(txt S0_1_cloud_first_boot_sh_with "{CLOUD_DIR}/first-boot.sh with HOST={HOST} ADDRESS={ADDRESS} DATA_GB={DATA_GB}" '{CLOUD_DIR}' "$CLOUD_DIR" '{HOST}' "$HOST" '{ADDRESS}' "$ADDRESS" '{DATA_GB}' "$DATA_GB")"; return 0; fi
  render "$WORK/first-boot.sh"
  [ "$(wc -c < "$WORK/first-boot.sh")" -lt 16384 ] || die "$(txt S0_1_cloud_first_boot_file_larger "The first-boot file is larger than a provider takes (16 KB).")"
}

resolved() { nslookup "$1" 1.1.1.1 2>/dev/null | tr -d '\r' | awk '/^Name:/ { seen = 1 } seen && /^Address/ { print $NF }' | grep -Fxq "$ADDRESS"; }
wait_for_names() {
  local names="$HOST auth.$HOST rtc.$HOST" n left waited=0 t
  N=$((N + 1)); say "[$N] $(txt S0_1_cloud_point_three_names_at "Point three names at the box. Make these records where your domain is managed:")"
  for n in $names; do say "     $n   A   $ADDRESS"; done
  if [ "$DRY" = 1 ]; then say "     $(txt S0_1_cloud_then_wait_at_most "then wait at most {DNS_MINUTES} minutes until they answer (the machine is made after this, so waiting costs almost nothing)" '{DNS_MINUTES}' "$DNS_MINUTES")"; return 0; fi
  t=$(date +%s)
  while :; do
    left=""; for n in $names; do resolved "$n" || left="$left $n"; done
    [ -n "$left" ] || { say "     $(txt S0_1_cloud_all_three_names_answer "all three names answer")"; break; }
    [ "$waited" -lt $(( DNS_MINUTES * 60 )) ] || { say "     $(txt S0_1_cloud_not_yet_install_goes "not yet:{NAMES}. The install goes on. The certificate comes by itself after the records answer." '{NAMES}' "$left")"; break; }
    [ $(( waited % 60 )) -ge "$POLL" ] || say "     $(txt S0_1_cloud_waiting_for_minutes "waiting for:{NAMES} ({MINUTES} of {DNS_MINUTES} minutes)" '{NAMES}' "$left" '{MINUTES}' "$(( waited / 60 ))" '{DNS_MINUTES}' "$DNS_MINUTES")"
    sleep "$POLL"; waited=$((waited + POLL))
  done
  record "$(( $(date +%s) - t ))" "$(txt S0_1_cloud_three_names_point_at "Three names point at the box")"
}
wait_for_screen() {
  local t code=""
  N=$((N + 1)); say "[$N] $(txt S0_1_cloud_wait_until_first_start "Wait until the first start screen answers (20 to 40 minutes: the machine installs and builds everything)")"
  show curl -s -o /dev/null -w '%{http_code}' "https://$HOST/first-start"
  [ "$DRY" = 0 ] || return 0
  t=$(date +%s)
  while [ $(( $(date +%s) - t )) -lt $(( READY_MINUTES * 60 )) ]; do
    code="$(curl -s -o /dev/null --max-time 20 -w '%{http_code}' "https://$HOST/first-start" || true)"
    [ "$code" != 200 ] || break
    say "     $(txt S0_1_cloud_not_yet_minutes "not yet, {MINUTES} minutes" '{MINUTES}' "$(( ($(date +%s) - t) / 60 ))")"; sleep $(( POLL * 4 ))
  done
  [ "$code" = 200 ] || die "$(txt S0_1_cloud_no_screen_yet "The screen does not answer yet. See what the machine does:")
  ssh $ACCOUNT@$ADDRESS sudo journalctl -u statecraft-first-boot -n 40
$(txt S0_1_cloud_still_costs "The machine keeps working. It costs money until you remove it.")"
  t=$(( $(date +%s) - t )); say "     $(txt S0_1_cloud_done_in_seconds "done in {SECONDS} seconds" '{SECONDS}' "$t")"; record "$t" "$(txt S0_1_cloud_first_start_screen_answers "The first start screen answers")"
}
confirm() {
  local ans=""
  [ "$DRY" = 0 ] && [ "$YES" = 0 ] || return 0
  printf '%s\n%s ' "$1" "$(txt S0_1_cloud_type_name "Type the name of the box ({NAME}) to go on:" '{NAME}' "$NAME")"
  read -r ans || true
  [ "$ans" = "$NAME" ] || die "$(txt S0_1_cloud_stopped_nothing_was_changed "Stopped. Nothing was changed.")"
}
show_cost() {
  local cost="$COST_X86" default="$MACHINE_X86"
  [ "$ARCH" = amd64 ] || { cost="$COST_ARM"; default="$MACHINE_ARM"; }
  if [ "$MACHINE" = "$default" ] && [ "$DATA_GB" = 128 ] && [ "$REGION" = "$COST_REGION" ]; then
    say "$(txt S0_1_cloud_cost_about_us_month "Cost: about US\${COST} a month when it runs all the time (list price, read {COST_DATE}; the parts are in docs/guides/install/cloud.md)." '{COST}' "$cost" '{COST_DATE}' "$COST_DATE")"
  else
    say "$(txt S0_1_cloud_cost_you_chose_another "Cost: you chose another size or region than the default. Read the price at {PRICE_PAGE}" '{PRICE_PAGE}' "$PRICE_PAGE")"
  fi
  say "$(txt S0_1_cloud_costs_money_from_first "It costs money from the first step until you remove it.")"
}

cloud_main() {
  parse_args "$@"
  WORK="$(mktemp -d)"; trap 'rm -rf "$WORK"' EXIT
  [ "$DRY" = 0 ] || say "$(txt S0_1_cloud_dry_run_nothing_changed "DRY RUN. Nothing is changed and nobody signs in.")"
  case "$COMMAND" in
    create)
      say "$(txt S0_1_cloud_statecraft_box_for_https "{PROVIDER}: a Statecraft box for https://{HOST} ({MACHINE}, {DATA_GB} GB of data, {REGION})" '{PROVIDER}' "$PROVIDER" '{HOST}' "$HOST" '{MACHINE}' "$MACHINE" '{DATA_GB}' "$DATA_GB" '{REGION}' "$REGION")"; show_cost
      find_key; p_login; confirm "$(txt S0_1_cloud_makes_machine_costs_money "This makes a machine that costs money in your account.")"
      find_owner_ip
      STEPS_FILE="${CLOUD_STEPS_FILE:-$PWD/statecraft-cloud-$NAME-steps.tsv}"
      p_create
      say ""; say "$(txt S0_1_cloud_open_https_first_start "Open https://{HOST}/first-start and make your account. Only your own network address ({OWNER_IP}) gets in until you do this:" '{HOST}' "$HOST" '{OWNER_IP}' "$OWNER_IP")"
      say "  bash $0 open --host $HOST --name $NAME --region $REGION${PROJECT:+ --project $PROJECT}"
      say "$(txt S0_1_cloud_steps_on_machine_and "The steps on the machine and their times:  ssh {ACCOUNT}@{ADDRESS} cat /var/lib/statecraft-cloud/steps.tsv" '{ACCOUNT}' "$ACCOUNT" '{ADDRESS}' "$ADDRESS")"
      [ "$DRY" = 1 ] || say "$(txt S0_1_cloud_steps_here_and_their "The steps here and their times:  {STEPS_FILE}" '{STEPS_FILE}' "$STEPS_FILE")" ;;
    open)
      p_login
      if [ "$DRY" = 0 ] && [ "$FORCE" = 0 ]; then
        curl -fsS --max-time 20 "https://$HOST/first-start/start-point/state" 2>/dev/null | grep -Eq '"owner_exists" *: *true' \
          || die "$(txt S0_1_cloud_box_has_no_owner "The box has no owner yet, or it does not answer. The first person who opens a box with no owner becomes its owner, so make your account first: https://{HOST}/first-start" '{HOST}' "$HOST")"
      fi
      p_open; [ "$DRY" = 1 ] || say "$(txt S0_1_cloud_everybody_can_reach_https "Everybody can reach https://{HOST} now." '{HOST}' "$HOST")" ;;
    owner) p_login; find_owner_ip; p_owner; [ "$DRY" = 1 ] || say "$(txt S0_1_cloud_address_gets_in_now "The address {OWNER_IP} gets in now." '{OWNER_IP}' "$OWNER_IP")" ;;
    status) p_login; p_status ;;
    remove)
      p_login; confirm "$(txt S0_1_cloud_deletes_box_its_disk "This deletes the box {NAME}, its disk with all its data, and its address. It cannot be undone." '{NAME}' "$NAME")"
      p_remove; [ "$DRY" = 1 ] || say "$(txt S0_1_cloud_box_removed_three_address "The box {NAME} is removed. The three address records of your domain can go too." '{NAME}' "$NAME")" ;;
  esac
  [ "$DRY" = 0 ] || say "$(txt S0_1_cloud_dry_run_steps_shown "DRY RUN. {N} steps shown. Nothing was changed." '{N}' "$N")"
}
