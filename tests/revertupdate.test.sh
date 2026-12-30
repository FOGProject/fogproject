#!/bin/bash
#
# Guards bin/revertupdate.sh (GH-1659).
#
#   tests/revertupdate.test.sh
#
# The script has two halves that must stay separate and one proof that must
# stand between them and the database: a dump is restored only when its
# schemaVersion row equals the FOG_SCHEMA of the code that is checked out.
# Old code at a newer schema, or new code at an older one, is the state the
# script exists to get an administrator OUT of, so the cases below pin that it
# will not create it -- and that a refusal invokes nothing destructive at all.
#
# Fake install under a temporary directory: a real git repository standing in
# for FOG_git_path with two commits carrying different FOG_SCHEMA values, two
# dumps carrying the matching schemaVersion rows, and stub mysql / mysqldump /
# systemctl on PATH that log their arguments. The mysql stub answers the one
# read the script makes (the live schemaVersion) from $FAKE_LIVE_SCHEMA.
#
#   A  no action           -> reports, names which dump fits which commit,
#                             runs nothing destructive
#   B  --restore-db, dump behind the checkout  -> REFUSED, nothing invoked
#   C  --checkout          -> HEAD moves to the recorded commit, nothing else
#   D  --restore-db, dump ahead of the checkout -> REFUSED, nothing invoked
#   E  --restore-db, dump matching the checkout -> safety dump, stop, drop,
#                             restore, in that order
#   F  --checkout at the recorded commit -> nothing to do, exit 0
#   G  --checkout to a commit git cannot read -> says git could not read it,
#                             not "not a 1.6 commit" (GH-2563)
#   H  HEAD git cannot read -> --checkout and --restore-db refuse, nothing moved
#   I  --restore-db, the checked-out commit cannot be read -> says so, nothing
#                             invoked
#   J  --checkout to a commit with no 1.6 System.php -> points at revertfog.sh
#   L  a linked dump folder in a path with a space -> listed; a dump folder that
#                             cannot be read -> says that, not "none" (#3825)
#
# Root: the script refuses to run as anyone else, so this uses `unshare -r`.
# If unprivileged user namespaces are unavailable the test SKIPS.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
SCRIPT="$REPO/bin/revertupdate.sh"

[[ -f $SCRIPT ]] || { echo "ERROR: $SCRIPT not found" >&2; exit 1; }

if ! unshare -r true >/dev/null 2>&1; then
    echo "  SKIP  unprivileged user namespaces unavailable; cannot run revertupdate.sh as root"
    exit 0
fi
command -v git >/dev/null 2>&1 || { echo "  SKIP  git not installed"; exit 0; }

PASS=0; FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
check() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ "$1" == *"$2"* ]] && ok "$3" || bad "$3 (missing: $2)"; }
hasnt() { [[ "$1" != *"$2"* ]] && ok "$3" || bad "$3 (unexpectedly present: $2)"; }

WORK=$(mktemp -d) || exit 1
trap 'rm -rf "$WORK"' EXIT
STUB="$WORK/stub"
LOG="$WORK/calls.log"
PROG="$WORK/fog"
GITREPO="$WORK/checkout"
BACKUPS="$WORK/backups"
DUMPS="$BACKUPS/fogDBbackups"
mkdir -p "$STUB" "$PROG" "$DUMPS" "$GITREPO/packages/web/src/Base"
# The script runs from a copy whose lock is a stub: the lock belongs to the whole
# machine, and it has its own test, installer-lock.test.sh.
TREE="$WORK/tree"
mkdir "$TREE"
cp -r "$REPO/bin" "$REPO/lib" "$TREE/"
ln -s "$REPO/packages" "$TREE/packages"
echo 'takeInstallLock() { :; }' > "$TREE/lib/common/installlock.sh"

