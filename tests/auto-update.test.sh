#!/bin/bash
#
# Opt-in unattended updates (--auto-update, fog-update.timer).
#
#   1. installer option parsing and the .fogsettings round trip
#   2. the unit files and update.conf render with only the allowed keys, and a
#      value outside the channel allowlist is refused
#   3. updatefog.sh --unattended reads only update.conf, and writes the status
#      file on success, failure and skip
#
# The code under test is extracted from bin/installfog.sh, bin/updatefog.sh and
# lib/common/functions.sh and evaluated here, not copied. No root, no systemd,
# no network, no database. Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
INSTALLER="$REPO/bin/installfog.sh"
UPDATER="$REPO/bin/updatefog.sh"

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
error_log="$WORK/error.log"
: > "$error_log"
version="1.6.0-test"
fogprogramdir="$WORK/opt/fog"
mkdir -p "$fogprogramdir"

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1

echo "== installer option parsing =="

opts="$(sed -n 's/^longopts="\(.*\)"$/\1/p' "$INSTALLER")"
[[ ,$opts, == *,auto-update::,* ]] && ok "installfog.sh declares auto-update:: (optional argument)" || bad "installfog.sh lacks auto-update::"
[[ ,$opts, == *,no-auto-update,* ]] && ok "installfog.sh declares no-auto-update" || bad "installfog.sh lacks no-auto-update"
uopts="$(sed -n 's/^longopts="\(.*\)"$/\1/p' "$UPDATER")"
for o in auto-update:: no-auto-update unattended; do
    [[ ,$uopts, == *,$o,* ]] && ok "updatefog.sh declares $o" || bad "updatefog.sh lacks $o"
done

arms=$(sed -n '/^        --auto-update)$/,/^        --kernel-backup-count)$/p' "$INSTALLER" | sed '$d')
[[ -n $arms ]] || bad "could not extract the --auto-update parse arms"
usage() { :; }
parse() {
    sAutoUpdate="" sNoAutoUpdate=""
    local optargs
    optargs=$(getopt -o "" -l "auto-update::,no-auto-update" -- "$@") || return 3
    eval set -- "$optargs"
    while :; do
        case $1 in
            --) break ;;
            *) eval "case \$1 in $arms *) break ;; esac" ;;
        esac
    done
}
# The extracted arms `exit` on a bad value, so each case runs in a subshell.
p() { ( parse "$@" >/dev/null 2>&1; echo "A=$sAutoUpdate N=$sNoAutoUpdate" ); }
pe() { ( parse "$@" >/dev/null 2>&1 ); echo $?; }
is "$(p --auto-update)" "A=on N=" "bare --auto-update means: follow the tracked channel"
is "$(p --auto-update=beta)" "A=beta N=" "--auto-update=beta"
is "$(p --auto-update=staging)" "A=patches N=" "a retired spelling folds to patches"
is "$(p --no-auto-update)" "A= N=1" "--no-auto-update"
is "$(pe --auto-update=rc)" "3" "rc is not an allowed auto-update channel"
is "$(pe --auto-update=bogus)" "3" "an unknown channel is refused"

echo "== resolveAutoUpdate =="

autoUpdateSystemdRunDir="$WORK/run-systemd"
mkdir -p "$autoUpdateSystemdRunDir"
mkdir -p "$WORK/bin"
printf '#!/bin/sh\nexit 0\n' > "$WORK/bin/systemctl"
chmod +x "$WORK/bin/systemctl"
PATH="$WORK/bin:$PATH"
( sAutoUpdate=on sNoAutoUpdate="" FOG_update_channel=patches FOG_auto_update=""
  resolveAutoUpdate >/dev/null; [[ $FOG_auto_update == patches ]] ) \
    && ok "bare --auto-update takes the tracked channel" || bad "bare --auto-update did not take the tracked channel"
