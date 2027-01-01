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
    "a: ipc container:other" "a: userns_mode host" "a: security_opt" "a: sysctls" "a: port 0.0.0.0:8080->80" \
    "a: bind mount /var/run/docker.sock" "a: bind mount /srv/owpanel/apps/bad/compose.yaml" \
    "a: bind mount /srv/owpanel/apps/bad/data-other" "a: volume volume" \
    "b: build" "b: no image" "b: volumes_from" \
    "volume db" "network outside: external" "network lan: driver macvlan" "ssh: file /root/.ssh/id_ed25519"; do
    [[ "$output" == *"$expected"* ]] || { echo "missing: $expected"; echo "$output"; return 1; }
  done
}

@test "fixed container names are allowed once each and with plain characters (E-244)" {
  printf '{"services":{"a":{"image":"x","container_name":"mailarchive-app"},"b":{"image":"x","container_name":"postgres"}}}' >"${BATS_TEST_TMPDIR}/ok.json"
  run owp_app_violations "${BATS_TEST_TMPDIR}/ok.json" /srv/owpanel/apps/m/data /srv/owpanel/apps/m
  [ "$output" = "" ]
  printf '{"services":{"a":{"image":"x","container_name":"db"},"b":{"image":"x","container_name":"db"},"c":{"image":"x","container_name":"a b/../x"}}}' >"${BATS_TEST_TMPDIR}/bad.json"
  run owp_app_violations "${BATS_TEST_TMPDIR}/bad.json" /srv/owpanel/apps/m/data /srv/owpanel/apps/m
  [[ "$output" == *"container_name db twice"* ]]
  [[ "$output" == *"c: container_name a b/../x"* ]]
}

@test "a container name used by another project or outside Compose is a conflict" {
  local bin="${BATS_TEST_TMPDIR}/bin"
  mkdir -p "$bin"
  cat >"${bin}/docker" <<'STUB'
#!/bin/bash
case "$*" in
  *"name=^/postgres\$"*) echo "abc owpanel-other" ;;
  *"name=^/mine\$"*) echo "def owpanel-m" ;;
  *"name=^/loose\$"*) echo "ghi " ;;
  *"name=^/a\\.b\$"*) echo "jkl owpanel-other" ;;
esac
STUB
  chmod +x "${bin}/docker"
  printf '{"services":{"a":{"container_name":"postgres"},"b":{"container_name":"mine"},"c":{"container_name":"loose"},"d":{"container_name":"free"},"e":{"container_name":"a.b"}}}' >"${BATS_TEST_TMPDIR}/r.json"
  OWP_DOCKER="${bin}/docker" run owp_app_name_conflicts "${BATS_TEST_TMPDIR}/r.json" m
  [ "$status" -eq 0 ]
  [ "$output" = "$(printf 'postgres\nloose\na.b')" ]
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
  local -A args=([app-deploy]="--name pocket-id" [app-control]="--name pocket-id --action stop" [app-status]="" [app-logs]="--name pocket-id" [app-stats]=""
    [app-backup]="--name pocket-id" [app-backups]="--name pocket-id" [app-restore]="--name pocket-id --snapshot 1a2b3c4d"
    [app-backup-delete]="--name pocket-id" [app-recover]="--name pocket-id" [app-images]="" [app-update]="--name pocket-id" [app-networks]="")
  for script in app-deploy app-control app-status app-logs app-stats app-backup app-backups app-restore app-backup-delete app-recover app-images app-update app-networks; do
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
  run bash "${BATS_TEST_TMPDIR}/app-control" --name pocket-id --action remove --service web
  [ "${lines[-1]}" = '{"ok":false,"script":"app-control","error":"invalid_arguments"}' ]
  run bash "${BATS_TEST_TMPDIR}/app-control" --name pocket-id --action stop --service '../x'
  [ "${lines[-1]}" = '{"ok":false,"script":"app-control","error":"invalid_service"}' ]
  run bash "${BATS_TEST_TMPDIR}/app-control" --name pocket-id --action stop --service ''
  [ "${lines[-1]}" = '{"ok":false,"script":"app-control","error":"invalid_arguments"}' ]
}

@test "the services of an app come from docker inspect, with since when they run" {
  local dir="${BATS_TEST_TMPDIR}/apps/web"
  mkdir -p "$dir" "${BATS_TEST_TMPDIR}/bin"
  printf '{}' >"${dir}/compose.resolved.json"
  cat >"${BATS_TEST_TMPDIR}/bin/docker" <<'STUB'
#!/bin/bash
case "$*" in
  *" ps --all --quiet") printf 'a1b2c3d4e5f6\nf6e5d4c3b2a1\nnot-an-id\n' ;;
  "inspect a1b2c3d4e5f6 f6e5d4c3b2a1") cat <<'JSON'
[{"Name":"/mailarchiv-web","Config":{"Labels":{"com.docker.compose.service":"web"},"Image":"nginx:alpine"},
  "State":{"Status":"running","ExitCode":0,"StartedAt":"2026-12-06T21:16:05.123456789Z","Health":{"Status":"healthy"}}},
 {"Config":{"Labels":{"com.docker.compose.service":"db"},"Image":"postgres:17"},
  "State":{"Status":"exited","ExitCode":137,"StartedAt":"2026-12-06T20:00:00.1Z"}}]
