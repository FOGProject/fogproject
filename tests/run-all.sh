#!/usr/bin/env sh
#
# Runs every test in this directory and reports one line each.
#
# The convention these tests already follow -- standalone scripts, exit 0 for
# pass and non-zero for fail, no framework and no database (docs/adr/0008
# -secure-boot-enrollment-task-type.md:103,144) -- was documented but had no
# runner, so "the test suite passes" meant a human remembering four commands.
# That is the same reason .githooks/lib/update-language.sh exists: one copy of
# the invocation, so the hook, CI and a developer all run the identical thing.
#
# Deliberately NOT wired into .githooks/pre-commit. The hook's only blocking
# gate is schemaCheck, and adding a second one is a change to how every commit
# in this repository behaves -- a separate decision from having a runner at all.
# CI (FOGProject/fog-workflows) is where this belongs.
#
# A test may skip: exit 0 having printed a line containing "SKIP".
# secureboot-authvars.test.sh does this when efitools is absent.
#
# PARALLEL, ONE CHAIN AT A TIME FOR THE DATABASE TESTS
#
# Each test is its own php or bash process, and most of a short test's time is
# that process starting up. Run one at a time, 822 of them took 584 s on a
# GitHub runner -- the whole critical path of a pull request, paid twice with
# the merge queue. Run $(nproc) at a time they finish in about a third of that
# (measured locally: 374 s serial, 136 s four-way, the same pass/fail set).
#
# The tests that name FOG_TEST_DSN or REHEARSAL_CI_DB can touch a real
# database server. Each names its database per run (#2532), but they still
# share that one server, and a test that breaks the naming rule would collide.
# So those run one after another in a single chain, alongside the pool, never
# two at once.
#
# Results print as each test finishes, so their order varies from run to run.
# The failure output and the totals come at the end, in file order.
#
# FOG_TEST_JOBS=1 runs everything serially, for when a failure looks like two
# tests interfering with each other.
#
# Usage: sh tests/run-all.sh
# Exit status 0 = every test passed or skipped, 1 = at least one failed.

# Internal: one test, run by a worker. Writes the test's output and exit status
# to the results directory and prints its one-line result.
#
# The test path comes LAST because xargs appends it.
#
# The item @db is the database chain: one worker that runs every test listed in
# db.list, one after another, so no two of them ever overlap.
if [ "$1" = '--one' ] && [ "$3" = '@db' ]; then
    while IFS= read -r t; do
        # </dev/null: a test that reads stdin must not eat the rest of the list.
        sh "$0" --one "$2" "$t" </dev/null
    done <"$2/db.list"
    exit 0
fi
if [ "$1" = '--one' ]; then
    results=$2
    t=$3
    name=$(basename "$t")

    # bash, not sh, for *.test.sh. Every one of them carries a #!/bin/bash
    # shebang and uses bash-only constructs -- [[ ]], arrays,
    # ${BASH_SOURCE[0]} -- because the code they exercise
    # (lib/common/functions.sh) is itself bash and cannot be sourced by
    # anything else. Running them with `sh` works only where /bin/sh happens
    # to BE bash; on Debian and Ubuntu it is dash, and there every one of them
    # died on "Bad substitution" at the line that locates the repo, before
    # running a single assertion.
    case $t in
        *.sh) interp=bash ;;
        *) interp=php ;;
    esac

    # Output is captured rather than streamed so a passing test contributes one
    # line instead of its own chatter; a failing one gets its output replayed in
    # full at the end, which is when it is actually wanted.
    "$interp" "$t" >"$results/$name.out" 2>&1
    status=$?
    echo "$status" >"$results/$name.rc"

    if [ "$status" -eq 0 ]; then
        printf 'ok    %s\n' "$name"
    else
        printf 'FAIL  %s (exit %d)\n' "$name" "$status"
    fi
    exit 0
fi

testdir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
self="$testdir/run-all.sh"

jobs=${FOG_TEST_JOBS:-$(nproc 2>/dev/null || getconf _NPROCESSORS_ONLN 2>/dev/null || echo 1)}

results=$(mktemp -d) || exit 1
trap 'rm -rf "$results"' EXIT
trap 'exit 1' INT TERM

# Paths split on newlines only, so a checkout under a directory with a space
# in its name still works.
IFS='
'

# Every test, in file order -- the PHP tests, then the shell tests, as the
# serial runner always ran them -- split into the database chain and the pool.
# With no database tests, `grep -vxF ""` matches only empty lines, so the pool
# keeps every test.
all=$(ls "$testdir"/*.test.php 2>/dev/null; ls "$testdir"/*.test.sh 2>/dev/null)
# The paths are expanded unquoted from here on, so no glob may re-expand them:
# a checkout under a directory named like x[ab] would match a sibling.
set -f
# </dev/null: with no tests at all, grep would otherwise read the terminal.
db=$(grep -lE 'FOG_TEST_DSN|REHEARSAL_CI_DB' $all </dev/null 2>/dev/null)
pool=$(printf '%s\n' "$all" | grep -vxF "$db")

# Serial is the pool at one job, with no separate chain.
if [ "$jobs" -le 1 ]; then
    jobs=1
    db=''
    pool=$all
fi

# The chain is one item in the pool, first so it starts at once, and not a
# background job: a non-interactive shell starts a background job with SIGINT
# ignored, so Ctrl-C would leave it running against the shared database.
# NUL-separated, because xargs otherwise splits on blanks and reads quotes.
if [ -n "$db" ]; then
    printf '%s\n' "$db" >"$results/db.list"
    pool=$(printf '@db\n%s' "$pool")
fi
if [ -n "$pool" ]; then
    printf '%s\n' "$pool" | tr '\n' '\000' | xargs -0 -n 1 -P "$jobs" sh "$self" --one "$results"
fi

# Tally in file order. A test with no recorded status never finished -- a
# worker that died, or a runner that was interrupted -- and counts as a failure
# rather than vanishing from the totals.
pass=0
fail=0
failed=''
for t in $all; do
    name=$(basename "$t")
    status=$(cat "$results/$name.rc" 2>/dev/null)
    if [ "$status" = 0 ]; then
        pass=$((pass + 1))
        continue
    fi
    fail=$((fail + 1))
    failed="$failed $name"
    printf '\nFAIL  %s (exit %s)\n' "$name" "${status:-none}"
    sed 's/^/      /' "$results/$name.out" 2>/dev/null
done

printf '\n%d passed, %d failed\n' "$pass" "$fail"

if [ $fail -gt 0 ]; then
    printf 'failed:%s\n' "$failed" >&2
    exit 1
fi

exit 0
