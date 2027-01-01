#!/bin/bash
#
# Opt-in unattended updates (--auto-update, fog-update.timer).
#
#   1. installer option parsing and the .fogsettings round trip
#   2. the unit files and update.conf render with only the allowed keys, and a
#      value outside the channel allowlist is refused
#   3. updatefog.sh --unattended reads only update.conf, and writes the status
#      file on success, failure and skip
#   4. the update log, which every user of the server can read, holds only step
#      lines and the updater's own messages (#3667). The whole script runs for
#      this, against a local origin and a stub installer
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

WORK=$(mktemp -d) || exit 1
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
is "$(p --auto-update=rc)" "A=rc N=" "--auto-update=rc (#4491)"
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
  resolveAutoUpdate >/dev/null; [[ $FOG_auto_update == rc ]] ) \
    && ok "bare --auto-update follows the rc channel" || bad "rc tracked channel was refused"
( sAutoUpdate="" sNoAutoUpdate="" sFOG_update_channel=patches recordedUpdateChannel=staging FOG_auto_update=stable
  resolveAutoUpdate >/dev/null; [[ $FOG_auto_update == stable ]] ) \
    && ok "--channel with the recorded channel keeps the channel of the timer" || bad "the timer lost its own channel"
lines=$(sed -n '/^recordedUpdateChannel=/,/^resolveAutoUpdate/p' "$INSTALLER")
( FOG_update_channel=beta sFOG_update_channel=rc sAutoUpdate="" sNoAutoUpdate="" FOG_auto_update=beta
  eval "$lines" >/dev/null; [[ $FOG_auto_update == rc && $FOG_update_channel == rc ]] ) \
    && ok "installfog.sh reads the recorded channel before it changes it" || bad "installfog.sh lost the recorded channel"
( sAutoUpdate="" sNoAutoUpdate="" sFOG_update_channel=rc recordedUpdateChannel=beta FOG_auto_update=beta
  out=$(resolveAutoUpdate); resolveAutoUpdate >/dev/null
  [[ $FOG_auto_update == rc && $out == *"follow the rc channel"* ]] ) \
    && ok "--channel moves the unattended updates with it (#4491)" || bad "the timer kept the old channel"
( sAutoUpdate="" sNoAutoUpdate="" sFOG_update_channel=rc FOG_auto_update=""
  resolveAutoUpdate >/dev/null; [[ -z $FOG_auto_update ]] ) \
    && ok "--channel does not turn unattended updates on" || bad "--channel turned unattended updates on"
( sAutoUpdate=stable sNoAutoUpdate="" sFOG_update_channel=rc FOG_auto_update=beta
  resolveAutoUpdate >/dev/null; [[ $FOG_auto_update == stable ]] ) \
    && ok "a named --auto-update channel wins over --channel" || bad "--channel replaced the named channel"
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
for c in dev "stable;reboot" "" "stable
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
is "$(load)" "0 [rc] [] [1]" "the rc channel loads (#4491)"
conf "channel=dev" "enabled=1"
[[ $(load) == 1* ]] && ok "a channel outside the allowlist is refused" || bad "dev accepted from update.conf"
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

# A storage node asks the views first. This client signs in only SQL_USER with
# the password in MYSQL_PWD, wants the option NEED_OPT when that is set, knows
# three queries, and answers by the database, its last argument: ANSWERS holds
# "database=count", "database.host=" and "database.root=" words.
cat > "$WORK/bin/nodesql" <<'SQL'
#!/bin/sh
user="" query="" opt="" db=""
for a in "$@"; do
    case $a in
        --user=*) user=${a#--user=} ;;
        --execute=*) query=${a#--execute=} ;;
        --ssl-mode=* | --skip-ssl) opt=$a ;;
        -p* | --password*) echo "password-on-the-command-line" >> "$ASKED"; exit 1 ;;
        -*) ;;
        *) db=$a ;;
    esac
done
[ "$MYSQL_PWD" = p ] && [ "$user" = "$SQL_USER" ] || exit 1
if [ -n "$NEED_OPT" ] && [ "$opt" != "$NEED_OPT" ]; then
    [ "$query" = "SELECT 1" ] || echo "refused:$db" >> "$ASKED"
    exit 1
fi
[ "$query" = "SELECT 1" ] && exit 0
case $query in
    "SELECT COUNT(*) FROM tasks WHERE taskStateID IN (0,1,2,3)") key=$db ;;
    "SELECT settingValue FROM globalSettings WHERE settingKey='FOG_WEB_HOST'") key=$db.host ;;
    "SELECT settingValue FROM globalSettings WHERE settingKey='FOG_WEB_ROOT'") key=$db.root ;;
    *) echo "unknown-query" >> "$ASKED"; exit 1 ;;
esac
echo "$db${opt:+:$opt}" >> "$ASKED"
for pair in $ANSWERS; do
    [ "${pair%%=*}" = "$key" ] && { echo "${pair#*=}"; exit 0; }
