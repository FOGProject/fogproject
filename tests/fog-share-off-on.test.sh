#!/bin/bash
#
# bin/fog-share.sh: off and on, the mark for the web page, and list --json (#3817).
#
#   tests/fog-share-off-on.test.sh
#
# tests/lib/fog-share-rig.sh has the scratch server, the stubs and the checks.
#
# Exit status 0 = pass, 1 = fail.

. "$(dirname -- "${BASH_SOURCE[0]}")/lib/fog-share-rig.sh"

# --- off and on: SMB -----------------------------------------------------------------------------
newServer
off="$S/etc/fog/shares-off"
run add smb Media "$S/data/my files" --users 'ann, @staff,DOM\bob' --network 10.0.5.0/24 --network fd00:5::/64
before=$(state)
: > "$STUB/log"
run off mEDIA
is "$rc" 0 "off works, any letter case"
has "$out" "Turned off the share Media" "it says so, with the name as it was given"
is "$(cat "$S/etc/samba/fog-shares.conf")" "# Written by FOG's bin/fog-share.sh. Do not edit. Use that script to add or remove a share.
[global]" "the file stays, without a share"
is "$(tail -n 1 "$S/etc/samba/smb.conf")" "include = $S/etc/samba/fog-shares.conf" "the include line stays"
has "$(cat "$STUB/log")" "systemctl reload smb" "off reloads Samba"
has "$(cat "$STUB/log")" "close-share Media" "off closes the open connections"
# The reload of the unit does not reach the smbd of a client that is connected.
# The smbd of a client that has the share open keeps it until the last reload.
is "$(grep -E 'systemctl reload|smbcontrol .*(reload-config|close-share)' "$STUB/log")" "systemctl reload smb
smbcontrol smbd reload-config
smbcontrol smbd close-share Media
smbcontrol smbd reload-config" "each smbd reads the new file before the close and after it"
is "$(ls "$off")" "media.share" "one definition, in lower case"
is "$(stat -c %a "$off/media.share") $(stat -c %a "$off")" "600 700" "only root can read it"
is "$(cat "$off/media.share")" "# Written by FOG's bin/fog-share.sh. Do not edit. Use that script to add or remove a share.
kind=smb
name=Media
path=$S/data/my files
users=ann, @staff, DOM\\bob
guest=0
networks=10.0.5.0/24 fd00:5::/64
web=0
rev=
fsid=
ended=1
access=read-only
end" "the text of a definition"
run list
is "$rc $out" "0 smb  Media  $S/data/my files  read-only  users: ann, @staff, DOM\\bob  networks: 10.0.5.0/24, fd00:5::/64  (off)" "list shows it as off"
refused "which 'off' took out" add smb media "$media" --guest
refused "which 'off' took out" add nfs MEDIA "$media" --network 10.0.0.0/8
offState=$(state)
run off media
is "$rc" 0 "off two times is no error"
has "$out" "is off already" "it says so"
is "$(state)" "$offState" "and changes nothing"
run on MEDIA
is "$rc" 0 "on works"
[[ $rc -eq 0 ]] || printf '%s\n' "$out"
has "$out" "Turned on the SMB share Media for $S/data/my files" "on says what it shares"
is "$(state)" "$before" "every file is as it was before the off"
is "$(copies)" 1 "on makes no new copy of smb.conf"
: > "$STUB/log"
run on media
is "$rc" 0 "on two times is no error"
has "$out" "is on already" "it says so"
has "$(cat "$STUB/log")" "systemctl reload smb" "it reloads Samba, for a run that was killed before that"
is "$(state)" "$before" "and changes nothing"
refused "There is no share" off nothing
refused "There is no share" on nothing
for n in "" 'a/b' ../media '*' global; do
    refused "name" off "$n"
    refused "name" on "$n"
done
refused "needs one name" on
refused "needs one name" off media extra
refused "needs one name" off media --if-rev
refused "needs one name" off media --force x
refused "takes only --json" list --all

