#!/bin/bash
#
# Guards the Web CA's IPv4 name constraints against --server-ip.
#
#   tests/installer-webca-ipv4.test.sh
#
# A Web CA keeps the name constraints it was issued with. --server-ip moves the
# server to a new IPv4 address, and the web leaf gets that address as a SAN. If
# the CA's IPv4 permitted subtrees do not contain it, the leaf fails
# `openssl verify` ("permitted subtree violation"), the web-tier check fails
# with curl 60, and the schema deploy stops with a half-moved install.
#
# What this suite pins:
#
#   * _caCoversIp4 / _webCAcoversIp4 read the CA's permitted IPv4 subtrees the
#     way OpenSSL applies them.
#   * --reissue-web-ca re-issues a CA that lacks only an IPv4 address, with the
#     same key, and the new leaf verifies. Without the flag the CA stays.
#   * checkServerAddress stops before it changes anything when the CA does not
#     permit the new address and the flag is missing. It does not stop when
#     the CA covers the address, when the flag is given, or when no CA exists.
#
# Needs openssl. No network, no root, no install.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }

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

dots() { :; }
errorStat() { :; }
setSELinuxContext() { :; }
diffconfig() { :; }
exitFail=1
# No IPv6 on this box: every gap below is an IPv4 gap.
ip() { :; }

# A self-signed CA whose only IP subtrees are the ones in $2 (comma-separated
# "permitted;IP:addr/mask" items), written to $1.
mintca() {
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 \
        -subj "/CN=test ca" -keyout "$WORK/mint.key" -out "$1" \
        -addext "basicConstraints=critical,CA:TRUE" \
        -addext "nameConstraints=critical,${2}" >/dev/null 2>&1
}

echo "== _caCoversIp4: the CA's permitted IPv4 subtrees =="

mintca "$WORK/narrow.pem" "permitted;IP:10.255.22.2/255.255.255.255,permitted;IP:127.0.0.0/255.0.0.0"
[[ -s $WORK/narrow.pem ]] || { echo "ERROR: could not mint the test CA" >&2; exit 1; }
_caCoversIp4 "$WORK/narrow.pem" 10.255.22.2 && ok "a /32 CA covers its own address" \
    || bad "a /32 CA does not cover its own address"
_caCoversIp4 "$WORK/narrow.pem" 127.0.0.1 && ok "a /32 CA covers loopback through its 127/8" \
    || bad "a /32 CA does not cover loopback"
_caCoversIp4 "$WORK/narrow.pem" 172.16.22.2 && bad "a /32 CA covers 172.16.22.2" \
    || ok "a /32 CA does not cover 172.16.22.2"
_caCoversIp4 "$WORK/narrow.pem" 10.255.22.3 && bad "a /32 CA covers its neighbor 10.255.22.3" \
    || ok "a /32 CA does not cover its neighbor 10.255.22.3"

mintca "$WORK/rfc1918.pem" "permitted;IP:172.16.0.0/255.240.0.0,permitted;IP:10.0.0.0/255.0.0.0"
_caCoversIp4 "$WORK/rfc1918.pem" 172.16.22.2 && ok "a 172.16.0.0/12 CA covers 172.16.22.2" \
    || bad "a 172.16.0.0/12 CA does not cover 172.16.22.2"
_caCoversIp4 "$WORK/rfc1918.pem" 172.32.0.1 && bad "a 172.16.0.0/12 CA covers 172.32.0.1" \
    || ok "a 172.16.0.0/12 CA does not cover 172.32.0.1"

# OpenSSL applies a CA's IP subtrees to every IP SAN. A CA that lists only
# IPv6 subtrees rejects an IPv4 address.
mintca "$WORK/v6only.pem" "permitted;IP:fc00::/fe00::"
_caCoversIp4 "$WORK/v6only.pem" 10.0.0.5 && bad "an IPv6-only CA covers an IPv4 address" \
    || ok "an IPv6-only CA does not cover an IPv4 address"

# No IP constraint at all, and no constraint extension at all: anything goes.
mintca "$WORK/dnsonly.pem" "permitted;DNS:test.local"
_caCoversIp4 "$WORK/dnsonly.pem" 8.8.8.8 && ok "a CA with no IP subtree covers anything" \
    || bad "a CA with no IP subtree does not cover 8.8.8.8"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 \
    -subj "/CN=plain ca" -keyout "$WORK/plain.key" -out "$WORK/plain.pem" >/dev/null 2>&1
