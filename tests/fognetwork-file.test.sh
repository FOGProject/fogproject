#!/bin/bash
#
# The .fognetwork file: written by writeUpdateFile(), PARSED by
# loadNetworkSettings(), never sourced.
#
#   tests/fognetwork-file.test.sh
#
# #2267 phase 3a. The DHCP, DNS and RA settings left .fogsettings for
# /opt/fog/.fognetwork. Phase 3b lets an admin edit them in the web UI, so a
# root service will write web-originated values into that file. .fogsettings is
# SOURCED by bash and holds the DB and FTP passwords, so those values must never
# enter it, and the new file must be read as DATA: a malformed or hostile line
# may cost one skipped key and must run nothing.
#
# The loader and the writer are the REAL functions from lib/common/functions.sh,
# sourced here. FOG_FUNCS and FOG_INSTALLER point the test at other copies of
# the two files, which is how the mutation checks put a defect back without
# touching the real ones.
#
# No network, no root, no install. Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="${FOG_FUNCS:-$REPO/lib/common/functions.sh}"
INSTALLER="${FOG_INSTALLER:-$REPO/bin/installfog.sh}"
[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

WORK=$(mktemp -d) || exit 1
trap 'rm -rf "$WORK"' EXIT
error_log="$WORK/error.log"
: > "$error_log"
version="1.6.0-test"
fogprogramdir="$WORK/opt/fog"
mkdir -p "$fogprogramdir"
SENTINEL="$WORK/EXECUTED"
OUT="$WORK/loader.out"

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

KEYS="DHCP_enabled DHCP_engine DHCP_service_name DHCP_router DHCP_dns_server_ip
DHCP_range_start DHCP_range_end DHCP6_range_start DHCP6_range_end DHCP6_dns
DHCP_proxy DHCP_dnsmasq_dns DHCP_dnsmasq_domain DHCP6_stateless DHCP6_ra DHCP6_slaac DHCP6_boot_only
DHCP_lease_time DHCP_ntp_servers DHCP_domain_search"

echo "== the key list =="
is "$(_networkSettingKeys | tr ' ' '\n' | grep -c .)" "20" "_networkSettingKeys names 20 keys"
is "$(_networkSettingKeys | tr ' ' '\n' | sort | tr '\n' ' ')" \
   "$(echo $KEYS | tr ' ' '\n' | sort | tr '\n' ' ')" "and they are exactly the DHCP_/DHCP6_ keys of the old managed list"
for k in $KEYS; do
    _networkSettingType "$k" >/dev/null || bad "$k has no type"
done
_networkSettingType NET_interface >/dev/null && bad "NET_interface must not be a network setting" \
    || ok "NET_interface is not a network setting: .fogsettings owns it"

# --- fixtures ---------------------------------------------------------------
GOOD_VALUES=(
    "DHCP_enabled=yes" "DHCP_engine=dnsmasq" "DHCP_service_name=fog-dnsmasq.service"
    "DHCP_router=10.0.0.1" "DHCP_dns_server_ip=10.0.0.2,8.8.8.8"
    "DHCP_range_start=10.0.0.100" "DHCP_range_end=10.0.0.200"
    "DHCP6_range_start=fd00::100" "DHCP6_range_end=fd00::1ff"
    "DHCP6_dns=fd00::53,fd00::54" "DHCP_proxy=no" "DHCP_dnsmasq_dns=yes"
    "DHCP_dnsmasq_domain=fogmobile.test" "DHCP6_stateless=yes" "DHCP6_ra=prefix"
    "DHCP6_slaac=yes" "DHCP6_boot_only=yes"
    "DHCP_lease_time=3600" "DHCP_ntp_servers=10.0.0.3,10.0.0.4"
    "DHCP_domain_search=fogmobile.test,example.org"
)
valof() { printf '%s' "${!1}"; }   # the value of the variable NAMED by $1
clearNetVars() { local k; for k in $KEYS; do printf -v "$k" '%s' ""; done; }
goodFile() {   # goodFile PATH: a well formed file holding GOOD_VALUES
    {
        echo "## a comment, then a blank line"
        echo
        local kv
        for kv in "${GOOD_VALUES[@]}"; do printf "%s='%s'\n" "${kv%%=*}" "${kv#*=}"; done
    } > "$1"
}

echo "== a good file loads every key =="
F="$WORK/good.fognetwork"
goodFile "$F"
clearNetVars
NET_interface="eth0"; NET_fog_server_ip="10.0.0.5"; NET_subnet_mask="255.255.255.0"
printf "NET_interface='eth9'\nNET_fog_server_ip='10.9.9.9'\nNET_subnet_mask='255.0.0.0'\n" >> "$F"
loadNetworkSettings "$F" > "$OUT"
for kv in "${GOOD_VALUES[@]}"; do
    is "$(valof "${kv%%=*}")" "${kv#*=}" "${kv%%=*} loaded"
done
is "$(cat "$OUT")" "" "a good file prints no warning"
is "$NET_interface" "eth0" "the NET_interface copy is ignored on read"
is "$NET_fog_server_ip" "10.0.0.5" "the NET_fog_server_ip copy is ignored on read"
is "$NET_subnet_mask" "255.255.255.0" "the NET_subnet_mask copy is ignored on read"

echo "== a missing file changes nothing =="
DHCP_router="10.1.1.1"
loadNetworkSettings "$WORK/absent" > "$OUT"; rc=$?
is "$rc" "0" "a missing file returns 0"
is "$DHCP_router" "10.1.1.1" "and leaves the value alone"

echo "== injection: nothing executes, the variable keeps its value, a warning names the key =="
# $1 label, $2 the raw file content, $3 the variable that must survive, $4 the
# value it holds before the load. $5 is a string that must NOT appear in the
# warning (the value is never echoed).
inject() {
    local label="$1" content="$2" var="$3" before="$4" leak="$5"
    rm -f "$SENTINEL"
    printf -v "$var" '%s' "$before"
    printf '%s\n' "$content" > "$WORK/hostile.fognetwork"
    loadNetworkSettings "$WORK/hostile.fognetwork" > "$OUT" 2>&1
    [[ ! -e $SENTINEL ]] && ok "$label: nothing ran" || bad "$label: the sentinel file exists, so a line ran"
    is "${!var}" "$before" "$label: $var kept its value"
    grep -q "Warning" "$OUT" && ok "$label: a warning was printed" || bad "$label: no warning was printed"
    if [[ -n $leak ]]; then
        # The warning names the file, and mktemp's random $WORK can itself
        # contain a short value such as 6h. Drop the path before the search,
        # as literal text: a regex (sed) errors on a | or [ in TMPDIR, prints
        # nothing, and every leak check would then pass.
        local out
        out=$(<"$OUT")
        [[ ${out//"$WORK"/} == *"$leak"* ]] && bad "$label: the warning echoed the value" || ok "$label: the warning does not echo the value"
    fi
}
inject "command substitution in quotes" "DHCP_router='\$(touch $SENTINEL)'" DHCP_router 10.9.9.9 "touch"
inject "unquoted command substitution" "DHCP_router=\$(touch $SENTINEL)" DHCP_router 10.9.9.9 "touch"
inject "command after the closing quote" "DHCP_router='1.2.3.4'; touch $SENTINEL" DHCP_router 10.9.9.9 "touch"
inject "backtick" "DHCP_router='\`touch $SENTINEL\`'" DHCP_router 10.9.9.9 "touch"
inject "embedded quote break" "DHCP_router='1.2.3.4'\\'';touch $SENTINEL;'\\'''" DHCP_router 10.9.9.9 "touch"
inject "line break inside the quotes" "DHCP_dnsmasq_domain='a.b
dhcp-script=/bin/sh'" DHCP_dnsmasq_domain keep.example "dhcp-script"
oldpath="$PATH"
inject "unknown key PATH" "PATH='/tmp'" DHCP_router 10.9.9.9 ""
is "$PATH" "$oldpath" "unknown key PATH: PATH kept its value"
grep -q "PATH" "$OUT" && ok "unknown key PATH: the warning names the key" || bad "unknown key PATH: the warning does not name the key"
inject "an invalid IP" "DHCP_range_start='999.1.1.1'" DHCP_range_start 10.0.0.100 "999.1.1.1"
inject "a word for an IP" "DHCP_range_end='not-an-ip'" DHCP_range_end 10.0.0.200 "not-an-ip"
inject "an engine outside the list" "DHCP_engine='evil'" DHCP_engine kea "evil"
inject "an IPv4 where IPv6 belongs" "DHCP6_range_start='1.2.3.4'" DHCP6_range_start fd00::100 "1.2.3.4"
inject "an empty entry in the DNS list" "DHCP6_dns='fd00::1,,fd00::2'" DHCP6_dns fd00::53 "fd00::1,,fd00::2"
inject "a bad router advertisement mode" "DHCP6_ra='bogus'" DHCP6_ra prefix "bogus"
inject "an uppercase domain" "DHCP_dnsmasq_domain='Fog.Test'" DHCP_dnsmasq_domain keep.example "Fog.Test"
inject "a domain label over 63 characters" "DHCP_dnsmasq_domain='$(printf 'a%.0s' {1..64}).test'" DHCP_dnsmasq_domain keep.example "aaaaaaaa"
inject "a service name with a semicolon" "DHCP_service_name='x;touch $SENTINEL'" DHCP_service_name isc-dhcp-server "touch"
inject "a service name starting with a dash" "DHCP_service_name='-x'" DHCP_service_name isc-dhcp-server "-x"
inject "a service name that is an option" "DHCP_service_name='--now'" DHCP_service_name isc-dhcp-server "--now"
inject "a 65-character service name" "DHCP_service_name='$(printf 'a%.0s' {1..65})'" DHCP_service_name isc-dhcp-server "aaaaaaaa"
# A line that is not KEY='value' names its key, and never its value.
inject "an unquoted line names the key" "DHCP_router=SECRETVALUE" DHCP_router 10.9.9.9 "SECRETVALUE"
grep -q "DHCP_router" "$OUT" && ok "the format warning names the key" || bad "the format warning does not name the key"
inject "a boolean that is neither yes nor no" "DHCP_enabled='maybe'" DHCP_enabled yes "maybe"
inject "a boot-only flag that is neither yes nor no" "DHCP6_boot_only='maybe'" DHCP6_boot_only yes "maybe"
inject "a placeholder with shell syntax" "DHCP_router='# \$(touch $SENTINEL)'" DHCP_router 10.9.9.9 "touch"
# One bad line does not stop the good ones after it.
printf '%s\n' "DHCP_router='\$(touch $SENTINEL)'" "DHCP_range_start='10.0.0.77'" > "$WORK/mixed.fognetwork"
DHCP_router="10.9.9.9"; DHCP_range_start=""
loadNetworkSettings "$WORK/mixed.fognetwork" > "$OUT" 2>&1
is "$DHCP_range_start" "10.0.0.77" "a good line after a bad one still loads"
is "$DHCP_router" "10.9.9.9" "and the bad one is still skipped"

echo "== values that are legal =="
printf '%s\n' "DHCP_router='#   No router address added'" "DHCP_dns_server_ip=''" "DHCP6_ra=''" "DHCP_dnsmasq_domain='a-b.c1.test'" > "$WORK/legal.fognetwork"
DHCP_router="x"; DHCP_dns_server_ip="x"; DHCP6_ra="x"; DHCP_dnsmasq_domain="x"
loadNetworkSettings "$WORK/legal.fognetwork" > "$OUT" 2>&1
is "$DHCP_router" "#   No router address added" "the declined-router placeholder loads, so an upgrade does not ask again"
is "$DHCP_dns_server_ip" "" "an empty value loads"
is "$DHCP6_ra" "" "an empty DHCP6_ra loads"
is "$DHCP_dnsmasq_domain" "a-b.c1.test" "a domain with a hyphen and a digit loads"
is "$(cat "$OUT")" "" "and none of them warned"

echo "== the DNS list, the lease time, the NTP servers and the search list (#2267 phase 4a) =="
# The loader skips a bad value, keeps the old one and warns without the value.
inject "a fifth DNS server" "DHCP_dns_server_ip='1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4,1.1.1.5'" DHCP_dns_server_ip 10.0.0.2 "1.1.1.5"
inject "a repeated DNS server" "DHCP_dns_server_ip='8.8.8.8,8.8.8.8'" DHCP_dns_server_ip 10.0.0.2 "8.8.8.8,8"
inject "the placeholder with an address" "DHCP_dns_server_ip='#   No dns added,8.8.8.8'" DHCP_dns_server_ip 10.0.0.2 "No dns"
inject "a DNS list with a trailing comma" "DHCP_dns_server_ip='8.8.8.8,'" DHCP_dns_server_ip 10.0.0.2 "8.8.8.8,"
inject "a lease time of 299" "DHCP_lease_time='299'" DHCP_lease_time 3600 "299"
inject "a lease time of 2592001" "DHCP_lease_time='2592001'" DHCP_lease_time 3600 "2592001"
inject "a lease time with a leading zero" "DHCP_lease_time='0300'" DHCP_lease_time 3600 "0300"
inject "a lease time with a sign" "DHCP_lease_time='+300'" DHCP_lease_time 3600 "+300"
inject "a lease time with a unit" "DHCP_lease_time='6h'" DHCP_lease_time 3600 "6h"
inject "five NTP servers" "DHCP_ntp_servers='10.0.0.1,10.0.0.2,10.0.0.3,10.0.0.4,10.0.0.5'" DHCP_ntp_servers 10.0.0.3 "10.0.0.5"
inject "a repeated NTP server" "DHCP_ntp_servers='10.0.0.1,10.0.0.1'" DHCP_ntp_servers 10.0.0.3 "10.0.0.1,10"
inject "an NTP host name" "DHCP_ntp_servers='pool.ntp.org'" DHCP_ntp_servers 10.0.0.3 "pool.ntp"
inject "an NTP list with an empty entry" "DHCP_ntp_servers='10.0.0.1,,10.0.0.2'" DHCP_ntp_servers 10.0.0.3 "10.0.0.1,,"
inject "seven search domains" "DHCP_domain_search='a.test,b.test,c.test,d.test,e.test,f.test,g.test'" DHCP_domain_search keep.example "g.test"
inject "a repeated search domain" "DHCP_domain_search='a.test,b.test,a.test'" DHCP_domain_search keep.example "b.test,a"
inject "an uppercase search domain" "DHCP_domain_search='Fog.Test'" DHCP_domain_search keep.example "Fog.Test"
inject "a search list with a trailing comma" "DHCP_domain_search='a.test,'" DHCP_domain_search keep.example "a.test,"
inject "a search domain with a bad label" "DHCP_domain_search='a.test,-b.test'" DHCP_domain_search keep.example "-b.test"
inject "a search domain with shell syntax" "DHCP_domain_search='\$(touch $SENTINEL)'" DHCP_domain_search keep.example "touch"
# valid <key> <value> <yes|no>: the type check alone, at the boundaries.
valid() {
    local want="$3" got=no
    _networkValueValid "$1" "$2" && got=yes
    is "$got" "$want" "$1='$2' is $([[ $want == yes ]] && echo accepted || echo refused)"
}
for v in "" 300 301 3600 86400 2592000; do valid DHCP_lease_time "$v" yes; done
for v in 0 1 299 2592001 9999999 0300 +300 -300 3e2 3.5 " 300" "300 " 6h; do valid DHCP_lease_time "$v" no; done
for v in "" 1.1.1.1 1.1.1.1,8.8.8.8 1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4; do valid DHCP_ntp_servers "$v" yes; done
for v in 1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4,1.1.1.5 1.1.1.1,1.1.1.1 ,1.1.1.1 1.1.1.1, 1.1.1.1,,1.1.1.2 fd00::1 a.test 1.1.1.256 "1.1.1.1, 1.1.1.2"; do valid DHCP_ntp_servers "$v" no; done
for v in "" "#   No dns added" "# No dns" "#" 10.0.0.2 10.0.0.2,8.8.8.8 1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4; do valid DHCP_dns_server_ip "$v" yes; done
for v in "#   No dns added,8.8.8.8" "10.0.0.2,#" 1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4,1.1.1.5 8.8.8.8,8.8.8.8 8.8.8.8, ,8.8.8.8; do valid DHCP_dns_server_ip "$v" no; done
# A newline hides the rest of the list from `read`, so the list checks refuse it.
_ip4ListValid $'1.1.1.1\nX' && bad "_ip4ListValid accepted a list with a newline" || ok "_ip4ListValid refuses 1.1.1.1<newline>X"
_domainListValid $'a.test\nb' && bad "_domainListValid accepted a list with a newline" || ok "_domainListValid refuses a.test<newline>b"
valid DHCP_router "#   No router address added" yes
valid DHCP_router "10.0.0.1,10.0.0.2" no
for v in "" a.test a.test,b.test a.test,b.test,c.test,d.test,e.test,f.test; do valid DHCP_domain_search "$v" yes; done
for v in a.test,b.test,c.test,d.test,e.test,f.test,g.test a.test,a.test A.test a.test, ,a.test a.test,,b.test a.test,-b.test a.test,b_c.test "a.test, b.test"; do valid DHCP_domain_search "$v" no; done
# A good value for each new key loads, and a bad one printed no value.
printf '%s\n' "DHCP_lease_time='300'" "DHCP_ntp_servers='10.0.0.3'" "DHCP_domain_search='a.test,b.test'" "DHCP_dns_server_ip='#   No dns added'" > "$WORK/lists.fognetwork"
DHCP_lease_time=""; DHCP_ntp_servers=""; DHCP_domain_search=""; DHCP_dns_server_ip="x"
loadNetworkSettings "$WORK/lists.fognetwork" > "$OUT" 2>&1
is "$DHCP_lease_time|$DHCP_ntp_servers|$DHCP_domain_search" "300|10.0.0.3|a.test,b.test" "the loader accepts the lease time, NTP list and search list"
is "$DHCP_dns_server_ip" "#   No dns added" "the loader still accepts the DNS placeholder"
is "$(cat "$OUT")" "" "and none of them warned"

echo "== the loader never sources or evaluates =="
body=$(sed -n '/^loadNetworkSettings() {/,/^}$/p' "$FUNCS")
[[ -n $body ]] || bad "could not extract loadNetworkSettings"
# shellcheck disable=SC2016
if grep -vE '^\s*#' <<< "$body" | grep -qE '(^|[;&|(` ])(eval|source)([ ;]|$)|^\s*\. '; then
    bad "loadNetworkSettings contains eval, source or a dot command"
else
    ok "loadNetworkSettings contains no eval, source or dot command"
fi

echo "== a round trip: write the file, load it, get the same values =="
rm -f "$fogprogramdir/.fogsettings" "$fogprogramdir/.fognetwork" "$fogprogramdir/.fognetwork.pub"
NET_interface="eth0"; NET_fog_server_ip="10.0.0.5"; NET_subnet_mask="255.255.255.0"; NET_hostname="fog.example.org"
DB_password="dbsecret"; SVC_password="svcsecret"
for kv in "${GOOD_VALUES[@]}"; do printf -v "${kv%%=*}" '%s' "${kv#*=}"; done
PKI_san_dns_names="fog-alias.example.org docs.example.org"
PKI_san_ip_addresses="10.0.0.5 2001:db8::5"
# --extra-server-ip values: 198.51.100.7 and 203.0.113.9 are plain valid
# addresses, 999.1.1.1 fails validip and is dropped, 010.000.0.1 and 010.008.0.1
# carry leading zeros (08 is bad octal to bash) and are written 10.0.0.1 and
# 10.8.0.1.
PKI_extra_ip_addresses="198.51.100.7 999.1.1.1 203.0.113.9 010.000.0.1 010.008.0.1"
PKI_web_vhost_cert="/etc/fog/pki/web/leaf/.webLeaf.pem"; PKI_web_vhost_key="/etc/fog/pki/web/leaf/.webLeaf.key"
writeUpdateFile >/dev/null 2>&1
NETF="$fogprogramdir/.fognetwork"
[[ -f $NETF ]] && ok "writeUpdateFile wrote .fognetwork" || bad "writeUpdateFile wrote no .fognetwork"
is "$(stat -c %a "$NETF" 2>/dev/null)" "644" ".fognetwork is mode 0644"
is "$(grep -cE "^[A-Za-z0-9_]+='" "$NETF")" "33" ".fognetwork holds 20 settings and the thirteen copies"
grep -q "^NET_extra_server_ips='198.51.100.7 203.0.113.9 10.0.0.1 10.8.0.1'$" "$NETF" && ok "the NET_extra_server_ips copy keeps the valid --extra-server-ip addresses only, leading zeros stripped (010.000.0.1 is 10.0.0.1, 010.008.0.1 is 10.8.0.1)" || bad "the NET_extra_server_ips copy is missing or wrong"
grep -q "^NET_hostname='fog.example.org'$" "$NETF" && ok "the NET_hostname copy is there" || bad "the NET_hostname copy is missing"
grep -q "^PKI_san_dns_names='fog-alias.example.org docs.example.org'$" "$NETF" && ok "the PKI_san_dns_names copy is there" || bad "the PKI_san_dns_names copy is missing"
grep -q "^PKI_san_ip_addresses='10.0.0.5 2001:db8::5'$" "$NETF" && ok "the PKI_san_ip_addresses copy is there, IPv6 included" || bad "the PKI_san_ip_addresses copy is missing"
grep -qE "^PKI_web_vhost_(cert|key)=|\.(key|pem)'" "$NETF" && bad ".fognetwork names a certificate or key path" || ok ".fognetwork names no certificate or key path"
grep -q "^NET_interface='eth0'$" "$NETF" && ok "the NET_interface copy is there" || bad "the NET_interface copy is missing"
grep -q "^NET_fog_server_ip='10.0.0.5'$" "$NETF" && ok "the NET_fog_server_ip copy is there" || bad "the NET_fog_server_ip copy is missing"
grep -q "^NET_subnet_mask='255.255.255.0'$" "$NETF" && ok "the NET_subnet_mask copy is there" || bad "the NET_subnet_mask copy is missing"
grep -qi "never sourced\|parsed as data" "$NETF" && ok "the header says the file is parsed, not sourced" || bad "the header does not say so"
grep -q "pass\|PASS" <(grep -v '^##' "$NETF") && bad ".fognetwork carries a password" || ok ".fognetwork carries no password"
clearNetVars
NET_interface="eth0"
PKI_san_dns_names="kept"; PKI_san_ip_addresses="kept"; NET_hostname="kept"
loadNetworkSettings "$NETF" > "$OUT" 2>&1
for kv in "${GOOD_VALUES[@]}"; do
    is "$(valof "${kv%%=*}")" "${kv#*=}" "round trip: ${kv%%=*}"
done
is "$(cat "$OUT")" "" "the round trip printed no warning"
is "$PKI_san_dns_names$PKI_san_ip_addresses$NET_hostname" "keptkeptkept" "the DNS names copies are ignored on read"

echo "== the resolved boot file names (#2267) =="
# The names the web cannot compute: the REAL _biosBootFile and _uefiBootFile
# run inside the REAL writeUpdateFile. _sbChainStaged and _sbChainReachesBoot
# are stubbed, as the other tests do, because they read the staging tree and
# the HTTPS state.
bootCase() {   # bootCase LABEL DELAY STEM STAGED(0|1) REACHES(0|1) BIOS UEFI32 UEFI64 ARM64
    local label="$1"
    BOOT_dhcp_delay_seconds="$2"; BOOT_uefi_bootfile="$3"
    if [[ $4 -eq 1 ]]; then _sbChainStaged() { return 0; }; else _sbChainStaged() { return 1; }; fi
    if [[ $5 -eq 1 ]]; then _sbChainReachesBoot() { return 0; }; else _sbChainReachesBoot() { return 1; }; fi
    rm -f "$NETF"
    writeUpdateFile >/dev/null 2>&1
    is "$(grep -E "^NET_boot_(bios|uefi32|uefi64|arm64)=" "$NETF" | tr '\n' ' ')" \
       "NET_boot_bios='$6' NET_boot_uefi32='$7' NET_boot_uefi64='$8' NET_boot_arm64='$9' " "$label"
}
bootCase "no delay, snponly, no shim" 0 snponly 0 1 \
    "undionly.kkpxe" "i386-efi/snponly.efi" "snponly.efi" "arm64-efi/snponly.efi"
bootCase "a delay moves only the BIOS name" 7 snponly 0 1 \
    "10secdelay/undionly.kkpxe" "i386-efi/snponly.efi" "snponly.efi" "arm64-efi/snponly.efi"
bootCase "stem ipxe, no shim" 0 ipxe 0 1 \
    "undionly.kkpxe" "i386-efi/ipxe.efi" "ipxe.efi" "arm64-efi/ipxe.efi"
bootCase "the shim is staged and reaches boot.php" 0 snponly 1 1 \
    "undionly.kkpxe" "i386-efi/snponly.efi" "secureboot/snponly-shimx64.efi" "secureboot/arm64-efi/snponly-shimaa64.efi"
bootCase "the shim is staged but cannot reach boot.php (private-CA HTTPS)" 0 ipxe 1 0 \
    "undionly.kkpxe" "i386-efi/ipxe.efi" "ipxe.efi" "arm64-efi/ipxe.efi"
# Written with DHCP off too: an external DHCP server is told these names.
DHCP_enabled="no"
bootCase "written when FOG does not manage DHCP" 0 snponly 0 1 \
    "undionly.kkpxe" "i386-efi/snponly.efi" "snponly.efi" "arm64-efi/snponly.efi"
DHCP_enabled="yes"
# A name that fails the path rule is written empty, never as given.
_biosBootFile() { echo "../../etc/passwd"; }
rm -f "$NETF"; writeUpdateFile >/dev/null 2>&1
grep -q "^NET_boot_bios=''$" "$NETF" && ok "a bad name is written empty" || bad "a bad name was written as given"
unset -f _biosBootFile _sbChainStaged _sbChainReachesBoot
. "$FUNCS" >/dev/null 2>&1
BOOT_dhcp_delay_seconds=""; BOOT_uefi_bootfile=""
# The loader ignores the copies: .fogsettings stays their only source.
printf '%s\n' "NET_boot_bios='evil.kkpxe'" > "$WORK/bootcopy.fognetwork"
NET_boot_bios="kept"
loadNetworkSettings "$WORK/bootcopy.fognetwork" > "$OUT" 2>&1
is "$NET_boot_bios|$(cat "$OUT")" "kept|" "the loader ignores the NET_boot_ copies, with no warning"

echo "== the moved keys leave .fogsettings =="
is "$(grep -cE '^DHCP6?_' "$fogprogramdir/.fogsettings")" "0" "no DHCP_ or DHCP6_ line in a freshly written .fogsettings"
grep -q "^NET_interface='eth0'$" "$fogprogramdir/.fogsettings" && ok "NET_interface stays in .fogsettings" || bad "NET_interface left .fogsettings"
grep -q "^DB_password='dbsecret'$" "$fogprogramdir/.fogsettings" && ok "the passwords stay in .fogsettings" || bad "a password left .fogsettings"

echo "== migration: values in .fogsettings, no .fognetwork yet =="
rm -f "$fogprogramdir/.fogsettings" "$fogprogramdir/.fognetwork"
echo stale > "$fogprogramdir/.fognetwork.pub"
cat > "$fogprogramdir/.fogsettings" <<'EOF'
## Start of FOG Settings
## Created by the FOG Installer
## Version: 1.6.0
NET_interface='eth0'
NET_fog_server_ip='10.0.0.5'
DHCP_enabled='yes'
DHCP_engine='kea'
DHCP_service_name='kea-dhcp4'
DHCP_router='10.0.0.1'
DHCP_dns_server_ip='10.0.0.2'
DHCP_range_start='10.0.0.100'
DHCP_range_end='10.0.0.200'
DHCP6_range_start='fd00::100'
DHCP6_range_end='fd00::1ff'
DHCP6_dns='fd00::53'
DHCP_proxy=''
DHCP_dnsmasq_dns=''
DHCP_dnsmasq_domain=''
DHCP6_stateless=''
DHCP6_ra=''
DHCP6_slaac=''
DHCP6_boot_only=''
DB_password='dbsecret'
## End of FOG Settings
## my own note, keep it
myHandSetKey='keepme'
EOF
clearNetVars
resolvedfogprogramdir="$fogprogramdir"
. "$fogprogramdir/.fogsettings"
fogprogramdir="$resolvedfogprogramdir"
loadNetworkSettings "$fogprogramdir/.fognetwork" > "$OUT" 2>&1
is "$DHCP_engine" "kea" "no .fognetwork: the value comes from .fogsettings as before"
writeUpdateFile >/dev/null 2>&1
is "$(grep -cE '^DHCP6?_' "$fogprogramdir/.fogsettings")" "0" "after the write, .fogsettings holds no DHCP key"
grep -q "^myHandSetKey='keepme'$" "$fogprogramdir/.fogsettings" && ok "an unmanaged line in .fogsettings survives" || bad "an unmanaged line was lost"
grep -q "^DB_password='dbsecret'$" "$fogprogramdir/.fogsettings" && ok "the password survives" || bad "the password was lost"
grep -q "^DHCP_engine='kea'$" "$fogprogramdir/.fognetwork" && ok ".fognetwork now holds DHCP_engine" || bad ".fognetwork lacks DHCP_engine"
grep -q "^DHCP6_range_start='fd00::100'$" "$fogprogramdir/.fognetwork" && ok ".fognetwork now holds the DHCPv6 pool" || bad ".fognetwork lacks the DHCPv6 pool"
[[ ! -e $fogprogramdir/.fognetwork.pub ]] && ok "the stale .fognetwork.pub was removed" || bad "the stale .fognetwork.pub is still there"
# The next run: .fogsettings no longer has the keys, .fognetwork supplies them.
clearNetVars
. "$fogprogramdir/.fogsettings"
fogprogramdir="$resolvedfogprogramdir"
loadNetworkSettings "$fogprogramdir/.fognetwork" > "$OUT" 2>&1
is "$DHCP_router" "10.0.0.1" "the next run reads DHCP_router from .fognetwork"
is "$DHCP_range_end" "10.0.0.200" "and DHCP_range_end"
# A value an admin put in .fognetwork wins over an old .fogsettings value.
printf '%s\n' "DHCP_engine='isc'" > "$WORK/override.fognetwork"
DHCP_engine="kea"
loadNetworkSettings "$WORK/override.fognetwork" > "$OUT" 2>&1
is "$DHCP_engine" "isc" ".fognetwork is read after .fogsettings and wins"

echo "== a failed .fognetwork write keeps the keys in .fogsettings =="
cat > "$fogprogramdir/.fogsettings" <<'EOF'
## Start of FOG Settings
## Version: 1.6.0
NET_interface='eth0'
DHCP_engine='kea'
## End of FOG Settings
EOF
mkdir -p "$fogprogramdir/.fognetwork.tmp"   # the write cannot create the temp file
# An older .fognetwork from an earlier good run. It must not outlive the
# failed write, or the next run would load its old pool over this run's.
printf '%s\n' "DHCP_range_start='10.0.0.100'" > "$fogprogramdir/.fognetwork"
DHCP_engine="kea"
# This run's -s flag, applied by the REAL installer line.
DHCP_range_start=""; sDHCP_range_start="10.0.0.50"
eval "$(grep -E '^\[\[ -n \$\{sDHCP_range_start\} \]\] && DHCP_range_start=' "$INSTALLER" | head -1)"
writeUpdateFile > "$OUT" 2>&1
grep -q "^DHCP_engine='kea'$" "$fogprogramdir/.fogsettings" && ok "DHCP_engine stays in .fogsettings when .fognetwork cannot be written" || bad "DHCP_engine was stripped though .fognetwork was not written"
grep -q "^DHCP_range_start='10.0.0.50'$" "$fogprogramdir/.fogsettings" && ok "upgrade: this run's -s value is in .fogsettings" || bad "upgrade: the -s value was lost"
grep -q "Warning: could not write" "$OUT" && ok "upgrade: a console warning names the failed write" || bad "upgrade: no console warning"
grep -q "Warning: could not write" "$error_log" && ok "upgrade: the warning is in the error log" || bad "upgrade: no warning in the error log"
[[ ! -e $fogprogramdir/.fognetwork ]] && ok "upgrade: the older .fognetwork is removed, so it cannot override .fogsettings" || bad "upgrade: the older .fognetwork survived the failed write"
# Fresh install: no .fogsettings, so emitFogSettings writes the file.
rm -f "$fogprogramdir/.fogsettings" "$fogprogramdir/.fognetwork"
writeUpdateFile > "$OUT" 2>&1
grep -q "^DHCP_range_start='10.0.0.50'$" "$fogprogramdir/.fogsettings" && ok "fresh install: this run's -s value is in .fogsettings" || bad "fresh install: the -s value was lost"
grep -q "Warning: could not write" "$OUT" && ok "fresh install: a console warning names the failed write" || bad "fresh install: no console warning"
rmdir "$fogprogramdir/.fognetwork.tmp"
# And a good write puts nothing back into .fogsettings.
writeUpdateFile >/dev/null 2>&1
is "$(grep -cE '^DHCP6?_' "$fogprogramdir/.fogsettings")" "0" "a good write keeps the keys out of .fogsettings"

echo "== precedence in bin/installfog.sh: file, then flags =="
loadLine=$(grep -n 'loadNetworkSettings "\$fogprogramdir/.fognetwork"' "$INSTALLER" | head -1 | cut -d: -f1)
flagLine=$(grep -n '^\[\[ -n \${sDHCP_range_start} \]\] && DHCP_range_start=' "$INSTALLER" | head -1 | cut -d: -f1)
[[ -n $loadLine && -n $flagLine && $loadLine -lt $flagLine ]] \
    && ok "the .fognetwork load (line $loadLine) comes before the flag overrides (line $flagLine)" \
    || bad "the .fognetwork load is not before the flag overrides (load '$loadLine', flag '$flagLine')"
srcLine=$(grep -n '^            \. "\$fogpriorconfig"' "$INSTALLER" | head -1 | cut -d: -f1)
[[ -n $srcLine && $srcLine -lt $loadLine ]] \
    && ok "and .fogsettings is sourced (line $srcLine) before .fognetwork" \
    || bad ".fogsettings is not sourced before the .fognetwork load"
# Behavior: the REAL flag line, run after a load, beats the file.
flagStmt=$(sed -n "${flagLine}p" "$INSTALLER")
printf '%s\n' "DHCP_range_start='10.0.0.100'" > "$WORK/flag.fognetwork"
DHCP_range_start=""
loadNetworkSettings "$WORK/flag.fognetwork" > "$OUT" 2>&1
sDHCP_range_start="10.0.0.50"
eval "$flagStmt"
is "$DHCP_range_start" "10.0.0.50" "an explicit -s flag beats the .fognetwork value"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
