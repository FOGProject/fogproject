#!/bin/bash
#
# The FOS tag and versions downloadfiles() stamps come from the FOS release it
# downloads.
#
# A release build (FOG_VERSION X.Y.Z, e.g. master's 1.6.1) downloads the FOS
# release of the same tag; any other build downloads Latest, and so does a
# release with BOOT_fos_channel=latest (--fos-channel, GH-2369). The tag_name and
# the kernel and Buildroot versions stamped on the files were always read from
# releases/latest, so a release install stamped its FOS 1.6.1 files with the
# newest EXP build's tag and kernel. This runs the selection block itself for
# both kinds of version, and checks that the metadata request and the file URLs
# both follow that one selection.
#
# Usage: bash tests/installer-fos-release-metadata.test.sh
#        FUNCS=<other copy> bash tests/installer-fos-release-metadata.test.sh
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="${FUNCS:-lib/common/functions.sh}"
[[ -r $FUNCS ]] || { echo "cannot read $FUNCS"; exit 1; }

PASS=0
FAIL=0
ok() { echo "  ok   $1"; PASS=$((PASS + 1)); }
bad() { echo "  FAIL $1"; FAIL=$((FAIL + 1)); }
body() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { inside = 1 }
        inside { print }
        inside && /^}/ { exit }
    ' "$2" | grep -vE '^[[:space:]]*#'
}

dl="$(body downloadfiles "$FUNCS")"
[[ -n $dl ]] || { echo "downloadfiles() not found in $FUNCS"; exit 1; }

echo "1. the release is chosen once, from the version"

# The block from the isRelease declaration to the end of its if.
sel="$(printf '%s\n' "$dl" | awk '/local isRelease=/ { on = 1 } on { print } on && /^[[:space:]]*fi$/ { exit }')"
if [[ -z $sel ]]; then
    bad "downloadfiles() has no isRelease selection"
else
    pick() {
        local version="$1" BOOT_fos_channel="$2"
        eval "$(printf '%s\n' "$sel" | sed 's/^[[:space:]]*local[[:space:]]*//')"
        echo "$isRelease $fosRelease"
    }
    # version|BOOT_fos_channel|want. GH-2369: --fos-channel latest sends a
    # release down the Latest path; release, or unset, keeps the matching tag.
    for c in "1.6.2||1 releases/tags/1.6.2" "1.6.1.295||0 releases/latest" "||0 releases/latest" \
             "1.6.2|release|1 releases/tags/1.6.2" "1.6.2|latest|0 releases/latest" \
             "1.6.1.295|latest|0 releases/latest"; do
        IFS='|' read -r v ch want <<<"$c"
        got="$(pick "$v" "$ch")"
        [[ $got == "$want" ]] && ok "version '$v', fos channel '$ch' -> $want" \
            || bad "version '$v', fos channel '$ch' -> '$got', want '$want'"
    done
fi

echo "2. the metadata and the file URLs follow that one choice"

if printf '%s\n' "$dl" | grep -E 'api\.github\.com/repos/FOGProject/fos/' | grep -q '\${fosRelease}'; then
    ok "the metadata request uses \${fosRelease}"
else
    bad "the metadata request does not use \${fosRelease}"
fi
if printf '%s\n' "$dl" | grep -qE 'if \[\[ \$isRelease -eq 1 \]\]'; then
    ok "the file URLs are chosen by \$isRelease"
else
    bad "the file URLs are not chosen by \$isRelease"
fi
if printf '%s\n' "$dl" | grep -qE 'hashfile && \$isRelease -eq 0'; then
    ok "the cached hash is refreshed only for a non-release, by \$isRelease"
else
    bad "the cached hash refresh is not gated by \$isRelease"
fi
n="$(printf '%s\n' "$dl" | grep -cF '$version =~')"
[[ $n -eq 1 ]] && ok "the version is tested once" || bad "the version is tested $n times, want 1"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
