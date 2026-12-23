#!/bin/bash
#
# Guards #2592: a storage node asks the master for a new web certificate when
# its own has 30 days or fewer left, not only after it has expired.
#
#   tests/node-cert-renewal-window.test.sh
#
# Runs the real _installNodeWebCert() out of functions.sh against a stubbed
# _requestNodeCert. A leaf with 100 days left is kept (no request). A leaf with
# 10 days left is requested again. Both leaves verify and name the node's
# address, so only the expiry window tells them apart.
#
# No root, no network, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="lib/common/functions.sh"
[[ -r $FUNCS ]] || { echo "cannot read $FUNCS -- run this from the repository"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT

# The function text, comments stripped.
awk '
    /^_installNodeWebCert\(\) \{/ { inside = 1 }
    inside { print }
    inside && /^}/ { exit }
' "$FUNCS" | grep -vE '^[[:space:]]*#' > "$tmp/nodecert.sh"
[[ -s $tmp/nodecert.sh ]] || { echo "cannot find _installNodeWebCert in $FUNCS"; exit 1; }

pki="$tmp/pki/web"
mkdir -p "$pki/ca" "$pki/leaf"
openssl req -x509 -newkey rsa:2048 -nodes -keyout "$tmp/ca.key" -out "$pki/ca/.nodeChain.pem" \
    -subj "/CN=test web CA" -days 200 >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -keyout "$pki/leaf/node.key" -out "$tmp/node.csr" \
    -subj "/CN=node" >/dev/null 2>&1
printf 'subjectAltName=IP:10.0.0.5\n' > "$tmp/san.ext"

# sign <days> -- (re)issue the node leaf with that many days left.
sign() {
    openssl x509 -req -in "$tmp/node.csr" -CA "$pki/ca/.nodeChain.pem" -CAkey "$tmp/ca.key" \
        -CAcreateserial -out "$pki/leaf/node.pem" -days "$1" -extfile "$tmp/san.ext" >/dev/null 2>&1
}

# run_nodecert -- prints "requested" if it asked the master.
run_nodecert() {
    bash -c "
        error_log=/dev/null
        FOG_install_type=S
        NET_fog_server_ip=10.0.0.5
        PKI_web_vhost_key='$pki/leaf/node.key'
        PKI_web_vhost_cert='$pki/leaf/node.pem'
        dots() { :; }
        _pkiZoneDir() { echo '$pki'; }
        _requestNodeCert() { echo requested; return 1; }
        . '$tmp/nodecert.sh'
        PKI_web_trust_chain=/selfsigned/ca.pem
        _installNodeWebCert
        echo \"anchor=\$PKI_web_trust_chain\"
    " 2>&1
}

sign 100
if [[ $(run_nodecert) != *requested* ]]; then
    ok "a leaf with 100 days left is kept"
else
    bad "a leaf with 100 days left was requested again"
fi
sign 10
out=$(run_nodecert)
if [[ $out == *requested* ]]; then
    ok "a leaf with 10 days left is requested again"
else
    bad "a leaf with 10 days left was kept"
fi
# The stub refuses, so the node keeps the old leaf. The message must name the
# expiry, not an address mismatch: the leaf names 10.0.0.5.
if [[ $out == *"and the master did not issue a new one"* && $out != *"does not name"* ]]; then
    ok "a refused renewal names the expiry, not the address"
else
    bad "a refused renewal gave the wrong reason: $out"
fi
# The node keeps serving the master's leaf, so it keeps the master's chain as
# its trust anchor, not the self-signed CA it had in .fogsettings.
if [[ $out == *"anchor=$pki/ca/.nodeChain.pem"* ]]; then
    ok "a refused renewal keeps the master's chain as the trust anchor"
else
    bad "a refused renewal left the wrong trust anchor: $out"
fi
# An expired master-issued leaf that the master will not renew: the message
# says it expired. It is not the self-signed message.
# `openssl ca` sets explicit dates on OpenSSL 1.1 and every 3.x. `x509
# -not_after` needs 3.4, and the CI runners have 3.0.
: > "$tmp/index.txt"
echo 1000 > "$tmp/serial"
printf '[ca]\ndefault_ca = c\n[c]\ndatabase = %s\nnew_certs_dir = %s\nserial = %s\ndefault_md = sha256\npolicy = p\n[p]\ncommonName = supplied\n' \
    "$tmp/index.txt" "$tmp" "$tmp/serial" > "$tmp/ca.cnf"
openssl ca -batch -config "$tmp/ca.cnf" -cert "$pki/ca/.nodeChain.pem" -keyfile "$tmp/ca.key" \
    -in "$tmp/node.csr" -out "$pki/leaf/node.pem" -startdate 20200101000000Z -enddate 20200201000000Z \
    -extfile "$tmp/san.ext" -notext >/dev/null 2>&1
if [[ $(openssl x509 -in "$pki/leaf/node.pem" -noout -enddate 2>/dev/null) != *2020* ]]; then
    bad "could not build the expired leaf"
fi
out=$(run_nodecert)
if [[ $out == *requested* && $out == *"It"*"expired"*"and the master did not issue a new one"* \
    && $out != *"self-signed"* && $out == *"anchor=$pki/ca/.nodeChain.pem"* ]]; then
    ok "an expired master-issued leaf is requested again and named as expired"
else
    bad "an expired master-issued leaf got the wrong path: $out"
fi

# The master declines (#3481). The REAL _requestNodeCert reads the answer, and
# NodeCertIssuer, which service/nodecert.php answers with, writes the refusal
# of a name. Only curl is a stub.
awk '
    /^_nodeCertDeclinedHint\(\) \{/ { inside = 1 }
    inside { print }
    inside && /^}/ { exit }
' "$FUNCS" >> "$tmp/nodecert.sh"
php -r '
    require "packages/web/src/Net/NodeCertIssuer.php";
    $r = FOG\Net\NodeCertIssuer::issue(
        function () {
            return ["leaf" => "", "chain" => "", "output" =>
                "refused: the CA does not permit DNS name(s): node7.other.example\npermitted: lab.example fogserver\n"];
        },
        ["IP:10.0.0.5", "DNS:node7.other.example"], null, function () { return null; }, function () {}, "10.0.0.5"
    );
    echo json_encode(["error" => $r["error"]]);
' > "$tmp/refused.json"
echo '{"error":"no storage node is registered at 10.0.0.5 -- register the node first"}' > "$tmp/unknown.json"
: > "$tmp/none.json"

# declined <answer> -- the node with a self-signed leaf, or the one it has.
declined() {
    bash -c "
        error_log=/dev/null
        FOG_install_type=S
        NET_fog_server_ip=10.0.0.5
        DB_host=10.0.0.9
        DB_password=x
        PKI_web_vhost_key='$pki/leaf/node.key'
        PKI_web_vhost_cert='$pki/leaf/node.pem'
        dots() { :; }
        _pkiZoneDir() { echo '$2'; }
        . packages/pki/node-cert-request.sh
        curl() { cat '$tmp/$1.json'; }
        . '$tmp/nodecert.sh'
        _installNodeWebCert
    " 2>&1
}
sign 10
for zone in "$tmp/no-chain" "$pki"; do
    what="a self-signed node"
    [[ $zone == "$pki" ]] && what="a node with a leaf from the master"
    out=$(declined refused "$zone")
    if [[ $out == *"does not permit node7.other.example."* && $out == *"Storage Management"* \
        && $out == *"Storage Node"*"Name"* && $out == *"--internal-domain"* \
        && $out != *"Update the master"* && $out != *"master is reachable"* ]]; then
        ok "$what, a name the master does not permit: names it, and says where to permit it"
    else
        bad "$what, a name the master does not permit: wrong hint: $out"
    fi
    out=$(declined unknown "$zone")
    if [[ $out == *"no storage node is registered"* && $out == *"Correct what the master reported"* \
        && $out != *"Update the master"* && $out != *"--internal-domain"* ]]; then
        ok "$what, another reason: points at the reason the master gave"
    else
        bad "$what, another reason: wrong hint: $out"
    fi
done
out=$(declined none "$tmp/no-chain")
if [[ $out == *"Update the master to this version"* ]]; then
    ok "no answer from the master: the hint to update it stays"
else
    bad "no answer from the master: wrong hint: $out"
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
