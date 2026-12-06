#!/usr/bin/env bats
# Tests for the helpers of Docker apps (E-222): names and the check of a
# resolved Compose file. Docker itself is not needed.

ROOT="${BATS_TEST_DIRNAME}/.."
FIXTURES="${BATS_TEST_DIRNAME}/fixtures/apps"

setup() {
  # shellcheck source=server/lib/common.sh
  source "${ROOT}/server/lib/common.sh"
  # shellcheck source=server/lib/app.sh
  source "${ROOT}/server/lib/app.sh"
  export OWP_ROLE_FILE="${BATS_TEST_TMPDIR}/role"
}

@test "app names are lowercase words with hyphens" {
  local name
  for name in pocket-id ab a1 n8n "$(printf 'a%.0s' {1..32})"; do
    owp_valid_app_name "$name" || { echo "refused: $name"; return 1; }
  done
  for name in a 1app -app app- a--b Pocket a_b a.b "a b" "../x" "$(printf 'a%.0s' {1..33})" ""; do
    ! owp_valid_app_name "$name" || { echo "accepted: $name"; return 1; }
  done
}

@test "an app with a bind mount in its data, tmpfs and a secret from its directory is allowed" {
  run owp_app_violations "${FIXTURES}/allowed.json" /srv/owpanel/apps/pocket-id/data /srv/owpanel/apps/pocket-id
  [ "$status" -eq 0 ]
  [ "$output" = "" ]
}

@test "everything an app may not use is named" {
  run owp_app_violations "${FIXTURES}/forbidden.json" /srv/owpanel/apps/bad/data /srv/owpanel/apps/bad
  [ "$status" -eq 0 ]
  local expected
  for expected in "a: privileged" "a: cap_add" "a: devices" "a: network_mode host" "a: pid host" \
    "a: ipc container:other" "a: userns_mode host" "a: security_opt" "a: sysctls" "a: ports" \
    "a: bind mount /var/run/docker.sock" "a: bind mount /srv/owpanel/apps/bad/compose.yaml" \
    "a: bind mount /srv/owpanel/apps/bad/data-other" "a: volume volume" \
    "b: build" "b: no image" "b: container_name" "b: volumes_from" \
    "volume db" "network outside: external" "network lan: driver macvlan" "ssh: file /root/.ssh/id_ed25519"; do
    [[ "$output" == *"$expected"* ]] || { echo "missing: $expected"; echo "$output"; return 1; }
  done
}

@test "a bind mount whose real path leaves the data directory is found" {
  local data="${BATS_TEST_TMPDIR}/app/data"
  mkdir -p "$data/ok" "${BATS_TEST_TMPDIR}/outside"
  ln -s "${BATS_TEST_TMPDIR}/outside" "${data}/link"
  printf '{"services":{"a":{"image":"x","volumes":[{"type":"bind","source":"%s/ok"},{"type":"bind","source":"%s/link"},{"type":"bind","source":"%s/../x"}]}}}' \
    "$data" "$data" "$data" >"${BATS_TEST_TMPDIR}/r.json"
  run owp_app_bind_escapes "${BATS_TEST_TMPDIR}/r.json" "$data"
  [ "$status" -eq 0 ]
  [ "${#lines[@]}" -eq 2 ]
  [ "${lines[0]}" = "${data}/link" ]
  [ "${lines[1]}" = "${data}/../x" ]
}

@test "the app scripts refuse to run on other servers than application servers" {
  local script
  printf 'ROLE=web\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  local -A args=([app-deploy]="--name pocket-id" [app-control]="--name pocket-id --action stop" [app-status]="" [app-logs]="--name pocket-id")
  for script in app-deploy app-control app-status app-logs; do
    sed -e "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" "${ROOT}/server/bin/${script}" >"${BATS_TEST_TMPDIR}/${script}"
    # shellcheck disable=SC2086  # the arguments are words
    run bash "${BATS_TEST_TMPDIR}/${script}" ${args[$script]} </dev/null
    [ "$status" -ne 0 ]
    [ "${lines[-1]}" = "{\"ok\":false,\"script\":\"${script}\",\"error\":\"not_an_application_server\"}" ]
  done
}

@test "the app scripts check the name first" {
  printf 'ROLE=application\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  sed -e "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" "${ROOT}/server/bin/app-control" >"${BATS_TEST_TMPDIR}/app-control"
  run bash "${BATS_TEST_TMPDIR}/app-control" --name ../etc --action remove
  [ "${lines[-1]}" = '{"ok":false,"script":"app-control","error":"invalid_name"}' ]
  run bash "${BATS_TEST_TMPDIR}/app-control" --name pocket-id --action kill
  [ "${lines[-1]}" = '{"ok":false,"script":"app-control","error":"invalid_arguments"}' ]
  run bash "${BATS_TEST_TMPDIR}/app-control" --name pocket-id --action stop --keep-data
  [ "${lines[-1]}" = '{"ok":false,"script":"app-control","error":"invalid_arguments"}' ]
}
