#!/bin/bash
#
# The installer creates the stored secret key once, and never replaces it.
#
#   tests/stored-key.test.sh
#
# #3156. Every reversible credential in the database (AD, LDAP, storage node
# and plugin passwords) is sealed under one 256-bit key in secrets/stored.key
# under the PKI root. The helper is _ensureStoredSecretKey() in
# lib/common/functions.sh. Three properties are load-bearing:
#
#   (a) The file is created when it is absent: 64 hex characters, mode 0640,
#       in a 0710 directory. FOG\Util\StoredSecret refuses anything else.
#   (b) An existing file is NEVER overwritten. A new key makes every sealed
#       password unreadable, and the installer runs on every upgrade.
#   (c) When the key is absent but the database already holds sealed values (a
#       restore onto a rebuilt server), the installer says so loudly before it
#       makes a new key.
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
    sqlclient=""
    DB_name=""
    mkdir -p "$fogprogramdir" "$PKI_root_dir"
    KEY="$PKI_root_dir/secrets/stored.key"
}

echo "== an absent key is created =="
newcase fresh
out="$(_ensureStoredSecretKey)"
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
[[ -e "$PKI_root_dir/secrets/webhook.key" || -e "$PKI_root_dir/secrets/bootpin.key" || -e "$PKI_root_dir/secrets/remote.key" ]] \
    && bad "A: no other key file is made" \
    || ok "A: no other key file is made"
[[ $out == *WARNING* ]] && bad "A: no warning with no database to read" || ok "A: no warning with no database to read"

echo "== an existing key is never overwritten =="
before="$(cat "$KEY")"
_ensureStoredSecretKey >/dev/null
is "$(cat "$KEY")" "$before" "B: a second run leaves the key as it was"
# An admin-supplied key, and a looser mode that the helper puts right.
printf '%s\n' "$(printf 'ab%.0s' {1..32})" > "$KEY"
chmod 0644 "$KEY"
kept="$(cat "$KEY")"
_ensureStoredSecretKey >/dev/null
is "$(cat "$KEY")" "$kept" "B: an existing key of the admin's own is kept"
is "$(stat -c %a "$KEY")" "640" "B: and its mode is set back to 0640"
# Even a file that is not a key is left alone: replacing it is not the
# installer's call, and PkiSecret::read() already ignores it.
printf 'not a key\n' > "$KEY"
_ensureStoredSecretKey >/dev/null
is "$(cat "$KEY")" "not a key" "B: a file that is not a key is not replaced either"

echo "== a failed openssl leaves no file behind =="
newcase broken
openssl() { return 1; }
_ensureStoredSecretKey >/dev/null
rc=$?
unset -f openssl
is "$rc" "1" "C: the helper reports the failure"
[[ -e $KEY ]] && bad "C: no partial key file is left" || ok "C: no partial key file is left"

echo "== two keys are never the same =="
newcase one
_ensureStoredSecretKey >/dev/null
newcase two
_ensureStoredSecretKey >/dev/null
[[ "$(cat "$WORK/one/etc/fog/pki/secrets/stored.key")" != "$(cat "$WORK/two/etc/fog/pki/secrets/stored.key")" ]] \
    && ok "D: each install draws its own key" \
    || bad "D: each install draws its own key"

echo "== sealed values and no key: the restore warning =="
# A stand-in for the mysql client: it answers the count query.
fakesql_count=2
fakesql() { echo "$fakesql_count"; }
newcase restored
sqlclient=fakesql
DB_name=fog
DB_password=x
sqloptionsuser=""
out="$(_ensureStoredSecretKey)"
[[ $out == *WARNING* && $out == *stored.key* ]] \
    && ok "E: sealed values and no key print the restore warning" \
    || bad "E: sealed values and no key print the restore warning"
[[ -f $KEY ]] && ok "E: the installer still makes a key" || bad "E: the installer still makes a key"
[[ "$(cat "$error_log")" == *"sealed stored secrets found"* ]] \
    && ok "E: and the error log has a line" \
    || bad "E: and the error log has a line"
# The key exists now: a second run says nothing.
out="$(_ensureStoredSecretKey)"
[[ $out == *WARNING* ]] && bad "E: an existing key prints no warning" || ok "E: an existing key prints no warning"
# No sealed value in the database: no warning.
newcase clean
sqlclient=fakesql
DB_name=fog
fakesql_count=0
out="$(_ensureStoredSecretKey)"
[[ $out == *WARNING* ]] && bad "E: a database with no sealed value prints no warning" || ok "E: a database with no sealed value prints no warning"
unset -f fakesql

echo "== the installer calls it =="
# The call must be inside createSSLCA() and after _ensureRemoteKey: the key
# is made once the PKI tree and the other secret keys exist.
SSLCA_BODY="$(awk '/^createSSLCA\(\) \{/{f=1} f{print} f&&/^}/{exit}' "$FUNCS")"
[[ -n $SSLCA_BODY ]] && ok "F: createSSLCA() body was found" || bad "F: createSSLCA() body was found"
callLine="$(grep -n '^    _ensureStoredSecretKey$' <<<"$SSLCA_BODY" | head -n 1 | cut -d: -f1)"
afterLine="$(grep -n '^    _ensureRemoteKey$' <<<"$SSLCA_BODY" | head -n 1 | cut -d: -f1)"
[[ -n $callLine ]] \
    && ok "F: createSSLCA calls _ensureStoredSecretKey" \
    || bad "F: createSSLCA calls _ensureStoredSecretKey"
[[ -n $callLine && -n $afterLine && $callLine -gt $afterLine ]] \
    && ok "F: and the call follows _ensureRemoteKey" \
    || bad "F: and the call follows _ensureRemoteKey"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
