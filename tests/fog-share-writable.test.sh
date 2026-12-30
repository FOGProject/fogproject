#!/bin/bash
#
# bin/fog-share.sh: the writable shares, and the notes on what they reach (#3831).
#
#   tests/fog-share-writable.test.sh
#
# tests/lib/fog-share-rig.sh has the scratch server, the stubs and the checks.
#
# Exit status 0 = pass, 1 = fail.

. "$(dirname -- "${BASH_SOURCE[0]}")/lib/fog-share-rig.sh"

# --- writable: the text and what is refused ------------------------------------------------------
newServer
media="$S/data/media"
run add smb media "$media" --users 'ann, @staff' --network 10.0.5.0/24
readOnly=$(cat "$S/etc/samba/fog-shares.conf")
has "$out" "Added the SMB share media for $media, read-only." "without --writable the share is read-only"
is "$(grep -c '^    read only = yes$' <<< "$readOnly")" 1 "and its text says so"
run remove media
: > "$STUB/log"
run add smb media "$media" --users 'ann, @staff' --writable --network 10.0.5.0/24
is "$rc" 0 "add --writable works"
has "$out" "Added the SMB share media for $media, writable." "it says that the share is writable"
inherit='    inherit permissions = yes'
is "$(grep -vxF "$inherit" "$S/etc/samba/fog-shares.conf")" "${readOnly/read only = yes/read only = no}" "two lines differ from a read-only share"
is "$(grep -cxF "$inherit" "$S/etc/samba/fog-shares.conf")" 1 "a new file gets the rights of the folder, so the others of a group can change it"
for n in 'write list =' 'admin users =' 'follow symlinks = no' 'wide links = no' 'guest ok = no' 'guest only = no' \
    'force user =' 'force group =' 'invalid users = S-1-22-1-0, root, toor, "zero user"' 'valid users = ann, @staff' 'hosts deny = ALL'; do
    grep -qxF "    $n" "$S/etc/samba/fog-shares.conf" && ok || bad "a writable share has the line: $n"
done
has "$(cat "$STUB/log")" "systemctl reload smb" "Samba is reloaded"
run list
is "$out" "smb  media  $media  writable  users: ann, @staff  networks: 10.0.5.0/24" "list shows it as writable"
is "$(value media access)" writable "list --json too"
# No command changes the access of a share that is there.
refused "already a share" add smb media "$media" --users ann
run remove media
run add smb media "$media" --users ann
refused "already a share" add smb MEDIA "$media" --users ann --writable
for n in on off; do refused "needs one name" $n media --writable; done
run off media
refused "which 'off' took out" add smb media "$media" --users ann --writable
for n in on off; do refused "needs one name" $n media --writable; done
run on media
is "$(value media access) $(value media state)" "read-only on" "the share is read-only after all that"
# The order of the options, and one of them two times.
run remove media
for n in "--users ann --writable" "--writable --users ann" "--writable --users ann --writable" "--web --writable --users ann"; do
    run add smb media "$media" $n
    is "$rc $(value media access) $(grep -c 'read only = no' "$S/etc/samba/fog-shares.conf")" "0 writable 1" "add $n"
    run remove media
done
refused "A guest share is always read-only" add smb media "$media" --guest --writable
refused "A guest share is always read-only" add smb media "$media" --writable --guest
refused "A guest share is always read-only" add smb media "$media" --users ann --guest --writable
refused "An NFS share is always read-only" add nfs media "$media" --network 10.0.0.0/8 --writable
refused "An NFS share is always read-only" add nfs media "$media" --writable --users ann
refused "--writable needs --users" add smb media "$media" --writable
for n in "" " " , "ann,"; do
    refused "--users needs user names" add smb media "$media" --users "$n" --writable
    refused "--users needs user names" add smb media "$media" --writable --users "$n"
