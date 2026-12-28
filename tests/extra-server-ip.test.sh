#!/bin/bash
#
# Guards GH-2598: --extra-server-ip adds an IPv4 address to the web certificate.
#
#   tests/extra-server-ip.test.sh
#
# The option is the IP twin of --extra-server-name. A server with a second NIC
# serves the web UI on that NIC's address, and the certificate must name it.
# The set lives in its own key, PKI_extra_ip_addresses, and
# _applyExtraServerIps merges it into PKI_san_ip_addresses. What is pinned:
#
#   - getopt takes the option and its value; the handler (the real arm of
#     bin/installfog.sh) takes IPv4 only and refuses anything else, exit 9
#   - the flag given on a run REPLACES the set; no flag keeps the persisted set
#   - the address lands AFTER the primary, never first, never twice, and
#     NET_fog_server_ip does not change; with no extras the list is unchanged
#   - the real writeUpdateFile persists the key, and a later run that reads
#     .fogsettings and gets no flag keeps the extras
#   - a --server-ip move (checkServerAddress rebuilds the list from the NIC)
#     keeps an extra that no NIC holds
#   - _writePkiNameConfs writes an IP.N line for the address
#   - against a REAL throwaway PKI (the installer's own createWebIntermediateCA):
#     the .webLeaf.sans stamp changes so the leaf is signed again and names the
#     address; an address the Web CA does not permit stops the run, before any
#     change, with the --reissue-web-ca hint; a fresh install passes
#
# FOG_FUNCS and FOG_INSTALLER point at other copies, to red-proof a fix.
# Needs openssl. No network, no root, no install.
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="${FOG_FUNCS:-$REPO/lib/common/functions.sh}"
INSTALLER="${FOG_INSTALLER:-$REPO/bin/installfog.sh}"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
[[ -f $INSTALLER ]] || { echo "ERROR: $INSTALLER not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()    { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ $1 == *"$2"* ]] && ok "$3" || bad "$3 (not found: '$2' in '$1')"; }
hasnt() { [[ $1 != *"$2"* ]] && ok "$3" || bad "$3 (unexpectedly present: '$2')"; }

error_log="$WORK/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }

echo "== option parsing =="
longopts=$(sed -n 's/^longopts="\(.*\)"$/\1/p' "$INSTALLER")
[[ -n $longopts ]] || { echo "ERROR: could not read the installer's long options" >&2; exit 1; }
parsed=$(getopt -o "" -l "$longopts" -n test -- --extra-server-ip 192.168.1.20 --extra-server-ip 192.168.2.5 2>&1)
is "$parsed" " --extra-server-ip '192.168.1.20' --extra-server-ip '192.168.2.5' --" "getopt accepts the repeatable option with its value"
arm=$(sed -n '/^        --extra-server-ip)$/,/^            ;;$/p' "$INSTALLER")
[[ -n $arm ]] || { echo "ERROR: could not extract the --extra-server-ip arm" >&2; exit 1; }
parseip() {
    ( sextraServerIps=()
      eval "case \$1 in
$arm
esac"
      echo "ips=${sextraServerIps[*]}" ) 2>&1
}
msg="Error: --extra-server-ip requires a valid IPv4 address"
is "$(parseip --extra-server-ip 192.168.1.20 x)" "ips=192.168.1.20" "an IPv4 address is collected"
is "$(parseip --extra-server-ip fd00::5 x)" "$msg" "an IPv6 address is refused"
is "$(parseip --extra-server-ip not-an-ip x)" "$msg" "a non-IP is refused"
is "$(parseip --extra-server-ip 999.1.1.1 x)" "$msg" "an out-of-range IPv4 is refused"
is "$(parseip --extra-server-ip "" x)" "$msg" "an empty value is refused"
exitof() {
    bash -c 'sextraServerIps=(); set -- --extra-server-ip "$1" x; '"$(declare -f validip)"'; case $1 in '"$arm"' esac' _ "$1" >/dev/null 2>&1
    echo $?
}
is "$(exitof nope)" "9" "a non-IP exits 9"
is "$(exitof fd00::5)" "9" "an IPv6 value exits 9"

# The line that turns the flag into the persisted key, read from the installer.
apply=$(grep -E '^\[\[ \$\{#sextraServerIps\[@\]\} -gt 0 \]\]' "$INSTALLER")
[[ -n $apply ]] || { echo "ERROR: could not find the PKI_extra_ip_addresses assignment" >&2; exit 1; }
sextraServerIps=(192.168.1.20 192.168.2.5); PKI_extra_ip_addresses="10.9.9.9"
eval "$apply"
is "$PKI_extra_ip_addresses" "192.168.1.20 192.168.2.5" "the flag given on a run replaces the persisted set"
sextraServerIps=(); PKI_extra_ip_addresses="10.9.9.9"
eval "$apply"
is "$PKI_extra_ip_addresses" "10.9.9.9" "no flag keeps the persisted set"

# The installer must call the merge, and after checkServerAddress, which can
# rebuild the list. Without the call the option parses and does nothing.
calls=$(grep -nE '^(checkServerAddress|_applyExtraServerIps)$' "$INSTALLER" | cut -d: -f2 | tr '\n' ' ')
is "$calls" "checkServerAddress _applyExtraServerIps " "the installer merges the addresses right after checkServerAddress"

echo "== the list =="
# A box with no IPv6, so normalizeIpAddress adds nothing of its own.
_globalAddresses6() { :; }
NET_interface=eth0
NET_hostname="fogserver.test.local"
PKI_san_dns_names=""

PKI_san_ip_addresses="10.255.22.2"
NET_fog_server_ip="10.255.22.2"
PKI_extra_ip_addresses=""
normalizeIpAddress
_applyExtraServerIps
is "$PKI_san_ip_addresses" "10.255.22.2" "a server with no extras keeps its list unchanged"

PKI_extra_ip_addresses="192.168.1.20"
_applyExtraServerIps
is "$PKI_san_ip_addresses" "10.255.22.2 192.168.1.20" "the extra address follows the primary"
is "$NET_fog_server_ip" "10.255.22.2" "the primary is unchanged"
normalizeIpAddress
is "$NET_fog_server_ip" "10.255.22.2" "the primary stays the first entry after the list is normalized again"

PKI_extra_ip_addresses="192.168.1.20 10.255.22.2 192.168.1.21"
_applyExtraServerIps
is "$PKI_san_ip_addresses" "10.255.22.2 192.168.1.20 192.168.1.21" "an address is never added twice, and the primary is not repeated"

echo "== ca.cnf =="
PKI_root_dir="$WORK/cnfpki"
mkdir -p "$PKI_root_dir"
_pkiConfDir() { mkdir -p "$WORK/conf"; echo "$WORK/conf"; }
PKI_san_ip_addresses="10.255.22.2"
NET_fog_server_ip="10.255.22.2"
PKI_extra_ip_addresses="192.168.1.20"
_applyExtraServerIps
_writePkiNameConfs
cnf=$(cat "$WORK/conf/ca.cnf")
has "$cnf" "IP.1 = 10.255.22.2" "the primary is IP.1"
has "$cnf" "IP.2 = 192.168.1.20" "the extra address is IP.2 of ca.cnf"
unset -f _pkiConfDir

echo "== .fogsettings round trip =="
# The real writer, then a fresh run that reads the file the way installfog.sh
# does. fogprogramdir is a scratch directory.
fogprogramdir="$WORK/opt/fog"
mkdir -p "$fogprogramdir"
version="1.6.0-test"
(
    NET_fog_server_ip="10.255.22.2"
    PKI_san_ip_addresses="10.255.22.2"
    sextraServerIps=(192.168.1.20 192.168.2.5)
    PKI_extra_ip_addresses=""
    eval "$apply"
    writeUpdateFile
) >/dev/null 2>&1
FS="$fogprogramdir/.fogsettings"
has "$(cat "$FS" 2>/dev/null)" "PKI_extra_ip_addresses='192.168.1.20 192.168.2.5'" "writeUpdateFile persists the key"
# Run 2: no flag. The variable is cleared first, so it can only come from the file.
out=$(
    unset PKI_extra_ip_addresses PKI_san_ip_addresses NET_fog_server_ip
    # shellcheck source=/dev/null
    . "$FS" >/dev/null 2>&1
    sextraServerIps=()
    eval "$apply"
    normalizeIpAddress
    _applyExtraServerIps
    echo "list=${PKI_san_ip_addresses}"
)
is "$out" "list=10.255.22.2 192.168.1.20 192.168.2.5" "a plain re-run keeps the extras, after the primary"
# Run 3: the flag again with one address. It replaces the set, and the file follows.
(
    unset PKI_extra_ip_addresses PKI_san_ip_addresses NET_fog_server_ip
    # shellcheck source=/dev/null
    . "$FS" >/dev/null 2>&1
    sextraServerIps=(192.168.9.9)
    eval "$apply"
    normalizeIpAddress
    _applyExtraServerIps
    writeUpdateFile
) >/dev/null 2>&1
fsout=$(cat "$FS" 2>/dev/null)
has "$fsout" "PKI_extra_ip_addresses='192.168.9.9'" "the flag on a second run replaces the persisted set"
hasnt "$fsout" "192.168.1.20" "...and the old addresses are gone from the file"

echo "== a --server-ip move =="
# The server moves from 10.0.0.5 to 10.0.0.9, both on eth0. The admin gave
# 172.31.0.9 with the flag on an earlier run, and no NIC holds it. The move
# rebuilds PKI_san_ip_addresses from the NIC, so only the extras key keeps it.
FIX="$WORK/fix"
addr() {
    printf '2: %s    inet %s brd 0.0.0.0 scope global %s\\       valid_lft forever preferred_lft forever\n' "$1" "$2" "$1"
}
{ addr eth0 10.0.0.9/24; } > "$FIX"
ip() {
    local args="$*"
    case $args in
        "-4 link show dev "*) awk -v d="${args##* dev }" '$2 == d { f = 1 } END { exit !f }' "$FIX" ;;
        *" dev "*) awk -v d="${args##* dev }" '$2 == d' "$FIX" ;;
        *) cat "$FIX" ;;
    esac
}
getAllNetworkInterfaces() { echo -n eth0; }
getCidr() { echo 24; }
cidr2mask() { echo 255.255.255.0; }
_requireWebCAcoversNewIp() { :; }
_offerDhcpRefresh() { :; }
autoaccept=yes
sNET_fog_server_ip=10.0.0.9
NET_fog_server_ip=10.0.0.5
NET_interface=eth0
PKI_san_ip_addresses="10.0.0.5 172.31.0.9"
PKI_extra_ip_addresses="172.31.0.9"
checkServerAddress >/dev/null 2>&1
_applyExtraServerIps
is "$NET_fog_server_ip" "10.0.0.9" "the server moved"
is "$PKI_san_ip_addresses" "10.0.0.9 172.31.0.9" "the move keeps an extra that no NIC holds, after the new primary"
# No extras: the move rebuilds the list exactly as before this option existed.
NET_fog_server_ip=10.0.0.5
NET_interface=eth0
PKI_san_ip_addresses="10.0.0.5 172.31.0.9"
PKI_extra_ip_addresses=""
checkServerAddress >/dev/null 2>&1
_applyExtraServerIps
is "$PKI_san_ip_addresses" "10.0.0.9" "a server without the flag gets the unchanged NIC-only list on a move"
unset sNET_fog_server_ip autoaccept
unset -f ip getAllNetworkInterfaces getCidr cidr2mask
# Put the real functions back: the section above stubbed two of them.
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }
_globalAddresses6() { :; }

