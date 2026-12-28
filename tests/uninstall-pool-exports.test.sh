#!/bin/bash
#
# An uninstall ends the NFS exports of the additional image storage pools (#3811).
#
#   tests/uninstall-pool-exports.test.sh
#
# The installer writes the pools to <exports.d>/fog-pools.exports, and sets
# that file aside as fog-pools.exports.inactive while it rebuilds. The
# uninstaller knew neither, so the pools stayed exported to every address, with
# a writable dev folder. It also never told the NFS server to read the exports
# again. So:
#
#   1. Both files are in the list and are removed, when the installer wrote them.
#   2. A file of the administrator, or a symbolic link, is neither.
#   3. exportfs -ra runs after the files are gone and the old exports file is
#      back. Without exportfs, or when it fails, the uninstall still finishes.
#   4. Without additional pools, the list does not change.
#
# Runs the real uninstallFOG() on a scratch tree, with --force. It names a few
# system paths outright, so `rm` is wrapped, as in uninstall-ssl-paths.test.sh:
# a call naming any path outside the scratch tree is refused, never run.
#
# No root, no NFS, no install.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
UNINST="$REPO/lib/common/uninstall.sh"

[[ -f $FUNCS && -f $UNINST ]] || { echo "ERROR: functions.sh or uninstall.sh not found" >&2; exit 1; }

WORK="$(mktemp -d)" || exit 1
trap 'command rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
there()    { [[ -e $1 || -L $1 ]] && ok "$2" || bad "$2 (missing: ${1#$WORK/})"; }
gone()     { [[ ! -e $1 && ! -L $1 ]] && ok "$2" || bad "$2 (still there: ${1#$WORK/})"; }
# A whole line of the list, so fog-pools.exports does not match its .inactive.
listed()   { grep -qxF "     $1" "$OUT" && ok "$2" || bad "$2 (not in the list: ${1#$WORK/})"; }
unlisted() { grep -qF "$1" "$OUT" && bad "$2 (named: ${1#$WORK/})" || ok "$2"; }