# The mysql stub answers the schema read and logs everything else. It must
# SUCCEED on the destructive calls, so that anything past a guard runs to
# completion rather than being saved by a failing stub.
cat > "$STUB/mysql" <<'EOF'
#!/bin/bash
echo "mysql $*" >> "$STUBLOG"
case "$*" in
    *"SELECT vValue"*) echo "$FAKE_LIVE_SCHEMA" ;;
    *"SELECT snsID"*)  [[ -n $FAKE_LIVE_IDS ]] && printf '%s\n' "$FAKE_LIVE_IDS" ;;
    *"SHOW TABLES"*)   printf 'hosts\nimages\n' ;;
esac
exit 0
EOF
for c in mysqldump systemctl; do
    cat > "$STUB/$c" <<EOF
#!/bin/bash
echo "$c \$*" >> "\$STUBLOG"
exit 0
EOF
done
# #2526: the installer prefers the mariadb names when they are on the PATH, so
# the stubs answer to those too, and still log the old name.
ln -s mysql "$STUB/mariadb"
ln -s mysqldump "$STUB/mariadb-dump"
chmod +x "$STUB"/*

# A checkout with two commits: OLD expects schema 410, NEW expects 415.
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@x GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@x
git -C "$GITREPO" init -q -b working-1.6
printf '<?php\n        define('"'"'FOG_SCHEMA'"'"', 410);\n' > "$GITREPO/packages/web/src/Base/System.php"
git -C "$GITREPO" add -A && git -C "$GITREPO" commit -q -m old
OLD=$(git -C "$GITREPO" rev-parse HEAD)
printf '<?php\n        define('"'"'FOG_SCHEMA'"'"', 415);\n' > "$GITREPO/packages/web/src/Base/System.php"
git -C "$GITREPO" commit -q -am new
NEW=$(git -C "$GITREPO" rev-parse HEAD)

cat > "$PROG/.fogsettings" <<EOF
## Start of FOG Settings
## Version: 1.6.0
FOG_install_type='N'
FOG_os_id='2'
FOG_os_name='Debian'
FOG_program_dir='$PROG'
FOG_git_path='$GITREPO'
FOG_last_good_commit='$OLD'
DB_name='fog'
DB_host='localhost'
DB_user='fogmaster'
DB_password='secret'
DB_external='no'
DB_backup_path='$BACKUPS/'
WEB_docroot='$WORK/www/'
WEB_root='/fog/'
WEB_server_engine='apache2'
SVC_user='fogproject'
## End of FOG Settings
EOF

mkdump() { # <file> <schema>
    cat > "$1" <<EOF
-- mysqldump-php shaped
CREATE TABLE \`schemaVersion\` (
  \`vID\` int(11) NOT NULL,
  \`vValue\` varchar(255) NOT NULL
);
INSERT INTO \`schemaVersion\` VALUES (1,'$2');
SET SQL_NOTES=@OLD_SQL_NOTES;
EOF
}
mkdump "$DUMPS/fog_sql_4600_20260901_120000.sql" 410
sleep 1
mkdump "$DUMPS/fog_sql_4650_20260902_120000.sql" 415

run() {
    : > "$LOG"
    out=$(cd "$TREE/bin" && unshare -r env \
        PATH="${GITSTUB:+$GITSTUB:}$STUB:$PATH" \
        STUBLOG="$LOG" \
        FAKE_LIVE_SCHEMA="${LIVE:-415}" \
        FAKE_LIVE_IDS="${LIVEIDS:-}" \
        GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0='*' \
        fogprogramdir="${PROGDIR:-$PROG}" \
        systemctl=yes \
        bash ./revertupdate.sh "$@" 2>&1)
    rc=$?
    calls=$(cat "$LOG")
}

echo "== A: no action reports, and changes nothing =="
run
check "$rc" "0" "exits 0"
has "$out" "last completed install: ${OLD:0:12}" "names the commit the last completed install ran from"
has "$out" "now at:                ${NEW:0:12}" "and where the checkout is now"
has "$out" "fog_sql_4600_20260901_120000.sql  schema 410  (matches the last completed install -- restorable after --checkout)" \
    "says the older dump fits the recorded commit, after a checkout"
has "$out" "fog_sql_4650_20260902_120000.sql  schema 415  (matches the checked-out code -- restorable now)" \
    "and that the newer dump fits the code checked out now"
has "$out" "Nothing was changed" "says nothing was changed"
hasnt "$calls" "mysqldump" "took no safety dump"
hasnt "$calls" "systemctl" "stopped nothing"
hasnt "$calls" "DROP TABLE" "dropped nothing"
check "$(git -C "$GITREPO" rev-parse HEAD)" "$NEW" "and moved the checkout nowhere"

echo "== B: a dump behind the checked-out code is refused before anything runs =="
run --restore-db "$DUMPS/fog_sql_4600_20260901_120000.sql" --yes
check "$rc" "1" "exits non-zero"
has "$out" "REFUSED" "says so"
has "$out" "schema 410, and the checked-out" "names the dump's schema"
has "$out" "expects schema 415" "and the code's"
has "$out" "run --checkout first" "and points at the checkout that would make it fit"
hasnt "$calls" "mysqldump" "no safety dump"
hasnt "$calls" "systemctl" "nothing stopped"
hasnt "$calls" "DROP TABLE" "nothing dropped"
[[ $calls == *"--execute=SELECT 1"* ]] && bad "connected to the database before the proof" \
    || ok "the proof runs before the database is even connected to"

echo "== C: --checkout moves HEAD to the recorded commit and nothing else =="
run --checkout --yes
check "$rc" "0" "exits 0"
check "$(git -C "$GITREPO" rev-parse HEAD)" "$OLD" "HEAD is the recorded commit"
check "$(git -C "$GITREPO" rev-parse --abbrev-ref HEAD)" "HEAD" "detached, not a moved branch"
check "$(git -C "$GITREPO" rev-parse working-1.6)" "$NEW" "the branch ref is where it was"
hasnt "$calls" "mysqldump" "no safety dump"
hasnt "$calls" "DROP TABLE" "nothing dropped"
has "$out" "installfog.sh" "and says the installer run is what puts the code in service"

echo "== D: a dump AHEAD of the checked-out code is refused too =="
run --restore-db "$DUMPS/fog_sql_4650_20260902_120000.sql" --yes
check "$rc" "1" "exits non-zero"
has "$out" "REFUSED" "says so"
hasnt "$out" "run --checkout first" "and does not suggest a checkout that would not help"
hasnt "$calls" "DROP TABLE" "nothing dropped"

echo "== E: the matching dump restores, in order, after a safety dump =="
run --restore-db "$DUMPS/fog_sql_4600_20260901_120000.sql" --yes
check "$rc" "0" "exits 0"
seq=$(printf '%s\n' "$calls" | grep -oE '^(mysqldump|systemctl|mysql .*(DROP TABLE|SHOW TABLES)|mysql .* fog$)' | sed 's/ .*DROP TABLE.*/ DROP/; s/ .*SHOW TABLES.*/ SHOW/; s/^mysql .*fog$/mysql RESTORE/' | tr '\n' ' ')
has "$seq" "mysqldump " "took the safety dump"
case "$seq" in
    "mysqldump systemctl "*"mysql SHOW mysql DROP mysql RESTORE ") ok "in the order dump, stop, list, drop, restore" ;;
    *) bad "order was: $seq" ;;