done
exit 1
SQL
chmod +x "$WORK/bin/nodesql"
# The real TLS detection of the installer.
tlsfn=$(sed -n '/^detectMysqlSslOption() {$/,/^}$/p' "$FUNCS")
[[ -n $tlsfn ]] || bad "could not extract detectMysqlSslOption"
# $1: DB_user, $2: DB_name, $3: the answers, $4: the option the server wants,
# $5: mysqlsslopt at the start. Prints "status count|databases asked".
ask() {
    : > "$WORK/asked"
    ( eval "$body"; eval "$tlsfn"
      sqlclient="$WORK/bin/nodesql" DB_user="$1" DB_name="$2" DB_password=p error_log="$WORK/log" mysqlsslopt="$5"
      export ASKED="$WORK/asked" ANSWERS="$3" SQL_USER="$1" NEED_OPT="$4"
      n=$(activeTaskCount); echo "$? $n|$(paste -sd ' ' "$ASKED")" )
}
is "$(ask fogstorage fog "fog_node=2 fog=5")" "0 2|fog_node" "a node asks fog_node first"
is "$(ask fogstorage fog "fog=5")" "0 5|fog_node fog" "a node falls back to fog when fog_node fails"
is "$(ask fogstorage fog "")" "1 |fog_node fog fog_node:--ssl-mode=DISABLED fog:--ssl-mode=DISABLED" "a node with no database that answers fails, with the TLS option too"
is "$(ask fogstorage fog "fog_node=x fog=5")" "1 |fog_node" "an answer that is not a number is a failure"
is "$(ask fogmaster fog "fog_node=2 fog=5")" "0 5|fog" "a normal server asks fog"
is "$(ask fogmaster fog "fog_node=2")" "1 |fog fog:--ssl-mode=DISABLED" "and never asks fog_node"
is "$(ask fogstorage imaging "imaging_node=4 fog_node=2")" "0 4|imaging_node" "a node with its own DB_name"
is "$(ask fogstorage "" "fog_node=2")" "0 2|fog_node" "no DB_name means fog"
is "$(ask fogstorage fog "fog_node=2" --skip-ssl)" "0 2|refused:fog_node refused:fog fog_node:--skip-ssl" "a server without TLS is asked again with the option that works"
is "$(ask fogstorage fog "fog_node=2" --ssl-mode=DISABLED)" "0 2|refused:fog_node refused:fog fog_node:--ssl-mode=DISABLED" "also with the MySQL spelling"
is "$(ask fogmaster fog "fog=1" --skip-ssl --skip-ssl)" "0 1|fog:--skip-ssl" "an option that is set already is used from the start"
is "$(ask fogstorage fog "" --skip-ssl)" "1 |refused:fog_node refused:fog fog_node:--skip-ssl fog:--skip-ssl" "no answer with the option either fails"
is "$(ask fogstorage fog "fog_node=2" --nope)" "1 |refused:fog_node refused:fog" "no option that connects fails"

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

echo "== the last successful update =="

# $1: the owner the previous file must have. Prints the two fields after a
# failed run that found the previous file $status.
carry() {
    ( eval "$body"
      updateStatusFile="$status" updateLogFile="$WORK/var/update-log.txt" error_log="$WORK/log" updateOwner="$1"
      writeUpdateStatus failure "exit status 1" 1.0.0 ) >/dev/null 2>&1 || echo "status not written"
    echo "[$(field last_success_ended)] [$(field last_success_version)]"
}
prev() { printf '{\n  "ended": "2026-12-20T03:10:00Z",\n  "version_after": "%s",\n  "result": "%s",\n%s  "log": "x"\n}\n' "$1" "$2" "$3" > "$status"; }
seeded=$'  "last_success_ended": "2026-12-19T03:10:00Z",\n  "last_success_version": "1.9.0-beta.7",\n'
me=$(id -u)
prev 1.9.0-beta.8 failure "$seeded"
is "$(carry "$me")" "[2026-12-19T03:10:00Z] [1.9.0-beta.7]" "a failure carries the last success over"
is "$(carry "$me")" "[2026-12-19T03:10:00Z] [1.9.0-beta.7]" "and so does the failure after it"
prev 1.9.0-beta.8 success ""
is "$(carry "$me")" "[2026-12-20T03:10:00Z] [1.9.0-beta.8]" "a success from before these fields is carried over"
prev 1.9.0-beta.8 failure "$seeded"
is "$(carry "$((me + 4242))")" "[] []" "a previous file root does not own is not carried over"
prev 1.9.0-beta.8 failure "$seeded"
mv "$status" "$WORK/real.json" && ln -s "$WORK/real.json" "$status"
is "$(carry "$me")" "[] []" "a symbolic link is not carried over"
rm -f "$status"
is "$(carry "$me")" "[] []" "a missing file gives empty values, and the status is written"
head -c 4096 /dev/urandom > "$status"
is "$(carry "$me")" "[] []" "a damaged file gives empty values, and the status is written"
prev x failure $'  "last_success_ended": "yesterday",\n  "last_success_version": "<b>1</b>",\n'
is "$(carry "$me")" "[] []" "a value this script does not write is not carried over"

echo "== step lines =="

# Lines through the real filter, with the real source as the installer that ran.
steps() { ( eval "$body"; FOG_git_path="$REPO"; updateStepLines ); }
# Every dots call an update can print goes through the real dots(). A variable
# is expanded from the samples below. One with no sample expands to nothing and
# fails here, so a new variable gets a review before it reaches the log. The two
# that must never pass hold a marker.
SVC_user=MARKER currentwebhost=MARKER
branch=working-1.9 ipxeVer=v2.0.0-fog.8 pluginsVer=v1.6.37 zone=web backend=firewalld
x=php8.3-fpm want=php8.3-ssh2 label="PHP CLI" toInstall="a b c" sslenabled=" (Forced SSL)"
serviceItem=FOGScheduler.service retired=FOGSnapinReplicator WEB_server_engine=nginx
servicelogs=/opt/fog/log fqdn=fog.example.com short=fog nodeRegName=node-2
serverIpWas=10.0.0.1 NET_fog_server_ip=fd00::5
passed=0 dropped=0 wrong=""
rendered="$WORK/steps.in"
while IFS= read -r call; do
    eval "set -- php8.3-gd; $call" >> "$rendered"
    echo OK >> "$rendered"
done < <(grep -hoE "(^|[^a-zA-Z_])dots +(\"[^\"]*\"|'[^']*')" "$REPO"/lib/common/{functions,update,utils,config}.sh "$INSTALLER" | sed 's/^[^d]//')
steps < "$rendered" > "$WORK/steps.out"
while IFS= read -r line; do
    if grep -qxF -- "$line" "$WORK/steps.out"; then
        [[ $line == *MARKER* ]] && wrong+="passed: $line; " || passed=$((passed + 1))
    else
        [[ $line == *MARKER* ]] && dropped=$((dropped + 1)) || wrong+="dropped: $line; "
    fi
