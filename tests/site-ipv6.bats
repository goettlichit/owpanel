#!/usr/bin/env bats
# Own IPv6 address per website at the gateway (E-206).

ROOT="${BATS_TEST_DIRNAME}/.."

setup() {
  source "${ROOT}/server/lib/common.sh"
  source "${ROOT}/server/lib/site.sh"
  SCRIPT="${BATS_TEST_TMPDIR}/gateway-ipv6"
  sed "s#/opt/owpanel/lib/#${ROOT}/server/lib/#" "${ROOT}/server/bin/gateway-ipv6" >"$SCRIPT"
}

@test "each block also listens at the website's own address" {
  local conf="${BATS_TEST_TMPDIR}/site.conf"
  owp_site_gateway "${ROOT}/server/templates/nginx" "$conf" https example.de ow38217 1 1 72 90 01abc 2001:db8:c17:a010::3:8217
  # Shared listeners stay; each gets its own one right after it.
  [ "$(grep -c 'listen \[::\]:80;' "$conf")" -eq "$(grep -c 'listen \[2001:db8:c17:a010::3:8217\]:80;' "$conf")" ]
  [ "$(grep -c 'listen \[::\]:443 ssl;' "$conf")" -eq "$(grep -c 'listen \[2001:db8:c17:a010::3:8217\]:443 ssl;' "$conf")" ]
  [ "$(grep -c 'listen \[::\]:443 quic;' "$conf")" -eq "$(grep -c 'listen \[2001:db8:c17:a010::3:8217\]:443 quic;' "$conf")" ]
  [ "$(grep -c 'listen \[2001:db8:c17:a010::3:8217\]' "$conf")" -eq 6 ]
  grep -A1 'listen \[::\]:443 quic;' "$conf" | grep -q 'listen \[2001:db8:c17:a010::3:8217\]:443 quic;'

  owp_site_gateway "${ROOT}/server/templates/nginx" "$conf" http example.de ow38217 0 0 72 90 01abc
  ! grep -q '2001:db8' "$conf"
}

@test "only global addresses in the panel's form are taken" {
  owp_valid_site_ipv6 2001:db8:c17:a010::3:8217
  owp_valid_site_ipv6 2001:db8:1:2::1:42
  ! owp_valid_site_ipv6 fe80::1
  ! owp_valid_site_ipv6 '2a01:4f8::1;'
  ! owp_valid_site_ipv6 '2001:db8:c17:a010::3:8217]:80; include /etc/x'
  ! owp_valid_site_ipv6 2A01:4F8::1
  ! owp_valid_site_ipv6 2001:db8:c17:a010:0:0:3:8217
}

@test "gateway-ipv6 checks its arguments before anything else" {
  run bash "$SCRIPT"
  [[ "${lines[-1]}" == *'"error":"invalid_arguments"'* ]]
  run bash "$SCRIPT" --prefix 2001:db8:c17:a010 --off
  [[ "${lines[-1]}" == *'"error":"invalid_arguments"'* ]]
  for prefix in fe80:0:0:0 2001:db8:c17 2001:db8:c17:a010:1 2001:DB8:c17:a010 '2001:db8:c17:a010;x' 1000:1:2:3; do
    run bash "$SCRIPT" --prefix "$prefix"
    [[ "${lines[-1]}" == *'"error":"invalid_prefix"'* ]]
  done
}

@test "gateway-ipv6 is allowed for the agent and has its unit" {
  grep -q '/opt/owpanel/bin/gateway-ipv6' "${ROOT}/server/templates/sudoers/owpanel-agent"
  grep -q 'route replace local ${PREFIX}::/64 dev lo' "${ROOT}/server/templates/systemd/owpanel-site-ipv6.service"
  # HTTP/3 answers from an own address only with ip_nonlocal_bind (E-212).
  grep -q '^ExecStart=/usr/sbin/sysctl -q -w net.ipv6.ip_nonlocal_bind=1$' "${ROOT}/server/templates/systemd/owpanel-site-ipv6.service"
  grep -q '^ExecStop=-/usr/sbin/sysctl -q -w net.ipv6.ip_nonlocal_bind=0$' "${ROOT}/server/templates/systemd/owpanel-site-ipv6.service"
}
