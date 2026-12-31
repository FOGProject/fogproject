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
    sources=$(/usr/bin/findmnt -rn -o SOURCE --target "$5") || exit 1
    # The real one prints a line for each mount at the place, and an empty one
    # for a mount with no UUID.
    while IFS= read -r source; do
        # The part in brackets is the folder of a bind mount.
        source=${source%%\[*}
        if [[ $source == no_uuid ]]; then
            echo
        elif [[ -e /tmp/uuid/$source ]]; then
            cat "/tmp/uuid/$source"
        else
            echo "${source//_/-}"
        fi
    done <<< "$sources"
    exit
fi
exec /usr/bin/findmnt "$@"
EOF
for f in systemctl nginx; do printf '#!/bin/bash\necho "%s $*" >> /tmp/calls\n' "$f" > "/tmp/bin/$f"; done
cp "$HERE/lib/fake-exportfs.sh" /tmp/bin/exportfs
# An alias that is unmounted while the server exports it shows the folder below.
cat > /tmp/bin/umount <<'EOF'
#!/bin/bash
! grep -qF "${*: -1}  " /tmp/exportfs.table || echo "umount of an exported folder: ${*: -1}" >> /tmp/calls
exec /usr/bin/umount "$@"
EOF
# With /tmp/swap, another process changes the folder between a check and the
# next step: the storage account can write the image folder.
cat > /tmp/bin/ls <<'EOF'
#!/bin/bash
/usr/bin/ls "$@"
rc=$?
if [[ -e /tmp/swap ]]; then
    target=$(cat /tmp/swap)
    rm /tmp/swap
    mv "$target" "$target.moved"
    ln -s /srv/victim "$target"
fi
exit "$rc"
EOF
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
    if [[ $* == *--mode=aliases ]]; then
        [[ ! -e /tmp/plan.fails ]] || { cat /tmp/plan.fails; return 1; }
        cat /tmp/plan
        return
    fi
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
markers() { (cd /etc/fog && ls nfs-refresh-pending.* 2>/dev/null); }
# served <folder>: how many lines the NFS server has for it.
served() { grep -c "^$1[ /]" /tmp/exportfs.table; }
# forget <folder>: the NFS server loses its lines.
forget() {
    local file
    for file in /tmp/exportfs.table /var/lib/nfs/etab; do
        grep -v "^$1[[:space:]/]" "$file" > /tmp/left
        cat /tmp/left > "$file"
    done
}
# stopped <number> <plan line>...: a run that is killed at that call of
# "exportfs -ra". All its shells are in a process group of their own.
stopped() {
    : > /tmp/refreshes
    set -m
    (
        run=$BASHPID stopAt=$1
        shift
        exportfs() {
            if [[ $1 == -ra ]]; then
                echo >> /tmp/refreshes
                [[ $(wc -l < /tmp/refreshes) != "$stopAt" ]] || kill -9 -- "-$run"
            fi
            command exportfs "$@"
        }
        run "$@"
    ) 2>/dev/null &
    wait "$!" 2>/dev/null
    is "$?" 137 "a run is stopped at refresh $1"
    set +m
}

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
# behind <command> [args]: runs it in the image folder without the pools on top.
behind() {
    mkdir /tmp/behind
    mount --bind /images /tmp/behind
    mount --make-private /tmp/behind
    (cd /tmp/behind && "$@")
    umount /tmp/behind
    rmdir /tmp/behind
}
is "$(behind stat -c '%u:%g:%a' .fog-pools-7)" 0:0:0 'the hidden alias target stays root-owned and mode 000'
# An older version gave it the mode 755. The pool on top keeps its own mode.
chmod 0751 /srv/good
behind chmod 755 .fog-pools-7
run "$(line 7 good)" "$(line 8 two)"
is "$(behind stat -c '%u:%g:%a' .fog-pools-7)" 0:0:0 'a hidden alias target with mode 755 gets the mode 000 below the live bind'
is "$(stat -c %a /srv/good) $(stat -c %a "${A}7")" '751 751' '...and the root of the pool keeps its mode'
is "$(mountIDs)$(flushes)" "$mount7$beforeFlushes" '...and the alias stays mounted and exported'
is "$(find /run/fog-pool-aliases -mindepth 1 -maxdepth 1 -type d)" '' '...and no inspection bind is left'
chmod 0755 /srv/good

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

echo '== a failed step withdraws the NFSv3 exports =='
printf '#!/bin/bash\nexit 1\n' > /tmp/bin/nginx
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(mounted)" "$(both 7 8)$(both 7 8)" 'no pool changed, so the web server is not asked and the aliases stay'
run "$(line 5 three)" "$(line 7 good)" "$(line 8 two)"
is "$(ls "$V3" 2>/dev/null)$(rows)$(mounted)" '' 'no NFSv3 pool export: no alias export and no alias mount'
reboot
is "$(rows)$(mounted)" '' '...and none after a restart'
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
touch "${A}7/foreign"
record=$(cat "$STATE/target-7")
reboot
is "$? $(rows)" "1 $(both 8)" 'boot: the good pool is exported, and the helper still fails'
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)" "$(both 8)" 'installer: the good pool is exported'
is "$(warned)" 1 'installer: the failure is reported'
is "$(cat "$STATE/target-7")$(stat -c %F "${A}7")" "${record}directory" 'the foreign folder and the record stay'
reboot
is "$? $(rows)" "1 $(both 8)" 'the good pool is exported after the next restart too'
rm "${A}7/foreign"
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'the foreign file is gone: FOG adopts the folder, and the pool is back'
rmdir "$A.other"