JSON
  ;;
esac
STUB
  chmod +x "${BATS_TEST_TMPDIR}/bin/docker"
  OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps" OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker"
  run owp_app_services_json web
  [ "$status" -eq 0 ]
  [ "$output" = '[{"service":"db","container":"","state":"exited","health":"","image":"postgres:17","exit_code":137,"started_at":""},{"service":"web","container":"mailarchiv-web","state":"running","health":"healthy","image":"nginx:alpine","exit_code":0,"started_at":"2026-12-06T21:16:05Z"}]' ]
}

@test "an app without its file has no services" {
  OWP_APPS_DIR="${BATS_TEST_TMPDIR}/none"
  run owp_app_services_json web
  [ "$output" = "[]" ]
}

# app-read without root: copied with the root check left out.
read_copy() {
  sed -e "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" -e 's/^  owp_require_root$/  :/' \
    "${ROOT}/server/bin/app-read" >"${BATS_TEST_TMPDIR}/app-read"
  printf 'ROLE=application\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  mkdir -p "${BATS_TEST_TMPDIR}/bin"
  printf '#!/bin/bash\nprintf "a1b2c3d4e5f6\\nf6e5d4c3b2a1\\n"\n' >"${BATS_TEST_TMPDIR}/bin/docker"
  chmod +x "${BATS_TEST_TMPDIR}/bin/docker"
}

@test "app-read returns the files of an existing app directory" {
  read_copy
  local dir="${BATS_TEST_TMPDIR}/apps/demo"
  mkdir -p "${dir}/data/redis"
  printf 'services:\n  web:\n    image: "x"\n' >"${dir}/compose.yaml"
  printf 'GREETING=Besucher\n' >"${dir}/owpanel.env"
  head -c 2048 /dev/zero >"${dir}/data/redis/dump"
  OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps" OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-read" --name demo
  [ "$status" -eq 0 ]
  [ "$(jq -r '.exists' <<<"${lines[-1]}")" = true ]
  [ "$(jq -r '.compose' <<<"${lines[-1]}")" = "$(cat "${dir}/compose.yaml")" ]
  [ "$(jq -r '.env' <<<"${lines[-1]}")" = "GREETING=Besucher" ]
  [ "$(jq -r '.containers' <<<"${lines[-1]}")" = 2 ]
  [ "$(jq -r '.data_bytes' <<<"${lines[-1]}")" -ge 2048 ]
}

@test "app-stats gives CPU and memory per container of the apps" {
  sed -e "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" -e 's/^  owp_require_root$/  :/' \
    "${ROOT}/server/bin/app-stats" >"${BATS_TEST_TMPDIR}/app-stats"
  printf 'ROLE=application\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  mkdir -p "${BATS_TEST_TMPDIR}/bin"
  cat >"${BATS_TEST_TMPDIR}/bin/docker" <<'STUB'
#!/bin/bash
case "$1" in
  ps) printf 'a1b2c3d4e5f6\towpanel-demo\tweb\nf6e5d4c3b2a1\towpanel-demo\tredis\n111111111111\tforeign\tx\n222222222222\towpanel-../x\ty\n' ;;
  stats) printf 'a1b2c3d4e5f6\t1.257%%\t12.5MiB / 3.8GiB\nf6e5d4c3b2a1\t0.00%%\t800kB / 3.8GiB\n111111111111\t50%%\t1GiB / 3.8GiB\n' ;;
esac
STUB
  chmod +x "${BATS_TEST_TMPDIR}/bin/docker"
  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-stats"
  [ "$status" -eq 0 ]
  [ "$(jq -c '.containers' <<<"${lines[-1]}")" = '[{"app":"demo","service":"web","cpu":1.26,"memory_bytes":13107200},{"app":"demo","service":"redis","cpu":0,"memory_bytes":800000}]' ]
  [ "$(jq -r '.cpus > 0 and .memory_bytes > 0' <<<"${lines[-1]}")" = true ]
  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-stats" --all
  [ "${lines[-1]}" = '{"ok":false,"script":"app-stats","error":"invalid_arguments"}' ]
}

# A fake docker that records its calls and knows two services, web running
# and worker stopped, and a fake restic that records its calls.
fake_backup_tools() {
  local bin="${BATS_TEST_TMPDIR}/bin"
  mkdir -p "$bin" "${OWP_BACKUP_DIR}" "${OWP_APPS_DIR}/demo/data"
  printf 'sftp:test:/restic\n' >"${OWP_BACKUP_DIR}/repository"
  printf 'pw\n' >"${OWP_BACKUP_DIR}/repo-password"
  printf 'Host x\n' >"${OWP_BACKUP_DIR}/ssh_config"
  printf '{"services":{}}' >"${OWP_APPS_DIR}/demo/compose.resolved.json"
  cat >"${bin}/docker" <<STUB
#!/bin/bash
echo "docker \$*" >>"${BATS_TEST_TMPDIR}/calls"
case "\$*" in
  *" ps --all --quiet") printf 'aaaaaaaaaaaa\\nbbbbbbbbbbbb\\n' ;;
  inspect*) printf '[{"Config":{"Labels":{"com.docker.compose.service":"web"},"Image":"nginx"},"State":{"Status":"running","ExitCode":0,"StartedAt":"2026-12-08T07:00:00.1Z"}},{"Config":{"Labels":{"com.docker.compose.service":"worker"},"Image":"x"},"State":{"Status":"exited","ExitCode":0}}]' ;;
