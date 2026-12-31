#!/usr/bin/env bats
# Time of the automatic updates (E-274). systemctl is replaced by a stand-in
# that reads the drop-ins; the timers themselves are tested on a VM.

setup() {
  ROOT="$(cd "${BATS_TEST_DIRNAME}/.." && pwd)"
  export OWP_SYSTEMD_DIR="${BATS_TEST_TMPDIR}/systemd"
  export CALLS="${BATS_TEST_TMPDIR}/calls"
  : >"$CALLS"
  # shellcheck source=server/lib/common.sh
  source "${ROOT}/server/lib/common.sh"
  # shellcheck source=server/lib/updates.sh
  source "${ROOT}/server/lib/updates.sh"
  systemctl() {
    echo "$*" >>"$CALLS"
    [[ "$1" == show ]] || return 0
    local time
    time="$(sed -n 's/^OnCalendar=\(..*\)$/\1/p' "${OWP_SYSTEMD_DIR}/$2.d/owpanel.conf" 2>/dev/null)"
    echo "TimersCalendar={ OnCalendar=${time:-*-*-* 06,18:00}:00 ; next_elapse=x }"
  }
}

@test "lists and installation run together at 5 o'clock" {
  owp_updates_schedule "${ROOT}/server/templates"
  local unit
  for unit in apt-daily.timer apt-daily-upgrade.timer; do
    grep -qx 'OnCalendar=\*-\*-\* 05:00' "${OWP_SYSTEMD_DIR}/${unit}.d/owpanel.conf"
    # The empty line removes Debian's own times.
    grep -qx 'OnCalendar=' "${OWP_SYSTEMD_DIR}/${unit}.d/owpanel.conf"
  done
  grep -qx 'Wants=apt-daily.service' "${OWP_SYSTEMD_DIR}/apt-daily-upgrade.service.d/owpanel.conf"
  grep -qx 'After=apt-daily.service' "${OWP_SYSTEMD_DIR}/apt-daily-upgrade.service.d/owpanel.conf"
  # Stopped timers stay stopped: never "start" or "restart".
  grep -qx 'try-restart apt-daily.timer apt-daily-upgrade.timer' "$CALLS"
  ! grep -qE '^(start|restart|enable)' "$CALLS"
}

@test "a second run changes nothing" {
  owp_updates_schedule "${ROOT}/server/templates"
  : >"$CALLS"
  run owp_updates_schedule "${ROOT}/server/templates"
  [ "$status" -eq 0 ]
  [[ "$output" == *unchanged* ]]
  [ ! -s "$CALLS" ]
}

@test "the previous files return if systemd does not take the new ones" {
  mkdir -p "${OWP_SYSTEMD_DIR}/apt-daily.timer.d"
  echo '# before' >"${OWP_SYSTEMD_DIR}/apt-daily.timer.d/owpanel.conf"
  owp_updates_scheduled() { return 1; }
  run owp_updates_schedule "${ROOT}/server/templates"
  [ "$status" -eq 1 ]
  [ "$(cat "${OWP_SYSTEMD_DIR}/apt-daily.timer.d/owpanel.conf")" = '# before' ]
  [ ! -e "${OWP_SYSTEMD_DIR}/apt-daily-upgrade.timer.d/owpanel.conf" ]
  [ ! -e "${OWP_SYSTEMD_DIR}/apt-daily-upgrade.service.d/owpanel.conf" ]
}

@test "servers set up earlier get the time with an update of the scripts" {
  grep -q '^  update_schedule$' "${ROOT}/server/provision/setup-agent"
  grep -q '21owpanel-auto-upgrades' "${ROOT}/server/provision/setup-agent"
}
