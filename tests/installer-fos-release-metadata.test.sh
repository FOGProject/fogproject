#!/bin/bash
#
# The FOS tag and versions downloadfiles() stamps come from the FOS release it
# downloads.
#
# A release build (FOG_VERSION X.Y.Z, e.g. master's 1.6.1) downloads the FOS
# release of the same tag; any other build downloads Latest. The tag_name and
# the kernel and Buildroot versions stamped on the files were always read from
# releases/latest, so a release install stamped its FOS 1.6.1 files with the
# newest EXP build's tag and kernel. This runs the selection lines themselves
# for both kinds of version, and checks the file URLs use the same rule.
#
# Usage: bash tests/installer-fos-release-metadata.test.sh
# Exit status 0 = pass, 1 = fail.

FUNCS="${FUNCS:-$(dirname "$0")/../lib/common/functions.sh}"
fail=0
ok() { echo "  ok   $1"; }
bad() { echo "  FAIL $1"; fail=1; }
body() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { inside = 1 }
        inside { print }
        inside && /^}/ { exit }
    ' "$2" | grep -vE '^[[:space:]]*#'
}

dl="$(body downloadfiles "$FUNCS")"
sel="$(printf '%s\n' "$dl" | grep -E 'fosRelease=' )"
if [[ -z $sel ]]; then
    bad "downloadfiles() has no fosRelease selection"
else
    pick() {
        local version="$1"
        eval "$(printf '%s\n' "$sel" | sed 's/^[[:space:]]*local[[:space:]]*//')"
        echo "$fosRelease"
    }
    got="$(pick 1.6.2)"
    [[ $got == "releases/tags/1.6.2" ]] && ok "release 1.6.2 reads releases/tags/1.6.2" || bad "release 1.6.2 reads '$got'"
    got="$(pick 1.6.1.295)"
    [[ $got == "releases/latest" ]] && ok "dev build 1.6.1.295 reads releases/latest" || bad "dev build 1.6.1.295 reads '$got'"
    got="$(pick '')"
    [[ $got == "releases/latest" ]] && ok "no version reads releases/latest" || bad "no version reads '$got'"
fi

if printf '%s\n' "$dl" | grep -E 'api\.github\.com/repos/FOGProject/fos/' | grep -q '\${fosRelease}'; then
    ok "the metadata request uses the selected release"
else
    bad "the metadata request does not use \${fosRelease}"
fi

# The file URLs and the metadata must choose the same release, by the same test.
n="$(printf '%s\n' "$dl" | grep -cF '[[ $version =~ ^[0-9]\.[0-9]\.[0-9]+$ ]]')"
[[ $n -eq 2 ]] && ok "the file URLs and the metadata use the same version test" || bad "the version test appears $n times in downloadfiles(), expected 2"

[[ $fail -eq 0 ]] && echo "ok  installer-fos-release-metadata" || echo "FAIL installer-fos-release-metadata"
exit $fail
