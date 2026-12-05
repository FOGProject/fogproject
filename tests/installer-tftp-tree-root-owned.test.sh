#!/bin/bash
#
# Pins that root owns the TFTP tree and the storage account owns only the two
# directories U-Boot TFTP sync writes.
#
#   tests/installer-tftp-tree-root-owned.test.sh
#
# The installer runs as root and writes, deletes and copies all over
# $tftpdirdst. It used to hand the whole tree to the storage account, whose FTP
# credential is on every FOS client. That account could plant a symlink
# (default.ipxe -> /etc/shadow) and root would write through it. Now:
#
#   * _lockTftpTree closes the gate FIRST: the top directory becomes root-owned
#     and mode 700, so the storage account cannot traverse into the tree and
#     no later by-path walk can be raced. Then it removes each symlink root did
#     not make, removes each hard link to a file outside the tree (FOG's own
#     hard-link set, all inside the tree, is kept), and chowns the tree to root.
#   * configureTFTPandPXE calls _lockTftpTree before its first write into
#     $tftpdirdst, and reopens the top directory (chmod 755) as the LAST
#     operation on the tree.
#   * Neither configureTFTPandPXE nor _stageLocalSbChain chowns the tree to the
#     storage account any more. configureTFTPandPXE then creates pxelinux.cfg/
#     and fog-uboot/ and gives only those to the storage account, AFTER the
#     root chown.
#   * _signLocalIpxe prunes pxelinux.cfg/ and fog-uboot/, which stay
#     storage-owned and reachable once the gate is reopened.
#
# The functions are extracted from lib/common/functions.sh by awk and run on a
# temp tree. A non-root test cannot chown to root, so chown is a recording stub
# first on PATH (find -exec cannot call a shell function). chmod and find are
# thin wrappers that record the call and run the real command.
#
# Needs bash only. No network, no root, no install.
#
# Exit status 0 = pass, 1 = fail. FUNCS may be overridden to test a modified
# copy of functions.sh (the red-proof runs do).

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FUNCS="${FUNCS:-$(cd "$HERE/.." && pwd)/lib/common/functions.sh}"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

FAIL=0
ok() { echo "  ok    $1"; }
bad() { echo "  FAIL  $1"; FAIL=1; }

WORK="$(mktemp -d)" || { echo "ERROR: no temp dir" >&2; exit 1; }
trap 'rm -rf "$WORK"' EXIT

extract() {
    awk -v fn="$1" '$0 ~ "^" fn "\\(\\) \\{" { on = 1 } on { print } on && /^}/ { exit }' "$FUNCS"
}

