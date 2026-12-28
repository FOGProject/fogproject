#!/bin/bash
#
# Pins that a storage node serves the master's Web CA as the chain under the
# web leaf the master issued it, not the node's own Web CA (#2911).
#
#   tests/node-web-chain.test.sh
#
# Field report (lab, Debian 13 node): the node served the master-issued leaf
# with its OWN local Web CA in .webChain.pem, so a client that verified the
# node against the master's root got "unable to verify the first certificate".
# Two defects combined:
#
#  - createSSLCA runs _writeWebChainFiles BEFORE _installNodeWebCert asks the
#    master for a leaf, and _installNodeWebCert never rebuilt the chain files.
#    So the first install left the chain built for the node's self-signed leaf.
#  - On a re-install, ${PKI_web_trust_chain} comes from .fogsettings naming the
#    node's own chain, so _webChainCandidates had no issuer for the master's
#    leaf at createSSLCA time.
#
# Both Web CAs carry the same subject ("FOG Web CA"), the way real installs
# do, so a name-only match would pass where a signature check fails.
#
# Needs openssl. Runs on generated fixtures -- no install, no network, no root.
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
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

error_log="$WORK/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }
# The reload is the web server's business, not this test's.
systemctl() { :; }

PKI_root_dir="$WORK/etc/fog/pki"
fogprogramdir="$WORK/opt/fog"
mkdir -p "$PKI_root_dir/web/ca" "$PKI_root_dir/web/leaf" "$fogprogramdir"
cadir="$PKI_root_dir/web/ca"
leafdir="$PKI_root_dir/web/leaf"
fx="$WORK/fixture"
mkdir -p "$fx"

# --- fixture ------------------------------------------------------------------
# $1 name. A root CA, then a "FOG Web CA" under it, both in $fx/$1-*.
mkpki() {
    local n="$1"
    openssl req -x509 -new -nodes -newkey rsa:2048 -sha256 -days 30 \
        -subj "/CN=FOG Server CA/OU=$n" -keyout "$fx/$n-root.key" \
        -out "$fx/$n-root.pem" >/dev/null 2>&1 || return 1
    openssl req -new -nodes -newkey rsa:2048 -sha256 \
        -subj "/CN=FOG Web CA/O=FOG Project/OU=FOG Web UI" \
        -keyout "$fx/$n-webca.key" -out "$fx/$n-webca.csr" >/dev/null 2>&1 || return 1
    printf '%s\n' 'basicConstraints=critical,CA:TRUE' 'keyUsage=critical,keyCertSign,cRLSign' \
        > "$fx/ca.ext"
    openssl x509 -req -in "$fx/$n-webca.csr" -CA "$fx/$n-root.pem" -CAkey "$fx/$n-root.key" \
        -CAcreateserial -sha256 -days 30 -extfile "$fx/ca.ext" \
        -out "$fx/$n-webca.pem" >/dev/null 2>&1
}
# $1 issuing pki name, $2 key, $3 out.
mkleaf() {
    openssl req -new -key "$2" -sha256 -subj "/CN=fog-node" -out "$fx/leaf.csr" >/dev/null 2>&1 &&
    openssl x509 -req -in "$fx/leaf.csr" -CA "$fx/$1-webca.pem" -CAkey "$fx/$1-webca.key" \
        -CAcreateserial -sha256 -days 30 -out "$3" >/dev/null 2>&1
}
mkpki master && mkpki node || { echo "ERROR: fixture CAs failed" >&2; exit 1; }
openssl genrsa -out "$fx/self.key" 2048 >/dev/null 2>&1
openssl genrsa -out "$fx/issued.key" 2048 >/dev/null 2>&1
mkleaf node "$fx/self.key" "$fx/self.pem"
mkleaf master "$fx/issued.key" "$fx/issued.pem"
# What fog-sign-node-cert returns as `chain`: the Web CA, then the root.
cat "$fx/master-webca.pem" "$fx/master-root.pem" > "$fx/master-chain.pem"
cat "$fx/node-webca.pem" "$fx/node-root.pem" > "$fx/node-chain.pem"
masterfp=$(openssl x509 -in "$fx/master-webca.pem" -noout -fingerprint -sha256)

FOG_install_type="S"
NET_fog_server_ip="127.0.0.1"
WEB_server_engine="apache2"
PKI_web_vhost_key="$leafdir/.webLeaf.key"
PKI_web_vhost_cert="$leafdir/.webLeaf.pem"
nodechain="$cadir/.nodeChain.pem"

