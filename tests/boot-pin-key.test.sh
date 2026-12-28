#!/bin/bash
#
# The installer creates the Reveal PIN key once, and never replaces it.
#
#   tests/boot-pin-key.test.sh
#
# #2213. An image boot PIN keeps an AES copy of itself (bpSecret), encrypted
# with one 256-bit key in secrets/bootpin.key under the PKI root. The helper
# is _ensureBootPinKey() in lib/common/functions.sh. Two properties are
# load-bearing:
#
#   (a) The file is created when it is absent: 64 hex characters, mode 0640,
#       in a 0710 directory. BootPin::revealKey() refuses anything else, so a
#       short or non-hex file silently turns the feature off.
#   (b) An existing file is NEVER overwritten. A new key makes every stored
#       bpSecret unreadable, and the installer runs on every upgrade.
#
# A run as an unprivileged user cannot chown to root, so the owner is not
# asserted here; the mode and the content are, and those are what break.
#
# Runs on generated fixtures: no install, no network, no root, and it never
# touches the host's own /etc/fog.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

WORK="$(mktemp -d)" || exit 1
trap 'chmod -R u+rwX "$WORK" 2>/dev/null; rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

error_log="$WORK/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }

# Every case has its own tree. fogprogramdir is set so _pkiRootDir does not
# try to migrate anything, and PKI_root_dir keeps the helper off /etc/fog.
newcase() {
    CASE="$WORK/$1"
    fogprogramdir="$CASE/opt/fog"
    PKI_root_dir="$CASE/etc/fog/pki"
    apacheuser="$(id -un)"
    mkdir -p "$fogprogramdir" "$PKI_root_dir"
    KEY="$PKI_root_dir/secrets/bootpin.key"
}

echo "== an absent key is created =="
newcase fresh
_ensureBootPinKey
rc=$?
is "$rc" "0" "A: the helper succeeds"
[[ -f $KEY ]] && ok "A: the key file exists under the PKI root" || bad "A: the key file exists under the PKI root"
if [[ "$(cat "$KEY" 2>/dev/null)" =~ ^[0-9a-f]{64}$ ]]; then
    ok "A: it holds 64 hex characters and nothing else"
else
    bad "A: it holds 64 hex characters and nothing else"
fi
is "$(stat -c %a "$KEY" 2>/dev/null)" "640" "A: the file is 0640"
is "$(stat -c %a "$PKI_root_dir/secrets" 2>/dev/null)" "710" "A: the directory is 0710, traverse only"

echo "== an existing key is never overwritten =="
before="$(cat "$KEY")"
_ensureBootPinKey
is "$(cat "$KEY")" "$before" "B: a second run leaves the key as it was"
# An admin-supplied key, and a looser mode that the helper puts right.
printf '%s\n' "$(printf 'ab%.0s' {1..32})" > "$KEY"
chmod 0644 "$KEY"
kept="$(cat "$KEY")"
_ensureBootPinKey
is "$(cat "$KEY")" "$kept" "B: an existing key of the admin's own is kept"
is "$(stat -c %a "$KEY")" "640" "B: and its mode is set back to 0640"
# Even a file that is not a key is left alone: replacing it is not the
# installer's call, and BootPin::revealKey() already ignores it.
printf 'not a key\n' > "$KEY"
_ensureBootPinKey
is "$(cat "$KEY")" "not a key" "B: a file that is not a key is not replaced either"

echo "== a failed openssl leaves no file behind =="
newcase broken
openssl() { return 1; }
_ensureBootPinKey
rc=$?
unset -f openssl
is "$rc" "1" "C: the helper reports the failure"
[[ -e $KEY ]] && bad "C: no partial key file is left" || ok "C: no partial key file is left"

echo "== two keys are never the same =="
newcase one
_ensureBootPinKey
newcase two
_ensureBootPinKey
[[ "$(cat "$WORK/one/etc/fog/pki/secrets/bootpin.key")" != "$(cat "$WORK/two/etc/fog/pki/secrets/bootpin.key")" ]] \
    && ok "D: each install draws its own key" \
    || bad "D: each install draws its own key"

echo "== the installer calls it, and PHP is told where the PKI root is =="
# The call must be inside createSSLCA() and after createAgentIntermediateCA,
# the last PKI creation step it follows: the key is made once the tree exists.
SSLCA_BODY="$(awk '/^createSSLCA\(\) \{/{f=1} f{print} f&&/^}/{exit}' "$FUNCS")"
[[ -n $SSLCA_BODY ]] && ok "E: createSSLCA() body was found" || bad "E: createSSLCA() body was found"
callLine="$(grep -n '^    _ensureBootPinKey$' <<<"$SSLCA_BODY" | head -n 1 | cut -d: -f1)"
afterLine="$(grep -n '^    createAgentIntermediateCA$' <<<"$SSLCA_BODY" | head -n 1 | cut -d: -f1)"
[[ -n $callLine ]] \
    && ok "E: createSSLCA calls _ensureBootPinKey" \
    || bad "E: createSSLCA calls _ensureBootPinKey"
[[ -n $callLine && -n $afterLine && $callLine -gt $afterLine ]] \
    && ok "E: and the call follows createAgentIntermediateCA" \
    || bad "E: and the call follows createAgentIntermediateCA"
for root in "" "$WORK/other"; do
    (PKI_root_dir="$root"; writeFogPaths "$WORK/fogpaths.php")
    grep -qF "define('FOG_PKI_DIR', '${root:-/etc/fog/pki}');" "$WORK/fogpaths.php" \
        && ok "E: fogpaths.php carries FOG_PKI_DIR, PKI_root_dir '$root'" \
        || bad "E: fogpaths.php carries FOG_PKI_DIR, PKI_root_dir '$root'"
done

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
