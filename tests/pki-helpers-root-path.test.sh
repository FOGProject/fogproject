#!/bin/bash
#
# fog-offline-ca-key and fog-mint-web-ca find the root after #2336.
#
#   tests/pki-helpers-root-path.test.sh
#
# Both helpers source .fogsettings and used to find the root certificate as
# ${rootCAPem:-${sslpath}/CA/.fogCA.pem}. GH-1120 renamed those keys
# (PKI_root_ca_cert, PKI_client_cert_dir) and strips the old spellings, so on a
# current .fogsettings both were empty and the helpers looked in
# $fogprogramdir/snapins/ssl/CA -- which #2336 retires. The order now is:
#
#   1. PKI_root_ca_cert, as the installer records it;
#   2. the root zone, pki/root/ca/.fogCA.pem;
#   3. $fogprogramdir/snapins/ssl/CA/.fogCA.pem, for a server not yet upgraded.
#
# Runs copies of the real scripts as uid 0 in a user namespace (both refuse to
# run as anyone else), with CONF pointed at a fixture .fogsettings and
# $fogprogramdir at a scratch tree. If unprivileged user namespaces are
# unavailable the test SKIPS.
#
# Needs openssl. No install, no network, no real root.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
OFFLINE="$REPO/packages/pki/fog-offline-ca-key"
MINT="$REPO/packages/pki/fog-mint-web-ca"

[[ -f $OFFLINE && -f $MINT ]] || { echo "ERROR: the PKI helpers were not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }
if ! unshare -r true >/dev/null 2>&1; then
    echo "  SKIP  unprivileged user namespaces unavailable; the helpers must run as root"
    exit 0
fi

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has() { [[ "$1" == *"$2"* ]] && ok "$3" || bad "$3 (no '$2' in: $1)"; }

# A copy of the helper that reads $1 as its .fogsettings. Only the CONF line
# differs from the shipped script.
helperCopy() {
    local src="$1" dst="$2" conf="$3" line
    : > "$dst"
    while IFS= read -r line || [[ -n $line ]]; do
        [[ $line == 'CONF="/opt/fog/.fogsettings"' ]] && line="CONF=\"$conf\""
        printf '%s\n' "$line" >> "$dst"
    done < "$src"
    grep -q "^CONF=\"$conf\"$" "$dst" || { echo "ERROR: no CONF line in $src" >&2; exit 1; }
}
# A root CA certificate and key at $1 and $2.
mkroot() {
    mkdir -p "$(dirname "$1")" "$(dirname "$2")"
    openssl req -x509 -new -nodes -newkey rsa:2048 -sha256 -days 30 -subj "/CN=$3" \
        -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign" \
        -keyout "$2" -out "$1" >/dev/null 2>&1
}
# A scratch server. $1 names it; PKI_root_ca_cert/PKI_root_ca_key are $2/$3.
newserver() {
    T="$WORK/$1"
    PROG="$T/opt/fog"
    PKIROOT="$T/etc/fog/pki"
    mkdir -p "$PROG" "$PKIROOT/root/ca"
    cat > "$T/fogsettings" <<EOF
PKI_root_dir='$PKIROOT'
PKI_root_ca_cert='$2'
PKI_root_ca_key='$3'
EOF
    helperCopy "$OFFLINE" "$T/fog-offline-ca-key" "$T/fogsettings"
    helperCopy "$MINT" "$T/fog-mint-web-ca" "$T/fogsettings"
}
run() {
    out=$(unshare -r env fogprogramdir="$PROG" "$@" 2>&1)
    rc=$?
}

echo "pki helpers root path:"

# --- A. nothing recorded, the root in the root zone --------------------------
newserver zone "" ""
mkroot "$PKIROOT/root/ca/.fogCA.pem" "$PKIROOT/root/ca/.fogCA.key" "Zone Root"
run OUTDIR="$T/out" bash "$T/fog-mint-web-ca" fog2.lan 10.0.0.2
is "$rc" "0" "zone: fog-mint-web-ca finds the root"
has "$out" "Issued: CN=FOG Web CA - fog2.lan" "zone: ...and issues the Web CA"
run bash "$T/fog-offline-ca-key" "$T/vault"
is "$rc" "0" "zone: fog-offline-ca-key finds the root"
has "$out" "$PKIROOT/root/ca/.fogCA.pem" "zone: ...and names the root-zone certificate"
[[ -f $T/vault/.fogCA.key && ! -e $PKIROOT/root/ca/.fogCA.key ]] \
    && ok "zone: the key moved to the vault" || bad "zone: the key did not move"

# --- B. the recorded root wins ----------------------------------------------
newserver recorded "$WORK/recorded/srv/my-root.pem" "$WORK/recorded/srv/my-root.key"
mkroot "$T/srv/my-root.pem" "$T/srv/my-root.key" "Recorded Root"
mkroot "$PKIROOT/root/ca/.fogCA.pem" "$PKIROOT/root/ca/.fogCA.key" "Zone Root"
run OUTDIR="$T/out" bash "$T/fog-mint-web-ca" fog2.lan 10.0.0.2
is "$rc" "0" "recorded: fog-mint-web-ca runs"
tar -xzf "$T/out/fog2-webca.tar.gz" -C "$T/out" fog-root.pem 2>/dev/null
is "$(openssl x509 -in "$T/out/fog-root.pem" -noout -subject 2>/dev/null)" "subject=CN=Recorded Root" \
    "recorded: fog-mint-web-ca signs with the recorded root"
run bash "$T/fog-offline-ca-key" "$T/vault"
is "$rc" "0" "recorded: fog-offline-ca-key runs"
[[ -f $T/vault/my-root.key && -f $PKIROOT/root/ca/.fogCA.key ]] \
    && ok "recorded: the recorded key moved, the zone key did not" \
    || bad "recorded: the wrong key moved"

# --- C. a server not yet upgraded past #2336 --------------------------------
newserver legacy "" ""
mkdir -p "$PROG/snapins/ssl/CA"
mkroot "$PROG/snapins/ssl/CA/.fogCA.pem" "$PKIROOT/root/ca/.fogCA.key" "Legacy Root"
run bash "$T/fog-offline-ca-key" "$T/vault"
is "$rc" "0" "legacy: fog-offline-ca-key finds the root in \$snapindir/ssl/CA"
has "$out" "$PROG/snapins/ssl/CA/.fogCA.pem" "legacy: ...and names it"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