_caCoversIp4 "$WORK/plain.pem" 8.8.8.8 && ok "a CA with no name constraints covers anything" \
    || bad "a CA with no name constraints does not cover 8.8.8.8"

echo "== _webCAcoversIp4: every IPv4 SAN =="

PKI_san_ip_addresses="10.255.22.2 127.0.0.1"
_webCAcoversIp4 "$WORK/narrow.pem" && ok "two covered addresses: covered" \
    || bad "two covered addresses: not covered"
PKI_san_ip_addresses="10.255.22.2 172.16.22.2"
_webCAcoversIp4 "$WORK/narrow.pem" && bad "one address outside the CA: covered" \
    || ok "one address outside the CA: not covered"
PKI_san_ip_addresses="172.16.22.2 2001:db8::5"
_webCAcoversIp4 "$WORK/rfc1918.pem" && ok "an IPv6 entry in the list is ignored" \
    || bad "an IPv6 entry in the list was checked as IPv4"

echo "== --reissue-web-ca: re-issues a CA that lacks only an IPv4 address =="

fogprogramdir="$WORK/opt/fog"
PKI_root_dir="$fogprogramdir/pki"
snapindir="$WORK/opt/fog/snapins"
PKI_client_cert_dir="$snapindir/ssl"
webdirdest="$WORK/var/www/fog"
DB_backup_path="$WORK/backups"
version="1.6.0-test"
apacheuser="$(id -un)"
PKI_sb_enabled=1
recreateKeys=no
recreateCA=no
externalca=no
timestamp="1700000000"
mkdir -p "${PKI_client_cert_dir}/CA" "$webdirdest" "${DB_backup_path}"
NET_hostname="fogserver.test.local"
PKI_allowed_domain_names="test.local"
PKI_san_dns_names=""
# An admin narrowed the CA. The server's own /32 is the only IPv4 subtree
# besides loopback, as for a CA minted by an old dev build.
PKI_internal_subnets="10.255.22.2/32"

san_block=$(sed -n '/^    sanentries=""$/,/^    done < <(_defaultServerNames)$/p' "$FUNCS")
[[ -n $san_block ]] || { echo "ERROR: could not extract the SAN block from createSSLCA" >&2; exit 1; }

# One pass of the Web zone, in createSSLCA()'s own order: names, CA, leaf.
web_pass() {
    NET_fog_server_ip="$1"
    PKI_san_ip_addresses="$1"
    certip="${NET_fog_server_ip}"
    _resolveSslPath
    _resolveRootCA
    _relocatePkiConf
    eval "$san_block"
    cat > "$(_pkiConfDir)/ca.cnf" <<EOF
[v3_ca]
subjectAltName = @alt_names
[v3_web]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = @alt_names
[alt_names]
$sanentries
$dnsSanEntries
EOF
    cat > "$(_pkiConfDir)/req.cnf" <<EOF
[req]
distinguished_name = req_distinguished_name
req_extensions = v3_req
prompt = no
[req_distinguished_name]
CN = $certip
O = FOG Project
OU = FOG Client Communication
[v3_req]
subjectAltName = @alt_names
[alt_names]
$sanentries
$dnsSanEntries
EOF
    # Not in $( ): the function sets PKI_web_ca_* for the steps below.
    createWebIntermediateCA > "$WORK/ca-pass.out" 2>&1
    CA_PASS_OUT=$(cat "$WORK/ca-pass.out")
    _dropUncoveredIp6Sans >/dev/null 2>&1
    _resolveWebLeafPaths
    _createWebLeaf >/dev/null 2>&1
}
fp() { openssl x509 -in "$1" -noout -fingerprint -sha256 2>/dev/null; }
pubof() { openssl pkey -in "$1" -pubout 2>/dev/null | openssl sha256 2>/dev/null; }

webca="$fogprogramdir/pki/web/ca/.fogWebCA.pem"
webkey="$fogprogramdir/pki/web/ca/.fogWebCA.key"
webleaf="$fogprogramdir/pki/web/leaf/.webLeaf.pem"
rootca="$fogprogramdir/pki/root/ca/.fogCA.pem"

