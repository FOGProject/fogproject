#!/bin/bash
#
# Makes or removes a VLAN interface with a rollback timer that belongs to the
# platform, and confirms or reverts it.
#
#   apply-vlan.sh           (takes NO arguments, and ignores any it is given)
#   apply-vlan.sh revert    (the one argument it reads: the timer's call)
#
# CALLED BY FOGNetworkServices (packages/web/src/Service/NetworkServiceRunner
# .php), as root, from $fogprogramdir/lib/common, the copy that
# installUtilities puts there on every install and upgrade. It is not an
# administrator tool: the administrator's way to change a VLAN is
# Network -> VLANs (#2313). The "revert" call comes from the systemd timer
# that this script arms (see below), and from no one else.
#
# WHY A SCRIPT, AND WHY NO ARGUMENT. The page stores a request. The root daemon
# validates it again, writes $fogprogramdir/.fogvlans, and runs this script.
# The script takes NOTHING from the caller: the daemon passes no argument and
# no request data, so a request cannot reach this script's command line. What
# to do is in the data file, which the script PARSES, strictly, and never
# sources. A line that is not exactly one of the three shapes below ends the
# run with no change made: for a change to the server's own network, refusing
# is better than guessing. The "revert" call carries no data either: it reads
# only the state that this script wrote to a root-only directory.
#
#   op apply|confirm
#   timeout <seconds, 60 to 600>            (apply only)
#   vlan add|keep|remove <parent> <vid> <address>/<prefix>
#
# "add" and "remove" name the row that changes. "keep" names a confirmed row
# that stays; the netplan file lists every VLAN FOG owns. FOG owns the
# interfaces it made, and nothing else: it writes only its own netplan file,
# deletes only an interface named <parent>.<vid> in that file, and uses only a
# NetworkManager connection named fog-vlan-<parent>.<vid>.
#
# THE ROLLBACK TIMER IS THE PLATFORM'S, so a daemon that crashes or is stopped
# still gets the server back.
#   netplan          "netplan try" cannot do this: its revert does not put
#                    FOG's file back, and a stop of the daemon ends it. So
#                    FOG keeps the old file (or the fact that there was none)
#                    in $fogprogramdir/.fogvlans.d (mode 0700), writes the new
#                    file (mode 0600), runs "netplan generate" and then
#                    "netplan apply", and arms a systemd timer:
#                      systemd-run --unit=fog-vlan-rollback --on-active=Ns
#                        /bin/bash <this script> revert
#                    "revert" puts the old file back, runs "netplan apply",
#                    and deletes each interface the change made that the old
#                    file does not list ("netplan apply" never deletes one).
#                    Confirm stops the timer and drops the backup. The
#                    systemd unit is transient: a reboot clears it, and the
#                    next apply then starts clean.
#   NetworkManager   creates a D-Bus checkpoint with a rollback timeout (all
#                    devices; a connection made after it is deleted on
#                    rollback), then runs nmcli, and records the checkpoint in
#                    the state file. Confirm destroys the checkpoint. Without
#                    it NetworkManager rolls back.
#   anything else    (ifupdown, networkd with no netplan): exit status 3, and
#                    nothing is changed.
# The stack is found here, as root: netplan when the binary, systemd-run,
# systemctl and /etc/netplan are there, else NetworkManager when
# "nmcli -t general status" answers, else not supported.
#
# A VLAN has an address and nothing else: no gateway, no DNS, no default route,
# no IPv6 address or router advertisement (a router advertisement could add a
# default route the schema has no field for).
#
# WHAT IT READS AND WRITES. $fogprogramdir/.fogvlans (read), .fogvlans.state
# (read and written, mode 0600), .fogvlans.d/ (the netplan backup, mode 0700),
# log/fogvlans-apply.log, and the platform's files named above.
# $fogprogramdir comes from /etc/fog/fog.conf, as in apply-network.sh. The
# tests aim the script at a temporary tree with fogprogramdir and
# fogvlan_netplan_dir; the daemon starts it with neither in the environment.
#
# stdout carries what the daemon stores. Exit status 0 = done, 1 = failed,
# 3 = this system is not supported.

# The one argument that means anything is "revert". Take it, then drop whatever
# this script was given, so a caller cannot steer it. It is compared with that
# literal and never used as a value.
mode="${1:-}"
self="$0"
set --

