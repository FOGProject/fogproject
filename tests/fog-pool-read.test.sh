#!/bin/bash
#
# bin/fog-pool-read.sh: the one script that the pool read key can start (#3995).
#
#   tests/fog-pool-read.test.sh
#
# Runs a copy of the script with its PATH= line replaced, so the stubs for
# findmnt, df, realpath and showmount are found, and with the two files of the
# NFS server moved to the scratch folder. Checks:
#   - any command but "pool-facts 1" gets status 1 and no output;
#   - a request that is too long, too slow, has no end of line or has one bad
#     folder is refused as a whole;
#   - the facts of a good folder, a missing one, a link and a name with a space;
#   - the UUID from /dev/disk/by-uuid when findmnt gives none;
#   - a folder that hangs does not hide the others, also in a second request
#     right after the first, and it never has two jobs that wait for its disk.
#
# No root, no network. Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
SCRIPT="$REPO/bin/fog-pool-read.sh"
[[ -f $SCRIPT ]] || { echo "ERROR: $SCRIPT not found" >&2; exit 1; }

PASS=0 FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

WORK="$(mktemp -d)" || exit 1
# The folder pattern allows these characters only, whatever TMPDIR is.
[[ $WORK =~ ^[A-Za-z0-9._/-]+$ ]] || { echo "ERROR: cannot use $WORK" >&2; exit 1; }
hungJobs() { pgrep -f "^sleep 60.$$" | wc -l; }
trap 'pkill -f "^sleep 60.$$"; rm -rf "$WORK"' EXIT

