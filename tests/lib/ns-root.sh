#!/bin/bash
#
# Runs a command as root in a file system where / belongs to root (#3928).
# Not a test: tests/run-all.sh runs only tests/*.test.*.
#
#   ns-root.sh --probe                 can this machine do it?
#   ns-root.sh <scratch> <command...>
#
# Code that asks "does every folder above this one belong to root?" cannot be
# tested in `unshare -r` alone: there the real / belongs to nobody. So this
# makes a user and a mount namespace and changes the root to a tmpfs. In it:
#
#   /usr /bin /sbin /lib* /etc /proc /dev   the ones of this machine
#   this checkout                           at its own path
#   <scratch>                               at its own path, and at /opt
#
# / belongs to root, mode 0755, and so does /opt when the caller made <scratch>
# 0755. With subordinate IDs (--map-auto) a chown to uid 1 works too.

set -u
repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
self="$repo/tests/lib/ns-root.sh"

if [[ ${1:-} == --inside ]]; then
    set -e
    scratch="$2"
    shift 2
    new="$scratch/.ns-root"
    mkdir -p "$new"
    mount -t tmpfs -o mode=0755 tmpfs "$new"
    for path in /usr /bin /sbin /lib /lib32 /lib64 /etc /proc /dev; do
        [[ -e $path ]] || continue
        if [[ -L $path ]]; then
            cp -P "$path" "$new$path"
        else
            mkdir "$new$path"
            mount --rbind "$path" "$new$path"
        fi
    done
    mkdir -m 1777 "$new/tmp"
    mkdir -p -m 0755 "$new/opt" "$new$repo" "$new$scratch"
    mount --bind "$repo" "$new$repo"
    mount --bind "$scratch" "$new$scratch"
    mount --bind "$scratch" "$new/opt"
    # A test that changes /opt asks for this first: outside, that is a real one.
    export TMPDIR=/tmp FOG_NS_ROOT=1
    exec chroot "$new" "$@"
fi

flags=(--mount)
if [[ $EUID -ne 0 ]]; then
    flags+=(--map-root-user)
    unshare --map-root-user --map-auto true >/dev/null 2>&1 && flags+=(--map-auto)
fi
if [[ ${1:-} == --probe ]]; then
    probe="$(mktemp -d)" || exit 1
    trap 'rm -rf "$probe"' EXIT
    unshare "${flags[@]}" bash "$self" --inside "$probe" true >/dev/null 2>&1
    exit
fi
exec unshare "${flags[@]}" bash "$self" --inside "$@"
