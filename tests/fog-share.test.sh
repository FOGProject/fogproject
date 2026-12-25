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
work=$(readlink -f "$(mktemp -d)")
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
if [[ -e $STUB/testparm-fails ]]; then echo "Error loading services." >&2; exit 1; fi
expand "$file" | awk '
    /^[ \t]*([#;]|$)/ { next }
    /^\[.*\]$/ { s = $0; if (!(s in body)) { order[++n] = s; body[s] = "" } next }
    /=/ { sub(/^[ \t]+/, ""); sub(/[ \t]+$/, ""); if ($0 !~ /=$/) { sub(/= yes$/, "= Yes"); sub(/= no$/, "= No"); body[s] = body[s] "\t" $0 "\n" } next }
    { bad = 1 }
    END { if (bad) exit 1; print "# Global parameters"; for (i = 1; i <= n; i++) printf "%s\n%s\n\n", order[i], body[order[i]] }' || exit 1
echo "Loaded services file OK." >&2
EOF
cat > "$work/bin/exportfs" <<'EOF'
#!/bin/bash
echo "exportfs $*" >> "$STUB/log"
[[ -e $STUB/exportfs-fails ]] && { echo "exportfs: Failed to stat" >&2; exit 1; }
exit 0
EOF
cat > "$work/bin/systemctl" <<'EOF'
#!/bin/bash
echo "systemctl $*" >> "$STUB/log"
case "$1" in
    is-active) [[ ! -e $STUB/samba-stopped && $3 == smb ]] ;;
    reload) [[ ! -e $STUB/reload-fails ]] ;;
esac
EOF
printf '#!/bin/bash\necho "smbcontrol $*" >> "$STUB/log"\n' > "$work/bin/smbcontrol"
printf '#!/bin/bash\nexit 0\n' > "$work/bin/smbd"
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
for n in '*' 0.0.0.0/0 10.0.0.0/0 0.0.0.0/1 128.0.0.0/1 ::/0 ::ffff:0:0/96 2000::/3 10.0.0.0 10.0.0/24 \
    10.0.0.256/24 10.0.0.0/33 010.0.0.0/8 fd00:::/8 fd00::1::/64 fd00:1/64 fd00::12345/64 '10.0.0.0/8(rw)' \
    '10.0.0.0/8 *' $'10.0.0.0/8\n*' "" example.org; do
    refused "" add nfs media "$media" --network "$n"
    refused "" add smb media "$media" --guest --network "$n"
done
for n in "" . -x 'a b' $'a\n[global]' $'a\n' 'a"' 'a]' 'a%u' 'a$' 'print$' 'IPC$' 'a/b' 'a#' 'é' "$(printf 'a%.0s' {1..65})"; do
    refused "The name can hold only" add smb "$n" "$media" --guest
done
for n in global HOMES printers; do refused "Samba uses the name" add smb "$n" "$media" --guest; done
for n in "" , a, ',a' 'a b' 'a%u' $'a\nguest ok = yes' '&grp' 'DOM\' root 'a,root' '@' 'a#b' 'a"'; do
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
    refused "made no share" remove media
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
touch "$STUB/reload-fails"; refused "The old configuration is back" add smb media "$media" --guest
rm "$STUB/reload-fails"
run add smb media "$media" --guest
rm -f "$S"/etc/samba/smb.conf.fog-share.*
touch "$STUB/reload-fails"
refused "The old configuration is back" add smb two "$media" --guest
refused "The old configuration is back" remove media
rm "$STUB/reload-fails"
touch "$STUB/testparm-fails"; refused "Nothing was changed" remove media
rm "$STUB/testparm-fails"
newServer
printf 'comment = x \\' >> "$S/etc/samba/smb.conf"
refused "ends with" add smb media "$media" --guest
newServer
touch "$STUB/samba-stopped"
run add smb media "$media" --guest
is "$rc" 0 "a Samba that does not run is no error"
has "$out" "Samba does not run" "it is said"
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
refused "The old configuration is back" remove media
rm "$STUB/exportfs-fails"
run remove media
is "$(grep -c '^/' "$S/etc/exports.d/fog-shares.exports")" 1 "one NFS share is left"
run remove two
[[ $rc -eq 0 && ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "the last NFS share takes the file with it" "$out"
is "$(find "$S/etc" -name '*.tmp.*')" "" "no temporary file is left"

# --- two at once ------------------------------------------------------------------------------
newServer
pids=()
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
is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "the uninstaller takes the include line out"
[[ ! -e $S/etc/samba/fog-shares.conf && ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "the uninstaller removes both files"
body=$(sed -n '/^uninstallFOG() {/,$p' "$root/lib/common/uninstall.sh")
has "$body" "_fogShareFiles" "uninstallFOG names the shares"
has "$body" "_removeFogShares" "uninstallFOG removes the shares"
is "$(grep -rlE 'fog-shares|smb\.conf' "$root/lib" "$root/bin" "$root/packages/web/src" | sort)" "$script" \
    "no installer step names the files of the shares, so an update keeps them"

echo "fog-share: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
