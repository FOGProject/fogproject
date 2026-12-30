#!/bin/bash
# Run the alias lifecycle against an isolated mount table.

set -u
root="$(cd "$(dirname "$0")/.." && pwd)"
work=$(mktemp -d) || exit 1
trap 'rm -rf -- "$work"' EXIT

if [[ ! -r $root/lib/common/storage-pool-aliases.sh ]]; then
    printf 'FAIL: missing NFSv4 pool alias lifecycle\n'
    exit 1
fi
. "$root/lib/common/storage-pool-aliases.sh"

state="$work/state"
namespace="$work/images/.fog-pools-"
pool="$work/pool"
mkdir -p "$state" "$work/images" "$pool/dev"
printf '42\t%s\t%s\n' "$pool" 'pool-uuid' > "$state/plan"
touch "$work/mounts" "$work/binds"
observedUuid=pool-uuid
busy=0

findmnt() {
    case "$*" in
        '-rn -o TARGET') cut -f 2 "$work/mounts" ;;
        '-rn -o UUID --target '*) printf '%s\n' "$observedUuid" ;;
        '-rn -o ID --mountpoint '*) awk -F '\t' -v target="$5" '$2 == target {print $1; seen=1} END {exit !seen}' "$work/mounts" ;;
        *) return 1 ;;
    esac
}

stat() {
    if [[ $* == '-c %u:%g:%a -- '* ]]; then
        # The fixture has no privileged user namespace. Model root ownership
        # while reading its real mode, so both 755 migration and 000 checks
        # still exercise the production guard on ordinary CI runners.
        printf '0:0:%s\n' "$(command stat -c '%a' -- "${@: -1}")"
    else
        command stat "$@"
    fi
}

_poolAliasSameDirectory() {
    case "$1:$2" in
        "$pool:${namespace}42"|"$pool/dev:${namespace}42/dev") return 0 ;;
    esac
    return 1
}

_poolAliasBind() {
    if [[ $2 == */dev ]] && ! grep -Fxq '11' "$work/private"; then
        return 1
    fi
    printf '%s\n' "$1" >> "$work/binds"
    local id=11
    [[ $2 == */dev ]] && id=12
    printf '%s\t%s\n' "$id" "$2" >> "$work/mounts"
}

_makePoolAliasPrivate() {
    printf '%s\n' "$2" >> "$work/private"
}

# This test replaces the kernel mount table. Keep the hidden-target inspection
# in that same fixture; the namespace test exercises the real parent bind.
_protectPoolAliasTarget() {
    [[ -f $1 && -d $2 ]] || return 1
    chmod 000 -- "$2"
}

exportfs() { :; }

umount() {
    if [[ $busy == 1 && $2 == "${namespace}42" ]]; then
        return 1
    fi
    awk -F '\t' -v target="$2" '$2 != target' "$work/mounts" > "$work/remaining"
    mv "$work/remaining" "$work/mounts"
}

fail=0
check() {
    if "$@"; then
        printf 'PASS: %s\n' "$*"
    else
        printf 'FAIL: %s\n' "$*"
        fail=1
    fi
}

check _restorePoolAliases "$state" "$namespace"
check _restorePoolAliases "$state" "$namespace"
check test "$(wc -l < "$work/binds")" -eq 2
check grep -Fx '12' "$work/private"
cat > "$state/exports" <<EOF
# Written by the FOG installer for additional storage pools.
${namespace}42 *(ro,fsid=41)
${namespace}42/dev *(rw,fsid=42)
$pool *(ro,fsid=3)
EOF
check _publishPoolAliasExports "$state" "$namespace" "$work/runtime"
check test "$(grep -vc '^#' "$work/runtime/exports")" -eq 2
check grep -Fx "${namespace}42 *(ro,fsid=41)" "$work/runtime/exports"
check grep -Fx "${namespace}42/dev *(rw,fsid=42)" "$work/runtime/exports"
check _printPoolAliasManualInstructions "$work/fog-pools-v4.exports" "$work/runtime/exports" 2
manual=$(_printPoolAliasManualInstructions "$work/fog-pools-v4.exports" "$work/runtime/exports" 3)
check grep -Fx '  rc-update del fog-pool-aliases default' <<< "$manual"
check test "$(tail -n 3 <<< "$manual")" = "$(printf '  umount -- %s42/dev\n  umount -- %s42\n  rmdir -- %s42' "$namespace" "$namespace" "$namespace")"

busy=1
if _unmountPoolAliases "$state" "$namespace" 2> "$work/error"; then
    echo 'FAIL: teardown accepted a busy mount'
    fail=1
fi
check grep -Fx "${namespace}42" "$work/error"
busy=0
check _unmountPoolAliases "$state" "$namespace"
check test ! -s "$work/mounts"

observedUuid=wrong-uuid
check _restorePoolAliases "$state" "$namespace"
check test ! -s "$work/mounts"
check test ! -e "${namespace}42"
check test ! -e "$state/target-42"
check _publishPoolAliasExports "$state" "$namespace" "$work/runtime"
check test "$(grep -vc '^#' "$work/runtime/exports")" -eq 0
observedUuid=pool-uuid
mv "$pool" "$pool.renamed"
mkdir -- "${namespace}42"
printf 'foreign inode\n' > "$state/target-42"
check _restorePoolAliases "$state" "$namespace"
check test ! -s "$work/mounts"
check test -d "${namespace}42"
check test "$(cat "$state/target-42")" = 'foreign inode'
check test "$(wc -l < "$work/binds")" -eq 2

# The purge asks the kernel table: a listed bind counts also when its folder
# cannot be opened, and an unreadable table is an error.
printf '/dev/x %s42 ext4 rw 0 0\n/dev/y /images ext4 rw 0 0\n' "$namespace" > "$work/proc"
check test "$(_poolAliasMountTable "$namespace" "$work/proc")" = "${namespace}42"
printf '/dev/y /images ext4 rw 0 0\n' > "$work/proc"
check test -z "$(_poolAliasMountTable "$namespace" "$work/proc")"
if _poolAliasMountTable "$namespace" "$work/none" 2>/dev/null; then
    echo 'FAIL: an unreadable mount table was accepted'
    fail=1
fi

# The full installer must finish successfully and tell the operator which
# retired client mount to release before a later installer run.
(
    STORAGE_rebuild_nfs_exports=yes
    STORAGE_image_share_path="$work/images"
    error_log="$work/installer-error"
    _poolAliasExportFile() { printf '%s\n' "$work/fog-pools-v4.exports"; }
    _storagePoolAliasName() { printf '%s\n' '.fog-pools'; }
    _configurePoolAliases() {
        local -a poolAliasFaults=() poolAliasNotices=()
        busy=1
        printf '11\t%s42\n' "$namespace" > "$work/mounts"
        printf '%s 11\n' "$(< /proc/sys/kernel/random/boot_id)" > "$work/state/mount-42"
        _unmountPoolAliases "$work/state" "$namespace"
        poolAliasNotices+=('Another fault.')
        _printPoolAliasReport
        return 2
    }
    configureAdditionalPoolAliases > "$work/installer-screen"
)
check test $? -eq 0
check grep -F "Warning: NFSv4 pool alias ${namespace}42 is still busy. Unmount this pool on its NFS clients, then rerun the FOG installer." "$work/installer-screen"
check grep -Fx "Warning: Another fault. See $work/installer-error." "$work/installer-screen"
check test "$(wc -l < "$work/installer-screen")" -eq 2

if [[ $fail == 0 ]]; then
    echo 'NFSv4 pool alias lifecycle regression checks passed'
fi
exit "$fail"
