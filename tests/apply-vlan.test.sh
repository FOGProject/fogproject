#!/bin/bash
#
# lib/common/apply-vlan.sh: the root script that FOGNetworkServices runs to make
# or remove a VLAN interface with the platform's own rollback timer.
#
#   tests/apply-vlan.test.sh
#
# #2313 phase 2. The script parses $fogprogramdir/.fogvlans as data and talks to
# netplan, systemd or NetworkManager. Nothing here is the real thing: the test
# puts STUB programs first on a PATH that holds nothing else but the coreutils
# the script needs, so a host that really has netplan cannot change the result.
# The stubs model the real argv and exit codes:
#
#   systemd-run   prints "Running timer as unit: ..." to stderr and exits 0; it
#                 exits 1 when the timer unit is already there
#   systemctl     "is-active --quiet <unit>" exits 0 when active and 3 when not
#   netplan       "apply" makes the interfaces the file names and NEVER removes
#                 one, as the real one does; "generate" fails only when the
#                 test sets STUB_NETPLAN_FAIL=generate (it reads no file)
#   ip            "link show dev X" exits 1 for an interface that is not there
#   busctl        "call <service> <path> <iface> <method> <sig> <args>" answers
#                 only for the manager object; any other path is an error
#
# What is pinned:
#
#   A  a system with neither stack: exit status 3, nothing written
#   B  netplan, apply: the backup in the root-only state dir, the 0600 file,
#      generate before apply, the transient timer with the exact argv
#   C  netplan, confirm: the timer is stopped, the file stays, the backup goes
#   D  netplan, no confirm: the timer's own call (revert) puts the old file and
#      the old interfaces back; revert with nothing awaiting touches nothing
#   E  netplan refuses the file, fails to apply it, or the timer cannot be
#      armed: the previous file is back at once
#   F  netplan, remove: the interface is deleted, and revert brings it back
#   G  one change at a time
#   H  NetworkManager, apply: the checkpoint with the timeout, the connection
#      FOG names, no gateway and no DNS; confirm destroys the checkpoint
#   I  NetworkManager, no confirm: the checkpoint is gone, a late confirm is
#      refused, and a stale state file does not block the next change
#   J  NetworkManager, remove: only the connection FOG names is deleted
#   K  NetworkManager, nmcli fails: the checkpoint is rolled back, with the
#      call aimed at the manager object; a rollback that fails is reported
#   L  a data file that is not exactly the contract: refused, nothing run
#   M  the source: one argument read, the data file parsed and never sourced
#
# STUB_* variables steer the stubs. To prove a check, point FOG_APPLY at a copy
# of the script with the defect put back and watch that check fail.
#
# No network, no root, nothing outside the temporary tree.
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
APPLY="${FOG_APPLY:-$REPO/lib/common/apply-vlan.sh}"
[[ -f $APPLY ]] || { echo "ERROR: $APPLY not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

WORK=$(mktemp -d) || exit 1
trap 'rm -rf "$WORK"' EXIT
FOG="$WORK/fog"
NP="$WORK/netplan"
LOG="$WORK/stub.log"
TOOLS="$WORK/tools"
mkdir -p "$TOOLS"
# The coreutils the script needs, and nothing else: no netplan, no nmcli, no
# busctl from the host.
for tool in cp chmod mv rm mkdir sleep stat date tr grep tail cat head sed dirname; do
    p=$(command -v "$tool") && ln -sf "$p" "$TOOLS/$tool"
done

# The stubs. Each logs its arguments to $STUB_LOG.
mkstubs() {
    local dir="$1"
    mkdir -p "$dir"
    cat > "$dir/netplan" <<'EOF'
#!/bin/bash
echo "netplan $*" >> "$STUB_LOG"
# The umask netplan ran with: under the script's 077 the files it generates
# are unreadable to systemd-networkd, and the server loses its addresses.
echo "$1 $(umask)" >> "$STUB_DIR/netplan-umask"
case $1 in
    generate)
        if [[ $STUB_NETPLAN_FAIL == generate ]]; then
            echo "Error in network definition: bad"
            exit 1
        fi
        ;;
    apply)
        # The first apply fails when asked to; the revert's apply works.
        if [[ $STUB_NETPLAN_FAIL == apply && ! -f $STUB_DIR/apply-failed ]]; then
            : > "$STUB_DIR/apply-failed"
            echo "Error: cannot apply"
            exit 1
        fi
        # netplan apply makes every interface the file names. It never
        # removes one.
        mkdir -p "$STUB_DIR/links"
        if [[ -f $STUB_YAML ]]; then
            while IFS= read -r l; do
                [[ $l =~ ^\ \ \ \ ([A-Za-z0-9_-]+\.[0-9]+):$ ]] && : > "$STUB_DIR/links/${BASH_REMATCH[1]}"
            done < "$STUB_YAML"
        fi
        ;;
esac
exit 0
EOF
    cat > "$dir/systemd-run" <<'EOF'
#!/bin/bash
echo "systemd-run $*" >> "$STUB_LOG"
if [[ -f $STUB_DIR/timer-active ]]; then
    echo "Failed to start transient timer unit: Unit fog-vlan-rollback.timer was already loaded or has a fragment file." >&2
    exit 1
fi
if [[ -n $STUB_SYSTEMD_RUN_FAIL ]]; then
    echo "Failed to connect to bus: No such file or directory" >&2
    exit 1
fi
unit=""
while [[ $1 == --* ]]; do
    [[ $1 == --unit=* ]] && unit="${1#--unit=}"
    shift
done
# What is left is the command the timer runs, one word a line.
printf '%s\n' "$@" > "$STUB_DIR/timer-cmd"
: > "$STUB_DIR/timer-active"
echo "Running timer as unit: $unit.timer" >&2
echo "Will run service as unit: $unit.service" >&2
exit 0
EOF
    cat > "$dir/systemctl" <<'EOF'
#!/bin/bash
echo "systemctl $*" >> "$STUB_LOG"
case "$*" in
    "is-active --quiet fog-vlan-rollback.timer") [[ -f $STUB_DIR/timer-active ]] && exit 0; exit 3 ;;
    "is-active --quiet fog-vlan-rollback.service") [[ -f $STUB_DIR/svc-active ]] && exit 0; exit 3 ;;
    # STUB_TIMER_FIRES: the timer elapses just as it is stopped, so its
    # revert is running when the stop returns.
    # STUB_TIMER_FINISHES: the revert runs to the end during the stop; it
    # names the files the revert removes (space-separated, test paths only).
    "stop fog-vlan-rollback.timer") rm -f "$STUB_DIR/timer-active"; [[ -n $STUB_TIMER_FIRES ]] && : > "$STUB_DIR/svc-active"; [[ -n $STUB_TIMER_FINISHES ]] && rm -f $STUB_TIMER_FINISHES; exit 0 ;;
    "stop fog-vlan-rollback.service") rm -f "$STUB_DIR/svc-active"; exit 0 ;;