echo '== the image folder was copied to a larger disk =='
umount "${A}7/dev" "${A}7" "${A}8/dev" "${A}8"
mount -t tmpfs -o mode=0755 disk_larger /images
mkdir /images/dev
# Other folders first, so that the copies do not get the recorded inodes.
mkdir -p /images/old/{1..40}
mkdir -m 000 "${A}7"
mkdir -m 755 "${A}8"
old="$(cat "$STATE/target-7" "$STATE/target-8")"
new="$(stat -c %i "${A}7" "${A}8")"
[[ $old != "$new" ]] || bad 'the copies have the recorded inodes, so this case tests nothing'
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)$(mounted)" "$(both 7 8)$(both 7 8)" 'the empty copies of the alias folders are adopted'
is "$(cat "$STATE/target-7" "$STATE/target-8")" "$new" '...and recorded'
is "$(behind stat -c '%a' .fog-pools-8)" 0 '...and have the mode 000'
reboot
is "$? $(rows)" "0 $(both 7 8)" '...also after a restart'
umount "${A}7/dev" "${A}7" "${A}8/dev" "${A}8"
umount /images
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'the old disk is back: so are the aliases'

echo '== a run is stopped before the NFS server has the change =='
stopped 1 "$(line 5 three)" "$(line 7 good)" "$(line 8 two)"
is "$(grep -c '^/srv/three[ /]' "$V3") $(served /srv/three)" '2 0' 'the NFSv3 file has the new pool, and the server does not'
is "$(stat -c '%U %a' /etc/fog/nfs-refresh-pending.pools 2>/dev/null)" 'root 600' '...and a marker of root says so'
run "$(line 5 three)" "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(served /srv/three) $(served "${A}5")$(markers)" '2 2' 'the next run refreshes, and the markers are gone'
run "$(line 7 good)" "$(line 8 two)"
stopped 2 "$(line 5 three)" "$(line 7 good)" "$(line 8 two)"
is "$(rows) $(served "${A}5")$(markers)" "$(both 5 7 8) 0nfs-refresh-pending.aliases" 'the alias file has the new pool, and the server does not'
touch "$STATE/exports.Ab1Cd2"
run "$(line 5 three)" "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows) $(served "${A}5")$(markers)" "$(both 5 7 8) 2" 'the next run refreshes, and the marker is gone'
is "$(ls "$STATE" | grep -c '^exports\.')" 0 '...and so is the temporary file of the stopped run'
stopped 2 "$(line 7 good)" "$(line 8 two)"
is "$(rows) $(served "${A}5")" "$(both 7 8) 2" 'a run is stopped in the withdrawal of an alias'
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(mounted) $(served "${A}5")$(markers)" "$(both 7 8) 0" 'the next run ends it'
forget "${A}7"
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(served "${A}7")$(markers)" 2 'the server lost the lines of an alias without a marker: the run refreshes'
forget /srv/good
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(served /srv/good)$(markers)" 2 '...and the same for the NFSv3 lines of a pool'
stopped 1
is "$(ls "$V3" 2>/dev/null)$(served /srv/good)" "${V3}2" 'a run with no pool is stopped'
run
is "$(served /srv/good) $(served "${A}7")$(mounted)$(markers)" '0 0' 'the next run withdraws all, and leaves no marker'
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'the pools are back'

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
is "$(cat /tmp/screen)" '' '...and the screen does not ask to unmount an alias that is right again'
run "$(line 8 two)"
is "$(rows)" "$(both 8)" 'removing that alias again withdraws it while the client still holds it'
exec 8<&-
run "$(line 8 two)"
is "$(cat /tmp/screen)$(mounted)" "$(both 8)" 'it is not busy any more: the next run unmounts it'
[[ ! -e ${A}7 ]] && ok '...and removes its folder' || bad '...but leaves its folder'
is "$(ls "$STATE" | grep -cE '^mount-(dev-)?7$')" 0 '...and the records of its mounts'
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

