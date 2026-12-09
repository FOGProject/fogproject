#!/bin/bash
#
# The generated Config defines STORAGE_FTP_USERNAME for every caller (forum
# 18350).
#
# The services run replication and image verification as the storage account
# (#2366). FOGService::_runAsAccount() reads the name from this constant. The
# installer template used to define it only in _initSetting(), which runs only
# when $node is 'schema'. A service has no node, so the constant was undefined
# and every transfer was refused with "the storage account does not exist".
#
# This renders the REAL template block from lib/common/functions.sh, the way
# tests/upgrade-from-15-ci.test.sh does, and loads it in both cases:
#   - no node (a service): the constant is defined, with the installer's name;
#   - the schema node: it is still defined, and defined once (a second
#     define() of the same constant is a warning, made fatal here).
#
# Usage: tests/generated-config-defines-storage-account.test.sh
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

# A name that is not fogproject, so a literal in the template cannot pass.
SVC_user=fogstore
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
        echo defined("STORAGE_FTP_USERNAME") ? STORAGE_FTP_USERNAME : "(undefined)";
    ' "$WORK/config.class.php" "$1" 2>&1
}

pass=0
check() {
    local label=$1 got=$2
    [[ $got == fogstore ]] || fail "$label: expected fogstore, got: $got"
    pass=$((pass + 1))
}
check "a service (no node) sees the storage account" "$(probe '')"
check "the schema node sees it, defined once" "$(probe schema)"

echo "ok  $pass checks passed"
