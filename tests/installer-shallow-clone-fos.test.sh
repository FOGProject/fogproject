#!/bin/bash
#
# Pins that an install from a shallow clone of a working branch downloads
# Latest FOS, and that a release tree still downloads the FOS release of its
# own tag (GH-2563).
#
#   tests/installer-shallow-clone-fos.test.sh
#
# A `git clone --depth 1` of dev-branch has no release tag and no commit count.
# When the generator cannot fetch them, it writes no commons/version.php, the
# installer reads the release constant (1.6.1) from System.php, and
# downloadfiles() took that for a release: it fetched the FOS release tagged
# 1.6.1 instead of Latest.
#
# Builds a throwaway repo (master tagged 1.6.1, dev-branch two commits ahead)
# and clones it each way. Each clone then runs the real chain: the generator,
# installfog.sh's version read and checkout test, and downloadfiles()'s release
# selection. Only the network is left out: origin is made unreachable, as it
# was on the #2498 bench node.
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

# The top-level blocks of installfog.sh that read the version and test the
# checkout, from their first line to the next `fi` in column 0.
block() {
    awk -v start="$1" '
        index($0, start) == 1 { on = 1 }
        on { print }
        on && /^fi$/ { exit }
    ' "$installer"
}
readversion="$(block 'if [[ -z $version ]]; then')"
checkout="$(block 'unreleasedCheckout=0')"
[ -n "$readversion" ] || { echo "installfog.sh has no version read block"; exit 1; }
[ -n "$checkout" ] || { echo "installfog.sh has no unreleasedCheckout block"; exit 1; }

# downloadfiles()'s selection, from the isRelease declaration to the end of its
# if (the same extraction as installer-fos-release-metadata.test.sh).
sel="$(awk '/^downloadfiles\(\) \{/ { in_fn = 1 }
    in_fn && /local isRelease=/ { on = 1 }
    on && !/^[[:space:]]*#/ { print }
    on && /^[[:space:]]*fi$/ { exit }' "$funcs" | sed 's/^[[:space:]]*local[[:space:]]*//')"
[ -n "$sel" ] || { echo "downloadfiles() has no isRelease selection"; exit 1; }

# Runs the chain in a tree's bin/, as installfog.sh does, and prints
# "<version> <unreleasedCheckout> <fosRelease>".
chain() {
    (
        cd "$1/bin" || exit 1
        if [[ -x ../.githooks/lib/write-version-file.sh ]]; then
            sh ../.githooks/lib/write-version-file.sh >/dev/null 2>&1 || true
        fi
        version=""
        BOOT_fos_channel=""
        eval "$readversion"
        eval "$checkout"
        eval "$sel"
        echo "$version $unreleasedCheckout $fosRelease"
    )
}

tmp=$(mktemp -d)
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

# A clone of the fixture with origin made unreachable afterward.
clone() {
    local dir="$tmp/$1"
    shift
    git clone -q "$@" "file://$fx" "$dir" 2>/dev/null \
        && git -C "$dir" remote set-url origin "$tmp/unreachable" \
        || bad "could not build the $(basename "$dir") fixture."
}

# 1. The reported case: a shallow clone of dev-branch.
clone shallow-dev --depth 1 --branch dev-branch
[ -f "$tmp/shallow-dev/packages/web/commons/version.php" ] \
    && bad "precondition: the generator wrote version.php in a shallow dev-branch clone; this test no longer reproduces GH-2563."
got=$(chain "$tmp/shallow-dev")
[ "$got" = "1.6.1 1 releases/latest" ] \
    || bad "shallow dev-branch clone: got '$got', want '1.6.1 1 releases/latest' (Latest FOS)."

# 2. A full clone of dev-branch: the generator writes the build count.
clone full-dev --branch dev-branch
got=$(chain "$tmp/full-dev")
[ "$got" = "1.6.1.2 0 releases/latest" ] \
    || bad "full dev-branch clone: got '$got', want '1.6.1.2 0 releases/latest'."

# 3. A shallow clone of master, the release pin: the release FOS.
clone shallow-master --depth 1 --branch master
got=$(chain "$tmp/shallow-master")
[ "$got" = "1.6.1 0 releases/tags/1.6.1" ] \
    || bad "shallow master clone: got '$got', want '1.6.1 0 releases/tags/1.6.1'."

# 4. A shallow clone of the release tag (detached HEAD): the release FOS.
clone shallow-tag --depth 1 --branch 1.6.1
got=$(chain "$tmp/shallow-tag")
[ "$got" = "1.6.1 0 releases/tags/1.6.1" ] \
    || bad "shallow release-tag clone: got '$got', want '1.6.1 0 releases/tags/1.6.1'."

# 5. A source tarball of dev-branch, with no .git: nothing tells it from a
# release, so it keeps the release FOS, as before.
mkdir -p "$tmp/tarball"
git -C "$fx" archive dev-branch | tar -x -C "$tmp/tarball"
got=$(chain "$tmp/tarball")
[ "$got" = "1.6.1 0 releases/tags/1.6.1" ] \
    || bad "tarball: got '$got', want '1.6.1 0 releases/tags/1.6.1'."

[ $rc -eq 0 ] && echo "ok: shallow working-branch clones get Latest FOS; release trees keep their tag"
exit $rc
