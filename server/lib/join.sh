# shellcheck shell=bash
# Join mode of the installer (E-166, E-196): sets up this server as a
# website server of an existing panel. Sourced by install, never executed.
#
#   bash get-owpanel --join panel.example.de --via 10.0.0.2
#
# The panel is reached by its name, so its certificate is checked, but over
# its private address (--via), so token and archive never cross the
# internet. The one-time code of the panel comes from get-owpanel in a file
# (OWP_JOIN_TOKEN_FILE) or is asked for; it never appears in arguments.
#
# The server gets the agent with the panel's key, the base services and a
# firewall that is open to the public on SSH only and to the private
# networks on every port. Then it registers at the panel, which pins its
# host key and confirms the firewall over SSH; without that the firewall
# goes back after 60 seconds.
#
# A code for a Mailcow server, which the panel only watches (E-189, E-215,
# E-216, E-217), sets up
# the agent, the automatic security updates and the host firewall with
# fail2ban for SSH, nothing else: no web services, no system upgrade, no
# host name or time zone change. Docker and an application like Mailcow
# keep their own services and rules; the firewall lets Docker's bridges in.
#
# A code for an application server (E-219, E-221) sets it up like a website
# server, but with Docker and the backend NGINX instead of PHP, MariaDB,
# SFTP and quotas. Only on amd64.

readonly JOIN_ROLE_FILE="/etc/owpanel/role"
readonly JOIN_FW_PENDING="/run/owpanel/firewall/pending.nft"

JOIN_DOMAIN=""
JOIN_VIA=""
JOIN_HEADERS=""
JOIN_NAME=""
JOIN_KEY_FILE=""
JOIN_PRIVATE_IP=""
JOIN_PRIVATE_NETS=""
JOIN_PUBLIC_IPV4=""
JOIN_PUBLIC_IPV6=""
# "web", "observed" or "application", from the panel's answer to the code.
JOIN_MODE="web"
# Directory of a Mailcow installation on an observed server, if any.
JOIN_MAILCOW_DIR=""
readonly JOIN_MAILCOW_DEFAULT="/opt/mailcow-dockerized"

join_cleanup() {
  [[ -z "$JOIN_HEADERS" ]] || rm -f "$JOIN_HEADERS"
  [[ -z "$JOIN_KEY_FILE" ]] || rm -f "$JOIN_KEY_FILE"
  # Also after an abort, the automatic updates go on.
  owp_apt_resume_updates
}

# HTTPS to the panel by name over its private address, with the code.
join_curl() {
  curl --fail --silent --show-error --proto '=https' --tlsv1.2 --max-time 300 \
    --resolve "${JOIN_DOMAIN}:443:${JOIN_VIA}" -H "@${JOIN_HEADERS}" "$@"
}

join_check_arguments() {
  owp_valid_domain "$JOIN_DOMAIN" || owp_die "invalid_arguments" "--join needs the domain of the panel"
  owp_private_ipv4 "$JOIN_VIA" || owp_die "invalid_arguments" "--via needs the private IPv4 address of the panel"
}

join_read_token() {
  local token=""
  if [[ -n "${OWP_JOIN_TOKEN_FILE:-}" && -f "$OWP_JOIN_TOKEN_FILE" ]]; then
    IFS= read -r token <"$OWP_JOIN_TOKEN_FILE" || true
    rm -f "$OWP_JOIN_TOKEN_FILE"
  elif [[ -r /dev/tty ]]; then
    read -r -s -p "Code from the panel (Server -> Add server): " token </dev/tty
    printf '\n' >/dev/tty
  fi
  [[ "$token" =~ ^[A-Za-z0-9_-]{32,128}$ ]] || owp_die "invalid_code" "this is not a code from the panel"
  JOIN_HEADERS="$(mktemp)"
  chmod 0600 "$JOIN_HEADERS"
  printf 'Authorization: Bearer %s\nAccept: text/plain\n' "$token" >"$JOIN_HEADERS"
}

