#!/bin/bash
#
# Guards the DHCP reservations the generators write (FOGProject/fogproject#2267, phase 4b).
#
#   tests/fogreservations.test.sh
#
# FOGNetworkServices writes $fogprogramdir/.fogreservations. loadReservations()
# reads it as data, the way loadNetworkSettings() reads .fognetwork, and the four
# DHCP generators write one reservation per row. These break quietly:
#
#   * A bad line must be skipped, and the warning must name the line number and
#     never the content: the file is data, and a hostname is not trusted.
#   * No file, or no valid line, must leave every generated config byte for byte
#     as it was before this feature.
#   * A reservation that cannot work (outside the subnet, the server, the router,
#     ISC's dynamic range, another /64, proxy mode) is skipped with a warning.
#     It is never written.
#   * Kea wants valid JSON with a comma between rows and none after the last.
#
# No install, no network, no root. dnsmasq, python3 or php, and the Kea and ISC
# daemons are used when present.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="${FOG_TEST_FUNCS:-$REPO/lib/common/functions.sh}"
UNINSTALL="$REPO/lib/common/uninstall.sh"
APPLY="$REPO/lib/common/apply-network.sh"
INSTALLER="$REPO/bin/installfog.sh"

for f in "$FUNCS" "$UNINSTALL" "$APPLY" "$INSTALLER"; do
    [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
done

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()    { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ $1 == *"$2"* ]] && ok "$3" || bad "$3 (not found: '$2')"; }
hasnt() { [[ $1 != *"$2"* ]] && ok "$3" || bad "$3 (unexpectedly present: '$2')"; }

error_log="$WORK/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$UNINSTALL" >/dev/null 2>&1

dots() { :; }
errorStat() { :; }
exitFail=1

mkdir -p "$WORK/staged/secureboot" "$WORK/bare"
: > "$WORK/staged/secureboot/snponly-shimx64.efi"
BOOT_dhcp_delay_seconds=0
tftpdirsrc="$WORK/staged"

NET_interface=eth0
NET_fog_server_ip=192.168.56.1
NET_subnet_mask=255.255.255.0
DHCP_range_start=192.168.56.101
DHCP_range_end=192.168.56.200
DHCP_router=192.168.56.254
DHCP_dns_server_ip=192.168.56.2
DHCP_enabled=yes
DHCP_engine=dnsmasq
DHCP_proxy=""
DHCP_dnsmasq_dns=""; DHCP_dnsmasq_domain=""
DHCP6_range_start=""; DHCP6_range_end=""; DHCP6_dns=""; DHCP6_stateless=""; DHCP6_ra=""; DHCP6_slaac=""
DHCP_lease_time=""; DHCP_ntp_servers=""; DHCP_domain_search=""
dnsmasqconfig="$WORK/fog/dnsmasq.conf"
dnsmasqservice=fog-dnsmasq
dnsmasqleasedir="$WORK/lease"
dnsmasqunit="$WORK/fog-dnsmasq.service"
dnsmasqinit="$WORK/init-fog-dnsmasq"
dhcpconfig="$WORK/kea4.conf"
kea6config="$WORK/k6dir/kea-dhcp6.conf"; kea6service=kea-dhcp6
systemctl=yes
timestamp=T1
network=192.168.56.0
fogprogramdir="$WORK/fogdir"
mkdir -p "$fogprogramdir" "$WORK/k6dir"

SYSLOG="$WORK/systemctl.log"
: > "$SYSLOG"
systemctl() { echo "$*" >> "$SYSLOG"; case $1 in is-active|is-enabled) return 1 ;; *) return 0 ;; esac; }
selinuxenabled() { return 1; }
ss() { return 0; }
pgrep() { return 1; }
ip() {
    [[ "$*" == *route* ]] && return 0
    printf '%s\n' '2: eth0    inet 192.168.56.1/24 brd 192.168.56.255 scope global eth0\       valid_lft forever preferred_lft forever' \
        '2: eth0    inet6 fd00:f06:0:1::1/64 scope global \       valid_lft forever preferred_lft forever'
}
_serverIp6List() { echo "fd00:f06:0:1::1"; }

have_dnsmasq() { command -v dnsmasq >/dev/null 2>&1; }
cfg() { cat "$dnsmasqconfig"; echo x; }
# Valid JSON, by python3 when there is one, else by php.
jsonok() {
    if command -v python3 >/dev/null 2>&1; then
        python3 -I -c 'import json,sys; json.load(open(sys.argv[1]))' "$1" 2>/dev/null
    elif command -v php >/dev/null 2>&1; then
        php -r 'exit(json_decode(file_get_contents($argv[1])) === null ? 1 : 0);' "$1" 2>/dev/null
    else
        return 0
    fi
}
# Print a JSON path, by python3 or php, for the structure checks. $1 file, $2 "Dhcp4"/"Dhcp6", $3 subnet key.
resjson() {
    if command -v python3 >/dev/null 2>&1; then
        python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); print(json.dumps(d[sys.argv[2]][sys.argv[3]][0].get("reservations"), sort_keys=True))' "$1" "$2" "$3"
    else
        php -r '$d=json_decode(file_get_contents($argv[1]),true); $r=$d[$argv[2]][$argv[3]][0]["reservations"] ?? null; ksort($r); echo json_encode($r);' "$1" "$2" "$3"
    fi
}

rf="$WORK/res.txt"
writeres() { printf '%s\n' "$@" > "$rf"; }
load() { loadReservations "$rf" > "$WORK/load.out" 2>&1; LOADOUT=$(<"$WORK/load.out"); }

M1=aa:bb:cc:00:00:01; M2=aa:bb:cc:00:00:02; M3=aa:bb:cc:00:00:03
D1=00:01:00:01:aa:bb:cc:dd:11:22:33:44:55:66
D2=00:03:00:01:aa:bb:cc:dd:11:22:33:44:55:77

