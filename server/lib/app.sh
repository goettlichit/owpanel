# shellcheck shell=bash
# Helpers for the scripts of Docker apps on an application server (E-219,
# E-222). Sourced after common.sh, never executed.
#
# An app is the Compose project owpanel-<name> in /srv/owpanel/apps/<name>/:
#   compose.yaml           the Compose file as the administrator pasted it
#   owpanel.env            its variables and secrets (E-222), 0600
#   compose.resolved.json  what Docker made of both and the script checked;
#                          the only file Docker runs the app from
#   data/                  the only place for bind mounts (E-222)
# Everything belongs to root; the directory is 0700.

# Tests point these elsewhere; sudo drops them.
OWP_APPS_DIR="${OWP_APPS_DIR:-/srv/owpanel/apps}"
OWP_DOCKER="${OWP_DOCKER:-docker}"
OWP_JQ="${OWP_JQ:-jq}"
# The unprivileged user that reads a pasted Compose file first, so that
# paths in it (env_file, extends, include) cannot read files of root.
OWP_COMPOSE_READER="${OWP_COMPOSE_READER:-nobody}"

# Apps run on application servers only (E-219).
owp_require_application() {
  owp_application || owp_die "not_an_application_server" "Docker apps run on application servers only"
}

# App names: lowercase letters, digits and hyphens, 2 to 32 characters,
# starting with a letter, as part of the project name owpanel-<name>.
owp_valid_app_name() {
  [[ "$1" =~ ^[a-z][a-z0-9-]{0,30}[a-z0-9]$ && "$1" != *--* ]]
}

owp_app_dir() {
  printf '%s/%s\n' "$OWP_APPS_DIR" "$1"
}

owp_app_project() {
  printf 'owpanel-%s\n' "$1"
}

# Docker Compose for an installed app, from its checked file only and with
# a clean environment, so nothing of the caller's reaches the app.
# Usage: owp_app_compose <name> <compose arguments>...
owp_app_compose() {
  local name="$1" dir
  shift
  dir="$(owp_app_dir "$name")"
  env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin HOME=/root \
    "$OWP_DOCKER" compose --project-name "$(owp_app_project "$name")" --project-directory "$dir" \
    --file "${dir}/compose.resolved.json" --env-file /dev/null "$@"
}

# One run per app at a time; pulling images may take minutes, so this is
# not the global lock of owp_lock, which website scripts wait for.
# Usage: owp_app_lock <name> <seconds>
owp_app_lock() {
  # Created by root, so owned by root; tests point it elsewhere.
  install -d -m 0755 "${OWP_APP_LOCK_DIR:-/run/owpanel-apps}"
  exec 8>"${OWP_APP_LOCK_DIR:-/run/owpanel-apps}/${1}.lock"
  flock -w "$2" 8 || owp_die "app_busy" "another task of app ${1} is running"
}

