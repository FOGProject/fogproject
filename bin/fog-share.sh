#!/bin/bash
#
#  FOG is a computer imaging solution.
#  Copyright (C) 2007  Chuck Syperski & Jian Zhang
#
#   This program is free software: you can redistribute it and/or modify
#   it under the terms of the GNU General Public License as published by
#   the Free Software Foundation, either version 3 of the License, or
#    any later version.
#
#   This program is distributed in the hope that it will be useful,
#   but WITHOUT ANY WARRANTY; without even the implied warranty of
#   MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
#   GNU General Public License for more details.
#
#   You should have received a copy of the GNU General Public License
#   along with this program.  If not, see <http://www.gnu.org/licenses/>.
#
# Adds, lists, turns off and on, and removes SMB and NFS shares of a folder on
# this server or storage node (#3808, #3817, ADR 0053). A share is read-only.
# Only an SMB share for named users can be writable, with --writable (#3831). The
# administrator runs it as root. The web server must never run it: it opens
# files to the network.
#
# It owns two files, one line and one folder:
#
#   /etc/samba/fog-shares.conf         the SMB shares
#   /etc/exports.d/fog-shares.exports  the NFS shares
#   /etc/samba/smb.conf                one marked "include" line, last
#   /etc/fog/shares-off/<name>.share   one file for each share that is off
#
# The installer does not touch these files, so an update keeps the shares.
# lib/common/uninstall.sh removes them. Both that file and the test source
# this script, so nothing runs at the top level except main, at the end. The
# installer copies the script to bin/fog-share in the program folder of FOG.

set -u
# A range such as [A-Z] in the checks below must mean ASCII.
export LC_ALL=C

SMB_CONF="${FOG_SHARE_SMB_CONF:-/etc/samba/smb.conf}"
SMB_SHARES="${FOG_SHARE_SMB_SHARES:-/etc/samba/fog-shares.conf}"
NFS_CONF="${FOG_SHARE_NFS_CONF:-/etc/exports}"
NFS_SHARES="${FOG_SHARE_NFS_SHARES:-/etc/exports.d/fog-shares.exports}"
OFF_DIR="${FOG_SHARE_OFF_DIR:-/etc/fog/shares-off}"
LOCK_FILE="${FOG_SHARE_LOCK:-/run/fog-share.lock}"
FOG_CONF="${FOG_SHARE_FOG_CONF:-/etc/fog/fog.conf}"
OS_RELEASE="${FOG_SHARE_OS_RELEASE:-/etc/os-release}"
NFS_ETAB="${FOG_SHARE_NFS_ETAB:-/var/lib/nfs/etab}"
MOUNTINFO="${FOG_SHARE_MOUNTINFO:-/proc/self/mountinfo}"
LOCK_WAIT="${FOG_SHARE_LOCK_WAIT:-30}"
SYSTEMD_DIR="${FOG_SHARE_SYSTEMD_DIR:-/run/systemd/system}"

HEADER="# Written by FOG's bin/fog-share.sh. Do not edit. Use that script to add or remove a share."
MARK="# Added by FOG's bin/fog-share.sh. Keep this line and the next line at the end of this file."
# The same mark, for a file whose last line had no line end. The removal then
# takes out the line end that the add put there.
MARK_NOEOL="$MARK The line before had no line end."
# The account that a guest and every NFS client becomes.
NOBODY=nobody

# In the name of each temporary file, before six random characters.
TMP_MARK=.fog-share-tmp.

# The fsid numbers of the NFS shares. They also tell an export of this script
# from another one when its line is gone.
FSID_FIRST=1000
FSID_LAST=1999

# Not shared, nor a folder in them or above them. /home and /var have rules of
# their own. SyncPathRules::DENIED in the web code is a similar list, for the
# folders of Storage Sync. The two are not the same.
SYSTEM_FOLDERS=(/etc /root /boot /bin /sbin /lib /lib32 /lib64 /libx32 /usr /proc /sys /dev /run /tmp)

TMP_FILES=()
STORE_ROOTS=()
DENIED=()
BACKUP_DIR=""
CANDIDATE=()
IN_STORE=0
NOT_BACK=""
SAMBA_STOPPED=0
SMB_COPY=""

# The share that a command works on. USERS is the value of "valid users", with
# quotes around a name that has a space. NETWORKS has spaces between the
# networks. REV is empty without the mark for the web page. STATE is one of: on,
# not active, off, still shared. ACCESS is read-only or writable.
SH_KIND="" SH_NAME="" SH_PATH="" SH_USERS="" SH_GUEST=0 SH_NETWORKS="" SH_WEB=0 SH_REV="" SH_FSID="" SH_STATE="" SH_ACCESS=read-only
# Between the fields of a share in the output of a function. Not a tab: read
# would make one of two tabs, and lose an empty field.
SEP=$'\x1f'
# Why readOff refused a file.
REASON=""
# 1 from the definition that "off" writes until the share has ended.
OFF_PENDING=0
# 1 while "on" makes a share active.
TURNING_ON=0
# What to do when the end of a share failed, for the end of a message.
AGAIN=""
# What an error must add, because "on" turns a share off first.
ON_STATE=""
# The value of "invalid users" in [global], when invalidUsers read it.
GLOBAL_INVALID=""

NAME_FORM='^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$'
# The characters that FOG accepts in the path of a storage pool. Samba reads %,
# " and a \ at the end of a line; exports reads #, " and \.
PATH_FORM='^/[A-Za-z0-9._ /-]*$'
REV_FORM='^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'

usage() {
    cat <<USAGE
Usage:
  $(basename "$0") add smb <name> <path> --users "a,@group" [--writable] [--network CIDR ...] [--web]
  $(basename "$0") add smb <name> <path> --guest [--network CIDR ...] [--web]
  $(basename "$0") add nfs <name> <path> --network CIDR [--network CIDR ...] [--web]
  $(basename "$0") list [--json]
  $(basename "$0") off <name> [--if-rev REV]
  $(basename "$0") on <name> [--if-rev REV]
  $(basename "$0") remove <name>
  $(basename "$0") --help

Shares a folder of this server read-only. An SMB share for named users can be
writable.

  --users    the Samba users and @groups that can open the share, with commas
             between them. A name can have spaces: --users "ann,@Lab Staff"
  --writable the users and @groups of --users can also write, change and delete
             files, with the rights that each account has in the folder. This
             script does not change those rights. Not for --guest or NFS. To
             change a share that exists, remove it, then add it again.
  --guest    everybody can open the share, without a password
  --network  only computers in this network can open the share, for example
             10.0.5.0/24. Repeat it for more networks. NFS has no sign-in, so
             an NFS share needs it.
  --web      mark the share: the web page of FOG may turn it off and on. To
             mark a share that exists, remove it, then add it with --web.
  --if-rev   only when the share still has this rev. 'list --json' shows the
             rev of a marked share. Every 'on' and 'off' without --if-rev
             gives the share a new one.

'off' ends a share and keeps its definition. 'on' checks the folder again and
shares it again. An NFS client must mount the share again after that. 'on'
refuses a folder with a file that has a name of FOG's own image files, such as
image.wim or d1p1.img. It names the file. If a user put it there, rename it.

A share with --users is closed for root: it has 'invalid users' with each account
that has the number 0. When [global] of smb.conf has 'invalid users', the share
has a copy of them. After a change there, run 'on' for the share. It then turns
the share off and on, which ends the open connections.

Limits:
  - A folder in the image store can be replaced with a link by the storage
    account of FOG, and the share then follows the link. The files there that
    the account 'nobody' (or the Samba user) can read are then shared. In a
    writable share, the Samba user can also change those that the account can.
  - A snapin folder that is set only in the web interface, for one storage
    node, is not known here. Do not share a folder that holds snapins.
  - --network does not limit NFS in the image store: FOG exports the image
    store read-only to every address.
  - A client mounts an NFS share outside the image store with vers=3.

The first SMB share adds an include line to smb.conf. A copy of the file before
that stays next to it, as smb.conf.fog-share.<date>. Delete the copy yourself.

Run it as root. It installs nothing, and it does not change the firewall,
SELinux or Samba accounts.
USAGE
}

