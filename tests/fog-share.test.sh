#!/bin/bash
#
# bin/fog-share.sh: the arguments, the folders, the SMB shares and the NFS shares (#3808).
#
#   tests/fog-share.test.sh
#
# tests/lib/fog-share-rig.sh has the scratch server, the stubs and the checks.
#
# Exit status 0 = pass, 1 = fail.

. "$(dirname -- "${BASH_SOURCE[0]}")/lib/fog-share-rig.sh"

# --- root, help, no installation -------------------------------------------------
newServer
if [[ $EUID -ne 0 ]]; then
    for n in list 'off media' 'on media' "add smb media $S/data/media --users ann --writable"; do
        out=$(bash "$script" $n 2>&1); rc=$?
        is "$rc" 1 "a user who is not root is refused: $n"
        has "$out" "Run this as root" "the message says root: $n"
    done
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
refused "Unknown option" add smb media "$media" --guest --write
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
for n in "" , a, ',a' 'a%u' $'a\nguest ok = yes' '&grp' 'DOM\' root 'a,root' ROOT @root @Root 'DOM\root' 'a,DOM\Root' toor TOOR 'DOM\toor' @admins0 '@DOM\admins0' 0 +staff '@+staff' '@' 'a#b' 'a"'; do
    refused "--users" add smb media "$media" --users "$n"
done
refused "already has a share" add smb mydata "$media" --guest

# --- names with a space --------------------------------------------------------------------
# The names that Samba reads in "valid users" of share $1, with "|" between
# them. As next_token_talloc() and str_list_make_v3() of Samba: a quote only
# turns the separators off and on, wherever it is, and goes.
sambaNames() {
    testparm -s --section-name="$1" --parameter-name='valid users' "$S/etc/samba/smb.conf" 2>/dev/null | awk '{
        n = split($0, c, ""); names = name = ""; quoted = 0
        for (i = 1; i <= n + 1; i++) {
            if (i <= n && c[i] == "\"") { quoted = !quoted; continue }
            if (i <= n && (quoted || c[i] !~ /[ \t,;]/)) { name = name c[i]; continue }
            if (name != "") names = names (names == "" ? "" : "|") name
            name = ""
        }
        print names }'
}
newServer
media="$S/data/media"
off="$S/etc/fog/shares-off/media.share"
# What --users gets, the value in smb.conf, and the names of it.
while IFS=';' read -r users value names; do
    run add smb media "$media" --users "$users" --writable --web
    is "$rc" 0 "add --users '$users'"
    [[ $rc -eq 0 ]] || { printf '%s\n' "$out"; continue; }
    before=$(state)
    is "$(grep '^ *valid users' "$S/etc/samba/fog-shares.conf")" "    valid users = $value" "the text for '$users'"
    is "$(sambaNames media)" "$names" "the names that Samba reads for '$users'"
    is "$(value media who.users)" "$names" "list --json has them, without quotes: '$users'"
    run list
    has "$out" "  users: $value  (web)" "list has the text of smb.conf: '$users'"
    rev=$(value media rev)
    run off media --if-rev "$rev"
    is "$rc $(value media state) $(value media who.users)" "0 off $names" "off keeps the names: '$users'"
    is "$(grep '^users=' "$off")" "users=$value" "the definition for '$users'"
    run on media --if-rev "$rev"
    is "$rc" 0 "on works with '$users'"
    is "$(state)" "$before" "every file is as it was before the off: '$users'"
    run remove media
    is "$rc $(value media state)" "0 none" "remove works with '$users'"
done <<'EOF'
@Lab Staff;"@Lab Staff";@Lab Staff
CORP\Domain Users;"CORP\Domain Users";CORP\Domain Users
@CORP\Domain Users;"@CORP\Domain Users";@CORP\Domain Users
bob root;"bob root";bob root
root bob;"root bob";root bob
a - b.c _d;"a - b.c _d";a - b.c _d
 Lab Staff ,ann;"Lab Staff", ann;Lab Staff|ann
