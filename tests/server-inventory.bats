#!/usr/bin/env bats
# Tests for server/bin/server-inventory (E-214).

ROOT="${BATS_TEST_DIRNAME}/.."

setup() {
  SCRIPT="${BATS_TEST_TMPDIR}/server-inventory"
  sed "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" "${ROOT}/server/bin/server-inventory" >"$SCRIPT"
  T="$BATS_TEST_TMPDIR"
  export OWP_SITES_ROOT="${T}/www" OWP_INV_BACKEND="${T}/backend" OWP_INV_GATEWAY="${T}/sites" \
    OWP_INV_UPSTREAMS="${T}/upstreams" OWP_INV_PHP="${T}/php" OWP_INV_PASSWD="${T}/passwd" OWP_INV_DATABASES="${T}/dbs"
  mkdir -p "${T}/www/ow38217" "${T}/www/ow10000" "${T}/www/html" "${T}/backend" "${T}/sites" "${T}/upstreams" "${T}/php/8.4/fpm/pool.d"
  touch "${T}/backend/ow38217.conf" "${T}/backend/000-default.conf" "${T}/sites/ow41234.conf" \
    "${T}/upstreams/01m8a0nkx9dj122rcevprgfh05.conf" "${T}/php/8.4/fpm/pool.d/owpanel-ow38217.conf" "${T}/php/8.4/fpm/pool.d/www.conf"
  printf 'root:x:0:0::/root:/bin/bash\now38217:x:38217:38217::/var/www/ow38217:/usr/sbin/nologin\now10000:x:10000:10000::/:/bin/false\n' >"${T}/passwd"
  printf 'information_schema\nmysql\nowpanel\now38217_shop\now41234_blog\n' >"${T}/dbs"
}

json() {
  python3 -c "import json,sys; d=json.loads(sys.stdin.read().splitlines()[-1]); print(json.dumps($1))" <<<"$output"
}

@test "server-inventory lists what websites left, without the panel itself" {
  run bash "$SCRIPT"
  [ "$status" -eq 0 ]
  [ "$(json 'd["sites"]')" = '["ow38217"]' ]
  [ "$(json 'd["users"]')" = '["ow38217"]' ]
  [ "$(json 'd["backends"]')" = '["ow38217"]' ]
  [ "$(json 'd["pools"]')" = '["ow38217"]' ]
  [ "$(json 'd["databases"]')" = '["ow38217_shop", "ow41234_blog"]' ]
  [ "$(json 'd["gateways"]')" = '["ow41234"]' ]
  [ "$(json 'd["upstreams"]')" = '["01m8a0nkx9dj122rcevprgfh05"]' ]
}

@test "server-inventory takes no arguments" {
  run bash "$SCRIPT" --all
  [ "$status" -ne 0 ]
  [ "${lines[-1]}" = '{"ok":false,"script":"server-inventory","error":"invalid_arguments"}' ]
}

@test "server-inventory is allowed for the agent" {
  grep -q '/opt/owpanel/bin/server-inventory, ' "${ROOT}/server/templates/sudoers/owpanel-agent"
}
