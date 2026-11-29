# shellcheck shell=bash
# Shared parts of the restic backups (E-096). Everything lives below
# /etc/owpanel/backup, readable by root only: the SSH key for the Storage
# Box, its host key, the SSH configuration, the repository address and the
# repository password.

# Tests point this elsewhere; sudo drops it.
OWP_BACKUP_DIR="${OWP_BACKUP_DIR:-/etc/owpanel/backup}"
# Database dumps are written here for the length of one backup.
OWP_BACKUP_STAGING="${OWP_BACKUP_STAGING:-/var/backups/owpanel}"
OWP_RESTIC_BIN="${OWP_RESTIC_BIN:-restic}"
# Alias in the SSH configuration; restic connects through it.
# shellcheck disable=SC2034  # used by backup-setup
readonly OWP_BACKUP_HOST_ALIAS="owpanel-backup"

owp_backup_valid_host() {
  [[ ${#1} -le 253 && "$1" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]]
}

# Hetzner Storage Box account or sub-account: u123456 or u123456-sub1.
owp_backup_valid_account() {
  [[ "$1" =~ ^u[0-9]{3,10}(-sub[0-9]{1,4})?$ ]]
}

# Relative path on the Storage Box: segments of letters, digits, - and _.
owp_backup_valid_path() {
  [[ ${#1} -le 200 && "$1" =~ ^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$ ]]
}

owp_backup_configured() {
  [[ -f "${OWP_BACKUP_DIR}/repository" && -f "${OWP_BACKUP_DIR}/repo-password" && -f "${OWP_BACKUP_DIR}/ssh_config" ]]
}

owp_require_backup() {
  owp_backup_configured || owp_die "backup_not_configured" "the backup target is not set up on this server"
  command -v "$OWP_RESTIC_BIN" >/dev/null 2>&1 || owp_die "restic_not_installed" "restic is missing; run the base setup again"
}

# Runs restic against the configured repository. stdout stays with restic.
#
# The Storage Box sometimes refuses new SFTP sessions for a few seconds,
# e.g. while Hetzner adds or removes a subaccount (E-202, E-203). restic then
# fails before it touches the repository; such a failure is tried again up to
# three times. Everything else fails at once.
owp_restic() {
  local err attempt=1 status
  err="$(mktemp)"
  while :; do
    status=0
    RESTIC_REPOSITORY="$(<"${OWP_BACKUP_DIR}/repository")" \
      RESTIC_PASSWORD_FILE="${OWP_RESTIC_PASSWORD_FILE:-${OWP_BACKUP_DIR}/repo-password}" \
      RESTIC_CACHE_DIR="${OWP_BACKUP_DIR}/cache" \
      "$OWP_RESTIC_BIN" -o sftp.args="-F ${OWP_BACKUP_DIR}/ssh_config" "$@" 2>"$err" || status=$?
    if ((status != 0 && attempt < 4)) \
      && grep -q 'unable to open repository\|unable to start the sftp session' "$err"; then
      owp_warn "storage box not reachable, trying again (${attempt}/3)"
      attempt=$((attempt + 1))
      sleep "${OWP_RESTIC_RETRY_SECONDS:-15}"
      continue
    fi
    break
  done
  cat "$err" >&2
  rm -f -- "$err"
  return "$status"
}

# Deletes every backup of one website from the repository of this server
# (E-204): when the website is deleted, or once a move left a checked copy
# on the new server. Sets OWP_BACKUPS_REMOVED; returns 1 if restic failed,
# with the reason in ${OWP_TMPDIR}/restic.err.
# Usage: owp_backup_forget_site <owNNNNN>
owp_backup_forget_site() {
  local user="$1" ids
  OWP_BACKUPS_REMOVED=0
  owp_tmpdir
  owp_restic snapshots --json --tag "site:${user}" >"${OWP_TMPDIR}/snapshots.json" 2>"${OWP_TMPDIR}/restic.err" || return 1
  mapfile -t ids < <({ grep -o '"id":"[0-9a-f]\{64\}"' "${OWP_TMPDIR}/snapshots.json" || true; } | sed 's/"id":"\([0-9a-f]*\)"/\1/')
  ((${#ids[@]} > 0)) || return 0
  owp_restic forget --quiet --prune "${ids[@]}" >/dev/null 2>"${OWP_TMPDIR}/restic.err" || return 1
  # shellcheck disable=SC2034 # read by the calling script
  OWP_BACKUPS_REMOVED=${#ids[@]}
}

# How many backups of a list (restic snapshots --json) are not in another
# one. A backup counts as there when the other list holds it, or a copy of
# the same original: restic keeps the original of a copy when it copies the
# copy again, so a website that moves a second time brings copies whose
# original is not the backup they were copied from.
# Usage: owp_backup_missing <source.json> <target.json>
owp_backup_missing() {
  jq --slurpfile target "$2" \
    '[($target[0] // [])[] | .id, (.original // empty)] as $have
     | [(. // [])[] | select((.original // .id) as $id | $have | index($id) | not)] | length' \
    "$1"
}