echo "== loadReservations: a good file =="
writeres "# FOG DHCP reservations. Written by FOGNetworkServices. Do not edit." "" \
    "v4 $M1 192.168.56.50 pc1" "v4 $M2 192.168.56.51 -" \
    "v6 $D1 fd00:f06:0:1::50 h6a" "v6 $D2 fd00:f06:0:1::51 -"
load
is "$LOADOUT" "" "a good file is read without a word"
is "${#FOG_RES4[@]}" "2" "two IPv4 rows"
is "${#FOG_RES6[@]}" "2" "two IPv6 rows"
is "${FOG_RES4[0]}" "$M1 192.168.56.50 pc1" "a row is: client address hostname"
is "${FOG_RES4[1]}" "$M2 192.168.56.51 -" "the hostname - is kept as -"
is "${FOG_RES6[0]}" "$D1 fd00:f06:0:1::50 h6a" "an IPv6 row is the same shape"
writeres "# only a comment" "   " ""
load
is "${#FOG_RES4[@]}${#FOG_RES6[@]}" "00" "the next load starts from empty arrays"
is "$LOADOUT" "" "comments and blank lines are silent"
FOG_RES4=(stale); FOG_RES6=(stale)
rm -f "$WORK/nofile"
loadReservations "$WORK/nofile" > "$WORK/load.out" 2>&1
is "${#FOG_RES4[@]}${#FOG_RES6[@]}" "00" "a missing file empties both arrays"
is "$(<"$WORK/load.out")" "" "...and says nothing"
is "$(loadReservations "$WORK/nofile"; echo "rc=$?")" "rc=0" "...and returns 0"

echo "== loadReservations: every rule =="
badline() {   # badline <description> <line>
    writeres "v4 $M1 192.168.56.60 good" "$2"
    load
    is "${#FOG_RES4[@]}${#FOG_RES6[@]}" "10" "refused: $1"
    has "$LOADOUT" "line 2 is not a valid reservation; skipped" "...with the line number: $1"
}
badline "family v5"                  "v5 $M2 192.168.56.61 h"
badline "no family"                  "$M2 192.168.56.61 h"
badline "an uppercase MAC"           "v4 AA:BB:CC:00:00:02 192.168.56.61 h"
badline "a MAC with dashes"          "v4 aa-bb-cc-00-00-02 192.168.56.61 h"
badline "a short MAC"                "v4 aa:bb:cc:00:00 192.168.56.61 h"
badline "an IPv4 address of 999"     "v4 $M2 192.168.56.999 h"
badline "an IPv4 address with a leading zero" "v4 $M2 192.168.056.61 h"
badline "an IPv4 address with 3 parts" "v4 $M2 192.168.56 h"
badline "an uppercase hostname"      "v4 $M2 192.168.56.61 PC1"
badline "a hostname with a dot"      "v4 $M2 192.168.56.61 pc.example"
badline "a hostname starting with -" "v4 $M2 192.168.56.61 -pc"
badline "a hostname ending with -"   "v4 $M2 192.168.56.61 pc-"
badline "a 64 character hostname"    "v4 $M2 192.168.56.61 $(printf 'a%.0s' $(seq 1 64))"
badline "the dnsmasq keyword ignore"  "v4 $M2 192.168.56.61 ignore"
badline "the dnsmasq keyword infinite" "v4 $M2 192.168.56.61 infinite"
badline "a hostname of digits (a lease time)" "v4 $M2 192.168.56.61 600"
badline "a hostname like a lease time" "v4 $M2 192.168.56.61 10m"
badline "a hostname starting with a digit" "v4 $M2 192.168.56.61 1host"
badline "a missing hostname field"   "v4 $M2 192.168.56.61"
badline "an extra field"             "v4 $M2 192.168.56.61 h extra"
badline "two spaces between fields"  "v4 $M2  192.168.56.61 h"
badline "a trailing space"           "v4 $M2 192.168.56.61 h "
badline "a DUID of 2 bytes"          "v6 00:01 fd00:f06:0:1::60 h"
badline "a DUID with 131 bytes"      "v6 $(printf '00:%.0s' $(seq 1 130))00 fd00:f06:0:1::60 h"
badline "an uppercase DUID"          "v6 ${D1^^} fd00:f06:0:1::60 h"
badline "an IPv6 address that is not one" "v6 $D1 fd00:f06:0:1::gg h"
badline "an uppercase IPv6 address"  "v6 $D1 FD00:F06:0:1::60 h"
badline "a DUID on a v4 row"         "v4 $D1 192.168.56.61 h"
# The edges that are allowed.
writeres "v6 00:01:02 fd00:f06:0:1::60 h" "v6 $(printf '00:%.0s' $(seq 1 129))00 fd00:f06:0:1::61 -" \
    "v4 $M1 192.168.56.60 $(printf 'a%.0s' $(seq 1 63))" "v4 $M2 192.168.56.61 a"
load
is "${#FOG_RES4[@]}${#FOG_RES6[@]}" "22" "a DUID of 3 bytes, a DUID of 130 bytes, a 63 character hostname and a 1 character one are all accepted"
is "$LOADOUT" "" "...silently"

echo "== loadReservations: the warning never carries the content =="
writeres "v4 SECRETMARK 192.168.56.61 h" "v4 $M1 192.168.56.62 \$(touch $WORK/pwned)"
load
hasnt "$LOADOUT" "SECRETMARK" "the warning does not repeat the client field"
hasnt "$LOADOUT" "touch" "...or the hostname"
has "$LOADOUT" "line 1 is not a valid reservation; skipped" "line 1 is named"
has "$LOADOUT" "line 2 is not a valid reservation; skipped" "line 2 is named"
[[ ! -e $WORK/pwned ]] && ok "a command in a field is never run" || bad "a command in a field ran"
is "${#FOG_RES4[@]}" "0" "neither line is kept"

