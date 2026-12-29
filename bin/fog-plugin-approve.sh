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
# Approves an external plugin for the FOG services that run as root (#3928).
#
# When uploads are on, $progdir/plugins belongs to the web server user, and
# whoever can write there would run code as root. So a FOG service that runs as
# root loads an external plugin only from $progdir/plugins-approved, and only
# this command writes there. The web pages keep loading $progdir/plugins.
#
# Only root runs it, by hand. Never start it from the web server and never add
# a sudo rule for it: the web server user would then approve its own code.
#
# The plugin is untrusted until root says yes, so nothing of it is run here.
# The version comes out of the manifest as text.

set -u
# [a-z] and the messages of stat must not depend on the language.
export LC_ALL=C

[[ $EUID -eq 0 ]] || { echo "Run this as root." >&2; exit 1; }

# The installer puts a copy in the program folder. That copy finds the folder
# from its own place, so it works for a server that is not in /opt/fog.
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
progdir="${FOG_program_dir:-${fogprogramdir:-}}"
[[ -z $progdir && -r $here/../.fogsettings ]] && progdir="$(dirname "$here")"
progdir="${progdir:-/opt/fog}"
# Both spellings, as in fog-plugin-uploads.sh: a server that is not upgraded
# yet has the old name in this file.
[[ -r $progdir/.fogsettings ]] && . "$progdir/.fogsettings"
progdir="${FOG_program_dir:-${fogprogramdir:-$progdir}}"
progdir="${progdir%/}"
plugindir="$progdir/plugins"
approveddir="$progdir/plugins-approved"

# A plugin is source code. Every service of root checks each approved file at
# its start, and a plugin must not fill the disk or keep this command busy.
maxmb=512
maxfiles=50000

assumeyes=""
stage=""

usage() {
    cat <<USAGE
Usage: $(basename "$0") list
       $(basename "$0") approve [--yes] <name>
       $(basename "$0") remove <name>

  list     the external plugins, with the version and the state of each:
           approved, changed since, or not approved
  approve  let the FOG services that run as root load this version of the
           plugin in $plugindir
  remove   take the approval back

  --yes    approve without a question

An approval is for the files as they are now. A later update of the plugin
changes only what the web pages load, until root approves again.
USAGE
}

die() {
    printf '%s\n' "$*" >&2
    exit 1
}

# Initiator::PLUGIN_NAME in commons/init.php is the same rule. It refuses a
# slash, "..", a control character and a leading dash or dot.
checkName() {
    [[ $1 =~ ^[a-z0-9_][a-z0-9_-]*$ ]] \
        || die "$(printf '%q' "$1") is not a plugin name. Use lowercase letters, digits, - and _."
}

