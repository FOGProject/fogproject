#!/bin/bash
#
# The master's answer mac and the node's check agree (#2916).
#
#   tests/nodecert-response-mac.test.sh
#
# service/nodecert.php signs its 200 answer with a mac, and
# packages/pki/node-cert-request.sh (_nodeCertResponseOk) checks it before the
# node writes the leaf and chain or anchors the chain's root. The two are in
# different languages, so a one-byte difference between them would make every
# node refuse every answer. This test runs the master's OWN expression, taken
# from nodecert.php, and feeds the answer it makes to the node's OWN function.
#
# It then checks that the node refuses a changed answer: another leaf, another
# chain, another request, another key, a missing mac, and a mac that is not a
# string.
#
# Needs php. No root, no network, no FOG install. Exit status 0 = pass, 1 = fail.
cd "$(dirname "$0")/.." || exit 1
MASTER="packages/web/service/nodecert.php"
FUNCS="packages/pki/node-cert-request.sh"
[[ -r $MASTER && -r $FUNCS ]] || { echo "run this from the repository"; exit 1; }
command -v php >/dev/null 2>&1 || { echo "SKIP: php is not installed"; exit 0; }
command -v jq >/dev/null 2>&1 || { echo "SKIP: jq is not installed"; exit 0; }
PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

# shellcheck source=/dev/null
source "$FUNCS"
declare -F _nodeCertResponseOk >/dev/null || { echo "_nodeCertResponseOk not found in $FUNCS"; exit 1; }

# The master's answer for these inputs, built by the expression in nodecert.php.
# master <type> <csrB64> <leaf> <chain> <secret> -> JSON {leaf, chain, mac}
master() {
    T="$1" C="$2" L="$3" H="$4" S="$5" M="$MASTER" php -r '
        $src = file_get_contents(getenv("M"));
        if (!preg_match("/\\\$responseMac = (hash_hmac\(.*?\));/s", $src, $m)) {
            fwrite(STDERR, "no \$responseMac expression in nodecert.php\n");
            exit(3);
        }
        $type = getenv("T"); $csrB64 = getenv("C"); $leaf = getenv("L");
        $chain = getenv("H"); $secret = getenv("S");
        $responseMac = eval("return " . $m[1] . ";");
        echo json_encode(["leaf" => $leaf, "chain" => $chain, "mac" => $responseMac]);
    '
}

# check <label> <want rc> <type> <csrB64> <json>
check() {
    local rc=0
    _nodeCertResponseOk "$3" "$4" "$5" || rc=$?
    [[ $rc -eq $2 ]] && ok "$1" || bad "$1 (rc $rc, want $2)"
}

DB_password='s3cret with spaces & a "quote"'
CSR='MIIBfakeCSRbase64+/='
LEAF=$'-----BEGIN CERTIFICATE-----\nLEAF\n-----END CERTIFICATE-----'
CHAIN=$'-----BEGIN CERTIFICATE-----\nCA\n-----END CERTIFICATE-----\n-----BEGIN CERTIFICATE-----\nROOT\n-----END CERTIFICATE-----'

good="$(master web "$CSR" "$LEAF" "$CHAIN" "$DB_password")"
[[ -n $good ]] || { echo "FAIL: the master expression produced no answer"; exit 1; }

check "the master's answer verifies on the node" 0 web "$CSR" "$good"
check "a signing answer verifies on the node" 0 signing "$CSR" \
    "$(master signing "$CSR" "$LEAF" "$CHAIN" "$DB_password")"
check "an answer for another type is refused" 1 signing "$CSR" "$good"
check "an answer for another request is refused" 1 web "${CSR}AAAA" "$good"
check "another leaf is refused" 1 web "$CSR" "$(jq -c '.leaf = "x"' <<<"$good")"
check "another chain is refused" 1 web "$CSR" "$(jq -c '.chain += "\n"' <<<"$good")"
check "a mac made with another key is refused" 1 web "$CSR" \
    "$(master web "$CSR" "$LEAF" "$CHAIN" "other")"
check "an answer with no mac is reported as unsigned" 2 web "$CSR" "$(jq -c 'del(.mac)' <<<"$good")"
check "a mac that is not a string is refused" 1 web "$CSR" "$(jq -c '.mac = 1' <<<"$good")"
check "an answer with no chain is refused" 1 web "$CSR" "$(jq -c 'del(.chain)' <<<"$good")"
check "an answer that is not JSON is refused" 1 web "$CSR" "not json"
# That the secret stays out of every argv is checked by behavior, in
# node-cert-renewal-job.test.sh (g): it records the argv of each php call.

echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
