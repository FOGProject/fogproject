#  FOG is a computer imaging solution.
#  Copyright (C) 2007  Chuck Syperski & Jian Zhang
#
#   This program is free software: you can redistribute it and/or modify
#   it under the terms of the GNU General Public License as published by
#   the Free Software Foundation, either version 3 of the License, or
#   any later version.
#
#   This program is distributed in the hope that it will be useful,
#   but WITHOUT ANY WARRANTY; without even the implied warranty of
#   MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
#   GNU General Public License for more details.
#
#   You should have received a copy of the GNU General Public License
#   along with this program.  If not, see <http://www.gnu.org/licenses/>.
#
# FOG uninstaller.
#
# --uninstall was advertised in the usage text for years while its handler was
# a bare `exit 0`. This implements it.
#
# The governing rule is: remove what FOG installed, keep what FOG stored.
# Everything FOG owns outright goes unconditionally. Data -- the database,
# images, snapins, the PKI tree, the Linux account -- survives unless explicitly
# purged, so an accidental uninstall is recoverable by reinstalling over the
# surviving data. That doubles as a genuinely useful "rebuild the server, keep
# my hosts" path.
#
# The PKI tree deserves specific mention: losing .fogCA.key/.fogCA.pem
# permanently breaks every deployed fog-client and every PXE binary pinned to
# that CA -- there is no recovery short of reinstalling every client by hand.
# Its certificate lived in $fogprogramdir/snapins/ssl/CA until #2336, so a naive
# `rm -rf $fogprogramdir` destroyed it as a side effect, and so did
# --purge-snapins. It lives in the PKI tree now, $(_pkiRootPath), normally
# /etc/fog/pki, with every other FOG CA and key. A plain uninstall keeps that
# whole tree, also when the rest of /etc/fog is removed (_removeEtcFog). Only
# --purge-ssl removes it. $fogprogramdir is still never removed wholesale; its
# subdirectories are removed individually and snapins/ is left behind unless
# purged.
#
# Packages (mariadb, nginx, nfs-kernel-server, php-*) are never touched. They
# are routinely shared with other workloads and the installer does not record
# which it installed versus found already present.

# Files FOG replaces wholesale rather than appending to (exports, vsftpd.conf,
# dhcpd.conf, and on some distros the webserver config). The installer moves
# the incumbent to "<file>.<timestamp>" before writing its own version, so the
# genuine pre-FOG original is the OLDEST such backup -- newer ones are just
# FOG's own previous versions. Restore that, and set the current FOG version
# aside rather than deleting it, so nothing is destroyed outright.
restorePreFogConfig() {
    local target="$1" oldest
    [[ -z $target || ! -f $target ]] && return 0
    # "[0-9]*" skips <file>.fog-migrate.<timestamp>, the backup made when the
    # installer strips FOG's lines from an admin's exports file. That copy is
    # not pre-FOG: it can hold FOG's lines and the admin's later edits.
    oldest=$(ls -1 "${target}".[0-9]* 2>/dev/null | sort -t. -k2 -n | head -1)
    if [[ -z $oldest ]]; then
        echo "     ! no pre-FOG backup for ${target}, leaving it as-is"
        return 0
    fi
    mv -f "$target" "${target}.fog-uninstall.${timestamp}" >>$error_log 2>&1
    cp -a "$oldest" "$target" >>$error_log 2>&1
    echo "     restored ${target} from $(basename $oldest)"
}

# Remove the dnsmasq engine: FOG's own fog-dnsmasq service, its config (and the
# backups next to it) and its lease directory. There is nothing to restore: the
# config never replaced a pre-FOG file, because the distro's dnsmasq config and
# service were never touched. Only fog-dnsmasq is named here, never "dnsmasq".
removeDnsmasqEngine() {
    # These come from the distro config, which --uninstall loads before it gets here.
    local svc="$dnsmasqservice" target="$dnsmasqconfig"
    local unit="$dnsmasqunit" initscript="$dnsmasqinit"
    [[ -e $unit || -e $initscript || -e $target ]] || return 0
    # installfog.sh sources functions.sh before this file.
    _stopDhcpService "$svc"
    rm -f "$unit" "$initscript" "$target" "${target}".[0-9]* >>$error_log 2>&1
    [[ -n $dnsmasqleasedir ]] && rm -rf "$dnsmasqleasedir" >>$error_log 2>&1
    [[ $systemctl == yes ]] && systemctl daemon-reload >>$error_log 2>&1
    echo "     removed the fog-dnsmasq service and ${target}"
    return 0
}

