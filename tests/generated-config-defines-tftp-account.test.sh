#!/bin/bash
#
# The generated Config defines TFTP_FTP_USERNAME and TFTP_FTP_PASSWORD for every
# caller (#2998).
#
# BootFileMirror reads both constants in a service on a storage node. The
# installer template defined them only in _initSetting(), which runs only when
# $node is 'schema'. A service has no node, so the constants were undefined.
# The storage node views now mask ngmPass, so the constants are the only
# source of the login. Without them the mirror logs in with an empty password.
#
# This renders the REAL template block from lib/common/functions.sh, the way
# tests/generated-config-defines-storage-account.test.sh does, and loads it in
# both cases:
#   - no node (a service): both constants are defined, with the installer's values;
#   - the schema node: both are still defined, and defined once (a second
#     define() of the same constant is a warning, made fatal here).
#
# Usage: tests/generated-config-defines-tftp-account.test.sh
# Exit status 0 = pass, 1 = fail.

set -euo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
functions="$REPO/lib/common/functions.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

fail() { echo "FAIL: $*"; exit 1; }

end=$(grep -n -E '^\}" > "\$\{webdirdest\}/commons/config\.class\.php"$' "$functions" | head -1 | cut -d: -f1)
[[ -n $end ]] || fail "no config template end marker in $functions"
start=$(head -n "$end" "$functions" | grep -n -E '^    echo "<\?php$' | tail -1 | cut -d: -f1)
[[ -n $start ]] || fail "no config template start marker in $functions"
body="$(sed -n "${start},$((end - 1))p" "$functions")"$'\n}"'
grep -q 'class Config' <<<"$body" || fail "the block found is not the config template"

# Values that are not fogproject, so a literal in the template cannot pass.
SVC_user=fogstore
SVC_password=fogstorepw
set +u
eval "$body" > "$WORK/config.class.php" || fail "could not render the template"
set -u
php -l "$WORK/config.class.php" >/dev/null || fail "the rendered template is not valid PHP"

probe() {
    php -r '
        set_error_handler(function ($no, $str) { throw new ErrorException($str, 0, $no); });
        $node = $argv[2];
        require $argv[1];
        new Config();
        echo (defined("TFTP_FTP_USERNAME") ? TFTP_FTP_USERNAME : "(undefined)")
            . ":" . (defined("TFTP_FTP_PASSWORD") ? TFTP_FTP_PASSWORD : "(undefined)");
    ' "$WORK/config.class.php" "$1" 2>&1
}

pass=0
check() {
    local label=$1 got=$2
    [[ $got == fogstore:fogstorepw ]] || fail "$label: expected fogstore:fogstorepw, got: $got"
    pass=$((pass + 1))
}
check "a service (no node) sees the TFTP account" "$(probe '')"
check "the schema node sees it, defined once" "$(probe schema)"

echo "ok  $pass checks passed"
