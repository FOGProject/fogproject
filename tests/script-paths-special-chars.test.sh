#!/bin/bash
#
# A path with a space, a quote or a $ works in FOGBackup.sh and in the commands
# that revertupdate.sh and bootstrap.sh print (#3885).
#
#   tests/script-paths-special-chars.test.sh
#
# FOGBackup.sh used its backup path without quotes. The other two printed
# `cd <checkout>/bin && ...` without quotes, so a paste failed.
#
# Each script runs as a copy in a folder named a b'c"d$HOME. The libraries, git,
# sudo, curl and mysqldump are stubs; lib/common/utils.sh is the real one. A
# printed command is read back by the shell, like a paste.
#
# No root, no network, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)

pass=0
fail=0

# check <name> <got> <wanted>
check() {
    if [[ $2 == "$3" ]]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf '  FAIL  %s\n        got:    %s\n        wanted: %s\n' "$1" "$2" "$3"
    fi
}

work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT

odd="$work/a b'c\"d\$HOME"
stub="$work/stub"
mkdir -p "$odd" "$stub"

stubCommand() { # <file> <body line>
    printf '#!/bin/bash\n%s\n' "$2" > "$1"
    chmod +x "$1"
}
stubCommand "$stub/clear" ':'
stubCommand "$stub/dumpstub" 'echo "-- dump"'
stubCommand "$stub/sudo" ':'
stubCommand "$stub/curl" ':'

# The printed line that holds $2, without its " |   " lead.
printed() { grep -F -- "$2" <<< "$1" | head -n1 | sed 's/^ |[[:space:]]*//'; }

# The words the shell reads from a pasted command, one per line.
words() { ( eval "set -- $1" 2>/dev/null && printf '%s\n' "$@" ); }

# Runs a pasted command. The stub it reaches says where it ran.
paste() { ( cd "$work" && bash -c "$1" 2>&1 ); }

# --- FOGBackup.sh ------------------------------------------------------------
tree="$odd/tree"
web="$odd/fog/"
backups="$odd/backups"
mkdir -p "$tree/utils/FOGBackup" "$tree/lib/common" "$odd/opt" "$backups" \
    "$odd/images" "$odd/snapins" "${web}commons" "${web}lib/reports"
cp "$root/utils/FOGBackup/FOGBackup.sh" "$tree/utils/FOGBackup/"
cp "$root/lib/common/utils.sh" "$tree/lib/common/"
cat > "$tree/lib/common/functions.sh" <<'EOF'
displayBanner() { :; }
dots() { echo -n " * $1... "; }
sqldump=dumpstub
EOF
: > "$odd/images/an-image"
: > "$odd/snapins/a-snapin"
: > "${web}lib/reports/a-report"
echo "define('FOG_VERSION', '1.8.0-test');" > "${web}commons/version.php"
{
    echo "FOG_os_id=2"
    printf 'WEB_docroot=%q\n' "$web"
    printf 'STORAGE_image_share_path=%q\n' "$odd/images"
    printf 'snapinLocation=%q\n' "$odd/snapins"
} > "$odd/opt/.fogsettings"

backup() {
    ( cd "$work" && PATH="$stub:$PATH" fogprogramdir="$odd/opt" \
        bash "$tree/utils/FOGBackup/FOGBackup.sh" -B "$backups" 2>&1 )
}

out=$(backup)
check "backup: exits 0" "$?" 0
dir="$backups/$(date +%Y%m%d)_0"
[[ -s $dir/mysql/fog.sql ]]
check "backup: writes the database dump" "$?" 0
[[ -f $dir/images/images/an-image ]]
check "backup: copies the images" "$?" 0
[[ -f $dir/snapins/snapins/a-snapin ]]
check "backup: copies the snapins" "$?" 0
[[ -f $dir/reports/reports/a-report ]]
check "backup: copies the reports" "$?" 0

stubCommand "$stub/mkdir" 'exit 1'
out=$(backup)
check "backup: a folder that cannot be made ends the script" "$?" 21
check "backup: and names the folder" \
    "$(grep -F 'Could not create' <<< "$out")" \
    "Could not create the backup folder $backups/$(date +%Y%m%d)_1"
rm -f "$stub/mkdir"

# --- revertupdate.sh ---------------------------------------------------------
# revertTree <folder> <FOG_git_path>: a checkout holding the script, and its
# install records.
revertTree() {
    local dir="$1"
    mkdir -p "$dir/bin" "$dir/lib/common" "$dir/.git" "$dir/opt"
    sed 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' \
        "$root/bin/revertupdate.sh" > "$dir/bin/revertupdate.sh"
    cat > "$dir/lib/common/functions.sh" <<'EOF'
migrateDeprecatedKeys() { :; }
schemaStateInDB() { echo 415; }
schemaNamedIdsFromText() { cat >/dev/null; }
_unreadableFolder() { :; }
dots() { echo -n " * $1... "; }
errorStat() { echo "Done"; }
repoGit() {
    case $2 in
        rev-parse) echo 2222222 ;;
        show) echo "define('FOG_SCHEMA', 415);" ;;
    esac
}
EOF
    : > "$dir/lib/common/config.sh"
    echo 'takeInstallLock() { :; }' > "$dir/lib/common/installlock.sh"
    stubCommand "$dir/bin/installfog.sh" 'pwd'
    {
        printf 'FOG_git_path=%q\n' "$2"
        echo "FOG_last_good_commit='1111111'"
    } > "$dir/opt/.fogsettings"
}
revert() { # <folder> <args...>
    local dir="$1"
    shift
    ( cd "$work" && fogprogramdir="$dir/opt" bash "$dir/bin/revertupdate.sh" "$@" 2>&1 )
}

