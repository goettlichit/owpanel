# shellcheck shell=bash
# Time of the automatic updates (E-274). Sourced, never executed.

# Tests point this elsewhere.
OWP_SYSTEMD_DIR="${OWP_SYSTEMD_DIR:-/etc/systemd/system}"

# Debian fetches the package lists at a random time of the day and installs
# only the next morning, so found updates wait for hours. These drop-ins let
# both run together at about 5 o'clock: the installing service pulls in the
# fetching one and waits for it. Both timers stay, other tools expect them.
#
# Usage: owp_updates_schedule <templates-directory>
# Repeatable. Puts back the previous files if systemd does not take the new
# ones. A stopped timer (paused by the installer) stays stopped.
owp_updates_schedule() {
  local templates="$1" work unit source changed=0
  local -A sources=(
    [apt-daily.timer]=owpanel-updates-timer.conf
    [apt-daily-upgrade.timer]=owpanel-updates-timer.conf
    [apt-daily-upgrade.service]=owpanel-updates-service.conf
  )
  for unit in "${!sources[@]}"; do
    cmp -s "${templates}/systemd/${sources[$unit]}" "${OWP_SYSTEMD_DIR}/${unit}.d/owpanel.conf" || changed=1
  done
  if ((changed == 0)); then
    owp_log "unchanged: time of the automatic updates"
    return 0
  fi

  work="$(mktemp -d)" || return 1
  for unit in "${!sources[@]}"; do
    source="${OWP_SYSTEMD_DIR}/${unit}.d/owpanel.conf"
    [[ ! -f "$source" ]] || cp -p "$source" "${work}/${unit}"
    install -d -m 0755 "${OWP_SYSTEMD_DIR}/${unit}.d"
    install -m 0644 "${templates}/systemd/${sources[$unit]}" "$source"
  done

  if systemctl daemon-reload && owp_updates_scheduled \
    && systemctl try-restart apt-daily.timer apt-daily-upgrade.timer; then
    rm -rf "$work"
    owp_log "automatic updates: search and install daily at about 5 o'clock"
    return 0
  fi

  owp_warn "rolling back the time of the automatic updates"
  for unit in "${!sources[@]}"; do
    source="${OWP_SYSTEMD_DIR}/${unit}.d/owpanel.conf"
    if [[ -f "${work}/${unit}" ]]; then cp -p "${work}/${unit}" "$source"; else rm -f "$source"; fi
  done
  rm -rf "$work"
  if ! systemctl daemon-reload || ! systemctl try-restart apt-daily.timer apt-daily-upgrade.timer; then
    owp_warn "the apt timers did not recover"
  fi
  return 1
}

# Whether systemd now runs both timers at 5 o'clock and at no other time.
owp_updates_scheduled() {
  local unit calendar
  for unit in apt-daily.timer apt-daily-upgrade.timer; do
    calendar="$(systemctl show "$unit" --property=TimersCalendar 2>/dev/null)" || return 1
    [[ "$(grep -o 'OnCalendar=' <<<"$calendar" | wc -l)" -eq 1 && "$calendar" == *"OnCalendar=*-*-* 05:00:00 "* ]] || return 1
  done
}
