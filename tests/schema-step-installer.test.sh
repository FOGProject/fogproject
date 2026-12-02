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

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