esac
STUB
  cat >"${bin}/restic" <<STUB
#!/bin/bash
echo "restic \$*" >>"${BATS_TEST_TMPDIR}/calls"
case "\$*" in
  *" backup "*) [ -z "\${RESTIC_FAIL:-}" ] || { echo "Fatal: boom" >&2; exit 1; }
    printf '{"message_type":"summary","data_added":12,"total_bytes_processed":345,"snapshot_id":"1a2b3c4d5e6f"}\\n' ;;
  *" snapshots "*) printf '[{"id":"%s","time":"2026-12-08T07:00:00Z","tags":["app","app:demo","manual"]}]' "1a2b3c4d\$(printf '0%.0s' {1..56})" ;;
  *" restore "*) target="\$(sed -n 's/.*--target \\([^ ]*\\).*/\\1/p' <<<"\$*")"; mkdir -p "\${target}${OWP_APPS_DIR}/demo/data"; echo restored >"\${target}${OWP_APPS_DIR}/demo/data/file" ;;
esac
STUB
  chmod +x "${bin}/docker" "${bin}/restic"
  printf 'ROLE=application\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
}

app_script() {
  export OWP_APP_LOCK_DIR="${BATS_TEST_TMPDIR}/locks"
  sed -e "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" -e 's/^  owp_require_root$/  :/' \
    "${ROOT}/server/bin/$1" >"${BATS_TEST_TMPDIR}/$1"
}

@test "app-backup stops the running services, backs up and starts them again" {
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup" OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_backup_tools
  app_script app-backup
  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" \
    run bash "${BATS_TEST_TMPDIR}/app-backup" --name demo --manual
  [ "$status" -eq 0 ]
  [ "$(jq -r '.snapshot + " " + .kind + " " + (.bytes | tostring)' <<<"${lines[-1]}")" = "1a2b3c4d manual 345" ]
  grep -q 'compose .* stop --timeout 60 web$' "${BATS_TEST_TMPDIR}/calls"
  grep -q "restic .*backup --json --quiet --tag app,app:demo,manual .*${OWP_APPS_DIR}/demo$" "${BATS_TEST_TMPDIR}/calls"
  grep -q 'compose .* start web$' "${BATS_TEST_TMPDIR}/calls"
  grep -q 'forget --quiet --prune --tag app:demo,schedule --group-by tags' "${BATS_TEST_TMPDIR}/calls"
  # stop, backup, start in that order
  [ "$(grep -n 'stop --timeout\| backup \| start web' "${BATS_TEST_TMPDIR}/calls" | cut -d: -f1 | tr '\n' ' ')" = "$(grep -n 'stop --timeout\| backup \| start web' "${BATS_TEST_TMPDIR}/calls" | cut -d: -f1 | sort -n | tr '\n' ' ')" ]
}

@test "app-backup starts the services again when the backup fails and keeps them running with --live" {
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup" OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_backup_tools
  app_script app-backup
  RESTIC_FAIL=1 OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" \
    run bash "${BATS_TEST_TMPDIR}/app-backup" --name demo
  [ "${lines[-1]}" = '{"ok":false,"script":"app-backup","error":"backup_failed"}' ]
  grep -q 'compose .* start web$' "${BATS_TEST_TMPDIR}/calls"

  : >"${BATS_TEST_TMPDIR}/calls"
  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" \
    run bash "${BATS_TEST_TMPDIR}/app-backup" --name demo --live
  [ "$status" -eq 0 ]
  ! grep -q ' stop \| start ' "${BATS_TEST_TMPDIR}/calls" || { cat "${BATS_TEST_TMPDIR}/calls"; return 1; }
}

@test "app-restore replaces data/ from a backup of the app after a safety backup" {
  command -v rsync >/dev/null || skip "rsync not installed"
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup" OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_backup_tools
  echo old >"${OWP_APPS_DIR}/demo/data/old"
  app_script app-restore
  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" \
    run bash "${BATS_TEST_TMPDIR}/app-restore" --name demo --snapshot 1a2b3c4d
  [ "$status" -eq 0 ]
  [ "$(cat "${OWP_APPS_DIR}/demo/data/file")" = restored ]
  [ ! -e "${OWP_APPS_DIR}/demo/data/old" ]
  grep -q 'backup --quiet --tag app,app:demo,restore' "${BATS_TEST_TMPDIR}/calls"
  grep -q 'compose .* start web$' "${BATS_TEST_TMPDIR}/calls"

  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" \
    run bash "${BATS_TEST_TMPDIR}/app-restore" --name demo --snapshot 9f9f9f9f
  [ "${lines[-1]}" = '{"ok":false,"script":"app-restore","error":"snapshot_not_found"}' ]
  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" \
    run bash "${BATS_TEST_TMPDIR}/app-restore" --name demo --snapshot 'x;y'
  [ "${lines[-1]}" = '{"ok":false,"script":"app-restore","error":"invalid_snapshot"}' ]
}