# A guest share, beside one that stays on.
newServer
run add smb one "$media" --guest
run add smb two "$S/data/my files" --guest
before=$(cat "$S/etc/samba/fog-shares.conf")
run off one
has "$(cat "$S/etc/samba/fog-shares.conf")" "[two]" "the other share stays on"
run remove two
has "$(cat "$S/etc/samba/smb.conf")" "fog-shares.conf" "the last active share leaves the include line for the one that is off"
run add smb two "$S/data/my files" --guest
run on one
is "$(copies)" 1 "still one copy of smb.conf"
is "$(sort "$S/etc/samba/fog-shares.conf")" "$(sort <<< "$before")" "a guest share comes back as it was"
run off one; run off two
run remove two
has "$(cat "$S/etc/samba/smb.conf")" "fog-shares.conf" "a share that is off and goes leaves it too"
run remove ONE
is "$rc" 0 "remove clears a share that is off"
has "$out" "The folder and its files are still there" "it says what stays"
is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "the last one takes the include line out"
[[ ! -e $S/etc/samba/fog-shares.conf ]] && ok || bad "and the file"
is "$(ls "$S/etc/fog/shares-off")" "" "and no definition is left"
has "$out" "$(ls "$S"/etc/samba/smb.conf.fog-share.*)" "it names the copy of smb.conf"
run list
is "$rc $out" "0 There are no shares." "nothing is left to list"
# Samba is gone by now.
run add smb one "$media" --guest
run off one
mv "$work/bin/testparm" "$work/testparm.keep"
run remove one
is "$rc" 0 "remove clears a share that is off without Samba"
mv "$work/testparm.keep" "$work/bin/testparm"

