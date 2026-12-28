#!/bin/bash
# tests/installer-fos-scripts-store.test.sh
#
# The FOS script store folder is created by the installer, on the FOG server
# only, and only where root alone controls its parent.
#
# The scripts FOS runs as root live in ${fogprogramdir}/fos-scripts, one set
# per storage group, root:${apacheuser} mode 2770. No share, NFS export, FTP
# root or TFTP root holds them, so a host that reaches a share cannot write a
# script that FOS runs as root.
#
# Checks (_ensureFosScriptsStore and _asWebUser, taken from the source and run
# against a temp tree; no root needed, chown is recorded):
# - it creates the folder, chowns it root:${apacheuser}, sets 2770, and labels
#   it httpd_sys_rw_content_t;
# - it is idempotent and keeps what the folder holds;
# - a symlink at the store path is refused, and its target is not touched;
# - a program folder that root alone does not control is skipped, with a
#   Skipped line, and nothing is created;
# - configureStorage creates no script folder (installer-storage-writes-as-svc
#   covers its writes);
# - bin/installfog.sh calls _ensureFosScriptsStore and _importFosScripts once
#   each, in the full-server branch only, after updateStorageNodeCredentials
#   and before recordGitUpdateSettings.
#
# No install, no network, no root. Exit status 0 = pass, 1 = fail.
set -u
repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
src="$repo/lib/common/functions.sh"
inst="$repo/bin/installfog.sh"
fail=0
tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT

ok() { echo "  ok    $1"; }
bad() { echo "  FAIL  $1"; fail=1; }

fn=$(awk '/^_ensureFosScriptsStore\(\) \{/,/^}/' "$src")
if [ -z "$fn" ]; then
    bad "_ensureFosScriptsStore was not found in $src"; exit 1
fi

error_log="$tmp/error.log"
apacheuser=$(id -un)
calls="$tmp/calls.log"
: > "$calls"
dots() { printf 'dots %s\n' "$*" >> "$calls"; }
errorStat() { [ "$1" -eq 0 ] || { echo "  FAIL  errorStat got status $1"; fail=1; }; }
setSELinuxContext() { printf 'selinux %s %s\n' "$1" "$2" >> "$calls"; }
# The real chown to root fails without root: record it, and check the owner
# argument. The folder keeps this user as owner.
chown() { printf 'chown %s %s\n' "$1" "$2" >> "$calls"; }
rootdirs="$tmp/fog"
_rootControlledDir() { [ "$1" = "$rootdirs" ]; }
eval "$fn"

# --- a root-controlled program folder.
mkdir -p "$rootdirs"
fogprogramdir="$rootdirs/"
out=$(_ensureFosScriptsStore; echo "rc=$?")
store="$rootdirs/fos-scripts"
[ -d "$store" ] && ok "the store folder is created" || bad "the store folder was not created"
[ "$(stat -c %a "$store")" = 2770 ] \
    && ok "the store folder is mode 2770" \
    || bad "the store folder is mode $(stat -c %a "$store"), not 2770"
grep -qx "chown root:$apacheuser $store" "$calls" \
    && ok "the store folder is chowned root:\${apacheuser}" \
    || bad "no chown root:\${apacheuser} on the store folder: $(grep chown "$calls")"
grep -qx "selinux $store httpd_sys_rw_content_t" "$calls" \
    && ok "the store folder is labeled httpd_sys_rw_content_t" \
    || bad "the store folder was not labeled httpd_sys_rw_content_t"
case $out in *rc=0) ok "it returns 0";; *) bad "it did not return 0: $out";; esac

# --- idempotent, and keeps what the folder holds.
mkdir -p "$store/1/postinit"
echo keep > "$store/1/postinit/fog.postinit"
_ensureFosScriptsStore >/dev/null
[ "$(cat "$store/1/postinit/fog.postinit")" = keep ] \
    && ok "a second run keeps the scripts the store holds" \
    || bad "a second run changed a stored script"

