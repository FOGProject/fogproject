#!/bin/bash
#
# Guards the extra DHCP scopes the generators write (FOGProject/fogproject#2313).
#
#   tests/fogscopes.test.sh
#
# FOGNetworkServices writes $fogprogramdir/.fogscopes. loadScopes() reads it as
# data, the way loadReservations() reads .fogreservations, and the three DHCP
# engines (ISC, Kea, dnsmasq) write one extra subnet per scope. These break
# quietly:
#
#   * A bad line must be skipped, and the warning must name the line number and
#     never the content: the file is data, and a field is not trusted.
#   * No scope must leave every generated config byte for byte as it was before
#     this feature. The test builds the old output from the code at git HEAD.
#   * A scope that cannot work (it overlaps the FOG subnet or another scope, or
#     its interface is missing or holds no address in the subnet) is skipped
#     with a warning. It is never written.
#   * dnsmasq tags the primary range only when a scope is written. An untagged
#     router option would reach every scope.
#   * Kea wants valid JSON, and subnet ids that never repeat the primary's 1.
#
# No install, no network, no root. dnsmasq, python3 or php, and the Kea and ISC
# daemons are used when present. A missing daemon prints SKIP.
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
skip()  { printf '  SKIP  %s\n' "$1"; }

# A PATH stub for hostnamectl, so a run never reaches the real one (it can raise
# a polkit prompt on a desktop).
mkdir -p "$WORK/bin"
printf '#!/bin/sh\nexit 1\n' > "$WORK/bin/hostnamectl"
chmod +x "$WORK/bin/hostnamectl"
PATH="$WORK/bin:$PATH"

error_log="$WORK/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$UNINSTALL" >/dev/null 2>&1

# The environment one generator run needs: the stubs and the settings. It runs
# after the functions are sourced, in the shell that sourced them, so the same
# text drives the old code and the new.
env_setup() {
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
    DHCP_service_name=isc-dhcp-server
    DHCP_dnsmasq_dns=""; DHCP_dnsmasq_domain=""
    DHCP6_range_start=""; DHCP6_range_end=""; DHCP6_dns=""; DHCP6_stateless=""; DHCP6_ra=""; DHCP6_slaac=""
    DHCP_lease_time=""; DHCP_ntp_servers=""; DHCP_domain_search=""
    dnsmasqservice=fog-dnsmasq
    dnsmasqleasedir="$WORK/lease"
    dnsmasqunit="$WORK/fog-dnsmasq.service"
    dnsmasqinit="$WORK/init-fog-dnsmasq"
    kea6config="$WORK/k6dir/kea-dhcp6.conf"; kea6service=kea-dhcp6
    systemctl=yes
    timestamp=T1
    network=192.168.56.0
    fogprogramdir="$WORK/fogdir"
    linuxReleaseName_lower=fedora
    mkdir -p "$fogprogramdir" "$WORK/k6dir"
    SYSLOG="$WORK/systemctl.log"
    : > "$SYSLOG"
    systemctl() { echo "$*" >> "$SYSLOG"; case $1 in is-active|is-enabled) return 1 ;; *) return 0 ;; esac; }
    selinuxenabled() { return 1; }
    ss() { return 0; }
    pgrep() { return 1; }
    # eth0 is the primary. eth0.20 holds an address in 10.20.0.0/24, and eth0.21
    # holds one in 10.21.0.0/24. Any other name does not exist.
    ip() {
        [[ "$*" == *route* ]] && return 0
        case "$*" in
            *"addr show dev eth0.20"*) printf '%s\n' '5: eth0.20    inet 10.20.0.1/24 brd 10.20.0.255 scope global eth0.20\       valid_lft forever preferred_lft forever'; return 0 ;;
            *"addr show dev eth0.21"*) printf '%s\n' '6: eth0.21    inet 10.21.0.1/24 brd 10.21.0.255 scope global eth0.21\       valid_lft forever preferred_lft forever'; return 0 ;;
            *"addr show dev eth0"*) ;;
            *"addr show dev "*) return 0 ;;
        esac
        printf '%s\n' '2: eth0    inet 192.168.56.1/24 brd 192.168.56.255 scope global eth0\       valid_lft forever preferred_lft forever' \
            '2: eth0    inet6 fd00:f06:0:1::1/64 scope global \       valid_lft forever preferred_lft forever'
    }
    _serverIp6List() { echo "fd00:f06:0:1::1"; }
}
env_setup

have_dnsmasq() { command -v dnsmasq >/dev/null 2>&1; }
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
# Print the subnet ids and the interface list of a Kea config, by python3 or php.
keasummary() {
    if command -v python3 >/dev/null 2>&1; then
        python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1]))["Dhcp4"]; print(",".join(str(s["id"]) for s in d["subnet4"]), ",".join(d["interfaces-config"]["interfaces"]))' "$1"
    else
        php -r '$d=json_decode(file_get_contents($argv[1]),true)["Dhcp4"]; $i=[]; foreach($d["subnet4"] as $s){$i[]=$s["id"];} echo implode(",",$i)," ",implode(",",$d["interfaces-config"]["interfaces"]),"\n";' "$1"
    fi
}

sf="$WORK/scopes.txt"
writesc() { printf '%s\n' "$@" > "$sf"; }
load() { loadScopes "$sf" > "$WORK/load.out" 2>&1; LOADOUT=$(<"$WORK/load.out"); }

RELAY='v4 2 10.30.0.0 24 10.30.0.100 10.30.0.200 10.30.0.1 8.8.8.8,8.8.4.4 3600 -'
DIRECT='v4 3 10.20.0.0 24 10.20.0.100 10.20.0.200 10.20.0.1 - - eth0.20'

echo "== loadScopes: a good file =="
writesc "# FOG DHCP scopes. Written by FOGNetworkServices. Do not edit." "" "$RELAY" "$DIRECT"
load
is "$LOADOUT" "" "a good file is read without a word"
is "${#FOG_SCOPES4[@]}" "2" "two rows"
is "${FOG_SCOPES4[0]}" "2 10.30.0.0 24 10.30.0.100 10.30.0.200 10.30.0.1 8.8.8.8,8.8.4.4 3600 -" "a row is the line without v4"
is "${FOG_SCOPES4[1]}" "3 10.20.0.0 24 10.20.0.100 10.20.0.200 10.20.0.1 - - eth0.20" "- stays - in every optional field"
writesc "# only a comment" "   " ""
load
is "${#FOG_SCOPES4[@]}" "0" "the next load starts from an empty array"
is "$LOADOUT" "" "comments and blank lines are silent"
FOG_SCOPES4=(stale)
rm -f "$WORK/nofile"
loadScopes "$WORK/nofile" > "$WORK/load.out" 2>&1
is "${#FOG_SCOPES4[@]}" "0" "a missing file empties the array"
is "$(<"$WORK/load.out")" "" "...and says nothing"
is "$(loadScopes "$WORK/nofile"; echo "rc=$?")" "rc=0" "...and returns 0"

