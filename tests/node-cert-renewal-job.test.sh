#!/bin/bash
#
# A storage node renews its own web certificate through the daily job (#2592).
#
#   tests/node-cert-renewal-job.test.sh
#
#   (a) renewal-helper --zone web --if-due on a node does nothing, and makes no
#       request, for a leaf with 100 days left that the master issued and that
#       names the node.
#   (b) It asks the master when the leaf has 10 days left, has none, or names
#       another address. The request is the installer's own: an HMAC keyed on
#       DB_password from .fogsettings, which a stub curl recomputes. The new
#       key, leaf and chain replace the old ones, the key matches the leaf, the
#       modes are kept, no temporary file stays, and nginx is reloaded.
#   (c) A refusal, a leaf that does not match its key, a chain that does not
#       parse, and a wrong password each leave every file as it was and exit
#       non-zero. A refusal prints the master's reason and the current end date.
#   (d) Without --if-due a node is still refused, with no request.
#   (e) _installCertRenewalJob installs the job on a node, and the installer
#       copies node-cert-request.sh beside renewal-helper.
#
# Runs the REAL renewal-helper and the REAL node-cert-request.sh, from a copy
# under /opt/fog/pki as the installer lays them out, with the REAL hardcoded
# /opt/fog/.fogsettings, as uid 0, by putting a tmpfs over /opt inside an
# unprivileged user namespace (the technique of renewal-helper-if-due.test.sh).
# Only curl and systemctl are stubs, first on PATH.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
HELPER="$REPO/packages/pki/renewal-helper"
LIB="$REPO/packages/pki/node-cert-request.sh"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $HELPER && -f $LIB && -f $FUNCS ]] || { echo "ERROR: renewal-helper, node-cert-request.sh or functions.sh not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }
command -v jq >/dev/null 2>&1 || { echo "SKIP: jq is not installed"; exit 0; }

if [[ ${FOG_RENEW_TEST_INNER:-0} -ne 1 ]]; then
    if [[ $EUID -ne 0 ]]; then
        command -v unshare >/dev/null 2>&1 \
            || { echo "SKIP: not root and unshare(1) is unavailable"; exit 0; }
        unshare -rm true >/dev/null 2>&1 \
            || { echo "SKIP: unprivileged user namespaces are unavailable"; exit 0; }
        exec unshare -rm env FOG_RENEW_TEST_INNER=1 bash "${BASH_SOURCE[0]}" "$@"
    fi
    export FOG_RENEW_TEST_INNER=1
    if command -v unshare >/dev/null 2>&1; then
        exec unshare -m bash "${BASH_SOURCE[0]}" "$@"
    fi
fi

mount -t tmpfs none /opt >/dev/null 2>&1 \
    || { echo "SKIP: could not place a tmpfs over /opt"; exit 0; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
check() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

TESTPW="test-db-password-$$"
NODEIP=10.0.0.5

FOGDIR=/opt/fog
PKI=$FOGDIR/pki
LEAFDIR=$PKI/web/leaf
CADIR=$PKI/web/ca
KEY=$LEAFDIR/.webLeaf.key
CERT=$LEAFDIR/.webLeaf.pem
CHAIN=$CADIR/.nodeChain.pem
mkdir -p "$LEAFDIR" "$CADIR" "$WORK/bin" "$WORK/ca"
# The helper and its library sit side by side, as the installer puts them.
cp "$HELPER" "$PKI/renewal-helper"
cp "$LIB" "$PKI/node-cert-request.sh"
chmod 0755 "$PKI/renewal-helper"; chmod 0644 "$PKI/node-cert-request.sh"
H="$PKI/renewal-helper"

# The master's CA. The node's chain file is its certificate.
openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=Test Master CA" \
    -keyout "$WORK/ca/ca.key" -out "$WORK/ca/ca.pem" >/dev/null 2>&1
cp "$WORK/ca/ca.pem" "$CHAIN"

# sign <csr> <days> <ip> <out>
sign() {
    printf 'subjectAltName=IP:%s\n' "$3" > "$WORK/san.ext"
    openssl x509 -req -in "$1" -CA "$WORK/ca/ca.pem" -CAkey "$WORK/ca/ca.key" \
        -CAcreateserial -days "$2" -extfile "$WORK/san.ext" -out "$4" >/dev/null 2>&1
}
# mkleaf <days> [ip]: the node's current key and leaf, issued by the master.
mkleaf() {
    openssl genrsa -out "$KEY" 2048 >/dev/null 2>&1
    openssl req -new -key "$KEY" -subj "/CN=node" -out "$WORK/cur.csr" >/dev/null 2>&1
    sign "$WORK/cur.csr" "$1" "${2:-$NODEIP}" "$CERT"
    chmod 0600 "$KEY"; chmod 0644 "$CERT"
}

# The stub curl. It plays nodecert.php: it recomputes the HMAC from
# STUB_PW, and answers by STUB_MODE:
#   ok       a leaf for the CSR it was sent, 825 days, naming NODEIP
#   refuse   {"error": ...}
#   mismatch a leaf for some OTHER key
#   badchain a good leaf and a chain that is not a certificate
cat > "$WORK/bin/curl" <<'EOF'
#!/bin/bash
echo x >> "$STUB_LOG"
type=""; hmac=""; csr=""; url=""; iface=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        -d) case "$2" in type=*) type="${2#type=}" ;; hmac=*) hmac="${2#hmac=}" ;; esac; shift 2 ;;
        --data-urlencode) csr="${2#csr=}"; shift 2 ;;
        --interface) iface="$2"; shift 2 ;;
        --noproxy|-X) shift 2 ;;
        -*) shift ;;
        *) url="$1"; shift ;;
    esac
