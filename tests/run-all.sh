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
# PARALLEL, WITH A SERIAL CHAIN FOR THE TESTS THAT MUST NOT OVERLAP
#
# Each test is its own php or bash process, and most of a short test's time is
# that process starting up. Run one at a time, 822 of them took 584 s on a
# GitHub runner -- the whole critical path of a pull request, paid twice with
# the merge queue. Run $(nproc) at a time they finish in about a third of that
# (measured locally: 374 s serial, 136 s four-way, the same pass/fail set).
#
# A test that names FOG_TEST_DSN runs in the pool like any other. Since #2532
# each one creates its own database (or table), named per run with getmypid(),
# so two of them never share one. tests/db-tests-use-a-per-run-database.test.php
# enforces that rule.
#
# Two kinds of test run one after another in a single chain instead, alongside
# the pool and never two at once:
#   - a test that contains FOG_TEST_SERIAL. It forces a race between
#     connections or holds a server-wide lock, and CPU load from tests
#     running beside it makes the timing flaky.
#   - a test that names REHEARSAL_CI_DB. The rehearsals share one reh_ci
#     database.
#
# Results print as each test finishes, so their order varies from run to run.
# The failure output and the totals come at the end.
#
# FOG_TEST_JOBS=1 runs everything serially, for when a failure looks like two
# tests interfering with each other.
#
# FOG_TEST_PART=2/4 runs the second of four parts, for a CI that splits the
# suite over several machines. Every test is in exactly one part, whatever the
# number of parts is. tests/timings.txt only decides WHICH part: the parts get
# about the same work, and each serial chain about the same length. A test that
# the file does not name counts as short, so a new test needs no edit there,
# and an old number costs balance, never coverage.
# tests/run-all-parts.test.sh pins that. FOG_TEST_LIST=1 prints the tests of
# the run, one path on each line, and runs nothing.
#
# Usage: sh tests/run-all.sh [test ...]
# With no argument it runs every test in this directory. With arguments it runs
# exactly those paths. A relative path is relative to the current directory.
# The tests that take longest start first, so that no long one runs alone at
# the end.
# Exit status 0 = every test passed or skipped, 1 = at least one failed.

# The clock in milliseconds. A date without %N (BusyBox) counts whole seconds.
# Not %3N: the date of Ubuntu 26.04 drops its leading zeros first, so a time
# comes out wrong or below zero.
millis() {
    now=$(date +%s%N)
    case $now in
        *[!0-9]*) echo "$(date +%s)000" ;;
        *) echo "${now%??????}" ;;
    esac
}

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
    began=$(millis)
    "$interp" "$t" >"$results/$name.out" 2>&1
    status=$?
    echo "$(($(millis) - began)) $name" >"$results/$name.ms"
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

# Every test -- the PHP tests, then the shell tests -- split into the serial
# chain and the pool. With no serial tests, `grep -vxF ""` matches only empty
# lines, so the pool keeps every test. Arguments replace the list.
if [ $# -gt 0 ]; then
    all=$(printf '%s\n' "$@")
else
    all=$(ls "$testdir"/*.test.php 2>/dev/null; ls "$testdir"/*.test.sh 2>/dev/null)
fi
# The paths are expanded unquoted from here on, so no glob may re-expand them:
# a checkout under a directory named like x[ab] would match a sibling.
set -f

# The order and the part. Longest first, by tests/timings.txt. A part takes
# each serial test where the chain is the shortest, then each other test where
# the total is the smallest. Every run of the same tree gives the same parts.
part=${FOG_TEST_PART:-1/1}
case $part in
    *[!0-9/]* | */*/* | /* | */ | 0*/* | */0*) part='' ;;
    */*) [ "${part%/*}" -le "${part#*/}" ] || part='' ;;
    *) part='' ;;
esac
if [ -z "$part" ]; then
    echo "run-all: FOG_TEST_PART is not <part>/<parts>: $FOG_TEST_PART" >&2
    exit 1
fi
# A database test mostly skips without a database, so each has two times.
[ -n "${FOG_TEST_DSN:-}" ] && column=2 || column=1
timings="$testdir/timings.txt"
[ -r "$timings" ] || timings=/dev/null
# </dev/null: with no tests at all, grep would otherwise read the terminal.
db=$(grep -lE 'FOG_TEST_SERIAL|REHEARSAL_CI_DB' $all </dev/null 2>/dev/null)
printf '%s\n' "$db" >"$results/serial"
printf '%s\n' "$all" >"$results/all"
all=$(awk -v column="$column" '
    FILENAME == ARGV[1] { if ($0 !~ /^#/ && NF == 3) time[$3] = $column; next }
    FILENAME == ARGV[2] { if ($0 != "") serial[$0] = 1; next }
    $0 != "" { n = split($0, dir, "/"); t = (dir[n] in time) ? time[dir[n]] : column / 4
        print (($0 in serial) ? 0 : 1) "\t" t "\t" $0 }
' "$timings" "$results/serial" "$results/all" | LC_ALL=C sort -t "$(printf '\t')" -k1,1n -k2,2nr -k3 |
    awk -F '\t' -v part="${part%/*}" -v parts="${part#*/}" '
    {
        best = 1
        for (p = 2; p <= parts; p++) if (load[p] < load[best]) best = p
        load[best] += $2
        if (best == part) print $3
    }')
if [ "${FOG_TEST_LIST:-}" = 1 ]; then
    [ -z "$all" ] || printf '%s\n' "$all"
    exit 0
fi
# No test at all is a wrong split or a broken list, not a pass.
if [ -z "$all" ]; then
    echo "run-all: part $part has no tests" >&2
    exit 1
fi
db=$(grep -lE 'FOG_TEST_SERIAL|REHEARSAL_CI_DB' $all </dev/null 2>/dev/null)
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

# Tally in the order of the run. A test with no recorded status never finished -- a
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

# Where the time went: the 30 slowest, and every other test of two seconds or
# more, for tests/timings.txt. A test that waits on its neighbors reads high
# here, so compare runs with the same number of jobs.
printf '\nslowest tests, in seconds (%s jobs):\n' "$jobs"
find "$results" -name '*.ms' -exec cat {} + | sort -rn |
    awk '{sum += $1} NR <= 30 || $1 >= 2000 {printf "  %.1f %s\n", $1 / 1000, $2}
        END {printf "  %.0f seconds in %d tests\n", sum / 1000, NR}'

printf '\n%d passed, %d failed\n' "$pass" "$fail"

if [ $fail -gt 0 ]; then
    printf 'failed:%s\n' "$failed" >&2
    exit 1
fi

exit 0