echo "== a real Web CA =="
# One pass of the Web zone in createSSLCA()'s order, as tests/apply-names.test.sh
# does. The Web CA permits 10.255.0.0/16 only. The tree is $FOG.
FOG="$WORK/fog"
setup_env() {
    error_log="$WORK/mkpki.log"
    : > "$error_log"
    setSELinuxContext() { :; }
    diffconfig() { :; }
    exitFail=1
    fogprogramdir="$FOG"
    PKI_root_dir="$FOG/pki"
    snapindir="$FOG/snapins"
    PKI_client_cert_dir="$snapindir/ssl"
    webdirdest="$WORK/var/www/fog"
    DB_backup_path="$WORK/backups"
    version="1.6.0-test"
    apacheuser="$(id -un)"
    PKI_sb_enabled=1
    recreateKeys=no
    recreateCA=no
    externalca=no
    reissueWebCA=0
    timestamp="1700000000"
    NET_hostname="fogserver.test.local"
    PKI_allowed_domain_names="test.local"
    PKI_san_dns_names=""
    NET_fog_server_ip="10.255.22.2"
    certip="10.255.22.2"
}
# $1: the SAN list for this run. Records where the leaf went.
issue_leaf() {
    setup_env
    mkdir -p "${PKI_client_cert_dir}/CA" "$webdirdest" "$DB_backup_path"
    PKI_internal_subnets="10.255.0.0/16"
    PKI_san_ip_addresses="$1"
    _resolveRootCA
    _resolveSslPath
    _relocatePkiConf
    _writePkiNameConfs
    createWebIntermediateCA >/dev/null 2>&1
    _dropUncoveredIp6Sans >/dev/null 2>&1
    _resolveWebLeafPaths
    _createWebLeaf >/dev/null 2>&1
    echo "${PKI_web_vhost_cert}" > "$WORK/leafpem.path"
}
( issue_leaf "10.255.22.2" ) >/dev/null 2>&1
# The leaf and its stamp: _createWebLeaf keeps the stamp in the leaf directory.
leafpem=$(cat "$WORK/leafpem.path" 2>/dev/null)
stampfile="$(dirname "$leafpem")/.webLeaf.sans"
if [[ -s $leafpem && -s $stampfile ]]; then
    ok "the throwaway PKI issued a leaf and a stamp"
