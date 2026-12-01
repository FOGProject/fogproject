#!/bin/bash
#
# Pins the requiretty exemption in every sudoers drop-in the installer writes
# for the web tier (fogproject#2303).
#
#   tests/sudoers-no-requiretty.test.sh
#
# The web tier calls each root helper with "sudo -n" from a request, which has
# no TTY. On a server with "Defaults requiretty" (CIS, STIG), sudo refused the
# helper with "sorry, you must have a tty to run sudo". The Kernel Update page
# then could not sign a kernel. Each drop-in now carries
# "Defaults!<helper> !requiretty", scoped to that helper alone.
#
# Static, plus the real _webSudoersRule: no install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
FUNCS="$(cd "$HERE/.." && pwd)/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

FAIL=0
ok()   { echo "  ok    $1"; }
fail() { echo "  FAIL  $1"; FAIL=1; }

# Load the real function, not a copy of it.
fn="$(awk '/^_webSudoersRule\(\) \{/ { on = 1 } on { print } on && /^}/ { exit }' "$FUNCS")"
[[ -n $fn ]] || { echo "  FAIL  _webSudoersRule not found in functions.sh"; exit 1; }
eval "$fn"

apacheuser=apache
helper=/opt/fog/bin/fog-sign-kernel
out="$(_webSudoersRule "$helper")"
expected="apache ALL=(root) NOPASSWD: ${helper}
Defaults!${helper} !requiretty"
if [[ $out == "$expected" ]]; then
    ok "_webSudoersRule grants the helper and exempts only it from requiretty"
else
    fail "_webSudoersRule printed:
$out"
fi

# A global or per-user exemption ("Defaults !requiretty",
# "Defaults:apache !requiretty") would drop the check for every command.
if grep -Eq '^Defaults(:[^ ]+)?[[:space:]]+!requiretty' <<< "$out"; then
    fail "the exemption is not scoped to the helper"
else
    ok "no global or per-user requiretty exemption"
fi

# Every drop-in writer goes through _webSudoersRule. A new helper that writes
# its own NOPASSWD line would miss the exemption and fail the same way.
# The only NOPASSWD line must be the one inside _webSudoersRule, and every
# write of a drop-in .tmp file must come from _webSudoersRule.
nopasswd="$(grep -c 'NOPASSWD' "$FUNCS")"
bypass="$(grep '> "\${sudoersfile}.tmp"' "$FUNCS" | grep -vc '_webSudoersRule "\$helper"')"
if [[ $nopasswd -eq 1 && $bypass -eq 0 ]]; then
    ok "every sudoers drop-in is written through _webSudoersRule"
else
    fail "found $nopasswd NOPASSWD line(s) (want 1) and $bypass drop-in write(s) that skip _webSudoersRule (want 0)"
fi

# visudo rejects a bad line; check the real syntax when visudo is present.
if command -v visudo >/dev/null 2>&1; then
    tmp="$(mktemp)"
    printf '%s\n' "$out" > "$tmp"
    if visudo -cqf "$tmp" >/dev/null 2>&1; then
        ok "visudo accepts the drop-in"
    else
        fail "visudo rejects the drop-in"
    fi
    rm -f "$tmp"
else
    echo "  SKIP  visudo not installed; syntax not checked"
fi

exit $FAIL
