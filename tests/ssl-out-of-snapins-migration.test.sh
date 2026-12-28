#!/bin/bash
#
# Guards the move of per-server SSL material out of the snapin folder (#2336).
#
#   tests/ssl-out-of-snapins-migration.test.sh
#
# $snapindir/ssl held the REAL root certificate (CA/.fogCA.pem), its serial
# and root.cnf, plus symlinks into the PKI tree: the client compat links and
# the Web CA links. The snapin folder is where snapins are uploaded to and
# copied from, and --purge-snapins deleted the root certificate with it.
#
# What has to hold:
#
#   1. The root certificate's BYTES never change. Every fog-client pinned it.
#   2. The serial moves with it, so the next certificate the root signs does
#      not reuse a serial number.
#   3. ${PKI_client_cert_dir} moves to the client zone only when it names the
#      old default. An admin's -c/--ssl-path is kept.
#   4. A root the admin keeps elsewhere is not moved, and two different roots
#      are not resolved by the installer.
#   5. FOG's own links go; the admin's files stay, and the run names them.
#   6. A second run changes nothing.
#   7. A fresh install creates nothing under the snapin folder.
#   8. A storage node whose certificate does not pair with its key is warned,
#      and nothing is re-issued.
#   9. A run that stopped after the move, with .fogsettings still naming the
#      old path, finds the moved root. It does not mint a new one.
#  10. An admin's symlink in $snapindir/ssl/CA to a root elsewhere is kept, and
#      the record names the link's target.
#  11. A root key with no root certificate anywhere stops the install. Only
#      --recreate-CA mints over it.
#  12. A -c/--ssl-path inside $snapindir gives up its root to the root zone. A
#      -c path outside $snapindir keeps its root.
#
# Drives the helpers in the order createSSLCA calls them, as
# tests/client-zone-migration.test.sh does.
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
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has() { [[ "$1" == *"$2"* ]] && ok "$3" || bad "$3 (no '$2' in: $1)"; }

error_log="$WORK/error.log"
: > "$error_log"

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }

apacheuser="$(id -un)"
sum() { sha256sum < "$1" 2>/dev/null; }