esac
has "$out" "Database restored to schema 410" "says what schema the database is on now"
ls "$DUMPS"/fog_sql_prerevert_*.sql >/dev/null 2>&1 && ok "the safety dump is named beside the others" \
    || bad "no fog_sql_prerevert_*.sql was written"

echo "== F: --checkout at the recorded commit has nothing to do =="
run --checkout --yes
check "$rc" "0" "exits 0"
has "$out" "already at" "and says so"
hasnt "$calls" "DROP TABLE" "nothing dropped"

# The cases below each need their own install: its own .fogsettings naming
# its own checkout and recorded commit, so the main checkout stays as C left it.
mkprog() { # <dir> <git path> <recorded commit>
    mkdir -p "$1"
    sed "s|^FOG_program_dir=.*|FOG_program_dir='$1'|; s|^FOG_git_path=.*|FOG_git_path='$2'|; s|^FOG_last_good_commit=.*|FOG_last_good_commit='$3'|" \
        "$PROG/.fogsettings" > "$1/.fogsettings"
}

echo "== G: --checkout to a commit git cannot read names the read, not 1.5 =="
# GH-2563: a refused git read (ownership, a locked owner account) emptied the
# schema and was reported as "not a 1.6 commit". A recorded commit missing
# from the checkout fails the same read.
mkprog "$WORK/fog-g" "$GITREPO" "$(printf 'f%.0s' {1..40})"
PROGDIR="$WORK/fog-g" run --checkout --yes
check "$rc" "1" "exits non-zero"
has "$out" "git could not read ffffffffffff" "says git could not read the commit"
has "$out" "locked or expired" "and names the likely cause"
hasnt "$out" "is not a 1.6 commit" "and does not call it a 1.5 commit"
check "$(git -C "$GITREPO" rev-parse HEAD)" "$OLD" "HEAD did not move"

