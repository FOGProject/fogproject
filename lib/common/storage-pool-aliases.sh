#!/bin/bash
# The installer and the boot service use the same local mount checks.

_poolAliasMountId() {
    findmnt -rn -o ID --mountpoint "$1"
}

_poolAliasSameDirectory() {
    local left right
    left=$(stat -Lc '%d:%i' -- "$1" 2>/dev/null) && right=$(stat -Lc '%d:%i' -- "$2" 2>/dev/null) &&
        [[ $left == "$right" ]]
}

_poolAliasUuidMatches() {
    local path="$1" expected="$2" found uuid
    [[ -d $path && $(realpath -e -- "$path") == "$path" ]] || return 1
    # findmnt prints a line for each mount at one place. One disk that is
    # mounted twice there is right. A mount with no UUID prints an empty line.
    # The substitution drops one at the end, so a mark keeps it.
    found=$(findmnt -rn -o UUID --target "$path" && echo end) && [[ $found == *$'\nend' ]] || return 1
    while IFS= read -r uuid; do
        [[ ${uuid,,} == "$expected" ]] || return 1
    done <<< "${found%$'\nend'}"
}

# Keep the target inode pinned across mount(2). The legacy share is writable
# to the storage account, so a separate check of its pathname is insufficient.
_poolAliasBind() (
    local source="$1" target="$2" fd sourceFd pid="$BASHPID"
    exec {fd}< "$target/." || return 1
    exec {sourceFd}< "$source/." || return 1
    [[ $(readlink "/proc/$pid/fd/$fd") == "$target" &&
        $(readlink "/proc/$pid/fd/$sourceFd") == "$source" ]] || return 1
    if [[ -n ${3:-} ]]; then
        _poolAliasUuidMatches "$source" "$3" &&
            _poolAliasSameDirectory "$source" "/proc/$pid/fd/$sourceFd" || return 1
    fi
    # libmount's new mount API cannot use these procfd targets. The classic
    # API resolves the pinned directory in the kernel.
    LIBMOUNT_FORCE_MOUNT2=always mount --no-canonicalize --bind "/proc/$pid/fd/$sourceFd" "/proc/$pid/fd/$fd"
)

_makePoolAliasPrivate() (
    local target="$1" id="$2" fd pid="$BASHPID"
    exec {fd}< "$target/." || return 1
    [[ $(readlink "/proc/$pid/fd/$fd") == "$target" &&
        $(awk '$1 == "mnt_id:" { print $2 }' "/proc/$pid/fdinfo/$fd") == "$id" ]] || return 1
    LIBMOUNT_FORCE_MOUNT2=always mount --no-canonicalize --make-private "/proc/$pid/fd/$fd"
)

