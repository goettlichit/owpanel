#!/usr/bin/env bats
# Tests for the Mailcow backup (E-218): mailcow-backup, mailcow-backups and
# mailcow-restore against a local restic repository and a stub of
# Mailcow's backup_and_restore.sh. Runs without root; root, the Debian
# check and the lock are left out of the copies.

ROOT="${BATS_TEST_DIRNAME}/.."

setup() {
  local script
  for script in mailcow-backup mailcow-backups mailcow-restore mailcow-update; do
    sed -e "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" \
      -e 's/^  owp_require_root$/  :/' -e 's/^  owp_check_os$/  :/' -e 's/^ *owp_lock [0-9]*$/  :/' \
      "${ROOT}/server/bin/${script}" >"${BATS_TEST_TMPDIR}/${script}"
  done
  MAILCOW="${BATS_TEST_TMPDIR}/mailcow-dockerized"
  mkdir -p "${MAILCOW}/.git" "${MAILCOW}/helper-scripts"
  printf 'MAILCOW_HOSTNAME=mail.example.org\nDOCKER_COMPOSE_VERSION=native\n' >"${MAILCOW}/mailcow.conf"
  # Like Mailcow's script: a folder mailcow-<date> with mailcow.conf and one
  # archive per part; a restore asks for the restore point.
  cat >"${MAILCOW}/helper-scripts/backup_and_restore.sh" <<'STUB'
#!/bin/bash
[[ -n "$MAILCOW_BACKUP_LOCATION" ]] || { read -r -p "Backup location: " x; exit 1; }
case "$1" in
  backup)
    [[ "$2" == all && "$(stat -c %a "$MAILCOW_BACKUP_LOCATION")" == 755 ]] || exit 1
    dir="${MAILCOW_BACKUP_LOCATION}/mailcow-2026-12-04-10-00-00"
    mkdir -p "$dir" && echo "conf" >"${dir}/mailcow.conf" && echo "mail" >"${dir}/backup_vmail.tar.zst"
    echo "Using ${THREADS} Thread(s) for this run."
    ;;
  restore)
    # Like Mailcow: the value comes from mailcow.conf, the environment does not count.
    DOCKER_COMPOSE_VERSION=""
    source "$(dirname "$0")/../mailcow.conf"
    [[ "$DOCKER_COMPOSE_VERSION" == native || "$DOCKER_COMPOSE_VERSION" == standalone ]] \
      || { echo "Can not read DOCKER_COMPOSE_VERSION variable from mailcow.conf!"; exit 1; }
    ls "$MAILCOW_BACKUP_LOCATION"
    read -r -p "Select a restore point: " point
    echo "point=${point}"
    cat "${MAILCOW_BACKUP_LOCATION}"/mailcow-*/backup_vmail.tar.zst
    [[ "$point" == 1 ]]
    ;;
esac
STUB
  chmod +x "${MAILCOW}/helper-scripts/backup_and_restore.sh"

  export OWP_ROLE_FILE="${BATS_TEST_TMPDIR}/role"
  printf 'ROLE=observed\nAPP=mailcow\nMAILCOW_DIR=%s\n' "$MAILCOW" >"$OWP_ROLE_FILE"
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup"
  export OWP_MAILCOW_BACKUP_ROOT="${BATS_TEST_TMPDIR}/backups"
  export OWP_MAILCOW_BACKUP_SIZE="${BATS_TEST_TMPDIR}/state/mailcow-backup.size"
  export OWP_MAILCOW_RUN="${BATS_TEST_TMPDIR}/run"
  # A Unix socket path has at most 107 characters.
  TMUX_TMPDIR="$(mktemp -d /tmp/owp-tmux.XXXXXX)"
  export TMUX_TMPDIR
}

teardown() {
  tmux -L owpanel-mailcow kill-server 2>/dev/null || true
  rm -rf "$TMUX_TMPDIR"
}

