#!/bin/bash
# tests/installer-storage-writes-as-svc.test.sh
#
# Root writes nothing inside a directory the storage account owns.
#
# The installer runs as root. The storage account owns /images, the capture
# directory and service/ipxe, and its FTP credential is on every FOS client, so
# it can plant a symlink there (fog.postinit -> /etc/shadow). A root write
# through that link lands on the target, and a check before the write cannot
# hold, because the account can plant the link again after the check. So those
# writes run as the account itself, through _asSvc.
#
# Checks:
# - configureStorage, taken from the source and run against a temp tree: every
#   mkdir, touch, chmod, chown, cp and sed that runs as root (outside _asSvc)
#   names only the share directory itself, whose parent root controls. The
#   capture directory and the starter files are created, through _asSvc.
# - No plain cp or cat reads or writes $ipxedir or $tftproot in
#   lib/common/functions.sh and bin/restorekernel.sh: writes go through
#   _asSvc, reads through _svcCopyOut. A root read follows a planted link
#   too, and copies its target out.
# - _svcCopyOut leaves no file behind when the read fails, and copies a
#   readable file. Its root branch (the account cannot reach the directory)
#   refuses a planted link.
# - _rootOnlyDir accepts / and refuses a directory a non-root user owns.
# - _asSvc refuses to run as uid 0.
#
# No install, no network, no root. Exit status 0 = pass, 1 = fail.
set -u
repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
src="$repo/lib/common/functions.sh"
fail=0
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT

# --- configureStorage: record every root-context write.
fn=$(awk '/^configureStorage\(\) \{/,/^}/' "$src")
if [ -z "$fn" ]; then
    echo "  FAIL  configureStorage was not found in $src"; exit 1
fi
rootlog="$tmp/root.log"
: > "$rootlog"
mkdir -p "$tmp/root-owned"
for c in mkdir touch chmod chown cp sed; do
    eval "$c() { echo \"$c \$*\" >> \"\$rootlog\"; command $c \"\$@\"; }"
done
# The test user plays the storage account: _asSvc runs the real binaries,
# bypassing the recording stubs above.
_asSvc() {
    if [ "$1" = /bin/sh ]; then "$@"; else env "$@"; fi
}
STORAGE_image_share_path="$tmp/root-owned/images/"
storageLocationCapture="$tmp/root-owned/images/dev/"
SVC_user=$(id -un)
error_log="$tmp/error.log"
dots() { :; }
errorStat() { [ "$1" -eq 0 ] || echo "  FAIL  configureStorage reported status $1"; [ "$1" -eq 0 ] || fail=1; }
setSELinuxContext() { :; }
# Only the share's parent is root-controlled, as / is on a real server.
_rootControlledDir() { [ "$1" = "$tmp/root-owned" ]; }
eval "$fn"
configureStorage

share="$tmp/root-owned/images"
bad=$(grep -vE "^(mkdir|chown [0-9]+:[0-9]+|chmod 775) ($share|$share/\.)\$" "$rootlog")
if [ -z "$bad" ]; then
    echo "  ok    configureStorage writes as root only on the share directory itself"
else
    echo "  FAIL  configureStorage wrote inside the storage tree as root:"
    printf '        %s\n' "$bad"
    fail=1
fi
for p in "$share/dev" "$share/.mntcheck" "$share/dev/.mntcheck" \
    "$share/postdownloadscripts/fog.postdownload" "$share/dev/postinitscripts/fog.postinit"; do
    if [ ! -e "$p" ]; then
        echo "  FAIL  configureStorage did not create $p"; fail=1
    fi
done
head -1 "$share/dev/postinitscripts/fog.postinit" 2>/dev/null | grep -q '^#!/bin/bash' \
    && grep -q '^#\. \${postinitpath}<SCRIPTNAME>$' "$share/dev/postinitscripts/fog.postinit" \
    && echo "  ok    the starter scripts are created with the same text as before" \
    || { echo "  FAIL  fog.postinit text is wrong"; fail=1; }
[ "$(stat -c %a "$share/dev/postinitscripts/fog.postinit")" = 775 ] \
    && echo "  ok    a created starter script gets mode 775" \
    || { echo "  FAIL  fog.postinit is not mode 775"; fail=1; }