done < "$rendered"
[[ -z $wrong && $passed -gt 150 ]] && ok "every reviewed step text passes ($passed)" || bad "$passed passed, wrong: $wrong"
is "$dropped" "5" "the texts with the service account name or a database value do not"
is "$(printf ' * Updating Database%s\n' "....Failed! (s3cret here)" | steps)" " * Updating Database....Failed!" "a note after the result is cut"
is "$(printf ' * Checking PHP CLI extensions%s\n' "....Missing: pcntl ssh2" "....Missing: /etc/x" "....Missing: a=b" | steps)" " * Checking PHP CLI extensions....Missing: pcntl ssh2" "missing PHP extensions are named, and nothing else passes there"

mkdir -p "$WORK/co/bin/error_logs" "$WORK/co/lib"
echo 'dots "Fixed text"' > "$WORK/co/lib/a.sh"
echo 'dots "hunter2 text"' > "$WORK/co/bin/error_logs/raw.log"
is "$(printf ' * %s....OK\n' "Fixed text" "hunter2 text" "Checking out dev-branch.....hunter2" \
    | ( eval "$body"; FOG_git_path="$WORK/co"; updateStepLines ))" " * Fixed text....OK" "a raw log adds no text to the allowlist, and padding hides no word"

echo "== updatefog.sh --unattended, the whole script =="

origin="$WORK/origin" co="$WORK/box" fogdir="$WORK/fogdir"
ulog="$WORK/e2e/update-log.txt"
mkdir -p "$fogdir" "$WORK/e2e" "$WORK/e2etmp"
git init -q -b dev-branch "$origin"
git -C "$origin" config user.email t@example.invalid
git -C "$origin" config user.name t
git -C "$origin" config commit.gpgsign false
mkdir -p "$origin/bin" "$origin/lib/common" "$origin/packages/web/src/Base"
cp "$REPO"/lib/common/{functions,update,repoowner}.sh "$origin/lib/common/"
# The real one uses /run of this machine (tests/installer-lock.test.sh runs it).
echo 'takeInstallLock() { :; }' > "$origin/lib/common/installlock.sh"
# The real config.sh links systemd units on the host.
echo 'FOG_git_path="$(cd "$workingdir/.." && pwd)"' > "$origin/lib/common/config.sh"
printf 'error_logs/\n' > "$origin/.gitignore"
sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' \
    -e "s#^updateConfFile=.*#updateConfFile=$WORK/update.conf#" \
    -e "s#^updateStatusFile=.*#updateStatusFile=$WORK/e2e/update-status.json#" \
    -e "s#^updateLogFile=.*#updateLogFile=$ulog#" \
    -e "s#^updateOwner=0#updateOwner=$me#" \
    -e "s#uid=\"\${2:-0}\"#uid=\"\${2:-$me}\"#" "$UPDATER" > "$origin/bin/updatefog.sh"
printf "FOG_os_name='Test'\nsqlclient='%s/bin/fakesql'\n" "$WORK" > "$fogdir/.fogsettings"
# $1: the version, $2: the stub installer's end. It prints what an installer
# prints: steps, and the output of tools.
release() {
    echo "define('FOG_VERSION', '$1');" > "$origin/packages/web/src/Base/System.php"
    {
        echo '. ../lib/common/functions.sh >/dev/null 2>&1'
        echo 'exitFail=1 error_log=/dev/null'
        echo 'echo "   Management Password: hunter2"'
        echo 'dots "Backing up database"; echo Done'
        echo 'echo " * Database password hunter2.....OK"'
        echo 'echo " * mysql -u fog -phunter2"'
        echo 'dots "Updating Database"; printf "line one\nhunter2 line two\nOK\n"'
        echo 'user=MARKER; dots "Setting up $user password"; echo OK'
        echo 'printf " * \033[31mhunter2\033[0m....OK\n * Restarting\007....\033[32mOK\033[0m\n"'
        echo 'dots "Restoring customizations"; echo "Skipped (hunter2)"'
        echo "$2"
    } > "$origin/bin/installfog.sh"
    git -C "$origin" add -A
    git -C "$origin" commit -q -m "$1"
}
e2e() {
    ( cd "$co/bin" && unset FOG_UPDATE_RELAUNCHED FOG_UPDATE_ORIGIN FOG_UPDATE_COPY \
        && FAKE_SQL="${FAKE_SQL:-0}" fogprogramdir="$fogdir" TMPDIR="$WORK/e2etmp" bash updatefog.sh --unattended ) > "$WORK/e2e.out" 2>&1
    echo $?
}
status="$WORK/e2e/update-status.json"
conf "channel=patches" "fos_channel=release" "enabled=1"
release 1.8.1.1 'exit 0'
git clone -q "$origin" "$co"
release 1.8.1.2 'exit 0'
is "$(e2e)" "0" "a successful run exits 0"
is "$(field result) $(field version_before) $(field version_after)" "success 1.8.1.1 1.8.1.2" "the status names the success"
is "$(field last_success_ended)|$(field last_success_version)" "$(field ended)|1.8.1.2" "a success is the last success"
[[ -n $(field ended) ]] && ok "with an end time" || bad "no end time"
is "$(sed 's/\.\.\.*/../; s/started .*/started/' "$ulog")" " * Unattended update started
 * Channel patches (dev-branch), installed version 1.8.1.1
 * Fetching FOG (dev-branch)..OK
 * Checking out dev-branch..OK
 * Fast-forwarding to origin/dev-branch..OK
 * The installer on dev-branch does not support --fos-channel yet.
 * Backing up database..Done
 * Restoring customizations..Skipped
 * Update completed successfully.
Result: success. FOG 1.8.1.1 -> 1.8.1.2." "the log holds the step lines and the updater's messages, and nothing else"
grep -q 'hunter2' "$co/bin/error_logs/fog_update_error.log" && ok "the raw log has the rest" || bad "the stub installer printed no secret, so nothing was proved"
is "$(stat -c %a "$ulog") $(stat -c %a "$co/bin/error_logs/fog_update_error.log")" "644 600" "everybody can read the update log, and only its owner the raw log"
is "$(ls -A "$WORK/e2e" "$WORK/e2etmp" | grep -v '^$\|:$' | tr '\n' ' ')" "update-log.txt update-status.json " "no temporary file is left"
last=$(field ended)

