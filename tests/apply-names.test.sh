#!/bin/bash
#
# lib/common/apply-names.sh: the root wrapper that FOGNetworkServices runs to
# issue the web leaf again for the server names in .fognetwork.
#
#   tests/apply-names.test.sh
#
# #2313, DNS change 2. The wrapper runs the installer's own _createWebLeaf()
# and friends outside the installer, then gates on `openssl verify` of the NEW
# leaf. What is pinned, against a REAL throwaway PKI (a root and a Web CA with
# DNS nameConstraints, made by the installer's own createWebIntermediateCA, in
# a temporary tree) and not against stubs of openssl:
#
#   - a name the Web CA permits: applied, and the leaf verifies and carries it
#   - a name outside the CA's constraints: refused (exit 5), and EVERY file the
#     script changed is put back, byte for byte; the text names the name, the
#     bases the CA permits, and that only the installer can make a new CA, and
#     it names no installer flag
#   - a publicly trusted or external leaf: refused (exit 4), nothing changed
#   - a verify that fails after the leaf was written: the old files come back
#   - a removal drops the name from the leaf
#   - the script takes no argument and drops the ones it is given
#   - the loader refuses a glob value of NET_extra_server_names
#
# The functions file is the REAL lib/common/functions.sh, copied into a
# temporary install tree. Only doOSSpecificIncludes() is replaced (it writes
# /etc); it points etcconf at a vhost file with a FOG managed block.
# FOG_APPLY points at another copy of the script: to red-proof a gate, put a
# copy with the gate removed there and watch the check fail. FOG_FUNCS does the
# same for the functions file.
#
# Data goes in a temporary directory (mktemp -d); set FOG_TEST_WORK to a
# directory to put it under another one. No network, no root, no install.
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="${FOG_FUNCS:-$REPO/lib/common/functions.sh}"
APPLY="${FOG_APPLY:-$REPO/lib/common/apply-names.sh}"
CONFIG="$REPO/lib/common/config.sh"
[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
[[ -f $APPLY ]] || { echo "ERROR: $APPLY not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }

PASS=0
FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()    { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ $1 == *"$2"* ]] && ok "$3" || bad "$3 (not found: '$2' in '$1')"; }
hasnt() { [[ $1 != *"$2"* ]] && ok "$3" || bad "$3 (unexpectedly present: '$2')"; }

ROOT="${FOG_TEST_WORK:-${TMPDIR:-/tmp}}"
mkdir -p "$ROOT" || { echo "ERROR: cannot make $ROOT" >&2; exit 1; }
WORK="$(mktemp -d "$ROOT/apply-names.XXXXXX")" || exit 1
trap 'rm -rf "$WORK"' EXIT
FOG="$WORK/fog"
VHOST="$WORK/vhost.conf"