echo "== loadScopes: every rule =="
badline() {   # badline <description> <line>
    writesc "$RELAY" "$2"
    load
    is "${#FOG_SCOPES4[@]}" "1" "refused: $1"
    has "$LOADOUT" "line 2 is not a valid scope; skipped" "...with the line number: $1"
}
badline "family v6"                       "v6 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - -"
badline "no family"                       "4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - -"
badline "id 0"                            "v4 0 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - -"
badline "an id with a leading zero"       "v4 04 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - -"
badline "an id that is not a number"      "v4 x 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - -"
badline "a 10 digit id"                   "v4 1234567890 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - -"
badline "a network of 999"                "v4 4 10.40.0.999 24 10.40.0.10 10.40.0.20 - - - -"
badline "a network with a leading zero"   "v4 4 10.040.0.0 24 10.40.0.10 10.40.0.20 - - - -"
badline "a network that is not aligned"   "v4 4 10.40.0.5 24 10.40.0.10 10.40.0.20 - - - -"
badline "a prefix of 7"                   "v4 4 10.40.0.0 7 10.40.0.10 10.40.0.20 - - - -"
badline "a prefix of 31"                  "v4 4 10.40.0.0 31 10.40.0.1 10.40.0.2 - - - -"
badline "a prefix of 08"                  "v4 4 10.0.0.0 08 10.0.0.10 10.0.0.20 - - - -"
badline "a prefix that is not a number"   "v4 4 10.40.0.0 ab 10.40.0.10 10.40.0.20 - - - -"
badline "a range start outside the subnet" "v4 4 10.40.0.0 24 10.41.0.10 10.40.0.20 - - - -"
badline "a range end outside the subnet"  "v4 4 10.40.0.0 24 10.40.0.10 10.41.0.20 - - - -"
badline "a range start on the network address" "v4 4 10.40.0.0 24 10.40.0.0 10.40.0.20 - - - -"
badline "a range end on the broadcast address" "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.255 - - - -"
badline "a range start after its end"     "v4 4 10.40.0.0 24 10.40.0.30 10.40.0.20 - - - -"
badline "a range with a bad address"      "v4 4 10.40.0.0 24 10.40.0.x 10.40.0.20 - - - -"
badline "a router outside the subnet"     "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 10.41.0.1 - - -"
badline "a router on the network address" "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 10.40.0.0 - - -"
badline "a router on the broadcast address" "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 10.40.0.255 - - -"
badline "a router that is not an address" "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 gw - - -"
badline "5 DNS servers"                   "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - 1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4,1.1.1.5 - -"
badline "a repeated DNS server"           "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - 1.1.1.1,1.1.1.1 - -"
badline "an empty DNS entry"              "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - 1.1.1.1,,1.1.1.2 - -"
badline "a DNS server of 999"             "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - 1.1.1.999 - -"
badline "a DNS server with a leading zero" "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - 01.1.1.1 - -"
badline "a DNS server that is a name"     "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - dns.example - -"
badline "a lease of 299"                  "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - 299 -"
badline "a lease of 2592001"              "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - 2592001 -"
badline "a lease with a leading zero"     "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - 0300 -"
badline "a lease of 6h"                   "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - 6h -"
badline "an interface of 16 characters"   "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - abcdefghijklmnop"
badline "an interface with a slash"       "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - eth0/1"
badline "an interface with a quote"       "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - eth\"0"
badline "8 fields"                        "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - -"
badline "10 fields"                       "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - - extra"
badline "two spaces between fields"       "v4 4 10.40.0.0 24  10.40.0.10 10.40.0.20 - - - -"
badline "a trailing space"                "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - - "
# The edges that are allowed.
writesc "v4 4 10.0.0.0 8 10.0.0.10 10.255.255.254 10.0.0.1 1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4 300 -" \
    "v4 5 10.40.0.0 30 10.40.0.1 10.40.0.2 - - 2592000 abcdefghijklmno" \
    "v4 6 10.50.0.0 24 10.50.0.1 10.50.0.254 10.50.0.254 - - -" \
    "v4 123456789 10.60.0.0 24 10.60.0.10 10.60.0.20 - - - eth0.20"
load
is "${#FOG_SCOPES4[@]}" "4" "a /8, a /30, 4 DNS servers, a 15 character interface, the lowest and highest lease and a 9 digit id are accepted"
is "$LOADOUT" "" "...silently"

echo "== loadScopes: the warning never carries the content =="
writesc "v4 SECRETMARK 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - -" "$RELAY" \
    "v4 4 10.40.0.0 24 10.40.0.10 10.40.0.20 - - - \$(touch $WORK/pwned)"
load
hasnt "$LOADOUT" "SECRETMARK" "the warning does not repeat the id field"
hasnt "$LOADOUT" "touch" "...or the interface field"
has "$LOADOUT" "line 1 is not a valid scope; skipped" "line 1 is named"
has "$LOADOUT" "line 3 is not a valid scope; skipped" "line 3 is named"
[[ ! -e $WORK/pwned ]] && ok "a command in a field is never run" || bad "a command in a field ran"
is "${#FOG_SCOPES4[@]}" "1" "only the good line is kept"

echo "== loadScopes: repeats =="
writesc "$RELAY" "v4 2 10.31.0.0 24 10.31.0.10 10.31.0.20 - - - -" \
    "v4 5 10.30.0.0 24 10.30.0.10 10.30.0.20 - - - -" "v4 6 10.32.0.0 24 10.32.0.10 10.32.0.20 - - - -"
load
is "${#FOG_SCOPES4[@]}" "2" "a repeated id and a repeated network are skipped"
is "${FOG_SCOPES4[1]%% *}" "6" "the first row wins, the others are kept"
has "$LOADOUT" "line 2 repeats an earlier id or network; skipped" "the repeated id is named by line"
has "$LOADOUT" "line 3 repeats an earlier id or network; skipped" "the repeated network is named by line"
writesc "$RELAY" "v4 5 10.30.0.0 25 10.30.0.10 10.30.0.20 - - - -"
load
is "${#FOG_SCOPES4[@]}" "2" "the same network with another prefix is not a repeat (the filter drops the overlap)"

echo "== loadScopes: the cap =="
: > "$sf"
for ((i = 1; i <= 257; i++)); do
    printf 'v4 %d 10.%d.%d.0 24 10.%d.%d.10 10.%d.%d.20 - - - -\n' "$i" $((i >> 8)) $((i & 255)) $((i >> 8)) $((i & 255)) $((i >> 8)) $((i & 255)) >> "$sf"
done
load
is "${#FOG_SCOPES4[@]}" "256" "257 lines: 256 are read"
is "$(grep -c 'more than 256' <<<"$LOADOUT")" "1" "...with one warning"
head -n 256 "$sf" > "$sf.256"
loadScopes "$sf.256" > "$WORK/load.out" 2>&1
is "${#FOG_SCOPES4[@]}:$(<"$WORK/load.out")" "256:" "exactly 256 lines: all read, no warning"

echo "== loadScopes: the callers =="
has "$(cat "$APPLY")" 'loadScopes "$fogprogramdir/.fogscopes"' "apply-network.sh loads the scopes"
is "$(grep -c 'loadScopes "\$fogprogramdir/.fogscopes"' "$INSTALLER")" "2" "installfog.sh loads them beside both loadReservations calls"
has "$(cat "$UNINSTALL")" '_ifPresent "$fogprogramdir/.fogscopes"' "uninstall removes .fogscopes (list)"
has "$(cat "$UNINSTALL")" '_ifPresent "$fogprogramdir/.fogscopes.bak"' "uninstall removes .fogscopes.bak (list)"
has "$(cat "$UNINSTALL")" '"$fogprogramdir/.fogscopes" \' "uninstall removes .fogscopes (rm)"
has "$(cat "$UNINSTALL")" '"$fogprogramdir/.fogscopes.bak" "$fogprogramdir/.fogreservations" \' "uninstall removes .fogscopes.bak (rm)"
reload=$(grep -n 'loadScopes "\$fogprogramdir/.fogscopes"' "$APPLY" | head -n 1 | cut -d: -f1)
resl=$(grep -n 'loadReservations "\$fogprogramdir/.fogreservations"' "$APPLY" | head -n 1 | cut -d: -f1)
[[ -n $reload && -n $resl && $reload -gt $resl ]] && ok "apply-network.sh loads the scopes after the reservations" || bad "apply-network.sh does not load the scopes after the reservations"

echo "== _filterScopes4 =="
filt() { load; _filterScopes4 > "$WORK/filt.out" 2>&1; FILTOUT=$(<"$WORK/filt.out"); }
writesc "$RELAY" "$DIRECT"
filt
is "${#FOG_SCOPES4_USE[@]}" "2" "a relay scope and a direct scope on a live interface are kept"
is "$FILTOUT" "" "...without a word"
is "${FOG_SCOPES4_USE[0]%% *}${FOG_SCOPES4_USE[1]%% *}" "23" "...in file order"
writesc "v4 4 192.168.56.0 25 192.168.56.10 192.168.56.20 - - - -"
filt
is "${#FOG_SCOPES4_USE[@]}" "0" "a scope inside the FOG subnet is dropped"
has "$FILTOUT" "scope 4 (192.168.56.0/25) overlaps the FOG subnet; skipped" "...with a warning"
writesc "v4 4 192.168.0.0 16 192.168.0.10 192.168.0.20 - - - -"
filt
is "${#FOG_SCOPES4_USE[@]}" "0" "a scope that contains the FOG subnet is dropped"
writesc "$RELAY" "v4 4 10.30.0.0 25 10.30.0.10 10.30.0.20 - - - -" "v4 5 10.0.0.0 8 10.0.0.10 10.0.0.20 - - - -" "v4 6 10.31.0.0 24 10.31.0.10 10.31.0.20 - - - -"
filt
is "${#FOG_SCOPES4_USE[@]}" "2" "a scope inside an earlier scope, and one that contains it, are dropped"
has "$FILTOUT" "scope 4 (10.30.0.0/25) overlaps scope 2; skipped" "...with a warning naming the earlier scope"
has "$FILTOUT" "scope 5 (10.0.0.0/8) overlaps scope 2; skipped" "...for the larger one too"
is "${FOG_SCOPES4_USE[1]%% *}" "6" "a later scope that does not overlap is kept"
writesc "v4 4 10.20.0.0 24 10.20.0.10 10.20.0.20 - - - eth9"
filt
is "${#FOG_SCOPES4_USE[@]}" "0" "a direct scope on a missing interface is dropped"
has "$FILTOUT" "scope 4: interface eth9 is missing or has no IPv4 address in 10.20.0.0/24; skipped" "...with a warning"
writesc "v4 4 10.21.0.0 24 10.21.0.10 10.21.0.20 - - - eth0.20"
filt
is "${#FOG_SCOPES4_USE[@]}" "0" "a direct scope whose interface has no address in the subnet is dropped"
writesc "v4 4 10.20.0.0 25 10.20.0.10 10.20.0.20 - - - eth0.20"
filt
is "${#FOG_SCOPES4_USE[@]}" "1" "a direct /25 whose interface address 10.20.0.1 is inside it is kept"
writesc "v4 4 10.20.0.128 25 10.20.0.130 10.20.0.140 - - - eth0.20"
filt
is "${#FOG_SCOPES4_USE[@]}" "0" "a direct /25 that does not hold the interface address is dropped"
writesc "v4 4 10.30.0.0 24 10.30.0.10 10.30.0.20 - - - eth0"
filt
is "${#FOG_SCOPES4_USE[@]}" "0" "a direct scope on the primary interface, with no address in its subnet, is dropped"
NET_subnet_mask=""
writesc "$RELAY"
filt
is "${#FOG_SCOPES4_USE[@]}" "1" "an unusable primary mask skips the primary overlap check and does not fail"
NET_subnet_mask=255.255.255.0
FOG_SCOPES4=()
_filterScopes4
is "${#FOG_SCOPES4_USE[@]}" "0" "no scope: FOG_SCOPES4_USE is empty"