echo "== loadReservations: repeats =="
writeres "v4 $M1 192.168.56.60 a" "v4 $M1 192.168.56.61 b" "v4 $M2 192.168.56.60 c" "v4 $M3 192.168.56.62 d"
load
is "${#FOG_RES4[@]}" "2" "a repeated client and a repeated address are skipped"
is "${FOG_RES4[0]}" "$M1 192.168.56.60 a" "the first row wins"
is "${FOG_RES4[1]}" "$M3 192.168.56.62 d" "...and the others are kept"
has "$LOADOUT" "line 2 repeats an earlier client or address; skipped" "the repeated client is named by line"
has "$LOADOUT" "line 3 repeats an earlier client or address; skipped" "the repeated address is named by line"
writeres "v4 $M1 192.168.56.60 a" "v6 $D1 fd00:f06:0:1::60 a"
load
is "${#FOG_RES4[@]}${#FOG_RES6[@]}" "11" "the same text in the other family is not a repeat"

echo "== loadReservations: the cap =="
: > "$rf"
for ((i = 1; i <= 4097; i++)); do
    printf 'v4 aa:bb:cc:%02x:%02x:%02x 10.%d.%d.%d h\n' $((i >> 16 & 255)) $((i >> 8 & 255)) $((i & 255)) \
        $((i >> 16 & 255)) $((i >> 8 & 255)) $((i & 255)) >> "$rf"
done
load
is "${#FOG_RES4[@]}" "4096" "4097 lines: 4096 are read"
is "$(grep -c 'more than 4096' <<<"$LOADOUT")" "1" "...with one warning"
head -n 4096 "$rf" > "$rf.4096"
loadReservations "$rf.4096" > "$WORK/load.out" 2>&1
is "${#FOG_RES4[@]}:$(<"$WORK/load.out")" "4096:" "exactly 4096 lines: all read, no warning"

echo "== loadReservations: the callers =="
has "$(sed -n '/^loadNetworkSettings /p' "$APPLY")" "loadNetworkSettings" "apply-network.sh still loads .fognetwork"
has "$(cat "$APPLY")" 'loadReservations "$fogprogramdir/.fogreservations"' "apply-network.sh loads the reservations"
is "$(grep -c 'loadReservations "\$fogprogramdir/.fogreservations"' "$INSTALLER")" "2" "installfog.sh loads them beside both loadNetworkSettings calls"
has "$(sed -n '/_ifPresent "\$fogprogramdir\/.fogreservations"$/p' "$UNINSTALL")" ".fogreservations" "uninstall removes .fogreservations (list)"
has "$(cat "$UNINSTALL")" '_ifPresent "$fogprogramdir/.fogreservations.bak"' "uninstall removes .fogreservations.bak (list)"
has "$(cat "$UNINSTALL")" '"$fogprogramdir/.fogreservations" \' "uninstall removes .fogreservations (rm)"
has "$(cat "$UNINSTALL")" '"$fogprogramdir/.fogreservations.bak" >>' "uninstall removes .fogreservations.bak (rm)"

# ---------------------------------------------------------------------------
# The generators.
# ---------------------------------------------------------------------------
three=("v4 $M1 192.168.56.50 pc1" "v4 $M2 192.168.56.51 -" "v4 $M3 192.168.56.52 pc3"
       "v6 $D1 fd00:f06:0:1::50 h6a" "v6 $D2 fd00:f06:0:1::51 -")
DHCP_engine=dnsmasq
FOG_RES4=(); FOG_RES6=()
unset FOG_RES4 FOG_RES6

echo "== dnsmasq =="
# The base: no loader call at all, as before this feature.
configureDnsmasqDHCP >/dev/null
dbase4=$(cfg)
DHCP6_range_start="fd00:f06:0:1::100"; DHCP6_range_end="fd00:f06:0:1::1ff"
configureDnsmasqDHCP >/dev/null
dbase6=$(cfg)
DHCP6_range_start=""; DHCP6_range_end=""
writeres "# nothing"
load
configureDnsmasqDHCP >/dev/null
is "$(cfg)" "$dbase4" "no reservation: the IPv4 config is byte for byte the same"
DHCP6_range_start="fd00:f06:0:1::100"; DHCP6_range_end="fd00:f06:0:1::1ff"
configureDnsmasqDHCP >/dev/null
is "$(cfg)" "$dbase6" "no reservation: the IPv4 plus IPv6 config is byte for byte the same"
loadReservations "$WORK/nofile"
configureDnsmasqDHCP >/dev/null
is "$(cfg)" "$dbase6" "a missing file: the same"

writeres "v4 $M1 192.168.56.50 pc1"
load
configureDnsmasqDHCP >/dev/null
out=$(cfg)
has "$out" $'\ndhcp-host='"$M1"$',192.168.56.50,pc1\n' "one IPv4 reservation, with a hostname"
is "$(grep -c '^dhcp-host=' <<<"$out")" "1" "...and only that one"
writeres "v4 $M1 192.168.56.50 pc1" "v4 $M2 192.168.56.51 -" "v4 $M3 192.168.56.52 pc3" \
    "v6 $D1 fd00:f06:0:1::50 h6a" "v6 $D2 fd00:f06:0:1::51 -"