@test "app-backups lists the backups of the app" {
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup" OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_backup_tools
  app_script app-backups
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-backups" --name demo
  [ "$status" -eq 0 ]
  [ "$(jq -c '.snapshots | map([.id, .kind])' <<<"${lines[-1]}")" = '[["1a2b3c4d","manual"]]' ]
  grep -q 'snapshots --json --no-lock --tag app:demo' "${BATS_TEST_TMPDIR}/calls"
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-backups" --name ../x
  [ "${lines[-1]}" = '{"ok":false,"script":"app-backups","error":"invalid_name"}' ]
}

@test "app-backups --all names every app with backups; app-backup-delete forgets them all" {
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup" OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_backup_tools
  app_script app-backups
  app_script app-backup-delete
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-backups" --all
  [ "$status" -eq 0 ]
  [ "$(jq -c '.apps | map([.name, .count, .directory])' <<<"${lines[-1]}")" = '[["demo",1,true]]' ]
  grep -q 'snapshots --json --no-lock --tag app$' "${BATS_TEST_TMPDIR}/calls"

  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-backup-delete" --name demo
  [ "$status" -eq 0 ]
  [ "$(jq -r '.deleted' <<<"${lines[-1]}")" = 1 ]
  grep -q "forget --quiet --prune 1a2b3c4d0\{56\}$" "${BATS_TEST_TMPDIR}/calls"
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-backup-delete" --name 'demo;x'
  [ "${lines[-1]}" = '{"ok":false,"script":"app-backup-delete","error":"invalid_name"}' ]
}

@test "app-backup-delete --snapshot forgets one backup of the app only" {
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup" OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_backup_tools
  app_script app-backup-delete
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-backup-delete" --name demo --snapshot 1a2b3c4d
  [ "$status" -eq 0 ]
  [ "$(jq -r '.deleted' <<<"${lines[-1]}")" = 1 ]
  grep -q "forget --quiet --prune 1a2b3c4d0\{56\}$" "${BATS_TEST_TMPDIR}/calls"

  : >"${BATS_TEST_TMPDIR}/calls"
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-backup-delete" --name demo --snapshot 9f9f9f9f
  [ "${lines[-1]}" = '{"ok":false,"script":"app-backup-delete","error":"snapshot_not_found"}' ]
  ! grep -q forget "${BATS_TEST_TMPDIR}/calls"
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-backup-delete" --name demo --snapshot 'x y'
  [ "${lines[-1]}" = '{"ok":false,"script":"app-backup-delete","error":"invalid_snapshot"}' ]
}

@test "app-recover puts the whole directory of a gone app back, never over an existing one" {
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup" OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_backup_tools
  app_script app-recover
  # demo exists: refused.
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-recover" --name demo
  [ "${lines[-1]}" = '{"ok":false,"script":"app-recover","error":"directory_exists"}' ]

  rm -rf "${OWP_APPS_DIR}/demo"
  # The fake restore writes data/file; compose.yaml comes with it here.
  sed -i 's#echo restored >"\${target}#echo "services: {}" >"\${target}'"${OWP_APPS_DIR}"'/demo/compose.yaml"; echo restored >"\${target}#' "${BATS_TEST_TMPDIR}/bin/restic"
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-recover" --name demo
  [ "$status" -eq 0 ]
  [ "$(jq -r '.snapshot' <<<"${lines[-1]}")" = 1a2b3c4d ]
  [ -f "${OWP_APPS_DIR}/demo/compose.yaml" ]
  grep -q "restore 1a2b3c4d0\{56\} --target / --include ${OWP_APPS_DIR}/demo$" "${BATS_TEST_TMPDIR}/calls"

  rm -rf "${OWP_APPS_DIR}/demo"
  OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" run bash "${BATS_TEST_TMPDIR}/app-recover" --name demo --snapshot 9f9f9f9f
  [ "${lines[-1]}" = '{"ok":false,"script":"app-recover","error":"snapshot_not_found"}' ]
}

@test "app-read reports a missing directory and refuses bad names" {
  read_copy
  OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps" run bash "${BATS_TEST_TMPDIR}/app-read" --name nothing
  [ "${lines[-1]}" = '{"ok":true,"script":"app-read","name":"nothing","exists":false}' ]
  run bash "${BATS_TEST_TMPDIR}/app-read" --name ../etc
  [ "${lines[-1]}" = '{"ok":false,"script":"app-read","error":"invalid_name"}' ]
}