echo "== H: HEAD that git cannot read refuses --checkout and --restore-db =="
# GH-2563: both steps decide from HEAD. A failed rev-parse HEAD must stop them,
# not leave an empty HEAD to be compared against. A branch with no commits
# fails that read the same way a refused read does.
cp -a "$GITREPO" "$WORK/checkout-h"
git -C "$WORK/checkout-h" symbolic-ref HEAD refs/heads/nope
mkprog "$WORK/fog-h" "$WORK/checkout-h" "$OLD"
PROGDIR="$WORK/fog-h" run --checkout --yes
check "$rc" "1" "--checkout exits non-zero"
has "$out" "Could not read the checked-out commit" "--checkout says HEAD could not be read"
check "$(git -C "$WORK/checkout-h" symbolic-ref HEAD)" "refs/heads/nope" "--checkout did not move HEAD"
hasnt "$calls" "DROP TABLE" "--checkout dropped nothing"
PROGDIR="$WORK/fog-h" run --restore-db "$DUMPS/fog_sql_4600_20260901_120000.sql" --yes
check "$rc" "1" "--restore-db exits non-zero"
has "$out" "Could not read the checked-out commit" "--restore-db says HEAD could not be read"
check "$(git -C "$WORK/checkout-h" symbolic-ref HEAD)" "refs/heads/nope" "--restore-db did not move HEAD"
hasnt "$calls" "mysqldump" "--restore-db took no safety dump"
hasnt "$calls" "DROP TABLE" "--restore-db dropped nothing"

echo "== I: --restore-db when git cannot read the checked-out commit's schema =="
# HEAD reads, but the commit read behind the schema is refused. A git on the
# PATH ahead of the real one refuses cat-file, as runuser refusing a locked
# owner account would refuse every read after the first.
realgit=$(command -v git)
mkdir -p "$WORK/gitstub"
cat > "$WORK/gitstub/git" <<EOF
#!/bin/bash
for a in "\$@"; do [[ \$a == cat-file ]] && exit 128; done
exec "$realgit" "\$@"
EOF
chmod +x "$WORK/gitstub/git"
GITSTUB="$WORK/gitstub" run --restore-db "$DUMPS/fog_sql_4600_20260901_120000.sql" --yes
check "$rc" "1" "exits non-zero"
has "$out" "git could not read ${OLD:0:12}" "says git could not read the commit"
hasnt "$out" "no 1.6 System.php" "and does not call it a 1.5 commit"
hasnt "$calls" "mysqldump" "took no safety dump"
hasnt "$calls" "DROP TABLE" "dropped nothing"

