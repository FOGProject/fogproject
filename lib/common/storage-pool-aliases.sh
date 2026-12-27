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

_restorePoolAliases() {
    local state="$1" prefix="$2" id source uuid target identity boot aliasName="${2##*/}"
    boot=$(< /proc/sys/kernel/random/boot_id)
    [[ $(realpath -e -- "${prefix%/*}") == "${prefix%/*}" ]] || return 1
    while IFS=$'\t' read -r id source uuid; do
        [[ $id =~ ^[1-9][0-9]*$ && $uuid =~ ^[a-z0-9][a-z0-9-]{0,127}$ &&
            $source == /* && /$source/ != */"$aliasName"*/* ]] || continue
        target="$prefix$id"
        if ! _poolAliasUuidMatches "$source" "$uuid" || ! _poolAliasUuidMatches "$source/dev" "$uuid"; then
            printf 'FOG NFSv4 pool %s unavailable: filesystem UUID check failed for %s\n' "$id" "$source" >&2
            # The legacy pseudoroot would otherwise serve the empty directory
            # even when this alias has no explicit export or bind mount.
            if ! _poolAliasMountId "$target" >/dev/null; then
                _removePoolAliasTarget "$state/target-$id" "$target" || return 1
            fi
            continue
        fi
        if ! _poolAliasMountId "$target" >/dev/null; then
            if [[ ! -e $target && ! -L $target ]]; then
                mkdir -m 755 -- "$target" || return 1
                stat -c '%d:%i' -- "$target" > "$state/target-$id" || return 1
            fi
            identity=$(stat -c '%d:%i' -- "$target") || return 1
            [[ ! -L $target && $(stat -c '%u:%a' -- "$target") == 0:755 &&
                -f $state/target-$id && $(< "$state/target-$id") == "$identity" &&
                -z $(ls -A -- "$target") ]] || return 1
        fi
        _restorePoolAliasMount "$source" "$target" "$uuid" "$state/mount-$id" "$boot" || return 1
        # A separate mount boundary makes NFSv4 switch to the writable dev
        # export instead of applying the read-only root's export options.
        _restorePoolAliasMount "$source/dev" "$target/dev" "$uuid" "$state/mount-dev-$id" "$boot" || return 1
    done < "$state/plan"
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

_unmountPoolAliases() {
    local state="$1" prefix="$2" record id live remaining boot pattern target
    boot=$(< /proc/sys/kernel/random/boot_id)
    for pattern in mount-dev- mount-; do
        for record in "$state"/"$pattern"*; do
            [[ ! -L $state && -f $record && ! -L $record ]] || continue
            id=${record##*/"$pattern"}
            [[ $id =~ ^[1-9][0-9]*$ ]] || continue
            target="$prefix$id"
            [[ $pattern == mount-dev- ]] && target+=/dev
            live=$(_poolAliasMountId "$target") || continue
            [[ "$boot $live" == "$(< "$record")" ]] || continue
            umount -- "$target" || :
        done
    done
    remaining=$(_poolAliasMounts "$prefix") || return 1
    if [[ -n $remaining ]]; then
        printf 'FOG cannot continue while these NFS pool alias mounts remain:\n%s\n' "$remaining" >&2
        return 1
    fi
    return 0
}

_removePoolAliasTarget() {
    local record="$1" target="$2"
    [[ -f $record && ! -L $record ]] || return 0
    if [[ ! -L $target && $(stat -c '%d:%i' -- "$target" 2>/dev/null) == "$(< "$record")" ]]; then
        rmdir -- "$target" || return 1
    fi
    rm -- "$record"
}

_removePoolAliasTargets() {
    local state="$1" prefix="$2" record id
    for record in "$state"/target-*; do
        [[ -f $record && ! -L $record ]] || continue
        id=${record##*-}
        [[ $id =~ ^[1-9][0-9]*$ ]] || continue
        _removePoolAliasTarget "$record" "$prefix$id" || return 1
    done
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
        awk -v path="$target" '$1 == path || $1 == path "/dev"' "$state/exports" >> "$next" || return 1
    done < "$state/plan"
    chmod 644 "$next" && mv -- "$next" "$runtime/exports"
)

suspendManagedPoolAliases() {
    [[ $STORAGE_rebuild_nfs_exports == yes ]] || return 0
    local file
    file=$(_poolAliasExportFile)
    _installerOwnsPoolAliasLink "$file" || return 0
    if ! _clearPoolAliasExports /run/fog-pool-aliases || ! exportfs -ra; then
        printf 'Warning: could not suspend FOG NFSv4 pool exports at %s.\n' "$file" >&2
    fi
}

_installPoolAliasBootService() {
    local state="$1" service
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
        cat > "$service" <<'EOF' || return 1
# Managed by FOG for NFSv4 pool aliases.
[Unit]
Description=Restore FOG NFSv4 pool aliases
After=local-fs.target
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

_configurePoolAliases() (
    local state="$1" namespace="$2" file="$3"
    local plan aliases='' id source uuid old next previousNamespace aliasName="${namespace##*/}"
    if [[ -L $file || -e $file ]]; then
        _installerOwnsPoolAliasLink "$file" "$state" &&
            ! grep -qvE '^[[:space:]]*(#|$)' "$file" || return 1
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
    if ! plan=$(_runMaintenanceScript create_update_node.php poolPlan --ip="$NET_fog_server_ip" --mode=aliases); then
        printf '%s\n' "$plan" >&2
        : > "$state/disabled" && _unmountPoolAliases "$state" "$previousNamespace"
        return 1
    fi
    if [[ $previousNamespace != "$namespace" ]] || ! cmp -s "$state/plan" <<< "$plan"; then
        : > "$state/disabled" && _unmountPoolAliases "$state" "$previousNamespace" || return 1
        _removePoolAliasTargets "$state" "$previousNamespace" || return 1
    fi
    if [[ -z $plan ]]; then
        : > "$state/disabled"
        return 0
    fi
    # The legacy writer publishes a single known fsid=0. A custom root or
    # crossmnt can expose paths outside the explicit alias export pairs.
    [[ $namespace =~ ^(/[A-Za-z0-9._-]+)+$ &&
        $(realpath -e -- "${namespace%/*}") == "${namespace%/*}" ]] || return 1
    awk -v share="${namespace%/*}" '
        $1 == share && $2 ~ /^\*\(ro,/ && $2 ~ /,fsid=0[,)]/ && $2 !~ /,crossmnt[,)]/ { found=1 }
        END { exit !found }
    ' "$nfsfogexports" || return 1
    while IFS=$'\t' read -r id source uuid; do
        _storagePoolPlanLineValid "$id" "$source" || return 1
        [[ /$source/ != */"$aliasName"*/* && $namespace/ != "$source/"* ]] || return 1
        aliases+="$id"$'\t'"$namespace$id"$'\n'
    done <<< "$plan"
    old="$state/exports"
    _installerOwnsPoolExports "$old" || old=''
    next=$(mktemp "$state/exports.XXXXXX") || return 1
    trap 'rm -f -- "$next"' EXIT
    renderStoragePoolExports "$aliases" "$old" "$nfsconfig" "$(dirname "$file")"/*.exports > "$next" || return 1
    : > "$state/disabled" || return 1
    _installPoolAliasBootService "$state" || return 1
    printf '%s\n' "$plan" > "$state/plan" && printf '%s\n' "$namespace" > "$state/namespace" &&
        printf '%s\n' "$file" > "$state/export-link" && mv -- "$next" "$state/exports" || return 1
    if [[ ! -L $file ]]; then
        _clearPoolAliasExports /run/fog-pool-aliases &&
            ln -s /run/fog-pool-aliases/exports "$file" || return 1
    fi
    _restorePoolAliases "$state" "$namespace" &&
        _publishPoolAliasExports "$state" "$namespace" /run/fog-pool-aliases || return 1
    if ! exportfs -ra; then
        _clearPoolAliasExports /run/fog-pool-aliases
        exportfs -ra
        return 1
    fi
    rm -f -- "$state/disabled"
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
    }' "$template"
}

configureAdditionalPoolAliases() {
    local file aliasName state=/etc/fog/storage-pool-aliases
    file=$(_poolAliasExportFile)
    if [[ $STORAGE_rebuild_nfs_exports != yes ]]; then
        if _installerOwnsPoolAliasLink "$file"; then
            _printPoolAliasManualInstructions "$file" "$state/exports" "$FOG_os_id"
        fi
        return 0
    fi
    if ! aliasName=$(_storagePoolAliasName) ||
        ! _configurePoolAliases "$state" "${STORAGE_image_share_path%/}/$aliasName" "$file" >> "$error_log" 2>&1; then
        printf 'Warning: FOG NFSv4 pool alias configuration failed. See %s.\n' "$error_log"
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
    _restorePoolAliases "$state" "$namespace" &&
        _publishPoolAliasExports "$state" "$namespace" /run/fog-pool-aliases
fi