# --- off and on: NFS -----------------------------------------------------------------------------
newServer
off="$S/etc/fog/shares-off"
mkdir "$S/data/two words"
run add nfs Disk "$S/data/two words" --network 10.0.5.0/24 --network fd00:5::/64
before=$(cat "$S/etc/exports.d/fog-shares.exports")
run off disk
is "$rc" 0 "off works for NFS"
is "$(cat "$S/etc/exports.d/fog-shares.exports")" "# Written by FOG's bin/fog-share.sh. Do not edit. Use that script to add or remove a share." "the file keeps only its header"
[[ $(etab) != *words* ]] && ok || bad "the folder is not exported" "$(etab)"
has "$(cat "$off/disk.share")" "path=$S/data/two words" "the path is stored without an escape"
run list
is "$out" "nfs  Disk  $S/data/two words  read-only  networks: 10.0.5.0/24, fd00:5::/64  (off)" "list shows it as off"
run add nfs other "$media" --network 10.0.0.0/8
has "$(cat "$S/etc/exports.d/fog-shares.exports")" "fsid=1002)" "add does not take the fsid of a share that is off"
run on DISK
is "$rc" 0 "on works for NFS"
has "$out" "Turned on the NFS share Disk" "it says so"
is "$(etab | grep words)" "$S/data/two\\040words	10.0.5.0/24 1003
$S/data/two\\040words	fd00:5::/64 1003" "each client has the folder again, with a new fsid"
[[ $before == *"fsid=1001"* && ! -e $off/disk.share ]] && ok || bad "the first fsid was 1001 and the definition is gone" "$before"
run off disk; run off other; run remove other
[[ ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "the last active share takes the file with it"
run on disk
is "$rc" 0 "on makes the exports file again"
run off disk; run remove disk
[[ $rc -eq 0 && ! -e $S/etc/exports.d/fog-shares.exports && ! -e $off/disk.share ]] && ok || bad "remove clears an NFS share that is off" "$out"

# In the file and not in the table: on starts it, and off works too.
run add nfs disk "$media" --network 10.0.5.0/24
: > "$S/etab"
is "$(value disk state)" "not active" "the state of an NFS share that is not exported"
run on disk
is "$rc" 0 "on starts it"
is "$(value disk state)" on "it is on"
: > "$S/etab"
run off disk
is "$(value disk state)" off "off takes it out of the file"

# --- the mark and the rev ------------------------------------------------------------------------
newServer
uuid='^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'
run add smb plain "$media" --guest
is "$(value plain marked) $(value plain rev)" "false null" "a share is not marked by default"
[[ $(cat "$S/etc/samba/fog-shares.conf") != *web* ]] && ok || bad "its text has no mark"
other=00000000-0000-0000-0000-000000000000
for n in on off; do refused "is not marked for the web page" $n plain --if-rev "$other"; done
run off plain
for n in on off; do refused "is not marked for the web page" $n plain --if-rev "$other"; done
for kind in smb nfs; do
    newServer
    if [[ $kind == smb ]]; then who=(--guest); else who=(--network 10.0.5.0/24); fi
    run add "$kind" near "$S/data" "${who[@]}" --web
    run add "$kind" Media "$S/images/media" --web "${who[@]}"
    is "$rc" 0 "add --web works ($kind)"
    has "$out" "the web page of FOG may turn it off and on" "it says what the mark does ($kind)"
    near=$(value near rev)
    r1=$(value Media rev)
    [[ $r1 =~ $uuid && $near =~ $uuid && $near != "$r1" ]] && ok || bad "each share has a random rev ($kind)" "$r1 $near"
    is "$(value Media marked)" true "it is marked ($kind)"
    run list
    has "$out" "  (web)" "list shows the mark ($kind)"
    # With the rev: works, and the rev stays.
    run off media --if-rev "$r1"
    is "$rc" 0 "off --if-rev works ($kind)"
    is "$(value Media state) $(value Media rev) $(value Media marked)" "off $r1 true" "the rev and the mark stay ($kind)"
    run off media --if-rev "$r1"
    is "$rc $(value Media rev)" "0 $r1" "off --if-rev two times is no error and keeps the rev ($kind)"
    run on media --if-rev "$r1"
    is "$rc" 0 "on --if-rev works ($kind)"
    is "$(value Media state) $(value Media rev) $(value Media marked)" "on $r1 true" "the rev and the mark stay again ($kind)"
    run on media --if-rev "$r1"
    is "$rc $(value Media rev)" "0 $r1" "on --if-rev two times is no error and keeps the rev ($kind)"
    # Without it: a new one each time, also when there is nothing to turn. The
    # old one is refused from then on.
    seen=" $r1 "
    for n in on off off on; do
        run $n media
        is "$rc" 0 "$n works without the rev ($kind)"
        r2=$(value Media rev)
        [[ $r2 =~ $uuid && $seen != *" $r2 "* ]] && ok || bad "$n makes a new rev ($kind)" "$r2"
        seen+="$r2 "
        refused "has another rev now" $n media --if-rev "$r1"
    done
    is "$(value near rev) $(value near state)" "$near on" "the other share keeps its rev ($kind)"
    [[ $kind == nfs ]] || for n in "" x "$other " "$r2"$'\n' '*'; do refused "--if-rev needs a rev" off media --if-rev "$n"; done
    run remove media
    run add "$kind" media "$S/images/media" "${who[@]}"
    is "$(value media marked)" false "a share that is added again without --web is not marked ($kind)"
done

# Two changes in one second: the second one fails, and the copy of the first stays.
newServer
printf '#!/bin/bash\necho 20260101.000000\n' > "$work/bin/date"; chmod +x "$work/bin/date"
run add smb media "$media" --guest
run remove media
first="$S/etc/samba/smb.conf.fog-share.20260101.000000"
[[ -e $first ]] && ok || bad "the first change keeps a copy of smb.conf"
echo '# changed since' >> "$S/etc/samba/smb.conf"
touch "$STUB/reload-fails"
refused "The old files are back" add smb media "$media" --guest
rm "$STUB/reload-fails"
run add smb media "$media" --guest
is "$rc $([[ $(cat "$first") == *"changed since"* ]] && echo new || echo old)" "0 old" "the copy of the first change is as it was"
has "$(cat "$first.1" 2>/dev/null)" "changed since" "the next change has a copy of its own"
rm "$work/bin/date"

# --- list --json ---------------------------------------------------------------------------------
newServer
run list --json
is "$rc $(php -r 'echo json_encode(json_decode($argv[1]));' "$out")" "0 []" "no share is an empty list"
run add smb Guests "$S/data/my files" --guest
run add smb media "$media" --users 'ann, @staff,DOM\bob' --network 10.0.5.0/24 --network fd00:5::/64
run add nfs disk "$S/images/media" --network 10.0.0.0/8 --web
run off media; run off disk
rev=$(value disk rev)
run list --json
is "$rc" 0 "list --json works"
is "$(php -r 'echo json_encode(json_decode($argv[1]), JSON_UNESCAPED_SLASHES);' "$out")" \
    "[{\"name\":\"Guests\",\"kind\":\"smb\",\"path\":\"$S/data/my files\",\"who\":{\"users\":[],\"guest\":true,\"networks\":[]},\"access\":\"read-only\",\"marked\":false,\"state\":\"on\",\"rev\":null},$(
    )"'{"name":"disk","kind":"nfs","path":"'"$S/images/media"'","who":{"users":[],"guest":false,"networks":["10.0.0.0/8"]},"access":"read-only","marked":true,"state":"off","rev":"'"$rev"'"},'$(
    )'{"name":"media","kind":"smb","path":"'"$media"'","who":{"users":["ann","@staff","DOM\\bob"],"guest":false,"networks":["10.0.5.0/24","fd00:5::/64"]},"access":"read-only","marked":false,"state":"off","rev":null}]' \
    "the whole answer"
