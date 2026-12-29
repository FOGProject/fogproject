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
    local path="$1" expected="$2" found
    [[ -d $path && $(realpath -e -- "$path") == "$path" ]] || return 1
    found=$(findmnt -rn -o UUID --target "$path") || return 1
    [[ ${found,,} == "$expected" ]]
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

# A live bind hides the directory FOG created below it. A non-recursive bind
# of its parent exposes that directory without touching the pool filesystem
# or cloning the alias bind. Never chmod the public alias while it is mounted:
# that would change the actual pool root.
_protectPoolAliasTarget() (
    local record="$1" target="$2" parent="${2%/*}" view='' hidden="$2" status
    [[ -f $record && ! -L $record && ! -L $target ]] || return 1
    if _poolAliasMountId "$target" >/dev/null; then
        [[ ! -L /run/fog-pool-aliases ]] && install -d -m 755 /run/fog-pool-aliases || return 1
        view=$(mktemp -d /run/fog-pool-aliases/parent.XXXXXX) || return 1
        if ! LIBMOUNT_FORCE_MOUNT2=always mount --no-canonicalize --bind -- "$parent" "$view" ||
            ! mount --make-private -- "$view"; then
            printf 'FOG could not inspect the directory behind pool alias %s.\n' "$target" >&2
            mountpoint -q -- "$view" && umount -- "$view"
            rmdir -- "$view"
            return 1
        fi
        hidden="$view/${target##*/}"
    fi
    status=0
    if ! _poolAliasRecordMatches "$record" "$hidden" ||
        [[ ! $(stat -c '%u:%g:%a' -- "$hidden") =~ ^0:0:(755|0)$ ]] ||
        [[ -n $(ls -A -- "$hidden") ]] ||
        ! chmod 000 -- "$hidden" ||
        [[ $(stat -c '%u:%g:%a' -- "$hidden") != 0:0:0 ]]; then
        printf 'FOG pool alias %s has no verified empty root-owned target to protect.\n' "$target" >&2
        status=1
    fi
    if [[ -n $view ]]; then
        if ! umount -- "$view"; then
            printf 'FOG could not unmount the private inspection bind for %s.\n' "$target" >&2
            status=1
        else
            rmdir -- "$view" || status=1
        fi
    fi
    return "$status"
)