checkout="$odd/checkout"
revertTree "$checkout" "$checkout"
script="$checkout/bin/revertupdate.sh"
out=$(revert "$checkout")
check "revert report: the installer command runs in the checkout" \
    "$(paste "$(printed "$out" installfog.sh)")" "$checkout/bin"
check "revert report: the --checkout command names the script" \
    "$(words "$(printed "$out" ' --checkout')")" "$script"$'\n--checkout'
check "revert report: the --restore-db command names the script" \
    "$(words "$(printed "$out" ' --restore-db' | sed 's/ <dump>$//')")" "$script"$'\n--restore-db'

out=$(revert "$checkout" --checkout --yes)
check "revert --checkout: exits 0 from a folder with such a name" "$?" 0
check "revert --checkout: the installer command runs in the checkout" \
    "$(paste "$(printed "$out" installfog.sh)")" "$checkout/bin"

plain="$work/plain"
revertTree "$plain" "$plain"
out=$(revert "$plain")
check "revert: a plain path prints as before" \
    "$(printed "$out" installfog.sh)" "cd $plain/bin && ./installfog.sh"

# --- bootstrap.sh ------------------------------------------------------------
# Not root, from a file and from a pipe: the sudo commands keep each argument.
boot="$odd/bootstrap.sh"
sed 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if true; then/' "$root/bin/bootstrap.sh" > "$boot"
gitarg="$odd/clone"

out=$(PATH="$stub:$PATH" bash "$boot" --git-path "$gitarg" 2>&1 < /dev/null)
check "bootstrap, from a file: the sudo command keeps the paths" \
    "$(words "$(printed "$out" 'sudo bash')")" \
    "$(printf '%s\n' sudo bash "$boot" --git-path "$gitarg")"

out=$(PATH="$stub:$PATH" bash -s -- --git-path "$gitarg" < "$boot" 2>&1)
for want in '| sudo bash' 'sudo bash bootstrap.sh'; do
    line=$(printed "$out" "$want")
    line=${line#*| }
    check "bootstrap, piped: '$want' keeps the path" \
        "$(words "$line" | tail -n2)" "--git-path"$'\n'"$gitarg"
done

# As root. The install records are read from the test's folder.
rootBoot="$work/bootstrap-root.sh"
sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' \
    -e "s|/etc/fog/fog.conf|$work/fog.conf|g" \
    -e "s|/opt/fog|$work/no-install|g" \
    "$root/bin/bootstrap.sh" > "$rootBoot"
stubCommand "$stub/git" ':'
asRoot() {
    ( cd "$work" && PATH="$stub:$PATH" OS=Linux linuxReleaseName=Debian OSVersion=12 \
        bash "$rootBoot" -y "$@" 2>&1 )
}

mkdir -p "$gitarg/.git" "$gitarg/bin"
stubCommand "$gitarg/bin/updatefog.sh" 'pwd'
stubCommand "$gitarg/bin/installfog.sh" ':'
out=$(asRoot --git-path "$gitarg")
line=$(printed "$out" updatefog.sh)
check "bootstrap, existing checkout: the updater command runs in it" \
    "$(paste "${line% --channel *}")" "$gitarg/bin"

# An existing install. fog.conf and .fogsettings are written as the installer
# writes them.
quote="'"
escaped="'\\''"
mkdir -p "$odd/program"
printf "fogprogramdir='%s'\n" "$odd/program" > "$work/fog.conf"
printf "FOG_git_path='%s'\n" "${gitarg//$quote/$escaped}" > "$odd/program/.fogsettings"
out=$(asRoot)
check "bootstrap, existing install: finds the recorded checkout and hands over" \
    "$(tail -n1 <<< "$out")" "$gitarg/bin"
check "bootstrap, existing install: the printed command runs in it" \
    "$(paste "$(printed "$out" updatefog.sh)")" "$gitarg/bin"

plainGit="$work/plain-clone"
mkdir -p "$plainGit/bin"
stubCommand "$plainGit/bin/updatefog.sh" ':'
printf "FOG_git_path='%s'\n" "$plainGit" > "$odd/program/.fogsettings"
out=$(asRoot)
check "bootstrap: a plain path prints as before" \
    "$(printed "$out" updatefog.sh)" "cd $plainGit/bin && ./updatefog.sh --channel stable -y"

echo "$pass passed, $fail failed"
[[ $fail -eq 0 ]]