has "$out" 'DOM\\bob' "a \\ is escaped"
# The byte that this script puts between two fields must not move them.
newServer
run add smb media "$media" --guest
sed -i "s|path = .*|path = /a"$'\x1f'"b|" "$S/etc/samba/fog-shares.conf"
is "$(value media path) $(value media state) $(value media who.guest)" "/ab on true" "the separator in a file is left out"
# A file that somebody changed by hand must not break the JSON.
newServer
run add smb media "$media" --guest
{ printf '[evil"\\name]\n    path = /a"b\\c\td%be\x01f&\n' '\xff'; printf '    valid users = x"y\\z\n[global]\n'; } > "$work/evil"
sed -i '/^\[global\]$/d' "$S/etc/samba/fog-shares.conf"; cat "$work/evil" >> "$S/etc/samba/fog-shares.conf"
run list --json
is "$(php -r '$a = json_decode($argv[1], true); echo $a[1]["name"], "|", bin2hex($a[1]["path"]), "|", $a[1]["who"]["users"][0], "|", count($a);' "$out")" \
    "evil\"\\name|$(printf '/a"b\\c\td\xef\xbf\xbde\x01f&' | od -An -v -tx1 | tr -d ' \n')|xy\\z|2" "every value is escaped, and a user has the name that Samba reads"