# --- a symlink at the store path is refused.
rm -rf "$rootdirs"
mkdir -p "$rootdirs" "$tmp/elsewhere"
ln -s "$tmp/elsewhere" "$rootdirs/fos-scripts"
: > "$calls"
out=$(_ensureFosScriptsStore; echo "rc=$?")
case $out in
    *"is a symlink"*rc=1) ok "a symlink at the store path is refused with a non-zero status";;
    *) bad "a symlink at the store path was not refused: $out";;
esac
[ "$(stat -c %a "$tmp/elsewhere")" != 2770 ] && ! grep -q '^chown' "$calls" \
    && ok "the symlink target is not chowned or chmoded" \
    || bad "the symlink target was changed"

# --- a program folder that root does not control is skipped.
rm -rf "$rootdirs"
mkdir -p "$tmp/other"
fogprogramdir="$tmp/other/"
: > "$calls"
out=$(_ensureFosScriptsStore; echo "rc=$?")
case $out in
    *Skipped*rc=0) ok "an uncontrolled program folder prints Skipped and returns 0";;
    *) bad "an uncontrolled program folder was not skipped: $out";;
esac
[ ! -e "$tmp/other/fos-scripts" ] && ! grep -q '^chown' "$calls" \
    && ok "nothing is created or chowned there" \
    || bad "the store was created in an uncontrolled folder"

# --- configureStorage creates no script folder.
cs=$(awk '/^configureStorage\(\) \{/,/^}/' "$src")
if printf '%s' "$cs" | grep -qE 'postdownloadscripts|postinitscripts|fog\.postinit|fog\.postdownload'; then
    bad "configureStorage still names a script folder or a starter script"
else
    ok "configureStorage names no script folder or starter script"
fi

# --- the wiring in bin/installfog.sh.
for f in _ensureFosScriptsStore _importFosScripts; do
    n=$(grep -cE "^[[:space:]]+$f\$" "$inst")
    [ "$n" = 1 ] && ok "installfog.sh calls $f once" || bad "installfog.sh calls $f $n times"
done
srv=$(awk '/^            case \$\{FOG_install_type\} in$/{c++} c==2' "$inst")
# Within the second case (the one that builds the server or the node).
nodeLines=$(printf '%s\n' "$srv" | awk '/^                \[Ss\]\)$/{f=1} /^                \[Nn\]\)$/{f=0} f')
fullLines=$(printf '%s\n' "$srv" | awk '/^                \[Nn\]\)$/{f=1} f')
if printf '%s\n' "$nodeLines" | grep -qE '_ensureFosScriptsStore|_importFosScripts'; then
    bad "a storage node install calls the script store functions"
else
    ok "the storage node branch does not call the script store functions"
fi
if printf '%s\n' "$fullLines" | grep -qE '^ +_ensureFosScriptsStore$' \
    && printf '%s\n' "$fullLines" | grep -qE '^ +_importFosScripts$'; then
    ok "the full-server branch calls both"
else
    bad "the full-server branch does not call both"
fi
a=$(grep -nE '^ +updateStorageNodeCredentials$' "$inst" | tail -1 | cut -d: -f1)
b=$(grep -nE '^ +_ensureFosScriptsStore$' "$inst" | cut -d: -f1)
c=$(grep -nE '^ +_importFosScripts$' "$inst" | cut -d: -f1)
d=$(grep -nE '^ +recordGitUpdateSettings$' "$inst" | tail -1 | cut -d: -f1)
if [ -n "$a" ] && [ -n "$b" ] && [ -n "$c" ] && [ -n "$d" ] \
    && [ "$a" -lt "$b" ] && [ "$b" -lt "$c" ] && [ "$c" -lt "$d" ]; then
    ok "the order is updateStorageNodeCredentials, store, import, recordGitUpdateSettings"
else
    bad "the order is wrong (credentials $a, store $b, import $c, record $d)"
fi
exit $fail
