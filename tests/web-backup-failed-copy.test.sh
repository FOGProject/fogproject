#!/bin/bash
#
# A web folder that cannot be backed up is not deleted (#3824).
#
#   tests/web-backup-failed-copy.test.sh
#
# configureHttpd() copied the live web folder to fog_web_<ver>.BACKUP, ignored
# the result, and then removed the live folder. On a full disk that deleted the
# only good copy, and the step still printed "OK".
#
# The real configureHttpd() runs here, from its first line to the step that
# writes the config file, against stub folders. Only the outside world is a
# stub: the service manager, and the cp or mv that has to fail. So the order of
# the copy, the renames and the removals is the installer's own.
#
# No root, no network, no FOG install.
#
# Usage: bash tests/web-backup-failed-copy.test.sh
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

# The mode of the backup is one of the checks, and cp applies the umask to it.
umask 022
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

error_log="$work/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$functions" >/dev/null 2>&1
declare -F configureHttpd >/dev/null || { echo "FAIL: no configureHttpd in lib/common/functions.sh" >&2; exit 1; }

# --- the outside world -------------------------------------------------------
systemctl() { return 3; }
_ensureCustomizationsTree() { :; }
# A step after the plugin notice, --oldcopy and management/other, which read the
# backup. Exit 42 says that the installer went on past the backup.
writeFogConfig() { exit 42; }

version="1.8.0-test"
systemctl=yes
WEB_server_engine=httpd
FOG_install_lang=no

# A fresh server for each scenario.
reset() {
    scenario="$1"
    rm -rf "$work/box"
    box="$work/box"
    WEB_docroot="$box/html/"
    WEB_root="/fog/"
    webdirdest="${WEB_docroot}fog/"
    webdirsrc="$box/src"
    fogprogramdir="$box/opt"
    DB_backup_path="$box/backups/"
    phpini="$box/php.ini"
    backup="$box/backups/fog_web_${version}.BACKUP"
    FOG_os_id=1
    FOG_copy_back_old=no
    exitFail=""
    failcp=""
    failmv=""
    mkdir -p "$WEB_docroot" "$box/backups" "$fogprogramdir/cache" \
        "$webdirsrc/lib/plugins/hostext" "$webdirsrc/management/other" "$webdirsrc/commons"
    echo new > "$webdirsrc/index.php"
    echo "max_input_vars = 1000" > "$phpini"
}
# A web folder at $1 whose files hold $2.
mkweb() {
    mkdir -p "$1/management/other" "$1/lib/plugins/hostext" "$1/commons" \
        "$1/lib/plugins/mycompanytool" "$1/lib/plugins/accesscontrol"
    echo "$2" > "$1/index.php"
    echo "$2" > "$1/management/other/logo.png"
    printf "define('FOG_VERSION', '%s');\n" "${3:-$version}" > "$1/commons/version.php"
}
# Runs the step. $failcp is how the backup copy fails, $failmv is a pattern for
# the "source > destination" of the rename that fails. $seen is what
# bin/revertfog.sh would list as a backup while the copy runs.
run() {
    seen="$work/seen"
    : > "$seen"
    out=$(
        cp() {
            if [[ $1 != -RT ]]; then
                command cp "$@"
                return
            fi
            find "$box/backups" -maxdepth 1 -name 'fog_web_*.BACKUP' > "$seen"
            case $failcp in
                once)
                    echo "cp: cannot create directory '$3': No space left on device" >&2
                    return 1
                    ;;
                half)
                    mkdir -p "$3"
                    command cp "$2/index.php" "$3/index.php"
                    echo "cp: error writing '$3/first': No space left on device" >&2
                    echo "cp: error writing '$3/last': No space left on device" >&2
                    return 1
                    ;;
            esac
            command cp "$@"
        }
        mv() {
            # shellcheck disable=SC2053
            if [[ -n $failmv && "$1 > $2" == $failmv ]]; then
                echo "mv: cannot move '$1' to '$2': Input/output error" >&2
                return 1
            fi
            command mv "$@"
        }
        configureHttpd 2>&1
    )
    rc=$?
}
holds() { [[ $(cat "$1/index.php" 2>/dev/null) == "$2" ]]; }
entries() { find "$box/backups" -mindepth 1 -maxdepth 1 | wc -l; }

# The installer stopped, said so, and left the web folder $1 alone.
stopped() {
    [[ $rc -ne 0 && $rc -ne 42 ]]
    check "the installer stops (exit $rc)" $?
    holds "$1" live && [[ -f $1/management/other/logo.png && -d $1/lib/plugins/accesscontrol ]]
    check "the web folder stays as it is" $?
    [[ $out == *"Backing up old data"*"Failed!"* && $out != *"Backing up old data"*"OK"* ]]
    check "the step is reported as failed, not as OK" $?
    [[ $out == *"Web folder: $1"* && $out == *"$backup"* ]]
    check "the message names both folders" $?
    [[ $out == *"Free disk space, or fix the error above, then run the installer again."* ]]
    check "the message says what to do" $?
}