# The panel tells its version, the name it chose, its time zone and its
# SSH key, one key=value per line. Everything is checked here.
join_info() {
  local file value
  file="$(mktemp)"
  join_curl --output "$file" "https://${JOIN_DOMAIN}/join/info" \
    || owp_die "panel_unreachable" "the panel did not answer over ${JOIN_VIA}, or the code is wrong or expired"
  value="$(sed -n 's/^version=//p' "$file" | head -n 1)"
  [[ "$value" == "$VERSION" ]] || owp_die "version_mismatch" "the panel runs ${value:-another version}, this installer is ${VERSION}"
  JOIN_MODE="$(sed -n 's/^mode=//p' "$file" | head -n 1)"
  JOIN_MODE="${JOIN_MODE:-web}"
  [[ "$JOIN_MODE" =~ ^(web|observed|application)$ ]] || owp_die "invalid_answer" "the panel sent an unknown kind of server"
  JOIN_NAME="$(sed -n 's/^name=//p' "$file" | head -n 1)"
  [[ "$JOIN_NAME" =~ ^[a-z0-9]([a-z0-9.-]{0,61}[a-z0-9])?$ ]] || owp_die "invalid_answer" "the panel sent no valid server name"
  TIMEZONE="$(sed -n 's/^timezone=//p' "$file" | head -n 1)"
  owp_valid_timezone "$TIMEZONE" || owp_die "invalid_answer" "the panel sent no valid time zone"
  JOIN_KEY_FILE="$(mktemp)"
  sed -n 's/^ssh_key=//p' "$file" | head -n 1 >"$JOIN_KEY_FILE"
  grep -qE '^ssh-ed25519 [A-Za-z0-9+/=]{60,100}( [A-Za-z0-9@._-]{1,64})?$' "$JOIN_KEY_FILE" \
    || owp_die "invalid_answer" "the panel sent no valid SSH key"
  rm -f "$file"
  ok "panel ${JOIN_DOMAIN} answers over the private network, this server becomes ${JOIN_NAME}"
}

# A server keeps its kind: an observed or application server never becomes
# another kind by a new code, and the panel server never becomes one of
# them. Removing it in the panel comes first.
join_check_role() {
  local role
  role="$(owp_role_value ROLE)"
  case "$JOIN_MODE" in
    observed)
      [[ "$role" == observed || ( -z "$role" && ! -d "$OWP_ROOT" ) ]] \
        || owp_die "role_mismatch" "OWPanel already manages this server; an observed server needs a server without OWPanel"
      ;;
    application)
      [[ "$role" == application || ( -z "$role" && ! -d "$OWP_ROOT" ) ]] \
        || owp_die "role_mismatch" "OWPanel already manages this server; an application server needs a fresh server"
      ;;
    *)
      [[ "$role" != observed ]] \
        || owp_die "role_mismatch" "the panel only watches this server; remove it in the panel before it becomes a website server"
      [[ "$role" != application ]] \
        || owp_die "role_mismatch" "this is an application server; remove it in the panel before it becomes a website server"
      ;;
  esac
}

# Application servers are amd64 only (E-219); checked before anything is
# installed. Docker's packages would refuse later anyway.
join_check_architecture() {
  local arch
  [[ "$JOIN_MODE" == application ]] || return 0
  arch="$(dpkg --print-architecture)"
  [[ "$arch" == amd64 ]] \
    || owp_die "unsupported_architecture" "application servers are amd64 only, this server is ${arch}"
}

# This server's addresses: the private one towards the panel and the
# private networks on that card, the public ones on the default route.
join_network() {
  local route dev net card
  route="$(ip -4 route get "$JOIN_VIA" 2>/dev/null | head -n 1)"
  JOIN_PRIVATE_IP="$(sed -n 's/.* src \([0-9.]*\).*/\1/p' <<<"$route")"
  dev="$(sed -n 's/.* dev \([^ ]*\).*/\1/p' <<<"$route")"
  owp_private_ipv4 "$JOIN_PRIVATE_IP" || owp_die "no_private_network" "this server has no private address towards ${JOIN_VIA}"
  JOIN_PRIVATE_NETS=""
  while read -r net; do
    owp_valid_private_net "$net" && JOIN_PRIVATE_NETS+="${JOIN_PRIVATE_NETS:+ }${net}"
  done < <(ip -4 route show dev "$dev" 2>/dev/null | awk '$1 ~ /\// { print $1 }')
  [[ -n "$JOIN_PRIVATE_NETS" ]] || JOIN_PRIVATE_NETS="${JOIN_VIA}/32"
  card="$(ip -4 route show default 2>/dev/null | sed -n 's/.* dev \([^ ]*\).*/\1/p' | head -n 1)"
  if [[ -n "$card" ]]; then
    JOIN_PUBLIC_IPV4="$(ip -4 -o addr show dev "$card" scope global 2>/dev/null | awk '{ print $4 }' | head -n 1)"
    JOIN_PUBLIC_IPV6="$(ip -6 -o addr show dev "$card" scope global 2>/dev/null | awk '{ print $4 }' | head -n 1)"
    JOIN_PUBLIC_IPV4="${JOIN_PUBLIC_IPV4%/*}"
    JOIN_PUBLIC_IPV6="${JOIN_PUBLIC_IPV6%/*}"
  fi
  ok "private address ${JOIN_PRIVATE_IP}, private networks ${JOIN_PRIVATE_NETS}"
}