release 1.8.1.3 'dots "Restarting"; errorStat 1; exit 4'
is "$(e2e)" "4" "a failed run exits with the installer's status"
is "$(field result) $(field last_success_ended) $(field last_success_version)" "failure $last 1.8.1.2" "a failure keeps the last success"
is "$(tail -n 1 "$ulog")" "Result: failure (exit status 4). Full log, for root: $co/bin/error_logs/fog_update_error.log" "the last line names the raw log"
grep -q 'hunter2' "$ulog" && bad "a secret is in the log of a failure" || ok "the log of a failure holds no secret"

mv "$origin" "$origin.gone"
is "$(e2e)" "1" "a failed fetch fails the run"
is "$(sed 's/\.\.\.*/../' "$ulog" | sed -n 3,4p)" " * Fetching FOG (dev-branch)..Failed!
 * Git update failed -- nothing was installed." "and the installer does not run"
mv "$origin.gone" "$origin"

FAKE_SQL=2 e2e >/dev/null
is "$(field result) $(field last_success_ended) $(field last_success_version)" "skipped $last 1.8.1.2" "a skipped run keeps the last success"
is "$(tail -n 2 "$ulog")" " * 2 imaging task(s) active; skipping this run.
Result: skipped (2 imaging task(s) active)." "the log is replaced, and says why the run was skipped"

# A run that the lock refuses ends before the configuration is loaded.
cp "$co/lib/common/installlock.sh" "$WORK/installlock.saved"
echo 'takeInstallLock() { echo " * Another run is busy."; return 1; }' > "$co/lib/common/installlock.sh"
is "$(e2e)" "0" "a run that the lock refuses exits 0"
is "$(field result) $(field channel)" "skipped patches" "its status names the channel of update.conf"
conf "channel=patches" "enabled=9"
is "$(e2e) $(field result) [$(field channel)]" "0 skipped []" "an update.conf that does not load leaves the channel empty"
is "$(sed 's/started .*/started/' "$ulog")" " * Unattended update started
 * Another run is busy.
Result: skipped (another FOG installation or update is running)." "and adds no line to the log"
conf "channel=patches" "fos_channel=release" "enabled=1"
cp "$WORK/installlock.saved" "$co/lib/common/installlock.sh"

conf "channel=patches" "enabled=9"
is "$(e2e)" "1" "a refused update.conf fails the run"
is "$(sed -n 2p "$ulog")" " * $WORK/update.conf: enabled must be 0 or 1." "the log says what was refused"

echo "== nothing new =="

# Stubs for the two things nothingNew asks: the FOS API and the xattr of a
# downloaded file. A tag is kept beside its file, quoted as the installer does.
mkdir -p "$WORK/stubs" "$WORK/web/commons" "$WORK/web/service/ipxe"
cat > "$WORK/stubs/curl" <<SH
#!/bin/sh
: > "$WORK/api-asked"
[ "\$FAKE_FOS" = fail ] && exit 22
printf '{"tag_name":"%s"}\n' "\$FAKE_FOS"
SH
printf '#!/bin/sh\n[ "$1 $2 $3" = "-q -g tag_name" ] && cat "$4.tag"\n' > "$WORK/stubs/attr"
chmod +x "$WORK/stubs/curl" "$WORK/stubs/attr"
git init -q "$WORK/nn" >/dev/null 2>&1
git -C "$WORK/nn" -c user.email=t@example.invalid -c user.name=t -c commit.gpgsign=false commit -q --allow-empty -m a
head=$(git -C "$WORK/nn" rev-parse HEAD)
other=0000000000000000000000000000000000000000
record="$WORK/install-commit"
stamp() { printf '"%s"\n' "$1" > "$WORK/web/service/ipxe/bzImage.tag"; printf '"%s"\n' "${2:-$1}" > "$WORK/web/service/ipxe/init.xz.tag"; }
reset_nn() {
    echo "$head" > "$record"
    rm -f "$WORK/nn/packages/web/commons/version.php"
    printf "<?php\ndefine('FOG_COMMIT', '%s');\ndefine('FOG_COMMIT_TIME', '1');\n" "$head" > "$WORK/web/commons/commit.php"
    stamp 20261201
    rm -f "$WORK/api-asked" "$WORK/nn/lib/stray"
}
# Prints the status of nothingNew. $1: assignments that change the defaults.
nn() {
    ( eval "$body"
      FOG_git_path="$WORK/nn" webdirdest="$WORK/web/" installRecordFile="$record" updateOwner="$me"
      version=1.9.0-beta.1 sfoschannel="" BOOT_fos_channel="" inetConnectTimeout=1 inetMaxTime=1
      error_log="$WORK/log" FAKE_FOS=20261201
      export FAKE_FOS
      PATH="$WORK/stubs:$PATH"
      eval "$1"
      fake="$version"; fogVersionIn() { echo "$fake"; }
      nothingNew >/dev/null 2>&1; echo $? )
}
reset_nn
is "$(nn)" "0" "everything equal: nothing to install"
is "$(nn 'FAKE_FOS=fail')" "1" "an API that fails or is rate-limited installs"
is "$(nn 'FAKE_FOS=20261227')" "1" "a newer FOS Latest installs"
is "$(nn 'FAKE_FOS=null')" "1" "a null tag from the API installs"
is "$(nn 'updateOwner=$((me + 4242))')" "1" "a record root does not own installs"
is "$(nn 'webdirdest=')" "1" "an unknown web root installs"
echo "$other" > "$record"
is "$(nn)" "1" "a checkout that is not the last finished install installs"
rm -f "$record"
is "$(nn)" "1" "no record installs"
echo "$head" > "$record.real"
ln -s "$record.real" "$record"
is "$(nn)" "1" "a record that is a link installs"
rm -f "$record"
reset_nn
sed -i "s/$head/$other/" "$WORK/web/commons/commit.php"
is "$(nn)" "1" "another commit in the web tree installs"
rm -f "$WORK/web/commons/commit.php"
is "$(nn)" "1" "a missing commit.php installs"
reset_nn
mkdir -p "$WORK/nn/lib"; : > "$WORK/nn/lib/stray"
is "$(nn)" "1" "a checkout that is not clean installs"
reset_nn
stamp 20261201 20261101
is "$(nn)" "1" "an init.xz from another FOS release installs"
reset_nn
rm -f "$WORK/web/service/ipxe/bzImage.tag"
is "$(nn)" "1" "a kernel with no tag installs"
for tag in "" null "a b"; do
    reset_nn
    stamp "$tag"
    is "$(nn "FAKE_FOS='$tag'")" "1" "the tag '$tag' on both sides is not current"