reissueWebCA=0
web_pass "10.255.22.2"
ca_old=$(fp "$webca")
key_old=$(pubof "$webkey")
[[ -n $ca_old && -s $webleaf ]] || {
    echo "ERROR: the first pass produced no Web CA or leaf" >&2
    tail -n 15 "$error_log" >&2
    exit 1
}
_caCoversIp4 "$webca" 172.16.22.2 && bad "the minted Web CA permits 172.16.22.2 already" \
    || ok "the minted Web CA permits 10.255.22.2 only, not 172.16.22.2"

# The server moves to 172.16.22.2. Without the flag the CA stays, and the leaf
# does not verify: this is the failure --server-ip used to hit.
web_pass "172.16.22.2"
is "$(fp "$webca")" "$ca_old" "no flag: the Web CA is left as it was"
openssl verify -CAfile "$rootca" -untrusted "$webca" -verify_ip 172.16.22.2 "$webleaf" >/dev/null 2>&1 \
    && bad "no flag: the leaf for 172.16.22.2 verifies" \
    || ok "no flag: the leaf for 172.16.22.2 does not verify against the old CA"

# The flag re-issues the CA for the IPv4-only gap, with the same key.
reissueWebCA=1
web_pass "172.16.22.2"
[[ $(fp "$webca") != "$ca_old" ]] && ok "--reissue-web-ca: the Web CA was re-issued for an IPv4-only gap" \
    || bad "--reissue-web-ca: the Web CA was NOT re-issued"
is "$(pubof "$webkey")" "$key_old" "--reissue-web-ca: the Web CA key is kept"
[[ -f "$webca.${timestamp}" ]] && ok "--reissue-web-ca: the old certificate is kept as .${timestamp}" \
    || bad "--reissue-web-ca: the old certificate was not kept"
has "$CA_PASS_OUT" "does not permit this server's addresses" "--reissue-web-ca: the message says addresses, not IPv6"
hasnt "$CA_PASS_OUT" "IPv6" "--reissue-web-ca: the message does not name IPv6 for an IPv4 gap"
_caCoversIp4 "$webca" 172.16.22.2 && ok "--reissue-web-ca: the new CA permits 172.16.22.2" \
    || bad "--reissue-web-ca: the new CA does not permit 172.16.22.2"
openssl verify -CAfile "$rootca" -untrusted "$webca" -verify_ip 172.16.22.2 "$webleaf" >/dev/null 2>&1 \
    && ok "--reissue-web-ca: the leaf for 172.16.22.2 verifies" \
    || bad "--reissue-web-ca: the leaf for 172.16.22.2 does not verify"

# Covered now: a second pass with the flag does nothing.
ca_new=$(fp "$webca")
web_pass "172.16.22.2"
is "$(fp "$webca")" "$ca_new" "--reissue-web-ca: a CA that covers the address is left alone"
hasnt "$CA_PASS_OUT" "Re-issuing" "--reissue-web-ca: a CA that covers the address is not re-issued again"

echo "== checkServerAddress: stops before it changes anything =="

# The CA now permits 172.16.22.2 and 127/8. Moving to 192.168.7.9 is a gap.
# _interfaceHolding and the address readers are stubbed, so the run reads no NIC.
_interfaceHolding() { echo eth9; }
_globalAddresses() { echo "$sNET_fog_server_ip"; printf '%s\n' ${EXTRA_IPS}; }
EXTRA_IPS=""
_globalAddresses6() { :; }
getCidr() { echo 24; }
_offerDhcpRefresh() { :; }
move_to() {
    # Runs in a subshell, so the exit in checkServerAddress ends only this call.
    ( NET_fog_server_ip="172.16.22.2"
      NET_interface="eth0"
      NET_subnet_mask="255.255.255.0"
      PKI_san_ip_addresses="172.16.22.2"
      sNET_fog_server_ip="$1"
      checkServerAddress
      echo "rc=$? ip=${NET_fog_server_ip} was=${serverIpWas} san=${PKI_san_ip_addresses}" ) 2>&1
}

reissueWebCA=0
out=$(move_to 192.168.7.9)
has "$out" " * The FOG Web CA does not permit 192.168.7.9, so a certificate for it would not verify." \
    "no flag, CA lacks the new address: the message names the address"
has "$out" "Run the installer again with --reissue-web-ca as well." "...and names the flag"
hasnt "$out" "rc=" "...and the installer stops (checkServerAddress does not return)"
hasnt "$out" "Server address:" "...before it reports or changes the address"
( NET_fog_server_ip="172.16.22.2"; NET_interface="eth0"; NET_subnet_mask="255.255.255.0"
  PKI_san_ip_addresses="172.16.22.2"; sNET_fog_server_ip="192.168.7.9"
  checkServerAddress >/dev/null 2>&1 ); is "$?" "9" "...with a non-zero exit status"

