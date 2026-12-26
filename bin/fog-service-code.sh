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
# Builds the code folder of the FOG services that run as root again, from a
# source folder and without a full install (#3929, ADR 0069).
#
# It is for developers: a change in packages/web reaches those services only
# through this folder. The installer does the same work on each run, with the
# same functions (buildRootCode and installRootCode in lib/common/functions.sh).
#
# Only root runs it, by hand. Never start it from the web server and never add a
# sudo rule for it: the web server user would then choose what root runs.

startdir=$(pwd)
cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")" || exit 1
workingdir=$(pwd)

usage() {
    cat <<USAGE
Usage: $(basename "$0") [<source>]

Builds the code folder of the FOG services that run as root again.

  <source>  a FOG checkout, or its packages/web folder.
            The default is the checkout of this script.

Root will run the code in <source>, so name only a folder that you trust. The
web folder is refused, because the web server user can change it.

The passwords in the new folder come from .fogsettings. The services that run
now are stopped for the change, and started again.
USAGE
}

die() {
    printf ' * %s\n' "$@" >&2
    exit 1
}

case "$#:${1:-}" in
    1:-h | 1:-\? | 1:--help)
        usage
        exit 0
        ;;
    0:) source="$workingdir/.." ;;
    1:-* | 1:)
        usage >&2
        exit 1
        ;;
    1:/*) source="$1" ;;
    1:*) source="$startdir/$1" ;;
    *)
        usage >&2
        exit 1
        ;;
esac
[[ $EUID -eq 0 ]] || die "Run this as root."
for sbindir in /usr/local/sbin /usr/sbin /sbin; do
    [[ :$PATH: == *":$sbindir:"* ]] || PATH="$PATH:$sbindir"
done
export PATH
umask 022

[[ -d $source/packages/web ]] && source="$source/packages/web"
source=$(cd -P -- "$source" 2>/dev/null && pwd -P) || die "The source folder cannot be read."

mkdir -p ./error_logs
error_log="$workingdir/error_logs/fog_service_code_error.log"
: > "$error_log"
# A step that fails returns to this script, as in restorekernel.sh. The library
# reads $1 in places, so it gets none of the arguments.
exitFail=1
set --
. ../lib/common/functions.sh

# The settings, in the order of revertfog.sh.
[[ -z $fogprogramdir && -r /etc/fog/fog.conf ]] && . /etc/fog/fog.conf
fogprogramdir="${fogprogramdir:-/opt/fog}"
fogprogramdir="${fogprogramdir%/}"
[[ -r $fogprogramdir/.fogsettings ]] \
    || die "There is no FOG installation in $fogprogramdir (.fogsettings is missing)."
. "$fogprogramdir/.fogsettings"
migrateDeprecatedKeys
linuxReleaseName_lower="${FOG_os_name,,}"
. ../lib/common/config.sh
[[ -n ${FOG_os_id} ]] && doOSSpecificIncludes >/dev/null
[[ -n $webdirdest && -n ${DB_name} && -n ${DB_user} ]] \
    || die "$fogprogramdir/.fogsettings is not complete. Run installfog.sh."

# An older service_lib.php does not check the folder, and its etc/config.php
# names the web folder. The new folder would then have no effect.
grep -q 'Service_root_code_fault' "${servicedst%/}/lib/service_lib.php" 2>/dev/null \
    || die "The services on this server are of an older release. Run installfog.sh first."
webfolder=$(cd -P -- "$webdirdest" 2>/dev/null && pwd -P)
[[ -z $webfolder || $source/ != "$webfolder"/* ]] \
    || die "$source is the web folder, which the web server user can change." \
        "Name the packages/web folder of a FOG checkout."
[[ -d $source/lib/plugins ]] \
    || die "$source has no lib/plugins, so the services would lose the plugins that come with FOG." \
        "Run bin/fetch-plugins.sh in that checkout first."

buildRootCode "$source" || exit 1

# Only the services that run now: one that an admin stopped stays stopped.
running=""
for service in $serviceList; do
    _serviceRuns "$service" && running="$running $service"
done
# No signal ends the run between the stop and the start: the services would stay
# stopped. A handler and not '': an init script would pass an ignored signal on to
# the service, which nobody could then stop.
trap : HUP INT TERM
installRootCode
status=$?
# Also after a failure: the old folder is then still in place. One at a time,
# because startInitScript returns only the status of the last one.
failed=""
for serviceList in $running; do
    startInitScript || failed="$failed $serviceList"
done
trap - HUP INT TERM
[[ -z $failed ]] || echo " * These services did not start:$failed. See $error_log" >&2
[[ $status -eq 0 ]] || die "The code folder is not changed. See $error_log"
echo " * $(_rootCodeDir) is built from $source"
[[ -z $failed ]]
