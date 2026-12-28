#!/bin/bash
#
# Guards the web leaf against Apple's TLS server certificate rules.
#
#   tests/web-leaf-apple-compliant.test.sh
#
# macOS and iOS reject a TLS server certificate as "not standards compliant"
# when it has no extendedKeyUsage of serverAuth, or when it is valid for more
# than 825 days. The rule covers a private CA too, so trusting the FOG root
# ("Always Trust") does not help. Forum topic 18329: Safari refused the FOG
# web UI for both reasons.
#
# The test writes ca.cnf with the installer's own _writePkiNameConfs, not a
# copy of it, so a change to the shipped [v3_web] section is what it checks.
# It also checks the two things the fix must not break: the client
# communication leaf keeps its [v3_ca] extensions, and a leaf in its last 30
# days is re-signed on the next run.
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

# errorStat exits on a non-zero status, which would end the test silently.
dots() { :; }
errorStat() { :; }
setSELinuxContext() { :; }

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
PKI_allowed_domain_names="test.local"
PKI_san_dns_names=""
recreateKeys=no
recreateCA=no
externalca=no
mkdir -p "${PKI_client_cert_dir}/CA" "$webdirdest" "${DB_backup_path}"

# createSSLCA()'s order, without the vhost and service steps.
pki_pass() {
    _resolveSslPath
    _resolveRootCA
    _relocatePkiConf
    _writePkiNameConfs
    _separateCommKey
    _resolveClientLeafPaths
    if [[ ! -e ${PKI_client_encrypt_key} || ! -e $(_pkiZoneDir client)/leaf/fog.csr ]]; then
        openssl genrsa -out "${PKI_client_encrypt_key}" 2048 >>$error_log 2>&1
        openssl req -new -sha512 -key "${PKI_client_encrypt_key}" -out "$(_pkiZoneDir client)/leaf/fog.csr" \
            -config "$(_pkiConfDir)/req.cnf" >>$error_log 2>&1
    fi
    _createCommLeaf >/dev/null 2>&1
    createWebIntermediateCA >/dev/null 2>&1
    _resolveWebLeafPaths
    _createWebLeaf >/dev/null 2>&1
    return 0
}

# Validity in whole days, from the certificate's own two dates.
validdays() {
    local nb na
    nb=$(date -d "$(openssl x509 -in "$1" -noout -startdate | cut -d= -f2)" +%s)
    na=$(date -d "$(openssl x509 -in "$1" -noout -enddate | cut -d= -f2)" +%s)
    echo $(( (na - nb) / 86400 ))
}

echo "web leaf Apple compliance:"

pki_pass
leaf="${PKI_web_vhost_cert}"
comm="${PKI_client_encrypt_cert}"
if [[ ! -s $leaf ]]; then
    bad "no web leaf was signed -- see $error_log"
    cat "$error_log"
    printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
    exit 1
fi

text=$(openssl x509 -in "$leaf" -noout -text 2>/dev/null)
if grep -A1 'X509v3 Extended Key Usage' <<<"$text" | grep 'TLS Web Server Authentication' >/dev/null; then
    ok "the web leaf carries extendedKeyUsage serverAuth"
else
    bad "the web leaf has no extendedKeyUsage serverAuth (macOS rejects it)"
fi
if grep -A1 'X509v3 Basic Constraints' <<<"$text" | grep 'CA:FALSE' >/dev/null; then
    ok "the web leaf is CA:FALSE"
else
    bad "the web leaf does not say CA:FALSE"
fi

days=$(validdays "$leaf")
if [[ $days -le 825 ]]; then
    ok "the web leaf is valid for $days days (825 or fewer)"
else
    bad "the web leaf is valid for $days days; Apple allows 825"
fi

# The comm leaf reads [v3_ca]. It must not pick up any of the web leaf's
# extensions. (OpenSSL adds the two key identifiers itself; they are not ours.)
commext=$(openssl x509 -in "$comm" -noout -text 2>/dev/null \
    | grep -oE 'X509v3 (Basic Constraints|Key Usage|Extended Key Usage)' | sort -u)
if [[ -z $commext ]]; then
    ok "the client communication leaf has no basicConstraints, keyUsage or extendedKeyUsage"
else
    bad "the client communication leaf gained: $(tr '\n' ' ' <<<"$commext")"
fi

# An existing install: a 1825-day leaf with no EKU, signed from an older
# ca.cnf that has only [v3_ca], with a stamp that matches that ca.cnf. The
# next run writes the new ca.cnf, the stamp no longer matches, and the leaf
# is re-signed with [v3_web].
leafdir="$(dirname "$leaf")"
printf '[v3_ca]\nsubjectAltName = @alt_names\n[alt_names]\nIP.1 = %s\nDNS.1 = %s\n' \
    "${NET_fog_server_ip}" "${NET_hostname}" > "$(_pkiConfDir)/ca.cnf"
openssl x509 -req -in "${leafdir}/.webLeaf.csr" -CA "${PKI_web_ca_cert}" -CAkey "${PKI_web_ca_key}" \
    -CAcreateserial -out "$leaf" -days 1825 -extensions v3_ca \
    -extfile "$(_pkiConfDir)/ca.cnf" >>$error_log 2>&1
{ cat "$(_pkiConfDir)/ca.cnf"
  openssl x509 -in "${PKI_web_ca_cert}" -noout -fingerprint -sha256
} | openssl md5 > "${leafdir}/.webLeaf.sans"
pki_pass
if openssl x509 -in "$leaf" -noout -text 2>/dev/null | grep 'TLS Web Server Authentication' >/dev/null \
    && [[ $(validdays "$leaf") -le 825 ]]; then
    ok "an old 1825-day leaf from an old ca.cnf is re-signed on the next run"
else
    bad "an old 1825-day leaf from an old ca.cnf was not re-signed"
fi

# A leaf in its last 30 days is re-signed, even with a matching stamp.
# Re-sign the same CSR for 10 days; the stamp still matches.
openssl x509 -req -in "${leafdir}/.webLeaf.csr" -CA "${PKI_web_ca_cert}" -CAkey "${PKI_web_ca_key}" \
    -CAcreateserial -out "$leaf" -days 10 -extensions v3_web \
    -extfile "$(_pkiConfDir)/ca.cnf" >>$error_log 2>&1
short=$(openssl x509 -in "$leaf" -noout -fingerprint -sha256)
pki_pass
if [[ "$(openssl x509 -in "$leaf" -noout -fingerprint -sha256)" != "$short" ]] \
    && openssl x509 -in "$leaf" -noout -checkend 2592000 >/dev/null 2>&1; then
    ok "a web leaf with 10 days left is re-signed on the next run"
else
    bad "a web leaf with 10 days left was not re-signed"
fi

# And a leaf with time left is not.
long=$(openssl x509 -in "$leaf" -noout -fingerprint -sha256)
pki_pass
if [[ "$(openssl x509 -in "$leaf" -noout -fingerprint -sha256)" == "$long" ]]; then
    ok "a web leaf with more than 30 days left is not re-signed"
else
    bad "a web leaf with more than 30 days left was re-signed"
fi

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
