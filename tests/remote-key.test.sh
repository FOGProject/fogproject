#!/bin/bash
#
# The installer creates the remote server token key once, and never replaces it.
#
#   tests/remote-key.test.sh
#
# ADR 0055, slice 3b. The API token of a remote server (remoteServers.
# rsTokenCipher) is encrypted with one 256-bit key in secrets/remote.key under
# the PKI root. The helper is _ensureRemoteKey() in lib/common/functions.sh.
# Two properties are load-bearing:
#
#   (a) The file is created when it is absent: 64 hex characters, mode 0640,
#       in a 0710 directory. FOG\Util\RemoteSecret refuses anything else, so a
#       short or non-hex file silently stops a remote server from being saved.
#   (b) An existing file is NEVER overwritten. A new key makes every stored
#       token unreadable, and the installer runs on every upgrade.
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
    KEY="$PKI_root_dir/secrets/remote.key"
}

echo "== an absent key is created =="
newcase fresh
_ensureRemoteKey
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
[[ -e "$PKI_root_dir/secrets/webhook.key" || -e "$PKI_root_dir/secrets/bootpin.key" ]] \
    && bad "A: no other key file is made" \
    || ok "A: no other key file is made"

echo "== an existing key is never overwritten =="
before="$(cat "$KEY")"
_ensureRemoteKey
is "$(cat "$KEY")" "$before" "B: a second run leaves the key as it was"
# An admin-supplied key, and a looser mode that the helper puts right.
printf '%s\n' "$(printf 'ab%.0s' {1..32})" > "$KEY"
chmod 0644 "$KEY"
kept="$(cat "$KEY")"
_ensureRemoteKey
is "$(cat "$KEY")" "$kept" "B: an existing key of the admin's own is kept"
is "$(stat -c %a "$KEY")" "640" "B: and its mode is set back to 0640"
# Even a file that is not a key is left alone: replacing it is not the
# installer's call, and RemoteSecret::key() already ignores it.
printf 'not a key\n' > "$KEY"
_ensureRemoteKey
is "$(cat "$KEY")" "not a key" "B: a file that is not a key is not replaced either"

echo "== a failed openssl leaves no file behind =="
newcase broken
openssl() { return 1; }
_ensureRemoteKey
rc=$?
unset -f openssl
is "$rc" "1" "C: the helper reports the failure"
[[ -e $KEY ]] && bad "C: no partial key file is left" || ok "C: no partial key file is left"

echo "== two keys are never the same =="
newcase one
_ensureRemoteKey
newcase two
_ensureRemoteKey
[[ "$(cat "$WORK/one/etc/fog/pki/secrets/remote.key")" != "$(cat "$WORK/two/etc/fog/pki/secrets/remote.key")" ]] \
    && ok "D: each install draws its own key" \
    || bad "D: each install draws its own key"

echo "== the installer calls it =="
# The call must be inside createSSLCA() and after _ensureWebhookKey: the key
# is made once the PKI tree and the other secret keys exist.
SSLCA_BODY="$(awk '/^createSSLCA\(\) \{/{f=1} f{print} f&&/^}/{exit}' "$FUNCS")"
[[ -n $SSLCA_BODY ]] && ok "E: createSSLCA() body was found" || bad "E: createSSLCA() body was found"
callLine="$(grep -n '^    _ensureRemoteKey$' <<<"$SSLCA_BODY" | head -n 1 | cut -d: -f1)"
afterLine="$(grep -n '^    _ensureWebhookKey$' <<<"$SSLCA_BODY" | head -n 1 | cut -d: -f1)"
[[ -n $callLine ]] \
    && ok "E: createSSLCA calls _ensureRemoteKey" \
    || bad "E: createSSLCA calls _ensureRemoteKey"
[[ -n $callLine && -n $afterLine && $callLine -gt $afterLine ]] \
    && ok "E: and the call follows _ensureWebhookKey" \
    || bad "E: and the call follows _ensureWebhookKey"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
