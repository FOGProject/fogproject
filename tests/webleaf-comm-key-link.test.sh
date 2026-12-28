#!/bin/bash
#
# A web leaf file that is a symlink to the comm keypair is repaired, not
# written through.
#
#   tests/webleaf-comm-key-link.test.sh
#
# Before the zone split, the vhost served .srvprivate.key and .srvpublic.crt,
# and an earlier run linked .webLeaf.key to the comm key. _retireSnapinSsl
# removes $snapindir/ssl, the link dangles, and every later install stopped at:
#
#   genrsa: Can't open ".../leaf/.webLeaf.key" for writing, No such file or directory
#
# Cases, each run through _resolveWebLeafPaths then _createWebLeaf. That is
# the last pair createSSLCA() calls. Its earlier steps (the first resolve, the
# external-cert detection, _retireSnapinSsl) write under /etc and the vhost,
# so they are not driven here:
#
#   1. .webLeaf.key dangles at a .srvprivate.key: the reporter's layout.
#   2. .webLeaf.key resolves to the live comm key: the vhost would serve it.
#   3. .webLeaf.pem links to .srvpublic.crt, or to the web tree's srvpublic.crt
#      (dangling, or live beside a key linked to the comm key).
#   4. .webLeaf.key links to an admin's own key elsewhere: left alone.
#   5. .webLeaf.pem links to a live admin file named .srvpublic.crt: left alone.
#
# Needs openssl. No network, no root, no install.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

command -v openssl >/dev/null 2>&1 || {
    echo "SKIP: openssl is not installed"
    exit 0
}

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

error_log="$WORK/error.log"
: > "$error_log"

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

# errorStat exits on a non-zero status. Stubbed, so a failed genrsa shows up as
# _createWebLeaf's return status instead of ending the test with no output.
dots() { :; }
errorStat() { :; }
setSELinuxContext() { :; }

# --- a self-contained install tree, as in pki-idempotence.test.sh ------------
fogprogramdir="$WORK/opt/fog"
PKI_root_dir="$fogprogramdir/pki"
snapindir="$WORK/opt/fog/snapins"
PKI_client_cert_dir="$snapindir/ssl"
webdirdest="$WORK/var/www/fog"
DB_backup_path="$WORK/backups"
version="1.6.0-test"
apacheuser="$(id -un)"
NET_hostname="fogserver.test.local"
NET_fog_server_ip="10.0.0.5"
PKI_san_ip_addresses="10.0.0.5"
certip="${NET_fog_server_ip}"
PKI_allowed_domain_names="test.local"
PKI_san_dns_names=""
recreateKeys=no
recreateCA=no
externalca=no
mkdir -p "${PKI_client_cert_dir}/CA" "$webdirdest" "${DB_backup_path}"

# The CAs and the comm keypair, once. Every case then rebuilds only the leaf.
_resolveSslPath
_resolveRootCA
_relocatePkiConf
cat > "$(_pkiConfDir)/ca.cnf" << EOF
[v3_ca]
subjectAltName = @alt_names
[v3_web]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = @alt_names
[alt_names]
IP.1 = ${NET_fog_server_ip}
DNS.1 = ${NET_hostname}
EOF
cat > "$(_pkiConfDir)/req.cnf" << EOF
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
IP.1 = ${NET_fog_server_ip}
DNS.1 = ${NET_hostname}
EOF
_separateCommKey
_resolveClientLeafPaths
openssl genrsa -out "${PKI_client_encrypt_key}" 4096 >>"$error_log" 2>&1
openssl req -new -sha512 -key "${PKI_client_encrypt_key}" -out "$(_pkiZoneDir client)/leaf/fog.csr" \
    -config "$(_pkiConfDir)/req.cnf" >>"$error_log" 2>&1
_createCommLeaf >/dev/null 2>&1
createWebIntermediateCA >/dev/null 2>&1
_resolveWebLeafPaths
_createWebLeaf >/dev/null 2>&1

leafdir="$(_pkiZoneDir web)/leaf"
key="$leafdir/.webLeaf.key"
pem="$leafdir/.webLeaf.pem"
[[ -f $key && ! -L $key && -f $pem ]] || {
    bad "setup: no web leaf was created -- check $error_log"
    printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
    exit 1
}

pubof() { openssl pkey -in "$1" -pubout 2>/dev/null; }
certpub() { openssl x509 -in "$1" -noout -pubkey 2>/dev/null; }
commpub="$(pubof "${PKI_client_encrypt_key}")"

