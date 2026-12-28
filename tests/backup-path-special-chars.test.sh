#!/bin/bash
#
# A backup path with a space, a quote or a $ works in the installer (#3861).
#
#   tests/backup-path-special-chars.test.sh
#
# backupDB() ran mkdir -p on the unquoted DB_backup_path. A path with a space
# made two wrong folders, and the folder for the dump could be missing.
# offerRevert() printed its restore commands with the unquoted dump path, so a
# paste failed. bin/revertfog.sh wrote the path into .fogsettings, which is
# sourced, without escaping a quote.
#
# The real functions run here. Only the database client, mysqldump and the git
# read are stubs. The printed commands are parsed with bash -n, then run like a
# paste, and each stub says which path it was given.
#
# No root, no network, no FOG install.
#
# Usage: bash tests/backup-path-special-chars.test.sh
# Exit status 0 = pass, 1 = fail.

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
functions="$root/lib/common/functions.sh"

pass=0
fail=0

check() {
    if [[ $2 -eq 0 ]]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf '  FAIL  %s: %s\n' "$scenario" "$1"
    fi
}

work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT

error_log="$work/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$functions" >/dev/null 2>&1
declare -F backupDB offerRevert >/dev/null \
    || { echo "FAIL: no backupDB or offerRevert in lib/common/functions.sh" >&2; exit 1; }

# --- the outside world -------------------------------------------------------
sqlclient=sqlstub
sqldump=dumpstub
sqlstub() { echo hosts; }
dumpstub() { : > "$work/dumped"; echo "-- dump"; }
repoGit() { echo 2222222; }
schemaStateInDB() { echo 284; }

version="1.8.0-test"
DB_name=fog
DB_user=fogmaster
DB_password=secret
DB_external=no
sqloptionsuser=" -s --user=fogmaster"
fogprogramdir="$work/opt"
mkdir -p "$fogprogramdir"
echo "FOG_last_good_commit='1111111'" > "$fogprogramdir/.fogsettings"

# Relative words of a split path land in the current folder, so run in one that
# is empty.
runBackup() {
    rm -rf "$work/cwd" "$work/dumped"
    mkdir -p "$work/cwd"
    fogPreUpgradeDump=""
    cd "$work/cwd" || exit 1
    # Not in $( ): offerRevert() reads fogPreUpgradeDump, which this sets.
    backupDB > "$work/out" 2>&1 < /dev/null
    cd "$work" || exit 1
    out=$(<"$work/out")
}

odd="a b'c\"d\$HOME"

# --- backupDB() --------------------------------------------------------------
for name in plain "$odd"; do
    scenario="backupDB, folder '$name'"
    box="$work/box"
    rm -rf "$box"
    mkdir "$box"
    DB_backup_path="$box/$name"
    autoaccept=yes
    runBackup
    [[ $out == *"Done"* && $out != *"Failed"* ]]
    check "the step is done" $?
    [[ -d $DB_backup_path/fogDBbackups && $(stat -c %a "$DB_backup_path/fogDBbackups" 2>/dev/null) == 700 ]]
    check "the folder for the dump exists, for root only" $?
    [[ $(ls -A "$box") == "$name" && -z $(ls -A "$work/cwd") ]]
    check "no other folder is made" $?
    [[ -n $fogPreUpgradeDump && $(cat "$fogPreUpgradeDump" 2>/dev/null) == "-- dump" \
        && $fogPreUpgradeDump == "$DB_backup_path/fogDBbackups/"* ]]
    check "the dump is in it" $?
done

for accept in yes ""; do
    scenario="backupDB, the folder cannot be made, autoaccept '$accept'"
    rm -rf "$box"
    mkdir "$box"
    # A file where the folder has to go. Permission bits would not stop root.
    : > "$box/$odd"
    DB_backup_path="$box/$odd"
    autoaccept=$accept
    : > "$error_log"
    runBackup
    [[ $out == *"Failed"* && $out != *"Done"* && $out != *"Skipped"* ]]
    check "the step fails" $?
    [[ $out == *"could not make the folder $DB_backup_path/fogDBbackups:"* ]]
    check "the message names the folder" $?
    [[ $(<"$error_log") == *"could not make the folder $DB_backup_path/fogDBbackups:"* ]]
    check "the error log names it too" $?
    [[ ! -e $work/dumped && -z $fogPreUpgradeDump ]]
    check "no dump is tried, and none is offered later" $?
