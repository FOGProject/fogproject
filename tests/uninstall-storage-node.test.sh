#!/bin/bash
#
# installfog.sh --uninstall on a storage node (#3971).
#
#   tests/uninstall-storage-node.test.sh
#
# A storage node uses the database of the main server and has no right to dump
# it. The uninstall dumped it first anyway, so errorStat stopped the uninstall
# and nothing was removed. So:
#
#   1. On a node the dump is skipped, and the uninstall runs to its end.
#   2. On a node --purge-db (and --purge-all, which sets the same flag) is
#      refused before anything is removed, also in a dry run.
#   3. On a full server a failed dump still stops the uninstall.
#
# Runs the real uninstallFOG() and the real errorStat() on a scratch tree, with
# --force. The dump program and the database client are scripts that record
# each call; the dump always fails, as it does on a node. uninstallFOG() names
# a few system paths outright, so `rm` is wrapped: a call naming any path
# outside the scratch tree is refused.
#
# No network, no root, no database.
#
# Exit status 0 = pass, 1 = fail.

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
there() { [[ -e $1 ]] && ok "$2" || bad "$2 (missing: ${1#$WORK/})"; }
gone()  { [[ ! -e $1 ]] && ok "$2" || bad "$2 (still there: ${1#$WORK/})"; }
says()  { grep -qF -- "$1" "$OUT" && ok "$2" || bad "$2 (not printed: $1)"; }
silent() { ! grep -qF -- "$1" "$OUT" && ok "$2" || bad "$2 (printed: $1)"; }

error_log="$WORK/error.log"
: > "$error_log"

