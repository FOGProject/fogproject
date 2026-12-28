#!/bin/bash
#
# The installer keeps the 3 most recent install backups, and nothing else in
# the backup folder is touched (#3796).
#
#   tests/install-backups-keep-three.test.sh
#
# Every install copies the web folder to fog_web_<version>.BACKUP and the
# database to fogDBbackups/fog_sql_<version>_<date>_<time>.sql, and nothing
# removed the old ones. pruneInstallBackups() does, and it removes with
# `rm -rf` in a folder that is /home/ by default. So most of this test is about
# what must stay.
#
# The functions are EXECUTED against a temporary folder. The two call sites are
# executed too: the install-type branches of bin/installfog.sh run with every
# step stubbed, once to the end and once for each step that fails.
#
# No root, no network, no database, no FOG install.
#
# Usage: bash tests/install-backups-keep-three.test.sh
# Exit status 0 = pass, 1 = fail.

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
functions="$root/lib/common/functions.sh"
installer="$root/bin/installfog.sh"

pass=0
fail=0
check() {
    if [[ $2 -eq 0 ]]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf '  FAIL  %s\n' "$1"
    fi
}
# is <what> <got> <expected>
is() {
    [[ "$2" == "$3" ]]
    check "$1" $?
    [[ "$2" == "$3" ]] || printf '        expected: %q\n        got:      %q\n' "$3" "$2"
}
stays() { [[ -e $2 || -L $2 ]]; check "$1" $?; }
gone() { [[ ! -e $2 && ! -L $2 ]]; check "$1" $?; }

lift() {
    awk -v name="$1" '
        index($0, name "() {") == 1 { grab = 1 }
        grab { print }
        grab && /^\}$/ { exit }
    ' "$functions"
}
for f in pruneInstallBackups _pruneBackupSet backupDB; do
    snippet=$(lift "$f")
    if [[ -z $snippet ]]; then
        echo "FAIL: could not find $f in lib/common/functions.sh" >&2
        exit 1
    fi
    eval "$snippet"
done

eval "$(grep -E '^webbackup(marker|kept)=' "$functions")"
work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT
error_log="$work/error.log"
last=" * Keeping the 3 most recent install backups."

# A path with a space, so every case below proves the quoting too.
bk="$work/my backups"
dumps="$bk/fogDBbackups"
reset() {
    rm -rf "$bk"
    mkdir -p "$dumps"
    DB_backup_path="$bk/"
    version="1.9.0-beta.500"
    fogPreUpgradeDump=""
}
# web <name> <date>, dump <name> <date>
web() {
    mkdir -p "$bk/$1/management"
    echo "tree" > "$bk/$1/management/index.php"
    touch -d "$2" "$bk/$1"
}
dump() {
    echo "-- dump" > "$dumps/$1"
    touch -d "$2" "$dumps/$1"
}
# Five of each. The dates run AGAINST the names, so a sort by name fails.
five() {
    local n
    for n in 1 2 3 4 5; do
        web "fog_web_1.9.0-beta.10$n.BACKUP" "2026-12-0$((6 - n)) 10:00:00"
        dump "fog_sql_1.9.0-beta.10${n}_2026120${n}_100000.sql" "2026-12-0$((6 - n)) 10:00:00"
    done
}
prune() {
    out=$(pruneInstallBackups 2>&1)
    rc=$?
}
names() {
    find "$1" -mindepth 1 -maxdepth 1 -name "$2" -printf '%f\n' | LC_ALL=C sort | paste -sd' ' -
}

