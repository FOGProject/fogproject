#!/bin/bash
#
# bin/fog-share.sh: where a folder really is, two commands at once, the files
# that a kill leaves, and the uninstaller.
#
#   tests/fog-share-places.test.sh
#
# tests/lib/fog-share-rig.sh has the scratch server, the stubs and the checks.
#
# Exit status 0 = pass, 1 = fail.

. "$(dirname -- "${BASH_SOURCE[0]}")/lib/fog-share-rig.sh"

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

# --- off and on at the same time --------------------------------------------------------------------
# The rev changes while a command waits for the lock: this shell has the lock and
# runs an "off" without one, as the run that had it.
newServer
for want in on off; do
    run add smb "$want" "$media" --guest --web
    [[ $want == off ]] || run off on
    rev=$(value "$want" rev)
    exec 8>"$S/lock"; /usr/bin/flock 8
    : > "$STUB/log"
    (exec 8>&-; run "$want" "$want" --if-rev "$rev"; printf '%s %s' "$rc" "$out" > "$S/waiter") & waiter=$!
    # flock runs in the waiter as soon as it asks for the lock.
    for i in {1..100}; do grep -q "flock -n" "$STUB/log" && break; sleep 0.1; done
    has "$(cat "$STUB/log")" "flock -n" "a command waits for the lock ($want)"
    if [[ $want == off ]]; then runWith 'takeLock() { :; }' off off; else runWith 'takeLock() { :; }' off on; fi
    is "$rc" 0 "the run that has the lock works ($want)"
    now=$(value "$want" rev)
    exec 8>&-
    wait "$waiter"
    has "$(cat "$S/waiter")" "1 Error: The share '$want' has another rev now" "the rev is checked after the lock ($want)"
    is "$(value "$want" state) $(value "$want" rev)" "off $now" "the command that waited changes nothing ($want)"
done

# Another run turns the share just after a list read the two files, and then just
# before it reads them.
newServer
run add smb media "$media" --guest
other='eval "real_$(declare -f activeShares)"
turn() { (activeShares() { real_activeShares; }; main "$1" media >/dev/null 2>&1); }'
run off media
runWith "$other; activeShares() { real_activeShares; turn on; }" list
has "$out" "smb  media" "list shows a share that goes on while it reads"
is "$(value media state)" on "the other run was between the two reads"
runWith "$other; activeShares() { turn off; real_activeShares; }" list
has "$out" "smb  media" "list shows a share that goes off while it reads"
is "$(value media state)" off "the other run was before the read"

# Many at once: each works, and the share is in one place at the end.
for kind in smb nfs; do
    newServer
    if [[ $kind == smb ]]; then who=(--guest); else who=(--network 10.0.5.0/24); fi
    run add "$kind" media "$media" "${who[@]}" --web
    pids=()
    for i in 1 2; do
        for n in on off; do (run $n media; exit "$rc") & pids+=($!); done
    done
    # A list at any time has the share one time.
    seen=""
    for i in 1 2 3 4 5 6; do seen+=" $(value media name)"; done
    is "$seen" " media media media media media media" "a list never misses a share that another run turns ($kind)"
    st=0; for p in "${pids[@]}"; do wait "$p" || st=1; done
    is "$st" 0 "every on and off works ($kind)"
    now=$(value media state)
    if [[ $now == on ]]; then want=0; else want=1; fi
    is "$now $(find "$S/etc/fog/shares-off" -type f | wc -l)" "$([[ $want -eq 0 ]] && echo on || echo off) $want" "the share is on or off, not between ($kind)"
    run off media
    is "$rc $(value media state)" "0 off" "and off works after that ($kind)"
done

# --- the files that a kill leaves ---------------------------------------------------------------
# A kill at a move: the temporary files stay, and their names are the ones that
# the next change looks for.
strays() { find "$S/etc" -name '*tmp.*' | sort; }
newServer
for kind in smb nfs; do
    if [[ $kind == smb ]]; then who=(--guest); else who=(--network 10.0.5.0/24); fi
    runWith 'installFile() { kill -9 $$; }' add "$kind" media "$media" "${who[@]}"
    is "$rc" 137 "add is killed ($kind)"
    [[ -n $(strays) ]] && ok || bad "the kill leaves files ($kind)"
    is "$(strays | grep -vE '/(smb\.conf|fog-shares\.conf|fog-shares\.exports)\.fog-share-tmp\.[A-Za-z0-9]{6}$')" "" "each has the name of this command ($kind)"
    left=$(state)
    run list; run list --json
    is "$(state)" "$left" "list leaves them ($kind)"
    run add "$kind" media "$media" "${who[@]}"
    is "$rc $(strays)" "0 " "the next add removes them ($kind)"
    run remove media
