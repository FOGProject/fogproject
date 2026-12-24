#!/bin/bash
#
# Two lines the installer shows to the person who runs it:
#
#   * the network interface question lists every interface, not only the first,
#   * the summary shows a declined DHCP router as "None", not as the note that
#     goes into the DHCP config file and not as an empty value.
#
# Both blocks are read out of the installer, so the test cannot drift from
# them. No network, no root, no install.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

question="$(sed -n '/^testInterface() {$/,/^}$/p' "$REPO/lib/common/input.sh")"
[[ -n $question ]] || { echo "ERROR: testInterface not found" >&2; exit 1; }
# From the line that starts the DHCP summary to the end of the inner "else".
summary="$(awk '/Using FOG DHCP: Yes"/ {on=1} on && /^ {16}fi$/ {on=0} on' "$REPO/bin/installfog.sh")"
[[ $summary == *'DHCP router Address'* ]] || { echo "ERROR: router summary not found" >&2; exit 1; }

# Each interface has one address; "link show" answers for the check at the end.
ip() {
    [[ "$*" == *"addr show"* ]] || return 0
    case "${*: -1}" in
        eth0) echo "    inet 192.0.2.1/24 scope global eth0" ;;
        eth1) echo "    inet 198.51.100.1/24 scope global eth1" ;;
        eth2) echo "    inet 203.0.113.1/24 scope global eth2" ;;
    esac
}
listed() {
    local allinterfaces=("$@") strSuggestedInterface=$1 autoaccept="" NET_interface="" blInt iip i
    eval "$question"
    testInterface <<< "n" | grep '^     \* '
}
is "$(listed eth0 eth1 eth2)" \
    $'     * eth0 - 192.0.2.1/24\n     * eth1 - 198.51.100.1/24\n     * eth2 - 203.0.113.1/24' \
    "every interface is listed with its address"
is "$(listed eth0)" "     * eth0 - 192.0.2.1/24" "one interface is listed once"

router() {
    local DHCP_router=$1
    eval "$summary" | grep 'DHCP router Address'
}
is "$(router '#   No router address added')" " * DHCP router Address: None" "a declined router reads None"
is "$(router '')" " * DHCP router Address: None" "an empty router reads None"
is "$(router '192.0.2.254')" " * DHCP router Address: 192.0.2.254" "a router address is shown"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