applyFail() {
    echo "Failed: $*"
    exit 1
}
unsupported() {
    echo "Failed: VLANs are not supported on this system: $*"
    exit 3
}

# The same resolution order as apply-network.sh: the /etc/fog/fog.conf pointer,
# then the default. A value already in the environment wins.
[[ -z $fogprogramdir && -r /etc/fog/fog.conf ]] && . /etc/fog/fog.conf
[[ -z $fogprogramdir ]] && fogprogramdir="/opt/fog"
fogprogramdir="${fogprogramdir%/}"
netplandir="${fogvlan_netplan_dir:-/etc/netplan}"
netplandir="${netplandir%/}"
yaml="$netplandir/90-fog-vlans.yaml"
datafile="$fogprogramdir/.fogvlans"
statefile="$fogprogramdir/.fogvlans.state"
statedir="$fogprogramdir/.fogvlans.d"
logdir="$fogprogramdir/log"
error_log="$logdir/fogvlans-apply.log"
unit="fog-vlan-rollback"
# The shapes this script writes and reads back, defined once.
reOctet='(25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])'
reIface='([A-Za-z0-9_-]{1,10})'
reVid='([1-9][0-9]{0,3})'
reCidr="(${reOctet}(\\.${reOctet}){3})/([1-9][0-9]?)"
rePath='/org/freedesktop/NetworkManager/Checkpoint/[0-9]+'
# The state file of a NetworkManager change: "nm <checkpoint path>".
reCheckpoint="^nm (${rePath})\$"
# CheckpointCreate's answer: o "<checkpoint path>".
reCp="^o \"(${rePath})\"\$"

umask 077
# netplan runs with the system's umask, not this script's. "netplan generate"
# (also run by "netplan apply") writes /run/systemd/network/*.network, which
# systemd-networkd reads as the systemd-network user. Under umask 077 those
# files are root-only: networkd cannot open them, drops EVERY netplan
# interface to its fallback, and the server loses its own addresses. Seen on
# Ubuntu 26.04: an add, and the revert after it, both cut the server off.
runNetplan() {
    (umask 022 && netplan "$1")
}
mkdir -p "$logdir" 2>/dev/null
# A log that is too big starts again. The braces put the redirect error inside
# the 2>/dev/null, so a log that cannot be written is one clear failure.
if [[ -f $error_log && $(stat -c %s "$error_log" 2>/dev/null || echo 0) -gt 262144 ]]; then
    { : > "$error_log"; } 2>/dev/null
fi
{ : >> "$error_log"; } 2>/dev/null || applyFail "cannot write $error_log"
say() {
    echo "$*"
    echo "$(date +'%Y-%m-%d %H:%M:%S') $*" >> "$error_log"
}

# ---- netplan helpers, and the revert -----------------------------------------
reName='^[A-Za-z0-9_-]{1,10}\.[1-9][0-9]{0,3}$'
# The VLAN interface names a netplan file of FOG's lists, one a line. The file
# is the one writeNetplan makes, so the shape is fixed.
yamlNames() {
    [[ -f $1 ]] && sed -n 's/^    \([A-Za-z0-9_-]\{1,10\}\.[1-9][0-9]\{0,3\}\):$/\1/p' "$1"
    return 0
}
# Puts the file as it was before the change: the backup back, or no file when
# there was none.
restoreNetplan() {
    if [[ -f $statedir/yaml.orig ]]; then
        cp -p "$statedir/yaml.orig" "$yaml" && chmod 600 "$yaml"
    else
        rm -f "$yaml"
    fi
}
clearBackup() {
    rm -f "$statedir/yaml.orig" "$statedir/yaml.absent" "$statedir/names.new" "$statefile"
}
# The NetworkManager side of the state, in one place.
clearNMState() {
    rm -f "$statefile" "$statedir/nm.change" "$statedir/nm.created"
}
# Whether a NetworkManager connection of this exact name exists.
nmHasConn() {
    nmcli -t -f NAME connection show 2>/dev/null | grep -qxF "$1"
}
# Puts the server back as it was: the old file, "netplan apply", and a delete
# of each interface the change made that the old file does not list. Returns 0
# when all of it worked; the backup stays when it did not.
revertChange() {
    local rc=0 n restored
    if [[ ! -f $statedir/yaml.orig && ! -f $statedir/yaml.absent ]]; then
        say "Revert: no change is awaiting confirmation; nothing to undo."
        rm -f "$statefile"
        return 0
    fi
    restoreNetplan
    if ! runNetplan apply >>"$error_log" 2>&1; then
        say "Revert failed: netplan apply did not take the restored file. Check this server's network."
        rc=1
    fi
    restored=" $(yamlNames "$yaml" | tr '\n' ' ') "
    if [[ -f $statedir/names.new ]]; then
        while IFS= read -r n; do
            [[ $n =~ $reName ]] || continue
            [[ $restored == *" $n "* ]] && continue
            if ip link show dev "$n" >/dev/null 2>&1; then
                if ip link delete dev "$n" >>"$error_log" 2>&1; then
                    say "Revert: the interface $n is removed."
                else
                    say "Revert failed: the interface $n could not be removed."
                    rc=1
                fi
            fi
        done < "$statedir/names.new"
    fi
    rm -f "$statefile"
    if [[ $rc -eq 0 ]]; then
        clearBackup
        say "Reverted: the change was not confirmed, and the server is back as it was."
    fi
    return $rc
}
# The timer's call. It reads nothing from the data file.
if [[ $mode == revert ]]; then
    revertChange
    exit $?