# A fresh tree per scenario, so one case cannot leak into the next.
newtree() {
    fogprogramdir="$WORK/$1/opt/fog"
    # The tree lives at /etc/fog/pki on a real install. Point it inside the
    # scratch $fogprogramdir, as tests/client-zone-migration.test.sh does.
    PKI_root_dir="$fogprogramdir/pki"
    snapindir="$fogprogramdir/snapins"
    LEG="$snapindir/ssl"
    ZROOT="$PKI_root_dir/root/ca"
    ZCLIENT="$PKI_root_dir/client"
    PKI_client_cert_dir=""
    PKI_root_ca_cert=""
    PKI_root_ca_key=""
    PKI_web_ca_cert=""
    PKI_web_ca_key=""
    PKI_client_encrypt_key=""
    PKI_client_encrypt_cert=""
    FOG_install_type="N"
    recreateCA=""
    recreateKeys=""
    rootCAKeyOffline=0
    mkdir -p "$snapindir"
}
# What current dev-branch leaves on a server: the real root certificate,
# serial and root.cnf in $snapindir/ssl/CA, the root key and a canonical link in
# the root zone, the comm keypair in the client zone with compat links in
# $snapindir/ssl, and the Web CA links in CA/ and CA/web/.
seedLegacy() {
    mkdir -p "$LEG/CA/web" "$ZROOT" "$ZCLIENT/leaf" "$PKI_root_dir/web/ca"
    openssl req -x509 -new -nodes -newkey rsa:2048 -sha256 -days 30 \
        -subj "/CN=FOG Server CA" -keyout "$ZROOT/.fogCA.key" -out "$LEG/CA/.fogCA.pem" \
        >>"$error_log" 2>&1
    echo 1000 > "$LEG/CA/.fogCA.srl"
    echo "[ req ] # root.cnf" > "$LEG/CA/root.cnf"
    ln -s "$LEG/CA/.fogCA.pem" "$ZROOT/.fogCA.pem"
    openssl genrsa -out "$ZCLIENT/leaf/.srvprivate.key" 2048 >>"$error_log" 2>&1
    openssl req -new -key "$ZCLIENT/leaf/.srvprivate.key" -subj "/CN=10.0.0.5" \
        -out "$ZCLIENT/leaf/fog.csr" >>"$error_log" 2>&1
    openssl x509 -req -in "$ZCLIENT/leaf/fog.csr" -CA "$LEG/CA/.fogCA.pem" \
        -CAkey "$ZROOT/.fogCA.key" -set_serial 7 -days 30 \
        -out "$ZCLIENT/leaf/.srvpublic.crt" >>"$error_log" 2>&1
    ln -s "$ZCLIENT/leaf/.srvprivate.key" "$LEG/.srvprivate.key"
    ln -s "$ZCLIENT/leaf/.srvpublic.crt" "$LEG/.srvpublic.crt"
    echo "web-ca-key" > "$PKI_root_dir/web/ca/.fogWebCA.key"
    echo "web-ca-pem" > "$PKI_root_dir/web/ca/.fogWebCA.pem"
    for d in CA CA/web; do
        ln -s "$PKI_root_dir/web/ca/.fogWebCA.key" "$LEG/$d/.fogWebCA.key"
        ln -s "$PKI_root_dir/web/ca/.fogWebCA.pem" "$LEG/$d/.fogWebCA.pem"
    done
    PKI_root_ca_cert="$LEG/CA/.fogCA.pem"
    PKI_root_ca_key="$ZROOT/.fogCA.key"
    PKI_client_cert_dir="$LEG"
    PKI_client_encrypt_key="$ZCLIENT/leaf/.srvprivate.key"
    PKI_client_encrypt_cert="$ZCLIENT/leaf/.srvpublic.crt"
}
# The createSSLCA steps this change touches, in createSSLCA's order. Prints
# what the run prints.
runPass() {
    _resolveSslPath
    _resolveRootCA
    _separateCommKey
    _resolveClientLeafPaths
    _retireSnapinSsl
    _linkClientLeafCompat
}
# runPass in THIS shell, its output in $out. A $(runPass) would run it in a
# subshell, and every record it sets would be lost.
pass() {
    runPass > "$WORK/out.txt" 2>&1
    out=$(cat "$WORK/out.txt")
}
# runPass in a subshell, for a case where the run may stop the install with
# exit. $rc is its status, $out its output, $rec the root record it ended on.
subpass() {
    rm -f "$WORK/rec"
    ( runPass; printf '%s' "${PKI_root_ca_cert}" > "$WORK/rec" ) > "$WORK/out.txt" 2>&1
    rc=$?
    out=$(cat "$WORK/out.txt")
    rec=$(cat "$WORK/rec" 2>/dev/null)
}

echo "ssl out of snapins migration:"

# --- A. an upgrade from current dev-branch ----------------------------------
newtree upgrade
seedLegacy
rootsum=$(sum "$LEG/CA/.fogCA.pem")
pass
[[ -f $ZROOT/.fogCA.pem && ! -L $ZROOT/.fogCA.pem ]] \
    && ok "upgrade: the root certificate is a real file in the root zone" \
    || bad "upgrade: the root certificate is not a real file in pki/root/ca"
is "$(sum "$ZROOT/.fogCA.pem")" "$rootsum" "upgrade: the root certificate bytes are IDENTICAL"
is "$(stat -c '%a' "$ZROOT/.fogCA.pem")" "644" "upgrade: the root certificate is 0644"
is "${PKI_root_ca_cert}" "$ZROOT/.fogCA.pem" "upgrade: PKI_root_ca_cert names the root zone"
is "${PKI_root_ca_key}" "$ZROOT/.fogCA.key" "upgrade: PKI_root_ca_key names the root zone"
is "$(cat "$ZROOT/.fogCA.srl" 2>/dev/null)" "1000" "upgrade: the serial moved with the root"
is "$(cat "$ZROOT/root.cnf" 2>/dev/null)" "[ req ] # root.cnf" "upgrade: root.cnf moved with the root"
is "${PKI_client_cert_dir}" "$fogprogramdir/pki/client" "upgrade: PKI_client_cert_dir is the client zone"
[[ -L $ZCLIENT/.srvprivate.key && -L $ZCLIENT/.srvpublic.crt ]] \
    && ok "upgrade: the compat links are in the client zone" \
    || bad "upgrade: no compat links in the client zone"