esac
echo "Unknown stub call" >&2
exit 1
EOF
    cat > "$dir/ip" <<'EOF'
#!/bin/bash
echo "ip $*" >> "$STUB_LOG"
case "$1 $2 $3" in
    "link show dev")
        [[ -f $STUB_DIR/links/$4 ]] && { echo "5: $4: <BROADCAST,MULTICAST,UP> mtu 1500"; exit 0; }
        echo "Device \"$4\" does not exist." >&2
        exit 1
        ;;
    "link delete dev")
        [[ -n $STUB_IP_DELETE_FAIL ]] && { echo "RTNETLINK answers: Operation not permitted" >&2; exit 2; }
        [[ -f $STUB_DIR/links/$4 ]] || { echo "Cannot find device \"$4\"" >&2; exit 1; }
        rm -f "$STUB_DIR/links/$4"
        exit 0
        ;;
esac
exit 1
EOF
    cat > "$dir/nmcli" <<'EOF'
#!/bin/bash
echo "nmcli $*" >> "$STUB_LOG"
if [[ $1 == -t && $2 == general && $3 == status ]]; then
    [[ -n $STUB_NM_DOWN ]] && { echo "Error: NetworkManager is not running." >&2; exit 8; }
    echo "connected:full:enabled"
    exit 0
fi
mkdir -p "$STUB_DIR/nm-conns"
if [[ $1 == connection && $2 == add ]]; then
    [[ $STUB_NMCLI_FAIL == add ]] && { echo "Error: add failed" >&2; exit 1; }
    name=""
    for ((i = 1; i <= $#; i++)); do [[ ${!i} == con-name ]] && { j=$((i + 1)); name="${!j}"; }; done
    : > "$STUB_DIR/nm-conns/$name"
    exit 0
fi
if [[ $1 == connection && $2 == up ]]; then exit 0; fi
# nmcli -t -f NAME connection show: one connection name a line.
if [[ $1 == -t && $2 == -f && $3 == NAME && $4 == connection && $5 == show ]]; then
    for f in "$STUB_DIR"/nm-conns/*; do [[ -e $f ]] && echo "${f##*/}"; done
    exit 0
fi
if [[ $1 == connection && $2 == delete ]]; then
    [[ -f $STUB_DIR/nm-conns/$4 ]] || { echo "Error: unknown connection" >&2; exit 10; }
    rm -f "$STUB_DIR/nm-conns/$4"
    exit 0
fi
exit 0
EOF
    cat > "$dir/busctl" <<'EOF'
#!/bin/bash
echo "busctl $*" >> "$STUB_LOG"
# busctl --system call <service> <path> <iface> <method> <sig> <args...>
# busctl --system get-property <service> <path> <iface> <property>
if [[ $2 == get-property ]]; then
    [[ -n $STUB_BUS_DOWN ]] && { echo "Failed to get property: Could not activate remote peer." >&2; exit 1; }
    if [[ $4 == /org/freedesktop/NetworkManager && $5 == org.freedesktop.NetworkManager && $6 == Checkpoints ]]; then
        if [[ -f $STUB_DIR/cp-alive ]]; then echo 'ao 1 "/org/freedesktop/NetworkManager/Checkpoint/7"'; else echo 'ao 0'; fi
        exit 0
    fi
    # A checkpoint's Created time. cp-alive holds it: a restart that makes a
    # new checkpoint with the same path gives it a different time.
    if [[ $4 == /org/freedesktop/NetworkManager/Checkpoint/7 && $5 == org.freedesktop.NetworkManager.Checkpoint && $6 == Created && -f $STUB_DIR/cp-alive ]]; then
        echo "x $(< "$STUB_DIR/cp-alive")"
        exit 0
    fi
    echo "Unknown object or property." >&2
    exit 1
fi
# Every Checkpoint method belongs to the manager object. A checkpoint path is
# an object that answers no such method.
if [[ $3 != org.freedesktop.NetworkManager || $4 != /org/freedesktop/NetworkManager || $5 != org.freedesktop.NetworkManager ]]; then
    echo "Unknown object '$4'." >&2
    exit 1
fi
case $6 in
    CheckpointCreate)
        [[ -n $STUB_CP_REFUSE ]] && { echo "Failed to call method" >&2; exit 1; }
        echo 4242 > "$STUB_DIR/cp-alive"
        echo 'o "/org/freedesktop/NetworkManager/Checkpoint/7"'
        ;;
    CheckpointDestroy)
        [[ $8 == /org/freedesktop/NetworkManager/Checkpoint/7 && -f $STUB_DIR/cp-alive ]] || { echo "No such checkpoint" >&2; exit 1; }
        rm -f "$STUB_DIR/cp-alive"
        ;;
    CheckpointRollback)
        [[ -n $STUB_CP_ROLLBACK_FAIL ]] && { echo "Rollback failed" >&2; exit 1; }
        [[ $8 == /org/freedesktop/NetworkManager/Checkpoint/7 ]] || { echo "No such checkpoint" >&2; exit 1; }
        rm -f "$STUB_DIR/cp-alive"
        ;;
esac
exit 0
EOF
    chmod 755 "$dir/netplan" "$dir/systemd-run" "$dir/systemctl" "$dir/ip" "$dir/nmcli" "$dir/busctl"
}
mkstubs "$WORK/bin/all"
mkdir -p "$WORK/bin/none"
mkdir -p "$WORK/bin/nm"
cp "$WORK/bin/all/nmcli" "$WORK/bin/all/busctl" "$WORK/bin/nm/"
mkdir -p "$WORK/bin/np"
cp "$WORK/bin/all/netplan" "$WORK/bin/all/systemd-run" "$WORK/bin/all/systemctl" "$WORK/bin/all/ip" "$WORK/bin/np/"
mkdir -p "$WORK/bin/nosystemd"
cp "$WORK/bin/all/netplan" "$WORK/bin/nosystemd/"