else
    bad "the throwaway PKI was not made (leaf '$leafpem') -- $(tail -3 "$WORK/mkpki.log" 2>/dev/null | tr '\n' '|')"
fi

# A permitted address passes the check.
out=$(
    setup_env
    PKI_san_ip_addresses="10.255.22.2"
    PKI_extra_ip_addresses="10.255.30.4"
    _applyExtraServerIps 2>&1
    echo "list=${PKI_san_ip_addresses}"
)
has "$out" "list=10.255.22.2 10.255.30.4" "an address inside the Web CA's constraints is accepted"

# The run after the flag: the same steps over the same tree, with the extra.
stamp1=$(cat "$stampfile" 2>/dev/null)
( issue_leaf "10.255.22.2 10.255.30.4" ) >/dev/null 2>&1
stamp2=$(cat "$stampfile" 2>/dev/null)
[[ -n $stamp2 && $stamp1 != "$stamp2" ]] && ok "adding an address changes the stamp, so _createWebLeaf signs again" || bad "the stamp did not change (was '$stamp1', now '$stamp2')"
sans=$(openssl x509 -in "$leafpem" -noout -ext subjectAltName 2>/dev/null)
has "$sans" "IP Address:10.255.30.4" "the new leaf names the extra address"
has "$sans" "IP Address:10.255.22.2" "...and still names the primary"

