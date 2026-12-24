#!/bin/bash
#
# Guards the PHP upload limits the installer sets (#3662).
#
#   tests/installer-php-upload-limits.test.sh
#
# The installer replaced only the stock text "post_max_size = 8M" and
# "upload_max_filesize = 2M". A php.ini with 100M stayed at 100M, while the web
# server allows 3000 MB.
#
# What this pins:
#
#   1. a value below 3000M is raised, whatever its unit or spacing
#   2. an equal or higher value stays, and 0 (no limit) stays for both keys
#   3. a key that is missing or only commented is added
#   4. a second run changes nothing
#   5. a lower value in conf.d, /etc/php.d or the FPM pool file is reported,
#      and no override file is edited
#
# Needs bash, sed and grep. Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

# Only the upload-limit helpers, not the whole installer.
eval "$(awk '/^_phpUploadTarget=/{print} /^_(phpIniBytes|phpIniValue|phpUploadEnough|raisePhpUploadLimit|warnPhpUploadOverrides)\(\) \{/,/^\}/' "$FUNCS")"
for fn in _raisePhpUploadLimit _warnPhpUploadOverrides; do
    declare -F "$fn" >/dev/null || { echo "ERROR: could not extract $fn from $FUNCS" >&2; exit 1; }
done

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
ini="$WORK/php.ini"

# Both keys, as configureHttpd() calls them.
raise() {
    _raisePhpUploadLimit "$ini" post_max_size
    _raisePhpUploadLimit "$ini" upload_max_filesize
}
# The last uncommented value of a key.
val() { sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$ini" | tail -1; }

echo "installer PHP upload limits:"

# case <name> <php.ini lines> <expected post> <expected upload>
run() {
    printf '%b' "$2" >"$ini"
    raise
    is "$(val post_max_size)" "$3" "$1: post_max_size"
    is "$(val upload_max_filesize)" "$4" "$1: upload_max_filesize"
}

run "stock 8M/2M" 'post_max_size = 8M\nupload_max_filesize = 2M\n' 3000M 3000M
run "100M/100M" 'post_max_size = 100M\nupload_max_filesize = 100M\n' 3000M 3000M
run "1G" 'post_max_size = 1G\nupload_max_filesize = 1g\n' 3000M 3000M
run "4G stays" 'post_max_size = 4G\nupload_max_filesize = 4G\n' 4G 4G
run "exactly 3000M stays" 'post_max_size = 3000M\nupload_max_filesize = 3072000K\n' 3000M 3072000K
run "post 0 stays" 'post_max_size = 0\nupload_max_filesize = 8M\n' 0 3000M
run "upload 0 stays" 'post_max_size = 8M\nupload_max_filesize = 0\n' 3000M 0
run "plain bytes, low" 'post_max_size = 8388608\nupload_max_filesize = 2097152\n' 3000M 3000M
run "plain bytes, high" 'post_max_size = 4294967296\nupload_max_filesize = 4294967296\n' 4294967296 4294967296
run "no spaces" 'post_max_size=100M\nupload_max_filesize=100M\n' 3000M 3000M
run "not a number" 'post_max_size = lots\nupload_max_filesize =\n' 3000M 3000M
run "commented only" ';post_max_size = 8M\n; upload_max_filesize = 2M\n' 3000M 3000M
run "missing" '[PHP]\nmemory_limit = 128M' 3000M 3000M
is "$(grep -c '^memory_limit = 128M$' "$ini")" 1 "missing: the last line is kept whole"
run "the last value counts" 'post_max_size = 4G\npost_max_size = 8M\nupload_max_filesize = 8M\nupload_max_filesize = 4G\n' 3000M 4G

printf 'post_max_size = 100M\n;upload_max_filesize = 2M\n' >"$ini"
raise
cp "$ini" "$WORK/first.ini"
raise
cmp -s "$ini" "$WORK/first.ini" && ok "a second run changes nothing" || bad "a second run changes nothing"

# --- overrides ---------------------------------------------------------------
pool="$WORK/www.conf"
mkdir -p "$WORK/conf.d" "$WORK/php.d"
printf 'post_max_size = 3000M\nupload_max_filesize = 3000M\n' >"$ini"
: >"$pool"
is "$(_warnPhpUploadOverrides "$ini" "$pool" "$WORK/php.d")" "" "no override: no warning"

printf ';php_admin_value[post_max_size] = 8M\n; php_value[upload_max_filesize] = 2M\nphp_value[post_max_size] = 4G\n' >"$pool"
printf 'post_max_size = 0\nupload_max_filesize = 0\n;upload_max_filesize = 2M\n' >"$WORK/conf.d/10-ok.ini"
is "$(_warnPhpUploadOverrides "$ini" "$pool" "$WORK/php.d")" "" "commented or high values: no warning"

printf 'post_max_size = 64M\n' >"$WORK/conf.d/20-low.ini"
cp "$WORK/conf.d/20-low.ini" "$WORK/low.copy"
out="$(_warnPhpUploadOverrides "$ini" "$pool" "$WORK/php.d")"
is "$?" 0 "a warning does not fail"
[[ $out == *"$WORK/conf.d/20-low.ini: post_max_size = 64M"* ]] && ok "conf.d override named" || bad "conf.d override named: $out"
is "$(grep -c 'Warning:' <<<"$out")" 1 "one warning"
cmp -s "$WORK/conf.d/20-low.ini" "$WORK/low.copy" && ok "the override file is not edited" || bad "the override file is not edited"
rm "$WORK/conf.d/20-low.ini"

printf 'upload_max_filesize=16M\n' >"$WORK/php.d/30-low.ini"
out="$(_warnPhpUploadOverrides "$ini" "$pool" "$WORK/php.d")"
[[ $out == *"$WORK/php.d/30-low.ini: upload_max_filesize = 16M"* ]] && ok "extra folder override named" || bad "extra folder override named: $out"
rm "$WORK/php.d/30-low.ini"

printf 'php_admin_value[upload_max_filesize] = 32M\nphp_value[post_max_size] = 48M\n' >"$pool"
out="$(_warnPhpUploadOverrides "$ini" "$pool" "$WORK/php.d")"
[[ $out == *"$pool: php_admin_value[upload_max_filesize] = 32M"* ]] && ok "pool php_admin_value named" || bad "pool php_admin_value named: $out"
[[ $out == *"$pool: php_value[post_max_size] = 48M"* ]] && ok "pool php_value named" || bad "pool php_value named: $out"

# --- the installer calls them -----------------------------------------------
# shellcheck disable=SC2016
grep -q '_raisePhpUploadLimit "$phpini" post_max_size' "$FUNCS" \
    && grep -q '_raisePhpUploadLimit "$phpini" upload_max_filesize' "$FUNCS" \
    && ok "configureHttpd raises both keys" || bad "configureHttpd raises both keys"
# shellcheck disable=SC2016
grep -q '_warnPhpUploadOverrides "$phpini" "$phpfpmconf" /etc/php.d' "$FUNCS" \
    && ok "configureHttpd checks the overrides" || bad "configureHttpd checks the overrides"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