fi

# ---- the data file, parsed ----------------------------------------------------
[[ -f $datafile && -r $datafile ]] || applyFail "$datafile is missing or cannot be read"
reOp='^op (apply|confirm|recover)$'
reTimeout='^timeout ([1-9][0-9]{1,2})$'
reVlan="^vlan (add|keep|remove) ${reIface} ${reVid} ${reCidr}\$"
reBlank='^[[:space:]]*$'
op=""
timeout=""
declare -a V_VERB=() V_PARENT=() V_VID=() V_CIDR=()
declare -A seen=()
n=0
count=0
ipInt() {
    local a b c d
    IFS=. read -r a b c d <<< "$1"
    echo $(( (a << 24) | (b << 16) | (c << 8) | d ))
}
while IFS= read -r line || [[ -n $line ]]; do
    n=$((n + 1))
    [[ $line == '#'* || $line =~ $reBlank ]] && continue
    if [[ $line =~ $reOp ]]; then
        [[ -z $op ]] || applyFail "$datafile line $n repeats op"
        op="${BASH_REMATCH[1]}"
    elif [[ $line =~ $reTimeout ]]; then
        [[ -z $timeout ]] || applyFail "$datafile line $n repeats timeout"
        timeout="${BASH_REMATCH[1]}"
        [[ $timeout -ge 60 && $timeout -le 600 ]] || applyFail "$datafile line $n: the timeout is not 60 to 600"
    elif [[ $line =~ $reVlan ]]; then
        verb="${BASH_REMATCH[1]}"
        parent="${BASH_REMATCH[2]}"
        vid="${BASH_REMATCH[3]}"
        addr="${BASH_REMATCH[4]}"
        pfx="${BASH_REMATCH[$(( ${#BASH_REMATCH[@]} - 1 ))]}"
        count=$((count + 1))
        [[ $count -le 64 ]] || applyFail "$datafile has more than 64 VLANs"
        [[ $vid -le 4094 ]] || applyFail "$datafile line $n: the VLAN id is over 4094"
        [[ $pfx -ge 8 && $pfx -le 30 ]] || applyFail "$datafile line $n: the prefix is not 8 to 30"
        # The address must be a host address: neither the network nor the
        # broadcast address of its subnet.
        m=$(( (0xFFFFFFFF << (32 - pfx)) & 0xFFFFFFFF ))
        a=$(ipInt "$addr")
        [[ $(( a & m )) -ne $a && $(( a | (~m & 0xFFFFFFFF) )) -ne $a ]] || applyFail "$datafile line $n: the address is a network or broadcast address"
        [[ -z ${seen["$parent.$vid"]:-} ]] || applyFail "$datafile line $n repeats ${parent}.${vid}"
        seen["$parent.$vid"]=1
        V_VERB+=("$verb")
        V_PARENT+=("$parent")
        V_VID+=("$vid")
        V_CIDR+=("${addr}/${pfx}")
    else
        applyFail "$datafile line $n is not valid; nothing was changed"
    fi