# --- the copy fails at once --------------------------------------------------
reset "copy fails at once"
mkweb "$webdirdest" live
failcp=once
run
stopped "$webdirdest"
[[ $out == *"Error:"*"cannot create directory"*"No space left on device"* ]]
check "the message shows the error" $?
[[ $(entries) -eq 0 ]]
check "nothing is left in the backup folder" $?

# --- the copy fails half way -------------------------------------------------
reset "copy fails half way"
mkweb "$webdirdest" live
failcp=half
run
stopped "$webdirdest"
[[ $out == *"Error:"*"/last'"* && $out != *"/first'"* ]]
check "the message shows only the last line of the error" $?
grep -q "/first'" "$error_log"
check "the error log has every line" $?
[[ $(entries) -eq 0 ]]
check "the incomplete copy is removed" $?

# --- the copy fails, with an earlier backup and another run's folder ---------
reset "copy fails with an earlier backup"
mkweb "$webdirdest" live
mkweb "$backup" earlier
mkdir "$box/backups/fog_web_${version}.partial.other0"
failcp=half
run
stopped "$webdirdest"
holds "$backup" earlier && [[ -f $backup/management/other/logo.png ]]
check "the earlier backup stays" $?
[[ -d "$box/backups/fog_web_${version}.partial.other0" && $(entries) -eq 2 ]]
check "only the folder of this run is removed" $?

# --- -X does not go on past a failed backup ----------------------------------
reset "copy fails under -X"
mkweb "$webdirdest" live
exitFail=1
failcp=half
run
stopped "$webdirdest"

# --- no temporary folder can be made -----------------------------------------
reset "the backup folder does not exist"
mkweb "$webdirdest" live
rm -rf "$box/backups"
run
stopped "$webdirdest"
[[ $out == *"Error:"*"No such file or directory"* ]]
check "the message shows the error" $?

# --- the rename of the new copy fails ----------------------------------------
reset "rename fails"
mkweb "$webdirdest" live
failmv="*/new > *.BACKUP"
run
stopped "$webdirdest"
[[ $(entries) -eq 0 ]]
check "the copy without a name is removed" $?

reset "rename fails with an earlier backup"
mkweb "$webdirdest" live
mkweb "$backup" earlier
failmv="*/new > *.BACKUP"
run
stopped "$webdirdest"
holds "$backup" earlier
check "the earlier backup has its name back" $?
[[ $(entries) -eq 1 ]]
check "nothing else is left in the backup folder" $?

reset "no rename works after the first one"
mkweb "$webdirdest" live
mkweb "$backup" earlier
failmv="* > *.BACKUP"
run
stopped "$webdirdest"
holds "$(echo "$box/backups/fog_web_${version}.partial."*/earlier)" earlier
check "an earlier backup that cannot go back is not deleted" $?

reset "the earlier backup cannot be moved"
mkweb "$webdirdest" live
mkweb "$backup" earlier
failmv="*.BACKUP > */earlier"
run
stopped "$webdirdest"
holds "$backup" earlier && [[ $(entries) -eq 1 ]]
check "the earlier backup stays" $?

# --- a backup of another release that cannot be renamed (GH-2000) ------------
reset "the other release cannot be set aside"
mkweb "$webdirdest" live
mkweb "$backup" other 1.7.9
failmv="* > */fog_web_1.7.9.BACKUP"
run
stopped "$webdirdest"
holds "$backup" other && [[ $(entries) -eq 1 ]]
check "the backup of the other release stays" $?

# --- the web root is a symlink: the second branch ----------------------------
for os in 1 2; do
    reset "symlinked web root, copy fails, os $os"
    FOG_os_id=$os
    mkweb "$box/elsewhere" live
    ln -s "$box/elsewhere" "${WEB_docroot}fog"
    failcp=half
    run
    stopped "$box/elsewhere"
    [[ $(readlink "${WEB_docroot}fog") == "$box/elsewhere" ]]
    check "the link stays, so the next run finds the web folder" $?
    [[ $(entries) -eq 0 ]]
    check "the incomplete copy is removed" $?
    failcp=""
    run
    holds "$backup" live && [[ $rc -eq 42 ]]
    check "the next run backs it up and goes on" $?

    reset "symlinked web root, good copy, os $os"
    FOG_os_id=$os
    mkweb "$box/elsewhere" live
    ln -s "$box/elsewhere" "${WEB_docroot}fog"
    run
    [[ $rc -eq 42 && $out == *"Backing up old data"*"...OK"* ]]
    check "the installer goes on" $?
    holds "$backup" live && holds "$box/elsewhere" live
    check "the folder is backed up and not removed" $?
    [[ ! -h ${WEB_docroot}fog ]] && holds "$webdirdest" new
    check "the link is replaced by the new web folder" $?
done

# A link to the document root is not a FOG folder, and is still not copied.
reset "the web root links to the document root"
echo site > "${WEB_docroot}index.php"
ln -s "$box/html" "${WEB_docroot}fog"
run
[[ $rc -eq 42 && $(entries) -eq 0 && $out == *"Backing up old data"*"...Skipped"* ]]
check "nothing is copied" $?
[[ $(cat "${WEB_docroot}index.php") == site ]]
check "the document root stays" $?