( sAutoUpdate=on sNoAutoUpdate="" FOG_update_channel=rc FOG_auto_update=""
  resolveAutoUpdate >/dev/null; [[ $? -eq 3 && -z $FOG_auto_update ]] ) \
    && ok "bare --auto-update on the rc channel is refused" || bad "rc tracked channel was accepted"
( sAutoUpdate="" sNoAutoUpdate=1 FOG_auto_update=stable
  resolveAutoUpdate >/dev/null; [[ -z $FOG_auto_update ]] ) \
    && ok "--no-auto-update clears the setting" || bad "--no-auto-update left the setting"
( sAutoUpdate="" sNoAutoUpdate="" FOG_auto_update=beta
  resolveAutoUpdate >/dev/null; [[ $FOG_auto_update == beta ]] ) \
    && ok "a plain re-run keeps the recorded setting" || bad "plain re-run changed the setting"
( autoUpdateSystemdRunDir="$WORK/none" sAutoUpdate=stable sNoAutoUpdate="" FOG_auto_update=""
  out=$(resolveAutoUpdate); [[ $? -eq 0 && -z $FOG_auto_update && $out == *unsupported* ]] ) \
    && ok "without systemd: reported unsupported, nothing changed" || bad "no-systemd case wrong"

echo "== .fogsettings round trip =="

NEW="$fogprogramdir/.fogsettings"
FOG_auto_update=beta
FOG_update_channel=patches
writeUpdateFile
grep -qx "FOG_auto_update='beta'" "$NEW" && ok "writeUpdateFile records FOG_auto_update" || bad "FOG_auto_update not written: $(grep auto_update "$NEW")"
got=$( unset FOG_auto_update; . "$NEW" >/dev/null 2>&1; echo "$FOG_auto_update" )
is "$got" "beta" "it reads back from .fogsettings"
FOG_auto_update=""
writeUpdateFile
got=$( . "$NEW" >/dev/null 2>&1; echo "[${FOG_auto_update}]" )
is "$got" "[]" "an empty value (off) round-trips"

echo "== rendering =="

is "$(renderUpdateConf stable latest 1 | grep -v '^#')" $'channel=stable\nfos_channel=latest\nenabled=1' "update.conf holds exactly channel, fos_channel, enabled"
is "$(renderUpdateConf beta "" 1 | grep '^fos_channel')" "fos_channel=release" "an empty FOS channel means release"
for c in rc dev "stable;reboot" "" "stable
enabled=1"; do
    renderUpdateConf "$c" release 1 >/dev/null 2>&1 && bad "channel '$c' was accepted" || ok "channel '$(echo "$c" | head -c 20 | tr '\n' ' ')' refused"
done
renderUpdateConf stable newest 1 >/dev/null 2>&1 && bad "bad fos channel accepted" || ok "a FOS channel outside release/latest is refused"
renderUpdateConf stable release 2 >/dev/null 2>&1 && bad "bad enabled accepted" || ok "enabled other than 0/1 is refused"

svc="$(renderUpdateService /opt/fogproject/bin/updatefog.sh)"
is "$(grep -v '^$' <<<"$svc" | grep -o '^[A-Za-z]*=' | sort -u | tr '\n' ' ')" "After= Description= ExecStart= Type= Wants= " "service carries only the expected keys"
grep -qx 'Type=oneshot' <<<"$svc" && ok "service is Type=oneshot" || bad "service is not oneshot"
grep -qx 'ExecStart=/bin/bash /opt/fogproject/bin/updatefog.sh --unattended' <<<"$svc" && ok "service runs updatefog.sh --unattended and nothing else" || bad "ExecStart wrong"
grep -qi 'Environment\|EnvironmentFile' <<<"$svc" && bad "service carries environment input" || ok "service takes no environment input"
for bad_path in "relative/updatefog.sh" "/opt/my fog/bin/updatefog.sh" "/opt/fog%h/bin/updatefog.sh" '/opt/fog"x/bin/updatefog.sh'; do
    renderUpdateService "$bad_path" >/dev/null 2>&1 && bad "path '$bad_path' accepted" || ok "unsafe updater path refused: $bad_path"