is "$(readlink -f "$ZCLIENT/.srvprivate.key")" "$(readlink -f "$ZCLIENT/leaf/.srvprivate.key")" \
    "upgrade: .srvprivate.key resolves to the leaf key"
is "$(readlink -f "$ZCLIENT/.srvpublic.crt")" "$(readlink -f "$ZCLIENT/leaf/.srvpublic.crt")" \
    "upgrade: .srvpublic.crt resolves to the leaf certificate"
[[ ! -e $LEG && ! -L $LEG ]] \
    && ok "upgrade: \$snapindir/ssl is gone" \
    || bad "upgrade: \$snapindir/ssl is still there: $(find "$LEG" 2>/dev/null | tr '\n' ' ')"
is "$out" "" "upgrade: nothing to report"
openssl verify -trusted "${PKI_root_ca_cert}" "$ZCLIENT/leaf/.srvpublic.crt" >/dev/null 2>&1 \
    && ok "upgrade: the comm certificate still verifies against the moved root" \
    || bad "upgrade: the comm certificate does not verify against the moved root"
# The next certificate the root signs takes the next serial, not 1 again.
openssl req -new -nodes -newkey rsa:2048 -subj "/CN=next" -keyout "$WORK/next.key" \
    -out "$WORK/next.csr" >>"$error_log" 2>&1
openssl x509 -req -in "$WORK/next.csr" -CA "${PKI_root_ca_cert}" -CAkey "${PKI_root_ca_key}" \
    -CAcreateserial -days 1 -out "$WORK/next.pem" >>"$error_log" 2>&1
is "$(openssl x509 -in "$WORK/next.pem" -noout -serial 2>/dev/null)" "serial=1001" \
    "upgrade: the next certificate the root signs continues the moved serial"

# --- B. a second run --------------------------------------------------------
before=$(cd "$fogprogramdir" && find . -printf '%p %y %l\n' | sort)
pass
after=$(cd "$fogprogramdir" && find . -printf '%p %y %l\n' | sort)
is "$after" "$before" "second run: the tree is unchanged"
is "$out" "" "second run: nothing to report"
is "$(sum "$ZROOT/.fogCA.pem")" "$rootsum" "second run: the root certificate bytes are unchanged"

# --- C. the admin's own files in $snapindir/ssl ------------------------------
newtree leftovers
seedLegacy
echo "an-admins-snapin-cert" > "$LEG/snapin-upload.crt"
pass
is "$(cat "$LEG/snapin-upload.crt" 2>/dev/null)" "an-admins-snapin-cert" "leftovers: the admin's file is kept"
has "$out" "$LEG still holds files that FOG did not put there" "leftovers: the run names the directory"
has "$out" "snapin-upload.crt" "leftovers: ...and the file"
links=$(find "$LEG" -type l 2>/dev/null)
is "$links" "" "leftovers: none of FOG's links are left in it"
[[ ! -e $LEG/CA ]] && ok "leftovers: the emptied CA/ directory is removed" \
    || bad "leftovers: CA/ is still there"

# --- D. a root the admin keeps outside FOG's tree ---------------------------
newtree adminroot
seedLegacy
mkdir -p "$WORK/adminroot/etc/pki"
openssl req -x509 -new -nodes -newkey rsa:2048 -sha256 -days 30 -subj "/CN=Admin Root" \
    -keyout "$WORK/adminroot/etc/pki/root.key" -out "$WORK/adminroot/etc/pki/root.pem" \
    >>"$error_log" 2>&1
