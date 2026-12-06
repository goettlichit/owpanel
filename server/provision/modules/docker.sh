# shellcheck shell=bash
# shellcheck disable=SC2154  # TEMPLATES comes from server-provision

# Docker Engine and the Compose plugin on an application server (E-219,
# E-221), from Docker's own repository, which the repositories module
# added. Only amd64. The panel never talks to Docker directly; the app
# scripts do, as root, and owpanel-agent never joins the group docker.
#
# /etc/docker/daemon.json:
#   ip            ports published without an address stay on 127.0.0.1;
#                 the app scripts refuse such ports anyway (E-220)
#   live-restore  containers keep running while dockerd restarts, e.g.
#                 during an automatic update
#   log-driver    local, with a size limit, so logs cannot fill the disk

readonly DOCKER_PACKAGES=(docker-ce docker-ce-cli containerd.io docker-compose-plugin)
# Debian's own packages and Podman's shim clash with Docker's.
readonly DOCKER_CONFLICTS=(docker.io docker-compose docker-doc podman-docker)

provision_docker() {
  local arch package
  arch="$(dpkg --print-architecture)"
  [[ "$arch" == amd64 ]] || owp_die "unsupported_architecture" "application servers are amd64 only (E-219), this one is ${arch}"
  for package in "${DOCKER_CONFLICTS[@]}"; do
    if owp_packages_installed "$package"; then
      owp_die "docker_conflict" "${package} is installed; an application server needs Docker from Docker's repository"
    fi
  done

  install -o root -g root -m 0644 "${TEMPLATES}/apt/53owpanel-docker-unattended-upgrades" \
    /etc/apt/apt.conf.d/53owpanel-docker-unattended-upgrades

  # Before the first start the configuration cannot be checked by dockerd;
  # it is then put in place directly, so Docker starts with it.
  install -d -o root -g root -m 0755 /etc/docker
  if ! command -v dockerd >/dev/null 2>&1; then
    install -o root -g root -m 0644 "${TEMPLATES}/docker/daemon.json" /etc/docker/daemon.json
  fi
  owp_apt_install "${DOCKER_PACKAGES[@]}"
  owp_apply_config "${TEMPLATES}/docker/daemon.json" /etc/docker/daemon.json 0644 docker restart \
    -- dockerd --validate --config-file /etc/docker/daemon.json \
    || owp_die "docker_config_invalid" "dockerd rejected daemon.json"

  systemctl enable --now docker.service containerd.service \
    || owp_die "docker_start_failed" "Docker did not start"
  owp_log "docker $(docker version --format '{{.Server.Version}}' 2>/dev/null || echo '?'), compose $(docker compose version --short 2>/dev/null || echo '?')"
}