load
configureDnsmasqDHCP >/dev/null
out=$(cfg)
has "$out" $'\ndhcp-host='"$M1"$',192.168.56.50,pc1\n' "three IPv4: the first, with a hostname"
has "$out" $'\ndhcp-host='"$M2"$',192.168.56.51\n' "three IPv4: the second, hostname - gives no name and no comma"
has "$out" $'\ndhcp-host='"$M3"$',192.168.56.52,pc3\n' "three IPv4: the third"
has "$out" $'\ndhcp-host=id:'"$D1"$',[fd00:f06:0:1::50],h6a\n' "two IPv6: the first, with a hostname"
has "$out" $'\ndhcp-host=id:'"$D2"$',[fd00:f06:0:1::51]\n' "two IPv6: the second, no hostname"
is "$(grep -c '^dhcp-host=' <<<"$out")" "5" "...five lines in all"
is "$(grep -v -e '^dhcp-host=' -e '^# DHCP reservations' -e '^# DHCPv6 reservations' <<<"$out")" "$dbase6" "those lines and their comments are the only difference"
if have_dnsmasq; then
    dnsmasq --test --conf-file="$dnsmasqconfig" >/dev/null 2>&1 && ok "dnsmasq --test accepts the reservations" \
        || bad "dnsmasq --test rejects them: $(dnsmasq --test --conf-file="$dnsmasqconfig" 2>&1)"
fi
# Proxy mode has no pool: no IPv4 reservation. The IPv6 pool is still served.
DHCP_proxy=yes
configureDnsmasqDHCP >/dev/null
out=$(cfg)
hasnt "$out" "dhcp-host=${M1}" "proxy mode: no IPv4 reservation"
has "$out" $'\ndhcp-host=id:'"$D1"$',[fd00:f06:0:1::50],h6a\n' "proxy mode: the IPv6 reservation stays, the IPv6 pool is served"
# No pool, so no IPv4 row is checked and no IPv4 warning is printed.
writeres "v4 $M1 10.9.9.9 outside" "v4 $M2 192.168.56.50 pc2"
load
DHCP_proxy=yes
configureDnsmasqDHCP > "$WORK/gen.out" 2>&1
hasnt "$(<"$WORK/gen.out")" "reservation 10.9.9.9" "proxy mode: no warning for an IPv4 row it never writes"
DHCP_proxy=""
writeres "v4 $M1 192.168.56.50 pc1" "v4 $M2 192.168.56.51 -" "v4 $M3 192.168.56.52 pc3" \
    "v6 $D1 fd00:f06:0:1::50 h6a" "v6 $D2 fd00:f06:0:1::51 -"
load
# Stateless DHCPv6 has no pool, so no IPv6 reservation.
DHCP6_stateless=yes; DHCP6_range_start=""; DHCP6_range_end=""
configureDnsmasqDHCP >/dev/null
out=$(cfg)
hasnt "$out" "dhcp-host=id:" "stateless DHCPv6: no IPv6 reservation"
has "$out" $'\ndhcp-host='"$M1"$',192.168.56.50,pc1\n' "...and the IPv4 ones stay"
DHCP6_stateless=""
# No IPv6 range at all: no IPv6 reservation.
configureDnsmasqDHCP >/dev/null
hasnt "$(cfg)" "dhcp-host=id:" "no IPv6 range: no IPv6 reservation"

echo "== dnsmasq: the rows that cannot work =="
DHCP6_range_start="fd00:f06:0:1::100"; DHCP6_range_end="fd00:f06:0:1::1ff"
writeres "v4 $M1 10.9.9.9 outside" "v4 $M2 192.168.56.1 server" "v4 $M3 192.168.56.254 router" \
    "v4 aa:bb:cc:00:00:04 192.168.56.150 inpool" "v4 aa:bb:cc:00:00:05 192.168.56.60 fine" \
    "v6 $D1 fd00:f06:0:2::50 other64" "v6 $D2 fd00:f06:0:1::51 fine6"
load
configureDnsmasqDHCP > "$WORK/gen.out" 2>&1
out=$(cfg)
gen=$(<"$WORK/gen.out")
hasnt "$out" "10.9.9.9" "an address outside the subnet is not written"
has "$gen" "reservation 10.9.9.9 is outside the FOG subnet; skipped" "...with a warning"
hasnt "$out" "192.168.56.1," "the server's own address is not written"
has "$gen" "reservation 192.168.56.1 is this server's address; skipped" "...with a warning"
hasnt "$out" "192.168.56.254," "the router's address is not written"
has "$gen" "reservation 192.168.56.254 is the router's address; skipped" "...with a warning"
has "$out" $'\ndhcp-host=aa:bb:cc:00:00:04,192.168.56.150,inpool\n' "dnsmasq keeps an address inside its own range (it avoids it itself)"
has "$out" $'\ndhcp-host=aa:bb:cc:00:00:05,192.168.56.60,fine\n' "a good row beside the bad ones is written"
hasnt "$out" "fd00:f06:0:2::50" "an IPv6 address in another /64 is not written"
has "$gen" "reservation fd00:f06:0:2::50 is outside the DHCPv6 /64; skipped" "...with a warning"
has "$out" $'\ndhcp-host=id:'"$D2"$',[fd00:f06:0:1::51],fine6\n' "a good IPv6 row beside it is written"
hasnt "$out" "Warning" "a warning never lands in the config file"
if have_dnsmasq; then
    dnsmasq --test --conf-file="$dnsmasqconfig" >/dev/null 2>&1 && ok "dnsmasq --test accepts the filtered config" \
        || bad "dnsmasq --test rejects it: $(dnsmasq --test --conf-file="$dnsmasqconfig" 2>&1)"
fi
DHCP6_range_start=""; DHCP6_range_end=""