# A fresh install tree and a netplan directory. $1 is the prior netplan file
# text, "none" for no file.
makeTree() {
    rm -rf "$FOG" "$NP" "$WORK/nm-conns" "$WORK/cp-alive" "$WORK/links" "$WORK/timer-active" \
        "$WORK/svc-active" "$WORK/timer-cmd" "$WORK/apply-failed"
    mkdir -p "$FOG" "$NP" "$WORK/links"
    : > "$LOG"
    if [[ $1 != none ]]; then
        printf '%s\n' "$1" > "$NP/90-fog-vlans.yaml"
        printf '%s\n' "$1" > "$WORK/prior.yaml"
    else
        rm -f "$WORK/prior.yaml"
    fi
}
# A netplan file as FOG writes it, for the VLANs named (each "parent.vid:cidr").
fogyaml() {
    local v
    printf '%s\n' '# Written by FOG (lib/common/apply-vlan.sh) from Network -> VLANs. Do not edit.' 'network:' '  version: 2' '  vlans:'
    for v in "$@"; do
        printf '    %s:\n      id: %s\n      link: %s\n      addresses: [%s]\n      dhcp4: false\n      dhcp6: false\n      accept-ra: false\n' \
            "${v%%:*}" "${v%%:*}" "${v%%:*}" "${v#*:}"
    done
}
# The data file: the lines, one per argument.
writeData() {
    : > "$FOG/.fogvlans"
    local l
    for l in "$@"; do printf '%s\n' "$l" >> "$FOG/.fogvlans"; done
}
# The environment the script runs in: clean, the stubs on PATH.
CURBIN=""
stubenv() {
    ENVV=(PATH="$CURBIN:$TOOLS" HOME="$WORK" fogprogramdir="$FOG" fogvlan_netplan_dir="$NP"
        STUB_LOG="$LOG" STUB_DIR="$WORK" STUB_YAML="$NP/90-fog-vlans.yaml"
        STUB_NETPLAN_FAIL="$STUB_NETPLAN_FAIL" STUB_NM_DOWN="$STUB_NM_DOWN"
        STUB_NMCLI_FAIL="$STUB_NMCLI_FAIL" STUB_CP_REFUSE="$STUB_CP_REFUSE"
        STUB_CP_ROLLBACK_FAIL="$STUB_CP_ROLLBACK_FAIL" STUB_SYSTEMD_RUN_FAIL="$STUB_SYSTEMD_RUN_FAIL"
        STUB_IP_DELETE_FAIL="$STUB_IP_DELETE_FAIL" STUB_TIMER_FIRES="$STUB_TIMER_FIRES" STUB_BUS_DOWN="$STUB_BUS_DOWN" STUB_TIMER_FINISHES="$STUB_TIMER_FINISHES")
}
# Runs the script as the daemon does. $1 is the stub directory; the rest are
# arguments (the script ignores all but "revert").
runVlan() {
    CURBIN="$1"
    shift
    stubenv
    OUT=$(cd / && timeout 30 env -i "${ENVV[@]}" /bin/bash "$APPLY" "$@" 2>&1)
    RC=$?
}
# What the platform's timer does when it elapses: the timer is no longer
# active, and its service runs the command systemd-run was given.
fireTimer() {
    local cmd=()
    mapfile -t cmd < "$WORK/timer-cmd"
    rm -f "$WORK/timer-active"
    stubenv
    OUT=$(cd / && timeout 30 env -i "${ENVV[@]}" "${cmd[@]}" 2>&1)
    RC=$?
}
mode() { stat -c %a "$1" 2>/dev/null; }
calls() { grep -c "$1" "$LOG"; }
lineno() { grep -n -- "$1" "$LOG" | head -1 | cut -d: -f1; }

HEAD='# FOG VLAN interfaces. Written by FOGNetworkServices. Do not edit.'
ADD30='vlan add enp0s8 30 172.30.0.2/24'
KEEP40='vlan keep enp0s8 40 172.40.0.2/24'
PRIOR="network: {version: 2, ethernets: {enp0s8: {dhcp4: true}}}"

echo "== A. neither netplan nor NetworkManager =="
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/none"
is "$RC" "3" "exit status 3"
grep -q 'not supported on this system' <<<"$OUT" && ok "it says the system is not supported" || bad "no 'not supported' line: $OUT"
[[ ! -e $NP/90-fog-vlans.yaml && ! -e $FOG/.fogvlans.state && ! -e $FOG/.fogvlans.d ]] && ok "nothing is written" || bad "something was written"
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
STUB_NM_DOWN=1 runVlan "$WORK/bin/nm"
is "$RC" "3" "NetworkManager installed but not running: exit status 3"
STUB_NM_DOWN=""
[[ $(calls 'busctl') -eq 0 ]] && ok "and no checkpoint was made" || bad "a checkpoint was made on a system that is not supported"
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
rmdir "$NP"
runVlan "$WORK/bin/np"
is "$RC" "3" "netplan installed with no /etc/netplan: exit status 3"
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/nosystemd"
is "$RC" "3" "netplan with no systemd-run: exit status 3, and no file is written"
[[ ! -e $NP/90-fog-vlans.yaml ]] || bad "a file was written with no timer to undo it"

echo "== B. netplan, apply =="
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$KEEP40" "$ADD30"
runVlan "$WORK/bin/np" --evil ';touch /tmp/x' 'two words'
is "$RC" "0" "the script returns 0"
grep -q '^Applied: the server undoes this in 60 seconds unless it is confirmed' <<<"$OUT" && ok "it says the change awaits a confirmation" || bad "no Applied line: $OUT"
is "$(mode "$NP/90-fog-vlans.yaml")" "600" "the file is mode 0600"
y=$(cat "$NP/90-fog-vlans.yaml")
grep -q '^    enp0s8.30:$' <<<"$y" && grep -q '^      id: 30$' <<<"$y" && grep -q '^      link: enp0s8$' <<<"$y" && grep -q '^      addresses: \[172.30.0.2/24\]$' <<<"$y" && ok "the new VLAN is in the file" || bad "the new VLAN is not in the file: $y"
grep -q '^    enp0s8.40:$' <<<"$y" && grep -q 'addresses: \[172.40.0.2/24\]' <<<"$y" && ok "the VLAN that is kept is in the file too" || bad "the kept VLAN is not in the file"
! grep -qE 'gateway|routes|nameservers|dhcp4: true|dhcp6: true' <<<"$y" && grep -q 'dhcp4: false' <<<"$y" && grep -q 'accept-ra: false' <<<"$y" && ok "no gateway, no route, no DNS, no DHCP, no router advertisement" || bad "the file sets a gateway, a route, DNS or DHCP: $y"
is "$(cat "$FOG/.fogvlans.d/yaml.orig")" "$PRIOR" "the old file is kept in the state directory"
is "$(mode "$FOG/.fogvlans.d/yaml.orig")" "600" "the backup is mode 0600"
is "$(mode "$FOG/.fogvlans.d")" "700" "the state directory is mode 0700"
[[ ! -e $NP/90-fog-vlans.yaml.bak ]] && ok "no backup sits in the netplan directory" || bad "a .bak is in the netplan directory"
is "$(sort <<<"$(cat "$FOG/.fogvlans.d/names.new")" | tr '\n' ' ')" "enp0s8.30 enp0s8.40 " "the names the change owns are recorded"
g=$(lineno '^netplan generate$')
a=$(lineno '^netplan apply$')
s=$(lineno '^systemd-run ')
[[ -n $g && -n $a && -n $s && $g -lt $a && $a -lt $s ]] && ok "netplan generate runs first, then apply, then the timer is armed" || bad "the order is wrong: $(cat "$LOG")"
grep -q "^systemd-run --unit=fog-vlan-rollback --on-active=60s --timer-property=AccuracySec=1s /bin/bash $APPLY revert\$" "$LOG" && ok "the timer is armed with the exact argv: this script, and revert" || bad "the timer argv is wrong: $(grep systemd-run "$LOG")"
! grep -q 'netplan try' "$LOG" && ok "netplan try is not used" || bad "netplan try ran"
is "$(cat "$FOG/.fogvlans.state")" "netplan timer" "the state file says a timer is armed"
is "$(mode "$FOG/.fogvlans.state")" "600" "the state file is mode 0600"
[[ -f $WORK/links/enp0s8.30 ]] && ok "netplan apply made the interface" || bad "the interface is not there"
ls "$NP" | grep -qv '^90-fog-vlans.yaml$' && bad "other files appeared in the netplan directory: $(ls "$NP")" || ok "only FOG's own file is in the netplan directory"
[[ ! -e $FOG/.fogvlans.in ]] && ok "no FIFO is made" || bad "a FIFO is there"