echo "== J: --checkout to a commit with no 1.6 System.php points at revertfog.sh =="
cp -a "$GITREPO" "$WORK/checkout-j"
git -C "$WORK/checkout-j" checkout -q working-1.6
git -C "$WORK/checkout-j" rm -q packages/web/src/Base/System.php
git -C "$WORK/checkout-j" commit -q -m "no System.php"
V15=$(git -C "$WORK/checkout-j" rev-parse HEAD)
git -C "$WORK/checkout-j" checkout -q --detach "$OLD"
mkprog "$WORK/fog-j" "$WORK/checkout-j" "$V15"
PROGDIR="$WORK/fog-j" run --checkout --yes
check "$rc" "1" "exits non-zero"
has "$out" "is not a 1.6 commit" "says it is not a 1.6 commit"
has "$out" "revertfog.sh" "and names revertfog.sh"
hasnt "$out" "git could not read" "and does not call it unreadable"
check "$(git -C "$WORK/checkout-j" rev-parse HEAD)" "$OLD" "HEAD did not move"

echo "== K: a named step is part of the signature (#2894) =="
# A named step never moves FOG_SCHEMA, so a dump and a commit that both say 415
# can still differ by a step. The signature is the number, then the sorted IDs:
# "415+gh1-a,gh2-b". Two commits at 415: the first carries gh1-a, the second
# carries gh1-a and gh2-b. Three dumps: both IDs (a row on each line, as
# mysqldump writes a long INSERT), one ID, and the ledger table with no rows.
cp -a "$GITREPO" "$WORK/checkout-k"
git -C "$WORK/checkout-k" checkout -q working-1.6
mkdir -p "$WORK/checkout-k/packages/web/commons"
cat > "$WORK/checkout-k/packages/web/commons/schema-named.php" <<'EOF'
<?php
/*
 * A comment line is not a step:
 *       'id' => 'gh9-comment',
 */
return [
    'steps' => [
        [
            'id' => 'gh1-a',
            'run' => function (): array { return []; },
        ],
    ],
];
EOF
git -C "$WORK/checkout-k" add -A && git -C "$WORK/checkout-k" commit -q -m "k1"
K1=$(git -C "$WORK/checkout-k" rev-parse HEAD)
cat > "$WORK/checkout-k/packages/web/commons/schema-named.php" <<'EOF'
<?php
return [
    'steps' => [
        [
            'id' => 'gh1-a',
            'run' => function (): array { return []; },
        ],
        [
            'id' => 'Bad_ID',
            'run' => function (): array { return []; },
        ],
    ],
];
EOF
# gh2-b is a file of the steps directory (#3193), so schemaOfCommit() must
# read it with ls-tree at the commit. A README there is not a step.
mkdir -p "$WORK/checkout-k/packages/web/commons/schema-named"
cat > "$WORK/checkout-k/packages/web/commons/schema-named/gh2-b.php" <<'EOF'
<?php
return [
    'id' => 'gh2-b',
    'requires' => ['gh1-a'],
    'run' => function (): array { return []; },
];
EOF
printf "    'id' => 'gh8-readme',\n" > "$WORK/checkout-k/packages/web/commons/schema-named/README.md"
git -C "$WORK/checkout-k" add -A && git -C "$WORK/checkout-k" commit -q -m "k2"
K2=$(git -C "$WORK/checkout-k" rev-parse HEAD)
mkdump2() { # <file> <insert lines...>
    local f="$1"; shift
    { printf -- '-- mysqldump shaped\nCREATE TABLE `schemaVersion` (`vID` int(11), `vValue` varchar(255));\n'
      printf "INSERT INTO \`schemaVersion\` VALUES (1,'415');\n"
      printf 'CREATE TABLE `schemaNamedSteps` (`snsID` varchar(64));\n'
      printf '%s\n' "$@"; } > "$f"
}
sleep 1
mkdump2 "$DUMPS/fog_sql_4701_20260903_120000.sql" \
    "INSERT INTO \`schemaNamedSteps\` VALUES ('gh2-b','1.7.3','2026-12-15 10:00:01')," \
    "('gh1-a','1.7.3','2026-12-15 10:00:00');"