done
reset_nn
stamp 1.9.1
is "$(nn 'version=1.9.1 FAKE_FOS=fail')" "0" "a release compares with the FOS release of its own tag"
[[ ! -e $WORK/api-asked ]] && ok "and does not ask the API" || bad "the API was asked for a release"
is "$(nn 'version=1.9.1 sfoschannel=latest')" "1" "a release on the latest channel wants FOS Latest"
is "$(nn 'version=1.9.1 BOOT_fos_channel=latest')" "1" "so does one whose .fogsettings says latest"
is "$(nn 'version=1.9.1 BOOT_fos_channel=latest sfoschannel=release')" "0" "update.conf wins over .fogsettings"
# A shallow clone of a branch has no version.php and reads as a release. The
# installer gives it FOS Latest (unreleasedCheckout).
stamp 20261201
git -C "$WORK/nn" checkout -q -B stable
is "$(nn 'version=1.9.1')" "0" "a branch that only reads as a release compares with FOS Latest"
is "$(nn 'version=1.9.1 sfoschannel=release')" "1" "unless the release channel is chosen"
git -C "$WORK/nn" checkout -q -B master
is "$(nn 'version=1.9.1')" "1" "master is a release"

# A storage node gets these two files from the main server, with no tag.
files() { echo x > "$WORK/web/service/ipxe/bzImage"; echo x > "$WORK/web/service/ipxe/init.xz"; }
untagged() { reset_nn; files; rm -f "$WORK/web/service/ipxe/"*.tag; }
untagged
is "$(nn 'FOG_install_type=S')" "0" "node: a file from the main server is current"
is "$(nn 'FOG_install_type=s')" "0" "node: also with a small s"
is "$(nn 'FOG_install_type=N')" "1" "server: a file with no tag installs"
is "$(nn 'FOG_install_type=S; command() { [[ $2 == attr ]] && return 1; builtin command "$@"; }; attr() { return 127; }')" "1" "node: without the attr command it installs"
: > "$WORK/web/service/ipxe/init.xz"
is "$(nn 'FOG_install_type=S')" "1" "node: an empty file installs"
rm -f "$WORK/web/service/ipxe/init.xz"
is "$(nn 'FOG_install_type=S')" "1" "node: a missing file installs"
reset_nn
files
stamp 20261101
is "$(nn 'FOG_install_type=S')" "1" "node: a tag that differs still installs"
rm -f "$WORK/web/service/ipxe/bzImage" "$WORK/web/service/ipxe/init.xz"

echo "== the record of a finished install =="

rec() {
    ( . "$REPO/lib/common/repoowner.sh"; . "$REPO/lib/common/functions.sh" >/dev/null 2>&1
      FOG_git_path="$WORK/nn" installRecordFile="$WORK/lib/install-commit" error_log="$WORK/log"
      eval "$1" >/dev/null 2>&1; cat "$installRecordFile" 2>/dev/null )
}
is "$(rec 'startInstallRecord; finishInstallRecord')" "$head" "an install that ends writes its commit"
is "$(stat -c %a "$WORK/lib/install-commit") $(ls -A "$WORK/lib")" "644 install-commit" "in one readable file"
is "$(rec 'startInstallRecord')" "" "an install that stops leaves no record of the one before"
is "$(rec 'startInstallRecord; installRetry=1; finishInstallRecord')" "" "nor does one with a step to repeat"
is "$(rec 'startInstallRecord; _reportNodeStepFailure 1 "" "x"; finishInstallRecord')" "" "such as a node step that failed"
is "$(rec 'startInstallRecord; php_apk=; _rootCodeScript() { return 1; }; _enrollMainNodeKey; finishInstallRecord')" "" "or the main server's node key"
mkdir -p "$WORK/nn/lib"; : > "$WORK/nn/lib/stray"
is "$(rec 'startInstallRecord; finishInstallRecord')" "" "a changed checkout writes none"
rm -f "$WORK/nn/lib/stray"
: > "$WORK/nn/DECISIONS.md"
is "$(rec 'startInstallRecord; finishInstallRecord')" "$head" "a note beside the installer's folders does not matter"
rm -f "$WORK/nn/DECISIONS.md"
is "$(rec 'exitFail=1; startInstallRecord; finishInstallRecord')" "" "-X, which carries on after a failure, writes none"
is "$(rec 'startInstallRecord; _warnPoolReadMainNotReady; finishInstallRecord')" "" "nor does a node whose main server is not ready"
# Every step that says it failed and carries on, by its text. A new one that a
# later run can repair belongs here too.
missing=""
while IFS= read -r text; do
    grep -B2 -F -- "$text" "$REPO/lib/common/functions.sh" | grep -q 'installRetry=1' || missing+="$text; "
done <<'TXT'
Could not apply all firewall rules
At least one kernel could not be signed
At least one rEFInd binary could not be signed
At least one iPXE binary could not be signed
At least one custom kernel could not be signed
Could not download efitools ${ver}
Could not update the system trust store at
could not install the daily web certificate renewal job
Could not publish the local ESP boot archives to
Skipped (unavailable)
The storage groups could not be listed, so no script folders
The script folders of storage group ${id} could not be made
TXT
is "$missing" "" "each step that a later run can repair asks for that run"
is "$(rec 'FOG_git_path=$WORK/none; startInstallRecord; finishInstallRecord; echo "rc $?" > "$installRecordFile"')" "rc 0" "a folder that is no checkout does not fail the install"
# Where installfog.sh calls them.
started=$(grep -n '^ *startInstallRecord$' "$INSTALLER" | cut -d: -f1)
first=$(grep -n '^ *applySystemHostname$' "$INSTALLER" | cut -d: -f1)
[[ -n $started && -n $first && $started -lt $first ]] && ok "the record goes before the first change" || bad "startInstallRecord at '$started', first change at '$first'"
is "$(grep -A1 '^ *pruneInstallBackups$' "$INSTALLER" | grep -c '^ *finishInstallRecord$')" "2" "and is written after the last step, on a server and on a node"

