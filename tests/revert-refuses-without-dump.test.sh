#!/bin/bash
#
# Guards the preconditions in bin/revertfog.sh.
#
#   tests/revert-refuses-without-dump.test.sh
#
# revertfog.sh drops the database and moves the web tree aside. The single
# property that has to hold is that it cannot do either of those and only THEN
# discover there is nothing to restore -- backupDB() has silently skipped in
# the field twice (GH-314's status-of-the-wrong-command, GH-1146's symlinked
# webroot), so "no dump" is a state that really happens and the wrong behavior
# there is an unbootable server rather than an inconvenience.
#
# These cases, run against a fake install under a temporary directory with
# stub mysql/mysqldump/systemctl on PATH, so nothing real is touched:
#
#   A  no dump at all      -> exits non-zero having invoked NOTHING
#   B  only a 1.6-era dump -> refuses, naming the marker that gave it away
#   C  a 1.5-era dump      -> --dry-run prints the whole plan and changes nothing
#   D  three dumps         -> newest first, names in reverse order on a tie
#   E  a linked backup folder, a linked fogDBbackups, a space in the path
#                          -> the dump and the web copy are found (#3825)
#   F  a folder that cannot be read -> says that, not "no dump"; invokes NOTHING
#   G  a 1.5-era dump, for real -> restores a web backup that an unfinished
#                          run marked (#3824)
#   H  three newer installs -> the 1.5 pair was pruned, and it says so (#3796)
#
# Every case runs with a `find` that refuses -printf, as BusyBox find does.
#
# A and B run WITHOUT --dry-run and with --yes, on purpose. A dry run would
# prove only that --dry-run works; what is being pinned is that the guards stop
# a REAL run before it reaches anything destructive.
#
# The stub log is the strong assertion in A and B: a script that invoked no
# external command cannot have stopped a daemon, dropped a table or moved a
# directory, whatever the host's init system is. $systemctl is forced to "yes"
# so stopInitScript() takes the systemd arm and the stub is what it calls --
# config.sh guards that variable with [[ -z ]], so this is the same knob an
# admin has, not a test-only hook.
#
# Root: the script refuses to run as anyone else, so this uses `unshare -r`,
# which maps the caller to uid 0 in a private user namespace. If unprivileged
# user namespaces are unavailable the test SKIPS rather than failing.
#
# No install, no network, no database, no real root.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
SCRIPT="$REPO/bin/revertfog.sh"

[[ -f $SCRIPT ]] || { echo "ERROR: $SCRIPT not found" >&2; exit 1; }

if ! unshare -r true >/dev/null 2>&1; then
    echo "  SKIP  unprivileged user namespaces unavailable; cannot run revertfog.sh as root"
    exit 0
