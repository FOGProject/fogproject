#!/bin/bash
#
# GH-2529: bin/revertupdate.sh reads the schema of the installer's pre-upgrade
# dump, which is mysqldump's output now and no longer mysqldump-php's.
#
#   tests/revertupdate-reads-mysqldump.test.sh
#
# schemaOfDump() used to match only INSERT INTO `schemaVersion` VALUES (1,'N').
# mysqldump writes the number unquoted, and MariaDB 11's writes the row on the
# line after VALUES. A reader that knew only the old shape reported every new
# dump as "no schemaVersion row -- not restorable". This runs the REAL function
# out of revertupdate.sh on all three shapes, and on a file with no row.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
SRC="bin/revertupdate.sh"
[[ -r $SRC ]] || { echo "cannot read $SRC -- run this from the repository"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT

awk '/^schemaOfDump\(\) \{/ { i = 1 } i { print } i && /^}/ { exit }' "$SRC" > "$tmp/fn.sh"
[[ -s $tmp/fn.sh ]] || { echo "schemaOfDump() is not in $SRC"; exit 1; }
# schemaOfDump() filters named step IDs through these two installer helpers.
awk '/^(isSchemaNamedId|schemaNamedIdFilter)\(\) \{/ { i = 1 } i { print } i && /^}/ { i = 0 }' \
    lib/common/functions.sh >> "$tmp/fn.sh"
grep -q '^schemaNamedIdFilter() {' "$tmp/fn.sh" || { echo "schemaNamedIdFilter() is not in lib/common/functions.sh"; exit 1; }

# bin/revertfog.sh reads the same row for its informational count.
awk '/^_dumpSchemaCount\(\) \{/ { i = 1 } i { print } i && /^}/ { exit }' bin/revertfog.sh > "$tmp/count.sh"
[[ -s $tmp/count.sh ]] || { echo "_dumpSchemaCount() is not in bin/revertfog.sh"; exit 1; }

check() { # <label> <expected> <file content>
    printf '%b' "$3" > "$tmp/dump.sql"
    got=$(bash -c ". '$tmp/fn.sh'; schemaOfDump '$tmp/dump.sql'")
    [[ $got == "$2" ]] && ok "$1" || bad "$1 -- expected '$2', got '$got'"
    got=$(bash -c ". '$tmp/count.sh'; _dumpSchemaCount '$tmp/dump.sql'")
    [[ $got == "$2" ]] && ok "$1 (revertfog.sh)" || bad "$1 (revertfog.sh) -- expected '$2', got '$got'"
}

check "mysqldump-php: the number is quoted" 287 "INSERT INTO \`schemaVersion\` VALUES (1,'287');\n"
check "mysqldump: the number is not quoted" 398 "INSERT INTO \`schemaVersion\` VALUES (1,398);\n"
check "MariaDB 11 mariadb-dump: the row is on the next line" 537 "INSERT INTO \`schemaVersion\` VALUES\n(1,537);\n"
check "a dump with no schemaVersion row reads as nothing" "" "INSERT INTO \`hosts\` VALUES (1,5);\n"

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