echo "== C. netplan, confirm =="
writeData "$HEAD" 'op confirm'
runVlan "$WORK/bin/np"
is "$RC" "0" "confirm: exit status 0"
grep -q '^Confirmed' <<<"$OUT" && ok "it says the change is kept" || bad "no Confirmed line: $OUT"
grep -q '^systemctl stop fog-vlan-rollback.timer$' "$LOG" && [[ ! -e $WORK/timer-active ]] && ok "the rollback timer is stopped" || bad "the timer was not stopped: $(cat "$LOG")"
grep -q 'enp0s8.30' "$NP/90-fog-vlans.yaml" && ok "the file stays" || bad "the file is gone after a confirm"
[[ ! -e $FOG/.fogvlans.state && ! -e $FOG/.fogvlans.d/yaml.orig && ! -e $FOG/.fogvlans.d/names.new ]] && ok "the state file and the backup are removed" || bad "the state or the backup is still there"
runVlan "$WORK/bin/np"
is "$RC" "1" "a second confirm has nothing to confirm"
grep -q 'no change is awaiting confirmation' <<<"$OUT" && ok "and says so" || bad "no 'no change is awaiting' line: $OUT"
# A state file with no timer behind it (a reboot cleared the transient unit).
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
rm -f "$WORK/timer-active"
writeData "$HEAD" 'op confirm'
runVlan "$WORK/bin/np"
is "$RC" "1" "a confirm with no timer running is refused"
grep -q 'rollback timer is not running' <<<"$OUT" && ok "and says so" || bad "no 'timer is not running' line: $OUT"
# A revert that is running now.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
: > "$WORK/svc-active"
writeData "$HEAD" 'op confirm'
runVlan "$WORK/bin/np"
is "$RC" "1" "a confirm while the revert runs is refused"
grep -q 'undoing the change now' <<<"$OUT" && [[ -e $WORK/timer-active ]] && ok "and the timer is left alone" || bad "wrong answer while the revert runs: $OUT"

echo "== D. netplan, no confirm: the timer's revert =="
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
is "$RC" "0" "apply: exit status 0"
is "$(cat "$WORK/timer-cmd" | tr '\n' ' ')" "/bin/bash $APPLY revert " "the timer's command is this script and revert, and nothing else"
fireTimer
is "$RC" "0" "the timer's revert: exit status 0"
grep -q '^Reverted' <<<"$OUT" && ok "it says the server is back as it was" || bad "no Reverted line: $OUT"
is "$(cat "$NP/90-fog-vlans.yaml")" "$PRIOR" "the old file is back"
[[ ! -e $WORK/links/enp0s8.30 ]] && grep -q '^ip link delete dev enp0s8.30$' "$LOG" && ok "the interface the change made is deleted" || bad "the interface is still there after the revert: $(cat "$LOG")"
is "$(calls '^netplan apply$')" "2" "netplan apply ran for the change and for the revert"
[[ ! -e $FOG/.fogvlans.state && ! -e $FOG/.fogvlans.d/yaml.orig && ! -e $FOG/.fogvlans.d/names.new ]] && ok "the state and the backup are cleared" || bad "state left after the revert"
writeData "$HEAD" 'op confirm'
runVlan "$WORK/bin/np"
is "$RC" "1" "a late confirm is refused"
grep -q 'no change is awaiting confirmation' <<<"$OUT" && ok "and says nothing awaits" || bad "wrong late-confirm answer: $OUT"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
is "$RC" "0" "and the next change is not blocked"
# No file before: no file after.
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
[[ -f $NP/90-fog-vlans.yaml && -f $FOG/.fogvlans.d/yaml.absent ]] || bad "no marker for the missing file"
fireTimer
[[ $RC -eq 0 && ! -e $NP/90-fog-vlans.yaml && ! -e $WORK/links/enp0s8.30 ]] && ok "with no file before, revert removes the file and the interface" || bad "revert with no prior file: rc=$RC out=$OUT"
# A revert with nothing awaiting must touch nothing.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np" revert
is "$RC" "0" "revert with nothing awaiting: exit status 0"
is "$(cat "$NP/90-fog-vlans.yaml")" "$PRIOR" "and the file is untouched"
[[ ! -s $LOG ]] && ok "and nothing ran" || bad "revert with nothing awaiting ran: $(cat "$LOG")"
# A name that is not FOG's is never deleted.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
printf '%s\n' 'eth0' 'bad;name.5' '../x.7' 'enp0s8.30' > "$FOG/.fogvlans.d/names.new"
: > "$WORK/links/eth0"
fireTimer
[[ -e $WORK/links/eth0 && $(calls '^ip link delete') -eq 1 ]] && ok "a name that is not <parent>.<vid> is never deleted" || bad "revert deleted something it should not: $(grep '^ip ' "$LOG")"
# A delete that fails is reported, and the backup stays.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
STUB_IP_DELETE_FAIL=1 fireTimer
is "$RC" "1" "a revert that cannot delete the interface exits 1"
grep -q 'could not be removed' <<<"$OUT" && [[ -f $FOG/.fogvlans.d/yaml.orig ]] && ok "and says so, and keeps the backup" || bad "wrong answer to a failed delete: $OUT"