# --- off and on: failures ------------------------------------------------------------------------
newServer
run add smb media "$media" --guest --web
touch "$STUB/reload-fails"
run off media
has "$out" "can still be shared until you restart Samba. Then run 'off media' again." "it says what to do"
still "Samba does not reload"
rev=$(value media rev)
run off media
still "Samba does not reload the second time"
[[ $(value media rev) != "$rev" ]] && ok || bad "an off that fails again makes a new rev all the same"
rev=$(value media rev)
rm "$STUB/reload-fails"
run off media --if-rev "$rev"
is "$rc $(value media state) $(value media rev)" "0 off $rev" "off again finishes it"
touch "$STUB/reload-fails"
run on media
is "$rc" 1 "on: Samba does not reload"
[[ $(cat "$S/etc/samba/fog-shares.conf") != *"[media]"* ]] && ok || bad "the share is out of the file again"
is "$(value media state)" "still shared" "nobody knows what Samba has now, so the state is not off"
rm "$STUB/reload-fails"
run on media
is "$rc $(value media state)" "0 on" "on works from there"
# Reloads fail one time only: the rollback is confirmed.
run off media
cat > "$work/once" <<'EOF'
reloadSamba() { SAMBA_STOPPED=0; [[ -e $STUB/once ]] || { touch "$STUB/once"; return 1; }; }
EOF
runWith ". $work/once" on media
is "$rc" 1 "on: one reload fails"
has "$out" "The old configuration is back" "the rollback works"
is "$(value media state)" off "the share is off"
has "$(cat "$STUB/log")" "close-share media" "a client that connected before the rollback is closed"
rm "$STUB/once"; touch "$STUB/smbcontrol-fails"
runWith ". $work/once" on media
is "$rc $(value media state)" "1 still shared" "on: such a client stays, so the state is not off"
rm "$STUB/once" "$STUB/smbcontrol-fails"
run off media
is "$rc $(value media state)" "0 off" "off finishes it"
runWith ". $work/once; eval \"real_\$(declare -f reloadSamba)\"; reloadSamba() { [[ ! -e \$STUB/once ]] || kill -9 \$\$; real_reloadSamba; }" on media
is "$rc $(value media state)" "137 still shared" "on: a kill before the rollback is confirmed, so the state is not off"
rm "$STUB/once"
run off media
is "$rc $(value media state)" "0 off" "off finishes it again"

newServer
run add smb media "$media" --guest
touch "$STUB/close-fails"
run off media
has "$out" "STILL SHARED with the clients that are connected" "an open connection that stays is said"
still "Samba does not close the connections"
rm "$STUB/close-fails"
touch "$STUB/smbcontrol-fails"
run off media
has "$out" "can still be shared until you restart Samba" "a client that keeps the old shares is said"
still "the message does not reach the smbd of each client"
rm "$STUB/smbcontrol-fails"
is "$(stat -c %a "$S/lock")" 600 "only root can open the lock"
run remove media
is "$rc $(value media state)" "0 none" "remove works from there"
is "$(cat "$S/etc/samba/smb.conf")" "$smbconf" "and takes the include line out"
newServer
run add smb media "$media" --guest
touch "$STUB/reload-fails"
run off media; run remove media
is "$rc" 1 "remove does not forget a share that it cannot end"
has "$out" "Then run 'remove media' again" "it says what to do"
is "$(value media state)" "still shared" "the share is still listed"

newServer
run add smb media "$media" --guest
touch "$STUB/testparm-fails"
run off media
has "$out" "Samba can keep the share until it reads a correct file" "an error in smb.conf is said"
rm "$STUB/testparm-fails"
still "smb.conf has an error"
newServer
run add smb media "$media" --guest
touch "$STUB/samba-stopped"
run off media
is "$rc $(value media state)" "0 off" "a Samba that does not run shares nothing"

