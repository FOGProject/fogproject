#!/bin/bash -p
#
# The state of storage folders, for the main server (#3995, ADR 0070).
#
# The installer puts this script on each FOG machine, as fog-pool-read. A line
# in authorized_keys of the storage account starts it, and the key of that line
# can start nothing else. So this script is all that the key can do. Keep it
# small: it only reads, and it answers only what is below.
#
# Request: the command "pool-facts 1", and on stdin 0 to 32 folders, one on
# each line. Any other request ends with status 1 and no output.
#
# Answer:  fog-pool-read 1
#          <line number><tab><key><tab><value>     for each fact
#          end
# Line 0 is the machine: `home` of the account and `mount` of /. A folder that
# does not answer in time has no lines. One that an earlier request still waits
# for has the key `hung` only.
#
# -p: bash reads no BASH_ENV and takes no function from the environment.

[[ ${SSH_ORIGINAL_COMMAND:-} == "pool-facts 1" ]] || exit 1
PATH=/usr/sbin:/usr/bin:/sbin:/bin
LC_ALL=C
export PATH LC_ALL
set -u

LIMIT=5          # the seconds for the request, and for the folders
MAX_BYTES=65536
MAX_PATHS=32

# The same pattern as _storagePoolPlanLineValid() in lib/common/functions.sh.
validPath() {
    local path="$1"
    [[ ${#path} -le 4096 ]] || return 1
    [[ $path =~ ^(/[A-Za-z0-9._\ -]+)+$ ]] || return 1
    [[ /$path/ != */./* && /$path/ != */../* ]]
}

# Adds one fact of line $n to $out, with no control character in the value.
add() {
    out+="$n"$'\t'"$1"$'\t'"${2//[[:cntrl:]]/}"$'\n'
}
# The same for each line of $2, or one empty value when there is none.
addLines() {
    local line rest="${2%$'\n'}"$'\n'
    while [[ -n $rest ]]; do
        line=${rest%%$'\n'*}
        rest=${rest#*$'\n'}
        add "$1" "$line"
    done
}
yesNo() {
    if "$@"; then echo yes; else echo no; fi
}

# When process $1 started, in clock ticks after the boot.
startOf() {
    local stat
    { read -r stat <"/proc/$1/stat"; } 2>/dev/null || return 1
    # The name of the process is in brackets, and can have a space.
    stat=(${stat##*) })
    echo "${stat[19]}"
}
# Is there a live job for folder $1 that started before this one?
earlierJob() {
    local dir pid mine start word count
    local -a words
    mine=$(startOf $$) || return 1
    for dir in /proc/[0-9]*; do
        pid=${dir#/proc/}
        [[ -O $dir && $pid != "$$" ]] || continue
        words=()
        while IFS= read -r -d '' word; do words+=("$word"); done 2>/dev/null <"$dir/cmdline"
        count=${#words[@]}
        [[ $count -ge 4 && ${words[count - 1]} == "$1" && ${words[count - 3]} == job \
            && ${words[count - 4]} == "$0" ]] || continue
        start=$(startOf "$pid") || continue
        [[ $start -lt $mine || ($start -eq $mine && $pid -lt $$) ]] && return 0
    done 2>/dev/null
    return 1
}

# Prints the exports of folder $1 and of its dev, from the lines on stdin. $2 is
# where the link of $1 leads. exports(5) writes a space as \040.
exportsOf() {
    local path rest want
    local -a wanted=("$1" "$1/dev")
    [[ -z $2 ]] || wanted+=("$2" "$2/dev")
    while read -r path rest; do
        for want in "${wanted[@]}"; do
            [[ $path == "${want// /\\040}" ]] && echo "$path $rest" && break
        done
    done
}
# showmount writes a space as it is, and the clients last.
showmountOf() {
    local line form='^(.*[^ ]) +([^ ]+)$'
    while IFS= read -r line; do
        [[ $line =~ $form ]] && echo "${BASH_REMATCH[1]// /\\040} ${BASH_REMATCH[2]}"
    done < <(timeout 3 showmount --no-headers --exports 127.0.0.1) | exportsOf "$1" "$2"
}

# findmnt gives no UUID when this account cannot read the disk. Then the one link
# to the disk in by-uuid has it, as in StoragePaths::filesystemUuid().
mountOf() {
    local line device link uuids=""
    line=$(findmnt -P -o UUID,TARGET,FSTYPE --target "$1")
    if [[ $line == 'UUID="" '* ]]; then
        device=$(findmnt -rn -v -o SOURCE --target "$1")
        if [[ $device == /dev/* ]] && device=$(realpath -- "$device") && [[ -b $device ]]; then
            for link in /dev/disk/by-uuid/*; do
                [[ -L $link && $(realpath -- "$link") == "$device" ]] && uuids+="${link##*/} "
            done
        fi
        # Two links have a space between them.
        [[ $uuids =~ ^[A-Za-z0-9][A-Za-z0-9-]{0,127}\ $ ]] && line="UUID=\"${uuids% }\" ${line#* }"
    fi
    printf '%s\n' "$line"
}
isPlainDev() {
    [[ -d $1/dev && ! -L $1/dev && -O $1/dev && -w $1/dev \
        && $(stat -c %d -- "$1/dev") == "$(stat -L -c %d -- "$1")" ]]
}
hasMarks() {
    [[ -f $1/.mntcheck && -f $1/dev/.mntcheck ]]
}

# One job: the facts of folder $path, line $n, in one printf. It runs as a
# process of its own, so the kernel can block it and nothing else.
job() {
    local n="$1" path="$2" out="" real="" mount="" size=""
    # A folder on a dead disk can block a job for good. Its arguments show it to
    # the next request, so there is never a second one that waits for that disk.
    while earlierJob "$path"; do
        # Well before the parent stops to wait, so that it gets this line.
        if [[ $SECONDS -ge $((LIMIT - 2)) ]]; then
            printf '%s\thung\tyes\n' "$n"
            return
        fi
        sleep 0.2
    done
    if [[ $n -eq 0 ]]; then
        add home "$(getent passwd "$EUID" | cut -d: -f6)"
        add mount "$(mountOf /)"
        printf '%s' "$out"
        return
    fi
    # A path that is a file has the same answer as one that is not there.
    if [[ -d $path ]]; then
        real=$(realpath -- "$path")
        mount=$(mountOf "$path")
        read -r size < <(df -B1 --output=size,used,avail -- "$path" | tail -n 1 | tr -s ' ')
    fi
    add realpath "$real"
    add mount "$mount"
    add size "$size"
    add owned "$(yesNo test -d "$path" -a -O "$path")"
    add writable "$(yesNo test -d "$path" -a -w "$path")"
    add dev "$(yesNo isPlainDev "$path")"
    add marks "$(yesNo hasMarks "$path")"
    if [[ -r /var/lib/nfs/etab ]]; then
        addLines etab "$(exportsOf "$path" "$real" </var/lib/nfs/etab)"
    else
        add etab unreadable
        addLines poolexports "$(exportsOf "$path" "$real" </etc/exports.d/fog-pools.exports)"
        addLines showmount "$(showmountOf "$path" "$real")"
    fi
    printf '%s' "$out"
}
if [[ ${1:-} == job ]]; then
    job "$2" "$3"
    exit 0
fi

# Status 1 of read is the end of the input. 0 is too much, above 128 too slow.
IFS= read -r -t "$LIMIT" -N $((MAX_BYTES + 1)) input
[[ $? -eq 1 ]] || exit 1
paths=(/)
while [[ -n $input ]]; do
    [[ $input == *$'\n'* && ${#paths[@]} -le $MAX_PATHS ]] || exit 1
    path=${input%%$'\n'*}
    input=${input#*$'\n'}
    validPath "$path" || exit 1
    paths+=("$path")
done

# A blocked job must not hold the connection open, so it gets none of its files.
exec </dev/null 2>/dev/null
printf 'fog-pool-read 1\n'
jobs=()
for n in "${!paths[@]}"; do
    exec {fd}< <(exec /bin/bash -p "$0" job "$n" "${paths[n]}")
    jobs+=("$fd")
done
end=$((SECONDS + LIMIT))
for fd in "${jobs[@]}"; do
    left=$((end - SECONDS))
    if [[ $left -le 0 ]]; then
        # The time is over. A job that is done has its text here already.
        read -r -t 0 -u "$fd" || continue
        left=1
    fi
    IFS= read -r -d '' -t "$left" -u "$fd" facts
    # Status 1 is the end of the text of the job, so all of its facts are here.
    [[ $? -eq 1 ]] && printf '%s' "$facts"
done
printf 'end\n'
exit 0
