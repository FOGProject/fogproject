#!/bin/bash
#
# Regenerates the DHCP configuration from /opt/fog/.fognetwork and restarts the
# DHCP service, without running the installer.
#
#   apply-network.sh        (takes NO arguments, and ignores any it is given)
#
# CALLED BY FOGNetworkServices ONLY (packages/web/src/Service/
# NetworkServiceRunner.php), as root, from $fogprogramdir/lib/common, the copy
# that installUtilities puts there on every install and upgrade. It is not an
# administrator tool: the administrator's way to change these settings is the
# installer or Network -> Settings.
#
# WHY A SCRIPT, AND WHY THIS ONE. The Network Settings page stores a request.
# The root daemon validates it, writes .fognetwork, and then something has to
# turn that file into a dnsmasq, Kea or ISC configuration and restart the
# service. The installer already has exactly that code, configureDHCP() and
# configureDHCP6() in lib/common/functions.sh, and a second copy would drift
# from it. So this script is the smallest wrapper that lets the installer's own
# functions run alone. It adds nothing to them, and takes NOTHING from the
# caller: the daemon passes no argument and no request data, so a request
# cannot reach this script's command line.
#
# WHAT IT READS (all of it root's, which the daemon checks before it runs):
#   /etc/fog/fog.conf          the fogprogramdir pointer, as revertfog.sh does
#   $fogprogramdir/.fogsettings  SOURCED, as every installer script does
#   $fogprogramdir/.fognetwork   PARSED by loadNetworkSettings(), never sourced
#   lib/common/functions.sh and config.sh, beside this file
#   lib/<distro>/config.sh      through doOSSpecificIncludes()
#   $tftpdirdst/secureboot      is the signed chain there? (_sbChainStaged)
# It writes the DHCP configuration files that configureDHCP() writes, and its
# own log, $fogprogramdir/log/fognetwork-apply.log.
#
# THE EXIT STATUS. exitFail=1 makes errorStat() RETURN on a failure, where it
# would otherwise exit and tell the daemon nothing. But configureDHCP() calls
# errorStat and then goes on to print more lines, so its own return status is
# the status of its LAST command, not of the failed step. A failed
# "systemctl start" could therefore come back as 0. So errorStat is wrapped
# below to record every failure it is asked to report, and the exit status is
# non-zero when that record or either function's own status says "failed".
#
# THE WORKING DIRECTORY. config.sh and the distro configs name sources by paths
# that start with ../ (as revertfog.sh runs from bin/ for the same reason), and
# doOSSpecificIncludes() sources ../lib/<distro>/config.sh. So the directory
# must be a sibling of lib/. $fogprogramdir/bin is not guaranteed to exist on
# an install. $fogprogramdir/utils is: installUtilities() makes it in the same
# step that copies lib/, so this script cannot be there without it.
#
# stdout carries the installer's own lines ("Failed!", "Could not find ..."),
# which the daemon stores. Exit status 0 = applied, non-zero = failed.

# The installer's functions read $1 and $@ in places. Drop whatever this script
# was given, so a caller cannot steer them even by accident.
set --

applyFail() {
    echo "Failed: $*"
    exit 1
}

libdir="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" && pwd)" || applyFail "cannot find the directory of this script"

# The same resolution order as revertfog.sh: the /etc/fog/fog.conf pointer,
# then the default. A value already in the environment wins, which is how the
# tests aim this script at a temporary tree; the daemon starts it with no such
# variable.
[[ -z $fogprogramdir && -r /etc/fog/fog.conf ]] && . /etc/fog/fog.conf
[[ -z $fogprogramdir ]] && fogprogramdir="/opt/fog"
fogprogramdir="${fogprogramdir%/}"

mkdir -p "$fogprogramdir/log" 2>/dev/null
error_log="$fogprogramdir/log/fognetwork-apply.log"
# The braces put the redirect error inside the 2>/dev/null. Without them bash
# prints its own "Permission denied" line before applyFail says it clearly. A
# log that cannot be written stops the run: the daemon stores this output, and
# the installer's functions append to the log with no check of their own.
{ : > "$error_log"; } 2>/dev/null || applyFail "cannot write $error_log"