# ---- A real PKI, made once, by the installer's own functions --------------------
# One pass of the Web zone in createSSLCA()'s order. A subshell: the installer's
# functions set many globals, and the dump at the end is what .fogsettings gets.
mkpki() {
    (
        error_log="$WORK/mkpki.log"
        : > "$error_log"
        # shellcheck source=/dev/null
        . "$FUNCS" >/dev/null 2>&1
        dots() { :; }
        errorStat() { :; }
        setSELinuxContext() { :; }
        diffconfig() { :; }
        ip() { :; }
        exitFail=1
        fogprogramdir="$FOG"
        PKI_root_dir="$FOG/pki"
        snapindir="$FOG/snapins"
        PKI_client_cert_dir="$snapindir/ssl"
        webdirdest="$WORK/var/www/fog"
        DB_backup_path="$WORK/backups"
        version="1.6.0-test"
        apacheuser="$(id -un)"
        PKI_sb_enabled=1
        recreateKeys=no
        recreateCA=no
        externalca=no
        reissueWebCA=0
        timestamp="1700000000"
        mkdir -p "${PKI_client_cert_dir}/CA" "$webdirdest" "$DB_backup_path"
        NET_hostname="fogserver.test.local"
        PKI_allowed_domain_names="test.local"
        PKI_san_dns_names=""
        PKI_internal_subnets="10.255.22.2/32"
        NET_fog_server_ip="10.255.22.2"
        PKI_san_ip_addresses="10.255.22.2"
        certip="10.255.22.2"
        _resolveSslPath
        _resolveRootCA
        _relocatePkiConf
        _writePkiNameConfs
        createWebIntermediateCA >/dev/null 2>&1
        _dropUncoveredIp6Sans >/dev/null 2>&1
        _resolveWebLeafPaths
        _createWebLeaf >/dev/null 2>&1
        {
            echo "## test"
            echo "FOG_os_id='1'"
            echo "FOG_os_name='Ubuntu'"
            echo "FOG_installed=1"
            for v in $(compgen -v | grep -E '^PKI_'); do
                printf "%s='%s'\n" "$v" "${!v}"
            done
            for v in NET_hostname NET_fog_server_ip PKI_allowed_domain_names snapindir webdirdest; do
                printf "%s='%s'\n" "$v" "${!v}"
            done
        } > "$FOG/.fogsettings"
    )
}

# A fresh install tree around a fresh PKI. $1 is what to append to
# .fognetwork. The vhost is a managed block with one old name in it.
makeTree() {
    rm -rf "$FOG"
    mkdir -p "$FOG/lib/common" "$FOG/utils" "$FOG/log"
    cp "$FUNCS" "$FOG/lib/common/functions.sh"
    cp "$CONFIG" "$FOG/lib/common/config.sh"
    cp "$APPLY" "$FOG/lib/common/apply-names.sh"
    chmod 755 "$FOG/lib/common/apply-names.sh"
    # doOSSpecificIncludes writes /etc and reads the distro config. The stub
    # sets only what the wrapper names: the vhost file and the engine (empty,
    # so no web server is tested or reloaded).
    cat >> "$FOG/lib/common/functions.sh" <<EOF

# ---- test stub: the real function reads the distro config ----
echo "\$#" > "$WORK/sourced-argc"
doOSSpecificIncludes() {
    etcconf="$VHOST"
    WEB_server_engine=""
    return 0
}
# A switch for the SAN read-back test: with the marker file, _createWebLeaf
# succeeds and keeps the old leaf (as a stamp match would), so the new names
# are not in it.
eval "\$(declare -f _createWebLeaf | sed '1s/^_createWebLeaf/_createWebLeaf_real/')"
_createWebLeaf() {
    [[ -e "$WORK/skipleaf" ]] && return 0
    _createWebLeaf_real "\$@"
}
EOF
    # Every tree has the same inputs, and a new root CA is an RSA-4096 key. So
    # the first call makes the PKI, and each later call gets a copy of it as
    # it was before any test touched it.
    if [[ ! -d $WORK/pki-master ]]; then
        mkpki || { echo "ERROR: could not make the test PKI" >&2; tail -n 20 "$WORK/mkpki.log" >&2; exit 1; }
        mkdir "$WORK/pki-master"
        cp -a "$FOG" "$WORK/pki-master/fog"
        cp -a "$WORK/var" "$WORK/pki-master/var"
    else
        rm -rf "$FOG" "$WORK/var"
        cp -a "$WORK/pki-master/fog" "$FOG"
        cp -a "$WORK/pki-master/var" "$WORK/var"
    fi
    [[ -s $FOG/pki/web/leaf/.webLeaf.pem ]] || { echo "ERROR: the test PKI has no web leaf" >&2; tail -n 20 "$WORK/mkpki.log" >&2; exit 1; }
    printf '## test\n%s\n' "$1" > "$FOG/.fognetwork"
}
# The vhost, written after sourcing the functions so that the managed-block
# markers are the installer's own.
writeVhost() {
    (
        # shellcheck source=/dev/null
        . "$FUNCS" >/dev/null 2>&1
        {
            echo "# an administrator's own block"
            echo "server_name admin.example.net;"
            echo "$FOG_MANAGED_BEGIN"
            echo "    server_name oldname.test.local;"
            echo "$FOG_MANAGED_END"
        } > "$VHOST"
    )
}
runApply() {
    OUT=$(env -i PATH=/usr/bin:/bin HOME="$WORK" fogprogramdir="$FOG" /bin/bash "$FOG/lib/common/apply-names.sh" "$@" 2>&1)
    RC=$?
}
sha() { sha256sum "$1" 2>/dev/null | cut -d' ' -f1; }
leaf="$FOG/pki/web/leaf/.webLeaf.pem"
sans() { openssl x509 -noout -ext subjectAltName -in "$1" 2>/dev/null | tr -d ' \n'; }
# One value of .fogsettings, as the wrapper reads it.
fs() { grep -h "^$1=" "$FOG/.fogsettings" | head -1 | sed "s/^[^=]*='//; s/'\$//"; }
verifies() {
    local chain
    chain="$(fs PKI_web_trust_chain)"
    openssl verify -trusted "$(fs PKI_root_ca_cert)" ${chain:+-untrusted "$chain"} -untrusted "$(fs PKI_web_ca_cert)" "$1" >/dev/null 2>&1
}
# The files the script may change, hashed in one string.
snapshot() {
    local f out=""
    for f in "$FOG"/pki/conf/ca.cnf "$FOG"/pki/conf/req.cnf "$leaf" "$FOG"/pki/web/leaf/.webLeaf.csr \
        "$FOG"/pki/web/leaf/.webLeaf.sans "$FOG"/pki/web/leaf/.webChain.pem "$FOG"/pki/web/leaf/.webFullChain.pem "$VHOST"; do
        out+="$(basename "$f"):$(sha "$f") "
    done
    echo "$out"
}