# The services of an app as a JSON list, e.g.
# [{"service":"web","state":"running","health":"healthy","image":"x:1",
#   "exit_code":0,"started_at":"2026-12-06T21:16:05Z"}]
# started_at only while the container runs, otherwise "".
# Usage: owp_app_services_json <name>
owp_app_services_json() {
  local name="$1" id
  local -a ids=()
  if [[ ! -f "$(owp_app_dir "$name")/compose.resolved.json" ]]; then
    printf '[]'
    return 0
  fi
  while IFS= read -r id; do
    [[ ! "$id" =~ ^[0-9a-f]{12,64}$ ]] || ids+=("$id")
  done < <(owp_app_compose "$name" ps --all --quiet 2>/dev/null || true)
  if [[ "${#ids[@]}" -eq 0 ]]; then
    printf '[]'
    return 0
  fi
  "$OWP_DOCKER" inspect "${ids[@]}" 2>/dev/null \
    | "$OWP_JQ" -c '[.[] | {
        service: (.Config.Labels["com.docker.compose.service"] // "" | tostring),
        container: (.Name // "" | tostring | ltrimstr("/")),
        state: (.State.Status // "" | tostring),
        health: (.State.Health.Status // "" | tostring),
        image: (.Config.Image // "" | tostring),
        exit_code: (.State.ExitCode // 0 | if type == "number" then . else 0 end),
        started_at: (if .State.Status == "running" then (.State.StartedAt // "" | tostring | sub("\\.[0-9]+Z$"; "Z")) else "" end)}]
      | sort_by(.service)' 2>/dev/null \
    || printf '[]'
}

# Reasons why a resolved Compose file may not run, one per line; nothing
# if it may (E-222, docs/SICHERHEIT.md "Docker-Apps"). <data> is the only
# directory bind mounts may come from, <dir> the app's directory, which
# secrets and configs may come from. <ports> lists the only ports allowed,
# those of the app's domains on 127.0.0.1 (E-227); without it none.
# Usage: owp_app_violations <resolved json> <data dir> <app dir> [<ports json>]
owp_app_violations() {
  local allowed='[]'
  [[ -z "${4:-}" ]] || allowed="$(cat -- "$4")"
  # shellcheck disable=SC2016  # a jq program, not shell
  "$OWP_JQ" -r --arg data "$2" --arg dir "$3" --argjson allowed "$allowed" '
    def under($base): type == "string" and (. == $base or startswith($base + "/"));
    def forbidden_mode: type == "string" and (. == "host" or startswith("container:"));
    (.services // {} | to_entries[] | .key as $s | .value |
      (if .privileged == true then "\($s): privileged" else empty end),
      (if (.cap_add // []) | length > 0 then "\($s): cap_add" else empty end),
      (if (.devices // []) | length > 0 then "\($s): devices" else empty end),
      (if (.device_cgroup_rules // []) | length > 0 then "\($s): device_cgroup_rules" else empty end),
      (if (.gpus // null) != null then "\($s): gpus" else empty end),
      (if ([.deploy.resources.reservations.devices // [] | .[]] | length) > 0 then "\($s): deploy devices" else empty end),
      (if (.network_mode // "") | forbidden_mode then "\($s): network_mode \(.network_mode)" else empty end),
      (if (.pid // "") | forbidden_mode then "\($s): pid \(.pid)" else empty end),
      (if (.ipc // "") | forbidden_mode then "\($s): ipc \(.ipc)" else empty end),
      (if (.uts // "") == "host" then "\($s): uts host" else empty end),
      (if (.userns_mode // "") == "host" then "\($s): userns_mode host" else empty end),
      (if (.cgroup // "") == "host" then "\($s): cgroup host" else empty end),
      (if (.cgroup_parent // "") != "" then "\($s): cgroup_parent" else empty end),
      (if (.runtime // "") != "" then "\($s): runtime" else empty end),
      (if (.sysctls // {}) | length > 0 then "\($s): sysctls" else empty end),
      (if (.security_opt // []) | map(ascii_downcase | test("unconfined|disable")) | any then "\($s): security_opt" else empty end),
      (if .build != null then "\($s): build" else empty end),
      (if (.pull_policy // "") == "build" then "\($s): pull_policy build" else empty end),
      (if .provider != null then "\($s): provider" else empty end),
      (if (.image // "") == "" then "\($s): no image" else empty end),
      (if (.container_name // "") != "" and ((.container_name | tostring | test("^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$")) | not)
        then "\($s): container_name \(.container_name)" else empty end),
      (if (.volumes_from // []) | length > 0 then "\($s): volumes_from" else empty end),
      (if (.external_links // []) | length > 0 then "\($s): external_links" else empty end),
      (if ((.post_start // []) + (.pre_stop // [])) | map(.privileged == true) | any then "\($s): privileged hook" else empty end),
      (.ports // [] | .[] | . as $p |
        if any($allowed[]; .service == $s and .port == ($p.target | tonumber? // -1)
            and (.host_port | tostring) == ($p.published | tostring) and $p.host_ip == "127.0.0.1"
            and ($p.protocol // "tcp") == "tcp")
        then empty else "\($s): port \($p.host_ip // "")\(if $p.host_ip then ":" else "" end)\($p.published // "")->\($p.target)" end),
      (.volumes // [] | .[] |
        if .type == "bind" then
          (if (.source | under($data)) then empty else "\($s): bind mount \(.source)" end)
        elif .type == "tmpfs" then empty
        else "\($s): \(.type) volume" end)
    ),
    ([.services // {} | .[] | .container_name // empty] | group_by(.)[] | select(length > 1) | "container_name \(.[0]) twice"),
    (.volumes // {} | keys[] | "volume \(.)"),
    (.networks // {} | to_entries[] |
      (if .value.external == true then "network \(.key): external" else empty end),
      (if ((.value.driver // "bridge") != "bridge") then "network \(.key): driver \(.value.driver)" else empty end)),
    ((.secrets // {}), (.configs // {}) | to_entries[] |
      (if .value.external == true then "\(.key): external" else empty end),
      (if (.value.file // null) != null and ((.value.file | under($dir)) | not) then "\(.key): file \(.value.file)" else empty end))
  ' "$1"
}

# Fixed container names (container_name, E-244) a container of another
# Compose project or outside Compose already uses on this server; names are
# unique on the whole server. One per line.
# Usage: owp_app_name_conflicts <resolved json> <app name>
owp_app_name_conflicts() {
  local container filter owner
  while IFS= read -r container; do
    [[ "$container" =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$ ]] || continue
    # The filter is a regular expression: the whole name, dots literal.
    filter="name=^/${container//./\\.}$"
    owner="$("$OWP_DOCKER" ps --all --filter "$filter" --format '{{.ID}} {{.Label "com.docker.compose.project"}}' 2>/dev/null | head -n 1)"
    if [[ -n "$owner" && "${owner#* }" != "owpanel-$2" ]]; then
      printf '%s\n' "$container"
    fi
  done < <("$OWP_JQ" -r '.services // {} | .[] | .container_name // empty' "$1")
}

# Bind mounts whose real path leaves <data>, e.g. through a symbolic link
# a container wrote into its data. One per line.
# Usage: owp_app_bind_escapes <resolved json> <data dir>
owp_app_bind_escapes() {
  local source real
  while IFS= read -r source; do
    [[ -n "$source" ]] || continue
    real="$(realpath -m -- "$source")"
    [[ "$real" == "$2" || "$real" == "$2"/* ]] || printf '%s\n' "$source"
  done < <("$OWP_JQ" -r '.services // {} | .[] | .volumes // [] | .[] | select(.type == "bind") | .source' "$1")
}

# Image references Docker Compose resolved, split into registry, repository
# and tag for the registry API. Prints "<registry> <repository> <tag>", or
# nothing for a reference pinned to a digest or one it cannot read.
# Usage: owp_app_image_parts <reference>
owp_app_image_parts() {
  local ref="$1" registry="registry-1.docker.io" repo tag="latest" first last
  [[ "$ref" != *@* ]] || return 1
  repo="$ref"
  first="${ref%%/*}"
  if [[ "$ref" == */* && ("$first" == *.* || "$first" == *:* || "$first" == localhost) ]]; then
    registry="$first"
    repo="${ref#*/}"
    [[ "$registry" != "docker.io" && "$registry" != "index.docker.io" ]] || registry="registry-1.docker.io"
  fi
  last="${repo##*/}"
  if [[ "$last" == *:* ]]; then
    tag="${last##*:}"
    repo="${repo%:*}"
  fi
  [[ "$registry" != "registry-1.docker.io" || "$repo" == */* ]] || repo="library/${repo}"
  [[ "$registry" =~ ^[a-z0-9]([a-z0-9.-]{0,252})(:[0-9]{1,5})?$ ]] || return 1
  local component='[a-z0-9]+((\.|_|__|-+)[a-z0-9]+)*'
  [[ "$repo" =~ ^${component}(/${component})*$ && ${#repo} -le 255 ]] || return 1
  [[ "$tag" =~ ^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$ ]] || return 1
  printf '%s %s %s\n' "$registry" "$repo" "$tag"
}

# The digest a registry gives for a tag now, from a HEAD request without
# downloading anything (E-237); anonymous tokens only, as for public
# images. Prints sha256:…, nothing on any failure.
# Usage: owp_app_remote_digest <registry> <repository> <tag>
owp_app_remote_digest() {
  local registry="$1" repo="$2" tag="$3" headers challenge realm service scope token code
  local -a curl=("${OWP_CURL:-curl}" --silent --proto '=https' --tlsv1.2 --max-time 20)
  local accept="application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, application/vnd.docker.distribution.manifest.v2+json, application/vnd.oci.image.manifest.v1+json"
  local url="https://${registry}/v2/${repo}/manifests/${tag}"
  headers="$("${curl[@]}" --head --header "Accept: ${accept}" --dump-header - --output /dev/null "$url" 2>/dev/null | tr -d '\r')" || return 1
  code="$(sed -n '1s#^HTTP/[0-9.]* \([0-9]*\).*#\1#p' <<<"$headers")"
  if [[ "$code" == 401 ]]; then
    challenge="$(grep -i '^www-authenticate: *bearer ' <<<"$headers" | head -n 1)"
    realm="$(sed -n 's/.*realm="\([^"]*\)".*/\1/p' <<<"$challenge")"
    service="$(sed -n 's/.*service="\([^"]*\)".*/\1/p' <<<"$challenge")"
    scope="$(sed -n 's/.*scope="\([^"]*\)".*/\1/p' <<<"$challenge")"
    [[ "$realm" =~ ^https://[A-Za-z0-9.:/_-]+$ ]] || return 1
    [[ -n "$scope" ]] || scope="repository:${repo}:pull"
    token="$("${curl[@]}" --fail --get --data-urlencode "service=${service}" --data-urlencode "scope=${scope}" "$realm" 2>/dev/null \
      | "$OWP_JQ" -r '.token // .access_token // empty' 2>/dev/null)" || return 1
    [[ "$token" =~ ^[A-Za-z0-9._~+/=-]+$ ]] || return 1
    headers="$("${curl[@]}" --head --header "Accept: ${accept}" --header "Authorization: Bearer ${token}" \
      --dump-header - --output /dev/null "$url" 2>/dev/null | tr -d '\r')" || return 1
    code="$(sed -n '1s#^HTTP/[0-9.]* \([0-9]*\).*#\1#p' <<<"$headers")"
  fi
  [[ "$code" == 200 ]] || return 1
  grep -i '^docker-content-digest:' <<<"$headers" | head -n 1 | sed -n 's/^[^:]*: *\(sha256:[0-9a-f]\{64\}\) *$/\1/p' | grep .
}

# The digests of the image a service runs: its ID and RepoDigests, one per
# line. Without a container the image of the reference.
# Usage: owp_app_local_digests <container id or ""> <reference>
owp_app_local_digests() {
  local container="$1" ref="$2" image
  if [[ -n "$container" ]]; then
    image="$("$OWP_DOCKER" inspect --format '{{.Image}}' "$container" 2>/dev/null)" || image=""
  fi
  [[ -n "${image:-}" ]] || image="$ref"
  "$OWP_DOCKER" image inspect "$image" 2>/dev/null \
    | "$OWP_JQ" -r '.[0] | (.Id // empty), ((.RepoDigests // [])[] | sub("^[^@]*@"; ""))' 2>/dev/null || true
}

# Whether a newer image waits in the registry for each service of an app
# (E-237), as JSON, e.g.
# [{"service":"web","image":"nginx:alpine","state":"update"}]
# state: current, update, pinned (a digest in the reference) or unknown
# (the registry did not answer, e.g. a private one, or no local image).
# Usage: owp_app_images_json <name>
owp_app_images_json() {
  local name="$1" dir service ref parts container remote state locals out=""
  local -A remotes=() containers=()
  dir="$(owp_app_dir "$name")"
  [[ -f "${dir}/compose.resolved.json" ]] || { printf '[]'; return 0; }
  while IFS=$'\t' read -r service container; do
    if [[ -n "$service" && "$container" =~ ^[0-9a-f]{12,64}$ ]]; then
      containers["$service"]="$container"
    fi
  done < <(owp_app_compose "$name" ps --all --format '{{.Service}}	{{.ID}}' 2>/dev/null || true)
  while IFS=$'\t' read -r service ref; do
    [[ "$service" =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,62}$ && -n "$ref" ]] || continue
    if ! parts="$(owp_app_image_parts "$ref")"; then
      [[ "$ref" == *@* ]] && state="pinned" || state="unknown"
    else
      # One request per image, even if several services use it.
      if [[ -z "${remotes[$ref]+x}" ]]; then
        # shellcheck disable=SC2086 # three words
        remotes["$ref"]="$(owp_app_remote_digest $parts || true)"
      fi
      remote="${remotes[$ref]}"
      if [[ -z "$remote" ]]; then
        state="unknown"
      else
        locals="$(owp_app_local_digests "${containers[$service]:-}" "$ref")"
        if [[ -z "$locals" ]]; then
          state="unknown"
        elif grep -qxF "$remote" <<<"$locals"; then
          state="current"
        else
          state="update"
        fi
      fi
    fi
    # shellcheck disable=SC2016 # jq program
    out+="${out:+,}$("$OWP_JQ" -cn --arg s "$service" --arg i "$ref" --arg st "$state" '{service: $s, image: $i, state: $st}')"
  done < <("$OWP_JQ" -r '.services // {} | to_entries[] | [.key, (.value.image // "")] | @tsv' "${dir}/compose.resolved.json")
  printf '[%s]' "$out"
}