# shellcheck source=/dev/null
. "$REPO/lib/common/functions.sh" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$REPO/lib/common/storage-pool-aliases.sh"
# shellcheck source=/dev/null
. "$REPO/lib/common/uninstall.sh" >/dev/null 2>&1
_caTrustLayout() { return 1; }
_removeCertRenewalJob() { :; }
rm() {
    local a
    for a in "$@"; do
        case $a in
            -* | "$WORK"/*) ;;
            *) return 0 ;;
        esac
    done
    command rm "$@"
}

cat > "$WORK/dump" <<EOF
#!/bin/bash
echo "dump" >> "$WORK/db.log"
echo "Access denied for user 'fogstorage'" >&2
exit 2
EOF
cat > "$WORK/client" <<EOF
#!/bin/bash
echo "client \$*" >> "$WORK/db.log"
EOF
chmod +x "$WORK/dump" "$WORK/client"
sqldump="$WORK/dump"
sqlclient="$WORK/client"

# newserver <name> <install type>: a scratch install, S for a storage node.
newserver() {
    T="$WORK/$1"
    OUT="$WORK/$1.out"
    FOG_install_type="$2"
    fogprogramdir="$T/opt/fog"
    PKI_root_dir="$T/etc/fog/pki"
    PKI_client_cert_dir="$PKI_root_dir/client"
    snapindir="$fogprogramdir/snapins"
    servicedst="$fogprogramdir/service"
    servicelogs="$fogprogramdir/log"
    WEB_docroot="$T/var/www/"
    webdirdest="$T/var/www/fog/"
    STORAGE_image_share_path="$T/images"
    # It must exist: without it every server skips the dump.
    DB_backup_path="$T/backups"
    DB_name="fog"; DB_user="fogstorage"; DB_password="x"; DB_host="192.0.2.1"
    SVC_user="fogproject"
    serviceList=""; systemctl="no"; initdpath="$T/init.d"; etcconf=""
    nfsconfig=""; ftpconfig=""; dhcpconfig=""; tftpdirdst=""; nfsfogexports=""
    dnsmasqservice=""; dnsmasqconfig=""; dnsmasqunit=""; dnsmasqinit=""; dnsmasqleasedir=""
    uninstallforce=1; uninstalldryrun=0; exitFail=""
    purgedb=0; purgeimages=0; purgesnapins=0; purgessl=0; purgeuser=0
    timestamp="test"
    mkdir -p "$PKI_root_dir/root/ca" "$snapindir" "$servicedst" "$webdirdest" \
        "$STORAGE_image_share_path" "$DB_backup_path"
    echo "# fixture" > "$fogprogramdir/.fogsettings"
    : > "$WORK/db.log"
}
# In a subshell: uninstallFOG always ends in exit.
run() {
    ( uninstallFOG ) > "$OUT" 2>&1
    rc=$?
}

echo "a storage node: the uninstall runs past the backup step"
newserver node S
run
is "$rc" "0" "node: exits 0"
is "$(cat "$WORK/db.log")" "" "node: no dump program and no database client ran"
says "Skipped (this is a storage node, the database is on the main server)" "node: the backup step says why it is skipped"
gone "$servicedst" "node: the program files are removed"
gone "$fogprogramdir/.fogsettings" "node: .fogsettings is removed"
gone "$webdirdest" "node: the web files are removed"
grep -qE "database 'fog' +KEPT \(on the main server\)$" "$OUT" \
    && ok "node: the plan says the database is on the main server" \
    || bad "node: the plan does not say the database is on the main server"
says "Database 'fog' is on the main server and was kept." "node: the last lines say the same"

echo "a storage node: --purge-db is refused"
# refuse_case <name> <dry run> <1 to set every purge flag, as --purge-all does>
refuse_case() {
    newserver "$1" S
    purgedb=1
    uninstalldryrun="$2"
    [[ $3 -eq 1 ]] && { purgeimages=1; purgesnapins=1; purgessl=1; purgeuser=1; }
    run
    is "$rc" "1" "$1: exits 1"
    says "a storage node cannot remove the database of the main server" "$1: says why"
    says "Use the other --purge-* options" "$1: names the way out"
    silent "Dry run, nothing was changed." "$1: the refusal comes before the dry run ends"
    silent "DROPPED" "$1: the plan never says that the database is dropped"
    is "$(cat "$WORK/db.log")" "" "$1: no database program ran"
    there "$servicedst" "$1: the program files are in place"
    there "$fogprogramdir/.fogsettings" "$1: .fogsettings is in place"
    there "$webdirdest" "$1: the web files are in place"
    there "$STORAGE_image_share_path" "$1: the images are in place"
    there "$PKI_root_dir/root" "$1: the PKI tree is in place"
}
refuse_case purge-db 0 0
refuse_case purge-db-dry-run 1 0
refuse_case purge-all 0 1

echo "a storage node: another --purge-* option still works"
newserver node-images S
purgeimages=1
run
is "$rc" "0" "node, --purge-images: exits 0"
gone "$STORAGE_image_share_path" "node, --purge-images: the images are removed"

echo "a storage node recorded as a lowercase s, which functions.sh accepts too"
newserver node-lower s
run
is "$rc" "0" "node, type s: exits 0"
is "$(cat "$WORK/db.log")" "" "node, type s: no dump program ran"

echo "a full server: a dump that fails still stops the uninstall"
newserver full N
run
is "$rc" "2" "full: exits with the status of the dump"
is "$(cat "$WORK/db.log")" "dump" "full: the dump program ran"
there "$servicedst" "full: the program files are in place"
there "$webdirdest" "full: the web files are in place"
grep -qE "database 'fog' +KEPT$" "$OUT" \
    && ok "full: the plan line is unchanged" || bad "full: the plan line changed"

echo "a full server: --purge-db still drops the database"
newserver full-purge N
sqldump=true
purgedb=1
run
is "$rc" "0" "full, --purge-db: exits 0"
grep -qF 'DROP DATABASE IF EXISTS `fog`' "$WORK/db.log" \
    && ok "full, --purge-db: the database is dropped" || bad "full, --purge-db: no DROP DATABASE ran"
silent "Database 'fog' " "full, --purge-db: does not say that the database was kept"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
