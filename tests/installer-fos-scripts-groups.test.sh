#!/bin/bash
# tests/installer-fos-scripts-groups.test.sh
#
# After the script store folder exists, the installer runs the one-time import
# and then makes an empty pair of script folders for every storage group that
# has none.
#
# Checks (_importFosScripts and _ensureFosScriptGroupDirs, taken from the
# source and run against a temp store; the maintenance scripts are stubs that
# print what the real ones print, and the web user is this user):
# - the import script runs only while the store has no .import-done marker,
#   and its output is shown;
# - an import that exits non-zero does not stop the install, and the message
#   names the retry button;
# - every storage group without folders gets postinit and postdownload, mode
#   2770, made through _asWebUser, never by root inside the store;
# - a group that has a folder is not touched, and its files stay;
# - a group listed in .import-pending gets no folder (fail closed);
# - no folder is made before the import has written .import-done;
# - a group list that cannot be read makes no folder and does not stop the
#   install;
# - a store that is missing, or a symlink, is left alone;
# - no step reads a share: no ssh, sftp, mount or lftp runs.
#
# No install, no network, no root. Exit status 0 = pass, 1 = fail.
set -u
repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
src="$repo/lib/common/functions.sh"
fail=0
tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
ok() { echo "  ok    $1"; }
bad() { echo "  FAIL  $1"; fail=1; }

for name in _importFosScripts _ensureFosScriptGroupDirs _parseStorageGroupList _asWebUser; do
    fn=$(awk -v n="$name" '$0 ~ "^" n "\\(\\) \\{" {f=1} f {print} f && /^}/ {exit}' "$src")
    if [ -z "$fn" ]; then
        bad "$name was not found in $src"; exit 1
    fi
    eval "$fn"
done

error_log="$tmp/error.log"
apacheuser=$(id -un)
fogprogramdir="$tmp/fog/"
store="$tmp/fog/fos-scripts"
log="$tmp/log"
: > "$log"
groupsOut=$'1 ZGVmYXVsdA==\n2 ZmFyZ3JvdXA=\n3 dGhpcmQ='
groupsRc=0
importRc=0
importMarker=1
# The web user is this user: _asWebUser runs the command directly and logs it.
_asWebUser() { printf 'web %s\n' "$*" >> "$log"; "$@"; }
# The maintenance scripts.
_runMaintenanceScript() {
    case $1 in
        import_fos_scripts.php)
            printf 'import %s\n' "$*" >> "$log"
            echo "Group 1 postinit: 1 file(s) from /images/dev/postinitscripts on node n."
            [ "$importMarker" = 1 ] && : > "$store/.import-done"
            return "$importRc"
            ;;
        create_update_node.php)
            printf 'groups %s\n' "$*" >> "$log"
            printf '%s\n' "$groupsOut"
            return "$groupsRc"
            ;;
    esac
    return 9
}
# Anything that would read a share.
for c in ssh sftp lftp mount; do
    eval "$c() { printf 'SHARE %s\n' \"$c\" >> \"$log\"; return 1; }"
done

fresh() {
    rm -rf "$tmp/fog"
    mkdir -p "$store"
    : > "$log"
    importRc=0
    importMarker=1
    groupsRc=0
    groupsOut=$'1 ZGVmYXVsdA==\n2 ZmFyZ3JvdXA=\n3 dGhpcmQ='
}
perm() { stat -c %a "$1"; }

# --- the whole step: import, then the folders.
fresh
out=$(_importFosScripts)
grep -q '^import import_fos_scripts.php$' "$log" \
    && ok "the import runs when the store has no .import-done marker" \
    || bad "the import did not run"
case $out in *"Group 1 postinit: 1 file(s)"*) ok "the import output is shown";; *) bad "the import output is not shown: $out";; esac
all=1
for g in 1 2 3; do
    for t in postinit postdownload; do
        [ -d "$store/$g/$t" ] || all=0
    done