fi

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()    { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad()   { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()    { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }
has()   { [[ "$1" == *"$2"* ]] && ok "$3" || bad "$3 (not found)"; }
hasnt() { [[ "$1" != *"$2"* ]] && ok "$3" || bad "$3 (unexpectedly present)"; }
exists()  { [[ -e $1 ]] && ok "$2" || bad "$2 ($1 is gone)"; }
absent()  { local m; m=$(compgen -G "$1" 2>/dev/null); [[ -z $m ]] && ok "$2" || bad "$2 ($m was created)"; }

STUB="$WORK/stub"
LOG="$WORK/calls.log"
PROG="$WORK/fog"
DOCROOT="$WORK/www"
WEBTREE="$DOCROOT/fog"
BACKUPS="$WORK/backups"
DUMPS="$BACKUPS/fogDBbackups"
mkdir -p "$STUB" "$PROG" "$WEBTREE/src/Base" "$DUMPS"
# The script runs from a copy whose lock is a stub: the lock belongs to the whole
# machine, and it has its own test, installer-lock.test.sh.
TREE="$WORK/tree"
mkdir "$TREE"
cp -r "$REPO/bin" "$REPO/lib" "$TREE/"
ln -s "$REPO/packages" "$TREE/packages"
echo 'takeInstallLock() { :; }' > "$TREE/lib/common/installlock.sh"

# Every external command revertfog.sh can reach on the destructive path. They
# all succeed, so anything that gets past a guard runs to completion rather
# than being saved by a failure -- a stub that errored would let a broken
# guard pass for the wrong reason.
for c in mysql mysqldump systemctl chown; do
    cat > "$STUB/$c" <<EOF
#!/bin/bash
echo "$c \$*" >> "\$STUBLOG"
exit 0
EOF
    chmod +x "$STUB/$c"
done
# #2526: the installer prefers the mariadb names when they are on the PATH, so
# the stubs answer to those too, and still log the old name.
ln -s mysql "$STUB/mariadb"
ln -s mysqldump "$STUB/mariadb-dump"

# BusyBox find (Alpine) has no -printf. Anything else goes to the real find.
REALFIND=$(command -v find)
cat > "$STUB/find" <<EOF
#!/bin/bash
for a in "\$@"; do
    [[ \$a == -printf ]] && { echo "find: unrecognized: -printf" >&2; exit 1; }
done
exec "$REALFIND" "\$@"
EOF
chmod +x "$STUB/find"

# A minimal .fogsettings in 1.6 spellings, which is what a server that has just
# upgraded actually carries.
cat > "$PROG/.fogsettings" <<EOF
## Start of FOG Settings
## Version: 1.6.0-beta
FOG_install_type='N'
FOG_os_id='2'
FOG_os_name='Debian'
FOG_program_dir='$PROG'
DB_name='fog'
DB_host='localhost'
DB_user='fogmaster'
DB_password='secret'
DB_external='no'
DB_backup_path='$BACKUPS/'
WEB_docroot='$DOCROOT/'
WEB_root='/fog/'
WEB_server_engine='apache2'
SVC_user='fogproject'
## End of FOG Settings
EOF

# The live (1.6) web tree. SENTINEL is the file that proves the tree was not
# moved aside; src/Base/System.php is what makes it recognizably 1.6.
echo "live tree, must survive a refusal" > "$WEBTREE/SENTINEL"
echo "<?php" > "$WEBTREE/src/Base/System.php"

# A genuine 1.5-era web backup, so that step 4 is REACHABLE. Without one the
# script skips the web tree for its own reasons and the sentinel would survive
# a broken guard by accident.
WEBBAK="$BACKUPS/fog_web_1.6.0-beta.BACKUP"
mkdir -p "$WEBBAK/lib/fog"
echo "<?php" > "$WEBBAK/lib/fog/system.class.php"
echo "restored 1.5 tree" > "$WEBBAK/MARKER"

# Likewise a stored kernel generation, so step 6 is reachable and the plan has
# to name it rather than skipping it for a reason unrelated to the guards.
mkdir -p "$PROG/customizations/kernel-backups/gen-1"
echo "not a real kernel" > "$PROG/customizations/kernel-backups/gen-1/bzImage"

# ---------------------------------------------------------------------------
# Dump fixtures, in mysqldump-php's actual output shape (the installer wrote
# it that way until GH-2529): the header, the SHOW CREATE TABLE bodies and the
# closing SQL_NOTES line are all real.
# ---------------------------------------------------------------------------
mk15() {
    cat > "$1" <<'EOF'
-- mysqldump-php https://github.com/ifsnop/mysqldump-php
--
-- Host: localhost	Database: fog
-- ------------------------------------------------------
-- Server version 	10.11.6-MariaDB

/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;

--
-- Table structure for table `schemaVersion`
--

CREATE TABLE `schemaVersion` (
  `vID` int(11) NOT NULL AUTO_INCREMENT,
  `vValue` varchar(255) NOT NULL,
  PRIMARY KEY (`vID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT INTO `schemaVersion` VALUES (1,'287');

--
-- Table structure for table `groups`
--

CREATE TABLE `groups` (
  `groupID` int(11) NOT NULL AUTO_INCREMENT,
  `groupName` varchar(50) NOT NULL,
  `groupKernel` varchar(255) NOT NULL,
  PRIMARY KEY (`groupID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

--
-- Table structure for table `site`
--
-- The 1.5 site PLUGIN's table. Singular, and it must not be mistaken for
-- core's 1.6 `sites`.

CREATE TABLE `site` (
  `sID` int(11) NOT NULL AUTO_INCREMENT,
  `sName` varchar(255) NOT NULL,
  PRIMARY KEY (`sID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT INTO `globalSettings` VALUES (1,'FOG_SITES_NOTE','mentions sites and groupInit in prose',' ','General');

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
EOF
}

mk16() {
    cat > "$1" <<'EOF'
-- mysqldump-php https://github.com/ifsnop/mysqldump-php
--
-- Host: localhost	Database: fog
-- ------------------------------------------------------
-- Server version 	10.11.6-MariaDB

/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;

CREATE TABLE `schemaVersion` (
  `vID` int(11) NOT NULL AUTO_INCREMENT,
  `vValue` varchar(255) NOT NULL,
  PRIMARY KEY (`vID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3;

INSERT INTO `schemaVersion` VALUES (1,'398');

CREATE TABLE `groups` (
  `groupID` int(11) NOT NULL AUTO_INCREMENT,
  `groupName` varchar(50) NOT NULL,
  `groupInit` longtext NOT NULL,
  PRIMARY KEY (`groupID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3;

CREATE TABLE `sites` (
  `siteID` int(11) NOT NULL AUTO_INCREMENT,
  `siteName` varchar(255) NOT NULL,
  PRIMARY KEY (`siteID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
EOF
}

# Runs revertfog.sh as uid 0 inside a user namespace, against the fake install.
# $out holds combined output, $rc the real exit status. $PROGDIR names another
# fake install, and "${ASROOT[@]}" goes in front of the script's bash.
ASROOT=()
runrevert() {
    : > "$LOG"
    out=$(cd "$TREE/bin" && unshare -r env \
        PATH="$STUB:$PATH" \
        STUBLOG="$LOG" \
        fogprogramdir="${PROGDIR:-$PROG}" \
        systemctl=yes \
        "${ASROOT[@]}" bash ./revertfog.sh "$@" 2>&1)
    rc=$?
    calls=$(cat "$LOG")
}

# ---------------------------------------------------------------------------
# A. No dump present. A real run, with --yes, and nothing may happen.
# ---------------------------------------------------------------------------
echo "  A. no dump present"
runrevert --yes
[[ $rc -ne 0 ]] && ok "A1. exits non-zero" || bad "A1. exits non-zero (got $rc)"
has "$out" "no pre-upgrade database dump on this server" "A2. says what is missing"
is  "$calls" "" "A3. invoked no external command at all -- nothing was stopped or dropped"
exists "$WEBTREE/SENTINEL" "A4. the live web tree is untouched"
absent "$DUMPS/fog_sql_pre-revert_*" "A5. no pre-revert database dump was written"
absent "$PROG/.fogsettings.pre-revert_*" "A6. .fogsettings was not touched"

# ---------------------------------------------------------------------------
# B. Only a 1.6-era dump. Present, readable, newest -- and still refused.
# ---------------------------------------------------------------------------
echo "  B. only a 1.6-era dump present"
mk16 "$DUMPS/fog_sql_1.6.0-beta_20260830_020000.sql"
runrevert --yes
[[ $rc -ne 0 ]] && ok "B1. exits non-zero" || bad "B1. exits non-zero (got $rc)"
has "$out" "no stored dump is a 1.5-era dump" "B2. refuses the whole set"
has "$out" 'the 1.6-only table `sites`' "B3. names the marker that gave it away"
is  "$calls" "" "B4. invoked no external command at all"
exists "$WEBTREE/SENTINEL" "B5. the live web tree is untouched"
absent "$DUMPS/fog_sql_pre-revert_*" "B6. no pre-revert database dump was written"

# ---------------------------------------------------------------------------
# C. A 1.5-era dump exists, but is OLDER than the 1.6 one. --dry-run must
#    report the full plan, pick the 1.5 dump, and change nothing.
#
#    The ordering is the point: an upgrade that failed and was then re-run
#    leaves a 1.6 dump sitting on top of the 1.5 one, so "newest" and "newest
#    USABLE" are different files and only the second is correct.
# ---------------------------------------------------------------------------
echo "  C. a 1.5-era dump, older than the 1.6 one, --dry-run"
FIFTEEN="$DUMPS/fog_sql_1.6.0-beta_20260829_010000.sql"
mk15 "$FIFTEEN"
touch -d '2026-08-29 01:00:00' "$FIFTEEN"
runrevert --dry-run
is "$rc" "0" "C1. exits zero"
has "$out" "$(basename "$FIFTEEN")" "C2. plans the 1.5 dump, not the newer 1.6 one"
hasnt "$out" "fog_sql_1.6.0-beta_20260830_020000.sql" "C3. the 1.6 dump is not chosen"
has "$out" "DRY RUN -- every check runs, nothing is changed" "C4. says it is a dry run"
has "$out" "1. dump the CURRENT (1.6) database" "C5. plan step 1: safety dump"
has "$out" "2. stop the FOG daemons"            "C6. plan step 2: stop services"
has "$out" "3. drop every table"                "C7. plan step 3: drop and restore"
has "$out" "and restore the 1.5 tree from"      "C8. plan step 4: web tree"
has "$out" "5. add the pre-1.6 key spellings"   "C9. plan step 5: .fogsettings"
has "$out" "6. restore FOS kernel generation"   "C10. plan step 6: kernels via restorekernel.sh"
has "$out" "7. remove the code folder of the root daemons, $PROG/lib/web" "C11. plan step 7: the copy of the 1.6 code goes (#3929)"
has "$out" "leave the FOG daemons stopped"      "C11b. ...and the daemons wait for the 1.5 installer"
has "$out" "It will NOT down-migrate any schema step" "C12. says down-migration is not offered"
# And nothing happened.
exists "$WEBTREE/SENTINEL" "C13. the live web tree is untouched"
absent "$DUMPS/fog_sql_pre-revert_*" "C14. no pre-revert database dump was written"
absent "$PROG/.fogsettings.pre-revert_*" "C15. .fogsettings was not copied aside"
hasnt "$calls" "DROP TABLE" "C16. no DROP TABLE was issued"
hasnt "$calls" "systemctl" "C17. no service was stopped or started"
hasnt "$calls" "mysqldump" "C18. mysqldump was not run"
# The only thing a dry run may do is the read-only credential probe, which has
# to happen for the plan to be honest about whether the revert can work.
has "$calls" "--execute=SELECT 1" "C19. the read-only credential probe still ran"

# ---------------------------------------------------------------------------
# D. Three usable dumps. The names sort one way and the times another, so a
#    list in name order fails. Two web copies, for the same reason.
# ---------------------------------------------------------------------------
# A second fake install whose DB_backup_path is $2. Sets PROGDIR.
mkprog() { # <name> <backup path>
    PROGDIR="$WORK/$1"
    mkdir -p "$PROGDIR"
    sed "s|^DB_backup_path=.*|DB_backup_path='$2'|; s|^FOG_program_dir=.*|FOG_program_dir='$PROGDIR'|" \
        "$PROG/.fogsettings" > "$PROGDIR/.fogsettings"
}
mkweb() { # <directory>
    mkdir -p "$1/lib/fog"
    echo "<?php" > "$1/lib/fog/system.class.php"
}
# The stored names of --list, in the order it prints them.
listed() { grep -E '^   (USABLE|rejected) ' <<< "$out" | awk '{ print $2 }' | paste -sd' ' -; }

echo "  D. the order of three dumps"
D="$WORK/order"
mkdir -p "$D/fogDBbackups"
for n in 1 2 3; do mk15 "$D/fogDBbackups/fog_sql_$n.sql"; done
touch -d '2026-08-01 10:00:00.2' "$D/fogDBbackups/fog_sql_1.sql"
touch -d '2026-08-01 10:00:00.7' "$D/fogDBbackups/fog_sql_2.sql"
touch -d '2026-07-01 10:00:00' "$D/fogDBbackups/fog_sql_3.sql"
mkweb "$D/fog_web_1.BACKUP"
mkweb "$D/fog_web_2.BACKUP"
touch -d '2026-08-02' "$D/fog_web_1.BACKUP"
touch -d '2026-08-01' "$D/fog_web_2.BACKUP"
mkprog fog-d "$D"
runrevert --list
is "$(listed)" "fog_sql_2.sql fog_sql_1.sql fog_sql_3.sql fog_web_1.BACKUP fog_web_2.BACKUP" \
    "D1. newest first, down to a part of a second"
runrevert --dry-run
has "$out" "and restore"$'\n'"        fog_sql_2.sql" "D2. the newest one is planned"
touch -d '2026-08-01 10:00:00' "$D/fogDBbackups"/fog_sql_*.sql
runrevert --list
is "$(listed)" "fog_sql_3.sql fog_sql_2.sql fog_sql_1.sql fog_web_1.BACKUP fog_web_2.BACKUP" \
    "D3. with one time for all three, names in reverse order, as sort -rn gave"

# ---------------------------------------------------------------------------
# E. Folders behind a link, and a space in the path.
# ---------------------------------------------------------------------------
echo "  E. linked folders and a space in the path"
finds() { # <label>: the real run's plan names the dump and the web copy
    runrevert --dry-run
    is "$rc" "0" "$1 exits zero"
    has "$out" "        fog_sql_e.sql" "$1 finds the dump"
    has "$out" "/fog_web_e.BACKUP" "$1 finds the web copy"
}
E="$WORK/real"
mkdir -p "$E/fogDBbackups"
mk15 "$E/fogDBbackups/fog_sql_e.sql"
mkweb "$E/fog_web_e.BACKUP"

ln -s "$E" "$WORK/linked"
mkprog fog-e1 "$WORK/linked"
finds "E1. a linked backup folder:"

mkdir "$WORK/linkedsub"
ln -s "$E/fogDBbackups" "$WORK/linkedsub/fogDBbackups"
mkweb "$WORK/linkedsub/fog_web_e.BACKUP"
mkprog fog-e2 "$WORK/linkedsub/"
finds "E2. a linked fogDBbackups:"

cp -a "$E" "$WORK/with a  space"
mkprog fog-e3 "$WORK/with a  space"
finds "E3. a path with spaces:"

# A dump or a web copy that is itself a link stays out, as it always has.
mkdir -p "$WORK/linkedfile/fogDBbackups"
ln -s "$E/fogDBbackups/fog_sql_e.sql" "$WORK/linkedfile/fogDBbackups/fog_sql_e.sql"
ln -s "$E/fog_web_e.BACKUP" "$WORK/linkedfile/fog_web_e.BACKUP"
mkprog fog-e4 "$WORK/linkedfile"
runrevert --list
is "$(listed)" "" "E4. a dump and a web copy that are links are not listed"

# ---------------------------------------------------------------------------
# F. A folder that cannot be read. Saying "no dump" there sends the admin away
#    from a dump that exists.
# ---------------------------------------------------------------------------
echo "  F. a folder that cannot be read"
refuses() { # <label> <the path it must name>
    runrevert --yes
    [[ $rc -ne 0 ]] && ok "$1 exits non-zero" || bad "$1 exits non-zero (got $rc)"
    has "$out" "the backup folder cannot be read: $2"$'\n' "$1 names the path"
    hasnt "$out" "no pre-upgrade database dump" "$1 does not say that no dump exists"
    is "$calls" "" "$1 invoked no external command"
    runrevert --list
    has "$out" "newest first:"$'\n'"   cannot read $2"$'\n' "$1 --list says so too"
}
mkdir "$WORK/dangling"
ln -s "$WORK/not-mounted" "$WORK/dangling/fogDBbackups"
mkprog fog-f1 "$WORK/dangling"
refuses "F1. fogDBbackups is a link to nothing:" "$WORK/dangling/fogDBbackups"

ln -s "$WORK/not-mounted" "$WORK/danglingtop"
mkprog fog-f2 "$WORK/danglingtop"
refuses "F2. the backup folder is a link to nothing:" "$WORK/danglingtop"
runrevert --dry-run --dump "$E/fogDBbackups/fog_sql_e.sql"
has "$out" "SKIP the web tree -- cannot read $WORK/danglingtop" \
    "F3. with --dump, the plan does not say that no web copy exists"

runrevert --yes --dump "$WORK/danglingtop/fog_sql_e.sql"
has "$out" "in a folder that cannot be read: $WORK/danglingtop"$'\n' "F3b. --dump into that folder names the folder"
hasnt "$out" "does not exist" "F3c. and does not say that the file does not exist"
is "$calls" "" "F3d. and invoked no external command"

# Errors a test cannot make for real, so an `ls` stub gives them. The first two
# folders are not there for the shell tests either: a stale NFS mount, and
# another user's FUSE mount. The third is there, but cannot be listed.
REALLS=$(command -v ls)
cat > "$STUB/ls" <<EOF
#!/bin/bash
case "\${!#}" in
    */stale) why="Stale file handle" ;;
    */fuse) why="Permission denied" ;;
    */baddisk/fogDBbackups/) why="Input/output error" ;;
    *) exec "$REALLS" "\$@" ;;
esac
echo "ls: \${!#}: \$why" >&2
exit 1
EOF
chmod +x "$STUB/ls"
mkprog fog-f3 "$WORK/stale"
refuses "F3e. a stale mount:" "$WORK/stale"
mkprog fog-f3 "$WORK/fuse"
refuses "F3f. a mount that refuses root:" "$WORK/fuse"
mkdir -p "$WORK/baddisk/fogDBbackups"
mkprog fog-f3 "$WORK/baddisk"
refuses "F3g. a failing disk:" "$WORK/baddisk/fogDBbackups"
rm "$STUB/ls"

# A folder that is not there holds no dump, and that is the honest answer.
mkprog fog-f4 "$WORK/never-made"
runrevert --yes
has "$out" "no pre-upgrade database dump on this server" "F4. a missing folder still means no dump"

# Mode 000 stops nobody who holds CAP_DAC_OVERRIDE, and uid 0 in a namespace
# holds it. Without it, uid 0 is refused as root is on an NFS root_squash share.
cp -a "$E" "$WORK/closed"
chmod 000 "$WORK/closed/fogDBbackups"
ASROOT=(setpriv --bounding-set=-dac_override,-dac_read_search)
if unshare -r "${ASROOT[@]}" bash -c '[[ $EUID -eq 0 && ! -r $1 ]]' _ "$WORK/closed/fogDBbackups" 2>/dev/null; then
    mkprog fog-f5 "$WORK/closed"
    refuses "F5. a closed fogDBbackups:" "$WORK/closed/fogDBbackups"
    # A folder root can list but not enter, then one it cannot enter above.
    chmod 400 "$WORK/closed/fogDBbackups"
    refuses "F6. fogDBbackups with no x bit:" "$WORK/closed/fogDBbackups"
    chmod 700 "$WORK/closed/fogDBbackups"
    chmod 000 "$WORK/closed"
    refuses "F7. a closed backup folder:" "$WORK/closed"
    chmod 700 "$WORK/closed"
else
    echo "  SKIP  F5-F7: setpriv cannot drop CAP_DAC_OVERRIDE here"
fi
chmod -R u+rwX "$WORK/closed"
ASROOT=()

# ---------------------------------------------------------------------------
# G. A real revert from the backup of an installer run that did not finish.
#    Such a backup holds .fog-web-incomplete, and the next run gave it a dated
#    name (#3824). The backup of that next run is newer and holds a 1.6 tree.
#    The 1.5 tree comes back, and the marker does not go into the live web
#    folder.
# ---------------------------------------------------------------------------
echo "  G. a real revert from a marked web backup with a dated name"
PROGDIR="$PROG"
rm -rf "$PROG/customizations"
touch "$WEBBAK/.fog-web-incomplete" "$WEBBAK/.fog-web-kept"
mv "$WEBBAK" "$BACKUPS/fog_web_1.5.10.2518_20260829_010000.BACKUP"
mkdir -p "$WEBBAK/src/Base"
echo "<?php" > "$WEBBAK/src/Base/System.php"
touch -d '+1 minute' "$WEBBAK"
WEBBAK="$BACKUPS/fog_web_1.5.10.2518_20260829_010000.BACKUP"
runrevert --yes
is "$rc" "0" "G1. exits zero"
is "$(cat "$WEBTREE/MARKER" 2>/dev/null)" "restored 1.5 tree" "G2. the 1.5 tree is the live web folder"
absent "$WEBTREE/.fog-web-incomplete" "G3. the marker is not in the live web folder"
absent "$WEBTREE/.fog-web-kept" "G3. nor is the one of a kept backup"
exists "$WEBBAK/.fog-web-incomplete" "G4. the backup keeps it"

# ---------------------------------------------------------------------------
# H. Three newer versions were installed since, so the installer's own prune
#    removed the 1.5 pair (#3796). The script says that it found none.
# ---------------------------------------------------------------------------
echo "  H. the 1.5 pair is gone after three newer versions"
PROGDIR="$PROG"
# Undo case G: the 1.5 copy has its own name again, and no marker.
rm -rf "$BACKUPS/fog_web_1.6.0-beta.BACKUP" "$WEBBAK/.fog-web-incomplete" "$WEBBAK/.fog-web-kept"
mv "$WEBBAK" "$BACKUPS/fog_web_1.6.0-beta.BACKUP"
WEBBAK="$BACKUPS/fog_web_1.6.0-beta.BACKUP"
eval "$(awk '
    /^webbackup(marker|kept)=/ { print }
    /^(pruneInstallBackups|_pruneBackupSet)\(\) \{/ { grab = 1 }
    grab { print }
    /^\}$/ { grab = 0 }
' "$REPO/lib/common/functions.sh")"
cp "$FIFTEEN" "$WORK/copied-elsewhere.sql"
touch -d '2026-08-29 01:00:00' "$WEBBAK"
touch -d '2026-08-30 02:00:00' "$DUMPS/fog_sql_1.6.0-beta_20260830_020000.sql"
for n in 1 2 3; do
    mkdir -p "$BACKUPS/fog_web_1.6.$n.BACKUP/src/Base"
    echo "<?php" > "$BACKUPS/fog_web_1.6.$n.BACKUP/src/Base/System.php"
    touch -d "2026-09-0$n 01:00:00" "$BACKUPS/fog_web_1.6.$n.BACKUP"
    mk16 "$DUMPS/fog_sql_1.6.${n}_2026090${n}_010000.sql"
    touch -d "2026-09-0$n 01:00:00" "$DUMPS/fog_sql_1.6.${n}_2026090${n}_010000.sql"
done
error_log="$WORK/prune.log" DB_backup_path="$BACKUPS/" version="1.6.3" pruneInstallBackups >/dev/null
absent "$FIFTEEN" "H1. the 1.5 dump is gone"
absent "$WEBBAK" "H2. the 1.5 web copy is gone"
runrevert --list
hasnt "$out" "USABLE" "H3. --list calls nothing usable"
has "$out" "rejected fog_web_1.6.3.BACKUP  -- not a 1.5 tree" "H4. --list says why a web copy is not usable"
runrevert --yes
[[ $rc -ne 0 ]] && ok "H5. exits non-zero" || bad "H5. exits non-zero (got $rc)"
has "$out" "no stored dump is a 1.5-era dump" "H6. says that it found no 1.5 dump"
has "$out" "keeps only the 3 most recent dumps" "H7. says why it is gone"
is  "$calls" "" "H8. invoked no external command at all"
runrevert --dry-run --dump "$WORK/copied-elsewhere.sql"
is "$rc" "0" "H9. a 1.5 dump that was copied elsewhere still works with --dump"
has "$out" "SKIP the web tree -- no 1.5-era fog_web_*.BACKUP was found" "H10. says that it found no 1.5 web copy"
has "$out" "keeps only the 3 most recent web" "H11. says why it is gone"

echo
echo "  $PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]] || exit 1
exit 0
