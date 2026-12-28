#!/bin/bash
#
# Guards the mode of the fault log directory.
#
#   tests/fault-log-dir-mode.test.sh
#
# FOGBase::logFault() records database writes that did not land, on every
# path including the machine-facing ones that have no user. #1261 cut the
# failed statement's BOUND VALUES out of that line -- they were carrying
# password hashes, client tokens and storage node FTP passwords into a file
# on disk.
#
# What survives the cut is still not public: the class, the table and the
# shape of the statement that failed. So this directory is deliberately 0750
# while every other FOG log directory is 0755, and that difference is the
# thing most likely to be "tidied" back into line by someone matching the
# block above it. The writers are unaffected: the web user owns it.
#
# The daemons that run as root write to root-faults and root-web instead
# (#3924). Those two must belong to root, or their owner could put a symlink
# there and choose the file that root appends to.
#
# Pins four properties:
#
#   1. the directory is created at all;
#   2. it is chowned to the web user, so the web tier can write it;
#   3. it is chmodded 0750, and nothing later relaxes it;
#   4. root's two folders are made, belong to root, are closed to other
#      accounts, and the web group can read root-faults only.
#
# Static: reads lib/common/functions.sh. No install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

PASS=0; FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

grep -q 'mkdir -p \$servicelogs/faults' "$FUNCS" \
    && ok "the installer creates the fault log directory" \
    || bad "no mkdir for \$servicelogs/faults -- logFault() will fall back to error_log() forever"

grep -q 'chown \${apacheuser}:\${apacheuser} \$servicelogs/faults' "$FUNCS" \
    && ok "the fault log directory is owned by the web user" \
    || bad "the fault log directory is not chowned to the web user, so the web tier cannot write it"

grep -q 'chmod 0750 \$servicelogs/faults' "$FUNCS" \
    && ok "the fault log directory is 0750" \
    || bad "the fault log directory is not chmodded 0750 -- fault lines naming tables and statements are world-readable"

# A later, looser chmod on the same path would undo the one above.
if grep -E 'chmod +0?7[0-9]?5 +\$servicelogs/faults' "$FUNCS" | grep -qv 'chmod 0750'; then
    bad "something chmods \$servicelogs/faults world-readable"
else
    ok "nothing relaxes the fault log directory afterward"
fi

# The installer's own lines, run with commands that record their arguments.
# Two folders in a mkdir, so a plain grep for each one would miss a typo.
block="$(sed -n '/dots "Creating FOG root log directories"/,/errorStat/p' "$FUNCS")"
calls="$(
    dots() { :; }; errorStat() { :; }
    mkdir() { echo "mkdir $*" >&3; }; chown() { echo "chown $*" >&3; }; chmod() { echo "chmod $*" >&3; }
    servicelogs=/L apacheuser=www error_log=/dev/null
    eval "$block" 3>&1
)"
want='mkdir -p /L/root-faults /L/root-web
chown root:www /L/root-faults
chown root:root /L/root-web
chmod 2750 /L/root-faults
chmod 0750 /L/root-web'
[[ $calls == "$want" ]] \
    && ok "root's log folders belong to root, and the web group reads root-faults only" \
    || bad "root's log folders are not made as expected: $calls"

# A faults-service.log that an earlier release made as root. This test owns the
# file it makes, as root does in an install, so -O is true for it.
tmp=$(mktemp -d) || exit 1; trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/faults" "$tmp/other"
echo old > "$tmp/faults/faults-service.log"
ln -s "$tmp/other" "$tmp/faults/faults-service.log.1"
block="$(sed -n '/if \[\[ -f \$servicelogs\/faults\/faults-service.log/,/^    fi/p' "$FUNCS")"
( servicelogs=$tmp error_log=/dev/null; eval "$block" )
[[ -n $block && ! -e $tmp/faults/faults-service.log && ! -L $tmp/faults/faults-service.log.1 \
    && $(cat "$tmp/faults/faults-service.log.1") == old && -z $(ls -A "$tmp/other") ]] \
    && ok "root's old faults-service.log is renamed, so the web user's daemons can make their own" \
    || bad "root's old faults-service.log stays in the way of the web user's daemons"

printf '%s: %d passed, %d failed\n' "$(basename "$0")" "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