echo "== Kea IPv4 =="
DHCP_engine=kea
unset FOG_RES4 FOG_RES6
configureKeaDHCP >/dev/null 2>&1
kbase=$(cat "$dhcpconfig")
hasnt "$kbase" "reservations" "no reservation: the config has no reservations member"
loadReservations "$WORK/nofile"
configureKeaDHCP >/dev/null 2>&1
is "$(cat "$dhcpconfig")" "$kbase" "a missing file: byte for byte the same"
writeres "v4 $M1 192.168.56.50 pc1"
load
configureKeaDHCP >/dev/null 2>&1
k1=$(cat "$dhcpconfig")
has "$k1" $'                "pools": [ { "pool": "192.168.56.101 - 192.168.56.200" } ],\n                "reservations": [\n                    { "hw-address": "'"$M1"$'", "ip-address": "192.168.56.50", "hostname": "pc1" }\n                ],\n                "option-data": [' "one reservation: the member sits between pools and option-data"
jsonok "$dhcpconfig" && ok "one reservation: valid JSON" || bad "one reservation: not valid JSON"
writeres "v4 $M1 192.168.56.50 pc1" "v4 $M2 192.168.56.51 -" "v4 $M3 192.168.56.52 pc3"
load
configureKeaDHCP >/dev/null 2>&1
k3=$(cat "$dhcpconfig")
has "$k3" $'"hostname": "pc1" },\n' "three: a comma after the first"
has "$k3" '{ "hw-address": "'"$M2"'", "ip-address": "192.168.56.51" },' "three: the second has no hostname member"
has "$k3" '"hostname": "pc3" }'$'\n                ],' "three: no comma after the last"
jsonok "$dhcpconfig" && ok "three reservations: valid JSON" || bad "three reservations: not valid JSON"
if command -v python3 >/dev/null 2>&1 || command -v php >/dev/null 2>&1; then
    is "$(resjson "$dhcpconfig" Dhcp4 subnet4)" '[{"hostname": "pc1", "hw-address": "'"$M1"'", "ip-address": "192.168.56.50"}, {"hw-address": "'"$M2"'", "ip-address": "192.168.56.51"}, {"hostname": "pc3", "hw-address": "'"$M3"'", "ip-address": "192.168.56.52"}]' "three: the parsed reservations are the three rows"
fi
is "$(grep -v -e '"reservations"' -e '"hw-address"' -e '^                \],$' <<<"$k3" | grep -c .)" "$(grep -c . <<<"$kbase")" "the reservations are the only added lines"
if command -v kea-dhcp4 >/dev/null 2>&1; then
    kea-dhcp4 -t "$dhcpconfig" >/dev/null 2>&1 && ok "kea-dhcp4 -t accepts three reservations" || bad "kea-dhcp4 -t rejects them"
fi
writeres "v4 $M1 10.9.9.9 outside" "v4 $M2 192.168.56.1 server" "v4 $M3 192.168.56.254 router" \
    "v4 aa:bb:cc:00:00:04 192.168.56.150 inpool" "v4 aa:bb:cc:00:00:05 192.168.56.60 fine"
load
configureKeaDHCP > "$WORK/gen.out" 2>&1
k=$(cat "$dhcpconfig")
hasnt "$k" '"ip-address": "10.9.9.9"' "Kea: an address outside the subnet is not written"
hasnt "$k" '"ip-address": "192.168.56.1"' "Kea: the server's address is not written"
hasnt "$k" '"ip-address": "192.168.56.254"' "Kea: the router's address is not written"
has "$k" '"ip-address": "192.168.56.150"' "Kea: an address inside the pool is kept"
has "$k" '"ip-address": "192.168.56.60"' "Kea: a good row is written"
has "$(<"$WORK/gen.out")" "reservation 10.9.9.9 is outside the FOG subnet; skipped" "Kea: a warning for the outside address"
has "$(<"$WORK/gen.out")" "reservation 192.168.56.1 is this server's address; skipped" "Kea: a warning for the server address"
has "$(<"$WORK/gen.out")" "reservation 192.168.56.254 is the router's address; skipped" "Kea: a warning for the router address"
jsonok "$dhcpconfig" && ok "Kea: the filtered config is valid JSON" || bad "Kea: the filtered config is not valid JSON"

echo "== Kea IPv6 =="
DHCP_engine=kea; DHCP6_range_start="fd00:f06:0:1::100"; DHCP6_range_end="fd00:f06:0:1::1ff"
unset FOG_RES4 FOG_RES6
timestamp=T2
configureDHCP6 >/dev/null 2>&1
k6base=$(cat "$kea6config")
hasnt "$k6base" "reservations" "no reservation: the config has no reservations member"
loadReservations "$WORK/nofile"
timestamp=T3
configureDHCP6 >/dev/null 2>&1
is "$(cat "$kea6config")" "$k6base" "a missing file: byte for byte the same"
writeres "v6 $D1 fd00:f06:0:1::50 h6a"
load
timestamp=T4
configureDHCP6 >/dev/null 2>&1
k61=$(cat "$kea6config")
has "$k61" '"reservations": [' "one reservation: the member is there"
has "$k61" '{ "duid": "'"$D1"'", "ip-addresses": [ "fd00:f06:0:1::50" ], "hostname": "h6a" }' "one reservation: the row, with its hostname"
jsonok "$kea6config" && ok "one reservation: valid JSON" || bad "one reservation: not valid JSON"
writeres "v6 $D1 fd00:f06:0:1::50 h6a" "v6 $D2 fd00:f06:0:1::51 -" "v6 00:01:02 fd00:f06:0:1::52 third" "v6 00:01:02:03 fd00:f06:0:2::53 other64"
load
timestamp=T5
configureDHCP6 > "$WORK/gen.out" 2>&1
k63=$(cat "$kea6config")
has "$k63" '"hostname": "h6a" },' "three: a comma after the first"
has "$k63" '{ "duid": "'"$D2"'", "ip-addresses": [ "fd00:f06:0:1::51" ] },' "three: the second has no hostname member"
has "$k63" '"hostname": "third" }'$'\n' "three: no comma after the last"
hasnt "$k63" "fd00:f06:0:2::53" "an address in another /64 is not written"
has "$(<"$WORK/gen.out")" "reservation fd00:f06:0:2::53 is outside the DHCPv6 /64; skipped" "...with a warning"
jsonok "$kea6config" && ok "three reservations: valid JSON" || bad "three reservations: not valid JSON"
if command -v python3 >/dev/null 2>&1 || command -v php >/dev/null 2>&1; then
    is "$(resjson "$kea6config" Dhcp6 subnet6)" '[{"duid": "'"$D1"'", "hostname": "h6a", "ip-addresses": ["fd00:f06:0:1::50"]}, {"duid": "'"$D2"'", "ip-addresses": ["fd00:f06:0:1::51"]}, {"duid": "00:01:02", "hostname": "third", "ip-addresses": ["fd00:f06:0:1::52"]}]' "three: the parsed reservations are the three rows"