newServer
run add nfs media "$media" --network 10.0.5.0/24
touch "$STUB/etab-stuck" "$STUB/unexport-fails"
run off media
has "$out" "$media is STILL SHARED over NFS. Restart the NFS server to end it. Then run 'off media' again." "an export that stays is said"
still "the export stays"
run off media
still "the export stays the second time"
# "on" gives a new fsid. The export with the old one must not be forgotten.
before=$(state)
refused "STILL SHARED" on media
is "$(state)" "$before" "on: the definition keeps the fsid of the export that stays"
run off media
still "the export stays after a failed on"
run remove media
is "$rc $(value media state)" "1 still shared" "remove does not forget it after a failed on"
rm "$STUB/etab-stuck" "$STUB/unexport-fails"
run on media
is "$rc $(value media state) $(etab | grep -c "^$media[[:blank:]]")" "0 on 1" "on ends the old export, then makes one new export"
has "$out" "was in the state 'still shared', so it was turned off first" "it says so"
run off media
is "$rc $(value media state)" "0 off" "off again ends the export"
# The table counts, whatever the definition says.
printf '%s\t10.0.5.0/24(ro,sync,%s,sec=sys)\n' "$media" "$(grep '^fsid=' "$S/etc/fog/shares-off/media.share")" >> "$S/etab"
is "$(value media state)" "still shared" "a share that is off and exported is not off"
touch "$STUB/exportfs-fails"
: > "$S/etab"
run on media
is "$rc" 1 "on: the NFS server does not take the share"
is "$(value media state)" off "the share stays off"
newServer
run add nfs media "$media" --network 10.0.5.0/24
grep '^/' "$S/etc/exports.d/fog-shares.exports" >> "$S/etc/exports"
run off media
has "$out" "$S/etc/exports also exports $media" "the file that still exports the folder is named"
still "a file of the administrator has the same line"

# --- off and on: a full disk, and a kill -----------------------------------------------------------
# A full disk, at each write. The first one is the definition.
newServer
run add smb media "$media" --users 'DOM\bob' --web
before=$(state)
out=$(trap '' XFSZ; ulimit -f 0; run off media 2>/dev/null; printf '%s\nrc=%s' "$out" "$rc")
is "${out##*rc=}" 1 "off: no room for the definition is an error"
has "$out" "Could not write $S/etc/fog/shares-off/media.share. Nothing was changed." "it says so"
is "$(state)" "$before" "nothing changes, and no part of a definition is left"
echo 1 > "$STUB/mv-fails"
refused "Could not write $S/etc/fog/shares-off/media.share. Nothing was changed." off media
is "$(rm "$STUB/mv-fails"; value media state)" on "the share is still on"
echo 2 > "$STUB/mv-fails"
refused "The folder is still shared" off media
is "$(rm "$STUB/mv-fails"; value media state)" on "the share is still on when its file cannot change"
echo 3 > "$STUB/mv-fails"
run off media
rm "$STUB/mv-fails"
still "the last write fails"
run off media
is "$rc $(value media state)" "0 off" "off again finishes it"
before=$(state)
out=$(trap '' XFSZ; ulimit -f 0; run on media 2>/dev/null; printf '%s\nrc=%s' "$out" "$rc")
is "${out##*rc=}" 1 "on: no room is an error"
has "$out" "Nothing was changed." "it says so"
is "$(state)" "$before" "the share stays off"
# Without the include line, so that on would make a copy of smb.conf.
printf '%s\n' "$smbconf" > "$S/etc/samba/smb.conf"
echo 1 > "$STUB/mv-fails"
refused "Could not write $S/etc/fog/shares-off/media.share. Nothing was changed." on media
echo 1 > "$STUB/mv-fails"
run remove media
is "$rc" 0 "remove has no file to change without the include line"
rm "$STUB/mv-fails"
run add smb media "$media" --guest
run off media
echo 1 > "$STUB/mv-fails"
refused "Could not change" remove media
[[ $out != *"still shared"* ]] && ok || bad "remove does not say that a share that is off is shared" "$out"
rm "$STUB/mv-fails"

