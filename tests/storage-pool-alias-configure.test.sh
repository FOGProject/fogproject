#!/bin/bash
#
# Runs the installer steps of the NFSv4 pool aliases with real bind mounts (#3322).
#
#   tests/storage-pool-alias-configure.test.sh
#
# The real configureAdditionalStoragePools and configureAdditionalPoolAliases
# run in the order of bin/installfog.sh, as root in tests/lib/ns-root.sh, as does the
# boot helper that they install. /etc, /run and /images are scratch folders
# there. Only these are stand-ins: the plan from the database, the filesystem
# UUID that findmnt prints (a tmpfs has none), exportfs, systemctl and nginx.
#
# Each installer run is `run <plan line>...`. The good pool is 7 in every case.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"

if [[ ${1:-} != --as-root ]]; then
    WORK="$(mktemp -d)" || exit 1
    chmod 0755 "$WORK"
    trap 'rm -rf "$WORK"' EXIT
    if ! bash "$HERE/lib/ns-root.sh" --probe 2>/dev/null; then
        echo "  SKIP  NOTHING WAS TESTED: no user and mount namespaces here"
        # The database legs of CI allow them, so there a skip is a fault.
        [[ -z ${GITHUB_ACTIONS:-} || -z ${FOG_TEST_DSN:-} ]] || exit 1
        exit 0
    fi
    bash "$HERE/lib/ns-root.sh" "$WORK" bash "$HERE/$(basename "${BASH_SOURCE[0]}")" --as-root
    exit
fi
[[ -n ${FOG_NS_ROOT:-} ]] || { echo "ERROR: --as-root is only for tests/lib/ns-root.sh" >&2; exit 1; }
umask 022

PASS=0; FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

# An /etc of our own, with what the tools need to run.
mkdir -p /tmp/etc /images /run
mount -t tmpfs -o mode=0755 disk_images /images && mkdir /images/dev || { echo "ERROR: no scratch /images" >&2; exit 1; }
for f in passwd group nsswitch.conf ld.so.cache alternatives; do
    [[ ! -e /etc/$f ]] || cp -a "/etc/$f" /tmp/etc/ 2>/dev/null
done
mount -t tmpfs -o mode=0755 tmpfs /etc || { echo "ERROR: no scratch /etc" >&2; exit 1; }
cp -a /tmp/etc/. /etc/
mkdir -p /etc/fog /etc/exports.d /etc/systemd/system