done

tm="$(renderUpdateTimer)"
for l in 'OnCalendar=*-*-* 03:00' 'RandomizedDelaySec=1h' 'Persistent=true'; do
    grep -qxF "$l" <<<"$tm" && ok "timer has $l" || bad "timer lacks $l"
done

echo "== configureAutoUpdate writes root-readable files =="

autoUpdateConfFile="$WORK/etc/fog/update.conf"
autoUpdateUnitDir="$WORK/units"
sNoAutoUpdate="" FOG_auto_update=patches BOOT_fos_channel=latest FOG_git_path=/opt/fogproject
chown() { :; }
configureAutoUpdate >/dev/null 2>&1
unset -f chown
is "$(grep -v '^#' "$autoUpdateConfFile" | tr '\n' ' ')" "channel=patches fos_channel=latest enabled=1 " "update.conf written from the persisted values"
is "$(stat -c %a "$autoUpdateConfFile")" "644" "update.conf is mode 0644"
[[ -f $autoUpdateUnitDir/fog-update.service && -f $autoUpdateUnitDir/fog-update.timer ]] && ok "both units installed" || bad "units missing"
sNoAutoUpdate=1
configureAutoUpdate >/dev/null 2>&1
grep -qx 'enabled=0' "$autoUpdateConfFile" && ok "--no-auto-update marks update.conf enabled=0" || bad "enabled not cleared"

echo "== configureAutoUpdate warns when origin is unreachable =="

# A real checkout whose origin is a local path: no network, no credentials.
git init -q "$WORK/clone" >/dev/null 2>&1
git init -q --bare "$WORK/good.git" >/dev/null 2>&1
originProbe() {
    # $1: the origin URL. Prints the output and the status of configureAutoUpdate.
    git -C "$WORK/clone" remote remove origin >/dev/null 2>&1
    git -C "$WORK/clone" remote add origin "$1"
    rm -f "$autoUpdateUnitDir/fog-update.service" "$autoUpdateUnitDir/fog-update.timer"
    (
        sNoAutoUpdate="" FOG_auto_update=patches BOOT_fos_channel=latest FOG_git_path="$WORK/clone"
        chown() { :; }
        configureAutoUpdate 2>&1
        echo "rc=$?"
    )
}
out=$(originProbe "$WORK/does-not-exist.git")
[[ $out == *"cannot reach origin"* ]] && ok "an unreachable origin prints the warning" || bad "no warning for an unreachable origin: $out"
[[ $out == *"rc=0" ]] && ok "the warning does not change the return status" || bad "return status changed: $out"
[[ -f $autoUpdateUnitDir/fog-update.service && -f $autoUpdateUnitDir/fog-update.timer ]] && ok "the units are still written" || bad "units missing after the warning"
[[ $out == *"credentials"* ]] && ok "a non-GitHub origin is told to use a URL root can fetch" || bad "no generic advice: $out"
[[ $out != *"set-url origin https://github.com"* ]] && ok "no https fix is suggested for a non-GitHub origin" || bad "https fix suggested: $out"
# A fake ssh first on PATH fails every SSH probe with no network, and logs
# whether it saw an agent socket. The caller's agent and GIT_SSH_COMMAND must
# both be dropped, because the timer has neither.
mkdir -p "$WORK/fakebin"
printf '#!/bin/sh\n: > "%s/ssh-ran"\n[ -n "$SSH_AUTH_SOCK" ] && : > "%s/saw-agent"\nexit 255\n' "$WORK" "$WORK" > "$WORK/fakebin/ssh"
chmod +x "$WORK/fakebin/ssh"
out=$(PATH="$WORK/fakebin:$PATH" SSH_AUTH_SOCK=/nonexistent.sock GIT_SSH_COMMAND=true originProbe "git@github.com:FOGProject/fogproject.git")
[[ ! -e $WORK/saw-agent ]] && ok "the probe drops the caller's SSH agent" || bad "the probe passed SSH_AUTH_SOCK to ssh"
# ssh ran at all only if the caller's GIT_SSH_COMMAND=true was not used.
[[ -e $WORK/ssh-ran ]] && ok "the probe drops the caller's GIT_SSH_COMMAND" || bad "the caller's GIT_SSH_COMMAND was used"
if [[ $out == *"cannot reach origin"* ]]; then
    [[ $out == *"remote set-url origin https://github.com/FOGProject/fogproject.git"* && $out == *"remote set-url --push origin git@github.com:FOGProject/fogproject.git"* ]] \
        && ok "a GitHub SSH origin gets the https fetch / SSH push fix" || bad "fix text wrong: $out"