ann,@Lab Staff,@staff, DOM\bob ,CORP\Domain Users;ann, "@Lab Staff", @staff, DOM\bob, "CORP\Domain Users";ann|@Lab Staff|@staff|DOM\bob|CORP\Domain Users
EOF
for n in 'Lab  Staff' '@ Lab' '@ Lab Staff' 'CORP\ Users' 'CORP \Users' 'CO RP\Users' '@CO RP\Domain Users' 'CORP\Domain\Users' \
    'Lab "Staff' '"Lab Staff"' '"Lab Staff' "Lab 'Staff" 'Lab %u' 'Lab @staff' 'Lab +staff' '&Lab Staff' '+Lab Staff' '-Lab Staff' 'Lab;Staff' \
    $'Lab\tStaff' $'Lab Staff\n' $'Lab \nStaff' 'root ' ' root' ' @root ' 'DOM\root ' 'Lab Staff,root' 'Lab Staff, toor ' \
    '@Lab Zero' '@CORP\Lab Zero' 'ann,@Lab Zero' 'Zero User' 'CORP\ZERO USER' 'Lab Staff,'; do
    refused "Error: --users" add smb media "$media" --users "$n"
done
for n in '@Lab Zero' 'Zero User' 'root '; do
    refused "--users cannot name root" add smb media "$media" --users "$n"
done
# A SID names an account by number, and S-1-22-1-0 is root. Samba reads the
# start of the item: dom_sid_parse() does not look at what is after the SID.
sid="--users cannot use a SID. Give the name of the user or the group"
for n in S-1-22-1-0 s-1-22-1-0 @S-1-22-2-0 @s-1-22-2-0 S-1-0x16-1-0 S-1-0X16-1-0x0 S-1-22-01-00 S-01-22-1-0 S-0001-026-1-0 \
    S-1-22-1-1000 S-1-5-32-544 @S-1-5-32-544 S-1-5-21-1-2-3-500 S-1-1-0 S-1-5 S-1-5x S-1-22-1-0.x S-1-22-1-0_ 'S-1-22-1-0 bob' \
    'S-1-22-1-0\bob' '@S-1-22-2-0\bob' 'CORP\S-1-22-1-0' '@CORP\s-1-22-2-0' 'ann,S-1-22-1-0' 'Lab Staff, @S-1-22-2-0 '; do
    refused "$sid" add smb media "$media" --users "$n"
    refused "$sid" add smb media "$media" --writable --users "$n"
done
# Samba does not read these as a SID.
for n in s-team S-1abc S-1 S-1-abc S-1-x5 S-x-1-5 s-2024-01-team @s-2024-01-team XS-1-22-1-0 'Lab S-1-22-1-0' 'CORP\s-team' 'S-team\ann'; do
    run add smb media "$media" --users "$n"
    is "$rc $(value media who.users)" "0 $n" "a name that only looks like a SID: $n"
    run remove media
done
# With another "winbind separator", these are root of this server.
for n in 'Unix User.root' 'unix user-root' '@UNIX GROUP_root' 'Unix Group.root' '@Unix Group.root' 'Unix User root' 'Unix User' '@unix group' 'ann,Unix User.root'; do
    refused "--users cannot use a name that starts with 'Unix User' or 'Unix Group'" add smb media "$media" --users "$n"
done
for n in 'Unix Users' '@Unix Groupies' 'My Unix User' 'Unix' '@Unix Admins'; do
    run add smb media "$media" --users "$n"
    is "$rc $(value media who.users)" "0 $n" "a name with other words: $n"
    run remove media
done
# The other ways to name an account by number or by another name.
for n in 'Unix User\root' 'unix user\root' '@Unix Group\root' 'Unix Group\root' 'Unix User\bob' '"Unix User\root"' 0 00 @0 'CORP\0' '\root' '@\root' \
    +root '&root' '+&root' '&+root' '@+root' '@&root' @@root %U %u %S '@%G' 'Lab %U' 'root@corp' '*' 'bob;root' 'corp/root' 'corp+root'; do
    refused "Error: --users" add smb media "$media" --users "$n"
done
# A share that has one, from before this check: it can go, and not come back.
for n in S-1-22-1-0 '@s-1-0x16-2-0' 'ann, S-1-22-1-0' '"S-1-22-1-0 bob"'; do
    run add smb media "$media" --users ann
    U="$n" awk '/^ *valid users/ { $0 = "    valid users = " ENVIRON["U"] } 1' "$S/etc/samba/fog-shares.conf" > "$work/half"
    cp "$work/half" "$S/etc/samba/fog-shares.conf"
    run list
    is "$rc" 0 "list works with the SID in: $n"
    has "$out" "users: $n" "list shows it: $n"
    run off media
    is "$rc $(value media state)" "0 off" "off works: $n"
    refused "$sid" on media
    is "$(value media state)" off "the share stays off: $n"
    run remove media
    is "$rc $(value media state)" "0 none" "remove works on the one that is off: $n"
    run add smb media "$media" --users ann
    cp "$work/half" "$S/etc/samba/fog-shares.conf"
    run remove media
    is "$rc $(value media state)" "0 none" "remove works on the active one: $n"