# Host name of this server (E-150): asked in a terminal, the current one
# by default.
join_hostname() {
  local current answer
  current="$(hostname -f 2>/dev/null || hostname)"
  HOSTNAME_NEW="${HOSTNAME_NEW:-$current}"
  if [[ -r /dev/tty && -t 1 && -z "${OWP_JOIN_UNATTENDED:-}" ]]; then
    read -r -p "Host name of this server [${HOSTNAME_NEW}]: " answer </dev/tty || true
    [[ -z "$answer" ]] || HOSTNAME_NEW="${answer,,}"
  fi
  owp_valid_domain "$HOSTNAME_NEW" || owp_die "invalid_hostname" "${HOSTNAME_NEW} is not a host name like web2.example.de"
  if [[ "$HOSTNAME_NEW" != "$current" ]]; then
    owp_set_hostname "$HOSTNAME_NEW"
    ok "host name ${HOSTNAME_NEW} (was ${current})"
  fi
}

join_write_role() {
  install -d -o root -g root -m 0755 "$(dirname "$JOIN_ROLE_FILE")"
  {
    printf '# Written by the OWPanel installer (E-196, E-215, E-219).\nROLE=%s\nPRIVATE_NETS=%s\nPANEL=%s\n' \
      "$JOIN_MODE" "$JOIN_PRIVATE_NETS" "$JOIN_DOMAIN"
    [[ -z "$JOIN_MAILCOW_DIR" ]] || printf 'APP=mailcow\nMAILCOW_DIR=%s\n' "$JOIN_MAILCOW_DIR"
  } >"${JOIN_ROLE_FILE}.new"
  chmod 0644 "${JOIN_ROLE_FILE}.new"
  mv -f "${JOIN_ROLE_FILE}.new" "$JOIN_ROLE_FILE"
}

# Whether a directory holds a Mailcow installation, as mailcow-update-check
# expects it.
join_is_mailcow() {
  [[ "$1" =~ ^/[A-Za-z0-9._/-]{1,200}$ && "$1" != *..* && -d "$1" && ! -L "$1" && -f "${1}/mailcow.conf" && -e "${1}/.git" ]]
}

# Mailcow on a Mailcow server (E-189, E-217): found in its usual place, or
# asked for in a terminal. Without Mailcow the installer stops; other
# servers to watch may come later.
join_find_mailcow() {
  local answer=""
  if join_is_mailcow "$JOIN_MAILCOW_DEFAULT"; then
    JOIN_MAILCOW_DIR="$JOIN_MAILCOW_DEFAULT"
  elif [[ -r /dev/tty && -t 1 && -z "${OWP_JOIN_UNATTENDED:-}" ]]; then
    read -r -p "Mailcow directory: " answer </dev/tty || true
    answer="${answer%/}"
    join_is_mailcow "$answer" || owp_die "mailcow_missing" "${answer:-the directory} holds no Mailcow installation (mailcow.conf and .git)"
    JOIN_MAILCOW_DIR="$answer"
  else
    owp_die "mailcow_missing" "no Mailcow in ${JOIN_MAILCOW_DEFAULT}; run the installer in a terminal to name its directory"
  fi
  ok "Mailcow in ${JOIN_MAILCOW_DIR}"
}

# Registers at the panel; it pins the host key and confirms the firewall.
# An observed server has no backend certificate.
join_register() {
  local answer
  local -a backend=()
  [[ "$JOIN_MODE" == observed ]] || backend=(--data-urlencode "backend_cert@/etc/owpanel/backend/backend.crt")
  answer="$(join_curl -X POST "https://${JOIN_DOMAIN}/join/register" \
    --data-urlencode "hostname=${HOSTNAME_NEW}" \
    --data-urlencode "private_ipv4=${JOIN_PRIVATE_IP}" \
    --data-urlencode "public_ipv4=${JOIN_PUBLIC_IPV4}" \
    --data-urlencode "public_ipv6=${JOIN_PUBLIC_IPV6}" \
    --data-urlencode "ssh_port=${SSH_PORT}" \
    --data-urlencode "host_key=$(cut -d' ' -f1-2 /etc/ssh/ssh_host_ed25519_key.pub)" \
    "${backend[@]}")" \
    || owp_die "register_failed" "the panel did not take this server: the code may be used or expired, or a server of this name or address is known with another host key (after a total loss, use Server -> Reconnect server in the panel)"
  grep -qx 'ok=1' <<<"$answer" || owp_die "register_failed" "unexpected answer from the panel"
  ok "registered at the panel as ${JOIN_NAME}"
}

