#!/bin/bash
#
# A folder that the admin puts in service/ipxe survives an install (#4464).
#
#   tests/ipxe-folders-survive-upgrade.test.sh
#
# configureHttpd() deletes the web folder and lays a new one. The step before it
# saved only the plain files of service/ipxe, so a folder such as
# recovery/rescuezilla-2.6.2/ was gone after each run, with no message.
#
# The real web steps of installfog.sh run here, in its own order, on the path of
# a full server and on that of a storage node. Only the outside world is a stub:
# the service manager, the database, the downloads, the storage account, and the
# cp, mv or df that has to fail.
#
# No root, no network, no FOG install.
#
# Usage: bash tests/ipxe-folders-survive-upgrade.test.sh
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
        printf '  FAIL  %s (path %s): %s\n' "$scenario" "$path" "$1"
    fi
}

umask 022
work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT

error_log="$work/error.log"
: > "$error_log"
# shellcheck source=/dev/null
. "$functions" >/dev/null 2>&1
declare -F restorePreservedCustomizations >/dev/null \
    || { echo "FAIL: no restorePreservedCustomizations in lib/common/functions.sh" >&2; exit 1; }

# --- the outside world -------------------------------------------------------
systemctl() { return 0; }
writeFogConfig() { : > "$1"; }
downloadfiles() { :; }
createSSLCA() { :; }
installFOGServices() { :; }
updateDB() { :; }
configureTFTPandPXE() { [[ -z $stop ]] || exit 1; }
_warnPhpUploadOverrides() { :; }
_phpScanDir() { :; }
chown() { :; }
# The step links the web folder into a real /var/www.
ln() { [[ ${*: -1} == /var/www/* ]] || command ln "$@"; }
sqlclient=sqlstub
sqlstub() { echo bg.png; }
# One user owns all here. $insvc tells cp() below that the account runs it. The
# account reaches $fogprogramdir only when others may enter it.
_asSvc() {
    local insvc=1
    [[ $failcp != svc ]] || return 1
    [[ $* != *"$fogprogramdir"/* || $(stat -c %A "$fogprogramdir") == *x ]] || return 1
    "$@"
}
# $failcp is what goes wrong: "svc" is every command of the storage account,
# "save" and "restore" are the copy of a folder in one direction, which stops
# after one file, and "link" is a copy that the account replaced with a link.
cp() {
    local from="${*: -2:1}" to="${*: -1}"
    if [[ $* == *ipxe-folders* && -z $insvc ]]; then
        echo "$*" >> "$work/rootcopies"
    fi
    if [[ $failcp == save && $to == */ipxe-folders.new/* ]] \
        || [[ $failcp == restore && $from == */ipxe-folders/* ]]; then
        mkdir -p "$to"
        echo part > "$to/part"
        # A folder that is complete already has its own mode.
        mkdir "$to/closed" && echo part > "$to/closed/part" && chmod 0555 "$to/closed"
        return 1
    fi
    if [[ $failcp == link && $to == */ipxe-folders.new/* ]]; then
        command ln -s "$box/outside" "$to"
        return
    fi
    command cp "$@"
}
# $failmv is a pattern for the "source > destination" of the rename that fails.
mv() {
    # shellcheck disable=SC2053
    [[ -z $failmv || "${*: -2:1} > ${*: -1}" != $failmv ]] || return 1
    command mv "$@"
}
# Root empties a folder without write permission. The account, and the user of
# this test, cannot.
rm() {
    local a
    for a in "$@"; do
        [[ -z $insvc && -d $a && ! -L $a ]] && chmod -R u+rwX "$a"
    done
    command rm "$@"
}
df() {
    [[ -n $freekb ]] || { command df "$@"; return; }
    printf 'Filesystem 1024-blocks Used Available Capacity Mounted on\n'
    printf '/dev/stub 99999999 1 %s 1%% /\n' "$freekb"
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
systemctl=yes
WEB_server_engine=httpd
FOG_install_lang=no
DB_name=fog
SVC_user=$(id -un)
apacheuser=$SVC_user

# A server for each scenario: the installed release, and the source tree of the
# next one, which ships bg.png and the folder "shipped".
reset() {
    scenario="$1"
    rm -rf "$work/box"
    box="$work/box"
    WEB_docroot="$box/html/"
    WEB_root="/fog/"
    webdirdest="${WEB_docroot}fog/"
    webdirsrc="$box/src"
    fogprogramdir="$box/opt"
    PKI_custom_dir="$box/etc/pki"
    DB_backup_path="$box/backups/"
    phpini="$box/php.ini"
    backup="$box/backups/fog_web_${version}.BACKUP"
    FOG_os_id=1
    FOG_copy_back_old=no
    exitFail=""
    failcp=""
    failmv=""
    freekb=""
    stop=""
    customizationsDir=""
    apachelogdir="$box"
    apacheerrlog="$box"
    apacheacclog="$box"
    ipxe="${webdirdest}service/ipxe"
    saved="$fogprogramdir/customizations/ipxe-folders"
    : > "$work/rootcopies"
    : > "$error_log"
    mkdir -p "$ipxe/shipped" "$webdirsrc/service/ipxe/shipped" "$webdirsrc/lib/plugins" \
        "$webdirsrc/management/other" "$webdirsrc/commons" "$webdirdest/commons" \
        "$box/backups" "$box/bin" "$fogprogramdir/cache" "$box/outside"
    echo new > "$webdirsrc/index.php"
    echo old > "$webdirdest/index.php"
    printf "define('FOG_VERSION', '%s');\n" "$version" > "$webdirdest/commons/version.php"
    echo stock | tee "$webdirsrc/service/ipxe/bg.png" "$webdirsrc/service/ipxe/shipped/file" > /dev/null
    echo secret > "$box/outside/secret"
    echo "max_input_vars = 1000" > "$phpini"
}
# The admin's folder at $1. Its kernel holds $2.
mkfolder() {
    mkdir -p "$1/rz/.hidden" "$1/closed"
    echo "$2" > "$1/rz/vmlinuz"
    echo dot > "$1/.config"
    echo deep > "$1/rz/.hidden/file"
    echo "a file" > "$1/rz/a file"
    chmod 0775 "$1/rz"
    chmod 0640 "$1/rz/vmlinuz"
    command ln -s "$box/outside" "$1/link"
    command ln -s rz/vmlinuz "$1/kernel"
    echo x > "$1/closed/x"
    chmod 0555 "$1/closed"
}
# Every name, type, mode, link target and content below $1.
state() {
    (cd "$1" 2>/dev/null || exit 1
        find . -printf '%P|%y|%m|%l\n' | sort
        find . -type f -exec sha256sum {} + | sort -k 2)
}
run() {
    FOG_install_type=N
    [[ $path == node ]] && FOG_install_type=S
    out=$(
        exec 2>&1
        # The report steps use ../rpttmp.
        cd "$box/bin" || exit 1
        [[ $path == node ]] && list=$nodesteps || list=$fullsteps
        for step in $list; do
            $step
        done
    )
    rc=$?
}
holds() { [[ $(cat "$1/rz/vmlinuz" 2>/dev/null) == "$2" ]]; }
absent() { [[ ! -e $1 && ! -L $1 ]]; }
# Nothing is in the folder $1, or it does not exist.
empty() { [[ -z $(ls -A "$1" 2>/dev/null) ]]; }
marked() { [[ -f $backup/$webbackupmarker ]]; }
# The run was complete, and the restore was good.
good() { [[ $rc -eq 0 && $out == *"Restoring customizations"*"OK"* && $out != *Failed* ]] && ! marked; }

for path in full node; do
    # --- the good case -------------------------------------------------------
    reset "folders come back"
    mkfolder "$ipxe/recovery" mine
    mkfolder "$ipxe/my tools" spaced
    mkfolder "$ipxe/.dotted" dotted
    mkfolder "$ipxe/..odd" odd
    echo mykernel > "$ipxe/mykernel"
    kernels="$fogprogramdir/customizations/kernel-backups"
    mkdir -p "$kernels/keep" "$kernels/gen-1"
    echo kept > "$kernels/keep/bzImage.20260701-093344"
    echo before > "$kernels/gen-1/mykernel"
    want=$(state "$ipxe/recovery")
    wantspace=$(state "$ipxe/my tools")
    # An install under umask 027 left it closed to the storage account.
    chmod 0750 "$fogprogramdir"
    run
    good
    check "the run is complete and the marker is gone (exit $rc)" $?
    [[ $(cat "$webdirdest/index.php") == new ]]
    check "the web folder is a new one" $?
    [[ -n $want && $(state "$ipxe/recovery") == "$want" ]]
    check "the folder has the same content, modes and links" $?
    [[ $(stat -c %a "$ipxe/recovery/rz") == 775 && $(stat -c %a "$ipxe/recovery/rz/vmlinuz") == 640 ]]
    check "the modes 0775 and 0640 stay" $?
    [[ $(state "$ipxe/my tools") == "$wantspace" ]]
    check "a name with a space works" $?
    holds "$ipxe/.dotted" dotted && holds "$ipxe/..odd" odd
    check "names that start with a dot come back" $?
    [[ -L $ipxe/recovery/link && $(readlink "$ipxe/recovery/link") == "$box/outside" ]]
    check "a link in the folder stays a link" $?
    empty "$saved" && empty "$saved.new"
    check "no saved copy is left" $?
    [[ $(cat "$ipxe/mykernel") == mykernel && $(cat "$ipxe/shipped/file") == stock ]]
    check "a custom kernel and the shipped folder are there" $?
    [[ $(ls -A "$kernels/gen-1") == mykernel && $(cat "$kernels/gen-1/mykernel") == mykernel \
        && $(cat "$kernels/gen-2/mykernel") == before ]]
    check "the kernel generations rotate and hold no folder" $?
    [[ $(cat "$ipxe/bzImage.20260701-093344") == kept ]]
    check "a file marked to be kept is back" $?
    [[ ! -s $work/rootcopies ]]
    check "root copies nothing of the folders" $?

    # --- the admin deletes it, then installs again ---------------------------
    rm -rf "$ipxe/my tools"
    run
    good && absent "$ipxe/my tools" && holds "$ipxe/recovery" mine
    check "a folder that the admin deleted does not come back" $?

    # --- what is saved, seen in a run that stops before the restore ----------
    reset "what is saved"
    mkfolder "$ipxe/recovery" mine
    mkfolder "$ipxe/.fog-restoring" part
    echo changed > "$ipxe/shipped/file"
    command ln -s "$box/outside" "$ipxe/linked"
    want=$(state "$ipxe/recovery")
    stop=1
    run
    [[ $rc -eq 1 && $(ls -A "$saved") == recovery && $(state "$saved/recovery") == "$want" ]]
    check "only the real folder that FOG does not ship is saved (exit $rc)" $?
    [[ $out != *"could not be backed up"* ]]
    check "a folder or a link that is not saved is no failure" $?
    [[ -L $saved/recovery/link && -z $(find "$saved" "$saved.new" -name secret) ]]
    check "nothing behind a link is saved" $?
    [[ $(stat -c %a "$saved") == 755 && $(stat -c %a "$saved.new") == 755 ]]
    check "the parent folders have mode 0755" $?
    absent "$ipxe/recovery"
    check "the web folder does not have it yet" $?
    # The next run: the live folder is gone, and the saved copy is the only one.
    stop=""
    run
    [[ $rc -eq 0 && $(state "$ipxe/recovery") == "$want" ]] && empty "$saved"
    check "the next run brings it back (exit $rc)" $?
    absent "$ipxe/.fog-restoring" && absent "$ipxe/linked" && [[ $(cat "$ipxe/shipped/file") == stock ]]
    check "nothing else is restored" $?

    # --- a saved copy that a stopped run left, and a newer live folder -------
    reset "an older saved copy"
    mkfolder "$ipxe/recovery" newer
    mkfolder "$saved/recovery" older
    touch "$saved/recovery/only-in-older"
    run
    good && holds "$ipxe/recovery" newer && absent "$ipxe/recovery/only-in-older"
    check "a good save replaces it (exit $rc)" $?
    empty "$saved" && empty "$saved.new" && [[ $out != *"older copy"* ]]
    check "nothing of it is left, and no message names it" $?

    # --- the save fails ------------------------------------------------------
    for how in copy link rename setaside space; do
        reset "the save fails: $how"
        mkfolder "$ipxe/my tools" newer
        mkfolder "$ipxe/recovery" mine
        mkfolder "$saved/my tools" older
        case $how in
            copy) failcp=save ;;
            link) failcp=link ;;
            rename) failmv="*/data > *" ;;
            setaside) failmv="* > *.older" ;;
            space) freekb=1048576 ;;
        esac
        run
        [[ $rc -eq 0 && $out == *"some optional files could not be backed up, look in $backup"* ]]
        check "the installer goes on and names the web backup (exit $rc)" $?
        marked && holds "$backup/service/ipxe/my tools" newer && holds "$backup/service/ipxe/recovery" mine
        check "the web backup keeps its marker and has the newer folder" $?
        holds "$ipxe/my tools" older
        check "the older copy is restored" $?
        [[ $(grep -c "is an older copy" <<< "$out") -eq 1 \
            && $(grep "is an older copy" <<< "$out") == *'my\ tools is'*"$backup/service/ipxe/my\\ tools" ]]
        check "one line says so and names the newer one" $?
        empty "$saved.new"
        check "no part of a copy is left" $?
        # Without an older copy, the web backup is the only place. The rename
        # that sets an older copy aside is not needed then.
        [[ $how == setaside ]] || absent "$ipxe/recovery"
        check "a part of a folder is never restored" $?
        [[ -z $(find "$ipxe" "$saved" -name secret) ]]
        check "nothing behind a link is restored" $?
    done

    # --- the limit of the free space -----------------------------------------
    reset "the free space"
    mkfolder "$ipxe/recovery" mine
    need=$(du -sk "$ipxe/recovery" | cut -f1)
    freekb=$((need + 1048575))
    stop=1
    run
    empty "$saved" && [[ $out == *"could not be backed up"* ]]
    check "1 KB too little: nothing is copied" $?
    grep -q "Not enough space in .*recovery" "$error_log"
    check "the error log says why" $?
    reset "enough free space"
    mkfolder "$ipxe/recovery" mine
    freekb=$((need + 1048576))
    run
    good && holds "$ipxe/recovery" mine
    check "the size and 1 GiB are enough (exit $rc)" $?

    # --- the storage account can do nothing ----------------------------------
    reset "the storage account can do nothing"
    mkfolder "$ipxe/recovery" mine
    mkfolder "$saved/kept" kept
    failcp=svc
    run
    [[ $rc -eq 0 && $(ls -A "$saved") == kept ]] && empty "$saved.new"
    check "nothing of service/ipxe is saved (exit $rc)" $?
    absent "$ipxe/kept" && absent "$ipxe/recovery" && absent "$ipxe/.fog-restoring"
    check "nothing is written to service/ipxe" $?
    marked && holds "$saved/kept" kept
    check "the marker and the saved copy stay" $?

    # --- the restore fails ---------------------------------------------------
    for how in copy rename; do
        reset "the restore fails: $how"
        mkfolder "$ipxe/recovery" mine
        want=$(state "$ipxe/recovery")
        [[ $how == copy ]] && failcp=restore || failmv="*/.fog-restoring > *"
        run
        [[ $rc -eq 0 && $out == *"could not be restored to"* ]] && marked
        check "the installer goes on, says so and keeps the marker (exit $rc)" $?
        absent "$ipxe/recovery" && absent "$ipxe/.fog-restoring"
        check "no part of the folder is left" $?
        [[ $(state "$saved/recovery") == "$want" ]]
        check "the saved copy stays" $?
        failcp=""
        failmv=""
        run
        [[ $rc -eq 0 && $(state "$ipxe/recovery") == "$want" ]] && empty "$saved"
        check "the next run brings the whole folder back (exit $rc)" $?
    done

    # --- a part of a copy that a stopped save left ---------------------------
    reset "a part of a copy in ipxe-folders.new"
    mkfolder "$saved.new/abcdef/data" part
    mkfolder "$saved.new/recovery" part
    run
    good && empty "$saved.new" && [[ -z $(find "$ipxe" "$saved" -name vmlinuz 2>/dev/null) ]]
    check "it is deleted and not restored (exit $rc)" $?

    # --- the new release has an entry with the name of a saved copy ----------
    reset "the name is taken"
    mkfolder "$saved/shipped" mine
    mkfolder "$saved/dang ling" mine
    command ln -s "$box/nothing" "$webdirsrc/service/ipxe/dang ling"
    run
    [[ $rc -eq 0 && $(cat "$ipxe/shipped/file") == stock ]] && absent "$ipxe/shipped/rz"
    check "the shipped folder is not overwritten (exit $rc)" $?
    [[ -L "$ipxe/dang ling" ]]
    check "a dangling link counts as an entry" $?
    holds "$saved/shipped" mine && holds "$saved/dang ling" mine
    check "the saved copies stay" $?
    [[ $(grep -c "Your saved copy stays in" <<< "$out") -eq 2 && $out == *"stays in $saved/dang\\ ling"* ]]
    check "one line for each says where it is" $?

    # --- FOG's own folder for the signed firmware helper (#4475) -------------
    # The installer withholds an old helper on purpose, so it must not come back.
    # This update has no new helper.
    reset "only the firmware helper of FOG"
    mkdir -p "$ipxe/firmware" "$saved/firmware"
    echo helper | tee "$ipxe/firmware/fwupdx64.efi" "$ipxe/firmware/.fwupd-efi.Ab12Cd34" \
        > "$saved/firmware/fwupdx64.efi"
    run
    good && absent "$ipxe/firmware" && [[ $out != *"saved copy"* ]]
    check "the old helper does not come back, and nothing is said (exit $rc)" $?
    absent "$saved/firmware"
    check "the copy of an earlier run is deleted" $?

    reset "the admin has files beside the firmware helper"
    mkfolder "$ipxe/firmware" mine
    echo helper > "$ipxe/firmware/fwupdx64.efi"
    run
    good && holds "$ipxe/firmware" mine && absent "$ipxe/firmware/fwupdx64.efi"
    check "the files come back without the helper (exit $rc)" $?

    reset "a saved folder with the helper is closed to writing"
    mkfolder "$saved/firmware" mine
    echo helper > "$saved/firmware/fwupdx64.efi"
    chmod 0555 "$saved/firmware"
    run
    good && holds "$ipxe/firmware" mine && absent "$ipxe/firmware/fwupdx64.efi"
    check "the files come back without the helper (exit $rc)" $?

    reset "the admin has a folder with the name of the firmware helper"
    mkfolder "$ipxe/firmware/fwupdx64.efi" mine
    run
    good && holds "$ipxe/firmware/fwupdx64.efi" mine
    check "it comes back (exit $rc)" $?

    reset "the firmware folder cannot be read"
    mkdir -p "$ipxe/firmware"
    echo helper > "$ipxe/firmware/fwupdx64.efi"
    failcp=svc
    run
    [[ $rc -eq 0 && $out == *"some optional files could not be backed up"* ]] && marked
    check "it counts as a folder of the admin (exit $rc)" $?

    # --- a server without such a folder --------------------------------------
    reset "no folder"
    run
    good && absent "$saved" && [[ $out != *"copy"* ]]
    check "the run says and makes nothing (exit $rc)" $?
done

# --- the readme --------------------------------------------------------------
path=-
reset "the readme"
_ensureCustomizationsTree
readme="$fogprogramdir/customizations/readme.txt"
grep -qxF "  ipxe-folders/     folders you put in service/ipxe, only until they are back" "$readme"
check "it names ipxe-folders" $?
grep -qxF "If a restore ever fails, your files are still here." "$readme"
check "it does not say that nothing is deleted" $?
sum=$(sha256sum "$readme" | cut -d' ' -f1)
[[ $(_fogShippedReadmeSums opt | tail -n 1) == "$sum" && $(_fogShippedReadmeSums opt | wc -l) -eq 3 ]]
check "its sum $sum is the last of the three registered ones" $?

echo "ipxe folders survive upgrade: $pass passed, $fail failed"
[[ $fail -eq 0 ]]