adminsum=$(sum "$WORK/adminroot/etc/pki/root.pem")
oldsum=$(sum "$LEG/CA/.fogCA.pem")
PKI_root_ca_cert="$WORK/adminroot/etc/pki/root.pem"
pass
is "${PKI_root_ca_cert}" "$WORK/adminroot/etc/pki/root.pem" "admin root: the record is kept"
is "$(sum "$WORK/adminroot/etc/pki/root.pem")" "$adminsum" "admin root: the admin's file is untouched"
is "$(readlink -f "$ZROOT/.fogCA.pem")" "$(readlink -f "$WORK/adminroot/etc/pki/root.pem")" \
    "admin root: the canonical name links to it"
# The record decides. The old file in $snapindir/ssl/CA is not the root this
# server uses, so it is not moved, and the run lists it.
is "$(sum "$LEG/CA/.fogCA.pem")" "$oldsum" "admin root: the unused old root file stays where it was"
has "$out" "CA/.fogCA.pem" "admin root: ...and the run names it"

# --- E. two different roots -------------------------------------------------
newtree tworoots
seedLegacy
rm -f "$ZROOT/.fogCA.pem"
openssl req -x509 -new -nodes -newkey rsa:2048 -days 30 -subj "/CN=Other Root" \
    -keyout "$WORK/other.key" -out "$ZROOT/.fogCA.pem" >>"$error_log" 2>&1
othersum=$(sum "$ZROOT/.fogCA.pem")
oldsum=$(sum "$LEG/CA/.fogCA.pem")
pass
has "$out" "Two different root certificates exist" "two roots: the run says so"
is "${PKI_root_ca_cert}" "$LEG/CA/.fogCA.pem" "two roots: the record keeps the root it named"
is "$(sum "$LEG/CA/.fogCA.pem")" "$oldsum" "two roots: the recorded root is not moved"
is "$(sum "$ZROOT/.fogCA.pem")" "$othersum" "two roots: the other one is not overwritten"

# --- F. a run interrupted after the copy -------------------------------------
newtree interrupted
seedLegacy
rootsum=$(sum "$LEG/CA/.fogCA.pem")
rm -f "$ZROOT/.fogCA.pem"
cp "$LEG/CA/.fogCA.pem" "$ZROOT/.fogCA.pem"
pass
is "${PKI_root_ca_cert}" "$ZROOT/.fogCA.pem" "interrupted: the identical copy is adopted"
[[ ! -e $LEG/CA/.fogCA.pem ]] && ok "interrupted: the old copy is removed" \
    || bad "interrupted: the old copy is still in \$snapindir/ssl/CA"
is "$(sum "$ZROOT/.fogCA.pem")" "$rootsum" "interrupted: the root bytes are unchanged"

# --- F2. a copy that does not match ------------------------------------------
# A full disk, a failing device: the copy comes out different. The sha256
# check is what keeps that from replacing the root every client pinned.
newtree badcopy
seedLegacy
rootsum=$(sum "$LEG/CA/.fogCA.pem")
cp() { command cp "$@"; local last="${*: -1}"; echo "corrupt" >> "$last"; }
pass
unset -f cp
has "$out" "Could not copy the root certificate" "bad copy: the run says so"
is "${PKI_root_ca_cert}" "$LEG/CA/.fogCA.pem" "bad copy: the record keeps the old path"
is "$(sum "$LEG/CA/.fogCA.pem")" "$rootsum" "bad copy: the original is not removed"
is "$(readlink -f "$ZROOT/.fogCA.pem")" "$(readlink -f "$LEG/CA/.fogCA.pem")" \
    "bad copy: the canonical name is a link to the original again"

# --- G. an admin's -c/--ssl-path --------------------------------------------
newtree custom
seedLegacy
PKI_client_cert_dir="$WORK/custom/srv/fog-ssl"
pass
is "${PKI_client_cert_dir}" "$WORK/custom/srv/fog-ssl" "custom -c: the admin's directory is kept"
is "$(readlink -f "$WORK/custom/srv/fog-ssl/.srvprivate.key")" \
    "$(readlink -f "$ZCLIENT/leaf/.srvprivate.key")" "custom -c: the compat link is made there"