# A local restic repository in place of the Storage Box.
repository() {
  command -v restic >/dev/null 2>&1 || skip "restic is missing"
  mkdir -p "$OWP_BACKUP_DIR"
  printf '%s\n' "${BATS_TEST_TMPDIR}/repo" >"${OWP_BACKUP_DIR}/repository"
  printf 'secret-for-tests\n' >"${OWP_BACKUP_DIR}/repo-password"
  : >"${OWP_BACKUP_DIR}/ssh_config"
  RESTIC_PASSWORD_FILE="${OWP_BACKUP_DIR}/repo-password" restic init --repo "${BATS_TEST_TMPDIR}/repo" >/dev/null 2>&1
}

json() {
  printf '%s' "${lines[-1]}" | python3 -c "import json,sys; d=json.load(sys.stdin); print($1)"
}

@test "mailcow-backup and mailcow-restore check their arguments" {
  run bash "${BATS_TEST_TMPDIR}/mailcow-backup" --keep-daily 0
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-backup","error":"invalid_arguments"}' ]
  run bash "${BATS_TEST_TMPDIR}/mailcow-backup" --keep-weekly '4;id'
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-backup","error":"invalid_arguments"}' ]
  run bash "${BATS_TEST_TMPDIR}/mailcow-restore" --snapshot 'abc;id'
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-restore","error":"invalid_arguments"}' ]
  run bash "${BATS_TEST_TMPDIR}/mailcow-restore"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-restore","error":"invalid_arguments"}' ]
  run bash "${BATS_TEST_TMPDIR}/mailcow-backups" --all
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-backups","error":"invalid_arguments"}' ]
}

@test "mailcow-backup needs the backup target and Mailcow" {
  run bash "${BATS_TEST_TMPDIR}/mailcow-backup"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-backup","error":"backup_not_configured"}' ]
  repository
  printf 'ROLE=observed\n' >"$OWP_ROLE_FILE"
  run bash "${BATS_TEST_TMPDIR}/mailcow-backup"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-backup","error":"not_mailcow"}' ]
}

@test "mailcow-backup puts Mailcow's backup into the repository and keeps nothing locally" {
  repository
  run bash "${BATS_TEST_TMPDIR}/mailcow-backup" --manual
  [ "$status" -eq 0 ] || { printf '%s\n' "$output"; false; }
  [ "$(json 'd["ok"], d["kind"], len(d["snapshot"])')" = "True manual 8" ]
  [ "$(json 'd["bytes"] > 0')" = "True" ]
  [[ "$output" == *"Thread(s) for this run"* ]]
  [ ! -e "${OWP_MAILCOW_BACKUP_ROOT}/backup" ]
  [ "$(stat -c %a "$OWP_MAILCOW_BACKUP_ROOT")" = 700 ]
  [ -s "$OWP_MAILCOW_BACKUP_SIZE" ]
  run env RESTIC_PASSWORD_FILE="${OWP_BACKUP_DIR}/repo-password" restic --repo "${BATS_TEST_TMPDIR}/repo" snapshots --json --tag mailcow,manual
  [[ "$output" == *"mailcow-2026-12-04-10-00-00"* ]]

  run bash "${BATS_TEST_TMPDIR}/mailcow-backups"
  [ "$status" -eq 0 ]
  [ "$(json 'len(d["snapshots"]), d["snapshots"][0]["kind"]')" = "1 manual" ]
}

@test "mailcow-backups lists like backup-list.php" {
  command -v php >/dev/null 2>&1 || skip "php is missing"
  command -v jq >/dev/null 2>&1 || skip "jq is missing"
  fixture='[{"id":"aaaaaaaa11111111aaaaaaaa11111111aaaaaaaa11111111aaaaaaaa11111111","time":"2026-11-10T02:30:00Z","tags":["mailcow","schedule"],"paths":["/secret"],"summary":{"total_bytes_processed":2048,"data_added":512}},
 {"id":"bbbbbbbb22222222bbbbbbbb22222222bbbbbbbb22222222bbbbbbbb22222222","time":"2026-11-11T09:00:00Z","tags":["mailcow","manual"]},
 {"id":"not-an-id","time":"x"}]'
  filter="$(sed -n "/^readonly LIST_FILTER='/,/^'$/p" "${ROOT}/server/bin/mailcow-backups" | sed '1s/^readonly LIST_FILTER=.//; $d')"
  [ "$(printf '%s' "$fixture" | jq -c "$filter")" = "$(printf '%s' "$fixture" | php -n "${ROOT}/server/lib/backup-list.php")" ]
}