done
# Each user is asked one time, with the whole name.
mkdir "$work/idbin"
printf '#!/bin/bash\nprintf "%%s\\n" "${@:$#}" >> "$STUB/id"\nexit 1\n' > "$work/idbin/id"
chmod +x "$work/idbin/id"
PATH="$work/idbin:$PATH" run add smb media "$media" --users 'Bob Root,@Lab Staff,ann' --writable
is "$rc $(LC_ALL=C sort -u "$STUB/id" | tr '\n' '|')" "0 Bob Root|ann|bob root|" "the check of the folder keeps a name in one piece"
# "on" with a value that somebody changed by hand. Two names never become one,
# and one never becomes two.
run off media
cp -p "$off" "$work/def"
while IFS=';' read -r users want; do
    U="users=$users" awk '/^users=/ { $0 = ENVIRON["U"] } 1' "$work/def" > "$off"
    refused "$want" on media
done <<'EOF'
bob root;--users
"bob", root x;is damaged
"ann, bob";is damaged
"Lab Staff;is damaged
"Lab  Staff";is damaged
"Lab Staff", root;--users cannot name root
"@Lab Zero";--users cannot name root
"Lab Staff", bob root;--users
EOF
cp -p "$work/def" "$off"
run on media
is "$rc $(sambaNames media)" "0 Bob Root|@Lab Staff|ann" "the definition as it was works"
# The same in the file of Samba, of a share that is not active.
printf '%s\n' "$smbconf" > "$S/etc/samba/smb.conf"
for n in 'bob root' '"ann, bob"' '"ann, bob", "Lab Staff"' '"Lab Staff' '"ann" bob'; do
    U="$n" awk '/^ *valid users/ { $0 = "    valid users = " ENVIRON["U"] } 1' "$S/etc/samba/fog-shares.conf" > "$work/half"
    cp "$work/half" "$S/etc/samba/fog-shares.conf"
    refused "--users" on media
done
# "off" still ends a share that somebody changed to two names.
newServer
run add smb media "$media" --users 'ann, @staff'
sed -i 's/^ *valid users = .*/    valid users = bob root/' "$S/etc/samba/fog-shares.conf"
is "$(value media who.users)" "bob|root" "list --json has the two names that Samba reads"
run off media
is "$rc $(value media state) $(value media who.users)" "0 off bob|root" "off ends a share that somebody changed to two names"
while IFS=';' read -r users names; do
    run remove media
    run add smb media "$media" --users ann
    U="$users" awk '/^ *valid users/ { $0 = "    valid users = " ENVIRON["U"] } 1' "$S/etc/samba/fog-shares.conf" > "$work/half"
    cp "$work/half" "$S/etc/samba/fog-shares.conf"
    is "$(value media who.users)" "$names" "list --json, as Samba reads: $users"
    is "$(sambaNames media)" "$names" "and the same with the parser of the test: $users"
done <<'EOF'
"bob root";bob root
bob "root x" ann;bob|root x|ann
ann,bob;ann|bob
"ann, bob",  root;ann, bob|root
@"Lab Staff" bob;@Lab Staff|bob
EOF

