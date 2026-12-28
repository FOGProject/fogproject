# shellcheck shell=bash
#
# The scratch server and the stubs of the tests of bin/fog-share.sh, which add
# SMB and NFS shares (#3808) and writable ones (#3831). Four tests use it, so
# that they can run at the same time:
#
#   tests/fog-share.test.sh           arguments, names, folders, SMB, NFS
#   tests/fog-share-off-on.test.sh    off and on, the mark, list --json
#   tests/fog-share-writable.test.sh  writable shares, and their notes
#   tests/fog-share-places.test.sh    where a folder is, two at once, the files
#                                     that a kill leaves, uninstall
#
# Each one sources this file, runs its cases and ends with shareVerdict.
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
# Not a test: tests/run-all.sh runs only tests/*.test.*.

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
script="$root/bin/fog-share.sh"
work=$(mktemp -d /tmp/fog-share.XXXXXX) || exit 1
work=$(readlink -f "$work") || exit 1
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
if [[ -e $STUB/testparm-hides && $file == *tmp.?????? ]]; then
    file="$STUB/testparm-hides"
elif [[ -e $STUB/testparm-fails ]]; then
    echo "Error loading services." >&2; exit 1
fi
expand "$file" | awk -v section="$section" -v param="$param" '
    BEGIN {
        std["read only"] = std["follow symlinks"] = "Yes"
        std["guest ok"] = std["guest only"] = std["wide links"] = std["printable"] = "No"
    }
    # A list, as lpcfg_print_parameter() writes it: a space between two names, and
    # quotes around a name with a space.
    function list(v,   i, c, name, quoted, all) {
        for (i = 1; i <= length(v) + 1; i++) {
            c = substr(v, i, 1)
            if (c == "\"") quoted = !quoted
            else if (i <= length(v) && (quoted || c !~ /[ \t,;]/)) name = name c
            else { if (name != "") all = all (all == "" ? "" : " ") (name ~ / / ? "\"" name "\"" : name); name = "" }
        }
        return all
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
            v = ((s, param) in val) ? val[s, param] : inherited(param)
            print (param ~ /valid users$/) ? list(v) : v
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
    "passwd ")
        printf '%s\n' 'root:x:0:0::/root:/bin/sh' 'ann:x:1000:0::/:/bin/sh' 'toor:x:0:0::/root:/bin/sh' 'zero user:x:0:7::/:/bin/sh'
        cat "$STUB/accounts" 2>/dev/null
        exit 0 ;;
    "passwd toor") echo "toor:x:0:0::/root:/bin/sh"; exit 0 ;;
    "group admins0") echo "admins0:x:0:"; exit 0 ;;
    "passwd zero user") echo "zero user:x:0:0::/root:/bin/sh"; exit 0 ;;
    "group Lab Zero") echo "Lab Zero:x:0:"; exit 0 ;;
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
# The end of each test: the counts, and the exit status.
shareVerdict() {
    echo "$(basename "$0" .test.sh): $pass passed, $fail failed"
    [[ $fail -eq 0 ]]
}

newServer
media="$S/data/media"