done
refused "one time" add smb media "$media" --users ann --writable --users bob
refused "--users cannot name root" add smb media "$media" --writable --users root
# Every folder that a read-only share cannot have.
mkdir -p "$S/data/.hid/x"
while IFS='|' read -r n want; do
    refused "$want" add smb media "$S/$n" --users ann --writable
done <<'EOF'
data/.hid/x|hidden folder
opt/fog|FOG keeps for itself
opt/fog/snapins|FOG keeps for itself
www/fog|FOG keeps for itself
capture|FOG keeps for itself
backups|FOG keeps for itself
images|image store
pool|image store
images/dev/x|FOG works with in the image store
images/postdownloadscripts|FOG works with in the image store
images/win10|folder of a captured image
images/deep|holds a captured image
images/secret|holds a captured image or a private file
EOF
out=$( . "$script"; requireRoot() { :; }; main add smb x /etc --users ann --writable 2>&1)
has "$out" "/etc is a system folder" "a system folder cannot be writable"
out=$(bash "$script" --help)
[[ $out != *"no writable share"* ]] && ok || bad "the help text does not say that there is no writable share"
has "$out" '--users "a,@group" [--writable]' "the help text has the option"

# --- writable: what Samba uses -------------------------------------------------------------------
# The value that counts for share $1, whatever [global] has.
uses() { testparm -s --section-name="$1" --parameter-name="$2" "$S/etc/samba/smb.conf" 2>/dev/null; }
for global in 'read only = no' 'read only = yes' 'guest ok = yes' 'guest only = yes' 'force user = root' 'force group = root' 'write list = ann' 'admin users = ann'; do
    newServer
    media="$S/data/media"
    sed -i "s/^\[global\]$/&\n\t$global/" "$S/etc/samba/smb.conf"
    is "$(testparm -s --parameter-name="${global% = *}" --section-name=global "$S/etc/samba/smb.conf" 2>/dev/null)" \
        "$(sed 's/.* = //; s/^yes$/Yes/; s/^no$/No/' <<< "$global")" "[global] has: $global"
    run add smb ro "$media" --users ann; is "$rc" 0 "a read-only share ($global)"
    run add smb guests "$media" --guest; is "$rc" 0 "a guest share ($global)"
    run add smb rw "$media" --users ann --writable; is "$rc" 0 "a writable share ($global)"
    is "$(uses ro 'read only') $(uses guests 'read only') $(uses rw 'read only')" "Yes Yes No" "only --writable makes a share writable ($global)"
    is "$(uses ro 'guest ok') $(uses rw 'guest ok') $(uses rw 'guest only')" "No No No" "a share of named users takes no guest ($global)"
    is "$(uses rw 'force user')$(uses rw 'force group')$(uses rw 'write list')$(uses rw 'admin users')$(uses ro 'write list')$(uses ro 'admin users')" "" \
        "nobody gets the rights of another account ($global)"
    is "$(value ro access) $(value guests access) $(value rw access)" "read-only read-only writable" "list has the same ($global)"
done
# testparm answers 0, but does not show the share as asked.
newServer
media="$S/data/media"
while IFS='|' read -r want text; do
    printf '%b\n' "$text" > "$STUB/testparm-hides"
    refused "$want" add smb media "$media" --users ann --writable
done <<EOF
as a writable share|[global]
as a writable share|[media]\n\tpath = $media
as a writable share|[media]\n\tpath = $media\n\tread only = Yes
as a writable share|[global]\n\tread only = Yes\n[media]\n\tpath = $media
as a writable share|[media]\n\tpath = /etc\n\tread only = No
as a writable share|[other]\n\tpath = $media\n\tread only = No
closed for guests|[media]\n\tpath = $media\n\tread only = No\n\tguest ok = Yes
closed for guests|[global]\n\tguest ok = Yes\n\tread only = No\n[media]\n\tpath = $media
EOF
while IFS='|' read -r want text; do
    printf '%b\n' "$text" > "$STUB/testparm-hides"
    refused "$want" add smb media "$media" --users ann