done
want="$(printf '%s\n%s' "$type" "$csr" | openssl dgst -sha256 -hmac "$STUB_PW" -hex | awk '{print $NF}')"
if [[ $hmac != "$want" ]]; then echo '{"error":"bad signature"}'; exit 0; fi
[[ $url == */service/nodecert.php ]] || { echo '{"error":"wrong url"}'; exit 0; }
[[ $iface == "$STUB_IP" ]] || { echo '{"error":"wrong source address"}'; exit 0; }
case "$STUB_MODE" in
    refuse) echo '{"error":"no storage node is registered at this address"}'; exit 0 ;;
esac
d="$(mktemp -d)"
printf '%s' "$csr" | openssl base64 -d -A > "$d/req.csr"
if [[ $STUB_MODE == mismatch ]]; then
    openssl req -new -newkey rsa:2048 -nodes -subj "/CN=other" -keyout "$d/o.key" -out "$d/req.csr" >/dev/null 2>&1
fi
printf 'subjectAltName=IP:%s\n' "$STUB_IP" > "$d/san.ext"
openssl x509 -req -in "$d/req.csr" -CA "$STUB_CA/ca.pem" -CAkey "$STUB_CA/ca.key" \
    -CAcreateserial -days 825 -extfile "$d/san.ext" -out "$d/leaf.pem" >/dev/null 2>&1
chain="$(cat "$STUB_CA/ca.pem")"
[[ $STUB_MODE == badchain ]] && chain="not a certificate"
jq -n --arg leaf "$(cat "$d/leaf.pem")" --arg chain "$chain" '{leaf:$leaf, chain:$chain}'
rm -rf "$d"
EOF
SCLOG="$WORK/systemctl.log"
printf '#!/bin/sh\necho "$*" >> "%s"\n' "$SCLOG" > "$WORK/bin/systemctl"
chmod +x "$WORK/bin/curl" "$WORK/bin/systemctl"
export PATH="$WORK/bin:$PATH"
export STUB_LOG="$WORK/curl.log" STUB_PW="$TESTPW" STUB_IP="$NODEIP" STUB_CA="$WORK/ca" STUB_MODE=ok