die() { printf 'Error: %s\n' "$*${ON_STATE:+ $ON_STATE}" >&2; exit 1; }
note() { printf 'Note: %s\n' "$*"; }
# Do not delete the temporary file $1 at the end: somebody needs it.
keepFile() {
    local i
    for i in "${!TMP_FILES[@]}"; do
        [[ ${TMP_FILES[i]} != "$1" ]] || unset "TMP_FILES[i]"
    done
}
cleanup() {
    [[ ${#TMP_FILES[@]} -eq 0 ]] || rm -f -- "${TMP_FILES[@]}"
    # An "off" that did not take the share out of its file changed nothing, so
    # its definition goes.
    [[ $OFF_PENDING -eq 0 ]] || ! { smbNames; nfsNames; } | hasName "$SH_NAME" || rm -f -- "$(offFile "$SH_NAME")"
}
requireRoot() { [[ $EUID -eq 0 ]] || die "Run this as root."; }

# Make a temporary file next to $1 and put its name in $REPLY. The same folder,
# so the mv that installs it is one rename. The name does not end in .exports,
# so exportfs never reads it. Samba reads only the files that smb.conf names.
tempFor() {
    REPLY=$(mktemp "$1${TMP_MARK}XXXXXX") || die "Could not write in $(dirname "$1")."
    TMP_FILES+=("$REPLY")
}

# Remove the temporary files that a run left when a kill or a power loss ended
# it. Call it only with the lock, or it takes the files of a run that works now.
# No other program uses this name. A link and a folder stay. Names each file that
# it cannot remove, and returns 1 when there is one.
removeLeftovers() {
    local file conf st=0 random='^[A-Za-z0-9]{6}$'
    local -a files=("$SMB_SHARES$TMP_MARK"* "$NFS_SHARES$TMP_MARK"*)
    # Empty when Samba has no folder.
    conf=$(readlink -f "$SMB_CONF")
    [[ -z $conf ]] || files+=("$conf$TMP_MARK"*)
    # Not in a folder that checkOffDir refuses.
    if [[ -d $OFF_DIR && ! -L $OFF_DIR ]] && isRootOnly "$OFF_DIR"; then files+=("$OFF_DIR"/*".share$TMP_MARK"*); fi
    for file in "${files[@]}"; do
        # The definition of a share whose name ends with the mark has six characters
        # after it too, ".share", and one of them is a dot.
        [[ ${file##*"$TMP_MARK"} =~ $random && -f $file && ! -L $file ]] || continue
        rm -f -- "$file" 2>/dev/null || { printf 'Could not remove %s\n' "$file" >&2; st=1; }
    done
    return $st
}

# Move $1 to $2, with the SELinux label of the new place.
installFile() {
    mv -f -- "$1" "$2" || return 1
    if command -v restorecon >/dev/null 2>&1; then
        restorecon -F "$2" >/dev/null 2>&1
    fi
    return 0
}

# Put the old file $1 back at $2. An empty $1 says that there was no file. On a
# failure the old file is kept, and NOT_BACK gets the command that restores it.
restoreFile() {
    local keep hint=""
    if [[ -z $1 ]]; then
        rm -f -- "$2" && return 0
        NOT_BACK+="$(printf '\n  rm -f %q' "$2")"
    else
        installFile "$1" "$2" && return 0
        # Under another name: removeLeftovers would delete the temporary one.
        keep="${1%"$TMP_MARK"*}.fog-share-old.${1##*.}"
        if ! ln -- "$1" "$keep" 2>/dev/null && ! cp -p -- "$1" "$keep"; then
            rm -f -- "$keep"
            keep="$1"
            keepFile "$1"
            hint="   # before any other fog-share command: the next one deletes this file"
        fi
        NOT_BACK+="$(printf '\n  mv -f %q %q' "$keep" "$2")$hint"
    fi
    return 1
}
# End after a rollback, with the truth about it. $1 is what failed.
dieAfterRollback() {
    [[ -z $NOT_BACK ]] || die "$1 The old configuration is NOT back. Restore it with:$NOT_BACK"
    die "$1 The old configuration is back."
}

# One change at a time. The kernel drops the lock when the script ends.
takeLock() {
    command -v flock >/dev/null 2>&1 || die "The command flock is missing. Install util-linux."
    # Root only: a user who can open the file can hold the lock for ever.
    local mask
    mask=$(umask)
    umask 077
    exec 9>"$LOCK_FILE" || die "Could not open $LOCK_FILE."
    umask "$mask"
    chmod 600 "$LOCK_FILE" || die "Could not set the mode of $LOCK_FILE."
    # The flock of BusyBox has no -w. It answers 1 for a held lock and for an
    # error, and only an error prints something.
    local text rc until=$((SECONDS + LOCK_WAIT))
    while :; do
        text=$(flock -n 9 2>&1) && return 0
        rc=$?
        [[ $rc -eq 1 && -z $text ]] || die "The command flock does not work here (status $rc): $text"
        [[ $SECONDS -lt $until ]] || die "Another fog-share.sh is running. Try again when it is done."
        sleep 1
    done
}

# The command that installs $1 (smb or nfs) on this distribution.
packageCommand() {
    local ids
    ids=$( . "$OS_RELEASE" >/dev/null 2>&1; printf ' %s %s ' "${ID:-}" "${ID_LIKE:-}")
    case "$ids" in
        *" debian "*|*" ubuntu "*) [[ $1 == smb ]] && echo "apt-get install samba" || echo "apt-get install nfs-kernel-server" ;;
        *" alpine "*) [[ $1 == smb ]] && echo "apk add samba" || echo "apk add nfs-utils" ;;
        *" arch "*) [[ $1 == smb ]] && echo "pacman -S samba" || echo "pacman -S nfs-utils" ;;
        *) [[ $1 == smb ]] && echo "dnf install samba" || echo "dnf install nfs-utils" ;;
    esac
}

requireServer() {
    if [[ $1 == smb ]]; then
        command -v smbd >/dev/null 2>&1 && command -v testparm >/dev/null 2>&1 ||
            die "Samba is not installed. Install it first: $(packageCommand smb)"
        [[ -f $SMB_CONF ]] || die "Samba has no $SMB_CONF. Create that file first."
    else
        command -v exportfs >/dev/null 2>&1 ||
            die "The NFS server is not installed. Install it first: $(packageCommand nfs)"
    fi
}

# --- the checks of the input ------------------------------------------------

# A share name goes into a section header of Samba and into a comment line of
# the exports file. $ is refused, so print$ and ipc$ are too.
checkName() {
    [[ $1 =~ $NAME_FORM ]] ||
        die "The name can hold only letters, digits, '.', '_' and '-', 64 at most, and starts with a letter or a digit."
    case "${1,,}" in
        global|homes|printers) die "Samba uses the name '$1' itself. Choose another name." ;;
    esac
}

# Whether --users item $1 is root under some name. root reads every file,
# whatever its mode. Samba ignores the letter case of a user name, and a
# DOMAIN\ prefix can name the accounts of this server.
isRootName() {
    local base="${1#@}" db=passwd n
    [[ $1 != @* ]] || db=group
    base="${base##*\\}"
    [[ ${base,,} != root ]] || return 0
    for n in "${1#@}" "$base" "${base,,}" "${base^^}"; do
        [[ $(getent "$db" "$n" 2>/dev/null | cut -d: -f3) != 0 ]] || return 0
    done
    return 1
}

# Whether Samba can read --users item $1 as a SID, such as S-1-22-1-0, which is
# root. A number in it has many forms: 0x16, 022. Samba reads the start of the
# item only, so S-1-22-1-0.x and S-1-22-1-0\bob are root too. The first number
# is 255 at most, so s-2024-01 is a name. After an @ or a DOMAIN\ Samba looks up
# a name, but winbind can ask a domain controller, so that is refused as well.
isSid() { [[ $1 =~ ^@?([^\\]*\\)?[Ss]-0*[0-9]{1,3}-[0-9] ]]; }

# Whether --users item $1 starts with the words "Unix User" or "Unix Group". These
# are the domains that Samba gives the accounts of this server. With another
# "winbind separator" than \, "Unix User.root" is root.
isUnixDomain() { [[ ${1,,} =~ ^@?unix\ (user|group)([^a-z0-9]|$) ]]; }

# --users: names and @groups with commas between them. A Windows domain is
# DOMAIN\name. The name can have single spaces in it, as "Domain Users" has.
# The result, in $REPLY, is the value for "valid users". A space separates two
# names there, so an item with a space is in quotes, the @ too: Samba takes the
# quotes off first, then looks at the @. testparm prints the same form.
parseUsers() {
    local list="$1" item out="" re='^@?([A-Za-z0-9._-]+\\)?[A-Za-z0-9_][A-Za-z0-9._-]*( [A-Za-z0-9._-]+)*$'
    while :; do
        item="${list%%,*}"
        item="${item#"${item%%[! ]*}"}"
        item="${item%"${item##*[! ]}"}"
        [[ $item =~ $re ]] || die "--users needs user names or @groups with commas between them. This one cannot be used: $(printf '%q' "$item")"
        ! isSid "$item" || die "--users cannot use a SID. Give the name of the user or the group: $item"
        ! isUnixDomain "$item" || die "--users cannot use a name that starts with 'Unix User' or 'Unix Group': $item"
        ! isRootName "$item" || die "--users cannot name root, or an account or group with the number 0: $item"
        [[ $item != *" "* ]] || item="\"$item\""
        out+="${out:+, }$item"
        [[ $list == *,* ]] || break
        list="${list#*,}"
    done
    REPLY="$out"
}
# Print the names in $1, a value of "valid users" or "invalid users", one on each
# line, as Samba reads them (str_list_make_v3 and next_token_talloc): a quote only
# turns the separators off and on, wherever it is, and goes. So bob root is two
# names and "bob root" is one, also when somebody wrote them by hand.
listNames() {
    printf '%s\n' "$1" | awk '{
        name = ""; quoted = 0; n = length($0)
        for (i = 1; i <= n + 1; i++) {
            c = substr($0, i, 1)
            if (c == "\"") quoted = !quoted
            else if (i <= n && (quoted || c !~ /[ \t\r,;]/)) name = name c
            else { if (name != "") print name; name = "" }
        }
    }'
}
# Put the names in $1, a value of "valid users", in USER_ITEMS.
userItems() { mapfile -t USER_ITEMS < <(listNames "$1"); }
# Put $1, the stored value of "valid users", in $REPLY as --users takes it. The
# file can be edited by hand: a space outside quotes separates two names for
# Samba, and a comma inside them does not. Without the quotes each of the two
# would name another account, so this refuses them.
usersOption() {
    local rest="$1" quoted='"[^",]*"' wrong='"|[^, ] +[^, ]'
    while [[ $rest =~ $quoted ]]; do rest="${rest/"${BASH_REMATCH[0]}"/x}"; done
    [[ ! $rest =~ $wrong ]] || die "--users needs user names or @groups with commas between them. This share has a value that cannot be used: $1"
    REPLY="${1//\"/}"
}

# The eight groups of IPv6 address $1, as numbers, in $REPLY. This is a copy of
# what lib/common/functions.sh can do. That file is 25,000 lines for the
# installer and is not on every server that has this script, so this script
# stands alone, as fog-plugin-uploads.sh does.
parseIp6() {
    local side='([0-9A-Fa-f]{1,4}(:[0-9A-Fa-f]{1,4})*)?' left right="" g
    local -a l=() r=()
    left="$1"
    if [[ $1 == *::* ]]; then
        left="${1%%::*}" right="${1#*::}"
    fi
    [[ $left =~ ^$side$ && $right =~ ^$side$ ]] || return 1
    IFS=: read -ra l <<< "$left"
    IFS=: read -ra r <<< "$right"
    if [[ $1 == *::* ]]; then
        [[ $((${#l[@]} + ${#r[@]})) -le 7 ]] || return 1
        while [[ $((${#l[@]} + ${#r[@]})) -lt 8 ]]; do l+=(0); done
    fi
    l+=("${r[@]+"${r[@]}"}")
    [[ ${#l[@]} -eq 8 ]] || return 1
    REPLY=""
    for g in "${l[@]}"; do REPLY+="$((16#$g)) "; done
}

# Whether the IPv6 network of the groups $1 and the prefix $2 has an address in
# ::ffff:0:0/96. That is the IPv4 addresses, written as IPv6.
coversIp4() {
    local -a g mapped=(0 0 0 0 0 65535)
    local i left="$2" mask
    read -ra g <<< "$1"
    for i in 0 1 2 3 4 5; do
        [[ $left -gt 0 ]] || return 0
        mask=$(( left >= 16 ? 65535 : 65535 & (65535 << (16 - left)) ))
        [[ $((g[i] & mask)) -eq $((mapped[i] & mask)) ]] || return 1
        ((left -= 16))
    done
    return 0
}

# A network in CIDR form. A very wide one is refused: 0.0.0.0/1 and
# 128.0.0.0/1 together are every address, the same as 0.0.0.0/0.
checkNetwork() {
    local net="$1" o='(0|[1-9][0-9]{0,2})' i bits
    if [[ $net =~ ^$o\.$o\.$o\.$o/$o$ ]]; then
        for i in 1 2 3 4; do
            [[ ${BASH_REMATCH[i]} -le 255 ]] || die "This is not a network: $net"
        done
        bits=${BASH_REMATCH[5]}
        [[ $bits -le 32 ]] || die "This is not a network: $net"
        [[ $bits -ge 8 ]] || die "The network $net is too wide. Use /8 to /32."
        return 0
    fi
    if [[ $net =~ ^([0-9A-Fa-f:]+)/$o$ && $net == *:* ]]; then
        bits="${BASH_REMATCH[2]}"
        [[ $bits -le 128 ]] && parseIp6 "${BASH_REMATCH[1]}" || die "This is not a network: $net"
        [[ $bits -ge 7 ]] || die "The network $net is too wide. Use /7 to /128."
        ! coversIp4 "$REPLY" "$bits" || die "The network $net has IPv4 addresses in it. Write them as an IPv4 network, such as 10.0.5.0/24."
        return 0
    fi
    die "--network needs a network such as 10.0.5.0/24. This one cannot be used: $(printf '%q' "$net")"
}

# --- the checks of the folder ------------------------------------------------

# Where the paths on stdin really are, from the mountinfo file $1. A bind mount
# gives a folder a second path, and no link shows it. The device and the path
# inside its file system are the same for the two.
#
# A network file system has no such device: two exports of one NAS can share a
# number, and the path in them is always "/". Its place is the source of the
# mount, such as nas:/vol/images, and the path below it.
#
# Prints "path <device>:<path in the file system>", or "path net:<source>/<path>", for each path, in order, and
# "inner ..." for each mount that is below the first path. The paths must be
# resolved. Prints nothing when the file has no mount at /. See proc(5).
truePlaces() {
    awk '
        function under(p, m) { return m == "/" || p == m || index(p, m "/") == 1 }
        # The mount that holds p: from the mount at / down, the nearest child
        # each time. So a mount that a later one hides is not taken.
        function holder(p,   cur, best, i, id) {
            cur = top
            for (;;) {
                best = ""
                for (i = 1; i <= n; i++) {
                    id = ids[i]
                    if (parent[id] == cur && id != cur && under(p, point[id]) &&
                        (best == "" || length(point[id]) <= length(point[best]))) best = id
                }
                if (best == "") return cur
                cur = best
            }
        }
        function place(p,   id, rest) {
            id = holder(p)
            rest = (point[id] == "/") ? p : substr(p, length(point[id]) + 1)
            if (rest == "/") rest = ""
            rest = (root[id] == "/" ? "" : root[id]) rest
            return at(id, rest)
        }
        # A source has its own ":", as in nas:/vol, so a path follows it at once.
        function at(id, path) {
            if (path == "") path = "/"
            if (!(id in net)) return dev[id] ":" path
            return dev[id] (path == "/" && dev[id] !~ /:$/ ? "" : path)
        }
        kind == "mounts" {
            for (i = 7; i <= NF && $i != "-"; i++);
            type = $(i + 1); source = $(i + 2)
            if (type ~ /^(nfs|nfs4|cifs|smb3|smbfs|ceph|afs|glusterfs)$/ || source ~ /^\/\// || source ~ /^[^\/]+:\//) {
                gsub(/\\040/, " ", source); sub(/\/+$/, "", source)
                $3 = "net:" source
                net[$1] = 1
            }
            ids[++n] = $1; parent[$1] = $2; dev[$1] = $3; root[$1] = $4; point[$1] = $5
            # The file writes a space as \040.
            gsub(/\\040/, " ", root[$1]); gsub(/\\040/, " ", point[$1]); next }
        top == "" {
            for (i = 1; i <= n; i++) if (point[ids[i]] == "/" && !(parent[ids[i]] in point)) top = ids[i]
            for (i = 1; i <= n; i++) if (top == "" && point[ids[i]] == "/" && parent[ids[i]] == ids[i]) top = ids[i]
            if (top == "") exit
        }
        {
            if (first == "") first = $0
            print "path " place($0)
        }
        END {
            if (top == "" || first == "") exit
            for (i = 1; i <= n; i++) {
                id = ids[i]
                if (point[id] != first && under(point[id], first) && root[id] ~ /^\// && holder(point[id]) == id)
                    print "inner " at(id, root[id])
            }
        }' kind=mounts "$1" kind=paths -
}

# Put the places of the resolved paths in PLACES, each as its name and as its
# true place, and the mounts below the first path in INNER.
readPlaces() {
    local kind place p
    PLACES=() INNER=()
    for p in "$@"; do PLACES+=("name:$p"); done
    while read -r kind place; do
        if [[ $kind == path ]]; then PLACES+=("$place"); else INNER+=("$place"); fi
    done < <(printf '%s\n' "$@" | truePlaces "$MOUNTINFO" 2>/dev/null)
    [[ ${#PLACES[@]} -eq $(($# * 2)) ]] ||
        die "Could not read the mounts of this server from $MOUNTINFO, so it is not known what the folder holds."
}
# PLACES of the folder $1, links resolved. Returns 1 when it does not exist.
placesOf() { [[ -e $1 ]] && readPlaces "$(readlink -f "$1")"; }

# Whether place $1 is $2 or lies below it.
isWithin() { [[ $1 == "$2" || $1 == "${2%/}/"* ]]; }
# Whether the folder to share is, holds or is inside one of PLACES.
overlaps() {
    local c r
    for c in "${CANDIDATE[@]}"; do
        for r in "${PLACES[@]}"; do
            if isWithin "$c" "$r" || isWithin "$r" "$c"; then return 0; fi
        done
    done
    return 1
}
# Whether the folder to share is, or holds, one of PLACES.
holds() {
    local c r
    for c in "${CANDIDATE[@]}"; do
        for r in "${PLACES[@]}"; do ! isWithin "$r" "$c" || return 0; done
    done
    return 1
}

# Read the locations from FOG's settings. The file holds passwords, so a
# subshell sources it and hands back paths only: "deny", "store" or "backup",
# a tab, and a path. No message prints one of these values.
readFogPaths() {
    local prog kind path roots
    prog="${fogprogramdir:-}"
    if [[ -z $prog && -r $FOG_CONF ]]; then
        prog=$( . "$FOG_CONF" >/dev/null 2>&1; printf '%s' "${fogprogramdir:-}")
    fi
    prog="${prog:-/opt/fog}"
    [[ -r $prog/.fogsettings ]] ||
        die "There is no FOG installation here: .fogsettings is missing. Without it the folders of FOG are not known."
    # The default snapin folder by name too: it can be a disk of its own.
    DENIED=("$prog" "$prog/snapins") STORE_ROOTS=() BACKUP_DIR=/home
    roots=$(
        set +u
        # The exit in a broken file must not look like an empty answer.
        . "$prog/.fogsettings" >/dev/null 2>&1 </dev/null
        # The names on the right are from before 1.6 (GH-1120).
        printf 'store\t%s\n' "${STORAGE_image_share_path:-${storageLocation:-/images}}"
        printf 'backup\t%s\n' "${DB_backup_path:-${backupPath:-/home}}"
        printf 'deny\t%s\n' "${storageLocationCapture}" "${WEB_docroot:-$docroot}" \
            "${WEB_docroot:-$docroot}/${WEB_root:-$webroot}" "${snapindir}" "${tftpdirdst}" \
            "${FOG_git_path}" "${PKI_root_dir}" "${PKI_custom_dir}" "${PKI_client_cert_dir:-$sslpath}"
        for v in ${!PKI_@}; do
            [[ $v == *_key && ${!v} == /* ]] || continue
            printf 'deny\t%s\n' "$(dirname "${!v}")" "$(dirname "$(readlink -f "${!v}")")"
        done
        [[ -n ${SVC_user:-$username} ]] &&
            printf 'deny\t%s\n' "$(getent passwd "${SVC_user:-$username}" | cut -d: -f6)"
        printf 'end\t/\n'
    )
    [[ $roots == *$'end\t/' ]] || die "Could not read the settings of FOG."
    while IFS=$'\t' read -r kind path; do
        # An empty setting gives "" or "/": no location to compare with.
        [[ $path == /*[!/]* ]] || continue
        case "$kind" in
            store) STORE_ROOTS+=("$path") ;;
            deny) DENIED+=("$path") ;;
            backup) DENIED+=("${path%/}/fogDBbackups"); BACKUP_DIR="$path" ;;
        esac
    done <<< "$roots"
    # The additional image pools, from the file that the installer writes. A
    # pool that was skipped, for example with a dead disk, is a comment there.
    local pools="${NFS_SHARES%/*}/fog-pools.exports"
    while IFS= read -r path; do
        STORE_ROOTS+=("$path")
    done < <(cat "$pools" "$pools.inactive" 2>/dev/null |
        awk '{ sub(/^# Reserved: /, "") } /^\// { p = $1; gsub(/\\040/, " ", p); if (p !~ /\/dev$/) print p }')
}

# The files of a captured image, as FOS writes them.
CAPTURE_FILES=(-name 'd[0-9]*.mbr' -o -name 'd[0-9]*partitions' -o -name 'd[0-9]*.img*'
    -o -name 'd[0-9]*p[0-9]*.lvm' -o -name 'd[0-9]*.size' -o -name 'sys.img.*' -o -name 'rec*.img.*'
    -o -name 'image.wim')
# Files that mark a private folder of FOG. .mntcheck is in the root of every
# image store and capture folder, and .fog-store-id with its copy in the root of
# a store.
PRIVATE_FILES=(-name '.mntcheck' -o -name '.fog-store-id' -o -name '.fog-store-id.copy' -o -name '.srvprivate*' -o -name '.fogCA.key' -o -name '.fogsettings*')

# Resolve $1 and refuse a folder that FOG or the system keeps for itself. The
# resolved path is in $REPLY, and IN_STORE says if it is below an image store.
checkFolder() {
    local raw="$1" path a c d r top first hit stored
    local -a homes varPlaces
    local private='dev dev-https postdownloadscripts postinitscripts fos-scripts'
    local refuse="The folder has a character that a share cannot use. Use only letters, digits, spaces, '.', '_' and '-'."
    [[ $raw == /* ]] || die "Give the full path of the folder. It starts with /."
    [[ $raw =~ $PATH_FORM ]] || die "$refuse"
    # The x keeps a line end that is part of a name. Without it, bash drops it.
    path=$(readlink -f "$raw" && printf x) || die "There is no folder $raw."
    path="${path%$'\nx'}"
    [[ $path =~ $PATH_FORM ]] || die "$refuse"
    [[ -d $path ]] || die "$path is not a folder."
    # Samba drops a space at the end of a value.
    [[ "$path/" != *" /"* && $path != *"/ "* ]] || die "A folder name in the path starts or ends with a space. A share cannot use it."
    [[ $path != *"/."* ]] || die "$path is a hidden folder, or is inside one. It can hold keys or files that FOG works with."

    # The two rules on names look at the true place too. On openSUSE the place of
    # / itself is in .snapshots, so the part that / has is left out.
    readPlaces /
    top="${PLACES[1]}"
    readPlaces "$path"
    a="${PLACES[1]}"
    ! isWithin "$a" "$top" || a="/${a#"${top%/}/"}"
    [[ $a != *"/."* ]] || die "$path is a mount of a hidden folder. It can hold keys or files that FOG works with."
    CANDIDATE=("${PLACES[@]}" "${INNER[@]+"${INNER[@]}"}")
    for d in "${SYSTEM_FOLDERS[@]}"; do
        ! placesOf "$d" || ! overlaps ||
            die "$path is a system folder, or it holds one. It cannot be shared."
    done
    # /home itself, and the whole home folder of one account: it holds keys.
    if [[ -d /home ]]; then
        homes=("$(readlink -f /home)")
        for d in "${homes[0]}"/*; do
            [[ ! -d $d || $d == *$'\n'* ]] || homes+=("$d")
        done
        readPlaces "${homes[@]}"
        ! holds || die "$path is a home folder, or it holds one. Share a folder inside it."
    fi

    readFogPaths
    for d in "${DENIED[@]}" /var/www /srv/http /tftpboot /var/tftpboot /var/lib/tftpboot /srv/tftp; do
        ! placesOf "$d" || ! overlaps ||
            die "$path is a folder that FOG keeps for itself, or it holds one (program, keys, web, TFTP, snapins, captures or backups)."
    done
    if [[ "${CANDIDATE[*]}" == *"/fog_web_"* ]] || { placesOf "$BACKUP_DIR" && holds; }; then
        die "$path holds the backups of FOG."
    fi

    # A folder above $path with .mntcheck is an image store that the settings
    # do not name, such as a pool whose export the administrator writes.
    a="${path%/*}"
    while [[ -n $a ]]; do
        [[ -e $a/.mntcheck ]] && STORE_ROOTS+=("$a")
        a="${a%/*}"
    done
    for d in "${STORE_ROOTS[@]}"; do
        ! placesOf "$d" || ! holds ||
            die "$path is an image store of FOG, or it holds one. Share a folder inside it."
        # Each of these can be a mount of its own.
        for a in $private; do
            ! placesOf "$d/$a" || ! overlaps ||
                die "$path belongs to the '$a' folder that FOG works with in the image store."
        done
    done
    varPlaces=()
    ! placesOf /var || varPlaces=("${PLACES[@]}")
    IN_STORE=0
    for c in "${CANDIDATE[@]}"; do
        stored=0
        for d in "${STORE_ROOTS[@]}"; do
            placesOf "$d" || continue
            for r in "${PLACES[@]}"; do
                isWithin "$c" "$r" || continue
                stored=1 IN_STORE=1
                # The first folder below the store, whatever its letter case.
                first="${c#"${r%/}/"}"
                first="${first%%/*}"
                [[ " $private " != *" ${first,,} "* ]] ||
                    die "$path belongs to the '$first' folder that FOG works with in the image store."
            done
        done
        # /var holds databases, mail, logs and the state of services. Only an
        # image store that is there makes a folder in it a data folder.
        for r in "${varPlaces[@]+"${varPlaces[@]}"}"; do
            if isWithin "$r" "$c" || { [[ $stored -eq 0 ]] && isWithin "$c" "$r"; }; then
                die "$path is in /var, where services keep their own files. It cannot be shared."
            fi
        done
    done

    # The folder can be part of a captured image, or hold one at any depth.
    a="$path"
    while [[ -n $a && ! -e $a/.mntcheck ]]; do
        hit=$(find "$a/" -maxdepth 1 -type f \( "${CAPTURE_FILES[@]}" \) -print 2>/dev/null | head -n 1)
        [[ -z $hit ]] || die "$path is, or is inside, the folder of a captured image. This file is in it: $(printf '%q' "$hit")"
        a="${a%/*}"
    done
    if ! hit=$(find "$path/" \( "${CAPTURE_FILES[@]}" -o "${PRIVATE_FILES[@]}" \) -print 2>/dev/null); then
        die "Could not read all of $path, so it is not known if it holds an image or a key. Try again."
    fi
    [[ -z $hit ]] || die "$path holds a captured image or a private file of FOG: $(printf '%q' "${hit%%$'\n'*}")"
    REPLY="$path"
}

# After checkFolder: whether folder $1, or a disk that is mounted in it, is on the
# file system of an image store. The subvolumes of one btrfs disk have one device
# in PLACES and a number each in stat. Two exports of one NAS have a name each in
# PLACES, and one number in stat when they are one file system there. A network
# mount in the folder is not looked at.
isOnStoreDisk() {
    local d c number
    number=$(stat -c %d "$1")
    for d in "${STORE_ROOTS[@]}"; do
        placesOf "$d" || continue
        # The setting can name a link.
        [[ $(stat -L -c %d "$d") != "$number" ]] || return 0
        for c in "${CANDIDATE[@]}"; do
            # Only a place with a device: not name:/path or net:source.
            if [[ $c == [0-9]* && ${c%%:/*} == "${PLACES[1]%%:/*}" ]]; then return 0; fi
        done
    done
    return 1
}

# --- the two files of FOG ----------------------------------------------------

# A file that this script did not write is never changed or removed.
isOwnFile() { [[ -f $1 && ! -L $1 && $(head -n 1 "$1") == "$HEADER" ]]; }
checkOwnFile() {
    [[ -e $1 || -L $1 ]] || return 0
    isOwnFile "$1" || die "$1 is not a file that this script wrote. Move it away first."
}

smbNames() { [[ ! -f $SMB_SHARES ]] || sed -n 's/^\[\(.*\)\]$/\1/p' "$SMB_SHARES" | grep -vx global; }
nfsNames() { [[ ! -f $NFS_SHARES ]] || awk '$1 == "#" && $2 == "share:" { print $3 }' "$NFS_SHARES"; }

# Whether a line of stdin is the name $1. Samba ignores the letter case and
# the spaces of a section name.
hasName() {
    awk -v want="${1,,}" '{ gsub(/[ \t]/, ""); if (tolower($0) == want) found = 1 } END { exit !found }'
}

# Print $SMB_SHARES without the share $1.
smbWithout() {
    awk -v want="[${1,,}]" '/^\[/ { skip = (tolower($0) == want) } !skip' "$SMB_SHARES"
}
nfsWithout() {
    awk -v want="${1,,}" 'skip { skip = 0; next } $1 == "#" && $2 == "share:" && tolower($3) == want { skip = 1; next } 1' "$NFS_SHARES"
}

# One line for each share in the two files: the fields of SH_*, $SEP between them.
# A $SEP in a file that somebody edited goes, or it would move the fields.
# The mark and the rev are a comment beside the share: "# web: <rev>" in its
# section of Samba, or "web:<rev>" after its name in the exports file. So one
# rename of the file changes the share and its rev together.
activeShares() {
    local state="not active"
    if [[ -f $SMB_CONF ]] && hasAnyInclude "$SMB_CONF"; then state=on; fi
    [[ ! -f $SMB_SHARES ]] || awk -v S="$SEP" -v state="$state" '
        { gsub(/\037/, "") }
        function show() {
            if (name != "" && name != "global")
                print "smb" S name S path S users S guest S nets S web S rev S "" S state S access
        }
        /^\[/ { show(); name = substr($0, 2, length($0) - 2); path = users = nets = rev = ""; guest = web = 0; access = "read-only"; next }
        /^ *# web:/ { web = 1; rev = $3 }
        { v = $0; sub(/^[^=]*= ?/, "", v) }
        /^ *path =/ { path = v }
        /^ *read only = no/ { access = "writable" }
        /^ *guest ok = yes/ { guest = 1 }
        /^ *valid users = ./ { users = v }
        /^ *hosts allow =/ { nets = v; gsub(/,/, "", nets) }
        END { show() }' "$SMB_SHARES"
    [[ ! -f $NFS_SHARES ]] || awk -v S="$SEP" '
        { gsub(/\037/, "") }
        kind == "table" { id = $1; sub(/^[^ ]+ [^ ]+ /, ""); now[id, $0] = 1; next }
        $1 == "#" && $2 == "share:" { name = $3; web = ($4 ~ /^web:/) ? 1 : 0; rev = web ? substr($4, 5) : ""; next }
        /^\// {
            path = $1; gsub(/\\040/, " ", path); nets = ""
            for (i = 2; i <= NF; i++) { n = $i; sub(/\(.*/, "", n); nets = nets (nets == "" ? "" : " ") n }
            match($0, /fsid=[0-9]+/); id = substr($0, RSTART + 5, RLENGTH - 5)
            print "nfs" S name S path S "" S 0 S nets S web S rev S id S ((id, path) in now ? "on" : "not active") S "read-only"
        }' kind=table <(nfsTable) kind=shares "$NFS_SHARES"
}
# Put line $1 of activeShares, offShares or allShares in SH_*.
readShare() {
    IFS="$SEP" read -r SH_KIND SH_NAME SH_PATH SH_USERS SH_GUEST SH_NETWORKS SH_WEB SH_REV SH_FSID SH_STATE SH_ACCESS <<< "$1"
}
# Put the share $1 of the two files in SH_*. Returns 1 when they do not have it.
readActive() {
    local line
    line=$(activeShares | awk -v S="$SEP" -v want="${1,,}" '{ split($0, f, S) } tolower(f[2]) == want && !n++')
    [[ -n $line ]] && readShare "$line"
}

# --- the shares that are off ----------------------------------------------------

# Each has a definition: a file that only root can read, with the fields of SH_*
# in this order and "end" after them. The file is never run as shell. "ended=0"
# says that the end of the share is not confirmed, so it can still be shared.
# "access" is last: a definition from before #3831 ends without it.
OFF_KEYS=(kind name path users guest networks web rev fsid ended access)

offFile() { printf '%s/%s.share' "$OFF_DIR" "${1,,}"; }
offFiles() {
    local file
    [[ -d $OFF_DIR && ! -L $OFF_DIR ]] || return 0
    for file in "$OFF_DIR"/*.share; do [[ ! -e $file && ! -L $file ]] || printf '%s\n' "$file"; done
}
# Whether there is a file for share $1, a damaged one too.
hasOffFile() { local file; file=$(offFile "$1"); [[ -e $file || -L $file ]]; }
# Whether the account of this script, root, owns $1 and no other account can write to it.
isRootOnly() {
    local owner mode
    read -r owner mode < <(stat -c '%u %a' "$1" 2>/dev/null)
    [[ $owner == "$EUID" ]] && (( (8#$mode & 8#022) == 0 ))
}
checkOffDir() {
    [[ -e $OFF_DIR || -L $OFF_DIR ]] || return 0
    [[ -d $OFF_DIR && ! -L $OFF_DIR ]] && isRootOnly "$OFF_DIR" ||
        die "$OFF_DIR must be a folder of root that no other account can change, and not a link. Correct that first."
}
# Whether SH_* can be a share of this script. This finds a damaged definition.
# "on" runs every check of "add" as well.
isShare() {
    local one='("[A-Za-z0-9@\\._-]+( [A-Za-z0-9._-]+)+"|[A-Za-z0-9@\\._ -]*)' networks='^[0-9A-Fa-f:./ ]*$'
    local users="^$one(, ?$one)*\$"
    [[ $SH_NAME =~ $NAME_FORM && $SH_PATH =~ $PATH_FORM && $SH_USERS =~ $users && $SH_NETWORKS =~ $networks ]] || return 1
    case "$SH_WEB" in
        0) [[ -z $SH_REV ]] || return 1 ;;
        1) [[ $SH_REV =~ $REV_FORM ]] || return 1 ;;
        *) return 1 ;;
    esac
    # Only an SMB share for named users can be writable.
    case "$SH_KIND $SH_GUEST $SH_ACCESS" in
        "smb 0 read-only"|"smb 0 writable") [[ -n $SH_USERS && -z $SH_FSID ]] ;;
        "smb 1 read-only") [[ -z $SH_USERS && -z $SH_FSID ]] ;;
        "nfs 0 read-only") [[ -z $SH_USERS && -n $SH_NETWORKS && $SH_FSID =~ ^[0-9]{1,9}$ ]] ;;
        *) return 1 ;;
    esac
}
# Put the definition in file $1 in SH_*. Returns 1, with REASON, for a file that
# must not be used.
readOff() {
    local file="$1" i
    local -a line=()
    REASON="$file is not a file that only root can change, so it is not used. Look at it, then delete it by hand."
    [[ -f $file && ! -L $file ]] && isRootOnly "$file" || return 1
    REASON="$file is damaged, so it is not used. Look at it, then delete it by hand."
    mapfile -t line < "$file"
    i=$((${#OFF_KEYS[@]} + 1))
    # From before #3831, when every share was read-only.
    if [[ ${#line[@]} -eq $i && ${line[i - 1]} == end ]]; then line[i - 1]=access=read-only line[i]=end; fi
    [[ ${#line[@]} -eq $((i + 1)) && ${line[0]} == "$HEADER" && ${line[i]} == end ]] || return 1
    for i in "${!OFF_KEYS[@]}"; do
        [[ ${line[i + 1]} == "${OFF_KEYS[i]}="* ]] || return 1
        line[i + 1]="${line[i + 1]#*=}"
    done
    SH_KIND="${line[1]}" SH_NAME="${line[2]}" SH_PATH="${line[3]}" SH_USERS="${line[4]}" SH_GUEST="${line[5]}"
    SH_NETWORKS="${line[6]}" SH_WEB="${line[7]}" SH_REV="${line[8]}" SH_FSID="${line[9]}" SH_ACCESS="${line[11]}"
    isShare && [[ $(offFile "$SH_NAME") == "$file" ]] || return 1
    case "${line[10]}" in
        0) SH_STATE="still shared" ;;
        1) SH_STATE=off ;;
        *) return 1 ;;
    esac
    if [[ $SH_KIND == nfs && -n $(nfsClients "$SH_PATH" "$SH_FSID") ]]; then SH_STATE="still shared"; fi
}
# Write SH_* as a definition. $1 is the value of "ended". The old file stays
# until the new one is complete. Returns 1 when it cannot be written.
writeOff() {
    local file text new
    isShare && mkdir -p -m 700 "$OFF_DIR" || return 1
    checkOffDir
    file=$(offFile "$SH_NAME")
    # mv would put the new file in a folder, or in the folder that a link names.
    [[ ! -L $file && ( ! -e $file || -f $file ) ]] || return 1
    text=$(printf '%s\n' "$HEADER" "kind=$SH_KIND" "name=$SH_NAME" "path=$SH_PATH" "users=$SH_USERS" "guest=$SH_GUEST" \
        "networks=$SH_NETWORKS" "web=$SH_WEB" "rev=$SH_REV" "fsid=$SH_FSID" "ended=$1" "access=$SH_ACCESS" end)
    # mktemp makes the file with mode 600.
    new=$(mktemp "$file${TMP_MARK}XXXXXX") || return 1
    TMP_FILES+=("$new")
    printf '%s\n' "$text" > "$new" && [[ $(cat "$new") == "$text" ]] && installFile "$new" "$file"
}
# "on" calls this just before the share can be active, with its new fsid for NFS.
# From here the definition does not say "off", whatever happens. "add" has none.
beforeStart() {
    [[ $TURNING_ON -eq 1 ]] || return 0
    SH_FSID="${1:-}"
    writeOff 0 && return 0
    [[ -z $SMB_COPY ]] || rm -f -- "$SMB_COPY"
    die "Could not write $(offFile "$SH_NAME"). Nothing was changed."
}
# After a failed "on" and a rollback that is confirmed: the share is off again.
# If this cannot be written, the state stays "still shared".
afterRollback() {
    [[ $TURNING_ON -eq 0 ]] || writeOff 1
}

# One line for each definition, as activeShares prints it. For a file that must
# not be used, "bad", the name and the reason.
offShares() {
    local file name
    while IFS= read -r file; do
        if readOff "$file"; then
            printf '%s\n' "$SH_KIND$SEP$SH_NAME$SEP$SH_PATH$SEP$SH_USERS$SEP$SH_GUEST$SEP$SH_NETWORKS$SEP$SH_WEB$SEP$SH_REV$SEP$SH_FSID$SEP$SH_STATE$SEP$SH_ACCESS"
        elif [[ -e $file || -L $file ]]; then
            name="${file##*/}"
            printf '%s\n' "bad$SEP${name%.share}$SEP$REASON"
        fi
    done < <(offFiles)
}
# Every share one time. A name in the two files counts before its definition.
# The definitions are read before and after the two files, so a share that
# another run turns off or on now is not missed.
allShares() {
    local before
    before=$(offShares)
    { activeShares; offShares; printf '%s\n' "$before"; } |
        awk -v S="$SEP" 'NF { split($0, f, S); if (!seen[tolower(f[2])]++) print }'
}