# One run of the two web-leaf steps. Asserts the leaf is whole afterward: a
# real key file, not the comm key, and a certificate for that key.
run_and_check() {
    local label="$1" st=0
    _resolveWebLeafPaths
    _createWebLeaf >/dev/null 2>&1 || st=$?
    if [[ $st -ne 0 ]]; then
        bad "$label: _createWebLeaf failed ($st)"
        return
    fi
    if [[ -L $key || ! -s $key ]]; then
        bad "$label: .webLeaf.key is not a real key file"
        return
    fi
    if [[ -L $pem ]]; then
        bad "$label: .webLeaf.pem is still a link"
        return
    fi
    if [[ "$(pubof "$key")" == "$commpub" ]]; then
        bad "$label: the web leaf still uses the comm key"
        return
    fi
    if [[ "$(certpub "$pem")" != "$(pubof "$key")" ]]; then
        bad "$label: .webLeaf.pem does not match .webLeaf.key"
        return
    fi
    ok "$label: the web leaf has its own key and a matching certificate"
}

echo "web leaf linked to the comm keypair:"

# 1. The reporter's layout: a link to a .srvprivate.key that no longer exists.
rm -f "$key"
ln -s "$WORK/opt/fog/snapins/gone/.srvprivate.key" "$key"
run_and_check "dangling .webLeaf.key -> .srvprivate.key"

# 2. The link still resolves, to the live comm key.
rm -f "$key"
ln -s "${PKI_client_encrypt_key}" "$key"
if [[ "$(basename -- "${PKI_client_encrypt_key}")" == .srvprivate.key ]]; then
    run_and_check "live .webLeaf.key -> comm key"
else
    # The comm key's real file may carry another name. The compat link at
    # ${PKI_client_cert_dir}/.srvprivate.key is what an earlier run named.
    rm -f "$key"
    ln -s "${PKI_client_cert_dir}/.srvprivate.key" "$key"
    run_and_check "live .webLeaf.key -> ${PKI_client_cert_dir}/.srvprivate.key"
fi

# 3. The certificate side.
rm -f "$pem"
ln -s "$WORK/opt/fog/snapins/gone/.srvpublic.crt" "$pem"
run_and_check "dangling .webLeaf.pem -> .srvpublic.crt"

# 3b. The pre-split web-tree copy of the comm leaf, which has no leading dot.
rm -f "$pem"
ln -s "$webdirdest/management/other/ssl/srvpublic.crt" "$pem"
run_and_check "dangling .webLeaf.pem -> srvpublic.crt"

# 3c. The same web-tree copy, live. createSSLCA rewrites it from the comm leaf
#     on every run, so it never dangles and sits outside the client zone. With
#     the key linked to the comm key as well, the 1.5.10 vhost pair, both go.
mkdir -p "$webdirdest/management/other/ssl"
cp "${PKI_client_encrypt_cert:-$pem}" "$webdirdest/management/other/ssl/srvpublic.crt"
rm -f "$pem" "$key"
ln -s "$webdirdest/management/other/ssl/srvpublic.crt" "$pem"
ln -s "${PKI_client_encrypt_key}" "$key"
run_and_check "live pair -> web-tree srvpublic.crt and the comm key"

# 4. An admin's own key, linked from elsewhere, is not FOG's to remove.
admin="$WORK/etc/letsencrypt/live/fog/privkey.pem"
mkdir -p "$(dirname "$admin")"
cp "$key" "$admin"
rm -f "$key"
ln -s "$admin" "$key"
_resolveWebLeafPaths
if [[ -L $key && "$(readlink -- "$key")" == "$admin" ]]; then
    ok "a link to an admin's own key is left in place"
else
    bad "a link to an admin's own key was removed or changed"
fi

# 5. A 1.5 admin pointed the comm names at their own ACME files, and the leaf
#    links through those names. The target is live and outside the client
#    zone, so it is the admin's certificate and stays.
acmedir="$WORK/opt/fog/snapins/ssl-admin"
mkdir -p "$acmedir"
cp "$pem" "$acmedir/.srvpublic.crt"
rm -f "$pem"
ln -s "$acmedir/.srvpublic.crt" "$pem"
_resolveWebLeafPaths
if [[ -L $pem && "$(readlink -- "$pem")" == "$acmedir/.srvpublic.crt" ]]; then
    ok "a live link to an admin's file under a comm name is left in place"
else
    bad "a live link to an admin's file under a comm name was removed"
fi

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || { echo "  (openssl errors, if any, are in $error_log)"; exit 1; }
exit 0