echo "== a name the Web CA permits =="
makeTree "NET_extra_server_names='alias1.test.local'"
writeVhost
[[ -f $FOG/pki/conf/ca.cnf ]] || { echo "ERROR: no ca.cnf at $FOG/pki/conf; the PKI layout is not what the test assumes" >&2; find "$FOG/pki" -maxdepth 2 | head -20 >&2; exit 1; }
verifies "$leaf" && ok "the starting leaf verifies" || bad "the starting leaf does not verify"
before="$(sha "$leaf")"
runApply --bogus "two words" ';touch /should-not-exist'
is "$RC" "0" "exit status 0"
has "$OUT" "Applied" "it says it applied"
is "$(cat "$WORK/sourced-argc")" "0" "the sourced functions see no argument, though the script was given three"
[[ $(sha "$leaf") != "$before" ]] && ok "the leaf was issued again" || bad "the leaf is unchanged"
verifies "$leaf" && ok "the NEW leaf verifies against the root through the Web CA" || bad "the new leaf does not verify"
has "$(sans "$leaf")" "DNS:alias1.test.local" "the new leaf carries the added name"
has "$(cat "$VHOST")" "alias1.test.local" "the vhost's managed block carries the name"
has "$(cat "$VHOST")" "server_name admin.example.net;" "the administrator's own vhost lines are untouched"
[[ ! -e /should-not-exist ]] && ok "an argument was not run" || bad "an argument was run"
[[ -x $APPLY ]] && ok "the script is executable" || bad "the script is not executable"

echo "== a removal: the list no longer has the name =="
printf '## test\nNET_extra_server_names=%s\n' "''" > "$FOG/.fognetwork"
runApply
is "$RC" "0" "exit status 0"
hasnt "$(sans "$leaf")" "alias1.test.local" "the new leaf no longer carries the removed name"
verifies "$leaf" && ok "and it still verifies" || bad "and it does not verify"