@test "only the ports of the domains are allowed, on 127.0.0.1" {
  local ports="${BATS_TEST_TMPDIR}/ports.json" resolved="${BATS_TEST_TMPDIR}/r.json"
  printf '[{"service":"web","port":80,"host_port":20001}]' >"$ports"
  cat >"$resolved" <<'JSON'
{"services":{
  "web":{"image":"nginx","ports":[{"mode":"ingress","host_ip":"127.0.0.1","target":80,"published":"20001","protocol":"tcp"}]},
  "db":{"image":"postgres","ports":[{"mode":"ingress","host_ip":"127.0.0.1","target":5432,"published":"20002","protocol":"tcp"}]},
  "dns":{"image":"x","ports":[{"mode":"ingress","host_ip":"127.0.0.1","target":80,"published":"20001","protocol":"udp"}]},
  "pub":{"image":"x","ports":[{"mode":"ingress","host_ip":"0.0.0.0","target":80,"published":"20001","protocol":"tcp"}]}}}
JSON
  run owp_app_violations "$resolved" /srv/owpanel/apps/x/data /srv/owpanel/apps/x "$ports"
  [ "$status" -eq 0 ]
  [[ "$output" != *"web:"* ]]
  [[ "$output" == *"db: port 127.0.0.1:20002->5432"* ]]
  [[ "$output" == *"dns: port 127.0.0.1:20001->80"* ]]
  [[ "$output" == *"pub: port 0.0.0.0:20001->80"* ]]
  # Without domains no port at all.
  run owp_app_violations "$resolved" /srv/owpanel/apps/x/data /srv/owpanel/apps/x
  [[ "$output" == *"web: port 127.0.0.1:20001->80"* ]]
}

@test "the gateway takes the keys of app domains besides website users" {
  # shellcheck source=server/lib/site.sh
  source "${ROOT}/server/lib/site.sh"
  owp_valid_app_key owa20001
  owp_valid_app_key owa29999
  local key
  for key in owa19999 owa30000 ow20001 owa2000; do
    ! owp_valid_app_key "$key" || { echo "accepted: $key"; return 1; }
  done
}

@test "the gateway lets WebSockets through and keeps the connection for other requests" {
  # shellcheck disable=SC2016  # nginx variables, not shell
  grep -qF 'proxy_set_header Connection $owpanel_connection;' "${ROOT}/server/templates/nginx/gateway-proxy.conf"
  # shellcheck disable=SC2016
  grep -qF 'proxy_set_header Upgrade $http_upgrade;' "${ROOT}/server/templates/nginx/gateway-proxy.conf"
  # shellcheck disable=SC2016
  grep -qF 'map $http_upgrade $owpanel_connection' "${ROOT}/server/templates/nginx/owpanel-websocket.conf"
  # The map comes before the file that uses it.
  [ "$(grep -n 'conf.d/owpanel-websocket.conf' "${ROOT}/server/provision/modules/nginx.sh" | head -1 | cut -d: -f1)" -lt \
    "$(grep -n 'for file in fastcgi-php headers gateway-headers gateway-proxy' "${ROOT}/server/provision/modules/nginx.sh" | cut -d: -f1)" ]
}

@test "image references are split into registry, repository and tag" {
  run owp_app_image_parts nginx
  [ "$output" = "registry-1.docker.io library/nginx latest" ]
  run owp_app_image_parts postgres:17-alpine
  [ "$output" = "registry-1.docker.io library/postgres 17-alpine" ]
  run owp_app_image_parts docker.io/library/redis:7
  [ "$output" = "registry-1.docker.io library/redis 7" ]
  run owp_app_image_parts ghcr.io/pocket-id/pocket-id:v1
  [ "$output" = "ghcr.io pocket-id/pocket-id v1" ]
  run owp_app_image_parts registry.example.org:5000/team/app
  [ "$output" = "registry.example.org:5000 team/app latest" ]
  run owp_app_image_parts n8nio/n8n
  [ "$output" = "registry-1.docker.io n8nio/n8n latest" ]
  run owp_app_image_parts "nginx@sha256:$(printf 'a%.0s' {1..64})"
  [ "$status" -ne 0 ]
  run owp_app_image_parts 'evil/../x:1'
  [ "$status" -ne 0 ]
  run owp_app_image_parts 'x:a b'
  [ "$status" -ne 0 ]
}

