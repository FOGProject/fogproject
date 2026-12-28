#!/bin/bash
#
# renewal-helper --zone web --if-due, and the daily job that runs it (#2590).
#
#   tests/renewal-helper-if-due.test.sh
#
# Three properties:
#
#   (a) --if-due does nothing for a leaf with more than 30 days left, and
#       re-issues a leaf with 10 days left, then reloads the web server the
#       install runs (nginx for WEB_server_engine=nginx, Apache otherwise).
#   (b) --if-due on a leaf managed outside FOG exits 0 and changes nothing, so
#       a daily timer does not fail every day on an ACME server. Without
#       --if-due the same leaf is still refused.
#   (c) _installCertRenewalJob writes fog-cert-renew.service and .timer with
#       the right ExecStart, or the cron/periodic script, under a scratch root.
#
# Runs the REAL renewal-helper with its REAL hardcoded /opt/fog/.fogsettings,
# as uid 0, by putting a tmpfs over /opt inside an unprivileged user namespace
# (the technique of tests/pki-admin-helper.test.sh). A fake systemctl on PATH
# records the reload, so nothing touches the host's services.
#
# Needs openssl and either unshare(1) with unprivileged user namespaces, or to
# be run as root already.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
HELPER="$REPO/packages/pki/renewal-helper"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $HELPER && -f $FUNCS ]] || { echo "ERROR: renewal-helper or functions.sh not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }

if [[ ${FOG_RENEW_TEST_INNER:-0} -ne 1 ]]; then
    if [[ $EUID -ne 0 ]]; then
        command -v unshare >/dev/null 2>&1 \
            || { echo "SKIP: not root and unshare(1) is unavailable"; exit 0; }
        unshare -rm true >/dev/null 2>&1 \
            || { echo "SKIP: unprivileged user namespaces are unavailable"; exit 0; }
        exec unshare -rm env FOG_RENEW_TEST_INNER=1 bash "${BASH_SOURCE[0]}" "$@"
    fi
    # Root without unshare would mount over the host's real /opt.
    command -v unshare >/dev/null 2>&1 \
        || { echo "SKIP: root without unshare(1); will not mount over the host /opt"; exit 0; }
    export FOG_RENEW_TEST_INNER=1
    exec unshare -m bash "${BASH_SOURCE[0]}" "$@"
fi

mount -t tmpfs none /opt >/dev/null 2>&1 \
    || { echo "SKIP: could not place a tmpfs over /opt"; exit 0; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
check() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

# A fake systemctl that records each call.
mkdir -p "$WORK/bin"
SCLOG="$WORK/systemctl.log"
printf '#!/bin/sh\necho "$*" >> "%s"\n' "$SCLOG" > "$WORK/bin/systemctl"
chmod +x "$WORK/bin/systemctl"
export PATH="$WORK/bin:$PATH"

FOGDIR=/opt/fog
PKI=$FOGDIR/pki
CONFD=$PKI/conf
LEAFDIR=$PKI/web/leaf
CADIR=$PKI/web/ca
mkdir -p "$CONFD" "$LEAFDIR" "$CADIR"

# A root, and a Web intermediate signed by it, so the served chain has an
# intermediate to carry. The chain file holds the intermediate first, then the root.
openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=Test Root CA" \
    -addext "basicConstraints=critical,CA:TRUE" \
    -keyout "$CADIR/root.key" -out "$CADIR/root.pem" >/dev/null 2>&1
openssl req -newkey rsa:2048 -nodes -subj "/CN=Test Web CA" \
    -keyout "$CADIR/.webCA.key" -out "$WORK/webca.csr" >/dev/null 2>&1
printf 'basicConstraints=critical,CA:TRUE,pathlen:0\n' > "$WORK/webca.ext"
openssl x509 -req -in "$WORK/webca.csr" -CA "$CADIR/root.pem" -CAkey "$CADIR/root.key" \
    -CAcreateserial -days 3650 -extfile "$WORK/webca.ext" -out "$CADIR/.webCA.pem" >/dev/null 2>&1
cat "$CADIR/.webCA.pem" "$CADIR/root.pem" > "$CADIR/.trustChain.pem"
cat > "$CONFD/ca.cnf" <<'EOF'
[v3_web]
basicConstraints = critical,CA:FALSE
keyUsage = critical,digitalSignature,keyEncipherment
extendedKeyUsage = serverAuth
subjectAltName = DNS:fog.example.org
EOF
cat > "$CONFD/req.cnf" <<'EOF'
[req]
distinguished_name = dn
prompt = no
[dn]
CN = fog.example.org
EOF

# mkleaf <days>: a leaf signed by the test CA, valid for <days>, at the canonical path.
mkleaf() {
    openssl genrsa -out "$LEAFDIR/.webLeaf.key" 2048 >/dev/null 2>&1
    openssl req -new -key "$LEAFDIR/.webLeaf.key" -subj "/CN=fog.example.org" \
        -out "$WORK/leaf.csr" >/dev/null 2>&1
    openssl x509 -req -in "$WORK/leaf.csr" -CA "$CADIR/.webCA.pem" -CAkey "$CADIR/.webCA.key" \
        -CAcreateserial -days "$1" -extfile "$CONFD/ca.cnf" -extensions v3_web \
        -out "$LEAFDIR/.webLeaf.pem" >/dev/null 2>&1
    # What the installer would have served for this leaf.
    cat "$LEAFDIR/.webLeaf.pem" "$CADIR/.webCA.pem" > "$LEAFDIR/.webFullChain.pem"
    cp "$CADIR/.webCA.pem" "$LEAFDIR/.webChain.pem"
}
# settings <engine> [cert path] [install type] [extra lines]
settings() {
    cat > "$FOGDIR/.fogsettings" <<EOF
FOG_install_type='${3:-N}'
PKI_web_trust_chain='$CADIR/.trustChain.pem'
${4:-}
PKI_root_dir='$PKI'
PKI_web_vhost_key='$LEAFDIR/.webLeaf.key'
PKI_web_vhost_cert='${2:-$LEAFDIR/.webLeaf.pem}'
PKI_web_ca_key='$CADIR/.webCA.key'
PKI_web_ca_cert='$CADIR/.webCA.pem'
WEB_server_engine='$1'
FOG_os_id='2'
EOF
}
serial() { openssl x509 -in "$LEAFDIR/.webLeaf.pem" -noout -serial 2>/dev/null; }

# --- (a) due and not due ------------------------------------------------------
settings apache2
mkleaf 100
before="$(serial)"; : > "$SCLOG"
out="$(bash "$HELPER" --zone web --if-due 2>&1)"; rc=$?
check "$rc" "0" "(a) not due: exits 0"
check "$(serial)" "$before" "(a) not due: the leaf is untouched"
[[ ! -s $SCLOG ]] && ok "(a) not due: no reload" || bad "(a) not due: reloaded ($(cat "$SCLOG"))"
[[ $out == *"not due"*"more than 30 days left"* ]] && ok "(a) not due: says it is not due" \
    || bad "(a) not due: no 'not due' line (got: $out)"
[[ $(printf '%s\n' "$out" | wc -l) -eq 1 ]] && ok "(a) not due: one line" || bad "(a) not due: more than one line"

mkleaf 10
before="$(serial)"; : > "$SCLOG"
bash "$HELPER" --zone web --if-due >/dev/null 2>&1; rc=$?
check "$rc" "0" "(a) due: exits 0"
[[ $(serial) != "$before" ]] && ok "(a) due: the leaf was re-issued" || bad "(a) due: the leaf is unchanged"
openssl x509 -in "$LEAFDIR/.webLeaf.pem" -noout -checkend $((700 * 86400)) >/dev/null 2>&1 \
    && ok "(a) due: the new leaf lasts about 825 days" || bad "(a) due: the new leaf is short-lived"
check "$(cat "$SCLOG")" "reload apache2" "(a) due, Apache: reloads apache2"

mkleaf 10; settings nginx; : > "$SCLOG"
bash "$HELPER" --zone web --if-due >/dev/null 2>&1
check "$(cat "$SCLOG")" "reload nginx" "(a) due, nginx: reloads nginx"

# --- (1) the served chain files are rebuilt ------------------------------------
# nginx serves .webFullChain.pem. After a renewal its first certificate must be
# the NEW leaf and must pair with the NEW key, or nginx keeps the old
# certificate and its next restart fails with "key values mismatch".
chaincheck() { # <label>
    local first newserial
    first="$(openssl x509 -in "$LEAFDIR/.webFullChain.pem" -noout -serial 2>/dev/null)"
    newserial="$(serial)"
    check "$first" "$newserial" "(1) $1: full chain starts with the new leaf"
    check "$(openssl x509 -in "$LEAFDIR/.webFullChain.pem" -noout -pubkey 2>/dev/null | openssl sha256)" \
        "$(openssl pkey -in "$LEAFDIR/.webLeaf.key" -pubout 2>/dev/null | openssl sha256)" \
        "(1) $1: full chain leaf matches the new key"
    [[ $(grep -c 'BEGIN CERT' "$LEAFDIR/.webFullChain.pem") -eq 2 ]] \
        && ok "(1) $1: full chain is leaf + intermediate, no root" || bad "(1) $1: full chain has the wrong certificate count"
    [[ $(openssl x509 -in "$LEAFDIR/.webChain.pem" -noout -subject 2>/dev/null) == *"Test Web CA"* ]] \
        && ok "(1) $1: chain-only holds the intermediate" || bad "(1) $1: chain-only is wrong"
}
mkleaf 10; settings nginx
bash "$HELPER" --zone web --if-due >/dev/null 2>&1
chaincheck "with --if-due"
mkleaf 100; settings nginx
bash "$HELPER" --zone web >/dev/null 2>&1
chaincheck "without --if-due"

# --- (b) externally managed ---------------------------------------------------
mkdir -p "$FOGDIR/customizations/pki"
mkleaf 10
cp "$LEAFDIR/.webLeaf.pem" "$FOGDIR/customizations/pki/acme.pem"
settings apache2 "$FOGDIR/customizations/pki/acme.pem"
before="$(openssl x509 -in "$FOGDIR/customizations/pki/acme.pem" -noout -serial 2>/dev/null)"
: > "$SCLOG"
bash "$HELPER" --zone web --if-due >/dev/null 2>&1; rc=$?
check "$rc" "0" "(b) external leaf with --if-due: exits 0"
check "$(openssl x509 -in "$FOGDIR/customizations/pki/acme.pem" -noout -serial 2>/dev/null)" "$before" \
    "(b) external leaf with --if-due: untouched"
bash "$HELPER" --zone web >/dev/null 2>&1; rc=$?
[[ $rc -ne 0 ]] && ok "(b) external leaf without --if-due: still refused" \
    || bad "(b) external leaf without --if-due: not refused"

# --- (3) PKI_web_cert_publicly_trusted=yes is skipped like an external leaf ----
mkleaf 10
settings apache2 "" N "PKI_web_cert_publicly_trusted='yes'"
before="$(serial)"; : > "$SCLOG"
out="$(bash "$HELPER" --zone web --if-due 2>&1)"; rc=$?
check "$rc" "0" "(3) publicly trusted with --if-due: exits 0"
check "$(serial)" "$before" "(3) publicly trusted with --if-due: untouched"
bash "$HELPER" --zone web >/dev/null 2>&1; rc=$?
[[ $rc -ne 0 && $(serial) == "$before" ]] && ok "(3) publicly trusted without --if-due: refused, untouched" \
    || bad "(3) publicly trusted without --if-due: not refused"

# --- (2) a storage node is never re-signed here --------------------------------
mkleaf 10
# DB_host is empty, so no request can leave this test.
settings apache2 "" S "DB_host=''"
before="$(serial)"; : > "$SCLOG"
# A node with --if-due asks the master (tests/node-cert-renewal-job.test.sh).
# Here it is never re-signed with the node's own CA, whatever happens.
bash "$HELPER" --zone web --if-due >/dev/null 2>&1
check "$(serial)" "$before" "(2) storage node with --if-due: never re-signed locally"
bash "$HELPER" --zone web >/dev/null 2>&1; rc=$?
check "$rc" "1" "(2) storage node without --if-due: exits 1"
check "$(serial)" "$before" "(2) storage node without --if-due: untouched"

# --- (4) no systemctl: Alpine reloads through rc-service -----------------------
# A PATH holding only the tools the helper needs, so the host's own systemctl is
# not found. Each is a link to the real binary.
mkdir -p "$WORK/nosys"
for t in bash openssl awk cat mktemp cp mv rm chmod chown readlink dirname grep mkdir sed tr date; do
    p="$(command -v "$t" 2>/dev/null)" && ln -sf "$p" "$WORK/nosys/$t"
done
printf '#!/bin/sh\necho "$*" >> "%s"\n' "$SCLOG" > "$WORK/nosys/rc-service"
chmod +x "$WORK/nosys/rc-service"
mkleaf 10; settings nginx; : > "$SCLOG"
PATH="$WORK/nosys" bash "$HELPER" --zone web --if-due >/dev/null 2>&1
check "$(cat "$SCLOG")" "nginx reload" "(4) no systemctl: rc-service reloads nginx"

# --- (c) the installer writes the job -----------------------------------------
error_log="$WORK/error.log"; : > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
PKI_root_dir="$PKI"
FOG_install_type=N
systemctl=yes
: > "$SCLOG"
_installCertRenewalJob "$WORK/root"
check "$?" "0" "(c) _installCertRenewalJob returns 0 on success"
svc="$WORK/root/etc/systemd/system/fog-cert-renew.service"
tmr="$WORK/root/etc/systemd/system/fog-cert-renew.timer"
grep -qx "ExecStart=$PKI/renewal-helper --zone web --if-due" "$svc" 2>/dev/null \
    && ok "(c) service: ExecStart runs renewal-helper --zone web --if-due" \
    || bad "(c) service: wrong or missing ExecStart"
grep -q '^Type=oneshot' "$svc" 2>/dev/null && ok "(c) service: Type=oneshot" || bad "(c) service: not oneshot"
for k in OnCalendar=daily Persistent=true; do
    grep -qx "$k" "$tmr" 2>/dev/null && ok "(c) timer: $k" || bad "(c) timer: missing $k"
done
grep -q '^RandomizedDelaySec=' "$tmr" 2>/dev/null && ok "(c) timer: RandomizedDelaySec" || bad "(c) timer: no RandomizedDelaySec"
grep -qx "enable --now fog-cert-renew.timer" "$SCLOG" && ok "(c) timer is enabled and started" \
    || bad "(c) timer was not enabled (log: $(cat "$SCLOG"))"

systemctl=no; FOG_os_id=3
_installCertRenewalJob "$WORK/alp"
grep -q "renewal-helper --zone web --if-due" "$WORK/alp/etc/periodic/daily/fog-cert-renew" 2>/dev/null \
    && [[ -x $WORK/alp/etc/periodic/daily/fog-cert-renew ]] \
    && ok "(c) Alpine: executable /etc/periodic/daily script" || bad "(c) Alpine: periodic script missing"
FOG_os_id=2
_installCertRenewalJob "$WORK/cron"
grep -q "renewal-helper --zone web --if-due" "$WORK/cron/etc/cron.daily/fog-cert-renew" 2>/dev/null \
    && [[ -x $WORK/cron/etc/cron.daily/fog-cert-renew ]] \
    && ok "(c) other: executable /etc/cron.daily script" || bad "(c) other: cron.daily script missing"

FOG_install_type=S
_installCertRenewalJob "$WORK/node"; rc=$?
check "$rc" "0" "(2) storage node: _installCertRenewalJob returns 0"
# #2592: a node renews through the same daily job.
grep -q "renewal-helper --zone web --if-due" "$WORK/node/etc/cron.daily/fog-cert-renew" 2>/dev/null \
    && [[ -x $WORK/node/etc/cron.daily/fog-cert-renew ]] && ok "(2) storage node: the job is installed" || bad "(2) storage node: no job installed"
FOG_install_type=N

systemctl=yes
_removeCertRenewalJob "$WORK/root"
[[ ! -e $svc && ! -e $tmr ]] && ok "(c) uninstall removes the units" || bad "(c) uninstall left the units"
systemctl=no
_removeCertRenewalJob "$WORK/alp"; _removeCertRenewalJob "$WORK/cron"
[[ ! -e $WORK/alp/etc/periodic/daily/fog-cert-renew && ! -e $WORK/cron/etc/cron.daily/fog-cert-renew ]] \
    && ok "(c) uninstall removes the scripts" || bad "(c) uninstall left a script"

echo
echo "passed: $PASS, failed: $FAIL"
[[ $FAIL -eq 0 ]]