# Print a path only if it exists, so the confirmation list reflects reality
# rather than everything the installer could ever have created.
_ifPresent() {
    local p="$1" label="$2"
    [[ -z $p ]] && return 0
    [[ -e $p || -L $p ]] && echo "     ${label:-$p}"
}

# --purge-ssl removes the whole PKI tree, $(_pkiRootPath): every zone's CA
# certificates and private keys, the leaves and the client compat links (#2336).
# A reinstall then mints a fresh root. Removing only the certificates would
# leave the root key, and the next install would stop rather than mint over it.
# Also removed:
#
#  - the $fogprogramdir/pki compat symlink. Only the link: rm never follows it.
#    A REAL $fogprogramdir/pki directory (a tree the installer has not moved
#    to /etc/fog/pki yet) goes too: the next install would move it back, and
#    the old root with it.
#  - an admin's -c/--ssl-path directory, as before.
#  - $snapindir/ssl, if an install from before #2336 still has it.
#
# ${PKI_root_dir} and ${PKI_client_cert_dir} are the admin's to set, so every
# path this removes passes _purgeSslCheck first. uninstallFOG runs the same
# check before it removes anything, so a refusal never leaves a half-done
# uninstall; this runs it again before the removals. Both work from the one
# list _purgeSslTargets makes, so the check covers exactly what is removed.
_purgeSslCA() {
    local st=0 targets kind path
    targets="$(_purgeSslTargets)"
    _purgeSslCheck "$targets" || return 1
    while IFS=$'\t' read -r kind path; do
        [[ -n $kind && -n $path ]] || continue
        if [[ $kind == link ]]; then
            rm -f "$path" >>$error_log 2>&1 || st=1
        else
            rm -rf "$path" >>$error_log 2>&1 || st=1
        fi
    done <<< "$targets"
    return $st
}

# Every path --purge-ssl removes, one per line as "<kind><TAB><path>":
#
#   cdir     an admin's -c/--ssl-path directory. Asked first: either
#            spelling of the client zone is inside the tree.
#   tree     the PKI tree, $(_pkiRootPath), unless it is already gone. An
#            empty path is listed, so the check refuses it.
#   link     the $fogprogramdir/pki compat symlink. Only the link goes.
#   progpki  a REAL $fogprogramdir/pki directory, a tree not yet moved.
#   legacy   $snapindir/ssl, from an install before #2336.
_purgeSslTargets() {
    local tree progpki
    tree="$(_pkiRootPath)"
    progpki="${fogprogramdir%/}/pki"
    if ! _isClientZoneDir && [[ -n ${PKI_client_cert_dir} ]]; then
        printf 'cdir\t%s\n' "${PKI_client_cert_dir}"
    fi
    if [[ -z $tree || -e $tree || -L $tree ]]; then
        printf 'tree\t%s\n' "$tree"
    fi
    if [[ -L $progpki ]]; then
        printf 'link\t%s\n' "$progpki"
    elif [[ -d $progpki ]]; then
        printf 'progpki\t%s\n' "$progpki"
    fi
    if [[ -d "$(_snapinSslDir)" ]]; then
        printf 'legacy\t%s\n' "$(_snapinSslDir)"
    fi
}

# Check the --purge-ssl targets, $1 (default: _purgeSslTargets now), before
# any of them is removed. Prints the reason and returns 1 on the first
# refusal. A link is removed as a link, and legacy is always $snapindir/ssl,
# so neither needs a check.
_purgeSslCheck() {
    local targets kind path
    targets="${1-$(_purgeSslTargets)}"
    while IFS=$'\t' read -r kind path; do
        case $kind in
            tree) _pkiTreeRemovable "$path" allow-etc-fog || return 1 ;;
            progpki) _pkiTreeRemovable "$path" || return 1 ;;
            cdir) _purgePathSafe "$path" "the -c/--ssl-path directory" || return 1 ;;
        esac
    done <<< "$targets"
    return 0
}

