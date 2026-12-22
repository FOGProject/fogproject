#!/bin/bash
#
# Guards GH-3017: under -y the installer offered DHCP clients a router taken
# from the default route of ANOTHER NIC (off the PXE subnet) and the
# systemd-resolved stub 127.0.0.53 as DNS, so UEFI PXE failed with PXE-E99.
#
#   tests/installer-dhcp-suggestions.test.sh
#
# Runs the real _dhcpSuggestRoute, _dhcpSuggestDns, askDhcpRouter and
# askDhcpDns bodies out of functions.sh against a stubbed `ip` and fixture
# resolv.conf files, and checks that input.sh calls the helpers only after the
# interface is chosen.
#
# No root, no network, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="lib/common/functions.sh"
INPUT="lib/common/input.sh"
[[ -r $FUNCS && -r $INPUT ]] || { echo "cannot read $FUNCS or $INPUT -- run this from the repository"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

body() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { inside = 1 }
        inside { print }
        inside && /^}/ { exit }
    ' "$FUNCS" | grep -vE '^[[:space:]]*#'
}

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT

{
    body validip
    body _isIp4
    body mask2network
    body _dhcpSuggestRoute
    body _dhcpSuggestDns
    body askDhcpRouter
    body askDhcpDns
} > "$tmp/under-test.sh"

# `ip -4 route show default dev X` answers from the per-NIC fixture: eth0 has
# no default route, eth1 has one via 10.20.0.1 (the other NIC's network).
cat > "$tmp/stubs.sh" <<'STUBS'
ip() {
    case "$*" in
        "-4 route show default dev eth1") echo "default via 10.20.0.1 proto dhcp metric 100" ;;
        "-4 route show default dev eth0") [[ -n $ETH0_GW ]] && echo "default via $ETH0_GW proto static" ;;
    esac
    return 0
}
STUBS

# run <assignments> <function> -- runs one function, prints its stdout.
run() {
    bash -c "
        $1
        . '$tmp/stubs.sh'
        . '$tmp/under-test.sh'
        $2
    " 2>&1
}

expect() {
    local label=$1 got=$2 want=$3
    if [[ $got == "$want" ]]; then ok "$label"; else bad "$label -- want [$want], got [$got]"; fi
}

echo "1. router default"
out=$(run "" '_dhcpSuggestRoute eth0 10.0.0.5 255.255.255.0')
expect "the default route is on the other NIC: no router for the PXE NIC" "$out" ""
out=$(run "ETH0_GW=10.0.0.1" '_dhcpSuggestRoute eth0 10.0.0.5 255.255.255.0')
expect "the chosen NIC's own gateway on its subnet is suggested" "$out" "10.0.0.1"
out=$(run "ETH0_GW=10.20.0.1" '_dhcpSuggestRoute eth0 10.0.0.5 255.255.255.0')
expect "a gateway off the NIC's subnet is refused" "$out" ""
out=$(run "autoaccept=yes; strSuggestedRoute=\$(_dhcpSuggestRoute eth0 10.0.0.5 255.255.255.0)" 'askDhcpRouter; echo "router=$DHCP_router"' | tail -n1)
expect "-y with no suggested router writes the no-router form" "$out" "router=#   No router address added"

echo "2. DNS default"
printf 'nameserver 127.0.0.53\noptions edns0\n' > "$tmp/stub-resolv.conf"
printf 'nameserver 10.0.0.53\nnameserver 8.8.8.8\n' > "$tmp/upstream-resolv.conf"
SEAMS="resolvconf='$tmp/stub-resolv.conf'; resolvedconf='$tmp/none'; nmconnections='$tmp/none'"
out=$(run "$SEAMS; resolvedconf='$tmp/upstream-resolv.conf'" '_dhcpSuggestDns')
expect "the systemd-resolved stub is skipped for the upstream" "$out" "10.0.0.53"
out=$(run "$SEAMS" '_dhcpSuggestDns')
expect "only loopback: no DNS" "$out" ""
printf 'nameserver ::1\nnameserver 127.0.0.1\n' > "$tmp/stub-resolv.conf"
out=$(run "$SEAMS" '_dhcpSuggestDns')
expect "::1 and 127.0.0.1 are not usable either" "$out" ""
printf 'nameserver 127.0.0.53\nnameserver 192.168.1.1\n' > "$tmp/stub-resolv.conf"
out=$(run "$SEAMS" '_dhcpSuggestDns')
expect "a real nameserver after the stub is taken" "$out" "192.168.1.1"
printf 'nameserver 127.0.0.53\n' > "$tmp/stub-resolv.conf"
out=$(run "$SEAMS; autoaccept=yes; strSuggestedDNS=\$(_dhcpSuggestDns)" 'askDhcpDns; echo "dns=$DHCP_dns_server_ip"' | tail -n1)
expect "-y with a loopback-only suggestion writes the no-dns form" "$out" "dns=#   No dns added"

echo "3. input.sh"
# The suggestions need the chosen interface, so they must come after
# testInterface and the address and mask are known.
call=$(grep -nF '_dhcpSuggestRoute "${NET_interface}"' "$INPUT" | head -n1 | cut -d: -f1)
chosen=$(grep -n '^testInterface$' "$INPUT" | head -n1 | cut -d: -f1)
mask=$(grep -n '^NET_subnet_mask=' "$INPUT" | head -n1 | cut -d: -f1)
if [[ -n $call && -n $chosen && -n $mask && $call -gt $chosen && $call -gt $mask ]]; then
    ok "input.sh suggests the router after the interface and mask are chosen"
else
    bad "input.sh does not suggest the router after the interface and mask (call=$call chosen=$chosen mask=$mask)"
fi
if grep -nE 'ip route \| grep|allinterfaces\[0\]\}.*default' "$INPUT" >/dev/null; then
    bad "input.sh still takes a default route from the pre-choice interface"
else
    ok "input.sh no longer takes a default route before the interface is chosen"
fi

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