# An address outside the constraints stops the run, before any change.
out=$(
    setup_env
    PKI_san_ip_addresses="10.255.22.2"
    PKI_extra_ip_addresses="192.168.1.20"
    _applyExtraServerIps 2>&1
    echo "reached-after-check list=${PKI_san_ip_addresses}"
)
rc=$(
    setup_env
    PKI_san_ip_addresses="10.255.22.2"
    PKI_extra_ip_addresses="192.168.1.20"
    ( _applyExtraServerIps ) >/dev/null 2>&1
    echo $?
)
is "$rc" "9" "an address the Web CA does not permit exits 9"
has "$out" "The FOG Web CA does not permit 192.168.1.20" "...and names the address"
has "$out" "--reissue-web-ca" "...with the --reissue-web-ca hint"
hasnt "$out" "reached-after-check" "...before the list is changed"

# The check runs on a plain re-run too, for the persisted set.
rc=$(
    setup_env
    PKI_san_ip_addresses="10.255.22.2"
    PKI_extra_ip_addresses="10.255.30.4 192.168.1.20"
    ( _applyExtraServerIps ) >/dev/null 2>&1
    echo $?
)
is "$rc" "9" "one uncovered address among several still stops the run"

# A fresh install has no Web CA, so the check stands aside.
out=$(
    setup_env
    PKI_root_dir="$WORK/empty-pki"
    PKI_san_ip_addresses="10.255.22.2"
    PKI_extra_ip_addresses="192.168.1.20"
    _applyExtraServerIps 2>&1
    echo "list=${PKI_san_ip_addresses}"
)
has "$out" "list=10.255.22.2 192.168.1.20" "a fresh install, with no Web CA yet, passes"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
