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
# _webSudoersRule leaves the line out where visudo rejects it. sudo-rs (Ubuntu
# 26.04) has no requiretty.
#
# Static, plus the real _webSudoersRule with visudo stubbed on PATH, plus the
# host's real visudo when present. No install, no network, no root.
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
grant="apache ALL=(root) NOPASSWD: ${helper}"
exempt="Defaults!${helper} !requiretty"

# _webSudoersRule asks visudo whether it knows requiretty. Two stubs stand in
# for the two answers. Classic sudo accepts the line. The sudo-rs visudo
# (Ubuntu 26.04) rejects it.
stubs="$(mktemp -d)" || exit 1
trap 'rm -rf "$stubs"' EXIT
mkdir -p "$stubs/sudo" "$stubs/sudo-rs"
printf '#!/bin/sh\nexit 0\n' > "$stubs/sudo/visudo"
# The file is visudo's last argument.
printf '#!/bin/sh\nfor f; do :; done\ngrep -q requiretty "$f" && exit 1\nexit 0\n' > "$stubs/sudo-rs/visudo"
chmod +x "$stubs/sudo/visudo" "$stubs/sudo-rs/visudo"

out="$(PATH="$stubs/sudo:$PATH" _webSudoersRule "$helper")"
if [[ $out == "$grant"$'\n'"$exempt" ]]; then
    ok "classic sudo: grants the helper and exempts only it from requiretty"
else
    fail "classic sudo: _webSudoersRule printed:
$out"
fi

rsout="$(PATH="$stubs/sudo-rs:$PATH" _webSudoersRule "$helper")"
if [[ $rsout == "$grant" ]]; then
    ok "sudo-rs: grants the helper and leaves out the line its visudo rejects"
else
    fail "sudo-rs: _webSudoersRule printed:
$rsout"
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

# The installer refuses a drop-in that visudo rejects. So the real function,
# run against the real visudo, must print a drop-in that visudo accepts.
if command -v visudo >/dev/null 2>&1; then
    tmp="$(mktemp)"
    _webSudoersRule "$helper" > "$tmp"
    if visudo -cqf "$tmp" >/dev/null 2>&1; then
        ok "this host's visudo accepts the drop-in"
    else
        fail "this host's visudo rejects the drop-in:
$(cat "$tmp")"
    fi
    rm -f "$tmp"
else
    echo "  SKIP  visudo not installed; syntax not checked"
fi

exit $FAIL
