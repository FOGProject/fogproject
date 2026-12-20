#!/bin/bash
#
# #3043 slice E: the master node a FRESH install creates serves images over
# HTTPS. The column default (named step gh3043-serve-https-default) covers a
# node made afterward, but the master row is inserted by schema step 16,
# before the column exists, so it ends at 0. Only the installer can tell a
# fresh install from an upgrade, so it sets the one row.
#
#   tests/new-install-node-serve-https.test.sh
#
# Two conditions guard the write, as applyNewInstallDefaults() does, and this
# pins both, because dropping either one switches a working node on an
# upgrade or a re-install:
#
#   priorInstall     - .fogsettings existed before this run.
#   one node, no image - a re-install over a used database changes nothing.
#
# The UPDATE is a compare-and-set (AND ngmServeHttps=0).
#
# Static: greps the installer. No network, no root, no install, no database.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
INSTALLER="$REPO/bin/installfog.sh"

for f in "$FUNCS" "$INSTALLER"; do
    [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
done

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

echo "new install node serves images over HTTPS:"

body="$(sed -n '/^applyNewInstallNodeDefaults() {/,/^}/p' "$FUNCS")"
if [[ -z $body ]]; then
    bad "applyNewInstallNodeDefaults() exists in functions.sh"
else
    ok "applyNewInstallNodeDefaults() exists in functions.sh"
    grep -q 'priorInstall -eq 1 \]\] && return 0' <<<"$body" \
        && ok "it returns early on a machine that had FOG before" \
        || bad "it returns early on a machine that had FOG before"
    grep -q 'SELECT COUNT(\*) FROM nfsGroupMembers' <<<"$body" \
        && ok "it counts the nodes" \
        || bad "it counts the nodes"
    grep -q 'SELECT COUNT(\*) FROM images' <<<"$body" \
        && ok "it counts the images" \
        || bad "it counts the images"
    # The counts prove nothing without the return that acts on them.
    grep -q 'nodes == 1 && \$images == 0 \]\] || return 0' <<<"$body" \
        && ok "and returns early unless there is one node and no image" \
        || bad "and returns early unless there is one node and no image"
    grep -q 'SET ngmServeHttps=1 WHERE ngmIsMasterNode=1 AND ngmServeHttps=0' <<<"$body" \
        && ok "its UPDATE carries AND ngmServeHttps=0 (compare-and-set)" \
        || bad "its UPDATE carries AND ngmServeHttps=0 (compare-and-set)"
    grep -q 'errorStat' <<<"$body" \
        && ok "a failed UPDATE goes through errorStat" \
        || bad "a failed UPDATE goes through errorStat"
fi

# It is a function of its own: applyNewInstallDefaults() returns early on an
# empty userTracking read, which would skip this.
old="$(sed -n '/^applyNewInstallDefaults() {/,/^}/p' "$FUNCS")"
grep -q 'ngmServeHttps' <<<"$old" \
    && bad "applyNewInstallDefaults() does not carry the node write" \
    || ok "applyNewInstallDefaults() does not carry the node write"

calls="$(grep -n 'applyNewInstallDefaults$\|applyNewInstallNodeDefaults$' "$INSTALLER" | sed 's/^\([0-9]*\):.*\(applyNew[A-Za-z]*\)$/\1 \2/')"
first="$(awk '$2 == "applyNewInstallDefaults" { print $1 }' <<<"$calls")"
second="$(awk '$2 == "applyNewInstallNodeDefaults" { print $1 }' <<<"$calls")"
if [[ -n $first && -n $second && $second -gt $first ]]; then
    ok "installfog.sh calls it after applyNewInstallDefaults"
else
    bad "installfog.sh calls it after applyNewInstallDefaults"
fi
[[ $(grep -c 'applyNewInstallNodeDefaults$' "$INSTALLER") -eq 1 ]] \
    && ok "installfog.sh calls it once" \
    || bad "installfog.sh calls it once"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