done <<EOF
as a read-only share|[media]\n\tpath = $media\n\tread only = No
as a read-only share|[global]\n\tread only = No\n[media]\n\tpath = $media
closed for guests|[media]\n\tpath = $media\n\tguest ok = Yes
closed for guests|[global]\n\tguest ok = Yes\n[media]\n\tpath = $media
EOF
rm "$STUB/testparm-hides"
# Samba does not reload.
touch "$STUB/reload-fails"
refused "The old files are back, but Samba does not reload" add smb media "$media" --users ann --writable
is "$(value media state)" none "there is no share after that"
rm "$STUB/reload-fails"
run add smb media "$media" --users ann --writable
run off media
touch "$STUB/reload-fails"
run on media
is "$rc" 1 "on: Samba does not reload"
[[ $(cat "$S/etc/samba/fog-shares.conf") != *"[media]"* ]] && ok || bad "the writable share is out of the file again"
is "$(value media state) $(value media access)" "still shared writable" "the state is not off, and it says what can be open"

# --- writable: off and on ------------------------------------------------------------------------
newServer
media="$S/data/media"
off="$S/etc/fog/shares-off"
run add smb Media "$media" --users 'ann, DOM\bob' --writable --web
is "$rc $(value Media marked)" "0 true" "the web page may turn a writable share, because root said so"
before=$(state)
rev=$(value Media rev)
run off media --if-rev "$rev"
is "$rc $(value Media state) $(value Media access)" "0 off writable" "off keeps the access"
is "$(tail -n 3 "$off/media.share")" "ended=1
access=writable
end" "the definition has it"
run list
is "$out" "smb  Media  $media  writable  users: ann, DOM\\bob  (web)  (off)" "list shows it"
run on media --if-rev "$rev"
is "$rc" 0 "on works"
has "$out" "Turned on the SMB share Media for $media, writable." "on says that it is writable"
is "$(state)" "$before" "every file is as it was before the off"
# In its file and not active: on turns it off first, and the access stays.
printf '%s\n' "$smbconf" > "$S/etc/samba/smb.conf"
is "$(value Media state)" "not active" "a share without the include line"
run on media
is "$rc $(value Media state) $(value Media access)" "0 on writable" "on starts it as writable"
# "on" does not trust the stored values.
run off media
cp -p "$off/media.share" "$work/def"
sed -i 's/^users=.*/users=ann, toor/' "$off/media.share"
refused "--users cannot name root" on media
sed "s|^path=.*|path=$S/opt/fog/snapins|" "$work/def" > "$off/media.share"
refused "FOG keeps for itself" on media
# A definition with an access that is not one of the two is damaged.
for n in 's/^access=.*/access=/' 's/^access=.*/access=no/' 's/^access=.*/access=rw/' 's/^access=.*/access=Writable/' 's/^access=.*/access= writable/' \
    's/^access=.*/access=writable /' 's/^access=.*/access=read-only,writable/' 's/^access=.*/access=writeable/' 's/^access=/Access=/' \
    's/^access=.*/&\n&/' 's/^access=.*/access=read-only\n&/' 's/^guest=.*/guest=1/' 's/^users=.*/users=/' 's/^guest=.*/guest=1/; s/^users=.*/users=/' \
    's/^kind=.*/kind=nfs/' 's/^kind=.*/kind=nfs/; s/^users=.*/users=/; s/^networks=.*/networks=10.0.0.0\/8/; s/^fsid=.*/fsid=1005/'; do
    sed "$n" "$work/def" > "$off/media.share"
    refused "is damaged, so it is not used" on media
    is "$(value Media state)" none "it is no share: $n"
    [[ $(cat "$S/etc/samba/fog-shares.conf") != *"[Media]"* ]] && ok || bad "Samba does not get it: $n"
