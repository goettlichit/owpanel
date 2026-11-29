#!/usr/bin/env bats
# Tests for server/bin/site-inventory and server/lib/inventory.sh
# (milestone 5.1b): what the panel compares after moving a website.
# Counting the rows needs MariaDB and is tested on a VM.

ROOT="${BATS_TEST_DIRNAME}/.."

setup() {
  SCRIPT="${BATS_TEST_TMPDIR}/site-inventory"
  sed "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" "${ROOT}/server/bin/site-inventory" >"$SCRIPT"
  source "${ROOT}/server/lib/common.sh"
  source "${ROOT}/server/lib/inventory.sh"
}

@test "site-inventory checks the user before anything else" {
  run bash "$SCRIPT"
  [[ "${lines[-1]}" == *'"error":"invalid_arguments"'* ]]
  run bash "$SCRIPT" --user root
  [[ "${lines[-1]}" == *'"error":"invalid_user"'* ]]
  run bash "$SCRIPT" --user ow10000
  [[ "${lines[-1]}" == *'"error":"reserved_user"'* ]]
  run bash "$SCRIPT" --user ow38217 --all
  [[ "${lines[-1]}" == *'"error":"invalid_arguments"'* ]]
}

@test "files and bytes count files and symlinks, not folders" {
  local dir="${BATS_TEST_TMPDIR}/htdocs"
  mkdir -p "${dir}/public/empty"
  printf 'hello' >"${dir}/public/index.php"
  printf '12345678' >"${dir}/.htaccess"
  ln -s index.php "${dir}/public/link"
  run owp_inventory_files "$dir"
  [ "$output" = "3 22" ]

  run owp_inventory_files "${dir}/public/empty"
  [ "$output" = "0 0" ]
}

@test "table names go to hex and back unchanged" {
  [ "$(owp_hex 'wp_posts')" = "77705f706f737473" ]
  [ "$(owp_unhex 77705f706f737473)" = "wp_posts" ]
  [ "$(owp_unhex "$(owp_hex 'odd`name "x"')")" = 'odd`name "x"' ]
  run owp_unhex 7
  [ "$status" -eq 1 ]
  run owp_unhex 'zz'
  [ "$status" -eq 1 ]
}

@test "site-inventory is allowed for the agent" {
  grep -q '/opt/owpanel/bin/site-inventory' "${ROOT}/server/templates/sudoers/owpanel-agent"
}

@test "site-delete can leave the gateway part alone" {
  grep -q -- '--backend-only' "${ROOT}/server/bin/site-delete"
  # Configuration, certificate and access log of the gateway stay.
  run grep -c 'backend_only" -eq 1 ]] ||\|backend_only" -eq 0 ]]' "${ROOT}/server/bin/site-delete"
  [ "$output" -ge 3 ]
}

@test "all backups of a website are deleted, other websites stay (E-204)" {
  local bin="${BATS_TEST_TMPDIR}/bin"
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup"
  mkdir -p "$bin" "$OWP_BACKUP_DIR"
  printf 'sftp:test:/restic\n' >"${OWP_BACKUP_DIR}/repository"
  # Lists only snapshots tagged with the website; records what is forgotten.
  cat >"${bin}/restic" <<'STUB'
#!/usr/bin/env bash
case " $* " in
  *" snapshots --json --tag site:ow38217 "*)
    [[ -n "${EMPTY:-}" ]] && { echo '[]'; exit 0; }
    printf '[{"tree":"%s","id":"%s"},{"parent":"%s","id":"%s"}]\n' \
      "$(printf 'c%.0s' {1..64})" "$(printf 'a%.0s' {1..64})" "$(printf 'a%.0s' {1..64})" "$(printf 'b%.0s' {1..64})" ;;
  *" forget --quiet --prune "*) shift 3; echo "$*" >"${FORGOTTEN}" ;;
  *) echo "unexpected: $*" >&2; exit 1 ;;
esac
STUB
  chmod +x "${bin}/restic"
  export FORGOTTEN="${BATS_TEST_TMPDIR}/forgotten"
  run bash -c "source '${ROOT}/server/lib/common.sh'; source '${ROOT}/server/lib/backup.sh'
    OWP_RESTIC_BIN='${bin}/restic'; owp_backup_forget_site ow38217; echo \"removed=\${OWP_BACKUPS_REMOVED}\""
  [ "$status" -eq 0 ]
  [ "${lines[-1]}" = "removed=2" ]
  [ "$(cat "$FORGOTTEN")" = "--quiet --prune $(printf 'a%.0s' {1..64}) $(printf 'b%.0s' {1..64})" ]

  rm -f "$FORGOTTEN"
  EMPTY=1 run bash -c "source '${ROOT}/server/lib/common.sh'; source '${ROOT}/server/lib/backup.sh'
    OWP_RESTIC_BIN='${bin}/restic'; owp_backup_forget_site ow38217; echo \"removed=\${OWP_BACKUPS_REMOVED}\""
  [ "$status" -eq 0 ]
  [ "${lines[-1]}" = "removed=0" ]
  [ ! -e "$FORGOTTEN" ]
  grep -q -- '--backups)' "${ROOT}/server/bin/site-delete"
}