# A kill at each point.
newServer
run add smb media "$media" --guest
runWith 'endShare() { kill -9 $$; }' off media
[[ -e $S/etc/fog/shares-off/media.share ]] && ok || bad "a kill after the definition leaves it"
is "$rc $(value media state)" "137 on" "stored and active at once counts as active"
run remove media
is "$(value media state)" none "remove clears the two"
[[ ! -e $S/etc/fog/shares-off/media.share ]] && ok || bad "the definition is gone too"
run add smb media "$media" --guest
runWith 'closeShare() { kill -9 $$; }' off media
is "$rc $(value media state)" "137 still shared" "a kill before the end is confirmed: not off"
run off media
is "$rc $(value media state)" "0 off" "off finishes it"
runWith 'rm() { case "$*" in *shares-off*) kill -9 $$ ;; esac; command rm "$@"; }' on media
is "$rc $(value media state)" "137 on" "a kill after on made it active: on"
has "$(cat "$S/etc/fog/shares-off/media.share")" "ended=0" "its definition does not say off"
# As after an old copy of the file came back.
sed -i 's/^ended=.*/ended=1/' "$S/etc/fog/shares-off/media.share"
touch "$STUB/reload-fails"
run remove media
is "$rc $(value media state)" "1 none" "a remove that fails does not leave a share that says off"
rm "$STUB/reload-fails"

# --- a definition that must not be used ----------------------------------------------------------
newServer
off="$S/etc/fog/shares-off"
run add nfs media "$media" --network 10.0.5.0/24 --web
run add smb good "$S/data/my files" --guest
run off media
cp -p "$off/media.share" "$work/def"
# Put the definition back after a check of a wrong one.
restore() { rm -rf "$off/media.share"; cp -p "$work/def" "$off/media.share"; }
# Every command refuses the file. The commands share one check, so one of them
# is enough for the many damaged files below.
wrong() {
    refused "so it is not used" on media
    run list
    is "$rc" 1 "list is not complete, so it is an error: $1"
    has "$out" "WARNING: $off/media.share" "list names the file: $1"
    has "$out" "smb  good" "the other shares are listed: $1"
    restore
}
: > "$off/media.share"
for n in "off media" "remove media" "off media --if-rev 00000000-0000-0000-0000-000000000000"; do refused "so it is not used" $n; done
refused "" add smb media "$media" --guest
is "$(value good state) $(value media state)" "on none" "the JSON has the other share"
wrong "empty"
sed -i '$d' "$off/media.share"; wrong "the end is missing"
head -c 100 "$work/def" > "$off/media.share"; wrong "half of it"
echo more >> "$off/media.share"; wrong "more after the end"
head -c 300 /dev/urandom > "$off/media.share"; wrong "noise"
for n in 's/^kind=.*/kind=ftp/' 's/^kind=.*/kind=smb/' 's/^name=.*/name=other/' 's/^path=.*/path=relative/' 's/^path=.*/path=\/a"b/' \
    's/^guest=.*/guest=1/' 's/^guest=.*/guest=/' 's/^networks=.*/networks=/' 's/^networks=.*/networks=*/' 's/^web=.*/web=0/' 's/^web=.*/web=yes/' \
    's/^rev=.*/rev=/' 's/^rev=.*/rev=x/' 's/^fsid=.*/fsid=/' 's/^fsid=.*/fsid=1 2/' 's/^ended=.*/ended=/' 's/^path=/Path=/' '1s/^/#/' 's/$/\r/' \
    's/^access=.*/access=/' 's/^access=.*/access=writable/' 's/^access=.*/access=x/'; do
    sed -i "$n" "$off/media.share"; wrong "$n"
done
chmod 620 "$off/media.share"; wrong "another account can change it"
chmod 602 "$off/media.share"; wrong "every account can change it"
printf '%s' "$off/media.share" > "$STUB/foreign"
for n in on off remove; do refused "not a file that only root can change" $n media; done
rm "$STUB/foreign"
mkdir "$S/elsewhere"
cp -p "$work/def" "$S/elsewhere/media.share"
ln -sf "$S/elsewhere/media.share" "$off/media.share"; wrong "a link"
ln -sf "$S/none" "$off/media.share"; wrong "a link to nothing"
rm "$off/media.share"; mkdir "$off/media.share"; wrong "a folder"
# At the place where off writes: the link is not followed and not replaced.
run on media
ln -s "$S/elsewhere/media.share" "$off/media.share"
refused "Could not write $off/media.share. Nothing was changed." off media
cmp -s "$work/def" "$S/elsewhere/media.share" && ok || bad "the file that the link names is as it was"
is "$(value media state)" on "the share stays on"
rm "$off/media.share"
mkdir "$off/media.share"
refused "Could not write $off/media.share. Nothing was changed." off media
rmdir "$off/media.share"
# The folder of the definitions.
run off media
chmod 770 "$off"
for n in "on media" "off media" "remove media" "off good" "add smb x $media --guest" list "list --json"; do
    refused "must be a folder of root" $n
