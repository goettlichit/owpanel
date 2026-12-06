#!/usr/bin/env bats
# Tests for application servers with Docker apps (E-219 to E-221): the
# guard in common.sh, the firewall rules, the provisioning and Docker in
# server-status. Runs without root; root and the Debian check are left out
# of the copies.

ROOT="${BATS_TEST_DIRNAME}/.."

setup() {
  export OWP_ROLE_FILE="${BATS_TEST_TMPDIR}/role"
  printf 'ROLE=application\nPRIVATE_NETS=10.0.0.0/16\nPANEL=panel.example.de\n' >"$OWP_ROLE_FILE"
}

copy() {
  sed -e "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" \
    -e 's/^  owp_require_root$/  :/' -e 's/^  owp_check_os$/  :/' \
    "${ROOT}/server/bin/$1" >"${BATS_TEST_TMPDIR}/$1"
}

@test "scripts for websites, databases, the panel and Mailcow refuse to run on an application server" {
  local script
  for script in site-create db-create gateway-site site-backup panel-backup panel-update server-inventory site-certificates mailcow-update; do
    copy "$script"
    run bash "${BATS_TEST_TMPDIR}/${script}" --help
    [ "$status" -ne 0 ]
    [ "${lines[-1]}" = "{\"ok\":false,\"script\":\"${script}\",\"error\":\"application_server\"}" ]
  done
}

@test "the scripts for an application server are not refused there" {
  local script
  for script in server-detach server-timezone server-blocklist; do
    copy "$script"
    run bash "${BATS_TEST_TMPDIR}/${script}" --everything
    [ "${lines[-1]}" != "{\"ok\":false,\"script\":\"${script}\",\"error\":\"application_server\"}" ]
  done
}

@test "the guard for application servers leaves other servers alone" {
  printf 'ROLE=web\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  copy site-create
  run bash "${BATS_TEST_TMPDIR}/site-create" --help
  [ "${lines[-1]}" != '{"ok":false,"script":"site-create","error":"application_server"}' ]
}

@test "the firewall of an application server opens SSH, the private network and Docker's bridges, not HTTP" {
  run bash -c "source '${ROOT}/server/lib/common.sh'; source '${ROOT}/server/lib/firewall.sh'; owp_init firewall-rules; owp_firewall_role_rules"
  [ "$status" -eq 0 ]
  [[ "$output" == *'ip saddr { 10.0.0.0/16 } accept'* ]]
  [[ "$output" == *'iifname { "docker0", "br-*" } accept'* ]]
  [[ "$output" != *'dport { 80, 443 }'* ]]
}

@test "an application server is provisioned with the backend NGINX and Docker, without PHP or MariaDB" {
  local line
  line="$(grep '^readonly MODULES_APPLICATION=' "${ROOT}/server/bin/server-provision")"
  [[ "$line" == *' nginx docker '* ]]
  [[ "$line" == *' backup '* ]]
  [[ "$line" != *php* && "$line" != *mariadb* && "$line" != *sftp* && "$line" != *quota* && "$line" != *certbot* ]]
  [[ "$line" == *'(repositories '* && "$line" == *' firewall)' ]]
}

@test "Docker comes from Docker's repository for amd64 only and updates automatically" {
  grep -q '^URIs: https://download.docker.com/linux/debian$' "${ROOT}/server/templates/apt/owpanel-docker.sources"
  grep -q '^Architectures: amd64$' "${ROOT}/server/templates/apt/owpanel-docker.sources"
  grep -q '"site=download.docker.com";' "${ROOT}/server/templates/apt/53owpanel-docker-unattended-upgrades"
  # Mailcow servers keep Docker out of the automatic updates (E-215).
  ! grep -q 'docker' "${ROOT}/server/templates/apt/52owpanel-unattended-upgrades"
  python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); assert d["ip"]=="127.0.0.1" and d["live-restore"] is True' \
    "${ROOT}/server/templates/docker/daemon.json"
}

@test "the list of scripts for application servers matches the panel" {
  local name
  for name in $(sed -n '/^readonly OWP_APPLICATION_SCRIPTS=(/,/^)/p' "${ROOT}/server/lib/common.sh" | sed '1d;$d'); do
    [[ "$name" == install || "$name" == setup-agent || "$name" == firewall-rollback ]] && continue
    [ -f "${ROOT}/server/bin/${name}" ]
    grep -q "'${name}'" "${ROOT}/panel/app/Enums/ServerScript.php"
  done
}

@test "an application server joins only a fresh server or itself, and never becomes a website server" {
  # shellcheck source=server/lib/common.sh
  source "${ROOT}/server/lib/common.sh"
  # shellcheck source=server/lib/join.sh
  source "${ROOT}/server/lib/join.sh"
  JOIN_MODE=application
  run join_check_role
  [ "$status" -eq 0 ]
  printf 'ROLE=web\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  run join_check_role
  [ "$status" -ne 0 ]
  [[ "$output" == *"role_mismatch"* ]]
  printf 'ROLE=application\n' >"$OWP_ROLE_FILE"
  JOIN_MODE=web
  run join_check_role
  [ "$status" -ne 0 ]
  [[ "$output" == *"role_mismatch"* ]]
  JOIN_MODE=observed
  run join_check_role
  [ "$status" -ne 0 ]
}

@test "an application server must be amd64" {
  # shellcheck source=server/lib/common.sh
  source "${ROOT}/server/lib/common.sh"
  # shellcheck source=server/lib/join.sh
  source "${ROOT}/server/lib/join.sh"
  dpkg() { printf 'arm64\n'; }
  JOIN_MODE=application
  run join_check_architecture
  [ "$status" -ne 0 ]
  [[ "$output" == *"unsupported_architecture"* ]]
  dpkg() { printf 'amd64\n'; }
  run join_check_architecture
  [ "$status" -eq 0 ]
  # Website servers stay possible on arm64.
  dpkg() { printf 'arm64\n'; }
  JOIN_MODE=web
  run join_check_architecture
  [ "$status" -eq 0 ]
}
