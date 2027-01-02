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
bindir=$(dirname $(readlink -f "$BASH_SOURCE"))
cd $bindir
workingdir=$(pwd)

if [[ ! $EUID -eq 0 ]]; then
    echo "FOG Installation must be run as root user"
    exit 1 # Fail Sudo
fi

# Forum 18335/18336: the installer used to inherit the admin's umask. Under a
# hardened umask (027) every path it created without an explicit chmod was
# root-only: /etc/fog, /opt/fog/bin, /tftpboot/default.ipxe and more. So the
# web user, tftp and fogproject lost files they must read. A package manager
# installs with fixed modes whatever the admin's umask, and so does this now.
# Every secret is already set to its own mode explicitly, so 022 exposes none.
umask 022

# The installer calls a number of tools that live in an sbin directory, so it
# has to be sure they are reachable. This used to be inferred rather than
# tested: `which adduser`, plus a demand that the string "sbin" appear at least
# TWICE in $PATH -- a stand-in for "/sbin and /usr/sbin are both listed".
#
# That stand-in stopped being true once distributions merged /sbin and
# /usr/sbin into /usr/bin. A correct root PATH may now name a single sbin
# directory, and got rejected. Arch is the clearest case (GH-447): root's login
# PATH is /usr/local/sbin:/usr/local/bin:/usr/bin, "sbin" occurs once, and the
# installer refused to start while telling the user to load root's environment
# -- which they had. The reporter's workaround proves the check was measuring
# nothing: appending /usr/sbin got them past it, and on Arch /usr/sbin is a
# symlink to /usr/bin, so it added no binaries at all. It only made the
# substring appear a second time.
#
# So ask the real question. Put the standard sbin directories on PATH when they
# exist and are not already listed, then check we can actually reach the tool.
#
# Only account creation is tested here, deliberately. Widening the list would
# make this gate reject platforms it used to allow: Alpine has no groupadd or
# usermod at all (busybox ships addgroup/adduser, and shadow supplies them only
# because FOG now asks for it).
#
# Either tool is accepted. configureUsers prefers adduser where it takes the
# long options and falls back to useradd otherwise, because Arch ships no
# adduser and Alpine's is the busybox applet.
# The perl directories are here for the same reason. Arch keeps perl's own
# scripts out of /usr/bin -- pod2man lives in /usr/bin/core_perl -- and adds
# them to PATH from /etc/profile.d/perlbin.sh. Relying on the invoking shell
# having sourced that is the same mistake as relying on it for sbin, and it
# shows up late and confusingly: the UDPCast build dies at "pod2man: command
# not found" long after everything else has succeeded. They do not exist
# elsewhere, so adding them costs nothing.
for sbindir in /usr/local/sbin /usr/sbin /sbin /usr/bin/core_perl /usr/bin/vendor_perl /usr/bin/site_perl; do
    [[ -d $sbindir ]] || continue
    case ":${PATH}:" in
        *:"${sbindir}":*) ;;
        *) PATH="${PATH}:${sbindir}" ;;
    esac
done
export PATH
if ! command -v adduser >/dev/null 2>&1 && ! command -v useradd >/dev/null 2>&1; then
    echo "The installer could not find 'adduser' or 'useradd'."
    echo
    echo "They normally live in an sbin directory. If you became root with a"
    echo "plain 'su' or with 'sudo', switch using 'sudo -i' or 'su -' instead"
    echo "(skip the ' and note the hyphen at the end of the su command, as it"
    echo "is what loads root's own environment)."
    echo
    echo "If neither is genuinely installed, FOG cannot create its system"
    echo "account and the install would fail later on regardless."
    exit 1
fi

[[ -z $OS ]] && OS=$(uname -s)
if [[ ! $(echo "$OS" | tr [:upper:] [:lower:]) =~ "linux" ]]; then
    echo "We do not currently support Installation on non-Linux Operating Systems"
    exit 2 # Fail OS Check
fi

# Stamp packages/web/commons/version.php from the commit graph before reading
# a version out of the tree, so an install from a clone reports the exact build
# it is deploying rather than the release constant src/Base/System.php falls
# back to. The generator fails open -- no git, no .git, a source zip -- and
# leaves nothing behind, which is why the read below still tries both files.
# See .githooks/lib/write-version-file.sh for why the version is generated
# rather than tracked (GH-1513).
#
# The generator and the branch read below go through asRepoOwner and repoGit
# (GH-2563, lib/common/repoowner.sh). functions.sh is the one file that loads
# repoowner.sh, so it is sourced here, ahead of them. Its top level defines
# functions and a few defaults, and reads neither $version nor $error_log.
. ../lib/common/functions.sh
# #4441: the lock is taken after the options, because --help and a wrong option
# must work while another run is busy. The two steps before it that write in the
# checkout (this one, and giveBackCheckout below) are left out in that case.
. ../lib/common/installlock.sh
otherInstall=""
otherInstallRuns && otherInstall=1
fogRepoDir="$(cd .. && pwd)"
if [[ -z ${otherInstall:-} && -x ../.githooks/lib/write-version-file.sh ]]; then
    asRepoOwner "$fogRepoDir" sh ../.githooks/lib/write-version-file.sh >/dev/null 2>&1 || true
fi

