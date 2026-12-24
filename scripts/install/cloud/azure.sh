#!/usr/bin/env bash
# azure.sh - a Statecraft box on Microsoft Azure, from nothing to the first start screen (W-1040).
# Guide: docs/guides/install/cloud.md    Try it with no account: azure.sh create --host earth.example.org --dry-run
# Every part goes into one resource group, statecraft-NAME, so remove deletes that group and nothing else.
# shellcheck source=scripts/install/cloud/cloud_lib.sh disable=SC2034
PROVIDER="Microsoft Azure"; REGION=eastus; MACHINE_X86=Standard_D4as_v5; MACHINE_ARM=Standard_D4ps_v5; ACCOUNT=statecraft
COST_X86=141; COST_ARM=128; COST_REGION=eastus; COST_DATE=2026-12-23; PRICE_PAGE=https://azure.microsoft.com/pricing/calculator/
. "$(dirname "${BASH_SOURCE[0]}")/cloud_lib.sh"

group() { printf 'statecraft-%s' "$NAME"; }
p_login() {
  need_program az https://learn.microsoft.com/cli/azure/install-azure-cli
  [ "$DRY" = 1 ] || az account show >/dev/null 2>&1 || die "$(txt S0_1_cloud_sign_in_azure_first "Sign in to Azure first, in your own terminal: az login")"
}
has_group() { az group show --name "$(group)"; }
has_nsg() { az network nsg show --resource-group "$(group)" --name rules; }
has_rule() { az network nsg rule show --resource-group "$(group)" --nsg-name rules --name "$RULE"; }
has_address() { az network public-ip show --resource-group "$(group)" --name address; }
has_machine() { az vm show --resource-group "$(group)" --name "$(group)"; }
# rule NAME PRIORITY PROTOCOL SOURCE TEXT PORT...
rule() {
  RULE="$1"; local prio="$2" proto="$3" from="$4" text="$5"; shift 5
  make "$text" has_rule az network nsg rule create --resource-group "$(group)" --nsg-name rules --name "$RULE" --priority "$prio" \
    --direction Inbound --access Allow --protocol "$proto" --source-address-prefixes "$from" --destination-port-ranges "$@" --output none
}
read_address() { value ADDRESS BOX-ADDRESS az network public-ip show --resource-group "$(group)" --name address --query ipAddress --output tsv; }
p_create() {
  local image=Debian:debian-13:13-gen2:latest
  [ "$ARCH" = amd64 ] || image=Debian:debian-13:13-arm64:latest
  make "$(txt S0_1_cloud_make_group_holds_every "Make the group that holds every part of the box")" has_group az group create --name "$(group)" --location "$REGION" --tags "statecraft-box=$NAME" --output none
  make "$(txt S0_1_cloud_make_network_rules_everything "Make the network rules (everything is closed until a rule opens it)")" has_nsg az network nsg create --resource-group "$(group)" --name rules --location "$REGION" --output none
  rule owner-tcp 100 Tcp "$OWNER_IP/32" "$(txt S0_1_cloud_let_own_address_reach "Let your own address reach the pages and SSH")" 22 443 8448
  rule owner-udp 110 Udp "$OWNER_IP/32" "$(txt S0_1_cloud_let_own_address_use "Let your own address use the faster web protocol")" 443
  rule all-tcp 120 Tcp '*' "$(txt S0_1_cloud_let_everybody_reach_certificate "Let everybody reach the certificate check and the calls")" 80 7881
  rule all-udp 130 Udp '*' "$(txt S0_1_cloud_let_everybody_reach_sound "Let everybody reach the sound and picture of calls")" 7882
  make "$(txt S0_1_cloud_get_fixed_public_address "Get a fixed public address")" has_address az network public-ip create --resource-group "$(group)" --name address --location "$REGION" --sku Standard --allocation-method Static --version IPv4 --output none
  read_address; [ -n "$ADDRESS" ] || die "$(txt S0_1_cloud_public_address_could_not "The public address could not be read.")"
  wait_for_names
  prepare_first_boot
  make "$(txt S0_1_cloud_make_machine_its_data "Make the machine with its data disk; it starts the install by itself")" has_machine az vm create --resource-group "$(group)" --name "$(group)" --location "$REGION" \
    --image "$image" --size "$MACHINE" --admin-username "$ACCOUNT" --ssh-key-values "$(native "$KEY")" --authentication-type ssh \
    --public-ip-address address --nsg rules --os-disk-size-gb "$OS_GB" --data-disk-sizes-gb "$DATA_GB" --storage-sku StandardSSD_LRS \
    --custom-data "$FIRST_BOOT" --output none
  wait_for_screen
}
p_open() {
  rule open-tcp 140 Tcp '*' "$(txt S0_1_cloud_let_everybody_reach_pages "Let everybody reach the pages")" 443 8448
  rule open-udp 150 Udp '*' "$(txt S0_1_cloud_let_everybody_use_faster "Let everybody use the faster web protocol")" 443
}
p_owner() {
  local r
  for r in owner-tcp owner-udp; do
    step "$(txt S0_1_cloud_let_your_new_address "Let your new address in ({R})" '{R}' "$r")" az network nsg rule update --resource-group "$(group)" --nsg-name rules --name "$r" --source-address-prefixes "$OWNER_IP/32" --output none
  done
}
p_status() {
  step "$(txt S0_1_cloud_parts_box "The parts of the box")" az resource list --resource-group "$(group)" --output table; [ "$DRY" = 1 ] || cat "$WORK/out"
  step "$(txt S0_1_cloud_machine_on "Is the machine on")" az vm get-instance-view --resource-group "$(group)" --name "$(group)" --query "instanceView.statuses[1].displayStatus" --output tsv; [ "$DRY" = 1 ] || cat "$WORK/out"
}
p_remove() {
  if [ "$DRY" = 0 ] && has_group >/dev/null 2>&1; then
    local tag; value tag "$NAME" az group show --name "$(group)" --query 'tags."statecraft-box"' --output tsv
    [ "$tag" = "$NAME" ] || die "$(txt S0_1_cloud_group_was_not_made "The group {VALUE} was not made by this script. It is not deleted." '{VALUE}' "$(group)")"
  fi
  gone "$(txt S0_1_cloud_delete_group_every_part "Delete the group with every part of the box")" has_group az group delete --name "$(group)" --yes --output none
}
cloud_main "$@"
