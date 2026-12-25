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
# Adds, lists and removes read-only SMB and NFS shares of a folder on this
# server or storage node (#3808, ADR 0053). The administrator runs it as root.
# The web server must never run it: it opens files to the network.
#
# It owns two files and one line:
#
#   /etc/samba/fog-shares.conf         the SMB shares
#   /etc/exports.d/fog-shares.exports  the NFS shares
#   /etc/samba/smb.conf                one marked "include" line, last
#
# The installer does not touch these files, so an update keeps the shares.
# lib/common/uninstall.sh removes them. Both that file and the test source
# this script, so nothing runs at the top level except main, at the end.

set -u
# A range such as [A-Z] in the checks below must mean ASCII.
export LC_ALL=C

SMB_CONF="${FOG_SHARE_SMB_CONF:-/etc/samba/smb.conf}"
SMB_SHARES="${FOG_SHARE_SMB_SHARES:-/etc/samba/fog-shares.conf}"
NFS_CONF="${FOG_SHARE_NFS_CONF:-/etc/exports}"
NFS_SHARES="${FOG_SHARE_NFS_SHARES:-/etc/exports.d/fog-shares.exports}"
LOCK_FILE="${FOG_SHARE_LOCK:-/run/fog-share.lock}"
FOG_CONF="${FOG_SHARE_FOG_CONF:-/etc/fog/fog.conf}"
OS_RELEASE="${FOG_SHARE_OS_RELEASE:-/etc/os-release}"
SYSTEMD_DIR="${FOG_SHARE_SYSTEMD_DIR:-/run/systemd/system}"

HEADER="# Written by FOG's bin/fog-share.sh. Do not edit. Use that script to add or remove a share."
MARK="# Added by FOG's bin/fog-share.sh. Keep this line and the next line at the end of this file."
# The same mark, for a file whose last line had no line end. The removal then
# takes out the line end that the add put there.
MARK_NOEOL="$MARK The line before had no line end."
# The account that a guest and every NFS client becomes.
NOBODY=nobody

# Not shared, nor a folder in them or above them. SyncPathRules::DENIED in the
# web code holds the same folders. /home and /var have rules of their own.
SYSTEM_FOLDERS=(/etc /root /boot /bin /sbin /lib /lib32 /lib64 /libx32 /usr /proc /sys /dev /run /tmp)

TMP_FILES=()
STORE_ROOTS=()
DENIED=()
BACKUP_DIR=""
IN_STORE=0
SAMBA_STOPPED=0
SMB_COPY=""

usage() {
    cat <<USAGE
Usage:
  $(basename "$0") add smb <name> <path> (--users "a,@group" | --guest) [--network CIDR ...]
  $(basename "$0") add nfs <name> <path> --network CIDR [--network CIDR ...]
  $(basename "$0") list
  $(basename "$0") remove <name>
  $(basename "$0") --help

Shares a folder of this server read-only. There is no writable share.

  --users    the Samba users and @groups that can open the share
  --guest    everybody can open the share, without a password
  --network  only computers in this network can open the share, for example
             10.0.5.0/24. Repeat it for more networks. NFS has no sign-in, so
             an NFS share needs it.

Run it as root. It installs nothing, and it does not change the firewall,
SELinux or Samba accounts.
USAGE
}

