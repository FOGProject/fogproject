#!/bin/sh
# tests/prepush.sh -- run the fast source-lint tests before a push.
#
# What: runs the static tests that pin source shape (namespace backslash on
# built-in classes, US spelling, getClass literals, $_REQUEST, $foglang, the
# per-run DB name, PSR-4 layout, the optional-columns manifest, the Composer
# classmap), plus every DB-free test the branch adds or changes, plus php -l
# on every PHP file the branch changes against its base. No database needed.
# Why: CI enforces these rules too, but a red CI run costs a full round trip.
# The writer of the code runs them before the push, human or agent (AGENTS.md).
# Usage: sh tests/prepush.sh [base-ref]
#   The default base is whichever of origin/dev-branch and the newest
#   origin/working-* the branch is closest to.
# Exit: 0 all pass; 1 any failure (the failing test's output is printed).
set -u
cd "$(dirname "$0")/.." || exit 1
base=${1:-}
if [ -z "$base" ]; then
    # The base is the candidate the branch is closest to: fewest commits of
    # HEAD not on it. "Is an ancestor" fails once the base moves on, and then
    # every changed file of the other line would be linted as this branch's.
    beta=$(git for-each-ref --format='%(refname:short)' 'refs/remotes/origin/working-*' | sort -V | tail -n 1)
    best=-1
    for cand in origin/dev-branch $beta; do
        n=$(git rev-list --count "$cand..HEAD" 2>/dev/null) || continue
        if [ "$best" -lt 0 ] || [ "$n" -lt "$best" ]; then best=$n; base=$cand; fi
    done
fi
if [ -z "$base" ]; then
    echo "FAIL prepush: no base found; run git fetch origin, or pass a base ref"
    exit 1
fi
tests="global-class-prefix us-spelling getclass-literals no-raw-request-superglobal
no-foglang-reads-in-core db-tests-use-a-per-run-database no-bare-core-references
psr4-layout psr4-bridge optional-columns-carry-defaults php-version-docblocks
composer-classmap-current"
# Also every DB-free test the branch adds or changes: its own new tests are
# the likeliest to be red, and CI is the slow place to learn it.
for f in $(git diff --name-only --diff-filter=AM "$base"...HEAD -- 'tests/*.test.php'); do
    grep -qE 'FOG_TEST_DSN|REHEARSAL_CI_DB' "$f" && continue
    t=$(basename "$f" .test.php)
    case " $tests " in *" $t "*) ;; *) tests="$tests $t" ;; esac
done
out=$(mktemp -d)
for t in $tests; do
    [ -f "tests/$t.test.php" ] || continue
    ( php "tests/$t.test.php" >"$out/$t.log" 2>&1; echo $? >"$out/$t.rc" ) &
done
fail=0
# A file, not process substitution: the script must run under a POSIX sh
# (dash on Debian and Ubuntu runners), as AGENTS.md tells agents to call it.
git diff --name-only "$base"...HEAD -- '*.php' >"$out/changed"
while IFS= read -r f; do
    [ -f "$f" ] || continue
    php -l "$f" >/dev/null 2>"$out/lint.err" || { echo "FAIL php -l $f"; cat "$out/lint.err"; fail=1; }
done <"$out/changed"
wait
for t in $tests; do
    [ -f "$out/$t.rc" ] || continue
    if [ "$(cat "$out/$t.rc")" != 0 ]; then
        echo "FAIL $t"; grep -v T_NULLSAFE "$out/$t.log" | tail -15; fail=1
    fi
done
rm -rf "$out"
# A schema change must pass tests/schema-local.sh on this exact tree before
# the push: a PR gates only on mariadb:10.5, so the other database legs would
# otherwise fail first at night, after merge. The script writes
# `<tree> <images>` to <git dir>/schema-local.pass for a clean all-pass run.
# Only a change to the schema itself triggers it.
schema_paths=$(git diff --name-only "$base"...HEAD -- 'packages/web/commons/schema*.php')
if [ -n "$schema_paths" ] && [ -f tests/schema-local.sh ]; then
    tree=$(git rev-parse 'HEAD^{tree}')
    stamp="$(git rev-parse --absolute-git-dir)/schema-local.pass"
    if [ ! -f "$stamp" ] || [ "$(cut -d' ' -f1 "$stamp")" != "$tree" ]; then
        echo "FAIL schema-local: this branch changes the schema:"
        printf '  %s\n' $schema_paths | sort -u
        echo "  Run: sh tests/schema-local.sh  (on the committed tree, then push)"
        fail=1
    fi
fi
[ "$fail" = 0 ] && echo "prepush: all source-lint tests pass (base $base)"
exit "$fail"