# settings [install type]
settings() {
    cat > "$FOGDIR/.fogsettings" <<EOF
FOG_install_type='${1:-S}'
DB_host='10.0.0.9'
DB_password='$TESTPW'
WEB_root='/fog/'
WEB_url_proto='https'
NET_fog_server_ip='$NODEIP'
PKI_root_dir='$PKI'
PKI_web_vhost_key='$KEY'
PKI_web_vhost_cert='$CERT'
WEB_server_engine='nginx'
FOG_os_id='2'
EOF
}
serial() { openssl x509 -in "$CERT" -noout -serial 2>/dev/null; }
keyhash() { openssl sha256 < "$KEY"; }
calls() { wc -l < "$STUB_LOG" 2>/dev/null || echo 0; }
mode() { stat -c %a "$1"; }
reset() { : > "$STUB_LOG"; : > "$SCLOG"; }
# No temporary file may stay beside the live ones.
clean() { [[ -z $(ls -A "$LEAFDIR" "$CADIR" | grep -E '^\.(webLeaf|nodeChain)\.(key|pem)\.' ) ]]; }
keymatches() {
    [[ -n $(openssl pkey -in "$KEY" -pubout 2>/dev/null) && \
       $(openssl x509 -in "$CERT" -noout -pubkey 2>/dev/null) == "$(openssl pkey -in "$KEY" -pubout 2>/dev/null)" ]]
}

settings S

# --- (a) not due ----------------------------------------------------------------
mkleaf 100; reset
before="$(serial)"
out="$(bash "$H" --zone web --if-due 2>&1)"; rc=$?
check "$rc" "0" "(a) 100 days left: exits 0"
check "$(calls)" "0" "(a) 100 days left: no request to the master"
check "$(serial)" "$before" "(a) 100 days left: the leaf is untouched"
[[ $(printf '%s\n' "$out" | wc -l) -eq 1 && $out == *"not due"* ]] && ok "(a) 100 days left: one quiet line" \
    || bad "(a) 100 days left: wrong output (got: $out)"

# --- (b) due: 10 days left ------------------------------------------------------
mkleaf 10; reset
before="$(serial)"; oldkey="$(keyhash)"
out="$(bash "$H" --zone web --if-due 2>&1)"; rc=$?
check "$rc" "0" "(b) 10 days left: exits 0"
check "$(calls)" "1" "(b) 10 days left: one request to the master"
[[ $(serial) != "$before" ]] && ok "(b) 10 days left: the leaf was replaced" || bad "(b) 10 days left: the leaf is unchanged"
[[ $(keyhash) != "$oldkey" ]] && ok "(b) 10 days left: the key was replaced" || bad "(b) 10 days left: the key is unchanged"
keymatches && ok "(b) 10 days left: the new key matches the new leaf" || bad "(b) 10 days left: key and leaf do not match"
openssl x509 -in "$CERT" -noout -checkend $((700 * 86400)) >/dev/null 2>&1 \
    && ok "(b) 10 days left: the new leaf lasts about 825 days" || bad "(b) 10 days left: the new leaf is short-lived"
check "$(mode "$KEY")" "600" "(b) the key keeps mode 0600"
check "$(mode "$CERT")" "644" "(b) the leaf keeps mode 0644"
check "$(mode "$CHAIN")" "644" "(b) the chain keeps mode 0644"
clean && ok "(b) no temporary file stays" || bad "(b) a temporary file stays: $(ls -A "$LEAFDIR" "$CADIR")"
check "$(cat "$SCLOG")" "reload nginx" "(b) nginx is reloaded"
[[ $out == *"notAfter="* ]] && ok "(b) the new end date is printed" || bad "(b) no end date printed (got: $out)"

# The same job, run again, finds nothing due.
reset
bash "$H" --zone web --if-due >/dev/null 2>&1
check "$(calls)" "0" "(b) the renewed leaf is not due again"

# No leaf at all.
rm -f "$CERT"; reset
bash "$H" --zone web --if-due >/dev/null 2>&1; rc=$?
check "$rc" "0" "(b) no leaf: exits 0"
check "$(calls)" "1" "(b) no leaf: requests one"
[[ -s $CERT ]] && keymatches && ok "(b) no leaf: a matching pair is installed" || bad "(b) no leaf: no valid pair"