echo "== a name outside the Web CA: refused, and every file put back =="
makeTree "NET_extra_server_names='host.example.org'"
writeVhost
snap="$(snapshot)"
runApply
is "$RC" "5" "exit status 5"
has "$OUT" "does not permit host.example.org" "the text names the name"
has "$OUT" "would not verify" "and says the certificate would not verify"
has "$OUT" "test.local" "and lists the DNS base the CA permits"
has "$OUT" "new Web CA, which only the installer can create" "and says another domain needs a new Web CA from the installer"
hasnt "$OUT" "--" "and names no installer flag"
is "$(snapshot)" "$snap" "every file the script changes is byte for byte as it was (leaf, chains, csr, stamp, ca.cnf, req.cnf, vhost)"
verifies "$leaf" && ok "and the served leaf still verifies" || bad "and the served leaf no longer verifies"

echo "== a name the CA permits next to one it does not: still refused whole =="
makeTree "NET_extra_server_names='ok1.test.local host.example.org'"
writeVhost
snap="$(snapshot)"
runApply
is "$RC" "5" "exit status 5"
has "$OUT" "does not permit host.example.org" "the text names only the refused name"
hasnt "$OUT" "does not permit ok1.test.local" "and not the permitted one"
is "$(snapshot)" "$snap" "nothing changed"

echo "== a leaf FOG does not issue: refused, nothing changed =="
makeTree "NET_extra_server_names='alias1.test.local'"
writeVhost
printf "PKI_web_cert_publicly_trusted='yes'\n" >> "$FOG/.fogsettings"
snap="$(snapshot)"
runApply
is "$RC" "4" "a publicly trusted leaf: exit status 4"
has "$OUT" "managed outside FOG" "and the text says why"
is "$(snapshot)" "$snap" "nothing changed"

echo "== the verify fails after the leaf was written: the old files come back =="
makeTree "NET_extra_server_names='alias1.test.local'"
writeVhost
snap="$(snapshot)"
# Breaks the gate's trust anchor, not the name: the root the new leaf is
# checked against is replaced by an unrelated certificate, so a leaf that is
# perfectly good fails openssl verify. Everything the script wrote must go back.
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 -subj "/CN=other root" \
    -keyout "$WORK/other.key" -out "$WORK/other.pem" >/dev/null 2>&1
rootpem="$(fs PKI_root_ca_cert)"
chain="$(fs PKI_web_trust_chain)"
[[ -s $rootpem ]] || { echo "ERROR: no root certificate at '$rootpem'" >&2; exit 1; }
cp -p "$rootpem" "$WORK/root.bak"
cat "$WORK/other.pem" > "$rootpem"
if [[ -n $chain && -e $chain ]]; then
    cp -p "$chain" "$WORK/chain.bak"
    cat "$WORK/other.pem" > "$chain"
fi
runApply
is "$RC" "1" "a broken chain is exit status 1, not the CA-does-not-permit refusal (5)"
has "$OUT" "The new certificate did not verify:" "and the text says the new certificate did not verify"
has "$OUT" "error" "and carries what openssl said"
hasnt "$OUT" "does not permit" "and does not blame a name the CA permits"
cat "$WORK/root.bak" > "$rootpem"
[[ -e $WORK/chain.bak ]] && cat "$WORK/chain.bak" > "$chain"
is "$(snapshot)" "$snap" "the leaf, the chains, the stamp, ca.cnf, req.cnf and the vhost are put back"
rm -f "$WORK/chain.bak"

echo "== the new leaf must carry every requested name, or the script fails =="
makeTree "NET_extra_server_names='alias1.test.local'"
writeVhost
snap="$(snapshot)"
: > "$WORK/skipleaf"
runApply
rm -f "$WORK/skipleaf"
is "$RC" "1" "a leaf without the name is exit status 1"
has "$OUT" "does not carry alias1.test.local" "and the text names the missing name"
hasnt "$OUT" "Applied" "and never says Applied"
is "$(snapshot)" "$snap" "and every file is put back"