# Prints why somebody other than root can change this one path, or nothing.
# Initiator::_rootOnlyFault() in commons/init.php is the same check.
pathFault() {
    local uid mode type path
    path=$(printf '%q' "$1")
    if ! read -r uid mode type < <(stat -c '%u %a %F' -- "$1" 2>/dev/null); then
        echo "$path cannot be read"
    elif [[ $type == "symbolic link" ]]; then
        echo "$path is a symbolic link"
    elif [[ $type != directory && $type != "regular file" && $type != "regular empty file" ]]; then
        echo "$path is not a file or a folder"
    elif [[ $uid -ne 0 ]]; then
        echo "$path does not belong to root"
    elif (( 8#$mode & 8#022 )); then
        echo "$path can be written by another user"
    fi
}

# Prints why root cannot trust the folder of the approved copies, or nothing.
folderFault() {
    local path="$approveddir" fault
    while :; do
        fault=$(pathFault "$path")
        [[ -n $fault ]] && { echo "$fault"; return; }
        [[ $path == / || $path == . ]] && return
        path=$(dirname -- "$path")
    done
}

# Prints why the services refuse this approved copy, or nothing.
copyFault() {
    local fault bad
    fault=$(folderFault)
    [[ -n $fault ]] && { echo "$fault"; return; }
    if ! bad=$(find "$1" \( ! -user 0 -o -perm /022 -o ! \( -type f -o -type d \) \) -print 2>/dev/null \
        | awk 'NR == 1'; exit "${PIPESTATUS[0]}"); then
        printf '%q cannot be read\n' "$1"
    elif [[ -n $bad ]]; then
        pathFault "$bad"
    fi
}

# One hash for the names and the contents of a folder. The owner, the mode and
# the dates do not count, because the approved copy has its own. A link or a
# special file counts by its name.
#
# The owner of an uploaded plugin can swap a file for a pipe, and reading that
# never ends. So each part has a time limit. The hash is then a wrong one, and
# the plugin does not match its approved copy. The owner can also swap the
# folder for a link to /, so the place where cd ends is checked.
treeHash() {
    (
        set -o pipefail
        parent=$(cd -P -- "$(dirname -- "$1")" 2>/dev/null && pwd -P) || exit 1
        cd -P -- "$1" 2>/dev/null || exit 1
        [[ $(pwd -P) == "${parent%/}/$(basename -- "$1")" ]] || exit 1
        {
            find . -type d -print0 | sort -z \
                && echo \
                && find . ! -type d ! -type f -print0 | sort -z \
                && echo \
                && find . -type f -print0 | sort -z \
                    | xargs -0 -r -n 1000 timeout 60 sha256sum --
        } 2>/dev/null | sha256sum | cut -d ' ' -f 1
    )
}

# Prints the size of a folder when it is over a limit, or nothing. A file counts
# for each of its names (du -l), because each one is read and hashed.
overLimit() {
    local files mb
    files=$(find "$1" -print0 2>/dev/null | tr -cd '\0' | wc -c)
    mb=$(du -slm --apparent-size -- "$1" 2>/dev/null | cut -f 1)
    [[ $files -le $maxfiles && ${mb:-$maxmb} -lt $maxmb ]] \
        || echo "$files files and folders, ${mb:-?} MB. The limit is $maxfiles, and $maxmb MB"
}

# The version in the manifest, read as text, or "-". Only the first part of the
# file and for a short time: it can be a huge file, or a pipe by now.
versionOf() {
    local manifest="$1/config/plugin.config.php" version=""
    if [[ ! -L $1 && -f $manifest && ! -L $manifest ]]; then
        version=$(timeout 10 head -c 1048576 -- "$manifest" 2>/dev/null | sed -nE \
            -e '/^[[:space:]]*(\/\/|#|\*|\/\*)/d' \
            -e "s/.*['\"]version['\"][]]?[[:space:]]*=>?[[:space:]]*['\"]([^'\"]*)['\"].*/\1/p" \
            | awk 'NR == 1')
    fi
    version="${version//[^A-Za-z0-9._+-]/}"
    printf '%s\n' "${version:--}"
}

# One command at a time. Whoever can open a file can lock it, so the lock is on
# a file that only root can open: the web server user must not be able to keep
# root from taking an approval back. Call it only for a folder with no
# folderFault, or a link in place of the file could name another one.
lock() {
    (umask 077 && : >> "$approveddir/.lock") && exec 9<"$approveddir/.lock" \
        || die "$approveddir/.lock cannot be opened."
    flock -n 9 || die "Another $(basename "$0") is running. Try again when it is done."
    # What a killed run left. A name with a dot is never loaded.
    rm -rf -- "$approveddir"/.new.*
}

# A folder of this run, inside the folder of the approved copies: mv is then a
# rename. mktemp makes it 0700, so nobody else reads or changes what is in it.
makeStage() {
    stage=$(mktemp -d "$approveddir/.new.XXXXXX") || die "Cannot write to $approveddir."
    trap 'rm -rf -- "${stage:?}"' EXIT
}

listPlugins() {
    local dir name copy state fault fmt='%-28s %-16s %s\n'
    declare -A names=()
    for dir in "$plugindir"/* "$approveddir"/*; do
        [[ -d $dir || -L $dir ]] && names["$(basename -- "$dir")"]=1
    done
    if [[ ${#names[@]} -eq 0 ]]; then
        echo "There are no external plugins in $plugindir."
        return 0
    fi
    # shellcheck disable=SC2059
    printf "$fmt" NAME VERSION STATE
    while IFS= read -r -d '' name; do
        dir="$plugindir/$name"
        copy="$approveddir/$name"
        if [[ ! -e $copy && ! -L $copy ]]; then
            state="not approved"
        else
            fault=$(copyFault "$copy")
            if [[ -n $fault ]]; then
                state="not approved ($fault)"
            elif [[ ! -d $dir ]]; then
                state="approved (not in $plugindir)"
                dir="$copy"
            elif [[ -L $dir ]]; then
                # Not followed: it can point to /.
                state="changed since (approved version: $(versionOf "$copy")), and now a link"
            elif [[ -z $(overLimit "$dir") && $(treeHash "$dir") == "$(treeHash "$copy")" ]]; then
                state="approved"
            else
                state="changed since (approved version: $(versionOf "$copy"))"
            fi
        fi
        # shellcheck disable=SC2059
        printf "$fmt" "$(printf '%q' "$name")" "$(versionOf "$dir")" "$state"
    done < <(printf '%s\0' "${!names[@]}" | sort -z)
}

approve() {
    local name="$1" src="$plugindir/$1" copy="$approveddir/$1"
    local new bad over fault hash owner files version answer had=""
    checkName "$name"
    [[ -e $src || -L $src ]] || die "There is no plugin $name in $plugindir."
    [[ -d $src && ! -L $src ]] || die "$src is a link or a file. A plugin is a folder."
    if [[ ! -e $approveddir && ! -L $approveddir ]]; then
        install -d -o root -g root -m 0755 "$approveddir" || die "Cannot make $approveddir."
    fi
    fault=$(folderFault)
    [[ -z $fault ]] || die "Nothing is approved: $fault. The services would refuse the copy."
    lock
    over=$(overLimit "$src")
    [[ -z $over ]] || die "$name is too big: $over."
    makeStage
    new="$stage/$name"
    # The owner of $src can change it while root reads it. tar opens each part
    # of a path below the last one and never through a link, so a folder that
    # is swapped for a link to /etc is not followed. cp can follow it. head
    # ends a plugin that grows now; 3 KB is room for what tar adds to a file.
    (
        set -o pipefail
        tar -C "$plugindir" -cf - -- "$name" \
            | head -c "$((maxmb * 1048576 + maxfiles * 3072))" \
            | tar -C "$stage" -xpf -
    ) || die "The copy failed. Nothing is changed."
    # From here on, only the copy counts. Nobody else can change it.
    [[ -d $new && ! -L $new ]] || die "$src is a link or a file. A plugin is a folder."
    over=$(overLimit "$new")
    [[ -z $over ]] || die "$name is too big: $over."
    bad=$(find "$new" ! -type d ! -type f -print | awk 'NR == 1')
    [[ -z $bad ]] \
        || die "$name holds a link or a special file: $(printf '%q' "${bad#"$new"/}"). Remove it first."
    # The copy can be read by everybody. A file that was not, and that is not
    # the plugin owner's own, is not one that the web server could use either:
    # a hard link to a secret of root, for example.
    owner=$(stat -c '%u' -- "$new")
    bad=$(find "$new" -type f ! -perm -004 \( -user 0 -o ! -user "$owner" \) -print | awk 'NR == 1')
    [[ -z $bad ]] \
        || die "Other users cannot read $(printf '%q' "${bad#"$new"/}") in $name, and the approved copy would let them. Remove it, or change its mode."
    [[ -f $new/config/plugin.config.php ]] || die "$name has no config/plugin.config.php. It is not a plugin."
    hash=$(treeHash "$new") || die "The copy could not be read. Nothing is changed."
    [[ $hash == "$(treeHash "$src")" ]] || die "$name changed during the copy. Nothing is approved. Try again."
    # Five digits: with four, chmod keeps a setgid bit on a folder.
    chown -hR root:root "$new" \
        && find "$new" -type d -exec chmod 00755 {} + \
        && find "$new" -type f -exec chmod 00644 {} + \
        || die "The owner or the mode of the copy could not be set. Nothing is changed."
    fault=$(copyFault "$new")
    [[ -z $fault ]] || die "Nothing is approved: $fault. The services would refuse the copy."
    version=$(versionOf "$new")
    files=$(find "$new" -type f -print0 | tr -cd '\0' | wc -c)
    echo "Plugin:  $name"
    echo "Version: $version"
    echo "Files:   $files"
    echo "SHA-256: $hash"
    if [[ -z $assumeyes ]]; then
        echo
        echo "The FOG services that run as root will run this code."
        read -r -p "Do you approve it? [yes/no] " answer
        [[ $answer =~ ^[Yy]([Ee][Ss])?$ ]] || die "Nothing is approved."
    fi
    # Two renames. A signal between them must not end the script, because the
    # old copy is then in the folder that the exit deletes.
    trap '' HUP INT TERM
    if [[ -e $copy || -L $copy ]]; then
        had=1
        mv -T -- "$copy" "$stage/.old" || die "The old copy of $name could not be moved. Nothing is changed."
    fi
    if ! mv -T -- "$new" "$copy"; then
        [[ -n $had ]] && mv -T -- "$stage/.old" "$copy"
        die "The new copy of $name could not be put in place. Nothing is changed."
    fi
    trap - HUP INT TERM
    echo "Version $version of $name is approved."
    offerRestart
}

removeApproval() {
    local name="$1" copy="$approveddir/$1" fault
    checkName "$name"
    [[ -e $copy || -L $copy ]] || die "$name has no approved copy."
    fault=$(folderFault)
    [[ -z $fault ]] || die "Nothing is removed: $fault. The services load no approved copy until that is corrected."
    lock
    # A rename first: a service that starts now sees all of the copy or none.
    makeStage
    mv -T -- "$copy" "$stage/.old" || die "The approved copy of $name could not be removed."
    echo "The approval of $name is removed."
    offerRestart
}

usesSystemd() {
    [[ -d /run/systemd/system ]] && command -v systemctl >/dev/null 2>&1
}

# Does the service of this init script run now? The scripts for Debian and
# Ubuntu answer 0 to "status" for a stopped service too. They, and no others,
# set PIDFILE, and the name of that file is the name of the script.
serviceRuns() {
    [[ -x $1 ]] && "$1" status >/dev/null 2>&1 || return 1
    grep -q '^PIDFILE=' "$1" || return 0
    kill -0 "$(cat "/var/run/fog/${1##*/}.pid" 2>/dev/null)" 2>/dev/null
}

# Restarts the FOG services that run now, and starts no other one.
restartServices() {
    local service st=0
    local -a running=()
    if usesSystemd; then
        systemctl try-restart 'FOG*.service'
        return
    fi
    for service in /etc/init.d/FOG*; do
        serviceRuns "$service" && running+=("$service")
    done
    [[ ${#running[@]} -gt 0 ]] || return 0
    for service in "${running[@]}"; do
        "$service" restart
    done
    # The answer of "restart" does not say that the service runs.
    sleep 2
    for service in "${running[@]}"; do
        serviceRuns "$service" || { echo "${service##*/} does not run." >&2; st=1; }
    done
    return $st
}

offerRestart() {
    local answer=""
    # The work is done. A service that an init script starts would inherit the
    # lock and keep it for as long as it runs.
    exec 9<&-
    echo
    echo "Restart the FOG services now. Until then, one that runs has the old code in"
    echo "memory, and can load a file of the new state beside it."
    if [[ -z $assumeyes ]]; then
        echo "A restart ends a multicast session or a replication that runs now."
        read -r -p "Restart the FOG services now? [yes/no] " answer
        if [[ $answer =~ ^[Yy]([Ee][Ss])?$ ]]; then
            restartServices || die "A FOG service did not restart."
            echo "The FOG services that ran are restarted."
            return 0
        fi
    fi
    if usesSystemd; then
        echo "  systemctl try-restart 'FOG*.service'"
    else
        echo "  for s in /etc/init.d/FOG*; do \"\$s\" restart; done"
        echo "This also starts a FOG service that you stopped."
    fi
}

command="${1:-}"
[[ $# -gt 0 ]] && shift
names=()
for arg in "$@"; do
    if [[ $command == approve && $arg == --yes ]]; then
        assumeyes=1
    else
        names+=("$arg")
    fi
done
case "$command:${#names[@]}" in
    list:0)
        listPlugins
        ;;
    approve:1)
        approve "${names[0]}"
        ;;
    remove:1)
        removeApproval "${names[0]}"
        ;;
    *)
        usage
        exit 1
        ;;
esac