done

scenario="backupDB, a database with no tables"
sqlstub() { :; }
rm -rf "$box"
mkdir "$box"
DB_backup_path="$box/$odd"
runBackup
[[ $out == *"Skipped"* && $out != *"Failed"* && -z $(ls -A "$box") ]]
check "the step is skipped and makes no folder" $?

# --- offerRevert() -----------------------------------------------------------
# What a paste of command $1 does: each stub prints the paths it was given.
runAsPasted() {
    env -i PATH="$work/stub:$PATH" HOME=/wrong bash -c "$1" 2>&1
}
mkdir "$work/stub"
printf '#!/bin/bash\nprintf "%%s\\n" "$2"\n' > "$work/stub/git"
printf '#!/bin/bash\ncat\n' > "$work/stub/sqlstub"
chmod +x "$work/stub/git" "$work/stub/sqlstub"

fogPreUpgradeSchema=270
for name in plain "$odd"; do
    scenario="offerRevert, folder '$name'"
    rm -rf "$box"
    FOG_git_path="$box/$name/repo"
    fogPreUpgradeDump="$box/$name/fogDBbackups/fog_sql_1.sql"
    mkdir -p "$FOG_git_path/.git" "$FOG_git_path/bin" "${fogPreUpgradeDump%/*}"
    echo "the right dump" > "$fogPreUpgradeDump"
    printf '#!/bin/bash\npwd\n' > "$FOG_git_path/bin/installfog.sh"
    printf '#!/bin/bash\npwd\nprintf "%%s\\n" "$3"\n' > "$FOG_git_path/bin/revertupdate.sh"
    chmod +x "$FOG_git_path/bin/"*.sh
    out=$(offerRevert 1)

    checkout=$(sed -n 's/^ |     \(git -C .*\)/\1/p' <<< "$out")
    install=$(sed -n 's/^ |     \(cd .*installfog\.sh\)$/\1/p' <<< "$out")
    restore=$(sed -n 's/^ |     \(cd .*revertupdate\.sh .*\)/\1/p' <<< "$out")
    byhand=$(sed -n 's/^ | or by hand:  \(.*\)/\1/p' <<< "$out")
    for cmd in checkout install restore byhand; do
        [[ -n ${!cmd} ]] && bash -n <<< "${!cmd}" 2>/dev/null
        check "the $cmd command is printed and parses" $?
    done
    [[ $(runAsPasted "$checkout") == "$FOG_git_path" ]]
    check "the checkout command gives git the right folder" $?
    [[ $(runAsPasted "$install") == "$FOG_git_path/bin" ]]
    check "the installer runs in the right folder" $?
    [[ $(runAsPasted "$restore") == "$FOG_git_path/bin"$'\n'"$fogPreUpgradeDump" ]]
    check "revertupdate.sh gets the right dump" $?
    [[ $(runAsPasted "$byhand") == "the right dump" ]]
    check "the command by hand reads the right dump" $?
    [[ $name == plain ]] || continue
    [[ $checkout == "git -C $FOG_git_path checkout --detach 1111111" \
        && $install == "cd $FOG_git_path/bin && ./installfog.sh" \
        && $restore == "cd $FOG_git_path/bin && ./revertupdate.sh --checkout --restore-db $fogPreUpgradeDump" \
        && $byhand == "sqlstub -u fogmaster -p fog < $fogPreUpgradeDump" ]]
    check "a plain path is printed without quoting" $?
done

# --- bin/revertfog.sh --------------------------------------------------------
# The loop that writes the pre-1.6 keys, from the script itself. The whole
# script needs root and a database.
scenario="revertfog.sh, the keys for 1.5"
loop=$(awk '/^ +for pair in \\$/ { grab = 1 } grab { print } grab && /^ +done$/ { exit }' "$root/bin/revertfog.sh")
[[ $loop == *"backupPath=DB_backup_path"* ]]
check "the loop is found" $?
DB_backup_path="/srv/$odd"
eval "$loop" > "$work/keys"
bash -n "$work/keys" 2>/dev/null
check "the file parses" $?
got=$(bash -c '. "$1"; printf "%s" "$backupPath"' _ "$work/keys" 2>/dev/null)
[[ $got == "$DB_backup_path" ]]
check "backupPath reads back as the same path" $?

echo "backup path special chars: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