echo "== nothing new, the whole script =="

printf "webdirdest='%s/web/'\ninetConnectTimeout=1\ninetMaxTime=1\n" "$WORK" >> "$fogdir/.fogsettings"
conf "channel=patches" "fos_channel=release" "enabled=1"
status="$WORK/e2e/update-status.json"
# The stub installer leaves a trace, stamps the web tree and the FOS files as the
# installer does, keeps the record with the real functions, and exits with the
# status in installer-exit.
sed -i "s#^installRecordFile=.*#installRecordFile=$WORK/e2e-commit#" "$origin/lib/common/functions.sh"
stub=": > $WORK/installer-ran; FOG_git_path=\$(cd .. && pwd); startInstallRecord
printf \"<?php\\ndefine('FOG_COMMIT', '%s');\\n\" \"\$(git rev-parse HEAD)\" > $WORK/web/commons/commit.php
cp $WORK/tag-next $WORK/web/service/ipxe/bzImage.tag; cp $WORK/tag-next $WORK/web/service/ipxe/init.xz.tag
exitFail=; rc=\$(cat $WORK/installer-exit); [ \$rc = 0 ] && finishInstallRecord; exit \$rc"
release 1.8.1.4 "$stub"
a=$(git -C "$origin" rev-parse HEAD)
stamp 20261201
night() {
    rm -f "$WORK/installer-ran"
    printf '"%s"\n' "${1:-20261201}" > "$WORK/tag-next"
    rc=$(PATH="$WORK/stubs:$PATH" FAKE_FOS="${1:-20261201}" e2e)
    ran=no
    [[ -e $WORK/installer-ran ]] && ran=yes
}
echo 0 > "$WORK/installer-exit"
night
is "$rc $ran $(cat "$WORK/e2e-commit" 2>/dev/null)" "0 yes $a" "the first run installs and records the commit"
night
is "$rc $ran" "0 no" "with nothing new the installer is not started"
is "$(field result)|$(field detail)|$(cat "$WORK/e2e-commit" 2>/dev/null)" "success|already up to date|$a" "the status says so"
is "$(field version_before) $(field version_after)" "1.8.1.4 1.8.1.4" "the version does not move"
is "$(field last_success_ended)" "$(field ended)" "and it is the last successful update"
grep -qxF ' * This server is already up to date; nothing was installed.' "$ulog" && ok "the update log says why" || bad "no line in the update log: $(cat "$ulog")"
night 20261227
is "$rc $ran" "0 yes" "a newer FOS installs"
release 1.8.1.5 "$stub"
b=$(git -C "$origin" rev-parse HEAD)
echo 4 > "$WORK/installer-exit"
night
is "$rc $ran $(cat "$WORK/e2e-commit" 2>/dev/null)" "4 yes " "a failed run leaves no record"
echo 0 > "$WORK/installer-exit"
FAKE_SQL=1 night
is "$(field result) $(cat "$WORK/e2e-commit" 2>/dev/null)" "skipped " "a skipped run does not write one"
night
is "$rc $ran $(cat "$WORK/e2e-commit" 2>/dev/null)" "0 yes $b" "the next night on the same commit installs again"
night 20261228; night 20261228
is "$rc $ran" "0 no" "a newer FOS installs once"
echo 4 > "$WORK/installer-exit"
night 20261229
echo 0 > "$WORK/installer-exit"
night 20261229
is "$rc $ran" "0 yes" "a run that failed on an installed commit, after it stamped the files, is repeated"
# Another branch in the checkout, by hand: the update goes back and skips.
git -C "$co" checkout -q --detach "$a"
night 20261229
is "$rc $ran $(field version_after) $(field last_success_version)" "0 no 1.8.1.5 1.8.1.5" "the status names the installed version, not the one the checkout was on"

echo "== a run by hand names running tasks =="

warnCount=" * 2 imaging task(s) are active. The update restarts FOG services and can interrupt them."
warnRead=" * Could not check for active imaging tasks."
byHand() {
    rm -f "$WORK/installer-ran"
    ( cd "$co/bin" && unset FOG_UPDATE_RELAUNCHED FOG_UPDATE_ORIGIN FOG_UPDATE_COPY \
        && FAKE_SQL="$1" fogprogramdir="$fogdir" TMPDIR="$WORK/e2etmp" bash updatefog.sh --yes --channel patches ) > "$WORK/e2e.out" 2>&1
    rc=$?
}
byHand 2
grep -qxF "$warnCount" "$WORK/e2e.out" && ok "active tasks are named, also with --yes" || bad "no warning: $(cat "$WORK/e2e.out")"
[[ $rc -eq 0 && -e $WORK/installer-ran ]] && ok "and the update runs: .fogsettings has no channel, so --channel is new" || bad "the update did not run ($rc)"
byHand fail
grep -qxF "$warnRead" "$WORK/e2e.out" && ok "a count that cannot be read is said" || bad "no message: $(cat "$WORK/e2e.out")"
[[ $rc -eq 0 && -e $WORK/installer-ran ]] && ok "and the update runs" || bad "the update did not run ($rc)"
byHand 0
grep -q 'imaging task' "$WORK/e2e.out" && bad "a message with no active task" || ok "no active task prints nothing"
warnAt=$(grep -n 'activeCount=$(activeTaskCount); then' "$UPDATER" | tail -n 1 | cut -d: -f1)
askAt=$(grep -n 'Continue with this update? (Y/N)' "$UPDATER" | cut -d: -f1)
[[ -n $warnAt && -n $askAt && $warnAt -lt $askAt ]] && grep -q 'can interrupt them' "$UPDATER" \
    && ok "the warning comes before the question" || bad "no warning before the question"

