#!/usr/bin/env bats
# Tests for the join mode of the installer (E-196).

ROOT="${BATS_TEST_DIRNAME}/.."

setup() {
  set -o pipefail
  # shellcheck source=server/lib/common.sh
  source "${ROOT}/server/lib/common.sh"
  # shellcheck source=server/lib/join.sh
  source "${ROOT}/server/lib/join.sh"
  ok() { printf 'ok %s\n' "$*"; }
  [[ ! -e "$JOIN_FW_PENDING" ]] || skip "a firewall change waits on this machine"
}

@test "a confirmed firewall counts as confirmed, also under pipefail" {
  nft() {
    printf 'table inet owpanel {\n  ip saddr 10.0.0.0/16 accept comment "OWPanel private network"\n'
    sleep 0.2
    printf '  counter packets 0 bytes 0 comment "OWPanel dropped"\n}\n'
  }
  JOIN_PRIVATE_IP="10.0.0.3"
  run join_wait_for_firewall
  [ "$status" -eq 0 ]
  [[ "$output" == *"firewall confirmed by the panel"* ]]
}

@test "a rolled back firewall is reported" {
  nft() { printf 'table inet owpanel {\n  tcp dport 22 accept\n}\n'; }
  JOIN_PRIVATE_IP="10.0.0.3"
  run join_wait_for_firewall
  [ "$status" -ne 0 ]
  [[ "$output" == *"firewall_not_confirmed"* ]]
}

@test "an observed server is joined only where OWPanel is not yet (E-215)" {
  export OWP_ROLE_FILE="${BATS_TEST_TMPDIR}/role"
  [[ ! -d "$OWP_ROOT" ]] || skip "OWPanel is installed on this machine"
  JOIN_MODE=observed
  run join_check_role
  [ "$status" -eq 0 ]
  printf 'ROLE=observed\n' >"$OWP_ROLE_FILE"
  run join_check_role
  [ "$status" -eq 0 ]
  printf 'ROLE=web\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  run join_check_role
  [ "$status" -ne 0 ]
  [[ "$output" == *"role_mismatch"* ]]
}

@test "an observed server does not become a website server by a new code" {
  export OWP_ROLE_FILE="${BATS_TEST_TMPDIR}/role"
  JOIN_MODE=web
  printf 'ROLE=observed\n' >"$OWP_ROLE_FILE"
  run join_check_role
  [ "$status" -ne 0 ]
  [[ "$output" == *"role_mismatch"* ]]
  printf 'ROLE=web\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  run join_check_role
  [ "$status" -eq 0 ]
}

@test "a Mailcow directory needs mailcow.conf and a git checkout" {
  dir="${BATS_TEST_TMPDIR}/mailcow-dockerized"
  mkdir -p "$dir"
  run join_is_mailcow "$dir"
  [ "$status" -ne 0 ]
  : >"${dir}/mailcow.conf"
  mkdir "${dir}/.git"
  run join_is_mailcow "$dir"
  [ "$status" -eq 0 ]
  run join_is_mailcow "${BATS_TEST_TMPDIR}/../$(basename "$BATS_TEST_TMPDIR")/mailcow-dockerized"
  [ "$status" -ne 0 ]
  ln -s "$dir" "${BATS_TEST_TMPDIR}/link"
  run join_is_mailcow "${BATS_TEST_TMPDIR}/link"
  [ "$status" -ne 0 ]
}

@test "the installer of an observed server waits for the panel's sign-in" {
  sleep() { :; }
  JOIN_STARTED=1
  JOIN_PRIVATE_IP="10.0.0.3"
  journalctl() { printf 'Accepted publickey for owpanel-agent from 10.0.0.2 port 51234 ssh2: ED25519 SHA256:x\n'; }
  run join_wait_for_agent
  [ "$status" -eq 0 ]
  [[ "$output" == *"the panel signs in"* ]]
  journalctl() { printf 'Accepted publickey for root from 10.0.0.2 port 51234 ssh2\n'; }
  run join_wait_for_agent
  [ "$status" -ne 0 ]
  [[ "$output" == *"agent_not_reached"* ]]
}
