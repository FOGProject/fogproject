#!/bin/bash
#
# bin/fog-share.sh: the SMB and NFS shares (#3808), and the writable ones (#3831).
#
#   tests/fog-share.test.sh
#
# The script opens files to the network, so this pins what it refuses, the
# exact text it writes for Samba and for exportfs, and that a failure at any
# step leaves the files as they were. The real script runs against a scratch
# tree. testparm, exportfs, systemctl and smbcontrol are stubs: the testparm
# stub follows include lines and prints the layout of the real one. As the real
# one, it leaves out an option of a share that has the default value, or the
# value in [global].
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
param="" section="" file=""
for a in "$@"; do
    case $a in --parameter-name=*) param=${a#*=} ;; --section-name=*) section=${a#*=} ;; -*) ;; *) file=$a ;; esac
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
if [[ -n $param && -z $section ]]; then echo Never; exit 0; fi
echo "Load smb config files from $file" >&2
if [[ -e $STUB/testparm-hides && $file == *.tmp.* ]]; then
    file="$STUB/testparm-hides"
elif [[ -e $STUB/testparm-fails ]]; then
    echo "Error loading services." >&2; exit 1
fi
expand "$file" | awk -v section="$section" -v param="$param" '
    BEGIN {
        std["read only"] = std["follow symlinks"] = "Yes"
        std["guest ok"] = std["guest only"] = std["wide links"] = std["printable"] = "No"
    }
    function inherited(k) { return (("[global]", k) in val) ? val["[global]", k] : std[k] }
    /^[ \t]*([#;]|$)/ { next }
    /^\[.*\]$/ { s = $0; if (!(s in count)) { order[++n] = s; count[s] = 0 } next }
    /=/ {
        k = v = $0
        sub(/^[ \t]+/, "", k); sub(/[ \t]*=.*/, "", k); sub(/^[^=]*=[ \t]*/, "", v); sub(/[ \t]+$/, "", v)
        if (tolower(v) == "yes") v = "Yes"
        if (tolower(v) == "no") v = "No"
        if (!((s, k) in val)) key[s, ++count[s]] = k
        val[s, k] = v; next
    }
    { bad = 1 }
    END {
        if (bad) exit 1
        if (section != "") {
            s = "[" section "]"
            if (!(s in count)) { print "Unknown section " section > "/dev/stderr"; exit 1 }
            print ((s, param) in val) ? val[s, param] : inherited(param)
            exit
        }
        print "# Global parameters"
        for (i = 1; i <= n; i++) {
            s = order[i]
            print s
            for (j = 1; j <= count[s]; j++) {
                k = key[s, j]
                if (s == "[global]" || val[s, k] != inherited(k)) print "\t" k " = " val[s, k]
            }
            print ""
        }
    }' || exit 1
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
[[ $2 != close-share || ! -e $STUB/close-fails ]] || exit 1
[[ $2 != reload-config || ! -e $STUB/reload-fails ]]
EOF
printf '#!/bin/bash\n[[ ! -e $STUB/samba-stopped ]]\n' > "$work/bin/pgrep"
printf '#!/bin/bash\nexit 0\n' > "$work/bin/smbd"
# As the flock of BusyBox: no -w, and the status 1 for an error too.
cat > "$work/bin/flock" <<'EOF'
#!/bin/bash
[[ -e $STUB/flock-fails ]] && { echo "flock: Bad file descriptor" >&2; exit 1; }
[[ $1 == -n ]] || { echo "flock: invalid option -- '${1#-}'" >&2; exit 1; }
echo "flock $*" >> "$STUB/log"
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
# The path in $STUB/foreign belongs to another account. $STUB/disks has a folder
# and the number of its file system on each line. The last line that fits counts.
# As the real one, it follows a link only with -L.
cat > "$work/bin/stat" <<'EOF'
#!/bin/bash
for last in "$@"; do :; done
if [[ -e $STUB/disks && " $* " == *" %d "* ]]; then
    [[ $1 != -L ]] || last=$(readlink -f "$last")
    awk -v p="$last/" 'index(p, $1 "/") == 1 { d = $2 } END { print d }' "$STUB/disks"
    exit 0
fi
[[ -e $STUB/foreign && $2 == '%u %a' && $last == "$(cat "$STUB/foreign")" ]] && { echo "4242 600"; exit 0; }
exec /usr/bin/stat "$@"
EOF
# Not the tools of the box that runs the test.
printf '#!/bin/bash\nexit 0\n' > "$work/bin/restorecon"
printf '#!/bin/bash\necho Enforcing\n' > "$work/bin/getenforce"
printf '#!/bin/bash\n[[ -e $STUB/$1 ]] && echo "$1 --> on" || echo "$1 --> off"\n' > "$work/bin/getsebool"
# Without root an account cannot become another one, so the rest of the command
# runs as the account of the test. The script gives it no environment, so the
# stub finds its folder by its own path. With "setpriv-fails" it is as the one of
# BusyBox: it does not know the options, and answers 1.
cat > "$work/bin/setpriv" <<'EOF'
#!/bin/bash
stub=${BASH_SOURCE[0]%/bin/*}/stub
printf '%s\n' "$*" >> "$stub/setpriv"
env > "$stub/setpriv.env"
[[ ! -e /proc/self/fd/9 ]] || echo open > "$stub/setpriv.lock"
read -r _ _ _ _ _ session _ < /proc/self/stat
# setsid became timeout, which started this.
[[ $session == "$PPID" ]] && echo own > "$stub/setpriv.session"
pwd > "$stub/setpriv.cwd"
[[ ! -e $stub/setpriv-fails ]] || { echo "setpriv: unrecognized option" >&2; exit 1; }
# The account stops the process and makes it ignore a request to end. Without a
# kill it goes on, after 20 seconds at the latest.
if [[ -e $stub/setpriv-stops ]]; then
    trap '' TERM
    (sleep 20; kill -CONT $$) &
    kill -STOP $$
    echo on > "$stub/setpriv.went-on"
fi
while [[ $1 == --* ]]; do shift; done
exec "$@"
EOF
# The limit of the script is 5 seconds. One is enough here.
cat > "$work/bin/timeout" <<'EOF'
#!/bin/bash
a=("$@")
for i in "${!a[@]}"; do [[ ${a[i]} != 5 ]] || { a[i]=1; break; }; done
exec /usr/bin/timeout "${a[@]}"
EOF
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
    export FOG_SHARE_OFF_DIR="$S/etc/fog/shares-off"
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
state() { (cd "$S/etc" && find . ! -type d -printf '%p %y %m %l\n' | sort && find . -type f -print0 | sort -z | xargs -0 tail -v -n +1 | tr '\0' '@'); }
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

# One value of share $1 in "list --json": $2 is a key, or who.users and so on. A
# list has "|" between its parts, and a share that is not there gives "none".
value() {
    out=$( . "$script"; requireRoot() { :; }; main list --json 2>/dev/null)
    php -r '
        $all = json_decode($argv[1], true);
        if (!is_array($all)) { echo "bad JSON"; exit; }
        $hit = array_values(array_filter($all, fn($s) => $s["name"] === $argv[2]));
        if (count($hit) !== 1) { echo $hit ? "more than one" : "none"; exit; }
        $v = $hit[0];
        foreach (explode(".", $argv[3]) as $k) { $v = $v[$k]; }
        echo is_array($v) ? implode("|", $v) : (is_string($v) ? $v : json_encode($v));' "$out" "$1" "$2"
}
# The number of dated copies of smb.conf.
copies() { find "$S/etc/samba" -name '*.fog-share.*' | wc -l; }
# A failed "off", $1 says why: the state is "still shared" until the end of the
# share is confirmed.
still() {
    is "$rc" 1 "$1: off is an error"
    is "$(value media state)" "still shared" "$1: the state is not off"
    run list
    has "$out" "(still shared: run off again)" "$1: list says so"
    refused "" add smb media "$media" --guest
}
# Run the script as "run" does, in a process of its own, after the shell text $1.
# For a kill at one point, which must not take the test with it.
runWith() {
    local text="$1"
    shift
    out=$(bash -c '. "$1"; requireRoot() { :; }; SYSTEM_FOLDERS=("${SYSTEM_FOLDERS[@]/#\/tmp/\/nonexistent}")
        eval "$2"; shift 2; main "$@" 2>&1' _ "$script" "$text" "$@" 2>/dev/null)
    rc=$?
}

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
(eval "$line"); is "$(grep '^\[' "$S/etc/samba/fog-shares.conf")" "[one]
[global]" "the command that it names restores the file"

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
is "$out" "nfs  media  $media  read-only  networks: 10.0.5.0/24  (not active: run off, then on)" "list marks an NFS share that is not exported"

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
    "evil\"\\name|$(printf '/a"b\\c\td\xef\xbf\xbde\x01f&' | od -An -v -tx1 | tr -d ' \n')|x\"y\\z|2" "every value is escaped"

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
is "$(cat "$S/etc/samba/fog-shares.conf")" "${readOnly/read only = yes/read only = no}" "one line differs from a read-only share"
for n in 'write list =' 'admin users =' 'follow symlinks = no' 'wide links = no' 'guest ok = no' 'guest only = no' \
    'force user =' 'force group =' 'valid users = ann, @staff' 'hosts deny = ALL'; do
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
for n in image.wim sub/image.wim d1p1.img sub/d1p2.img.000 d1.mbr .mntcheck sub/.mntcheck .fogsettings sub/.srvprivate.key; do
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

echo "fog-share: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
