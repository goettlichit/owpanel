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

# A terminal of its own for update.sh and backup_and_restore.sh restore
# (E-216, E-218): tmux keeps it running when the connection to the panel
# breaks, and the panel types the answers to its questions into it. One
# session at a time; the kind file tells which one runs.
OWP_MAILCOW_RUN="${OWP_MAILCOW_RUN:-/run/owpanel/mailcow}"
OWP_TMUX="${OWP_TMUX:-tmux}"
readonly OWP_MAILCOW_SOCKET="owpanel-mailcow"
readonly OWP_MAILCOW_SESSION="mailcow"
# As wide as the terminal in the panel (COLUMNS in resources/js/terminal.js).
readonly OWP_MAILCOW_COLUMNS=120

mailcow_tmux() {
  "$OWP_TMUX" -L "$OWP_MAILCOW_SOCKET" "$@"
}

mailcow_running() {
  mailcow_tmux has-session -t "$OWP_MAILCOW_SESSION" 2>/dev/null
}

# update or restore, or nothing.
mailcow_session_kind() {
  head -c 16 "${OWP_MAILCOW_RUN}/kind" 2>/dev/null | tr -dc '[:lower:]' || true
}

mailcow_require_session_tools() {
  command -v "$OWP_TMUX" >/dev/null 2>&1 || owp_die "tmux_missing" "tmux is missing; install it with apt install tmux"
  command -v script >/dev/null 2>&1 || owp_die "${1}" "script (util-linux) is missing"
}

# Starts a command in a detached tmux session. script(1) gives it a
# terminal of its own and writes everything it shows to the log; the exit
# code lands in a file of its own. The panel shows the log in a terminal
# with colours (E-276). Docker stays with plain lines: its moving progress
# bars redraw the screen many times a second and would fill the log. No
# pagers: nobody can press their keys, and less could start a shell.
# Usage: mailcow_session_start <kind> <directory> <command> [NAME=value ...]
# How Mailcow calls Compose: native (docker compose) or standalone
# (docker-compose); empty when neither is there.
mailcow_compose_version() {
  if docker compose version >/dev/null 2>&1; then
    printf 'native\n'
  elif command -v docker-compose >/dev/null 2>&1; then
    printf 'standalone\n'
  fi
}

mailcow_session_start() {
  local kind="$1" dir="$2" run="$3" log="${OWP_MAILCOW_RUN}/session.log" rc="${OWP_MAILCOW_RUN}/session.rc" command pair
  local -a env=(-e PAGER=cat -e GIT_PAGER=cat -e SYSTEMD_PAGER=cat -e LESSSECURE=1 -e COMPOSE_PROGRESS=plain -e COMPOSE_ANSI=never -e BUILDKIT_PROGRESS=plain)
  shift 3
  for pair in "$@"; do
    env+=(-e "$pair")
  done
  install -d -m 0700 "$OWP_MAILCOW_RUN"
  rm -f "$rc"
  : >"$log"
  chmod 0600 "$log"
  printf '%s\n' "$kind" >"${OWP_MAILCOW_RUN}/kind"
  # tmux sets TERM itself, so it is set behind it.
  command="TERM=xterm-256color script -q -f -e -c $(printf '%q' "$run") $(printf '%q' "$log"); echo \$? > $(printf '%q' "$rc")"
  mailcow_tmux new-session -d -s "$OWP_MAILCOW_SESSION" -x "$OWP_MAILCOW_COLUMNS" -y 32 -c "$dir" "${env[@]}" "$command"
}

# Passes the log on from its start until the command has ended; dies with
# the given error code unless it ended with 0. A given directory is removed
# once the command has ended, also when it failed; never while it runs.
# Usage: mailcow_session_follow <name for messages> <error code> [directory]
mailcow_session_follow() {
  local name="$1" error="$2" remove="${3:-}" log="${OWP_MAILCOW_RUN}/session.log" rc="${OWP_MAILCOW_RUN}/session.rc" pid code
  pid="$(mailcow_tmux display-message -p -t "$OWP_MAILCOW_SESSION" '#{pane_pid}' 2>/dev/null || true)"
  # The first line is the one script(1) writes about itself.
  for _ in 1 2 3 4 5 6 7 8 9 10; do
    [[ -s "$log" ]] && break
    sleep 0.2
  done
  if [[ "$pid" =~ ^[0-9]+$ ]]; then
    tail -n +2 -s 1 -f --pid="$pid" "$log" 2>/dev/null || true
  else
    tail -n +2 "$log" 2>/dev/null || true
  fi
  printf '\n'
  # The exit code follows right after the end of script(1).
  for _ in 1 2 3 4 5; do
    [[ -s "$rc" ]] && break
    sleep 1
  done
  code="$(head -c 8 "$rc" 2>/dev/null | tr -dc '0-9' || true)"
  [[ -z "$remove" ]] || rm -rf -- "$remove"
  [[ -n "$code" ]] || owp_die "$error" "${name} ended without an exit code"
  [[ "$code" -eq 0 ]] || owp_die "$error" "${name} ended with exit code ${code}"
}
