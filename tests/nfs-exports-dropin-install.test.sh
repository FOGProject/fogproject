#!/bin/bash
#
# Runs the real configureNFS (#3322).
#
#   tests/nfs-exports-dropin-install.test.sh
#
# A client loses its open NFSv4 files when the NFS server restarts, so a run of
# the installer that changes nothing must not restart it. A line of the
# administrator that names a folder that is gone makes "exportfs -ra" exit 1,
# also when it exported all others, so the export table is the result.
#
# It runs as root in tests/lib/ns-root.sh, with an /etc of its own. exportfs
# (tests/lib/fake-exportfs.sh), systemctl and rc-service are stand-ins.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"

if [[ ${1:-} != --as-root ]]; then
    WORK="$(mktemp -d)" || exit 1
    chmod 0755 "$WORK"
    trap 'rm -rf "$WORK"' EXIT
    if ! bash "$HERE/lib/ns-root.sh" --probe 2>/dev/null; then
        echo "  SKIP  NOTHING WAS TESTED: no user and mount namespaces here"
        # The database legs of CI allow them, so there a skip is a fault.
        [[ -z ${GITHUB_ACTIONS:-} || -z ${FOG_TEST_DSN:-} ]] || exit 1
        exit 0
    fi
    bash "$HERE/lib/ns-root.sh" "$WORK" bash "$HERE/$(basename "${BASH_SOURCE[0]}")" --as-root
    exit
fi
[[ -n ${FOG_NS_ROOT:-} ]] || { echo "ERROR: --as-root is only for tests/lib/ns-root.sh" >&2; exit 1; }
umask 022

PASS=0; FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

mkdir -p /tmp/etc /tmp/bin /tmp/active /tmp/init.d /images/dev /srv/other/dev /var/lib/nfs
for f in passwd group nsswitch.conf ld.so.cache alternatives; do
    [[ ! -e /etc/$f ]] || cp -a "/etc/$f" /tmp/etc/ 2>/dev/null
done
mount -t tmpfs -o mode=0755 tmpfs /etc || { echo "ERROR: no scratch /etc" >&2; exit 1; }
cp -a /tmp/etc/. /etc/
: > /etc/nfs.conf

cp "$HERE/lib/fake-exportfs.sh" /tmp/bin/exportfs
# A service runs when /tmp/active has its name.
cat > /tmp/bin/systemctl <<'EOF'
#!/bin/bash
name=${*: -1}; name=${name%.service}
case $1 in
    is-active|status) [[ -e /tmp/active/$name ]]; exit ;;
    is-enabled) exit 0 ;;
esac
echo "$1 $name" >> /tmp/calls
[[ $1 != restart || ! -e /tmp/restart.fails ]] || exit 1
case $1 in
    start|restart) : > "/tmp/active/$name" ;;
    stop) rm -f "/tmp/active/$name" ;;