# --- root stays out ----------------------------------------------------------------------------
# Samba reads "invalid users" before "valid users". Every account with the number
# 0 is in it, whatever name or group lets root in.
newServer
line() { grep '^ *invalid users' "$S/etc/samba/fog-shares.conf" | sed 's/.*users = //'; }
uses() { testparm -s --section-name="$1" --parameter-name="$2" "$S/etc/samba/smb.conf" 2>/dev/null; }
run add smb media "$media" --users 'ann,@Domain Admins' --writable
is "$rc $(line)" '0 S-1-22-1-0, root, toor, "zero user"' "each account with the number 0, and no other one of group 0"
is "$(uses media 'invalid users')" 'S-1-22-1-0 root toor "zero user"' "testparm shows it"
is "$(value media who.users)" "ann|@Domain Admins" "list --json, and so the page, has the named users only"
run list
[[ $out == *'users: ann, "@Domain Admins"'* && $out != *S-1-22* && $out != *toor* ]] && ok || bad "list has the named users only" "$out"
is "$(uses media 'valid users')" 'ann "@Domain Admins"' "the named users stay"
# A share from before this line.
sed -i '/invalid users/d' "$S/etc/samba/fog-shares.conf"
is "$(line)" "" "a share without the line"
run off media
run on media
is "$rc $(line)" '0 S-1-22-1-0, root, toor, "zero user"' "off and on give it the line"
# A guest is nobody in the share.
run add smb guests "$S/data/my files" --guest
is "$rc $(line | wc -l)" "0 1" "a guest share has no line"
# The value of a share replaces the one of [global], so the share has the two.
newServer
sed -i 's/^\[global\]$/&\n\tinvalid users = fred, @wheel "Bad Group" root %U/' "$S/etc/samba/smb.conf"
run add smb media "$media" --users ann
is "$rc $(line)" '0 S-1-22-1-0, root, toor, "zero user", fred, @wheel, "Bad Group", %U' "the names of [global] stay refused, each one time"
run add smb guests "$S/data/my files" --guest
is "$rc $(uses guests 'invalid users')" '0 fred @wheel "Bad Group" root %U' "a guest share keeps the ones of [global]"
# testparm does not show the line.
newServer
for text in "" "\tinvalid users =\n" "\tinvalid users = toor\n" "\tinvalid users = S-1-22-1-0 root toor zero user\n" "\tinvalid users = S-1-22-1-0, root, toor\n" \
    "\tinvalid users = S-1-22-1-0\n" "\tinvalid users = root toor \"zero user\"\n"; do
    printf "[media]\n\tpath = %s\n$text" "$media" > "$STUB/testparm-hides"
    refused "closed for root" add smb media "$media" --users ann
done
printf '[media]\n\tpath = %s\n\tinvalid users = S-1-22-1-0 root toor "zero user"\n' "$media" > "$STUB/testparm-hides"
run add smb media "$media" --users ann
is "$rc" 0 "it accepts the form of testparm"
# Samba would read these as something else. The SID is there for them.
newServer
printf '%s:x:0:0::/:/bin/sh\n' +zero @zero '&zero' 'a"b' 'a%u' 'a,b' 'a;b' S-1-1-0 > "$STUB/accounts"
run add smb media "$media" --users ann
is "$rc $(line)" '0 S-1-22-1-0, root, toor, "zero user"' "an unusual name with the number 0 is left out, and stops nothing"

# "on" for a share that is on.
global() { sed -i -e '/^\tinvalid users/d' -e "s/^\\[global\\]\$/&${1:+\\n\\tinvalid users = $1}/" "$S/etc/samba/smb.conf"; }
zero='S-1-22-1-0, root, toor, "zero user"'
copy="Note: [global] of $S/etc/samba/smb.conf has 'invalid users', and this share has a copy of them. After a change there, run 'on media'."
old="Note: The 'invalid users' of the share 'media' were old, so it was turned off first."
newServer
run add smb media "$media" --users 'ann,@Lab Staff' --writable --web
[[ $out != *"has a copy"* ]] && ok || bad "no note without a value in [global]" "$out"
good=$(state) rev=$(value media rev)
# From before the line, asked by the page and by the administrator.
for n in page admin; do
    sed -i '/invalid users/d' "$S/etc/samba/fog-shares.conf"
    rev=$(value media rev)
    : > "$STUB/log"
    if [[ $n == page ]]; then run on media --if-rev "$rev"; else run on media; fi
    is "$rc $(line) $(value media state)" "0 $zero on" "on gives an active share the line ($n)"
    has "$out" "$old" "it says so ($n)"
    has "$(cat "$STUB/log")" "close-share media" "the open connections end ($n)"
    if [[ $n == page ]]; then
        is "$(state)" "$good" "the rest of the share, and its rev, stay"
    else
        [[ $(value media rev) != "$rev" ]] && ok || bad "without --if-rev it gets a new rev"
    fi