mkdir -p "$WORK/bin" "$WORK/etc"
# realpath finds the path of the folder in its last argument. findmnt and df
# answer the same for each folder, but findmnt has no UUID for a */nouuid.
cat >"$WORK/bin/findmnt" <<STUB
#!/bin/bash
[[ \$* != *SOURCE* ]] || exec cat "$WORK/etc/source"
[[ \${!#} != */nouuid ]] || exec printf 'UUID="" TARGET="/x y" FSTYPE="ext4"\n'
printf 'UUID="u-1" TARGET="/x" FSTYPE="ext4"\n'
STUB
cat >"$WORK/bin/df" <<'STUB'
#!/bin/bash
printf ' 1B-blocks  Used Avail\n   1000   300   700\n'
STUB
cat >"$WORK/bin/realpath" <<STUB
#!/bin/bash
[[ \${!#} == */dead ]] && { echo x >>"$WORK/started"; exec sleep 60.$$; }
exec /usr/bin/realpath "\$@"
STUB
cat >"$WORK/bin/showmount" <<STUB
#!/bin/bash
cat "$WORK/etc/showmount"
STUB
chmod +x "$WORK"/bin/*
sed -e "s#^PATH=.*#PATH=$WORK/bin:/usr/sbin:/usr/bin:/sbin:/bin#" \
    -e "s#/var/lib/nfs/etab#$WORK/etc/etab#g" -e "s#/dev/disk/by-uuid#$WORK/by-uuid#g" \
    -e "s#/etc/exports.d/fog-pools.exports#$WORK/etc/pools#g" "$SCRIPT" >"$WORK/fog-pool-read"
chmod +x "$WORK/fog-pool-read"
grep -q "^PATH=$WORK/bin" "$WORK/fog-pool-read" || { echo "ERROR: the PATH= line was not found" >&2; exit 1; }
: >"$WORK/etc/etab"

# ask <command>: the request on stdin. Sets out and rc.
ask() {
    out=$(SSH_ORIGINAL_COMMAND="$1" "$WORK/fog-pool-read" 2>&1)
    rc=$?
}
facts() { ask 'pool-facts 1'; }
# fact <line> <key>: the value, or MISSING.
fact() {
    awk -F'\t' -v n="$1" -v k="$2" '$1 == n && $2 == k { print $3; f = 1 } END { if (!f) print "MISSING" }' <<<"$out"
}
refused() { [[ $rc -eq 1 && -z $out ]] && ok "$1" || bad "$1 (rc=$rc out='${out:0:200}')"; }

echo "commands:"
for cmd in "" "sh" "id" "pool-facts" "pool-facts 2" "pool-facts 1 " " pool-facts 1" "pool-facts 1;id" \
    $'pool-facts 1\nid' "job 1 /etc" "internal-sftp" "/usr/libexec/openssh/sftp-server" "scp -f /etc/passwd"; do
    ask "$cmd" <<<"/usr"
    refused "$(printf '%q' "$cmd") is refused"
done
out=$(env -u SSH_ORIGINAL_COMMAND "$WORK/fog-pool-read" job 1 /usr </dev/null 2>&1); rc=$?
refused "no command, with the arguments of a job, is refused"

echo "requests:"
facts </dev/null
is "$rc" 0 "an empty list is answered"
is "$(head -n 1 <<<"$out")" "fog-pool-read 1" "the first line names the script and its version"
is "$(tail -n 1 <<<"$out")" "end" "the last line is end"
is "$(fact 0 home)" "$(getent passwd "$EUID" | cut -d: -f6)" "the home of the account"
is "$(fact 0 mount)" 'UUID="u-1" TARGET="/x" FSTYPE="ext4"' "the mount of /"
facts < <(for ((i = 0; i < 32; i++)); do echo "/none/$i"; done)
is "$rc $(fact 1 writable) $(fact 32 writable)" "0 no no" "32 folders are answered"
facts < <(for ((i = 0; i < 33; i++)); do echo /usr; done)
refused "33 folders are refused"
facts < <(printf '/usr')
refused "a line with no end is refused"
facts < <(head -c 100000 /dev/zero | tr '\0' a; echo)
refused "a line of 100 KB is refused"
facts < <(yes /usr | head -c 65537)
refused "more than 64 KB is refused"
facts < <(printf '/%s\n' "$(head -c 60000 /dev/zero | tr '\0' a)")
refused "a path of 60 KB is refused"
for path in '..' 'usr' '/' '/usr/' '//usr' '/usr/..' '/../usr' '/usr/./bin' '/$(id)' '/`id`' "/a'b" '/a"b' \
    '/a;id' '/a*' '-rf' '/a\b' $'/a\tb' $'/a\rb' ''; do
    facts < <(printf '/usr\n%s\n/tmp\n' "$path")
    refused "$(printf '%q' "$path") refuses the whole request"
done
start=$SECONDS
facts < <(printf '/usr\n'; exec sleep 9)
refused "a request that does not end is refused"
[[ $((SECONDS - start)) -le 7 ]] && ok "after about 5 seconds" || bad "after $((SECONDS - start)) seconds"
mine=$(grep -o "path =~ .*" "$SCRIPT")
is "$mine" "$(grep -A4 '^_storagePoolPlanLineValid()' "$REPO/lib/common/functions.sh" | grep -o "path =~ .*")" \
    "the pattern is the one of the installer"

echo "facts:"
mkdir -p "$WORK/pool one/dev" "$WORK/bare" "$WORK/far"
touch "$WORK/pool one/.mntcheck" "$WORK/pool one/dev/.mntcheck"
ln -s "$WORK/pool one" "$WORK/link"
ln -s "$WORK/far" "$WORK/bare/dev"
mkdir "$WORK/bad"$'\a'"name"
ln -s "$WORK/bad"$'\a'"name" "$WORK/bell"
enc="${WORK}/pool\\040one"
printf '%s\t*(ro,fsid=2)\n%s/dev\t*(rw,fsid=3)\n%s/device\t*(rw)\n/other\t*(ro)\n' "$enc" "$enc" "$enc" >"$WORK/etc/etab"
ask5() { facts < <(printf '%s\n' "$WORK/pool one" "$WORK/bare" "$WORK/none" "$WORK/link" "$WORK/bell"); }
ask5
is "$(fact 1 realpath)" "$WORK/pool one" "realpath of a folder with a space"
is "$(fact 1 size)" "1000 300 700" "size, used and free bytes"
is "$(fact 1 mount)" 'UUID="u-1" TARGET="/x" FSTYPE="ext4"' "the mount"
is "$(fact 1 owned) $(fact 1 writable) $(fact 1 dev) $(fact 1 marks)" "yes yes yes yes" "owner, write access, dev and marks"
is "$(fact 1 etab)" "$enc *(ro,fsid=2)"$'\n'"$enc/dev *(rw,fsid=3)" "the exports of the folder and of its dev only"
is "$(fact 2 owned) $(fact 2 dev) $(fact 2 marks) [$(fact 2 etab)]" "yes no no []" "a dev that is a link does not count"
is "[$(fact 3 realpath)] [$(fact 3 mount)] [$(fact 3 size)] $(fact 3 owned) $(fact 3 writable)" "[] [] [] no no" "a missing folder"
missing=$(awk -F'\t' '$1 == 3 { $1 = ""; print }' <<<"$out")
touch "$WORK/file"
facts <<<"$WORK/file"
is "$(awk -F'\t' '$1 == 1 { $1 = ""; print }' <<<"$out")" "$missing" "a plain file has the same answer as a missing folder"
[[ -n $missing ]] && ok "which is not empty" || bad "a missing folder has no lines"
ask5
is "$(fact 4 realpath)" "$WORK/pool one" "realpath follows a link"
is "$(fact 4 etab)" "$(fact 1 etab)" "the exports of where a link leads"
is "$(fact 5 realpath)" "$WORK/badname" "no control character in a value"
is "$(fact 1 showmount)$(fact 1 poolexports)" "MISSINGMISSING" "no showmount while etab can be read"
rm "$WORK/etc/etab"
printf '%s *(ro,anonuid=1)\n/other *(ro)\n' "$enc" >"$WORK/etc/pools"
printf '%s     *\n%s/dev *\n%s 10.0.0.0/8\n' "$WORK/pool one" "$WORK/pool one" "$WORK/pool" >"$WORK/etc/showmount"
ask5
is "$(fact 1 etab)" "unreadable" "an etab that cannot be read"
is "$(fact 1 poolexports)" "$enc *(ro,anonuid=1)" "then the exports file of FOG"
is "$(fact 1 showmount)" "$enc *"$'\n'"$enc/dev *" "and the answer of showmount"
rm "$WORK/etc/pools"
ask5
is "$rc [$(fact 1 poolexports)]" "0 []" "a missing exports file is no failure"

echo "findmnt gives no UUID:"
mkdir "$WORK/nouuid" "$WORK/by-uuid"
none='UUID="" TARGET="/x y" FSTYPE="ext4"'
# mountIs <source> <mount> <text>
mountIs() {
    echo "$1" >"$WORK/etc/source"
    facts <<<"$WORK/nouuid"
    is "$(fact 1 mount)" "$2" "$3"
}
ln -s /dev/null "$WORK/by-uuid/0000-0000"
mountIs tank/images "$none" "a source that is no device"
mountIs /dev/null "$none" "a source that is no disk"
disk="" other=""
for dev in /dev/*; do
    [[ -b $dev && ! -L $dev ]] || continue
    other=$disk disk=$dev
    [[ -z $other ]] || break
done
if [[ -n $other ]]; then
    ln -s "$other" "$WORK/by-uuid/1111-1111"
    mountIs "$disk" "$none" "no link leads to the disk"
    ln -s "$disk" "$WORK/by-uuid/ABCD-1234"
    mountIs "$disk" 'UUID="ABCD-1234" TARGET="/x y" FSTYPE="ext4"' "the one link that leads to the disk"
    ln -s "$disk" "$WORK/mapper"
    mountIs "$WORK/mapper" "$none" "a source outside /dev"
    ln -s "$disk" "$WORK/by-uuid/2222-2222"
    mountIs "$disk" "$none" "two links lead to the disk"
else
    echo "  skip  there are no two block devices here"
fi

echo "a disk that hangs:"
mkdir "$WORK/dead" "$WORK/live"
ask3() { facts < <(printf '%s\n' "$WORK/live" "$WORK/dead" "$WORK/pool one"); }
start=$SECONDS
ask3
took=$((SECONDS - start))
is "$rc $(fact 1 owned) $(fact 3 owned)" "0 yes yes" "the other folders are read"
is "$(fact 2 realpath)$(fact 2 hung)" "MISSINGMISSING" "the folder has no lines"
is "$(tail -n 1 <<<"$out")" "end" "the answer has its end"
[[ $took -le 7 ]] && ok "in about 5 seconds" || bad "in $took seconds"
is "$(hungJobs)" 1 "one job waits for the disk"
ask3
is "$rc $(fact 1 owned) $(fact 3 owned)" "0 yes yes" "a second request reads the other folders"
is "$(fact 2 hung) $(fact 2 realpath)" "yes MISSING" "and names the folder as hung"
is "$(hungJobs) $(wc -l <"$WORK/started")" "1 1" "and starts no second job"
# Two at once.
ask3 & ask3 & wait
is "$(hungJobs) $(wc -l <"$WORK/started")" "1 1" "nor do two requests at the same time"
ask3b=$(for i in 1 2 3; do ( facts <<<"$WORK/live"; fact 1 owned ) & done; wait)
is "$ask3b" $'yes\nyes\nyes' "three requests at once for a good folder are all answered"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