error_log="$WORK/error.log"
: > "$error_log"
autoUpdateUnitDir="$WORK/units"

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$UNINST" >/dev/null 2>&1
# The shares of bin/fog-share.sh have their own test, and default to real paths.
_fogShareScript=""
dots() { :; }
# As the real one does: a failed step stops the uninstall.
errorStat() { [[ $1 -eq 0 ]] || { echo "step failed"; exit 1; }; }
rm() {
    local a
    for a in "$@"; do
        case $a in
            -*) ;;
            "$WORK"/*) ;;
            *) return 0 ;;
        esac
    done
    command rm "$@"
}
# Records each call, and what the NFS server would read at that moment.
exportfs() {
    {
        echo "exportfs $*"
        cat "$nfsconfig"
        ls "${nfsfogexports%/*}"
    } >> "$CALLS"
    [[ -z $exportfsFails ]] || { echo "exportfs: broken stub" >&2; return 1; }
}

MARKER='# Written by the FOG installer for additional storage pools.'

# An installed server with a pool folder. No pool exports yet.
newserver() {
    T="$WORK/$1"
    OUT="$T/out"
    CALLS="$T/exportfs.log"
    exportfsFails=""
    fogprogramdir="$T/opt/fog"
    PKI_root_dir="$T/etc/fog/pki"
    PKI_client_cert_dir="$fogprogramdir/pki/client"
    snapindir="$fogprogramdir/snapins"
    servicedst="$fogprogramdir/service"
    servicelogs="$fogprogramdir/log"
    WEB_docroot="$T/var/www/"
    webdirdest="$T/var/www/fog/"
    STORAGE_image_share_path="$T/images"
    DB_backup_path="$T/no-backups"
    serviceList=""
    systemctl="no"
    initdpath="$T/init.d"
    etcconf=""; ftpconfig=""; dhcpconfig=""; tftpdirdst=""
    dnsmasqservice=""; dnsmasqconfig=""; dnsmasqunit=""; dnsmasqinit=""; dnsmasqleasedir=""
    uninstallforce=1
    uninstalldryrun=0
    purgedb=0; purgeimages=0; purgesnapins=0; purgessl=0; purgeuser=0
    timestamp="test"
    nfsconfig="$T/etc/exports"
    nfsfogexports="$T/etc/exports.d/fog.exports"
    POOLS="$T/etc/exports.d/fog-pools.exports"
    mkdir -p "$fogprogramdir" "$T/etc/exports.d" "$T/images/dev" "$T/pool/dev"
    echo "# fixture" > "$fogprogramdir/.fogsettings"
    echo "/images *(ro)" > "$nfsfogexports"
    echo "/current *(ro)" > "$nfsconfig"
    echo "/pre-fog *(ro)" > "$nfsconfig.20200101"
    echo "an image" > "$T/pool/image"
}
poolfile() { printf '%s\n%s *(ro,fsid=2)\n%s/dev *(rw,fsid=3)\n' "$1" "$T/pool" "$T/pool" > "$2"; }
uninstall() { ( uninstallFOG ) > "$OUT" 2>&1; rc=$?; }
finished() {
    is "$rc $(grep -c 'FOG has been uninstalled' "$OUT")" "0 1" "$1: the uninstall finishes"
}

echo "uninstall pool exports:"

# --- 1. the files of the installer --------------------------------------------
newserver ours
poolfile "$MARKER" "$POOLS"
poolfile "$MARKER" "$POOLS.inactive"
uninstalldryrun=1
uninstall
listed "$POOLS" "dry run: the pools file is in the list"
listed "$POOLS.inactive" "dry run: the inactive copy is in the list"
there "$POOLS" "dry run: the pools file stays"
there "$POOLS.inactive" "dry run: the inactive copy stays"
gone "$CALLS" "dry run: exportfs does not run"
uninstalldryrun=0
uninstall
finished "installer files"
listed "$POOLS" "the pools file is in the list"
listed "$POOLS.inactive" "the inactive copy is in the list"
gone "$POOLS" "the pools file is removed"
gone "$POOLS.inactive" "the inactive copy is removed"
is "$(cat "$T/pool/image")" "an image" "the image in the pool stays"
there "$T/pool/dev" "the dev folder of the pool stays"
# One call, with no file of FOG left and the old exports file back.
is "$(cat "$CALLS" 2>/dev/null)" "exportfs -ra"$'\n'"/pre-fog *(ro)" \
    "exportfs -ra runs once, after the removal and the restore"

# Each file on its own.
newserver active
poolfile "$MARKER" "$POOLS"
uninstall
listed "$POOLS" "only the pools file: in the list"
unlisted "$POOLS.inactive" "only the pools file: no inactive copy is named"
gone "$POOLS" "only the pools file: removed"
newserver reserved-only
printf '%s\n# Reserved: %s fsid=2\n' "$MARKER" "$T/pool" > "$POOLS"
uninstall
finished "a file with only reserved IDs"
gone "$POOLS" "a file with only reserved IDs: removed"
newserver inactive
poolfile "$MARKER" "$POOLS.inactive"
uninstall
listed "$POOLS.inactive" "only the inactive copy: in the list"
gone "$POOLS.inactive" "only the inactive copy: removed"

# --- 2. the files of the administrator -----------------------------------------
newserver admin
poolfile "# administrator managed" "$POOLS"
poolfile "# administrator managed" "$POOLS.inactive"
uninstall
finished "administrator files"
unlisted "$POOLS" "no marker line: neither file is named"
there "$POOLS" "no marker line: the pools file stays"
there "$POOLS.inactive" "no marker line: the inactive copy stays"
newserver link
poolfile "$MARKER" "$T/etc/target"
ln -s "$T/etc/target" "$POOLS"
ln -s "$T/etc/target" "$POOLS.inactive"
uninstall
finished "symbolic links"
unlisted "$POOLS" "symbolic link: neither file is named"
there "$POOLS" "symbolic link: the pools file stays"
there "$POOLS.inactive" "symbolic link: the inactive copy stays"
there "$T/etc/target" "symbolic link: its target stays"

# --- 3. exportfs fails, or is not there ------------------------------------------
newserver fails
poolfile "$MARKER" "$POOLS"
exportfsFails=1
: > "$error_log"
uninstall
finished "exportfs fails"
gone "$POOLS" "exportfs fails: the pools file is removed"
grep -q "exportfs: broken stub" "$error_log" && grep -q "exportfs -ra failed" "$error_log" \
    && ok "exportfs fails: the log says so" || bad "exportfs fails: nothing in the log"

newserver missing
poolfile "$MARKER" "$POOLS"
# The box that runs this can have a real exportfs, so hide it from command -v.
command() {
    [[ $1 == -v && $2 == exportfs ]] && return 1
    builtin command "$@"
}
uninstall
unset -f command
finished "no exportfs"
gone "$POOLS" "no exportfs: the pools file is removed"
gone "$CALLS" "no exportfs: it is not called"

# --- 4. no additional pools ---------------------------------------------------------
newserver none
uninstalldryrun=1
uninstall
cp "$OUT" "$T/without"
unlisted "$POOLS" "no pools: the list does not name them"
poolfile "$MARKER" "$POOLS"
uninstall
is "$(grep -vxF "     $POOLS" "$OUT")" "$(cat "$T/without")" "a pools file adds its own line and nothing else"

# --- 5. a busy NFSv4 alias blocks the real purge caller ------------------------
newserver busy-alias
poolfile "$MARKER" "$POOLS"
mkdir "$T/images/.fog-pools-7"
printf 'keep this image\n' > "$T/images/legacy-image"
purgeimages=1
_removePoolAliases() {
    printf 'busy mount: %s7/dev\n' "$1" >&2
    return 1
}
uninstall
unset -f _removePoolAliases
is "$rc" 1 "busy alias: uninstall stops"
grep -Fq "$T/images/.fog-pools-7/dev" "$OUT" &&
    ok "busy alias: the remaining mount is named" || bad "busy alias: no mount diagnostic"
there "$T/images/legacy-image" "busy alias: purge deletes nothing from the image store"
there "$T/pool/image" "busy alias: the pool source stays"
there "$POOLS" "busy alias: the regular export file stays for retry"
gone "$CALLS" "busy alias: uninstall stops before its final export reload"

# A failed disk can leave a mount-table entry whose path cannot be opened.
newserver dead-alias
purgeimages=1
printf 'keep this image\n' > "$T/images/legacy-image"
_poolAliasMountTable() { printf '%s7\n' "$1"; }
uninstall
unset -f _poolAliasMountTable
is "$rc" 1 "dead alias: uninstall stops even when it cannot see the mountpoint"
there "$T/images/legacy-image" "dead alias: the mount-table guard blocks the purge"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