echo "== a leading-dot base permits names beneath it, not the bare domain =="
# OpenSSL reads ".test.local" as "anything under test.local", and the bare
# domain is outside it. The matcher used to build "..test.local" and refuse
# every name.
# The installer only writes bare domains, and always also permits the server's
# own parent domain, so a leading-dot base comes from an imported CA. It is made
# here by re-issuing the test Web CA certificate, same key, under the test root
# with a nameConstraints of ".test.local", "fogserver" and "fog-server" (the
# server's own short names, which every leaf carries).
dotCA() {
    local cacert cakey rootpem rootkey
    cacert="$(fs PKI_web_ca_cert)"
    cakey="$(fs PKI_web_ca_key)"
    rootpem="$(fs PKI_root_ca_cert)"
    rootkey="$(fs PKI_root_ca_key)"
    openssl req -new -key "$cakey" -subj "/CN=dot Web CA" -out "$WORK/dot.csr" >/dev/null 2>&1
    printf '[v3_int]\nbasicConstraints=critical,CA:TRUE,pathlen:0\nkeyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\nnameConstraints=critical,permitted;DNS:.test.local,permitted;DNS:fogserver,permitted;DNS:fog-server\n' > "$WORK/dot.cnf"
    openssl x509 -req -in "$WORK/dot.csr" -CA "$rootpem" -CAkey "$rootkey" \
        -set_serial 77 -sha256 -days 5 -extensions v3_int -extfile "$WORK/dot.cnf" \
        -out "$WORK/dot.pem" >/dev/null 2>&1 || { bad "could not re-issue the Web CA"; return 1; }
    cp "$WORK/dot.pem" "$cacert"
    local chain
    chain="$(fs PKI_web_trust_chain)"
    [[ -n $chain && -e $chain ]] && cat "$WORK/dot.pem" "$rootpem" > "$chain"
    return 0
}
makeTree "NET_extra_server_names='alias1.test.local'"
writeVhost
dotCA
runApply
is "$RC" "0" "a name beneath a leading-dot base is applied (output: ${OUT})"
makeTree "NET_extra_server_names='test.local'"
writeVhost
dotCA
runApply
is "$RC" "5" "the bare domain is refused under a leading-dot base (output: ${OUT})"

echo "== the refusal text does not glob either =="
# The loader skips a `*` line, so the value reaches the refusal branch only
# through the environment. The script runs from $fogprogramdir/utils; files
# there named like hosts outside the CA would be listed if the value globbed.
# No NET_extra_server_names line in .fognetwork, so the environment value stays.
makeTree "DHCP_enabled='no'"
writeVhost
: > "$FOG/utils/zz1.example.org"
: > "$FOG/utils/zz2.example.org"
rootpem="$(fs PKI_root_ca_cert)"
chain="$(fs PKI_web_trust_chain)"
cp -p "$rootpem" "$WORK/root.bak"
cat "$WORK/other.pem" > "$rootpem"
if [[ -n $chain && -e $chain ]]; then
    cp -p "$chain" "$WORK/chain.bak"
    cat "$WORK/other.pem" > "$chain"
fi
OUT=$(env -i PATH=/usr/bin:/bin HOME="$WORK" fogprogramdir="$FOG" NET_extra_server_names='*' /bin/bash "$FOG/lib/common/apply-names.sh" 2>&1)
RC=$?
is "$RC" "5" "a failed verify with a value of * is still exit status 5"
has "$OUT" "does not permit *," "the refused name is the literal *"
hasnt "$OUT" "zz1.example.org" "and no file name of the directory is listed"
hasnt "$OUT" "zz2.example.org" "and neither is the second"
cat "$WORK/root.bak" > "$rootpem"
[[ -e $WORK/chain.bak ]] && cat "$WORK/chain.bak" > "$chain"
rm -f "$WORK/chain.bak"