( eval "$body"
  FOG_git_path="$REPO" updateLogFile="$WORK/e2e/big.txt" updateSteps="$WORK/e2e/steps" error_log="$WORK/log"
  { for ((i = 0; i < 2000; i++)); do printf "%0400d\n" "$i"; done; } > "$updateSteps"
  writeUpdateLog failure "" "" )
is "$(awk 'length > 300' "$WORK/e2e/big.txt" | wc -l) $(( $(stat -c %s "$WORK/e2e/big.txt") <= 262144 ))" "0 1" "a line has at most 300 characters, the file at most 256 KB"
[[ $(tail -n 1 "$WORK/e2e/big.txt") == "Result: failure"* ]] && ok "the end is kept" || bad "the end was cut"

echo "== a storage node, the whole script =="

# A checkout with no version cannot be compared, so the node waits.
is "$( eval "$body"; mainServerVersion() { echo 1.0.0; }; FOG_git_path="$WORK/none" webdirdest="" error_log="$WORK/log"
    nodeMustWait >/dev/null; echo "$? $updateResult|$updateDetail" )" \
    "0 skipped|could not compare with the version of the main server" "a version that cannot be compared waits"

# $1: the version of the node, $2: of the main server. Prints "wait" or "go".
mustWait() {
    mkdir -p "$WORK/cmp/packages/web/src/Base"
    echo "define('FOG_VERSION', '$1');" > "$WORK/cmp/packages/web/src/Base/System.php"
    ( eval "$body"; mainServerVersion() { echo "$theirs"; }; theirs="$2" FOG_git_path="$WORK/cmp" error_log="$WORK/log"
      if nodeMustWait > "$WORK/cmp/said"; then echo wait; else echo go; fi )
}
is "$(mustWait 1.8.1.1299 1.8.1)" "go" "a main server with no build count is the same release"
is "$(mustWait 1.8.2.5 1.8.1)" "wait" "but an older release than 1.8.2.5"
grep -qF "which is older than 1.8.2.5." "$WORK/cmp/said" && ok "and the message names the whole version" || bad "message: $(cat "$WORK/cmp/said")"
is "$(mustWait 1.9.0-beta.5 1.8.1)" "wait" "and than a beta of a later release"
is "$(mustWait 1.8.1.5 1.8.1.2)" "wait" "a main server with a build count compares in full"
is "$(mustWait 1.8.1.5 1.8.1.5)" "go" "and the same build goes on"

# curl logs each question to the main server, and answers FAKE_MAIN.
mkdir -p "$WORK/nodestubs"
cp "$WORK/stubs/attr" "$WORK/nodestubs/attr"
cat > "$WORK/nodestubs/curl" <<SH
#!/bin/sh
for url; do :; done
case \$url in
    *getversion.php)
        echo "\$*" >> "$WORK/asked-main"
        # FAKE_HTTPS: a curl exit status, or the body that https answers.
        case \$url in
            https:*)
                case \$FAKE_HTTPS in
                    "") ;;
                    [0-9] | [0-9][0-9]) exit "\$FAKE_HTTPS" ;;
                    *) printf '%s' "\$FAKE_HTTPS"; exit 0 ;;
                esac
                ;;
        esac
        [ "\$FAKE_MAIN" = fail ] && exit 22
        printf '%s' "\$FAKE_MAIN"
        exit 0
        ;;
esac
printf '{"tag_name":"%s"}\n' "\$FAKE_FOS"
SH
chmod +x "$WORK/nodestubs/curl"
# The real generator counts commits. A server's checkout has no hooks, so only
# a run of it brings version.php up to date.
mkdir -p "$origin/.githooks/lib"
cat > "$origin/.githooks/lib/write-version-file.sh" <<'SH'
#!/bin/sh
mkdir -p packages/web/commons && cp packages/web/src/Base/System.php packages/web/commons/version.php
SH
chmod +x "$origin/.githooks/lib/write-version-file.sh"
printf 'packages/web/commons/version.php\n' >> "$origin/.gitignore"
nodestub="cp ../packages/web/src/Base/System.php $WORK/web/commons/version.php
$stub"
echo 0 > "$WORK/installer-exit"
echo "define('FOG_VERSION', '1.8.1.5');" > "$WORK/web/commons/version.php"
mkdir -p "$co/packages/web/commons"
echo "define('FOG_VERSION', '1.8.1.5');" > "$co/packages/web/commons/version.php"

# A main server never asks, and names the version of its checkout.
rm -f "$WORK/asked-main"
release 1.8.1.6 "$nodestub"
echo "define('FOG_VERSION', '7.7.7');" > "$WORK/web/commons/version.php"
rc=$(PATH="$WORK/nodestubs:$PATH" FAKE_MAIN=1.0.0 FAKE_FOS=20261201 e2e)
is "$rc $(field result) $(cat "$WORK/asked-main" 2>/dev/null)" "0 success " "a main server does not ask for a version"
is "$(field version_before)" "1.8.1.5" "nor take the version from the web tree"

printf "FOG_install_type='S'\nDB_user='fogstorage'\nDB_password='p'\nsqlclient='%s/bin/nodesql'\n" "$WORK" >> "$fogdir/.fogsettings"
host="fog_node.host=main.example" root="fog_node.root=/fog/"
# $1: the main server's answer, $2: its FOG_WEB_HOST, $3: FAKE_HTTPS. $tasks is
# the number of active tasks.
tasks=0
nodeNight() {
    rm -f "$WORK/installer-ran" "$WORK/asked-main" "$WORK/asked"
    printf '"20261201"\n' > "$WORK/tag-next"
    rc=$(PATH="$WORK/nodestubs:$PATH" FAKE_FOS=20261201 FAKE_MAIN="$1" FAKE_HTTPS="$3" ASKED="$WORK/asked" \
        SQL_USER=fogstorage NEED_OPT="" ANSWERS="fog_node=$tasks fog_node.host=${2:-main.example} $root" e2e)
    ran=no
    [[ -e $WORK/installer-ran ]] && ran=yes
}
asked() { sed 's/.* //' "$WORK/asked-main" 2>/dev/null | paste -sd ' '; }