# The stand-ins are commands, because the boot helper is a process of its own.
mkdir -p /tmp/bin
cat > /tmp/bin/findmnt <<'EOF'
#!/bin/bash
if [[ "$*" == '-rn -o UUID --target '* ]]; then
    source=$(/usr/bin/findmnt -rn -o SOURCE --target "$5") || exit 1
    # The part in brackets is the folder of a bind mount.
    source=${source%%\[*}
    [[ ! -e /tmp/uuid/$source ]] || { cat "/tmp/uuid/$source"; exit; }
    echo "${source//_/-}"
    exit
fi
exec /usr/bin/findmnt "$@"
EOF
for f in exportfs systemctl nginx; do printf '#!/bin/bash\necho "%s $*" >> /tmp/calls\n' "$f" > "/tmp/bin/$f"; done
chmod 755 /tmp/bin/*
mkdir /tmp/uuid
export PATH="/tmp/bin:$PATH"

# shellcheck source=/dev/null
. "$REPO/lib/common/functions.sh" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$REPO/lib/common/storage-pool-aliases.sh"
error_log=/tmp/error.log
workingdir="$REPO/bin"
FOG_os_id=2
WEB_server_engine=nginx
novhost=''
NET_fog_server_ip=192.0.2.1
SVC_user=root
STORAGE_image_share_path=/images
STORAGE_rebuild_nfs_exports=yes
nfsconfig=/etc/exports
nfsfogexports=/etc/exports.d/fog.exports
V3=/etc/exports.d/fog-pools.exports
V4=/etc/exports.d/fog-pools-v4.exports
STATE=/etc/fog/storage-pool-aliases
_asSvc() { "$@"; }
_runMaintenanceScript() {
    [[ $* != *--mode=aliases ]] || { cat /tmp/plan; return; }
    cut -f 1,2 /tmp/plan
}

echo '/images *(ro,sync,fsid=0)' > "$nfsfogexports"
: > "$nfsconfig"

# disk <name>: a pool on a filesystem of its own.
disk() {
    mkdir -p "/srv/$1"
    mount -t tmpfs -o mode=0755 "disk_$1" "/srv/$1"
    mkdir "/srv/$1/dev"
    echo "$1" > "/srv/$1/name"
}
# line <id> <name>: its plan line.
line() { printf '%s\t/srv/%s\tdisk-%s\n' "$1" "$2" "$2"; }
run() {
    printf '%s\n' "$@" > /tmp/plan
    : > "$error_log"
    : > /tmp/screen
    configureAdditionalStoragePools >> /tmp/screen 2>&1
    configureAdditionalPoolAliases >> /tmp/screen 2>&1
}
# The helper as the boot service runs it: /run is empty, and no alias is mounted.
reboot() {
    local target
    for target in $(findmnt -rn -o TARGET | grep '^/images/\.fog-pools-' | sort -r); do umount "$target"; done
    rm -f /run/fog-pool-aliases/exports
    "$STATE/restore" > /tmp/screen 2>&1
}
rows() { grep -v '^#' "$V4" 2>/dev/null | cut -d ' ' -f 1 | tr '\n' ' '; }
ids() { grep "^$2[ /]" "$1" | grep -o 'fsid=[0-9]*' | cut -d = -f 2 | tr '\n' ' '; }
mounted() { findmnt -rn -o TARGET | grep '^/images/\.fog-pools-' | sort | tr '\n' ' '; }
warned() { grep -c '^Warning: .*NFSv4 pool alias' /tmp/screen; }
A=/images/.fog-pools-
both() { local id; for id; do printf '%s ' "$A$id" "$A$id/dev"; done; }

echo '== no additional pool =='
before=$(find /etc /run | sort)
run
is "$(find /etc /run | sort)" "$before" 'a server with no additional pool gets no new file'

echo '== two pools =='
disk good
disk two
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)" '' 'two good pools give no warning'
is "$(rows)" "$(both 7 8)" 'both aliases are exported'
is "$(mounted)" "$(both 7 8)" 'both aliases are mounted'
is "$(cat "${A}7/name" "${A}8/name")" $'good\ntwo' 'each alias shows its own pool'
seven=$(ids "$V4" "${A}7"); eight=$(ids "$V4" "${A}8")
mountIDs() { findmnt -rn -o ID --mountpoint "${A}7"; findmnt -rn -o ID --mountpoint "${A}7/dev"; }
mount7=$(mountIDs)
flushes() { grep -c '^exportfs -f$' /tmp/calls || :; }
beforeFlushes=$(flushes)
run "$(line 7 good)" "$(line 8 two)"
is "$(mountIDs)" "$mount7" 'a repeat installer run leaves existing binds mounted'
is "$(ids "$V4" "${A}7")$(ids "$V4" "${A}8")" "$seven$eight" 'a repeat installer run retains export IDs'
is "$(flushes)" "$beforeFlushes" 'a repeat installer run does not flush the NFS export cache'
mkdir /tmp/hidden-alias-parent
mount --bind /images /tmp/hidden-alias-parent
mount --make-private /tmp/hidden-alias-parent
is "$(stat -c '%u:%g:%a' /tmp/hidden-alias-parent/.fog-pools-7)" 0:0:0 'the hidden alias target stays root-owned and mode 000'
umount /tmp/hidden-alias-parent
rmdir /tmp/hidden-alias-parent

echo '== a pool is added =='
disk three
run "$(line 5 three)" "$(line 7 good)" "$(line 8 two)"
is "$(flushes)" "$beforeFlushes" 'adding a pool does not flush unchanged exports'
is "$(rows)" "$(both 5 7 8)" 'the new alias is exported too'
is "$(ids "$V4" "${A}7")$(ids "$V4" "${A}8")" "$seven$eight" 'the aliases that were there keep their IDs'
is "$(cat "$V3" "$V4" "$nfsfogexports" | grep -v '^#' | grep -o 'fsid=[0-9]*' | sort | uniq -d)" '' \
    'no NFSv3 or NFSv4 export shares an ID'
is "$(mountIDs)" "$mount7" 'the aliases that were there stay mounted'

echo '== a pool is removed =='
five=$(ids "$V4" "${A}5")
run "$(line 7 good)" "$(line 8 two)"
is "$(flushes)" "$((beforeFlushes + 1))" 'removing a pool flushes old export references once'
is "$(rows)" "$(both 7 8)" 'its alias is not exported'
is "$(mounted)" "$(both 7 8)" 'its alias is not mounted'
[[ ! -e ${A}5 && -e /srv/three/name ]] && ok 'its empty folder is gone and its data stays' || bad 'the folder or the data of the removed pool is wrong'
is "$(mountIDs)" "$mount7" 'the other aliases stay mounted'
is "$(ids "$V4" "${A}7")$(ids "$V4" "${A}8")" "$seven$eight" 'the other aliases keep their IDs'
disk four
run "$(line 7 good)" "$(line 8 two)" "$(line 9 four)"
new=" $(ids "$V3" /srv/four)$(ids "$V4" "${A}9")"
clash=''
for id in $five; do [[ $new != *" $id "* ]] || clash+="$id "; done
is "$clash" '' 'a new pool does not get the IDs of the removed alias'
run "$(line 5 three)" "$(line 7 good)" "$(line 8 two)" "$(line 9 four)"
is "$(ids "$V4" "${A}5")" "$five" 'the removed pool is back and has its old IDs'
run "$(line 7 good)" "$(line 8 two)"

echo '== the administrator exports a pool =='
echo '/srv/two *(rw,fsid=90)' > "$nfsconfig"
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)" "$(both 7)" 'a pool that an admin export names has no alias export'
is "$(mounted)" "$(both 7)" 'its alias is not mounted'
[[ ! -e ${A}8 ]] && ok 'its alias folder is gone' || bad 'its alias folder is still there'
: > "$nfsconfig"
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(ids "$V4" "${A}8")" "$(both 7 8)$eight" 'the admin export is gone: the alias is back with its IDs'

echo '== the storage account cannot write a pool =='
mount -o remount,ro /srv/two
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(mounted)" "$(both 7)$(both 7)" 'a pool that is read-only has no alias'
mount -o remount,rw /srv/two
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(ids "$V4" "${A}8")" "$(both 7 8)$eight" 'it is writable again: the alias is back with its IDs'

echo '== a failed web reload retains the prior NFSv3 exports =='
printf '#!/bin/bash\nexit 1\n' > /tmp/bin/nginx
run "$(line 7 good)" "$(line 8 two)"
_installerOwnsPoolExports "$V3" && ok 'the prior NFSv3 export file remains managed' || bad 'the prior NFSv3 export file was lost'
is "$(rows)$(mounted)" "$(both 7 8)$(both 7 8)" 'a failed web reload keeps the previously valid aliases'
reboot
is "$(rows)$(mounted)" "$(both 7 8)$(both 7 8)" 'the unchanged aliases recover after restart'
printf '#!/bin/bash\n' > /tmp/bin/nginx
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(ids "$V4" "${A}7")$(ids "$V4" "${A}8")" "$(both 7 8)$seven$eight" 'the exports are back with the same IDs'

echo '== the installer stops between the two steps =='
# An interrupted transition leaves restoration disabled, but does not touch
# the live rows or binds until the service is restarted.
: > "$STATE/disabled"
reboot
is "$(rows)" '' 'a restart leaves aliases disabled after an interrupted transition'
run "$(line 7 good)" "$(line 8 two)"

echo '== a restart =='
reboot
is "$? $(rows)" "0 $(both 7 8)" 'the boot helper exports both'
is "$(cat "$STATE/target-7" 2>/dev/null)" "$(umount "${A}7/dev" "${A}7"; stat -c %i "${A}7")" 'the record holds the inode only'
echo "99999:$(stat -c %i "${A}7")" > "$STATE/target-7"
reboot
is "$? $(rows)" "0 $(both 7 8)" 'an older record with another device number is accepted'

echo '== one failed pool beside a good one =='
umount "${A}7/dev" "${A}7"
rmdir "${A}7"
mkdir "$A.other" "${A}7"
[[ $(stat -c %i "${A}7") != "$(sed 's/.*://' "$STATE/target-7")" ]] || bad 'the foreign folder has the recorded inode, so this case tests nothing'
record=$(cat "$STATE/target-7")
reboot
is "$? $(rows)" "1 $(both 8)" 'boot: the good pool is exported, and the helper still fails'
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)" "$(both 8)" 'installer: the good pool is exported'
is "$(warned)" 1 'installer: the failure is reported'
is "$(cat "$STATE/target-7")$(stat -c %F "${A}7")" "${record}directory" 'the foreign folder and the record stay'
reboot
is "$? $(rows)" "1 $(both 8)" 'the good pool is exported after the next restart too'
rmdir "${A}7" "$A.other"
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'the foreign folder is gone: the pool is back'

echo '== a busy alias =='
mount8=$(findmnt -rn -o ID --mountpoint "${A}8")
exec 8< "${A}7/name"
run "$(line 8 two)"
is "$(rows)" "$(both 8)" 'a removed pool with a busy alias: only the other pool is exported'
is "$(warned) $(grep -cx "${A}7" "$error_log")" '1 1' 'the busy alias is reported by name'
is "$(grep -cF "NFSv4 pool alias ${A}7 is still busy. Unmount this pool on its NFS clients, then rerun the FOG installer." /tmp/screen)" 1 'the successful installer names the busy alias and tells the admin how to release it'
is "$(findmnt -rn -o ID --mountpoint "${A}8")" "$mount8" 'the other alias stays mounted'
run "$(line 7 three)" "$(line 8 two)"
is "$(cat "${A}7/name") $(rows)" "good $(both 8)" 're-adding the retired alias with another disk never exports the old bind'
is "$(warned)" 1 'the mismatched busy alias is reported'
run "$(line 7 good)" "$(line 8 two)"
is "$(cat "${A}7/name") $(rows)" "good $(both 7 8)" 're-adding the same alias with its original disk serves only that disk'
run "$(line 8 two)"
is "$(rows)" "$(both 8)" 'removing that alias again withdraws it while the client still holds it'
exec 8<&-
run "$(line 8 two)"
is "$(cat /tmp/screen)$(mounted)" "$(both 8)" 'it is not busy any more: the next run unmounts it'
[[ ! -e ${A}7 ]] && ok '...and removes its folder' || bad '...but leaves its folder'
run "$(line 7 good)" "$(line 8 two)"
exec 8< "${A}7/name"
run "$(line 7 three)" "$(line 8 two)"
is "$(cat "${A}7/name") $(rows)" "good $(both 8)" 'a busy alias that shows the old source has no export'
is "$(warned)" 1 '...and is reported'
run "$(line 7 three)" "$(line 8 two)"
is "$(rows)$(warned)" "$(both 8)1" '...also on the next run with the same plan'
exec 8<&-
run "$(line 7 three)" "$(line 8 two)"
is "$(cat "${A}7/name" "${A}8/name") $(rows)" $'three\ntwo '"$(both 7 8)" 'it is not busy any more: the alias shows the new source'
run "$(line 7 good)" "$(line 8 two)"
is "$(cat "${A}7/name") $(rows)" "good $(both 7 8)" 'an alias that is not busy follows its source at once'

echo '== a disk is replaced =='
echo new-uuid > /tmp/uuid/disk_two
reboot
is "$? $(rows)" "0 $(both 7)" 'boot: a pool with another UUID has no alias, and that is no failure'
run "$(line 7 good)" "$(printf '8\t/srv/two\tnew-uuid')"
is "$(rows)$(ids "$V4" "${A}8")" "$(both 7 8)$eight" 'the new UUID is recorded: the alias is back with its IDs'
rm /tmp/uuid/disk_two
run "$(line 7 good)" "$(line 8 two)"

echo '== the disk of the image share is missing =='
reboot
umount "${A}7/dev" "${A}7" "${A}8/dev" "${A}8"
record=$(cat "$STATE"/target-*)
# The folder below, as the boot helper sees it without the disk.
mount -t tmpfs -o mode=0755 disk_below /images
reboot
is "$? $(rows)$(ls -A /images)" '1 ' 'boot: no alias folder on the disk below, no export, and the helper fails'
is "$(grep -c 'is not on the file system of the installation' /tmp/screen)" 1 'the reason is in the log'
is "$(cat "$STATE"/target-*)" "$record" 'the records of the alias folders stay'
umount /images
reboot
is "$? $(rows)" "0 $(both 7 8)" 'the disk is back: both aliases are exported'

echo '== the boot unit =='
mkdir -p '/srv/a b'
mount -t tmpfs -o mode=0755 disk_spaced '/srv/a b'
mkdir -p '/srv/a b/pool/dev'
run "$(line 7 good)" "$(printf '12\t/srv/a b/pool\tdisk-spaced')"
unit=/etc/systemd/system/fog-pool-aliases.service
is "$(rows)" "$(both 7 12)" 'a pool with a space in its path has an alias'
if command -v systemd-escape >/dev/null 2>&1; then
    is "$(grep '^After=' "$unit")" 'After=local-fs.target images.mount srv-good.mount srv-a\x20b.mount' 'it waits for the mount of the image share and of each pool'
else
    echo '  SKIP  the mount units of the pools: no systemd-escape here'
fi
is "$(grep -cE '^(Requires|BindsTo|Requisite|RequiresMountsFor)=' "$unit")" 0 'it does not require one'

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || { sed 's/^/  log   /' "$error_log"; exit 1; }
exit 0