done
sed -i '/invalid users/d' "$S/etc/samba/fog-shares.conf"
refused "has another rev now" on media --if-rev "$rev"
# No change: as before.
run on media
rev=$(value media rev) good=$(state)
run on media --if-rev "$rev"
is "$rc $out" "0 The share media is on already." "nothing is turned when the line is right"
is "$(state)" "$good" "and no file changes"
# [global] gets a name, gets another one, and loses them.
while IFS=';' read -r users want; do
    global "$users"
    run on media
    is "$rc $(line) $(value media state)" "0 $zero$want on" "on after a change in [global]: '$users'"
    has "$out" "$old" "it was turned off first: '$users'"
    is "$(grep -cF "$copy" <<< "$out")" "$([[ -n $users ]] && echo 1 || echo 0)" "one note when [global] has names: '$users'"
    run on media
    has "$out" "is on already" "the second time nothing is turned: '$users'"
    is "$(grep -cF "$copy" <<< "$out")" "$([[ -n $users ]] && echo 1 || echo 0)" "the note comes then too: '$users'"
done <<'EOF'
fred;, fred
fred, @wheel;, fred, @wheel
@wheel;, @wheel
;
EOF
global fred
run remove media
run add smb media "$media" --users ann
is "$(grep -cF "$copy" <<< "$out")" 1 "add has the note, one time"
run off media
[[ $out != *"has a copy"* ]] && ok || bad "off has no such note" "$out"
run on media
is "$(grep -cF "$copy" <<< "$out")" 1 "on has the note, one time"
run remove media
run add smb media "$media" --guest
[[ $out != *"has a copy"* ]] && ok || bad "a guest share has no copy" "$out"
run on media
is "$rc $out" "0 The share media is on already." "a guest share has no line to compare"
has "$(bash "$script" --help)" "After a change there, run 'on' for the share." "--help says it"
# A failure leaves the share off, never on with the old line.
for n in folder user write reload testparm; do
    newServer
    run add smb media "$media" --users ann
    sed -i '/invalid users/d' "$S/etc/samba/fog-shares.conf"
    want=off
    case "$n" in
        folder) touch "$media/image.wim"; run on media; rm "$media/image.wim" ;;
        user) sed -i 's/^ *valid users = .*/    valid users = S-1-22-1-0/' "$S/etc/samba/fog-shares.conf"; run on media ;;
        write) runWith 'eval "real_$(declare -f startShare)"; startShare() { echo 1 > "$STUB/mv-fails"; real_startShare "$@"; }' on media ;;
        reload) touch "$STUB/reload-fails"; run on media; want="still shared" ;;
        testparm) printf '[media]\n\tpath = %s\n' "$media" > "$STUB/testparm-hides"; run on media ;;
    esac
    is "$rc $(line)" "1 " "on fails: $n"
    says="was turned off before this error"
    [[ $n != reload ]] || says="can still be on with old 'invalid users'"
    has "$(grep '^Error: ' <<< "$out")" "The share 'media' $says." "the error says where the share is: $n"
    rm -f "$STUB/mv-fails"
    is "$(value media state)" "$want" "the share is not on: $n"
    [[ $(cat "$S/etc/samba/fog-shares.conf") != *"[media]"* ]] && ok || bad "Samba does not have the share: $n"
done
# A failure before the share is off: it stays on, and the error says with what.
newServer
run add smb media "$media" --users ann
sed -i '/invalid users/d' "$S/etc/samba/fog-shares.conf"
runWith 'writeOff() { return 1; }' on media
is "$rc $(value media state)" "1 on" "the definition cannot be written: the share is on"
has "$out" "The share 'media' can still be on with old 'invalid users'." "the error says so"
newServer
printf '%s\n' 'CORP\administrator:*:0:100::/:/bin/sh' 'second:x:00:0::/:/bin/sh' > "$STUB/accounts"
run add smb media "$media" --users ann
is "$rc $(line)" '0 S-1-22-1-0, root, toor, "zero user", CORP\administrator, second' "an account of a domain with the number 0"

newServer
many=$(printf 'Domain Users %s,' {1..400})
run add smb media "$media" --users "${many%,}"
run off media
run on media
is "$rc $(value media state)" "0 on" "400 names"
run remove media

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
# Its disk is dead: the installer wrote a comment for it, and its marker is gone.
pools="$S/etc/exports.d/fog-pools.exports"
mv "$S/pool" "$S/pool.disk" && mkdir "$S/pool"
cp "$pools" "$S/pools.old"
printf '# pools\n# Reserved: %s fsid=2\n# Reserved: %s/dev fsid=3\n' "$S/pool" "$S/pool" > "$pools"
refused "image store" add smb media "$S/pool" --guest
rmdir "$S/pool" && mv "$S/pool.disk" "$S/pool" && mv "$S/pools.old" "$pools"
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
    invalid users = S-1-22-1-0, root, toor, \"zero user\"
    valid users = ann, @staff, DOM\\bob
    hosts allow = 10.0.5.0/24, fd00:5::/64
    hosts deny = ALL