# --- five of each leave the newest three, by date -----------------------------
for slash in "" "/"; do
    reset
    DB_backup_path="$bk$slash"
    five
    prune
    where="(path ends in '${slash}')"
    is "the 3 newest web copies stay, by date $where" "$(names "$bk" 'fog_web_*')" \
        "fog_web_1.9.0-beta.101.BACKUP fog_web_1.9.0-beta.102.BACKUP fog_web_1.9.0-beta.103.BACKUP"
    is "the 3 newest dumps stay, by date $where" "$(names "$dumps" '*')" \
        "fog_sql_1.9.0-beta.101_20261201_100000.sql fog_sql_1.9.0-beta.102_20261202_100000.sql fog_sql_1.9.0-beta.103_20261203_100000.sql"
    is "one line for each removed copy, then the summary $where" "$out" \
        " * Removed the old install backup $bk/fog_web_1.9.0-beta.104.BACKUP
 * Removed the old install backup $bk/fog_web_1.9.0-beta.105.BACKUP
 * Removed the old install backup $dumps/fog_sql_1.9.0-beta.104_20261204_100000.sql
 * Removed the old install backup $dumps/fog_sql_1.9.0-beta.105_20261205_100000.sql
$last"
    is "returns 0 $where" "$rc" 0
    stays "the content of a kept web copy stays $where" "$bk/fog_web_1.9.0-beta.101.BACKUP/management/index.php"
    prune
    is "nothing to remove: prints nothing $where" "$out" ""
    is "nothing to remove: returns 0 $where" "$rc" 0
done

# --- the web copy of a run that did not finish --------------------------------
# It can be the only one with some of the admin's files (#3824). It stays, and
# it takes no place of the 3.
for mark in "$webbackupmarker" "$webbackupkept"; do
    reset
    five
    web "fog_web_1.8.1_20261101_100000.BACKUP" "2026-11-01 10:00:00"
    web "fog_web_1.8.2_20261220_100000.BACKUP" "2026-12-20 10:00:00"
    : > "$bk/fog_web_1.8.1_20261101_100000.BACKUP/$mark"
    : > "$bk/fog_web_1.8.2_20261220_100000.BACKUP/$mark"
    prune
    is "copies with $mark stay and are not counted" "$(names "$bk" 'fog_web_*')" \
        "fog_web_1.8.1_20261101_100000.BACKUP fog_web_1.8.2_20261220_100000.BACKUP fog_web_1.9.0-beta.101.BACKUP fog_web_1.9.0-beta.102.BACKUP fog_web_1.9.0-beta.103.BACKUP"
done

# --- one kind over the limit, the other not -----------------------------------
reset
five
rm -rf "$dumps"
prune
is "no dump folder: the web copies are still pruned" "$(names "$bk" 'fog_web_*' | wc -w)" 3
is "and the summary is still printed" "${out##*$'\n'}" "$last"
reset
five
rm -rf "$bk"/fog_web_*
prune
is "no web copy: the dumps are still pruned" "$(names "$dumps" '*' | wc -w)" 3
is "and the summary is printed once" "$(grep -cF "$last" <<< "$out")" 1