done
run add smb media "$media" --guest
runWith 'installFile() { kill -9 $$; }' off media
has "$(strays)" "$S/etc/fog/shares-off/media.share.fog-share-tmp." "a kill while the definition is written"
run off media
is "$rc $(strays)" "0 " "the next off removes it"
# What each command removes, and what stays.
six() {
    printf '%s\n' "$S/etc/samba/smb.conf$1" "$S/etc/samba/fog-shares.conf$1" "$S/etc/exports.d/fog-shares.exports$1" "$S/etc/fog/shares-off/media.share$1"
}
stays=$(six .fog-share-tmp.abcde; six .fog-share-tmp.abcdefg; six .fog-share-tmp.ab.def; six .fog-share-tmp.; six .fog-share-old.abcdef
    printf '%s\n' "$S/etc/samba/smb.conf.tmp.abcdef" "$S/etc/samba/fog-shares.conf.tmp.abcdef" "$S/etc/exports.d/fog-shares.exports.tmp.abcdef" \
        "$S/etc/fog/shares-off/media.share.tmp.abcdef" "$S/etc/samba/other.conf.fog-share-tmp.abcdef" "$S/etc/samba/smb.conf.mine" \
        "$S/etc/exports.d/mine.exports.fog-share-tmp.abcdef" "$S/etc/samba/x.smb.conf.fog-share-tmp.abcdef")
litter() {
    mkdir -p -m 700 "$S/etc/fog/shares-off"
    six .fog-share-tmp.aB3dEf | xargs touch
    xargs touch <<< "$stays"
    echo keep > "$S/keep"
    ln -s "$S/keep" "$S/etc/samba/smb.conf.fog-share-tmp.linked"
    mkdir -p "$S/etc/samba/fog-shares.conf.fog-share-tmp.folder/in"
}
# $1 is the command that ran.
swept() {
    is "$(six .fog-share-tmp.aB3dEf | xargs ls 2>/dev/null)" "" "the leftovers are gone: $1"
    is "$(xargs ls -d <<< "$stays" 2>/dev/null | wc -l)" "$(wc -l <<< "$stays")" "every other file stays: $1"
    [[ -L $S/etc/samba/smb.conf.fog-share-tmp.linked && $(cat "$S/keep") == keep ]] && ok || bad "a link and its file stay: $1"
    [[ -d $S/etc/samba/fog-shares.conf.fog-share-tmp.folder/in ]] && ok || bad "a folder stays: $1"
}
for n in 'add smb media MEDIA --guest' 'off media' 'on media' 'remove media' 'remove none'; do
    newServer
    [[ $n == add* || $n == *none ]] || run add smb media "$media" --guest
    [[ $n != on* ]] || run off media
    litter
    left=$(state)
    run list
    is "$(state)" "$left" "list removes nothing (before: $n)"
    read -ra words <<< "${n/MEDIA/$media}"
    run "${words[@]}"
    is "$rc" "$([[ $n == *none ]] && echo 1 || echo 0)" "the command works: $n"
    swept "$n"
done
# A command that waits for the lock does not take the files of the one that has it.
newServer
litter
exec 8>"$S/lock"; /usr/bin/flock 8
FOG_SHARE_LOCK_WAIT=0 run add smb media "$media" --guest
is "$rc $(six .fog-share-tmp.aB3dEf | xargs ls | wc -l)" "1 4" "without the lock nothing is removed"
exec 8>&-
# smb.conf is a link: the temporary file is beside the real one.
newServer
mv "$S/etc/samba/smb.conf" "$S/etc/real.conf"; ln -s ../real.conf "$S/etc/samba/smb.conf"
touch "$S/etc/real.conf.fog-share-tmp.abcdef"
run add smb media "$media" --guest
is "$rc $(strays)" "0 " "the file beside the real smb.conf goes"
# The definition of a share whose name ends as a temporary file does.
newServer
run add smb a.share.fog-share-tmp. "$media" --guest
run off a.share.fog-share-tmp.
run off none
is "$(value a.share.fog-share-tmp. state)" off "a definition is not a temporary file"
# A folder of definitions that is a link is not looked in.
newServer
mkdir -p "$S/else" "$S/etc/fog"; ln -s "$S/else" "$S/etc/fog/shares-off"
touch "$S/else/a.share.fog-share-tmp.abcdef"
run off none
[[ -e $S/else/a.share.fog-share-tmp.abcdef ]] && ok || bad "nothing goes behind a link"
# No Samba folder: a file in the folder that root is in stays.
newServer
rm -r "$S/etc/samba"; mkdir "$S/cwd"; touch "$S/cwd/.fog-share-tmp.abcdef"
(cd "$S/cwd" && run off none)
[[ -e $S/cwd/.fog-share-tmp.abcdef ]] && ok || bad "without a Samba folder, the folder of the caller is not looked in"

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

