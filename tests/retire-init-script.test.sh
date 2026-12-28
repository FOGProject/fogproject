#!/bin/bash
#
# retireInitScript() removes a service that no longer ships (#2336).
#
#   tests/retire-init-script.test.sh
#
# FOGSnapinReplicator and FOGImageReplicator are retired: FOGSyncReplicator
# runs the snapins and the images. An update only COPIES the shipped units
# over the old ones, so without this the old daemon stays installed, enabled
# and running beside the one that replaced it, and both replicate the same
# items.
#
# The properties pinned here, for each retired service:
#
#   A  systemd: the retired unit is stopped, disabled and deleted, and a
#      second run is a no-op (no command, no error).
#   B  init.d on each flavor (osid 1 chkconfig, 2 sysv-rc-conf and insserv,
#      3 rc-update): stopped, removed from the runlevels, and deleted.
#   F  the installed service folder is removed, and an empty $servicedst
#      removes nothing.
#   C  a unit that is not installed makes no call at all.
#   D  the service lists: the retired name is in $retiredServiceList and not
#      in $serviceList, so the installer neither starts nor enables it.
#   E  installInitScript() calls retireInitScript.
#   G  both retired names in one $retiredServiceList are both retired.
#
# Runs entirely on stubs -- no install, no network, no root, no database, no
# container.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
COMMONCFG="$REPO/lib/common/config.sh"

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
PASS=0; FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
has()   { [[ $1 == *"$2"* ]] && ok "$3" || bad "$3 (not found in '$1')"; }
hasnt() { [[ $1 != *"$2"* ]] && ok "$3" || bad "$3 (unexpectedly present in '$1')"; }

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

CALLS="$WORK/calls"
systemctl()    { echo "systemctl $*"    >> "$CALLS"; }
chkconfig()    { echo "chkconfig $*"    >> "$CALLS"; }
sysv-rc-conf() { echo "sysv-rc-conf $*" >> "$CALLS"; }
insserv()      { echo "insserv $*"      >> "$CALLS"; }
linuxReleaseName_lower=debian
rc-update()    { echo "rc-update $*"    >> "$CALLS"; }
dots()         { :; }
error_log="$WORK/error.log"

RETIRED="FOGSnapinReplicator FOGImageReplicator"

for svc in $RETIRED; do
    # A. systemd
    : > "$CALLS"
    systemctl=yes
    initdpath="$WORK/systemd"
    retiredServiceList="$svc.service"
    mkdir -p "$initdpath"
    : > "$initdpath/$svc.service"
    retireInitScript >/dev/null 2>&1
    calls="$(cat "$CALLS")"
    has "$calls" "systemctl stop $svc.service" "A1. $svc: systemd unit is stopped"
    has "$calls" "systemctl disable $svc.service" "A2. $svc: systemd unit is disabled"
    [[ ! -e $initdpath/$svc.service ]] && ok "A3. $svc: systemd unit file is deleted" || bad "A3. $svc: systemd unit file is deleted"
    : > "$CALLS"
    retireInitScript >/dev/null 2>&1
    calls="$(cat "$CALLS")"
    hasnt "$calls" "stop" "A4. $svc: a second run does not stop it again"
    hasnt "$calls" "disable" "A5. $svc: a second run does not disable it again"

    # B. init.d, each flavor
    systemctl=no
    initdpath="$WORK/initd"
    retiredServiceList="$svc"
    for id in 1 2 3; do
        FOG_os_id=$id
        mkdir -p "$initdpath"
        printf '#!/bin/sh\necho "initd $1" >> "%s"\n' "$CALLS" > "$initdpath/$svc"
        chmod +x "$initdpath/$svc"
        : > "$CALLS"
        retireInitScript >/dev/null 2>&1
        calls="$(cat "$CALLS")"
        has "$calls" "initd stop" "B$id. $svc, osid $id: the init script is run with stop"
        case $id in
            1) has "$calls" "chkconfig --del $svc" "B$id. $svc: chkconfig removes it" ;;
            2)
                has "$calls" "sysv-rc-conf $svc off" "B$id. $svc: sysv-rc-conf turns it off"
                has "$calls" "insserv -r $initdpath/$svc" "B$id. $svc: insserv -r removes it, as enableInitScript() enrolls it"
                ;;
            3) has "$calls" "rc-update del $svc default" "B$id. $svc: rc-update removes it" ;;
        esac
        [[ ! -e $initdpath/$svc ]] && ok "B$id. $svc: init script is deleted" || bad "B$id. $svc: init script is deleted"
    done
