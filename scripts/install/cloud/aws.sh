#!/usr/bin/env bash
# aws.sh - a Statecraft box on Amazon Web Services, from nothing to the first start screen (W-1042).
# Guide: docs/guides/install/cloud.md    Try it with no account: aws.sh create --host earth.example.org --dry-run
# Every part carries the tag statecraft-box=NAME. The later commands find the parts by that tag, and
# remove deletes only parts that carry it.
# shellcheck source=scripts/install/cloud/cloud_lib.sh disable=SC2034
PROVIDER="Amazon Web Services"; REGION=us-east-1; MACHINE_X86=t3a.xlarge; MACHINE_ARM=t4g.xlarge; ACCOUNT=admin
COST_X86=126; COST_ARM=115; COST_REGION=us-east-1; COST_DATE=2026-12-23; PRICE_PAGE=https://calculator.aws/
. "$(dirname "${BASH_SOURCE[0]}")/cloud_lib.sh"

part() { printf 'statecraft-%s' "$NAME"; }
tags() { printf 'ResourceType=%s,Tags=[{Key=statecraft-box,Value=%s},{Key=Name,Value=%s}]' "$1" "$NAME" "${2:-$(part)}"; }
MINE() { printf 'Name=tag:statecraft-box,Values=%s' "$NAME"; }
LIST_READS=1 # a read of a list that fails is an error, never "nothing there"
E=() # filled in when the region is known: the last options of every command
p_login() {
  need_program aws https://docs.aws.amazon.com/cli/latest/userguide/getting-started-install.html
  E=(--region "$REGION" --no-cli-pager --output text)
  [ "$DRY" = 1 ] || aws sts get-caller-identity "${E[@]}" >/dev/null 2>&1 || die "$(txt S0_1_cloud_sign_in_aws_first "Sign in to AWS first, in your own terminal: aws configure sso (or aws configure)")"
}
# find_* fill in the number the provider gave a part, or nothing when the part is not there.
find_group() { value GROUP GROUP-ID aws ec2 describe-security-groups --filters "$(MINE)" --query 'SecurityGroups[0].GroupId' "${E[@]}"; }
find_address() {
  value ADDRESS_ID ADDRESS-ID aws ec2 describe-addresses --filters "$(MINE)" --query 'Addresses[0].AllocationId' "${E[@]}"
  value ADDRESS BOX-ADDRESS aws ec2 describe-addresses --filters "$(MINE)" --query 'Addresses[0].PublicIp' "${E[@]}"
}
find_machine() { value MACHINE_ID MACHINE-ID aws ec2 describe-instances --filters "$(MINE)" Name=instance-state-name,Values=pending,running,stopping,stopped --query 'Reservations[0].Instances[0].InstanceId' "${E[@]}"; }
find_rule() { value RULE_ID "RULE-ID-$RULE" aws ec2 describe-security-group-rules --filters "$(MINE)" "Name=tag:Name,Values=$(part)-$RULE" --query 'SecurityGroupRules[0].SecurityGroupRuleId' "${E[@]}"; }
has_group() { find_group; [ -n "$GROUP" ]; }
has_address() { find_address; [ -n "$ADDRESS_ID" ]; }
has_machine() { find_machine; [ -n "$MACHINE_ID" ]; }
has_rule() { find_rule; [ -n "$RULE_ID" ]; }
has_key() { aws ec2 describe-key-pairs --filters "$(MINE)" --query 'KeyPairs[].KeyPairId' "${E[@]}" | tr -d '\r' | grep -q '^key-'; }
# rule NAME PROTOCOL PORT SOURCE: one port of the network rules.
rule() {
  RULE="$1"
  make "$(txt S0_1_cloud_network_rule_port "Network rule {RULE}: port {PORT} {PROTOCOL} from {ADDRESS}" '{RULE}' "$1" '{PORT}' "$3" '{PROTOCOL}' "$2" '{ADDRESS}' "$4")" has_rule aws ec2 authorize-security-group-ingress --group-id "$GROUP" \
    --ip-permissions "IpProtocol=$2,FromPort=$3,ToPort=$3,IpRanges=[{CidrIp=$4}]" --tag-specifications "$(tags security-group-rule "$(part)-$1")" "${E[@]}"
}
OWNER_RULES="owner-ssh:tcp:22 owner-web:tcp:443 owner-web-udp:udp:443 owner-chat:tcp:8448"
owner_rules() { local r n p; for r in $OWNER_RULES; do IFS=: read -r n p r <<< "$r"; rule "$n" "$p" "$r" "$OWNER_IP/32"; done; }
p_create() {
  local net image root arch=x86_64; [ "$ARCH" = amd64 ] || arch=arm64
  value net NETWORK-ID aws ec2 describe-vpcs --filters Name=is-default,Values=true --query 'Vpcs[0].VpcId' "${E[@]}"
  [ -n "$net" ] || die "$(txt S0_1_cloud_account_has_no_default "This account has no default network in {REGION}. Make it with: aws ec2 create-default-vpc --region {REGION}" '{REGION}' "$REGION")"
  value image IMAGE-ID aws ssm get-parameter --name "/aws/service/debian/release/13/latest/$ARCH" --query Parameter.Value "${E[@]}"
  [[ $image =~ ^(ami-[0-9a-f]+|IMAGE-ID)$ ]] || die "$(txt S0_1_cloud_debian_13_image_was "The Debian 13 image ({ARCH}) was not found in {REGION}." '{ARCH}' "$arch" '{REGION}' "$REGION")"
  value root /dev/xvda aws ec2 describe-images --image-ids "$image" --query 'Images[0].RootDeviceName' "${E[@]}"
  make "$(txt S0_1_cloud_give_public_ssh_key "Give your public SSH key to the provider")" has_key aws ec2 import-key-pair --key-name "$(part)" --public-key-material "fileb://$(native "$KEY")" --tag-specifications "$(tags key-pair)" "${E[@]}"
  make "$(txt S0_1_cloud_make_network_rules_everything "Make the network rules (everything is closed until a rule opens it)")" has_group aws ec2 create-security-group --group-name "$(part)" --description "Statecraft box $NAME" --vpc-id "$net" --tag-specifications "$(tags security-group)" "${E[@]}"
  find_group; [ -n "$GROUP" ] || die "$(txt S0_1_cloud_network_rules_could_not "The network rules could not be read.")"
  owner_rules
  rule all-certificate tcp 80 0.0.0.0/0; rule all-calls-tcp tcp 7881 0.0.0.0/0; rule all-calls-udp udp 7882 0.0.0.0/0
  make "$(txt S0_1_cloud_get_fixed_public_address "Get a fixed public address")" has_address aws ec2 allocate-address --domain vpc --tag-specifications "$(tags elastic-ip)" "${E[@]}"
  find_address; [ -n "$ADDRESS" ] || die "$(txt S0_1_cloud_public_address_could_not "The public address could not be read.")"
  wait_for_names
  prepare_first_boot
  make "$(txt S0_1_cloud_make_machine_its_data "Make the machine with its data disk; it starts the install by itself")" has_machine aws ec2 run-instances --image-id "$image" --instance-type "$MACHINE" --count 1 \
    --key-name "$(part)" --security-group-ids "$GROUP" --associate-public-ip-address --user-data "file://$FIRST_BOOT" \
    --block-device-mappings "DeviceName=$root,Ebs={VolumeSize=$OS_GB,VolumeType=gp3,DeleteOnTermination=true}" "DeviceName=/dev/sdf,Ebs={VolumeSize=$DATA_GB,VolumeType=gp3,DeleteOnTermination=false}" \
    --metadata-options HttpTokens=required,HttpPutResponseHopLimit=1 --tag-specifications "$(tags instance)" "$(tags volume)" "${E[@]}"
  find_machine; [ -n "$MACHINE_ID" ] || die "$(txt S0_1_cloud_machine_could_not_read "The machine could not be read.")"
  step "$(txt S0_1_cloud_wait_until_machine_on "Wait until the machine is on")" aws ec2 wait instance-running --instance-ids "$MACHINE_ID" "${E[@]}"
  step "$(txt S0_1_cloud_give_fixed_address_machine "Give the fixed address to the machine")" aws ec2 associate-address --allocation-id "$ADDRESS_ID" --instance-id "$MACHINE_ID" "${E[@]}"
  wait_for_screen
}
p_open() { find_group; rule open-web tcp 443 0.0.0.0/0; rule open-web-udp udp 443 0.0.0.0/0; rule open-chat tcp 8448 0.0.0.0/0; }
p_owner() {
  local r; find_group
  for r in $OWNER_RULES; do RULE="${r%%:*}"; find_rule; gone "$(txt S0_1_cloud_delete_rule_old_address "Delete the rule {RULE} of the old address" '{RULE}' "$RULE")" has_rule aws ec2 revoke-security-group-ingress --group-id "$GROUP" --security-group-rule-ids "$RULE_ID" "${E[@]}"; done
  owner_rules
}
p_status() {
  step "$(txt S0_1_cloud_machine "The machine")" aws ec2 describe-instances --filters "$(MINE)" --query 'Reservations[].Instances[].[InstanceId,InstanceType,State.Name,PublicIpAddress]' "${E[@]}"; [ "$DRY" = 1 ] || cat "$WORK/out"
  step "$(txt S0_1_cloud_disks "The disks")" aws ec2 describe-volumes --filters "$(MINE)" --query 'Volumes[].[VolumeId,Size,State]' "${E[@]}"; [ "$DRY" = 1 ] || cat "$WORK/out"
  step "$(txt S0_1_cloud_address "The address")" aws ec2 describe-addresses --filters "$(MINE)" --query 'Addresses[].[AllocationId,PublicIp]' "${E[@]}"; [ "$DRY" = 1 ] || cat "$WORK/out"
}
p_remove() {
  local d disks
  find_machine; look_ok
  if [ -n "$MACHINE_ID" ]; then
    step "$(txt S0_1_cloud_delete_machine "Delete the machine")" aws ec2 terminate-instances --instance-ids "$MACHINE_ID" "${E[@]}"
    step "$(txt S0_1_cloud_wait_until_machine_gone "Wait until the machine is gone")" aws ec2 wait instance-terminated --instance-ids "$MACHINE_ID" "${E[@]}"
  fi
  # Every disk with the tag. The system disk leaves with the machine; the data disk stays until here.
  if [ "$DRY" = 1 ]; then step "$(txt S0_1_cloud_delete_data_disk "Delete the data disk")" aws ec2 delete-volume --volume-id DISK-ID "${E[@]}"
  else
    disks="$(aws ec2 describe-volumes --filters "$(MINE)" --query 'Volumes[].VolumeId' "${E[@]}")" || die "$(txt S0_1_cloud_disks_could_not_read "The disks could not be read. Nothing more was deleted. Run remove again.")"
    for d in $(printf '%s' "$disks" | tr -d '\r'); do step "$(txt S0_1_cloud_delete_data_disk "Delete the data disk")" aws ec2 delete-volume --volume-id "$d" "${E[@]}"; done
  fi
  find_address; gone "$(txt S0_1_cloud_give_public_address_back "Give the public address back")" has_address aws ec2 release-address --allocation-id "$ADDRESS_ID" "${E[@]}"
  find_group; gone "$(txt S0_1_cloud_delete_network_rules "Delete the network rules")" has_group aws ec2 delete-security-group --group-id "$GROUP" "${E[@]}"
  gone "$(txt S0_1_cloud_delete_ssh_key_at "Delete the SSH key at the provider")" has_key aws ec2 delete-key-pair --key-name "$(part)" "${E[@]}"
}
cloud_main "$@"