die() { printf 'Error: %s\n' "$*" >&2; exit 1; }
note() { printf 'Note: %s\n' "$*"; }
cleanup() { [[ ${#TMP_FILES[@]} -eq 0 ]] || rm -f -- "${TMP_FILES[@]}"; }
requireRoot() { [[ $EUID -eq 0 ]] || die "Run this as root."; }

# Make a temporary file next to $1 and put its name in $REPLY. The same folder,
# so the mv that installs it is one rename. The name does not end in .exports,
# so exportfs never reads it.
tempFor() {
    REPLY=$(mktemp "$1.tmp.XXXXXX") || die "Could not write in $(dirname "$1")."
    TMP_FILES+=("$REPLY")
}

# Move $1 to $2, with the SELinux label of the new place.
installFile() {
    mv -f -- "$1" "$2" || return 1
    if command -v restorecon >/dev/null 2>&1; then
        restorecon -F "$2" >/dev/null 2>&1
    fi
    return 0
}

# One change at a time. The kernel drops the lock when the script ends.
takeLock() {
    command -v flock >/dev/null 2>&1 || die "The command flock is missing. Install util-linux."
    exec 9>"$LOCK_FILE" || die "Could not open $LOCK_FILE."
    flock -w 30 9 || die "Another fog-share.sh is running. Try again when it is done."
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
    [[ $1 =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$ ]] ||
        die "The name can hold only letters, digits, '.', '_' and '-', 64 at most, and starts with a letter or a digit."
    case "${1,,}" in
        global|homes|printers) die "Samba uses the name '$1' itself. Choose another name." ;;
    esac
}

# --users: names and @groups with commas between them. A Windows domain is
# DOMAIN\name. The result, in $REPLY, is the value for "valid users".
parseUsers() {
    local list="$1" item out="" re='^[@+]?([A-Za-z0-9._-]+\\)?[A-Za-z0-9_][A-Za-z0-9._-]*$'
    while :; do
        item="${list%%,*}"
        item="${item#"${item%%[! ]*}"}"
        item="${item%"${item##*[! ]}"}"
        [[ $item =~ $re ]] || die "--users needs user names or @groups with commas between them. This one cannot be used: $(printf '%q' "$item")"
        out+="${out:+, }$item"
        # root reads every file, whatever its mode.
        [[ $item != root ]] || die "--users cannot name root."
        [[ $list == *,* ]] || break
        list="${list#*,}"
    done
    REPLY="$out"
}

# A network in CIDR form. A very wide one is refused: 0.0.0.0/1 and
# 128.0.0.0/1 together are every address, the same as 0.0.0.0/0.
checkNetwork() {
    local net="$1" o='(0|[1-9][0-9]{0,2})' i bits addr rest groups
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
        addr="${BASH_REMATCH[1]}" bits="${BASH_REMATCH[2]}"
        [[ $bits -le 128 ]] || die "This is not a network: $net"
        # ::/0, and ::ffff:0:0/96, which is every IPv4 address.
        [[ $bits -ge 7 && $addr != ::* ]] || die "The network $net is too wide. Use /7 to /128."
        rest="$addr" groups=0
        [[ $addr != *:::* && $addr != :* && ${addr#*::} != *::* ]] || die "This is not a network: $net"
        [[ $addr != *: || $addr == *:: ]] || die "This is not a network: $net"
        while [[ -n $rest ]]; do
            i="${rest%%:*}"
            [[ ${#i} -le 4 ]] || die "This is not a network: $net"
            [[ -n $i ]] && ((groups += 1))
            [[ $rest == *:* ]] || break
            rest="${rest#*:}"
        done
        if [[ $addr == *::* ]]; then [[ $groups -le 7 ]]; else [[ $groups -eq 8 ]]; fi ||
            die "This is not a network: $net"
        return 0
    fi
    die "--network needs a network such as 10.0.5.0/24. This one cannot be used: $(printf '%q' "$net")"
}

# --- the checks of the folder ------------------------------------------------

# Whether folder $1 is $2 or lies below it. -ef compares the folder itself,
# not its name, so a link and a second mount of $2 count too.
isInside() {
    local a="$1"
    [[ -e $2 ]] || return 1
    while :; do
        [[ $a -ef $2 ]] && return 0
        [[ $a == / || $a != /* ]] && return 1
        a="${a%/*}"
        a="${a:-/}"
    done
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
    DENIED=("$prog") STORE_ROOTS=() BACKUP_DIR=/home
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
    # The additional image pools, from the file that the installer writes.
    local pools="${NFS_SHARES%/*}/fog-pools.exports"
    while IFS= read -r path; do
        STORE_ROOTS+=("$path")
    done < <(cat "$pools" "$pools.inactive" 2>/dev/null |
        awk '/^\// { p = $1; gsub(/\\040/, " ", p); if (p !~ /\/dev$/) print p }')
}

# The files of a captured image, as FOS writes them.
CAPTURE_FILES=(-name 'd[0-9]*.mbr' -o -name 'd[0-9]*partitions' -o -name 'd[0-9]*.img*'
    -o -name 'd[0-9]*p[0-9]*.lvm' -o -name 'd[0-9]*.size' -o -name 'sys.img.*' -o -name 'rec*.img.*'
    -o -name 'image.wim')
# Files that mark a private folder of FOG. .mntcheck is in the root of every
# image store and capture folder.
PRIVATE_FILES=(-name '.mntcheck' -o -name '.srvprivate*' -o -name '.fogCA.key' -o -name '.fogsettings*')

# Resolve $1 and refuse a folder that FOG or the system keeps for itself. The
# resolved path is in $REPLY, and IN_STORE says if it is below an image store.
checkFolder() {
    local raw="$1" path a d first hit
    # The characters that FOG accepts in the path of a storage pool. Samba
    # reads %, " and a \ at the end of a line; exports reads #, " and \.
    local chars='^/[A-Za-z0-9._ /-]*$'
    local refuse="The folder has a character that a share cannot use. Use only letters, digits, spaces, '.', '_' and '-'."
    [[ $raw == /* ]] || die "Give the full path of the folder. It starts with /."
    [[ $raw =~ $chars ]] || die "$refuse"
    # The x keeps a line end that is part of a name. Without it, bash drops it.
    path=$(readlink -f "$raw" && printf x) || die "There is no folder $raw."
    path="${path%$'\nx'}"
    [[ $path =~ $chars ]] || die "$refuse"
    [[ -d $path ]] || die "$path is not a folder."
    # Samba drops a space at the end of a value.
    [[ "$path/" != *" /"* && $path != *"/ "* ]] || die "A folder name in the path starts or ends with a space. A share cannot use it."
    [[ $path != *"/."* ]] || die "$path is a hidden folder, or is inside one. It can hold keys or files that FOG works with."

    for d in "${SYSTEM_FOLDERS[@]}"; do
        if isInside "$path" "$d" || isInside "$d" "$path"; then
            die "$path is a system folder, or it holds one. It cannot be shared."
        fi
    done
    # /home itself, and the whole home folder of one account: it holds keys.
    if [[ /home -ef $path || ${path%/*} -ef /home ]]; then
        die "$path is a home folder. Share a folder inside it."
    fi

    readFogPaths
    for d in "${DENIED[@]}" /var/www /srv/http /tftpboot /var/tftpboot /var/lib/tftpboot /srv/tftp; do
        [[ -e $d ]] || continue
        if isInside "$path" "$d" || isInside "$(readlink -f "$d")" "$path"; then
            die "$path is a folder that FOG keeps for itself, or it holds one (program, keys, web, TFTP, snapins, captures or backups)."
        fi
    done
    [[ $path != *"/fog_web_"* ]] && ! isInside "$BACKUP_DIR" "$path" ||
        die "$path holds the backups of FOG."

    # A folder above $path with .mntcheck is an image store that the settings
    # do not name, such as a pool whose export the administrator writes.
    a="${path%/*}"
    while [[ -n $a ]]; do
        [[ -e $a/.mntcheck ]] && STORE_ROOTS+=("$a")
        a="${a%/*}"
    done
    IN_STORE=0
    for d in "${STORE_ROOTS[@]}"; do
        [[ -e $d ]] || continue
        if isInside "$(readlink -f "$d")" "$path"; then
            die "$path is an image store of FOG, or it holds one. Share a folder inside it."
        fi
        isInside "$path" "$d" || continue
        IN_STORE=1
        # The first folder below the store, whatever its letter case.
        a="$path"
        while [[ $a == /*/* && ! ${a%/*} -ef $d ]]; do a="${a%/*}"; done
        first="${a##*/}"
        case "${first,,}" in
            dev|dev-https|postdownloadscripts|postinitscripts|fos-scripts)
                die "$path belongs to the '$first' folder that FOG works with in the image store." ;;
        esac
    done
    # /var holds databases, mail, logs and the state of services. Only an
    # image store that is there makes a folder in it a data folder.
    if isInside /var "$path" || { [[ $IN_STORE -eq 0 ]] && isInside "$path" /var; }; then
        die "$path is in /var, where services keep their own files. It cannot be shared."
    fi

    # The folder can be part of a captured image, or hold one at any depth.
    a="$path"
    while [[ -n $a && ! -e $a/.mntcheck ]]; do
        hit=$(find "$a/" -maxdepth 1 -type f \( "${CAPTURE_FILES[@]}" \) -print 2>/dev/null | head -n 1)
        [[ -z $hit ]] || die "$path is, or is inside, the folder of a captured image."
        a="${a%/*}"
    done
    if ! hit=$(find "$path/" \( "${CAPTURE_FILES[@]}" -o "${PRIVATE_FILES[@]}" \) -print 2>/dev/null); then
        die "Could not read all of $path, so it is not known if it holds an image or a key. Try again."
    fi
    [[ -z $hit ]] || die "$path holds a captured image or a private file of FOG: $(printf '%q' "${hit%%$'\n'*}")"
    REPLY="$path"
}

# --- the two files of FOG ----------------------------------------------------

# A file that this script did not write is never changed or removed.
isOwnFile() { [[ -f $1 && ! -L $1 && $(head -n 1 "$1") == "$HEADER" ]]; }
checkOwnFile() {
    [[ -e $1 || -L $1 ]] || return 0
    isOwnFile "$1" || die "$1 is not a file that this script wrote. Move it away first."
}

smbNames() { [[ ! -f $SMB_SHARES ]] || sed -n 's/^\[\(.*\)\]$/\1/p' "$SMB_SHARES" | grep -vx global; }
nfsNames() { [[ ! -f $NFS_SHARES ]] || sed -n 's/^# share: //p' "$NFS_SHARES"; }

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
    awk -v want="# share: ${1,,}" 'skip { skip = 0; next } tolower($0) == want { skip = 1; next } 1' "$NFS_SHARES"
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

# Reload Samba if it runs. The unit is smbd on Debian and Ubuntu, smb on
# RHEL, Fedora and Arch, samba on Alpine (OpenRC).
reloadSamba() {
    local unit
    SAMBA_STOPPED=0
    for unit in smbd smb samba; do
        if [[ -d $SYSTEMD_DIR ]]; then
            systemctl is-active --quiet "$unit" 2>/dev/null || continue
            systemctl reload "$unit"
            return
        elif command -v rc-service >/dev/null 2>&1; then
            rc-service "$unit" status >/dev/null 2>&1 || continue
            rc-service "$unit" reload
            return
        fi
    done
    SAMBA_STOPPED=1
    return 0
}

# Put the new text of $SMB_SHARES, file $1, in place: check, move, reload. An
# empty $1 removes the file. $2 is a share that testparm must show, with its
# path $3. On a failure the old files come back and the script ends.
applySmb() {
    local new="$1" name="${2:-}" path="${3:-}" conf check oldShares="" oldConf="" newConf="" dump errors ok=1
    # /etc/samba/smb.conf can be a link. Replace the file, not the link.
    conf=$(readlink -f "$SMB_CONF")
    tempFor "$conf"; newConf="$REPLY"
    cp -p "$conf" "$newConf" || die "Could not copy $SMB_CONF. Nothing was changed."
    if [[ -z $new ]]; then
        smbConfWithout "$conf" > "$newConf" || die "Could not write in $(dirname "$conf"). Nothing was changed."
    elif [[ -n $name ]] && ! hasAnyInclude "$conf"; then
        [[ $(tail -n 1 "$conf") != *\\ ]] || die "The last line of $SMB_CONF ends with \\. Correct that first. Nothing was changed."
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
        die "testparm refused the new configuration of Samba. Nothing was changed."
    fi
    if [[ -n $name ]] && ! awk -v want="[$name]" -v path="path = $path" '
        /^\[/ { here = ($0 == want) }
        { gsub(/^[ \t]+|[ \t]+$/, "") }
        here && $0 == path { found = 1 }
        here && tolower($0) == "read only = no" { bad = 1 }
        END { exit !(found && !bad) }' <<< "$dump"; then
        die "testparm does not show the new share as a read-only share of $path. Nothing was changed."
    fi

    if [[ -f $SMB_SHARES ]]; then
        tempFor "$SMB_SHARES"; oldShares="$REPLY"
        cp -p "$SMB_SHARES" "$oldShares" || die "Could not copy $SMB_SHARES. Nothing was changed."
    fi
    if [[ -n $newConf ]]; then
        tempFor "$conf"; oldConf="$REPLY"
        cp -p "$conf" "$oldConf" || die "Could not copy $SMB_CONF. Nothing was changed."
        if [[ -n $name ]]; then
            SMB_COPY="$conf.fog-share.$(date +%Y%m%d.%H%M%S)"
            cp -p "$conf" "$SMB_COPY" || die "Could not copy $SMB_CONF. Nothing was changed."
        fi
    fi

    # No signal between here and the end of the swap: half of it is the state
    # that the rollback exists to prevent.
    trap '' HUP INT TERM
    if [[ -n $new ]]; then
        chmod 644 "$new" && installFile "$new" "$SMB_SHARES" || ok=0
    fi
    if [[ $ok -eq 1 && -n $newConf ]]; then
        installFile "$newConf" "$conf" || ok=0
    fi
    if [[ $ok -eq 1 && -z $new ]]; then
        rm -f -- "$SMB_SHARES" || ok=0
    fi
    [[ $ok -eq 1 ]] && { reloadSamba || ok=0; }
    if [[ $ok -eq 0 ]]; then
        if [[ -n $oldShares ]]; then installFile "$oldShares" "$SMB_SHARES"; else rm -f -- "$SMB_SHARES"; fi
        [[ -z $oldConf ]] || installFile "$oldConf" "$conf"
        [[ -z $SMB_COPY ]] || rm -f -- "$SMB_COPY"
        reloadSamba || printf 'Error: Samba does not reload with the old configuration too.\n' >&2
        die "The change of Samba failed. The old configuration is back."
    fi
    trap 'exit 1' HUP INT TERM
}

# Every value that an administrator can set as a default in [global] and that
# would open the share is written out, so [global] cannot change it.
renderSmb() {
    local name="$1" path="$2" users="$3" networks="$4"
    printf '[%s]\n' "$name"
    printf '    path = %s\n' "$path"
    printf '    read only = yes\n    write list =\n    admin users =\n    printable = no\n'
    printf '    follow symlinks = no\n    wide links = no\n'
    if [[ -n $users ]]; then
        printf '    guest ok = no\n    guest only = no\n    force user =\n    force group =\n    valid users = %s\n' "$users"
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
    local name="$1" path="$2" users="$3" networks="$4" new dump value
    checkOwnFile "$SMB_SHARES"
    dump=$(testparm -s "$SMB_CONF" 2>/dev/null </dev/null) ||
        die "testparm finds an error in $SMB_CONF. Correct that first. Nothing was changed."
    if sed -n 's/^\[\(.*\)\]$/\1/p' <<< "$dump" | hasName "$name"; then
        die "Samba already has a share with the name '$name'."
    fi
    tempFor "$SMB_SHARES"; new="$REPLY"
    {
        printf '%s\n' "$HEADER"
        [[ ! -f $SMB_SHARES ]] || sed -e 1d -e '/^\[global\]$/d' "$SMB_SHARES"
        renderSmb "$name" "$path" "$users" "$networks"
        # A line that somebody adds to smb.conf after the include line would
        # belong to the last share here. This makes it a global line.
        printf '[global]\n'
    } > "$new" || die "Could not write $new. Nothing was changed."
    applySmb "$new" "$name" "$path"

    printf 'Added the SMB share %s for %s, read-only.\n' "$name" "$path"
    [[ -z $SMB_COPY ]] || printf 'One include line was added to %s. The file before the change: %s\n' "$SMB_CONF" "$SMB_COPY"
    [[ $SAMBA_STOPPED -eq 0 ]] || note "Samba does not run. Start it and enable it at boot (the service is smbd, smb or samba)."
    if [[ -n $users ]]; then
        note "Each user needs a Samba password. Set it with: smbpasswd -a <user>. A user of a Windows domain does not."
    else
        note "Current Windows versions refuse a guest share by default. Use --users for them."
        value=$(testparm -s --parameter-name='map to guest' "$SMB_CONF" 2>/dev/null </dev/null)
        [[ ${value,,} != never ]] ||
            note "Samba refuses an unknown user now ('map to guest' is Never). Set 'map to guest = Bad User' in [global] of $SMB_CONF for guests."
    fi
    if [[ $(getenforce 2>/dev/null) == Enforcing && $(getsebool samba_export_all_ro 2>/dev/null) != *"on" ]]; then
        note "SELinux can block Samba here. To let Samba read all files: setsebool -P samba_export_all_ro on"
    fi
    note "If a firewall runs on this server, open TCP port 445."
}

# --- NFS -----------------------------------------------------------------------

# Put the new text of $NFS_SHARES, file $1, in place and reload. An empty $1
# removes the file. On a failure the old file comes back and the script ends.
applyNfs() {
    local new="$1" old="" ok=1
    if [[ -f $NFS_SHARES ]]; then
        tempFor "$NFS_SHARES"; old="$REPLY"
        cp -p "$NFS_SHARES" "$old" || die "Could not copy $NFS_SHARES. Nothing was changed."
    fi
    trap '' HUP INT TERM
    if [[ -n $new ]]; then
        chmod 644 "$new" && installFile "$new" "$NFS_SHARES" || ok=0
    else
        rm -f -- "$NFS_SHARES" || ok=0
    fi
    [[ $ok -eq 1 ]] && { exportfs -ra || ok=0; }
    if [[ $ok -eq 0 ]]; then
        if [[ -n $old ]]; then installFile "$old" "$NFS_SHARES"; else rm -f -- "$NFS_SHARES"; fi
        exportfs -ra || printf 'Error: exportfs fails with the old configuration too.\n' >&2
        die "The change of the NFS exports failed. The old configuration is back."
    fi
    trap 'exit 1' HUP INT TERM
}

# The first free fsid from 1000 up. FOG has 0 and 1, and the installer gives
# the storage pools the first free ones from 2 up.
freeFsid() {
    local used id=1000
    used=" $(cat "$NFS_CONF" "${NFS_SHARES%/*}"/*.exports "${NFS_SHARES%/*}"/*.inactive 2>/dev/null |
        grep -oE 'fsid=[0-9]+' | cut -d= -f2 | tr '\n' ' ')"
    while [[ $used == *" $id "* ]]; do ((id += 1)); done
    printf '%s' "$id"
}

addNfs() {
    local name="$1" path="$2" networks="$3" new file other opts net line uid gid
    checkOwnFile "$NFS_SHARES"
    # Two lines for one folder: exportfs would mix the options of the two.
    for file in "$NFS_CONF" "${NFS_SHARES%/*}"/*.exports; do
        [[ -f $file ]] || continue
        while IFS= read -r other; do
            [[ ! $other -ef $path ]] || die "$file already exports $path over NFS."
        done < <(awk '/^[ \t]*"/ { split($0, q, "\""); print q[2]; next }
            /^[ \t]*\// { p = $1; gsub(/\\040/, " ", p); print p }' "$file")
    done
    uid=$(id -u "$NOBODY") && gid=$(id -g "$NOBODY") || die "This server has no account '$NOBODY'."
    # subtree_check: without it a client can guess its way to files of the same
    # file system outside the folder. See exports(5).
    opts="ro,sync,subtree_check,root_squash,all_squash,anonuid=$uid,anongid=$gid,fsid=$(freeFsid)"
    line="${path// /\\040}"
    for net in $networks; do line+=" $net($opts)"; done
    mkdir -p "${NFS_SHARES%/*}" || die "Could not create ${NFS_SHARES%/*}."
    tempFor "$NFS_SHARES"; new="$REPLY"
    {
        if [[ -f $NFS_SHARES ]]; then cat "$NFS_SHARES"; else printf '%s\n' "$HEADER"; fi
        printf '# share: %s\n%s\n' "$name" "$line"
    } > "$new" || die "Could not write $new. Nothing was changed."
    applyNfs "$new"

    printf 'Added the NFS share %s for %s, read-only.\n' "$name" "$path"
    note "Mount it on a client with: mount -t nfs -o vers=3 <this server>:$(printf '%q' "$path") /mnt"
    note "NFS clients use the path, not the name. The name is for 'list' and 'remove'."
    note "If a firewall runs on this server, open port 2049. NFS version 3 also needs ports 111 and 20048."
}

# --- the commands ----------------------------------------------------------------

cmdAdd() {
    local type="${1:-}" name="${2:-}" path="${3:-}" users="" guest=0 networks="" mode
    [[ $type == smb || $type == nfs ]] || die "Say 'add smb' or 'add nfs'. See --help."
    [[ $# -ge 3 ]] || die "'add $type' needs a name and a folder. See --help."
    shift 3
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --users)
                [[ $# -ge 2 && -z $users ]] || die "Give --users one time, with a value."
                parseUsers "$2"; users="$REPLY"; shift 2 ;;
            --guest) guest=1; shift ;;
            --network)
                [[ $# -ge 2 ]] || die "--network needs a value."
                checkNetwork "$2"; networks+="${networks:+ }$2"; shift 2 ;;
            *) die "Unknown option: $(printf '%q' "$1"). See --help." ;;
        esac
    done
    checkName "$name"
    if [[ $type == smb ]]; then
        [[ -n $users || $guest -eq 1 ]] || die "An SMB share needs --users or --guest."
        [[ -z $users || $guest -eq 0 ]] || die "Use --users or --guest, not the two together."
        [[ $guest -eq 0 ]] || id -u "$NOBODY" >/dev/null 2>&1 || die "This server has no account '$NOBODY'."
    else
        [[ -z $users && $guest -eq 0 ]] || die "NFS has no sign-in. Use --network, not --users or --guest."
        [[ -n $networks ]] || die "An NFS share needs --network."
    fi
    requireServer "$type"
    takeLock
    checkFolder "$path"; path="$REPLY"
    if { smbNames; nfsNames; } | hasName "$name"; then
        die "There is already a share with the name '$name'."
    fi
    if [[ $type == smb ]]; then
        addSmb "$name" "$path" "$users" "$networks"
    else
        addNfs "$name" "$path" "$networks"
    fi
    mode=$(stat -c %a "$path")
    if [[ -z $users && $(( ${mode: -1} & 5 )) -ne 5 ]]; then
        note "The clients read as the account '$NOBODY', and $path is not open to all accounts. They will see nothing until its mode allows it."
    fi
    if [[ $IN_STORE -eq 1 ]]; then
        printf '\nWARNING: %s is in the image store of FOG.\n' "$path"
        printf 'FOG exports the image store read-only over NFS to every address. Each computer\n'
        printf 'that reaches this server can read this folder there, whatever --users or\n'
        printf -- '--network says. Do not put private files in it.\n'
    fi
}

cmdList() {
    local out
    checkOwnFile "$SMB_SHARES"
    checkOwnFile "$NFS_SHARES"
    out=$(
        [[ ! -f $SMB_SHARES ]] || awk '
            function show() { if (name != "" && name != "global") printf "smb  %s  %s  %s%s\n", name, path, who, net }
            /^\[/ { show(); name = substr($0, 2, length($0) - 2); path = who = net = ""; next }
            { v = $0; sub(/^[^=]*= ?/, "", v) }
            /^ *path =/ { path = v }
            /^ *guest ok = yes/ { who = "guest" }
            /^ *valid users = ./ { who = "users: " v }
            /^ *hosts allow =/ { net = "  networks: " v }
            END { show() }' "$SMB_SHARES"
        [[ ! -f $NFS_SHARES ]] || awk '
            /^# share: / { name = substr($0, 10); next }
            /^\// {
                path = $1; gsub(/\\040/, " ", path); net = ""
                for (i = 2; i <= NF; i++) { n = $i; sub(/\(.*/, "", n); net = net (net == "" ? "" : ", ") n }
                printf "nfs  %s  %s  networks: %s\n", name, path, net
            }' "$NFS_SHARES"
    )
    if [[ -n $out ]]; then printf '%s\n' "$out"; else echo "There are no shares."; fi
}

cmdRemove() {
    local name="${1:-}" new=""
    [[ $# -eq 1 ]] || die "'remove' needs one name. See --help."
    checkName "$name"
    takeLock
    checkOwnFile "$SMB_SHARES"
    checkOwnFile "$NFS_SHARES"
    if smbNames | hasName "$name"; then
        requireServer smb
        # The last share takes the file and the include line with it. When the
        # include line is the administrator's own, the empty file stays.
        if [[ $(smbNames | wc -l) -gt 1 ]] || { hasAnyInclude "$SMB_CONF" && ! hasOurInclude "$SMB_CONF"; }; then
            tempFor "$SMB_SHARES"; new="$REPLY"
            smbWithout "$name" > "$new" || die "Could not write $new. Nothing was changed."
        fi
        applySmb "$new"
        # A reload does not end a connection that is open.
        if [[ $SAMBA_STOPPED -eq 0 ]] && ! smbcontrol smbd close-share "$name" >/dev/null 2>&1; then
            note "A client that is connected now can keep its connection. To end it, restart Samba."
        fi
    elif nfsNames | hasName "$name"; then
        requireServer nfs
        if [[ $(nfsNames | wc -l) -gt 1 ]]; then
            tempFor "$NFS_SHARES"; new="$REPLY"
            nfsWithout "$name" > "$new" || die "Could not write $new. Nothing was changed."
        fi
        applyNfs "$new"
    else
        die "This script made no share with the name '$name'. See 'list'."
    fi
    printf 'Removed the share %s. The folder and its files are still there.\n' "$name"
}

# For lib/common/uninstall.sh: take both files and the include line out. Samba
# and NFS can be gone by now, so a failed reload does not stop it. Prints each
# file that it cannot remove, and then returns 1.
removeAllShares() {
    local conf new st=0
    if [[ -f $SMB_CONF ]] && hasOurInclude "$SMB_CONF"; then
        conf=$(readlink -f "$SMB_CONF")
        if new=$(mktemp "$conf.tmp.XXXXXX") && cp -p "$conf" "$new" &&
            smbConfWithout "$conf" > "$new" && installFile "$new" "$conf"; then
            :
        else
            [[ -z $new ]] || rm -f -- "$new"
            printf 'Could not take the include line out of %s\n' "$SMB_CONF"
            st=1
        fi
    fi
    if isOwnFile "$SMB_SHARES"; then
        rm -f -- "$SMB_SHARES" || { printf 'Could not remove %s\n' "$SMB_SHARES"; st=1; }
        reloadSamba >/dev/null 2>&1
    fi
    if isOwnFile "$NFS_SHARES"; then
        rm -f -- "$NFS_SHARES" || { printf 'Could not remove %s\n' "$NFS_SHARES"; st=1; }
        command -v exportfs >/dev/null 2>&1 && exportfs -ra >/dev/null 2>&1
    fi
    return $st
}

main() {
    case "${1:-}" in
        -h|--help|help) usage; exit 0 ;;
        add|list|remove) ;;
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
        list) [[ $# -eq 0 ]] || die "'list' takes no argument."; cmdList ;;
        remove) cmdRemove "$@" ;;
    esac
}

[[ ${BASH_SOURCE[0]} != "$0" ]] || main "$@"
