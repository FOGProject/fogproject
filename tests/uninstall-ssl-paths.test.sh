#!/bin/bash
#
# What --purge-snapins and --purge-ssl remove after #2336.
#
#   tests/uninstall-ssl-paths.test.sh
#
# The root certificate used to live in $snapindir/ssl/CA, so --purge-snapins
# deleted it with the snapins, and --purge-ssl was one `rm -rf` of that
# directory. #2336 moved the certificate, its serial and root.cnf to the root
# zone, and the client compat links to the client zone. So:
#
#   1. --purge-snapins keeps the root certificate.
#   2. --purge-ssl removes the root certificate, serial and root.cnf, and the
#      two compat links -- the same files it removed before, at their new
#      paths. It does not remove the root PRIVATE key or the client leaf
#      keypair, which it never removed.
#
# Runs the real uninstallFOG() on a scratch tree, with --force. It names a few
# system paths outright (/etc/fog, /etc/cron.d/fog_reporting), so `rm` is
# wrapped: a call naming any path outside the scratch tree is refused and
# recorded, never run.
#
# Needs openssl. No network, no root, no install.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
UNINST="$REPO/lib/common/uninstall.sh"

[[ -f $FUNCS && -f $UNINST ]] || { echo "ERROR: functions.sh or uninstall.sh not found" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "SKIP: openssl is not installed"; exit 0; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
there()   { [[ -e $1 || -L $1 ]] && ok "$2" || bad "$2 (missing: ${1#$WORK/})"; }
gone()    { [[ ! -e $1 && ! -L $1 ]] && ok "$2" || bad "$2 (still there: ${1#$WORK/})"; }

error_log="$WORK/error.log"
: > "$error_log"

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$UNINST" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }
_caTrustLayout() { return 1; }
# Anything outside the scratch tree is refused, the whole call with it.
rm() {
    local a
    for a in "$@"; do
        case $a in
            -*) ;;
            "$WORK"/*) ;;
            *) echo "refused: rm $*" >> "$WORK/refused.log"; return 0 ;;
        esac
    done
    command rm "$@"
}

# A migrated server, the way createSSLCA leaves it after #2336.
newserver() {
    local t="$WORK/$1"
    fogprogramdir="$t/opt/fog"
    PKI_root_dir="$t/etc/fog/pki"
    snapindir="$fogprogramdir/snapins"
    PKI_client_cert_dir="$fogprogramdir/pki/client"
    servicedst="$t/opt/fog/service"
    servicelogs="$t/opt/fog/log"
    WEB_docroot="$t/var/www/"
    webdirdest="$t/var/www/fog/"
    STORAGE_image_share_path="$t/images"
    DB_backup_path="$t/no-backups"
    serviceList=""
    systemctl="no"
    initdpath="$t/init.d"
    etcconf=""
    nfsconfig=""; ftpconfig=""; dhcpconfig=""; tftpdirdst=""
    dnsmasqservice=""; dnsmasqconfig=""; dnsmasqunit=""; dnsmasqinit=""; dnsmasqleasedir=""
    uninstallforce=1
    uninstalldryrun=0
    purgedb=0; purgeimages=0; purgesnapins=0; purgessl=0; purgeuser=0
    timestamp="test"
    ROOT="$PKI_root_dir/root/ca"
    LEAF="$PKI_root_dir/client/leaf"
    mkdir -p "$ROOT" "$LEAF" "$snapindir/a-snapin" "$servicedst" "$webdirdest"
    ln -s "$PKI_root_dir" "$fogprogramdir/pki"
    openssl req -x509 -new -nodes -newkey rsa:2048 -days 1 -subj "/CN=FOG Server CA" \
        -keyout "$ROOT/.fogCA.key" -out "$ROOT/.fogCA.pem" >>"$error_log" 2>&1
    echo 1001 > "$ROOT/.fogCA.srl"
    echo "[ req ]" > "$ROOT/root.cnf"
    echo key > "$LEAF/.srvprivate.key"
    echo crt > "$LEAF/.srvpublic.crt"
    ln -s "$LEAF/.srvprivate.key" "$PKI_root_dir/client/.srvprivate.key"
    ln -s "$LEAF/.srvpublic.crt" "$PKI_root_dir/client/.srvpublic.crt"
    echo "a snapin" > "$snapindir/a-snapin/setup.exe"
    echo "# fixture" > "$fogprogramdir/.fogsettings"
}

echo "uninstall ssl paths:"

# --- 1. --purge-snapins keeps the root ---------------------------------------
newserver snapins
purgesnapins=1
( uninstallFOG ) > "$WORK/snapins.out" 2>&1
gone "$snapindir" "--purge-snapins: the snapin folder is removed"
there "$ROOT/.fogCA.pem" "--purge-snapins: the root certificate is kept"
there "$ROOT/.fogCA.key" "--purge-snapins: the root key is kept"
there "$PKI_root_dir/client/.srvprivate.key" "--purge-snapins: the client compat link is kept"
grep -q "SSL CA in $ROOT was kept" "$WORK/snapins.out" \
    && ok "--purge-snapins: the summary says the CA was kept" \
    || bad "--purge-snapins: the summary does not name the kept CA"

# --- 2. --purge-ssl removes what it removed before, at the new paths --------
newserver ssl
purgessl=1
mkdir -p "$snapindir/ssl/CA"
echo old > "$snapindir/ssl/CA/.fogCA.pem"
( uninstallFOG ) > "$WORK/ssl.out" 2>&1
gone "$ROOT/.fogCA.pem" "--purge-ssl: the root certificate is removed"
gone "$ROOT/.fogCA.srl" "--purge-ssl: the serial is removed"
gone "$ROOT/root.cnf" "--purge-ssl: root.cnf is removed"
gone "$PKI_root_dir/client/.srvprivate.key" "--purge-ssl: the .srvprivate.key link is removed"
gone "$PKI_root_dir/client/.srvpublic.crt" "--purge-ssl: the .srvpublic.crt link is removed"
gone "$snapindir/ssl" "--purge-ssl: a leftover \$snapindir/ssl is removed"
there "$ROOT/.fogCA.key" "--purge-ssl: the root key stays, as it did before"
there "$LEAF/.srvprivate.key" "--purge-ssl: the client leaf key stays, as it did before"
there "$snapindir/a-snapin/setup.exe" "--purge-ssl: the snapins stay"

# --- 3. the sandbox held ----------------------------------------------------
if [[ -s $WORK/refused.log ]]; then
    ok "the rm wrapper refused the system paths ($(wc -l < "$WORK/refused.log") calls)"
else
    bad "the rm wrapper refused nothing, so it may not have been in force"
fi

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