# --- Samba --------------------------------------------------------------------

includeLine() { printf 'include = %s' "$SMB_SHARES"; }
# Whether file $1 holds the include line that this script wrote, mark included.
hasOurInclude() {
    awk -v m="$MARK" -v n="$MARK_NOEOL" -v i="$(includeLine)" '
        prev && $0 == i { found = 1 } { prev = ($0 == m || $0 == n) } END { exit !found }' "$1"
}
# Whether file $1 includes our file at all, also by a line of the administrator.
hasAnyInclude() {
    awk -v f="$SMB_SHARES" '
        tolower($0) ~ /^[ \t]*include[ \t]*=/ { sub(/^[^=]*=[ \t]*/, ""); sub(/[ \t\r]*$/, ""); if ($0 == f) found = 1 }
        END { exit !found }' "$1"
}
# Whether file $1 has bytes and no line end after its last line.
lacksEol() { [[ -s $1 && -n $(tail -c 1 "$1") ]]; }

# Print file $1 with the marked line at the end.
smbConfWith() {
    cat "$1" || return 1
    if lacksEol "$1"; then
        printf '\n%s\n' "$MARK_NOEOL"
    else
        printf '%s\n' "$MARK"
    fi
    printf '%s\n' "$(includeLine)"
}
# Print file $1 without the marked line. Every other byte stays.
smbConfWithout() {
    local eol=1
    lacksEol "$1" && eol=0
    awk -v m="$MARK" -v n="$MARK_NOEOL" -v i="$(includeLine)" -v eol="$eol" '
        { line[NR] = $0 }
        END {
            for (k = 1; k <= NR; k++) {
                if ((line[k] == m || line[k] == n) && line[k + 1] == i) {
                    if (line[k] == n && k + 1 == NR) eol = 0
                    k++
                    continue
                }
                printf "%s%s", (out++ ? "\n" : ""), line[k]
            }
            if (out && eol) printf "\n"
        }' "$1"
}

