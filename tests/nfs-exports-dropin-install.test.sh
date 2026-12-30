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

echo '== a run that changes nothing =='
install /images
is "$? $(services)" '0 start rpcbind,start nfs-server,' 'the first run starts the services'
is "$(cut -d ' ' -f 1 /tmp/exportfs.table | tr '\n' ' ')" '/images /images/dev ' '...and exports the image share'
install /images
is "$? $(services)" '0 ' 'the next run does not start, stop or restart a service'
is "$(cat /tmp/calls)" '' '...and does not touch the exports'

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
touch /tmp/exportfs.no-table
install /images
[[ $? -ne 0 ]] && ok 'no table at all: the exit code decides' || bad 'no table at all: the fault is lost'
# The lines of nfs-utils in etab: a tab, and the options in another order.
printf '%s\t*(ro,sync,wdelay,hide,fsid=0,sec=sys,ro)\n' /srv/other /srv/other/dev > /var/lib/nfs/etab
install /srv/other
is "$? $(warnings)" '0 1' 'the file of the table is read'
rm /tmp/exportfs.no-table /var/lib/nfs/etab
: > /etc/exports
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
