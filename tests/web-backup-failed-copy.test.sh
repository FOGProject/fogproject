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
# A second run after a stopped one is tested to the last line of
# configureHttpd(). It used to delete the only good copy: the backup of the
# stopped run has the same name, and the web folder is half built by then.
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
work=$(mktemp -d) || exit 1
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
# offerRevert() runs on exit, as in installfog.sh. The checkout has moved since
# the last good install, so it names the older installer unless it is told not
# to.
repoGit() { echo 2222222; }
schemaStateInDB() { :; }
# The storage account owns service/ipxe on a server. Here one user owns all. The
# account reaches the copies in $fogprogramdir only when others may enter it.
_asSvc() {
    [[ $* != *"$fogprogramdir"/* || $(stat -c %A "$fogprogramdir") == *x ]] || return 1
    "$@"
}
# The only query of the steps below: the name of the iPXE background. The last
# argument is the database, and the account of this server can read only
# $readabledb.
DB_name=fog
sqlclient=sqlstub
sqlstub() {
    if [[ ${*: -1} != "$readabledb" ]]; then
        echo "ERROR 1044 (42000): Access denied to database '${*: -1}'" >&2
        return 1
    fi
    echo "$bgsetting"
}

# The web steps of the two install paths, in the order of installfog.sh.
steps() {
    sed 's/#.*//' "$root/bin/installfog.sh" | awk -v path="$1" '
        NF != 1 { next }
        $1 == "configureMySql" { full = 1 }
        (path == "full") != (full == 1) { next }
        $1 ~ /^(backupReports|backupPreservedCustomizations|configure(Min)?Httpd|installFOGServices|restoreReports|updateDB|configureTFTPandPXE|restorePreservedCustomizations|_finishWebBackup)$/ { print $1 }'
}
fullsteps=$(steps full)
nodesteps=$(steps node)

version="1.8.0-test"
marker=".fog-web-incomplete"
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
    failssl=""
    failservices=""
    faildb=""
    failtftp=""
    full=""
    bgsetting=bg.png
    nodereads=fog_node
    customizationsDir=""
    apachelogdir="$box"
    apacheerrlog="$box"
    apacheacclog="$box"
    FOG_git_path="$box/repo"
    mkdir -p "$WEB_docroot" "$box/backups" "$box/bin" "$fogprogramdir/cache" "$FOG_git_path/.git" \
        "$webdirsrc/lib/plugins/hostext" "$webdirsrc/management/other" "$webdirsrc/commons"
    echo "FOG_last_good_commit='1111111'" > "$fogprogramdir/.fogsettings"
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
# Runs the step. $failcp is how a copy fails: "once" and "half" are the backup
# copy, "new" is the copy of the new files, which stops the installer after the
# web folder is gone, "other" is the copy of the admin's files from the backup,
# "reports" is the copy of the admin's reports back into the web folder,
# "reportsaside" is the copy out of it, and "custom" is the copy of the admin's
# iPXE background back into it. $failmv is a pattern for the
# "source > destination" of the rename that fails. $seen is what
# bin/revertfog.sh would list as a backup while the copy runs. With $full all
# web steps of a full server run, or those of a storage node when it is "node".
# $failssl then stops them at createSSLCA, the last step that reads the backup,
# $failservices at installFOGServices, before restoreReports, $faildb at
# updateDB, and $failtftp at configureTFTPandPXE, the step before
# restorePreservedCustomizations on both paths.
run() {
    # A full server reads its own database. A storage node reads $nodereads.
    FOG_install_type=N
    readabledb=$DB_name
    [[ $full == node ]] && FOG_install_type=S && readabledb=$nodereads
    seen="$work/seen"
    : > "$seen"
    rm -f "$work/marked-at-ssl"
    out=$(
        trap 'offerRevert $?' EXIT
        if [[ -n $full ]]; then
            systemctl() { return 0; }
            writeFogConfig() { : > "$1"; }
            downloadfiles() { :; }
            createSSLCA() {
                [[ -f $backup/$marker ]] && : > "$work/marked-at-ssl"
                [[ -z $failssl ]] || exit 1
            }
            installFOGServices() { [[ -z $failservices ]] || exit 1; }
            updateDB() { [[ -z $faildb ]] || exit 1; }
            configureTFTPandPXE() { [[ -z $failtftp ]] || exit 1; }
            _warnPhpUploadOverrides() { :; }
            _phpScanDir() { :; }
            chown() { :; }
            if [[ $failcp == legacy ]]; then
                _svcCopyOut() { [[ $1 != */refind.conf ]] && command cp "$1" "$2"; }
            fi
            # The step links the web folder into a real /var/www.
            ln() { [[ ${*: -1} == /var/www/* ]] || command ln "$@"; }
        fi
        cp() {
            if [[ $failcp == new && $2 == "$webdirsrc"/* ]]; then
                command cp "$webdirsrc/index.php" "$webdirdest/"
                return 1
            fi
            [[ $failcp == other && $2 == */management/other/* ]] && return 1
            [[ $failcp == reports && $2 == ../rpttmp/. ]] && return 1
            [[ $failcp == reportsaside && $3 == ../rpttmp/ ]] && return 1
            [[ $failcp == custom && $2 == */ipxe-bg/bg.png ]] && return 1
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
        exec 2>&1
        if [[ -n $full ]]; then
            # The report steps use ../rpttmp.
            cd "$box/bin" || exit 1
            [[ $full == node ]] && list=$nodesteps || list=$fullsteps
            for step in $list; do
                $step
            done
        else
            configureHttpd
        fi
    )
    rc=$?
}
holds() { [[ $(cat "$1/index.php" 2>/dev/null) == "$2" ]]; }
entries() { find "$DB_backup_path" -mindepth 1 -maxdepth 1 | wc -l; }
# The backup under the dated name that a kept backup of release $1 gets.
dated() { find "${DB_backup_path%/}" -maxdepth 1 -name "fog_web_${1:-$version}_*.BACKUP"; }
unmarked() { [[ -d $1 && -z $(find "$1" -name "$marker") ]]; }
# The installer names $1 as the kept backup of a stopped run, once, after the
# result of the backup step.
named() {
    [[ $(grep -c "An earlier run of the installer did not finish" <<< "$out") -eq 1 \
        && $(grep -cF "     $1 (" <<< "$out") -eq 1 \
        && $out == *"Backing up old data"*"$2"*"An earlier run"*"$1"*"a logo or a report, can be only there."* ]]
}

# The installer stopped, said so, and left the web folder $1 alone.
stopped() {
    [[ $rc -ne 0 && $rc -ne 42 ]]
    check "the installer stops (exit $rc)" $?
    holds "$1" live && [[ -f $1/management/other/logo.png && -d $1/lib/plugins/accesscontrol ]]
    check "the web folder stays as it is" $?
    # With the dots: a random folder name in the message can hold "OK".
    [[ $out == *"Backing up old data"*"Failed!"* && $out != *"Backing up old data"*"...OK"* ]]
    check "the step is reported as failed, not as OK" $?
    [[ $out == *"Web folder: $1"* && $out == *"$backup"* ]]
    check "the message names both folders" $?
    [[ $out == *"Free disk space, or fix the error above, then run the installer again."* ]]
    check "the message says what to do" $?
    [[ $out == *"-B <folder> (--backuppath)"* ]]
    check "the message names the option for another disk" $?
    [[ $out == *"The web service, PHP-FPM and the FOG"*"services are stopped."* ]]
    check "the message says what is stopped" $?
    [[ $out != *"checkout --detach"* && $out != *"already"*"restored by this run"* ]]
    check "an older installer is not offered" $?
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
[[ $out != *"left these folders"* && $out != *"could not be moved back"* ]]
check "the message names no folder that is not there" $?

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
[[ $out == *"FOG does not delete them:"*"$box/backups/fog_web_${version}.partial.other0"* ]]
check "the message names the folder of the other run" $?

# --- -X does not go on past a failed backup ----------------------------------
reset "copy fails under -X"
mkweb "$webdirdest" live
exitFail=1
failcp=half
run
stopped "$webdirdest"

# --- the backup folder is gone since the last run ----------------------------
reset "the backup folder does not exist"
mkweb "$webdirdest" live
rm -rf "$box/backups"
run
[[ $rc -eq 42 && $out == *"Backing up old data"*"...OK"* ]]
check "the installer makes it and goes on" $?
holds "$backup" live && holds "$webdirdest" new
check "the web folder is backed up and replaced" $?

reset "the backup folder cannot be made"
mkweb "$webdirdest" live
echo file > "$box/file"
DB_backup_path="$box/file/backups/"
backup="$box/file/backups/fog_web_${version}.BACKUP"
run
stopped "$webdirdest"
# GNU and uutils (Ubuntu 26.04) word the rest differently.
[[ $out == *"Error:      mkdir: "* ]]
check "the message shows the error" $?

# --- the marker cannot be written --------------------------------------------
reset "the marker cannot be written"
mkweb "$webdirdest" live
mkweb "$backup" earlier
webbackupmarker="no-folder/marker"
run
webbackupmarker="$marker"
stopped "$webdirdest"
holds "$backup" earlier && [[ $(entries) -eq 1 ]]
check "the earlier backup stays" $?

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
[[ $out == *"could not be moved back"*"$(echo "$box/backups/fog_web_${version}.partial."*/earlier)"* \
    && $out != *"left these folders"* ]]
check "the message says where it is" $?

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

# --- a second run after a run that stopped with the web folder half built ----
for dir in "backups" "my backups"; do
    for oldcopy in no yes; do
        reset "second run, folder '$dir', --oldcopy $oldcopy"
        DB_backup_path="$box/$dir/"
        backup="$box/$dir/fog_web_${version}.BACKUP"
        mkdir -p "$DB_backup_path"
        FOG_copy_back_old=$oldcopy
        full=1
        mkweb "$webdirdest" live
        failcp=new
        run
        [[ $rc -eq 1 && ! -e $webdirdest/lib/plugins/hostext ]] || [[ $rc -eq 1 && $oldcopy == yes ]]
        check "run 1 stops after the web folder is gone (exit $rc)" $?
        [[ $out == *"checkout --detach 1111111"* ]]
        check "a stop for another reason still offers the older commit" $?
        holds "$backup" live && [[ -f $backup/$marker ]]
        check "its backup is good and has the marker" $?
        failcp=""
        run
        [[ $rc -eq 0 ]]
        check "run 2 is complete (exit $rc)" $?
        good=$(dated)
        holds "$good" live && [[ -f $good/management/other/logo.png && $(entries) -eq 2 ]]
        check "run 2 keeps the good copy under a dated name" $?
        named "$good" "...OK"
        check "run 2 says where the good copy is" $?
        unmarked "$backup" && unmarked "$good" && unmarked "$webdirdest"
        check "no marker is left in the two backups, nor in the web folder" $?
        run
        [[ $rc -eq 0 && $(dated) == "$good" && $(entries) -eq 2 ]] && holds "$good" live
        check "run 3 replaces the backup of run 2 and keeps the good copy" $?
        [[ $out != *"An earlier run"* ]]
        check "run 3 does not name it again" $?

        reset "one complete run, folder '$dir', --oldcopy $oldcopy"
        DB_backup_path="$box/$dir/"
        backup="$box/$dir/fog_web_${version}.BACKUP"
        mkdir -p "$DB_backup_path"
        FOG_copy_back_old=$oldcopy
        full=1
        mkweb "$webdirdest" live
        echo live > "$webdirdest/management/other/my logo.png"
        run
        [[ $rc -eq 0 && -f $work/marked-at-ssl ]]
        check "the marker is there until createSSLCA has read the backup (exit $rc)" $?
        holds "$backup" live && unmarked "$backup" && unmarked "$webdirdest"
        check "the marker is gone after the run, and never in the web folder" $?
        [[ -f $webdirdest/management/other/logo.png && -f "$webdirdest/management/other/my logo.png" ]]
        check "the admin's files are restored" $?
        [[ $oldcopy == no || -d $webdirdest/lib/plugins/mycompanytool ]]
        check "--oldcopy copies the old web folder back" $?
        [[ $out != *"An earlier run"* ]]
        check "a normal run names no kept backup" $?
    done
done

reset "a stop at the last step that reads the backup"
mkweb "$webdirdest" live
full=1
failssl=1
run
[[ $rc -eq 1 && -f $backup/$marker ]]
check "the marker stays" $?

reset "an admin's file cannot be restored"
mkweb "$webdirdest" live
full=1
failcp=other
run
[[ $rc -eq 0 && -f $backup/$marker ]]
check "the marker stays, so the next run keeps the backup" $?

# --- the admin's reports, which restoreReports() puts back -------------------
reset "a stop before the reports are restored"
mkweb "$webdirdest" live
mkdir -p "$webdirdest/management/reports"
echo mine > "$webdirdest/management/reports/my.report.php"
full=1
failservices=1
run
[[ $rc -eq 1 && ! -e $webdirdest/management/reports/my.report.php && -f $backup/$marker ]]
check "run 1 stops without the report, and its backup keeps the marker (exit $rc)" $?
failservices=""
run
[[ $(cat "$(dated)/management/reports/my.report.php" 2>/dev/null) == mine ]]
check "after run 2 the report is still in the kept backup" $?
named "$(dated)" "...OK"
check "run 2 says where that is" $?
[[ $rc -eq 0 ]] && unmarked "$backup"
check "run 2 is complete (exit $rc)" $?

reset "the reports cannot be restored"
mkweb "$webdirdest" live
mkdir -p "$webdirdest/management/reports"
echo mine > "$webdirdest/management/reports/my.report.php"
full=1
failcp=reports
run
[[ $rc -eq 0 && $out == *"some reports could not be restored"* && -f $backup/$marker ]]
check "the installer goes on and the marker stays (exit $rc)" $?

reset "the reports cannot be copied aside"
mkweb "$webdirdest" live
mkdir -p "$webdirdest/management/reports"
echo mine > "$webdirdest/management/reports/my.report.php"
full=1
failcp=reportsaside
run
[[ $rc -eq 0 && $out == *"some reports could not be copied, look in $backup"* ]]
check "the installer goes on and names the backup (exit $rc)" $?
[[ -f $backup/$marker && $(cat "$backup/management/reports/my.report.php") == mine ]]
check "the backup holds the report and keeps the marker" $?
failcp=""
run
[[ $rc -eq 0 && $(cat "$(dated)/management/reports/my.report.php" 2>/dev/null) == mine ]]
check "the next run keeps that backup (exit $rc)" $?

for path in 1 node; do
    reset "the reports are restored, path '$path'"
    mkweb "$webdirdest" live
    mkdir -p "$webdirdest/management/reports"
    echo mine > "$webdirdest/management/reports/my.report.php"
    full=$path
    run
    [[ $rc -eq 0 && -f $webdirdest/management/reports/my.report.php ]] && unmarked "$backup"
    check "the report is back and the marker is gone (exit $rc)" $?
done

# --- the admin's iPXE files, which restorePreservedCustomizations() puts back -
# A web folder with the admin's own iPXE files, and a release that ships another
# background and another refind.conf. $1 is the install path, as in $full.
mkcustom() {
    local ipxe="$webdirdest/service/ipxe"
    mkweb "$webdirdest" live
    mkdir -p "$ipxe" "$webdirsrc/service/ipxe"
    echo mine | tee "$ipxe/bg.png" "$ipxe/refind.conf" "$ipxe/mykernel" "$ipxe/myinit.xz" > /dev/null
    echo stock | tee "$webdirsrc/service/ipxe/bg.png" "$webdirsrc/service/ipxe/refind.conf" > /dev/null
    full=${1:-1}
}
# Each file of $2... in the web folder $1 holds the admin's bytes.
mine() {
    local f
    for f in "${@:2}"; do
        [[ $(cat "$1/service/ipxe/$f" 2>/dev/null) == mine ]] || return 1
    done
}
for path in 1 node; do
    reset "a stop before the customizations are restored, path '$path'"
    mkcustom $path
    failtftp=1
    run
    [[ $rc -eq 1 && $(cat "$webdirdest/service/ipxe/bg.png") == stock && -f $backup/$marker ]]
    check "run 1 stops without the background, and its backup keeps the marker (exit $rc)" $?
    failtftp=""
    run
    [[ $rc -eq 0 ]] && mine "$(dated)" bg.png refind.conf mykernel myinit.xz
    check "after run 2 the files are still in the kept backup (exit $rc)" $?
    named "$(dated)" "...OK"
    check "run 2 says where that is" $?

    reset "the customizations are restored, path '$path'"
    mkcustom $path
    run
    [[ $rc -eq 0 ]] && mine "$webdirdest" bg.png
    check "the background is back (exit $rc)" $?
    mine "$webdirdest" refind.conf
    check "refind.conf is back" $?
    mine "$webdirdest" mykernel myinit.xz
    check "the kernel and the init are back" $?
    unmarked "$backup"
    check "the marker is gone" $?
done

reset "a stop at the schema update"
mkcustom
faildb=1
run
[[ $rc -eq 1 && -f $backup/$marker ]]
check "the marker stays (exit $rc)" $?

# --- what a storage node does not have ---------------------------------------
# The setting names a file that FOG ships too, so no other step brings it back.
mkrenamed() {
    mkcustom node
    bgsetting=bgdark.png
    echo mine > "$webdirdest/service/ipxe/bgdark.png"
    echo stock > "$webdirsrc/service/ipxe/bgdark.png"
}
# The main server of a node that reads "fog" has not built the views yet.
for reads in fog_node fog; do
    reset "a node reads the name of the background from the database '$reads'"
    mkrenamed
    nodereads=$reads
    run
    [[ $rc -eq 0 ]] && mine "$webdirdest" bgdark.png && unmarked "$backup"
    check "that background is back (exit $rc)" $?
done

reset "a node cannot read the name of the background"
mkcustom node
nodereads=""
run
[[ $rc -eq 0 ]] && mine "$webdirdest" bg.png refind.conf
check "the default background is back and the install goes on (exit $rc)" $?
[[ -f $backup/$marker && $out == *"some optional files could not be backed up, look in $backup"* ]]
check "the backup keeps the marker, because another file can be the background" $?

for path in 1 node; do
    reset "a planted link in the kernel snapshot, path '$path'"
    mkcustom $path
    echo secret > "$box/victim"
    chmod 0600 "$box/victim"
    ln -s "$box/victim" "$webdirdest/service/ipxe/planted"
    run
    [[ -L $fogprogramdir/customizations/kernel-backups/gen-1/planted ]]
    check "run 1 stores the link" $?
    # The same bytes, so the snapshot is not rotated, and an open mode.
    rm -f "$webdirdest/service/ipxe/planted"
    echo secret > "$webdirdest/service/ipxe/planted"
    chmod 0666 "$webdirdest/service/ipxe/planted"
    run
    [[ $rc -eq 0 && $(stat -c %a "$box/victim") == 600 ]]
    check "run 2 does not write through it (exit $rc)" $?
done

reset "a node whose program folder is closed to the storage account"
mkcustom node
chmod 0750 "$fogprogramdir"
run
[[ $rc -eq 0 ]] && mine "$webdirdest" bg.png refind.conf mykernel && unmarked "$backup"
check "the files are back (exit $rc)" $?

reset "a node with no iPXE folder"
mkweb "$webdirdest" live
full=node
run
[[ $rc -eq 0 && $out != *"Failed"* ]] && unmarked "$backup"
check "the install goes on (exit $rc)" $?

for reads in fog_node ""; do
    reset "the first install of a node that reads the database '$reads'"
    full=node
    nodereads=$reads
    run
    [[ $rc -eq 0 && $out != *"Failed"* && $out != *"could not be backed up"* ]]
    check "the install goes on and names no backup (exit $rc)" $?
done

reset "a customization cannot be restored"
mkcustom
mkweb "$box/backups/fog_web_1.7.9_20260101_000000.BACKUP" older 1.7.9
: > "$box/backups/fog_web_1.7.9_20260101_000000.BACKUP/$marker"
failcp=custom
run
[[ $rc -eq 0 && $out == *"could not be restored to"* ]]
check "the installer goes on (exit $rc)" $?
[[ -f $backup/$marker && -f $box/backups/fog_web_1.7.9_20260101_000000.BACKUP/$marker ]]
check "all markers stay" $?

reset "an optional iPXE file cannot be copied aside"
mkcustom
failcp=legacy
run
[[ $rc -eq 0 && $out == *"some optional files could not be backed up, look in $backup"* ]]
check "the installer goes on and names the backup (exit $rc)" $?
[[ -f $backup/$marker && $(cat "$backup/service/ipxe/refind.conf") == mine ]]
check "the backup holds the file and keeps the marker" $?

# On both paths the marker is removed directly after the last restore.
scenario="bin/installfog.sh"
[[ $(echo $nodesteps) == "backupReports backupPreservedCustomizations configureMinHttpd restoreReports configureTFTPandPXE restorePreservedCustomizations _finishWebBackup installFOGServices" ]]
check "a storage node removes the marker after restorePreservedCustomizations" $?
[[ $(echo $fullsteps) == "backupReports backupPreservedCustomizations configureHttpd installFOGServices restoreReports updateDB configureTFTPandPXE restorePreservedCustomizations _finishWebBackup" ]]
check "a full server removes the marker after restorePreservedCustomizations" $?
before=$(sed 's/#.*//' "$root/bin/installfog.sh" | awk 'NF { if ($1 == "_finishWebBackup") print last; last = $1 }')
[[ $(echo $before) == "restorePreservedCustomizations restorePreservedCustomizations" ]]
check "nothing is between the two" $?

# --- more than one stopped run -----------------------------------------------
reset "an upgrade from 1.7.9 stops twice, then the older installer runs"
mkweb "$webdirdest" live 1.7.9
full=1
failcp=new
run
run
[[ $rc -eq 1 && $out == *"checkout --detach 1111111"* ]]
check "run 2 stops and names the older installer (exit $rc)" $?
# What the 1.7.9 installer does first.
rm -rf "$box/backups/fog_web_1.7.9.BACKUP"
holds "$(dated 1.7.9)" live && [[ $(cat "$(dated 1.7.9)/management/other/logo.png") == live ]]
check "the logo survives the older installer" $?

reset "two stopped runs, then two complete ones"
mkweb "$webdirdest" live 1.7.9
full=1
failcp=new
run
run
failcp=""
run
first=$(dated 1.7.9)
second=$(dated)
[[ -f $first/$webbackupkept && -f $second/$webbackupkept && ! -e $backup/$webbackupkept && ! -e $webdirdest/$webbackupkept ]]
check "run 3 marks both as kept, so 1.9 never removes them" $?
[[ $rc -eq 0 && -d $first && -d $second && $(entries) -eq 3 ]]
check "run 3 is complete and keeps both backups (exit $rc)" $?
named "$first" "...OK" && named "$second" "...OK"
check "run 3 names both, under one heading" $?
unmarked "$first" && unmarked "$second" && unmarked "$backup"
check "run 3 removes all markers" $?
[[ -f $first/$webbackupkept && -f $second/$webbackupkept && ! -e $backup/$webbackupkept && ! -e $webdirdest/$webbackupkept ]]
check "run 3 marks both as kept, so no install removes them" $?
run
[[ $rc -eq 0 && $out != *"An earlier run"* && -d $first && -d $second ]]
check "run 4 names nothing and deletes neither" $?
# bin/revertfog.sh picks the newest backup by the date of the folder.
touch -d '2026-01-01 00:00:00' "$first"
mv "$first/$webbackupkept" "$first/$marker" && touch -d '2026-01-01 00:00:00' "$first"
webrestorefailed="" asidefailed="" _finishWebBackup
[[ -f $first/$webbackupkept && $(date -r "$first" +%Y%m%d) == 20260101 ]]
check "the new mark does not change the date of the backup" $?

reset "a stopped run of one build, a complete one of the next, then the first again"
mkweb "$webdirdest" live 1.8.1.289
full=1
oldversion=$version
build() {
    version=$1
    backup="$box/backups/fog_web_$1.BACKUP"
    printf "define('FOG_VERSION', '%s');\n" "$1" > "$webdirsrc/commons/version.php"
}
build 1.8.1.289
failcp=new
run
failcp=""
build 1.8.1.290
run
kept=$(dated 1.8.1.289)
[[ $rc -eq 0 ]] && named "$kept" "...OK" && unmarked "$kept"
check "the next build gives the kept backup a dated name and says so (exit $rc)" $?
build 1.8.1.289
run
[[ $rc -eq 0 && -d $kept && $(cat "$kept/management/other/logo.png") == live ]]
check "the first build does not replace it (exit $rc)" $?
build "$oldversion"

reset "two backups set aside in one second"
mkweb "$webdirdest" live
mkweb "$backup" earlier
: > "$backup/$marker"
date() { [[ -e $box/called ]] && command date "$@" || { : > "$box/called"; echo 20260101_000000; }; }
mkweb "$box/backups/fog_web_${version}_20260101_000000.BACKUP" older
run
unset -f date
holds "$box/backups/fog_web_${version}_20260101_000000.BACKUP" older && [[ $(entries) -eq 3 ]]
check "each has its own name" $?

reset "a stopped run, then a full disk"
mkweb "$webdirdest" live
full=1
failcp=new
run
failcp=half
run
[[ $rc -eq 1 && -f $backup/$marker ]] && named "$backup" "Failed!"
check "run 2 stops and names the marked backup (exit $rc)" $?
[[ $out == *"An earlier run"*"-B <folder> (--backuppath)"* ]]
check "it does so before the advice to use another folder" $?

reset "no web folder, with the backup of a stopped run"
mkweb "$backup" earlier
: > "$backup/$marker"
run
[[ $rc -eq 42 && $(entries) -eq 1 ]] && holds "$(dated)" earlier && named "$(dated)" "...Skipped"
check "it is kept, and the installer says where" $?

reset "the new copy cannot take the name of a marked backup"
mkweb "$webdirdest" live
mkweb "$backup" earlier
: > "$backup/$marker"
failmv="*/new > *.BACKUP"
run
stopped "$webdirdest"
holds "$backup" earlier && [[ -f $backup/$marker && $(entries) -eq 1 ]] && named "$backup" "Failed!"
check "the marked backup has its name back, and the message names it" $?

reset "a link with the name of the marker in the web folder"
mkweb "$webdirdest" live
echo victim > "$box/victim"
ln -s "$box/victim" "$webdirdest/$marker"
full=1
run
[[ $rc -eq 0 && $(cat "$box/victim") == victim ]]
check "the target of the link is not written" $?
unmarked "$backup" && unmarked "$webdirdest"
check "the link does not stay" $?

reset "a marked backup of another release"
mkweb "$webdirdest" live
mkweb "$backup" other 1.7.9
: > "$backup/$marker"
run
holds "$(dated 1.7.9)" other && holds "$backup" live && [[ ! -e $box/backups/fog_web_1.7.9.BACKUP ]]
check "it is renamed after its own version, always with a date" $?
named "$(dated 1.7.9)" "...OK"
check "the installer says where it is" $?

echo "web backup failed copy: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