# Whether an smbd runs, whatever starts it.
sambaRuns() { pgrep -x smbd >/dev/null 2>&1 || smbcontrol smbd ping >/dev/null 2>&1; }
# Send message $@ to Samba. On a domain controller smbd is a part of another
# service, and then only "all" can reach it.
tellSamba() { smbcontrol smbd "$@" >/dev/null 2>&1 || smbcontrol all "$@" >/dev/null 2>&1; }
# Reload Samba if it runs. The unit is smbd on Debian and Ubuntu, smb on
# RHEL, Fedora and Arch, samba on Alpine (OpenRC). For any other unit, such as
# samba-ad-dc, smbcontrol asks smbd itself.
reloadSamba() {
    local unit reloaded=0
    SAMBA_STOPPED=0
    for unit in smbd smb samba; do
        if [[ -d $SYSTEMD_DIR ]]; then
            systemctl is-active --quiet "$unit" 2>/dev/null || continue
            systemctl reload "$unit" && reloaded=1 && break
        elif command -v rc-service >/dev/null 2>&1; then
            rc-service "$unit" status >/dev/null 2>&1 || continue
            rc-service "$unit" reload && reloaded=1 && break
        fi
    done
    # The reload of a unit reaches only the first smbd. Each connected client
    # has an smbd of its own, which keeps the old shares for up to 3 minutes.
    # This message reaches them all.
    if [[ $reloaded -eq 1 ]] || sambaRuns; then
        tellSamba reload-config
        return
    fi
    SAMBA_STOPPED=1
    return 0
}
# End the open connections to share $1. A reload does not do that. The smbd of
# a client keeps a share that is open when it reloads, so it reloads again after
# the close. Returns 1 when a client can keep its connection.
closeShare() {
    [[ $SAMBA_STOPPED -eq 0 ]] || return 0
    tellSamba close-share "$1" && tellSamba reload-config && return 0
    note "A client that is connected to $1 now can keep its connection. To end it, restart Samba."
    return 1
}