fi
if command -v kea-dhcp6 >/dev/null 2>&1; then
    kea-dhcp6 -t "$kea6config" >/dev/null 2>&1 && ok "kea-dhcp6 -t accepts the reservations" || bad "kea-dhcp6 -t rejects them"
fi
DHCP6_range_start=""; DHCP6_range_end=""

echo "== ISC =="
isc_block=$(sed -n '/^            _filterReservations4\( pool\)\{0,1\}$/,/^            echo "}" >> "\$dhcptouse"$/p' "$FUNCS")
[[ -n $isc_block ]] || bad "could not extract the ISC reservation block"
isc() { dhcptouse="$WORK/isc.conf"; : > "$dhcptouse"; eval "$isc_block"; cat "$dhcptouse"; echo x; }
unset FOG_RES4 FOG_RES6
ibase=$(isc)
is "$ibase" $'}\nx' "no reservation: the block adds only the closing brace"
loadReservations "$WORK/nofile"
is "$(isc)" "$ibase" "a missing file: the same"
writeres "v4 $M1 192.168.56.50 pc1"
load
out=$(isc)
is "$out" $'    host fog-res-1 {\n        hardware ethernet '"$M1"$';\n        fixed-address 192.168.56.50;\n        option host-name "pc1";\n    }\n}\nx' "one reservation, with a hostname"
writeres "v4 $M1 192.168.56.50 pc1" "v4 $M2 192.168.56.51 -" "v4 $M3 192.168.56.52 pc3"
load
out=$(isc)
has "$out" $'    host fog-res-1 {\n        hardware ethernet '"$M1"$';\n        fixed-address 192.168.56.50;\n        option host-name "pc1";\n    }\n' "three: host 1"
has "$out" $'    host fog-res-2 {\n        hardware ethernet '"$M2"$';\n        fixed-address 192.168.56.51;\n    }\n' "three: host 2 has no host-name"
has "$out" $'    host fog-res-3 {\n        hardware ethernet '"$M3"$';\n        fixed-address 192.168.56.52;\n        option host-name "pc3";\n    }\n}\n' "three: host 3, then the closing brace"
writeres "v4 $M1 10.9.9.9 outside" "v4 $M2 192.168.56.1 server" "v4 $M3 192.168.56.254 router" \
    "v4 aa:bb:cc:00:00:04 192.168.56.150 inpool" "v4 aa:bb:cc:00:00:05 192.168.56.60 fine" \
    "v4 aa:bb:cc:00:00:06 192.168.56.101 poolstart" "v4 aa:bb:cc:00:00:07 192.168.56.200 poolend"
load
isc > "$WORK/isc.out" 2>&1
out=$(<"$WORK/isc.out")
hasnt "$out" "fixed-address 10.9.9.9;" "ISC: an address outside the subnet is not written"
hasnt "$out" "fixed-address 192.168.56.1;" "ISC: the server's address is not written"
hasnt "$out" "fixed-address 192.168.56.254;" "ISC: the router's address is not written"
hasnt "$out" "fixed-address 192.168.56.150;" "ISC: an address inside the dynamic range is not written"
hasnt "$out" "fixed-address 192.168.56.101;" "ISC: the first address of the range is not written"
hasnt "$out" "fixed-address 192.168.56.200;" "ISC: the last address of the range is not written"
has "$out" "reservation 10.9.9.9 is outside the FOG subnet; skipped" "ISC: a warning for the outside address"
has "$out" "reservation 192.168.56.1 is this server's address; skipped" "ISC: a warning for the server address"
has "$out" "reservation 192.168.56.254 is the router's address; skipped" "ISC: a warning for the router address"
has "$out" "reservation 192.168.56.150 is inside the DHCP range; skipped" "ISC: a warning for the range address"
has "$out" $'    host fog-res-1 {\n        hardware ethernet aa:bb:cc:00:00:05;\n        fixed-address 192.168.56.60;' "ISC: the numbering counts the rows written, from 1"
is "$(grep -c 'host fog-res-' <<<"$out")" "1" "ISC: one host block"
DHCP_range_start=192.168.56.201; DHCP_range_end=192.168.56.210
has "$(isc)" "fixed-address 192.168.56.150;" "ISC: with the range moved, that address is written"
DHCP_range_start=192.168.56.101; DHCP_range_end=192.168.56.200
# The same block in a whole ISC config, for dhcpd -t.
unset FOG_RES4
writeres "v4 $M1 192.168.56.50 pc1" "v4 $M2 192.168.56.51 -" "v4 $M3 192.168.56.52 pc3"
load
{
    echo "option arch code 93 = unsigned integer 16;"
    echo "use-host-decl-names on;"
    echo "subnet 192.168.56.0 netmask 255.255.255.0 {"
    echo "    option subnet-mask 255.255.255.0;"
    echo "    range dynamic-bootp 192.168.56.101 192.168.56.200;"
    echo "    default-lease-time 21600;"
    echo "    max-lease-time 43200;"
    echo "    next-server 192.168.56.1;"
    dhcptouse="$WORK/isc-body.conf"; : > "$dhcptouse"; eval "$isc_block"; cat "$dhcptouse"
} > "$WORK/dhcpd.conf"
if command -v dhcpd >/dev/null 2>&1; then
    dhcpd -t -cf "$WORK/dhcpd.conf" >/dev/null 2>&1 && ok "dhcpd -t accepts three reservations" || bad "dhcpd -t rejects them: $(dhcpd -t -cf "$WORK/dhcpd.conf" 2>&1)"