echo "== E. netplan refuses the file, fails to apply, or the timer fails =="
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
STUB_NETPLAN_FAIL=generate runVlan "$WORK/bin/np"
is "$RC" "1" "generate fails: exit status 1"
grep -q 'previous file is back' <<<"$OUT" && grep -q 'Error in network definition' <<<"$OUT" && ok "it says so, with the end of netplan's output" || bad "no clear failure: $OUT"
is "$(cat "$NP/90-fog-vlans.yaml")" "$PRIOR" "the previous file is back at once"
[[ $(calls '^netplan apply$') -eq 0 && $(calls '^systemd-run') -eq 0 ]] && ok "netplan apply and the timer are never reached" || bad "apply or the timer ran after a failed generate"
[[ ! -e $FOG/.fogvlans.state && ! -e $FOG/.fogvlans.d/yaml.orig ]] && ok "no state, no backup" || bad "state left"
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
STUB_NETPLAN_FAIL=generate runVlan "$WORK/bin/np"
[[ $RC -eq 1 && ! -e $NP/90-fog-vlans.yaml ]] && ok "with no file before, no file after" || bad "a refused change left a file: rc=$RC"
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
STUB_NETPLAN_FAIL=apply runVlan "$WORK/bin/np"
is "$RC" "1" "apply fails: exit status 1"
grep -q 'netplan apply failed, and the previous file is back' <<<"$OUT" && ok "it says so" || bad "no clear failure: $OUT"
[[ "$(cat "$NP/90-fog-vlans.yaml")" == "$PRIOR" && $(calls '^systemd-run') -eq 0 && ! -e $FOG/.fogvlans.state ]] && ok "the old file is back, no timer is armed, no state is left" || bad "state after a failed apply: $(cat "$LOG")"
is "$(calls '^netplan apply$')" "2" "netplan apply ran again with the old file"
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
STUB_SYSTEMD_RUN_FAIL=1 runVlan "$WORK/bin/np"
is "$RC" "1" "the timer cannot be armed: exit status 1"
grep -q 'timer could not be armed, and the change was undone' <<<"$OUT" && ok "it says so" || bad "no clear failure: $OUT"
[[ "$(cat "$NP/90-fog-vlans.yaml")" == "$PRIOR" && ! -e $WORK/links/enp0s8.30 && ! -e $FOG/.fogvlans.state ]] && ok "the change is undone at once: the old file, no interface, no state" || bad "a change with no timer was left: $(cat "$LOG")"
STUB_NETPLAN_FAIL=""
STUB_SYSTEMD_RUN_FAIL=""

echo "== F. netplan, remove =="
makeTree "$(fogyaml enp0s8.30:172.30.0.2/24 enp0s8.40:172.40.0.2/24)"
: > "$WORK/links/enp0s8.30"
: > "$WORK/links/enp0s8.40"
cp "$NP/90-fog-vlans.yaml" "$WORK/prior-f.yaml"
writeData "$HEAD" 'op apply' 'timeout 60' "$KEEP40" 'vlan remove enp0s8 30 172.30.0.2/24'
runVlan "$WORK/bin/np"
y=$(cat "$NP/90-fog-vlans.yaml")
[[ $RC -eq 0 ]] && ! grep -q 'enp0s8.30' <<<"$y" && grep -q 'enp0s8.40' <<<"$y" && ok "the removed VLAN leaves the file and the kept one stays" || bad "remove: rc=$RC file=$y"
[[ ! -e $WORK/links/enp0s8.30 && -e $WORK/links/enp0s8.40 ]] && ok "the interface is deleted (netplan apply would not), and the other stays" || bad "links after a removal: $(ls "$WORK/links")"
fireTimer
is "$(cat "$NP/90-fog-vlans.yaml")" "$(cat "$WORK/prior-f.yaml")" "no confirm: the old file is back"
[[ -e $WORK/links/enp0s8.30 && -e $WORK/links/enp0s8.40 ]] && ok "and the removed VLAN is back, made by netplan apply from the old file" || bad "the VLAN is not back: $(ls "$WORK/links")"
[[ $(calls '^ip link delete') -eq 1 ]] && ok "revert deleted nothing: the one delete was the removal" || bad "revert deleted an interface it must not: $(grep '^ip link delete' "$LOG")"
makeTree "$(fogyaml enp0s8.30:172.30.0.2/24)"
: > "$WORK/links/enp0s8.30"
writeData "$HEAD" 'op apply' 'timeout 60' 'vlan remove enp0s8 30 172.30.0.2/24'
runVlan "$WORK/bin/np"
y=$(cat "$NP/90-fog-vlans.yaml")
[[ $RC -eq 0 ]] && ! grep -q 'vlans:' <<<"$y" && grep -q 'version: 2' <<<"$y" && ok "removing the last VLAN leaves a file with no vlans:" || bad "removing the last VLAN: rc=$RC file=$y"
# A removal whose delete fails is undone.
makeTree "$(fogyaml enp0s8.30:172.30.0.2/24)"
: > "$WORK/links/enp0s8.30"
cp "$NP/90-fog-vlans.yaml" "$WORK/prior-f.yaml"
writeData "$HEAD" 'op apply' 'timeout 60' 'vlan remove enp0s8 30 172.30.0.2/24'
STUB_IP_DELETE_FAIL=1 runVlan "$WORK/bin/np"
[[ $RC -eq 1 && "$(cat "$NP/90-fog-vlans.yaml")" == "$(cat "$WORK/prior-f.yaml")" && $(calls '^systemd-run') -eq 0 ]] && ok "a removal that cannot delete the interface is undone, and no timer is armed" || bad "failed delete: rc=$RC out=$OUT"
STUB_IP_DELETE_FAIL=""

echo "== G. one change at a time =="
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
before=$(cat "$NP/90-fog-vlans.yaml")
writeData "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 31 172.31.0.2/24'
runVlan "$WORK/bin/np"
is "$RC" "1" "a second change while the timer is active is refused"
grep -q 'another change is awaiting confirmation' <<<"$OUT" && ok "and says so" || bad "no 'another change' line: $OUT"
is "$(cat "$NP/90-fog-vlans.yaml")" "$before" "the file is as the first change left it"
is "$(calls '^systemd-run')" "1" "and no second timer was tried"
makeTree none
: > "$WORK/svc-active"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
[[ $RC -eq 1 && ! -e $NP/90-fog-vlans.yaml ]] && ok "a revert that is running refuses a new change too" || bad "a change started while a revert runs: rc=$RC"