done < "$datafile"
[[ -n $op ]] || applyFail "$datafile has no op line"

# ---- helpers -----------------------------------------------------------------
# Prints the first line of the state file when it has the shape this script
# writes, nothing otherwise.
readState() {
    local s=""
    [[ -f $statefile && -r $statefile ]] && IFS= read -r s < "$statefile"
    if [[ $s == "netplan timer" || $s =~ $reCheckpoint ]]; then
        echo "$s"
    fi
}
# busctl --system call <service> <object path> <interface> <method> <sig> <args>
# NetworkManager's Checkpoint methods all belong to the manager object. The
# checkpoint is an ARGUMENT of CheckpointRollback and CheckpointDestroy, never
# the object the call goes to.
busctlNM() {
    busctl --system call org.freedesktop.NetworkManager /org/freedesktop/NetworkManager \
        org.freedesktop.NetworkManager "$1" "${@:2}"
}
# When NetworkManager made a checkpoint (its Created property), printed as
# busctl answers it ("x <number>").
nmCreated() {
    busctl --system get-property org.freedesktop.NetworkManager "$1" \
        org.freedesktop.NetworkManager.Checkpoint Created 2>>"$error_log"
}
# Whether NetworkManager still holds FOG's checkpoint: 0 it does, 1 it does
# not, 2 NetworkManager did not answer. "Not answered" is never "not held": a
# recover that read it so would undo a change that is still in its window.
# NetworkManager numbers checkpoints from 1 again after a restart, and other
# tools (Cockpit) make their own, so the path alone can name a stranger's
# checkpoint: the Created time recorded at the apply must match too.
nmHolds() {
    local cps created
    cps=$(busctl --system get-property org.freedesktop.NetworkManager /org/freedesktop/NetworkManager \
        org.freedesktop.NetworkManager Checkpoints 2>>"$error_log") || return 2
    grep -qF "\"$1\"" <<<"$cps" || return 1
    created=$(nmCreated "$1") || return 2
    [[ -f $statedir/nm.created && $created == "$(< "$statedir/nm.created")" ]] || return 1
    return 0
}
# The nmcli call that makes FOG's connection for one VLAN, and brings it up.
nmAdd() {
    local name="fog-vlan-$1.$2"
    nmcli connection add type vlan con-name "$name" ifname "$1.$2" dev "$1" id "$2" \
        ipv4.method manual ipv4.addresses "$3" ipv4.never-default yes \
        ipv6.method disabled >>"$error_log" 2>&1 \
        && nmcli connection up id "$name" >>"$error_log" 2>&1
}

# ---- recover -----------------------------------------------------------------
# A change whose rollback did not survive: the box rebooted (or the platform
# restarted) before the deadline, so no timer will undo it. Left alone, the
# change stays for good with no confirmation, and FOG can neither remove it
# (it never owned it) nor add it again (it exists). Undo it here.
#   netplan          a backup with neither rollback unit active
#   NetworkManager   a state file naming a checkpoint NetworkManager no
#                    longer holds; nm.change says what the change was
# Runs before an apply, on a confirm that finds no timer, and from the
# daemon's first pass ("op recover"). Returns 0 when there was nothing to do
# or the undo worked.
recoverInterrupted() {
    local state line verb parent vid cidr name held
    local reChange="^(add|remove) ${reIface} ${reVid} ${reCidr}\$"
    if [[ -f $statedir/yaml.orig || -f $statedir/yaml.absent ]] \
        && ! systemctl is-active --quiet "$unit.timer" \
        && ! systemctl is-active --quiet "$unit.service"; then
        say "Recover: a change was left with no rollback timer (a restart before the deadline); undoing it."
        revertChange
        return $?
    fi
    state=$(readState)
    if [[ $state =~ $reCheckpoint ]]; then
        nmHolds "${BASH_REMATCH[1]}"
        held=$?
        # Held: the change is still in its window, and NetworkManager owns it.
        [[ $held -eq 0 ]] && return 0
        [[ $held -eq 2 ]] && { say "Recover failed: NetworkManager did not answer, so nothing was undone."; return 1; }
        line=""
        [[ -f $statedir/nm.change ]] && IFS= read -r line < "$statedir/nm.change"
        if [[ $line =~ $reChange ]]; then
            verb="${BASH_REMATCH[1]}"
            parent="${BASH_REMATCH[2]}"
            vid="${BASH_REMATCH[3]}"
            # The prefix is the last group, as in the data-file parse.
            cidr="${BASH_REMATCH[4]}/${BASH_REMATCH[$(( ${#BASH_REMATCH[@]} - 1 ))]}"
            name="fog-vlan-$parent.$vid"
            # NetworkManager's own rollback leaves the prior state, so each
            # undo is "make it so", and a no-op when it already is.
            if [[ $verb == add ]] && nmHasConn "$name"; then
                say "Recover: the unconfirmed connection $name is still there; deleting it."
                nmcli connection delete id "$name" >>"$error_log" 2>&1 \
                    || { say "Recover failed: $name could not be deleted."; return 1; }
            elif [[ $verb == remove ]] && ! nmHasConn "$name"; then
                say "Recover: the unconfirmed removal of $name stuck; adding it back."
                nmAdd "$parent" "$vid" "$cidr" \
                    || { say "Recover failed: $name could not be added back."; return 1; }
            fi
        fi
        clearNMState
    fi
    return 0
}