[[ ! -e $LEG ]] && ok "custom -c: \$snapindir/ssl is still retired" \
    || bad "custom -c: \$snapindir/ssl is still there"

# --- H. a fresh install -----------------------------------------------------
newtree fresh
pass
[[ -f $ZROOT/.fogCA.pem && ! -L $ZROOT/.fogCA.pem ]] \
    && ok "fresh: the root is minted in the root zone" \
    || bad "fresh: no root certificate in pki/root/ca"
[[ -f $ZROOT/root.cnf ]] && ok "fresh: root.cnf is written beside it" \
    || bad "fresh: no root.cnf in pki/root/ca"
is "${PKI_root_ca_cert}" "$ZROOT/.fogCA.pem" "fresh: PKI_root_ca_cert names the root zone"
is "${PKI_client_cert_dir}" "$fogprogramdir/pki/client" "fresh: PKI_client_cert_dir is the client zone"
is "$(ls -A "$snapindir")" "" "fresh: nothing is created under the snapin folder"

# --- I. a storage node whose certificate does not pair with its key ---------
newtree node
seedLegacy
FOG_install_type="S"
openssl genrsa -out "$ZCLIENT/leaf/.srvprivate.key" 2048 >>"$error_log" 2>&1
certsum=$(sum "$ZCLIENT/leaf/.srvpublic.crt")
{ runPass; _createCommLeaf; } > "$WORK/out.txt" 2>&1
out=$(cat "$WORK/out.txt")
has "$out" "does not match" "node: the mismatch is reported"
is "$(sum "$ZCLIENT/leaf/.srvpublic.crt")" "$certsum" "node: the certificate is not re-issued"
[[ -z $(compgen -G "$ZCLIENT/leaf/.srvpublic.crt.*") ]] \
    && ok "node: nothing was moved aside for a re-issue" \
    || bad "node: the certificate was moved aside"

# --- J. stopped after the move, before .fogsettings was written --------------
# Run 1 moves the root. The record on disk still names $snapindir/ssl/CA,
# because writeUpdateFile never ran. Run 2 must find the moved root.
newtree stopped
seedLegacy
rootsum=$(sum "$LEG/CA/.fogCA.pem")
keysum=$(sum "$ZROOT/.fogCA.key")
pass
PKI_root_ca_cert="$LEG/CA/.fogCA.pem"
PKI_client_cert_dir="$LEG"
subpass
is "$rc" "0" "stopped: the second run completes"
is "$rec" "$ZROOT/.fogCA.pem" "stopped: the record names the moved root"
is "$(sum "$ZROOT/.fogCA.key")" "$keysum" "stopped: the root key is not replaced"
is "$(sum "$ZROOT/.fogCA.pem")" "$rootsum" "stopped: the root certificate is not replaced"

# --- K. an admin's link in $snapindir/ssl/CA to a root elsewhere -------------
newtree adminlink
seedLegacy
ADM="$WORK/adminlink/etc/pki"
mkdir -p "$ADM"
mv "$LEG/CA/.fogCA.pem" "$ADM/root.pem"
ln -s "$ADM/root.pem" "$LEG/CA/.fogCA.pem"
rootsum=$(sum "$ADM/root.pem")
keysum=$(sum "$ZROOT/.fogCA.key")
pass
is "${PKI_root_ca_cert}" "$ADM/root.pem" "admin link: the record names the link's target"
[[ -L $LEG/CA/.fogCA.pem ]] && ok "admin link: the admin's link is kept" \
    || bad "admin link: the admin's link was removed"
has "$out" "CA/.fogCA.pem" "admin link: ...and the run names it"
subpass
is "$rc" "0" "admin link: the second run completes"
is "$rec" "$ADM/root.pem" "admin link: the second run keeps the record"
is "$(sum "$ZROOT/.fogCA.key")" "$keysum" "admin link: the root key is not replaced"
is "$(sum "$ADM/root.pem")" "$rootsum" "admin link: the admin's root is untouched"