done
cp -p "$work/def" "$off/media.share"
run on media
is "$rc $(value Media access)" "0 writable" "the definition as it was works"
# From before there were writable shares.
for kind in smb nfs; do
    newServer
    if [[ $kind == smb ]]; then who=(--users ann); else who=(--network 10.0.5.0/24); fi
    run add "$kind" media "$media" "${who[@]}"
    before=$(state)
    run off media
    [[ $kind == smb ]] || before=${before//fsid=1001/fsid=1002}
    sed -i '/^access=/d' "$off/media.share"
    is "$(sed 's/=.*//' "$off/media.share" | tail -n +2 | tr '\n' ' ')" "kind name path users guest networks web rev fsid ended end " "the old form ($kind)"
    is "$(value media state) $(value media access)" "off read-only" "an old definition is read-only ($kind)"
    run on media
    is "$rc" 0 "it works ($kind)"
    is "$(state)" "$before" "and the share is as it was ($kind)"
done
newServer
run add smb media "$media" --users ann --writable
run off media
sed -i '/^access=/d' "$off/media.share"
run on media
is "$rc $(value media access) $(grep -c 'read only = no' "$S/etc/samba/fog-shares.conf")" "0 read-only 0" "a definition that lost its access is never writable"
# The access of one share does not reach the next one in the file.
newServer
run add smb rw "$media" --users ann --writable
run add smb ro "$media" --users ann
run add smb guests "$S/data/my files" --guest
is "$(value rw access) $(value ro access) $(value guests access)" "writable read-only read-only" "a read-only share after a writable one"
for n in ro guests; do
    run off "$n"; run on "$n"
    is "$rc $(value "$n" access) $(value "$n" state)" "0 read-only on" "off and on do not make it writable: $n"
done
is "$(grep -c 'read only = no' "$S/etc/samba/fog-shares.conf")" 1 "one share is writable"
# Somebody changed the file by hand: list tells what is open, and off does not store it.
newServer
run add smb media "$media" --guest
sed -i 's/read only = yes/read only = no/' "$S/etc/samba/fog-shares.conf"
is "$(value media access) $(value media who.guest)" "writable true" "list does not hide a writable guest share"
refused "is not as this script writes it" off media

# What a user puts in the folder. DISM writes a .wim file with the name that the
# user gives.
newServer
mkdir "$media/sub"
run add smb media "$media" --users ann --writable
for n in win11.wim install.wim 'Windows 11 24H2.wim' WIN11.WIM d1.wim disk0.wim image2.wim image.wim.txt boot.wim install.swm install.esd; do
    touch "$media/$n" "$media/sub/$n"
done
run off media
run on media
is "$rc $(value media state)" "0 on" "a .wim file with a name of its own does not stop on"
[[ $rc -eq 0 ]] || printf '%s\n' "$out"
for n in image.wim sub/image.wim d1p1.img sub/d1p2.img.000 d1.mbr .mntcheck sub/.mntcheck .fog-store-id .fog-store-id.copy .fogsettings sub/.srvprivate.key; do
    run off media
    touch "$media/$n"
    refused "$media/$n" on media
    is "$(value media state)" off "the share stays off: $n"
    rm "$media/$n"
    run on media
    is "$rc" 0 "on works when the file is gone: $n"
done

# --- writable: the notes -------------------------------------------------------------------------
newServer
media="$S/data/media"
# The mounts: the images are at $1 with the number $2, the data at $3 with the
# number $4, and more lines of mountinfo after that.
disks() {
    printf '%s\n' "46 1 8:1 / / rw - ext4 /dev/sda1 rw" "80 46 ${1/ @/ $S/images }" "81 46 ${3/ @/ $S/data }" "${@:5}" > "$work/mountinfo"
    printf '%s %s\n' "$S" 1 "$S/images" "$2" "$S/data" "$4" > "$STUB/disks"
    export FOG_SHARE_MOUNTINFO="$work/mountinfo"
}
sameDisk="is on the same file system as an image store. When people fill that disk, captures stop."
inStore="is in an image store. Storage Sync can copy what people write there to other nodes."
# Add folder $3 as a writable share: $1 says if the note about the disk comes,
# $2 the one about the image store.
notes() {
    local text
    run add smb media "$3" --users ann --writable
    text="$rc"
    [[ $out == *"Note: $3 $sameDisk"* ]] && text+=" disk"
    [[ $out == *"Note: $3 $inStore"* ]] && text+=" store"
    is "$text" "0$([[ $1 == yes ]] && echo ' disk')$([[ $2 == yes ]] && echo ' store')" "$4"
    run remove media
}
ext4='rw - ext4 /dev/sdx1 rw' btrfs='rw - btrfs /dev/sdy1 rw'
disks "8:17 / @$ext4" 17 "8:33 / @$ext4" 33
notes no no "$media" "a disk of its own has no note"
notes yes yes "$S/images/media" "a folder in the image store has the two"
disks "8:17 /images @$ext4" 17 "8:17 /data @$ext4" 17
notes yes no "$media" "two folders of one disk"
disks "0:38 /@images @$btrfs" 51 "0:38 /@data @$btrfs" 52
notes yes no "$media" "two subvolumes of one btrfs disk"
disks "0:50 / @rw - nfs4 nas:/vol/images rw" 60 "0:50 / @rw - nfs4 nas:/vol/data rw" 60
notes yes no "$media" "two exports of one file system on a NAS"
disks "0:50 / @rw - nfs4 nas:/vol1/images rw" 60 "0:51 / @rw - nfs4 nas:/vol2/data rw" 61
notes no no "$media" "two file systems on a NAS"
mkdir "$media/in"
disks "0:38 /@images @$btrfs" 51 "8:33 / @$ext4" 33 "82 81 0:38 /@more $media/in $btrfs"
notes yes no "$media" "a mount below the folder, on the disk of the images"
disks "8:17 / @$ext4" 17 "8:33 / @$ext4" 33 "82 80 8:49 / $S/images/media $ext4"
printf '%s 49\n' "$S/images/media" >> "$STUB/disks"
notes no yes "$S/images/media" "a disk of its own in the image store"
# An additional pool counts as well.
disks "8:17 / @$ext4" 17 "8:33 / @$ext4" 33 "82 46 8:33 /pool $S/pool $ext4"
printf '%s 33\n' "$S/pool" >> "$STUB/disks"
notes yes no "$media" "the disk of an additional image store"
# The setting names a link to the image store. The link is on the disk of the
# folder in the first case.
newServer
rm "$S/etc/exports.d/fog-pools.exports"
ln -s images "$S/link"
sed -i "s|^STORAGE_image_share_path=.*|STORAGE_image_share_path='$S/link'|" "$S/opt/fog/.fogsettings"
disks "8:17 / @$ext4" 17 "8:1 /data @$ext4" 1
notes no no "$media" "the disk of a link is not the disk of the image store"
disks "0:50 / @rw - nfs4 nas:/vol/images rw" 60 "0:50 / @rw - nfs4 nas:/vol/data rw" 60
notes yes no "$media" "a linked image store on the same NAS"
newServer
run add smb media "$S/images/media" --users ann
[[ $rc -eq 0 && $out != *"captures stop"* && $out != *"Storage Sync"* ]] && ok || bad "a read-only share has none of these notes" "$out"

# SELinux. No command that changes a folder or SELinux runs.
newServer
for n in setsebool semanage chcon chown chgrp setfacl; do
    printf '#!/bin/bash\necho "${0##*/} $*" >> "$STUB/changes"\n' > "$work/bin/$n"
    chmod +x "$work/bin/$n"
done
before=$(stat -c '%u %g %a' "$media")
run add smb media "$media" --users ann --writable
has "$out" "setsebool -P samba_export_all_rw on" "the SELinux note names what a writable share needs"
has "$out" "samba_share_t" "and the type"
[[ $out != *samba_export_all_ro* ]] && ok || bad "it does not name the one for reading"
run remove media
touch "$STUB/samba_export_all_ro"
run add smb media "$media" --users ann --writable
has "$out" "samba_export_all_rw" "the right to read is not enough"
run remove media
touch "$STUB/samba_export_all_rw"
run add smb media "$media" --users ann --writable
[[ $out != *SELinux* ]] && ok || bad "no note when Samba may write"
[[ ! -e $STUB/changes ]] && ok || bad "nothing is changed for the share" "$(cat "$STUB/changes" 2>/dev/null)"
is "$(stat -c '%u %g %a' "$media")" "$before" "the owner and the mode of the folder stay"
for n in setsebool semanage chcon chown chgrp setfacl; do rm "$work/bin/$n"; done

# A name that the server does not know: a note, and the share is made.
newServer
known=$(id -un) knownGroup=$(getent group | awk -F: '$3 > 0 && $1 ~ /^[a-z]+$/ && !n++ { print $1 }')
run add smb media "$media" --users "$known, @$knownGroup"
[[ $rc -eq 0 && $out != *"does not know"* ]] && ok || bad "no note when the server knows each name" "$out"
run remove media
run add smb media "$media" --users "$known,no-such-user,@No Such Group,@$knownGroup" --writable
is "$rc" 0 "add works with a name that the server does not know"
has "$out" "This server does not know these names now: no-such-user, @No Such Group. They cannot open the share." "the note has these names only"
has "$out" 'such as DOMAIN\name or @DOMAIN\name.' "and says how to write a name of a domain"
run remove media

# Who cannot write. root can write everywhere, so this needs another account.
if [[ $EUID -ne 0 ]] && me=$(id -un 2>/dev/null); then
    cannot="These users cannot write in $media now: $me. This script does not change the owner or the mode of a folder."
    for mode in 555 655 500; do
        newServer
        chmod "$mode" "$media"
        HIDDEN=secret run add smb media "$media" --users "$me, no-such-user, @staff" --writable
        is "$rc" 0 "add works when a user cannot write (mode $mode)"
        has "$out" "$cannot" "the user is named, and no other name (mode $mode)"
        is "$(stat -c %a "$media")" "$mode" "the mode stays ($mode)"
    done
    is "$(sed 's/ bash -c.*//' "$STUB/setpriv")" "--reuid=$(id -u) --regid=$(id -g) --init-groups" "the kernel is asked as that account, with its groups"
    # Another process of the account could take these from it.
    [[ $(cat "$STUB/setpriv.env") != *secret* ]] && ok || bad "it does not get the environment of root"
    [[ ! -e $STUB/setpriv.lock ]] && ok || bad "it does not get the lock"
    is "$(cat "$STUB/setpriv.session" 2>/dev/null)" own "it does not get the terminal"
    is "$(cat "$STUB/setpriv.cwd")" / "it does not get the folder that root is in"
    run remove media
    if [[ $me == "${me,,}" && $me != "${me^^}" ]]; then
        run add smb media "$media" --users "${me^^}" --writable
        has "$out" "cannot write in $media now: ${me^^}." "a name in another letter case is the same account"
        run remove media
    fi
    touch "$STUB/setpriv-stops"
    run add smb media "$media" --users "$me" --writable
    [[ $rc -eq 0 && $out != *"cannot write"* && $out != *Killed* && ! -e $STUB/setpriv.went-on ]] && ok ||
        bad "an account that stops the process does not stop root" "$out"
    rm "$STUB/setpriv-stops"
    run remove media
    run add smb media "$media" --users "$me"
    [[ $rc -eq 0 && $out != *"cannot write"* ]] && ok || bad "a read-only share has no such note" "$out"
    run remove media
    touch "$STUB/setpriv-fails"
    run add smb media "$media" --users "$me" --writable
    [[ $rc -eq 0 && $out != *"cannot write"* ]] && ok || bad "no answer is no note" "$out"
    newServer
    run add smb media "$media" --users "$me" --writable
    [[ $rc -eq 0 && $out != *"cannot write"* ]] && ok || bad "a user who can write is not named" "$out"
    [[ -s $STUB/setpriv ]] && ok || bad "and the kernel was asked"
fi

shareVerdict
