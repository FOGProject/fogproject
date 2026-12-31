#!/bin/bash
#
# A stand-in for exportfs, for tests that run in tests/lib/ns-root.sh.
# Not a test: tests/run-all.sh runs only tests/*.test.*.
#
# It answers as nfs-utils 2.8.7 does. "-ra" writes a new table from the files,
# then exits 1 when a line names a folder that is gone. That line is in the
# table too. A symbolic link is in the table as the folder it points to, and a
# space as \040. "-s" prints the table and exits 0. A second line for the same
# folder and client is reported, the first one stays, and "-ra" exits 1.
#
#   /tmp/calls              each call, one per line
#   /tmp/exportfs.table     the table that "-s" prints
#   /var/lib/nfs/etab       the same table as nfs-utils keeps it, with a tab
#   /tmp/exportfs.locked    when it exists, the table cannot be locked: "-ra"
#                           fails and changes nothing, "-s" prints nothing and
#                           exits 0
#   /tmp/exportfs.stuck     when it exists, "-ra" changes nothing and does not
#                           say so
#   /tmp/exportfs.says      a message that "-ra" prints too, and then exits 1
#   /tmp/exportfs.keep      a pattern: "-ra" cannot end these lines, and fails
#   /tmp/exportfs.no-table  when it exists, "-s" fails and etab is not there

echo "exportfs $*" >> /tmp/calls
table=/tmp/exportfs.table
etab=/var/lib/nfs/etab
if [[ -e /tmp/exportfs.locked && ( ${1:-} == -s || ${1:-} == -ra ) ]]; then
    echo 'exportfs: could not open /var/lib/nfs/.etab.lock for locking: errno 13 (Permission denied)' >&2
    [[ $1 != -ra ]] || { echo "exportfs: can't lock /var/lib/nfs/etab for writing" >&2; exit 1; }
    exit 0
fi
[[ ! -e /tmp/exportfs.no-table ]] || rm -f "$etab"
case ${1:-} in
    -s)
        [[ ! -e /tmp/exportfs.no-table ]] || exit 1
        [[ ! -e $table ]] || cat "$table"
        ;;
    -ra)
        rc=0
        if [[ -e /tmp/exportfs.says ]]; then
            cat /tmp/exportfs.says >&2
            rc=1
        fi
        [[ ! -e /tmp/exportfs.stuck ]] || exit "$rc"
        kept=''
        seen=''
        if [[ -e /tmp/exportfs.keep ]] && kept=$(grep -f /tmp/exportfs.keep "$table"); then
            echo 'exportfs: could not unexport a folder' >&2
            rc=1
        fi
        printf '%s' "${kept:+$kept$'\n'}" > "$table"
        for file in /etc/exports /etc/exports.d/*.exports; do
            [[ -f $file ]] || continue
            while read -r path clients; do
                [[ -n $path && $path != '#'* ]] || continue
                path=${path//\\040/ }
                if [[ -e $path ]]; then
                    path=$(readlink -f -- "$path")
                else
                    echo "exportfs: Failed to stat $path: No such file or directory" >&2
                    rc=1
                fi
                if [[ -f $path ]]; then
                    echo "exportfs: $path is not a directory. Remote access will fail" >&2
                    rc=1
                fi
                if [[ " $seen " == *" ${path// /\\040}|${clients%%(*} "* ]]; then
                    printf 'exportfs: duplicated export entries:\nexportfs: \t%s:%s\nexportfs: \t%s:%s\n' \
                        "${clients%%(*}" "$path" "${clients%%(*}" "$path" >&2
                    rc=1
                    continue
                fi
                seen+=" ${path// /\\040}|${clients%%(*}"
                printf '%s  %s\n' "${path// /\\040}" "$clients" >> "$table"
            done < "$file"
        done
        if [[ ! -e /tmp/exportfs.no-table ]]; then
            mkdir -p "${etab%/*}"
            sed 's/  /\t/' "$table" > "$etab"
        fi
        exit "$rc"
        ;;
esac
exit 0
