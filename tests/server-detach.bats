#!/usr/bin/env bats
# Tests for server/bin/server-detach and the backend removal of gateway-site (E-213).

ROOT="${BATS_TEST_DIRNAME}/.."

copy() {
  sed "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" "${ROOT}/server/bin/$1" >"${BATS_TEST_TMPDIR}/$1"
}

@test "server-detach checks its arguments before anything else" {
  copy server-detach
  run bash "${BATS_TEST_TMPDIR}/server-detach" --everything
  [ "$status" -ne 0 ]
  [ "${lines[-1]}" = '{"ok":false,"script":"server-detach","error":"invalid_arguments"}' ]
}

@test "server-detach is allowed for the agent" {
  grep -q '/opt/owpanel/bin/server-detach, ' "${ROOT}/server/templates/sudoers/owpanel-agent"
}

@test "gateway-site --remove-backend takes the backend id only" {
  copy gateway-site
  run bash "${BATS_TEST_TMPDIR}/gateway-site" --remove-backend
  [ "${lines[-1]}" = '{"ok":false,"script":"gateway-site","error":"invalid_arguments"}' ]
  run bash "${BATS_TEST_TMPDIR}/gateway-site" --backend-id 01abc --remove-backend --user ow38217
  [ "${lines[-1]}" = '{"ok":false,"script":"gateway-site","error":"invalid_arguments"}' ]
  run bash "${BATS_TEST_TMPDIR}/gateway-site" --backend-id '../x' --remove-backend
  [ "${lines[-1]}" = '{"ok":false,"script":"gateway-site","error":"invalid_arguments"}' ]
}