@test "mailcow-restore brings the backup back and runs the restore with the panel's answers" {
  command -v tmux >/dev/null 2>&1 || skip "tmux is missing"
  repository
  run bash "${BATS_TEST_TMPDIR}/mailcow-backup"
  [ "$status" -eq 0 ] || { printf '%s\n' "$output"; false; }
  snapshot="$(json 'd["snapshot"]')"
  # An empty value as generate_config.sh leaves it with Compose 5 (E-218).
  if docker compose version >/dev/null 2>&1; then
    sed -i 's/^DOCKER_COMPOSE_VERSION=.*/DOCKER_COMPOSE_VERSION=/' "${MAILCOW}/mailcow.conf"
  fi

  (
    for _ in $(seq 1 100); do
      grep -q 'Select a restore point' "${OWP_MAILCOW_RUN}/session.log" 2>/dev/null && break
      sleep 0.1
    done
    printf '1\n' | bash "${BATS_TEST_TMPDIR}/mailcow-update" --answer >"${BATS_TEST_TMPDIR}/answer.out"
  ) 3>&- &
  run bash "${BATS_TEST_TMPDIR}/mailcow-restore" --snapshot "$snapshot" 3>&-
  wait
  [ "$status" -eq 0 ]
  [ "${lines[-1]}" = '{"ok":true,"script":"mailcow-restore","exit_code":0}' ]
  [[ "$output" == *"mailcow-2026-12-04-10-00-00"* ]]
  [[ "$output" == *"point=1"* ]]
  [[ "$output" == *"mail"* ]]
  grep -qx 'DOCKER_COMPOSE_VERSION=native' "${MAILCOW}/mailcow.conf"
  grep -qx 'MAILCOW_HOSTNAME=mail.example.org' "${MAILCOW}/mailcow.conf"
  [ ! -e "${OWP_MAILCOW_BACKUP_ROOT}/restore" ]
  [ ! -e "${OWP_MAILCOW_BACKUP_ROOT}/fetch" ]
}

@test "a failed restore leaves no backup behind on the server" {
  command -v tmux >/dev/null 2>&1 || skip "tmux is missing"
  repository
  run bash "${BATS_TEST_TMPDIR}/mailcow-backup"
  [ "$status" -eq 0 ] || { printf '%s\n' "$output"; false; }
  snapshot="$(json 'd["snapshot"]')"

  (
    for _ in $(seq 1 100); do
      grep -q 'Select a restore point' "${OWP_MAILCOW_RUN}/session.log" 2>/dev/null && break
      sleep 0.1
    done
    printf '2\n' | bash "${BATS_TEST_TMPDIR}/mailcow-update" --answer >/dev/null
  ) 3>&- &
  run bash "${BATS_TEST_TMPDIR}/mailcow-restore" --snapshot "$snapshot" 3>&-
  wait
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-restore","error":"mailcow_restore_failed"}' ]
  [[ "$output" == *"point=2"* ]]
  [ ! -e "${OWP_MAILCOW_BACKUP_ROOT}/restore" ]
  [ ! -e "${OWP_MAILCOW_BACKUP_ROOT}/fetch" ]
}

@test "the Mailcow update does not follow a running restore" {
  command -v tmux >/dev/null 2>&1 || skip "tmux is missing"
  mkdir -p "$OWP_MAILCOW_RUN"
  printf 'restore\n' >"${OWP_MAILCOW_RUN}/kind"
  tmux -L owpanel-mailcow new-session -d -s mailcow "sleep 30" 3>&-
  run bash "${BATS_TEST_TMPDIR}/mailcow-update" --run 3>&-
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-update","error":"mailcow_busy"}' ]
  repository
  run bash "${BATS_TEST_TMPDIR}/mailcow-backup"
  [ "${lines[-1]}" = '{"ok":false,"script":"mailcow-backup","error":"mailcow_busy"}' ]
}