# The panel confirms the firewall over SSH within the rollback time.
join_wait_for_firewall() {
  local waited=0
  owp_log "waiting for the panel to confirm the firewall"
  while [[ -e "$JOIN_FW_PENDING" ]] && ((waited < 70)); do
    sleep 2
    waited=$((waited + 2))
  done
  # Read first: grep -q in a pipe ends early, nft then dies of SIGPIPE and
  # pipefail would call a confirmed firewall a failure.
  local rules
  rules="$(nft list table inet owpanel 2>/dev/null || true)"
  if [[ -e "$JOIN_FW_PENDING" || "$rules" != *'OWPanel private network'* ]]; then
    owp_die "firewall_not_confirmed" "the panel did not confirm the firewall; it was rolled back. Check SSH from the panel over ${JOIN_PRIVATE_IP}"
  fi
  ok "firewall confirmed by the panel"
}

# An observed server keeps its host name (E-215); the panel needs it as a
# full name like mail.example.de.
join_observed_hostname() {
  HOSTNAME_NEW="$(hostname -f 2>/dev/null || hostname)"
  HOSTNAME_NEW="${HOSTNAME_NEW,,}"
  owp_valid_domain "$HOSTNAME_NEW" \
    || owp_die "invalid_hostname" "the host name ${HOSTNAME_NEW} is not a full name like mail.example.de; set one first (hostnamectl, /etc/hosts)"
  ok "host name ${HOSTNAME_NEW}, unchanged"
}

# The observed path (E-215, E-216): agent, role file, automatic security
# updates, fail2ban for SSH and the host firewall, which the panel confirms
# like on a website server. Six steps like that path, "Panel" included.
join_main_observed() {
  join_observed_hostname

  step "Mailcow"
  join_find_mailcow

  owp_apt_pause_updates
  step "Agent user and server scripts"
  # The role first: a run that breaks off later is repeated as observed.
  join_write_role
  run_script setup-agent "${SOURCE_ROOT}/server/provision/setup-agent" --public-key-file "$JOIN_KEY_FILE"
  find_ssh_port
  write_release_key
  write_unsigned_permission

  step "Security updates, fail2ban and firewall"
  # The Mailcow update runs in tmux, so it can ask and survives a lost
  # connection (E-216).
  owp_apt_install tmux
  run_script server-provision /opt/owpanel/bin/server-provision

  step "Connect to the panel"
  join_register
  join_wait_for_firewall
  owp_apt_resume_updates

  step "Done"
  printf '\n%s%s✓ %s is a Mailcow server of %s%s\n\n' "$C_GREEN" "$C_BOLD" "$HOSTNAME_NEW" "$JOIN_DOMAIN" "$C_RESET"
  printf '  %sOWPanel set up its access, security updates, fail2ban for SSH and the host firewall; Docker and its ports stay as they are.%s\n\n' "$C_DIM" "$C_RESET"
}

join_main() {
  # shellcheck disable=SC2034  # read by step() in install
  STEPS=6
  trap join_cleanup EXIT
  join_check_arguments
  banner
  printf '\n%sThis server joins the panel %s.%s\n' "$C_DIM" "$JOIN_DOMAIN" "$C_RESET"

  step "Panel"
  join_read_token
  join_info
  join_check_role
  join_check_architecture
  join_network

  if [[ "$JOIN_MODE" == observed ]]; then
    join_main_observed
    return 0
  fi
  join_hostname

  owp_apt_pause_updates
  step "Agent user and server scripts"
  run_script setup-agent "${SOURCE_ROOT}/server/provision/setup-agent" --public-key-file "$JOIN_KEY_FILE"
  find_ssh_port
  join_write_role
  write_release_key
  write_unsigned_permission

  step "Time zone"
  run_script server-timezone /opt/owpanel/bin/server-timezone --zone "$TIMEZONE"

  step "Base services (this takes a few minutes)"
  owp_log "updating the system: package lists and all pending updates"
  owp_apt_upgrade
  run_script server-provision /opt/owpanel/bin/server-provision

  step "Connect to the panel"
  join_register
  join_wait_for_firewall
  owp_apt_resume_updates

  step "Done"
  if [[ "$JOIN_MODE" == application ]]; then
    printf '\n%s%s✓ %s is an application server of %s%s\n\n' "$C_GREEN" "$C_BOLD" "$HOSTNAME_NEW" "$JOIN_DOMAIN" "$C_RESET"
    printf '  %sDocker apps on it are reached through the gateway of the panel; open to the public is only SSH.%s\n\n' "$C_DIM" "$C_RESET"
    return 0
  fi
  printf '\n%s%s✓ %s is a website server of %s%s\n\n' "$C_GREEN" "$C_BOLD" "$HOSTNAME_NEW" "$JOIN_DOMAIN" "$C_RESET"
  printf '  %sWebsites on it are reached through the gateway of the panel; open to the public is only SSH.%s\n\n' "$C_DIM" "$C_RESET"
}