echo "== H. NetworkManager, apply and confirm =="
makeTree none
writeData "$HEAD" 'op apply' 'timeout 90' "$ADD30"
runVlan "$WORK/bin/nm"
is "$RC" "0" "exit status 0"
grep -q '^busctl --system call org.freedesktop.NetworkManager /org/freedesktop/NetworkManager org.freedesktop.NetworkManager CheckpointCreate aouu 0 90 6$' "$LOG" && ok "a checkpoint of all devices, with the timeout, deleting new connections on rollback" || bad "no CheckpointCreate with the timeout: $(cat "$LOG")"
nm=$(grep '^nmcli connection add' "$LOG")
for want in 'type vlan' 'con-name fog-vlan-enp0s8.30' 'ifname enp0s8.30' 'dev enp0s8' ' id 30' 'ipv4.method manual' 'ipv4.addresses 172.30.0.2/24' 'ipv4.never-default yes' 'ipv6.method disabled'; do
    grep -q -- "$want" <<<"$nm" && ok "the connection has: $want" || bad "the connection lacks '$want': $nm"
done
! grep -qE 'gateway|dns' <<<"$nm" && ok "no gateway and no DNS" || bad "the connection sets a gateway or DNS: $nm"
grep -q '^nmcli connection up id fog-vlan-enp0s8.30$' "$LOG" && ok "and it is brought up" || bad "the connection was not brought up"
is "$(cat "$FOG/.fogvlans.state")" "nm /org/freedesktop/NetworkManager/Checkpoint/7" "the state file names the checkpoint"
is "$(mode "$FOG/.fogvlans.state")" "600" "the state file is mode 0600"
writeData "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 31 172.31.0.2/24'
runVlan "$WORK/bin/nm"
is "$RC" "1" "a second change while the checkpoint is held is refused"
writeData "$HEAD" 'op confirm'
runVlan "$WORK/bin/nm"
is "$RC" "0" "confirm: exit status 0"
grep -q '^busctl --system call org.freedesktop.NetworkManager /org/freedesktop/NetworkManager org.freedesktop.NetworkManager CheckpointDestroy o /org/freedesktop/NetworkManager/Checkpoint/7$' "$LOG" && ok "the checkpoint is destroyed: the call goes to the manager, the checkpoint is the argument" || bad "no CheckpointDestroy aimed at the manager: $(cat "$LOG")"
[[ ! -e $FOG/.fogvlans.state && -f $WORK/nm-conns/fog-vlan-enp0s8.30 ]] && ok "the state file is gone and the connection stays" || bad "state or connection wrong after the confirm"

echo "== I. NetworkManager, no confirm =="
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/nm"
# NetworkManager rolled back at the timeout: the checkpoint is gone, and so is
# the connection made after it (flag 2).
rm -f "$WORK/cp-alive" "$WORK/nm-conns/fog-vlan-enp0s8.30"
writeData "$HEAD" 'op confirm'
runVlan "$WORK/bin/nm"
is "$RC" "1" "a late confirm is refused"
grep -q 'the change was undone' <<<"$OUT" && ok "and says the change was undone" || bad "no 'the change was undone' line: $OUT"
! grep -q '^nmcli connection delete' "$LOG" && ok "NetworkManager already undid it, so nothing is deleted again" || bad "a delete ran after NetworkManager's own rollback"
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/nm"
rm -f "$WORK/cp-alive"
writeData "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 31 172.31.0.2/24'
runVlan "$WORK/bin/nm"
is "$RC" "0" "a state file left by a rollback does not block the next change"

echo "== J. NetworkManager, remove =="
makeTree none
mkdir -p "$WORK/nm-conns"
: > "$WORK/nm-conns/fog-vlan-enp0s8.30"
: > "$WORK/nm-conns/Wired connection 1"
writeData "$HEAD" 'op apply' 'timeout 60' 'vlan remove enp0s8 30 172.30.0.2/24'
runVlan "$WORK/bin/nm"
is "$RC" "0" "exit status 0"
is "$(grep -c '^nmcli connection delete' "$LOG")" "1" "one delete"
grep -q '^nmcli connection delete id fog-vlan-enp0s8.30$' "$LOG" && ok "of the connection FOG names" || bad "the wrong connection was deleted: $(grep delete "$LOG")"
[[ -f "$WORK/nm-conns/Wired connection 1" && ! -f $WORK/nm-conns/fog-vlan-enp0s8.30 ]] && ok "another connection is untouched" || bad "the connections are wrong after the removal"
grep -q 'CheckpointCreate' "$LOG" && ok "and it ran under a checkpoint" || bad "the removal ran with no checkpoint"

echo "== K. NetworkManager, nmcli fails =="
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
STUB_NMCLI_FAIL=add runVlan "$WORK/bin/nm"
is "$RC" "1" "exit status 1"
grep -q '^busctl --system call org.freedesktop.NetworkManager /org/freedesktop/NetworkManager org.freedesktop.NetworkManager CheckpointRollback o /org/freedesktop/NetworkManager/Checkpoint/7$' "$LOG" && ok "CheckpointRollback goes to the manager object, with the checkpoint as its argument" || bad "no CheckpointRollback aimed at the manager: $(grep Rollback "$LOG")"
[[ ! -e $FOG/.fogvlans.state && ! -e $WORK/cp-alive ]] && ok "the checkpoint is rolled back: no state file and no checkpoint is left" || bad "state or checkpoint left after a failed change"
grep -q 'the checkpoint was rolled back' <<<"$OUT" && ok "and it says it was rolled back" || bad "no 'rolled back' in the message: $OUT"
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
STUB_NMCLI_FAIL=add STUB_CP_ROLLBACK_FAIL=1 runVlan "$WORK/bin/nm"
[[ $RC -eq 1 ]] && grep -q 'could NOT be rolled back' <<<"$OUT" && ! grep -q 'checkpoint was rolled back' <<<"$OUT" && ok "a rollback that fails is reported as a failure, never as rolled back" || bad "a failed rollback was misreported: rc=$RC out=$OUT"
[[ -e $FOG/.fogvlans.state ]] && ok "and the state file stays, for the checkpoint NetworkManager still holds" || bad "the state file was removed with the checkpoint still held"
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
STUB_CP_REFUSE=1 runVlan "$WORK/bin/nm"
[[ $RC -eq 1 && $(calls '^nmcli connection') -eq 0 ]] && ok "no checkpoint, no change: nmcli is not run" || bad "nmcli ran without a checkpoint: rc=$RC"
STUB_NMCLI_FAIL=""
STUB_CP_ROLLBACK_FAIL=""
STUB_CP_REFUSE=""

