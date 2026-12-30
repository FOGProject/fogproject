#!/bin/bash
#
# A stand-in for exportfs, for tests that run in tests/lib/ns-root.sh.
# Not a test: tests/run-all.sh runs only tests/*.test.*.
#
# It answers as nfs-utils 2.8.7 does. "-ra" writes a new table from the files,
# then exits 1 when a line names a folder that is gone. That line is in the
# table too. A symbolic link is in the table as the folder it points to, and a
# space as \040. "-s" prints the table and exits 0.
#
#   /tmp/calls              each call, one per line
#   /tmp/exportfs.table     the table
#   /tmp/exportfs.stuck     when it exists, "-ra" fails and changes nothing
#   /tmp/exportfs.no-table  when it exists, "-s" fails

echo "exportfs $*" >> /tmp/calls
table=/tmp/exportfs.table
case ${1:-} in
    -s)
        [[ ! -e /tmp/exportfs.no-table ]] || exit 1
        [[ ! -e $table ]] || cat "$table"
        ;;
    -ra)
        [[ ! -e /tmp/exportfs.stuck ]] || { echo 'exportfs: could not open /var/lib/nfs/.etab.lock for locking' >&2; exit 1; }
        rc=0
        : > "$table"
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
                printf '%s  %s\n' "${path// /\\040}" "$clients" >> "$table"
            done < <(sed 's/\\040/\\\\040/g' "$file")
        done
        exit "$rc"
        ;;
esac
exit 0