# The generated file first, then the tracked fallback. Both carry the version
# in the identical `define('FOG_VERSION', '...');` shape precisely so one awk
# reads either.
if [[ -z $version ]]; then
    for versionfile in ../packages/web/commons/version.php ../packages/web/src/Base/System.php; do
        [[ -f $versionfile ]] || continue
        version="$(awk -F\' /"define\('FOG_VERSION'[,](.*)"/'{print $4}' "$versionfile" | tr -d '[[:space:]]')"
        [[ -n $version ]] && break
    done
fi
# GH-2563: a git checkout on a working branch that got no generated version.php
# still reads the release constant above, so downloadfiles() took it for a
# release and fetched the FOS release of that tag instead of Latest. A shallow
# clone (git clone --depth 1) is the usual case: its commit graph is truncated,
# so the generator writes nothing for it. master (the release pin), a detached
# release tag and a tarball with no .git stay on the FOS release that matches
# their version. An explicit --fos-channel release still wins (downloadfiles()).
unreleasedCheckout=0
if [[ -e ../.git && ! -f ../packages/web/commons/version.php ]]; then
    # A git that refuses the clone still leaves the branch in .git/HEAD.
    sourceBranch="$(repoGit "$fogRepoDir" branch --show-current 2>/dev/null)" ||
        sourceBranch="$(sed -n 's#^ref: refs/heads/##p' ../.git/HEAD 2>/dev/null)"
    [[ -n $sourceBranch && $sourceBranch != master ]] && unreleasedCheckout=1
fi
[[ ! -d ./error_logs/ ]] && mkdir -p ./error_logs >/dev/null 2>&1
error_log=${workingdir}/error_logs/fog_error_${version}.log
# The version file step above wrote as root under sudo (#3971). Here and not
# beside it, because a failure goes to $error_log.
[[ -n $otherInstall ]] || giveBackCheckout "$fogRepoDir"
timestamp=$(date +%s)
backupconfig=""
# Set only by _authorizeFogSshKey in this run; an exported value from the
# caller's environment must not silence _warnSshPasswordAuth.
fogSshKeyAuthorized=""
. ../lib/common/uninstall.sh
. ../lib/common/storage-pool-aliases.sh
# Prints only. The caller picks the exit status, so an error path's own
# `exit N` runs.
usage() {
    echo -e "Usage: $0 [-h?odEUHSCKYyXTFl] [-f <filename>] [-N <databasename>]"
    echo -e "\t\t[-D </directory/to/document/root/>] [-c <ssl-path>]"
    echo -e "\t\t[-W <webroot/to/fog/after/docroot/>] [-B </backup/path/>]"
    echo -e "\t\t[-s <192.168.1.10>] [-e <192.168.1.254>]"
    echo -e "\t-h -? --help\t\t\tDisplay this info"
    echo -e "\t-o    --oldcopy\t\t\tCopy back old data"
    echo -e "\t-d    --no-defaults\t\tDon't guess defaults"
    echo -e "\t-U    --no-upgrade\t\tDon't attempt to upgrade"
    echo -e "\t-H    --no-htmldoc\t\tNo htmldoc, means no PDFs"
    echo -e "\t      --install-mode\t\tPreset for the four settings below."
    echo -e "\t                  \t\t\tstandard (default): HTTPS web UI, HTTP"
    echo -e "\t                  \t\t\t  netboot, no redirect, no rebuild"
    echo -e "\t                  \t\t\thttp-only: plain HTTP everywhere"
    echo -e "\t                  \t\t\tpublic-cert: a publicly-trusted cert, so"
    echo -e "\t                  \t\t\t  netboot can use HTTPS with no rebuild"
    echo -e "\t                  \t\t\tembed-ca: rebuild iPXE with your CA"
    echo -e "\t                  \t\t\t  (adds 10-25 min and a Secure Boot step)"
    echo -e "\t                  \t\t\tAsked once and remembered in .fogsettings,"
    echo -e "\t                  \t\t\t  so it only needs giving to CHANGE it. Any"
    echo -e "\t                  \t\t\t  of the four flags below makes the shape"
    echo -e "\t                  \t\t\t  custom and clears the remembered mode."
    echo -e "\t-S    --force-https\t\tForce the HTTP->HTTPS redirect"
    echo -e "\t      --https-redirect\t\t  (same thing, clearer name)"
    echo -e "\t      --no-force-https\t\tUndo --force-https: serve both HTTP and"
    echo -e "\t      --no-https-redirect\t\t\tHTTPS without redirecting"
    echo -e "\t      --public-web-cert\t\tThe web certificate chains to a PUBLIC"
    echo -e "\t                       \t\t\troot, so iPXE can validate it without"
    echo -e "\t                       \t\t\ta rebuild. Needs an FQDN, not an IP"
    echo -e "\t      --no-public-web-cert\tUndo --public-web-cert"
    echo -e "\t      --rebuild-ipxe-with-my-ca\tRebuild iPXE embedding the"
    echo -e "\t                              \t\tconfigured CA. Slow, and the"
    echo -e "\t                              \t\tresult is not upstream's signed"
    echo -e "\t                              \t\tbinary, so its MOK must be"
    echo -e "\t                              \t\tenrolled before a client netboots"
    echo -e "\t      --no-rebuild-ipxe-with-my-ca\tUndo the above"
    echo -e "\t      --netboot-proto\t\thttp or https: the protocol iPXE uses to"
    echo -e "\t                     \t\t\tfetch boot.php. Defaults to http, and"
    echo -e "\t                     \t\t\tto https when the certificate is public"
    echo -e "\t                     \t\t\tor iPXE was rebuilt with your CA"
    echo -e "\t      --boot-delay\t\tseconds to sleep before the first DHCP"
    echo -e "\t\t\t\t\tattempt, for switches slow out of STP or"
    echo -e "\t\t\t\t\tpowersave. 0 (default) writes no sleep."
    echo -e "\t      --ipxe-ntp\t\tSERVER: an IPv4 address or host name that"
    echo -e "\t\t\t\t\tdefault.ipxe uses as the NTP server when"
    echo -e "\t\t\t\t\tDHCP sends no option 42 (ProxyDHCP sites)"
    echo -e "\t\t\t\t\tor that server does not answer. Kept"
    echo -e "\t\t\t\t\tacross upgrades. Clear it with"
    echo -e "\t\t\t\t\t--ipxe-ntp no or an empty value"
    echo -e "\t      --uefi-bootfile\t\tsnponly or ipxe: the UEFI loader DHCP"
    echo -e "\t\t\t\t\thands out. snponly (default) uses the"
    echo -e "\t\t\t\t\tfirmware's NIC driver; ipxe uses iPXE's"
    echo -e "\t\t\t\t\town, for firmware that hangs at the"
    echo -e "\t\t\t\t\thandoff to FOS. Kept across upgrades"
    echo -e "\t      --dhcp6-range\t\tSTART,END: also serve DHCPv6 (Kea)"
    echo -e "\t\t\t\t\tfrom this IPv6 pool. IPv6-only clients"
    echo -e "\t\t\t\t\tcan then PXE boot. The pool must sit"
    echo -e "\t\t\t\t\tin a /64 where this server has an"
    echo -e "\t\t\t\t\taddress. With --dhcp-engine dnsmasq,"
    echo -e "\t\t\t\t\tfog-dnsmasq serves it, not Kea. Off by"
    echo -e "\t\t\t\t\tdefault. Kept across upgrades"
    echo -e "\t      --dhcp6-dns\t\tADDR[,ADDR...]: IPv6 DNS servers that"
    echo -e "\t\t\t\t\tDHCPv6 clients receive. Needs"
    echo -e "\t\t\t\t\t--dhcp6-range. Kept across upgrades"
    echo -e "\t      --dhcp-engine\t\tisc, kea or dnsmasq: the DHCP server FOG"
    echo -e "\t\t\t\t\tsets up when it runs DHCP. Without it,"
    echo -e "\t\t\t\t\tisc or kea is chosen for you and dnsmasq"
    echo -e "\t\t\t\t\tis never chosen. dnsmasq runs as FOG's own"
    echo -e "\t\t\t\t\tfog-dnsmasq service and leaves the system"
    echo -e "\t\t\t\t\tdnsmasq alone. Kept across upgrades"
    echo -e "\t      --dhcp-proxy\t\tWith --dhcp-engine dnsmasq: answer PXE"
    echo -e "\t\t\t\t\tclients only (proxyDHCP) and hand out no"
    echo -e "\t\t\t\t\taddresses. Your existing DHCP server keeps"
    echo -e "\t\t\t\t\tdoing that. Kept across upgrades"
    echo -e "\t      --no-dhcp-proxy\t\tTurn proxyDHCP off again"
    echo -e "\t      --dnsmasq-dns\t\tWith --dhcp-engine dnsmasq: fog-dnsmasq"
    echo -e "\t\t\t\t\talso serves DNS on FOG's interface, with"
    echo -e "\t\t\t\t\ta record for this server. Refused while"
    echo -e "\t\t\t\t\tanother DNS server holds port 53 there."
    echo -e "\t\t\t\t\tKept across upgrades"
    echo -e "\t      --no-dnsmasq-dns\t\tTurn FOG's DNS off again"
    echo -e "\t      --dnsmasq-domain\t\tDOMAIN: with --dnsmasq-dns, the local"
    echo -e "\t\t\t\t\tdomain. DHCP clients get it, their names"
    echo -e "\t\t\t\t\tresolve under it, and it is never"
    echo -e "\t\t\t\t\tforwarded. Kept across upgrades"
    echo -e "\t      --no-dnsmasq-domain\tDrop the local domain again"
    echo -e "\t      --dhcp6-stateless\t\tWith --dhcp-engine dnsmasq: serve DHCPv6"
    echo -e "\t\t\t\t\twith no address pool. Clients take their"
    echo -e "\t\t\t\t\taddress from SLAAC and get the boot file"
    echo -e "\t\t\t\t\tURL and DNS from FOG. Needs a static IPv6"
    echo -e "\t\t\t\t\taddress on FOG's interface. Replaces"
    echo -e "\t\t\t\t\t--dhcp6-range. Kept across upgrades"
    echo -e "\t      --no-dhcp6-stateless\tTurn stateless DHCPv6 off again"
    echo -e "\t      --dhcp6-ra\t\tprefix or router: fog-dnsmasq also sends"
    echo -e "\t\t\t\t\tIPv6 router advertisements. prefix sends"
    echo -e "\t\t\t\t\tno route through this server; router"
    echo -e "\t\t\t\t\toffers it as the default route. Needs"
    echo -e "\t\t\t\t\t--dhcp6-range or --dhcp6-stateless."
    echo -e "\t\t\t\t\tRefused while another router advertises"
    echo -e "\t\t\t\t\ton FOG's interface. Kept across upgrades"
    echo -e "\t      --no-dhcp6-ra\t\tStop sending router advertisements"
    echo -e "\t      --dhcp6-slaac\t\tWith --dhcp6-range and --dhcp6-ra: the"
    echo -e "\t\t\t\t\trouter advertisement also carries the A"
    echo -e "\t\t\t\t\tflag, so clients take a DHCPv6 address"
    echo -e "\t\t\t\t\tand a SLAAC address. Not with"
    echo -e "\t\t\t\t\t--dhcp6-stateless. Kept across upgrades"
    echo -e "\t      --no-dhcp6-slaac\t\tTurn the SLAAC address off again"
    echo -e "\t      --dhcp6-boot-only\t\tWith --dhcp6-range and --dhcp-engine"
    echo -e "\t\t\t\t\tdnsmasq or kea: the DHCPv6 pool serves"
    echo -e "\t\t\t\t\tnetwork boot clients only (iPXE and UEFI"
    echo -e "\t\t\t\t\tPXE). Other clients use SLAAC. With"
    echo -e "\t\t\t\t\tdnsmasq and --dhcp6-ra it needs"
    echo -e "\t\t\t\t\t--dhcp6-slaac. Not with --dhcp6-stateless."
    echo -e "\t\t\t\t\tKept across upgrades"
    echo -e "\t      --no-dhcp6-boot-only\tServe all clients from the pool again"
    echo -e "\t      --reissue-web-ca\t\tRe-issue the FOG Web CA so it covers this"
    echo -e "\t\t\t\t\tserver's addresses, IPv4 and IPv6. Needed"
    echo -e "\t\t\t\t\twhen --server-ip moves the server to an"
    echo -e "\t\t\t\t\taddress the CA does not permit, and for"
    echo -e "\t\t\t\t\tclients that reach this server by a"
    echo -e "\t\t\t\t\tliteral IPv6 address. Not saved: it"
    echo -e "\t\t\t\t\tapplies to this run. If iPXE is built"
    echo -e "\t\t\t\t\twith your CA (--rebuild-ipxe-with-my-ca),"
    echo -e "\t\t\t\t\trebuild USB and ESP boot media afterward"
    echo -e "\t-C    --recreate-CA\t\tRecreate the CA Keys"
    echo -e "\t                   \t\t\tImplies --recreate-keys below, and"
    echo -e "\t                   \t\t\tre-anchors what fog-client pins"
    echo -e "\t-K    --recreate-keys\t\tRecreate the SSL Keys"
    echo -e "\t                     \t\t\tReplaces the client communication"
    echo -e "\t                     \t\t\tkeypair. EVERY registered fog-client"
    echo -e "\t                     \t\t\tmust then be reinstalled or re-pinned"
    echo -e "\t      --external-ca\t\tSign FOG's server certificate with an"
    echo -e "\t                  \t\t\texisting external/intermediate CA instead"
    echo -e "\t                  \t\t\tof generating a self-signed CA"
    echo -e "\t      --ca-cert\t\t\tPath to the intermediate CA certificate (PEM)"
    echo -e "\t      --ca-key\t\t\tPath to the intermediate CA private key (PEM)"
    echo -e "\t      --ca-root\t\t\tPath to the root CA certificate (PEM)"
    echo -e "\t-Y -y --autoaccept\t\tAuto accept defaults and install"
    echo -e "\t-f    --file\t\t\tUse different update file"
    echo -e "\t-c    --ssl-path\t\tSpecify the directory for the client"
    echo -e "\t               \t\t\t\tcommunication key links"
    echo -e "\t               \t\t\t\tdefaults to /opt/fog/pki/client"
    echo -e "\t-D    --docroot\t\t\tSpecify the Apache Docroot for fog"
    echo -e "\t               \t\t\t\tdefaults to OS DocumentRoot"
    echo -e "\t-W    --webroot\t\t\tSpecify the web root url want fog to use"
    echo -e "\t            \t\t\t\t(E.G. http://127.0.0.1/fog,"
    echo -e "\t            \t\t\t\t      http://127.0.0.1/)"
    echo -e "\t            \t\t\t\tDefaults to /fog/"
    echo -e "\t      --fogprogramdir\t\tSpecify the FOG base directory"
    echo -e "\t               \t\t\t\tdefaults to /opt/fog"
    echo -e "\t               \t\t\t\tremembered in /etc/fog/fog.conf, so it"
    echo -e "\t               \t\t\t\tonly needs giving on a first install"
    echo -e "\t      --hostname\t\tOverride the vhost/cert hostname"
    echo -e "\t                \t\tdefaults to \`hostname -f\`, remembered in .fogsettings"
    echo -e "\t      --server-ip\t\tUse this IPv4 address for FOG. It must be on"
    echo -e "\t                 \t\tthis server. An upgrade moves the old address"
    echo -e "\t                 \t\tto it, in Storage Management too"
    echo -e "\t      --update-dhcp-subnet\tWhen the new address is on another subnet,"
    echo -e "\t                 \t\tupdate the DHCP pool, router and DNS without"
    echo -e "\t                 \t\tasking. Without it, -y keeps them and warns"
    echo -e "\t      --extra-server-name\tAdd an extra vhost/cert name (repeatable)"
    echo -e "\t                       \t\talongside the primary hostname and detected IPs"
    echo -e "\t      --extra-server-ip\t\tAdd an extra IPv4 address to the web certificate,"
    echo -e "\t                       \t\tafter the primary (repeatable). The set you give"
    echo -e "\t                       \t\treplaces the remembered one. The Web CA must permit it"
    echo -e "\t      --internal-domain\t\tPermit this domain in the Web and Secure Boot"
    echo -e "\t                 \t\t\tCAs' name constraints (repeatable). The server's"
    echo -e "\t                 \t\t\town domain is always permitted"
    echo -e "\t      --internal-subnet\t\tRestrict those CAs to this subnet, e.g."
    echo -e "\t                 \t\t\t10.20.30.0/24 (repeatable). REPLACES the default"
    echo -e "\t                 \t\t\tof all RFC1918 ranges"
    echo -e "\t      --web-ca-cert/-key/-root\tBring your own CA for the WEB zone only"
    echo -e "\t                 \t\t\t(equivalent to --external-ca --ca-*)"
    echo -e "\t      --client-cert/--client-key\tYour own CLIENT COMMUNICATION keypair,"
    echo -e "\t                 \t\t\tthe one every registered fog-client pins. Both"
    echo -e "\t                 \t\t\tor neither. Swapping it warns and proceeds --"
    echo -e "\t                 \t\t\tevery client must then be reinstalled or"
    echo -e "\t                 \t\t\tre-pinned"
    echo -e "\t      --secureboot-ca-cert\tYour own SECURE BOOT intermediate: the"
    echo -e "\t                 \t\t\tcertificate enrolled in firmware. Pair it with"
    echo -e "\t                 \t\t\t--secure-boot-key/--secure-boot-cert, which name"
    echo -e "\t                 \t\t\tthe code-signing leaf issued from it. Rotate the"
    echo -e "\t                 \t\t\tleaf freely; the enrolled CA never changes"
    echo -e "\t      --kernel-backup-count\tHow many prior kernel/init generations to"
    echo -e "\t                       \t\tkeep (default 3). Restore one with"
    echo -e "\t                       \t\tbin/restorekernel.sh. See"
    echo -e "\t                       \t\tdocs/SUPPORTED_CUSTOMIZATIONS.md"
    echo -e "\t      --fos-channel\t\tWhich FOS kernel/init a release install"
    echo -e "\t                       \t\tdownloads: release (default, the FOS build"
    echo -e "\t                       \t\tthat matches this FOG release) or latest"
    echo -e "\t                       \t\t(the newest FOS build). Recorded in"
    echo -e "\t                       \t\t.fogsettings, so updates keep it"
    echo -e "\t      --auto-update[=channel]\tOpt in to unattended updates: a root-side systemd"
    echo -e "\t                       \t\ttimer (fog-update.timer, 03:00 plus up to 1h) runs"
    echo -e "\t                       \t\tupdatefog.sh --unattended from /etc/fog/update.conf."
    echo -e "\t                       \t\tchannel is stable, patches, beta or rc; omit it to follow"
    echo -e "\t                       \t\tthe tracked channel. Off by default, recorded in"
    echo -e "\t                       \t\t.fogsettings. Needs systemd"
    echo -e "\t      --no-auto-update\t\tTurn unattended updates off and disable the timer"
    echo -e "\t      --channel\t\t\tUpdate channel this server tracks: stable,"
    echo -e "\t                       \t\tpatches, beta or rc. Recorded in .fogsettings"
    echo -e "\t                       \t\tand used by bin/updatefog.sh to pick a branch."
    echo -e "\t                       \t\tOmit to leave a recorded channel unchanged"
    echo -e "\t      --restore-kernel-backup\tAlso restore the previous kernel/init set"
    echo -e "\t                       \t\tthis run. Pass it when rolling a failed"
    echo -e "\t                       \t\tupdate back by hand. bin/restorekernel.sh is"
    echo -e "\t                       \t\tthe friendlier way to pick a generation"
    echo -e "\t-N    --mysqldbname\t\tSpecify the FOG database name"
    echo -e "\t               \t\t\t\tdefaults to fog"
    echo -e "\t-B    --backuppath\t\tSpecify the backup path"
    echo -e "\t      --uninstall\t\tUninstall FOG. Removes FOG's own files,"
    echo -e "\t               \t\t\t\tservices and config, and restores the"
    echo -e "\t               \t\t\t\tfiles FOG replaced. Your database,"
    echo -e "\t               \t\t\t\timages, snapins, PKI tree and the fog"
    echo -e "\t               \t\t\t\taccount are KEPT unless purged below."
    echo -e "\t               \t\t\t\tPackages are never removed."
    echo -e "\t      --dry-run\t\t\tWith --uninstall, list what would be"
    echo -e "\t               \t\t\t\tremoved and exit without changing anything"
    echo -e "\t      --force\t\t\tWith --uninstall, skip the typed"
    echo -e "\t               \t\t\t\tconfirmation (-Y does NOT skip it)"
    echo -e "\t      --purge-db\t\tAlso drop the FOG database"
    echo -e "\t      --purge-images\t\tAlso delete the image storage"
    echo -e "\t      --purge-snapins\t\tAlso delete the snapins"
    echo -e "\t      --purge-ssl\t\tAlso delete the PKI tree: every CA certificate and key. This permanently"
    echo -e "\t               \t\t\t\tbreaks every deployed fog-client"
    echo -e "\t      --purge-user\t\tAlso delete the fog Linux account"
    echo -e "\t      --purge-all\t\tAll of the --purge-* options above"
    echo -e "\t-s    --startrange\t\tDHCP Start range"
    echo -e "\t-e    --endrange\t\tDHCP End range"
    echo -e "\t-E    --no-exportbuild\t\tSkip building nfs file"
    echo -e "\t-X    --exitFail\t\tDo not exit if item fails"
    echo -e "\t      --skip-php-check\t\tContinue when installed PHP is below"
    echo -e "\t               \t\t\t\tFOG's minimum, or has no PHP-FPM of"
    echo -e "\t               \t\t\t\tthe same version. FOG will not run."
    echo -e "\t-T    --no-tftpbuild\t\tDo not rebuild the tftpd config file"
    echo -e "\t-F    --no-vhost\t\tDo not touch the vhost file at all. FOG"
    echo -e "\t                \t\t\tnormally rewrites only the region between its"
    echo -e "\t                \t\t\tMANAGED BLOCK markers and leaves your own"
    echo -e "\t                \t\t\tadditions alone, so skipping also skips its"
    echo -e "\t                \t\t\tsecurity fixes to the parts it owns."
    echo -e "\t                \t\t\tSee docs/SUPPORTED_CUSTOMIZATIONS.md"
    echo -e "\t-l    --list-packages\t\tList of the basic packages FOG needs for install or is currently installed for FOG"
    echo -e "\t      --secure-boot-key\t\tPrivate key used to re-sign the FOS"
    echo -e "\t                       \t\t\tkernels for UEFI Secure Boot"
    echo -e "\t      --secure-boot-cert\tCertificate matching --secure-boot-key"
    echo -e "\t                        \t\t\t(both are required together)"
    echo -e "\t      --no-secure-boot\t\tDo not publish Secure Boot ENROLLMENT"
    echo -e "\t                      \t\t\tmaterial: no MOK.der, no PK/KEK/db.auth,"
    echo -e "\t                      \t\t\tand no 'Enroll Secure Boot Key' menu"
    echo -e "\t                      \t\t\tentry. Binaries are still signed -- a"
    echo -e "\t                      \t\t\tsignature is inert with Secure Boot off"
}

# Declared so ${#sextraServerNames[@]} is safe before any --extra-server-name is
# seen. This used to declare sPKI_san_dns_names, which nothing ever appended to
# -- the half of the PKI_ rename that reached the reader of this array but not
# the --extra-server-name handler that fills it.
sextraServerNames=()
# Same for --extra-server-ip; it replaces PKI_extra_ip_addresses.
sextraServerIps=()

shortopts="h?odEUHSCKYyXTFf:c:W:D:B:s:e:N:l"
longopts="help,uninstall,purge-db,purge-images,purge-snapins,purge-ssl,purge-user,purge-all,dry-run,force,mysqldbname:,ssl-path:,oldcopy,no-vhost,no-defaults,no-upgrade,no-htmldoc,force-https,no-force-https,https-redirect,no-https-redirect,public-web-cert,no-public-web-cert,rebuild-ipxe-with-my-ca,no-rebuild-ipxe-with-my-ca,install-mode:,recreate-keys,recreate-CA,recreate-Ca,recreate-cA,recreate-ca,external-ca,ca-cert:,ca-key:,ca-root:,autoaccept,file:,docroot:,webroot:,backuppath:,startrange:,endrange:,no-exportbuild,exitFail,skip-php-check,no-tftpbuild,list-packages,fogprogramdir:,secure-boot-key:,secure-boot-cert:,no-secure-boot,hostname:,server-ip:,update-dhcp-subnet,extra-server-name:,extra-server-ip:,kernel-backup-count:,restore-kernel-backup,fos-channel:,channel:,auto-update::,no-auto-update,netboot-proto:,boot-delay:,ipxe-ntp:,uefi-bootfile:,dhcp6-range:,dhcp6-dns:,dhcp-engine:,dhcp-proxy,no-dhcp-proxy,dnsmasq-dns,no-dnsmasq-dns,dnsmasq-domain:,no-dnsmasq-domain,dhcp6-stateless,no-dhcp6-stateless,dhcp6-ra:,no-dhcp6-ra,dhcp6-slaac,no-dhcp6-slaac,dhcp6-boot-only,no-dhcp6-boot-only,reissue-web-ca,web-ca-cert:,web-ca-key:,web-ca-root:,secureboot-ca-cert:,internal-domain:,internal-subnet:"

optargs=$(getopt -o $shortopts -l $longopts -n "$0" -- "$@")
[[ $? -ne 0 ]] && { usage; exit 3; }
eval set -- "$optargs"

while :; do
    case $1 in
		-h | -\? | --help)
			usage
			exit 0
			;;
		--uninstall)
			# Only flags the intent. The uninstall itself runs further down,
			# once .fogsettings and the distro config have been read -- it
			# cannot know what to remove before then.
			douninstall=1
			shift
			;;
		--purge-db|--purge-images|--purge-snapins|--purge-ssl|--purge-user)
			printf -v "purge${1#--purge-}" 1
			shift
			;;
		--purge-all)
			purgedb=1; purgeimages=1; purgesnapins=1; purgessl=1; purgeuser=1
			shift
			;;
		--dry-run)
			uninstalldryrun=1
			shift
			;;
		--force)
			uninstallforce=1
			shift
			;;
        -c | --ssl-path)
            if [[ -n "${2}" ]] && [[ "${2}" != -* ]]; then
                sPKI_client_cert_dir="${2}"
                sPKI_client_cert_dir="${sPKI_client_cert_dir#'/'}"
                sPKI_client_cert_dir="${sPKI_client_cert_dir%'/'}"
                sPKI_client_cert_dir="/${sPKI_client_cert_dir}/"
            else
                echo "Error: Missing argument for --$1"
                usage
                exit 9
            fi
            shift 2
            ;;
        --fogprogramdir)
            # GH-850: the FOG base directory. Needed on a FIRST install to a
            # non-default path; afterward /etc/fog/fog.conf remembers it, so
            # upgrades do not have to repeat the flag.
            if [[ -n "${2}" ]] && [[ "${2}" == /* ]]; then
                sfogprogramdir="${2%/}"
            else
                echo "Error: --fogprogramdir requires an absolute path"
                usage
                exit 9
            fi
            shift 2
            ;;
        --hostname)
            if [[ -n "${2}" ]] && [[ $(validhostname "${2}") -eq 0 ]]; then
                sNET_hostname="${2}"
            else
                echo "Error: --hostname requires a valid hostname"
                exit 9
            fi
            shift 2
            ;;
        --server-ip)
            # Forum 18327. Applied by checkServerAddress, after .fogsettings
            # is read, so it can tell what the address used to be.
            if [[ -n "${2}" ]] && [[ $(validip "${2}") -eq 0 ]]; then
                sNET_fog_server_ip="${2}"
            else
                echo "Error: --server-ip requires a valid IPv4 address"
                exit 9
            fi
            shift 2
            ;;
        --update-dhcp-subnet)
            # Forum 18327. Read by _offerDhcpRefresh; not saved, so each run
            # that should change DHCP says so.
            sDHCP_update_subnet=1
            shift
            ;;
        --extra-server-name)
            if [[ -n "${2}" ]] && [[ $(validhostname "${2}") -eq 0 ]]; then
                sextraServerNames+=("${2}")
            else
                echo "Error: --extra-server-name requires a valid hostname"
                exit 9
            fi
            shift 2
            ;;
        --extra-server-ip)
            # GH-2598. IPv4 only: an IPv6 address in the SAN list would turn on
            # the vsftpd and nginx IPv6 listeners on a box that has no IPv6.
            # Replaces PKI_extra_ip_addresses; _applyExtraServerIps merges it
            # into PKI_san_ip_addresses after the server address is settled.
            if [[ -n "${2}" ]] && [[ $(validip "${2}") -eq 0 ]]; then
                sextraServerIps+=("${2}")
            else
                echo "Error: --extra-server-ip requires a valid IPv4 address"
                exit 9
            fi
            shift 2
            ;;
        -o | --oldcopy)
            sFOG_copy_back_old="yes"
            shift
			;;
        -d | --no-defaults)
            guessdefaults=0
            shift
            ;;
        -U | --no-upgrade)
            doupdate=0
            shift
            ;;
        -H | --no-htmldoc)
            signorehtmldoc=1
            shift
            ;;
        -S | --force-https | --https-redirect)
            # -S now sets ONLY the redirect, which is what its help text has
            # always described: --no-force-https is documented as "serve both
            # HTTP and HTTPS without redirecting". It used to set httpproto,
            # which also silently decided whether iPXE got rebuilt and whether
            # Secure Boot binaries were staged at all. Those are separate keys
            # now -- see --rebuild-ipxe-with-my-ca and --public-web-cert.
            sWEB_https_redirect="yes"
            shift
            ;;
        --no-force-https | --no-https-redirect)
            # GH-978: the counterpart to -S, and the only way back out of it.
            # httpsRedirect is a managed key, so once -S writes yes into
            # .fogsettings a default can never fire again -- .fogsettings is
            # sourced first. Re-running without -S therefore kept forcing the
            # redirect, and hand-editing .fogsettings was the only escape.
            # Setting the same shadow -S uses keeps the two symmetric.
            sWEB_https_redirect="no"
            shift
            ;;
        --public-web-cert)
            # The web certificate chains to a PUBLIC root. Persisted, never
            # measured: a value re-derived each run from a trust store other
            # software also writes to is not something to hang a 25-minute
            # build on. It also cannot be measured reliably -- FOG adds its own
            # CA to the host store by default, so a plain `openssl verify`
            # answers "trusted" for FOG's own leaf, which is exactly the case
            # that needs the rebuild.
            sPKI_web_cert_publicly_trusted="yes"
            shift
            ;;
        --no-public-web-cert)
            sPKI_web_cert_publicly_trusted="no"
            shift
            ;;
        --rebuild-ipxe-with-my-ca)
            # Deliberately long: it states WHY the rebuild happens. Not
            # "...WithMyFogCA", because it must adapt to a configured external
            # CA too -- the build embeds whichever CA signs the web leaf.
            sBOOT_rebuild_ipxe_with_my_ca="yes"
            shift
            ;;
        --no-rebuild-ipxe-with-my-ca)
            sBOOT_rebuild_ipxe_with_my_ca="no"
            shift
            ;;
        --install-mode)
            case $2 in
                standard|http-only|public-cert|embed-ca) sinstallMode="$2" ;;
                *) echo "$1 must be standard, http-only, public-cert or embed-ca"; usage; exit 3 ;;
            esac
            shift 2
            ;;
        -K | --recreate-keys)
            srecreateKeys="yes"
            shift
            ;;
        -C | --recreate-[Cc][Aa])
            srecreateCA="yes"
            shift
            ;;
        --reissue-web-ca)
            # Read by createWebIntermediateCA. Not saved, so each run that
            # should re-issue the Web CA says so.
            reissueWebCA=1
            shift
            ;;
        --external-ca)
            sexternalca="yes"
            shift
            ;;
        --ca-cert)
            if [[ -n "${2}" ]] && [[ "${2}" != -* ]]; then
                sImportWebCACert="${2}"
            else
                echo "Error: Missing argument for $1"
                usage
                exit 9
            fi
            shift 2
            ;;
        --ca-key)
            if [[ -n "${2}" ]] && [[ "${2}" != -* ]]; then
                sImportWebCAKey="${2}"
            else
                echo "Error: Missing argument for $1"
                usage
                exit 9
            fi
            shift 2
            ;;
        --ca-root)
            if [[ -n "${2}" ]] && [[ "${2}" != -* ]]; then
                sImportWebCARoot="${2}"
            else
                echo "Error: Missing argument for $1"
                usage
                exit 9
            fi
            shift 2
            ;;
        -y | -Y | --autoaccept)
            autoaccept="yes"
            dbupdate="yes"
            shift
            ;;
        -f | --file)
            if [[ -f $2 ]]; then
                fogpriorconfig=$2
            else
                echo "$1 requires file after"
                usage
                exit 3
            fi
            shift 2
            ;;
        -D | --docroot)
            if [[ -n "${2}" ]] && [[ "${2}" != -* ]]; then
                sWEB_docroot="${2}"
                sWEB_docroot="${sWEB_docroot#'/'}"
                sWEB_docroot="${sWEB_docroot%'/'}"
                sWEB_docroot="/${sWEB_docroot}/"
            else
                echo "Error: Missing argument for $1"
                usage
                exit 9
			fi
            shift 2
            ;;
        -W | --webroot)
            if [[ $2 != */* ]]; then
                echo -e "$1 needs a url path for access either / or /fog.\n\t\tFor example if you access fog using http://127.0.0.1/ without\n\t\tany trail, set the path to /"
                usage
                exit 2
            fi
            sWEB_root="${2}"
            sWEB_root="${sWEB_root#'/'}"
            sWEB_root="${sWEB_root%'/'}"
            # Store the FINAL "/x/" form here rather than the bare "x". Two
            # separate bugs came out of not doing so, both because the
            # normalization further down only runs on the upgrade path (it is
            # gated on grepping an existing .fogsettings):
            #
            #   -W /      stripped to "", and the application tested `-n
            #             ${sWEB_root}`, so the one case the help text exists to
            #             document was discarded and fell back to /fog/.
            #   -W /fog   on a FRESH install left webroot as "fog" with no
            #             slashes, producing URLs like http://1.2.3.4fogmanagement.
            #
            # swebrootset records that the flag was given, separately from its
            # value, so an empty value still counts.
            sWEB_root_set=1
            [[ -z ${sWEB_root} ]] && sWEB_root="/" || sWEB_root="/${sWEB_root}/"
            shift 2
            ;;
        -N | --mysqldbname)
            # -N has been declared in $shortopts, and documented in the usage
            # synopsis as [-N <databasename>], since 0c9064e52 -- but never had
            # a handler, so it hung the option loop. The application half
            # (smysqldbname -> mysqldbname) was already in place below.
            if [[ -n "${2}" ]] && [[ "${2}" != -* ]]; then
                sDB_name="${2}"
            else
                echo "Error: Missing argument for $1"
                usage
                exit 9
            fi
            shift 2
            ;;
        -B | --backuppath)
            if [[ ! -d $2 ]]; then
                echo "Path must be an existing directory"
                usage
                exit 4
            fi
            sDB_backup_path=$2
            shift 2
            ;;
        -s | --startrange)
            if [[ $(validip $2) != 0 ]]; then
                echo "Invalid ip passed"
                usage
                exit 5
            fi
            sDHCP_range_start=$2
            sDHCP_enabled="yes"
            shift 2
            ;;
        -e | --endrange)
            if [[ $(validip $2) != 0 ]]; then
                echo "Invalid ip passed"
                usage
                exit 6
            fi
            sDHCP_range_end=$2
            sDHCP_enabled="yes"
            shift 2
            ;;
        -E | --no-exportbuild)
            sSTORAGE_rebuild_nfs_exports="no"
            shift
            ;;
        -X | --exitFail)
            sexitFail=1
            shift
            ;;
        --skip-php-check)
            # One run only; never written to .fogsettings.
            skipPhpCheck=1
            shift
            ;;
        -T | --no-tftpbuild)
            sBOOT_external_tftp_server="yes"
            shift
            ;;
        -F | --no-vhost)
            novhost="y"
            shift
            ;;
        -l | --list-packages)
            listPackages=1
            shift
            ;;
        --secure-boot-key)
            if [[ -f $2 ]]; then
                sPKI_sb_codesign_key="$2"
            else
                echo "$1 requires a readable private key file after"
                usage
                exit 3
            fi
            shift 2
            ;;
        --secure-boot-cert)
            if [[ -f $2 ]]; then
                sPKI_sb_codesign_cert="$2"
            else
                echo "$1 requires a readable certificate file after"
                usage
                exit 3
            fi
            shift 2
            ;;
        --no-secure-boot)
            sPKI_sb_enabled="no"
            shift
            ;;
        --netboot-proto)
            case $2 in
                http|https) sBOOT_url_proto="$2" ;;
                *) echo "$1 must be http or https"; usage; exit 3 ;;
            esac
            shift 2
            ;;
        --boot-delay)
            # Bounded rather than free: this is a sleep every client waits
            # through on every boot, and a fat-fingered 600 is indistinguishable
            # from a hung PXE stack to the person standing at the machine.
            if [[ ! $2 =~ ^[0-9]+$ ]] || [[ $2 -gt 120 ]]; then
                echo "$1 requires a whole number of seconds, 0 to 120"
                usage
                exit 3
            fi
            sBOOT_dhcp_delay_seconds="$2"
            shift 2
            ;;
        --ipxe-ntp)
            # Validated here: the value is written into default.ipxe, an iPXE
            # script. An empty value is the clear, held as "no" so it can be
            # told from "flag not given" (as --no-dnsmasq-domain does).
            if [[ -z $2 ]]; then
                sBOOT_ipxe_ntp_server="no"
            elif ! _validIpxeNtpServer "$2"; then
                echo "$1 requires an IPv4 address or a host name after, like 192.168.1.1 or pool.ntp.org"
                usage
                exit 3
            else
                sBOOT_ipxe_ntp_server="$2"
            fi
            shift 2
            ;;
        --uefi-bootfile)
            # Closed set rather than a free path: the value picks a loader
            # family, and _uefiBootFile still decides the directory, the shim
            # and the per-architecture name from it.
            case $2 in
                snponly|ipxe) sBOOT_uefi_bootfile="$2" ;;
                *) echo "$1 must be snponly or ipxe"; usage; exit 3 ;;
            esac
            shift 2
            ;;
        --dhcp6-range)
            # Both ends validated here, for the same reason as --internal-subnet:
            # the values go straight into a JSON config for the DHCPv6 daemon.
            if [[ $2 != *,* || $(validip6 "${2%%,*}") -ne 0 || $(validip6 "${2#*,}") -ne 0 ]]; then
                echo "$1 requires START,END IPv6 addresses after, like fd00::100,fd00::1ff"
                usage
                exit 3
            fi
            sDHCP6_range_start="${2%%,*}"
            sDHCP6_range_end="${2#*,}"
            shift 2
            ;;
        --dhcp6-dns)
            # Each address is validated here, for the same reason as --dhcp6-range:
            # the list goes straight into a JSON config for the DHCPv6 daemon.
            dns6ok=0
            # read -a drops an empty field, so refuse empty entries first.
            if [[ -n $2 && $2 != ,* && $2 != *, && $2 != *,,* ]]; then
                dns6ok=1
                IFS=, read -ra dns6list <<< "$2"
                for dns6addr in "${dns6list[@]}"; do
                    [[ $(validip6 "$dns6addr") -eq 0 ]] || dns6ok=0
                done
            fi
            if [[ $dns6ok -ne 1 ]]; then
                echo "$1 requires ADDR[,ADDR...] IPv6 addresses after, like fd00::53,fd00::54"
                usage
                exit 3
            fi
            sDHCP6_dns="$2"
            shift 2
            ;;
        --dhcp-engine)
            # A closed set: the value picks the package, the service and the
            # config generator. An explicit value overrides the saved or
            # automatic choice (resolveDHCPEngine never picks dnsmasq itself).
            case ${2,,} in
                isc|kea|dnsmasq) sDHCP_engine="${2,,}" ;;
                *) echo "$1 must be isc, kea or dnsmasq"; usage; exit 3 ;;
            esac
            shift 2
            ;;
        --dhcp-proxy)
            # Proxy mode means FOG runs the DHCP service, so it implies -s/-e's
            # "set DHCP up". Whether the engine is dnsmasq is checked after
            # .fogsettings is read, because the engine may be a saved one.
            sDHCP_proxy="yes"
            sDHCP_enabled="yes"
            shift
            ;;
        --no-dhcp-proxy)
            sDHCP_proxy="no"
            shift
            ;;
        --dnsmasq-dns)
            # The engine check runs after .fogsettings is read, as for --dhcp-proxy.
            sDHCP_dnsmasq_dns="yes"
            shift
            ;;
        --no-dnsmasq-dns)
            sDHCP_dnsmasq_dns="no"
            shift
            ;;
        --dnsmasq-domain)
            # Validated here: the value goes straight into the dnsmasq config.
            if [[ $(validhostname "${2}") -ne 0 || $2 != *[a-zA-Z0-9]* ]]; then
                echo "$1 requires a valid domain name after, like fogmobile.test"
                usage
                exit 3
            fi
            sDHCP_dnsmasq_domain="${2,,}"
            shift 2
            ;;
        --no-dnsmasq-domain)
            sDHCP_dnsmasq_domain="no"
            shift
            ;;
        --dhcp6-stateless)
            # Checked after .fogsettings is read, as for --dnsmasq-dns.
            sDHCP6_stateless="yes"
            shift
            ;;
        --no-dhcp6-stateless)
            sDHCP6_stateless="no"
            shift
            ;;
        --dhcp6-slaac)
            # Checked after .fogsettings is read, as for --dhcp6-stateless.
            sDHCP6_slaac="yes"
            shift
            ;;
        --no-dhcp6-slaac)
            sDHCP6_slaac="no"
            shift
            ;;
        --dhcp6-boot-only)
            # Checked after .fogsettings is read, as for --dhcp6-slaac.
            sDHCP6_boot_only="yes"
            shift
            ;;
        --no-dhcp6-boot-only)
            sDHCP6_boot_only="no"
            shift
            ;;
        --dhcp6-ra)
            # A closed set: the value decides whether clients route through FOG.
            case ${2,,} in
                prefix|router) sDHCP6_ra="${2,,}" ;;
                *) echo "$1 must be prefix or router"; usage; exit 3 ;;
            esac
            shift 2
            ;;
        --no-dhcp6-ra)
            sDHCP6_ra="no"
            shift
            ;;
        --internal-domain)
            if [[ $(validhostname "${2}") -ne 0 ]]; then
                echo "$1 requires a valid domain name after"
                usage
                exit 3
            fi
            sPKI_allowed_domain_names="${sPKI_allowed_domain_names:+${sPKI_allowed_domain_names} }${2}"
            shift 2
            ;;
        --internal-subnet)
            # address, or address/prefixlen, or address/netmask. Validated here
            # rather than at use: an unchecked value reaches an OpenSSL
            # extension config, and a malformed one there fails to build the
            # certificate with an error that names neither the flag nor the
            # value.
            if [[ $(validip "${2%%/*}") -ne 0 ]]; then
                echo "$1 requires a subnet like 10.20.30.0/24 after"
                usage
                exit 3
            fi
            sPKI_internal_subnets="${sPKI_internal_subnets:+${sPKI_internal_subnets} }${2}"
            shift 2
            ;;
        --web-ca-cert | --web-ca-key | --web-ca-root | --secureboot-ca-cert \
            | --client-cert | --client-key)
            if [[ ! -f $2 ]]; then
                echo "$1 requires a readable file after"
                usage
                exit 3
            fi
            case $1 in
                --web-ca-cert)    sImportWebCACert="$2" ;;
                --web-ca-key)     sImportWebCAKey="$2" ;;
                --web-ca-root)    sImportWebCARoot="$2" ;;
                # The client-communication keypair, which every registered
                # fog-client pins. Named so it can be supplied rather than only
                # dropped at the canonical paths by hand -- the client zone was
                # the last one an admin could not point at their own files.
                #
                # These name the leaf itself, not a CA: there is no intermediate
                # in this zone, because fog-client pins the root and the leaf is
                # signed by it directly.
                --client-cert)    sPKI_client_encrypt_cert="$2" ;;
                --client-key)     sPKI_client_encrypt_key="$2" ;;
                # The Secure Boot zone's anchor: what gets ENROLLED in
                # firmware. Pairs with --secure-boot-key/--secure-boot-cert,
                # which name the leaf that actually signs. Supplying only the
                # leaf pair (the historic form) still works and enrolls that
                # certificate, exactly as before.
                --secureboot-ca-cert) sPKI_sb_ca_cert="$2" ;;
            esac
            shift 2
            ;;
        --channel)
            # Validated here rather than at use: normalizeChannel is the one
            # place that knows the vocabulary, including the retired
            # stable/staging/dev spellings, and a typo caught before the run
            # starts is worth far more than one caught after the installer has
            # begun rewriting the server.
            if schannel="$(normalizeChannel "${2}" 2>/dev/null)"; then
                sFOG_update_channel="$schannel"
            else
                echo "$1 requires one of: stable, patches, beta, rc"
                usage
                exit 3
            fi
            shift 2
            ;;
        --auto-update)
            # getopt hands an optional argument over as $2, empty when absent.
            if [[ -z ${2} ]]; then
                sAutoUpdate=on
            elif validAutoUpdateChannel "$(normalizeChannel "${2}" 2>/dev/null)"; then
                sAutoUpdate="$(normalizeChannel "${2}")"
            else
                echo "$1 requires one of: stable, patches, beta, rc"
                usage
                exit 3
            fi
            sNoAutoUpdate=""
            shift 2
            ;;
        --no-auto-update)
            sNoAutoUpdate=1
            sAutoUpdate=""
            shift
            ;;
        --kernel-backup-count)
            if [[ -n "${2}" && "${2}" =~ ^[0-9]+$ && "${2}" -ge 1 ]]; then
                sBOOT_kernel_backups_kept="${2}"
            else
                echo "$1 requires a positive integer after"
                usage
                exit 3
            fi
            shift 2
            ;;
        --restore-kernel-backup)
            srestoreKernelBackup=1
            shift
            ;;
        --fos-channel)
            # GH-2369: which FOS release downloadfiles() fetches on a release
            # install. Validated here so a typo stops the run before it starts.
            if [[ ${2} == release || ${2} == latest ]]; then
                sBOOT_fos_channel="${2}"
            else
                echo "$1 requires one of: release, latest"
                usage
                exit 3
            fi
            shift 2
            ;;
        --)
            shift
            break
            ;;
        *)
            # Nothing below shifts $1, so an option that getopt accepts but no
            # branch above handles used to spin here forever at 100% CPU rather
            # than failing. That was reachable for every letter left in
            # $shortopts after its handler was removed. Fail loudly instead.
            echo "Error: unhandled option '$1'. This is an installer bug --"
            echo "please report it at https://github.com/FOGProject/fogproject/issues"
            exit 10
            ;;
    esac
