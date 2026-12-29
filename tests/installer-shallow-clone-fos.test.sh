#!/bin/bash
#
# Pins that an install from a shallow clone of a working branch downloads
# Latest FOS, and that a release tree still downloads the FOS release of its
# own tag (GH-2563).
#
#   tests/installer-shallow-clone-fos.test.sh
#
# A `git clone --depth 1` of dev-branch has a truncated commit graph. The
# generator either wrote nothing (origin unreachable) or a wrong count
# (1.6.1.1 for build 1.6.1.1002). With nothing written, the installer read the
# release constant (1.6.1) from System.php, and downloadfiles() took that for a
# release: it fetched the FOS release tagged 1.6.1 instead of Latest. Now the
# generator writes no version.php for any shallow clone, and the installer marks the
# checkout as unreleased.
#
# The installer also runs as root on a clone another user owns. With no
# SUDO_UID git refuses that clone as "dubious ownership", and every git read
# failed. The installer now runs those reads as the owner (repoowner.sh).
# GIT_TEST_ASSUME_DIFFERENT_OWNER=1 is git's own switch for the check, so the
# cases below reproduce it without root.
#
# Builds a throwaway repo (master tagged 1.6.1, dev-branch two commits ahead)
# and clones it each way. Each clone then runs the real chain: installfog.sh's
# generator call, version read and checkout test, and downloadfiles()'s release
# selection.
#
# Exit 0 = pass, 1 = fail.

set -u

repo=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
installer="$repo/bin/installfog.sh"
funcs="$repo/lib/common/functions.sh"

rc=0
bad() {
    printf 'FAIL: %s\n' "$1" >&2
    rc=1
}

# The top-level blocks of installfog.sh that run the generator, read the
# version and test the checkout, from their first line to the next `fi` in
# column 0.
block() {
    awk -v start="$1" '
        index($0, start) == 1 { on = 1 }
        on { print }
        on && /^fi$/ { exit }
    ' "$installer"
}
generate="$(block 'fogRepoDir=')"
readversion="$(block 'if [[ -z $version ]]; then')"
checkout="$(block 'unreleasedCheckout=0')"
[ -n "$generate" ] || { echo "installfog.sh has no generator block"; exit 1; }
[ -n "$readversion" ] || { echo "installfog.sh has no version read block"; exit 1; }
[ -n "$checkout" ] || { echo "installfog.sh has no unreleasedCheckout block"; exit 1; }

# downloadfiles()'s selection, from the isRelease declaration to the end of its
# if (the same extraction as installer-fos-release-metadata.test.sh).
sel="$(awk '/^downloadfiles\(\) \{/ { in_fn = 1 }
    in_fn && /local isRelease=/ { on = 1 }
    on && !/^[[:space:]]*#/ { print }
    on && /^[[:space:]]*fi$/ { exit }' "$funcs" | sed 's/^[[:space:]]*local[[:space:]]*//')"
[ -n "$sel" ] || { echo "downloadfiles() has no isRelease selection"; exit 1; }

# Runs the chain in a tree's bin/, as installfog.sh does, with BOOT_fos_channel
# set to $2, and prints "<version> <unreleasedCheckout> <fosRelease>".
# installfog.sh gets repoGit and asRepoOwner from functions.sh, sourced just
# above the generator block. The fixture has no lib/, so this repository's
# repoowner.sh is sourced instead.
chain() {
    (
        cd "$1/bin" || exit 1
        . "$repo/lib/common/repoowner.sh"
        version=""
        BOOT_fos_channel="${2:-}"
        eval "$generate"
        eval "$readversion"
        eval "$checkout"
        eval "$sel"
        echo "$version $unreleasedCheckout $fosRelease"
    )
}

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
fx="$tmp/fixture"

commit() {
    GIT_COMMITTER_DATE="$1" GIT_AUTHOR_DATE="$1" \
        git -C "$fx" commit -q --allow-empty -m "$2"
}

git init -q -b master "$fx"
git -C "$fx" config user.email t@example.invalid
git -C "$fx" config user.name t
git -C "$fx" config commit.gpgsign false
git -C "$fx" config tag.gpgsign false
mkdir -p "$fx/.githooks/lib" "$fx/packages/web/src/Base" "$fx/packages/web/commons" "$fx/bin"
cp "$repo/.githooks/lib/write-version-file.sh" "$repo/.githooks/lib/fog-version.sh" "$fx/.githooks/lib/"
chmod +x "$fx/.githooks/lib/write-version-file.sh"
printf "<?php\ndefine('FOG_VERSION', '1.6.1');\ndefine('FOG_CHANNEL', 'Stable');\n" \
    > "$fx/packages/web/src/Base/System.php"
touch "$fx/packages/web/commons/.keep" "$fx/bin/.keep"
git -C "$fx" add -A
commit '2020-01-01T00:00:00Z' 'release'
git -C "$fx" tag 1.6.1
git -C "$fx" checkout -q -b dev-branch
commit '2020-01-02T00:00:00Z' 'fix one'
commit '2020-01-03T00:00:00Z' 'fix two'

