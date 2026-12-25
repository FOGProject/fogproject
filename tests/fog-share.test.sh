#!/bin/bash
#
# bin/fog-share.sh: the read-only SMB and NFS shares (#3808).
#
#   tests/fog-share.test.sh
#
# The script opens files to the network, so this pins what it refuses, the
# exact text it writes for Samba and for exportfs, and that a failure at any
# step leaves the files as they were. The real script runs against a scratch
# tree. testparm, exportfs, systemctl and smbcontrol are stubs: the testparm
# stub follows include lines and prints the layout of the real one.
#
# No root, no Samba, no NFS, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
script="$root/bin/fog-share.sh"
work=$(readlink -f "$(mktemp -d /tmp/fog-share.XXXXXX)")
trap 'rm -rf "$work"' EXIT

pass=0
fail=0
ok()  { pass=$((pass + 1)); }
bad() { fail=$((fail + 1)); printf '  FAIL  %s\n' "$1"; [[ -z ${2:-} ]] || printf '        %s\n' "$2"; }
is()  { [[ $1 == "$2" ]] && ok || bad "$3" "expected '$2', got '$1'"; }
has() { [[ $1 == *"$2"* ]] && ok || bad "$3" "no '$2' in: $1"; }

# --- the stubs ---------------------------------------------------------------
mkdir "$work/bin"
export STUB="$work/stub"
cat > "$work/bin/testparm" <<'EOF'
#!/bin/bash
param="" file=""
for a in "$@"; do
    case $a in --parameter-name=*) param=${a#*=} ;; -*) ;; *) file=$a ;; esac
done
expand() {
    local l
    while IFS= read -r l || [[ -n $l ]]; do
        if [[ $l =~ ^[[:space:]]*include[[:space:]]*=[[:space:]]*(.*)$ ]]; then
            [[ -f ${BASH_REMATCH[1]} ]] && expand "${BASH_REMATCH[1]}"
        else
            printf '%s\n' "$l"
        fi
    done < "$1"
}
if [[ -n $param ]]; then echo Never; exit 0; fi
echo "Load smb config files from $file" >&2
[[ -e $STUB/testparm-hides && $file == *.tmp.* ]] && exec cat "$STUB/testparm-hides"
if [[ -e $STUB/testparm-fails ]]; then echo "Error loading services." >&2; exit 1; fi
expand "$file" | awk '
    /^[ \t]*([#;]|$)/ { next }
    /^\[.*\]$/ { s = $0; if (!(s in body)) { order[++n] = s; body[s] = "" } next }
    /=/ { sub(/^[ \t]+/, ""); sub(/[ \t]+$/, ""); if ($0 !~ /=$/) { sub(/= yes$/, "= Yes"); sub(/= no$/, "= No"); body[s] = body[s] "\t" $0 "\n" } next }
    { bad = 1 }
    END { if (bad) exit 1; print "# Global parameters"; for (i = 1; i <= n; i++) printf "%s\n%s\n\n", order[i], body[order[i]] }' || exit 1
echo "Loaded services file OK." >&2
EOF
# Keeps its table in the etab file, in the format of the real one. As the real
# one, -ra answers 1 when the folder of any export is missing.
cat > "$work/bin/exportfs" <<'EOF'
#!/bin/bash
echo "exportfs $*" >> "$STUB/log"
etab=$FOG_SHARE_NFS_ETAB rc=0
case "$1" in
    -ra)
        [[ -e $STUB/exportfs-fails ]] && { echo "exportfs: broken" >&2; exit 1; }
        [[ -e $STUB/etab-stuck ]] && exit 0
        : > "$etab"
        while read -r path clients; do
            [[ $path == /* ]] || continue
            [[ -d ${path//\\040/ } ]] || { echo "exportfs: Failed to stat ${path//\\040/ }: No such file or directory" >&2; rc=1; continue; }
            for c in $clients; do printf '%s\t%s(rw,sync,%s,sec=sys)\n' "$path" "${c%%(*}" "$(sed 's/^[^(]*(//; s/)$//' <<< "$c")" >> "$etab"; done
        done < <(cat "$FOG_SHARE_NFS_CONF" "${FOG_SHARE_NFS_SHARES%/*}"/*.exports)
        exit "$rc" ;;
    -u)
        [[ -e $STUB/unexport-fails ]] && exit 1
        path=${2#*:/}; client=${2%%:/*}; client=${client/\[/}; client=${client/\]/}
        path="/${path// /\\040}"
        P="$path" C="$client(" awk 'index($0, ENVIRON["P"] "\t" ENVIRON["C"]) != 1' "$etab" > "$etab.new"; cat "$etab.new" > "$etab"; rm "$etab.new" ;;
esac
EOF
cat > "$work/bin/systemctl" <<'EOF'
#!/bin/bash
echo "systemctl $*" >> "$STUB/log"
case "$1" in
    is-active) [[ ! -e $STUB/samba-stopped && ! -e $STUB/other-unit && $3 == smb ]] ;;
    reload) [[ ! -e $STUB/reload-fails ]] ;;
esac
EOF
# Samba runs unless samba-stopped is there. With other-unit no unit that the
# script names is active, as on a domain controller (samba-ad-dc).
cat > "$work/bin/smbcontrol" <<'EOF'
#!/bin/bash
echo "smbcontrol $*" >> "$STUB/log"
[[ ! -e $STUB/samba-stopped && ! -e $STUB/smbcontrol-fails ]] || exit 1
[[ $2 != reload-config || ! -e $STUB/reload-fails ]]
EOF
printf '#!/bin/bash\n[[ ! -e $STUB/samba-stopped ]]\n' > "$work/bin/pgrep"
printf '#!/bin/bash\nexit 0\n' > "$work/bin/smbd"
# As the flock of BusyBox: no -w, and the status 1 for an error too.
cat > "$work/bin/flock" <<'EOF'
#!/bin/bash
[[ -e $STUB/flock-fails ]] && { echo "flock: Bad file descriptor" >&2; exit 1; }
[[ $1 == -n ]] || { echo "flock: invalid option -- '${1#-}'" >&2; exit 1; }
exec /usr/bin/flock "$@"
EOF
# Fails from call number $STUB/mv-fails on.
cat > "$work/bin/mv" <<'EOF'
#!/bin/bash
if [[ -s $STUB/mv-fails ]]; then
    n=$(cat "$STUB/mv-fails")
    [[ $n -gt 1 ]] || { echo "mv: No space left on device" >&2; exit 1; }
    echo $((n - 1)) > "$STUB/mv-fails"
fi
exec /usr/bin/mv "$@"
EOF
cat > "$work/bin/getent" <<'EOF'
#!/bin/bash
case "$1 $2" in
    "passwd toor") echo "toor:x:0:0::/root:/bin/sh"; exit 0 ;;
    "group admins0") echo "admins0:x:0:"; exit 0 ;;
esac
exec /usr/bin/getent "$@"
EOF
# Not the tools of the box that runs the test.
printf '#!/bin/bash\nexit 0\n' > "$work/bin/restorecon"
printf '#!/bin/bash\necho Enforcing\n' > "$work/bin/getenforce"
printf '#!/bin/bash\necho "$1 --> off"\n' > "$work/bin/getsebool"
chmod +x "$work/bin/"*
export PATH="$work/bin:$PATH"

# --- the scratch server --------------------------------------------------------
smbconf='# the file of the administrator
[global]
	workgroup = SAMBA
	hosts deny = 10.9.9.9
[My Data]
	path = /srv/x'
newServer() {
    rm -rf "$work/s" "$STUB"
    mkdir -p "$STUB" "$work/s/etc/samba" "$work/s/etc/exports.d" "$work/s/systemd" \
        "$work/s/opt/fog/snapins" "$work/s/www/fog" "$work/s/keys" "$work/s/backups/fogDBbackups" \
        "$work/s/capture" "$work/s/git/sub" "$work/s/pool/data" "$work/s/data/media" "$work/s/data/my files" \
        "$work/s/images/"{media,dev/x,dev-https,postdownloadscripts,Dev,win10/sub,deep/a/b,secret/ssl}
    S="$work/s"
    ln -s git "$S/gitlink"
    touch "$S/images/.mntcheck" "$S/images/win10/d1p2.img.000" "$S/images/deep/a/b/d1.mbr" "$S/images/secret/ssl/.srvprivate.key"
    printf '%s\n' "$smbconf" > "$S/etc/samba/smb.conf"
    chmod 640 "$S/etc/samba/smb.conf"
    printf '%s *(ro,fsid=0)\n' "$S/images" > "$S/etc/exports.d/fog.exports"
    printf '# pools\n%s *(ro,fsid=2)\n%s/dev *(rw,fsid=3)\n' "$S/pool" "$S/pool" > "$S/etc/exports.d/fog-pools.exports"
    printf '%s 10.1.1.1(rw,fsid=1000)\n' "$S/data/my\\040files" > "$S/etc/exports"
    printf "fogprogramdir='%s'\n" "$S/opt/fog" > "$S/fog.conf"
    cat > "$S/opt/fog/.fogsettings" <<EOF
STORAGE_image_share_path='$S/images/'
storageLocationCapture='$S/capture'
WEB_docroot='$S/www/'
WEB_root='/fog/'
DB_backup_path='$S/backups/'
DB_password='hunter2-never-printed'
PKI_web_vhost_key='$S/keys/web.key'
FOG_git_path='$S/gitlink'
name='clobbered' path='clobbered' networks='clobbered'
EOF
    export FOG_SHARE_SMB_CONF="$S/etc/samba/smb.conf" FOG_SHARE_SMB_SHARES="$S/etc/samba/fog-shares.conf"
    export FOG_SHARE_NFS_CONF="$S/etc/exports" FOG_SHARE_NFS_SHARES="$S/etc/exports.d/fog-shares.exports"
    export FOG_SHARE_NFS_ETAB="$S/etab" FOG_SHARE_LOCK_WAIT=30
    unset FOG_SHARE_MOUNTINFO
    export FOG_SHARE_LOCK="$S/lock" FOG_SHARE_FOG_CONF="$S/fog.conf" FOG_SHARE_SYSTEMD_DIR="$S/systemd"
    unset fogprogramdir
}
# Run the script as root would. The scratch tree is in /tmp, so /tmp is taken
# off the list of refused folders; systemPath below uses the full list.
run() {
    out=$(
        . "$script"
        requireRoot() { :; }
        SYSTEM_FOLDERS=("${SYSTEM_FOLDERS[@]/#\/tmp/\/nonexistent}")
        main "$@" 2>&1
    )
    rc=$?
}
systemPath() {
    out=$( . "$script"; requireRoot() { :; }; main add smb x "$1" --guest 2>&1)
    rc=$?
}
etab() { sed 's/(.*fsid=/ /; s/,.*//' "$S/etab"; }
state() { (cd "$S/etc" && find . -type f | sort | while IFS= read -r f; do echo "$f $(stat -c %a "$f")"; cat "$f"; done); }
# The command fails with text $1 and changes no file in etc.
refused() {
    local want="$1" before
    shift
    before=$(state)
    run "$@"
    [[ $rc -ne 0 ]] && ok || bad "refused: $(printf '%q ' "$@")" "it exited 0: $out"
    has "$out" "$want" "message of: $(printf '%q ' "$@")"
    is "$(state)" "$before" "no file changes after: $(printf '%q ' "$@")"
}

# --- root, help, no installation -------------------------------------------------
newServer
if [[ $EUID -ne 0 ]]; then
    out=$(bash "$script" list 2>&1); rc=$?
    is "$rc" 1 "a user who is not root is refused"
    has "$out" "Run this as root" "the message says root"
fi
bash "$script" --help > /dev/null; is "$?" 0 "--help works without root"
run list; is "$out" "There are no shares." "list with none"
rm "$S/opt/fog/.fogsettings"
refused ".fogsettings is missing" add smb media "$S/data/media" --guest

# --- arguments ----------------------------------------------------------------------
newServer
media="$S/data/media"
refused "needs --users or --guest" add smb media "$media"
refused "not the two together" add smb media "$media" --users a --guest
refused "needs --network" add nfs media "$media"
refused "NFS has no sign-in" add nfs media "$media" --users a --network 10.0.0.0/8
refused "Unknown option" add smb media "$media" --guest --writable
for n in '*' 0.0.0.0/0 10.0.0.0/0 0.0.0.0/1 128.0.0.0/1 ::/0 ::ffff:0:0/96 ::ffff:a00:0/104 0:0:0:0:0:ffff::/96 0:0:0:0:0:FFFF:a00:0/104 0::/8 ::/64 0:0::0/0 2000::/3 10.0.0.0 10.0.0/24 \
    10.0.0.256/24 10.0.0.0/33 010.0.0.0/8 fd00:::/8 fd00::1::/64 fd00:1/64 fd00::12345/64 '10.0.0.0/8(rw)' \
    '10.0.0.0/8 *' $'10.0.0.0/8\n*' "" example.org; do
    refused "" add nfs media "$media" --network "$n"
    refused "" add smb media "$media" --guest --network "$n"
done
for n in ::1/128 ::a:b/112 fd00::/8 fe80::/10 2001:db8:1:2:3:4:5:6/128 1::/16 10.0.0.0/8 10.0.5.7/32; do
    out=$( . "$script"; checkNetwork "$n" 2>&1) && ok || bad "the network $n is accepted" "$out"
done
for n in "" . -x 'a b' $'a\n[global]' $'a\n' 'a"' 'a]' 'a%u' 'a$' 'print$' 'IPC$' 'a/b' 'a#' 'é' "$(printf 'a%.0s' {1..65})"; do
    refused "The name can hold only" add smb "$n" "$media" --guest
done
for n in global HOMES printers; do refused "Samba uses the name" add smb "$n" "$media" --guest; done
for n in "" , a, ',a' 'a b' 'a%u' $'a\nguest ok = yes' '&grp' 'DOM\' root 'a,root' ROOT @root @Root 'DOM\root' 'a,DOM\Root' toor TOOR 'DOM\toor' @admins0 '@DOM\admins0' 0 +staff '@+staff' '@' 'a#b' 'a"'; do
    refused "--users" add smb media "$media" --users "$n"
done
refused "already has a share" add smb mydata "$media" --guest

# --- folders ----------------------------------------------------------------------------
for p in / /etc /etc/ssh /usr /usr/share /usr/../etc /proc /sys /dev /run /tmp /bin /lib /home /var /var/lib /var/log; do
    [[ -d $p ]] || continue
    systemPath "$p"
    [[ $rc -ne 0 && $out == *Error* ]] && ok || bad "system folder $p is refused" "$out"
done
ln -s /etc "$S/data/etc-link"
systemPath "$S/data/etc-link"
has "$out" "/etc is a system folder" "a link to a system folder is resolved first"

refused "Give the full path" add smb media data/media --guest
refused "There is no folder" add smb media "$S/data/none/x" --guest
touch "$S/data/file"
refused "is not a folder" add smb media "$S/data/file" --guest
for n in $'a\nb' $'a\n' 'a"b' 'a\b' 'a\' 'a%u' 'a#b' 'a;b' 'a$b' 'a*' "a'b" 'é' $'a\tb'; do
    mkdir -p "$S/data/$n"
    refused "character that a share cannot use" add smb media "$S/data/$n" --guest
    ln -sfn "$S/data/$n" "$S/data/tolink"
    refused "character that a share cannot use" add nfs media "$S/data/tolink" --network 10.0.0.0/8
done
mkdir -p "$S/data/a" "$S/data/end " "$S/data/ start/x" "$S/data/.hid/x"
refused "starts or ends with a space" add smb media "$S/data/end " --guest
refused "starts or ends with a space" add smb media "$S/data/ start/x" --guest
refused "hidden folder" add smb media "$S/data/.hid/x" --guest
for p in opt/fog opt opt/fog/snapins www www/fog keys capture git git/sub backups/fogDBbackups; do
    refused "FOG keeps for itself" add smb media "$S/$p" --guest
done
refused "FOG keeps for itself" add smb media "$S/backups" --guest
rmdir "$S/backups/fogDBbackups"
refused "holds the backups" add smb media "$S/backups" --guest
mkdir "$S/backups/fog_web_1.8.BACKUP"
refused "holds the backups" add smb media "$S/backups/fog_web_1.8.BACKUP" --guest
refused "image store" add smb media "$S/images" --guest
refused "image store" add smb media "$S/pool" --guest
for p in dev dev/x dev-https postdownloadscripts Dev; do
    refused "FOG works with in the image store" add smb media "$S/images/$p" --guest
done
refused "folder of a captured image" add smb media "$S/images/win10" --guest
refused "folder of a captured image" add smb media "$S/images/win10/sub" --guest
refused "holds a captured image" add smb media "$S/images/deep" --guest
refused "holds a captured image or a private file" add smb media "$S/images/secret" --guest
ln -s "$S/opt/fog" "$S/data/link"
ln -s "$S/images" "$S/data/link2"
refused "FOG keeps for itself" add smb media "$S/data/link" --guest
refused "FOG keeps for itself" add smb media "$S/data/link/snapins" --guest
refused "FOG works with in the image store" add smb media "$S/data/link2/dev" --guest
refused "FOG keeps for itself" add smb media "$S/data/media/../../opt/fog" --guest
# A store that no setting names, found by its .mntcheck.
mkdir -p "$S/other/dev" "$S/other/ok"; touch "$S/other/.mntcheck"
refused "FOG works with in the image store" add smb media "$S/other/dev" --guest

# --- SMB: the text, a second share, removal ------------------------------------------------
for eol in with without; do
    newServer
    [[ $eol == with ]] || printf '%s' "$smbconf" > "$S/etc/samba/smb.conf"
    cp -p "$S/etc/samba/smb.conf" "$work/smb.before"
    run add smb media "$S/images/media" --users 'ann, @staff,DOM\bob' --network 10.0.5.0/24 --network fd00:5::/64
    is "$rc" 0 "add smb works ($eol a last line end)"
    [[ $rc -eq 0 ]] || printf '%s\n' "$out"
    is "$(cat "$S/etc/samba/fog-shares.conf")" "# Written by FOG's bin/fog-share.sh. Do not edit. Use that script to add or remove a share.
[media]
    path = $S/images/media
    read only = yes
    write list =
    admin users =
    printable = no
    follow symlinks = no
    wide links = no
    guest ok = no
    guest only = no
    force user =
    force group =
    valid users = ann, @staff, DOM\\bob
    hosts allow = 10.0.5.0/24, fd00:5::/64
    hosts deny = ALL
[global]" "the text of an SMB share"
    is "$(tail -n 1 "$S/etc/samba/smb.conf")" "include = $S/etc/samba/fog-shares.conf" "the include line is last"
    is "$(stat -c %a "$S/etc/samba/smb.conf")" 640 "smb.conf keeps its mode"
    cmp -s "$work/smb.before" "$S"/etc/samba/smb.conf.fog-share.* && ok || bad "there is a dated copy of smb.conf"
    has "$(cat "$STUB/log")" "systemctl reload smb" "Samba is reloaded"
    has "$out" "exports the image store read-only over NFS to every address" "the NFS trap is said"
    has "$out" "setsebool -P samba_export_all_ro on" "SELinux is said"
    [[ $out != *hunter2* ]] && ok || bad "no value of .fogsettings is printed"

    run add smb Guests "$S/data/my files" --guest
    is "$rc" 0 "a second share"
    has "$(cat "$S/etc/samba/fog-shares.conf")" "[Guests]
    path = $S/data/my files" "a path with a space"
    has "$(cat "$S/etc/samba/fog-shares.conf")" "guest ok = yes
    guest only = yes
    force user = nobody" "a guest is nobody"
    is "$(grep -c '^\[global\]$' "$S/etc/samba/fog-shares.conf")" 1 "one global line"
    is "$(grep -c '^include' "$S/etc/samba/smb.conf")" 1 "one include line"
    [[ $out != *WARNING* ]] && ok || bad "no NFS warning outside the image store"
    has "$out" "'map to guest' is Never" "the guest setting is said"
    refused "already a share" add smb MEDIA "$S/data/media" --guest
    refused "already a share" add nfs media "$S/data/media" --network 10.0.0.0/8
    run list
    is "$out" "smb  media  $S/images/media  users: ann, @staff, DOM\\bob  networks: 10.0.5.0/24, fd00:5::/64
smb  Guests  $S/data/my files  guest" "list"

    run remove media
    is "$rc" 0 "remove"
    has "$(cat "$STUB/log")" "smbcontrol smbd close-share media" "open connections are closed"
    [[ $(cat "$S/etc/samba/fog-shares.conf") != *"[media]"* ]] && ok || bad "the share is gone"
    has "$(cat "$S/etc/samba/fog-shares.conf")" "[Guests]" "the other share stays"
    run remove guests
    is "$rc" 0 "remove the last one, any letter case"
    cmp -s "$work/smb.before" "$S/etc/samba/smb.conf" && ok || bad "smb.conf is byte for byte as before ($eol a last line end)"
    [[ ! -e $S/etc/samba/fog-shares.conf ]] && ok || bad "the file is gone"
    has "$out" "$(ls "$S"/etc/samba/smb.conf.fog-share.*)" "the last remove names the copy of smb.conf"
    refused "There is no share" remove media
done

# Lines that the administrator adds after ours stay.
newServer
run add smb media "$media" --guest
printf '[later]\n\tpath = /srv/y' >> "$S/etc/samba/smb.conf"
run remove media
is "$(cat "$S/etc/samba/smb.conf"; echo x)" "$smbconf
[later]
	path = /srv/yx" "a later edit of smb.conf stays, without a new line end"

# --- SMB: failures ----------------------------------------------------------------------
newServer
touch "$STUB/testparm-fails"; refused "testparm finds an error" add smb media "$media" --guest
rm "$STUB/testparm-fails"
touch "$STUB/reload-fails"; refused "The old files are back, but Samba does not reload" add smb media "$media" --guest
rm "$STUB/reload-fails"
run add smb media "$media" --guest
rm -f "$S"/etc/samba/smb.conf.fog-share.*
touch "$STUB/reload-fails"
refused "The old files are back, but Samba does not reload" add smb two "$media" --guest
# A removal does not put the share back.
run remove media
is "$rc" 1 "remove: a failed reload is an error"
has "$out" "can still be shared until you restart Samba" "it says the folder can still be shared"
is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "the include line is out all the same"
[[ ! -e $S/etc/samba/fog-shares.conf ]] && ok || bad "the share is out all the same"
newServer
run add smb media "$media" --guest
touch "$STUB/testparm-fails"
run remove media
is "$rc" 0 "remove works when smb.conf had a fault before"
has "$out" "Error loading services." "what testparm reports is printed"
has "$out" "WARNING: testparm finds an error" "the fault is said"
has "$out" "may keep or drop the shares until it reads a correct file" "it does not say which of the two Samba does"
is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "the share is gone from smb.conf"

# testparm answers 0, but does not show the share as asked.
newServer
for text in '[global]' "[media]
	path = /etc" "[media]
	path = $media
	read only = No" "[other]
	path = $media"; do
    printf '%s\n' "$text" > "$STUB/testparm-hides"
    refused "does not show the new share as a read-only share" add smb media "$media" --guest
done

for end in '\' '\\  ' $'\\\r' $'\\ \t'; do
    newServer
    printf 'comment = x %b' "$end" >> "$S/etc/samba/smb.conf"
    refused "Line 7 of" add smb media "$media" --guest
    printf '\n' >> "$S/etc/samba/smb.conf"
    refused "Line 7 of" add smb media "$media" --guest
done

# The rollback says "back" only when it is.
newServer
run add smb one "$media" --guest
touch "$STUB/reload-fails"; echo 2 > "$STUB/mv-fails"
run add smb two "$media" --guest
is "$rc" 1 "a rollback that fails is an error"
has "$out" "The old configuration is NOT back" "it says so"
[[ $out != *"configuration is back"* ]] && ok || bad "it does not say the opposite"
line=$(grep -o 'mv -f .*' <<< "$out")
rm "$STUB/mv-fails" "$STUB/reload-fails"
(eval "$line"); is "$(grep '^\[' "$S/etc/samba/fog-shares.conf")" "[one]
[global]" "the command that it names restores the file"

# A kill between the two moves of the first add: the shares are not active.
newServer
run add smb media "$media" --guest
cp "$S/etc/samba/fog-shares.conf" "$work/half"
run remove media
cp "$work/half" "$S/etc/samba/fog-shares.conf"
run list
is "$out" "smb  media  $media  guest  (not active: run remove, then add)" "list marks an SMB share without the include line"
refused "are not active" add smb two "$media" --guest
run remove media
is "$rc" 0 "remove cleans up after a kill"
is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "smb.conf stays as it is"
# The order: when the second move of an add fails, smb.conf has no include line.
newServer
cat > "$work/order" <<'EOF'
installFile() { echo "$2" >> "$STUB/moves"; mv -f -- "$1" "$2"; }
EOF
( . "$script"; . "$work/order"; requireRoot() { :; }; SYSTEM_FOLDERS=(); main add smb media "$media" --guest) >/dev/null 2>&1
is "$(cat "$STUB/moves")" "$S/etc/samba/fog-shares.conf
$S/etc/samba/smb.conf" "an add moves smb.conf last"
newServer
touch "$STUB/samba-stopped"
run add smb media "$media" --guest
is "$rc" 0 "a Samba that does not run is no error"
has "$out" "Samba does not run" "it is said"
# Samba runs in a unit with another name.
newServer
touch "$STUB/other-unit"
run add smb media "$media" --guest
is "$rc" 0 "add works with another Samba unit"
[[ $out != *"Samba does not run"* ]] && ok || bad "it does not say that Samba does not run"
has "$(cat "$STUB/log")" "smbcontrol smbd reload-config" "smbcontrol reloads it"
run remove media
has "$(cat "$STUB/log")" "smbcontrol smbd close-share media" "smbcontrol closes the share"
[[ $out != *"keep its connection"* ]] && ok || bad "no note when it works"
run add smb media "$media" --guest
printf '#!/bin/bash\n[[ $2 == reload-config ]]\n' > "$work/bin/smbcontrol.new"
cp "$work/bin/smbcontrol" "$work/smbcontrol.keep"; cp "$work/bin/smbcontrol.new" "$work/bin/smbcontrol"
run remove media
is "$rc" 0 "remove works when the share cannot be closed"
has "$out" "can keep its connection" "the open connection is said"
cp "$work/smbcontrol.keep" "$work/bin/smbcontrol"
run add smb media "$media" --guest
touch "$STUB/smbcontrol-fails"
run remove media
is "$rc" 1 "remove: smbd runs and does not reload"
has "$out" "can still be shared until you restart Samba" "it says so for another unit"
newServer
echo '[mine]' > "$S/etc/samba/fog-shares.conf"
refused "is not a file that this script wrote" add smb media "$media" --guest
newServer
mv "$S/etc/samba/smb.conf" "$S/etc/real.conf"; ln -s ../real.conf "$S/etc/samba/smb.conf"
run add smb media "$media" --guest
[[ $rc -eq 0 && -L $S/etc/samba/smb.conf ]] && ok || bad "a linked smb.conf stays a link" "$out"

# --- NFS ------------------------------------------------------------------------------------
newServer
uid=$(id -u nobody) gid=$(id -g nobody)
run add nfs media "$S/images/media" --network 10.0.5.0/24 --network fd00:5::/64
is "$rc" 0 "add nfs works"
opts="ro,sync,subtree_check,root_squash,all_squash,anonuid=$uid,anongid=$gid"
is "$(cat "$S/etc/exports.d/fog-shares.exports")" "# Written by FOG's bin/fog-share.sh. Do not edit. Use that script to add or remove a share.
# share: media
$S/images/media 10.0.5.0/24($opts,fsid=1001) fd00:5::/64($opts,fsid=1001)" "the text of an NFS share, with a free fsid"
has "$(cat "$STUB/log")" "exportfs -ra" "the exports are reloaded"
has "$out" "exports the image store read-only over NFS to every address" "the NFS trap is said"
refused "already exports" add nfs again "$S/images/media" --network 10.0.0.0/8
refused "already exports" add nfs again "$S/data/my files" --network 10.0.0.0/8
mkdir "$S/data/two words"
run add nfs two "$S/data/two words" --network 10.0.0.0/8
has "$(cat "$S/etc/exports.d/fog-shares.exports")" "$S/data/two\\040words 10.0.0.0/8($opts,fsid=1002)" "a space is escaped"
run list
is "$out" "nfs  media  $S/images/media  networks: 10.0.5.0/24, fd00:5::/64
nfs  two  $S/data/two words  networks: 10.0.0.0/8" "list of NFS"
touch "$STUB/exportfs-fails"
refused "The old configuration is back" add nfs three "$S/data/media" --network 10.0.0.0/8
rm "$STUB/exportfs-fails"
run remove media
is "$(grep -c '^/' "$S/etc/exports.d/fog-shares.exports")" 1 "one NFS share is left"
run remove two
[[ $rc -eq 0 && ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "the last NFS share takes the file with it" "$out"
is "$(find "$S/etc" -name '*.tmp.*')" "" "no temporary file is left"

# An export of somebody else whose folder is gone makes exportfs -ra answer 1.
newServer
printf '%s 10.2.2.2(ro)\n' "$S/gone" >> "$S/etc/exports"
run add nfs media "$media" --network 10.0.5.0/24 --network fd00:5::/64
is "$rc" 0 "add works beside a stale export"
has "$out" "Failed to stat $S/gone" "the stale export is named"
has "$(etab)" "$media	10.0.5.0/24 1001" "the share is active"
run remove media
is "$rc" 0 "remove works beside a stale export"
has "$out" "Failed to stat $S/gone" "the stale export is named again"
[[ $(etab) != *"$media"* && ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "the folder is not exported any more" "$(etab)"

# The share stays in the table: end it for each client.
newServer
run add nfs media "$S/data/my files x" --network 10.0.5.0/24
mkdir "$S/data/my files x"
run add nfs media "$S/data/my files x" --network 10.0.5.0/24 --network fd00:5::/64
touch "$STUB/etab-stuck"
run remove media
is "$rc" 0 "remove ends an export that the reload left"
has "$(cat "$STUB/log")" "exportfs -u [fd00:5::]/64:$S/data/my files x" "an IPv6 client is in brackets"
[[ $(etab) != *"files\\040x"* ]] && ok || bad "no client is left" "$(etab)"
rm "$STUB/etab-stuck"
run add nfs media "$media" --network 10.0.5.0/24
touch "$STUB/etab-stuck" "$STUB/unexport-fails"
run remove media
is "$rc" 1 "remove fails when the export stays"
has "$out" "$media is STILL SHARED" "it says that the folder is still shared"
[[ ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "the line does not come back"

# No line has the name: nothing is changed. The left-over export and one that the
# administrator made by hand look the same, so both are only named.
rm "$STUB/etab-stuck" "$STUB/unexport-fails"
printf '%s\t10.4.4.4(ro,sync,fsid=1500,sec=sys)\n' "$S/by-hand" >> "$S/etab"
before=$(etab); : > "$STUB/log"
refused "There is no share with the name 'media'" remove media
has "$out" "$media
$S/by-hand" "the exports without a line are listed"
has "$out" "exportfs -ra" "the command that ends them is named"
is "$(etab)" "$before" "no export is ended"
[[ $(cat "$STUB/log") != *exportfs* ]] && ok || bad "exportfs does not run"
exportfs -ra 2>/dev/null
refused "There is no share with the name 'media'" remove media
[[ $out != *"exportfs -ra"* ]] && ok || bad "nothing is listed when nothing is left"

# list shows an export whose file is gone, and the command it names ends it.
newServer
run add nfs byhand "$media" --network 10.0.5.0/24
run list
[[ $out != *"exportfs -ra"* ]] && ok || bad "list: an export with a line is not left over"
rm "$S/etc/exports.d/fog-shares.exports"
printf '# %s 10.0.5.0/24(ro,fsid=1000)\n' "$media" >> "$S/etc/exports"
run list
is "$rc" 0 "list works with a left-over export"
has "$out" "no exports file has a line for them:
$media" "list shows the export, also beside a comment with its fsid"
[[ $out != *"There are no shares"* ]] && ok || bad "list does not say that there are no shares"
run add smb other "$media" --guest
run list
has "$out" "smb  other" "list shows the shares"
has "$out" "exportfs -ra" "and the export below them"
${out##*This ends them all: } 2>/dev/null
[[ $(etab) != *"$media"* ]] && ok || bad "the command that list names ends the export"
run list
[[ $out != *"exportfs -ra"* ]] && ok || bad "then list shows no export"

# The folder of a share is gone.
newServer
mkdir "$S/data/old one"
run add smb a "$S/data/old one" --guest
run add nfs b "$S/data/old one" --network 10.0.5.0/24
rmdir "$S/data/old one"
for name in A B; do
    run remove "$name"
    is "$rc" 0 "remove works without the folder: $name"
    has "$out" "folder $S/data/old one does not exist now" "it says that the folder is gone: $name"
    [[ $out != *"its files are still there"* ]] && ok || bad "it does not say that the files are there: $name"
done
run add smb a "$media" --guest
run remove a
has "$out" "The folder and its files are still there" "a folder that is there"

# The administrator copied our line to their own file.
newServer
run add nfs media "$media" --network 10.0.5.0/24
grep '^/' "$S/etc/exports.d/fog-shares.exports" >> "$S/etc/exports"
: > "$STUB/log"
run remove media
is "$rc" 0 "remove works beside a copy of the line"
has "$out" "$S/etc/exports also exports $media" "the file that still exports the folder is named"
[[ $(cat "$STUB/log") != *"exportfs -u"* ]] && ok || bad "the export of the administrator is not ended"
has "$(etab)" "$media" "the export of the administrator stays"
newServer
# A kill after the line went in and before the reload.
run add nfs media "$media" --network 10.0.5.0/24
: > "$S/etab"
run list
is "$out" "nfs  media  $media  networks: 10.0.5.0/24  (not active: run remove, then add)" "list marks an NFS share that is not exported"

# --- where a folder really is --------------------------------------------------------------------
# From a Fedora laptop: / and /home are subvolumes of one btrfs disk. Then a
# data disk, a bind mount of a folder of FOG, one of a parent of it, a mount
# below /data, and a mount that a later one hides.
cat > "$work/mountinfo" <<'EOF'
46 1 0:38 /root / rw,relatime shared:1 - btrfs /dev/nvme0n1p3 rw,subvol=/root
42 46 0:9 / /dev rw,nosuid shared:2 - devtmpfs devtmpfs rw
70 46 0:38 /@home /home rw,relatime shared:3 - btrfs /dev/nvme0n1p3 rw,subvol=/@home
71 46 8:17 / /images rw,relatime shared:4 - ext4 /dev/sdb1 rw
72 46 0:38 /root/opt/fog/snapins /mnt/snap rw,relatime shared:1 - btrfs /dev/nvme0n1p3 rw,subvol=/root
73 46 0:38 /root/opt /mnt/opt rw,relatime shared:1 - btrfs /dev/nvme0n1p3 rw,subvol=/root
74 46 8:33 / /data rw,relatime shared:5 - xfs /dev/sdc1 rw
75 74 8:17 /dev /data/two\040words/up rw,relatime shared:4 - ext4 /dev/sdb1 rw
76 46 8:49 / /srv/old/deep rw,relatime shared:6 - xfs /dev/sdd1 rw
77 46 8:65 / /srv/old rw,relatime shared:7 - xfs /dev/sde1 rw
78 46 0:4 net:[4026531840] /data/ns rw shared:8 - nsfs nsfs rw
EOF
places() { printf '%s\n' "$@" | (. "$script"; truePlaces "$work/mountinfo"); }
is "$(places /home/ann/x / /etc /images /images/dev/x "/mnt/snap/a b" /mnt/opt/fog /imagesx /srv/old/deep/x)" "path 0:38:/@home/ann/x
path 0:38:/root
path 0:38:/root/etc
path 8:17:/
path 8:17:/dev/x
path 0:38:/root/opt/fog/snapins/a b
path 0:38:/root/opt/fog
path 0:38:/root/imagesx
path 8:65:/deep/x" "the true place of a path"
is "$(places "/data")" "path 8:33:/
inner 8:17:/dev" "the mounts below a folder"
is "$(places "/srv")" "path 0:38:/root/srv
inner 8:65:/" "a hidden mount is not one of them"
is "$(printf '/data\n' | (. "$script"; truePlaces /dev/null))" "" "no mount at /: no answer"
overlap() {
    (
        . "$script"; MOUNTINFO="$work/mountinfo"
        readPlaces "$1"; CANDIDATE=("${PLACES[@]}" "${INNER[@]+"${INNER[@]}"}")
        readPlaces "$2"; overlaps
    )
}
for pair in '/mnt/snap /opt/fog' '/mnt/snap/x /opt/fog' '/mnt/opt /opt/fog' '/mnt/opt/fog /opt/fog' \
    '/data /images/dev' '/opt/fog /opt/fog' '/opt /opt/fog'; do
    overlap ${pair} && ok || bad "these overlap: $pair"
done
for pair in '/data/media /images/dev' '/home/ann/x /etc' '/data /opt/fog' '/home/ann/x /root' '/images/media /images/dev' '/opt/fogx /opt/fog'; do
    ! overlap ${pair} && ok || bad "these do not overlap: $pair"
done
# Two exports of one NAS: one device number, and "/" as the path of each.
cat > "$work/mountinfo" <<'EOF'
46 1 8:1 / / rw,relatime shared:1 - ext4 /dev/sda1 rw
80 46 0:50 / /images rw,relatime shared:4 - nfs4 nas:/vol/images rw,vers=4.2
81 46 0:50 / /data rw,relatime shared:5 - nfs4 nas:/vol/data/ rw,vers=4.2
82 46 0:50 / /all rw,relatime - nfs4 nas:/vol rw
83 46 0:51 / /top rw,relatime master:1 - nfs nas:/ rw
84 46 0:52 /sub /win rw,relatime - cifs //nas/my\040share rw
85 46 0:53 / /ssh rw,relatime - fuse.sshfs ann@nas:/vol/images rw
EOF
is "$(places /images /data/public /data /all/images/x /top /top/vol /win/x /ssh/y)" "path net:nas:/vol/images
path net:nas:/vol/data/public
path net:nas:/vol/data
path net:nas:/vol/images/x
path net:nas:/
path net:nas:/vol
path net://nas/my share/sub/x
path net:ann@nas:/vol/images/y" "the place on a network file system"
for pair in '/data /images' '/data/public /images' '/images2 /images'; do
    ! overlap ${pair} && ok || bad "these do not overlap on a NAS: $pair"
done
for pair in '/all /images' '/images /all' '/top /images' '/top/vol/images/dev /images' '/all/images/dev /images'; do
    overlap ${pair} && ok || bad "these overlap on a NAS: $pair"
done
newServer
nas() {
    printf '%s\n' "46 1 8:1 ${2:-/} / rw - ext4 /dev/sda1 rw" "80 46 0:50 / $S/images rw - nfs4 nas:/vol/images rw" \
        "81 46 0:50 / $S/data rw - nfs4 nas:/vol/data rw" "$1" > "$work/mountinfo"
    export FOG_SHARE_MOUNTINFO="$work/mountinfo"
}
nas ""
run add smb whole "$S/data" --guest
is "$rc" 0 "a data export of the NAS that holds the images is accepted"
[[ $out != *WARNING* ]] && ok || bad "without the warning of the image store"
run add smb part "$S/data/media" --guest
is "$rc" 0 "a folder in it too"
[[ $out != *WARNING* ]] && ok || bad "without the warning of the image store, for a folder in it"
run add smb store "$S/images/media" --guest
has "$out" "WARNING" "a folder of the image store on a NAS has the warning"

# A mount of a hidden folder, or of a web backup of FOG, under a plain name.
for place in /home/ann/.ssh /home/ann/.config/x; do
    nas "90 81 8:1 $place $S/data/media rw - ext4 /dev/sda1 rw"
    refused "hidden folder" add smb hid "$S/data/media" --guest
done
nas "90 81 8:9 /old/fog_web_1.8.BACKUP $S/data/media rw - ext4 /dev/sdb1 rw"
refused "holds the backups" add smb web "$S/data/media" --guest
refused "holds the backups" add smb web "$S/data" --guest
# openSUSE: / itself is a snapshot.
nas "90 81 8:1 /@/.snapshots/1/snapshot/srv/x $S/data/media rw - btrfs /dev/sda1 rw" /@/.snapshots/1/snapshot
run add smb suse "$S/data/media" --guest
is "$rc" 0 "a root file system in .snapshots is no hidden folder"
nas "90 81 8:1 /@/.snapshots/1/snapshot/srv/.x $S/data/media rw - btrfs /dev/sda1 rw" /@/.snapshots/1/snapshot
refused "hidden folder" add smb suse2 "$S/data/media" --guest
newServer
export FOG_SHARE_MOUNTINFO=/dev/null
refused "Could not read the mounts" add smb media "$media" --guest

# The whole script with real bind mounts, in a mount namespace of its own.
newServer
mkdir "$S/data/"{bind1,bind2,bind3,good,up} "$S/data/up/in" "$S/images/dev/x/y"
cat > "$work/ns.sh" <<EOF
script="$script" S="$S"
$(declare -f run)
mount --bind "\$S/opt/fog/snapins" "\$S/data/bind1" && mount --bind "\$S/images/dev/x" "\$S/data/bind2" &&
    mount --bind "\$S/opt" "\$S/data/bind3" && mount --bind "\$S/git" "\$S/data/up/in" &&
    mount --bind "\$S/images/media" "\$S/data/good" || exit 77
for d in bind1 bind2 bind2/y bind3 up good; do
    run add smb "s-\${d//\\//-}" "\$S/data/\$d" --guest
    echo "\$d \$rc \$(grep -c 'WARNING: .* is in the image store' <<< "\$out")"
done
EOF
if out=$(unshare -rm bash "$work/ns.sh" 2>/dev/null); then
    is "$out" "bind1 1 0
bind2 1 0
bind2/y 1 0
bind3 1 0
up 1 0
good 0 1" "a bind mount of a refused folder is refused, and one of a data folder is not"
else
    echo "  SKIP  no private mount namespace here: the bind mount run is left out"
fi

# --- two at once ------------------------------------------------------------------------------
newServer
pids=()
newServer
touch "$STUB/flock-fails"
refused "flock does not work here" add smb media "$media" --guest
rm "$STUB/flock-fails"
export FOG_SHARE_LOCK_WAIT=1
(exec 8>"$S/lock"; /usr/bin/flock 8; fail=0; refused "Another fog-share.sh is running" add smb media "$media" --guest; [[ $fail -eq 0 ]]) && ok || bad "a held lock is said"
export FOG_SHARE_LOCK_WAIT=30
for i in 1 2 3 4 5; do
    mkdir "$S/data/p$i"
    (run add smb "p$i" "$S/data/p$i" --guest; exit "$rc") & pids+=($!)
done
st=0; for p in "${pids[@]}"; do wait "$p" || st=1; done
is "$st" 0 "five runs at once all work"
is "$(grep -c '^\[p' "$S/etc/samba/fog-shares.conf")" 5 "no run loses the share of another"
is "$(grep -c '^include' "$S/etc/samba/smb.conf")" 1 "one include line after five runs"

# --- a missing server ---------------------------------------------------------------------------
for id in 'debian|apt-get install' 'rocky|dnf install' 'arch|pacman -S' 'alpine|apk add'; do
    printf 'ID=%s\n' "${id%|*}" > "$S/os"
    out=$(FOG_SHARE_OS_RELEASE="$S/os"; . "$script"; packageCommand smb; packageCommand nfs)
    has "$out" "${id#*|} samba" "the Samba package for ${id%|*}"
    has "$out" "${id#*|} nfs-" "the NFS package for ${id%|*}"
done

# --- the uninstaller and the installer --------------------------------------------------------------
newServer
run add smb media "$media" --guest
mkdir -p "$S/data/p"; run add nfs disk "$S/data/p" --network 10.0.0.0/8
out=$(error_log="$S/err"; . "$root/lib/common/uninstall.sh"; _fogShareFiles; _removeFogShares; echo "rc=$?")
has "$out" "fog-shares.conf" "the uninstaller names the SMB file"
has "$out" "fog-shares.exports" "the uninstaller names the NFS file"
has "$out" "rc=0" "the uninstaller step works"
[[ $(etab) != *"$S/data/p"* ]] && ok || bad "the uninstaller ends the NFS export"
has "$(cat "$STUB/log")" "close-share media" "the uninstaller closes the open connections"
out=$( . "$root/lib/common/uninstall.sh"; _fogShareCopies)
has "$out" "LEFT in place" "the uninstaller says that the copies stay"
has "$out" "$(ls "$S"/etc/samba/smb.conf.fog-share.*)" "it names the copy of smb.conf"
is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "the uninstaller takes the include line out"
[[ ! -e $S/etc/samba/fog-shares.conf && ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "the uninstaller removes both files"
run add smb media "$media" --guest
touch "$STUB/reload-fails"
out=$(error_log="$S/err"; . "$root/lib/common/uninstall.sh"; _removeFogShares; echo "rc=$? $fogShareText")
has "$out" "rc=0 WARNING: Samba did not reload" "the uninstaller says that Samba did not reload, and goes on"
body=$(sed -n '/^uninstallFOG() {/,$p' "$root/lib/common/uninstall.sh")
has "$body" "_fogShareFiles" "uninstallFOG names the shares"
has "$body" "_fogShareCopies" "uninstallFOG names the copies"
has "$body" 'echo "$fogShareText"' "uninstallFOG shows what the step says"
has "$body" "_removeFogShares" "uninstallFOG removes the shares"
is "$(grep -rlE 'fog-shares|smb\.conf' "$root/lib" "$root/bin" "$root/packages/web/src" | sort)" "$script" \
    "no installer step names the files of the shares, so an update keeps them"

echo "fog-share: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