echo "== the loader refuses a glob value, whatever is in the directory =="
makeTree "NET_extra_server_names='*'"
mkdir -p "$WORK/globcwd"
: > "$WORK/globcwd/host1"
: > "$WORK/globcwd/host2"
RES=$(
    cd "$WORK/globcwd" || exit 1
    # shellcheck source=/dev/null
    . "$FUNCS" >/dev/null 2>&1
    NET_extra_server_names=""
    loadNetworkSettings "$FOG/.fognetwork" 2>&1
    echo "VALUE=[${NET_extra_server_names}]"
    _extraServerNamesValid "*" && echo "STAR=valid" || echo "STAR=refused"
    _extraServerNamesValid $'a.test.local\tb.test.local' && echo "TAB=valid" || echo "TAB=refused"
    _extraServerNamesValid "a.test.local b.test.local" && echo "TWO=valid" || echo "TWO=refused"
)
has "$RES" "VALUE=[]" "a value of * is skipped, so the list stays empty"
has "$RES" "STAR=refused" "_extraServerNamesValid refuses *"
has "$RES" "TAB=refused" "and a tab between names"
has "$RES" "TWO=valid" "and still accepts two names with one space"
RES=$(
    cd "$WORK/globcwd" || exit 1
    # shellcheck source=/dev/null
    . "$FUNCS" >/dev/null 2>&1
    NET_extra_server_names='*'
    PKI_san_dns_names=""
    NET_hostname="fogserver.test.local"
    PKI_allowed_domain_names=""
    _defaultServerNames
    _resolveVhostNames 2>/dev/null
    echo "ALIASES=[${vhostaliases}]"
)
hasnt "$RES" "host1" "_defaultServerNames does not expand * to the files in the directory"
hasnt "$RES" "host2" "and neither does _resolveVhostNames"

echo "== both the page and the wrapper use one test for a leaf FOG does not issue =="
RES=$(
    # shellcheck source=/dev/null
    . "$FUNCS" >/dev/null 2>&1
    PKI_web_cert_publicly_trusted=yes
    _webLeafNotIssuedByFog && echo "PUBLIC=yes" || echo "PUBLIC=no"
    PKI_web_cert_publicly_trusted=no
    _webLeafNotIssuedByFog && echo "PLAIN=yes" || echo "PLAIN=no"
)
has "$RES" "PUBLIC=yes" "a publicly trusted leaf is not FOG's"
has "$RES" "PLAIN=no" "an ordinary FOG leaf is"
grep -q '_webLeafNotIssuedByFog' "$APPLY" && ok "apply-names.sh calls the shared function" || bad "apply-names.sh does not call the shared function"
grep -q 'PKI_web_leaf_external="yes"' "$FUNCS" && grep -q '_webLeafNotIssuedByFog && PKI_web_leaf_external' "$FUNCS" \
    && ok "writeUpdateFile publishes the copy from the same function" || bad "writeUpdateFile publishes the copy from another test"

echo "== the backup covers the files that are written =="
# _resolveWebLeafPaths can repoint PKI_web_vhost_cert on a legacy layout, so it
# has to run BEFORE the backup list is built. A static order check: the layout
# that repoints needs an old install tree this test does not build.
resolveLine="$(grep -n '^_resolveWebLeafPaths' "$APPLY" | head -1 | cut -d: -f1)"
backupLine="$(grep -n '^backupAll$' "$APPLY" | head -1 | cut -d: -f1)"
changedLine="$(grep -n '^changed=(' "$APPLY" | head -1 | cut -d: -f1)"
[[ -n $resolveLine && -n $changedLine && -n $backupLine && $resolveLine -lt $changedLine && $changedLine -lt $backupLine ]] \
    && ok "_resolveWebLeafPaths runs before the list of changed files and the backup" \
    || bad "_resolveWebLeafPaths does not run before the backup list (resolve=$resolveLine changed=$changedLine backup=$backupLine)"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