LOCK_SRC=$(extract _lockTftpTree)
CONF_SRC=$(extract configureTFTPandPXE)
STAGE_SRC=$(extract _stageLocalSbChain)
SIGN_SRC=$(extract _signLocalIpxe)
REOPEN_SRC=$(extract _reopenTftpGate)
for pair in "_lockTftpTree:$LOCK_SRC" "configureTFTPandPXE:$CONF_SRC" "_stageLocalSbChain:$STAGE_SRC" "_signLocalIpxe:$SIGN_SRC" "_reopenTftpGate:$REOPEN_SRC"; do
    [[ -n ${pair#*:} ]] || bad "${pair%%:*} not found in $FUNCS"
done

# ---------------------------------------------------------------------------
# Behavior: _lockTftpTree on a temp tree.
# ---------------------------------------------------------------------------
# The outside files and the tree share one mktemp -d, so one filesystem: a hard
# link between them is possible.
TREE="$WORK/tftp"
OUTSIDE="$WORK/outside-target"
OUTSIDE_HL="$WORK/outside-hardlinked"
OUTSIDE_HL2="$WORK/outside-hardlinked-twice"
mkdir -p "$TREE/sub/deeper" "$TREE/pxelinux.cfg" "$TREE/dir with space"
echo keep > "$TREE/default.ipxe"
echo keep > "$TREE/sub/file.efi"
echo secret > "$OUTSIDE"
ln -s "$OUTSIDE" "$TREE/planted-link"
ln -s "$OUTSIDE" "$TREE/sub/deeper/nested-link"
ln -s "$WORK" "$TREE/dir-link"
# A hard link to a file outside the tree, one with a space in its path, and an
# outside file linked twice into the tree (link count 3, two names inside).
echo outside-data > "$OUTSIDE_HL"
ln "$OUTSIDE_HL" "$TREE/pxelinux.cfg/ext-hardlink"
echo outside-data2 > "$OUTSIDE_HL2"
ln "$OUTSIDE_HL2" "$TREE/dir with space/ext link"
ln "$OUTSIDE_HL2" "$TREE/sub/ext-twice"
# FOG's own set: two names inside the tree, nothing outside.
echo autoexec > "$TREE/autoexec.ipxe"
mkdir -p "$TREE/i386-efi"
ln "$TREE/autoexec.ipxe" "$TREE/i386-efi/autoexec.ipxe"
chmod 777 "$TREE" "$TREE/sub"
chmod 775 "$TREE/sub/deeper"

# What the checks read later. The order of calls is recorded, and the stub
# chown also records how many planted links were still present when it ran.
CALLS="$WORK/calls"
: > "$CALLS"
error_log="$WORK/error.log"
: > "$error_log"
REALFIND=$(command -v find)
REALCHMOD=$(command -v chmod)
mkdir -p "$WORK/bin"
cat > "$WORK/bin/chown" <<'STUB'
#!/bin/bash
present=0
for l in "$TREE/planted-link" "$TREE/sub/deeper/nested-link" "$TREE/dir-link"; do
    [[ -L $l ]] && present=$((present + 1))
done
echo "chown $* links_present=$present" >> "$CALLS"
exit 0
STUB
cat > "$WORK/bin/find" <<STUB
#!/bin/bash
echo "find \$*" >> "\$CALLS"
exec "$REALFIND" "\$@"
STUB
cat > "$WORK/bin/chmod" <<STUB
#!/bin/bash
echo "chmod \$*" >> "\$CALLS"
exec "$REALCHMOD" "\$@"
STUB
$REALCHMOD +x "$WORK/bin/chown" "$WORK/bin/find" "$WORK/bin/chmod"
export TREE CALLS
PATH="$WORK/bin:$PATH"
eval "$LOCK_SRC"
_lockTftpTree "$TREE" > "$WORK/lock.out"

# The gate closes first: chown then chmod 700 on the top directory, both before
# any find.
first=$(sed -n 1p "$CALLS")
second=$(sed -n 2p "$CALLS")
if [[ $first == "chown root:root $TREE/. "* && $second == "chmod 700 $TREE/." ]]; then
    ok "the first two actions are chown root:root and chmod 700 on the top directory, before any find"
else
    bad "the gate is not closed first (first: ${first:-none}; second: ${second:-none})"
fi
if [[ $(grep -n -m1 '^find ' "$CALLS" | cut -d: -f1) -gt 2 ]]; then
    ok "no find runs before the gate closes"
else
    bad "a find ran before the gate closed"
fi

# The admin sees removals on screen, not only in the error log.
if grep -qE "^ \* Removed [1-9][0-9]* link\(s\) from $TREE that could have been planted by another account" "$WORK/lock.out"; then
    ok "the lock prints how many links it removed, on screen"
else
    bad "the lock printed no removal count (saw: $(cat "$WORK/lock.out"))"
fi
# A root-owned file with no group or other write bit, linked from outside, is
# kept where fs.protected_hardlinks is 1: there only root (an admin) can make
# such a link. A non-root test cannot create a root-owned inode, so this one is
# a source check.
if printf '%s\n' "$LOCK_SRC" | grep -qF '$protected -eq 1' \
    && printf '%s\n' "$LOCK_SRC" | grep -qF '${owner[$id]} == 0' \
    && printf '%s\n' "$LOCK_SRC" | grep -qF '(8#${modes[$id]} & 8#022) == 0' \
    && printf '%s\n' "$LOCK_SRC" | grep -qF "protected_hardlinks"; then
    ok "an outside hard link is kept only if root-owned, not go-writable, and fs.protected_hardlinks is 1"
else
    bad "the keep rule for outside hard links is missing or lacks the owner or write-bit test"
fi

# Every directory under the top is closed (chown -h root, chmod go-w), one at a
# time, before the first sweep: a session already inside cannot plant a link
# after a sweep for the chown -R to make root's.
dirpass=$(grep -n -m1 '^find .*-mindepth 1 -type d -exec chown -h root:root {} ; -exec chmod go-w {} ;' "$CALLS" | cut -d: -f1)
sweep=$(grep -n -m1 '^find .*-type l ! -uid 0' "$CALLS" | cut -d: -f1)
subchown=$(grep -n -m1 "^chown -h root:root $TREE/sub " "$CALLS" | cut -d: -f1)
if [[ -n $dirpass && -n $sweep && -n $subchown && $dirpass -lt $subchown && $subchown -lt $sweep ]]; then
    ok "each directory is closed (chown -h, chmod go-w) before the symlink sweep"
else
    bad "the directories are not closed before the sweeps (dirpass=$dirpass sub=$subchown sweep=$sweep)"
fi

# The flag that lets the EXIT trap reopen the tree is the lock's last
# statement: set earlier, an exit inside the lock would reopen a tree that is
# not clean yet.
if [[ $(printf '%s\n' "$LOCK_SRC" | grep -v '^[[:space:]]*#' | tail -n 2 | head -n 1) == '    _tftpGateClosed="$dir"' ]]; then
    ok "_tftpGateClosed is set as the last statement of _lockTftpTree"
else
    bad "_tftpGateClosed is not the last statement of _lockTftpTree"
fi

# The top directory stays closed: _lockTftpTree does not reopen it.
if [[ $(stat -c %a "$TREE") == 700 ]]; then
    ok "the top directory is still mode 700 after the lock (the caller reopens it)"
else
    bad "the top directory is mode $(stat -c %a "$TREE"), not 700"
fi

# _reopenTftpGate: the EXIT trap and the end of configureTFTPandPXE both call
# it. It reopens only a tree whose lock completed, and only once.
eval "$REOPEN_SRC"
_reopenTftpGate
if [[ $(stat -c %a "$TREE") == 755 && -z $_tftpGateClosed ]]; then
    ok "_reopenTftpGate reopens the tree the lock closed (mode 755) and clears the flag"
else
    bad "_reopenTftpGate left mode $(stat -c %a "$TREE"), flag '${_tftpGateClosed}'"
fi
mkdir -p "$WORK/notlocked" && chmod 700 "$WORK/notlocked"
_reopenTftpGate
if [[ $(stat -c %a "$WORK/notlocked") == 700 ]]; then
    ok "_reopenTftpGate is a no-op when no lock completed"
else
    bad "_reopenTftpGate changed a directory no lock closed"
fi
chmod 700 "$TREE"

# The recursive chown runs after both sweeps: every planted symlink is gone when
# it runs, and its call comes after the last find (the hard-link sweep).
rchown=$(grep 'chown -R root:root' "$CALLS" | head -n1)
rchown_at=$(grep -n 'chown -R root:root' "$CALLS" | head -n1 | cut -d: -f1)
lastfind_at=$(grep -n '^find ' "$CALLS" | tail -n1 | cut -d: -f1)
if [[ $rchown == *"links_present=0"* && $rchown == *"$TREE"* \
    && -n $rchown_at && -n $lastfind_at && $rchown_at -gt $lastfind_at ]]; then
    ok "the recursive chown -R root:root runs after the symlink and hard-link sweeps"
else
    bad "the recursive chown did not run after both sweeps (chown at ${rchown_at:-none}, last find at ${lastfind_at:-none}; saw: ${rchown:-no chown -R call})"
fi
if grep -q "^chmod -R go-w $TREE\$" "$CALLS"; then
    ok "the whole tree gets chmod -R go-w"
else
    bad "no chmod -R go-w on the tree"
fi

# Directory chmod is the real one: group/other write bits are gone.
perm_bad=0
while IFS= read -r d; do
    p=$(stat -c %a "$d")
    [[ ${p:1:1} =~ [2367] || ${p:2:1} =~ [2367] ]] && perm_bad=1
done < <(find "$TREE" -type d)
if [[ $perm_bad -eq 0 ]]; then
    ok "every directory lost its group and other write bits"
else
    bad "a directory is still group or other writable"
fi

# The sweep removes the links this user owns (not uid 0) and nothing they point at.
if [[ ! -L $TREE/planted-link && ! -L $TREE/sub/deeper/nested-link && ! -L $TREE/dir-link ]]; then
    ok "symlinks root did not create are removed, nested ones and a directory link included"
else
    bad "a planted symlink survived the sweep"
fi
if [[ -f $OUTSIDE && $(cat "$OUTSIDE") == secret && -d $WORK ]]; then
    ok "what a removed symlink pointed at is untouched"
else
    bad "the sweep touched a symlink target"
fi
if [[ -f $TREE/default.ipxe && -f $TREE/sub/file.efi ]]; then
    ok "regular files are kept"
else
    bad "a regular file was removed"
fi
if grep -q "WARNING: removed the symlink $TREE/planted-link" "$error_log"; then
    ok "each removed symlink is logged to \$error_log with a WARNING"
else
    bad "no WARNING line for the removed symlink in error_log"
fi

# Hard links to files outside the tree.
if [[ ! -e $TREE/pxelinux.cfg/ext-hardlink && ! -e "$TREE/dir with space/ext link" && ! -e $TREE/sub/ext-twice ]]; then
    ok "hard links to files outside the tree are removed, one with a space in its path and one linked twice included"
else
    bad "an external hard link survived the lock"
fi
if [[ $(cat "$OUTSIDE_HL" 2>/dev/null) == outside-data && $(cat "$OUTSIDE_HL2" 2>/dev/null) == outside-data2 ]]; then
    ok "the files outside the tree that the removed hard links pointed at are untouched"
else
    bad "an outside file was damaged or removed"
fi
if grep -q "WARNING: removed $TREE/pxelinux.cfg/ext-hardlink" "$error_log"; then
    ok "each removed hard link is logged to \$error_log with a WARNING"
else
    bad "no WARNING line for the removed hard link in error_log"
fi
if [[ -f $TREE/autoexec.ipxe && -f $TREE/i386-efi/autoexec.ipxe && $TREE/autoexec.ipxe -ef $TREE/i386-efi/autoexec.ipxe ]]; then
    ok "a hard-link pair with every name inside the tree is kept, still linked"
else
    bad "FOG's own internal hard-link pair was removed or broken"
fi

# A path that is not a directory is not an error and runs nothing.
: > "$CALLS"
_lockTftpTree "$WORK/does-not-exist"
if [[ ! -s $CALLS ]]; then
    ok "a missing directory is a no-op"
else
    bad "a missing directory ran chown"
fi

# ---------------------------------------------------------------------------
# Behavior: _signLocalIpxe must never reach into the two storage-owned
# directories. sbsign/sbverify are stubs that record what they were asked to
# sign.
# ---------------------------------------------------------------------------
SROOT="$WORK/signroot"
mkdir -p "$SROOT/pxelinux.cfg" "$SROOT/fog-uboot" "$SROOT/secureboot" \
    "$SROOT/secureboot-local" "$SROOT/sub"
for f in a.efi sub/e.efi pxelinux.cfg/b.efi fog-uboot/c.efi secureboot/d.efi secureboot-local/f.efi; do
    echo pe > "$SROOT/$f"
done
SIGNED="$WORK/signed"
: > "$SIGNED"
cat > "$WORK/bin/sbsign" <<'STUB'
#!/bin/bash
# The input is the last argument, the output follows --output.
out=""
while [[ $# -gt 1 ]]; do
    [[ $1 == --output ]] && out="$2"
    shift
done
echo "$1" >> "$SIGNED"
cp "$1" "$out"
STUB
printf '#!/bin/bash\nexit 1\n' > "$WORK/bin/sbverify"
$REALCHMOD +x "$WORK/bin/sbsign" "$WORK/bin/sbverify"
export SIGNED
PKI_sb_codesign_key=key
PKI_sb_codesign_cert=cert
PKI_sb_ca_cert=""
tftpdirdst="$SROOT/"
_secureBootCertPem() { echo cert; }
_secureBootAnchorPem() { echo anchor; }
_restampIpxeManifest() { :; }
dots() { :; }
eval "$SIGN_SRC"
_signLocalIpxe >/dev/null
signed_list=$(sort "$SIGNED" | sed "s#^$SROOT/##" | tr '\n' ' ')
if [[ $signed_list == "a.efi sub/e.efi " ]]; then
    ok "_signLocalIpxe signs only the root and ordinary subdirectories, not pxelinux.cfg/, fog-uboot/, secureboot/ or secureboot-local/"
else
    bad "_signLocalIpxe signed: ${signed_list:-nothing}"
fi

# ---------------------------------------------------------------------------
# Static: the call sites.
# ---------------------------------------------------------------------------
lockline=$(printf '%s\n' "$CONF_SRC" | grep -n '^    _lockTftpTree "\$tftpdirdst"$' | head -n1 | cut -d: -f1)
# The first line that writes into, deletes from or copies within the tree.
# The mkdir of a MISSING top directory is exempt: there is nothing in it to
# lock, and its parent is root's.
firstwrite=$(printf '%s\n' "$CONF_SRC" | grep -n 'tftpdirdst' | grep -v '_lockTftpTree\|^[0-9]*:[[:space:]]*#' \
    | grep -v '\[\[ ! -d \${tftpdirdst} \]\] && mkdir -p \$tftpdirdst' | head -n1 | cut -d: -f1)
if [[ -n $lockline && -n $firstwrite && $lockline -lt $firstwrite ]]; then
    ok "configureTFTPandPXE calls _lockTftpTree before its first use of \$tftpdirdst"
else
    bad "_lockTftpTree is not called before the first use of \$tftpdirdst (lock=$lockline first=$firstwrite)"
fi

if printf '%s\n' "$CONF_SRC" | grep -q 'chown -R \${SVC_user} \$tftpdirdst'; then
    bad "configureTFTPandPXE still chowns the tree to the storage account"
else
    ok "configureTFTPandPXE does not chown the tree to the storage account"
fi
if printf '%s\n' "$CONF_SRC" | grep -q '^    chown -R root:root \$tftpdirdst'; then
    ok "configureTFTPandPXE chowns the tree to root"
else
    bad "configureTFTPandPXE does not chown the tree to root"
fi
if printf '%s\n' "$STAGE_SRC" | grep -q 'chown -R \${SVC_user} "\$live"'; then
    bad "_stageLocalSbChain still chowns secureboot-local/ to the storage account"
else
    ok "_stageLocalSbChain does not chown secureboot-local/ to the storage account"
fi
if printf '%s\n' "$STAGE_SRC" | grep -q 'chown -R root:root "\$live"'; then
    ok "_stageLocalSbChain chowns secureboot-local/ to root"
else
    bad "_stageLocalSbChain does not chown secureboot-local/ to root"
fi

# The U-Boot directories go to the storage account after the root chown AND
# after both by-path chmod walks: once it owns them, a session already inside
# could swap a file for a link under a find -exec chmod.
rootchown=$(printf '%s\n' "$CONF_SRC" | grep -n '^    chown -R root:root \$tftpdirdst' | head -n1 | cut -d: -f1)
filewalk=$(printf '%s\n' "$CONF_SRC" | grep -n 'find \$tftpdirdst ! -type d ! -type l -exec chmod 655' | head -n1 | cut -d: -f1)
ubootstep=$(printf '%s\n' "$CONF_SRC" | grep -n 'for uboot_dir in pxelinux.cfg fog-uboot' | head -n1 | cut -d: -f1)
svcchown=$(printf '%s\n' "$CONF_SRC" | grep -n 'chown -R \${SVC_user}:\${SVC_user} "\${tftpdirdst%/}/\$uboot_dir/\."' | head -n1 | cut -d: -f1)
if [[ -n $rootchown && -n $filewalk && -n $ubootstep && -n $svcchown \
    && $rootchown -lt $filewalk && $filewalk -lt $ubootstep && $ubootstep -lt $svcchown ]]; then
    ok "pxelinux.cfg/ and fog-uboot/ go to the storage account after the root chown and both chmod walks"
else
    bad "the U-Boot directory step is missing or before the chmod walks (root=$rootchown walk=$filewalk step=$ubootstep svc=$svcchown)"
fi

# The installer's EXIT trap reopens the tree before anything else, so a callee
# that exits inside the locked window cannot leave it at 700.
INSTALLER="${INSTALLER:-$HERE/../bin/installfog.sh}"
if grep -q "^trap '_exitrc=\$?; _reopenTftpGate; offerRevert \$_exitrc' EXIT\$" "$INSTALLER"; then
    ok "installfog.sh's EXIT trap calls _reopenTftpGate and keeps the exit status for offerRevert"
else
    bad "installfog.sh's EXIT trap does not call _reopenTftpGate"
fi

# The storage account must still own nothing else under $tftpdirdst.
if printf '%s\n' "$CONF_SRC" | grep 'SVC_user' | grep -v 'uboot_dir\|webdirdest\|^[[:space:]]*#' | grep -q 'tftpdirdst'; then
    bad "configureTFTPandPXE gives something else under \$tftpdirdst to the storage account"
else
    ok "nothing else under \$tftpdirdst goes to the storage account"
fi

# No return or exit in this function's own body between the lock and the
# reopen. The download and the iPXE build, which can fail, run before the lock.
# A callee that exits is covered by the EXIT trap (checked above).
reopen=$(printf '%s\n' "$CONF_SRC" | grep -n '^    _reopenTftpGate$' | head -n1 | cut -d: -f1)
if [[ -n $lockline && -n $reopen ]] \
    && ! printf '%s\n' "$CONF_SRC" | sed -n "${lockline},${reopen}p" \
        | grep -v '^[[:space:]]*#' | grep -qE '(^|[;&|[:space:]])(return|exit)([[:space:]]|$)'; then
    ok "no return or exit between the lock and the reopen"
else
    bad "a return or exit sits between the lock and the reopen, or one is missing (lock=$lockline reopen=$reopen)"
fi

# The reopen: _reopenTftpGate, after setSELinuxContext, and no later command
# that changes the tree.
selinux=$(printf '%s\n' "$CONF_SRC" | grep -n 'setSELinuxContext "\$tftpdirdst"' | head -n1 | cut -d: -f1)
if [[ -n $reopen && -n $selinux && $reopen -gt $selinux ]]; then
    ok "configureTFTPandPXE calls _reopenTftpGate after setSELinuxContext"
else
    bad "the reopen is missing or before setSELinuxContext (reopen=$reopen selinux=$selinux)"
fi
after=$(printf '%s\n' "$CONF_SRC" | tail -n +$((reopen + 1)) \
    | grep -v '^[[:space:]]*#' | grep -E '(chown|chmod|rm|mv|cp|ln|mkdir|find|touch|tee)[[:space:]].*tftpdirdst|>[[:space:]]*"?\$?\{?tftpdirdst' || true)
if [[ -n $reopen && -z $after ]]; then
    ok "nothing after the reopen changes the TFTP tree"
else
    bad "the reopen is not the last tree operation (after it: ${after:-reopen missing})"
fi
# The directory walk must skip the top directory, or it reopens it early.
if printf '%s\n' "$CONF_SRC" | grep -q 'find \$tftpdirdst -mindepth 1 -type d -exec chmod 755'; then
    ok "the directory chmod walk skips the top directory (-mindepth 1), so the gate stays closed until the reopen"
else
    bad "a directory walk can chmod the top directory to 755 before the reopen"
fi

exit $FAIL