# Does the node now serve a chain that verifies against the master's root?
servesMasterChain() {
    [[ -s $leafdir/.webChain.pem ]] || return 1
    [[ $(openssl x509 -in "$leafdir/.webChain.pem" -noout -fingerprint -sha256) == "$masterfp" ]] \
        || return 1
    openssl verify -CAfile "$fx/master-root.pem" -untrusted "$leafdir/.webChain.pem" \
        "$PKI_web_vhost_cert" >/dev/null 2>&1 || return 1
    # nginx: the full chain is the CURRENT leaf, then the master's Web CA.
    [[ $(openssl x509 -in "$leafdir/.webFullChain.pem" -noout -fingerprint -sha256) \
        == "$(openssl x509 -in "$PKI_web_vhost_cert" -noout -fingerprint -sha256)" ]] || return 1
    openssl verify -CAfile "$fx/master-root.pem" -untrusted "$leafdir/.webFullChain.pem" \
        "$leafdir/.webFullChain.pem" >/dev/null 2>&1
}

echo "node web chain:"

# --- first install: the leaf arrives AFTER createSSLCA built the chain -------
# The state createSSLCA leaves: the node's self-signed leaf, served with the
# node's own Web CA.
cp "$fx/self.key" "$PKI_web_vhost_key"
cp "$fx/self.pem" "$PKI_web_vhost_cert"
rm -f "$nodechain"
PKI_web_trust_chain="$fx/node-chain.pem"
PKI_web_ca_cert="$fx/node-webca.pem"
_writeWebChainFiles >/dev/null 2>&1
# The master's answer, written where _requestNodeCert writes it.
_requestNodeCert() {
    cp "$fx/issued.key" "$2" && cp "$fx/issued.pem" "$3" && cp "$fx/master-chain.pem" "$4"
}
_installNodeWebCert >/dev/null 2>&1
servesMasterChain && ok "first install: the issued leaf is served with the master's Web CA" \
    || bad "first install: the issued leaf is served with the master's Web CA"
[[ ${PKI_web_trust_chain} == "$nodechain" ]] && ok "and the trust chain names the master's chain" \
    || bad "and the trust chain names the master's chain (got ${PKI_web_trust_chain})"

# --- a returned chain that does not verify the leaf leaves the files alone ---
# The vhost names .webChain.pem, so removing it would fail the reload.
cp "$fx/self.key" "$PKI_web_vhost_key"
cp "$fx/self.pem" "$PKI_web_vhost_cert"
rm -f "$nodechain"
PKI_web_trust_chain="$fx/node-chain.pem"
PKI_web_ca_cert="$fx/node-webca.pem"
_writeWebChainFiles >/dev/null 2>&1
_requestNodeCert() {
    cp "$fx/issued.key" "$2" && cp "$fx/issued.pem" "$3" && cp "$fx/node-chain.pem" "$4"
}
out=$(_installNodeWebCert 2>&1)
[[ -s $leafdir/.webChain.pem ]] && ok "a chain that does not verify the leaf keeps .webChain.pem" \
    || bad "a chain that does not verify the leaf keeps .webChain.pem"
[[ $out == *"does not verify the new web"* ]] && ok "and the installer says why" \
    || bad "and the installer says why (got: $out)"
# Back to the good answer for the cases below.
_requestNodeCert() {
    cp "$fx/issued.key" "$2" && cp "$fx/issued.pem" "$3" && cp "$fx/master-chain.pem" "$4"
}
_installNodeWebCert >/dev/null 2>&1

# --- re-install: createSSLCA runs with .fogsettings naming the node's chain --
rm -f "$leafdir/.webChain.pem" "$leafdir/.webFullChain.pem"
PKI_web_trust_chain="$fx/node-chain.pem"
PKI_web_ca_cert="$fx/node-webca.pem"
out=$(_writeWebChainFiles 2>&1)
servesMasterChain && ok "re-install: createSSLCA's chain build finds the master's Web CA" \
    || bad "re-install: createSSLCA's chain build finds the master's Web CA"
[[ -z $out ]] && ok "and nothing warns" || bad "and nothing warns (got: $out)"

# --- the node's chain is never a candidate on the main server ----------------
FOG_install_type="N"
rm -f "$leafdir/.webChain.pem" "$leafdir/.webFullChain.pem"
_writeWebChainFiles >/dev/null 2>&1
[[ ! -s $leafdir/.webChain.pem ]] \
    && ok "a normal server does not read .nodeChain.pem" \
    || bad "a normal server does not read .nodeChain.pem"

echo
echo "node web chain: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