echo "== L. a data file that is not exactly the contract =="
refused() {
    makeTree none
    writeData "$@"
    runVlan "$WORK/bin/all"
    if [[ $RC -eq 1 && ! -e $NP/90-fog-vlans.yaml && ! -e $FOG/.fogvlans.state && ! -s $LOG ]]; then
        ok "refused, and nothing ran: $LABEL"
    else
        bad "not refused: $LABEL (rc=$RC out=$OUT log=$(cat "$LOG"))"
    fi
}
LABEL="an unknown line"; refused "$HEAD" 'op apply' 'timeout 60' "$ADD30" 'rm -rf /'
LABEL="an unknown op"; refused "$HEAD" 'op wipe' 'timeout 60' "$ADD30"
LABEL="a second op"; refused "$HEAD" 'op apply' 'op confirm' 'timeout 60' "$ADD30"
LABEL="a VLAN id of 4095"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 4095 172.30.0.2/24'
LABEL="a VLAN id of 0"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 0 172.30.0.2/24'
LABEL="a prefix of 31"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 30 172.30.0.2/31'
LABEL="a prefix of 7"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 30 172.30.0.2/7'
LABEL="the network address"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 30 172.30.0.0/24'
LABEL="the broadcast address"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 30 172.30.0.255/24'
LABEL="an address with an octet over 255"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 30 172.30.0.256/24'
LABEL="a leading zero"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 30 172.030.0.2/24'
LABEL="a parent over 10 characters"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add averylongname1 30 172.30.0.2/24'
LABEL="a parent that is a VLAN"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add eth0.5 30 172.30.0.2/24'
LABEL="a parent with a shell character"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan add eth0;ls 30 172.30.0.2/24'
LABEL="a verb that is not add, keep or remove"; refused "$HEAD" 'op apply' 'timeout 60' 'vlan del enp0s8 30 172.30.0.2/24'
LABEL="a quote in a value"; refused "$HEAD" 'op apply' 'timeout 60' "vlan add en'p 30 172.30.0.2/24"
LABEL="two VLAN lines for one interface"; refused "$HEAD" 'op apply' 'timeout 60' "$ADD30" "$KEEP40" 'vlan keep enp0s8 30 172.30.0.2/24'
LABEL="two changes in one file"; refused "$HEAD" 'op apply' 'timeout 60' "$ADD30" 'vlan add enp0s8 31 172.31.0.2/24'
LABEL="no change at all (keep only)"; refused "$HEAD" 'op apply' 'timeout 60' "$KEEP40"
LABEL="no timeout"; refused "$HEAD" 'op apply' "$ADD30"
LABEL="a timeout of 59"; refused "$HEAD" 'op apply' 'timeout 59' "$ADD30"
LABEL="a timeout of 601"; refused "$HEAD" 'op apply' 'timeout 601' "$ADD30"
LABEL="a timeout that is not a number"; refused "$HEAD" 'op apply' 'timeout 6x' "$ADD30"
LABEL="trailing text on a line"; refused "$HEAD" 'op apply' 'timeout 60' "$ADD30 extra"
LABEL="no op line"; refused "$HEAD" 'timeout 60' "$ADD30"
makeTree none
rm -f "$FOG/.fogvlans"
runVlan "$WORK/bin/all"
[[ $RC -eq 1 ]] && grep -q 'fogvlans is missing' <<<"$OUT" && ok "no data file: it fails and says so" || bad "no data file: rc=$RC out=$OUT"

echo "== M. the source of the script =="
code=$(sed 's/^[[:space:]]*#.*$//' "$APPLY")
lineof() { grep -n -- "$1" <<<"$code" | head -1 | cut -d: -f1; }
setline=$(lineof '^set --$')
parseline=$(lineof 'done < "\$datafile"')
[[ -n $setline && -n $parseline && $setline -lt $parseline ]] && ok "'set --' comes before the data file is read" || bad "'set --' is not before the data file is read"
# The helpers take their own arguments (an address, a D-Bus path). Nothing else
# in the script reads $@, $* as a value or shift, so what the caller passed
# (dropped by set --) cannot reach it.
[[ -z $(grep -vF '"${@:2}"' <<<"$code" | grep -E '\$@|\bshift\b|\$\{@') ]] && ok "the script reads no \$@ and no shift outside the D-Bus helper (the message helpers join their own words with \$*)" || bad "the script reads \$@ or shift"
modeline=$(lineof '^mode="\${1:-}"$')
[[ -n $modeline && -n $setline && $modeline -lt $setline ]] && ok "the one argument the script reads is the first, into mode, before set --" || bad "the first argument is not read into mode before set --"
[[ $(grep -c '\$mode' <<<"$code") -eq 1 ]] && grep -q '^if \[\[ \$mode == revert \]\]; then$' <<<"$code" && ok "mode is compared with the literal revert and never used as a value" || bad "mode is used as a value"
[[ -z $(grep -E '(^|[[:space:];])(source|\.) +"?\$datafile|eval ' <<<"$code") ]] && ok "the data file is parsed, never sourced, and nothing is eval'd" || bad "the data file is sourced or something is eval'd"
[[ -z $(grep -E 'netplan try|kill -USR1|mkfifo|setsid' <<<"$code") ]] && ok "no netplan try, no signal, no FIFO" || bad "the old netplan try machinery is back"
[[ -x $APPLY ]] && ok "the script is executable" || bad "the script is not executable"