# A second run rewrites nothing that exists.
echo "# admin edit" >> "$share/dev/postinitscripts/fog.postinit"
: > "$rootlog"
configureStorage
grep -q '^# admin edit$' "$share/dev/postinitscripts/fog.postinit" \
    && echo "  ok    a second run keeps an admin's edit" \
    || { echo "  FAIL  a second run rewrote fog.postinit"; fail=1; }
unset -f mkdir touch chmod chown cp sed

# --- every cp or cat that reads or writes $ipxedir or $tftproot runs through
# _asSvc. A root read follows a planted link too, and copies its target out.
lines=$(grep -nE '(^|[^_[:alnum:]])(cp|cat) [^#]*"?\$\{?(ipxedir|tftproot)' "$src" "$repo/bin/restorekernel.sh" \
    | grep -vE '^[^:]+:[0-9]+:[[:space:]]*#' | grep -vE '_asSvc (cp|cat) ')
if [ -z "$lines" ]; then
    echo "  ok    no plain cp or cat touches \$ipxedir or \$tftproot as root"
else
    echo "  FAIL  copy to or from a storage-owned tree as root:"
    printf '        %s\n' "$lines"
    fail=1
fi

# --- _svcCopyOut: a failed read leaves no file behind; a good one copies.
fn=$(awk '/^_svcCopyOut\(\) \{/,/^}/' "$src")
if [ -z "$fn" ]; then
    echo "  FAIL  _svcCopyOut was not found in $src"; fail=1
else
    eval "$fn"
    _asSvc() { "$@"; }
    mkdir -p "$tmp/svc" "$tmp/out"
    echo kernel > "$tmp/svc/bzImage"
    if _svcCopyOut "$tmp/svc/missing" "$tmp/out/missing" || [ -e "$tmp/out/missing" ] \
        || ls "$tmp/out"/missing.tmp.* >/dev/null 2>&1; then
        echo "  FAIL  a failed _svcCopyOut left a file or reported success"; fail=1
    else
        echo "  ok    a failed _svcCopyOut leaves no file behind"
    fi
    _svcCopyOut "$tmp/svc/bzImage" "$tmp/out/bzImage" \
        && [ "$(cat "$tmp/out/bzImage")" = kernel ] \
        && echo "  ok    _svcCopyOut copies a readable file" \
        || { echo "  FAIL  _svcCopyOut did not copy a readable file"; fail=1; }
    # The root branch: the account made its directory unreachable (chmod 000)
    # after planting a link, so _asSvc's probe fails and root reads. Root must
    # refuse the link, and still copy a plain file.
    _asSvc() { return 1; }
    echo secret > "$tmp/shadow"
    ln -s "$tmp/shadow" "$tmp/svc/refind.conf"
    if _svcCopyOut "$tmp/svc/refind.conf" "$tmp/out/refind.conf" || [ -e "$tmp/out/refind.conf" ]; then
        echo "  FAIL  the root branch of _svcCopyOut followed a planted link"; fail=1
    else
        echo "  ok    the root branch of _svcCopyOut refuses a planted link"
    fi
    _svcCopyOut "$tmp/svc/bzImage" "$tmp/out/bzImage2" \
        && [ "$(cat "$tmp/out/bzImage2")" = kernel ] \
        && echo "  ok    the root branch of _svcCopyOut copies a plain file" \
        || { echo "  FAIL  the root branch of _svcCopyOut did not copy a plain file"; fail=1; }
fi

# --- _rootOnlyDir: a directory this (non-root) user owns is not root-only.
fn=$(awk '/^_rootOnlyDir\(\) \{/,/^}/' "$src")
if [ -z "$fn" ]; then
    echo "  FAIL  _rootOnlyDir was not found in $src"; fail=1
elif eval "$fn" && ! _rootOnlyDir "$tmp" && _rootOnlyDir /; then
    echo "  ok    _rootOnlyDir accepts / and refuses a user-owned directory"
else
    echo "  FAIL  _rootOnlyDir misjudged / or a user-owned directory"; fail=1
fi

# --- _asSvc refuses uid 0.
unset -f _asSvc
fn=$(awk '/^_asSvc\(\) \{/,/^}/' "$src")
findSetpriv() { echo /bin/true; }
SVC_user=root
if [ -z "$fn" ]; then
    echo "  FAIL  _asSvc was not found in $src"; fail=1
elif eval "$fn" && _asSvc true; then
    echo "  FAIL  _asSvc ran as root"; fail=1
else
    echo "  ok    _asSvc refuses to run as uid 0"
fi
exit $fail