done
chmod 700 "$off"
printf '%s' "$off" > "$STUB/foreign"
refused "must be a folder of root" on media
rm "$STUB/foreign"
mv "$off" "$S/elsewhere/off"; ln -s "$S/elsewhere/off" "$off"
refused "must be a folder of root" on media
rm "$off"; mv "$S/elsewhere/off" "$off"
run on media
is "$rc" 0 "it works again after that"

# "on" does not trust the stored values: it runs the checks of "add".
newServer
off="$S/etc/fog/shares-off"
run add smb media "$media" --users ann
run off media
cp -p "$off/media.share" "$work/def"
while IFS='|' read -r change want; do
    sed -i "$change" "$off/media.share"
    refused "$want" on media
    is "$(value media state)" off "the share stays off: $change"
    cp -p "$work/def" "$off/media.share"
done <<EOF
s/^users=.*/users=root/|--users cannot name root
s/^users=.*/users=ann, toor/|--users cannot name root
s/^networks=.*/networks=0.0.0.0\/0/|too wide
s/^path=.*/path=\/etc/|/etc is a system folder
EOF
sed -i "s|^path=.*|path=$S/opt/fog/snapins|" "$off/media.share"
refused "FOG keeps for itself" on media
cp -p "$work/def" "$off/media.share"
printf '[media]\n\tpath = /srv/z\n' >> "$S/etc/samba/smb.conf"
refused "Samba already has a share" on media

# --- the folder of a share that is off changed ---------------------------------------------------
for kind in smb nfs; do
    newServer
    if [[ $kind == smb ]]; then who=(--guest); else who=(--network 10.0.5.0/24); fi
    mkdir -p "$S/data/up/a b"
    run add "$kind" share "$S/data/up/a b" "${who[@]}"
    # Gone while it is on: off works, on does not.
    mv "$S/data/up/a b" "$S/data/moved"
    run off share
    is "$rc $(value share state)" "0 off" "off works without the folder ($kind)"
    refused "is not a folder" on share
    is "$(value share state)" off "the share stays off ($kind)"
    # A link to the same files, and to a folder that a share cannot have.
    ln -s "$S/data/moved" "$S/data/up/a b"
    refused "is a link now" on share
    ln -sfn "$S/opt/fog" "$S/data/up/a b"
    refused "FOG keeps for itself" on share
    rm "$S/data/up/a b"
    mkdir "$S/data/up2" "$S/data/up2/a b"; rmdir "$S/data/up"; ln -s "$S/data/up2" "$S/data/up"
    refused "is a link now" on share
    rm "$S/data/up"; mkdir "$S/data/up"; mv "$S/data/moved" "$S/data/up/a b"
    # An image was captured into it.
    touch "$S/data/up/a b/d1p1.img"
    refused "folder of a captured image" on share
    rm "$S/data/up/a b/d1p1.img"
    run on share
    is "$rc $(value share state)" "0 on" "on works when the folder is as it was ($kind)"
    run off share
    rm -r "$S/data/up"
    run remove share
    is "$rc $(value share state)" "0 none" "remove clears a share that is off without the folder ($kind)"
    has "$out" "does not exist now" "and says that the folder is gone ($kind)"
done

shareVerdict