# The CA covers the new address: no block, and the address changes. The
# 172.16.0.0/12 CA stands in for the Web CA; the covered check runs first.
mv "$webca" "$WORK/webca.keep"
cp "$WORK/rfc1918.pem" "$webca"
out=$(move_to 172.16.22.77)
has "$out" "rc=0 ip=172.16.22.77" "the CA covers the new address: the address changes"
hasnt "$out" "does not permit" "...with no CA message"
mv "$WORK/webca.keep" "$webca"

# The flag lets the run go on: createWebIntermediateCA does the re-issue.
reissueWebCA=1
out=$(move_to 192.168.7.9)
has "$out" "rc=0 ip=192.168.7.9" "--reissue-web-ca given: the address changes"
hasnt "$out" "does not permit" "...with no stop message"
reissueWebCA=0

# Root key offline: the flag cannot help, and the message says what does.
mv "$fogprogramdir/pki/root/ca/.fogCA.key" "$WORK/rootkey.away"
out=$(move_to 192.168.7.9)
has "$out" "does not permit 192.168.7.9" "root key offline: the run stops"
has "$out" "Root CA private key is not on this server" "...and says the root key is missing"
mv "$WORK/rootkey.away" "$fogprogramdir/pki/root/ca/.fogCA.key"

# A CA this root did not issue is admin-supplied and never re-issued.
mv "$webca" "$WORK/webca.away"
cp "$WORK/narrow.pem" "$webca"
out=$(move_to 192.168.7.9)
has "$out" "does not permit 192.168.7.9" "admin-supplied CA: the run stops"
has "$out" "admin-supplied" "...and says the installer cannot re-issue it"
hasnt "$out" "Run the installer again with --reissue-web-ca as well." "...and does not suggest the flag"
# No Web CA yet (a fresh install): nothing to check.
rm -f "$webca"
out=$(move_to 192.168.7.9)
has "$out" "rc=0 ip=192.168.7.9" "no Web CA yet: the address changes"
mv "$WORK/webca.away" "$webca"

# The flag cannot help with an offline root key or an admin-supplied CA, so the
# run still stops when the flag is given.
reissueWebCA=1
mv "$fogprogramdir/pki/root/ca/.fogCA.key" "$WORK/rootkey.away"
out=$(move_to 192.168.7.9)
has "$out" "Root CA private key is not on this server" "flag + root key offline: the run stops"
hasnt "$out" "rc=" "...and does not return"
mv "$WORK/rootkey.away" "$fogprogramdir/pki/root/ca/.fogCA.key"
mv "$webca" "$WORK/webca.away"
cp "$WORK/narrow.pem" "$webca"
out=$(move_to 192.168.7.9)
has "$out" "admin-supplied" "flag + admin-supplied CA: the run stops"
hasnt "$out" "rc=" "...and does not return"
( NET_fog_server_ip="172.16.22.2"; NET_interface="eth0"; NET_subnet_mask="255.255.255.0"
  PKI_san_ip_addresses="172.16.22.2"; sNET_fog_server_ip="192.168.7.9"
  checkServerAddress >/dev/null 2>&1 ); is "$?" "9" "...with exit status 9"
mv "$WORK/webca.away" "$webca"
# Root-issued CA with the key on this server: the flag lets the run go on.
out=$(move_to 192.168.7.9)
has "$out" "rc=0 ip=192.168.7.9" "flag + root-issued CA + root key: no stop"
reissueWebCA=0

# A run that imports or recreates the Web CA is not stopped: later steps
# validate those CAs themselves.
externalca=yes
out=$(move_to 192.168.7.9)
has "$out" "rc=0 ip=192.168.7.9" "--web-ca-cert / --external-ca this run: no stop"
externalca=no
recreateCA=yes
out=$(move_to 192.168.7.9)
has "$out" "rc=0 ip=192.168.7.9" "--recreate-CA this run: no stop"
recreateCA=no