# A fake registry through curl: Docker Hub wants a token, ghcr.io answers
# at once, private.example.org does not answer. The digest of nginx is new.
fake_registry() {
  local bin="${BATS_TEST_TMPDIR}/bin"
  mkdir -p "$bin"
  cat >"${bin}/curl" <<STUB
#!/bin/bash
echo "curl \$*" >>"${BATS_TEST_TMPDIR}/curl-calls"
case "\$*" in
  *"https://auth.docker.io/token"*) printf '{"token":"tok123"}' ;;
  # Reading the version of the newer nginx (E-255): index, manifest, config.
  *"--fail --proto"*"Authorization: Bearer tok123"*"nginx/manifests/alpine")
    printf '{"manifests":[{"digest":"sha256:%s","platform":{"os":"linux","architecture":"arm64"}},{"digest":"sha256:%s","platform":{"os":"linux","architecture":"amd64"}}]}' "\$(printf 'f%.0s' {1..64})" "\$(printf 'd%.0s' {1..64})" ;;
  *"--fail --proto"*"Authorization: Bearer tok123"*"nginx/manifests/sha256:dddd"*)
    printf '{"config":{"digest":"sha256:%s"}}' "\$(printf 'e%.0s' {1..64})" ;;
  *"--fail --proto"*"Authorization: Bearer tok123"*"--location"*"nginx/blobs/sha256:eeee"*)
    printf '{"config":{"Labels":{"org.opencontainers.image.version":"1.27.1"}}}' ;;
  *"Authorization: Bearer tok123"*"registry-1.docker.io/v2/library/nginx/manifests/alpine"*)
    printf 'HTTP/1.1 200 OK\r\nDocker-Content-Digest: sha256:%s\r\n\r\n' "\$(printf 'b%.0s' {1..64})" ;;
  *"registry-1.docker.io/v2/"*)
    printf 'HTTP/1.1 401 Unauthorized\r\nWww-Authenticate: Bearer realm="https://auth.docker.io/token",service="registry.docker.io",scope="repository:library/nginx:pull"\r\n\r\n' ;;
  *"ghcr.io/v2/pocket-id/pocket-id/manifests/v1"*)
    printf 'HTTP/2 200\r\ndocker-content-digest: sha256:%s\r\n\r\n' "\$(printf 'c%.0s' {1..64})" ;;
  *) exit 6 ;;
esac
STUB
  chmod +x "${bin}/curl"
}

@test "app-images compares the digests in the registry with the images the containers run" {
  export OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps" OWP_APP_LOCK_DIR="${BATS_TEST_TMPDIR}/locks"
  local bin="${BATS_TEST_TMPDIR}/bin" a b c
  a="$(printf 'a%.0s' {1..64})" c="$(printf 'c%.0s' {1..64})"
  mkdir -p "${OWP_APPS_DIR}/demo" "$bin"
  printf '{"services":{"web":{"image":"nginx:alpine"},"id":{"image":"ghcr.io/pocket-id/pocket-id:v1"},"priv":{"image":"private.example.org/x:1"},"pin":{"image":"redis@sha256:%s"}}}' "$a" \
    >"${OWP_APPS_DIR}/demo/compose.resolved.json"
  cat >"${bin}/docker" <<STUB
#!/bin/bash
case "\$*" in
  *" ps --all --format "*) printf 'web\taaaaaaaaaaaa\nid\tcccccccccccc\n' ;;
  "inspect --format {{.Image}} aaaaaaaaaaaa") echo "sha256:${a}" ;;
  "inspect --format {{.Image}} cccccccccccc") echo "sha256:1111" ;;
  "image inspect sha256:${a}") printf '[{"Id":"sha256:${a}","RepoDigests":["nginx@sha256:${a}"],"Config":{"Labels":{"org.opencontainers.image.version":"1.27.0"}}}]' ;;
  "image inspect sha256:1111") printf '[{"Id":"sha256:1111","RepoDigests":["ghcr.io/pocket-id/pocket-id@sha256:${c}"]}]' ;;
  "image inspect private.example.org/x:1") printf '[{"Id":"sha256:2222","RepoDigests":[]}]' ;;
  *) exit 1 ;;
esac
STUB
  chmod +x "${bin}/docker"
  fake_registry
  printf 'ROLE=application\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  app_script app-images
  OWP_DOCKER="${bin}/docker" OWP_CURL="${bin}/curl" run bash "${BATS_TEST_TMPDIR}/app-images"
  [ "$status" -eq 0 ]
  [ "$(jq -c '.apps' <<<"${lines[-1]}")" = '[{"name":"demo","images":[{"service":"web","image":"nginx:alpine","state":"update","version":"1.27.0","latest":"1.27.1","digest":"sha256:'"$(printf 'b%.0s' {1..64})"'"},{"service":"id","image":"ghcr.io/pocket-id/pocket-id:v1","state":"current","version":"","latest":"","digest":""},{"service":"priv","image":"private.example.org/x:1","state":"unknown","version":"","latest":"","digest":""},{"service":"pin","image":"redis@sha256:'"$a"'","state":"pinned","version":"","latest":"","digest":""}]}]' ]
  # HEAD requests, the token and for the newer image only manifests and
  # its config (E-255); no layer pulled.
  ! grep -v -- '--head\|auth.docker.io/token\|/manifests/\|/blobs/sha256:eeee' "${BATS_TEST_TMPDIR}/curl-calls"
  [ "$(grep -c '/blobs/' "${BATS_TEST_TMPDIR}/curl-calls")" -eq 1 ]
  grep -q 'scope=repository:library/nginx:pull' "${BATS_TEST_TMPDIR}/curl-calls"

  OWP_DOCKER="${bin}/docker" OWP_CURL="${bin}/curl" run bash "${BATS_TEST_TMPDIR}/app-images" --name gone
  [ "${lines[-1]}" = '{"ok":false,"script":"app-images","error":"app_not_found"}' ]
}

