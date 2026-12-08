#!/bin/bash
#
# _requestNodeCert sends from the node's registered address (#2497).
#
#   tests/node-cert-source-address.test.sh
#
# service/nodecert.php finds the storage node by REMOTE_ADDR. A node with more
# than one address may send from another one, and the master then answers "no
# storage node is registered at this address". The installer registers the
# node as ${NET_fog_server_ip}, so the request binds to that address with
# curl --interface.
#
# This runs the REAL function from packages/pki/node-cert-request.sh with curl and
# openssl stubbed, and reads the curl argv the stub saw.
#
# No root, no network, no FOG install. Exit status 0 = pass, 1 = fail.
cd "$(dirname "$0")/.." || exit 1
FUNCS="packages/pki/node-cert-request.sh"
[[ -r $FUNCS ]] || { echo "cannot read $FUNCS -- run this from the repository"; exit 1; }
PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT

# The function text: it opens "_requestNodeCert() {" and closes on a bare
# brace in column one.
awk '/^_requestNodeCert\(\) \{/ { inside = 1 } inside { print } inside && /^\}/ { exit }' \
    "$FUNCS" > "$work/fn.sh"
grep -q '^_requestNodeCert() {' "$work/fn.sh" || { echo "_requestNodeCert not found in $FUNCS"; exit 1; }

# run <NET_fog_server_ip> -- one call; prints the curl argv, one per line.
run() {
    (
        source "$work/fn.sh"
        error_log=/dev/null
        DB_host=10.0.0.5
        DB_password=secret
        WEB_root=/fog/
        NET_fog_server_ip=$1
        openssl() {
            case $1 in
                base64) echo YmFzZTY0 ;;
                dgst) echo "(stdin)= 00" ;;
            esac
            return 0
        }
        curl() {
            printf '%s\n' "$@" > "$work/argv"
            echo '{}'
        }
        command() { return 0; }
        _requestNodeCert web "$work/k" "$work/p" "$work/c" >/dev/null 2>&1
    )
    cat "$work/argv" 2>/dev/null
    rm -f "$work/argv"
}

argv=$(run 10.0.0.7)
if grep -qx -- '--interface' <<<"$argv" \
    && [[ $(grep -A1 -x -- '--interface' <<<"$argv" | tail -1) == 10.0.0.7 ]]; then
    ok 'the nodecert request binds to NET_fog_server_ip'
else
    bad "the nodecert request binds to NET_fog_server_ip (argv: $(tr '\n' ' ' <<<"$argv"))"
fi
if grep -q 'service/nodecert.php$' <<<"$argv"; then
    ok 'the stub saw the nodecert.php request'
else
    bad 'the stub saw the nodecert.php request'
fi
argv=$(run '')
if [[ -n $argv ]] && ! grep -qx -- '--interface' <<<"$argv"; then
    ok 'no NET_fog_server_ip: no --interface, and the request is still sent'
else
    bad "no NET_fog_server_ip: no --interface (argv: $(tr '\n' ' ' <<<"$argv"))"
fi

echo
if [[ $FAIL -eq 0 ]]; then
    echo "ok  $PASS checks passed"
    exit 0
fi
echo "FAIL ($FAIL of $((PASS + FAIL)))"
exit 1