# Whether $1 is a path --purge-ssl may remove at all. $2 names it in the
# message. Prints one line and returns 1 when it is:
#
#  - empty, or /, /etc, /opt, /usr, /var, /home, or $fogprogramdir;
#  - an ancestor of /etc/fog or of $fogprogramdir;
#  - /etc/fog itself, unless $3 is allow-etc-fog (the tree may BE /etc/fog).
_purgePathSafe() {
    local p="${1%/}" what="$2" r d prog etcfog
    if [[ -z $p ]]; then
        echo " * Refusing to remove ${what}: its path is empty or /."
        return 1
    fi
    r="$(readlink -m "$p")"
    prog="$(readlink -m "${fogprogramdir:-/opt/fog}")"
    etcfog="$(readlink -m /etc/fog)"
    for d in / /etc /opt /usr /var /home "$prog"; do
        if [[ $r == "$d" ]]; then
            echo " * Refusing to remove ${p} as ${what}: it is ${d}."
            return 1
        fi
    done
    for d in "$etcfog" "$prog"; do
        if [[ $d == "$r"/* ]]; then
            echo " * Refusing to remove ${p} as ${what}: it holds ${d}."
            return 1
        fi
    done
    if [[ $r == "$etcfog" && $3 != allow-etc-fog ]]; then
        echo " * Refusing to remove ${p} as ${what}: it is /etc/fog."
        return 1
    fi
    return 0
}

# Whether $1 is a path --purge-ssl may remove as a PKI tree: _purgePathSafe,
# and it must have a root/ directory, or it is not a FOG PKI tree. $2 is
# passed on (allow-etc-fog).
_pkiTreeRemovable() {
    _purgePathSafe "$1" "the PKI tree" "$2" || return 1
    if [[ ! -d "$(readlink -m "${1%/}")/root" ]]; then
        echo " * Refusing to remove ${1%/}: it has no root/ directory, so it is not a FOG PKI tree."
        return 1
    fi
    return 0
}

# Where the PKI tree, $(_pkiRootPath), is relative to $1 (/etc/fog): 0 inside
# it, 2 equal to it, 1 neither. By the paths as written and by the paths fully
# resolved, so a symlinked /etc/fog gives the same answer both ways. The plan
# and _removeEtcFog both ask this, so they cannot disagree.
_pkiTreeInEtcFog() {
    local etc="${1%/}" tree rt re
    tree="$(_pkiRootPath)"
    [[ -n $tree && -n $etc ]] || return 1
    rt="$(readlink -m "$tree")"
    re="$(readlink -m "$etc")"
    [[ $tree == "$etc" || $rt == "$re" ]] && return 2
    [[ $tree == "$etc"/* || $rt == "$re"/* ]] && return 0
    return 1
}

# Remove $1, /etc/fog, except the PKI tree, $(_pkiRootPath), which normally
# lives inside it as /etc/fog/pki (#2336). The tree holds the root CA every
# fog-client pinned, so a plain uninstall keeps it, and a reinstall picks the
# same root back up. Everything else in /etc/fog goes, as before. When the
# tree IS /etc/fog, nothing in it is removed.
#
# A symlinked /etc/fog (1.5 made one) is removed as a link, as before, unless
# the tree is reached through it: then the link stays too.
_removeEtcFog() {
    local etc="${1%/}" keep where
    keep="$(_pkiRootPath)"
    _pkiTreeInEtcFog "$etc"
    where=$?
    [[ $where -eq 2 ]] && return 0
    if [[ -L $etc ]]; then
        [[ $where -eq 0 ]] && return 0
        rm -f "$etc" >>$error_log 2>&1
        return
    fi
    [[ -d $etc ]] || return 0
    if [[ $where -ne 0 ]]; then
        rm -rf "$etc" >>$error_log 2>&1
        return
    fi
    # By the paths as written when that is how the tree is inside, so a
    # symlinked pki/ is kept as the link; otherwise by the resolved paths.
    if [[ $keep == "$etc"/* ]]; then
        _removeAllBut "$etc" "$keep"
    else
        _removeAllBut "$(readlink -m "$etc")" "$(readlink -m "$keep")"
    fi
}
# Remove every entry of directory $1 except path $2 and the directories that
# lead to it. rm -rf on a symlink removes the link, never its target.
_removeAllBut() {
    local dir="$1" keep="$2" e st=0
    for e in "$dir"/* "$dir"/.[!.]* "$dir"/..?*; do
        [[ -e $e || -L $e ]] || continue
        if [[ $e == "$keep" ]]; then
            continue
        elif [[ $keep == "$e"/* && -d $e && ! -L $e ]]; then
            _removeAllBut "$e" "$keep" || st=1
        else
            rm -rf "$e" >>$error_log 2>&1 || st=1
        fi
    done
    return $st
}

# The SMB and NFS shares that an administrator made with bin/fog-share.sh
# (#3808). That script knows its files, so it names and removes them. It is
# sourced in a subshell: it sets -u and has names of its own.
_fogShareScript="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../bin" 2>/dev/null && pwd)/fog-share.sh"
# Print the script to use. The one in the checkout has the version of this file.
# The copy that the installer made (#3817) is for a checkout without it.
_fogShareSource() {
    local f
    for f in "$_fogShareScript" "$fogprogramdir/bin/fog-share"; do
        [[ -r $f ]] && echo "$f" && return 0
    done
    return 1
}
_fogShareFiles() {
    local script
    script=$(_fogShareSource) || return 0
    (
        . "$script"
        [[ -f $SMB_SHARES ]] && echo "     $SMB_SHARES, and its include line in $SMB_CONF"
        [[ -f $NFS_SHARES ]] && echo "     $NFS_SHARES"
        offFiles | sed 's/^/     /'
    )
}
# The copies of the Samba configuration from before the first share. They are the
# administrator's configuration, so the uninstaller only names them.
_fogShareCopies() {
    local script
    script=$(_fogShareSource) || return 0
    (
        . "$script"
        copies=$(smbCopies)
        [[ -z $copies ]] && return 0
        echo "   The following will be LEFT in place:"
        echo
        echo "$copies" | sed 's/^ */     /'
        echo
    )
}
_removeFogShares() {
    local script st
    script=$(_fogShareSource) || return 0
    # Shown after the step, so it does not land in the middle of its line.
    fogShareText=$( . "$script"; removeAllShares 2>&1)
    st=$?
    [[ -z $fogShareText ]] || echo "$fogShareText" >>$error_log
    if [[ -n $fogprogramdir ]]; then
        rm -f "$fogprogramdir/bin/fog-share" >>$error_log 2>&1 || st=1
        # Only when it is empty: a master has more commands there.
        rmdir "$fogprogramdir/bin" >/dev/null 2>&1
    fi
    return $st
}

# The authorized_keys file with the line of the pool read key (#3995).
_poolReadKeysFile() {
    local file
    file="$(getent passwd "${SVC_user}" | cut -d: -f6)/.ssh/authorized_keys"
    grep -q '/bin/fog-pool-read"' "$file" 2>/dev/null && echo "$file"
    return 0
}
# The line first: without it the key cannot sign in. A line that stays does not
# stop the uninstall, because the script that it starts is gone. $poolReadLeft
# then names its file. fog-image-move (#3128) is the other program that the
# storage account runs, and it goes here too.
_removePoolRead() {
    local file
    poolReadLeft=""
    file=$(_poolReadKeysFile)
    if [[ -n $file ]]; then
        _writePoolReadLine "${file%/.ssh/authorized_keys}" "" || poolReadLeft="$file"
    fi
    rm -f "$fogprogramdir/bin/fog-pool-read" "$fogprogramdir/bin/fog-image-move" >>$error_log 2>&1
}

# Print the exports files of the additional image storage pools, one per line:
# the active file, and the copy that suspendManagedStoragePoolExports sets
# aside. Only a file that the installer wrote: an administrator can manage the
# pool exports by hand, under the same name.
_fogPoolExports() {
    local f suffix
    for suffix in pools pools-v4; do
        f="${nfsfogexports%.exports}-$suffix.exports"
        _installerOwnsPoolExports "$f" && echo "$f"
        _installerOwnsPoolExports "$f.inactive" && echo "$f.inactive"
        if [[ $suffix == pools-v4 && -L $f ]] && _installerOwnsPoolAliasLink "$f"; then
            echo "$f"
        fi
    done
    return 0
}

# Make a running NFS server drop the exports whose files are gone. exportfs
# also answers non-zero for a fault in an export that is not FOG's, so a
# failure goes to the log and never stops the uninstall.
_applyExports() {
    command -v exportfs >/dev/null 2>&1 || return 0
    exportfs -ra >>$error_log 2>&1 ||
        echo "exportfs -ra failed. Restart the NFS server to end FOG's exports." >>$error_log
    return 0
}

uninstallFOG() {
    local reply st plan_db plan_images plan_snapins plan_ssl plan_user treeWhere poolExports
    # A storage node uses the database of the main server. It has no right to
    # dump that database, and it must never drop it (#3971).
    local onNode=0 dbWhere=""
    [[ ${FOG_install_type} == [Ss] ]] && onNode=1 && dbWhere=" (on the main server)"

    # Without .fogsettings we cannot know where anything was put -- which
    # docroot, which storage location, which database. Guessing here would mean
    # deleting paths that may belong to something else entirely.
    if [[ ! -f $fogprogramdir/.fogsettings ]]; then
        echo
        echo " * No FOG installation found."
        echo "   Expected $fogprogramdir/.fogsettings, which records what this"
        echo "   install created. Without it there is nothing safe to remove."
        echo "   If FOG lives elsewhere, pass --fogprogramdir </path>."
        echo
        exit 1
    fi

    [[ -z $webdirdest ]] && webdirdest="${WEB_docroot}fog/"
    # Where the PKI tree is relative to /etc/fog, asked once for the plan.
    _pkiTreeInEtcFog /etc/fog
    treeWhere=$?

    echo
    echo "  ##################################################################"
    echo "  #                        FOG UNINSTALLER                          #"
    echo "  ##################################################################"
    echo
    echo "   The following will be REMOVED:"
    echo
    echo "     FOG services: $serviceList"
    _ifPresent "$servicedst"
    _ifPresent "$servicelogs"
    _ifPresent "$fogprogramdir/cache"
    _ifPresent "$fogprogramdir/reporting"
    _ifPresent "$fogprogramdir/utils"
    _ifPresent "$fogprogramdir/lib"
    _ifPresent "$fogprogramdir/lib/web" "$fogprogramdir/lib/web (the code of the root services, with the database password)"
    _ifPresent "$fogprogramdir/php.loc"
    _ifPresent "$fogprogramdir/.fogsettings"
    _ifPresent "$fogprogramdir/.fogsettings.pub"
    _ifPresent "$fogprogramdir/.fognetwork"
    _ifPresent "$fogprogramdir/.fognetwork.pub"
    _ifPresent "$fogprogramdir/.fogreservations"
    _ifPresent "$fogprogramdir/.fogreservations.bak"
    _ifPresent "$fogprogramdir/.fogdnsrecords"
    _ifPresent "$fogprogramdir/.fogdnsrecords.bak"
    _ifPresent "$fogprogramdir/.fogscopes"
    _ifPresent "$fogprogramdir/.fogscopes.bak"
    _ifPresent "$webdirdest"
    case $treeWhere in
        0) _ifPresent "/etc/fog" "/etc/fog, except the PKI tree $(_pkiRootPath)" ;;
        2) ;;
        *) _ifPresent "/etc/fog" ;;
    esac
    _ifPresent "/var/log/fog"
    _ifPresent "/etc/cron.d/fog_reporting"
    _ifPresent "/etc/systemd/system/fog-cert-renew.service"
    _ifPresent "/etc/systemd/system/fog-cert-renew.timer"
    _ifPresent "/etc/periodic/daily/fog-cert-renew"
    _ifPresent "/etc/cron.daily/fog-cert-renew"
    _ifPresent "/etc/nfs.conf.d/fog-nfs.conf"
    _ifPresent "/usr/etc/nfs.conf.d/fog-nfs.conf"
    _ifPresent "$nfsfogexports"
    _fogPoolExports | sed 's/^/     /'
    _fogShareFiles
    _ifPresent "$fogprogramdir/bin/fog-share"
    _ifPresent "$fogprogramdir/bin/fog-pool-read"
    _ifPresent "$fogprogramdir/bin/fog-image-move"
    _poolReadKeysFile | sed 's/^/     the fog-pool-read line in /'
    # $etcconf is FOG's own vhost on most distros (fog.conf / 001-fog.conf) but
    # on Alpine it is /etc/nginx/http.d/default.conf -- the distro's default
    # config. Deleting that would leave nginx with no server block at all, so
    # anything not named for FOG gets restored instead of removed.
    case $(basename "$etcconf" 2>/dev/null) in
        fog.conf|001-fog.conf)
            _ifPresent "$etcconf"
            _ifPresent "$(_fogVhostLink "$etcconf")"
            ;;
    esac
    [[ -n $tftpdirdst && -d $tftpdirdst ]] && echo "     contents of $tftpdirdst (PXE binaries and boot menus)"
    echo
    echo "   The following will be RESTORED to their pre-FOG state:"
    echo
    echo "     $nfsconfig, $ftpconfig${dhcpconfig:+, $dhcpconfig}"
    case $(basename "$etcconf" 2>/dev/null) in
        fog.conf|001-fog.conf) ;;
        *) [[ -n $etcconf ]] && echo "     $etcconf" ;;
    esac
    echo "     (the current versions are kept as <file>.fog-uninstall.$timestamp)"
    echo
    _fogShareCopies

    plan_db="KEPT"; plan_images="KEPT"; plan_snapins="KEPT"
    plan_ssl="KEPT"; plan_user="KEPT"
    # Never on a storage node: --purge-db is refused there, below.
    [[ $purgedb == 1 && $onNode -eq 0 ]] && plan_db="DROPPED"
    [[ $purgeimages == 1 ]] && plan_images="DELETED"
    [[ $purgesnapins == 1 ]] && plan_snapins="DELETED"
    [[ $purgessl == 1 ]] && plan_ssl="DELETED"
    [[ $purgeuser == 1 ]] && plan_user="DELETED"

    echo "   Your data:"
    echo
    printf '     %-42s %s\n' "database '${DB_name}'" "${plan_db}${dbWhere}"
    printf '     %-42s %s\n' "images in ${STORAGE_image_share_path}" "$plan_images"
    printf '     %-42s %s\n' "snapins in $snapindir" "$plan_snapins"
    printf '     %-42s %s\n' "PKI tree in $(_pkiRootPath)" "$plan_ssl"
    printf '     %-42s %s\n' "Linux account '${SVC_user}'" "$plan_user"
    echo
    echo "   The PKI tree holds every CA certificate and key."
    if [[ $treeWhere -eq 2 && $plan_ssl == KEPT ]]; then
        echo "   /etc/fog is the PKI tree, so /etc/fog is kept whole."
    fi
    echo
    if [[ $plan_ssl == DELETED ]]; then
        echo "   ** Removing the PKI tree permanently breaks every deployed"
        echo "   ** fog-client and every PXE binary signed against it. There"
        echo "   ** is no recovery; each client must be reinstalled by hand."
        echo
    fi
    echo "   Packages (webserver, database, NFS, PHP) are NOT removed."
    echo

    # Before anything is removed, and before a dry run ends: a path --purge-ssl
    # must not remove stops the uninstall here, not halfway through.
    if [[ $purgessl == 1 ]] && ! _purgeSslCheck; then
        echo "   --purge-ssl cannot remove that path, so nothing was changed."
        echo
        exit 1
    fi
    # The same for --purge-db on a storage node. --purge-all sets it too.
    if [[ $purgedb == 1 && $onNode -eq 1 ]]; then
        echo " * Refusing --purge-db: a storage node cannot remove the database of the main server."
        echo "   Use the other --purge-* options. Nothing was changed."
        echo
        exit 1
    fi

    if [[ $uninstalldryrun == 1 ]]; then
        echo " * Dry run, nothing was changed."
        echo
        exit 0
    fi

    # -Y/--autoaccept deliberately does NOT satisfy this. That flag is already
    # embedded in plenty of people's install automation, and it must never be
    # enough to trigger a destructive uninstall by accident. --force exists for
    # automation that genuinely means it.
    if [[ $uninstallforce != 1 ]]; then
        # NOT ${NET_hostname} raw. That key is allowed to be empty -- an install
        # done on a server with no hostname records one, and it is carried
        # forward by every upgrade -- and an empty value turns this guard inside
        # out: it asks the admin to type nothing, and `$reply != ""` then makes a
        # bare Enter the answer that PROCEEDS with a destructive uninstall.
        #
        # _certLeafName() is the same name the certificate and vhost carry, so
        # what is asked for is still what the admin sees on this server, and it
        # can never be empty.
        local confirmname
        confirmname=$(_certLeafName)
        echo "   Type this server's hostname (${confirmname}) to proceed, anything else to abort."
        echo
        read -r -p "   > " reply
        if [[ $reply != "$confirmname" ]]; then
            echo
            echo " * Aborted, nothing was changed."
            echo
            exit 0
        fi
        echo
    fi

    local aliasName aliasPrefix
    if ! aliasName=$(_storagePoolAliasName); then
        echo 'FOG uninstall could not determine the reserved storage pool alias name.' >&2
        exit 1
    fi
    aliasPrefix="${STORAGE_image_share_path%/}/$aliasName"
    local -a aliasPaths=("$aliasPrefix"*)
    if [[ -d /etc/fog/storage-pool-aliases || -e ${aliasPaths[0]} ]]; then
        if ! _removePoolAliases "$aliasPrefix"; then
            echo 'FOG uninstall stopped before deleting image data. Resolve the NFS pool alias mount error and retry.' >&2
            exit 1
        fi
    fi

    # Always dump the database first, whatever the purge flags say. It is cheap
    # next to the cost of being wrong, and it is the only part of this that
    # cannot be reconstructed from the FOG sources. A storage node has no
    # database of its own to dump.
    dots "Backing up database"
    if [[ $onNode -eq 1 ]]; then
        echo "Skipped (this is a storage node, the database is on the main server)"
    elif [[ -d ${DB_backup_path} ]]; then
        $sqldump ${DB_host:+-h ${DB_host}} -u "${DB_user}" \
            -p"${DB_password}" "${DB_name}" \
            > "${DB_backup_path%/}/fog_uninstall_${DB_name}_${timestamp}.sql" 2>>$error_log
        errorStat $?
    else
        echo "Skipped (no ${DB_backup_path})"
    fi

    dots "Stopping and disabling FOG services"
    st=0
    for serviceItem in $serviceList; do
        if [[ $systemctl == yes ]]; then
            systemctl stop $serviceItem >>$error_log 2>&1
            systemctl disable $serviceItem >>$error_log 2>&1
        elif [[ -x $initdpath/$serviceItem ]]; then
            $initdpath/$serviceItem stop >>$error_log 2>&1
        fi
        rm -f "$initdpath/$serviceItem" >>$error_log 2>&1 || st=1
    done
    # The daily web certificate renewal job (#2590).
    _removeCertRenewalJob || st=1
    # Same trap as below: a false `[[ $systemctl == yes ]] &&` would leave $? = 1
    # and errorStat would abort the uninstall on every non-systemd host.
    if [[ $systemctl == yes ]]; then
        systemctl daemon-reload >>$error_log 2>&1
    fi
    errorStat $st

    dots "Removing FOG program files"
    # Individually, never `rm -rf $fogprogramdir` -- see the note at the top of
    # this file about the CA that used to live under snapins/.
    # utils/ and lib/ are the utility scripts installUtilities() copies in
    # (GH-314); they are installer-owned like everything else on this line.
    # lib/web is the code folder of the root services (#3929). It holds the
    # database password too, so it must not stay.
    rm -rf "$servicedst" "$servicelogs" "$fogprogramdir/cache" \
        "$fogprogramdir/reporting" "$fogprogramdir/utils" \
        "$fogprogramdir/lib" >>$error_log 2>&1
    rm -f "$fogprogramdir/php.loc" "$fogprogramdir/.fogsettings" \
        "$fogprogramdir/.fogdnsrecords" "$fogprogramdir/.fogdnsrecords.bak" \
        "$fogprogramdir/.fogsettings.pub" "$fogprogramdir/.fognetwork" \
        "$fogprogramdir/.fognetwork.pub" "$fogprogramdir/.fogscopes" \
        "$fogprogramdir/.fogscopes.bak" "$fogprogramdir/.fogreservations" \
        "$fogprogramdir/.fogreservations.bak" >>$error_log 2>&1
    errorStat $?

    # $st accumulates the status of the removals that actually matter. Do NOT
    # end one of these blocks with `[[ test ]] && command; errorStat $?` -- when
    # the test is false the && returns 1, errorStat reports the step as Failed,
    # and the installer aborts mid-uninstall. That is not hypothetical: it
    # stopped the uninstall three steps in during testing, because ${WEB_docroot}fog
    # is a real directory rather than a symlink on a normal install.
    dots "Removing FOG web files"
    st=0
    rm -rf "$webdirdest" >>$error_log 2>&1 || st=1
    if [[ -L ${WEB_docroot}fog ]]; then
        rm -f "${WEB_docroot}fog" >>$error_log 2>&1 || st=1
    fi
    errorStat $st

    dots "Removing FOG system entries"
    st=0
    if [[ -L /var/log/fog ]]; then
        rm -f /var/log/fog >>$error_log 2>&1 || st=1
    fi
    # Only on a systemd install: $systemctl is "no" on OpenRC and SysV.
    if [[ $systemctl == yes ]] && autoUpdateSystemdAvailable; then
        systemctl disable --now fog-update.timer >>$error_log 2>&1
    fi
    rm -f "${autoUpdateUnitDir%/}/fog-update.service" "${autoUpdateUnitDir%/}/fog-update.timer" >>$error_log 2>&1 || st=1
    rm -f /etc/cron.d/fog_reporting >>$error_log 2>&1 || st=1
    rm -f /etc/nfs.conf.d/fog-nfs.conf /usr/etc/nfs.conf.d/fog-nfs.conf >>$error_log 2>&1
    rm -f "$nfsfogexports" >>$error_log 2>&1
    while IFS= read -r poolExports; do
        if [[ -L $poolExports ]] && _installerOwnsPoolAliasLink "$poolExports"; then
            if rm -f "$poolExports" >>$error_log 2>&1; then
                rm -f -- /run/fog-pool-aliases/exports >>$error_log 2>&1 || st=1
                rmdir /run/fog-pool-aliases 2>/dev/null || :
            else
                st=1
            fi
            continue
        fi
        rm -f "$poolExports" >>$error_log 2>&1 || st=1
    done < <(_fogPoolExports)
    # Before the shares, which remove the bin folder when it is empty.
    _removePoolRead || st=1
    _removeFogShares || st=1
    # After the shares: /etc/fog has the definitions of the ones that are off.
    _removeEtcFog /etc/fog || st=1
    case $(basename "$etcconf" 2>/dev/null) in
        fog.conf|001-fog.conf)
            rm -f "$etcconf" >>$error_log 2>&1 || st=1
            [[ ${FOG_os_id} -eq 2 ]] && a2dissite 001-fog >>$error_log 2>&1
            # nginx has no a2dissite: drop the sites-enabled link the
            # installer made (a2dissite already removed Apache's).
            _dropFogVhostLink "$etcconf" || st=1
            ;;
    esac
    if [[ -n $tftpdirdst && -d $tftpdirdst ]]; then
        rm -rf "${tftpdirdst:?}"/* >>$error_log 2>&1
    fi
    errorStat $st
    if [[ -n $poolReadLeft ]]; then
        echo " * The line with fog-pool-read in $poolReadLeft was not removed. Remove it by hand."
    fi
    if [[ -n $fogShareText ]]; then echo "$fogShareText" | sed 's/^/     /'; fi

    echo " * Restoring pre-FOG configuration files"
    restorePreFogConfig "$nfsconfig"
    _applyExports
    restorePreFogConfig "$ftpconfig"
    [[ -n $dhcpconfig ]] && restorePreFogConfig "$dhcpconfig"
    removeDnsmasqEngine
    case $(basename "$etcconf" 2>/dev/null) in
        fog.conf|001-fog.conf) ;;
        *) restorePreFogConfig "$etcconf" ;;
    esac

    if [[ $purgedb == 1 ]]; then
        dots "Dropping database '${DB_name}'"
        $sqlclient ${DB_host:+-h ${DB_host}} -u "${DB_user}" \
            -p"${DB_password}" --execute="DROP DATABASE IF EXISTS \`${DB_name}\`;" \
            >>$error_log 2>&1
        errorStat $?
    fi
    if [[ $purgeimages == 1 ]]; then
        # Read the mount table each time. A bind whose disk has died fails an -e
        # test, and rm would then go into it.
        local aliasMounts
        if ! aliasMounts=$(_poolAliasMountTable "$aliasPrefix") || [[ -n $aliasMounts ]]; then
            printf 'FOG cannot purge the image store while pool alias mounts remain or cannot be checked:\n%s\n' "$aliasMounts" >&2
            exit 1
        fi
        dots "Removing images"
        rm -rf "${STORAGE_image_share_path:?}" >>$error_log 2>&1
        errorStat $?
    fi
    if [[ $purgesnapins == 1 ]]; then
        dots "Removing snapins"
        rm -rf "${snapindir:?}" >>$error_log 2>&1
        errorStat $?
    fi
    if [[ $purgessl == 1 ]]; then
        dots "Removing the PKI tree: every CA certificate and key"
        _purgeSslCA
        errorStat $?
        # Tied to purge-ssl rather than run unconditionally: the anchor is only
        # stale once the CA it names is actually gone. A plain uninstall keeps
        # the CA precisely so a reinstall picks it back up, and revoking trust
        # in a CA that is about to be reused would just be undone next run.
        if _caTrustLayout && [[ -f ${caTrustDir}/fog-server-ca.crt ]]; then
            dots "Untrusting the FOG CA on this server"
            rm -f "${caTrustDir}/fog-server-ca.crt" >>$error_log 2>&1
            $caTrustCmd >>$error_log 2>&1
            errorStat $?
        fi
    fi
    # Left until last: the account owns the paths above, so removing it first
    # would leave them orphaned mid-run if something failed.
    if [[ $purgeuser == 1 ]]; then
        dots "Removing '${SVC_user}' account"
        userdel -r "${SVC_user}" >>$error_log 2>&1
        errorStat $?
    fi

    # Only now, and only if nothing was left behind (snapins and the CA
    # normally survive, so this usually does nothing).
    rmdir "$fogprogramdir" >/dev/null 2>&1

    echo
    echo " * FOG has been uninstalled."
    echo
    if [[ $onNode -eq 1 ]]; then
        echo "   Database '${DB_name}' is on the main server and was kept."
    elif [[ $plan_db == KEPT ]]; then
        echo "   Database '${DB_name}' was kept."
    fi
    [[ $plan_images == KEPT ]] && echo "   Images in ${STORAGE_image_share_path} were kept."
    [[ $plan_ssl == KEPT ]] && echo "   The PKI tree in $(_pkiRootPath), every CA certificate and key, was kept."
    echo "   Reinstalling over what remains will pick it all back up."
    echo
    echo "   Packages were not removed. Restart or reconfigure your webserver,"
    echo "   NFS and DHCP services if this host serves anything else."
    echo
    exit 0
}