else
    bad "no warning for an unreachable GitHub SSH origin: $out"
fi
out=$(originProbe "$WORK/good.git")
[[ $out != *"cannot reach origin"* ]] && ok "a reachable origin prints no warning" || bad "warned on a reachable origin: $out"
[[ $out == *"rc=0" ]] && ok "a reachable origin returns 0" || bad "reachable origin status: $out"
# The checkout's core.sshCommand (a deploy key) is what the fetch uses, so
# the owner probe must use it too.
printf '#!/bin/sh\n: > "%s/deploy-key-ran"\nexit 255\n' "$WORK" > "$WORK/fakebin/deploy-ssh"
chmod +x "$WORK/fakebin/deploy-ssh"
git -C "$WORK/clone" config core.sshCommand "$WORK/fakebin/deploy-ssh"
out=$(PATH="$WORK/fakebin:$PATH" originProbe "git@github.com:FOGProject/fogproject.git")
[[ -e $WORK/deploy-key-ran ]] && ok "the owner probe uses the checkout's core.sshCommand" || bad "core.sshCommand ignored: $out"
git -C "$WORK/clone" config --unset core.sshCommand
# Root can reach origin, the checkout's owner cannot: the fetch would fail.
# The fake runuser passes the origin read through and fails only ls-remote.
printf '#!/bin/sh\nshift 3\ncase "$*" in *ls-remote*) exit 1 ;; esac\nexec "$@"\n' > "$WORK/fakebin/runuser"
chmod +x "$WORK/fakebin/runuser"
out=$(repoOwner() { echo alice; }; PATH="$WORK/fakebin:$PATH" originProbe "$WORK/good.git")
[[ $out == *"cannot reach origin"* ]] && ok "an origin only root can reach prints the warning" || bad "no warning when the owner probe fails: $out"
# A token in an https origin is not printed. Port 1 refuses at once.
out=$(originProbe "https://someone:SECRETTOKEN@127.0.0.1:1/fog.git")
[[ $out == *"cannot reach origin"* && $out != *SECRETTOKEN* && $out == *"https://127.0.0.1:1/fog.git"* ]] \
    && ok "the warning strips credentials from the origin URL" || bad "credential handling: $out"

echo "== updatefog.sh --unattended =="

body=$(sed -n '/^updateConfFile=/,/^trap finishUpdate EXIT$/p' "$UPDATER" | sed '$d')
[[ -n $body ]] || bad "could not extract the unattended helpers from updatefog.sh"

conf() { printf '%s\n' "$@" > "$WORK/update.conf"; chmod 644 "$WORK/update.conf"; }
load() { ( eval "$body"; loadUpdateConf "$WORK/update.conf" "$(id -u)" >/dev/null 2>&1; echo "$? [$updateConfChannel] [$updateConfFos] [$updateConfEnabled]" ); }
conf "channel=stable" "fos_channel=latest" "enabled=1"
is "$(load)" "0 [stable] [latest] [1]" "a valid update.conf loads"
conf "channel=rc" "enabled=1"
[[ $(load) == 1* ]] && ok "a channel outside the allowlist is refused" || bad "rc accepted from update.conf"
conf "channel=stable" "enabled=1" 'extra=$(touch x)'
[[ $(load) == 1* ]] && ok "an unknown key is refused" || bad "unknown key accepted"
conf "channel=stable" "enabled=1" 'fos_channel=$(id)'
[[ $(load) == 1* ]] && ok "a value with shell syntax is refused" || bad "shell value accepted"
conf "channel=stable" "enabled=1"
chmod 666 "$WORK/update.conf"
[[ $(load) == 1* ]] && ok "a world-writable update.conf is refused" || bad "world-writable accepted"
chmod 644 "$WORK/update.conf"
[[ $(( $(id -u) + 1 )) -gt 0 ]] && { ( eval "$body"; loadUpdateConf "$WORK/update.conf" "$(( $(id -u) + 4242 ))" >/dev/null 2>&1 ) \
    && bad "ownership not checked" || ok "a file not owned by the required uid is refused"; }

