#!/usr/bin/env bash
# gcp.sh - a Statecraft box on Google Cloud, from nothing to the first start screen (W-1041).
# Guide: docs/guides/install/cloud.md    Try it with no account: gcp.sh create --host earth.example.org --project my-project --dry-run
# Every part is named statecraft-NAME and the box gets a network of its own, because the network that
# Google makes by default lets everybody reach SSH.
# shellcheck source=scripts/install/cloud/cloud_lib.sh disable=SC2034
PROVIDER="Google Cloud"; REGION=us-central1; MACHINE_X86=e2-standard-4; MACHINE_ARM=t2a-standard-4; ACCOUNT=statecraft
COST_X86=117; COST_ARM=132; COST_REGION=us-central1; COST_DATE=2026-12-23; PRICE_PAGE=https://cloud.google.com/products/calculator
. "$(dirname "${BASH_SOURCE[0]}")/cloud_lib.sh"
usage_more() { opt "--project ID" "$(txt S0_1_cloud_usage_project "the Google Cloud project the box goes into")"; }

part() { printf 'statecraft-%s' "$NAME"; }
zone() { printf '%s-%s' "$REGION" "${CLOUD_ZONE:-a}"; }
gc() { gcloud "$@" --project "$PROJECT" --quiet; }
p_login() {
  need_program gcloud https://cloud.google.com/sdk/docs/install
  [ -n "$PROJECT" ] || [ "$DRY" = 1 ] || PROJECT="$(gcloud config get-value project 2>/dev/null | tr -d '\r')"
  [ -n "$PROJECT" ] && [ "$PROJECT" != "(unset)" ] || die "$(txt S0_1_cloud_name_google_cloud_project "Name the Google Cloud project: --project my-project")"
  [ "$DRY" = 1 ] || [ -n "$(gcloud auth list --filter=status:ACTIVE --format='value(account)' 2>/dev/null)" ] || die "$(txt S0_1_cloud_sign_in_google_cloud "Sign in to Google Cloud first, in your own terminal: gcloud auth login")"
}
has_network() { gc compute networks describe "$(part)"; }
has_rule() { gc compute firewall-rules describe "$(part)-$RULE"; }
has_address() { gc compute addresses describe "$(part)" --region "$REGION"; }
has_machine() { gc compute instances describe "$(part)" --zone "$(zone)"; }
has_disk() { gc compute disks describe "$(part)-data" --zone "$(zone)"; }
P=() # filled in after the project is known: the last options of every command
# rule NAME SOURCE TEXT ALLOWED
rule() {
  RULE="$1"
  make "$3" has_rule gcloud compute firewall-rules create "$(part)-$RULE" --network "$(part)" --direction INGRESS --allow "$4" --source-ranges "$2" --target-tags "$(part)" "${P[@]}"
}
p_create() {
  P=(--project "$PROJECT" --quiet)
  local image=debian-13; [ "$ARCH" = amd64 ] || image=debian-13-arm64
  step "$(txt S0_1_cloud_switch_on_machine_service "Switch on the machine service of the project")" gcloud services enable compute.googleapis.com "${P[@]}"
  make "$(txt S0_1_cloud_make_network_box_everything "Make a network for the box (everything is closed until a rule opens it)")" has_network gcloud compute networks create "$(part)" --subnet-mode auto "${P[@]}"
  rule owner "$OWNER_IP/32" "$(txt S0_1_cloud_let_own_address_reach "Let your own address reach the pages and SSH")" tcp:22,tcp:443,tcp:8448,udp:443
  rule all 0.0.0.0/0 "$(txt S0_1_cloud_let_everybody_reach_certificate "Let everybody reach the certificate check and the calls")" tcp:80,tcp:7881,udp:7882
  make "$(txt S0_1_cloud_get_fixed_public_address "Get a fixed public address")" has_address gcloud compute addresses create "$(part)" --region "$REGION" "${P[@]}"
  value ADDRESS BOX-ADDRESS gcloud compute addresses describe "$(part)" --region "$REGION" --format 'value(address)' "${P[@]}"
  [ -n "$ADDRESS" ] || die "$(txt S0_1_cloud_public_address_could_not "The public address could not be read.")"
  wait_for_names
  prepare_first_boot
  local keys=ssh-keys.txt
  if [ "$DRY" = 0 ]; then printf '%s:%s\n' "$ACCOUNT" "$(tr -d '\r' < "$KEY" | head -n 1)" > "$WORK/ssh-keys.txt"; keys="$(native "$WORK/ssh-keys.txt")"; fi
  make "$(txt S0_1_cloud_make_machine_its_data "Make the machine with its data disk; it starts the install by itself")" has_machine gcloud compute instances create "$(part)" --zone "$(zone)" --machine-type "$MACHINE" \
    --image-project debian-cloud --image-family "$image" --boot-disk-size "${OS_GB}GB" --boot-disk-type pd-balanced \
    --create-disk "name=$(part)-data,size=${DATA_GB}GB,type=pd-balanced,auto-delete=no" --network "$(part)" --address "$ADDRESS" --tags "$(part)" \
    --labels "statecraft-box=$NAME" --no-service-account --no-scopes --metadata enable-oslogin=FALSE,block-project-ssh-keys=TRUE \
    --metadata-from-file "startup-script=$FIRST_BOOT,ssh-keys=$keys" "${P[@]}"
  wait_for_screen
}
p_open() { P=(--project "$PROJECT" --quiet); rule open 0.0.0.0/0 "$(txt S0_1_cloud_let_everybody_reach_pages "Let everybody reach the pages")" tcp:443,tcp:8448,udp:443; }
p_owner() { P=(--project "$PROJECT" --quiet); step "$(txt S0_1_cloud_let_your_new_address_in "Let your new address in")" gcloud compute firewall-rules update "$(part)-owner" --source-ranges "$OWNER_IP/32" "${P[@]}"; }
p_status() {
  P=(--project "$PROJECT" --quiet)
  step "$(txt S0_1_cloud_machine "The machine")" gcloud compute instances list --filter "labels.statecraft-box=$NAME" "${P[@]}"; [ "$DRY" = 1 ] || cat "$WORK/out"
  step "$(txt S0_1_cloud_disks "The disks")" gcloud compute disks list --filter "name~^$(part)" "${P[@]}"; [ "$DRY" = 1 ] || cat "$WORK/out"
  step "$(txt S0_1_cloud_address "The address")" gcloud compute addresses list --filter "name=$(part)" "${P[@]}"; [ "$DRY" = 1 ] || cat "$WORK/out"
}
p_remove() {
  P=(--project "$PROJECT" --quiet)
  if [ "$DRY" = 0 ] && has_machine >/dev/null 2>&1; then
    local tag; value tag "$NAME" gcloud compute instances describe "$(part)" --zone "$(zone)" --format 'value(labels.statecraft-box)' "${P[@]}"
    [ "$tag" = "$NAME" ] || die "$(txt S0_1_cloud_machine_was_not_made "The machine {VALUE} was not made by this script. It is not deleted." '{VALUE}' "$(part)")"
  fi
  gone "$(txt S0_1_cloud_delete_machine "Delete the machine")" has_machine gcloud compute instances delete "$(part)" --zone "$(zone)" "${P[@]}"
  gone "$(txt S0_1_cloud_delete_data_disk "Delete the data disk")" has_disk gcloud compute disks delete "$(part)-data" --zone "$(zone)" "${P[@]}"
  gone "$(txt S0_1_cloud_give_public_address_back "Give the public address back")" has_address gcloud compute addresses delete "$(part)" --region "$REGION" "${P[@]}"
  for RULE in owner all open; do gone "$(txt S0_1_cloud_delete_network_rule "Delete the network rule {RULE}" '{RULE}' "$RULE")" has_rule gcloud compute firewall-rules delete "$(part)-$RULE" "${P[@]}"; done
  gone "$(txt S0_1_cloud_delete_network "Delete the network")" has_network gcloud compute networks delete "$(part)" "${P[@]}"
}
cloud_main "$@"