fi

# ---------------------------------------------------------------------------
# A reservation inside a DHCP scope's subnet (#2313). The scope that holds the
# address serves the client, so the address alone says which scope it is in.
# ---------------------------------------------------------------------------
echo "== scope reservations: the filter =="
DHCP_engine=dnsmasq
scf="$WORK/scopes.txt"
printf '%s\n' 'v4 2 172.18.0.0 24 172.18.0.100 172.18.0.200 172.18.0.1 - - -' > "$scf"
loadScopes "$scf" > /dev/null 2>&1
_filterScopes4 > /dev/null 2>&1
is "${#FOG_SCOPES4_USE[@]}" "1" "the relay scope 172.18.0.0/24 is served"
SM1=aa:bb:cc:00:01:01; SM2=aa:bb:cc:00:01:02; SM3=aa:bb:cc:00:01:03
SM4=aa:bb:cc:00:01:04; SM5=aa:bb:cc:00:01:05; SM6=aa:bb:cc:00:01:06; SM7=aa:bb:cc:00:01:07
writeres "v4 $SM1 172.18.0.50 sc1" "v4 $SM2 172.18.0.0 net" "v4 $SM3 172.18.0.255 bcast" \
    "v4 $SM4 172.18.0.1 rtr" "v4 $SM5 172.18.0.150 inrange" "v4 $SM6 10.9.9.9 outside" \
    "v4 $M1 192.168.56.50 prim"
load
_filterReservations4 > "$WORK/f.out" 2>&1
fo=$(<"$WORK/f.out")
is "${#FOG_RES4_USE[@]}" "3" "no pool: the scope row, the in-range scope row and the primary row stay"
has "$fo" "reservation 172.18.0.0 is the network address of scope 2; skipped" "the scope's network address is dropped, with a warning"
has "$fo" "reservation 172.18.0.255 is the broadcast address of scope 2; skipped" "the scope's broadcast address is dropped"
has "$fo" "reservation 172.18.0.1 is the router's address of scope 2; skipped" "the scope's router is dropped"
has "$fo" "reservation 10.9.9.9 is outside the FOG subnet; skipped" "an address in no subnet is still dropped"
hasnt "$fo" "172.18.0.150" "no pool: an address in the scope's range is kept without a word"
_filterReservations4 pool > "$WORK/f.out" 2>&1
fo=$(<"$WORK/f.out")
is "${#FOG_RES4_USE[@]}" "2" "pool: the in-range scope row goes too"
has "$fo" "reservation 172.18.0.150 is inside the DHCP range of scope 2; skipped" "...with a warning"
is "${FOG_RES4_USE[0]}" "$SM1 172.18.0.50 sc1" "the scope row is kept"
# A scope that is not served (no FOG_SCOPES4_USE) holds no row.
FOG_SCOPES4_USE=()
_filterReservations4 > "$WORK/f.out" 2>&1
is "${#FOG_RES4_USE[@]}" "1" "no scope served: the scope rows are outside the FOG subnet"
has "$(<"$WORK/f.out")" "reservation 172.18.0.50 is outside the FOG subnet; skipped" "...with the old warning"
_filterScopes4 > /dev/null 2>&1

echo "== scope reservations: dnsmasq =="
writeres "v4 $SM1 172.18.0.50 sc1" "v4 $M1 192.168.56.50 prim"
load
configureDnsmasqDHCP > "$WORK/gen.out" 2>&1
out=$(cfg)
has "$out" $'\ndhcp-host='"$SM1"$',172.18.0.50,sc1\n' "dnsmasq: the scope row is a global dhcp-host line"
has "$out" $'\ndhcp-host='"$M1"$',192.168.56.50,prim\n' "dnsmasq: the primary row too"
hasnt "$(<"$WORK/gen.out")" "Warning" "dnsmasq: no warning"

echo "== scope reservations: Kea =="
DHCP_engine=kea
printf '%s\n' 'v4 2 172.18.0.0 24 172.18.0.100 172.18.0.200 172.18.0.1 - - -' \
    'v4 5 172.19.0.0 24 172.19.0.100 172.19.0.200 - - 3600 -' > "$scf"