# The active-task check: a count above zero skips, an unanswerable database too.
cat > "$WORK/bin/fakesql" <<'SQL'
#!/bin/sh
[ "$FAKE_SQL" = fail ] && exit 1
echo "$FAKE_SQL"
SQL
chmod +x "$WORK/bin/fakesql"
atc() { ( eval "$body"; sqlclient="$WORK/bin/fakesql" DB_user=u DB_password=p error_log="$WORK/log" FAKE_SQL="$1" activeTaskCount ); }
is "$(atc 0)" "0" "no active task: the run proceeds"
is "$(atc 3)" "3" "active tasks are counted"
atc fail >/dev/null 2>&1 && bad "a database failure counted as zero tasks" || ok "an unanswerable database is not read as zero tasks"
grep -q "skipped" <(sed -n '/^if \[\[ -n \$unattended \]\]; then$/,/^fi$/p' "$UPDATER") && ok "updatefog.sh skips on active tasks" || bad "no skip path"

mkdir -p "$WORK/checkout/packages/web/src/Base"
echo "define('FOG_VERSION', '9.9.9');" > "$WORK/checkout/packages/web/src/Base/System.php"
status="$WORK/var/update-status.json"
runstatus() {
    # $1: snippet standing in for the run, ending in an exit
    rm -f "$status"
    (
        eval "$body"
        updateStatusFile="$status" error_log="$WORK/log" FOG_update_channel=beta unattended=1
        FOG_git_path="$WORK/checkout"
        updateStartedAt=$(date -u +%Y-%m-%dT%H:%M:%SZ)
        versionBefore=1.0.0
        trap finishUpdate EXIT
        eval "$1"
    ) >/dev/null 2>&1
}
field() { sed -n "s/^  \"$1\": \"\(.*\)\",\{0,1\}$/\1/p" "$status"; }
runstatus 'exit 0'
is "$(field result)" "success" "status: success is recorded"
is "$(field version_before)/$(field version_after)" "1.0.0/9.9.9" "status: version before and after"
is "$(field channel)" "beta" "status: channel"
is "$(field log)" "$WORK/log" "status: log path"
[[ -n $(field started) && -n $(field ended) ]] && ok "status: start and end times" || bad "status times missing"
is "$(stat -c %a "$status")" "644" "status file is world-readable"
runstatus 'exit 4'
is "$(field result)" "failure" "status: failure is recorded"
is "$(field version_after)" "1.0.0" "status: a failed run keeps the version before"
runstatus 'updateResult=skipped; updateDetail="2 imaging task(s) active"; exit 0'
is "$(field result)" "skipped" "status: skip is recorded"
is "$(field detail)" "2 imaging task(s) active" "status: skip reason"
python3 -c 'import json,sys; json.load(open(sys.argv[1]))' "$status" 2>/dev/null && ok "status file is valid JSON" || bad "status file is not valid JSON"

# --unattended takes no other input.
ret=$(cd "$WORK" && bash "$UPDATER" --unattended --channel beta 2>&1; echo "rc=$?")
[[ $ret == *"takes no other option"*"rc=1" || $ret == *"must be run as root"* ]] \
    && ok "--unattended with another option is refused" || bad "--unattended accepted an extra option: $ret"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
