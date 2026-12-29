#!/bin/bash
#
# Guards the installer's reading of the schema page's step check line.
#
#   tests/schema-step-installer.test.sh
#
# The schema page answers a deploy with a machine-readable line when a step
# in the database differs from this code (Schema::stepCheckLine()):
#
#   FOG_SCHEMA_STEPS changed=494,490 ahead=496 count=495
#
# The installer must not depend on the page's language, so it formats its own
# English from that line. printSchemaStepWarnings() does it. These break
# quietly:
#
#   * A list can be empty ("ahead=" followed by a space). The empty list must
#     print nothing, not a warning for step "".
#   * Several changed steps must each get a line.
#   * The text is data from a server: only digits may reach the output.
#   * The installer runs under `set -u`. An empty list must not trip it.
#
# No install, no network, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="${FOG_TEST_FUNCS:-$REPO/lib/common/functions.sh}"

[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
declare -F printSchemaStepWarnings >/dev/null || {
    bad "printSchemaStepWarnings() is not defined"
    printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
    exit 1
}

CH1=" * WARNING: schema step 494 in this database was applied from different code than step 494 here. A data, index or type change in it may be missing."
CH2=" * WARNING: schema step 490 in this database was applied from different code than step 490 here. A data, index or type change in it may be missing."
AH1=" * WARNING: schema step 496 is recorded in this database, but this code has only 495 steps. The database ran newer or unmerged code."
DOC=" * See https://docs.fogproject.org/kb/troubleshooting/schema-step-applied-from-different-code"

set -u

out=$(printSchemaStepWarnings "FOG_SCHEMA_STEPS changed=494 ahead= count=495")
is "$out" "$CH1"$'\n'"$DOC" "changed only"

out=$(printSchemaStepWarnings "FOG_SCHEMA_STEPS changed= ahead=496 count=495")
is "$out" "$AH1"$'\n'"$DOC" "ahead only"

out=$(printSchemaStepWarnings "FOG_SCHEMA_STEPS changed=494 ahead=496 count=495")
is "$out" "$CH1"$'\n'"$AH1"$'\n'"$DOC" "changed and ahead"

out=$(printSchemaStepWarnings "FOG_SCHEMA_STEPS changed=494,490 ahead= count=495")
is "$out" "$CH1"$'\n'"$CH2"$'\n'"$DOC" "several changed steps, in the order given"

out=$(printSchemaStepWarnings "")
is "$out" "" "an empty line prints nothing"

out=$(printSchemaStepWarnings "FOG_SCHEMA_STEPS changed= ahead= count=495")
is "$out" "" "both lists empty print nothing"

out=$(printSchemaStepWarnings "FOG_SCHEMA_STEPS changed=49x,\$(id) ahead= count=495")
is "$out" "" "a field that is not a number is never printed"

# --- Named steps (#2894) ---------------------------------------------------
# The schema page returns "FOG_SCHEMA_NAMED pending=a,b unknown=c" and the
# installer reads schema-named.php for the IDs its release carries.
for f in printSchemaNamedCheck schemaNamedIdsFromText schemaNamedIds schemaNamedAppliedInDB schemaNamedStepsDone schemaIndexedStepsDone verifySchemaDeploy; do
    declare -F "$f" >/dev/null || bad "$f() is not defined"
done

out=$(printSchemaNamedCheck "FOG_SCHEMA_NAMED pending= unknown=")
rc=$?
is "$out" "" "named: both lists empty print nothing"
is "$rc" "0" "named: both lists empty return 0"

out=$(printSchemaNamedCheck "")
is "$out" "" "named: an empty line prints nothing"

out=$(printSchemaNamedCheck "FOG_SCHEMA_NAMED pending=gh1-a,gh2-b unknown=")
rc=$?
is "$out" " * WARNING: schema step gh1-a was not applied."$'\n'" * WARNING: schema step gh2-b was not applied." "named: each pending ID gets a line"
is "$rc" "0" "named: pending alone does not fail"

out=$(printSchemaNamedCheck "FOG_SCHEMA_NAMED pending= unknown=gh9-newer")
rc=$?
is "$out" " * ERROR: schema step gh9-newer is recorded in this database, but this release does not carry it. The database ran newer code, so the schema update ran nothing." "named: an unknown ID is an error line"
is "$rc" "1" "named: an unknown ID returns 1"

out=$(printSchemaNamedCheck "FOG_SCHEMA_NAMED pending=\$(id),Bad_ID unknown=A\$(id)")
rc=$?
is "$out" "" "named: an ID that does not fit the pattern is never printed"
is "$rc" "1" "named: but a non-empty unknown field still fails"

# schemaNamedIdsFromText: only an `'id' => '...'` line that fits the pattern.
long=$(printf 'a%.0s' {1..65})
ok64=$(printf 'b%.0s' {1..64})
text=$(cat <<EOF
<?php
/*
 *       'id' => 'gh9-comment',
 */
return ['steps' => [
    [
        'id' => 'gh1-first',
        'requires' => ['gh0-none'],
    ],
    [
        'id' => 'Bad_ID',
    ],
    [
        'id' => '$long',
    ],
    [
        'id' => '$ok64',
    ],
    ['id' => 'gh2-second',],
    [
        'id' => 'gh3-third'
    ],
]];
EOF
)
out=$(schemaNamedIdsFromText <<<"$text")
is "$out" "gh1-first"$'\n'"$ok64"$'\n'"gh3-third" "named ids: file order; comment, bad, over-long and inline entries skipped"

# schemaNamedIds reads the release's own file; a missing file is no IDs.
webdirdest=$(mktemp -d) || exit 1
trap 'rm -rf "$webdirdest"' EXIT
mkdir -p "$webdirdest/commons"
is "$(schemaNamedIds)" "" "named ids: no file, no IDs"
printf "<?php\nreturn ['steps' => [\n    [\n        'id' => 'gh1-a',\n    ],\n    [\n        'id' => 'gh2-b',\n    ],\n]];\n" > "$webdirdest/commons/schema-named.php"
is "$(schemaNamedIds)" "gh1-a"$'\n'"gh2-b" "named ids: read from schema-named.php"
# The steps directory, one file per step (#3193), after the frozen file.
mkdir -p "$webdirdest/commons/schema-named"
printf "<?php\nreturn [\n    'id' => 'gh3-c',\n];\n" > "$webdirdest/commons/schema-named/gh3-c.php"
printf "not a step\n" > "$webdirdest/commons/schema-named/README.md"
is "$(schemaNamedIds)" "gh1-a"$'\n'"gh2-b"$'\n'"gh3-c" "named ids: the frozen file, then the steps directory"
rm -rf "$webdirdest/commons/schema-named"

# The probe and the checks, with a stub sql client.
sqloptionsuser="--user=x"
DB_name="fog"
DB_password="p"
DB_external="no"
sqlclient="fakeclient"
FAKE_APPLIED=""
FAKE_FAIL=0
fakeclient() {
    [[ $FAKE_FAIL -eq 1 ]] && return 1
    [[ -n $FAKE_APPLIED ]] && printf '%s\n' "$FAKE_APPLIED"
    return 0
}
FAKE_APPLIED=$'gh1-a\ngh2-b'
schemaNamedStepsDone && ok "named done: every ID recorded" || bad "named done: every ID recorded"
FAKE_APPLIED=$'gh1-a\ngh9-newer'
schemaNamedStepsDone && bad "named done: one ID missing is not done" || ok "named done: one ID missing is not done"
FAKE_APPLIED="gh1-a"
schemaNamedStepsDone && bad "named done: a prefix of an ID does not count" || ok "named done: gh2-b missing is not done"
FAKE_APPLIED="gh1-a-b"
schemaNamedStepsDone && bad "named done: a longer ID does not count" || ok "named done: a longer ID does not count"
FAKE_APPLIED=""
schemaNamedStepsDone && bad "named done: an empty ledger is not done" || ok "named done: an empty ledger is not done"
FAKE_FAIL=1
schemaNamedStepsDone && bad "named done: an unreadable ledger is not done" || ok "named done: an unreadable ledger is not done"
FAKE_FAIL=0
DB_external="yes"
schemaNamedStepsDone && bad "named done: an external database is not done" || ok "named done: an external database reads as unknown, so not done"
DB_external="no"
rm -f "$webdirdest/commons/schema-named.php"
FAKE_FAIL=1
schemaNamedStepsDone && ok "named done: a release with no named step needs no ledger" || bad "named done: a release with no named step needs no ledger"
FAKE_FAIL=0

# schemaIndexedStepsDone and verifySchemaDeploy add the ledger to the number.
schemaStepCount() { echo 529; }
schemaVersionInDB() { echo 570; }
dots() { :; }
exitFail=1
printf "<?php\nreturn ['steps' => [\n    [\n        'id' => 'gh1-a',\n    ],\n]];\n" > "$webdirdest/commons/schema-named.php"
FAKE_APPLIED="gh1-a"
schemaIndexedStepsDone && ok "indexed done: number reached and every ID recorded" || bad "indexed done: number reached and every ID recorded"
out=$(verifySchemaDeploy)
is "$out" "Done" "verify: number reached and every ID recorded"
FAKE_APPLIED=""
schemaIndexedStepsDone && bad "indexed done: a pending named step is work" || ok "indexed done: a pending named step is work"
out=$(verifySchemaDeploy)
case $out in
    *"Failed!"*"named schema steps"*) ok "verify: a pending named step fails the deploy" ;;
    *) bad "verify: a pending named step fails the deploy (got '$out')" ;;
esac
schemaVersionInDB() { echo 100; }
FAKE_APPLIED="gh1-a"
out=$(verifySchemaDeploy)
case $out in
    *"Failed!"*"requires 529"*) ok "verify: a number below the count still fails" ;;
    *) bad "verify: a number below the count still fails (got '$out')" ;;
esac

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
