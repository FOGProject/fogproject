#!/bin/bash
#
# One FOG installation or update at a time (#4441).
#
#   tests/installer-lock.test.sh
#
# The unattended update and an installfog.sh run by hand changed one server at
# the same time. lib/common/installlock.sh now stops the second one.
#
# Every run here is a real process. The entry points run from a scratch copy, in
# which the root check is off, the lock folder is a scratch folder, and
# config.sh, the first thing after the lock in installfog.sh, only prints a line
# and stops. So no installer step can run.
#
# Exit 0 = pass, 1 = fail.

root="$(cd "$(dirname "$0")/.." && pwd)"
lib="$root/lib/common/installlock.sh"

PASS=0
FAIL=0
ok() { PASS=$((PASS + 1)); echo "  PASS  $1"; }
bad() { FAIL=$((FAIL + 1)); echo "  FAIL  $1"; }
is() { [[ $1 == "$2" ]] && ok "$3" || bad "$3: got '$1', want '$2'"; }
has() { [[ $1 == *"$2"* ]] && ok "$3" || bad "$3: no '$2' in '$1'"; }

work="$(mktemp -d)" || exit 1
started=()
trap 'kill -9 "${started[@]}" 2>/dev/null; rm -rf "$work"' EXIT

# The process that takes the lock in folder $1, writes 0 or 1 to file $2, and
# then runs until file $3 exists.
cat >"$work/taker.sh" <<EOF
. "$lib"
takeInstallLock "\$1" >"\$2.out"
echo \$? >"\$2.new"
mv "\$2.new" "\$2"
while [[ ! -e \$3 ]]; do sleep 0.05; done
EOF
# Waits until file $1 exists, at most about 30 seconds.
await() {
    local i
    for ((i = 0; i < 600; i++)); do
        [[ -e $1 ]] && return 0
        sleep 0.05
    done
    bad "no $1 after 30 seconds"
    return 1
}
# Starts a taker in folder $1 that stays, and sets holder to its process ID.
hold() {
    rm -f "$1/held"
    bash "$work/taker.sh" "$1" "$1/held" "$1/never" </dev/null &
    holder=$!
    started+=("$holder")
    await "$1/held"
}
stop() {
    kill -9 "$1"
    wait "$1" 2>/dev/null
}
# Tries the lock in folder $1 from a new process. Sets out and st.
try() {
    out=$(bash -c '. "$1"; takeInstallLock "$2"' _ "$lib" "$1" </dev/null 2>&1)
    st=$?
}
place() { mkdir "$work/$1" && echo "$work/$1"; }
# The start time of process $1, read without the code under test.
startOf() { awk '{ sub(/.*\) /, ""); print $20 }' "/proc/$1/stat"; }
boot=$(</proc/sys/kernel/random/boot_id)

echo "1. a second run"
d=$(place second)
hold "$d"
is "$(<"$d/held")" 0 "the first run gets the lock"
try "$d"
is "$st" 1 "a second run is refused"
has "$out" "Another FOG installation or update is running" "it says why"
has "$out" "process ID $holder, started $(date +%Y)-" "it names the process and the start time"
has "$out" "Try again when it is done." "it says what to do"
is "$(stat -c %a "$d/fog-install.lock")" 600 "only the owner can open the lock file"
stop "$holder"
try "$d"
is "$st" 0 "a run after kill -9 of the holder gets the lock"
is "$out" "" "and it prints nothing"