# ---------------------------------------------------------------------------
# The generators. The old output comes from the code at git HEAD, before this
# feature, run with the same environment.
# ---------------------------------------------------------------------------
SCEN_RELAY="$RELAY"
SCEN_DIRECT="$DIRECT"

# gen_all <outdir>: run the three engines against $sf and leave their files in
# <outdir>. It works in whichever functions are loaded in this shell.
gen_all() {
    local out="$1"
    mkdir -p "$out/lease" "$out/dnsmasq"
    dnsmasqconfig="$out/dnsmasq.conf"; dnsmasqleasedir="$out/lease"
    DHCP_engine=dnsmasq
    configureDnsmasqDHCP > "$out/dnsmasq.out" 2>&1
    DHCP6_range_start="fd00:f06:0:1::100"; DHCP6_range_end="fd00:f06:0:1::1ff"
    dnsmasqconfig="$out/dnsmasq6.conf"
    configureDnsmasqDHCP > "$out/dnsmasq6.out" 2>&1
    DHCP6_range_start=""; DHCP6_range_end=""
    DHCP_proxy=yes
    dnsmasqconfig="$out/dnsmasqproxy.conf"
    configureDnsmasqDHCP > "$out/dnsmasqproxy.out" 2>&1
    DHCP_proxy=""
    DHCP_engine=kea
    dhcpconfig="$out/kea4.conf"
    configureKeaDHCP > "$out/kea4.out" 2>&1
    DHCP_engine=isc
    dhcpconfig="$out/dhcpd.conf"
    dhcpconfigother=""
    dhcptouse=""
    iscdefaultsfile="$out/isc-default"
    printf 'INTERFACESv4="eth0"\n' > "$iscdefaultsfile"
    echo "# old" > "$dhcpconfig"
    configureDHCP > "$out/isc.out" 2>&1
    DHCP_engine=dnsmasq
    # The run's own directory is in some lines. Name it the same in every run.
    sed -i "s|${out}|@OUT@|g" "$out"/*.conf "$out"/*.out "$out/isc-default"
}

# --- no scope: byte for byte the old output ---
FOG_SCOPES4=(); unset FOG_SCOPES4
base_src=$(git -C "$REPO" show "${FOG_TEST_BASE:-HEAD}:lib/common/functions.sh" 2>/dev/null)
echo "== no scope: the output is byte for byte the old output =="
: > "$sf"
if [[ -n $base_src ]] && ! grep -q '^loadScopes()' <<<"$base_src"; then
    printf '%s\n' "$base_src" > "$WORK/old-functions.sh"
    ( . "$WORK/old-functions.sh" >/dev/null 2>&1; env_setup; gen_all "$WORK/old" )
    loadScopes "$sf"
    gen_all "$WORK/new"
    for f in dnsmasq.conf dnsmasq6.conf dnsmasqproxy.conf kea4.conf dhcpd.conf isc-default; do
        if [[ -s $WORK/old/$f ]] && cmp -s "$WORK/old/$f" "$WORK/new/$f"; then
            ok "$f is byte for byte the old file ($(wc -c < "$WORK/new/$f") bytes)"
        else
            bad "$f differs from the old file: $(diff "$WORK/old/$f" "$WORK/new/$f" 2>&1 | head -n 5)"
        fi
    done
    is "$(cat "$WORK/new/isc.out")" "$(cat "$WORK/old/isc.out")" "the console output is the same too"
else
    skip "the code at ${FOG_TEST_BASE:-HEAD} already has loadScopes; set FOG_TEST_BASE to a commit before the feature to compare"
    loadScopes "$sf"
    gen_all "$WORK/new"
fi
nohit=$(cat "$WORK/new/dnsmasq.conf" "$WORK/new/dnsmasq6.conf" "$WORK/new/dnsmasqproxy.conf" "$WORK/new/kea4.conf" "$WORK/new/dhcpd.conf")
hasnt "$nohit" "fog-primary" "no scope: no primary tag anywhere"
hasnt "$nohit" "fog-scope" "no scope: no scope tag anywhere"
hasnt "$nohit" "DHCP scope" "no scope: no scope comment anywhere"
has "$(cat "$WORK/new/kea4.conf")" '"interfaces": [ "eth0" ]' "no scope: Kea listens on the primary interface only"
is "$(cat "$WORK/new/isc-default")" 'INTERFACESv4="eth0"' "no scope: INTERFACESv4 is untouched"

scen() {   # scen <name> <line>...: write the scope file, load it, run every engine
    local name="$1"; shift
    writesc "$@"
    loadScopes "$sf" > "$WORK/load.out" 2>&1
    gen_all "$WORK/$name"
}
scen relay "$RELAY"
scen direct "$DIRECT"
scen pair "$RELAY" "$DIRECT"

echo "== dnsmasq =="
d=$(cat "$WORK/relay/dnsmasq.conf")
has "$d" $'\ndhcp-range=set:fog-primary,192.168.56.101,192.168.56.200,255.255.255.0,6h\n' "relay: the primary range is tagged"
has "$d" $'\ndhcp-option=tag:fog-primary,option:router,192.168.56.254\n' "relay: the primary router is tagged"
has "$d" $'\ndhcp-option=tag:fog-primary,option:dns-server,192.168.56.2\n' "relay: the primary DNS is tagged"
has "$d" $'\n# DHCP scope 2 (10.30.0.0/24), from the FOG web interface.\ndhcp-range=set:fog-scope-2,10.30.0.100,10.30.0.200,255.255.255.0,3600\ndhcp-option=tag:fog-scope-2,option:router,10.30.0.1\ndhcp-option=tag:fog-scope-2,option:dns-server,8.8.8.8,8.8.4.4\n' "relay: the scope range, router and DNS, with its own lease"
is "$(grep -c '^interface=' <<<"$d")" "1" "relay: no extra interface"
is "$(grep -v -e '^# DHCP scope' -e 'fog-scope-2' -e 'fog-primary' <<<"$d")" "$(grep -v -e '^dhcp-range=192' -e '^dhcp-option=option:router,192' -e '^dhcp-option=option:dns-server,192' "$WORK/new/dnsmasq.conf")" "relay: the rest of the file is the old file"
dd=$(cat "$WORK/direct/dnsmasq.conf")
has "$dd" $'\ninterface=eth0\ninterface=eth0.20\nbind-interfaces\n' "direct: the interface line follows the primary's"
has "$dd" $'\n# DHCP scope 3 (10.20.0.0/24), from the FOG web interface.\ndhcp-range=set:fog-scope-3,10.20.0.100,10.20.0.200,255.255.255.0,6h\ndhcp-option=tag:fog-scope-3,option:router,10.20.0.1\ndhcp-option=tag:fog-scope-3,option:dns-server,192.168.56.2\n' "direct: no lease and no DNS of its own: the primary's"
dp=$(cat "$WORK/pair/dnsmasq.conf")
exp_pair_dnsmasq=$'interface=eth0\ninterface=eth0.20\n'
has "$dp" "$exp_pair_dnsmasq" "pair: the one direct interface is listed once"
has "$dp" $'dhcp-range=set:fog-primary,192.168.56.101,192.168.56.200,255.255.255.0,6h\ndhcp-option=tag:fog-primary,option:router,192.168.56.254\ndhcp-option=tag:fog-primary,option:dns-server,192.168.56.2\n# DHCP scope 2 (10.30.0.0/24), from the FOG web interface.\ndhcp-range=set:fog-scope-2,10.30.0.100,10.30.0.200,255.255.255.0,3600\ndhcp-option=tag:fog-scope-2,option:router,10.30.0.1\ndhcp-option=tag:fog-scope-2,option:dns-server,8.8.8.8,8.8.4.4\n# DHCP scope 3 (10.20.0.0/24), from the FOG web interface.\ndhcp-range=set:fog-scope-3,10.20.0.100,10.20.0.200,255.255.255.0,6h\ndhcp-option=tag:fog-scope-3,option:router,10.20.0.1\ndhcp-option=tag:fog-scope-3,option:dns-server,192.168.56.2\n' "pair: the primary, then each scope, in order"
hasnt "$dp" $'\ndhcp-option=option:router' "pair: no untagged router option is left"
hasnt "$dp" $'\ndhcp-option=option:dns-server' "pair: no untagged DNS option is left"
hasnt "$(cat "$WORK/pair/dnsmasqproxy.conf")" "fog-scope" "proxy mode: no scope is written"
hasnt "$(cat "$WORK/pair/dnsmasqproxy.conf")" "fog-primary" "proxy mode: the primary is not tagged"
is "$(cat "$WORK/pair/dnsmasqproxy.conf")" "$(cat "$WORK/new/dnsmasqproxy.conf")" "proxy mode: the file is the same as with no scope"
has "$(cat "$WORK/pair/dnsmasq6.conf")" "fog-scope-2" "pair, with DHCPv6: the scopes are written"
if have_dnsmasq; then
    # The saved files name their directory @OUT@. Put the real one back for the test.
    dnstest() { sed "s|@OUT@|$WORK/$1|g" "$WORK/$1/$2" > "$WORK/$1/test-$2"; dnsmasq --test --conf-file="$WORK/$1/test-$2" 2>&1; }
    for n in relay direct pair; do
        res=$(dnstest "$n" dnsmasq.conf) && ok "dnsmasq --test accepts the $n config" || bad "dnsmasq --test rejects the $n config: $res"
    done
    res=$(dnstest pair dnsmasq6.conf) && ok "dnsmasq --test accepts the pair config with DHCPv6" || bad "dnsmasq --test rejects it: $res"
else
    skip "dnsmasq is not installed"
fi
# A scope with a bad interface is dropped: the primary is then not tagged.
scen badif "v4 4 10.20.0.0 24 10.20.0.10 10.20.0.20 - - - eth9"
is "$(cat "$WORK/badif/dnsmasq.conf")" "$(cat "$WORK/new/dnsmasq.conf")" "a dropped scope leaves the dnsmasq file as the old one"
has "$(cat "$WORK/badif/dnsmasq.out")" "scope 4: interface eth9 is missing" "...and the warning prints, not in the file"
hasnt "$(cat "$WORK/badif/dnsmasq.conf")" "Warning" "a warning never lands in the config file"
# --dnsmasq-dns: dnsmasq answers DNS itself, so no scope names a DNS server.
DHCP_dnsmasq_dns=yes
scen dns "$RELAY"
DHCP_dnsmasq_dns=""
hasnt "$(cat "$WORK/dns/dnsmasq.conf")" "option:dns-server" "--dnsmasq-dns: no scope names a DNS server, as the primary does not"

echo "== Kea IPv4 =="
kb=$(cat "$WORK/new/kea4.conf")
kr=$(cat "$WORK/relay/kea4.conf")
exp_relay_kea=$'            },\n            {\n                "id": 3,\n                "subnet": "10.30.0.0/24",\n                "pools": [ { "pool": "10.30.0.100 - 10.30.0.200" } ],\n                "valid-lifetime": 3600,\n                "max-valid-lifetime": 7200,\n                "option-data": [\n                { "name": "subnet-mask", "data": "255.255.255.0" },\n                { "name": "routers", "data": "10.30.0.1" },\n                { "name": "domain-name-servers", "data": "8.8.8.8, 8.8.4.4" }\n                ]\n            }\n        ],'
has "$kr" "$exp_relay_kea" "relay: the subnet4 entry, id 3 for scope 2, with its own lease"
has "$kr" '"interfaces": [ "eth0" ]' "relay: no extra interface"
jsonok "$WORK/relay/kea4.conf" && ok "relay: valid JSON" || bad "relay: not valid JSON"
kd=$(cat "$WORK/direct/kea4.conf")
has "$kd" '"interfaces": [ "eth0", "eth0.20" ]' "direct: Kea listens on the direct interface too"
has "$kd" $'                "id": 4,\n                "subnet": "10.20.0.0/24",' "direct: id 4 for scope 3"
hasnt "$kd" 'valid-lifetime": 3600' "direct: no lease of its own, so no lifetime in the subnet"
has "$kd" '{ "name": "domain-name-servers", "data": "192.168.56.2" }'$'\n                ]\n            }\n        ],' "direct: the primary's DNS list"
jsonok "$WORK/direct/kea4.conf" && ok "direct: valid JSON" || bad "direct: not valid JSON"
if command -v python3 >/dev/null 2>&1 || command -v php >/dev/null 2>&1; then
    is "$(keasummary "$WORK/pair/kea4.conf")" "1,3,4 eth0,eth0.20" "pair: ids 1, 3 and 4 and both interfaces"
    is "$(keasummary "$WORK/new/kea4.conf")" "1 eth0" "no scope: id 1 and one interface"
fi
jsonok "$WORK/pair/kea4.conf" && ok "pair: valid JSON" || bad "pair: not valid JSON"
if command -v kea-dhcp4 >/dev/null 2>&1; then
    kea-dhcp4 -t "$WORK/pair/kea4.conf" >/dev/null 2>&1 && ok "kea-dhcp4 -t accepts the pair config" || bad "kea-dhcp4 -t rejects it"
else
    skip "kea-dhcp4 is not installed"
fi
scen badif "v4 4 10.20.0.0 24 10.20.0.10 10.20.0.20 - - - eth9"
is "$(cat "$WORK/badif/kea4.conf")" "$kb" "a dropped scope leaves the Kea file as the old one"
hasnt "$(cat "$WORK/badif/kea4.conf")" "Warning" "a warning never lands in the Kea file"

echo "== ISC =="
ib=$(cat "$WORK/new/dhcpd.conf")
ir=$(cat "$WORK/relay/dhcpd.conf")
exp_relay_isc=$'}\n# DHCP scope 2, from the FOG web interface.\nsubnet 10.30.0.0 netmask 255.255.255.0 {\n    option subnet-mask 255.255.255.0;\n    range dynamic-bootp 10.30.0.100 10.30.0.200;\n    default-lease-time 3600;\n    max-lease-time 7200;\n    option routers 10.30.0.1;\n    option domain-name-servers 8.8.8.8, 8.8.4.4;\n    next-server 192.168.56.1;\n}\nclass "iPXE" {'
has "$ir" "$exp_relay_isc" "relay: the subnet block follows the primary's, before the classes"
is "$(cat "$WORK/relay/isc-default")" 'INTERFACESv4="eth0"' "relay: INTERFACESv4 is already right and is not touched"
exp_direct_isc=$'}\n# DHCP scope 3, from the FOG web interface.\nsubnet 10.20.0.0 netmask 255.255.255.0 {\n    option subnet-mask 255.255.255.0;\n    range dynamic-bootp 10.20.0.100 10.20.0.200;\n    default-lease-time 21600;\n    max-lease-time 43200;\n    option routers 10.20.0.1;\n    option domain-name-servers 192.168.56.2;\n    next-server 192.168.56.1;\n}\nclass "iPXE" {'
has "$(cat "$WORK/direct/dhcpd.conf")" "$exp_direct_isc" "direct: no lease of its own: 21600 and 43200; the primary's DNS"
is "$(cat "$WORK/direct/isc-default")" $'# FOG DHCP scope interfaces: eth0.20\nINTERFACESv4="eth0 eth0.20"' "direct: INTERFACESv4 gains the direct interface, with the marker above it"
is "$(cat "$WORK/pair/isc-default")" $'# FOG DHCP scope interfaces: eth0.20\nINTERFACESv4="eth0 eth0.20"' "pair: INTERFACESv4 lists the direct interface once"
is "$(grep -c '^subnet ' "$WORK/pair/dhcpd.conf")" "3" "pair: three subnet blocks"
is "$(grep '^subnet ' "$WORK/pair/dhcpd.conf" | tr '\n' '|')" "subnet 192.168.56.0 netmask 255.255.255.0{|subnet 10.30.0.0 netmask 255.255.255.0 {|subnet 10.20.0.0 netmask 255.255.255.0 {|" "pair: the primary, then each scope, in order"
is "$(sed -n '/^subnet 10\.30/,/^}/p;/^subnet 10\.20/,/^}/p' "$WORK/pair/dhcpd.conf" | grep -c .)" "18" "pair: two blocks of nine lines"
# INTERFACESv4 never loses an administrator's word. FOG's own are in a marker.
iscdefaultsfile="$WORK/isc-default-x"
S20="3 10.20.0.0 24 10.20.0.100 10.20.0.200 10.20.0.1 - - eth0.20"
S21="4 10.21.0.0 24 10.21.0.100 10.21.0.200 - - - eth0.21"
usescopes() { FOG_SCOPES4=("$@"); _filterScopes4; }
printf '# Defaults for isc-dhcp-server\nINTERFACESv4="eth0 eth1"\nINTERFACESv6=""\n' > "$iscdefaultsfile"
cp -p "$iscdefaultsfile" "$WORK/isc-default-orig"
usescopes
_iscScopeInterfaces
cmp -s "$iscdefaultsfile" "$WORK/isc-default-orig" && ok "no marker, no scope: the file is byte for byte the same" || bad "no marker, no scope: the file changed"
[[ ! -e $iscdefaultsfile.fogscopes ]] && ok "...and no backup is made" || bad "...but a backup was made"
usescopes "$S20"
_iscScopeInterfaces
is "$(cat "$iscdefaultsfile")" $'# Defaults for isc-dhcp-server\n# FOG DHCP scope interfaces: eth0.20\nINTERFACESv4="eth0 eth1 eth0.20"\nINTERFACESv6=""' "add a direct scope: the administrator's words first, then FOG's, and the marker above"
[[ -e $iscdefaultsfile.fogscopes ]] && ok "...and the change keeps a backup" || bad "...but no backup was made"
cp -p "$iscdefaultsfile" "$WORK/isc-default-added"
_iscScopeInterfaces
cmp -s "$iscdefaultsfile" "$WORK/isc-default-added" && ok "the same scope again: nothing changes" || bad "the same scope again changed the file"
usescopes "$S20" "$S21"
_iscScopeInterfaces
is "$(grep -e '^# FOG' -e '^INTERFACESv4' "$iscdefaultsfile")" $'# FOG DHCP scope interfaces: eth0.20 eth0.21\nINTERFACESv4="eth0 eth1 eth0.20 eth0.21"' "a second scope joins the marker"
usescopes
_iscScopeInterfaces
cmp -s "$iscdefaultsfile" "$WORK/isc-default-orig" && ok "remove the scopes: the file is the original again, marker gone" || bad "remove the scopes: $(cat "$iscdefaultsfile")"
# The administrator listed eth0.20 before FOG added anything: it stays theirs.
printf 'INTERFACESv4="eth0 eth0.20"\n' > "$iscdefaultsfile"
usescopes "$S20"
_iscScopeInterfaces
is "$(cat "$iscdefaultsfile")" 'INTERFACESv4="eth0 eth0.20"' "the administrator already listed the scope interface: no duplicate, no marker"
usescopes
_iscScopeInterfaces
is "$(cat "$iscdefaultsfile")" 'INTERFACESv4="eth0 eth0.20"' "...and removing the scope leaves their word"
printf 'INTERFACESv4=""\n' > "$iscdefaultsfile"
usescopes "$S20"
out=$(_iscScopeInterfaces)
is "$(cat "$iscdefaultsfile")" 'INTERFACESv4=""' "an empty value (all interfaces) is left alone"
FOG_SCOPES4_USE=()
iscdefaultsfile="$WORK/nofile-default"
is "$(_iscScopeInterfaces; echo "rc=$?")" "rc=0" "no defaults file: nothing to do"
scen badif "v4 4 10.20.0.0 24 10.20.0.10 10.20.0.20 - - - eth9"
is "$(cat "$WORK/badif/dhcpd.conf")" "$ib" "a dropped scope leaves the ISC file as the old one"
is "$(cat "$WORK/badif/isc-default")" 'INTERFACESv4="eth0"' "...and INTERFACESv4 as it was"
# The whole pair in a file for dhcpd -t.
if command -v dhcpd >/dev/null 2>&1; then
    dhcpd -t -cf "$WORK/pair/dhcpd.conf" >/dev/null 2>&1 && ok "dhcpd -t accepts the pair config" || bad "dhcpd -t rejects it: $(dhcpd -t -cf "$WORK/pair/dhcpd.conf" 2>&1)"
else
    skip "dhcpd is not installed"
fi

echo "== IPv6 scopes: loadScopes (#2313) =="
R6='v6 7 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 2001:db8:ffff::53,2001:db8:ffff::54 3600 -'
D6='v6 8 2001:db8:20:: 64 2001:db8:20::100 2001:db8:20::200 - - eth0.20'
writesc "# FOG DHCP scopes. Written by FOGNetworkServices. Do not edit." "$RELAY" "$DIRECT" "$R6" "$D6"
load
is "$LOADOUT" "" "a file with v4 and v6 rows is read without a word"
is "${#FOG_SCOPES4[@]}" "2" "...the v4 rows go to FOG_SCOPES4"
is "${#FOG_SCOPES6[@]}" "2" "...the v6 rows go to FOG_SCOPES6"
is "${FOG_SCOPES6[0]}" "7 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 2001:db8:ffff::53,2001:db8:ffff::54 3600 -" "a v6 row is the line without v6"
is "${FOG_SCOPES6[1]}" "8 2001:db8:20:: 64 2001:db8:20::100 2001:db8:20::200 - - eth0.20" "- stays - in every optional field"
# An old-format file (v4 rows only) still loads, and leaves no v6 row.
writesc "$RELAY" "$DIRECT"
FOG_SCOPES6=(stale)
load
is "${#FOG_SCOPES4[@]}:${#FOG_SCOPES6[@]}" "2:0" "an old-format file still loads, and empties FOG_SCOPES6"
badline6() {   # badline6 <description> <line>
    writesc "$RELAY" "$2"
    load
    is "${#FOG_SCOPES6[@]}" "0" "refused: $1"
    has "$LOADOUT" "line 2 is not a valid scope; skipped" "...with the line number: $1"
}
badline6 "a prefix of 48"               "v6 4 2001:db8:50:: 48 2001:db8:50::100 2001:db8:50::200 - - -"
badline6 "a prefix of 128"              "v6 4 2001:db8:50:: 128 2001:db8:50::100 2001:db8:50::200 - - -"
badline6 "an id of 0"                   "v6 0 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 - - -"
badline6 "a 10 digit id"                "v6 1234567890 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 - - -"
badline6 "a network with host bits"     "v6 4 2001:db8:50::1 64 2001:db8:50::100 2001:db8:50::200 - - -"
badline6 "a network that is IPv4"       "v6 4 10.40.0.0 64 2001:db8:50::100 2001:db8:50::200 - - -"
badline6 "a network that is not an address" "v6 4 2001:db8:zz:: 64 2001:db8:50::100 2001:db8:50::200 - - -"
badline6 "a start outside the /64"      "v6 4 2001:db8:50:: 64 2001:db8:51::100 2001:db8:50::200 - - -"
badline6 "an end outside the /64"       "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:51::200 - - -"
badline6 "a start on the network address" "v6 4 2001:db8:50:: 64 2001:db8:50:: 2001:db8:50::200 - - -"
badline6 "a start after its end"        "v6 4 2001:db8:50:: 64 2001:db8:50::300 2001:db8:50::200 - - -"
badline6 "an IPv4 range"                "v6 4 2001:db8:50:: 64 10.0.0.1 10.0.0.2 - - -"
badline6 "5 DNS servers"                "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 2001:db8::1,2001:db8::2,2001:db8::3,2001:db8::4,2001:db8::5 - -"
badline6 "a repeated DNS server"        "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 2001:db8::1,2001:db8::1 - -"
badline6 "an empty DNS entry"           "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 2001:db8::1,,2001:db8::2 - -"
badline6 "an IPv4 DNS server"           "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 1.1.1.1 - -"
badline6 "a lease of 299"               "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 - 299 -"
badline6 "an interface with a semicolon" "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 - - eth0;x"
badline6 "a v4 row with nine fields under v6" "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 - - - -"
badline6 "seven fields"                 "v6 4 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 - -"
writesc "$R6" "v6 7 2001:db8:51:: 64 2001:db8:51::100 2001:db8:51::200 - - -"
load
is "${#FOG_SCOPES6[@]}" "1" "a v6 row that repeats an id is skipped"
has "$LOADOUT" "line 2 repeats an earlier id or network; skipped" "...with the line number"
writesc "$R6" "v6 9 2001:DB8:50:0:0:0:0:0 64 2001:db8:50::300 2001:db8:50::400 - - -"
load
is "${#FOG_SCOPES6[@]}" "1" "a v6 row that repeats a /64 in another spelling is skipped"
writesc "$RELAY" "v6 2 2001:db8:51:: 64 2001:db8:51::100 2001:db8:51::200 - - -"
load
is "${#FOG_SCOPES6[@]}" "0" "a v6 row that repeats a v4 id is skipped (the id names the Kea subnet)"
writesc "$R6" "v4 5 2001:db8:60:: 24 2001:db8:60::1 2001:db8:60::2 - - - -"
load
is "${#FOG_SCOPES4[@]}:${#FOG_SCOPES6[@]}" "0:1" "an IPv6 address under v4 is refused"
# Skipping a bad line says nothing about its content.
writesc "v6 4 2001:db8:50::SECRET64 64 2001:db8:50::100 2001:db8:50::200 - - -"
load
hasnt "$LOADOUT" "SECRET64" "a v6 warning never carries the content"
# The cap of 256 counts both families.
{ for i in $(seq 1 200); do echo "v4 $i 10.$((i % 250)).$((i / 250)).0 24 10.$((i % 250)).$((i / 250)).10 10.$((i % 250)).$((i / 250)).20 - - - -"; done
  for i in $(seq 301 360); do printf 'v6 %s 2001:db8:%x:: 64 2001:db8:%x::10 2001:db8:%x::20 - - -\n' "$i" "$i" "$i" "$i"; done; } > "$sf"
load
is "$((${#FOG_SCOPES4[@]} + ${#FOG_SCOPES6[@]}))" "256" "at most 256 rows are read, both families together"
has "$LOADOUT" "more than 256 scopes" "...with a warning"

echo "== IPv6 scopes: _filterScopes6 =="
_scopeIfaceHasAddr6() { [[ $1 == eth0.20 && $2 == "2001:db8:20:0" ]]; }
DHCP6_range_start=fd00:f06:0:1::100; DHCP6_range_end=fd00:f06:0:1::200
filt6() { load; _filterScopes6 > "$WORK/filt.out" 2>&1; FILTOUT=$(<"$WORK/filt.out"); }
DHCP_engine=kea
writesc "$R6" "$D6"
filt6
is "${#FOG_SCOPES6_USE[@]}" "2" "Kea: a relay scope and a direct scope with an address are kept"
is "$FILTOUT" "" "...silently"
DHCP_engine=dnsmasq
filt6
is "${#FOG_SCOPES6_USE[@]}" "1" "dnsmasq: the direct scope is kept and the relay scope is not"
has "$FILTOUT" "scope 7 (2001:db8:50::/64) is an IPv6 relay scope, which dnsmasq does not serve here; skipped" "...with a warning"
DHCP_engine=kea
writesc "v6 7 fd00:f06:0:1:: 64 fd00:f06:0:1::500 fd00:f06:0:1::600 - - -" "$D6"
filt6
is "${#FOG_SCOPES6_USE[@]}" "1" "a scope in the primary /64 is skipped"
has "$FILTOUT" "scope 7 (fd00:f06:0:1::/64) overlaps the FOG IPv6 subnet; skipped" "...with a warning"
writesc "$D6" "v6 9 2001:DB8:20:0:: 64 2001:db8:20::300 2001:db8:20::400 - - -"
filt6
is "${#FOG_SCOPES6_USE[@]}" "1" "a scope that repeats an earlier /64 is skipped (the loader already drops it)"
writesc "v6 8 2001:db8:20:: 64 2001:db8:20::100 2001:db8:20::200 - - eth0.99"
filt6
is "${#FOG_SCOPES6_USE[@]}" "0" "a direct scope whose interface is missing is skipped"
has "$FILTOUT" "interface eth0.99 is missing or has no IPv6 address in 2001:db8:20::/64; skipped" "...with a warning"
writesc "v6 8 2001:db8:21:: 64 2001:db8:21::100 2001:db8:21::200 - - eth0.20"
filt6
is "${#FOG_SCOPES6_USE[@]}" "0" "a direct scope whose interface holds no address in the /64 is skipped"
DHCP_engine=isc
writesc "$R6"
filt6
is "${#FOG_SCOPES6_USE[@]}" "0" "ISC DHCP serves no IPv6 scope"
has "$FILTOUT" "ISC DHCP does not serve IPv6" "...with a warning"
DHCP_engine=dnsmasq
DHCP6_range_start=""; DHCP6_range_end=""
filt6
is "${#FOG_SCOPES6_USE[@]}" "0" "no DHCPv6 range: no IPv6 scope"
has "$FILTOUT" "there is no DHCPv6 range" "...with a warning"
writesc "$RELAY"
filt6
is "$FILTOUT" "" "no IPv6 scope: _filterScopes6 is silent"
env_setup

echo "== IPv6 scopes: the generators (#2313) =="
_scopeIfaceHasAddr6() { [[ $1 == eth0.20 && $2 == "2001:db8:20:0" ]]; }
_scopeServerIp6() { [[ $1 == eth0.20 && $2 == "2001:db8:20:0" ]] && echo 2001:db8:20::1; }
# gen6 <outdir>: DHCPv6 with the primary pool, by dnsmasq and by Kea, from $sf.
gen6() {
    local out="$1"
    mkdir -p "$out/lease" "$WORK/k6dir"
    DHCP6_range_start="fd00:f06:0:1::100"; DHCP6_range_end="fd00:f06:0:1::1ff"; DHCP6_dns="fd00:f06:0:1::53"
    DHCP_engine=dnsmasq
    dnsmasqconfig="$out/dnsmasq6.conf"; dnsmasqleasedir="$out/lease"
    configureDnsmasqDHCP > "$out/dnsmasq6.out" 2>&1
    DHCP_engine=kea
    kea6config="$out/kea6.conf"
    configureDHCP6 > "$out/kea6.out" 2>&1
    DHCP6_range_start=""; DHCP6_range_end=""; DHCP6_dns=""
    DHCP_engine=dnsmasq
    sed -i "s|${out}|@OUT@|g" "$out/dnsmasq6.conf" "$out/kea6.conf" 2>/dev/null
}
kea6summary() {   # <file>: the subnet ids and the interfaces of a Dhcp6 config
    python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1]))["Dhcp6"]; print(",".join(str(s["id"]) for s in d["subnet6"]), ",".join(d["interfaces-config"]["interfaces"]))' "$1"
}
scen6() {   # scen6 <name> <line>...
    local name="$1"; shift
    writesc "$@"
    loadScopes "$sf" > "$WORK/load.out" 2>&1
    gen6 "$WORK/$name"
}
R6K='v6 7 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 2001:db8:ffff::53,2001:db8:ffff::54 3600 -'
D6K='v6 8 2001:db8:20:: 64 2001:db8:20::100 2001:db8:20::200 - - eth0.20'
scen6 none "# no scope"
scen6 both "$R6K" "$D6K"
scen6 relay6 "$R6K"
scen6 direct6 "$D6K"
kn=$(cat "$WORK/none/kea6.conf")
hasnt "$kn" "2001:db8" "no scope: the Kea file names no scope"
has "$kn" '"interfaces": [ "eth0" ],' "no scope: Kea listens on the primary interface only"
dn=$(cat "$WORK/none/dnsmasq6.conf")
has "$dn" $'\ndhcp-range=fd00:f06:0:1::100,fd00:f06:0:1::1ff,64,6h\n' "no scope: the primary DHCPv6 range is not tagged"
hasnt "$dn" "fog-primary6" "no scope: no primary tag"
hasnt "$dn" "fog-scope6" "no scope: no scope tag"
has "$dn" $'\ndhcp-option=tag:fog6-ipxe,option6:bootfile-url,tftp://[fd00:f06:0:1::1]/default.ipxe\n' "no scope: the boot file line has no exclusion tag"
has "$dn" $'\ndhcp-option=option6:dns-server,[fd00:f06:0:1::53]\n' "no scope: the DNS option has no tag"
hasnt "$dn" "ra-param" "no scope: no ra-param"

echo "== IPv6 scopes: Kea =="
jsonok "$WORK/both/kea6.conf" && ok "both: valid JSON" || bad "both: not valid JSON"
jsonok "$WORK/none/kea6.conf" && ok "no scope: valid JSON" || bad "no scope: not valid JSON"
if command -v python3 >/dev/null 2>&1; then
    is "$(kea6summary "$WORK/both/kea6.conf")" "1,8,9 eth0/fd00:f06:0:1::1,eth0.20" "both: ids 1, 8 and 9 (id + 1), the direct interface, and the primary named with its unicast address for the relay"
    # Kea answers a relay that sends to a global address only on a unicast socket,
    # which it opens for "iface/address" alone (live test, ubuntu26, Kea 3.0.3).
    is "$(kea6summary "$WORK/relay6/kea6.conf")" "1,8 eth0/fd00:f06:0:1::1" "relay: id 8, and Kea listens for unicast on the boot server address"
    is "$(kea6summary "$WORK/direct6/kea6.conf")" "1,9 eth0,eth0.20" "direct only: no unicast address, the primary interface is bare"
    is "$(kea6summary "$WORK/none/kea6.conf")" "1 eth0" "no scope: id 1 and one interface"
    is "$(python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1]))["Dhcp6"]["subnet6"]; print([s.get("interface","-") for s in d])' "$WORK/both/kea6.conf")" "['eth0', '-', 'eth0.20']" "both: the primary and the direct subnet name their interface; the relay subnet names none"
else
    skip "python3 is not installed"
fi
kb6=$(cat "$WORK/both/kea6.conf")
has "$kb6" $'            },\n            {\n                "id": 8,\n                "subnet": "2001:db8:50::/64",\n                "pools": [ { "pool": "2001:db8:50::100-2001:db8:50::200" } ],\n                "evaluate-additional-classes": [ "ipxe", "efi-x64", "efi-arm64" ],\n                "valid-lifetime": 3600,\n                "preferred-lifetime": 2700,\n                "option-data": [ { "name": "dns-servers", "data": "2001:db8:ffff::53, 2001:db8:ffff::54" } ]\n            },' "both: the relay subnet6, with its lease, its three-quarter preferred lifetime and its DNS"
has "$kb6" $'                "id": 9,\n                "subnet": "2001:db8:20::/64",\n                "interface": "eth0.20",\n                "pools": [ { "pool": "2001:db8:20::100-2001:db8:20::200" } ],\n                "evaluate-additional-classes": [ "fog-scope6-8-ipxe", "fog-scope6-8-efi-x64", "fog-scope6-8-efi-arm64" ],\n                "option-data": [ { "name": "dns-servers", "data": "fd00:f06:0:1::53" } ]\n            }\n        ]' "both: the direct subnet6 has its interface, no lifetime of its own, the primary's DNS and its own boot file classes"
# A direct scope boots from the address of this server on its own link (#2313).
# Kea 2.6 and later: the classes are "additional" ones (only-in-additional-list)
# and each subnet6 lists its own, so no class from the global list reaches a
# subnet that did not list it.
if command -v python3 >/dev/null 2>&1; then
    kclass() {   # <file> <class> <field>
        python3 -I -c 'import json,sys; c={x["name"]:x for x in json.load(open(sys.argv[1]))["Dhcp6"]["client-classes"]}[sys.argv[2]]; print(c["option-data"][0]["data"] if sys.argv[3] == "url" else c[sys.argv[3]])' "$1" "$2" "$3"
    }
    ksub() {     # <file> <subnet id> <key>
        python3 -I -c 'import json,sys; s={x["id"]:x for x in json.load(open(sys.argv[1]))["Dhcp6"]["subnet6"]}[int(sys.argv[2])]; print(",".join(s.get(sys.argv[3],[])))' "$1" "$2" "$3"
    }
    is "$(kclass "$WORK/both/kea6.conf" fog-scope6-8-ipxe url)" "tftp://[2001:db8:20::1]/default.ipxe" "both: the direct scope iPXE class names the address of this server on that link"
    is "$(kclass "$WORK/both/kea6.conf" fog-scope6-8-efi-x64 url)" "tftp://[2001:db8:20::1]/$(_uefiBootFile x64)" "both: ...and so does its x64 firmware class"
    is "$(kclass "$WORK/both/kea6.conf" fog-scope6-8-efi-arm64 url)" "tftp://[2001:db8:20::1]/$(_uefiBootFile arm64)" "both: ...and its arm64 firmware class"
    is "$(kclass "$WORK/both/kea6.conf" ipxe url)" "tftp://[fd00:f06:0:1::1]/default.ipxe" "both: the global iPXE class still names the primary address"
    is "$(kclass "$WORK/both/kea6.conf" fog-scope6-8-ipxe only-in-additional-list)" "True" "both: each scope class is evaluated only where a subnet lists it"
    is "$(kclass "$WORK/both/kea6.conf" ipxe only-in-additional-list)" "True" "both: so are the global classes, or they would win over the subnet's (class options of normal classification come before additional ones)"
    is "$(ksub "$WORK/both/kea6.conf" 1 evaluate-additional-classes)" "ipxe,efi-x64,efi-arm64" "both: the primary subnet6 lists the global classes"
    is "$(ksub "$WORK/both/kea6.conf" 8 evaluate-additional-classes)" "ipxe,efi-x64,efi-arm64" "both: the relay scope keeps the primary address (the global classes)"
    is "$(ksub "$WORK/both/kea6.conf" 9 evaluate-additional-classes)" "fog-scope6-8-ipxe,fog-scope6-8-efi-x64,fog-scope6-8-efi-arm64" "both: the direct scope lists its own classes"
    is "$(python3 -I -c 'import json,sys; print([c["name"] for c in json.load(open(sys.argv[1]))["Dhcp6"]["client-classes"]])' "$WORK/both/kea6.conf")" "['ipxe', 'efi-x64', 'efi-arm64', 'fog-scope6-8-ipxe', 'fog-scope6-8-efi-x64', 'fog-scope6-8-efi-arm64']" "both: the class list is the three global ones, then the three of the scope"
    is "$(python3 -I -c 'import json,sys; print(len(json.load(open(sys.argv[1]))["Dhcp6"]["client-classes"]))' "$WORK/direct6/kea6.conf")" "6" "direct only: the same six classes"
    is "$(grep -c additional "$WORK/relay6/kea6.conf")" "0" "relay only: no additional-class key is written, the global classes act as before"
fi
# Everything before the scope entries is the file with no scope, when no scope is
# direct, apart from the unicast address a relay scope adds to the primary interface.
is "$(sed -n '1,/"subnet6"/p' "$WORK/relay6/kea6.conf" | sed 's|"eth0/fd00:f06:0:1::1"|"eth0"|')" "$(sed -n '1,/"subnet6"/p' "$WORK/none/kea6.conf")" "relay only: the part of the file before the subnets is the same as with no scope, apart from the unicast address"
is "$(sed -n '1,/"subnet6"/p' "$WORK/both/kea6.conf" | sed 's/, "eth0.20"//; s|"eth0/fd00:f06:0:1::1"|"eth0"|' | grep -v 'additional-list\|^$' | head -n 12 | md5sum)" "$(sed -n '1,/"subnet6"/p' "$WORK/none/kea6.conf" | head -n 12 | md5sum)" "both: the start of the file is the same, apart from the interfaces"
# Kea 2.x knows only the old names: 2.6.3 refuses the new ones at `kea-dhcp6 -t`.
kea-dhcp6() { echo "2.4.1"; }
is "$(_keaAddlKeys)" "require-client-classes only-if-required" "Kea 2.4: the old key names"
kea-dhcp6() { echo "2.6.3"; }
is "$(_keaAddlKeys)" "require-client-classes only-if-required" "Kea 2.6.3 (Debian 13): the old key names"
kea-dhcp6() { echo "2.7.9"; }
is "$(_keaAddlKeys)" "require-client-classes only-if-required" "Kea 2.7 (development series): the old key names, which it still reads"
kea-dhcp6() { echo "3.0.3"; }
is "$(_keaAddlKeys)" "evaluate-additional-classes only-in-additional-list" "Kea 3.0.3 (the ubuntu26 lab): the new key names"
unset -f kea-dhcp6
is "$(_keaAddlKeys)" "evaluate-additional-classes only-in-additional-list" "no kea-dhcp6: the new key names"
if command -v kea-dhcp6 >/dev/null 2>&1; then
    kea-dhcp6 -t "$WORK/both/kea6.conf" >/dev/null 2>&1 && ok "kea-dhcp6 -t accepts the both config" || bad "kea-dhcp6 -t rejects it"
else
    skip "kea-dhcp6 is not installed"
fi
# On ISC nothing is written (and the caller never reaches Kea).
DHCP_engine=isc; FOG_SCOPES6_USE=(stale); _filterScopes6 > "$WORK/isc6.out" 2>&1; DHCP_engine=dnsmasq
is "${#FOG_SCOPES6_USE[@]}" "0" "ISC: no scope is written"

echo "== IPv6 scopes: dnsmasq =="
db=$(cat "$WORK/direct6/dnsmasq6.conf")
has "$db" $'\ndhcp-range=set:fog-primary6,fd00:f06:0:1::100,fd00:f06:0:1::1ff,64,6h\n' "direct: the primary range is tagged"
has "$db" $'\ndhcp-option=tag:fog-primary6,option6:dns-server,[fd00:f06:0:1::53]\n' "direct: the primary DNS is tagged"
has "$db" $'\n# DHCPv6 scope 8 (2001:db8:20::/64), from the FOG web interface.\ndhcp-range=set:fog-scope6-8,2001:db8:20::100,2001:db8:20::200,64,6h\ndhcp-option=tag:fog-scope6-8,option6:dns-server,[fd00:f06:0:1::53]\n' "direct: the scope range, with the primary's lease and DNS"
has "$db" $'\ndhcp-option=tag:fog-scope6-8,tag:fog6-ipxe,option6:bootfile-url,tftp://[2001:db8:20::1]/default.ipxe\n' "direct: the boot file of the scope names the address of this server on that link"
has "$db" $'\ndhcp-option=tag:!fog-scope6-8,tag:fog6-ipxe,option6:bootfile-url,tftp://[fd00:f06:0:1::1]/default.ipxe\n' "direct: the global boot file lines leave the scope out"
has "$db" $'\ninterface=eth0\ninterface=eth0.20\nbind-interfaces\n' "direct: the interface line follows the primary's"
hasnt "$db" $'\ndhcp-option=option6:dns-server' "direct: no untagged DNS option is left"
hasnt "$db" "ra-param" "direct: no router advertisement settings without --dhcp6-ra"
DHCP6_ra=router
scen6 ra6 "$D6K"
DHCP6_ra=""
has "$(cat "$WORK/ra6/dnsmasq6.conf")" $'\nra-param=eth0.20,0,0\n' "direct, with --dhcp6-ra: this server is no default route on the scope"
rb=$(cat "$WORK/relay6/dnsmasq6.conf")
hasnt "$rb" "fog-scope6" "relay: dnsmasq writes no IPv6 relay scope"
hasnt "$rb" "fog-primary6" "relay: ...so the primary stays untagged"
has "$(cat "$WORK/relay6/dnsmasq6.out")" "IPv6 relay scope, which dnsmasq does not serve here; skipped" "relay: the warning prints, not in the file"
is "$(grep -v '^#' "$WORK/relay6/dnsmasq6.conf")" "$(grep -v '^#' "$WORK/none/dnsmasq6.conf")" "relay: the file is the file with no scope"
bb=$(cat "$WORK/both/dnsmasq6.conf")
is "$(grep -c '^interface=' <<<"$bb")" "2" "both: one interface line each (the direct one once)"
hasnt "$(cat "$WORK/both/dnsmasq6.conf")" "Warning" "a warning never lands in the dnsmasq file"
# A VLAN with an IPv4 and an IPv6 scope is one interface= line.
writesc "$DIRECT" "$D6K"
loadScopes "$sf" > /dev/null 2>&1
_filterScopes4 >/dev/null 2>&1; DHCP_engine=dnsmasq; DHCP6_range_start=fd00:f06:0:1::100; DHCP6_range_end=fd00:f06:0:1::1ff
_filterScopes6 >/dev/null 2>&1
is "$(_scopeIfacesBoth | tr '\n' ' ')" "eth0.20 " "a VLAN with both families is listed once"
is "$(_scopeIfaces | tr '\n' ' ')" "eth0.20 " "the v4 list is still the v4 interfaces"
FOG_SCOPES6_USE=(); FOG_SCOPES4_USE=(); DHCP6_range_start=""; DHCP6_range_end=""
if have_dnsmasq; then
    dnstest6() { sed "s|@OUT@|$WORK/$1|g" "$WORK/$1/$2" > "$WORK/$1/test-$2"; dnsmasq --test --conf-file="$WORK/$1/test-$2" 2>&1; }
    for n in none direct6 both; do
        res=$(dnstest6 "$n" dnsmasq6.conf) && ok "dnsmasq --test accepts the $n config" || bad "dnsmasq --test rejects the $n config: $res"
    done
else
    skip "dnsmasq is not installed"
fi

echo "== IPv6 scopes: reservations in a scope /64 (#2313) =="
RES6=("00:01:02:03:04 fd00:f06:0:1::50 hp" "00:01:02:03:05 2001:db8:50::77 hs" "00:01:02:03:06 2001:db8:20::88 -" "00:01:02:03:07 2001:db8:99::5 -" "00:01:02:03:08 2001:db8:50:: -")
writesc "$R6K" "$D6K"; loadScopes "$sf" > "$WORK/load.out" 2>&1
FOG_RES6=("${RES6[@]}")
gen6 "$WORK/res6"
rsub() {   # <file> <subnet>: the duids that Kea has in that subnet6
    python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1]))["Dhcp6"]["subnet6"]; print(",".join(r["duid"] for s in d if s["subnet"]==sys.argv[2] for r in s.get("reservations",[])))' "$1" "$2"
}
jsonok "$WORK/res6/kea6.conf" && ok "Kea with scope reservations: valid JSON" || bad "Kea with scope reservations: not valid JSON"
if command -v python3 >/dev/null 2>&1; then
    is "$(rsub "$WORK/res6/kea6.conf" fd00:f06:0:1::/64)" "00:01:02:03:04" "Kea: the primary subnet6 has only the row inside it"
    is "$(rsub "$WORK/res6/kea6.conf" 2001:db8:50::/64)" "00:01:02:03:05" "Kea: the relay scope subnet6 has its own row"
    is "$(rsub "$WORK/res6/kea6.conf" 2001:db8:20::/64)" "00:01:02:03:06" "Kea: the direct scope subnet6 has its own row"
fi
has "$(cat "$WORK/res6/kea6.out")" "reservation 2001:db8:99::5 is outside the DHCPv6 /64; skipped" "a row in no /64 is skipped with a warning"
has "$(cat "$WORK/res6/kea6.out")" "reservation 2001:db8:50:: is the network address of its scope; skipped" "the network address of a scope /64 is skipped with a warning"
hasnt "$(cat "$WORK/res6/kea6.conf")" "2001:db8:99::5" "...and is not in the file"
hasnt "$(cat "$WORK/res6/kea6.conf")" '"ip-addresses": [ "2001:db8:50::" ]' "...nor the network address"
has "$(cat "$WORK/res6/dnsmasq6.conf")" "dhcp-host=id:00:01:02:03:06,[2001:db8:20::88]" "dnsmasq: a row in the direct scope /64 is written"
FOG_RES6=(); unset FOG_RES6_USE
echo "== IPv6 scopes: no v6 scope leaves every file as the old one =="
base6_src=$(git -C "$REPO" show "${FOG_TEST_BASE6:-HEAD}:lib/common/functions.sh" 2>/dev/null)
if [[ -n $base6_src ]] && ! grep -q '^_filterScopes6()' <<<"$base6_src"; then
    printf '%s\n' "$base6_src" > "$WORK/old6-functions.sh"
    ( . "$WORK/old6-functions.sh" >/dev/null 2>&1; env_setup; writesc "$RELAY" "$DIRECT"; loadScopes "$sf" >/dev/null 2>&1; gen6 "$WORK/old6" )
    writesc "$RELAY" "$DIRECT"; loadScopes "$sf" >/dev/null 2>&1
    gen6 "$WORK/new6"
    for f in dnsmasq6.conf kea6.conf; do
        if [[ -s $WORK/old6/$f ]] && cmp -s "$WORK/old6/$f" "$WORK/new6/$f"; then
            ok "$f is byte for byte the old file ($(wc -c < "$WORK/new6/$f") bytes), with IPv4 scopes and no v6 scope"
        else
            bad "$f differs from the old file: $(diff "$WORK/old6/$f" "$WORK/new6/$f" 2>&1 | head -n 5)"
        fi
    done
else
    skip "the code at ${FOG_TEST_BASE6:-HEAD} already has _filterScopes6; set FOG_TEST_BASE6 to a commit before the IPv6 scopes to compare"
fi
env_setup

echo
echo "fogscopes: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
