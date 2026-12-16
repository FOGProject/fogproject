#!/bin/bash
#
# Guards the fogstorage stale-grant table list against naming a table that does
# not exist, and the GRANT heredoc against naming any table.
#
#   tests/fogstorage-grants-exist.test.sh
#
# grantFogStorageAccess() writes a .sql file of GRANTs and feeds it to mysql in
# ONE batch. Until #2988 it granted write rights on 14 tables. MySQL refuses a
# grant on a missing table (ERROR 1146 ... Table 'fog.x' doesn't exist) and the
# client stops at that statement, so a single stale name aborts the whole
# batch: the grants after it never apply, errorStat sees a non-zero status, and
# the install stops with "Granting access to fogstorage database user ...
# Failed!". That shipped once: ADR 0022 dropped `imagingLog` and the grant list
# still named it, so every FRESH install of working-1.6 failed.
#
# The heredoc now grants SELECT on the whole database and names no table. The
# list that names tables is fogstorageStaleGrantTables: the installer turns it
# into REVOKE statements (and the external-database branch prints them). A
# REVOKE on a table that does not exist fails the same way, so every name in it
# must be created by the schema and must not be dropped by it.
#
# Pure source analysis: no database, no install, no root.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
SCHEMA="$REPO/packages/web/commons/schema.php"

[[ -f $FUNCS ]]  || { echo "ERROR: $FUNCS not found" >&2; exit 1; }
[[ -f $SCHEMA ]] || { echo "ERROR: $SCHEMA not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

echo "fogstorage grants:"

# The per-table grants in the heredoc: none. `${DB_name}.*` is the
# database-wide SELECT and names no table, so it is excluded.
granted="$(grep -oE "GRANT [A-Z,()A-Za-z0-9_]+ ON \\\$\{DB_name\}\.[A-Za-z_][A-Za-z0-9_]*" "$FUNCS" \
    | sed -E 's/.*\}\.//' | sort -u)"
is "$granted" "" "the GRANT heredoc names no table"

# The stale list, one name a line.
stale="$(grep -A1 '^fogstorageStaleGrantTables()' "$FUNCS" | grep -oE 'echo "[^"]*"' | sed -E 's/echo "(.*)"/\1/' | tr ' ' '\n' | grep -vE '^$' | sort -u)"
count=$(printf '%s\n' "$stale" | grep -cvE '^$')

# A floor, so a change that stops the extraction matching cannot turn this into
# a test that passes by finding nothing.
[[ $count -ge 19 ]] && ok "found $count stale-grant tables to check" \
    || bad "only found $count stale-grant tables; extraction is probably broken"

# Tables the schema creates. Both `CREATE TABLE  \`x\`` (with the stray double
# space this file has) and `CREATE TABLE IF NOT EXISTS \`x\`` occur, alongside
# Schema::createTable().
created="$( { grep -oE 'CREATE TABLE +(IF +NOT +EXISTS +)?`[A-Za-z0-9_]+`' "$SCHEMA" \
                 | sed -E 's/.*`(.*)`/\1/'
             grep -oE "Schema::createTable\('[A-Za-z0-9_]+'" "$SCHEMA" | sed -E "s/.*'(.*)'/\1/"
           } | sort -u)"
dropped="$(grep -oE "Schema::dropTable\('[A-Za-z0-9_]+'" "$SCHEMA" | sed -E "s/.*'(.*)'/\1/" | sort -u)"

[[ -n $created ]] || { bad "no CREATE TABLE names found in schema.php"; }

missing=""
retired=""
while read -r t; do
    [[ -z $t ]] && continue
    printf '%s\n' "$dropped" | grep -qxF "$t" && { retired="$retired $t"; continue; }
    printf '%s\n' "$created" | grep -qxF "$t" || missing="$missing $t"
done <<< "$stale"

is "$retired" "" "no stale-grant table is one the schema DROPS"
is "$missing" "" "every stale-grant table is created by the schema"

# And the specific regression, by name, so a failure says what happened rather
# than only that a set was non-empty.
printf '%s\n' "$stale" | grep -qxF imagingLog \
    && bad "imagingLog is in the stale list -- ADR 0022 dropped that table" \
    || ok "imagingLog is not in the stale list (ADR 0022 dropped it)"
printf '%s\n' "$dropped" | grep -qxF imagingLog \
    && ok "...and the schema does still drop it, so this test is testing something" \
    || bad "schema.php no longer drops imagingLog -- re-check this test's premise"

# Every table fogstorage was ever granted write rights on is in the list.
for t in imageRestore imageArchive imageArchiveStats imageManifestFiles images \
    hosts inventory multicastSessions multicastSessionsAssoc nfsGroupMembers tasks \
    taskStates taskLog snapinTasks snapinJobs imageVerifications fileHashes \
    syncStates softwareCacheNodes; do
    printf '%s\n' "$stale" | grep -qxF "$t" \
        && ok "$t is in the stale list" \
        || bad "$t is not in the stale list; an install that granted it keeps the right"
done

printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
