#!/usr/bin/env bats
# Tests for servers the panel only watches (E-215, E-216): the guard in
# common.sh, the firewall rules, mailcow-update-check and mailcow-update. Runs without root; root and the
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
  for script in site-create db-create gateway-site site-backup panel-backup server-inventory site-certificates server-timezone; do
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

@test "the firewall of an observed server opens SSH, the private network and Docker's bridges" {
  run bash -c "source '${ROOT}/server/lib/common.sh'; source '${ROOT}/server/lib/firewall.sh'; owp_init firewall-rules; owp_firewall_role_rules"
  [ "$status" -eq 0 ]
  [[ "$output" == *'ip saddr { 10.0.0.0/16 } accept'* ]]
  [[ "$output" == *'iifname { "docker0", "br-*" } accept'* ]]
  [[ "$output" != *'dport { 80, 443 }'* ]]
  printf 'ROLE=web\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  run bash -c "source '${ROOT}/server/lib/common.sh'; source '${ROOT}/server/lib/firewall.sh'; owp_init firewall-rules; owp_firewall_role_rules"
  [[ "$output" != *'docker0'* ]]
}

@test "an observed server is provisioned with updates, fail2ban and firewall only" {
  grep -q '^readonly MODULES_OBSERVED=(updates backup fail2ban firewall)$' "${ROOT}/server/bin/server-provision"
  grep -q '^\[sshd\]$' "${ROOT}/server/templates/fail2ban/owpanel-observed.local"
  ! grep -q 'owpanel-hidden' "${ROOT}/server/templates/fail2ban/owpanel-observed.local"
}

