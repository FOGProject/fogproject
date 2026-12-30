#!/bin/bash
#
#  FOG is a computer imaging solution.
#  Copyright (C) 2007  Chuck Syperski & Jian Zhang
#
#   This program is free software: you can redistribute it and/or modify
#   it under the terms of the GNU General Public License as published by
#   the Free Software Foundation, either version 3 of the License, or
#    any later version.
#
#   This program is distributed in the hope that it will be useful,
#   but WITHOUT ANY WARRANTY; without even the implied warranty of
#   MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
#   GNU General Public License for more details.
#
#   You should have received a copy of the GNU General Public License
#   along with this program.  If not, see <http://www.gnu.org/licenses/>.
#
# One FOG installation or update at a time on this machine (#4441).
#
# Its own file, because updatefog.sh, revertfog.sh and revertupdate.sh empty
# their logs before they load functions.sh, and a refused run must not empty the
# log of the run that is busy.
#
# The lock is a list of processes in a file, not an flock that the run keeps. A
# child inherits the descriptor of an flock, so a daemon that the installer
# starts on a system without systemd would hold the lock until it stops. Here
# flock only guards the moment in which the list is read and written. That makes
# two runs that start together, or that find the same stale entry, take turns.
#
# An entry counts only while its process runs. The start time and the boot ID
# tell that process from a later one with the same process ID. So nothing has to
# be removed at the end of a run, also not after kill -9 or a power cut.
#
# A run that finds only its own ancestors in the list is part of that run:
# updatefog.sh starts installfog.sh. It adds its own entry, so the lock stays
# when only the parent is killed.

# Sets procState, procParent and procStart of process $1. Fails when it does not
# run. A zombie has ended: only its parent did not collect it yet.
_lockProcess() {
    local line
    { line=$(<"/proc/$1/stat"); } 2>/dev/null
    # The name in the second field can hold spaces and ")", so cut it off.
    set -- ${line##*) }
    procState="${1:-}" procParent="${2:-}" procStart="${20:-}"
    [[ $procStart =~ ^[0-9]+$ && $procState != [ZXx] ]]
}
# _installLock <take|look> [folder]. Returns 0 when no other run has the lock.
# Returns 3 when one has it, and prints its process ID and start time. Any other
# status means that the lock cannot be used.
#
# /run belongs to root and is empty after a boot. /tmp is no place for this:
# another user could make the file there first. The file is for root only,
# because whoever can open it can also flock it.
_installLock() (
    dir="${2:-/run}"
    [[ -n ${2:-} || -d /run ]] || dir=/var/run
    file="$dir/fog-install.lock"
    umask 077
    { exec 9<>"$file"; } 2>/dev/null || exit 1
    { flock 9 && boot=$(</proc/sys/kernel/random/boot_id); } 2>/dev/null || exit 1
    ancestors=" "
    pid=$$
    while [[ $pid -gt 0 ]] && _lockProcess "$pid"; do
        [[ $pid == "$$" ]] && start="$procStart" || ancestors+="$pid "
        pid="$procParent"
    done
    [[ -n ${start:-} ]] || exit 1
    keep=""
    while read -r inBoot pid pidStart since; do
        [[ $inBoot == "$boot" && $pid =~ ^[0-9]+$ && $pid != "$$" ]] || continue
        _lockProcess "$pid" && [[ $procStart == "$pidStart" ]] || continue
        if [[ $ancestors != *" $pid "* ]]; then
            echo "process ID ${pid}, started ${since}"
            exit 3
        fi
        keep+="$inBoot $pid $pidStart $since"$'\n'
    done <&9
    [[ $1 == take ]] || exit 0
    printf '%s%s %s %s %(%F %T)T\n' "$keep" "$boot" "$$" "$start" -1 2>/dev/null >"$file" || exit 1
)
# Returns 0 when another run has the lock. Takes nothing.
otherInstallRuns() {
    _installLock look "$@" >/dev/null
    [[ $? -eq 3 ]]
}
# Takes the lock for this script. Returns 1, with the message for the admin, when
# another run has it. The folder argument is for the tests. A lock that cannot be
# made does not stop an install: it says so and returns 0.
takeInstallLock() {
    local holder status
    holder=$(_installLock take "$@")
    status=$?
    case $status in
        0) ;;
        3)
            echo " * Another FOG installation or update is running (${holder})."
            echo " | Nothing was changed. Try again when it is done."
            return 1
            ;;
        *)
            echo " * Could not make the lock that stops two FOG installations at the same time."
            echo " | Make sure that no other one is running. This one continues."
            ;;
    esac
    return 0
}