esac
EOF
cat > /tmp/bin/rc-service <<'EOF'
#!/bin/bash
exec systemctl "$2" "$1"
EOF
printf '#!/bin/bash\nexec systemctl "$1" "${0##*/}"\n' > /tmp/init.d/rpcbind
cp /tmp/init.d/rpcbind /tmp/init.d/nfs
for f in rc-update chkconfig; do printf '#!/bin/bash\n' > "/tmp/bin/$f"; done
chmod 755 /tmp/bin/* /tmp/init.d/*
export PATH="/tmp/bin:$PATH"

# shellcheck source=/dev/null
. "$REPO/lib/common/functions.sh" >/dev/null 2>&1
error_log=/tmp/error.log
FOG_os_id=2
systemctl=yes
initdpath=/tmp/init.d
nfsservice='nfs-server nfs-kernel-server nfs'
timestamp=1
SVC_user=root
STORAGE_rebuild_nfs_exports=yes
nfsconfig=/etc/exports
nfsfogexports=/etc/exports.d/fog.exports
exitFail=''

# install <share>: one installer run. The step can end the shell, as in an install.
install() {
    : > /tmp/calls
    : > "$error_log"
    (STORAGE_image_share_path="$1"; configureNFS > /tmp/screen 2>&1; exit 0)
}
services() { grep -E '^(start|stop|restart) ' /tmp/calls | tr '\n' ','; }
warnings() { grep -c 'exportfs reports a fault' /tmp/screen; }
refreshes() { grep -c '^exportfs -ra$' /tmp/calls; }
shared() { grep -c "^$1[ /]" /tmp/exportfs.table; }
MARKER=/etc/fog/nfs-refresh-pending.nfs
marker() { cat "$MARKER" 2>/dev/null; }
# stopped <command> <first word> <share>: a run that is killed when it calls that
# command. All its shells are in a process group of their own.
stopped() {
    set -m
    (
        run=$BASHPID stopAt="$1 $2"
        halt() { [[ $* != "$stopAt"* ]] || kill -9 -- "-$run"; }
        exportfs() { halt exportfs "$@"; command exportfs "$@"; }
        systemctl() { halt systemctl "$@"; command systemctl "$@"; }
        install "$3"
    ) 2>/dev/null &
    wait "$!" 2>/dev/null
    is "$?" 137 "a run is stopped at $1 $2"
    set +m
}

echo '== a run that changes nothing =='
install /images
is "$? $(services)" '0 start rpcbind,start nfs-server,' 'the first run starts the services'
is "$(cut -d ' ' -f 1 /tmp/exportfs.table | tr '\n' ' ')" '/images /images/dev ' '...and exports the image share'
install /images
is "$? $(services)" '0 ' 'the next run does not start, stop or restart a service'
is "$(grep -v '^exportfs -s$' /tmp/calls)$(marker)" '' '...and does not touch the exports'

echo '== a line of the administrator names a folder that is gone =='
echo '/srv/gone *(ro)' > /etc/exports
install /srv/other
is "$?" 0 'the installer goes on'
is "$(grep -c 'Failed!' /tmp/screen) $(warnings)" '0 1' '...with one warning'
is "$(grep -c 'Failed to stat /srv/gone' /tmp/screen)" 1 '...that has the message of exportfs'
is "$(grep -c '^/srv/other' /tmp/exportfs.table)" 2 'the image share is exported'
: > /etc/exports
install /images
is "$? $(warnings)" '0 0' 'no fault: no warning'

echo '== the image share is not exported =='
touch /tmp/exportfs.stuck
install /srv/other
[[ $? -ne 0 ]] && ok 'the installer stops' || bad 'the installer goes on'
is "$(grep -c 'The NFS server does not export /srv/other and /srv/other/dev' /tmp/screen)" 1 '...and says what is missing'
rm /tmp/exportfs.stuck

echo '== the image share is a symbolic link =='
ln -s /srv/other /srv/link
echo '/srv/gone *(ro)' > /etc/exports
install /srv/link
is "$? $(warnings)" '0 1' 'its export is found under the folder that the link points to'

echo '== exportfs cannot print the table =='
: > /etc/exports
touch /tmp/exportfs.no-table
install /images
[[ $? -ne 0 ]] && ok 'no table at all: the installer stops, though exportfs -ra answers 0' || bad 'no table at all: the installer goes on'
is "$(grep -c 'FOG cannot read what the NFS server exports' /tmp/screen)" 1 '...and says why'
rm /tmp/exportfs.no-table
install /images
is "$? $(shared /images)$(marker)" '0 2' 'the table is there again: the next run is right'
# exportfs -s prints nothing and answers 0. The lines of nfs-utils in etab: a tab,
# and the options in another order.
touch /tmp/exportfs.locked
printf '%s\t*(ro,sync,wdelay,hide,fsid=0,sec=sys,ro)\n' /images /images/dev > /var/lib/nfs/etab
install /images
is "$? $(refreshes)" '0 0' 'the table is locked and nothing changed: its file is read'
install /srv/other
[[ $? -ne 0 ]] && ok 'the table is locked and does not have the share: the installer stops' || bad 'an empty answer of exportfs -s hides that the share is missing'
# The old table has both folders, with the options from before the change.
install /images
[[ $? -ne 0 ]] && ok 'the table is locked and has the old options: the installer stops' || bad 'the old options of the share are called active'
is "$(grep -c 'exportfs cannot write its table' /tmp/screen) $(warnings) $(marker)" '1 0 refresh' '...and says why, and the marker stays'
rm /tmp/exportfs.locked
echo "exportfs: can't open /var/lib/nfs/etab.tmp for writing" > /tmp/exportfs.says
touch /tmp/exportfs.stuck
install /images
is "$? $(grep -c 'exportfs cannot write its table' /tmp/screen) $(marker)" '1 1 refresh' 'the same when the new table cannot be written'
rm /tmp/exportfs.says /tmp/exportfs.stuck
install /images
is "$? $(shared /images)$(marker)" '0 2' 'it is not locked any more: the next run exports the share'

echo '== a run is stopped =='
stopped exportfs -ra /srv/other
is "$(shared /srv/other) $(stat -c '%U %a' "$MARKER" 2>/dev/null)" '0 root 600' 'the server does not have the new file, and a marker of root says so'
install /srv/other
is "$? $(shared /srv/other)$(marker)" '0 2' 'the next run has nothing to write, and it refreshes'
# FOG's lines are there, but the server has not read the last change.
(umask 077; echo refresh > "$MARKER")
install /srv/other
is "$? $(refreshes) $(services)$(marker)" '0 1 ' 'the marker alone is a reason to refresh, not to restart'
install /srv/other
is "$? $(refreshes)" '0 0' '...once'
# The strip of /etc/exports is the first change of an export file.
printf '/srv/other *(ro,fsid=0)\n/admin *(ro)\n' > /etc/exports
mv() { [[ ${*: -1} != /etc/exports || ! -e $MARKER ]] || echo 'the marker was first' >> /tmp/calls; command mv "$@"; }
install /srv/other
unset -f mv
is "$(grep -c 'the marker was first' /tmp/calls)" 1 'the marker is written before /etc/exports changes'
: > /etc/exports
install /images
: > /tmp/exportfs.table
: > /var/lib/nfs/etab
install /images
is "$? $(refreshes) $(shared /images)$(marker)" '0 1 2' 'the server lost the lines without a marker: the run refreshes'

echo '== a run is stopped before the restart of the NFS server =='
rm /etc/nfs.conf.d/fog-nfs.conf
stopped systemctl restart /images
is "$(marker)" restart 'the marker says that a restart is due'
install /srv/other
is "$? $(services) $(shared /srv/other)$(marker)" '0 restart nfs-server, 2' 'the next run restarts the NFS server, also when its exports change'
install /srv/other
is "$? $(services)" '0 ' '...once'
rm /etc/nfs.conf.d/fog-nfs.conf
touch /tmp/restart.fails
install /images
is "$? $(marker)" '0 restart' 'the restart fails and the old server runs on: the restart stays due'
rm /tmp/restart.fails
rm -f /tmp/exportfs.table /var/lib/nfs/etab
touch /tmp/exportfs.stuck
install /images
[[ $? -ne 0 ]] && ok 'the share is not exported after the restart: the installer stops' || bad 'the share is not exported after the restart: the installer goes on'
is "$(services)$(marker)" 'restart nfs-server,refresh' '...and the marker does not ask for a second restart'
rm /tmp/exportfs.stuck
install /images
is "$? $(services)$(marker)" '0 ' 'the next run does not restart'

echo '== exportfs names the export of FOG =='
mkdir /srv/nodev
install /srv/nodev
[[ $? -ne 0 ]] && ok 'no dev folder: the installer stops, though the line is in the table' || bad 'no dev folder: the installer goes on'
is "$(shared /srv/nodev) $(warnings) $(grep -c "cannot use FOG's export: /srv/nodev or /srv/nodev/dev is missing or is not a folder" /tmp/screen)" '2 0 1' '...and it does not call the export active'
touch /srv/nodev/dev
echo refresh > "$MARKER"
install /srv/nodev
is "$? $(grep -c '/srv/nodev/dev is not a directory. Remote access will fail' /tmp/screen)" '1 1' '...and a file in its place is no dev folder'
# hint <message>: exportfs names the share, which works, and answers 1.
hint() {
    echo "exportfs: $1" > /tmp/exportfs.says
    echo refresh > "$MARKER"
    install /images
    is "$? $(warnings) $(grep -cF "$1" /tmp/screen) $(marker)" '0 1 1 ' "a warning, and the installer goes on: $1"
    rm /tmp/exportfs.says
}
hint '/images does not support NFS export'
hint 'No options for /images *: suggest *(sync) to avoid warning'
hint 'No host name given with /images (rw), suggest *(rw) to avoid warning'
printf '%s *(ro)\n' /srv/other2 /srv/other/gone > /etc/exports
install /srv/other
is "$? $(warnings)" '0 1' 'a longer path of the administrator is another folder'
: > /etc/exports
install /images
is "$? $(marker)" '0 ' 'no marker is left'
echo '/images *(rw,sync,no_subtree_check)' > /etc/exports.d/zz-site.exports
rm -f /tmp/exportfs.table /var/lib/nfs/etab
install /images
is "$? $(warnings) $(marker)" '0 1 ' 'a second line of the administrator for the share is a warning, and the installer goes on'
grep -q 'duplicated export entries' /tmp/screen && ok '...and the screen shows it' || bad '...but the screen does not show it'
rm /etc/exports.d/zz-site.exports
install /images

echo '== rpcbind does not run =='
# case <name>: NFS runs, and rpcbind does not. A new rpcbind knows no service.
restarts() {
    rm -f /tmp/active/rpcbind
    install /images
    is "$? $(services)" "0 start rpcbind,restart $2," "$1: NFS starts again after rpcbind, so that it registers"
    install /images
    is "$? $(services)" '0 ' "$1: rpcbind runs, so nothing starts again"
}
restarts systemd nfs-server
systemctl=no
nfsservice=nfs
touch /tmp/active/nfs
FOG_os_id=1
restarts 'Red Hat without systemd' nfs
FOG_os_id=3
restarts OpenRC nfs

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || { sed 's/^/  screen  /' /tmp/screen; exit 1; }
exit 0