echo '== two mounts at the place of a pool =='
mount --bind /srv/two /srv/two
is "$(findmnt -rn -o UUID --target /srv/two)" $'disk-two\ndisk-two' 'one disk is mounted twice'
reboot
is "$? $(rows)" "0 $(both 7 8)" 'boot: one disk that is mounted twice has its alias'
is "$(cat "${A}8/name")" two 'and the alias shows the pool'
umount "${A}8/dev" "${A}8"
umount /srv/two
mount -t tmpfs -o mode=0755 no_uuid /srv/two && mkdir /srv/two/dev
reboot
is "$? $(rows)" "0 $(both 7)" 'a mount with no UUID above the disk: no alias'
umount /srv/two
mount -t tmpfs -o mode=0755 disk_other /srv/two && mkdir /srv/two/dev
reboot
is "$? $(rows)" "0 $(both 7)" 'another disk above the disk: no alias'
umount /srv/two
mkdir /srv/under
mount -t tmpfs -o mode=0755 no_uuid /srv/under
mount -t tmpfs -o mode=0755 disk_under /srv/under && mkdir /srv/under/dev
run "$(line 7 good)" "$(line 8 two)" "$(line 11 under)"
is "$(rows)" "$(both 7 8)" 'a mount with no UUID below the disk: no alias'
umount /srv/under /srv/under
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)" "$(both 7 8)" 'one mount again: both aliases are there'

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

echo '== the folder behind a live alias cannot be protected =='
run "$(line 7 good)" "$(line 8 two)"
mount7=$(mountIDs)
behind mkdir .fog-pools-7/foreign
: > /tmp/calls
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(mountIDs)" "$(both 7 8)$mount7" 'a pool that did not change stays exported and mounted'
is "$(grep -cE '^exportfs -(ra|f)$' /tmp/calls)" 0 '...and its export is not touched'
is "$(wc -l < /tmp/screen) $(grep -c "^Warning: .*${A}7: .* it is not empty\. Next step: run umount -R ${A}7, move its files away, then rerun the FOG installer\. The pool stays exported\." /tmp/screen)" '1 1' \
    '...with one warning that names the folder, the reason and the next step'
rm "$STATE/mount-7" "$STATE/mount-dev-7"
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(mountIDs)$(grep -c 'The pool stays exported' /tmp/screen)" "$(both 7 8)${mount7}1" 'only the records of its mounts are missing too: the pool stays exported, as the screen says'
is "$(cat "$STATE/mount-7" "$STATE/mount-dev-7" 2>/dev/null)" "$(for id in $mount7; do echo "$(cat /proc/sys/kernel/random/boot_id) $id"; done)" '...and the records are written again'
echo "$(cat /proc/sys/kernel/random/boot_id) 1" > "$STATE/mount-7"
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(served "${A}7") $(grep -c 'The pool stays exported' /tmp/screen) $(grep -c "${A}7: .* it is not empty" /tmp/screen)" "$(both 8)0 0 1" \
    'the record names another mount of this start: no export, and the screen does not say that it stays'
rm "$STATE/mount-7"
run "$(line 7 good)" "$(line 8 two)"
run "$(line 7 three)" "$(line 8 two)"
is "$(cat "${A}7/name") $(rows)" "good $(both 8)" 'the pool gets another disk: the old disk is not exported any more'
run "$(line 7 good)" "$(line 8 two)"
behind rmdir .fog-pools-7/foreign
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'the folder is right again: no warning'
mount7=$(mountIDs)
rm "$STATE/mount-7"
echo "an-older-start 5" > "$STATE/mount-dev-7"
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)$(mountIDs)" "$(both 7 8)$mount7" 'a run was stopped between the mount and its record: the record is written, and the mount stays'