# True when the folder $2 is the one that FOG made and recorded in $1. Only the
# inode counts: the kernel can give a disk another device number on each boot.
# A record from before this rule holds "device:inode".
_poolAliasRecordMatches() {
    local record="$1" target="$2" recorded inode
    [[ -f $record && ! -L $record && ! -L $target ]] || return 1
    recorded=$(< "$record")
    inode=$(stat -c '%i' -- "$target" 2>/dev/null) && [[ ${recorded##*:} == "$inode" ]]
}

# Change the mode of a file that FOG just wrote, through an open descriptor.
_poolAliasChmod() (
    local mode="$1" path="$2" fd open pid="$BASHPID"
    exec {fd}< "$path" || return 1
    open="/proc/$pid/fd/$fd"
    [[ ! -L $path && $path -ef $open && -f $open && -O $open ]] && chmod "$mode" "$open"
)

# Print why the open folder $1 is not one that FOG can use behind an alias.
# Print nothing when it is. $2 is the device of the folder above it. $3 is the
# inode that it must have, empty when any is right.
_poolAliasFolderFault() {
    local open="$1" device="$2" inode="$3" found contents
    if [[ ! -d $open ]] || ! found=$(stat -Lc '%d:%i:%u:%g:%a' -- "$open") || ! contents=$(ls -A -- "$open/."); then
        printf 'it cannot be read as a folder'
    elif [[ $found != "$device:"* ]]; then
        printf 'it is on another file system than the image folder'
    elif [[ -n $inode && $found != "$device:$inode:"* ]]; then
        printf 'it is not the folder that FOG made and recorded'
    elif [[ $found != *:0:0:* ]]; then
        printf 'it does not belong to root'
    elif [[ $found != *:755 && $found != *:0 ]]; then
        printf 'its mode is %s and not one that FOG gives' "${found##*:}"
    elif [[ -n $contents ]]; then
        printf 'it is not empty'
    fi
}

# Give the folder $2 behind an alias the mode 000. $1 is its record.
#
# A live bind hides the directory FOG created below it. A non-recursive bind
# of its parent exposes that directory without touching the pool filesystem
# or cloning the alias bind. Never chmod the public alias while it is mounted:
# that would change the actual pool root.
#
# The storage account can write the image folder, so a check of the pathname is
# not enough. The folder stays open, and each check and the chmod use that.
#
# A folder that is not mounted, is empty and belongs to root can have no record, or
# an old one: an installer ended between two steps, or the image folder was copied
# to another disk. FOG adopts it. Below a mount, only the record says that the
# folder is the one of FOG.
_protectPoolAliasTarget() (
    local record="$1" target="$2" parent="${2%/*}" view='' hidden="$2" recorded='' inode='' why='' mounted='' step=''
    local fd open pid="$BASHPID"
    if [[ -L $record || ( -e $record && ! -f $record ) ]]; then
        why='its record is not a file'
    elif [[ -s $record ]]; then
        recorded=$(< "$record")
        recorded=${recorded##*:}
    fi
    if [[ -z $why ]] && _poolAliasMountId "$target" >/dev/null; then
        mounted=yes
        inode=$recorded
        if [[ -z $inode ]]; then
            why='it is mounted, and no record names it'
        elif [[ -L /run/fog-pool-aliases ]] || ! install -d -m 755 /run/fog-pool-aliases ||
            ! view=$(mktemp -d /run/fog-pool-aliases/parent.XXXXXX); then
            why='FOG could not make a folder in /run/fog-pool-aliases'
        elif ! LIBMOUNT_FORCE_MOUNT2=always mount --no-canonicalize --bind -- "$parent" "$view" ||
            ! mount --make-private -- "$view"; then
            why='FOG could not look below the mount'
        else
            hidden="$view/${target##*/}"
        fi
    fi
    if [[ -z $why ]]; then
        if [[ -L $hidden || ! -d $hidden ]]; then
            why='it is not a folder'
        elif ! exec {fd}< "$hidden/."; then
            why='it cannot be opened'
        else
            open="/proc/$pid/fd/$fd"
            if [[ $(readlink "$open") != "$(readlink -f -- "${hidden%/*}")/${hidden##*/}" ]]; then
                why='it changed while FOG opened it'
            else
                why=$(_poolAliasFolderFault "$open" "$(stat -Lc '%d' -- "${hidden%/*}")" "$inode")
            fi
            if [[ -z $why ]] && ! { chmod 000 "$open" && [[ $(stat -Lc '%a' -- "$open") == 0 ]]; }; then
                why='its mode could not be changed'
            fi
            if [[ -z $why && $(stat -Lc '%i' -- "$open") != "$recorded" ]] && ! stat -Lc '%i' -- "$open" > "$record"; then
                why='its record could not be written'
            fi
            exec {fd}<&-
        fi
    fi
    case $why in
        'it is not empty') step='move its files away, ' ;;
        'it is mounted, '* | *' made and recorded') step=' ' ;;
        'it is on '* | 'it does not belong '* | 'its mode is '* | 'it is not a folder' | 'it cannot be read '*) step='move it away, ' ;;
    esac
    [[ -z $step || -z $mounted ]] || step="run umount -R $target, ${step# }"
    if [[ -n $view ]]; then
        if mountpoint -q -- "$view" && ! umount -- "$view"; then
            why="${why:+$why, and }FOG could not unmount its own bind $view"
        else
            rmdir -- "$view"
        fi
    fi
    [[ -n $why ]] || return 0
    printf 'NFSv4 pool alias %s: FOG cannot protect the folder behind it: %s.%s\n' "$target" "$why" \
        "${step:+ Next step: ${step}then rerun the FOG installer.}" >&2
    return 1
)

# A run that ended while it looked below a mount left its bind of the image
# folder $1. Unmount only what has the name that FOG gives and shows that folder.
_releasePoolAliasViews() {
    local share="$1" view
    [[ ! -L /run/fog-pool-aliases ]] || return 0
    for view in /run/fog-pool-aliases/parent.*; do
        [[ $view =~ ^/run/fog-pool-aliases/parent\.[A-Za-z0-9]{6}$ && -d $view && ! -L $view ]] || continue
        if _poolAliasMountId "$view" >/dev/null; then
            if ! _poolAliasSameDirectory "$view" "$share"; then
                poolAliasNotices+=("$view is mounted, but it does not show the image folder $share. FOG leaves it. Unmount it when nothing uses it.")
                continue
            fi
            if ! umount -- "$view"; then
                poolAliasNotices+=("$view is a bind of the image folder $share that an earlier installer run left, and it could not be unmounted.")
                continue
            fi
        fi
        rmdir -- "$view"
    done
}

# Record why the alias of pool $1 is not right. The first reason is the cause.
# configureAdditionalPoolAliases prints one line for each pool.
_poolAliasFault() {
    [[ -n ${poolAliasFaults[$1]:-} ]] || poolAliasFaults[$1]="${2//$'\n'/ }"
}

_protectPoolAliasTargets() {
    local state="$1" prefix="$2" id target why
    for target in "$prefix"*; do
        id=${target#"$prefix"}
        [[ $id =~ ^[1-9][0-9]*$ ]] || continue
        if ! why=$(_protectPoolAliasTarget "$state/target-$id" "$target" 2>&1); then
            printf '%s\n' "$why" >&2
            poolAliasUnprotectedIds+="$id "
            _poolAliasFault "$id" "$why"
        fi
    done
}

# True when FOG mounted the alias $2 of pool $3 in this start of the server, and
# it shows the pool $4 on the filesystem $5.
_poolAliasIsLive() {
    local state="$1" target="$2" id="$3" source="$4" uuid="$5" boot="$6" live dev
    live=$(_poolAliasMountId "$target") && dev=$(_poolAliasMountId "$target/dev") &&
        [[ -f $state/mount-$id && $(< "$state/mount-$id") == "$boot $live" ]] &&
        [[ -f $state/mount-dev-$id && $(< "$state/mount-dev-$id") == "$boot $dev" ]] &&
        _poolAliasUuidMatches "$source" "$uuid" &&
        _poolAliasUuidMatches "$source/dev" "$uuid" &&
        _poolAliasSameDirectory "$source" "$target" &&
        _poolAliasSameDirectory "$source/dev" "$target/dev"
}

# Write the record of a mount again when only that is missing: a run was stopped
# between the mount and its record. The mount must show the pool $4 on the file
# system $5. A record of this start of the server that names another mount stays.
_recordPoolAliasMounts() {
    local state="$1" target="$2" id="$3" source="$4" uuid="$5" boot="$6" sub record live
    [[ -s $state/target-$id && ! -L $state/target-$id ]] || return 0
    for sub in '' dev; do
        record="$state/mount-${sub:+dev-}$id"
        sub=${sub:+/dev}
        [[ ! -L $record ]] && live=$(_poolAliasMountId "$target$sub") || continue
        [[ ! -s $record || $(< "$record") != "$boot "* ]] || continue
        _poolAliasUuidMatches "$source$sub" "$uuid" && _poolAliasSameDirectory "$source$sub" "$target$sub" || continue
        printf '%s %s\n' "$boot" "$live" > "$record"
    done
}

# A pool that fails does not stop the others. Fails at the end when one did.
_restorePoolAliases() {
    local state="$1" prefix="$2" id source uuid boot failed=0 rc why aliasName="${2##*/}"
    boot=$(< /proc/sys/kernel/random/boot_id)
    [[ $(realpath -e -- "${prefix%/*}") == "${prefix%/*}" ]] || return 1
    while IFS=$'\t' read -r id source uuid; do
        [[ $id =~ ^[1-9][0-9]*$ && $uuid =~ ^[a-z0-9][a-z0-9-]{0,127}$ &&
            $source == /* && /$source/ != */"$aliasName"*/* ]] || continue
        # The NFS server still exports what is there now.
        [[ ${poolAliasHeldIds:-} != *" $id "* ]] || continue
        rc=0
        why=$(_restorePoolAlias "$state" "$prefix$id" "$id" "$source" "$uuid" "$boot" 2>&1) || rc=$?
        [[ -z $why ]] || printf '%s\n' "$why" >&2
        if [[ $rc -eq 0 ]]; then
            # A pool that was away for one run is back, and a client held its alias
            # the whole time. The mount is right, so nobody has to unmount it.
            [[ ${poolAliasFaults[$id]:-} != *' is still busy. '* ]] || unset "poolAliasFaults[$id]"
            continue
        fi
        _poolAliasFault "$id" "NFSv4 pool alias $prefix$id could not be set up: ${why:-no reason is known.}"
        # A pool whose disk is not there is no failure.
        [[ $rc -ne 3 ]] || continue
        printf 'FOG NFSv4 pool %s: could not set up the alias %s of %s\n' "$id" "$prefix$id" "$source" >&2
        failed=1
    done < "$state/plan"
    return "$failed"
}

# Returns 3 when the disk of the pool is not there.
_restorePoolAlias() {
    local state="$1" target="$2" id="$3" source="$4" uuid="$5" boot="$6"
    if [[ -e $target || -L $target ]]; then
        # An alias that is mounted and right stays, also when the folder behind
        # it cannot be protected.
        _protectPoolAliasTarget "$state/target-$id" "$target" ||
            _poolAliasIsLive "$state" "$target" "$id" "$source" "$uuid" "$boot" || return 1
    fi
    if ! _poolAliasUuidMatches "$source" "$uuid" || ! _poolAliasUuidMatches "$source/dev" "$uuid"; then
        printf 'FOG NFSv4 pool %s unavailable: filesystem UUID check failed for %s\n' "$id" "$source" >&2
        # The legacy pseudoroot would otherwise serve the empty directory
        # even when this alias has no explicit export or bind mount.
        if ! _poolAliasMountId "$target" >/dev/null; then
            _removePoolAliasTarget "$state/target-$id" "$target" || return 1
        fi
        return 3
    fi
    if ! _poolAliasMountId "$target" >/dev/null; then
        if [[ ! -e $target && ! -L $target ]]; then
            mkdir -m 000 -- "$target" || return 1
            stat -c '%i' -- "$target" > "$state/target-$id" || return 1
        fi
        if ! _poolAliasRecordMatches "$state/target-$id" "$target" ||
            [[ $(stat -c '%u:%g:%a' -- "$target") != 0:0:0 || -n $(ls -A -- "$target") ]]; then
            printf '%s is not the empty folder that FOG made. It stays, and so does the record %s.\n' \
                "$target" "$state/target-$id" >&2
            return 1
        fi
    fi
    _restorePoolAliasMount "$source" "$target" "$uuid" "$state/mount-$id" "$boot" || return 1
    # A separate mount boundary makes NFSv4 switch to the writable dev
    # export instead of applying the read-only root's export options.
    _restorePoolAliasMount "$source/dev" "$target/dev" "$uuid" "$state/mount-dev-$id" "$boot"
}

_restorePoolAliasMount() {
    local source="$1" target="$2" uuid="$3" record="$4" boot="$5" live
    if live=$(_poolAliasMountId "$target"); then
        if [[ ! -f $record || $(< "$record") != "$boot $live" ]]; then
            printf 'No record of FOG names the mount %s. Unmount it.\n' "$target" >&2
            return 1
        fi
    else
        if ! _poolAliasBind "$source" "$target" "$uuid"; then
            printf 'FOG could not bind %s to %s.\n' "$source" "$target" >&2
            return 1
        fi
        live=$(_poolAliasMountId "$target") || return 1
        printf '%s %s\n' "$boot" "$live" > "$record" || return 1
    fi
    if ! _poolAliasSameDirectory "$source" "$target"; then
        printf '%s does not show %s.\n' "$target" "$source" >&2
        return 1
    fi
    # A bind cloned from a shared pool can itself be shared. Isolate it
    # before mounting dev below it so the child does not propagate back.
    _makePoolAliasPrivate "$target" "$live"
}

# Read all matching mounts, including binds on the same filesystem.
_poolAliasMounts() {
    local prefix="$1" table
    table=$(findmnt -rn -o TARGET) || return 1
    awk -v prefix="$prefix" 'index($0, prefix) == 1' <<< "$table"
}

# The same from /proc, for the purge: a server with no aliases can lack
# findmnt. A read that fails is an error, never "no mounts".
_poolAliasMountTable() {
    awk -v prefix="$1" 'index($2, prefix) == 1 { print $2 }' "${2:-/proc/self/mounts}"
}

# True when the pool $3 has the same line in the plan $4 as in the saved plan,
# and its alias, if mounted, still shows that source. The mount itself counts
# too: an alias that was busy in an earlier run can show an older source.
_poolAliasUnchanged() {
    local state="$1" target="$2$3" id="$3" plan="$4" line source
    line=$(awk -F '\t' -v id="$id" '$1 == id' <<< "$plan")
    [[ -n $line && -f $state/plan ]] && grep -qxF -- "$line" "$state/plan" || return 1
    _poolAliasMountId "$target" >/dev/null || return 0
    IFS=$'\t' read -r _ source _ <<< "$line"
    _poolAliasSameDirectory "$source" "$target" && _poolAliasSameDirectory "$source/dev" "$target/dev"
}

# $3 lists the pool IDs that stay mounted, with a space around each.
_unmountPoolAliases() {
    local state="$1" prefix="$2" keep="${3:-}" record id live remaining='' boot pattern target mounts
    boot=$(< /proc/sys/kernel/random/boot_id)
    for pattern in mount-dev- mount-; do
        for record in "$state"/"$pattern"*; do
            [[ ! -L $state && -f $record && ! -L $record ]] || continue
            id=${record##*/"$pattern"}
            [[ $id =~ ^[1-9][0-9]*$ && $keep != *" $id "* ]] || continue
            target="$prefix$id"
            [[ $pattern == mount-dev- ]] && target+=/dev
            live=$(_poolAliasMountId "$target") || continue
            [[ "$boot $live" == "$(< "$record")" ]] || continue
            if umount -- "$target"; then
                rm -f -- "$record"
            else
                # nfsd can still pin the bind after exportfs -ra. A second
                # cache flush may release that reference. A remaining busy
                # mount stays in place and is reported below, never forced.
                exportfs -f
                if umount -- "$target"; then
                    rm -f -- "$record"
                else
                    printf 'FOG could not retire NFS pool alias bind %s with a normal unmount.\n' "$target" >&2
                    _poolAliasFault "$id" "NFSv4 pool alias $prefix$id is still busy. Unmount this pool on its NFS clients, then rerun the FOG installer."
                fi
            fi
        done
    done
    if ! mounts=$(_poolAliasMounts "$prefix"); then
        poolAliasNotices+=("The mounts of the NFSv4 pool aliases below ${prefix%/*} could not be read.")
        return 1
    fi
    while IFS= read -r target; do
        id=${target#"$prefix"}
        id=${id%%/*}
        [[ -n $target && $keep != *" $id "* ]] || continue
        remaining+="$target"$'\n'
        [[ ! $id =~ ^[1-9][0-9]*$ ]] ||
            _poolAliasFault "$id" "NFSv4 pool alias $prefix$id is mounted, but no record of FOG names this mount. Run umount -R $prefix$id, then rerun the FOG installer."
    done <<< "$mounts"
    if [[ -n $remaining ]]; then
        printf 'These NFS pool alias mounts remain:\n%s' "$remaining" >&2
        return 1
    fi
    return 0
}

# A folder that the record does not name is not the one that FOG made. It stays,
# and so does the record.
_removePoolAliasTarget() {
    local record="$1" target="$2"
    [[ -f $record && ! -L $record ]] || return 0
    if [[ -e $target || -L $target ]]; then
        if ! _poolAliasRecordMatches "$record" "$target"; then
            printf '%s is not the folder that FOG made. It stays, and so does the record %s.\n' "$target" "$record" >&2
            return 0
        fi
        rmdir -- "$target" || return 1
    fi
    rm -- "$record"
}

# $3 as in _unmountPoolAliases. The folder of an alias that is still mounted
# stays for the next run.
_removePoolAliasTargets() {
    local state="$1" prefix="$2" keep="${3:-}" record id failed=0
    for record in "$state"/target-*; do
        [[ -f $record && ! -L $record ]] || continue
        id=${record##*-}
        [[ $id =~ ^[1-9][0-9]*$ && $keep != *" $id "* ]] || continue
        ! _poolAliasMountId "$prefix$id" >/dev/null || continue
        if ! _removePoolAliasTarget "$record" "$prefix$id"; then
            _poolAliasFault "$id" "NFSv4 pool alias $prefix$id has no pool any more, but its folder could not be removed. Move the files in it away, then rerun the FOG installer."
            failed=1
        fi
    done
    return "$failed"
}

_poolAliasExportFile() {
    printf '%s-pools-v4.exports\n' "${nfsfogexports%.exports}"
}

_installerOwnsPoolAliasLink() {
    local link="$1" state=${2:-/etc/fog/storage-pool-aliases}
    [[ -d $state && ! -L $state && $(stat -c '%u' -- "$state") == 0 &&
        -L $link && $(readlink -- "$link") == /run/fog-pool-aliases/exports &&
        -f $state/export-link && $(< "$state/export-link") == "$link" &&
        -f $state/exports && ! -L $state/exports ]] &&
        grep -qxF '# Written by the FOG installer for additional storage pools.' "$state/exports"
}

_clearPoolAliasExports() (
    local runtime="$1" next
    [[ ! -L $runtime ]] && install -d -m 755 "$runtime" || return 1
    next=$(mktemp "$runtime/exports.XXXXXX") || return 1
    trap 'rm -f -- "$next"' EXIT
    printf '# Written by the FOG installer for additional storage pools.\n' > "$next" &&
        _poolAliasChmod 644 "$next" && mv -- "$next" "$runtime/exports"
)

# The IDs of the aliases with the prefix $1 in the exports lines on standard
# input, except the IDs in $2.
_poolAliasExportIds() {
    awk -v prefix="$1" -v keep="$2" '
        index($1, prefix) != 1 { next }
        {
            id=substr($1, length(prefix)+1)
            sub(/\/dev$/, "", id)
            if (id ~ /^[1-9][0-9]*$/ && index(keep, " " id " ") == 0 && !seen[id]++) print id
        }
    '
}

# Retire only rows whose pool changed or disappeared. A full fragment clear
# invalidates filehandles on pools that the installer did not change.
#
# The rows stay out of the file, whatever exportfs answers. Prints the IDs that
# the NFS server exports after that. No other disk may be bound to those. When the
# table cannot be read or written, it prints each ID that has a folder too, and
# returns 3.
_withdrawChangedPoolAliasExports() (
    local prefix="$1" keep="$2" runtime=/run/fog-pool-aliases next='' withdrawn='' table target refreshed=yes
    trap '[[ -z $next ]] || rm -f -- "$next"' EXIT
    if [[ -f $runtime/exports && ! -L $runtime/exports ]]; then
        withdrawn=$(_poolAliasExportIds "$prefix" "$keep" < "$runtime/exports") || return 1
    fi
    if [[ -n $withdrawn ]]; then
        next=$(mktemp "$runtime/exports.XXXXXX") || return 1
        awk -v prefix="$prefix" -v keep="$keep" '
            /^#/ { print; next }
            index($1, prefix) != 1 { print; next }
            {
                id=substr($1, length(prefix)+1)
                sub(/\/dev$/, "", id)
                if (id ~ /^[1-9][0-9]*$/ && index(keep, " " id " ") != 0) print
            }
        ' "$runtime/exports" > "$next" || return 1
        _markNfsRefresh aliases && _poolAliasChmod 644 "$next" && mv -- "$next" "$runtime/exports" || return 1
    elif table=$(_nfsTable any) && [[ -z $(_poolAliasExportIds "$prefix" "$keep" <<< "$table") ]]; then
        # Nothing to withdraw, also not from a run that could not do it.
        return 0
    fi
    _refreshNfsExports >&2 || refreshed=no
    exportfs -f >&2 || printf 'FOG withdrew changed aliases, but could not flush NFS export references before unmount.\n' >&2
    table=$(_nfsTable any) || refreshed=no
    if [[ $refreshed == yes ]]; then
        _poolAliasExportIds "$prefix" "$keep" <<< "$table"
        return 0
    fi
    {
        printf '%s\n' "$table"
        for id in $withdrawn; do printf '%s\n' "$prefix$id"; done
        for target in "$prefix"*; do [[ ! -d $target ]] || printf '%s\n' "$target"; done
    } | _poolAliasExportIds "$prefix" "$keep"
    return 3
)

# nfs-utils' mountpoint option can miss a bind on the same filesystem.
# The active fragment therefore lives in /run and starts empty on each boot.
# Publish a row only after checking the exact live mount and backing UUID.
# With "mark" as $4, a change writes the marker of the refresh first. The boot
# helper needs none: it runs before the NFS server.
_publishPoolAliasExports() (
    local state="$1" prefix="$2" runtime="$3" id source uuid target next boot
    boot=$(< /proc/sys/kernel/random/boot_id)
    [[ ! -L $runtime ]] && install -d -m 755 "$runtime" || return 1
    next=$(mktemp "$runtime/exports.XXXXXX") || return 1
    trap 'rm -f -- "$next"' EXIT
    printf '# Written by the FOG installer for additional storage pools.\n' > "$next" || return 1
    while IFS=$'\t' read -r id source uuid; do
        [[ $id =~ ^[1-9][0-9]*$ && ${poolAliasHeldIds:-} != *" $id "* ]] || continue
        target="$prefix$id"
        _poolAliasIsLive "$state" "$target" "$id" "$source" "$uuid" "$boot" || continue
        awk -v path="$target" '$1 == path || $1 == path "/dev"' "$state/exports" >> "$next" || return 1
    done < "$state/plan"
    if [[ ${4:-} == mark ]]; then
        [[ ! -L $runtime/exports ]] && cmp -s -- "$next" "$runtime/exports" && return 0
        _markNfsRefresh aliases || return 1
    fi
    _poolAliasChmod 644 "$next" && mv -- "$next" "$runtime/exports"
)

# The folders in the exports file of the aliases that the NFS server does not
# export. Fails when FOG cannot read what it exports.
_poolAliasMissingRows() {
    local table source
    table=$(_nfsTable live) || return 1
    while read -r source _; do
        [[ $source != /* ]] || _nfsTableHas "$source" "$table" || printf '%s\n' "$source"
    done < /run/fog-pool-aliases/exports
}

# The mount units that hold the image share $1 and the pools of the plan $2.
# local-fs.target does not wait for a disk with nofail.
_poolAliasMountUnits() {
    local path mountpoint unit units=''
    while IFS= read -r path; do
        if ! mountpoint=$(findmnt -nl -o TARGET --target "$path") ||
            ! unit=$(systemd-escape -p --suffix=mount -- "$mountpoint"); then
            printf 'The FOG NFSv4 pool alias service cannot wait for the mount of %s\n' "$path" >&2
            continue
        fi
        [[ " $units " == *" $unit "* ]] || units+=" $unit"
    done < <(printf '%s\n' "$1"; cut -f 2 <<< "$2")
    printf '%s' "$units"
}

# False when the file system of the image share $2 is not the one of the
# installation: its disk is missing, and an alias folder would go on the disk
# below. A file system without a UUID, or an older record, is not checked.
_poolAliasShareMatches() {
    local record="$1/share-uuid"
    [[ ! -s $record || $(findmnt -rn -o UUID --target "$2") == "$(< "$record")" ]]
}

_installPoolAliasBootService() {
    local state="$1" share="$2" plan="$3" service
    install -m 755 "${workingdir}/../lib/common/storage-pool-aliases.sh" "$state/restore" || return 1
    if [[ $FOG_os_id == 3 ]]; then
        service=/etc/init.d/fog-pool-aliases
        [[ ! -L $service ]] || return 1
        [[ ! -e $service ]] || grep -qxF '# Managed by FOG for NFSv4 pool aliases.' "$service" || return 1
        cat > "$service" <<'EOF' || return 1
#!/sbin/openrc-run
# Managed by FOG for NFSv4 pool aliases.
depend() {
    need localmount
    before nfs
}
start() {
    ebegin "Restoring FOG NFSv4 pool aliases"
    /etc/fog/storage-pool-aliases/restore
    eend $?
}
EOF
        _poolAliasChmod 755 "$service" && rc-update add fog-pool-aliases default
    else
        service=/etc/systemd/system/fog-pool-aliases.service
        [[ ! -L $service ]] || return 1
        [[ ! -e $service ]] || grep -qxF '# Managed by FOG for NFSv4 pool aliases.' "$service" || return 1
        # After= and not Requires=: a disk that is missing must not stop this
        # unit, because it sets up the other pools.
        cat > "$service" <<EOF || return 1
# Managed by FOG for NFSv4 pool aliases.
[Unit]
Description=Restore FOG NFSv4 pool aliases
After=local-fs.target$(_poolAliasMountUnits "$share" "$plan")
Before=nfs-server.service nfs-kernel-server.service

[Service]
Type=oneshot
ExecStart=/etc/fog/storage-pool-aliases/restore

[Install]
WantedBy=multi-user.target
EOF
        systemctl daemon-reload && systemctl enable fog-pool-aliases.service
    fi
}

# The lines of the plan $1 that get an alias: the pool has a live export in the
# installer's own NFSv3 file $2. That file leaves out a pool that an export of
# the administrator names, and one that the storage account cannot write.
_poolAliasLivePlan() {
    local id source uuid
    _installerOwnsPoolExports "$2" || return 0
    while IFS=$'\t' read -r id source uuid; do
        [[ -n $id ]] || continue
        if root="${source// /\\040}" awk '$1 == ENVIRON["root"] { found = 1 } END { exit !found }' "$2"; then
            printf '%s\t%s\t%s\n' "$id" "$source" "$uuid"
        fi
    done <<< "$1"
}

# The lines for the screen: one for each pool that is not right, then the rest.
_printPoolAliasReport() {
    local line
    for line in "${poolAliasFaults[@]}" "${poolAliasNotices[@]}"; do
        printf '%s\n' "$line"
    done
}

# A pool that fails does not stop the others. Standard output has only the lines
# for the screen. Returns 2 when those name all that went wrong, and 1 when the
# step ended early.
_configurePoolAliases() (
    local state="$1" namespace="$2" file="$3" keep=' ' ready='' held blocked=no out
    local boot missing marker rc=0 unread='the NFS server still exports it. Run exportfs -ra'
    local plan aliases='' id source uuid old next='' previousNamespace input aliasName="${namespace##*/}"
    local poolAliasUnprotectedIds=' ' poolAliasHeldIds=' '
    local -a storagePoolSkips=() exportInputs=() poolAliasFaults=() poolAliasNotices=()
    exec {out}>&1 1>&2
    trap '[[ -z $next ]] || rm -f -- "$next"; _printPoolAliasReport >&"$out"' EXIT
    if [[ -L $file || -e $file ]]; then
        _installerOwnsPoolAliasLink "$file" "$state" || return 1
    fi
    if [[ ! -e $state ]]; then
        if ! _installerOwnsPoolExports "${nfsfogexports%.exports}-pools.exports" ||
            ! grep -qvE '^[[:space:]]*(#|$)' "${nfsfogexports%.exports}-pools.exports"; then
            return 0
        fi
    fi
    [[ ! -L $state ]] && _rootControlledDir "${state%/*}" || return 1
    install -d -m 700 "$state" || return 1
    exec 9> "$state/lock" || return 1
    flock 9 || return 1
    boot=$(< /proc/sys/kernel/random/boot_id)
    marker=$(_nfsRefreshMarker aliases)
    previousNamespace=$namespace
    [[ -f $state/namespace ]] && previousNamespace=$(< "$state/namespace")
    _releasePoolAliasViews "${previousNamespace%/*}"
    _protectPoolAliasTargets "$state" "$previousNamespace"
    : > "$state/disabled" || return 1
    if ! plan=$(_runMaintenanceScript create_update_node.php poolPlan --ip="$NET_fog_server_ip" --mode=aliases); then
        # Go on with no pool, which withdraws them all.
        printf '%s\n' "$plan" >&2
        poolAliasNotices+=("All NFSv4 pool aliases were withdrawn, because FOG could not read which storage pools this server has: ${plan//$'\n'/ }. Fix the cause and rerun the FOG installer.")
        plan=''
    fi
    plan=$(_poolAliasLivePlan "$plan" "${nfsfogexports%.exports}-pools.exports")
    while IFS=$'\t' read -r id source uuid; do
        [[ -n $id ]] || continue
        if ! _storagePoolPlanLineValid "$id" "$source" ||
            [[ /$source/ == */"$aliasName"*/* || $namespace/ == "$source/"* ]]; then
            printf 'Refused storage pool alias plan line: %q %q\n' "$id" "$source" >&2
            printf -v input '%q %q' "$id" "$source"
            poolAliasNotices+=("A storage pool has no NFSv4 pool alias, because FOG refused its line of the plan: $input.")
            continue
        fi
        ready+="$id"$'\t'"$source"$'\t'"$uuid"$'\n'
        aliases+="$id"$'\t'"$namespace$id"$'\n'
        # The IDs of another image folder say nothing about this one.
        [[ $previousNamespace == "$namespace" ]] || continue
        _poolAliasUnchanged "$state" "$namespace" "$id" "$plan" || continue
        _recordPoolAliasMounts "$state" "$namespace$id" "$id" "$source" "$uuid" "$boot"
        if [[ $poolAliasUnprotectedIds == *" $id "* ]]; then
            # It is mounted and right, so it gets its export below. To withdraw it
            # would only stop clients.
            _poolAliasIsLive "$state" "$namespace$id" "$id" "$source" "$uuid" "$boot" || continue
            poolAliasFaults[id]+=' The pool stays exported.'
        fi
        keep+="$id "
    done <<< "$plan"
    plan=${ready%$'\n'}
    held=$(_withdrawChangedPoolAliasExports "$previousNamespace" "$keep") || rc=$?
    [[ $rc -eq 0 || $rc -eq 3 ]] || return 1
    [[ $rc -eq 0 ]] || unread='FOG cannot read or refresh what the NFS server exports, so its mount stays. Run exportfs -ra'
    for id in $held; do
        poolAliasHeldIds+="$id "
        _poolAliasFault "$id" "NFSv4 pool alias $previousNamespace$id is withdrawn, but $unread, correct the fault that it reports, then rerun the FOG installer."
    done
    if [[ $previousNamespace == "$namespace" ]]; then
        # Only an alias that is gone or that has another source or UUID. One
        # that is busy keeps its folder. It gets no export, because the export
        # step compares the mounted folder with the source.
        _unmountPoolAliases "$state" "$namespace" "$keep$poolAliasUnprotectedIds$poolAliasHeldIds"
        _removePoolAliasTargets "$state" "$namespace" "$keep$poolAliasUnprotectedIds$poolAliasHeldIds"
    else
        # The records name a pool only by its ID, so the old folders go first,
        # also one that FOG could not protect: the old image folder is not the
        # NFSv4 root any more.
        [[ $poolAliasHeldIds == ' ' ]] || blocked=yes
        _unmountPoolAliases "$state" "$previousNamespace" "$poolAliasHeldIds" || blocked=yes
        _removePoolAliasTargets "$state" "$previousNamespace" "$poolAliasHeldIds" || blocked=yes
        if [[ $blocked == yes ]]; then
            while IFS=$'\t' read -r id source uuid; do
                [[ -z $id ]] ||
                    _poolAliasFault "$id" "NFSv4 pool alias $namespace$id is not set up: an alias below the old image folder ${previousNamespace%/*} must go first."
            done <<< "$plan"
            return 2
        fi
    fi
    if [[ -z $plan ]]; then
        # No line is left in the file, and the NFS server has none.
        [[ $rc -ne 0 || -n $held ]] || rm -f -- "$marker"
        [[ ${#poolAliasFaults[@]} -eq 0 && ${#poolAliasNotices[@]} -eq 0 ]] || return 2
        return 0
    fi
    # The legacy writer publishes a single known fsid=0. A custom root or
    # crossmnt can expose paths outside the explicit alias export pairs.
    if [[ ! $namespace =~ ^(/[A-Za-z0-9._-]+)+$ ||
        $(realpath -e -- "${namespace%/*}") != "${namespace%/*}" ]]; then
        poolAliasNotices+=("No NFSv4 pool alias is set up: the image folder ${namespace%/*} is missing, goes through a symbolic link, or has a character that cannot be used here.")
        return 2
    fi
    if ! awk -v share="${namespace%/*}" '
        $1 == share && $2 ~ /^\*\(ro,/ && $2 ~ /,fsid=0[,)]/ && $2 !~ /,crossmnt[,)]/ { found=1 }
        END { exit !found }
    ' "$nfsfogexports"; then
        poolAliasNotices+=("No NFSv4 pool alias is set up: $nfsfogexports does not export ${namespace%/*} as the NFSv4 root in the way that FOG writes it.")
        return 2
    fi
    old="$state/exports"
    _installerOwnsPoolExports "$old" || old=''
    # A run that was killed left its own.
    rm -f -- "$state"/exports.??????
    next=$(mktemp "$state/exports.XXXXXX") || return 1
    for input in "$(dirname "$file")"/*.exports; do
        [[ $input == "$file" ]] || exportInputs+=("$input")
    done
    renderStoragePoolExports "$aliases" "$old" "$nfsconfig" "${exportInputs[@]}" > "$next" || return 1
    for id in "${!storagePoolSkips[@]}"; do
        printf '%s\n' "${storagePoolSkips[id]}" >&2
        _poolAliasFault "$id" "NFSv4 pool alias $namespace$id is not exported. ${storagePoolSkips[id]}"
    done
    _installPoolAliasBootService "$state" "${namespace%/*}" "$plan" || return 1
    # The command substitution drops the line break of a file system without a UUID.
    printf '%s' "$(findmnt -rn -o UUID --target "${namespace%/*}")" > "$state/share-uuid" || return 1
    printf '%s\n' "$plan" > "$state/plan" && printf '%s\n' "$namespace" > "$state/namespace" &&
        printf '%s\n' "$file" > "$state/export-link" && mv -- "$next" "$state/exports" || return 1
    if [[ ! -L $file ]]; then
        _markNfsRefresh aliases && _clearPoolAliasExports /run/fog-pool-aliases &&
            ln -s /run/fog-pool-aliases/exports "$file" || return 1
    fi
    _restorePoolAliases "$state" "$namespace"
    _publishPoolAliasExports "$state" "$namespace" /run/fog-pool-aliases mark || return 1
    # Also when a run that was stopped did not do it, and when the server lost the
    # lines.
    if [[ -e $marker ]] || ! missing=$(_poolAliasMissingRows) || [[ -n $missing ]]; then
        _markNfsRefresh aliases || return 1
        rc=0
        _refreshNfsExports || rc=1
        # The table decides, see _nfsTable. But an old table can have the same folders.
        if ! missing=$(_poolAliasMissingRows); then
            _clearPoolAliasExports /run/fog-pool-aliases
            exportfs -ra
            poolAliasNotices+=("All NFSv4 pool aliases were withdrawn, because FOG cannot read what the NFS server exports. Run exportfs -s, correct the fault that it reports, then rerun the FOG installer.")
            return 1
        fi
        while IFS= read -r source; do
            [[ -n $source ]] || continue
            id=${source#"$namespace"}
            _poolAliasFault "${id%%/*}" "NFSv4 pool alias $source is not exported: exportfs failed."
        done <<< "$missing"
        [[ $rc -eq 0 ]] ||
            poolAliasNotices+=("The NFS server still uses its old exports of the NFSv4 pool aliases, because exportfs cannot write its table. Run exportfs -ra, correct the fault that it reports, then rerun the FOG installer.")
        [[ $rc -ne 0 || -n $missing || -n $held ]] || rm -f -- "$marker" || return 1
    fi
    rm -f -- "$state/disabled" || return 1
    [[ ${#poolAliasFaults[@]} -eq 0 && ${#poolAliasNotices[@]} -eq 0 ]] || return 2
)

_printPoolAliasManualInstructions() {
    local link="$1" template="$2" os="$3"
    printf 'Keeping FOG NFSv4 aliases in %s.\n' "$link"
    awk '!/^#/ { print "  " $1 }' "$template"
    printf 'Before retiring these aliases, disconnect their NFS clients. Then run:\n'
    if [[ $os == 3 ]]; then
        printf '  rc-update del fog-pool-aliases default\n'
    else
        printf '  systemctl disable fog-pool-aliases.service\n'
    fi
    printf '  rm -- %q\n  exportfs -ra\n' "$link"
    awk '!/^#/ && $1 ~ /\/dev$/ {
        print "  umount -- " $1
        root=$1
        sub(/\/dev$/, "", root)
        print "  umount -- " root
        print "  rmdir -- " root
    }' "$template"
}

configureAdditionalPoolAliases() {
    local file aliasName rc=0 report line state=/etc/fog/storage-pool-aliases
    file=$(_poolAliasExportFile)
    if [[ $STORAGE_rebuild_nfs_exports != yes ]]; then
        if _installerOwnsPoolAliasLink "$file"; then
            _printPoolAliasManualInstructions "$file" "$state/exports" "$FOG_os_id"
        fi
        return 0
    fi
    if ! aliasName=$(_storagePoolAliasName); then
        printf 'Warning: the FOG NFSv4 pool alias namespace could not be determined. See %s.\n' "$error_log"
    else
        report=$(_configurePoolAliases "$state" "${STORAGE_image_share_path%/}/$aliasName" "$file" 2>> "$error_log") || rc=$?
        while IFS= read -r line; do
            [[ -z $line ]] || printf 'Warning: %s See %s.\n' "$line" "$error_log"
        done <<< "$report"
        if [[ $rc -ne 0 && $rc -ne 2 ]]; then
            printf 'Warning: one or more FOG NFSv4 pool aliases could not be set up. See %s.\n' "$error_log"
        fi
    fi
    return 0
}

# Called before the uninstaller removes any configuration or image data.
_removePoolAliases() (
    local state=/etc/fog/storage-pool-aliases namespace="$1" service recorded reload=no
    local poolExports="${nfsfogexports%.exports}-pools.exports"
    if [[ -d $state && ! -L $state ]]; then
        exec 9> "$state/lock" || return 1
        flock 9 || return 1
        : > "$state/disabled" || return 1
        if _installerOwnsPoolExports "$poolExports"; then
            if [[ -e $poolExports.inactive || -L $poolExports.inactive ]] &&
                ! _installerOwnsPoolExports "$poolExports.inactive"; then
                printf 'FOG cannot set aside %s: %s is administrator-managed.\n' "$poolExports" "$poolExports.inactive" >&2
                return 1
            fi
            mv -f -- "$poolExports" "$poolExports.inactive" || return 1
            reload=yes
        fi
        if [[ -f $state/export-link ]] && _installerOwnsPoolAliasLink "$(< "$state/export-link")"; then
            _clearPoolAliasExports /run/fog-pool-aliases || return 1
            reload=yes
        fi
        if [[ $reload == yes ]]; then
            # nfsd can retain a mount through either protocol. Withdraw the
            # managed pool exports before attempting to unmount the aliases.
            if command -v exportfs >/dev/null && ! exportfs -ra; then
                printf 'FOG could not refresh the export table before unmounting pool aliases.\n' >&2
            fi
        fi
        if [[ -f $state/namespace ]]; then
            recorded=$(< "$state/namespace")
            _unmountPoolAliases "$state" "$recorded" || return 1
            _removePoolAliasTargets "$state" "$recorded" || return 1
        fi
        for service in /etc/init.d/fog-pool-aliases /etc/systemd/system/fog-pool-aliases.service; do
            [[ -f $service && ! -L $service ]] &&
                grep -qxF '# Managed by FOG for NFSv4 pool aliases.' "$service" || continue
            if [[ $service == /etc/init.d/* ]]; then
                rc-update del fog-pool-aliases default || return 1
            else
                systemctl disable fog-pool-aliases.service || return 1
            fi
            rm -- "$service" || return 1
        done
    fi
    _unmountPoolAliases "$state" "$namespace"
)

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
    state=/etc/fog/storage-pool-aliases
    [[ -f $state/plan && -f $state/namespace ]] || exit 0
    namespace=$(< "$state/namespace")
    exec 9> "$state/lock" || exit 1
    flock 9 || exit 1
    [[ -f $state/plan && -f $state/export-link ]] || exit 0
    _installerOwnsPoolAliasLink "$(< "$state/export-link")" "$state" || exit 0
    _clearPoolAliasExports /run/fog-pool-aliases || exit 1
    [[ ! -e $state/disabled ]] || exit 0
    if ! _poolAliasShareMatches "$state" "${namespace%/*}"; then
        printf 'No FOG NFSv4 pool alias is set up: %s is not on the file system of the installation. Mount it. If you replaced the disk, run the installer again.\n' "${namespace%/*}" >&2
        exit 1
    fi
    failed=0
    _restorePoolAliases "$state" "$namespace" || failed=1
    _publishPoolAliasExports "$state" "$namespace" /run/fog-pool-aliases || failed=1
    exit "$failed"
fi