newServer
run add smb media "$media" --guest; run off media
touch "$STUB/reload-fails"
out=$(error_log="$S/err"; . "$root/lib/common/uninstall.sh"; _removeFogShares; echo "rc=$? $fogShareText")
is "$out" "rc=0 " "with every share off, a Samba that does not reload shares nothing"

# The files that a kill left, and one of a run that has the lock.
for n in free held; do
    newServer
    run add smb media "$media" --guest
    litter
    [[ $n == free ]] || { exec 8>"$S/lock"; /usr/bin/flock 8; }
    out=$(error_log="$S/err"; . "$root/lib/common/uninstall.sh"; _removeFogShares 8>&-; echo "rc=$? $fogShareText")
    exec 8>&-
    if [[ $n == free ]]; then
        is "$out" "rc=0 " "the uninstaller step works with leftovers"
        swept uninstall
    else
        has "$out" "rc=0 Files with .fog-share-tmp. in the name can be left" "the uninstaller says that it left them"
        is "$(six .fog-share-tmp.aB3dEf | xargs ls | wc -l)" 4 "the files of a run that works now stay"
    fi
    is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "the include line is out ($n)"
done
# One of them cannot be removed. It is the first, and the last one can.
cannot="$S/etc/samba/fog-shares.conf.fog-share-tmp.aB3dEf"
stuck='rm() { [[ $* != *fog-shares.conf.fog-share-tmp.* ]] && command rm "$@"; }'
newServer
litter
out=$(eval "$stuck"; error_log="$S/err"; . "$root/lib/common/uninstall.sh"; _removeFogShares; echo "rc=$? $fogShareText")
is "$out" "rc=1 Could not remove $cannot" "the uninstaller names a leftover that it could not remove"
is "$(six .fog-share-tmp.aB3dEf | xargs ls 2>/dev/null)" "$cannot" "and removes the others"
newServer
litter
runWith "$stuck" add smb media "$media" --guest
is "$rc" 0 "add works when a leftover cannot be removed"
has "$out" "Could not remove $cannot" "and names it"
# The uninstaller has the lock until everything is out.
newServer
run add smb media "$media" --guest
run add nfs disk "$S/images/media" --network 10.0.0.0/8
run add smb gone "$media" --guest; run off gone
out=$(bash -c '. "$1"
    held() { if (exec 8>"$LOCK_FILE"; /usr/bin/flock -n 8); then echo "free: $1"; else echo "held: $1"; fi >&3; }
    installFile() { held "${2##*/}"; command mv -f -- "$1" "$2"; }
    rm() { held "${!#}"; command rm "$@"; }
    removeAllShares; held after' _ "$script" 3>&1 >/dev/null 2>&1)
is "${out//"$S/etc/"/}" "held: smb.conf
held: samba/fog-shares.conf
held: exports.d/fog-shares.exports
held: fog/shares-off/gone.share
free: after" "the lock is held for each file"
# A signal while the uninstaller has its temporary file.
for n in HUP INT TERM; do
    newServer
    run add smb media "$media" --guest
    # The pipe of the $( ) is open until the last process of it ends.
    out=$(SIG="$n" bash -c '. "$1"; installFile() { kill -s "$SIG" "$$" "$BASHPID"; mv -f -- "$1" "$2"; }; removeAllShares' _ "$script" 2>&1)
    is "$(strays)" "" "a signal leaves no temporary file ($n)"
    is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "the include line is out ($n)"
done

# Shares that are off, one whose end failed, and the copy that the installer made.
newServer
run add smb media "$media" --guest; run off media
run add smb kept "$S/data/my files" --guest
mkdir -p "$S/data/p" "$S/data/q"; run add nfs disk "$S/data/p" --network 10.0.0.0/8; run off disk
run add nfs stuck "$S/data/q" --network 10.0.0.0/8
touch "$STUB/etab-stuck" "$STUB/unexport-fails"; run off stuck; rm "$STUB/unexport-fails"
is "$(value stuck state)" "still shared" "a share that did not end"
echo x > "$S/etc/fog/shares-off/bad.share"
mkdir -p "$S/opt/fog/bin"; cp "$script" "$S/opt/fog/bin/fog-share"; touch "$S/opt/fog/bin/other"
: > "$STUB/log"
out=$(error_log="$S/err"; fogprogramdir="$S/opt/fog"; . "$root/lib/common/uninstall.sh"; _fogShareFiles; _removeFogShares; echo "rc=$? $fogShareText")
for n in media disk stuck bad; do has "$out" "shares-off/$n.share" "the uninstaller names the definition: $n"; done
has "$out" "rc=0" "the uninstaller step works with shares that are off"
is "$(find "$S/etc/fog" -mindepth 1)" "" "no definition is left"
is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "the include line is out"
[[ ! -e $S/etc/samba/fog-shares.conf && ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "both files are gone"
[[ $(etab) != *"$S/data/q"* ]] && ok || bad "the share that did not end is ended" "$(etab)"
is "$(ls "$S/opt/fog/bin")" other "the copy of the script is gone, and another command stays"
has "$out" "WARNING: $S/etc/fog/shares-off/bad.share cannot be read, so it is not known if its share has ended" "the damaged definition is said"
# The share that did not end is the only one, so there is no exports file.
for n in works stays; do
    newServer
    run add nfs stuck "$S/data/media" --network 10.0.0.0/8
    run add nfs disk "$S/images/media" --network 10.0.0.0/8; run off disk
    touch "$STUB/etab-stuck" "$STUB/unexport-fails"; run off stuck
    run remove disk
    [[ ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "no exports file is there"
    [[ $n == stays ]] || rm "$STUB/etab-stuck" "$STUB/unexport-fails"
    out=$(error_log="$S/err"; . "$root/lib/common/uninstall.sh"; _removeFogShares; echo "rc=$? $fogShareText")
    if [[ $n == works ]]; then
        # The warning is about the folder of the administrator that is not there.
        is "${out%% *} $(grep -c "^$S/data/media" "$S/etab")" "rc=0 0" "the uninstaller ends it without an exports file"
    else
        is "${out%% *}" "rc=1" "the uninstaller fails when it stays"
        has "$out" "$S/data/media is still shared over NFS" "and names the folder"
    fi
done
# From a folder without bin/fog-share.sh, the copy does the work.
newServer
run add nfs disk "$S/data/media" --network 10.0.0.0/8
mkdir -p "$S/opt/fog/bin" "$S/lib/common"
cp "$script" "$S/opt/fog/bin/fog-share"; cp "$root/lib/common/uninstall.sh" "$S/lib/common/"
out=$(error_log="$S/err"; fogprogramdir="$S/opt/fog"; . "$S/lib/common/uninstall.sh"; _removeFogShares; echo "rc=$?")
is "$out $(etab | grep -c media)" "rc=0 0" "the uninstaller uses the copy"
[[ ! -e $S/opt/fog/bin ]] && ok || bad "then it removes the copy, and the empty folder"

# The installer. install(1) cannot give a file to root here, so the owner is
# checked in its arguments.
newServer
out=$(
    . "$root/lib/common/functions.sh" >/dev/null 2>&1
    dots() { :; }
    errorStat() { echo "st=$1"; }
    chown() { :; }
    install() {
        echo "$*" > "$S/install"
        local -a a=()
        while [[ $# -gt 0 ]]; do case "$1" in -o|-g) shift 2 ;; *) a+=("$1"); shift ;; esac; done
        command install "${a[@]}"
    }
    umask 077
    error_log="$S/err" workingdir="$root/bin" fogprogramdir="$S/opt/fog"
    installUtilities
)
is "$out" "st=0" "the installer copies the script"
has "$(cat "$S/install")" "-o root -g root -m 0755" "it gives the copy to root"
cmp -s "$script" "$S/opt/fog/bin/fog-share" && ok || bad "the copy is the script"
is "$(stat -c %a "$S/opt/fog/bin/fog-share") $(stat -c %A "$S/opt/fog/bin" | cut -c10)" "755 x" "every account can start it"
bash "$S/opt/fog/bin/fog-share" --help | grep '^  fog-share off <name>' >/dev/null && ok || bad "the copy runs under its own name"
body=$(sed -n '/^uninstallFOG() {/,$p' "$root/lib/common/uninstall.sh")
has "$body" '_ifPresent "$fogprogramdir/bin/fog-share"' "uninstallFOG names the copy"
is "$(grep -oE '^ +(_removeFogShares|_removeEtcFog)' <<< "$body" | tr -d ' ' | tr '\n' ' ')" "_removeFogShares _removeEtcFog " \
    "the definitions are read before /etc/fog goes"
has "$body" "_fogShareFiles" "uninstallFOG names the shares"
has "$body" "_fogShareCopies" "uninstallFOG names the copies"
has "$body" 'echo "$fogShareText"' "uninstallFOG shows what the step says"
has "$body" "_removeFogShares" "uninstallFOG removes the shares"
is "$(grep -rlE 'fog-shares|smb\.conf' "$root/lib" "$root/bin" "$root/packages/web/src" | sort)" "$script" \
    "no installer step names the files of the shares, so an update keeps them"

shareVerdict
