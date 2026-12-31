#!/bin/sh
#
# php-cs-fixer has nothing to change in the page shell.
#
# The pre-commit hook and CI run php-cs-fixer --rules=@PSR2 on each changed
# file. In a file that mixes HTML and PHP, the fixer can indent a block again
# on each run, so a commit changes lines that nobody touched. A block of
# several statements in management/other/index.php keeps its "<?php" tag, its
# comments and its statements at column 0 (#4383).
#
# Usage: sh tests/shell-template-fixer-stable.test.sh
# Exit status 0 = pass or skip, 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1

if ! command -v php-cs-fixer >/dev/null 2>&1; then
    echo "SKIP: php-cs-fixer is not installed"
    exit 0
fi

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
cp packages/web/management/other/index.php "$WORK/index.php" || exit 1
cd "$WORK" || exit 1

if ! php-cs-fixer fix index.php --rules=@PSR2 --dry-run --diff --using-cache=no >out 2>&1; then
    echo "FAIL: php-cs-fixer changes management/other/index.php, or did not run:"
    cat out
    exit 1
fi
echo "ok: php-cs-fixer changes nothing in management/other/index.php"