echo '== another process changes the alias folder =='
run "$(line 8 two)"
mkdir -m 755 /srv/victim "${A}7"
stat -c %i "${A}7" > "$STATE/target-7"
echo "${A}7" > /tmp/swap
_protectPoolAliasTarget "$STATE/target-7" "${A}7" 2>/dev/null
is "$(stat -c %a /srv/victim)" 755 'a link that takes the place of the folder does not lead the chmod away'
is "$(stat -c %a "${A}7.moved")" 0 '...and the folder that FOG checked got the mode'
rm "${A}7"
rmdir "${A}7.moved"
rm "$STATE/target-7"
ln -s /srv/victim "${A}7"
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(stat -c %a /srv/victim) $(grep -c "${A}7: .* it is not a folder" /tmp/screen)" "$(both 8)755 1" 'a link is no alias folder, and the screen says so'
rm "${A}7"
echo keep > /srv/victim/file
chmod 644 /srv/victim/file
ln -s /srv/victim/file /run/fog-pool-aliases/link
_poolAliasChmod 600 /run/fog-pool-aliases/link 2>/dev/null
is "$?$(stat -c %a /srv/victim/file)" 1644 'the mode of a file is not changed through a link either'
rm /run/fog-pool-aliases/link
is "$(_poolAliasFolderFault /srv/victim "$(stat -c %d /images)" '')" 'it is on another file system than the image folder' \
    'a folder on another disk is refused'

echo '== a line of the administrator names a folder that is gone =='
run "$(line 7 good)" "$(line 8 two)"
echo '/srv/gone *(ro)' > "$nfsconfig"
run "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)$(mounted)" "$(both 8)$(both 8)" 'a removed pool is withdrawn and unmounted, though exportfs answers 1'
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'a new pool is exported, though exportfs answers 1'
is "$(grep -c '^/images/' /tmp/exportfs.table)" 4 '...also by the server'
: > "$nfsconfig"
run "$(line 7 good)" "$(line 8 two)"

echo '== the server still exports a withdrawn alias =='
echo '^/images/\.fog-pools-7' > /tmp/exportfs.keep
run "$(line 8 two)"
is "$(rows)" "$(both 8)" 'the alias stays withdrawn in the file'
is "$(mounted)" "$(both 7 8)" '...and its bind stays'
is "$(wc -l < /tmp/screen) $(grep -c "NFSv4 pool alias ${A}7 is withdrawn, but the NFS server still exports it" /tmp/screen)" '1 1' '...and the screen names it'
run "$(line 7 three)" "$(line 8 two)"
is "$(cat "${A}7/name") $(rows)" "good $(both 8)" 'the alias gets another disk: that disk is not bound, and the old one is not in the file'
touch /tmp/exportfs.no-table
run "$(line 7 good)" "$(line 8 two)"
rm /tmp/exportfs.keep /tmp/exportfs.no-table
run "$(line 7 three)" "$(line 8 two)"
is "$(cat /tmp/screen)$(cat "${A}7/name") $(rows)" "three $(both 7 8)" 'the server lets go: the alias shows the new disk'
touch /tmp/exportfs.no-table
echo '^/images/\.fog-pools-7' > /tmp/exportfs.keep
# The NFSv3 step needs the table too, so only the withdrawal runs here.
is "$(_withdrawChangedPoolAliasExports "$A" ' 8 ' 2>/dev/null) $(rows)" "7 $(both 8)" 'no table and a fault: the alias counts as exported'
rm /tmp/exportfs.keep /tmp/exportfs.no-table
run "$(line 7 good)" "$(line 8 two)"