# exitFail, as revertfog.sh sets it: a failing errorStat returns control here
# instead of ending the process, so the daemon gets a status and the output.
exitFail=1
# shellcheck source=/dev/null
. "$libdir/functions.sh"

[[ -r "$fogprogramdir/.fogsettings" ]] || applyFail "$fogprogramdir/.fogsettings is missing; there is no FOG install to configure"
# shellcheck source=/dev/null
. "$fogprogramdir/.fogsettings"
# Before the first read of a renamed key, as in revertfog.sh.
migrateDeprecatedKeys
# The DHCP keys live in .fognetwork (#2267). Parsed as data, never sourced.
loadNetworkSettings "$fogprogramdir/.fognetwork"
# The DHCP reservations, read as data too (#2267). The generators emit them.
loadReservations "$fogprogramdir/.fogreservations"
# The local DNS records, read as data too (#2267). configureDnsmasqDHCP writes
# them while fog-dnsmasq serves DNS.
loadDnsRecords "$fogprogramdir/.fogdnsrecords"
# The DHCP scopes, read as data too (#2313). The generators emit them.
loadScopes "$fogprogramdir/.fogscopes"
linuxReleaseName_lower="${FOG_os_name,,}"

cd "$fogprogramdir/utils" 2>/dev/null || applyFail "$fogprogramdir/utils is missing; run the FOG installer again"
# shellcheck source=/dev/null
. "$libdir/config.sh"
[[ -n ${FOG_os_id} ]] || applyFail "FOG_os_id is not set in $fogprogramdir/.fogsettings"
doOSSpecificIncludes >>"$error_log" 2>&1 || applyFail "doOSSpecificIncludes failed for FOG_os_id=${FOG_os_id}; see $error_log"

# config.sh sets tftpdirsrc to the relative ../packages/tftp, the installer's
# staging tree. From $fogprogramdir/utils that path does not exist, so
# _sbChainStaged() is false and every engine would name snponly.efi instead of
# secureboot/snponly-shimx64.efi: a request would silently drop the Secure Boot
# chain from the DHCP configuration. The live TFTP root holds secureboot/ after
# an install, and it is the tree the clients are served from, so read it.
[[ -n $tftpdirdst && -d $tftpdirdst ]] || applyFail "the TFTP directory '${tftpdirdst}' is not a directory; the boot files cannot be checked. Run the FOG installer again"
tftpdirsrc="$tftpdirdst"
timestamp=$(date +"%Y%m%d_%H%M%S")

# resolveDHCPEngine() installs nothing and asks nothing. It sets shell
# variables only (dhcpname, DHCP_service_name, dhcpconfig, dhcpconfigother, and
# FOG_packages), and it needs them: configureDHCP() writes to $dhcpconfig. It
# returns at once unless DHCP is enabled. Its only exit is "usage; exit 3" for
# an explicit ISC engine on a distro that has no ISC package, which is a
# failure the daemon should see. usage() lives in installfog.sh, so give it an
# empty body here.
usage() { :; }
resolveDHCPEngine

# Record each failure errorStat reports. The installer's own function is kept
# under another name, so its output and its return value are unchanged.
_origErrorStat=$(declare -f errorStat)
eval "${_origErrorStat/errorStat/_installerErrorStat}"
applyFailed=0
errorStat() {
    _installerErrorStat "$@"
    local status=$?
    [[ $status -ne 0 ]] && applyFailed=1
    return $status
}

configureDHCP || applyFailed=1
configureDHCP6 || applyFailed=1

if [[ $applyFailed -ne 0 ]]; then
    echo "Failed: the DHCP configuration was not applied. Last lines of $error_log:"
    tail -n 20 "$error_log" 2>/dev/null
    exit 1
fi
echo "Applied: the DHCP configuration was written and the service restarted."
exit 0