# A leaf the master did not issue (self-signed), 100 days left.
openssl req -x509 -newkey rsa:2048 -nodes -days 100 -subj "/CN=self" -addext "subjectAltName=IP:$NODEIP" \
    -keyout "$KEY" -out "$CERT" >/dev/null 2>&1; reset
bash "$H" --zone web --if-due >/dev/null 2>&1
check "$(calls)" "1" "(b) self-signed leaf: requests one"

# A leaf for another address, 100 days left.
mkleaf 100 10.9.9.9; reset
bash "$H" --zone web --if-due >/dev/null 2>&1
check "$(calls)" "1" "(b) leaf names another address: requests one"

# --- (c) failures leave every file as it was ------------------------------------
snapshot() { { openssl sha256 < "$KEY"; openssl sha256 < "$CERT"; openssl sha256 < "$CHAIN"; } | tr -d '\n'; }
failcase() { # <label> <stub mode> [pattern the output must hold]
    mkleaf 10; reset
    local snap end out rc
    snap="$(snapshot)"; end="$(openssl x509 -in "$CERT" -noout -enddate)"
    out="$(STUB_MODE="$2" bash "$H" --zone web --if-due 2>&1)"; rc=$?
    [[ $rc -ne 0 ]] && ok "(c) $1: exits non-zero" || bad "(c) $1: exited 0"
    check "$(snapshot)" "$snap" "(c) $1: key, leaf and chain are unchanged"
    clean && ok "(c) $1: no temporary file stays" || bad "(c) $1: a temporary file stays"
    [[ ! -s $SCLOG ]] && ok "(c) $1: no reload" || bad "(c) $1: reloaded"
    [[ -z ${3:-} || $out == *"$3"* ]] && ok "(c) $1: the output holds '${3:-}'" || bad "(c) $1: output lacks '$3' (got: $out)"
    [[ $out == *"$end"* ]] && ok "(c) $1: the current end date is printed" || bad "(c) $1: no current end date (got: $out)"
}
failcase "master refuses" refuse "no storage node is registered at this address"
failcase "leaf does not match the new key" mismatch
failcase "chain does not parse" badchain
mkleaf 10; reset
snap="$(snapshot)"
out="$(STUB_PW=wrong-password bash "$H" --zone web --if-due 2>&1)"; rc=$?
[[ $rc -ne 0 && $out == *"bad signature"* ]] && ok "(c) wrong DB_password: refused as a bad signature" \
    || bad "(c) wrong DB_password: not refused (rc=$rc, got: $out)"
check "$(snapshot)" "$snap" "(c) wrong DB_password: files unchanged"

# --- (d) without --if-due -------------------------------------------------------
mkleaf 10; reset
snap="$(snapshot)"
bash "$H" --zone web >/dev/null 2>&1; rc=$?
check "$rc" "1" "(d) node without --if-due: exits 1"
check "$(calls)" "0" "(d) node without --if-due: no request"
check "$(snapshot)" "$snap" "(d) node without --if-due: files unchanged"

# --- (e) the installer ----------------------------------------------------------
error_log="$WORK/error.log"; : > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
declare -F _requestNodeCert >/dev/null && ok "(e) functions.sh provides _requestNodeCert from the library" \
    || bad "(e) functions.sh does not provide _requestNodeCert"
PKI_root_dir="$PKI"
FOG_install_type=S
systemctl=yes
_installCertRenewalJob "$WORK/noderoot"; rc=$?
check "$rc" "0" "(e) node: _installCertRenewalJob returns 0"
grep -qx "ExecStart=$PKI/renewal-helper --zone web --if-due" "$WORK/noderoot/etc/systemd/system/fog-cert-renew.service" 2>/dev/null \
    && ok "(e) node: the daily job is installed" || bad "(e) node: no daily job"
grep -q 'install .*-m 0644 \.\./packages/pki/node-cert-request\.sh' "$FUNCS" \
    && ok "(e) the installer copies node-cert-request.sh next to renewal-helper" \
    || bad "(e) the installer does not copy node-cert-request.sh"

echo
echo "passed: $PASS, failed: $FAIL"
[[ $FAIL -eq 0 ]]