release 1.8.2 "$nodestub"
nodeNight 1.8.1.6
is "$rc $ran" "0 no" "node, main older: nothing is installed"
is "$(field result)|$(field detail)" "skipped|the main server runs an older version" "and the status says why"
is "$(field version_before) $(field version_after)" "1.8.1.6 1.8.1.6" "with the installed version, not the checkout"
grep -qxF " * The main FOG server runs 1.8.1.6, which is older than 1.8.2. This storage node updates after it." "$ulog" \
    && ok "the update log names both versions" || bad "no line in the update log: $(cat "$ulog")"
is "$(asked)" "https://main.example/fog/service/getversion.php" "it asks the main server over https"
opts=$(cat "$WORK/asked-main")
[[ $opts == "-q "*" -k "*"--noproxy * --connect-timeout 1 --max-time 1 "* ]] \
    && ok "with the node's TLS way and the curl limits" || bad "curl options: $opts"
tasks=2
nodeNight 1.8.2
tasks=0
is "$ran $(field result) $(field version_before) $(field version_after)" "no skipped 1.8.1.6 1.8.1.6" \
    "the next night with a task names the installed version, not the checkout"
nodeNight 1.8.2
is "$rc $ran $(field result)" "0 yes success" "node, main same, the next night: it installs"
is "$(field version_before) $(field version_after)" "1.8.1.6 1.8.2" "and the status names both installed versions"
is "$(tail -n 1 "$ulog")" "Result: success. FOG 1.8.1.6 -> 1.8.2." "as the last line of the update log does"
grep -qxF " * Channel patches (dev-branch), installed version 1.8.1.6" "$ulog" \
    && ok "and the line before the update" || bad "installed version in the log: $(cat "$ulog")"
release 1.8.3.1 "$nodestub"
nodeNight 1.8.4
is "$rc $ran $(field result)" "0 yes success" "node, main newer: it installs"
# Nothing new: the main server is not asked, and version.php is written again
# before the FOS release is chosen from the version.
for answer in fail 1.0.0; do
    echo "define('FOG_VERSION', '0.0.1');" > "$co/packages/web/commons/version.php"
    nodeNight "$answer"
    is "$ran $(field result)|$(field detail)|$(asked)" "no success|already up to date|" "node with nothing new, main '$answer': up to date"
    is "$(field version_after)" "1.8.3.1" "with the version of the checkout written again"
done
release 1.8.5 "$nodestub"
for answer in fail "" "<html>301</html>" "1.8.5 x" "1234567890.1234567890.1234567890.12345678"; do
    nodeNight "$answer"
    is "$rc $ran $(field result)|$(field detail)|$(field version_after)" "0 no skipped|could not read the version of the main server|1.8.3.1" \
        "node, main answers '$answer': it waits"
done
grep -qxF " * Could not read the version of the main FOG server; skipping this run." "$ulog" \
    && ok "the update log says so" || bad "no line in the update log: $(cat "$ulog")"
for bad in NULL 'a/b' 'u@evil'; do
    nodeNight 1.8.5 "$bad"
    is "$ran|$(field detail)|$(asked)" "no|could not read the version of the main server|" "node, FOG_WEB_HOST '$bad' is not asked"
done
nodeNight 1.8.1 fd00::5
is "$(asked)" "https://[fd00::5]/fog/service/getversion.php" "an IPv6 host is put in brackets"
root="fog_node.root=/"
nodeNight 1.8.1
is "$(asked)" "https://main.example/service/getversion.php" "a web root of / adds no folder"
root="fog_node.root=/fog/"
both() { echo "https://$1/fog/service/getversion.php http://$1/fog/service/getversion.php"; }
older="no|the main server runs an older version"
nodeNight 1.8.1 "" 7
is "$(asked)|$ran|$(field detail)" "$(both main.example)|$older" "http is asked when https does not connect"
nodeNight 1.8.1 main:8080 35
is "$(asked)|$ran|$(field detail)" "$(both main:8080)|$older" "and when the port serves plain http only"
nodeNight 1.8.1 "" 22
is "$(asked)|$ran|$(field detail)" "$(both main.example)|$older" "and when https answers with an error"
nodeNight 1.8.1 "" "<html>another program</html>"
is "$(asked)|$ran|$(field detail)" "$(both main.example)|$older" "and when https answers something that is no version"
nodeNight 1.8.1 "[fd00::5]:8080"
is "$(asked)|$(field detail)" "https://[fd00::5]:8080/fog/service/getversion.php|the main server runs an older version" "an IPv6 host with a port is asked"
release 1.9.0-beta.5 "$nodestub"
nodeNight 1.9.0
is "$ran $(field result)" "yes success" "node on 1.9.0-beta.5, main on 1.9.0: it installs"
release 1.9.0 "$nodestub"
nodeNight 1.9.0-beta.5
is "$ran $(field result)|$(field detail)" "no skipped|the main server runs an older version" "node on 1.9.0, main on 1.9.0-beta.5: it waits"
rm -f "$WORK/asked-main"
( cd "$co/bin" && unset FOG_UPDATE_RELAUNCHED FOG_UPDATE_ORIGIN FOG_UPDATE_COPY \
    && PATH="$WORK/nodestubs:$PATH" FAKE_MAIN=1.0.0 ASKED="$WORK/asked" SQL_USER=fogstorage NEED_OPT="" ANSWERS="fog_node=0 $host $root" \
        fogprogramdir="$fogdir" TMPDIR="$WORK/e2etmp" bash updatefog.sh --yes --channel patches ) > "$WORK/e2e.out" 2>&1
is "$? $(cat "$WORK/asked-main" 2>/dev/null)" "0 " "a run by hand on a node does not ask"

# --unattended takes no other input.
ret=$(cd "$WORK" && bash "$UPDATER" --unattended --channel beta 2>&1; echo "rc=$?")
[[ $ret == *"takes no other option"*"rc=1" || $ret == *"must be run as root"* ]] \
    && ok "--unattended with another option is refused" || bad "--unattended accepted an extra option: $ret"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