# A fake docker for app-update: web runs, worker is stopped; a pull gives
# web a new image. Docker Compose runs with a clean environment, so the
# failures are switched with files.
fake_update_docker() {
  local bin="${BATS_TEST_TMPDIR}/bin"
  mkdir -p "$bin" "${OWP_APPS_DIR}/demo"
  printf '{"services":{"web":{"image":"nginx:alpine"},"worker":{"image":"busybox:1"}}}' >"${OWP_APPS_DIR}/demo/compose.resolved.json"
  cat >"${bin}/docker" <<STUB
#!/bin/bash
echo "docker \$*" >>"${BATS_TEST_TMPDIR}/calls"
state="${BATS_TEST_TMPDIR}/pulled"
case "\$*" in
  *" pull --quiet"|*" pull --quiet "*) [ ! -e "${BATS_TEST_TMPDIR}/pull-fails" ] || exit 1; touch "\$state" ;;
  "image inspect --format {{.Id}} nginx:alpine") [ -e "\$state" ] && echo sha256:new || echo sha256:old ;;
  "image inspect --format {{.Id}} busybox:1") echo sha256:box ;;
  *" ps --all --quiet") printf 'aaaaaaaaaaaa\\nbbbbbbbbbbbb\\n' ;;
  inspect*) if [ -e "${BATS_TEST_TMPDIR}/broken" ]; then web=exited; else web=running; fi
    printf '[{"Config":{"Labels":{"com.docker.compose.service":"web"},"Image":"nginx:alpine"},"State":{"Status":"%s","ExitCode":0,"StartedAt":"2026-12-08T07:00:00.1Z"}},{"Config":{"Labels":{"com.docker.compose.service":"worker"},"Image":"busybox:1"},"State":{"Status":"exited","ExitCode":0}}]' "\$web" ;;
  *" up --detach "*) [ ! -e "${BATS_TEST_TMPDIR}/up-breaks" ] || touch "${BATS_TEST_TMPDIR}/broken" ;;
  "image tag "*) rm -f "${BATS_TEST_TMPDIR}/broken" ;;
esac
STUB
  chmod +x "${bin}/docker"
  printf 'ROLE=application\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
}

@test "app-update pulls, recreates the running services only and removes the old image" {
  export OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_update_docker
  app_script app-update
  sed -i 's/^  owp_check_os$/  :/' "${BATS_TEST_TMPDIR}/app-update"
  OWP_APP_SETTLE=0 OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-update" --name demo
  [ "$status" -eq 0 ]
  [ "$(jq -c '.updated' <<<"${lines[-1]}")" = '["web"]' ]
  grep -q 'compose .* up --detach --no-deps --quiet-pull web$' "${BATS_TEST_TMPDIR}/calls"
  ! grep -q 'up .*worker' "${BATS_TEST_TMPDIR}/calls"
  grep -q '^docker image rm sha256:old$' "${BATS_TEST_TMPDIR}/calls"

  # Nothing new: nothing is recreated.
  : >"${BATS_TEST_TMPDIR}/calls"
  OWP_APP_SETTLE=0 OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-update" --name demo
  [ "$(jq -c '.updated' <<<"${lines[-1]}")" = '[]' ]
  ! grep -q ' up ' "${BATS_TEST_TMPDIR}/calls"
}

@test "app-update takes only the named services (E-275)" {
  export OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_update_docker
  app_script app-update
  sed -i 's/^  owp_check_os$/  :/' "${BATS_TEST_TMPDIR}/app-update"
  OWP_APP_SETTLE=0 OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-update" --name demo --service web
  [ "$status" -eq 0 ]
  [ "$(jq -c '.updated' <<<"${lines[-1]}")" = '["web"]' ]
  grep -q 'compose .* pull --quiet web$' "${BATS_TEST_TMPDIR}/calls"
  grep -q 'compose .* up --detach --no-deps --quiet-pull --pull missing web$' "${BATS_TEST_TMPDIR}/calls"

  : >"${BATS_TEST_TMPDIR}/calls"
  OWP_APP_SETTLE=0 OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-update" --name demo --service gone
  [ "${lines[-1]}" = '{"ok":false,"script":"app-update","error":"service_not_found"}' ]
  ! grep -q ' pull ' "${BATS_TEST_TMPDIR}/calls"
  for bad in '--quiet' 'a b' '$(id)'; do
    OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-update" --name demo --service "$bad"
    [[ "${lines[-1]}" == *'"error":"invalid_arguments"'* ]]
  done
}

@test "app-update puts the previous image back when the app does not run with the new one" {
  export OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_update_docker
  app_script app-update
  sed -i 's/^  owp_check_os$/  :/' "${BATS_TEST_TMPDIR}/app-update"
  touch "${BATS_TEST_TMPDIR}/up-breaks"
  OWP_APP_SETTLE=0 OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-update" --name demo
  [ "${lines[-1]}" = '{"ok":false,"script":"app-update","error":"app_update_failed"}' ]
  grep -q '^docker image tag sha256:old nginx:alpine$' "${BATS_TEST_TMPDIR}/calls"
  ! grep -q 'image rm' "${BATS_TEST_TMPDIR}/calls"

  rm -f "${BATS_TEST_TMPDIR}/pulled"
  : >"${BATS_TEST_TMPDIR}/calls"
  touch "${BATS_TEST_TMPDIR}/pull-fails"
  OWP_APP_SETTLE=0 OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" run bash "${BATS_TEST_TMPDIR}/app-update" --name demo
  [ "${lines[-1]}" = '{"ok":false,"script":"app-update","error":"app_pull_failed"}' ]
  ! grep -q ' up ' "${BATS_TEST_TMPDIR}/calls"
}

