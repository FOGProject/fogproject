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
#   5. a key in a [PATH=] or [HOST=] section is not the global value, and the
#      section is not edited
#   6. a warning only when the value PHP uses is too low: the last ini file
#      wins, then the pool file. No override file is edited
#
# Needs bash, sed, grep and php. Exit status 0 = pass, 1 = fail.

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
eval "$(awk '/^_phpUploadTarget=/{print} /^_(phpIniBytes|phpSectionLine|phpIniGlobal|phpIniHas|phpIniValue|phpScanDir|phpUploadEnough|raisePhpUploadLimit|warnPhpUploadOverrides)\(\) \{/,/^\}/' "$FUNCS")"
for fn in _raisePhpUploadLimit _warnPhpUploadOverrides; do
    declare -F "$fn" >/dev/null || { echo "ERROR: could not extract $fn from $FUNCS" >&2; exit 1; }
done

WORK="$(mktemp -d)" || exit 1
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

# --- what PHP itself reads ---------------------------------------------------
command -v php >/dev/null || { echo "ERROR: no php binary; PHP's own reading cannot be checked" >&2; exit 1; }
scan="$WORK/scan"
mkdir -p "$scan"
# The value PHP uses for key $1 with $ini and the scan folder.
php_says() { PHP_INI_SCAN_DIR="$scan" php -c "$ini" -r "echo ini_get('$1');" 2>/dev/null; }

# section <name> <php.ini lines>: PHP must read 3000M for both keys, and every
# line from the first [PATH=] or [HOST=] header on must stay as it was.
section() {
    printf '%b' "$2" >"$ini"
    local before after
    before=$(sed -n '/^\["\{0,1\}\([Pp][Aa][Tt][Hh]\|[Hh][Oo][Ss][Tt]\)/,$p' "$ini")
    raise
    after=$(sed -n '/^\["\{0,1\}\([Pp][Aa][Tt][Hh]\|[Hh][Oo][Ss][Tt]\)/,$p' "$ini")
    is "$(php_says post_max_size)/$(php_says upload_max_filesize)" 3000M/3000M "$1: PHP reads 3000M"
    is "$after" "$before" "$1: the section is not edited"
}
section "a [PATH=] section" '[PHP]\npost_max_size = 8M\nupload_max_filesize = 8M\n[PATH=/x]\npost_max_size = 1M\n'
section "keys only in a [host=] section" 'memory_limit = 128M\n[host=a.b]\npost_max_size = 8M\nupload_max_filesize = 4G\n'
section "a [Path =] header on line 1" '[Path =/x]\npost_max_size = 1M\n'
section "a plain header after [PATH=]" '[PATH=/x]\n[Session]\npost_max_size = 8M\n'
section "plain headers" '[PHP]\nmemory_limit = 128M\n[Date]\npost_max_size = 8M\nupload_max_filesize = 2M\n'
section "[ PATH= with a space is a plain header" 'post_max_size = 4G\n[ PATH=/x]\npost_max_size = 8M\n'

section "[PATH /x] with no =" '[PHP]\npost_max_size = 8M\n[PATH /x]\npost_max_size = 4G\nupload_max_filesize = 4G\n'
section "a quoted header" 'post_max_size = 8M\n["PATH=/x"]\npost_max_size = 4G\n'
section "any header that starts with host" 'post_max_size = 8M\n[Hosting]\npost_max_size = 4G\n'
section "a NUL byte in a comment" '; a\0b\npost_max_size = 8M\nupload_max_filesize = 2M\n[PATH=/x]\npost_max_size = 4G\n'
section "two NUL bytes on one line" ';a\0b\0c\npost_max_size = 8M\nupload_max_filesize = 2M\n[PATH=/x]\npost_max_size = 4G\n'
printf '[PATH]\npost_max_size = 8M\nupload_max_filesize = 2M\n' >"$ini"
raise
is "$(php_says post_max_size)/$(php_says upload_max_filesize)" 3000M/3000M "[PATH] alone is a plain header"

# A Latin-1 comment behind the value. sed must work on bytes: in a UTF-8 locale
# the old text stayed behind the new value, and PHP read 3000 bytes.
utf8=$(locale -a 2>/dev/null | grep -iE '^(C|en_US)\.utf-?8$' | head -n 1)
printf 'post_max_size = 8M ; gr\xf6\xdfe\nupload_max_filesize = 2M\n' >"$ini"
LC_ALL=${utf8:-C} raise
is "$(php_says post_max_size)" 3000M "a Latin-1 comment: PHP reads 3000M"
is "$(LC_ALL=C grep -c '^post_max_size = 3000M$' "$ini")" 1 "a Latin-1 comment: the line is replaced whole"

for v in -1 0; do
    run "$v stays" "post_max_size = $v\\nupload_max_filesize = $v\\n" "$v" "$v"
done