# --- L. a root key with no root certificate anywhere -------------------------
newtree orphankey
mkdir -p "$ZROOT"
openssl genrsa -out "$ZROOT/.fogCA.key" 2048 >>"$error_log" 2>&1
keysum=$(sum "$ZROOT/.fogCA.key")
subpass
[[ $rc -ne 0 ]] && ok "orphan key: the install stops" || bad "orphan key: the install went on (rc 0)"
has "$out" "$ZROOT/.fogCA.key" "orphan key: the message names the key"
has "$out" "--recreate-CA" "orphan key: ...and --recreate-CA"
is "$(sum "$ZROOT/.fogCA.key")" "$keysum" "orphan key: the key bytes are unchanged"
[[ ! -e $ZROOT/.fogCA.pem ]] && ok "orphan key: no root is minted" \
    || bad "orphan key: a root was minted"
recreateCA=yes
subpass
is "$rc" "0" "orphan key, --recreate-CA: the run completes"
[[ -f $ZROOT/.fogCA.pem ]] && ok "orphan key, --recreate-CA: a new root is minted" \
    || bad "orphan key, --recreate-CA: no root was minted"
[[ $(sum "$ZROOT/.fogCA.key") != "$keysum" ]] && ok "orphan key, --recreate-CA: the key is new" \
    || bad "orphan key, --recreate-CA: the key was not replaced"

# --- M. a -c/--ssl-path inside $snapindir -----------------------------------
newtree insidec
seedLegacy
C="$snapindir/my-ssl"
mkdir -p "$C/CA"
mv "$LEG/CA/.fogCA.pem" "$LEG/CA/.fogCA.srl" "$LEG/CA/root.cnf" "$C/CA/"
rm -f "$ZROOT/.fogCA.pem"
ln -s "$C/CA/.fogCA.pem" "$ZROOT/.fogCA.pem"
rootsum=$(sum "$C/CA/.fogCA.pem")
PKI_root_ca_cert="$C/CA/.fogCA.pem"
PKI_client_cert_dir="$C"
pass
[[ -f $ZROOT/.fogCA.pem && ! -L $ZROOT/.fogCA.pem ]] \
    && ok "inside -c: the root is a real file in the root zone" \
    || bad "inside -c: the root is not a real file in pki/root/ca"
is "$(sum "$ZROOT/.fogCA.pem")" "$rootsum" "inside -c: the root bytes are IDENTICAL"
is "${PKI_root_ca_cert}" "$ZROOT/.fogCA.pem" "inside -c: the record names the root zone"
is "$(cat "$ZROOT/.fogCA.srl" 2>/dev/null)" "1000" "inside -c: the serial moved with the root"
[[ ! -e $C/CA ]] && ok "inside -c: nothing is left in its CA/" \
    || bad "inside -c: $C/CA is still there"

# --- M2. a -c/--ssl-path outside $snapindir keeps its root -------------------
newtree outsidec
seedLegacy
C="$WORK/outsidec/srv/fog-ssl"
mkdir -p "$C/CA"
mv "$LEG/CA/.fogCA.pem" "$C/CA/"
rm -f "$ZROOT/.fogCA.pem"
ln -s "$C/CA/.fogCA.pem" "$ZROOT/.fogCA.pem"
rootsum=$(sum "$C/CA/.fogCA.pem")
PKI_root_ca_cert="$C/CA/.fogCA.pem"
PKI_client_cert_dir="$C"
pass
is "${PKI_root_ca_cert}" "$C/CA/.fogCA.pem" "outside -c: the record is kept"
is "$(sum "$C/CA/.fogCA.pem")" "$rootsum" "outside -c: the root stays where it was"
[[ -L $ZROOT/.fogCA.pem ]] && ok "outside -c: the canonical name is a link to it" \
    || bad "outside -c: the canonical name is not a link"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