# --- everything else in the folder stays, and takes no place ------------------
# All of these are OLDER than the five, or newer: old ones prove "not removed",
# new ones prove "not counted".
reset
five
old="2020-01-01 00:00:00"
new="2026-12-24 00:00:00"
mkdir -p "$work/target" "$bk/alice/fog_web_0.1.BACKUP"
echo "mine" > "$bk/alice/thesis.odt"
echo "target" > "$work/target/file"
echo "-- target" > "$work/target.sql"
touch -d "$old" "$bk/alice/fog_web_0.1.BACKUP" "$bk/alice" "$work/target" "$work/target.sql"
others=()
other() { others+=("$1"); }
other "$bk/alice/thesis.odt"
other "$bk/alice/fog_web_0.1.BACKUP"
for when in old new; do
    d=${!when}
    web "fog_web_pre-revert_$when" "$d"
    web "fog_web_pre-revert_$when.BACKUP" "$d"
    web "fog_web_0.1.BACKUP.$when" "$d"
    web "my_fog_web_$when.BACKUP" "$d"
    echo "a file" > "$bk/fog_web_file-$when.BACKUP"
    ln -s "$work/target" "$bk/fog_web_link-$when.BACKUP"
    touch -d "$d" "$bk/fog_web_file-$when.BACKUP"
    touch -h -d "$d" "$bk/fog_web_link-$when.BACKUP"
    other "$bk/fog_web_pre-revert_$when/management/index.php"
    other "$bk/fog_web_pre-revert_$when.BACKUP/management/index.php"
    other "$bk/fog_web_0.1.BACKUP.$when/management/index.php"
    other "$bk/my_fog_web_$when.BACKUP/management/index.php"
    other "$bk/fog_web_file-$when.BACKUP"
    other "$bk/fog_web_link-$when.BACKUP"
    y=${d:0:4}
    for name in "fog_sql_prerevert_${y}0101_000000.sql" \
        "fog_sql_pre-revert_1.9.0_${y}0101_000000.sql" \
        "fog_sql_manual_${y}0101_000000.sql" \
        "fog_sql_1.9.0_manual_${y}0101_000000.sql" \
        "fog_sql_1.9.0_${y}0101.sql" \
        "fog_sql_1.9.0_${y}0101_0000.sql" \
        "fog_sql_1.9.0_${y}0101_000000.sql.gz" \
        "fog_sql_vlan.0-feature.7_${y}0101_000000.sql" \
        "my_fog_sql_1.9.0_${y}0101_000000.sql"; do
        dump "$name" "$d"
        other "$dumps/$name"
    done
    ln -s "$work/target.sql" "$dumps/fog_sql_0.1_${y}0202_000000.sql"
    touch -h -d "$d" "$dumps/fog_sql_0.1_${y}0202_000000.sql"
    other "$dumps/fog_sql_0.1_${y}0202_000000.sql"
    mkdir "$dumps/fog_sql_0.1_${y}0303_000000.sql"
    touch -d "$d" "$dumps/fog_sql_0.1_${y}0303_000000.sql"
    other "$dumps/fog_sql_0.1_${y}0303_000000.sql"
    # An empty dump of an older installer: a failed mysqldump, not a backup.
    : > "$dumps/fog_sql_0.1_${y}0404_000000.sql"
    touch -d "$d" "$dumps/fog_sql_0.1_${y}0404_000000.sql"
    other "$dumps/fog_sql_0.1_${y}0404_000000.sql"
done
touch -d "$old" "$bk/alice"
prune
for f in "${others[@]}"; do
    stays "stays: ${f#"$bk/"}" "$f"
done
stays "the target of a linked folder stays" "$work/target/file"
stays "the target of a linked dump stays" "$work/target.sql"
is "none of them takes the place of a web copy" "$(names "$bk" 'fog_web_1.9.0-beta.*')" \
    "fog_web_1.9.0-beta.101.BACKUP fog_web_1.9.0-beta.102.BACKUP fog_web_1.9.0-beta.103.BACKUP"
is "none of them takes the place of a dump" "$(names "$dumps" 'fog_sql_1.9.0-beta.*')" \
    "fog_sql_1.9.0-beta.101_20261201_100000.sql fog_sql_1.9.0-beta.102_20261202_100000.sql fog_sql_1.9.0-beta.103_20261203_100000.sql"
is "four copies removed, no more" "$(grep -c 'Removed the old install backup' <<< "$out")" 4

# --- a linked folder on the path is the folder the installer writes to --------
reset
five
mv "$dumps" "$work/dumps on another disk"
ln -s "$work/dumps on another disk" "$dumps"
ln -s "$bk" "$work/link to backups"
DB_backup_path="$work/link to backups"
prune
is "the backup path is a link: the web copies are pruned" "$(names "$bk" 'fog_web_*' | wc -w)" 3
is "fogDBbackups is a link: the dumps are pruned" "$(names "$work/dumps on another disk" '*' | wc -w)" 3
stays "and the link stays" "$dumps"
rm -rf "$work/dumps on another disk" "$work/link to backups"

# --- the .err file of a removed dump ------------------------------------------
reset
five
echo "killed" > "$dumps/fog_sql_1.9.0-beta.105_20261205_100000.sql.err"
echo "killed" > "$dumps/fog_sql_1.9.0-beta.101_20261201_100000.sql.err"
prune
gone "the .err file of a removed dump goes with it" "$dumps/fog_sql_1.9.0-beta.105_20261205_100000.sql.err"
stays "the .err file of a kept dump stays" "$dumps/fog_sql_1.9.0-beta.101_20261201_100000.sql.err"