# The leaf carries the new NIC's other IPv4 addresses too. One the CA does not
# permit stops the run, and the message names it. The primary is covered here.
mv "$webca" "$WORK/webca.keep"
cp "$WORK/rfc1918.pem" "$webca"
EXTRA_IPS="8.8.4.4 172.16.22.88"
out=$(move_to 172.16.22.77)
has "$out" "does not permit 8.8.4.4, so a certificate for it would not verify" "a secondary address the CA lacks: the run stops and names it"
hasnt "$out" "172.16.22.88" "...and does not name a covered address"
EXTRA_IPS="172.16.22.88"
out=$(move_to 172.16.22.77)
has "$out" "rc=0 ip=172.16.22.77" "every address on the new NIC covered: no stop"
EXTRA_IPS=""
mv "$WORK/webca.keep" "$webca"

echo "== the root CA path: relocated pre-symlink layout =="

# An install whose admin relocated the CA before the canonical symlink existed:
# no pki .fogCA.pem under CA/, and ${PKI_web_ca_cert} names the root. No root
# in the root zone either: _rootCAPathDefaults reads that first (#2336), so the
# shared fixture's root must not be visible here.
save_vars=$(declare -p PKI_client_cert_dir PKI_root_ca_cert PKI_root_ca_key PKI_web_ca_cert PKI_web_ca_key PKI_root_dir)
{
    PKI_root_dir="$WORK/reloc/pki"
    PKI_client_cert_dir="$WORK/reloc/snapins/ssl"
    mkdir -p "$PKI_client_cert_dir/CA"
    PKI_root_ca_cert=""; PKI_root_ca_key=""
    PKI_web_ca_cert="$WORK/reloc/root.pem"
    PKI_web_ca_key="$WORK/reloc/root.key"
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 \
        -subj "/CN=reloc root" -keyout "$PKI_web_ca_key" -out "$PKI_web_ca_cert" >/dev/null 2>&1
    _rootCAPathDefaults
    is "$PKI_root_ca_cert" "$PKI_web_ca_cert" "relocated layout: the root is the relocated CA"
    is "$(ls -A "$PKI_client_cert_dir/CA" | wc -l)" "0" "_rootCAPathDefaults creates nothing on disk"
    # _rootIssuedWebCA with explicit paths: a self-signed root issued itself.
    _rootIssuedWebCA "$PKI_root_ca_cert" "$PKI_web_ca_cert" && ok "relocated layout reads as root-issued" \
        || bad "relocated layout does not read as root-issued"
    _rootIssuedWebCA "$PKI_root_ca_cert" "$WORK/narrow.pem" && bad "an unrelated CA reads as root-issued" \
        || ok "an unrelated CA does not read as root-issued"
    _rootIssuedWebCA "" "$WORK/narrow.pem" && bad "an empty root path reads as root-issued" \
        || ok "an empty root path is not root-issued"
}
eval "${save_vars//declare -- /}"

# The early stop runs before the admin confirms the run. _pkiZoneDir and
# _pkiRootDir can migrate the PKI tree, so it must use neither. Both are
# stubbed to leave a marker file; a stopping and a non-stopping call leave none.
save_fns="$(declare -f _pkiZoneDir _pkiRootDir)"
marker="$WORK/pki-fn-called"
_pkiZoneDir() { : > "$marker"; echo "$PKI_root_dir/$1"; }
_pkiRootDir() { : > "$marker"; echo "$PKI_root_dir"; }
reissueWebCA=0
out=$(move_to 192.168.7.9)
has "$out" "does not permit 192.168.7.9" "marker check: this call stops"
[[ ! -e $marker ]] && ok "a stopping call does not touch _pkiZoneDir or _pkiRootDir" \
    || bad "a stopping call called _pkiZoneDir or _pkiRootDir"
mv "$webca" "$WORK/webca.keep"
cp "$WORK/rfc1918.pem" "$webca"
out=$(move_to 172.16.22.77)
has "$out" "rc=0" "marker check: this call does not stop"
[[ ! -e $marker ]] && ok "a non-stopping call does not touch _pkiZoneDir or _pkiRootDir" \
    || bad "a non-stopping call called _pkiZoneDir or _pkiRootDir"
mv "$WORK/webca.keep" "$webca"
eval "$save_fns"

# The address does not change: the check does not run.
out=$( ( NET_fog_server_ip="172.16.22.2"; NET_interface="eth9"; sNET_fog_server_ip="172.16.22.2"
         checkServerAddress; echo "rc=$?" ) 2>&1 )
has "$out" "rc=0" "the address is unchanged: no stop"

echo
echo "installer-webca-ipv4: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]] && echo PASS || { echo FAIL; exit 1; }