[global]" "the text of an SMB share"
    is "$(tail -n 1 "$S/etc/samba/smb.conf")" "include = $S/etc/samba/fog-shares.conf" "the include line is last"
    is "$(stat -c %a "$S/etc/samba/smb.conf")" 640 "smb.conf keeps its mode"
    cmp -s "$work/smb.before" "$S"/etc/samba/smb.conf.fog-share.* && ok || bad "there is a dated copy of smb.conf"
    has "$(cat "$STUB/log")" "systemctl reload smb" "Samba is reloaded"
    # A connection to an older share of this name can have more access.
    is "$(grep -E 'systemctl reload|close-share' "$STUB/log" | tail -n 1)" "smbcontrol smbd close-share media" "a new share ends the old connections to its name, after the reload"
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
    is "$out" "smb  media  $S/images/media  read-only  users: ann, @staff, DOM\\bob  networks: 10.0.5.0/24, fd00:5::/64
smb  Guests  $S/data/my files  read-only  guest" "list"

    : > "$STUB/log"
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
	read only = No" "[global]
	read only = No
[media]
	path = $media" "[other]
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
# Not a temporary file, so the next change does not remove what it needs.
run off none
is "$(find "$S/etc" -name '*.fog-share-old.??????' | wc -l) $(find "$S/etc" -name '*tmp.*' | wc -l)" "1 0" "the next change leaves the old file"
(eval "$line"); is "$(grep '^\[' "$S/etc/samba/fog-shares.conf")" "[one]
[global]" "the command that it names restores the file"
[[ $out != *"before any other"* ]] && ok || bad "a file that is safe has no warning"
# The old file cannot get the other name: the next command would delete it.
newServer
run add smb one "$media" --guest
touch "$STUB/reload-fails"; echo 2 > "$STUB/mv-fails"
runWith 'ln() { return 1; }; cp() { [[ $* != *.fog-share-old.* ]] && command cp "$@"; }' add smb two "$media" --guest
is "$rc" 1 "a rollback that fails, without a second name"
rm "$STUB/mv-fails" "$STUB/reload-fails"
line=$(grep -o 'mv -f .*' <<< "$out")
has "$line" ".fog-share-tmp." "the temporary file is kept"
has "$line" "# before any other fog-share command: the next one deletes this file" "it says to run the mv first"
(eval "$line"); is "$(grep '^\[' "$S/etc/samba/fog-shares.conf")" "[one]
[global]" "the command works with that text"

# A kill between the two moves of the first add: the shares are not active.
newServer
run add smb media "$media" --guest
cp "$S/etc/samba/fog-shares.conf" "$work/half"
run remove media
cp "$work/half" "$S/etc/samba/fog-shares.conf"
run list
is "$out" "smb  media  $media  read-only  guest  (not active: run off, then on)" "list marks an SMB share without the include line"
refused "are not active" add smb two "$media" --guest
cp "$S/etc/samba/fog-shares.conf" "$work/half"
run on media
is "$rc" 0 "on starts such a share"
has "$out" "was in the state 'not active', so it was turned off first" "it says so"
is "$(value media state)" on "it is on"
run remove media
printf '%s\n' "$smbconf" > "$S/etc/samba/smb.conf"
cp "$work/half" "$S/etc/samba/fog-shares.conf"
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
is "$out" "nfs  media  $S/images/media  read-only  networks: 10.0.5.0/24, fd00:5::/64
nfs  two  $S/data/two words  read-only  networks: 10.0.0.0/8" "list of NFS"
touch "$STUB/exportfs-fails"
refused "The old configuration is back" add nfs three "$S/data/media" --network 10.0.0.0/8
rm "$STUB/exportfs-fails"
run remove media
is "$(grep -c '^/' "$S/etc/exports.d/fog-shares.exports")" 1 "one NFS share is left"
run remove two
[[ $rc -eq 0 && ! -e $S/etc/exports.d/fog-shares.exports ]] && ok || bad "the last NFS share takes the file with it" "$out"
is "$(find "$S/etc" -name '*tmp.*')" "" "no temporary file is left"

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
is "$out" "nfs  media  $media  read-only  networks: 10.0.5.0/24  (not active: run off, then on)" "list marks an NFS share that is not exported"

shareVerdict