# --- the copy of this install stays, also with a wrong clock ------------------
# 1.10 sorts before 1.9 by name and beta.500 after it, so both orders are run.
for v in 1.9.0-beta.500 1.10.0; do
    reset
    five
    version="$v"
    web "fog_web_$v.BACKUP" "1970-01-02 00:00:00"
    dump "fog_sql_${v}_19700102_000000.sql" "1970-01-02 00:00:00"
    # The installer builds this name from DB_backup_path, slash included.
    fogPreUpgradeDump="${DB_backup_path}/fogDBbackups/fog_sql_${v}_19700102_000000.sql"
    prune
    is "a web copy dated 1970 stays when this install made it, and takes one of the 3 places ($v)" \
        "$(names "$bk" 'fog_web_*' | tr ' ' '\n' | LC_ALL=C sort -V | paste -sd' ' -)" \
        "$(printf 'fog_web_%s.BACKUP\n' 1.9.0-beta.101 1.9.0-beta.102 "$v" | LC_ALL=C sort -V | paste -sd' ' -)"
    is "a dump dated 1970 stays when this install made it, and takes one of the 3 places ($v)" \
        "$(names "$dumps" '*' | tr ' ' '\n' | LC_ALL=C sort -V | paste -sd' ' -)" \
        "$(printf 'fog_sql_%s.sql\n' 1.9.0-beta.101_20261201_100000 1.9.0-beta.102_20261202_100000 "${v}_19700102_000000" | LC_ALL=C sort -V | paste -sd' ' -)"
done

# --- copies with one date: the later name is the newer one --------------------
reset
for n in 1 2 3 4; do dump "fog_sql_1.9.0_2026120${n}_100000.sql" "2026-12-20 10:00:00"; done
prune
gone "four dumps with one date: the first by name goes" "$dumps/fog_sql_1.9.0_20261201_100000.sql"

# --- an empty or unset path ---------------------------------------------------
# With no path the names would be looked for in / itself. This account cannot
# fill /, so the check is that the removal step is never reached.
for state in empty unset; do
    reset
    out=$(
        _pruneBackupSet() { echo "reached with $1"; return 1; }
        if [[ $state == empty ]]; then DB_backup_path=""; else unset DB_backup_path; fi
        pruneInstallBackups 2>&1
    )
    is "$state path: returns 0" "$?" 0
    is "$state path: the removal step is not reached" "$out" ""
done
out=$(
    _pruneBackupSet() { echo "$1"; return 1; }
    DB_backup_path="/"
    pruneInstallBackups
)
is "the path / looks in / and in /fogDBbackups" "$out" "/fog_web_${version}.BACKUP
/fogDBbackups/"

# --- a copy that cannot be removed --------------------------------------------
reset
five
out=$(
    rm() { [[ "$*" == *"beta.104.BACKUP" || "$*" == *"beta.104_"* ]] && return 1; command rm "$@"; }
    pruneInstallBackups 2>&1
)
is "a copy that cannot be removed: returns 0" "$?" 0
is "a copy that cannot be removed: a warning, and the others go" "$out" \
    " * Warning: could not remove the old install backup $bk/fog_web_1.9.0-beta.104.BACKUP
 * Removed the old install backup $bk/fog_web_1.9.0-beta.105.BACKUP
 * Warning: could not remove the old install backup $dumps/fog_sql_1.9.0-beta.104_20261204_100000.sql
 * Removed the old install backup $dumps/fog_sql_1.9.0-beta.105_20261205_100000.sql
$last"

# --- a removal that stops half way --------------------------------------------
# rm deletes a part and then fails (an immutable file, a mount in the copy), so
# the folder gets the date of today. It must not pass for a new copy, in this
# run or at the next install. The names run WITH the dates here: an old copy is
# looked at before the good ones.
reset
for n in 1 2 3; do
    web "fog_web_1.7.$n.BACKUP" "2026-11-0$n 10:00:00"
    web "fog_web_1.8.$n.BACKUP" "2026-12-0$n 10:00:00"
    dump "fog_sql_1.7.${n}_2026110${n}_100000.sql" "2026-11-0$n 10:00:00"
    dump "fog_sql_1.8.${n}_2026120${n}_100000.sql" "2026-12-0$n 10:00:00"
