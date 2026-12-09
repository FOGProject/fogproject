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
# Runs the installer's git reads on the FOG checkout as the checkout's owner,
# in the one case where git refuses them today.
#
# The installer runs as root, often on a clone another user owns. git refuses
# such a clone as "dubious ownership" unless SUDO_UID names its owner. Under
# sudo, git already works, and nothing here changes. Under `su -` or a root
# login, every read failed: no version.php, no branch, no FOG_last_good_commit
# (GH-2563). safe.directory from -c or GIT_CONFIG_* is ignored before git 2.38,
# which Ubuntu 22.04 (2.34.1) still ships. Running git as the owner bypasses
# no check, and root writes no root-owned objects into the owner's .git.
#
# Loaded by lib/common/functions.sh only. A script that needs it sources
# functions.sh first.

# Prints the user to run as for the checkout at $1: its owner, when this runs as
# root with no SUDO_UID, the checkout is not root's, and runuser exists. Prints
# nothing otherwise, and the caller runs as itself, as before. Under sudo git
# already accepts the clone, and running as the owner there would change whose
# credentials fog-version.sh's fetch uses. Alpine has no runuser unless its
# runuser package is installed.
repoOwner() {
    local owner
    [[ $(id -u) -eq 0 ]] || return 0
    [[ -z ${SUDO_UID:-} ]] || return 0
    owner=$(stat -c %U "$1/.git" 2>/dev/null) || return 0
    [[ -n $owner && $owner != root && $owner != UNKNOWN ]] || return 0
    command -v runuser >/dev/null 2>&1 || return 0
    echo "$owner"
}
# Runs a command as the owner of the checkout at $1 (see repoOwner).
asRepoOwner() {
    local owner
    owner=$(repoOwner "$1")
    shift
    if [[ -n $owner ]]; then
        runuser -u "$owner" -- "$@"
    else
        "$@"
    fi
}
# git -C $1 "${@:2}", as the owner of the checkout at $1.
repoGit() {
    local dir="$1"
    shift
    asRepoOwner "$dir" git -C "$dir" "$@"
}