_protectPoolAliasTargets() {
    local state="$1" prefix="$2" record id target failed=0
    for record in "$state"/target-*; do
        [[ -f $record && ! -L $record ]] || continue
        id=${record##*-}
        [[ $id =~ ^[1-9][0-9]*$ ]] || continue
        target="$prefix$id"
        [[ -e $target || -L $target ]] || continue
        if ! _protectPoolAliasTarget "$record" "$target"; then
            poolAliasUnprotectedIds+="$id "
            failed=1
        fi
    done
    return "$failed"
}

# A pool that fails does not stop the others. Fails at the end when one did.
_restorePoolAliases() {
    local state="$1" prefix="$2" id source uuid boot failed=0 aliasName="${2##*/}"
    boot=$(< /proc/sys/kernel/random/boot_id)
    [[ $(realpath -e -- "${prefix%/*}") == "${prefix%/*}" ]] || return 1
    while IFS=$'\t' read -r id source uuid; do
        [[ $id =~ ^[1-9][0-9]*$ && $uuid =~ ^[a-z0-9][a-z0-9-]{0,127}$ &&
            $source == /* && /$source/ != */"$aliasName"*/* ]] || continue
        if ! _restorePoolAlias "$state" "$prefix$id" "$id" "$source" "$uuid" "$boot"; then
            printf 'FOG NFSv4 pool %s: could not set up the alias %s of %s\n' "$id" "$prefix$id" "$source" >&2
            failed=1
        fi
    done < "$state/plan"
    return "$failed"
}

_restorePoolAlias() {
    local state="$1" target="$2" id="$3" source="$4" uuid="$5" boot="$6"
    if [[ -e $target || -L $target ]]; then
        _protectPoolAliasTarget "$state/target-$id" "$target" || return 1
    fi
    if ! _poolAliasUuidMatches "$source" "$uuid" || ! _poolAliasUuidMatches "$source/dev" "$uuid"; then
        printf 'FOG NFSv4 pool %s unavailable: filesystem UUID check failed for %s\n' "$id" "$source" >&2
        # The legacy pseudoroot would otherwise serve the empty directory
        # even when this alias has no explicit export or bind mount.
        if ! _poolAliasMountId "$target" >/dev/null; then
            _removePoolAliasTarget "$state/target-$id" "$target" || return 1
        fi
        return 0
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
        [[ -f $record && $(< "$record") == "$boot $live" ]] || return 1
    else
        _poolAliasBind "$source" "$target" "$uuid" || return 1
        live=$(_poolAliasMountId "$target") || return 1
        printf '%s %s\n' "$boot" "$live" > "$record" || return 1
    fi
    # A bind cloned from a shared pool can itself be shared. Isolate it
    # before mounting dev below it so the child does not propagate back.
    _poolAliasSameDirectory "$source" "$target" && _makePoolAliasPrivate "$target" "$live"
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
            if ! umount -- "$target"; then
                # nfsd can still pin the bind after exportfs -ra. A second
                # cache flush may release that reference. A remaining busy
                # mount stays in place and is reported below, never forced.
                exportfs -f && umount -- "$target" ||
                    printf 'FOG could not retire NFS pool alias bind %s with a normal unmount.\n' "$target" >&2
            fi
        done
    done
    mounts=$(_poolAliasMounts "$prefix") || return 1
    while IFS= read -r target; do
        id=${target#"$prefix"}
        [[ -z $target || $keep == *" ${id%%/*} "* ]] || remaining+="$target"$'\n'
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
        _removePoolAliasTarget "$record" "$prefix$id" || failed=1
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
        chmod 644 "$next" && mv -- "$next" "$runtime/exports"
)

# Retire only rows whose pool changed or disappeared. A full fragment clear
# invalidates filehandles on pools that the installer did not change.
_withdrawChangedPoolAliasExports() (
    local prefix="$1" keep="$2" runtime=/run/fog-pool-aliases next previous
    [[ -f $runtime/exports && ! -L $runtime/exports ]] || return 0
    next=$(mktemp "$runtime/exports.XXXXXX") || return 1
    previous=$(mktemp "$runtime/exports.old.XXXXXX") || return 1
    trap 'rm -f -- "$next" "$previous"' EXIT
    cp -p -- "$runtime/exports" "$previous" || return 1
    awk -v prefix="$prefix" -v keep="$keep" '
        /^#/ { print; next }
        index($1, prefix) != 1 { print; next }
        {
            id=substr($1, length(prefix)+1)
            sub(/\/dev$/, "", id)
            if (id ~ /^[1-9][0-9]*$/ && index(keep, " " id " ") != 0) print
        }
    ' "$previous" > "$next" || return 1
    cmp -s -- "$previous" "$next" && return 0
    chmod 644 "$next" && mv -- "$next" "$runtime/exports" || return 1
    if ! exportfs -ra; then
        cp -p -- "$previous" "$runtime/exports"
        exportfs -ra
        printf 'FOG could not withdraw changed NFSv4 pool alias exports.\n' >&2
        return 1
    fi
    if ! exportfs -f; then
        printf 'FOG withdrew changed aliases, but could not flush NFS export references before unmount.\n' >&2
        return 1
    fi
)

# nfs-utils' mountpoint option can miss a bind on the same filesystem.
# The active fragment therefore lives in /run and starts empty on each boot.
# Publish a row only after checking the exact live mount and backing UUID.
_publishPoolAliasExports() (
    local state="$1" prefix="$2" runtime="$3" id source uuid target next live dev boot
    boot=$(< /proc/sys/kernel/random/boot_id)
    [[ ! -L $runtime ]] && install -d -m 755 "$runtime" || return 1
    next=$(mktemp "$runtime/exports.XXXXXX") || return 1
    trap 'rm -f -- "$next"' EXIT
    printf '# Written by the FOG installer for additional storage pools.\n' > "$next" || return 1
    while IFS=$'\t' read -r id source uuid; do
        [[ $id =~ ^[1-9][0-9]*$ ]] || continue
        target="$prefix$id"
        live=$(_poolAliasMountId "$target") && dev=$(_poolAliasMountId "$target/dev") &&
            [[ -f $state/mount-$id && $(< "$state/mount-$id") == "$boot $live" ]] &&
            [[ -f $state/mount-dev-$id && $(< "$state/mount-dev-$id") == "$boot $dev" ]] &&
            _poolAliasUuidMatches "$source" "$uuid" &&
            _poolAliasUuidMatches "$source/dev" "$uuid" &&
            _poolAliasSameDirectory "$source" "$target" &&
            _poolAliasSameDirectory "$source/dev" "$target/dev" || continue
        _protectPoolAliasTarget "$state/target-$id" "$target" || continue
        awk -v path="$target" '$1 == path || $1 == path "/dev"' "$state/exports" >> "$next" || return 1
    done < "$state/plan"
    chmod 644 "$next" && mv -- "$next" "$runtime/exports"
)

suspendManagedPoolAliases() {
    [[ $STORAGE_rebuild_nfs_exports == yes ]] || return 0
    local file
    file=$(_poolAliasExportFile)
    _installerOwnsPoolAliasLink "$file" || return 0
    # The disabled file keeps them off after a restart too, when the installer
    # ends before the step that sets them up again.
    if ! : > /etc/fog/storage-pool-aliases/disabled || ! _clearPoolAliasExports /run/fog-pool-aliases || ! exportfs -ra; then
        printf 'Warning: could not suspend FOG NFSv4 pool exports at %s.\n' "$file" >&2
    fi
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
        chmod 755 "$service" && rc-update add fog-pool-aliases default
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

# A pool that fails does not stop the others. Fails at the end when one did.
_configurePoolAliases() (
    local state="$1" namespace="$2" file="$3" failed=0 retireFailed=0 keep=' ' ready=''
    local plan aliases='' id source uuid old next previousNamespace input aliasName="${namespace##*/}"
    local poolAliasUnprotectedIds=' '
    local -a storagePoolSkips=() exportInputs=()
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
    previousNamespace=$namespace
    [[ -f $state/namespace ]] && previousNamespace=$(< "$state/namespace")
    if ! _protectPoolAliasTargets "$state" "$previousNamespace"; then
        printf 'FOG cannot withdraw pool aliases before their hidden directories are protected.\n' >&2
        failed=1
    fi
    : > "$state/disabled" || return 1
    if ! plan=$(_runMaintenanceScript create_update_node.php poolPlan --ip="$NET_fog_server_ip" --mode=aliases); then
        printf '%s\n' "$plan" >&2
        _clearPoolAliasExports /run/fog-pool-aliases && exportfs -ra && exportfs -f || return 1
        _unmountPoolAliases "$state" "$previousNamespace" "$poolAliasUnprotectedIds" &&
            _removePoolAliasTargets "$state" "$previousNamespace" "$poolAliasUnprotectedIds" || return 2
        return 1
    fi
    plan=$(_poolAliasLivePlan "$plan" "${nfsfogexports%.exports}-pools.exports")
    while IFS=$'\t' read -r id source uuid; do
        [[ -n $id ]] || continue
        if ! _storagePoolPlanLineValid "$id" "$source" ||
            [[ /$source/ == */"$aliasName"*/* || $namespace/ == "$source/"* ]]; then
            printf 'Refused storage pool alias plan line: %q %q\n' "$id" "$source" >&2
            failed=1
            continue
        fi
        ready+="$id"$'\t'"$source"$'\t'"$uuid"$'\n'
        aliases+="$id"$'\t'"$namespace$id"$'\n'
        if [[ $poolAliasUnprotectedIds == *" $id "* ]]; then
            failed=1
        elif _poolAliasUnchanged "$state" "$namespace" "$id" "$plan"; then
            keep+="$id "
        fi
    done <<< "$plan"
    plan=${ready%$'\n'}
    _withdrawChangedPoolAliasExports "$previousNamespace" "$keep" || return 1
    if [[ $previousNamespace == "$namespace" ]]; then
        # Only an alias that is gone or that has another source or UUID. One
        # that is busy keeps its folder. It gets no export, because the export
        # step compares the mounted folder with the source.
        _unmountPoolAliases "$state" "$namespace" "$keep $poolAliasUnprotectedIds" || retireFailed=1
        _removePoolAliasTargets "$state" "$namespace" "$keep $poolAliasUnprotectedIds" || retireFailed=1
    else
        # The records name a pool only by its ID, so the old folders go first.
        _unmountPoolAliases "$state" "$previousNamespace" "$poolAliasUnprotectedIds" &&
            _removePoolAliasTargets "$state" "$previousNamespace" "$poolAliasUnprotectedIds" || return 2
    fi
    [[ $retireFailed == 0 ]] || failed=1
    [[ -n $plan ]] || { [[ $retireFailed == 0 ]] && return "$failed" || return 2; }
    # The legacy writer publishes a single known fsid=0. A custom root or
    # crossmnt can expose paths outside the explicit alias export pairs.
    [[ $namespace =~ ^(/[A-Za-z0-9._-]+)+$ &&
        $(realpath -e -- "${namespace%/*}") == "${namespace%/*}" ]] || return 1
    awk -v share="${namespace%/*}" '
        $1 == share && $2 ~ /^\*\(ro,/ && $2 ~ /,fsid=0[,)]/ && $2 !~ /,crossmnt[,)]/ { found=1 }
        END { exit !found }
    ' "$nfsfogexports" || return 1
    old="$state/exports"
    _installerOwnsPoolExports "$old" || old=''
    next=$(mktemp "$state/exports.XXXXXX") || return 1
    trap 'rm -f -- "$next"' EXIT
    for input in "$(dirname "$file")"/*.exports; do
        [[ $input == "$file" ]] || exportInputs+=("$input")
    done
    renderStoragePoolExports "$aliases" "$old" "$nfsconfig" "${exportInputs[@]}" > "$next" || return 1
    if [[ ${#storagePoolSkips[@]} -gt 0 ]]; then
        printf '%s\n' "${storagePoolSkips[@]}" >&2
        failed=1
    fi
    _installPoolAliasBootService "$state" "${namespace%/*}" "$plan" || return 1
    # The command substitution drops the line break of a file system without a UUID.
    printf '%s' "$(findmnt -rn -o UUID --target "${namespace%/*}")" > "$state/share-uuid" || return 1
    printf '%s\n' "$plan" > "$state/plan" && printf '%s\n' "$namespace" > "$state/namespace" &&
        printf '%s\n' "$file" > "$state/export-link" && mv -- "$next" "$state/exports" || return 1
    if [[ ! -L $file ]]; then
        _clearPoolAliasExports /run/fog-pool-aliases &&
            ln -s /run/fog-pool-aliases/exports "$file" || return 1
    fi
    _restorePoolAliases "$state" "$namespace" || failed=1
    local before after
    before=$(sha256sum /run/fog-pool-aliases/exports) || return 1
    _publishPoolAliasExports "$state" "$namespace" /run/fog-pool-aliases || return 1
    after=$(sha256sum /run/fog-pool-aliases/exports) || return 1
    if [[ $before != "$after" ]] && ! exportfs -ra; then
        _clearPoolAliasExports /run/fog-pool-aliases
        exportfs -ra
        return 1
    fi
    rm -f -- "$state/disabled" || failed=1
    [[ $retireFailed == 0 ]] || return 2
    return "$failed"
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
    local file aliasName rc logStart=0 detail state=/etc/fog/storage-pool-aliases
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
        [[ ! -f $error_log ]] || logStart=$(wc -c < "$error_log")
        if _configurePoolAliases "$state" "${STORAGE_image_share_path%/}/$aliasName" "$file" >> "$error_log" 2>&1; then
            return 0
        else
            rc=$?
        fi
        if [[ $rc == 2 ]]; then
            detail=$(tail -c +"$((logStart + 1))" "$error_log" |
                sed -n 's/^FOG could not retire NFS pool alias bind \(.*\) with a normal unmount\.$/\1/p')
            if [[ -n $detail ]]; then
                while IFS= read -r file; do
                    printf 'Warning: NFSv4 pool alias %s is still busy. Unmount this pool on its NFS clients, then rerun the FOG installer. See %s.\n' "$file" "$error_log"
                done <<< "$detail"
            else
                printf 'Warning: one or more FOG NFSv4 pool aliases could not be retired. Their remaining binds were left in place. See %s.\n' "$error_log"
            fi
        else
            printf 'Warning: one or more FOG NFSv4 pool aliases could not be set up. See %s.\n' "$error_log"
        fi
    fi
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