mkdump2 "$DUMPS/fog_sql_4702_20260903_120001.sql" \
    "INSERT INTO \`schemaNamedSteps\` VALUES ('gh1-a','1.7.3','2026-12-15 10:00:00');"
mkdump2 "$DUMPS/fog_sql_4703_20260903_120002.sql"
mkprog "$WORK/fog-k" "$WORK/checkout-k" "$K1"
LIVEIDS=$'gh2-b\ngh1-a' PROGDIR="$WORK/fog-k" run
check "$rc" "0" "exits 0"
has "$out" "now at:                ${K2:0:12}  (code expects schema 415+gh1-a,gh2-b)" \
    "the checkout's signature lists its IDs, sorted, and skips a malformed ID and a comment"
has "$out" "last completed install: ${K1:0:12}  (code expects schema 415+gh1-a)" \
    "the recorded commit's signature lists its own"
has "$out" "fog_sql_4701_20260903_120000.sql  schema 415+gh1-a,gh2-b  (matches the checked-out code -- restorable now)" \
    "a dump with both IDs fits the checked-out code, though its rows span two lines"
has "$out" "fog_sql_4702_20260903_120001.sql  schema 415+gh1-a  (matches the last completed install -- restorable after --checkout)" \
    "a dump with one ID fits the recorded commit"
has "$out" "fog_sql_4703_20260903_120002.sql  schema 415  (matches neither)" \
    "a dump with the number alone fits neither, though the number matches"
has "$out" "|   schema 415+gh1-a,gh2-b" "the live database reports the same signature"
LIVEIDS=$'gh1-a' PROGDIR="$WORK/fog-k" run --restore-db "$DUMPS/fog_sql_4702_20260903_120001.sql" --yes
check "$rc" "1" "--restore-db of a dump that lacks a step the code carries is refused"
has "$out" "REFUSED" "says so"
hasnt "$calls" "DROP TABLE" "and drops nothing"

echo "== L: a linked dump folder, and one that cannot be read (#3825) =="
useBackups() { # <DB_backup_path>
    mkdir -p "$WORK/fog-l"
    sed "s|^DB_backup_path=.*|DB_backup_path='$1'|" "$PROG/.fogsettings" > "$WORK/fog-l/.fogsettings"
}
mkdir "$WORK/with space"
ln -s "$DUMPS" "$WORK/with space/fogDBbackups"
ln -s "$WORK/with space" "$WORK/linked"
useBackups "$WORK/linked"
PROGDIR="$WORK/fog-l" run
has "$out" "fog_sql_4600_20260901_120000.sql  schema 410" "a dump behind a link is listed"
useBackups "$WORK/with space"
PROGDIR="$WORK/fog-l" run
has "$out" "fog_sql_4600_20260901_120000.sql  schema 410" "and so is one in a path with a space"
mkdir "$WORK/dangling"
ln -s "$WORK/not-mounted" "$WORK/dangling/fogDBbackups"
useBackups "$WORK/dangling"
PROGDIR="$WORK/fog-l" run
has "$out" "|   cannot read $WORK/dangling/fogDBbackups" "a link to nothing is reported as unreadable"
hasnt "$out" "|   none" "and not as a folder with no dump"
PROGDIR="$WORK/fog-l" run --restore-db "$WORK/dangling/fogDBbackups/fog_sql_4650_20260902_120000.sql" --yes
check "$rc" "1" "--restore-db from that folder is refused"
has "$out" "$WORK/dangling/fogDBbackups is not readable" "and names the folder"
hasnt "$out" "does not exist or is empty" "and does not call the dump missing"
useBackups "$WORK/never-made"
PROGDIR="$WORK/fog-l" run
has "$out" "|   none" "a folder that is not there still has no dump"

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
