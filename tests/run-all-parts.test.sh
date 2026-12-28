#!/bin/bash
#
# The parts of tests/run-all.sh (FOG_TEST_PART): every test is in exactly one.
#
#   tests/run-all-parts.test.sh
#
# CI runs the suite in parts on several machines. A test that is in no part
# never runs, and nothing else would say so. This pins, for the real tests and
# for a scratch directory:
#   - the parts together are the whole list, with no test twice;
#   - a new test, one that tests/timings.txt does not name, is in a part;
#   - a part that fails makes the run fail, and a wrong part is refused;
#   - a run with no test fails, in parts and in one piece;
#   - the serial chains have about the same length.
#
# Exit status 0 = pass, 1 = fail.

here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT
unset FOG_TEST_PART FOG_TEST_LIST FOG_TEST_DSN

pass=0
fail=0
is() {
    if [[ $1 == "$2" ]]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf '  FAIL  %s: expected "%s", got "%s"\n' "$3" "$2" "$1"
    fi
}

# --- the real tests: no database, and with one (the times differ) -------------
whole=$(ls "$here"/*.test.php "$here"/*.test.sh | LC_ALL=C sort)
for dsn in '' 'mysql:host=none'; do
    for parts in 1 2 3 4 7; do
        all=$(for ((p = 1; p <= parts; p++)); do
            FOG_TEST_DSN=$dsn FOG_TEST_LIST=1 FOG_TEST_PART=$p/$parts sh "$here/run-all.sh"
        done | LC_ALL=C sort)
        [[ $all == "$whole" ]] && same=yes || same=no
        is "$same" yes "$parts parts are every test once (dsn '$dsn')"
    done
done

# --- a scratch directory ------------------------------------------------------
cp "$here/run-all.sh" "$work/run-all.sh"
for n in a b c d e f; do echo 'exit 0' > "$work/$n.test.sh"; done
for n in s1 s2 s3; do printf '# FOG_TEST_SERIAL: a reason\nexit 0\n' > "$work/$n.test.sh"; done
printf '# a comment\n90 1 a.test.sh\n30 1 s1.test.sh\n20 1 s2.test.sh\n10 1 s3.test.sh\n5 1 gone.test.sh\n' > "$work/timings.txt"
part() { FOG_TEST_LIST=1 FOG_TEST_PART=$1 sh "$work/run-all.sh" "${@:2}" | sed 's,.*/,,; s/\.test\.sh//' | tr '\n' ' '; }
is "$(part 1/2)" "s1 a " "the longest serial test, then the longest other test"
is "$(part 2/2)" "s2 s3 b c d e f " "the other two serial tests, then the short tests"
is "$(part 1/1)" "s1 s2 s3 a b c d e f " "one part: the serial tests, then the longest first"
is "$(part 2/2 "$work/b.test.sh" "$work/c.test.sh")" "c " "the tests of the command line are split too"
rm "$work/timings.txt"
is "$(part 1/2)$(part 2/2 | wc -w)" "s1 s3 b d f 4" "no timings: by the number of tests"

for wrong in 0/2 3/2 2 a/2 1/ /2 1/2/3 1/0; do
    out=$(FOG_TEST_PART=$wrong sh "$work/run-all.sh" 2>&1)
    is "$? ${out%%:*}" "1 run-all" "the part '$wrong' is refused"
done
out=$(FOG_TEST_PART=2/2 sh "$work/run-all.sh" "$work/a.test.sh" 2>&1)
is "$?" 1 "a part with no test is an error"
# The list comes from awk. When awk fails, the list is empty.
mkdir "$work/bin"
printf '#!/bin/sh\nexit 1\n' > "$work/bin/awk"
chmod +x "$work/bin/awk"
out=$(PATH="$work/bin:$PATH" sh "$work/run-all.sh" 2>&1)
is "$? $out" "1 run-all: part 1/1 has no tests" "a run in one piece with no test is an error"

echo 'echo broken; exit 3' > "$work/f.test.sh"
codes=
for p in 1 2; do
    out=$(FOG_TEST_PART=$p/2 sh "$work/run-all.sh" 2>&1)
    codes+="$? "
    [[ $out == *"FAIL  f.test.sh (exit 3)"* ]] && codes+="f "
done
is "$codes" "1 f 0 " "the part that has the failed test fails"

echo "$pass passed, $fail failed"
[[ $fail -eq 0 ]]