# A clone of the fixture. "offline" makes origin unreachable afterward.
clone() {
    local name="$1" net="$2" dir="$tmp/$1"
    shift 2
    git clone -q "$@" "file://$fx" "$dir" 2>/dev/null \
        || bad "could not build the $name fixture."
    if [ "$net" = offline ]; then
        git -C "$dir" remote set-url origin "$tmp/unreachable"
    fi
}

expect() {
    [ "$2" = "$3" ] || bad "$1: got '$2', want '$3'."
}

# 1. Shallow clones of dev-branch: no count from a truncated graph, so the
# release fallback, and Latest FOS. With origin reachable the generator used
# to fetch master and count over the one commit it had: 1.6.1.1.
clone shallow-dev-offline offline --depth 1 --branch dev-branch
expect "shallow dev-branch clone, origin unreachable" \
    "$(chain "$tmp/shallow-dev-offline")" "1.6.1 1 releases/latest"
clone shallow-dev online --depth 1 --branch dev-branch
expect "shallow dev-branch clone, origin reachable" \
    "$(chain "$tmp/shallow-dev")" "1.6.1 1 releases/latest"
[ -f "$tmp/shallow-dev/packages/web/commons/version.php" ] \
    && bad "the generator wrote version.php in a shallow clone."

# A version.php left by an older generator is removed, so it cannot win.
printf "<?php\ndefine('FOG_VERSION', '1.6.1.1');\n" > "$tmp/shallow-dev/packages/web/commons/version.php"
expect "shallow dev-branch clone with a stale version.php" \
    "$(chain "$tmp/shallow-dev")" "1.6.1 1 releases/latest"

# It still names its commit, which a truncated graph does not change.
expect "the commit of a shallow clone" \
    "$(awk -F\' '/FOG_COMMIT\x27/{print $4}' "$tmp/shallow-dev/packages/web/commons/commit.php")" \
    "$(git -C "$fx" rev-parse dev-branch)"

# 2. An explicit fos channel wins over the unreleased default.
expect "shallow dev-branch clone, --fos-channel release" \
    "$(chain "$tmp/shallow-dev" release)" "1.6.1 1 releases/tags/1.6.1"
expect "shallow dev-branch clone, --fos-channel latest" \
    "$(chain "$tmp/shallow-dev" latest)" "1.6.1 1 releases/latest"

# 3. A full clone of dev-branch: the generator writes the build count.
clone full-dev offline --branch dev-branch
expect "full dev-branch clone" "$(chain "$tmp/full-dev")" "1.6.1.2 0 releases/latest"

# 4. The installer as root on a clone another user owns. id -u and stat are
# stubbed to root and "alice". The runuser stub stands for running as alice:
# git then sees its own owner, so it drops git's different-owner switch.
as_root_on_alices_clone() {
    (
        # su -, not sudo: under sudo git already accepts the clone.
        unset SUDO_UID
        id() { [[ $1 == -u ]] && echo 0 || builtin command id "$@"; }
        stat() { echo alice; }
        runuser() {
            [[ $1 == -u && $2 == alice && $3 == -- ]] || return 99
            shift 3
            env -u GIT_TEST_ASSUME_DIFFERENT_OWNER "$@"
        }
        export GIT_TEST_ASSUME_DIFFERENT_OWNER=1
        chain "$@"
    )
}
rm -f "$tmp/full-dev/packages/web/commons/version.php"
expect "full dev-branch clone owned by another user" \
    "$(as_root_on_alices_clone "$tmp/full-dev")" "1.6.1.2 0 releases/latest"
expect "shallow dev-branch clone owned by another user" \
    "$(as_root_on_alices_clone "$tmp/shallow-dev-offline")" "1.6.1 1 releases/latest"

# 4b. git refuses the clone and nothing can run as its owner (#3660). The old
# version.php is gone then, so .git/HEAD says that this is not a release.
printf "<?php\ndefine('FOG_VERSION', '1.6.1.2');\n" > "$tmp/full-dev/packages/web/commons/version.php"
git_refuses() {
    (
        git() { return 128; }
        mkdir -p "$tmp/nogit"
        printf '#!/bin/sh\nexit 128\n' > "$tmp/nogit/git"
        chmod +x "$tmp/nogit/git"
        PATH="$tmp/nogit:$PATH"
        chain "$@"
    )
}
expect "full dev-branch clone that git refuses" \
    "$(git_refuses "$tmp/full-dev")" "1.6.1 1 releases/latest"

# 5. Release trees keep the FOS release of their tag: a shallow clone of
# master (the release pin), a shallow clone of the release tag (detached HEAD),
# and a source tarball with no .git.
clone shallow-master offline --depth 1 --branch master
expect "shallow master clone" "$(chain "$tmp/shallow-master")" "1.6.1 0 releases/tags/1.6.1"
clone shallow-tag offline --depth 1 --branch 1.6.1
expect "shallow release-tag clone" "$(chain "$tmp/shallow-tag")" "1.6.1 0 releases/tags/1.6.1"
mkdir -p "$tmp/tarball"
git -C "$fx" archive dev-branch | tar -x -C "$tmp/tarball"
expect "tarball" "$(chain "$tmp/tarball")" "1.6.1 0 releases/tags/1.6.1"

[ $rc -eq 0 ] && echo "ok: shallow working-branch clones get Latest FOS; release trees keep their tag"
exit $rc