# --- the document root is the web folder, with a link inside it --------------
for failcp_case in half ""; do
    reset "a link inside the web folder, copy ${failcp_case:-good}"
    WEB_docroot="$box/fogsite/"
    webdirdest="${WEB_docroot}/"
    mkweb "$box/fogsite" live
    mkweb "$box/elsewhere" other
    ln -s "$box/elsewhere" "${WEB_docroot}fog"
    FOG_copy_back_old=yes
    failcp=$failcp_case
    run
    if [[ -n $failcp ]]; then
        stopped "$webdirdest"
        [[ $(readlink "${WEB_docroot}fog") == "$box/elsewhere" ]]
        check "the link stays" $?
        continue
    fi
    [[ $rc -eq 42 ]] && holds "$backup" live && holds "$webdirdest" new
    check "the web folder is backed up, not the folder behind the link" $?
    holds "${WEB_docroot}fog" new
    check "--oldcopy does not bring the old link back" $?
    holds "$box/elsewhere" other
    check "the folder behind the link stays" $?
done

# --- first install -----------------------------------------------------------
reset "first install"
run
[[ $rc -eq 42 && $out == *"Backing up old data"*"...Skipped"* ]]
check "the step is skipped and the installer goes on" $?
[[ $(entries) -eq 0 ]] && holds "$webdirdest" new
check "no backup is made, and the new web folder is laid" $?

# --- no web folder, but an earlier backup ------------------------------------
reset "no web folder, with an earlier backup"
mkweb "$backup" earlier
FOG_copy_back_old=yes
run
[[ $rc -eq 42 && $out == *"Backing up old data"*"...Skipped"* ]]
check "the step is skipped and the installer goes on" $?
holds "$(echo "$box/backups/fog_web_${version}_"*.BACKUP)" earlier && [[ $(entries) -eq 1 ]]
check "the only copy left is kept, under a dated name" $?
[[ ! -e $backup ]]
check "no later step can read it as the backup of this run" $?
[[ ! -e $webdirdest/management/other/logo.png && ! -e $webdirdest/lib/plugins/mycompanytool \
    && $out != *mycompanytool* && $out != *"Copying back"* ]]
check "nothing is restored from it" $?

for x in "" 1; do
    reset "no web folder, the earlier backup cannot be renamed, exitFail '$x'"
    mkweb "$backup" earlier
    FOG_copy_back_old=yes
    exitFail=$x
    failmv="*.BACKUP > *.BACKUP"
    run
    [[ $rc -eq 1 && $out == *"Backing up old data"*"Failed!"* && $out != *"Copying back"* ]]
    check "the installer stops and does not read it" $?
    holds "$backup" earlier
    check "it is not deleted" $?
done

reset "no web folder, with a backup of another release"
mkweb "$backup" other 1.7.9
run
holds "$box/backups/fog_web_1.7.9.BACKUP" other && [[ $rc -eq 42 && $(entries) -eq 1 ]]
check "it is renamed after its own version" $?

# --- the good case -----------------------------------------------------------
for os in 1 2; do
    reset "good copy over an earlier backup, os $os"
    FOG_os_id=$os
    mkweb "$webdirdest" live
    chmod 0750 "$webdirdest"
    mkweb "$backup" earlier
    touch "$backup/only-in-earlier"
    run
    [[ $rc -eq 42 && $out == *"Backing up old data"*"...OK"* ]]
    check "the step is reported as OK" $?
    holds "$backup" live && [[ -f $backup/management/other/logo.png && ! -e $backup/only-in-earlier ]]
    check "the backup is the new copy only" $?
    [[ $(stat -c %a "$backup") == 750 ]]
    check "the backup has the mode of the web folder" $?
    [[ $(entries) -eq 1 ]]
    check "no temporary folder is left" $?
    [[ $(cat "$seen") == "$backup" ]]
    check "the running copy does not match fog_web_*.BACKUP" $?
    holds "$webdirdest" new && [[ -f $webdirdest/management/other/logo.png ]]
    check "the new web folder has the admin's file from the backup" $?
    [[ ! -e $backup/lib/plugins/accesscontrol && $out == *"retired accesscontrol plugin"* ]]
    check "the retired plugin is removed from the backup and named" $?
    [[ -d $backup/lib/plugins/mycompanytool && $out == *"* mycompanytool"* ]]
    check "the unrecognized plugin is named" $?
done

reset "good copy with --oldcopy"
mkweb "$webdirdest" live
FOG_copy_back_old=yes
run
[[ $rc -eq 42 && -d $webdirdest/lib/plugins/mycompanytool ]]
check "the old web folder is copied back" $?

reset "good copy over a backup of another release"
mkweb "$webdirdest" live
mkweb "$backup" other 1.7.9
run
holds "$backup" live && holds "$box/backups/fog_web_1.7.9.BACKUP" other
check "both releases are kept" $?

echo "web backup failed copy: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