echo '== the export table cannot be read =='
# held: what the withdrawal of all but pool 8 prints.
held() { _withdrawChangedPoolAliasExports "$A" ' 8 ' 2>/dev/null; }
touch /tmp/exportfs.locked
is "$(held) $(rows)" "7 $(both 8)" 'exportfs -s prints nothing and answers 0: the file of the table says that the alias is exported'
rm /var/lib/nfs/etab
is "$(held)" 7 '...and without that file the alias counts as exported'
rm /tmp/exportfs.locked
run "$(line 7 good)" "$(line 8 two)"
touch /tmp/exportfs.stuck
grep -v "^${A}7" /tmp/exportfs.table > /tmp/left
cat /tmp/left > /tmp/exportfs.table
is "$(held)" 7 'exportfs -s and the file do not agree: the alias counts as exported'
rm /tmp/exportfs.stuck
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)$(markers)" "$(both 7 8)" 'the table can be read again: both aliases are exported'
mount7=$(mountIDs)
touch /tmp/exportfs.locked
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)$(mountIDs)" "$(both 7 8)$mount7" 'the table is locked and no pool changed: all stays'
echo refresh > /etc/fog/nfs-refresh-pending.aliases
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(mountIDs) $(markers)" "$(both 7 8)$mount7 nfs-refresh-pending.aliases" 'the table is locked and a refresh is due: the marker stays, and so do the mounts'
is "$(wc -l < /tmp/screen) $(grep -c 'still uses its old exports of the NFSv4 pool aliases, because exportfs cannot write its table' /tmp/screen)" '1 1' '...and the screen says why'
rm /var/lib/nfs/etab
run "$(line 7 three)" "$(line 8 two)"
is "$(cat "${A}7/name") $(rows)$(mountIDs)" "good $mount7" 'a pool gets another disk: nothing is unmounted, and that disk is not bound'
is "$(grep -c "NFSv4 pool alias ${A}[78] is withdrawn, but FOG cannot read or refresh what the NFS server exports, so its mount stays" /tmp/screen)" 2 '...and the screen says why'
rm /tmp/exportfs.locked
run "$(line 7 three)" "$(line 8 two)"
is "$(cat /tmp/screen)$(cat "${A}7/name") $(rows)$(markers)" "three $(both 7 8)" 'the table can be read again: the alias shows the new disk'
run "$(line 7 good)" "$(line 8 two)"

echo '== the image folder has a new path =='
mkdir /images2
mount -t tmpfs -o mode=0755 disk_images2 /images2
mkdir /images2/dev
# share <path>: as configureNFS writes it.
share() { STORAGE_image_share_path="$1"; echo "$1 *(ro,sync,fsid=0)" > "$nfsfogexports"; }
run "$(line 7 good)" "$(line 8 two)"
: > /tmp/calls
share /images2
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" '/images2/.fog-pools-7 /images2/.fog-pools-7/dev /images2/.fog-pools-8 /images2/.fog-pools-8/dev ' 'the aliases are below the new path'
is "$(mounted)$(echo "$A"*)" "$A*" '...and nothing is left below the old one'
is "$(grep -c '^umount of an exported folder: ' /tmp/calls)" 0 '...and each export was withdrawn before the unmount'
share /images
run "$(line 7 good)" "$(line 8 two)"
exec 8< "${A}7/name"
share /images2
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(grep -c "NFSv4 pool alias ${A}7 is still busy" /tmp/screen)$(grep -c '/images2/.fog-pools-8 is not set up: an alias below the old image folder /images must go first' /tmp/screen)" 11 \
    'an alias below the old path is busy: the screen names it, and why the other pool waits'
exec 8<&-
share /images
run "$(line 7 good)" "$(line 8 two)"
behind mkdir .fog-pools-7/foreign
share /images2
run "$(line 7 good)" "$(line 8 two)"
is "$(rows)$(mounted)" '' 'the folder behind an old alias has files: the alias is unmounted, and no new one starts'
[[ -d ${A}7/foreign ]] && ok '...and the files stay' || bad '...and the files are gone'
rmdir "${A}7/foreign"
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows | wc -w)" 4 '...until they are moved away'
share /images
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'the old path is back'
umount /images2

echo '== two faults at once =='
exec 8< "${A}7/name"
mkdir "$A.other"
umount "${A}8/dev" "${A}8"
rmdir "${A}8"
mkdir "${A}8"
touch "${A}8/foreign"
run "$(line 5 three)" "$(line 8 two)"
is "$(rows)" "$(both 5)" 'one pool is busy, one has a foreign folder, one is good'
is "$(wc -l < /tmp/screen) $(grep -c "${A}7 is still busy\. Unmount this pool on its NFS clients" /tmp/screen) $(grep -c "${A}8: .* it is not" /tmp/screen)" '2 1 1' \
    'the screen names the busy one with its advice, and the failed one with its reason'