done


# This parse used to be inline here, and the family map it feeds used to be
# inline in lib/common/input.sh -- two halves of one question, neither able to
# see the other, and already drifted: input.sh knew *mageia* and this did not.
# Both now come from detectOSFamily(), which bin/bootstrap.sh's own copy is
# kept in step with by tests/detect-os-family.test.sh.
#
# Called directly, never as $(...): it sets linuxReleaseName, OSVersion,
# linuxReleaseName_lower and osfamily as globals, and a subshell would lose
# all four.
#
# Its non-zero return is deliberately ignored. An unrecognized distro was never
# fatal here -- input.sh suggests Redhat and the admin corrects it at the
# prompt -- and making it fatal now would refuse installs that work today.
detectOSFamily
listPackages

# detectOSFamily() sets OSVersion; the installer needs no lsb_release.
# See tests/installer-no-lsb-release.test.sh.

# GH-850: establish the FOG base directory BEFORE lib/common/config.sh, because
# servicedst/servicelogs/snapindir and the .fogsettings location all derive from
# it. Precedence, highest first:
#
#   1. --fogprogramdir           explicit, this run
#   2. an exported $fogprogramdir  scripted installs
#   3. /etc/fog/fog.conf         what the last install recorded
#   4. /opt/fog                  the default, applied by config.sh
#
# .fogsettings is deliberately NOT in that list: it lives at
# $fogprogramdir/.fogsettings, so it cannot be what tells us where to look.
# That is why the pointer file exists.
[[ -z $fogprogramdir && -r /etc/fog/fog.conf ]] && . /etc/fog/fog.conf
[[ -n $sfogprogramdir ]] && fogprogramdir="$sfogprogramdir"
fogprogramdir="${fogprogramdir%/}"
# #4441: before config.sh, which can already make links for the database service,
# and before the EXIT trap, so a refused run names no commit to go back to.
# --uninstall --dry-run removes nothing, so it takes no lock.
dryUninstall=""
[[ $douninstall -eq 1 && $uninstalldryrun -eq 1 ]] && dryUninstall=1
if [[ -z $dryUninstall ]]; then
    takeInstallLock || exit 8
    # The other run ended after the look above. It can have moved the checkout,
    # and this run has already read its version and functions from it.
    if [[ -n $otherInstall ]]; then
        echo " * Another FOG installation or update was running when this one started."
        echo " | It is done now. Nothing was changed by this one. Start it again."
        exit 8
    fi
