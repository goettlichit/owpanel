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