@test "the list of scripts for observed servers matches the panel" {
  local name
  for name in $(sed -n '/^readonly OWP_OBSERVED_SCRIPTS=(/,/^)/p' "${ROOT}/server/lib/common.sh" | sed '1d;$d'); do
    [[ "$name" == install || "$name" == setup-agent || "$name" == firewall-rollback ]] && continue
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

@test "mailcow-update-check and mailcow-update are allowed for the agent" {
  grep -q '/opt/owpanel/bin/mailcow-update-check, ' "${ROOT}/server/templates/sudoers/owpanel-agent"
  grep -q '/opt/owpanel/bin/mailcow-update, ' "${ROOT}/server/templates/sudoers/owpanel-agent"
}

# A Mailcow directory with an update.sh that asks once and ends with the
# answer as its exit code: y gives 0, anything else 1.
update_stub() {
  MAILCOW="${BATS_TEST_TMPDIR}/mailcow-dockerized"
  mkdir -p "${MAILCOW}/.git"
  : >"${MAILCOW}/mailcow.conf"
  cat >"${MAILCOW}/update.sh" <<'STUB'
#!/bin/bash
echo "Checking for updates"
read -r -p "Are you sure you want to update mailcow: dockerized? [y/N] " response
echo "answer=${response}"
[[ "$response" == y ]]
STUB
  chmod +x "${MAILCOW}/update.sh"
  printf 'ROLE=observed\nAPP=mailcow\nMAILCOW_DIR=%s\n' "$MAILCOW" >"$OWP_ROLE_FILE"
  export OWP_MAILCOW_RUN="${BATS_TEST_TMPDIR}/run"
  # A Unix socket path has at most 107 characters; the test directory of
  # bats can be longer.
  TMUX_TMPDIR="$(mktemp -d /tmp/owp-tmux.XXXXXX)"
  export TMUX_TMPDIR
  copy mailcow-update
}

answer() {
  local i
  # Wait for the question, then answer.
  for i in $(seq 1 50); do
    grep -q 'y/N' "${OWP_MAILCOW_RUN}/session.log" 2>/dev/null && break
    sleep 0.1
  done
  printf '%s\n' "$1" | bash "${BATS_TEST_TMPDIR}/mailcow-update" --answer
}

teardown() {
  if [[ -n "${TMUX_TMPDIR:-}" && "$TMUX_TMPDIR" == /tmp/owp-tmux.* ]]; then
    tmux -L owpanel-mailcow kill-server 2>/dev/null || true
    rm -rf "$TMUX_TMPDIR"
  fi
}

@test "mailcow-update runs update.sh in its own terminal and passes the answer on" {
  command -v tmux >/dev/null 2>&1 || skip "tmux is missing"
  update_stub
  ( sleep 0.3; answer y >"${BATS_TEST_TMPDIR}/answer.out" ) 3>&- &
  # The tmux server must not keep the output channel of bats open.
  run bash "${BATS_TEST_TMPDIR}/mailcow-update" --run 3>&-
  wait
  [ "$status" -eq 0 ]
  [ "${lines[-1]}" = '{"ok":true,"script":"mailcow-update","exit_code":0}' ]
  [[ "$output" == *"Checking for updates"* ]]
  [[ "$output" == *"answer=y"* ]]
  [ "$(tail -n 1 "${BATS_TEST_TMPDIR}/answer.out")" = '{"ok":true,"script":"mailcow-update","sent":true}' ]
}

@test "mailcow-update reports a failed update.sh" {
  command -v tmux >/dev/null 2>&1 || skip "tmux is missing"
  update_stub
  ( sleep 0.3; answer n >/dev/null ) 3>&- &
  # The tmux server must not keep the output channel of bats open.
  run bash "${BATS_TEST_TMPDIR}/mailcow-update" --run 3>&-
  wait
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update","error":"mailcow_update_failed"}' ]
}

@test "mailcow-update takes only a short printable answer, and only while update.sh runs" {
  update_stub
  run bash -c "printf 'y\n' | bash '${BATS_TEST_TMPDIR}/mailcow-update' --answer"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update","error":"mailcow_update_not_running"}' ]
  run bash -c "printf 'y\033[A\n' | bash '${BATS_TEST_TMPDIR}/mailcow-update' --answer"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update","error":"invalid_answer"}' ]
  run bash -c "head -c 300 /dev/zero | tr '\\0' y | bash '${BATS_TEST_TMPDIR}/mailcow-update' --answer"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update","error":"invalid_answer"}' ]
  run bash "${BATS_TEST_TMPDIR}/mailcow-update" --start
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update","error":"invalid_arguments"}' ]
}

@test "mailcow-update sends Ctrl+C to a running update.sh only" {
  command -v tmux >/dev/null 2>&1 || skip "tmux is missing"
  update_stub
  run bash "${BATS_TEST_TMPDIR}/mailcow-update" --interrupt
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update","error":"mailcow_update_not_running"}' ]
  (
    for _ in $(seq 1 50); do
      grep -q 'y/N' "${OWP_MAILCOW_RUN}/session.log" 2>/dev/null && break
      sleep 0.1
    done
    bash "${BATS_TEST_TMPDIR}/mailcow-update" --interrupt >"${BATS_TEST_TMPDIR}/interrupt.out"
  ) 3>&- &
  run bash "${BATS_TEST_TMPDIR}/mailcow-update" --run 3>&-
  wait
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update","error":"mailcow_update_failed"}' ]
  [[ "$output" != *"answer="* ]]
  [ "$(tail -n 1 "${BATS_TEST_TMPDIR}/interrupt.out")" = '{"ok":true,"script":"mailcow-update","sent":true}' ]
}

@test "the terminal of update.sh has colours, no pager and the width of the panel" {
  command -v tmux >/dev/null 2>&1 || skip "tmux is missing"
  update_stub
  cat >"${MAILCOW}/update.sh" <<'STUB'
#!/bin/bash
echo "term=${TERM} pager=${PAGER},${GIT_PAGER} secure=${LESSSECURE} size=$(stty size)"
STUB
  run bash "${BATS_TEST_TMPDIR}/mailcow-update" --run 3>&-
  [ "$status" -eq 0 ]
  [[ "$output" == *"term=xterm-256color pager=cat,cat secure=1 size="*" 120"* ]]
  [[ "$output" != *"Script started"* ]]
  grep -q '^const COLUMNS = 120;$' "${ROOT}/panel/resources/js/terminal.js"
}