fi
. ../lib/common/config.sh

# Armed here because config.sh has just resolved FOG_git_path, and disarmed by
# nothing: offerRevert reads FOG_last_good_commit at exit, so it sees whatever
# .fogsettings and the run itself settled on rather than the value at the time
# the trap was set.
#
# A trap rather than a call inside errorStat, because errorStat is not the only
# way this script leaves -- and the offer is worth making however it failed.
#
# _reopenTftpGate first (see its header for why); $? is saved before it, so
# offerRevert still sees the exit status.
trap '_exitrc=$?; _reopenTftpGate; offerRevert $_exitrc' EXIT
# Captured after config.sh so the /opt/fog default is included, and re-asserted
# once .fogsettings has been sourced below. A stale fogprogramdir line in that
# file must not silently relocate the install half-way through a run, after
# config.sh has already derived servicedst/servicelogs from it.
resolvedfogprogramdir="$fogprogramdir"
# Same reasoning as resolvedfogprogramdir immediately above: fog_git_path is
# where THIS run of installfog.sh actually lives, computed by config.sh from
# $workingdir. Captured here so it can be re-asserted after .fogsettings is
# sourced below, the same way resolvedfogprogramdir is -- otherwise a stale
# path recorded from a moved/re-cloned checkout would silently win.
resolvedfoggitpath="${FOG_git_path}"
[[ -z ${DHCP_dns_server_ip} ]] && DHCP_dns_server_ip=""
[[ -z ${SVC_user} ]] && SVC_user=""
[[ -z ${SVC_password} ]] && SVC_password=""
[[ -z ${FOG_os_id} ]] && FOG_os_id=""
[[ -z ${FOG_os_name} ]] && FOG_os_name=""
[[ -z ${DHCP_enabled} ]] && DHCP_enabled=""
[[ -z ${FOG_install_type} ]] && FOG_install_type=""
[[ -z ${NET_interface} ]] && NET_interface=""
[[ -z ${NET_fog_server_ip} ]] && NET_fog_server_ip=""
[[ -z ${NET_hostname} ]] && NET_hostname=""
[[ -z ${DHCP_router} ]] && DHCP_router=""
[[ -z ${STORAGE_rebuild_nfs_exports} ]] && STORAGE_rebuild_nfs_exports="yes"
[[ -z ${FOG_install_lang} ]] && FOG_install_lang="no"
[[ -z $guessdefaults ]] && guessdefaults=1
[[ -z $doupdate ]] && doupdate=1
[[ -z $ignorehtmldoc ]] && ignorehtmldoc=0
# NO default here, deliberately -- not even http, which is what this line used
# to write. WEB_url_proto is forced to https for everyone further down, after
# .fogsettings has been sourced, and the WEB_https_redirect migration in between
# has to tell a PERSISTED https (the only evidence an admin ever asked for -S)
# from a defaulted one.
#
# Defaulting it here defeated both steps. migrateDeprecatedKeys' seed is
# `[[ -z ${WEB_url_proto} ]] && WEB_url_proto="$httpproto"`, and this line had
# already made it non-empty, so on a pre-1.6 upgrade that seed could never fire:
# a server that had been running httpproto=https reached the redirect migration
# holding http and came out with WEB_https_redirect=no -- its redirect switched
# off by the upgrade, silently. Nothing reads WEB_url_proto between here and that
# seed, and it is assigned unconditionally afterward, so leaving it unset costs
# nothing.
[[ -z $externalca ]] && externalca="no"
[[ -z ${DB_name} ]] && DB_name="fog"
[[ -z ${BOOT_tftp_options} ]] && BOOT_tftp_options=""
[[ -z $fogpriorconfig ]] && fogpriorconfig="$fogprogramdir/.fogsettings"
#clearScreen
if [[ -z $* || $* != +(-h|-?|--help|--uninstall) ]]; then
    # A dry run has no lock (#4441), so another run can be writing these logs.
    if [[ -z $dryUninstall ]]; then
        echo > "$workingdir/error_logs/foginstall.log"
        _scrubLoggedPasswords "$workingdir"/error_logs/*.log
    fi
    exec &> >(tee -a "$workingdir/error_logs/foginstall.log")
fi
displayBanner
echo -e "   Version: $version Installer/Updater\n"
checkSELinux
# Whether this machine has EVER had FOG installed, captured before anything
# writes .fogsettings. ADR 0023 Decision 7 applies a bounded retention default
# to new installs and never to upgrades, and this is the only signal that can
# tell them apart -- $doupdate says whether an upgrade was ATTEMPTED, which is
# a different question and is 0 for --no-upgrade on a server that has been
# running for years.
priorInstall=0
[[ -f $fogpriorconfig ]] && priorInstall=1
case $doupdate in
    1)
        if [[ -f $fogpriorconfig ]]; then
            echo -e "\n * Found FOG Settings from previous install at: $fogprogramdir/.fogsettings\n"
            echo -n " * Performing upgrade using these settings"
            . "$fogpriorconfig"
            # GH-850: .fogsettings records fogprogramdir but does not control
            # it (see writeFogSettings). Re-assert before doOSSpecificIncludes,
            # which derives snapindir from it.
            fogprogramdir="$resolvedfogprogramdir"
            FOG_git_path="$resolvedfoggitpath"
            # GH-1120 (this bug): doOSSpecificIncludes cases on FOG_os_id, so
            # it is the FIRST consumer of a renamed key -- earlier than the
            # migration block, which used to run only after this whole case
            # statement. Upgrading a server whose .fogsettings predates the
            # rename therefore reached here with FOG_os_id unset, fell to the
            # `*)` arm, and printed "Sorry, answer not recognized".
            #
            # It did not exit: that arm blanks FOG_os_id and returns, so the
            # distro config was never sourced and $webdirdest/$tftpdirdst
            # stayed empty -- which made the `*$webdirdest*` guard below match
            # EVERY directory, so the install then also refused to run from a
            # path that was perfectly fine. One empty variable, two misleading
            # messages, neither naming the real cause.
            #
            # Migrating before the first consumer rather than after the case is
            # what fixes it. Idempotent: every line is guarded on the NEW key
            # being empty, so the call at the end of the case is a no-op here.
            migrateDeprecatedKeys
            # The DHCP/DNS/RA keys moved to .fognetwork (#2267). It is PARSED,
            # never sourced, and it loads after .fogsettings so that a server
            # with both (a rollback, a hand edit) takes the newer file's value.
            # A server with no .fognetwork yet keeps what .fogsettings just
            # gave it; writeUpdateFile moves those values on this run. Before
            # doOSSpecificIncludes so the distro defaults still fill only what
            # is empty. The -s/-e/--dhcp* flags apply further down and win.
            loadNetworkSettings "$fogprogramdir/.fognetwork"
            # The DHCP reservations the generators emit (#2267). Data, never sourced.
            loadReservations "$fogprogramdir/.fogreservations"
            # The local DNS records the dnsmasq generator emits (#2267). Data, never sourced.
            loadDnsRecords "$fogprogramdir/.fogdnsrecords"
            # The DHCP scopes the generators emit (#2313). Data, never sourced.
            loadScopes "$fogprogramdir/.fogscopes"
            doOSSpecificIncludes
            # This was `STORAGE_rebuild_nfs_exports=${STORAGE_rebuild_nfs_exports}` -- a self-assignment that did
            # nothing, so -E was silently discarded on upgrades: the handler
            # wrote blexports directly and the .fogsettings sourced just above
            # overwrote it (blexports is a managed key). -E/-s/-e now use the
            # s-prefixed shadows every other flag uses, which is what
            # 0d49b78e1 introduced the convention for.
            [[ -n ${sSTORAGE_rebuild_nfs_exports} ]] && STORAGE_rebuild_nfs_exports=${sSTORAGE_rebuild_nfs_exports}
            [[ -n ${sBOOT_external_tftp_server} ]] && BOOT_external_tftp_server=${sBOOT_external_tftp_server}
            [[ -n ${sDB_backup_path} ]] && DB_backup_path=${sDB_backup_path}
            [[ -n ${sWEB_root_set} ]] && WEB_root=${sWEB_root}
            [[ -n ${sWEB_docroot} ]] && WEB_docroot=${sWEB_docroot}
            [[ -n $signorehtmldoc ]] && ignorehtmldoc=$signorehtmldoc
            [[ -n ${sFOG_copy_back_old} ]] && FOG_copy_back_old=${sFOG_copy_back_old}
        else
            # No .fogsettings but a .fognetwork: load it anyway, or the write at
            # the end of the run would replace its values with defaults.
            loadNetworkSettings "$fogprogramdir/.fognetwork"
            loadReservations "$fogprogramdir/.fogreservations"
            loadDnsRecords "$fogprogramdir/.fogdnsrecords"
            loadScopes "$fogprogramdir/.fogscopes"
        fi
        ;;
    *)
        echo -e "\n * FOG Installer will NOT attempt to upgrade from\n    previous version of FOG."
        ;;
esac
migrateDeprecatedKeys
# --- WEB_url_proto / WEB_https_redirect migration ---------------------------
#
# Runs after .fogsettings is sourced and BEFORE the flags below, so the order
# stays: explicit flag > persisted value > migrated value.
#
# ${WEB_url_proto} used to mean three unrelated things at once -- "FOG uses HTTPS for
# its own URLs", "redirect HTTP to HTTPS", and "rebuild iPXE with the CA baked
# in". They are separate keys now. Splitting them needs one guess made once,
# about existing servers:
#
#   An existing WEB_url_proto=https is the ONLY evidence its admin ever asked for
#   -S, so seed WEB_https_redirect from it. Everybody else gets no redirect,
#   is the point -- trust in FOG's CA reaches a client when fog-client installs
#   it there, so on a fresh server a forced redirect breaks exactly the
#   machines that cannot fix themselves.
#
# Guarded on WEB_https_redirect being unset, so it fires once. After that it is
# persisted and this branch can never re-run -- which matters, because an admin
# who turns the redirect off must not have it turned back on by the next
# upgrade re-reading WEB_url_proto.
if [[ -z ${WEB_https_redirect} ]]; then
    [[ ${WEB_url_proto} == https ]] && WEB_https_redirect="yes" || WEB_https_redirect="no"
fi
# Safe for everyone: 443 already listens on every install (both web servers
# emit their :443 vhost in both arms), and no redirect follows from this.
WEB_url_proto="https"
[[ -z ${PKI_web_cert_publicly_trusted} ]] && PKI_web_cert_publicly_trusted="no"
[[ -z ${BOOT_rebuild_ipxe_with_my_ca} ]] && BOOT_rebuild_ipxe_with_my_ca="no"
# Which management URL _managementUrls() prints first when the install finishes.
# Normalized rather than defaulted-if-empty: `address` is the only value that
# means anything else, so a typo in a hand-edited .fogsettings resolves to the
# default instead of silently reordering the output, and the file is rewritten
# with the spelling that was actually used. Nothing here is worth failing an
# install over -- it is two lines of closing text.
[[ ${WEB_url_primary} == address ]] || WEB_url_primary="name"

# --- --install-mode ----------------------------------------------------------
#
# A preset over the model, never a replacement for it: it writes the same four
# keys an admin could set individually. Applied BEFORE the discrete flags, so
# `--install-mode public-cert --no-rebuild-ipxe-with-my-ca` means what it reads
# like -- each discrete key overrides its own field and nothing else.
#
# Seeded from the persisted ${FOG_install_mode} when no --install-mode was given
# this run, which is what makes the choice survive an upgrade. Two things follow
# from it, and both were bugs before:
#
#   * promptInstallMode() no longer re-asks a question already answered. It used
#     to key only on the run-scoped s* shadows, so every interactive upgrade got
#     the four-mode menu again -- and a bare Enter there takes the `standard`
#     default, which _applyInstallMode then wrote over a public-cert or embed-ca
#     server. The admin's choice was silently reverted, then persisted.
#   * `--install-mode http-only` persists at last. WEB_url_proto is forced to
#     https unconditionally a few lines above, so http-only left no trace in the
#     four keys and could not be recovered from them -- it had to be passed
#     again on every upgrade or it reverted, which the docs had to warn about.
#     Running here, AFTER that line, is what lets the preset win.
[[ -z $sinstallMode ]] && sinstallMode="${FOG_install_mode}"
_applyInstallMode

# evaluation of command line options
[[ -n ${sWEB_https_redirect} ]] && WEB_https_redirect=${sWEB_https_redirect}
[[ -n ${sPKI_web_cert_publicly_trusted} ]] && PKI_web_cert_publicly_trusted=${sPKI_web_cert_publicly_trusted}
[[ -n ${sBOOT_rebuild_ipxe_with_my_ca} ]] && BOOT_rebuild_ipxe_with_my_ca=${sBOOT_rebuild_ipxe_with_my_ca}
[[ -n ${sNET_hostname} ]] && NET_hostname=${sNET_hostname}
# sextraServerNames, not sPKI_san_dns_names. The rename that produced the
# PKI_ prefix reached this line but not the --extra-server-name handler that
# feeds it, so this expanded an array nothing ever assigns: the guard saw the
# names, the assignment wrote the empty string, and every --extra-server-name
# was silently discarded -- including on the ACME/public-cert installs that
# exist to carry an extra name.
[[ ${#sextraServerNames[@]} -gt 0 ]] && PKI_san_dns_names="${sextraServerNames[*]}"
# GH-2598: the same for --extra-server-ip. Given now -> exactly that set;
# not given -> the value .fogsettings holds stays.
[[ ${#sextraServerIps[@]} -gt 0 ]] && PKI_extra_ip_addresses="${sextraServerIps[*]}"
[[ -n ${sDHCP_range_start} ]] && DHCP_range_start=${sDHCP_range_start}
[[ -n ${sDHCP_range_end} ]] && DHCP_range_end=${sDHCP_range_end}
# After .fogsettings, so the flag beats a recorded pool. Never implies anything
# else: DHCPv6 stays off unless this was given now or on an earlier run.
[[ -n ${sDHCP6_range_start} ]] && DHCP6_range_start=${sDHCP6_range_start}
[[ -n ${sDHCP6_range_end} ]] && DHCP6_range_end=${sDHCP6_range_end}
[[ -n ${sDHCP6_dns} ]] && DHCP6_dns=${sDHCP6_dns}
# The DNS list lives in the DHCPv6 config. Without a pool there is no such config.
[[ -n ${sDHCP6_dns} && -z ${DHCP6_range_start} && ${DHCP6_stateless} != yes && ${sDHCP6_stateless} != yes ]] && echo " * Warning: --dhcp6-dns has no effect without --dhcp6-range or --dhcp6-stateless."
# -s/-e imply "set DHCP up". These were written directly by the handlers, so on
# an upgrade the .fogsettings sourced above overwrote them (both are managed
# keys) and the ranges were accepted while DHCP configuration stayed off.
[[ -n ${sDHCP_enabled} ]] && DHCP_enabled=${sDHCP_enabled}
# An explicit --dhcp-engine beats the saved one: the admin is opting in.
[[ -n ${sDHCP_engine} ]] && DHCP_engine=${sDHCP_engine}
# --no-dhcp-proxy on a proxy install must not turn fog-dnsmasq into a full DHCP
# server by itself: that would hand out addresses on a network that has its own
# DHCP server. DHCP goes off, unless this run also gives a pool with -s or -e.
if [[ ${sDHCP_proxy} == no && ${DHCP_proxy} == yes ]]; then
    if [[ -n ${sDHCP_range_start}${sDHCP_range_end} ]]; then
        echo " * --no-dhcp-proxy: FOG now serves addresses itself (full DHCP, pool from -s/-e)."
    else
        DHCP_enabled="no"
        echo " * --no-dhcp-proxy: FOG DHCP is turned off. Add -s and -e to serve addresses instead."
    fi
fi
[[ ${sDHCP_proxy} == yes ]] && DHCP_proxy=yes
[[ ${sDHCP_proxy} == no ]] && DHCP_proxy=""
# proxyDHCP exists only in the dnsmasq engine. The flag given now is a usage
# error; a saved proxy setting left over from a dnsmasq run is dropped with a note.
if [[ -n ${DHCP_proxy} && ${DHCP_engine,,} != dnsmasq ]]; then
    if [[ ${sDHCP_proxy} == yes ]]; then
        echo "--dhcp-proxy requires --dhcp-engine dnsmasq"
        usage
        exit 3
    fi
    echo " * Note: proxyDHCP is dnsmasq only; clearing the saved --dhcp-proxy setting."
    DHCP_proxy=""
    # Same hazard as --no-dhcp-proxy: the new engine would serve a default pool
    # on a network that has its own DHCP server. DHCP goes off without -s or -e.
    if [[ -z ${sDHCP_range_start}${sDHCP_range_end} ]]; then
        DHCP_enabled="no"
        echo " * FOG DHCP is turned off. Add -s and -e to serve addresses with ${DHCP_engine}."
    fi
fi
[[ ${sDHCP_dnsmasq_dns} == yes ]] && DHCP_dnsmasq_dns=yes
[[ ${sDHCP_dnsmasq_dns} == no ]] && DHCP_dnsmasq_dns=""
# FOG's DNS runs inside fog-dnsmasq, so it needs the dnsmasq engine.
# The flag given now is a usage error. A saved setting is dropped with a note.
if [[ -n ${DHCP_dnsmasq_dns} && ${DHCP_engine,,} != dnsmasq ]]; then
    if [[ ${sDHCP_dnsmasq_dns} == yes ]]; then
        echo "--dnsmasq-dns requires --dhcp-engine dnsmasq"
        usage
        exit 3
    fi
    echo " * Note: FOG's DNS is dnsmasq only; clearing the saved --dnsmasq-dns setting."
    DHCP_dnsmasq_dns=""
fi
# The local domain lives in fog-dnsmasq's DNS, so it needs --dnsmasq-dns.
[[ -n ${sDHCP_dnsmasq_domain} && ${sDHCP_dnsmasq_domain} != no ]] && DHCP_dnsmasq_domain=${sDHCP_dnsmasq_domain}
[[ ${sDHCP_dnsmasq_domain} == no ]] && DHCP_dnsmasq_domain=""
if [[ -n ${DHCP_dnsmasq_domain} && -z ${DHCP_dnsmasq_dns} ]]; then
    if [[ -n ${sDHCP_dnsmasq_domain} ]]; then
        echo "--dnsmasq-domain requires --dnsmasq-dns"
        usage
        exit 3
    fi
    echo " * Note: FOG's DNS is off; clearing the saved --dnsmasq-domain setting."
    DHCP_dnsmasq_domain=""
fi
# Stateless DHCPv6 and router advertisements live in fog-dnsmasq too, so each
# follows the --dnsmasq-dns rule: a flag given now with another engine is a
# usage error, and a saved setting is dropped with a note.
[[ ${sDHCP6_stateless} == yes ]] && DHCP6_stateless=yes
[[ ${sDHCP6_stateless} == no ]] && DHCP6_stateless=""
[[ ${sDHCP6_ra} == prefix || ${sDHCP6_ra} == router ]] && DHCP6_ra=${sDHCP6_ra}
[[ ${sDHCP6_ra} == no ]] && DHCP6_ra=""
if [[ -n ${DHCP6_stateless} && ${DHCP_engine,,} != dnsmasq ]]; then
    if [[ ${sDHCP6_stateless} == yes ]]; then
        echo "--dhcp6-stateless requires --dhcp-engine dnsmasq"
        usage
        exit 3
    fi
    echo " * Note: stateless DHCPv6 is dnsmasq only; clearing the saved --dhcp6-stateless setting."
    DHCP6_stateless=""
fi
# A pool and stateless are two answers to one question. The one given now wins
# over a saved one; both given now is a usage error.
if [[ -n ${DHCP6_stateless} && -n ${DHCP6_range_start} ]]; then
    if [[ ${sDHCP6_stateless} == yes && -n ${sDHCP6_range_start} ]]; then
        echo "--dhcp6-stateless and --dhcp6-range cannot be used together"
        usage
        exit 3
    elif [[ -n ${sDHCP6_range_start} ]]; then
        echo " * Note: --dhcp6-range replaces the saved --dhcp6-stateless setting."
        DHCP6_stateless=""
    else
        echo " * Note: --dhcp6-stateless replaces the saved DHCPv6 pool ${DHCP6_range_start}-${DHCP6_range_end}."
        DHCP6_range_start=""
        DHCP6_range_end=""
    fi
fi
if [[ -n ${DHCP6_ra} ]]; then
    ranote=""
    if [[ ${DHCP_engine,,} != dnsmasq ]]; then
        ranote="--dhcp6-ra requires --dhcp-engine dnsmasq"
    elif [[ -z ${DHCP6_range_start} && -z ${DHCP6_stateless} ]]; then
        ranote="--dhcp6-ra requires --dhcp6-range or --dhcp6-stateless"
    fi
    if [[ -n $ranote && -n ${sDHCP6_ra} ]]; then
        echo "$ranote"
        usage
        exit 3
    elif [[ -n $ranote ]]; then
        echo " * Note: ${ranote}; clearing the saved setting."
        DHCP6_ra=""
    fi
fi
# --dhcp6-slaac adds the A flag to the router advertisement of a stateful pool.
# It follows the --dhcp6-ra rule: a flag given now that cannot work is a usage
# error, and a saved setting that no longer can work is dropped with a note.
# It runs after the --dhcp6-ra check, which may have cleared a saved RA.
[[ ${sDHCP6_slaac} == yes ]] && DHCP6_slaac=yes
[[ ${sDHCP6_slaac} == no ]] && DHCP6_slaac=""
if [[ -n ${DHCP6_slaac} ]]; then
    slaacnote=""
    if [[ ${DHCP_engine,,} != dnsmasq ]]; then
        slaacnote="--dhcp6-slaac requires --dhcp-engine dnsmasq"
    elif [[ -n ${DHCP6_stateless} ]]; then
        slaacnote="--dhcp6-slaac cannot be used with --dhcp6-stateless (stateless already uses SLAAC); it needs a stateful --dhcp6-range"
    elif [[ -z ${DHCP6_range_start} ]]; then
        slaacnote="--dhcp6-slaac requires --dhcp6-range"
    elif [[ -z ${DHCP6_ra} ]]; then
        slaacnote="--dhcp6-slaac requires --dhcp6-ra (slaac only changes the router advertisement this server sends)"
    fi
    if [[ -n $slaacnote && -n ${sDHCP6_slaac} ]]; then
        echo "$slaacnote"
        usage
        exit 3
    elif [[ -n $slaacnote ]]; then
        echo " * Note: ${slaacnote}; clearing the saved --dhcp6-slaac setting."
        DHCP6_slaac=""
    fi
fi
# --dhcp6-boot-only limits the primary DHCPv6 pool to network boot clients. The
# rule follows --dhcp6-slaac: a flag given now that cannot work is a usage error,
# and a saved setting that no longer can work is dropped with a note. It runs
# after the slaac check, which may have cleared a saved slaac. With dnsmasq's own
# router advertisement it needs slaac, or the advertisement has M and no A flag
# and the clients that get no address have no SLAAC address either.
[[ ${sDHCP6_boot_only} == yes ]] && DHCP6_boot_only=yes
[[ ${sDHCP6_boot_only} == no ]] && DHCP6_boot_only=""
if [[ -n ${DHCP6_boot_only} ]]; then
    bootnote=""
    if [[ ${DHCP_engine,,} != dnsmasq && ${DHCP_engine,,} != kea ]]; then
        bootnote="--dhcp6-boot-only requires --dhcp-engine dnsmasq or kea"
    elif [[ -n ${DHCP6_stateless} ]]; then
        bootnote="--dhcp6-boot-only cannot be used with --dhcp6-stateless (stateless has no pool); it needs a stateful --dhcp6-range"
    elif [[ -z ${DHCP6_range_start} ]]; then
        bootnote="--dhcp6-boot-only requires --dhcp6-range"
    elif [[ ${DHCP_engine,,} == dnsmasq && -n ${DHCP6_ra} && -z ${DHCP6_slaac} ]]; then
        bootnote="--dhcp6-boot-only with --dhcp6-ra requires --dhcp6-slaac (clients outside the pool need the A flag to get a SLAAC address)"
    fi
    if [[ -n $bootnote && -n ${sDHCP6_boot_only} ]]; then
        echo "$bootnote"
        usage
        exit 3
    elif [[ -n $bootnote ]]; then
        echo " * Note: ${bootnote}; clearing the saved --dhcp6-boot-only setting."
        DHCP6_boot_only=""
    fi
fi
[[ -n ${sPKI_client_cert_dir} ]] && PKI_client_cert_dir=${sPKI_client_cert_dir}
[[ -n ${sPKI_client_encrypt_cert} ]] && PKI_client_encrypt_cert=${sPKI_client_encrypt_cert}
[[ -n ${sPKI_client_encrypt_key} ]] && PKI_client_encrypt_key=${sPKI_client_encrypt_key}
[[ -n $srecreateCA ]] && recreateCA=$srecreateCA
[[ -n $srecreateKeys ]] && recreateKeys=$srecreateKeys
[[ -n $sexternalca ]] && externalca=$sexternalca
[[ -n ${sWEB_docroot} ]] && WEB_docroot=${sWEB_docroot}
[[ -n ${sWEB_root_set} ]] && WEB_root=${sWEB_root}
[[ -n ${sDB_backup_path} ]] && DB_backup_path=${sDB_backup_path}
[[ -n $sexitFail ]] && exitFail=$sexitFail
[[ -n ${sBOOT_external_tftp_server} ]] && BOOT_external_tftp_server=${sBOOT_external_tftp_server}
[[ -n ${sPKI_sb_codesign_key} ]] && PKI_sb_codesign_key=${sPKI_sb_codesign_key}
[[ -n ${sPKI_sb_codesign_cert} ]] && PKI_sb_codesign_cert=${sPKI_sb_codesign_cert}
[[ -n ${sPKI_sb_enabled} ]] && PKI_sb_enabled=${sPKI_sb_enabled}
[[ -n ${sBOOT_kernel_backups_kept} ]] && BOOT_kernel_backups_kept=${sBOOT_kernel_backups_kept}
# Applied after .fogsettings is sourced, and only when given, so a plain re-run
# or updatefog.sh keeps the FOS channel this server already recorded.
[[ -n ${sBOOT_fos_channel} ]] && BOOT_fos_channel=${sBOOT_fos_channel}
# Applied here, after .fogsettings has been sourced, so an explicit --channel
# wins over the recorded one -- and only when given, so a plain re-run never
# silently retargets a server that already chose a channel. config.sh has
# already derived a default from the checked-out branch for a first install.
recordedUpdateChannel="${FOG_update_channel}"
[[ -n ${sFOG_update_channel} ]] && FOG_update_channel=${sFOG_update_channel}
# After --channel, so a bare --auto-update follows the channel just given.
resolveAutoUpdate || { usage; exit 3; }
# Applied here, after .fogsettings is sourced, so an explicit flag beats a
# persisted value. A persisted value does NOT beat the computed default any
# more: netbootproto is re-derived every run unless netbootProtoForced records
# that somebody actually passed --netboot-proto. It used to, and that is how a
# value one run derived went on overriding the keys it was derived from.
[[ -n ${sBOOT_url_proto} ]] && BOOT_url_proto=${sBOOT_url_proto}
[[ -n ${sBOOT_dhcp_delay_seconds} ]] && BOOT_dhcp_delay_seconds=${sBOOT_dhcp_delay_seconds}
# An explicit empty --ipxe-ntp arrives as "no" and clears the saved value.
[[ -n ${sBOOT_ipxe_ntp_server} && ${sBOOT_ipxe_ntp_server} != no ]] && BOOT_ipxe_ntp_server=${sBOOT_ipxe_ntp_server}
[[ ${sBOOT_ipxe_ntp_server} == no ]] && BOOT_ipxe_ntp_server=""
[[ -n ${sBOOT_uefi_bootfile} ]] && BOOT_uefi_bootfile=${sBOOT_uefi_bootfile}
# Record the shape, AFTER the discrete flags above have had their say.
#
# A preference, not a record: it is the admin's declared answer to "how should
# this server handle HTTPS, netboot and Secure Boot", and it has to carry
# forward on every upgrade rather than only the run it was made on. Any
# discrete transport flag clears it; the rule and its reason live in
# _recordInstallMode.
_recordInstallMode
# The external-CA IMPORT paths. GH-1120 collapsed six persisted keys
# (extcacert/extcakey/extcaroot from the prompt, webExtCACert/webExtCAKey/
# webExtCARoot from --web-ca-*) that only ever held three values -- and that
# duplication is what silently discarded anything typed at the prompt whenever
# the flags were also given. Both flag spellings now write one run-scoped input,
# and the canonical PKI_web_ca_* slots are set by validateExternalCA() once the
# import has actually been validated.
[[ -n $sImportWebCACert ]] && importWebCACert=$sImportWebCACert
[[ -n $sImportWebCAKey ]] && importWebCAKey=$sImportWebCAKey
[[ -n $sImportWebCARoot ]] && importWebCARoot=$sImportWebCARoot
[[ -n ${sPKI_sb_ca_cert} ]] && PKI_sb_ca_cert=${sPKI_sb_ca_cert}
# Repeatable flags REPLACE the persisted list rather than appending to it, the
# same way --extra-server-name does: an admin re-running with a narrower set
# means that set, and appending would make a value impossible to remove
# without hand-editing .fogsettings.
[[ -n ${sPKI_allowed_domain_names} ]] && PKI_allowed_domain_names=${sPKI_allowed_domain_names}
[[ -n ${sPKI_internal_subnets} ]] && PKI_internal_subnets=${sPKI_internal_subnets}
# --- one boolean encoding ----------------------------------------------------
#
# Deliberately AFTER the flag shadows above, not before them: every source of a
# boolean feeds in by this point -- the value .fogsettings persisted, the value
# the rename seed block copied off a pre-1.6 key, and the value a flag set this
# run -- and the flag layer was itself the worst offender for mixed encodings.
# Normalizing earlier would leave whatever the flags assigned unconverted.
#
# input.sh/newinput.sh are sourced later still and write yes/no directly, since
# they run after this point.
_normalizeBooleanSettings
# Supplying any web-zone CA file implies --external-ca, the same way supplying
# --ca-cert always has. Saves an admin from the "I gave you the files and
# nothing happened" failure, which produces a working install with the wrong
# CA and no error to explain it.
# Derived, never persisted (GH-1120 retired the key). It has to test the IMPORT
# inputs: PKI_web_ca_cert names FOG own Web CA on every ordinary install, so
# testing that would declare every install an external-CA install.
[[ -n $importWebCACert || -n $importWebCAKey || -n $importWebCARoot ]] && externalca="yes"
# Deliberately NOT persisted to .fogsettings: this is a one-shot instruction
# for a single run, not a preference. Persisting it
# would make every later update silently roll the kernels back.
restoreKernelBackup=${srestoreKernelBackup:-0}

# Secure Boot signing is generated by default now (see _ensureSecureBootKeys),
# but an explicitly supplied key is still only meaningful as a pair. Refuse half
# a pair rather than silently leaving kernels unsigned on a server whose admin
# believes they are signed -- that failure only shows up at a client, as a
# Security Policy Violation with nothing on the server to explain it.
if [[ -n ${PKI_sb_codesign_key} || -n ${PKI_sb_codesign_cert} ]]; then
    if [[ -z ${PKI_sb_codesign_key} || -z ${PKI_sb_codesign_cert} ]]; then
        echo " * --secure-boot-key and --secure-boot-cert must be set together"
        exit 9
    fi
    for sbfile in "${PKI_sb_codesign_key}" "${PKI_sb_codesign_cert}"; do
        if [[ ! -r $sbfile ]]; then
            # ${PKI_sb_codesign_key}/${PKI_sb_codesign_cert} may be this run's
            # --secure-boot-key/--secure-boot-cert (staged in
            # ${sPKI_sb_codesign_key}/${sPKI_sb_codesign_cert} below), or they may only be
            # non-empty because .fogsettings recorded a previous run's pair
            # (see writeUpdateFile) -- the two are otherwise indistinguishable
            # once sourced. Only the first is a mistake worth refusing the
            # install over; the second just means an admin removed the file
            # to force a fresh key, and should fall through to
            # _ensureSecureBootKeys() regenerating one, not exit 9 before that
            # function ever runs.
            if [[ -n ${sPKI_sb_codesign_key} || -n ${sPKI_sb_codesign_cert} ]]; then
                echo " * Cannot read Secure Boot signing file: $sbfile"
                exit 9
            fi
            echo " * The Secure Boot key/certificate recorded in .fogsettings is"
            echo "   missing on disk: $sbfile"
            echo "   Treating it as unset and generating a new one."
            PKI_sb_codesign_key=""
            PKI_sb_codesign_cert=""
            PKI_sb_ca_cert=""
            break
        fi
    done
    unset sbfile
fi
# --client-cert / --client-key: only meaningful as a pair, and gated on the
# SHADOWS rather than on the resolved values.
#
# That differs from the Secure Boot pair above and has to. These two are managed
# keys -- canonical-path RECORDS that writeUpdateFile persists on every run --
# so on any upgrade they are non-empty from .fogsettings alone. Testing the
# resolved values would refuse every ordinary upgrade. The shadows are set only
# when a flag was actually passed on this run.
if [[ -n ${sPKI_client_encrypt_cert} || -n ${sPKI_client_encrypt_key} ]]; then
    if [[ -z ${sPKI_client_encrypt_cert} || -z ${sPKI_client_encrypt_key} ]]; then
        echo " * --client-cert and --client-key must be set together"
        echo "   Half a pair cannot be used: fog-client encrypts to the public"
        echo "   half and the server decrypts with the private half, so a"
        echo "   certificate without its key locks out every registered host."
        exit 9
    fi
    # A supplied pair that does not actually pair is a typo, not history, and
    # every registered client stops authenticating the moment it is installed.
    # The admin has just named both files, so say so now rather than letting
    # _createCommLeaf's mismatch warning report it after the fact.
    # The raw modulus, NOT piped through `openssl md5`. That idiom appears
    # elsewhere in this codebase and it defeats the emptiness test below: an
    # unreadable file makes the x509/rsa call print nothing, and `openssl md5`
    # of nothing is the perfectly non-empty MD5 of the empty string. So two
    # unreadable files produce identical non-empty values and "pair".
    ccmod=$(openssl x509 -noout -modulus -in "${sPKI_client_encrypt_cert}" 2>/dev/null)
    ckmod=$(openssl rsa -noout -modulus -in "${sPKI_client_encrypt_key}" 2>/dev/null)
    if [[ -z $ccmod || -z $ckmod ]]; then
        echo " * Could not read --client-cert/--client-key as a certificate and key"
        echo "   cert: ${sPKI_client_encrypt_cert}"
        echo "   key:  ${sPKI_client_encrypt_key}"
        exit 9
    fi
    if [[ $ccmod != "$ckmod" ]]; then
        echo " * --client-cert and --client-key do not pair"
        echo "   cert: ${sPKI_client_encrypt_cert}"
        echo "   key:  ${sPKI_client_encrypt_key}"
        echo "   Installing these would stop every registered fog-client"
        echo "   authenticating, and no re-pin would fix it."
        exit 9
    fi
    unset ccmod ckmod
fi
# Immediately after validation and long before configureHttpd() rebuilds the
# web tree, so a pair the admin parked somewhere that gets deleted is copied
# to safety first. Handles a path from .fogsettings as well as one from this
# run's flags, and no-ops once the recorded path is already protected.
# $fogprogramdir is settled by config.sh above, so the destination is real.
# Not in a dry run: it copies keys and can move the PKI tree, without the lock.
[[ -n $dryUninstall ]] || preserveSecureBootAdminFiles

[[ -f $fogpriorconfig ]] && grep -l webroot $fogpriorconfig >>$error_log 2>&1
case $? in
    0)
        if [[ -n ${WEB_root} ]]; then
            WEB_root=${WEB_root#'/'}
            WEB_root=${WEB_root%'/'}
            [[ -z ${WEB_root} ]] && WEB_root="/" || WEB_root="/${WEB_root}/"
        fi
        ;;
    *)
        [[ -z ${WEB_root} ]] && WEB_root="/fog/"
        ;;
esac
if [[ -z ${DB_backup_path} ]]; then
    DB_backup_path="/home/"
    DB_backup_path="${DB_backup_path%'/'}"
    DB_backup_path="${DB_backup_path#'/'}"
    DB_backup_path="/${DB_backup_path}/"
fi
[[ -n ${sDB_name} ]] && DB_name=${sDB_name}
# --uninstall runs here: late enough that .fogsettings and the distro config
# have been read (both are needed to know what to remove -- docroot, storage
# location, service list, config paths), but before input.sh, which would
# otherwise start prompting about an install nobody asked for.
if [[ $douninstall -eq 1 ]]; then
    # Normally both are already loaded by the upgrade path above. They are not
    # if -U/--no-upgrade was also given, so load them here rather than
    # uninstalling with half the paths unset.
    if [[ -z ${FOG_os_id} ]]; then
        [[ -f $fogprogramdir/.fogsettings ]] && . "$fogprogramdir/.fogsettings"
        [[ -n ${FOG_os_id} ]] && doOSSpecificIncludes >/dev/null
    fi
    uninstallFOG
fi
[[ ! $doupdate -eq 1 || ! ${FOG_installed} -eq 1 ]] && . ../lib/common/input.sh
# ask user input for newly added options like hostname etc.
. ../lib/common/newinput.sh
# GH-954: after BOTH paths that can set ${NET_fog_server_ip} -- fresh detection in
# input.sh, and .fogsettings sourced earlier on an upgrade. An install written
# by an older installer has the multi-line value persisted, so normalizing only
# at detection would leave every upgrade carrying the broken form forward.
normalizeIpAddress
# Forum 18327: after normalizeIpAddress, so it compares the single primary
# address, and before the summary below, so the summary shows what this run
# will use. On an upgrade this is the only check that the recorded address is
# still on the box.
checkServerAddress
# GH-2598: after checkServerAddress, which can rebuild the list from a new NIC.
_applyExtraServerIps
# And --update-dhcp-subnet on the run after one that kept the old DHCP.
_dhcpFollowSubnet
echo
echo "   ######################################################################"
echo "   #     FOG now has everything it needs for this setup, but please     #"
echo "   #   understand that this script will overwrite any setting you may   #"
echo "   #   have setup for services like DHCP, apache, pxe, tftp, and NFS.   #"
echo "   ######################################################################"
echo "   # It is not recommended that you install this on a production system #"
echo "   #        as this script modifies many of your system settings.       #"
echo "   ######################################################################"
echo "   #             This script should be run by the root user.            #"
echo "   #      It will prepend the running with sudo if root is not set      #"
echo "   ######################################################################"
echo "   #            Please see our wiki for more information at:            #"
echo "   ######################################################################"
echo "   #             https://wiki.fogproject.org/wiki/index.php             #"
echo "   ######################################################################"
echo
# Resolve netboot before the summary: without this the summary printed the
# protocol persisted by the PREVIOUS run, so a re-run with --no-public-web-cert
# announced https and then wrote chain http://. promptInstallMode resolves
# again, which covers a mode chosen at the prompt below. It runs this early
# because the external-DHCP boot file rows below depend on it too (GH-2064).
_resolveNetbootProto
echo " * Here are the settings FOG will use:"
echo " * Base Linux: ${FOG_os_name}"
echo " * Detected Linux Distribution: $linuxReleaseName"
echo " * Interface: ${NET_interface}"
echo " * Server IP Address: ${NET_fog_server_ip}"
echo " * Server Subnet Mask: ${NET_subnet_mask}"
echo " * Hostname: ${NET_hostname}"
echo
case ${FOG_install_type} in
    N)
        echo " * Installation Type: Normal Server"
        echo -n " * Internationalization: "
        case ${FOG_install_lang} in
            yes)
                echo "Yes"
                ;;
            *)
                echo "No"
                ;;
        esac
        echo " * Image Storage Location: ${STORAGE_image_share_path}"
        case ${DHCP_enabled} in
            yes)
                if [[ ${DHCP_proxy} == yes ]]; then
                    echo " * Using FOG DHCP: proxyDHCP (dnsmasq)"
                    echo " * Addresses come from your network's own DHCP server."
                else
                    echo " * Using FOG DHCP: Yes"
                    # A declined router is empty, or a "#   No router ..."
                    # note for the config file. Show both as None.
                    case ${DHCP_router} in
                        ""|\#*) echo " * DHCP router Address: None" ;;
                        *)      echo " * DHCP router Address: ${DHCP_router}" ;;
                    esac
                fi
                ;;
            *)
                echo " * Using FOG DHCP: No"
                echo " * DHCP will NOT be setup but you must setup your"
                echo " | current DHCP server to use FOG for PXE services."
                echo
                echo " * On a Linux DHCP server you must set: next-server and filename"
                echo
                echo " * On a Windows DHCP server you must set options 066 and 067"
                echo
                echo " * Option 066/next-server is the IP of the FOG Server: (e.g. ${NET_fog_server_ip})"
                _printExternalDhcpBootFiles
                ;;
        esac
        ;;
    S)
        echo " * Installation Type: Storage Node"
        echo " * Node IP Address: ${NET_fog_server_ip}"
        echo " * MySQL Database Host: ${DB_host}"
        echo " * MySQL Database User: ${DB_user}"
        ;;
esac
echo -n " * Send OS Name, OS Version, and FOG Version: "
case ${FOG_send_reports} in
    yes)
        echo "Yes"
        ;;
    *)
        echo "No"
        ;;
esac
# Echoed for unattended runs too, so `installfog.sh -y` leaves a record of what
# it resolved rather than only what was passed.
echo " * Web protocol: ${WEB_url_proto}"
echo " * Netboot (PXE) protocol: ${BOOT_url_proto}"
echo " * Fallback NTP server for iPXE: ${BOOT_ipxe_ntp_server:-None}"
echo -n " * Force HTTP->HTTPS redirect: "; [[ ${WEB_https_redirect} == yes ]] && echo "Yes" || echo "No"
echo -n " * Web certificate chains to a public root: "; [[ ${PKI_web_cert_publicly_trusted} == yes ]] && echo "Yes" || echo "No"
echo -n " * Rebuild iPXE with your CA: "; [[ ${BOOT_rebuild_ipxe_with_my_ca} == yes ]] && echo "Yes (adds 10-25 min)" || echo "No"
echo
promptInstallMode
while [[ -z $blGo ]]; do
    echo
    [[ -n $autoaccept ]] && blGo="y"
    if [[ -z $autoaccept ]]; then
        echo -n " * Are you sure you wish to continue (Y/N) "
        read blGo
    fi
    echo
    case $blGo in
        [Yy]|[Yy][Ee][Ss])
            echo " * Installation Started"
            echo
            startInstallRecord
            checkInternetConnection
            # Here rather than alongside the questions above: this MUTATES the
            # system, and nothing may do that before the confirmation the admin
            # just gave. First in the install phase, so every step after it --
            # package post-install scripts included -- sees the real name.
            applySystemHostname
            if [[ $ignorehtmldoc -eq 1 ]]; then
                [[ -z $newpackagelist ]] && newpackagelist=""
                for z in ${FOG_packages}; do
                    [[ $z != htmldoc ]] && newpackagelist="$newpackagelist $z"
                done
                FOG_packages="$(echo $newpackagelist)"
            fi
            if [[ ${DHCP_enabled} != yes ]]; then
                [[ -z $newpackagelist ]] && newpackagelist=""
                for z in ${FOG_packages}; do
                    [[ $z != $dhcpname ]] && newpackagelist="$newpackagelist $z"
                done
                FOG_packages="$(echo $newpackagelist)"
            fi
            case ${FOG_install_type} in
                [Ss])
                    FOG_packages=$(echo ${FOG_packages} | sed -e 's/[-a-zA-Z]*dhcp[-a-zA-Z]*//g')
                    ;;
            esac
            installPackages
            # #2526: the DB client only exists now on a fresh install.
            _resolveSqlClients
            echo
            echo " * Confirming package installation"
            echo
            confirmPackageInstallation
            # Forum 18333: PHP is installed now, and nothing of FOG's has
            # been copied or migrated yet. A PHP below the floor used to pass
            # the whole run and fail only on the first web request.
            checkPhpRequirements
            # #2437: before configureUsers, the database upgrade and any file
            # copy, so a missing iPXE build tool stops the run with nothing
            # changed. Both the normal and the storage-node branch below run
            # configureTFTPandPXE, so this one call covers both.
            checkIpxeBuildTools
            # #3929: the same, for the folder of the code that root runs.
            checkRootCodeParent
            echo
            echo " * Configuring services"
            echo
            if [[ -z ${STORAGE_image_share_path} ]]; then
                case $autoaccept in
                    [Yy]|[Yy][Ee][Ss])
                        STORAGE_image_share_path="/images"
                        ;;
                    *)
                        echo
                        echo -n " * What is the storage location for your images directory? (/images) "
                        read storageLocation
                        [[ -z ${STORAGE_image_share_path} ]] && STORAGE_image_share_path="/images"
                        while [[ ! -d ${STORAGE_image_share_path} && ${STORAGE_image_share_path} != "/images" ]]; do
                            echo -n " * Please enter a valid directory for your storage location (/images) "
                            read storageLocation
                            [[ -z ${STORAGE_image_share_path} ]] && STORAGE_image_share_path="/images"
                        done
                        ;;
                esac
            fi
            configureUsers
            # GH-964: before either branch configures a web tier. Storage nodes
            # get this too -- configureMinHttpd still runs as httpd_t and still
            # has to reach the master over HTTP.
            installSELinuxModule
            # After configureUsers, which creates the service account's home,
            # and before the steps that mkdir -p or write into the repaired paths.
            _repairHardenedUmaskModes
            case ${FOG_install_type} in
                [Ss])
                    checkDatabaseConnection
                    backupReports
                    # #3869: a node serves service/ipxe to its own PXE clients,
                    # and configureMinHttpd removes it with the web root.
                    backupPreservedCustomizations
                    # Before configureMinHttpd, for the same reason as on the
                    # full-server branch: it re-lays the web root from
                    # packages/web, and the plugins are fetched into that
                    # package. A storage node serves boot.php to its own PXE
                    # clients, so without them the location plugin's hook
                    # never loads there and the task is pointed back at the
                    # image's primary group (forum 18301).
                    downloadplugins
                    # #3929: after the plugins, which are part of the copy, and
                    # before anything changes: a failure here stops the run
                    # with the old code still in place and running.
                    buildRootCode
                    # A running service keeps the code it started with, and
                    # startInitScript leaves a running service alone. A full
                    # server stops them in configureMySql; a node has no such
                    # step, so they stop here, before the web root changes.
                    stopInitScript
                    configureMinHttpd
                    # GH-1580: configureMinHttpd calls configureHttpd, so the
                    # rm -rf $webdirdest applies to a storage node as well --
                    # this path backs the reports up and so has to put them
                    # back too.
                    restoreReports
                    configureStorage
                    # Before configureDHCP, not with the rest of the TFTP
                    # staging in configureTFTPandPXE. The generated DHCP config
                    # names the signed shim for UEFI clients (unless
                    # _sbChainReachesBoot rules it out), and _sbChainStaged
                    # decides that by looking for the staged binary -- so the
                    # fetch has to have happened, or every install would fall
                    # back to the unsigned names. Non-fatal on its own; the
                    # fallback is exactly what a failure here selects.
                    downloadipxesecureboot
                    configureDHCP
                    # Does nothing unless --dhcp6-range was given.
                    configureDHCP6
                    configureTFTPandPXE
                    # After configureTFTPandPXE, as on the full server.
                    restorePreservedCustomizations
                    # #3824: directly after the last restore, not earlier.
                    _finishWebBackup
                    configureFTP
                    configureSnapins
                    # After configureSnapins, whose recursive chown over $snapindir
                    # is what used to leave the CA private key readable by the
                    # web user. Running it earlier has no effect at all.
                    _hardenPkiPermissions
                    configureUDPCast
                    installInitScript
                    # Beside the services that load it (#3929).
                    installRootCode
                    installFOGServices
                    configureFOGService
                    configureNFS
                    # GH-964 sibling: after every service is configured, so
                    # the port set matches what was actually installed, and
                    # before writeUpdateFile so the chosen action persists.
                    configureFirewall
                    # A node the master does not have yet asks which storage
                    # group it joins; chooseStorageGroup asks the master first.
                    # Before writeUpdateFile, which saves the answer as
                    # STORAGE_group_id.
                    chooseStorageGroup
                    # Immediately before writeUpdateFile, which is what persists it.
                    # Everything destructive is behind this point, so a failure
                    # earlier leaves the previous commit recorded -- which is the
                    # one offerRevert should name. See FOG_last_good_commit.
                    markInstallCommit
                    writeUpdateFile
                    configureAutoUpdate
                    linkOptFogDir
                    installUtilities
                    # Every run, upgrades included (#2537). registerStorageNode
                    # posts nothing for a node the master already has, and a
                    # re-run is how a failed registration is retried.
                    #
                    # Forum 18327: before registering. A record left at the
                    # old address is moved, so the existence check finds it
                    # instead of registering a duplicate.
                    updateStorageNodeAddress
                    registerStorageNode
                    configureAdditionalStoragePools
                    configureAdditionalPoolAliases
                    updateStorageNodeCredentials
                    # AFTER registration: the master only issues to a node it
                    # already knows, and this is the first point on a node's
                    # first run where that is true.
                    _installNodeWebCert
                    # #2974: the node's own report key, for the same reason
                    # (the master only enrolls a node it knows). A failure
                    # carries on: archive results wait on disk, and the next
                    # installer run retries.
                    if . ../packages/pki/node-cert-request.sh; then
                        if _enrollNodeIdentity; then
                            # #2998: right after the key, so the node holds
                            # its own key before its first daemon pass.
                            _fetchNodeCreds || { installRetry=1; echo " * The node credentials are not fetched yet; the first daemon pass or the next installer run retries."; }
                        else
                            installRetry=1
                            echo " * The archive report key is not enrolled yet; the next installer run retries."
                        fi
                    fi
                    # After it, not before: on a node the anchor is pulled out
                    # of the chain that call is what fetches.
                    _installCATrustAnchor
                    # After registration, like the certificate: the master
                    # only answers a node it already knows.
                    _fetchFogSshKey
                    # GH-1945: after the key step, so it sees the final state.
                    # Warn only, never fails.
                    _warnSshPasswordAuth
                    [[ -n ${DB_host} ]] && fogserver=${DB_host} || fogserver="fog-server"
                    # #3796: after every step that can stop the install, so a
                    # run that fails keeps every backup.
                    pruneInstallBackups
                    finishInstallRecord
                    echo
                    echo " * Setup complete"
                    echo
                    echo
                    echo " * You still need to setup this node in the fog management "
                    echo " | portal. You will need the username and password listed"
                    echo " | below."
                    echo
                    echo " * Management Server URL:"
                    echo "   ${WEB_url_proto}://${fogserver}${WEB_root}"
                    echo
                    echo "   You will need this, write this down!"
                    echo "   IP Address:          ${NET_fog_server_ip}"
                    echo "   Interface:           ${NET_interface}"
                    echo "   Management Username: ${SVC_user}"
                    _showPasswordLine "   Management Password: ${SVC_password}" \
                        "   Management Password: see SVC_password in ${fogpriorconfig}"
                    echo
                    _reportWebCertificateSpki "${NET_hostname:-$NET_fog_server_ip}"
                    echo
                    ;;
                [Nn])
                    configureMySql
                    # GH-632: persist the settings the moment the database
                    # credentials exist, not fifteen fallible steps later.
                    #
                    # configureMySql generates snmysqlpass with generatePassword
                    # when it is unset -- which is every fresh install -- and
                    # applies it to the database user immediately. .fogsettings
                    # was then written dead last, after the web tier, DHCP,
                    # TFTP, FTP, snapins, udpcast, the services and NFS. Any one
                    # of those failing left a database whose password existed
                    # only in this shell's memory, and the reporter's exact
                    # question: "not sure how to find out the sql password".
                    #
                    # Only fresh installs can lose it -- on an upgrade
                    # snmysqlpass is read back from .fogsettings and never
                    # regenerated -- but a fresh install is precisely when
                    # there is nothing else to recover it from.
                    #
                    # The final writeUpdateFile below still runs and records
                    # everything settled after this point; this one just makes
                    # sure a half-finished install is recoverable. Leaving a
                    # .fogsettings behind also means a re-run finds the prior
                    # settings and reuses the SAME password, which is what has
                    # to happen for it to connect at all.
                    writeUpdateFile
                    backupReports
                    # Before configureHttpd(), which rm -rf's $webdirdest --
                    # this is the last point anything under it can be saved.
                    # configureMySql has already run, so the FOG_IPXE_BG_FILE
                    # lookup inside has a database to ask.
                    backupPreservedCustomizations
                    # Before configureHttpd, which is what copies
                    # packages/web into the web root. The plugins are fetched
                    # into that package, so they have to be there first.
                    downloadplugins
                    # #3929: the same two steps as on a node, for the same
                    # reasons. Here configureMySql stopped the services.
                    buildRootCode
                    configureHttpd
                    # Straight after configureHttpd, not beside
                    # configureFOGService. The daemons require the web root's
                    # commons/base.inc.php, so /opt/fog/service and the web
                    # root are one program. updateDB and the steps after it can
                    # exit the installer; when the copy came late, that left a
                    # new web root under old daemon code, and every daemon then
                    # died at startup on a class the new tree no longer
                    # provides (a bare FOGCore after ADR 0013's aliases went).
                    # The daemons of root have that code in a folder of their
                    # own, so it goes in at the same point.
                    installRootCode
                    installFOGServices
                    # GH-1580: straight after the rm -rf/rebuild that removed
                    # them. Unlike restorePreservedCustomizations, this has no
                    # reason to wait for configureTFTPandPXE -- nothing between
                    # here and there re-lays management/reports, and restoring
                    # before checkWebTier means the tier is checked in the
                    # state it will actually be served in.
                    restoreReports
                    checkWebTier
                    backupDB
                    # Immediately before the migration, so offerRevert() can
                    # tell a failure that moved the schema from one that did
                    # not. See recordPreUpgradeSchema.
                    recordPreUpgradeSchema
                    updateDB
                    # Forum 18327: once the schema is in place, and before
                    # configureTFTPandPXE, whose _resolveNetbootHost reads
                    # FOG_WEB_HOST once and caches the answer for the run.
                    moveAddressSettings
                    configureStorage
                    # Before configureDHCP, not with the rest of the TFTP
                    # staging in configureTFTPandPXE. The generated DHCP config
                    # names the signed shim for UEFI clients (unless
                    # _sbChainReachesBoot rules it out), and _sbChainStaged
                    # decides that by looking for the staged binary -- so the
                    # fetch has to have happened, or every install would fall
                    # back to the unsigned names. Non-fatal on its own; the
                    # fallback is exactly what a failure here selects.
                    downloadipxesecureboot
                    configureTFTPandPXE
                    # After configureTFTPandPXE -> downloadfiles() has re-laid
                    # the default-named kernel/init set, so restoring here puts
                    # the admin's own files back on top of fresh defaults
                    # rather than being overwritten by them.
                    restorePreservedCustomizations
                    # #3824: directly after the last restore, not earlier.
                    _finishWebBackup
                    # AFTER the restore, not with the kernels inside
                    # downloadfiles(): the restore above copies the preserved
                    # refind set back unconditionally, so anything signed
                    # earlier in the run would be replaced by an unsigned copy.
                    # Sign what actually ends up on disk.
                    _resignRefind
                    # Same ordering, stronger reason: a custom kernel is not in
                    # the web package, so configureHttpd's rm -rf removed it and
                    # the restore above is what put it back. Before this point
                    # there was nothing here to sign. _resignRefind runs first
                    # so the rEFInd set is already signed when this one walks
                    # the same directory.
                    _resignCustomKernels
                    # A different tree entirely -- $tftpdirdst, not the web root
                    # -- so unlike the two above this has no dependency on
                    # restorePreservedCustomizations, which only ever touches
                    # service/ipxe. What it does need is configureTFTPandPXE's
                    # copy loop to have filled $tftpdirdst and downloadfiles() to
                    # have set up the signing keys, both of which have run by
                    # here. Grouped with the other signing for cohesion.
                    #
                    # Deliberately absent from the storage-node branch above, for
                    # the same reason _resignRefind and _resignKernels are: a node
                    # does not hold the signing key.
                    _signLocalIpxe
                    # Directly after the signing, because it copies the signed
                    # TFTP-root loaders (#2441). It also runs after
                    # configureTFTPandPXE's autoexec.ipxe linking, boot delay
                    # and chown, and does those for its own directory.
                    _stageLocalSbChain
                    # #2441: the DHCP config is written after the TFTP tree is
                    # complete, signed and staged, so the boot file it names is
                    # one TFTP can serve: secureboot-local/ only if
                    # _stageLocalSbChain made it. Nothing from configureTFTPandPXE
                    # to here touches a DHCP service or file, and writeUpdateFile
                    # (below) still records NET_boot_* after this point.
                    configureDHCP
                    # Does nothing unless --dhcp6-range was given.
                    configureDHCP6
                    # The option 067 rows printed at the start of the run (for
                    # your own DHCP server) guessed what this run would stage;
                    # if they differ from what was staged, print the right ones.
                    _correctPrintedSbLocalRows
                    # Separate call, not folded into the one above, because the
                    # two do not share a trigger. Signing needs a Secure Boot
                    # key; publishing does not -- booting a machine from an iPXE
                    # binary on its own ESP predates Secure Boot, and unsigned
                    # copies still work on every machine booting with it off. The
                    # web root is also rebuilt from scratch every run by
                    # configureHttpd, so publishing has to happen even on a run
                    # that signed nothing.
                    #
                    # Also downstream of _publishSecureBootKit and
                    # _publishSecureBootAuthVars, which run inside configureHttpd
                    # above via downloadfiles(). Each archive carries whatever
                    # enrollment material those two actually published -- MOK.der
                    # and the PK/KEK/db variable updates -- so one archive on a
                    # USB stick holds every enrollment route. Taken by existence,
                    # so a server that published neither simply ships neither.
                    #
                    # _publishMokManager first: it needs the Secure Boot set
                    # that configureTFTPandPXE staged above, and it is the step
                    # that puts mmx64.efi in the kit at all on a fresh install.
                    _publishMokManager
                    _publishLocalBootFiles
                    configureFTP
                    configureSnapins
                    # After configureSnapins, whose recursive chown over $snapindir
                    # is what used to leave the CA private key readable by the
                    # web user. Running it earlier has no effect at all.
                    _hardenPkiPermissions
                    # Master only, and after the permissions above so the
                    # sudoers rule is the only route the web tier has to the
                    # CA keys rather than one of two.
                    _installNodeCertSigner
                    # Master only, for the same reason and one more: a storage
                    # node does not serve the management UI, so the page this
                    # helper exists for is not there to call it (GH-1121).
                    _installPkiAdminHelper
                    # Anchors the root the two calls above have just finished
                    # settling, so this host's own curl/wget/PHP can verify
                    # this host. Reads only ${PKI_root_ca_cert} -- no key -- so it is
                    # deliberately on the far side of _hardenPkiPermissions.
                    _installCATrustAnchor
                    # Master only: the key pair storage nodes are authorized
                    # with (GH-2058). Not part of the PKI zones, so it needs
                    # nothing from the permissions pass above.
                    _setupFogSshKey
                    # Master only: the key that can only read the state of
                    # storage folders (#3995). A node gets it with the key above.
                    _setupPoolReadKey
                    # GH-1945: after the key step; see the storage branch.
                    _warnSshPasswordAuth
                    configureUDPCast
                    installInitScript
                    configureFOGService
                    configureNFS
                    # GH-964 sibling: after every service is configured, so
                    # the port set matches what was actually installed, and
                    # before writeUpdateFile so the chosen action persists.
                    configureFirewall
                    # Immediately before writeUpdateFile, which is what persists it.
                    # Everything destructive is behind this point, so a failure
                    # earlier leaves the previous commit recorded -- which is the
                    # one offerRevert should name. See FOG_last_good_commit.
                    markInstallCommit
                    writeUpdateFile
                    configureAutoUpdate
                    linkOptFogDir
                    installUtilities
                    # Forum 18327: before the credentials, which match the
                    # node by its address.
                    updateStorageNodeAddress
                    updateStorageNodeCredentials
                    # Master only: a storage node enrolls its key above. After
                    # the address move, because the key goes to the record at
                    # this server's address.
                    _enrollMainNodeKey
                    configureAdditionalStoragePools
                    configureAdditionalPoolAliases
                    # Master only: the scripts FOS runs as root live on the
                    # FOG server, never on a share. The folder is made after
                    # configureHttpd (the web user and the web root exist)
                    # and the import runs after the schema update and after
                    # the node credentials, which it reads over SFTP. A failed
                    # import does not stop the install; see _importFosScripts.
                    _ensureFosScriptsStore
                    _importFosScripts
                    recordGitUpdateSettings
                    applyNewInstallDefaults
                    applyNewInstallNodeDefaults
                    applyNewInstallIdentityDefault
                    # Beside recordGitUpdateSettings because it is the same kind
                    # of write -- a record, not a control -- and this is the
                    # earliest point where both halves it needs are in place: the
                    # schema is deployed, and configureHttpd has put the served
                    # certificate on disk for _resolveNetbootHost to read.
                    recordNetbootWebHost
                    setupFogReporting
                    # Near the end, so it is easy to find. An admin who
                    # asked for HTTPS and got HTTP netboot has to be told; the
                    # resolution used to happen silently in the middle of
                    # writing default.ipxe.
                    _reportNetbootProto
                    # #3796: see the storage branch.
                    pruneInstallBackups
                    finishInstallRecord
                    echo
                    echo " * Setup complete"
                    echo
                    echo "   You can now login to the FOG Management Portal using"
                    echo "   the information listed below.  The login information"
                    echo "   is only if this is the first install."
                    echo
                    _managementUrls
                    echo
                    _reportWebCertificateSpki "$(_currentWebHostRow)"
                    echo
                    echo "   Default User Information"
                    echo "   Username: fog"
                    echo "   Password: password"
                    echo
                    ;;
            esac
            # GH-2529: maintenance/ is no longer removed here. It holds only
            # command-line scripts now, which the installer runs with php, and
            # the web server denies the whole directory. Removing it left a
            # finished install unable to register a node by hand, and a re-run
            # that stopped before it laid the web root down again with no files.
            ;;
        [Nn]|[Nn][Oo])
            echo " * FOG installer exited by user request"
            exit 0
            ;;
        *)
            echo
            echo " * Sorry, answer not recognized"
            echo
            exit 1
            ;;
    esac
done
if [[ -n "${backupconfig}" ]]; then
    echo " * Changed configurations:"
    echo
    echo "   The FOG installer changed configuration files and created the"
    echo "   following backup files from your original files:"
    for conffile in ${backupconfig}; do
        echo "   * ${conffile} <=> ${conffile}.${timestamp}"
    done
    echo
fi