# ---- confirm -----------------------------------------------------------------
doConfirm() {
    local state kind ref held
    state=$(readState)
    [[ -n $state ]] || applyFail "no change is awaiting confirmation"
    kind="${state%% *}"
    ref="${state#* }"
    if [[ $kind == netplan ]]; then
        # A revert that is running now has the server's network in its hands.
        systemctl is-active --quiet "$unit.service" && applyFail "the server is undoing the change now"
        if ! systemctl is-active --quiet "$unit.timer"; then
            # No timer and no revert running: the timer did not survive a
            # restart. The change is undone now, not kept unconfirmed.
            recoverInterrupted \
                || applyFail "the rollback timer is not running (the server restarted?), and the change could NOT be undone. Check this server's network."
            applyFail "the rollback timer is not running (the server restarted?), so the change was undone; apply it again"
        fi
        systemctl stop "$unit.timer" >>"$error_log" 2>&1 \
            || applyFail "the rollback timer could not be stopped, so the server may undo the change"
        # The timer can fire between the check above and the stop. Its revert
        # is then running, and owns the backup: never stop it half way, and
        # never claim the change was kept.
        systemctl is-active --quiet "$unit.service" \
            && applyFail "the server started undoing the change before the confirmation arrived"
        # A revert that ran AND finished in that gap is not active any more,
        # but it took the state and the backup with it.
        [[ -f $statefile && ( -f $statedir/yaml.orig || -f $statedir/yaml.absent ) ]] \
            || applyFail "the server undid the change before the confirmation arrived"
        clearBackup
    else
        # The path alone may name another checkpoint (see nmHolds()): never
        # destroy one that is not FOG's.
        nmHolds "$ref"
        held=$?
        [[ $held -eq 2 ]] && applyFail "NetworkManager did not answer; nothing was confirmed"
        if [[ $held -ne 0 ]] || ! busctlNM CheckpointDestroy o "$ref" >>"$error_log" 2>&1; then
            # Gone: NetworkManager rolled it back at the deadline, or lost it
            # in a restart, which rolls nothing back. Make sure it is undone.
            recoverInterrupted \
                || applyFail "the NetworkManager checkpoint is gone, and the change could NOT be undone. Check this server's network."
            applyFail "the NetworkManager checkpoint is gone, so the change was undone; apply it again"
        fi
        clearNMState
    fi
    say "Confirmed: the change is kept."
    exit 0
}