echo "== N. a restart before the deadline (the timer or checkpoint is lost) =="
# netplan: a reboot drops the transient timer; the new file and the backup stay.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
rm -f "$WORK/timer-active"   # the reboot
writeData "$HEAD" 'op recover'
runVlan "$WORK/bin/np"
is "$RC" "0" "netplan: recover exits 0"
is "$(cat "$NP/90-fog-vlans.yaml" 2>/dev/null)" "$PRIOR" "netplan: the file before the change is back"
[[ ! -f $WORK/links/enp0s8.30 ]] && ok "netplan: the unconfirmed interface is removed" || bad "netplan: enp0s8.30 is still there"
[[ ! -e $FOG/.fogvlans.d/yaml.orig && ! -e $FOG/.fogvlans.state ]] && ok "netplan: the backup and the state are cleared" || bad "netplan: the backup or state is left"
# netplan: the next apply after a restart undoes the stale change first, so
# it backs up the file from before it, not the unconfirmed one.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
rm -f "$WORK/timer-active"
writeData "$HEAD" 'op apply' 'timeout 60' 'vlan add enp0s8 31 172.31.0.2/24'
runVlan "$WORK/bin/np"
is "$RC" "0" "netplan: the next apply goes ahead"
is "$(cat "$FOG/.fogvlans.d/yaml.orig")" "$PRIOR" "netplan: its backup is the file from before the lost change"
[[ ! -f $WORK/links/enp0s8.30 ]] && ok "netplan: the lost change's interface is removed" || bad "netplan: enp0s8.30 survived"
# netplan: a confirm that finds no timer undoes the change, never keeps it.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
rm -f "$WORK/timer-active"
writeData "$HEAD" 'op confirm'
runVlan "$WORK/bin/np"
is "$RC" "1" "netplan: a confirm with no timer fails"
is "$(cat "$NP/90-fog-vlans.yaml" 2>/dev/null)" "$PRIOR" "netplan: and the change is undone"
# netplan: the timer fires as the confirm stops it.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
writeData "$HEAD" 'op confirm'
STUB_TIMER_FIRES=1 runVlan "$WORK/bin/np"
is "$RC" "1" "netplan: a confirm that loses the race to the timer fails"
! grep -q '^systemctl stop fog-vlan-rollback.service$' "$LOG" && ok "netplan: the running revert is not stopped" || bad "netplan: the confirm stopped the revert half way"
[[ -f $FOG/.fogvlans.d/yaml.orig ]] && ok "netplan: the backup stays for the revert" || bad "netplan: the confirm deleted the revert's backup"
rm -f "$WORK/svc-active"
# NetworkManager: a restart drops the checkpoint and rolls nothing back.
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/nm"
rm -f "$WORK/cp-alive"   # the restart; the connection stays
writeData "$HEAD" 'op recover'
runVlan "$WORK/bin/nm"
is "$RC" "0" "NetworkManager: recover exits 0"
[[ ! -f $WORK/nm-conns/fog-vlan-enp0s8.30 ]] && ok "NetworkManager: the unconfirmed connection is deleted" || bad "NetworkManager: fog-vlan-enp0s8.30 survived the restart"
[[ ! -e $FOG/.fogvlans.state && ! -e $FOG/.fogvlans.d/nm.change ]] && ok "NetworkManager: the state is cleared" || bad "NetworkManager: the state is left"
makeTree none
mkdir -p "$WORK/nm-conns"
: > "$WORK/nm-conns/fog-vlan-enp0s8.30"
writeData "$HEAD" 'op apply' 'timeout 60' 'vlan remove enp0s8 30 172.30.0.2/24'
runVlan "$WORK/bin/nm"
rm -f "$WORK/cp-alive"
writeData "$HEAD" 'op recover'
runVlan "$WORK/bin/nm"
[[ -f $WORK/nm-conns/fog-vlan-enp0s8.30 ]] && grep -q '^nmcli connection add type vlan con-name fog-vlan-enp0s8.30 ifname enp0s8.30 dev enp0s8 id 30 ipv4.method manual ipv4.addresses 172.30.0.2/24 ' "$LOG" && ok "NetworkManager: an unconfirmed removal is added back, as it was" || bad "NetworkManager: the removed connection was not added back: $(grep 'nmcli connection' "$LOG")"
# NetworkManager does not answer: "unknown" is never "not held", so a
# change that may still be in its window is not undone.
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/nm"
writeData "$HEAD" 'op recover'
STUB_BUS_DOWN=1 runVlan "$WORK/bin/nm"
is "$RC" "1" "NetworkManager silent: recover fails"
[[ -f $WORK/nm-conns/fog-vlan-enp0s8.30 && -f $FOG/.fogvlans.state ]] && ok "NetworkManager silent: the connection and the state are left alone" || bad "NetworkManager silent: recover acted on an unknown state"
# NetworkManager restarted, and something (Cockpit) made a checkpoint that
# got the same path: the path alone would call FOG's change still held.
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/nm"
echo 9999 > "$WORK/cp-alive"   # same path, another checkpoint
writeData "$HEAD" 'op recover'
runVlan "$WORK/bin/nm"
[[ ! -f $WORK/nm-conns/fog-vlan-enp0s8.30 ]] && ok "a reused checkpoint path: recover still undoes FOG's change" || bad "a reused checkpoint path hid FOG's lost change from recover"
makeTree none
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/nm"
echo 9999 > "$WORK/cp-alive"
writeData "$HEAD" 'op confirm'
runVlan "$WORK/bin/nm"
is "$RC" "1" "a reused checkpoint path: the confirm fails"
! grep -q 'CheckpointDestroy' "$LOG" && [[ -f $WORK/cp-alive ]] && ok "and the other tool's checkpoint is not destroyed" || bad "the confirm destroyed a checkpoint that is not FOG's"
# netplan: the revert ran AND finished between the stop and the check.
makeTree "$PRIOR"
writeData "$HEAD" 'op apply' 'timeout 60' "$ADD30"
runVlan "$WORK/bin/np"
writeData "$HEAD" 'op confirm'
STUB_TIMER_FINISHES="$FOG/.fogvlans.state $FOG/.fogvlans.d/yaml.orig" runVlan "$WORK/bin/np"
is "$RC" "1" "netplan: a revert that finished during the stop: the confirm fails"
grep -q 'undid the change before the confirmation' <<<"$OUT" && ok "netplan: and says the change was undone, never 'Confirmed'" || bad "netplan: wrong answer after a finished revert: $OUT"
rm -f "$WORK/timer-active"
# Nothing to recover: no netplan apply, no nmcli change.
makeTree "$PRIOR"
writeData "$HEAD" 'op recover'
runVlan "$WORK/bin/np"
is "$RC" "0" "recover with nothing to undo exits 0"
! grep -qE '^netplan apply|^ip link delete' "$LOG" && ok "and changes nothing" || bad "recover changed something with nothing to undo: $(cat "$LOG")"

# Every netplan call of every case above, the add's generate and apply and
# each revert's apply, ran with umask 022, not the script's own 077.
UMASKS="$WORK/netplan-umask"
[[ -s $UMASKS ]] && grep -q '^generate ' "$UMASKS" && grep -q '^apply ' "$UMASKS" \
    && ok "netplan ran (generate and apply were both called)" \
    || bad "netplan umask log is missing calls: $(cat "$UMASKS" 2>/dev/null)"
[[ -s $UMASKS ]] && ! grep -v ' 0022$' "$UMASKS" >/dev/null \
    && ok "every netplan call ran with umask 022, so systemd-networkd can read what it writes" \
    || bad "netplan ran with a umask other than 022: $(grep -v ' 0022$' "$UMASKS" | sort | uniq -c | tr '\n' ' ')"

echo
echo "apply-vlan: $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