# The value that Samba uses for option $3 of share $2 in file $1, in lower case.
# The plain output of testparm leaves out each option of a share that has the
# default value, or the value in [global]. So its silence says nothing.
smbValue() {
    local value
    value=$(testparm -s --section-name="$2" --parameter-name="$3" "$1" 2>/dev/null </dev/null)
    printf '%s' "${value,,}"
}

# Put the new text of $SMB_SHARES, file $1, in place: check, move, reload. An
# empty $1 removes the file. To add a share, $2 is its name, which testparm
# must show, $3 its path, $4 its access, $5 its users and $6 its invalid users.
# The last two are empty for a guest share. A failed add puts the old files back.
# A removal (no $2) never does: that would share the folder again.
#
# smb.conf is the file that makes the shares active. An add moves it last and a
# removal moves it first, so a kill between the two leaves "not shared".
applySmb() {
    local new="$1" name="${2:-}" path="${3:-}" access="${4:-}" users="${5:-}" invalid="${6:-}" readOnly=yes conf check oldShares="" oldConf="" newConf="" dump errors last had copy n=0 ok=1
    # /etc/samba/smb.conf can be a link. Replace the file, not the link.
    conf=$(readlink -f "$SMB_CONF")
    tempFor "$conf"; newConf="$REPLY"
    cp -p "$conf" "$newConf" || die "Could not copy $SMB_CONF. Nothing was changed."
    if [[ -z $new ]]; then
        smbConfWithout "$conf" > "$newConf" || die "Could not write in $(dirname "$conf"). Nothing was changed."
    elif [[ -n $name ]] && ! hasAnyInclude "$conf"; then
        last=$(tail -n 1 "$conf")
        last="${last%"${last##*[![:space:]]}"}"
        [[ $last != *\\ ]] || die "Line $(awk 'END { print NR }' "$conf") of $SMB_CONF, the last one, ends with \\, so the next line belongs to it. Correct that first. Nothing was changed."
        smbConfWith "$conf" > "$newConf" || die "Could not write in $(dirname "$conf"). Nothing was changed."
    fi
    cmp -s "$conf" "$newConf" && newConf=""

    # The check reads copies: the include line there names the new file.
    tempFor "$conf"; check="$REPLY"
    tempFor "$SMB_SHARES"; errors="$REPLY"
    awk -v f="$SMB_SHARES" -v t="$new" '
        tolower($0) ~ /^[ \t]*include[ \t]*=/ {
            v = $0; sub(/^[^=]*=[ \t]*/, "", v); sub(/[ \t\r]*$/, "", v)
            if (v == f) { if (t != "") print "include = " t; next }
        } 1' "${newConf:-$conf}" > "$check" || die "Could not write the copy for testparm. Nothing was changed."
    if ! dump=$(testparm -s "$check" 2>"$errors" </dev/null); then
        cat "$errors" >&2
        if [[ -n $name ]] || testparm -s "$conf" >/dev/null 2>&1 </dev/null; then
            die "testparm refused the new configuration of Samba. Nothing was changed."
        fi
        printf 'WARNING: testparm finds an error in %s. It is not from the share, which is removed now.\n' "$SMB_CONF" >&2
        printf 'Samba may keep or drop the shares until it reads a correct file. Correct it, then restart Samba.\n' >&2
    fi
    if [[ -n $name ]]; then
        [[ $access != writable ]] || readOnly=no
        awk -v want="[$name]" -v path="path = $path" '
            /^\[/ { here = ($0 == want) }
            { gsub(/^[ \t]+|[ \t]+$/, "") }
            here && $0 == path { found = 1 }
            END { exit !found }' <<< "$dump" && [[ $(smbValue "$check" "$name" "read only") == "$readOnly" ]] ||
            die "testparm does not show the new share as a $access share of $path. Nothing was changed."
        [[ -z $users || $(smbValue "$check" "$name" "guest ok") == no ]] ||
            die "testparm does not show that the new share is closed for guests. Nothing was changed."
        [[ -z $users ]] || hasInvalidUsers "$check" "$name" "$invalid" ||
            die "testparm does not show that the new share is closed for root. Nothing was changed."
    fi

    if [[ -f $SMB_SHARES ]]; then
        tempFor "$SMB_SHARES"; oldShares="$REPLY"
        cp -p "$SMB_SHARES" "$oldShares" || die "Could not copy $SMB_SHARES. Nothing was changed."
    fi
    if [[ -n $newConf ]]; then
        tempFor "$conf"; oldConf="$REPLY"
        cp -p "$conf" "$oldConf" || die "Could not copy $SMB_CONF. Nothing was changed."
        if [[ -n $name ]]; then
            # Two changes in one second: a rollback removes its copy, and that
            # must not be the one of the change before it.
            copy="$conf.fog-share.$(date +%Y%m%d.%H%M%S)"
            SMB_COPY="$copy"
            while [[ -e $SMB_COPY ]]; do SMB_COPY="$copy.$((++n))"; done
            cp -p "$conf" "$SMB_COPY" || die "Could not copy $SMB_CONF. Nothing was changed."
        fi
    fi

    # No signal between here and the end of the swap: half of it is the state
    # that the rollback exists to prevent.
    trap '' HUP INT TERM
    if [[ -z $name ]]; then
        had=$(smbNames)
        if [[ -n $newConf ]]; then
            installFile "$newConf" "$conf" || die "Could not change $SMB_CONF.${had:+ The folder is still shared.}"
        fi
        if [[ -n $new ]]; then
            chmod 644 "$new" && installFile "$new" "$SMB_SHARES" || die "Could not change $SMB_SHARES.${had:+ The folder is still shared.}"
        else
            rm -f -- "$SMB_SHARES" || note "Could not remove $SMB_SHARES. Samba does not read it now."
        fi
        # A file that had no share in it, because all are off, shared nothing.
        reloadSamba || [[ -z $had ]] ||
            die "The share is out of the files, but Samba did not reload. The folder can still be shared until you restart Samba.$AGAIN"
        trap 'exit 1' HUP INT TERM
        return 0
    fi
    beforeStart
    chmod 644 "$new" && installFile "$new" "$SMB_SHARES" || ok=0
    if [[ $ok -eq 1 && -n $newConf ]]; then
        installFile "$newConf" "$conf" || ok=0
    fi
    [[ $ok -eq 1 ]] && { reloadSamba || ok=0; }
    if [[ $ok -eq 0 ]]; then
        # smb.conf first: without its include line nothing is shared.
        if [[ -n $oldConf ]] && restoreFile "$oldConf" "$conf"; then
            rm -f -- "$SMB_COPY"
        fi
        restoreFile "$oldShares" "$SMB_SHARES"
        if reloadSamba; then
            # A client can have connected before the rollback.
            if closeShare "$name" && [[ -z $NOT_BACK ]]; then afterRollback; fi
        elif [[ -z $NOT_BACK ]]; then
            die "The change of Samba failed. The old files are back, but Samba does not reload with them."
        fi
        dieAfterRollback "The change of Samba failed."
    fi
    # Samba did not have this name before. A connection to it is from an older
    # share, whose end was cut off, and it still has the access of that share.
    closeShare "$name"
    trap 'exit 1' HUP INT TERM
}

# Put the value of "invalid users" for a share with named users in $REPLY: each
# account with the number 0. The checks of --users cannot see every way in which
# Samba can find root behind a name or in a group. Samba reads this list before
# "valid users", and a user in the two gets no access: user_ok_token() in its
# source3/smbd/share_access.c.
#
# A value in a share replaces the one of [global], so the names of [global] are
# here as well.
invalidUsers() {
    local item out="" form='^([A-Za-z0-9._-]+\\)?[A-Za-z0-9_.][A-Za-z0-9_. $-]*$'
    local -a names=()
    GLOBAL_INVALID=$(testparm -s --section-name=global --parameter-name='invalid users' "$SMB_CONF" 2>/dev/null </dev/null) ||
        die "testparm does not show 'invalid users' of [global] in $SMB_CONF. Nothing was changed."
    while IFS= read -r item; do
        # Samba reads another name, such as +x or a%u, as something else. It is left
        # out: the SID below is that account too.
        [[ ! $item =~ $form ]] || isSid "$item" || names+=("$item")
    done < <(echo root; getent passwd | awk -F: '$3 ~ /^0+$/ { print $1 }')
    # The SID: create_local_token() of Samba gives it to every login with the
    # number 0, whatever its name.
    while IFS= read -r item; do
        [[ $item != *[$' \t,;']* ]] || item="\"$item\""
        out+="${out:+, }$item"
    done < <({ printf '%s\n' S-1-22-1-0 "${names[@]}"; listNames "$GLOBAL_INVALID"; } | awk '!seen[$0]++')
    REPLY="$out"
}
# Whether Samba uses the value $3 for "invalid users" of share $2 in file $1.
hasInvalidUsers() {
    [[ $(listNames "$(smbValue "$1" "$2" "invalid users")") == "$(listNames "${3,,}")" ]]
}
# Say that a share has a copy of the names in [global].
globalNote() {
    [[ -z $GLOBAL_INVALID ]] ||
        note "[global] of $SMB_CONF has 'invalid users', and this share has a copy of them. After a change there, run 'on $SH_NAME'."
}

# Every value that an administrator can set as a default in [global] and that
# would open the share is written out, so [global] cannot change it. $7 is the
# value of invalidUsers. A guest share has none: each client is nobody there.
renderSmb() {
    local name="$1" path="$2" users="$3" networks="$4" rev="$5" access="$6" invalid="$7" readOnly=yes
    [[ $access != writable ]] || readOnly=no
    printf '[%s]\n' "$name"
    [[ -z $rev ]] || printf '    # web: %s\n' "$rev"
    printf '    path = %s\n' "$path"
    printf '    read only = %s\n    write list =\n    admin users =\n    printable = no\n' "$readOnly"
    printf '    follow symlinks = no\n    wide links = no\n'
    # New files and folders get the read and write rights of the folder. Without
    # it, a member of a @group cannot change what another member made.
    [[ $access != writable ]] || printf '    inherit permissions = yes\n'
    if [[ -n $users ]]; then
        printf '    guest ok = no\n    guest only = no\n    force user =\n    force group =\n    invalid users = %s\n    valid users = %s\n' "$invalid" "$users"
    else
        # "guest account" is a global setting, so an administrator can have
        # given it rights. force user makes this share use nobody.
        printf '    guest ok = yes\n    guest only = yes\n    force user = %s\n    force group =\n    valid users =\n' "$NOBODY"
    fi
    if [[ -n $networks ]]; then
        # Without the deny line, a "hosts deny" in [global] would let every
        # address in that neither list names.
        printf '    hosts allow = %s\n    hosts deny = ALL\n' "${networks// /, }"
    fi
}

addSmb() {
    local name="$1" path="$2" users="$3" networks="$4" rev="$5" access="$6" new dump invalid=""
    checkOwnFile "$SMB_SHARES"
    # A new include line would share the old entries again as well.
    if [[ -n $(smbNames) ]] && ! hasAnyInclude "$SMB_CONF"; then
        die "$SMB_CONF does not include $SMB_SHARES, so the shares in it are not active. See 'list', and turn them off or remove them first."
    fi
    dump=$(testparm -s "$SMB_CONF" 2>/dev/null </dev/null) ||
        die "testparm finds an error in $SMB_CONF. Correct that first. Nothing was changed."
    if sed -n 's/^\[\(.*\)\]$/\1/p' <<< "$dump" | hasName "$name"; then
        die "Samba already has a share with the name '$name'."
    fi
    if [[ -n $users ]]; then invalidUsers; invalid="$REPLY"; fi
    tempFor "$SMB_SHARES"; new="$REPLY"
    {
        printf '%s\n' "$HEADER"
        [[ ! -f $SMB_SHARES ]] || sed -e 1d -e '/^\[global\]$/d' "$SMB_SHARES"
        renderSmb "$name" "$path" "$users" "$networks" "$rev" "$access" "$invalid"
        # A line that somebody adds to smb.conf after the include line would
        # belong to the last share here. This makes it a global line.
        printf '[global]\n'
    } > "$new" || die "Could not write $new. Nothing was changed."
    applySmb "$new" "$name" "$path" "$access" "$users" "$invalid"
}
# Put the users of $1, the value of "valid users", that cannot write in folder $2
# in $REPLY. The kernel answers for each account, so an ACL counts. Without setpriv
# or for a name with no account here there is no answer, and the name is left
# out. A @group is too: its members can have other rights as well.
usersWithoutWrite() {
    local item account uid gid out=""
    local -a USER_ITEMS
    userItems "$1"
    for item in "${USER_ITEMS[@]}"; do
        [[ $item != @* ]] || continue
        # Samba ignores the letter case of a user name.
        account="$item"
        id -u -- "$account" >/dev/null 2>&1 || account="${item,,}"
        uid=$(id -u -- "$account" 2>/dev/null) && gid=$(id -g -- "$account" 2>/dev/null) || continue
        # The account owns this process while it runs, so it can look into it and
        # stop it. The process gets no environment, terminal, folder or lock of
        # root, and 5 seconds. With the timeout of BusyBox, an account that
        # traces the process can make that longer. It answers with its exit
        # status, because the account could keep a pipe open. Not sh: the one of
        # BusyBox reads the mode, and does not ask the kernel.
        (cd / && env -i PATH="$PATH" setsid timeout -s KILL 5 setpriv --reuid="$uid" --regid="$gid" --init-groups \
            bash -c '[[ -w $1 && -x $1 ]] || exit 42' bash "$2") >/dev/null 2>&1 </dev/null 9>&-
        [[ $? -ne 42 ]] || out+="${out:+, }$item"
    done
    REPLY="$out"
}
# Put the names of $1, the value of "valid users", that this server does not know
# in $REPLY. A domain can be away for a moment, so this is a reason for a note and
# not for a refusal. Samba also takes a netgroup for a @group.
unknownNames() {
    local item name out=""
    local -a USER_ITEMS
    userItems "$1"
    for item in "${USER_ITEMS[@]}"; do
        name="${item#@}"
        if [[ $item == @* ]]; then
            getent group -- "$name" || getent group -- "${name,,}" || [[ -n $(getent netgroup -- "$name") ]]
        else
            id -u -- "$name" || id -u -- "${name,,}"
        fi >/dev/null 2>&1 </dev/null || out+="${out:+, }$item"
    done
    REPLY="$out"
}
# What an administrator must know after "add smb --writable". $1 is the value of
# "valid users" and $2 the folder.
writableNotes() {
    usersWithoutWrite "$1" "$2"
    [[ -z $REPLY ]] ||
        note "These users cannot write in $2 now: $REPLY. This script does not change the owner or the mode of a folder. Do that yourself."
    ! isOnStoreDisk "$2" ||
        note "$2 is on the same file system as an image store. When people fill that disk, captures stop."
    [[ $IN_STORE -eq 0 ]] ||
        note "$2 is in an image store. Storage Sync can copy what people write there to other nodes."
}
# What an administrator must know after "add smb". $1 is the value of "valid
# users" and $2 the access.
smbNotes() {
    local value
    if [[ -n $1 ]]; then
        unknownNames "$1"
        [[ -z $REPLY ]] ||
            note "This server does not know these names now: $REPLY. They cannot open the share. Write a user or a group of a Windows domain with the domain, such as DOMAIN\\name or @DOMAIN\\name. To correct a name, remove the share, then add it again."
        note "Each user needs a Samba password. Set it with: smbpasswd -a <user>. A user of a Windows domain does not."
    else
        note "Current Windows versions refuse a guest share by default. Use --users for them."
        value=$(testparm -s --parameter-name='map to guest' "$SMB_CONF" 2>/dev/null </dev/null)
        [[ ${value,,} != never ]] ||
            note "Samba refuses an unknown user now ('map to guest' is Never). Set 'map to guest = Bad User' in [global] of $SMB_CONF for guests."
    fi
    if [[ $(getenforce 2>/dev/null) == Enforcing ]]; then
        if [[ $2 == writable ]]; then
            [[ $(getsebool samba_export_all_rw 2>/dev/null) == *"on" ]] ||
                note "SELinux can block Samba here. To let Samba write in all folders: setsebool -P samba_export_all_rw on. For this folder only, give it the type samba_share_t. Do not do that in the image store: FOG needs the type that is there."
        elif [[ $(getsebool samba_export_all_ro 2>/dev/null) != *"on" ]]; then
            note "SELinux can block Samba here. To let Samba read all files: setsebool -P samba_export_all_ro on"
        fi
    fi
    note "If a firewall runs on this server, open TCP port 445."
}

# --- NFS -----------------------------------------------------------------------

# What the server exports now: "<fsid> <client> <path>", one line for each
# client. The table of exportfs has "path<TAB>client(options)", and exportfs -s
# prints the same with a space, for a server that keeps the table elsewhere.
nfsTable() {
    { if [[ -r $NFS_ETAB ]]; then cat "$NFS_ETAB"; else exportfs -s 2>/dev/null; fi; } | awk '
        match($0, /[ \t]+[^ \t]+\([^()]*\)[ \t]*$/) {
            path = substr($0, 1, RSTART - 1); rest = substr($0, RSTART)
            gsub(/\\040/, " ", path); sub(/^[ \t]+/, "", rest)
            client = rest; sub(/\(.*/, "", client)
            fsid = "-"
            if (match(rest, /[(,]fsid=[0-9]+/)) fsid = substr(rest, RSTART + 6, RLENGTH - 6)
            print fsid, client, path
        }'
}
# The clients that have folder $1 now through the share with fsid $2. The fsid
# tells our line from an export of the same folder by somebody else.
nfsClients() {
    nfsTable | awk -v path="$1" -v fsid="$2" '
        { client = $2; id = $1; sub(/^[^ ]+ [^ ]+ /, "") } id == fsid && $0 == path { print client }'
}
# "<fsid> <path>" for each export line in file $1, or "- <path>" for a line
# without a fsid. The path can have quotes, and a \ at the end goes on.
exportLines() {
    awk '
        { line = line $0 }
        /\\$/ { sub(/\\$/, "", line); next }
        { show(line); line = "" }
        END { show(line) }
        function show(l,   path, q, id, seen) {
            if (l ~ /^[ \t]*"/) { split(l, q, "\""); path = q[2]; sub(/^[ \t]*"[^"]*"/, "", l) }
            else if (l ~ /^[ \t]*\//) { sub(/^[ \t]+/, "", l); path = l; sub(/[ \t].*/, "", path); l = substr(l, length(path) + 1) }
            else return
            gsub(/\\040/, " ", path)
            if (path != "/") sub(/\/+$/, "", path)
            if (l !~ /fsid=[0-9]/) print "-", path
            while (match(l, /fsid=[0-9]+/)) {
                id = substr(l, RSTART + 5, RLENGTH - 5)
                l = substr(l, RSTART + RLENGTH)
                if (!(id in seen)) print id, path
                seen[id] = 1
            }
        }' "$1"
}
# The files that export folder $1, with fsid $2 when it is given.
exportedBy() {
    local file
    for file in "$NFS_CONF" "${NFS_SHARES%/*}"/*.exports; do
        [[ -f $file ]] || continue
        exportLines "$file" | P="$1" awk -v fsid="${2:-}" '
            { id = $1; sub(/^[^ ]+ /, "") } $0 == ENVIRON["P"] && (fsid == "" || id == fsid) { found = 1 }
            END { exit !found }' && printf '%s\n' "$file"
    done
}

# Run exportfs -ra. It answers 1 for any export with a fault, such as a folder
# of somebody else that is gone, so its status says nothing about our share.
# The caller reads the table. This only says what exportfs reports.
reloadNfs() {
    local text
    text=$(exportfs -ra 2>&1) && return 0
    printf 'WARNING: exportfs reports a fault in the exports of this server:\n%s\n' "${text:-(no text)}" >&2
    return 0
}
# After our line is out and a reload ran: end the export of folder $1 with fsid
# $2 if it is still there. Returns 1 when it stays. An export that a file of the
# administrator asks for is theirs: it stays, and this names the file.
stopNfs() {
    local client file
    while IFS= read -r file; do
        [[ -z $file ]] || printf 'WARNING: %s also exports %s, so that folder is still shared over NFS.\n' "$file" "$1" >&2
    done <<< "$(exportedBy "$1")"
    [[ -z $(exportedBy "$1" "$2") ]] || return 0
    while IFS= read -r client; do
        # exportfs wants an IPv6 network as [address]/prefix.
        [[ $client != *:* ]] || client="[${client%/*}]/${client##*/}"
        exportfs -u "$client:$1" >&2
    done < <(nfsClients "$1" "$2")
    [[ -z $(nfsClients "$1" "$2") ]]
}

# Put the new text of $NFS_SHARES, file $1, in place and reload. The share is
# folder $2 with fsid $3. When it is not active after that, the old file comes
# back and the script ends.
applyNfsAdd() {
    local new="$1" path="$2" fsid="$3" old=""
    if [[ -f $NFS_SHARES ]]; then
        tempFor "$NFS_SHARES"; old="$REPLY"
        cp -p "$NFS_SHARES" "$old" || die "Could not copy $NFS_SHARES. Nothing was changed."
    fi
    trap '' HUP INT TERM
    beforeStart "$fsid"
    if chmod 644 "$new" && installFile "$new" "$NFS_SHARES"; then
        reloadNfs
        if [[ -n $(nfsClients "$path" "$fsid") ]]; then
            trap 'exit 1' HUP INT TERM
            return 0
        fi
    fi
    restoreFile "$old" "$NFS_SHARES"
    exportfs -ra >/dev/null 2>&1
    stopNfs "$path" "$fsid" || NOT_BACK+="$(printf '\n  exportfs -ra   # %q is still shared' "$path")"
    [[ -n $NOT_BACK ]] || afterRollback
    dieAfterRollback "The NFS server did not accept the share."
}
# Take the share $1 out of $NFS_SHARES and end its export. This never puts the
# line back: that would share the folder again. The last share takes the file
# with it, unless $2 is "keep".
applyNfsRemove() {
    local name="$1" keep="${2:-}" new="" fsid path
    read -r fsid path < <(awk -v want="${name,,}" 'hit { print; exit } $1 == "#" && $2 == "share:" && tolower($3) == want { hit = 1 }' "$NFS_SHARES" | exportLines -)
    if [[ $keep == keep || $(nfsNames | wc -l) -gt 1 ]]; then
        tempFor "$NFS_SHARES"; new="$REPLY"
        nfsWithout "$name" > "$new" || die "Could not write $new. Nothing was changed."
    fi
    trap '' HUP INT TERM
    if [[ -n $new ]]; then
        chmod 644 "$new" && installFile "$new" "$NFS_SHARES"
    else
        rm -f -- "$NFS_SHARES"
    fi || die "Could not change $NFS_SHARES. The folder is still shared."
    reloadNfs
    stopNfs "$path" "$fsid" ||
        die "The share is out of the file, but the folder $path is STILL SHARED over NFS. Restart the NFS server to end it.$AGAIN"
    trap 'exit 1' HUP INT TERM
}
# Exports with an fsid of this script's range that no exports file has: from a
# removal that was killed before the reload, or made by the administrator with
# exportfs -o. Nothing tells the two apart. Prints the path of each.
nfsLeftovers() {
    local files
    files=" $(for files in "$NFS_CONF" "${NFS_SHARES%/*}"/*.exports; do [[ ! -f $files ]] || exportLines "$files"; done | cut -d' ' -f1 | tr '\n' ' ')"
    nfsTable | awk -v files="$files" -v first="$FSID_FIRST" -v last="$FSID_LAST" '
        $1 != "-" && $1 + 0 >= first && $1 + 0 <= last && !index(files, " " $1 " ") {
            sub(/^[^ ]+ [^ ]+ /, ""); if (!seen[$0]++) print }'
}
# List the exports of nfsLeftovers with the command that ends them. Returns 1
# when there is none. exportfs -ra makes the table new from the files, so it
# ends an export that no file has.
showLeftovers() {
    local left
    left=$(nfsLeftovers)
    [[ -n $left ]] || return 1
    printf 'These folders are shared over NFS now, but no exports file has a line for them:\n%s\n' "$left"
    printf 'An earlier removal can have been stopped, or somebody shared them by hand. This ends them all: exportfs -ra\n'
}

# The first free fsid of the range. FOG has 0 and 1, and the installer gives
# the storage pools the first free ones from 2 up. The number of a share that is
# off is not free: a client that has it mounted would open the other folder. The
# share itself gets another one too when it goes on.
freeFsid() {
    local used id=$FSID_FIRST
    used=" $(cat "$NFS_CONF" "${NFS_SHARES%/*}"/*.exports "${NFS_SHARES%/*}"/*.inactive "$OFF_DIR"/*.share 2>/dev/null |
        grep -oE 'fsid=[0-9]+' | cut -d= -f2 | tr '\n' ' ')"
    while [[ $used == *" $id "* ]]; do ((id += 1)); done
    [[ $id -le $FSID_LAST ]] || return 1
    printf '%s' "$id"
}

addNfs() {
    local name="$1" path="$2" networks="$3" rev="$4" new file other opts net line uid gid fsid
    checkOwnFile "$NFS_SHARES"
    # Two lines for one folder: exportfs would mix the options of the two.
    for file in "$NFS_CONF" "${NFS_SHARES%/*}"/*.exports; do
        [[ -f $file ]] || continue
        while read -r _ other; do
            [[ ! $other -ef $path ]] || die "$file already exports $path over NFS."
        done < <(exportLines "$file")
    done
    uid=$(id -u "$NOBODY") && gid=$(id -g "$NOBODY") || die "This server has no account '$NOBODY'."
    fsid=$(freeFsid) || die "There are too many NFS shares."
    # subtree_check: without it a client can guess its way to files of the same
    # file system outside the folder. See exports(5).
    opts="ro,sync,subtree_check,root_squash,all_squash,anonuid=$uid,anongid=$gid,fsid=$fsid"
    line="${path// /\\040}"
    for net in $networks; do line+=" $net($opts)"; done
    mkdir -p "${NFS_SHARES%/*}" || die "Could not create ${NFS_SHARES%/*}."
    tempFor "$NFS_SHARES"; new="$REPLY"
    {
        if [[ -f $NFS_SHARES ]]; then cat "$NFS_SHARES"; else printf '%s\n' "$HEADER"; fi
        printf '# share: %s\n%s\n' "$name${rev:+ web:$rev}" "$line"
    } > "$new" || die "Could not write $new. Nothing was changed."
    applyNfsAdd "$new" "$path" "$fsid"
}
# What an administrator must know after "add nfs" of folder $1.
nfsNotes() {
    note "Mount it on a client with: mount -t nfs -o vers=3 <this server>:$(printf '%q' "$1") /mnt"
    note "NFS clients use the path, not the name. The name is for the commands of this script."
    note "If a firewall runs on this server, open port 2049. NFS version 3 also needs ports 111 and 20048."
}

# --- the commands ----------------------------------------------------------------

# Check the arguments of "add" and put them in SH_*. "on" gives it the stored
# values of a share.
parseShare() {
    SH_KIND="${1:-}" SH_NAME="${2:-}" SH_PATH="${3:-}" SH_USERS="" SH_GUEST=0 SH_NETWORKS="" SH_WEB=0 SH_ACCESS=read-only
    [[ $SH_KIND == smb || $SH_KIND == nfs ]] || die "Say 'add smb' or 'add nfs'. See --help."
    [[ $# -ge 3 ]] || die "'add $SH_KIND' needs a name and a folder. See --help."
    shift 3
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --users)
                [[ $# -ge 2 && -z $SH_USERS ]] || die "Give --users one time, with a value."
                parseUsers "$2"; SH_USERS="$REPLY"; shift 2 ;;
            --writable) SH_ACCESS=writable; shift ;;
            --guest) SH_GUEST=1; shift ;;
            --network)
                [[ $# -ge 2 ]] || die "--network needs a value."
                checkNetwork "$2"; SH_NETWORKS+="${SH_NETWORKS:+ }$2"; shift 2 ;;
            --web) SH_WEB=1; shift ;;
            *) die "Unknown option: $(printf '%q' "$1"). See --help." ;;
        esac
    done
    checkName "$SH_NAME"
    if [[ $SH_ACCESS == writable ]]; then
        [[ $SH_KIND == smb ]] || die "An NFS share is always read-only. Use --writable only with 'add smb'."
        [[ $SH_GUEST == 0 ]] || die "A guest share is always read-only. Use --writable with --users, not with --guest."
        [[ -n $SH_USERS ]] || die "--writable needs --users, because only named users can write."
    fi
    if [[ $SH_KIND == smb ]]; then
        [[ -n $SH_USERS || $SH_GUEST == 1 ]] || die "An SMB share needs --users or --guest."
        [[ -z $SH_USERS || $SH_GUEST == 0 ]] || die "Use --users or --guest, not the two together."
        [[ $SH_GUEST == 0 ]] || id -u "$NOBODY" >/dev/null 2>&1 || die "This server has no account '$NOBODY'."
    else
        [[ -z $SH_USERS && $SH_GUEST == 0 ]] || die "NFS has no sign-in. Use --network, not --users or --guest."
        [[ -n $SH_NETWORKS ]] || die "An NFS share needs --network."
    fi
}

# Give SH_* a new random rev.
newRev() {
    read -r SH_REV < /proc/sys/kernel/random/uuid && [[ $SH_REV =~ $REV_FORM ]] || die "Could not make a random rev."
}

# Make the share in SH_* active. $1 is the word for that.
startShare() {
    if [[ $SH_KIND == smb ]]; then
        addSmb "$SH_NAME" "$SH_PATH" "$SH_USERS" "$SH_NETWORKS" "$SH_REV" "$SH_ACCESS"
    else
        addNfs "$SH_NAME" "$SH_PATH" "$SH_NETWORKS" "$SH_REV"
    fi
    # Its definition, from when it was off, is of no use now.
    rm -f -- "$(offFile "$SH_NAME")"
    printf '%s the %s share %s for %s, %s.\n' "$1" "${SH_KIND^^}" "$SH_NAME" "$SH_PATH" "$SH_ACCESS"
    [[ -z $SMB_COPY ]] || printf 'One include line was added to %s. The file before the change: %s\n' "$SMB_CONF" "$SMB_COPY"
    [[ $SAMBA_STOPPED -eq 0 ]] || note "Samba does not run. Start it and enable it at boot (the service is smbd, smb or samba)."
    globalNote
}

cmdAdd() {
    local mode
    parseShare "$@"
    requireServer "$SH_KIND"
    takeLock
    removeLeftovers
    checkOffDir
    checkFolder "$SH_PATH"; SH_PATH="$REPLY"
    if { smbNames; nfsNames; } | hasName "$SH_NAME"; then
        die "There is already a share with the name '$SH_NAME'."
    fi
    ! hasOffFile "$SH_NAME" ||
        die "There is already a share with the name '$SH_NAME', which 'off' took out. Turn it on with 'on $SH_NAME', or remove it first."
    [[ $SH_WEB == 0 ]] || newRev
    startShare Added
    if [[ $SH_KIND == smb ]]; then smbNotes "$SH_USERS" "$SH_ACCESS"; else nfsNotes "$SH_PATH"; fi
    mode=$(stat -c %a "$SH_PATH")
    if [[ -z $SH_USERS && $(( ${mode: -1} & 5 )) -ne 5 ]]; then
        note "The clients read as the account '$NOBODY', and $SH_PATH is not open to all accounts. They will see nothing until its mode allows it."
    fi
    [[ $SH_WEB == 0 ]] || note "This share is marked: the web page of FOG may turn it off and on."
    note "Do not share a folder that holds snapins. A snapin folder that is set only in the web interface is not known here."
    if [[ $IN_STORE -eq 1 ]]; then
        printf '\nWARNING: %s is in the image store of FOG.\n' "$SH_PATH"
        printf 'FOG exports the image store read-only over NFS to every address. Each computer\n'
        printf 'that reaches this server can read this folder there, whatever --users or\n'
        printf -- '--network says. Do not put private files in it.\n'
    fi
    [[ $SH_ACCESS == read-only ]] || writableNotes "$SH_USERS" "$SH_PATH"
}

# The share in SH_* as a line for the administrator.
printShare() {
    local text="$SH_KIND  $SH_NAME  $SH_PATH  $SH_ACCESS"
    [[ $SH_GUEST == 0 ]] || text+="  guest"
    [[ -z $SH_USERS ]] || text+="  users: $SH_USERS"
    [[ -z $SH_NETWORKS ]] || text+="  networks: ${SH_NETWORKS// /, }"
    [[ $SH_WEB == 0 ]] || text+="  (web)"
    case "$SH_STATE" in
        "not active") text+="  (not active: run off, then on)" ;;
        off) text+="  (off)" ;;
        "still shared") text+="  (still shared: run off again)" ;;
    esac
    printf '%s\n' "$text"
}

# $1 as a string of JSON, in $REPLY. The quotes keep bash 5.2 from reading \ and
# & in a replacement.
jsonText() {
    local text="$1" bs='\' c code i
    text="${text//"$bs"/"$bs$bs"}"
    text="${text//'"'/"$bs"'"'}"
    if [[ $text == *[[:cntrl:]]* ]]; then
        for ((i = 1; i < 32; i++)); do
            printf -v code '%02x' "$i"
            printf -v c "\\x$code"
            text="${text//"$c"/"${bs}u00$code"}"
        done
    fi
    # No name or path of a share has such a byte. One that somebody wrote in a
    # file by hand can be bad UTF-8, and then the whole answer is not JSON.
    text="${text//[$'\x80'-$'\xff']/"${bs}ufffd"}"
    REPLY="\"$text\""
}
# The arguments as a list of JSON strings, in $REPLY.
jsonList() {
    local item out=""
    for item in "$@"; do jsonText "$item"; out+="${out:+,}$REPLY"; done
    REPLY="[$out]"
}
# The share in SH_* as an object of JSON.
printShareJson() {
    local -a USER_ITEMS networks=()
    local out key
    userItems "$SH_USERS"
    read -ra networks <<< "$SH_NETWORKS"
    jsonText "$SH_NAME"; out="{\"name\":$REPLY"
    jsonText "$SH_KIND"; out+=",\"kind\":$REPLY"
    jsonText "$SH_PATH"; out+=",\"path\":$REPLY"
    jsonList "${USER_ITEMS[@]+"${USER_ITEMS[@]}"}"; out+=",\"who\":{\"users\":$REPLY"
    [[ $SH_GUEST == 0 ]] && key=false || key=true
    jsonList "${networks[@]+"${networks[@]}"}"; out+=",\"guest\":$key,\"networks\":$REPLY}"
    jsonText "$SH_ACCESS"; out+=",\"access\":$REPLY"
    [[ $SH_WEB == 0 ]] && key=false || key=true
    jsonText "$SH_STATE"; out+=",\"marked\":$key,\"state\":$REPLY"
    jsonText "$SH_REV"
    [[ $SH_WEB == 1 ]] || REPLY=null
    printf '%s' "$out,\"rev\":$REPLY}"
}

# Returns 1 when there is a definition that it cannot show. The rest is printed.
cmdList() {
    local json=0 count=0 st=0 line
    [[ $# -eq 0 || ( $# -eq 1 && $1 == --json ) ]] || die "'list' takes only --json."
    json=$#
    checkOwnFile "$SMB_SHARES"
    checkOwnFile "$NFS_SHARES"
    checkOffDir
    [[ $json -eq 0 ]] || printf '['
    while IFS= read -r line; do
        readShare "$line"
        if [[ $SH_KIND == bad ]]; then
            printf 'WARNING: %s\n' "$SH_PATH" >&2
            st=1
        elif [[ $json -eq 1 ]]; then
            [[ $((count++)) -eq 0 ]] || printf ','
            printf '\n'
            printShareJson
        else
            ((count += 1))
            printShare
        fi
    done < <(allShares)
    if [[ $json -eq 1 ]]; then
        printf '\n]\n'
        showLeftovers >&2
    else
        showLeftovers || [[ $count -gt 0 || $st -ne 0 ]] || echo "There are no shares."
    fi
    return $st
}

# End the share in SH_*. Its definition says "still shared" by now, and that
# stays when this ends the script.
endShare() {
    local new
    if [[ $SH_KIND == smb ]]; then
        if smbNames | hasName "$SH_NAME"; then
            tempFor "$SMB_SHARES"; new="$REPLY"
            smbWithout "$SH_NAME" > "$new" || die "Could not write $new. Nothing was changed."
            applySmb "$new"
        else
            reloadSamba || die "Samba did not reload. The folder can still be shared until you restart Samba.$AGAIN"
        fi
        [[ $SAMBA_STOPPED -eq 1 ]] || testparm -s "$SMB_CONF" >/dev/null 2>&1 </dev/null ||
            die "testparm finds an error in $SMB_CONF, so Samba can keep the share until it reads a correct file. Correct it.$AGAIN"
        closeShare "$SH_NAME" || die "The folder is STILL SHARED with the clients that are connected now.$AGAIN"
    else
        if nfsNames | hasName "$SH_NAME"; then
            applyNfsRemove "$SH_NAME" keep
        else
            reloadNfs
            stopNfs "$SH_PATH" "$SH_FSID" ||
                die "The folder $SH_PATH is STILL SHARED over NFS. Restart the NFS server to end it.$AGAIN"
        fi
        # stopNfs leaves an export that a file of the administrator asks for.
        [[ -z $(nfsClients "$SH_PATH" "$SH_FSID") ]] ||
            die "The folder $SH_PATH is STILL SHARED over NFS. Take its line out of the file that is named above.$AGAIN"
    fi
}

# Turn the share in SH_* off. The definition comes first, so a kill at any point
# leaves the share in one of the two places. For a share that is "still shared"
# this writes the new rev before it tries again.
turnOff() {
    [[ $SH_STATE == "still shared" ]] || requireServer "$SH_KIND"
    isShare || die "The entry of '$SH_NAME' is not as this script writes it, so it cannot be stored. Use 'remove'. Nothing was changed."
    writeOff 0 || die "Could not write $(offFile "$SH_NAME"). Nothing was changed."
    OFF_PENDING=1
    endShare
    writeOff 1 || die "The share has ended, but $(offFile "$SH_NAME") could not be changed to say so.$AGAIN"
    OFF_PENDING=0
    SH_STATE=off
}

# Write the rev in SH_* to the active share. It is in a comment, so Samba and NFS
# do not need a reload.
writeRev() {
    local file="$SMB_SHARES" new
    [[ $SH_KIND == smb ]] || file="$NFS_SHARES"
    tempFor "$file"; new="$REPLY"
    awk -v want="${SH_NAME,,}" -v rev="$SH_REV" '
        /^\[/ { here = (tolower($0) == "[" want "]") }
        here && /^ *# web:/ { $0 = "    # web: " rev }
        $1 == "#" && $2 == "share:" && tolower($3) == want { $0 = "# share: " $3 " web:" rev }
        1' "$file" > "$new" && chmod 644 "$new" && installFile "$new" "$file"
}

# Turn the share in SH_* on.
turnOn() {
    local path="$SH_PATH" net was
    local -a args=("$SH_KIND" "$SH_NAME" "$SH_PATH") networks=()
    read -ra networks <<< "$SH_NETWORKS"
    if [[ -n $SH_USERS ]]; then usersOption "$SH_USERS"; args+=(--users "$REPLY"); fi
    [[ $SH_ACCESS == read-only ]] || args+=(--writable)
    [[ $SH_GUEST == 0 ]] || args+=(--guest)
    for net in "${networks[@]+"${networks[@]}"}"; do args+=(--network "$net"); done
    [[ $SH_WEB == 0 ]] || args+=(--web)
    parseShare "${args[@]}"
    requireServer "$SH_KIND"
    checkFolder "$path"
    [[ $REPLY == "$path" ]] ||
        die "$path is a link now, or a folder above it is one. It is not the folder that was shared. Remove the share, then add it again."
    # In its file and not active, or its end is not confirmed: end it first, then
    # it starts as any other. The definition gets the new fsid below, so after
    # that nothing would find an export with the old one.
    if [[ $SH_STATE != off ]]; then
        was="$SH_STATE"
        turnOff
        ON_STATE="The share '$SH_NAME' was turned off before this error."
        note "The share '$SH_NAME' was in the state '$was', so it was turned off first."
    fi
    TURNING_ON=1
    startShare "Turned on"
}

# Whether the active share in SH_* has other "invalid users" than "on" gives it
# now: it is from before that line, or the accounts or [global] changed.
hasOldInvalidUsers() {
    [[ $SH_KIND == smb && -n $SH_USERS ]] || return 1
    requireServer smb
    invalidUsers
    ! hasInvalidUsers "$SMB_CONF" "$SH_NAME" "$REPLY"
}

# "on" and "off", $1. The rev is read after the lock, so a change by another run
# while this one waits is seen.
cmdSwitch() {
    local want="$1" name="${2:-}" rev=""
    [[ $# -eq 2 || ( $# -eq 4 && $3 == --if-rev ) ]] || die "'$want' needs one name, and can have --if-rev with a rev. See --help."
    checkName "$name"
    if [[ $# -eq 4 ]]; then
        rev="$4"
        [[ $rev =~ $REV_FORM ]] || die "--if-rev needs a rev as 'list --json' shows it."
    fi
    takeLock
    removeLeftovers
    checkOwnFile "$SMB_SHARES"
    checkOwnFile "$NFS_SHARES"
    checkOffDir
    if ! readActive "$name"; then
        hasOffFile "$name" || die "There is no share with the name '$name'. See 'list'."
        readOff "$(offFile "$name")" || die "$REASON"
    fi
    AGAIN=" Then run '$want $SH_NAME' again."
    if [[ -n $rev ]]; then
        [[ $SH_WEB == 1 ]] || die "The share '$SH_NAME' is not marked for the web page, so --if-rev cannot be used. Nothing was changed."
        [[ $SH_REV == "$rev" ]] || die "The share '$SH_NAME' has another rev now: somebody changed it. Nothing was changed."
    elif [[ $SH_WEB == 1 ]]; then
        newRev
    fi
    if [[ $want == on && $SH_STATE == on ]] && hasOldInvalidUsers; then
        # Off before the checks of turnOn, so a check that fails leaves it off.
        ON_STATE="The share '$SH_NAME' can still be on with old 'invalid users'."
        turnOff
        ON_STATE="The share '$SH_NAME' was turned off before this error."
        note "The 'invalid users' of the share '$SH_NAME' were old, so it was turned off first."
        turnOn
    elif [[ $want == "$SH_STATE" ]]; then
        # Nothing to turn. The new rev still stops a command that waits with the
        # old one, and a run that was killed can have left the reload undone.
        if [[ $want == on ]]; then
            [[ $SH_KIND == nfs ]] || reloadSamba || die "Samba did not reload."
            [[ $SH_WEB == 0 || -n $rev ]] || writeRev || die "Could not write the new rev."
            rm -f -- "$(offFile "$SH_NAME")"
        elif [[ $SH_WEB == 1 && -z $rev ]]; then
            writeOff 1 || die "Could not write the new rev."
        fi
        printf 'The share %s is %s already.\n' "$SH_NAME" "$want"
        globalNote
    elif [[ $want == on ]]; then
        turnOn
    else
        turnOff
        printf 'Turned off the share %s. The folder and its files are still there.\n' "$SH_NAME"
    fi
}

# The dated copies of smb.conf that the first SMB share made.
smbCopies() {
    local f
    for f in "$(readlink -f "$SMB_CONF")".fog-share.*; do [[ ! -f $f ]] || printf '  %s\n' "$f"; done
}

# Whether the file of Samba stays when share $1 goes and no other one is in it.
# Another share that is off uses it again. An include line that the
# administrator wrote still reads it.
smbFileStays() {
    local file
    if hasAnyInclude "$SMB_CONF" && ! hasOurInclude "$SMB_CONF"; then return 0; fi
    while IFS= read -r file; do
        [[ $file == "$(offFile "$1")" ]] || ! grep -qx 'kind=smb' "$file" 2>/dev/null || return 0
    done < <(offFiles)
    return 1
}
showSmbCopies() {
    [[ -n $(smbCopies) ]] || return 0
    note "The copies of $SMB_CONF from before the include line are still there. Delete them when you do not need them:"
    smbCopies
}

cmdRemove() {
    local name="${1:-}" new="" file
    [[ $# -eq 1 ]] || die "'remove' needs one name. See --help."
    checkName "$name"
    takeLock
    removeLeftovers
    checkOwnFile "$SMB_SHARES"
    checkOwnFile "$NFS_SHARES"
    checkOffDir
    file=$(offFile "$name")
    if readActive "$name"; then
        requireServer "$SH_KIND"
        # A definition can be left beside an active share. One that says "off"
        # must not speak for a share that this cannot end.
        rm -f -- "$file" || die "Could not remove $file. Nothing was changed."
        if [[ $SH_KIND == smb ]]; then
            # The last share takes the file and the include line with it.
            if [[ $(smbNames | wc -l) -gt 1 ]] || smbFileStays "$name"; then
                tempFor "$SMB_SHARES"; new="$REPLY"
                smbWithout "$name" > "$new" || die "Could not write $new. Nothing was changed."
            fi
            applySmb "$new"
            closeShare "$name"
            [[ -n $new ]] || showSmbCopies
        else
            applyNfsRemove "$name"
        fi
    elif hasOffFile "$name"; then
        readOff "$file" || die "$REASON"
        AGAIN=" Then run 'remove $SH_NAME' again."
        [[ $SH_STATE == off ]] || endShare
        # The file of the last share, without a share in it, and the include
        # line. When Samba is gone by now, the uninstaller of FOG takes them out.
        if [[ $SH_KIND == nfs ]]; then
            if isOwnFile "$NFS_SHARES" && [[ -z $(nfsNames) ]]; then rm -f -- "$NFS_SHARES"; fi
        elif isOwnFile "$SMB_SHARES" && [[ -z $(smbNames) && -f $SMB_CONF ]] && command -v testparm >/dev/null 2>&1 && ! smbFileStays "$name"; then
            applySmb ""
            showSmbCopies
        fi
        rm -f -- "$file" || die "Could not remove $file."
    else
        showLeftovers
        die "There is no share with the name '$name'. See 'list'."
    fi
    if [[ -d $SH_PATH ]]; then
        printf 'Removed the share %s. The folder and its files are still there.\n' "$name"
    else
        printf 'Removed the share %s. Its folder %s does not exist now.\n' "$name" "$SH_PATH"
    fi
}

# For lib/common/uninstall.sh: take both files, the include line and the shares
# that are off out. Samba and NFS can be gone by now, so a failed reload does not
# stop it. Prints what the administrator must know, and returns 1 for a file that
# it cannot remove or a folder that is known to stay shared.
removeAllShares() {
    local conf lines="" fsid path name names="" file mask st=0
    # The lock, held to the end. Without a wait: another run does not stop the
    # uninstaller, but then the temporary files can be of that run, so they stay.
    mask=$(umask)
    umask 077
    if { exec 9>"$LOCK_FILE"; } 2>/dev/null && flock -n 9 >/dev/null 2>&1; then
        removeLeftovers || st=1
    else
        printf 'Files with %s in the name can be left: another fog-share.sh is running, or its lock cannot be used.\n' "$TMP_MARK"
    fi
    umask "$mask"
    # An "off" that failed: the share is in neither file and can be active.
    while IFS= read -r file; do
        if ! readOff "$file"; then
            printf 'WARNING: %s cannot be read, so it is not known if its share has ended. Restart Samba and the NFS server to end it.\n' "$file"
            continue
        fi
        [[ $SH_STATE == "still shared" ]] || continue
        if [[ $SH_KIND == smb ]]; then names+="$SH_NAME"$'\n'; else lines+="$SH_FSID $SH_PATH"$'\n'; fi
    done < <(offFiles)
    if [[ -f $SMB_CONF ]] && hasOurInclude "$SMB_CONF"; then
        conf=$(readlink -f "$SMB_CONF")
        # No signal in this subshell, so none leaves the temporary file.
        (
            trap '' HUP INT TERM
            new=$(mktemp "$conf${TMP_MARK}XXXXXX") || exit 1
            cp -p "$conf" "$new" && smbConfWithout "$conf" > "$new" && installFile "$new" "$conf" && exit 0
            rm -f -- "$new"
            exit 1
        ) || { printf 'Could not take the include line out of %s\n' "$SMB_CONF"; st=1; }
    fi
    if isOwnFile "$SMB_SHARES"; then
        names+=$(smbNames)$'\n'
        rm -f -- "$SMB_SHARES" || { printf 'Could not remove %s\n' "$SMB_SHARES"; st=1; }
    fi
    if [[ -n $names ]]; then
        if reloadSamba >/dev/null 2>&1; then
            while IFS= read -r name; do [[ -z $name ]] || closeShare "$name"; done <<< "$names"
        elif [[ $names == *[!$'\n']* ]]; then
            printf 'WARNING: Samba did not reload. The SMB shares can still be active until you restart Samba.\n'
        fi
    fi
    if isOwnFile "$NFS_SHARES"; then
        lines+=$(exportLines "$NFS_SHARES")$'\n'
        rm -f -- "$NFS_SHARES" || { printf 'Could not remove %s\n' "$NFS_SHARES"; st=1; }
    fi
    if [[ -n $lines ]] && command -v exportfs >/dev/null 2>&1; then
        reloadNfs
        while read -r fsid path; do
            [[ -z $path ]] || stopNfs "$path" "$fsid" || { printf '%s is still shared over NFS\n' "$path"; st=1; }
        done <<< "$lines"
    fi
    while IFS= read -r file; do
        rm -f -- "$file" || { printf 'Could not remove %s\n' "$file"; st=1; }
    done < <(offFiles)
    [[ ! -d $OFF_DIR ]] || rmdir -- "$OFF_DIR" 2>/dev/null
    exec 9>&-
    return $st
}

main() {
    case "${1:-}" in
        -h|--help|help) usage; exit 0 ;;
        add|list|on|off|remove) ;;
        *) usage >&2; exit 1 ;;
    esac
    requireRoot
    umask 022
    # smbd and exportfs are in sbin, which "su" without "-" leaves out.
    PATH="$PATH:/usr/local/sbin:/usr/sbin:/sbin"
    trap cleanup EXIT
    trap 'exit 1' HUP INT TERM
    local cmd="$1"
    shift
    case "$cmd" in
        add) cmdAdd "$@" ;;
        list) cmdList "$@" ;;
        on|off) cmdSwitch "$cmd" "$@" ;;
        remove) cmdRemove "$@" ;;
    esac
}

[[ ${BASH_SOURCE[0]} != "$0" ]] || main "$@"