loadScopes "$scf" > /dev/null 2>&1
writeres "v4 $SM1 172.18.0.50 sc1" "v4 $SM2 172.19.0.60 -" "v4 $M1 192.168.56.50 prim"
load
configureKeaDHCP > "$WORK/gen.out" 2>&1
k=$(cat "$dhcpconfig")
exp_prim=$'                "pools": [ { "pool": "192.168.56.101 - 192.168.56.200" } ],\n                "reservations": [\n                    { "hw-address": "'"$M1"$'", "ip-address": "192.168.56.50", "hostname": "prim" }\n                ],\n                "option-data": ['
has "$k" "$exp_prim" "Kea: id 1 holds only the primary row"
exp_s2=$'                "id": 3,\n                "subnet": "172.18.0.0/24",\n                "pools": [ { "pool": "172.18.0.100 - 172.18.0.200" } ],\n                "reservations": [\n                    { "hw-address": "'"$SM1"$'", "ip-address": "172.18.0.50", "hostname": "sc1" }\n                ],\n                "option-data": ['
has "$k" "$exp_s2" "Kea: subnet4 id 3 (scope 2) holds its row, before option-data"
exp_s5=$'                "valid-lifetime": 3600,\n                "max-valid-lifetime": 7200,\n                "reservations": [\n                    { "hw-address": "'"$SM2"$'", "ip-address": "172.19.0.60" }\n                ],\n                "option-data": ['
has "$k" "$exp_s5" "Kea: subnet4 id 6 (scope 5) holds its row, after its lifetimes"
is "$(grep -c '"reservations"' <<<"$k")" "3" "Kea: three reservations members, one per subnet4"
is "$(grep -c "\"ip-address\": \"172.18.0.50\"" <<<"$k")" "1" "Kea: the scope row is written once"
jsonok "$dhcpconfig" && ok "Kea: valid JSON with scope reservations" || bad "Kea: not valid JSON with scope reservations"
if command -v kea-dhcp4 >/dev/null 2>&1; then
    kea-dhcp4 -t "$dhcpconfig" >/dev/null 2>&1 && ok "kea-dhcp4 -t accepts scope reservations" || bad "kea-dhcp4 -t rejects them"
fi
# The scope's row is gone when its scope is not served.
printf '%s\n' 'v4 5 172.19.0.0 24 172.19.0.100 172.19.0.200 - - 3600 -' > "$scf"
loadScopes "$scf" > /dev/null 2>&1
configureKeaDHCP > "$WORK/gen.out" 2>&1
k=$(cat "$dhcpconfig")
hasnt "$k" '"ip-address": "172.18.0.50"' "Kea: a row of a scope that is gone is not written"
has "$(<"$WORK/gen.out")" "reservation 172.18.0.50 is outside the FOG subnet; skipped" "...with a warning"
has "$k" '"ip-address": "172.19.0.60"' "Kea: the other scope's row stays"

echo "== scope reservations: ISC =="
DHCP_engine=isc
printf '%s\n' 'v4 2 172.18.0.0 24 172.18.0.100 172.18.0.200 172.18.0.1 - - -' > "$scf"
loadScopes "$scf" > /dev/null 2>&1
_filterScopes4 > /dev/null 2>&1
writeres "v4 $SM1 172.18.0.50 sc1" "v4 $SM5 172.18.0.150 inrange" "v4 $M1 192.168.56.50 prim"
load
# The primary block (the eval'd extract), then the scope blocks (_iscScopes).
# The scope host blocks sit in the scope's own block, so they inherit its
# router and DNS and not the primary's.
iscfull() {
    {
        echo "subnet 192.168.56.0 netmask 255.255.255.0 {"
        echo "    range dynamic-bootp 192.168.56.101 192.168.56.200;"
        dhcptouse="$WORK/isc-body.conf"; : > "$dhcptouse"; eval "$isc_block"; cat "$dhcptouse"
        _iscScopes "$((resn + 1))"
    } 2>&1
}
iscfull > "$WORK/isc.out"
out=$(<"$WORK/isc.out")
# Each block, by its opening line: from "subnet N" to the first line "}".
prim=$(awk '/^subnet 192\.168\.56\.0 /{p=1} p{print} p&&/^}/{exit}' <<<"$out")
scp=$(awk '/^subnet 172\.18\.0\.0 /{p=1} p{print} p&&/^}/{exit}' <<<"$out")
has "$scp" $'    host fog-res-2 {\n        hardware ethernet '"$SM1"$';\n        fixed-address 172.18.0.50;\n        option host-name "sc1";\n    }\n}' "ISC: the scope row's host block is inside the scope's own subnet block, before its closing brace"
hasnt "$prim" "172.18.0.50" "ISC: the primary block holds no scope row"
has "$prim" $'    host fog-res-1 {\n        hardware ethernet '"$M1"$';\n        fixed-address 192.168.56.50;' "ISC: the primary block keeps its own row, numbered from 1"
is "$(grep -c 'host fog-res-' <<<"$out")" "2" "ISC: two host blocks in all"
is "$(grep -o 'host fog-res-[0-9]*' <<<"$out" | sort | uniq -d | wc -l)" "0" "ISC: no host name repeats across the blocks"
is "$(_resMask 24):$(_resMask 8):$(_resMask 32)" "4294967040:4278190080:4294967295" "_resMask: the mask of a prefix as a number"
has "$(_iscScopes 5)" "host fog-res-5 {" "_iscScopes N: the first host is numbered N"
hasnt "$(_iscScopes 5)" "host fog-res-1 {" "_iscScopes N: ...and not 1"
has "$(_iscScopes)" "host fog-res-1 {" "_iscScopes with no number: numbered from 1"
hasnt "$out" "fixed-address 172.18.0.150;" "ISC: an address in the scope's range is not written"
has "$out" "reservation 172.18.0.150 is inside the DHCP range of scope 2; skipped" "ISC: ...with a warning"
{
    echo "option arch code 93 = unsigned integer 16;"
    echo "use-host-decl-names on;"
    grep -v '^ \* Warning' "$WORK/isc.out"
} > "$WORK/dhcpd-scope.conf" 2>/dev/null
if command -v dhcpd >/dev/null 2>&1; then
    dhcpd -t -cf "$WORK/dhcpd-scope.conf" >/dev/null 2>&1 && ok "dhcpd -t accepts the scope host block" || bad "dhcpd -t rejects it: $(dhcpd -t -cf "$WORK/dhcpd-scope.conf" 2>&1)"
else
    echo "  SKIP  dhcpd is not installed"
fi
DHCP_engine=dnsmasq

echo
echo "fogreservations: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