done

# C. nothing installed, nothing done
: > "$CALLS"
retireInitScript >/dev/null 2>&1
[[ ! -s $CALLS ]] && ok "C. an absent service makes no call" || bad "C. an absent service makes no call ($(cat "$CALLS"))"

# D. the lists, for both init styles
for style in yes no; do
    (
        systemctl=$style
        linuxReleaseName_lower=debian
        error_log="$WORK/error.log"
        # linkIfAbsent runs inside config.sh; stub that side effect only.
        linkIfAbsent() { :; }
        # shellcheck source=/dev/null
        . "$COMMONCFG" >/dev/null 2>&1
        echo "retired=$retiredServiceList"
        echo "list=$serviceList"
    ) > "$WORK/lists.$style" 2>/dev/null
done
lists="$(cat "$WORK"/lists.*)"
has "$lists" "retired=FOGSnapinReplicator.service FOGImageReplicator.service" "D1. systemd retired list names both units"
has "$lists" "retired=FOGSnapinReplicator FOGImageReplicator"$'\n' "D2. init.d retired list names both scripts"
for svc in $RETIRED; do
    active="$(grep '^list=' "$WORK"/lists.* | tr ' ' '\n' | grep -c "$svc")"
    [[ $active -eq 0 ]] && ok "D4. $svc is not in the active service list" || bad "D4. $svc is not in the active service list"
done
has "$lists" "FOGSyncReplicator" "D5. the sync replicator is in the active list"

# F. the installed service folder goes too, for either init style
for svc in $RETIRED; do
    systemctl=no
    initdpath="$WORK/initd"
    retiredServiceList="$svc"
    servicedst="$WORK/opt-fog-service/"
    mkdir -p "$servicedst/$svc" "$servicedst/FOGSyncReplicator"
    retireInitScript >/dev/null 2>&1
    [[ ! -e $servicedst/$svc ]] && ok "F1. the retired $svc service folder is deleted" || bad "F1. the retired $svc service folder is deleted"
    [[ -d $servicedst/FOGSyncReplicator ]] && ok "F2. $svc: the other service folders stay" || bad "F2. $svc: the other service folders stay"
    retiredServiceList="$svc.service"
    mkdir -p "$servicedst/$svc"
    retireInitScript >/dev/null 2>&1
    [[ ! -e $servicedst/$svc ]] && ok "F3. the $svc folder is found from the .service name" || bad "F3. the $svc folder is found from the .service name"
done
# An empty $servicedst must never reach /FOGSnapinReplicator. rm is shadowed,
# so a call would show instead of touching the root.
RMCALLS="$WORK/rm-calls"
: > "$RMCALLS"
rm() { echo "rm $*" >> "$RMCALLS"; command rm "$@"; }
servicedst=""
retireInitScript >/dev/null 2>&1
servicedst="/"
retireInitScript >/dev/null 2>&1
unset -f rm
hasnt "$(cat "$RMCALLS")" "rm -rf" "F4. an empty or / \$servicedst removes nothing"

# G. both names in one list, as config.sh sets it: both are retired in one run
systemctl=yes
initdpath="$WORK/systemd-both"
retiredServiceList="FOGSnapinReplicator.service FOGImageReplicator.service"
servicedst="$WORK/opt-fog-service-both/"
mkdir -p "$initdpath" "$servicedst/FOGSnapinReplicator" "$servicedst/FOGImageReplicator" "$servicedst/FOGSyncReplicator"
: > "$initdpath/FOGSnapinReplicator.service"
: > "$initdpath/FOGImageReplicator.service"
: > "$CALLS"
retireInitScript >/dev/null 2>&1
calls="$(cat "$CALLS")"
has "$calls" "systemctl stop FOGSnapinReplicator.service" "G1. the snapin unit is stopped from the shared list"
has "$calls" "systemctl stop FOGImageReplicator.service" "G2. the image unit is stopped from the shared list"
[[ ! -e $servicedst/FOGImageReplicator && ! -e $servicedst/FOGSnapinReplicator && -d $servicedst/FOGSyncReplicator ]] \
    && ok "G3. both folders go and the sync folder stays" || bad "G3. both folders go and the sync folder stays"

# E. installInitScript retires first
body="$(declare -f installInitScript)"
has "$body" "retireInitScript" "E. installInitScript calls retireInitScript"

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
