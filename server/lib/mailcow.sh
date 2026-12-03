# shellcheck shell=bash
# Mailcow on an observed server (E-189, E-215, E-216): the directory from
# the role file and git without anything from its configuration that could
# run a program. Used by mailcow-update-check and mailcow-update.

# The directory from the role file: absolute, without "..", a real
# directory with mailcow.conf and a git checkout. Sets MAILCOW_DIR.
mailcow_dir() {
  [[ "$(owp_role_value APP)" == mailcow ]] || owp_die "not_mailcow" "no Mailcow is known on this server"
  MAILCOW_DIR="$(owp_role_value MAILCOW_DIR)"
  [[ "$MAILCOW_DIR" =~ ^/[A-Za-z0-9._/-]{1,200}$ && "$MAILCOW_DIR" != *..* ]] \
    || owp_die "mailcow_missing" "invalid Mailcow directory in ${OWP_ROLE_FILE}"
  [[ -d "$MAILCOW_DIR" && ! -L "$MAILCOW_DIR" && -f "${MAILCOW_DIR}/mailcow.conf" && -e "${MAILCOW_DIR}/.git" ]] \
    || owp_die "mailcow_missing" "${MAILCOW_DIR} holds no Mailcow installation"
}

# git in the Mailcow directory: no hooks, no fsmonitor, no pager.
mailcow_git() {
  git -C "$MAILCOW_DIR" -c safe.directory="$MAILCOW_DIR" -c core.hooksPath=/dev/null \
    -c core.fsmonitor=false --no-pager "$@"
}