echo "2. the child of the holder"
d=$(place child)
out=$(bash -c '. "$1"; takeInstallLock "$2" || exit 9
    (bash -c ". \"\$1\"; takeInstallLock \"\$2\"" _ "$1" "$2" | cat; exit "${PIPESTATUS[0]}")' _ "$lib" "$d" </dev/null 2>&1)
is "$?|$out" "0|" "a child of the holder is not refused"
# updatefog.sh is killed, and its installfog.sh goes on.
cat >"$work/parent.sh" <<EOF
. "$lib"
takeInstallLock "\$1" || exit 9
bash "$work/taker.sh" "\$1" "\$1/held" "\$1/never" &
echo \$! >"\$1/childpid"
wait
EOF
bash "$work/parent.sh" "$d" </dev/null &
parent=$!
started+=("$parent")
await "$d/held"
child=$(<"$d/childpid")
started+=("$child")
try "$d"
has "$out" "process ID $parent," "a stranger is refused while parent and child run"
stop "$parent"
try "$d"
is "$st" 1 "a stranger is refused while only the child runs"
has "$out" "process ID $child," "and the message names the child"

echo "3. entries that no longer count"
d=$(place stale)
sleep 300 &
other=$!
started+=("$other")
# Give the control its own proof: the same line with the right start time holds.
echo "$boot $other $(startOf "$other") 2026-01-01 00:00:00" >"$d/fog-install.lock"
try "$d"
is "$st" 1 "an entry of a process that runs counts"
echo "$boot $other 1 2026-01-01 00:00:00" >"$d/fog-install.lock"
try "$d"
is "$st" 0 "the same process ID with another start time does not"
echo "00000000-0000-0000-0000-000000000000 $other $(startOf "$other") 2026-01-01 00:00:00" >"$d/fog-install.lock"
try "$d"
is "$st" 0 "an entry from before a boot does not"
printf 'no lock\n\n%s x y' "$boot" >"$d/fog-install.lock"
try "$d"
is "$st" 0 "a damaged file does not"
# A process that ended, and that its parent (sleep) never collects.
rm -f "$d/held"
bash -c 'bash "$1" "$2" "$2/held" "$2/held" & echo $! >"$2/zombie"; exec sleep 300' _ "$work/taker.sh" "$d" </dev/null &
started+=("$!")
await "$d/held"
zombie=$(<"$d/zombie")
for ((i = 0; i < 600; i++)); do
    [[ $(awk '{ sub(/.*\) /, ""); print $1 }' "/proc/$zombie/stat" 2>/dev/null) == [Z] ]] && break
    sleep 0.05
done
is "$(awk '{ sub(/.*\) /, ""); print $1 }' "/proc/$zombie/stat" 2>/dev/null)" Z "the fixture has a zombie"
try "$d"
is "$st" 0 "an entry of a zombie does not"

echo "4. a daemon that the holder leaves behind"
d=$(place daemon)
bash -c '. "$1"; takeInstallLock "$2" || exit 9
    setsid sleep 300 >/dev/null 2>&1 & echo $! >"$2/daemon"' _ "$lib" "$d" </dev/null
is "$?" 0 "the holder starts a daemon and ends"
daemon=$(<"$d/daemon")
started+=("$daemon")
kill -0 "$daemon" 2>/dev/null && ok "the daemon still runs" || bad "the daemon still runs"
try "$d"
is "$st" 0 "it does not keep the lock"

echo "5. runs that start at the same time"
rounds=20
takers=4
wrong=""
for ((r = 0; r < rounds; r++)); do
    d=$(place "race$r")
    # Every other round starts with a stale entry, so all of them take it over.
    ((r % 2)) && echo "$boot $other 1 2026-01-01 00:00:00" >"$d/fog-install.lock"
    pids=()
    for ((t = 0; t < takers; t++)); do
        bash -c 'while [[ ! -e $1/go ]]; do :; done; . "$2" "$1" "$1/r$3" "$1/end"' _ "$d" "$work/taker.sh" "$t" </dev/null &
        pids+=("$!")
        started+=("$!")
    done
    : >"$d/go"
    for ((t = 0; t < takers; t++)); do await "$d/r$t"; done
    got=$(cat "$d"/r? | grep -c '^0$')
    [[ $got -eq 1 ]] || wrong+=" round $r: $got"
    : >"$d/end"
    wait "${pids[@]}"
done
is "$wrong" "" "exactly one of $takers gets the lock, $rounds times"

echo "6. a lock that cannot be made"
try "$work/no-such-folder"
is "$st" 0 "a missing folder does not stop the run"
has "$out" "Could not make the lock" "it warns"
has "$out" "This one continues." "it says that it goes on"
d=$(place blocked)
mkdir "$d/fog-install.lock"
try "$d"
is "$st" 0 "a folder in the place of the file does not either"
has "$out" "Could not make the lock" "it warns there too"

echo "7. the entry points"
tree="$work/tree"
lock=$(place entry)
mkdir -p "$tree/bin/error_logs" "$tree/.githooks/lib" "$tree/packages/web/src/Base" "$tree/packages/web/commons"
cp -r "$root/lib" "$tree/"
echo 'echo PAST-THE-LOCK; exit 0' >"$tree/lib/common/config.sh"
sed "s#dir=\"\${2:-/run}\"#dir=\"$lock\"#" "$lib" >"$tree/lib/common/installlock.sh"
grep -qF "dir=\"$lock\"" "$tree/lib/common/installlock.sh" || { echo "the lock folder was not replaced"; exit 1; }
printf "<?php\ndefine('FOG_VERSION', '1.8.1');\n" >"$tree/packages/web/src/Base/System.php"
printf '#!/bin/sh\necho stamped >../packages/web/commons/version.php\n' >"$tree/.githooks/lib/write-version-file.sh"
chmod +x "$tree/.githooks/lib/write-version-file.sh"
for s in installfog.sh updatefog.sh revertfog.sh revertupdate.sh restorekernel.sh; do
    # updatefog.sh --unattended writes its status under /var/lib/fog.
    sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' \
        -e "s#^updateStatusFile=.*#updateStatusFile=$work/var/update-status.json#" \
        -e "s#^updateLogFile=.*#updateLogFile=$work/var/update-log.txt#" \
        -e "s#^updateOwner=0#updateOwner=$(id -u)#" "$root/bin/$s" >"$tree/bin/$s"
    chmod +x "$tree/bin/$s"
    grep -q '^if false; then$' "$tree/bin/$s" || { echo "$s: root check not found"; exit 1; }
done
run() { # <script> <args...>. Sets out and st.
    local s="$1"
    shift
    out=$(cd "$tree/bin" && env -u version -u FOG_UPDATE_RELAUNCHED -u FOG_UPDATE_ORIGIN -u FOG_UPDATE_COPY \
        TMPDIR="$work" fogprogramdir="$work/no-fog" dir="$work" file="$work/other" \
        timeout 60 bash "./$s" "$@" </dev/null 2>&1)
    st=$?
}
# Every file of the tree, with its content and time.
state() { (cd "$tree" && find . -type f -exec stat -c '%n %Y' {} + -exec cksum {} + | sort); }

updatelog="$tree/bin/error_logs/fog_update_error.log"
for l in fog_update_error foginstall fog_error_1.8.1 fog_revert_error fog_revertupdate_error fog_restorekernel_error; do
    echo "log of the busy run" >"$tree/bin/error_logs/$l.log"
done
hold "$lock"
before=$(state)
run installfog.sh -y
is "$st" 8 "installfog.sh is refused"
has "$out" "process ID $holder," "installfog.sh names the busy run"
[[ $out != *PAST-THE-LOCK* ]] && ok "installfog.sh stops before config.sh" || bad "installfog.sh stops before config.sh"
is "$(state)" "$before" "installfog.sh changed no file"
run installfog.sh --help
is "$st" 0 "installfog.sh --help works while another run is busy"
run installfog.sh --no-such-option
is "$st" 3 "installfog.sh still reports a wrong option"
is "$(state)" "$before" "neither changed a file"

run revertfog.sh --yes
is "$st" 8 "revertfog.sh is refused"
run revertupdate.sh --checkout --yes
is "$st" 8 "revertupdate.sh --checkout is refused"
run revertupdate.sh --restore-db /no/dump --yes
is "$st" 8 "revertupdate.sh --restore-db is refused"
run restorekernel.sh --generation 1 --yes
is "$st" 8 "restorekernel.sh --generation is refused"
is "$(state)" "$before" "none of them changed a file"

run updatefog.sh --help
is "$st" 0 "updatefog.sh --help works while another run is busy"
run updatefog.sh --fos-channel bogus
is "$st" 1 "updatefog.sh still reports a wrong value"
is "$(state)" "$before" "neither changed a file"
run updatefog.sh --channel stable --yes
is "$st" 8 "updatefog.sh is refused"
has "$out" "process ID $holder," "updatefog.sh names the busy run"
has "$(<"$updatelog")" "log of the busy run"$'\n'" * Another FOG installation or update is running" "the refusal is added to the update log"
echo "log of the busy run" >"$updatelog"
is "$(state | grep -v fog_update_error)" "$(grep -v fog_update_error <<<"$before")" "updatefog.sh changed no other file"
is "$(ls "$work" | grep -c '^fog-updatefog')" 0 "updatefog.sh leaves no temporary copy"
[[ ! -e $work/var ]] && ok "a refused run by hand writes no status" || bad "a refused run by hand writes no status"

# The timer's run. The web shows the status, so a refused one writes it too.
grep -q "^updateStatusFile=$work/var/" "$tree/bin/updatefog.sh" || { echo "the status file was not replaced"; exit 1; }
mkdir "$work/var"
printf '{\n  "result": "success",\n  "ended": "2026-01-01T03:00:00Z",\n  "version_after": "1.8.1"\n}\n' >"$work/var/update-status.json"
before=$(state)
run updatefog.sh --unattended
is "$st" 0 "a refused unattended run exits 0"
status=$(cat "$work/var/update-status.json")
has "$status" '"result": "skipped"' "its status says skipped"
has "$status" '"detail": "another FOG installation or update is running"' "and why"
has "$status" '"last_success_ended": "2026-01-01T03:00:00Z"' "the time of the last success stays"
has "$status" '"last_success_version": "1.8.1"' "and its version"
ulog=$(cat "$work/var/update-log.txt" 2>/dev/null)
has "$ulog" " * Another FOG installation or update is running (process ID $holder, started $(date +%Y)-" "the update log names the busy run"
has "$ulog" "Result: skipped (another FOG installation or update is running)." "and ends with the result"
is "$(state)" "$before" "it changed no file of the checkout, and kept the busy run's log"
is "$(ls "$work" | grep -c '^fog-update')" 0 "and it leaves no temporary file"

for s in "revertfog.sh --list" "revertfog.sh --dry-run" "revertupdate.sh" "restorekernel.sh --list" "restorekernel.sh"; do
    for l in fog_revert_error fog_revertupdate_error fog_restorekernel_error; do
        echo "log of the busy run" >"$tree/bin/error_logs/$l.log"
    done
    before=$(state)
    run $s
    is "$st" 1 "$s takes no lock"
    has "$out" "No existing FOG install found" "$s gets to its next check"
    is "$(state)" "$before" "$s keeps the log of the busy run"
done

# From here config.sh lets the run go on, to the banner behind the log step.
cp "$tree/lib/common/config.sh" "$work/config.stop"
cp "$tree/lib/common/functions.sh" "$work/functions.whole"
echo ':' >"$tree/lib/common/config.sh"
echo 'displayBanner() { echo AT-THE-BANNER; exit 0; }' >>"$tree/lib/common/functions.sh"
installlog="$tree/bin/error_logs/foginstall.log"
run installfog.sh --uninstall --dry-run
is "$st" 0 "installfog.sh --uninstall --dry-run takes no lock"
has "$out" "AT-THE-BANNER" "and goes on"
has "$(<"$installlog")" "log of the busy run" "and keeps the log of the busy run"
echo "log of the busy run" >"$installlog"
run installfog.sh --uninstall
is "$st" 8 "installfog.sh --uninstall is refused"
run installfog.sh --dry-run
is "$st" 8 "installfog.sh --dry-run, which is an install, is refused"
is "$(<"$installlog")" "log of the busy run" "and both keep the log"
stop "$holder"
run installfog.sh --uninstall
has "$out" "AT-THE-BANNER" "installfog.sh --uninstall runs when no other run is busy"
[[ $(<"$installlog") != *"log of the busy run"* ]] && ok "and starts a new log" || bad "and starts a new log"
cp "$work/config.stop" "$tree/lib/common/config.sh"
cp "$work/functions.whole" "$tree/lib/common/functions.sh"
# The step that copies the Secure Boot keys, as the script has it.
keys=$(grep -E '^[^#]*preserveSecureBootAdminFiles$' "$root/bin/installfog.sh")
is "$(preserveSecureBootAdminFiles() { echo copied; }; dryUninstall=1; eval "$keys")" "" "a dry run copies no Secure Boot key"
is "$(preserveSecureBootAdminFiles() { echo copied; }; dryUninstall=""; eval "$keys")" copied "every other run does"

# The busy run ends between the look and the lock. The first date in the script is
# between the two, and this one ends the holder.
mkdir "$work/date"
cat >"$work/date/date" <<EOF
#!/bin/bash
holder=\$(<"$work/holder")
kill -9 "\$holder" 2>/dev/null
while [[ \$(awk '{ sub(/.*\\) /, ""); print \$1 }' "/proc/\$holder/stat" 2>/dev/null) == [!Z] ]]; do sleep 0.05; done
echo 1
EOF
chmod +x "$work/date/date"
hold "$lock"
echo "$holder" >"$work/holder"
before=$(state)
PATH="$work/date:$PATH" run installfog.sh -y
is "$st" 8 "installfog.sh is refused when the busy run ends after the look"
has "$out" "was running when this one started" "it says why"
has "$out" "Start it again." "it says what to do"
is "$(state)" "$before" "it changed no file"
wait "$holder" 2>/dev/null
# updatefog.sh reads the lock file before it moves the checkout.
is "$(grep -nE '^\. \.\./lib/common/installlock\.sh$|^ *[^#]*gitUpdateToBranch ' "$root/bin/updatefog.sh" | sed 's/^[0-9]*: *//; 2,$d')" \
    ". ../lib/common/installlock.sh" "updatefog.sh reads the lock file before it moves the checkout"

run installfog.sh -y
is "$st" 0 "installfog.sh runs when no other run is busy"
has "$out" "PAST-THE-LOCK" "and gets past the lock"
is "$(<"$tree/packages/web/commons/version.php")" stamped "and writes the version file"
run updatefog.sh --channel stable --yes
is "$st" 1 "updatefog.sh runs when no other run is busy"
has "$out" "No existing FOG install found" "and gets past the lock"
is "$(<"$updatelog")" "" "and starts a new log"
# The lock is of the script's own process, not of a subshell that captures.
out=$(cd "$tree/bin" && fogprogramdir="$work/no-fog" TMPDIR="$work" bash -c 'echo $$ >"$1"; exec bash ./updatefog.sh --channel stable --yes' _ "$work/uppid" </dev/null 2>&1)
is "$(awk 'END { print $2 }' "$lock/fog-install.lock")" "$(<"$work/uppid")" "updatefog.sh takes the lock for its own process"
rm "$lock/fog-install.lock"
mkdir "$lock/fog-install.lock"
run updatefog.sh --channel stable --yes
has "$out" "Could not make the lock" "updatefog.sh shows the warning when the lock cannot be made"
has "$out" "No existing FOG install found" "and goes on"
rmdir "$lock/fog-install.lock"
# As updatefog.sh starts it: from the process that has the lock.
out=$(cd "$tree/bin" && fogprogramdir="$work/no-fog" bash -c '. ../lib/common/installlock.sh; takeInstallLock || exit 9
    (bash installfog.sh -y 2>&1 | cat; exit "${PIPESTATUS[0]}")' </dev/null 2>&1)
is "$?" 0 "installfog.sh runs as a child of the run that has the lock"
has "$out" "PAST-THE-LOCK" "and gets past the lock"
# As revertfog.sh starts it.
out=$(cd "$tree/bin" && fogprogramdir="$work/no-fog" bash -c '. ../lib/common/installlock.sh; takeInstallLock || exit 9
    if ./restorekernel.sh --generation 1 --yes; then :; else exit $?; fi' </dev/null 2>&1)
is "$?" 1 "restorekernel.sh runs as a child of the run that has the lock"
has "$out" "No existing FOG install found" "and gets to its next check"

# The installer of the next two parts only takes the lock and says so.
childInstaller='#!/bin/bash
. "'"$tree"'/lib/common/installlock.sh"
takeInstallLock && echo "INSTALLER RAN"'

echo "8. fogupdater.sh"
# As installed: utils/ and lib/ side by side. utils.sh is a stub, and so is curl,
# which answers with a version and with an archive that holds childInstaller.
inst="$work/installed"
dl="$work/download"
mkdir -p "$inst/utils/FOGUpdater" "$inst/lib/common" "$work/curl" "$work/pack/fog/bin" \
    "$work/pack/fog/packages/web/src/Base" "$dl/fog_1.9.9"
sed 's/^\[\[ \$EUID -ne 0 \]\] && .*/:/' "$root/utils/FOGUpdater/fogupdater.sh" >"$inst/utils/FOGUpdater/fogupdater.sh"
grep -q 'EUID' "$inst/utils/FOGUpdater/fogupdater.sh" && { echo "fogupdater.sh: root check not found"; exit 1; }
cp "$tree/lib/common/installlock.sh" "$inst/lib/common/"
printf "define('FOG_CHANNEL', 'Patches');\n" >"$inst/config"
cat >"$inst/lib/common/utils.sh" <<EOF
handleError() { echo "\$1"; exit \$2; }
dots() { echo -n "\$1 "; }
version=1.8.0
configpath="$inst/config"
EOF
echo "$childInstaller" >"$work/pack/fog/bin/installfog.sh"
chmod +x "$work/pack/fog/bin/installfog.sh"
printf "define('FOG_VERSION', '1.9.9');\n" >"$work/pack/fog/packages/web/src/Base/System.php"
tar -czf "$work/pack.tar.gz" -C "$work/pack" fog || exit 1
cat >"$work/curl/curl" <<EOF
#!/bin/bash
while [[ \$# -gt 1 ]]; do [[ \$1 == --output ]] && to="\$2"; shift; done
case \$1 in
    *.tar.gz) echo "\$1" >>"$work/downloads"; cp "$work/pack.tar.gz" "\$to" ;;
    *) echo "define('FOG_VERSION', '1.9.9');" ;;
esac
EOF
chmod +x "$work/curl/curl"
echo "of the busy run" >"$dl/fog_1.9.9/file"
echo "of the busy run" >"$dl/fog_1.9.9.tar.gz"
updater() {
    out=$(PATH="$work/curl:$PATH" downloaddir="$dl" updatebranch=stable updatemirrors="" \
        timeout 60 bash "$inst/utils/FOGUpdater/fogupdater.sh" </dev/null 2>&1)
    st=$?
}
hold "$lock"
updater
is "$st" 13 "it is refused"
has "$out" "process ID $holder," "it names the busy run"
is "$(cat "$dl/fog_1.9.9/file" "$dl/fog_1.9.9.tar.gz")" "of the busy run"$'\n'"of the busy run" "it deletes and replaces nothing"
[[ ! -e $work/downloads ]] && ok "it downloads no package" || bad "it downloads no package"
stop "$holder"
updater
is "$st" 0 "it runs when no other run is busy"
has "$out" "INSTALLER RAN" "and its installer, a child, passes the lock"
rm "$inst/lib/common/installlock.sh"
updater
is "$st" 0 "it runs without the lock file"
has "$out" "INSTALLER RAN" "and starts the installer"

echo "9. bootstrap.sh with a checkout"
boot="$work/bootstrap.sh"
# The two places where it looks for an install, so it never finds one of this
# machine.
sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' \
    -e "s#/etc/fog/fog\.conf#$work/no-fog.conf#g" -e "s#/opt/fog#$work/no-fog#g" "$root/bin/bootstrap.sh" >"$boot"
grep -q '^if false; then$' "$boot" || { echo "bootstrap.sh: root check not found"; exit 1; }
grep -qE '/etc/fog|/opt/fog' "$boot" && { echo "bootstrap.sh still looks for an install of this machine"; exit 1; }
up="$work/upstream"
co="$work/checkout"
git init -q -b main "$up"
git -C "$up" config user.email t@example.invalid
git -C "$up" config user.name t
git -C "$up" config commit.gpgsign false
mkdir -p "$up/bin" "$up/lib/common"
cp "$tree/lib/common/installlock.sh" "$up/lib/common/"
echo "echo LOCK-FILE-READ" >>"$up/lib/common/installlock.sh"
echo "$childInstaller" >"$up/bin/installfog.sh"
git -C "$up" add -A
git -C "$up" commit -q -m one
git clone -q "file://$up" "$co" || exit 1
one=$(git -C "$co" rev-parse HEAD)
git -C "$up" commit -q --allow-empty -m two
two=$(git -C "$up" rev-parse HEAD)
bootstrap() {
    out=$(cd "$work" && PATH="${gitstub:+$gitstub:}$PATH" OS=Linux linuxReleaseName=Ubuntu OSVersion=22 \
        timeout 60 bash "$boot" --git-path "$co" --branch main --yes </dev/null 2>&1)
    st=$?
}
hold "$lock"
gitstub=""
bootstrap
is "$st" 8 "it is refused"
has "$out" "process ID $holder," "it names the busy run"
is "$(git -C "$co" rev-parse HEAD origin/main)" "$one"$'\n'"$one" "it fetches and checks out nothing"
# git refuses the checkout of another user, and so must this.
gitstub="$work/git-refuses"
mkdir "$gitstub"
printf '#!/bin/bash\necho "fatal: detected dubious ownership" >&2\nexit 128\n' >"$gitstub/git"
chmod +x "$gitstub/git"
bootstrap
is "$st" 6 "a checkout that git refuses stops it, as before"
[[ $out != *LOCK-FILE-READ* ]] && ok "and it runs no file from there" || bad "and it runs no file from there"
gitstub=""
stop "$holder"
bootstrap
is "$st" 0 "it runs when no other run is busy"
is "$(git -C "$co" rev-parse HEAD)" "$two" "and moves the checkout"
has "$out" "INSTALLER RAN" "and its installer, a child, passes the lock"
git -C "$up" rm -q lib/common/installlock.sh
git -C "$up" commit -q -m "no lock file"
git -C "$co" pull -q
hold "$lock"
echo '#!/bin/bash
echo "OLD INSTALLER"' >"$up/bin/installfog.sh"
git -C "$up" commit -q -a -m old
bootstrap
is "$st" 0 "an older checkout without the lock file goes on"
has "$out" "OLD INSTALLER" "and starts its installer"
stop "$holder"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