# --- overrides ---------------------------------------------------------------
pool="$WORK/www.conf"
: >"$pool"
base() { printf 'post_max_size = 3000M\nupload_max_filesize = 3000M\n' >"$ini"; rm -f "$scan"/*.ini; : >"$pool"; }
warn() { _warnPhpUploadOverrides "$ini" "$pool" "$scan"; }
lines() { warn | grep -c ' = '; }

base
is "$(warn)" "" "no override: no warning"

base
printf 'post_max_size = 8M\n' >"$scan/10-a.ini"
printf 'post_max_size = 4G\n' >"$scan/20-b.ini"
is "$(php_says post_max_size)" 4G "PHP: the later file wins"
is "$(warn)" "" "a later high value: no warning"

base
printf 'post_max_size = 4G\n' >"$scan/10-a.ini"
printf 'post_max_size = 64M\n' >"$scan/20-low.ini"
cp "$scan/20-low.ini" "$WORK/low.copy"
is "$(php_says post_max_size)" 64M "PHP: the later low file wins"
out="$(warn)"
is "$?" 0 "a warning does not fail"
[[ $out == *"$scan/20-low.ini: post_max_size = 64M"* ]] && ok "the winning file is named" || bad "the winning file is named: $out"
is "$(grep -c 'Warning:' <<<"$out")" 1 "one warning"
cmp -s "$scan/20-low.ini" "$WORK/low.copy" && ok "the override file is not edited" || bad "the override file is not edited"

base
printf 'upload_max_filesize = 8M\n' >"$scan/10-a.ini"
printf 'upload_max_filesize = 16M\n' >"$scan/9-b.ini"
is "$(php_says upload_max_filesize)" 16M "PHP: name order, 9 after 10"
is "$(lines)" 1 "two low files: one line for the key"
[[ $(warn) == *"$scan/9-b.ini: upload_max_filesize = 16M"* ]] && ok "name order: 9-b wins" || bad "name order: $(warn)"

base
printf 'post_max_size = 8M\n' >"$scan/10-a.ini"
printf 'post_max_size =\n' >"$scan/20-b.ini"
is "$(php_says post_max_size)" "" "PHP: an empty value wins"
is "$(warn)" "" "an empty later value: no warning"

base
printf 'post_max_size = -1\nupload_max_filesize = 0\n' >"$scan/10-a.ini"
is "$(warn)" "" "-1 and 0: no warning"

base
printf '[PATH=/x]\npost_max_size = 8M\n' >"$scan/10-a.ini"
is "$(php_says post_max_size)" 3000M "PHP: a [PATH=] value in the folder is not global"
is "$(warn)" "" "a [PATH=] value: no warning"

# The pool file beats the ini files. FPM reads it, so php -c cannot.
base
printf 'post_max_size = 8M\n' >"$scan/10-a.ini"
printf 'php_value[post_max_size] = 4G\n' >"$pool"
is "$(warn)" "" "a high pool value beats a low ini file"
printf 'php_admin_value[post_max_size] = 4G\nphp_value[post_max_size] = 48M\n' >"$pool"
is "$(warn)" "" "php_admin_value beats php_value"
printf 'php_value[post_max_size] = 4G\nphp_admin_value[upload_max_filesize] = 32M\nphp_admin_value[post_max_size] = 48M\n' >"$pool"
out="$(warn)"
[[ $out == *"$pool: php_admin_value[post_max_size] = 48M"* && $out == *"$pool: php_admin_value[upload_max_filesize] = 32M"* ]] \
    && ok "pool php_admin_value named" || bad "pool php_admin_value named: $out"
is "$(lines)" 2 "one line for each key"
printf ';php_admin_value[post_max_size] = 8M\nphp_value[post_max_size] = 48M\n' >"$pool"
base_scan=$(warn)
[[ $base_scan == *"$pool: php_value[post_max_size] = 48M"* ]] && ok "pool php_value named" || bad "pool php_value named: $base_scan"

printf '[hosting]\nphp_admin_value[post_max_size] = 8M\n' >"$pool"
[[ $(warn) == *"$pool: php_admin_value[post_max_size] = 8M"* ]] && ok "a pool named hosting is read" || bad "a pool named hosting is read"

is "$(_phpScanDir /etc/php.ini)" /etc/php.d "RHEL scans /etc/php.d"
mkdir -p "$WORK/remi/php.d"
is "$(_phpScanDir "$WORK/remi/php.ini")" "$WORK/remi/php.d" "a php.d folder beside php.ini"
is "$(_phpScanDir /etc/php/8.3/fpm/php.ini)" /etc/php/8.3/fpm/conf.d "Debian scans conf.d beside php.ini"

# --- the installer calls them -----------------------------------------------
# shellcheck disable=SC2016
grep -q '_raisePhpUploadLimit "$phpini" post_max_size' "$FUNCS" \
    && grep -q '_raisePhpUploadLimit "$phpini" upload_max_filesize' "$FUNCS" \
    && ok "configureHttpd raises both keys" || bad "configureHttpd raises both keys"
# shellcheck disable=SC2016
grep -q '_warnPhpUploadOverrides "$phpini" "$phpfpmconf" "$(_phpScanDir "$phpini")"' "$FUNCS" \
    && ok "configureHttpd checks the overrides" || bad "configureHttpd checks the overrides"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
