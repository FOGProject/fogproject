#!/bin/bash
#
# updatefog.sh forwards --fos-channel to the installer it runs (GH-2369).
#
# The installer that runs is the one updatefog.sh just checked out, and a branch
# older than the option refuses it as unknown and fails the update. So the
# option is forwarded only to an installer that declares it, and only when the
# admin gave it. This runs the real block from bin/updatefog.sh, from the
# fosChannelArgs setup through the installer call, against a stub installer
# that records its arguments.
#
# Usage: bash tests/updatefog-fos-channel.test.sh
#        UPDATER=<other copy> bash tests/updatefog-fos-channel.test.sh
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
UPDATER="${UPDATER:-bin/updatefog.sh}"
[[ -r $UPDATER ]] || { echo "cannot read $UPDATER"; exit 1; }

PASS=0
FAIL=0
ok() { echo "  ok   $1"; PASS=$((PASS + 1)); }
bad() { echo "  FAIL $1"; FAIL=$((FAIL + 1)); }

echo "1. the option is parsed and validated"
opts="$(sed -n 's/^longopts="\(.*\)"$/\1/p' "$UPDATER")"
[[ ,$opts, == *,fos-channel:,* ]] && ok "longopts declares fos-channel:" || bad "longopts lacks fos-channel: ($opts)"

echo "2. the real forwarding block, against a stub installer"
block="$(awk '/^fosChannelArgs=\(\)$/ { on = 1 } on { print } on && /bash installfog\.sh/ { exit }' "$UPDATER")"
if [[ -z $block ]]; then
    bad "no fosChannelArgs block ending in the installer call"
else
    work="$(mktemp -d)" || exit 1
    trap 'rm -rf "$work"' EXIT
    mkstub() {
        # $1: 1 = the stub declares the option, as a current installfog.sh does.
        mkdir -p "$work/repo/bin"
        {
            echo '#!/bin/bash'
            [[ $1 -eq 1 ]] && echo '# longopts="...,fos-channel:,..."'
            echo 'printf "%s\n" "$@" > "$ARGV_OUT"'
        } > "$work/repo/bin/installfog.sh"
    }
    run() {
        # $1: sfoschannel. Prints the installer's argv, one per line, then the
        # updater's own output after a marker.
        : > "$work/argv"
        (
            FOG_git_path="$work/repo" branch=stable error_log="$work/log"
            yesFlag=(-Y) channelArgs=() sfoschannel="$1"
            export ARGV_OUT="$work/argv"
            # The real one also records the message for the update log.
            updateSay() { echo " * $1"; }
            eval "$block"
        ) > "$work/out" 2>&1
        cat "$work/argv"
        echo "--out--"
        cat "$work/out"
    }

    mkstub 1
    got="$(run latest)"
    grep -qx -- '--fos-channel' <<<"$got" && grep -qx 'latest' <<<"$got" \
        && ok "--fos-channel latest reaches an installer that supports it" \
        || bad "--fos-channel latest not forwarded: $got"

    got="$(run "")"
    ! grep -qx -- '--fos-channel' <<<"$got" \
        && ok "no --fos-channel given: nothing forwarded, .fogsettings decides" \
        || bad "forwarded --fos-channel when none was given: $got"

    mkstub 0
    got="$(run latest)"
    if ! grep -qx -- '--fos-channel' <<<"$got" && grep -q 'does not support --fos-channel' <<<"$got"; then
        ok "an older installer is not handed the option, and the admin is told"
    else
        bad "older installer case wrong: $got"
    fi
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
