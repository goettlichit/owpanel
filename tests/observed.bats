#!/usr/bin/env bats
# Tests for servers the panel only watches (E-215): the guard in common.sh
# and server/bin/mailcow-update-check. Runs without root; root and the
# Debian check are left out of the copies.

ROOT="${BATS_TEST_DIRNAME}/.."

setup() {
  export OWP_ROLE_FILE="${BATS_TEST_TMPDIR}/role"
  printf 'ROLE=observed\nPRIVATE_NETS=10.0.0.0/16\nPANEL=panel.example.de\n' >"$OWP_ROLE_FILE"
}

copy() {
  sed -e "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" \
    -e 's/^  owp_require_root$/  :/' -e 's/^  owp_check_os$/  :/' \
    "${ROOT}/server/bin/$1" >"${BATS_TEST_TMPDIR}/$1"
}

json() {
  printf '%s' "${lines[-1]}" | python3 -c "import json,sys; d=json.load(sys.stdin); print($1)"
}

# A Mailcow checkout with one commit, and a remote that is ahead or not.
mailcow() {
  export GIT_CONFIG_GLOBAL="${BATS_TEST_TMPDIR}/gitconfig"
  git config --global user.email test@example.invalid
  git config --global user.name test
  git config --global init.defaultBranch master
  REMOTE="${BATS_TEST_TMPDIR}/remote"
  MAILCOW="${BATS_TEST_TMPDIR}/mailcow-dockerized"
  git init -q "$REMOTE"
  git -C "$REMOTE" commit -q --allow-empty -m first
  git -C "$REMOTE" tag 2026-11
  git clone -q "$REMOTE" "$MAILCOW"
  : >"${MAILCOW}/mailcow.conf"
  export OWP_MAILCOW_REMOTE="$REMOTE"
  printf 'ROLE=observed\nAPP=mailcow\nMAILCOW_DIR=%s\n' "$MAILCOW" >"$OWP_ROLE_FILE"
}

@test "scripts that set something up refuse to run on an observed server" {
  local script
  for script in server-provision firewall-rules server-fail2ban server-blocklist site-create db-create gateway-site backup-setup server-ssh server-inventory site-certificates; do
    copy "$script"
    run bash "${BATS_TEST_TMPDIR}/${script}" --help
    [ "$status" -ne 0 ]
    [ "${lines[-1]}" = "{\"ok\":false,\"script\":\"${script}\",\"error\":\"observed_server\"}" ]
  done
}

@test "the scripts for an observed server are not refused there" {
  copy server-detach
  run bash "${BATS_TEST_TMPDIR}/server-detach" --everything
  [ "${lines[-1]}" = '{"ok":false,"script":"server-detach","error":"invalid_arguments"}' ]
  copy mailcow-update-check
  run bash "${BATS_TEST_TMPDIR}/mailcow-update-check" --now
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update-check","error":"invalid_arguments"}' ]
}

@test "the guard leaves other servers alone" {
  printf 'ROLE=web\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  copy server-blocklist
  run bash "${BATS_TEST_TMPDIR}/server-blocklist" --help
  [ "${lines[-1]}" != '{"ok":false,"script":"server-blocklist","error":"observed_server"}' ]
  rm -f "$OWP_ROLE_FILE"
  run bash "${BATS_TEST_TMPDIR}/server-blocklist" --help
  [ "${lines[-1]}" != '{"ok":false,"script":"server-blocklist","error":"observed_server"}' ]
}

@test "the firewall has no rules for an observed server" {
  run bash -c "source '${ROOT}/server/lib/common.sh'; source '${ROOT}/server/lib/firewall.sh'; owp_init test-firewall; owp_firewall_role_rules"
  [ "$status" -ne 0 ]
  [[ "$output" == *'"error":"observed_server"'* ]]
}

@test "the list of scripts for observed servers matches the panel" {
  local name
  for name in $(sed -n '/^readonly OWP_OBSERVED_SCRIPTS=(/,/^)/p' "${ROOT}/server/lib/common.sh" | sed '1d;$d'); do
    [[ "$name" == install || "$name" == setup-agent ]] && continue
    [ -f "${ROOT}/server/bin/${name}" ]
    grep -q "'${name}'" "${ROOT}/panel/app/Enums/ServerScript.php"
  done
}

@test "mailcow-update-check needs Mailcow in the role file" {
  copy mailcow-update-check
  run bash "${BATS_TEST_TMPDIR}/mailcow-update-check"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update-check","error":"not_mailcow"}' ]
  printf 'ROLE=observed\nAPP=mailcow\nMAILCOW_DIR=/opt/../etc\n' >"$OWP_ROLE_FILE"
  run bash "${BATS_TEST_TMPDIR}/mailcow-update-check"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update-check","error":"mailcow_missing"}' ]
  printf 'ROLE=observed\nAPP=mailcow\nMAILCOW_DIR=%s\n' "${BATS_TEST_TMPDIR}/none" >"$OWP_ROLE_FILE"
  run bash "${BATS_TEST_TMPDIR}/mailcow-update-check"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update-check","error":"mailcow_missing"}' ]
}

@test "mailcow-update-check reports up to date when the newest commit is local" {
  mailcow
  copy mailcow-update-check
  run bash "${BATS_TEST_TMPDIR}/mailcow-update-check"
  [ "$status" -eq 0 ]
  [ "$(json 'd["update"], d["branch"], d["installed"]["tag"]')" = "False master 2026-11" ]
  [ "$(json 'd["dir"]')" = "$MAILCOW" ]
  [ "$(json 'd["latest"]')" = "$(git -C "$REMOTE" rev-parse HEAD)" ]
  [ "$(json 'd["installed"]["commit"]')" = "$(git -C "$MAILCOW" rev-parse --short=12 HEAD)" ]
}

@test "mailcow-update-check reports an update and changes nothing" {
  mailcow
  git -C "$REMOTE" commit -q --allow-empty -m second
  before="$(cd "$MAILCOW" && git rev-parse HEAD && git for-each-ref && find . -path ./.git -prune -o -type f -print | sort)"
  copy mailcow-update-check
  run bash "${BATS_TEST_TMPDIR}/mailcow-update-check"
  [ "$status" -eq 0 ]
  [ "$(json 'd["update"]')" = "True" ]
  [ "$(json 'd["latest"]')" = "$(git -C "$REMOTE" rev-parse HEAD)" ]
  after="$(cd "$MAILCOW" && git rev-parse HEAD && git for-each-ref && find . -path ./.git -prune -o -type f -print | sort)"
  [ "$before" = "$after" ]
}

@test "mailcow-update-check says so when GitHub does not answer" {
  mailcow
  export OWP_MAILCOW_REMOTE="${BATS_TEST_TMPDIR}/missing"
  copy mailcow-update-check
  run bash "${BATS_TEST_TMPDIR}/mailcow-update-check"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update-check","error":"mailcow_unreachable"}' ]
}

@test "mailcow-update-check is allowed for the agent" {
  grep -q '/opt/owpanel/bin/mailcow-update-check, ' "${ROOT}/server/templates/sudoers/owpanel-agent"
}