done
whole() {
    find "$bk" -path '*/fog_web_*/management/index.php' -printf '%P\n' \
        | sed 's#/management/.*##' | LC_ALL=C sort | paste -sd' ' -
}
halfway() {
    rm() {
        [[ "$*" == *"_1.7."* ]] || { command rm "$@"; return; }
        [[ -d ${!#} ]] && command rm -rf -- "${!#}/management"
        return 1
    }
    pruneInstallBackups 2>&1
}
out=$(halfway)
is "half removed copies push out no good copy in this run" "$(whole)" \
    "fog_web_1.8.1.BACKUP fog_web_1.8.2.BACKUP fog_web_1.8.3.BACKUP"
is "each one gives a warning" "$(grep -c 'Warning: could not remove' <<< "$out")" 6
is "a dump that cannot be removed keeps its date" \
    "$(find "$dumps" -name 'fog_sql_1.7.1_*' -printf '%TY-%Tm-%Td')" "2026-11-01"
web "fog_web_1.8.4.BACKUP" "2026-12-04 10:00:00"
out=$(halfway)
is "nor at the next install" "$(whole)" \
    "fog_web_1.8.2.BACKUP fog_web_1.8.3.BACKUP fog_web_1.8.4.BACKUP"

# --- a dump that failed or was killed takes no place --------------------------
# mysqldump can stop with part of the dump written. Under the name of a good
# dump, three such runs would push out every good one.
dots() { :; }
sqlclient=fakeclient
sqldump=fakedump
fakeclient() { echo hosts; }
fakedump() { echo "-- half a dump"; echo "Lost connection" >&2; return 3; }
date() { echo "2026122${n}_100000"; }
autoaccept=yes
DB_external=no
DB_name=fog
reset
for n in 1 2 3; do dump "fog_sql_1.9.0_2026120${n}_100000.sql" "2026-12-0$n 10:00:00"; done
good=$(names "$dumps" '*')
for n in 4 5 6; do said=$(backupDB); backupDB >/dev/null; done
is "a failed dump is reported, with the reason" "$said" \
    "Failed"$'\n'"    Reason: fakedump exited 3:Lost connection"
is "a failed dump is not published as the dump of this install" "$fogPreUpgradeDump" ""
prune
is "failed dumps push out no good dump, and leave nothing" "$(names "$dumps" '*')" "$good"
# The installer is killed in the dump: nothing after mysqldump runs.
for n in 4 5 6; do (
    fakedump() { echo "-- a quarter of a dump"; echo "stopped" >&2; exit 137; }
    backupDB >/dev/null
); done
prune
is "killed dumps push out no good dump" "$(names "$dumps" '*.sql')" "$good"
is "and none has the name of a good one" "$(names "$dumps" '*.partial' | wc -w)" 3
command rm -f "$dumps"/*.partial "$dumps"/*.err
# A second install into the same folder, while the first one still dumps.
fakedump() {
    echo "-- the first server"
    ( fakedump() { echo "-- the second server"; }; version=1.9.1; n=9; backupDB >/dev/null )
}
n=6
backupDB >/dev/null
is "two installs in one folder do not mix their dumps" \
    "$(cat "$dumps/fog_sql_${version}_20261226_100000.sql" "$dumps/fog_sql_1.9.1_20261229_100000.sql")" \
    "-- the first server
-- the second server"
command rm -f "$dumps/fog_sql_${version}_20261226_100000.sql" "$dumps/fog_sql_1.9.1_20261229_100000.sql"
fakedump() { echo "-- a whole dump"; }
n=7
is "a dump that worked is reported" "$(backupDB)" "Done"
backupDB >/dev/null
is "and has the name that every reader looks for" "$fogPreUpgradeDump" \
    "${DB_backup_path}/fogDBbackups/fog_sql_${version}_20261227_100000.sql"
is "and holds the dump" "$(cat "$fogPreUpgradeDump")" "-- a whole dump"
is "and leaves no incomplete dump" "$(names "$dumps" '*.partial')" ""
prune
gone "and then the oldest good dump goes" "$dumps/fog_sql_1.9.0_20261201_100000.sql"
is "a rename that fails is a failed dump" "$(mv() { return 1; }; n=8; backupDB)" \
    "Failed"$'\n'"    Reason: the dump could not be renamed to ${DB_backup_path}/fogDBbackups/fog_sql_${version}_20261228_100000.sql"
unset -f date

# --- the two call sites, executed ---------------------------------------------
# The branches of the install itself: the last `case ${FOG_install_type}` in the
# installer. Every step is stubbed by command_not_found_handle, which logs its
# name. The PATH is empty and backupDB is unset, so no step runs for real. Runs
# in a folder with no ../packages, so nothing real is sourced.
branches=$(awk '
    /^            case \$\{FOG_install_type\} in$/ { grab = 1; block = "" }
    grab { block = block $0 "\n" }
    grab && /^            esac$/ { grab = 0; last = block }
    END { printf "%s", last }
' "$installer")
[[ $branches == *checkDatabaseConnection* && $branches == *configureMySql* ]]
check "found the install-type branches in bin/installfog.sh" $?
mkdir -p "$work/run"
# runbranch <S|N> [step that fails]
runbranch() {
    : > "$work/steps"
    out=$(
        cd "$work/run" || exit 9
        PATH=/nonexistent
        unset -f backupDB
        FOG_install_type=$1
        command_not_found_handle() { echo "$1" >> "$work/steps"; return 0; }
        pruneInstallBackups() { echo pruneInstallBackups >> "$work/steps"; echo PRUNED; }
        [[ -n $2 ]] && eval "$2() { echo '$2' >> '$work/steps'; exit 1; }"
        eval "$branches" 2>/dev/null
    )
    steps=$(cat "$work/steps")
}
for type in S N; do
    runbranch "$type"
    is "type $type: called once" "$(grep -cx pruneInstallBackups <<< "$steps")" 1
    is "type $type: called just before Setup complete" \
        "$(grep -v '^$' <<< "$out" | grep -B1 -F ' * Setup complete')" "PRUNED
 * Setup complete"
    before=$(awk '$0 == "pruneInstallBackups" { exit } { print }' "$work/steps" | sort -u)
    [[ $(wc -l <<< "$before") -gt 25 ]]
    check "type $type: the run reached the steps of the install" $?
    if [[ $type == N ]]; then
        grep -x backupDB <<< "$before" >/dev/null
        check "type N: the database dump is one of them" $?
    fi
    called=""
    for step in $before; do
        runbranch "$type" "$step"
        [[ $out == *PRUNED* || $steps == *pruneInstallBackups* ]] && called="$called $step"
    done
    is "type $type: not called when a step stops the install" "$called" ""
done
# Those two are the only calls, so no failure path, trap or other script has one.
calls=$(grep -nE '(^|[^_[:alnum:]])_?prune(InstallBackups|BackupSet)' -r "$root/bin" "$root/lib" \
    | grep -vE ':[0-9]+:[[:space:]]*#' | grep -v 'lib/common/functions.sh:' | sed 's/:.*//' | sort | uniq -c \
    | awk '{ print $1, $2 }')
is "only bin/installfog.sh calls it, twice" "$calls" "2 $installer"
incalls=$(grep -E 'pruneInstallBackups' "$functions" | grep -vE '^[[:space:]]*#' )
is "lib/common/functions.sh only defines it" "$incalls" "pruneInstallBackups() {"
# updatefog.sh runs the installer, so an update prunes through it.
grep -E '&& bash installfog\.sh ' "$root/bin/updatefog.sh" >/dev/null
check "bin/updatefog.sh runs bin/installfog.sh" $?

echo "install backups keep three: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