# ---- apply: netplan ------------------------------------------------------------
writeNetplan() {
    local tmp="$yaml.tmp" i any=0
    {
        echo "# Written by FOG (lib/common/apply-vlan.sh) from Network -> VLANs. Do not edit."
        echo "network:"
        echo "  version: 2"
        for i in "${!V_VERB[@]}"; do
            [[ ${V_VERB[$i]} == remove ]] && continue
            if [[ $any -eq 0 ]]; then
                echo "  vlans:"
                any=1
            fi
            echo "    ${V_PARENT[$i]}.${V_VID[$i]}:"
            echo "      id: ${V_VID[$i]}"
            echo "      link: ${V_PARENT[$i]}"
            echo "      addresses: [${V_CIDR[$i]}]"
            echo "      dhcp4: false"
            echo "      dhcp6: false"
            echo "      accept-ra: false"
        done
    } > "$tmp" 2>/dev/null || return 1
    chmod 600 "$tmp" && mv -f "$tmp" "$yaml"
}
applyNetplan() {
    local i n out
    # The timer runs this script by its own path. A relative path would not
    # find it again.
    [[ $self == /* ]] || applyFail "this script was not started by an absolute path; nothing was changed"
    if systemctl is-active --quiet "$unit.timer" || systemctl is-active --quiet "$unit.service"; then
        applyFail "another change is awaiting confirmation; nothing was changed"
    fi
    # A backup left by a change whose timer did not survive a restart is that
    # change, still unconfirmed: undo it before the new one backs up a file
    # that already holds it.
    recoverInterrupted || applyFail "an earlier unconfirmed change could not be undone; nothing was changed"
    rm -f "$statefile"
    mkdir -p "$statedir" && chmod 700 "$statedir" || applyFail "cannot make $statedir; nothing was changed"
    if [[ -f $yaml ]]; then
        cp -p "$yaml" "$statedir/yaml.orig" && chmod 600 "$statedir/yaml.orig" \
            || { clearBackup; applyFail "cannot back up $yaml; nothing was changed"; }
    else
        : > "$statedir/yaml.absent"
    fi
    writeNetplan || { restoreNetplan; clearBackup; applyFail "cannot write $yaml; nothing was changed"; }
    yamlNames "$yaml" > "$statedir/names.new"
    say "netplan: $yaml written"
    if ! out=$(runNetplan generate 2>&1); then
        restoreNetplan
        clearBackup
        applyFail "netplan did not accept the file, and the previous file is back. Output: $(tail -n 5 <<<"$out" | tr '\n' ' ')"
    fi
    if ! out=$(runNetplan apply 2>&1); then
        revertChange
        applyFail "netplan apply failed, and the previous file is back. Output: $(tail -n 5 <<<"$out" | tr '\n' ' ')"
    fi
    # "netplan apply" never deletes an interface. A removal does it here, to
    # FOG's own name only.
    for i in "${!V_VERB[@]}"; do
        [[ ${V_VERB[$i]} == remove ]] || continue
        n="${V_PARENT[$i]}.${V_VID[$i]}"
        if ip link show dev "$n" >/dev/null 2>&1 && ! ip link delete dev "$n" >>"$error_log" 2>&1; then
            revertChange
            applyFail "the interface $n could not be removed, and the change was undone"
        fi
    done
    if ! out=$(systemd-run --unit="$unit" --on-active="${timeout}s" --timer-property=AccuracySec=1s \
        /bin/bash "$self" revert 2>&1); then
        say "systemd-run: $(tail -n 3 <<<"$out" | tr '\n' ' ')"
        revertChange
        applyFail "the rollback timer could not be armed, and the change was undone"
    fi
    echo "netplan timer" > "$statefile"
    say "Applied: the server undoes this in $timeout seconds unless it is confirmed."
    exit 0
}

# ---- apply: NetworkManager ---------------------------------------------------------
applyNM() {
    local out cp i name created rc=0
    local state
    state=$(readState)
    # A state file that names a checkpoint NetworkManager still holds is a
    # change awaiting confirmation. One it no longer holds was rolled back,
    # or lost in a restart: recoverInterrupted() makes sure it is undone.
    # NetworkManager not answering (2) falls through: recoverInterrupted()
    # then refuses, so the apply stops with nothing changed.
    if [[ $state =~ $reCheckpoint ]] && nmHolds "${BASH_REMATCH[1]}"; then
        applyFail "another change is awaiting confirmation; nothing was changed"
    fi
    recoverInterrupted || applyFail "an earlier unconfirmed change could not be undone; nothing was changed"
    rm -f "$statefile"
    mkdir -p "$statedir" && chmod 700 "$statedir" || applyFail "cannot make $statedir; nothing was changed"
    # The change, kept beside the checkpoint: a restart drops the checkpoint
    # and rolls nothing back, and recoverInterrupted() needs to know what to undo.
    # The parse allows one add or remove a file, so the first row that is not
    # a keep is the whole change.
    for i in "${!V_VERB[@]}"; do
        [[ ${V_VERB[$i]} == keep ]] && continue
        echo "${V_VERB[$i]} ${V_PARENT[$i]} ${V_VID[$i]} ${V_CIDR[$i]}" > "$statedir/nm.change" \
            || applyFail "cannot write $statedir/nm.change; nothing was changed"
        break
    done
    # No devices named is all of them. Flag 2 deletes a connection made after
    # the checkpoint on rollback; flag 4 disconnects a device made after it.
    out=$(busctlNM CheckpointCreate aouu 0 "$timeout" 6 2>>"$error_log") \
        || applyFail "NetworkManager refused a checkpoint; nothing was changed"
    [[ $out =~ $reCp ]] || applyFail "NetworkManager answered a checkpoint that was not understood; nothing was changed"
    cp="${BASH_REMATCH[1]}"
    # Its Created time names THIS checkpoint, where the path may be reused.
    created=$(nmCreated "$cp") || {
        busctlNM CheckpointDestroy o "$cp" >>"$error_log" 2>&1
        applyFail "NetworkManager did not say when it made the checkpoint; nothing was changed"
    }
    # Checked like nm.change: without it, nmHolds() calls the change "not
    # held", and a recover would undo it inside its window.
    echo "$created" > "$statedir/nm.created" || {
        busctlNM CheckpointDestroy o "$cp" >>"$error_log" 2>&1
        applyFail "cannot write $statedir/nm.created; nothing was changed"
    }
    echo "nm $cp" > "$statefile"
    for i in "${!V_VERB[@]}"; do
        name="fog-vlan-${V_PARENT[$i]}.${V_VID[$i]}"
        case "${V_VERB[$i]}" in
            add)
                nmAdd "${V_PARENT[$i]}" "${V_VID[$i]}" "${V_CIDR[$i]}" || rc=1
                ;;
            remove)
                nmcli connection delete id "$name" >>"$error_log" 2>&1 || rc=1
                ;;
        esac
        [[ $rc -eq 0 ]] || break
    done
    if [[ $rc -ne 0 ]]; then
        # The checkpoint is an argument of the call. The call goes to the
        # manager object.
        if busctlNM CheckpointRollback o "$cp" >>"$error_log" 2>&1; then
            clearNMState
            applyFail "nmcli failed, and the checkpoint was rolled back. Last lines: $(tail -n 3 "$error_log" | tr '\n' ' ')"
        fi
        applyFail "nmcli failed, and the checkpoint could NOT be rolled back. NetworkManager rolls it back by itself in $timeout seconds. Check this server's network. Last lines: $(tail -n 3 "$error_log" | tr '\n' ' ')"
    fi
    say "Applied: NetworkManager rolls back in $timeout seconds unless the change is confirmed."
    exit 0
}

# ---- run ---------------------------------------------------------------------------
if [[ $op == confirm ]]; then
    doConfirm
fi
if [[ $op == recover ]]; then
    # The daemon's first pass after it starts: a reboot before the deadline
    # leaves an unconfirmed change with no timer to undo it.
    recoverInterrupted || applyFail "an unconfirmed change left by a restart could not be undone. Check this server's network."
    say "Recover: nothing is left unconfirmed."
    exit 0
fi
[[ -n $timeout ]] || applyFail "$datafile has no timeout line"
changes=0
for verb in "${V_VERB[@]}"; do
    [[ $verb == keep ]] || changes=$((changes + 1))
done
[[ $changes -eq 1 ]] || applyFail "$datafile must name exactly one VLAN to add or remove"

if command -v netplan >/dev/null 2>&1 && command -v systemd-run >/dev/null 2>&1 \
    && command -v systemctl >/dev/null 2>&1 && [[ -d $netplandir ]]; then
    applyNetplan
elif command -v nmcli >/dev/null 2>&1 && nmcli -t general status >/dev/null 2>&1; then
    applyNM
fi
unsupported "this server uses neither netplan (with systemd) nor NetworkManager. Nothing was changed."