@test "app-backup --before-update tags the backup and keeps the last five" {
  export OWP_BACKUP_DIR="${BATS_TEST_TMPDIR}/backup" OWP_APPS_DIR="${BATS_TEST_TMPDIR}/apps"
  fake_backup_tools
  app_script app-backup
  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" \
    run bash "${BATS_TEST_TMPDIR}/app-backup" --name demo --before-update
  [ "$status" -eq 0 ]
  [ "$(jq -r '.kind' <<<"${lines[-1]}")" = "update" ]
  grep -q 'backup --json --quiet --tag app,app:demo,update ' "${BATS_TEST_TMPDIR}/calls"
  grep -q 'forget --quiet --prune --tag app:demo,update --group-by tags --keep-last 5' "${BATS_TEST_TMPDIR}/calls"
  ! grep -q 'tag app:demo,schedule' "${BATS_TEST_TMPDIR}/calls"
  OWP_DOCKER="${BATS_TEST_TMPDIR}/bin/docker" OWP_RESTIC_BIN="${BATS_TEST_TMPDIR}/bin/restic" \
    run bash "${BATS_TEST_TMPDIR}/app-backup" --name demo --manual --before-update
  [ "${lines[-1]}" = '{"ok":false,"script":"app-backup","error":"invalid_arguments"}' ]
}

@test "app-networks lists the networks with subnets and the containers in them" {
  local bin="${BATS_TEST_TMPDIR}/bin" a b n1 n2
  a="$(printf 'a%.0s' {1..64})" b="$(printf 'b%.0s' {1..64})" n1="$(printf '1%.0s' {1..64})" n2="$(printf '2%.0s' {1..64})"
  mkdir -p "$bin"
  cat >"${bin}/docker" <<STUB
#!/bin/bash
case "\$*" in
  "network ls --quiet --no-trunc") printf '%s\n%s\n' "$n1" "$n2" ;;
  "network inspect $n1 $n2") cat <<JSON
[{"Name":"bridge","Driver":"bridge","Scope":"local","Internal":false,"Labels":{},
  "IPAM":{"Config":[{"Subnet":"172.17.0.0/16","Gateway":"172.17.0.1"}]},"Containers":{}},
 {"Name":"owpanel-demo_default","Driver":"bridge","Scope":"local","Internal":false,
  "Labels":{"com.docker.compose.project":"owpanel-demo","com.docker.compose.network":"default"},
  "IPAM":{"Config":[{"Subnet":"172.18.0.0/16","Gateway":"172.18.0.1"}]},
  "Containers":{"$a":{"Name":"owpanel-demo-web-1","IPv4Address":"172.18.0.2/16","IPv6Address":""},
                "$b":{"Name":"owpanel-demo-db-1","IPv4Address":"172.18.0.3/16","IPv6Address":""}}}]
JSON
  ;;
  "ps --quiet --no-trunc") printf '%s\n%s\n' "$a" "$b" ;;
  "inspect $a $b") cat <<JSON
[{"Id":"$a","Config":{"Labels":{"com.docker.compose.project":"owpanel-demo","com.docker.compose.service":"web"}},
  "NetworkSettings":{"Ports":{"80/tcp":[{"HostIp":"127.0.0.1","HostPort":"20001"}],"443/tcp":null}}},
 {"Id":"$b","Config":{"Labels":{"com.docker.compose.project":"owpanel-demo","com.docker.compose.service":"db"}},
  "NetworkSettings":{"Ports":{}}}]
JSON
  ;;
  *) exit 1 ;;
esac
STUB
  chmod +x "${bin}/docker"
  printf 'ROLE=application\nPRIVATE_NETS=10.0.0.0/16\n' >"$OWP_ROLE_FILE"
  app_script app-networks
  OWP_DOCKER="${bin}/docker" run bash "${BATS_TEST_TMPDIR}/app-networks"
  [ "$status" -eq 0 ]
  [ "$(jq -c '.networks | map([.name, .project, .subnets[0].subnet, .subnets[0].gateway])' <<<"${lines[-1]}")" = '[["owpanel-demo_default","demo","172.18.0.0/16","172.18.0.1"],["bridge","","172.17.0.0/16","172.17.0.1"]]' ]
  [ "$(jq -c '.networks[0].containers' <<<"${lines[-1]}")" = '[{"name":"owpanel-demo-db-1","project":"demo","service":"db","ipv4":"172.18.0.3","ipv6":"","ports":[]},{"name":"owpanel-demo-web-1","project":"demo","service":"web","ipv4":"172.18.0.2","ipv6":"","ports":["127.0.0.1:20001->80/tcp"]}]' ]
  run bash "${BATS_TEST_TMPDIR}/app-networks" --all
  [ "${lines[-1]}" = '{"ok":false,"script":"app-networks","error":"invalid_arguments"}' ]
}