done
[ $all = 1 ] && ok "every storage group gets both empty folders" || bad "a group has no folder"
[ "$(perm "$store/2/postinit")" = 2770 ] && [ "$(perm "$store/2")" = 2770 ] \
    && ok "the folders are mode 2770" || bad "the folders are not mode 2770"
grep -q '^web mkdir -m 2770 ' "$log" \
    && ok "the folders are made through _asWebUser, not by root" \
    || bad "the folders were not made through _asWebUser"
! grep -q '^SHARE' "$log" && ok "no step reads a share" || bad "a step ran ssh, sftp, lftp or mount"

# --- the import runs once.
: > "$log"
_importFosScripts >/dev/null
! grep -q '^import ' "$log" \
    && ok "the import does not run again once the marker exists" \
    || bad "the import ran a second time"

# --- a group with a folder is not touched.
fresh
mkdir -p "$store/1/postinit" "$store/1/postdownload"
echo mine > "$store/1/postinit/mine.sh"
_importFosScripts >/dev/null
[ "$(cat "$store/1/postinit/mine.sh")" = mine ] && [ -d "$store/2/postinit" ] \
    && ok "a group that has folders keeps its files, the others get folders" \
    || bad "an existing group was changed or a missing one was not made"

# --- a pending group gets no folder.
fresh
printf '2\n' > "$store/.import-pending"
out=$(_importFosScripts)
[ ! -e "$store/2" ] && [ -d "$store/1/postinit" ] && [ -d "$store/3/postdownload" ] \
    && ok "a group in .import-pending gets no folder; the others do" \
    || bad "a pending group got a folder, or another group got none"

# --- no folder before the import has written the marker.
fresh
importMarker=0
out=$(_importFosScripts)
[ ! -e "$store/1" ] && ok "no folder is made when the import wrote no .import-done" \
    || bad "folders were made before the import finished"

# --- an import that fails does not stop the install.
fresh
importRc=1
importMarker=0
out=$(_importFosScripts; echo "rc=$?")
case $out in
    *"The import did not run (exit 1)"*"Import from the master node"*rc=0) ok "a failed import prints the retry hint and returns 0";;
    *) bad "a failed import was not reported as expected: $out";;
esac

# --- a group list that cannot be read.
fresh
: > "$store/.import-done"
groupsRc=1
out=$(_importFosScripts; echo "rc=$?")
case $out in
    *"could not be listed"*rc=0) [ ! -e "$store/1" ] && ok "an unreadable group list makes no folder and returns 0" || bad "a folder was made";;
    *) bad "an unreadable group list was not reported: $out";;
esac
# An HTML error body from the script is no group list.
fresh
: > "$store/.import-done"
groupsOut='<html>error</html>'
_importFosScripts >/dev/null
[ -z "$(ls -A "$store" | grep -v '^\.import-done$')" ] \
    && ok "an HTML body is not parsed as a group list" || bad "folders were made from an HTML body"

# --- a missing store, and a symlink store, are left alone.
rm -rf "$tmp/fog"; mkdir -p "$tmp/fog"; : > "$log"
_importFosScripts >/dev/null
[ ! -e "$store" ] && ! grep -q '^import ' "$log" \
    && ok "a missing store: no import, nothing created" || bad "a missing store was acted on"
mkdir -p "$tmp/elsewhere"
ln -s "$tmp/elsewhere" "$store"
: > "$log"
_importFosScripts >/dev/null
[ -z "$(ls -A "$tmp/elsewhere")" ] && ! grep -q '^import ' "$log" \
    && ok "a store that is a symlink: no import, nothing written through it" || bad "a symlink store was written through"

# --- the group folder is a symlink: not replaced, not followed.
rm -rf "$tmp/fog"; fresh
: > "$store/.import-done"
mkdir -p "$tmp/target"
ln -s "$tmp/target" "$store/1"
_importFosScripts >/dev/null
[ -z "$(ls -A "$tmp/target")" ] && [ -L "$store/1" ] \
    && ok "a group entry that is a symlink is left alone and not written through" \
    || bad "a symlinked group entry was followed"
exit $fail