echo 'no database' > /tmp/plan.fails
run "$(line 5 three)" "$(line 8 two)"
is "$(rows)$(grep -c 'could not read which storage pools this server has: no database' /tmp/screen) $(grep -c "${A}7 is still busy" /tmp/screen)" '1 1' \
    'the plan failed while an alias is busy: the screen says both'
rm /tmp/plan.fails
exec 8<&-
rm "${A}8/foreign"
rmdir "${A}8" "$A.other"
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'both faults are gone: no warning'

echo '== an earlier run was stopped =='
mkdir /run/fog-pool-aliases/parent.abc123 /run/fog-pool-aliases/parent.abc124 /run/fog-pool-aliases/parent.abc125 /run/fog-pool-aliases/other
mount --bind /images /run/fog-pool-aliases/parent.abc123
mount --bind /srv/good /run/fog-pool-aliases/parent.abc125
mount --bind /images /run/fog-pool-aliases/other
run "$(line 7 good)" "$(line 8 two)"
is "$(cd /run/fog-pool-aliases && echo */)" 'other/ parent.abc125/' 'the inspection binds of the image folder are gone'
is "$(findmnt -rn -o TARGET | grep -c '^/run/fog-pool-aliases/')" 2 '...and the mounts that are not from FOG stay'
is "$(wc -l < /tmp/screen) $(grep -c 'parent.abc125 is mounted, but it does not show the image folder' /tmp/screen)" '1 1' '...and the one with a name like ours is named'
umount /run/fog-pool-aliases/parent.abc125 /run/fog-pool-aliases/other
rmdir /run/fog-pool-aliases/parent.abc125 /run/fog-pool-aliases/other
mkdir -m 755 "${A}5"
mkdir -m 000 "${A}9" "${A}11"
: > "$STATE/target-9"
run "$(line 5 three)" "$(line 7 good)" "$(line 8 two)" "$(line 9 four)"
is "$(cat /tmp/screen)$(rows)" "$(both 5 7 8 9)" 'an empty folder of root that no record names is adopted'
[[ ! -e ${A}11 ]] && ok '...and removed when no pool has it' || bad '...but it stays when no pool has it'
run "$(line 7 good)" "$(line 8 two)"
# refused <reason>: folder 5 exists without a record, or with an old one.
refused() {
    run "$(line 5 three)" "$(line 7 good)" "$(line 8 two)"
    is "$(rows)$(wc -l < /tmp/screen) $(grep -c "${A}5: .* $1" /tmp/screen)" "$(both 7 8)1 1" "a folder is refused, and the screen says why: $1"
}
mkdir "${A}5"; touch "${A}5/image"
refused 'it is not empty\. Next step: move its files away, then rerun the FOG installer\.'
[[ -f ${A}5/image ]] && ok '...and its file stays' || bad '...and its file is gone'
echo 99999 > "$STATE/target-5"
refused 'it is not empty\. Next step: move its files away, then rerun the FOG installer\.'
is "$(cat "$STATE/target-5")$(ls -A "${A}5")" 99999image '...also with an old record, and the record and the file stay'
rm "${A}5/image"
chmod 700 "${A}5"
refused 'its mode is 700 .* Next step: move it away, then rerun the FOG installer\.'
chmod 755 "${A}5"
if chown 1 "${A}5" 2>/dev/null; then
    refused 'it does not belong to root\. Next step: move it away, then rerun the FOG installer\.'
    is "$(stat -c '%u:%a' "${A}5")" 1:755 '...and its owner and mode stay'
else
    echo '  SKIP  a folder of another owner: no subordinate IDs here'
fi
rmdir "${A}5"
rm "$STATE/target-5"
mkdir "${A}5"
mount --bind /srv/three "${A}5"
refused 'it is mounted, and no record names it'
is "$(cat "${A}5/name")" three '...and the mount stays'
umount "${A}5"
rmdir "${A}5"
rm "$STATE/mount-7" "$STATE/mount-dev-7"
run "$(line 8 two)"
is "$(rows)$(grep -c "${A}7 is mounted, but no record of FOG names this mount\. Run umount -R ${A}7," /tmp/screen)" "$(both 8)1" 'a mount without a record is named with what to do'
umount -R "${A}7"
run "$(line 7 good)" "$(line 8 two)"
is "$(cat /tmp/screen)$(rows)" "$(both 7 8)" 'it is unmounted: the alias is back'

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
is "$(markers)" '' 'no marker of a refresh is left'

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || { sed 's/^/  log   /' "$error_log"; exit 1; }
exit 0
