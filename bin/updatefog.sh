#!/bin/bash
#
#  FOG is a computer imaging solution.
#  Copyright (C) 2007  Chuck Syperski & Jian Zhang
#
#   This program is free software: you can redistribute it and/or modify
#   it under the terms of the GNU General Public License as published by
#   the Free Software Foundation, either version 3 of the License, or
#    any later version.
#
#   This program is distributed in the hope that it will be useful,
#   but WITHOUT ANY WARRANTY; without even the implied warranty of
#   MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
#   GNU General Public License for more details.
#
#   You should have received a copy of the GNU General Public License
#   along with this program.  If not, see <http://www.gnu.org/licenses/>.
#
# Moves an existing FOG install's working copy to another commit, then runs the
# installer against it.
#
# THAT IS THE WHOLE JOB, and the narrowness is deliberate. This script used to
# also back up the files installfog.sh's asset sync overwrites, restore them
# afterward, and git-revert the checkout when the install failed. All of that
# is gone:
#
#   * The backup and restore moved INTO installfog.sh -- see
#     backupPreservedCustomizations/restorePreservedCustomizations in
#     lib/common/functions.sh. Living here meant a bare `./installfog.sh`
#     upgrade, which is how most people upgrade, got no protection at all.
#
#   * The automatic revert went with them. installfog.sh now NAMES the commit
#     to go back to when a run fails (offerRevert) and leaves the decision to
#     the admin -- reverting meant re-running the installer on a box that had
#     just failed one, which is the least predictable moment to do the most
#     invasive thing. bin/restorekernel.sh covers the kernels; bin/revertfog.sh
#     covers a 1.5 rollback.
#
#   * Channel persistence moved to installfog.sh's --channel, which this
#     forwards. Doing it here meant writing .fogsettings BEFORE the checkout so
#     the child installer would not re-read the old value and write it back --
#     a sequencing trick that stops being needed once the installer owns the key.
#
# What is left is the one thing installfog.sh genuinely cannot do for itself:
# change which commit it is about to install.
# Resolved BEFORE the cd, and kept: the self-copy below reads this path, and
# $0 is whatever the caller typed. Invoked as `bash bin/updatefog.sh` from the
# repository root -- or from a cron entry with a relative path -- $0 is
# `bin/updatefog.sh`, which stops resolving the moment this cd happens.
selfpath=$(readlink -f "$BASH_SOURCE")
bindir=$(dirname "$selfpath")
cd $bindir
workingdir=$(pwd)

if [[ ! $EUID -eq 0 ]]; then
    echo "FOG updates must be run as root user"
    exit 1
fi

for sbindir in /usr/local/sbin /usr/sbin /sbin; do
    [[ -d $sbindir ]] || continue
    case ":${PATH}:" in
        *:"${sbindir}":*) ;;
        *) PATH="${PATH}:${sbindir}" ;;
    esac
done
export PATH

# Prints only. The caller picks the exit status, so an error path's own
# `exit N` runs.
usage() {
    echo -e "Usage: $0 [-h?y] [--force] [--unattended] [--auto-update[=channel]|--no-auto-update] [--channel stable|patches|beta|rc] [--fos-channel release|latest] [--branch <name>] [--git-path </path>]"
    echo -e "\t-h -? --help\t\tDisplay this info"
    echo -e "\t      --channel\tUpdate channel to track: stable, patches, beta or rc"
    echo -e "\t               \t\tdefaults to whatever this server already tracks."
    echo -e "\t               \t\trc follows the newest published rc-* branch"
    echo -e "\t               \t\tForwarded to installfog.sh, which records it"
    echo -e "\t      --fos-channel\tWhich FOS kernel/init to download: release"
    echo -e "\t               \t\t(the build matching this FOG release) or latest"
    echo -e "\t               \t\t(the newest FOS build). Forwarded to"
    echo -e "\t               \t\tinstallfog.sh, which records it"
    echo -e "\t      --branch\tCheck out an arbitrary branch instead of a channel"
    echo -e "\t               \t\t(e.g. to test a PR/feature branch). One-off: does"
    echo -e "\t               \t\tnot change the tracked channel for future runs"
    echo -e "\t      --git-path\tOverride the git checkout path this server records"
    echo -e "\t      --auto-update[=channel]\tOpt in to unattended updates (stable, patches, beta"
    echo -e "\t               \t\tor rc; default the tracked channel). Forwarded to"
    echo -e "\t               \t\tinstallfog.sh, which installs the systemd timer"
    echo -e "\t      --no-auto-update\tTurn unattended updates off. Forwarded likewise"
    echo -e "\t      --unattended\tWhat fog-update.service runs. Takes its channel and"
    echo -e "\t               \t\tFOS channel only from /etc/fog/update.conf, accepts"
    echo -e "\t               \t\tno other option, skips the run while an imaging task"
    echo -e "\t               \t\tis active, and records the outcome in"
    echo -e "\t               \t\t/var/lib/fog/update-status.json and update-log.txt"
    echo -e "\t-y    --yes\t\tSkip the confirmation prompt AND run the installer"
    echo -e "\t               \t\tunattended (-Y). Without it the installer runs"
    echo -e "\t               \t\tinteractively, which is what a 1.5 -> 1.6"
    echo -e "\t               \t\tupgrade wants. Pass it from cron and the GUI."
    echo -e "\t               \t\tInstalls nothing when nothing is new"
    echo -e "\t      --force\t\tWith -y, install also when nothing is new. Does not"
    echo -e "\t               \t\timply -y"
    echo -e "\n\tEvery other install option belongs to installfog.sh and is no"
    echo -e "\tlonger mirrored here. Run it directly if you need one:"
    echo -e "\t  cd ${bindir} && ./installfog.sh --help"
    echo -e "\n\tWhat survives an update, and where to put customizations so"
    echo -e "\tthey do: docs/SUPPORTED_CUSTOMIZATIONS.md"
}

shortopts="h?y"
longopts="help,channel:,fos-channel:,branch:,git-path:,yes,force,auto-update::,no-auto-update,unattended"
# Kept before getopt changes them: the re-exec below needs the ORIGINAL arguments.
# getopt writes --auto-update=beta as two words, and a second getopt then loses
# the channel.
origArgs=("$@")
optargs=$(getopt -o $shortopts -l $longopts -n "$0" -- "$@")
[[ $? -ne 0 ]] && { usage; exit 1; }
eval set -- "$optargs"
autoYes=""
forceInstall=""
while :; do
    case $1 in
        -h | -\? | --help)
            usage
            exit 0
            ;;
        --channel)
            schannel="$2"
            shift 2
            ;;
        --fos-channel)
            # GH-2369. Validated here, before the checkout moves anything.
            if [[ ${2} == release || ${2} == latest ]]; then
                sfoschannel="$2"
            else
                # No usage dump here: a typo under cron must exit non-zero
                # so it does not read as a successful update.
                echo "Error: --fos-channel requires one of: release, latest"
                exit 1
            fi
            shift 2
            ;;
        --branch)
            sbranch="$2"
            shift 2
            ;;
        --git-path)
            if [[ -n "${2}" && "${2}" == /* ]]; then
                sgitpath="${2%/}"
            else
                echo "Error: --git-path requires an absolute path"
                usage
                exit 1
            fi
            shift 2
            ;;
        -y | --yes)
            autoYes=1
            shift
            ;;
        --force)
            forceInstall=1
            shift
            ;;
        --auto-update)
            case "${2:-on}" in
                on | stable | patches | beta | rc) sautoupdate="${2:-on}" ;;
                *)
                    echo "Error: --auto-update requires one of: stable, patches, beta, rc"
                    exit 1
                    ;;
            esac
            shift 2
            ;;
        --no-auto-update)
            sautoupdate=off
            shift
            ;;
        --unattended)
            unattended=1
            shift
            ;;
        --)
            shift
            break
            ;;
    esac
done

# --unattended is what fog-update.service runs, and it takes no other input:
# every value comes from /etc/fog/update.conf, so a unit that was edited to carry
# an argument fails here instead of acting on it.
if [[ -n $unattended ]] && [[ -n $schannel$sfoschannel$sbranch$sgitpath$sautoupdate || -n $autoYes$forceInstall || $# -gt 0 ]]; then
    echo "Error: --unattended takes no other option; it reads /etc/fog/update.conf"
    exit 1
fi

# ---------------------------------------------------------------------------
# Re-exec from a copy of this file, before going anywhere near git.
#
# This script replaces itself. gitUpdateToBranch() checks out a different
# branch, which rewrites bin/updatefog.sh underneath a bash process that is
# still reading it -- and bash reads a script incrementally, seeking by byte
# offset, so a file that changes length mid-run makes it resume in the middle
# of a different line. The failure is silent, arbitrary, and happens AFTER the
# checkout has already succeeded: the server's code has moved and the process
# driving the update is executing fragments.
#
# It is not hypothetical here. Every channel switch changes this file, and the
# 1.5 -> 1.6 crossing changes it beyond recognition.
#
# So: copy, re-exec, and do the git work from a file nothing is going to
# rewrite. FOG_UPDATE_RELAUNCHED marks the copy so it does not loop; the copy
# removes itself on exit, not here, because it is the file being read.
# ---------------------------------------------------------------------------
if [[ -z $FOG_UPDATE_RELAUNCHED ]]; then
    updateSelfCopy=$(mktemp -t fog-updatefog.XXXXXX) && cat "$selfpath" > "$updateSelfCopy" || {
        # Removing it here too: mktemp may well have succeeded and the cat
        # failed, which would otherwise leave an empty file in /tmp on every
        # attempt.
        [[ -n $updateSelfCopy ]] && rm -f "$updateSelfCopy"
        echo " * Could not copy this script to a temporary location."
        echo " | The update has to run from a copy, because checking out another"
        echo " | branch rewrites this file while bash is still reading it."
        exit 1
    }
    chmod +x "$updateSelfCopy"
    FOG_UPDATE_RELAUNCHED=1 FOG_UPDATE_ORIGIN="$workingdir" \
        FOG_UPDATE_COPY="$updateSelfCopy" exec bash "$updateSelfCopy" "${origArgs[@]}"
fi
[[ -n $FOG_UPDATE_COPY ]] && trap 'rm -f "$FOG_UPDATE_COPY"' EXIT
# After the re-exec $bindir is the temp directory, so everything that has to
# resolve against the CHECKOUT uses the original location instead.
workingdir="${FOG_UPDATE_ORIGIN:-$workingdir}"
cd "$workingdir"

# The update log. Set AFTER the re-exec, so it lands in the checkout rather
# than beside the temporary copy -- and before anything that writes to it:
# gitUpdateToBranch redirects into $error_log, and with it unset that is a
# redirect into a file named "".
[[ ! -d ./error_logs/ ]] && mkdir -p ./error_logs >/dev/null 2>&1
error_log="${workingdir}/error_logs/fog_update_error.log"

# ---------------------------------------------------------------------------
# Unattended runs (fog-update.service). Root writes the status file and the web
# only reads it; nothing here reads anything the web can write.
# ---------------------------------------------------------------------------
updateConfFile=/etc/fog/update.conf
updateStatusFile=/var/lib/fog/update-status.json
updateLogFile=/var/lib/fog/update-log.txt
# The uid that must own the previous status file, and update.conf in a run that
# the lock refuses (root, outside the tests).
updateOwner=0
# Private to root: $updateScreen is a copy of the screen output that is not
# checked yet, $updateSteps the lines that may go into update-log.txt.
updateTmpDir=""
updateScreen=""
updateSteps=""
updateStartedAt=""
updateResult=""
updateDetail=""
versionBefore=""
# Value of FOG_VERSION in a checkout: the generated file first, else the
# release constants System.php carries.
fogVersionIn() {
    local f v
    for f in "$1/packages/web/commons/version.php" "$1/packages/web/src/Base/System.php"; do
        [[ -r $f ]] || continue
        v=$(awk -F"'" "/define\\('FOG_VERSION'/ { print \$4; exit }" "$f")
        [[ -n $v ]] && { echo "$v"; return 0; }
    done
    return 1
}
jsonEscape() {
    local v=${1//\\/\\\\}
    v=${v//\"/\\\"}
    v=${v//[$'\n\r\t']/ }
    printf '%s' "$v"
}
# ---------------------------------------------------------------------------
# The update log. Every user of this server can read it, so it is an allowlist:
# the updater's own messages (updateRecord), and the step lines that dots() and
# errorStat() print. Every other line stays in $error_log.
# ---------------------------------------------------------------------------
# The step texts that print a variable, each one reviewed: the value is a
# branch, a version, a package, a service, a path, an address or a host name.
# A text with a variable that is not here is left out, so a new one is hidden
# until somebody reviews it. Left out on purpose: ${SVC_user}, the login name of
# the FOG service account, and $currentwebhost, free text from the database.
updateStepTexts() {
    local w='[A-Za-z0-9][A-Za-z0-9._+/-]*' a='[A-Za-z0-9][A-Za-z0-9.:-]*'
    printf '%s\n' \
        "Fetching FOG \\($w\\)" \
        "(Checking out|Fast-forwarding to|Resetting to) $w" \
        "Checking out $w without the changes" \
        "Downloading (plugins|iPXE binaries|iPXE Secure Boot binaries) \\($w\\)" \
        "(Skipping|Pending|Installing|Checking) package: +$w" \
        "Installing [0-9]+ packages" \
        "Checking PHP( CLI|-FPM) extensions" \
        "Configuring firewall \\($w\\)" \
        "Validating external CA files \\($w\\)" \
        "Setting up (Nginx virtualhost|Apache virtual host) \\((Forced SSL|normal)\\)" \
        "Enabling $w and fpm services on boot" \
        "(Stopping|Starting|Enabling|Removing retired) $w Service" \
        "Setting permissions on $w script" \
        "Setting $w script executable" \
        "Repointing FOG log link at /$w" \
        "Adding $a to /etc/hosts" \
        "Setting this server's hostname to $a" \
        "Node being registered as $a" \
        "Moving (this node's record|FOG_TFTP_HOST/FOG_WEB_HOST) from $a to $a"
}
# Prints the lines of stdin that are step lines: " * <text>....<result>". The
# text must be a fixed text of the installer that ran, or one of
# updateStepTexts. A note after the result, "(buildipxe.sh exit 2)", is cut.
updateStepLines() {
    local LC_ALL=C line text texts results
    local -A fixed=()
    # Scripts only: bin/error_logs holds raw output, which must not add a text.
    while IFS= read -r text; do
        text=${text#dots*[\"\']}
        fixed["${text%?}"]=1
    done < <(find "${FOG_git_path}/lib" "${FOG_git_path}/bin" -name '*.sh' -exec grep -hoE "dots +(\"[^\"\$\`\\\\]+\"|'[^'\$\`\\\\]+')" {} + 2>/dev/null)
    texts=$(updateStepTexts | paste -sd '|')
    results='Done|OK|Failed!?|Skipped|Warning|Incomplete|Continued|Already exists|Kept local build'
    results+='|\((Already Installed|Does not exist|Queued)\)'
    # PHP extension names, from the installer's own list.
    results+='|Missing:( [a-z0-9_]+)+'
    while IFS= read -r line; do
        [[ $line =~ ^\ \*\ (.*[^.])(\.+)($results)(\ \(.*\))?$ ]] || continue
        line=" * ${BASH_REMATCH[1]}${BASH_REMATCH[2]}${BASH_REMATCH[3]}"
        text=${BASH_REMATCH[1]}
        # No value holds two dots in a row, so the padding cannot hide a word.
        [[ -n ${fixed[$text]} || ( $text != *..* && $text =~ ^($texts)$ ) ]] && printf '%s\n' "$line"
    done < <(tr -d '\000-\011\013-\037\177' | cut -c1-300)
    return 0
}
# Moves what the screen showed since the last call into the step file.
updateCollect() {
    [[ -s $updateScreen ]] || return 0
    updateStepLines < "$updateScreen" >> "$updateSteps"
    : > "$updateScreen"
}
# Records one of the updater's own messages. Never pass a value that can hold a
# credential, such as the origin URL.
updateRecord() {
    [[ -n $updateSteps ]] || return 0
    updateCollect
    printf ' * %s\n' "$1" >> "$updateSteps"
}
updateSay() {
    echo " * $1"
    updateRecord "$1"
}
# Replaces the log as a whole: temp file in the same directory, then renamed.
# 870 lines of at most 300 characters are always less than 256 KB.
writeUpdateLog() {
    local result="$1" detail="$2" after="$3" last dir tmp
    updateCollect
    last="Result: ${result}${detail:+ (${detail})}."
    [[ $result == success ]] && last+=" FOG ${versionBefore:-unknown} -> ${after:-unknown}."
    [[ $result == failure ]] && last+=" Full log, for root: ${error_log}"
    dir=$(dirname "$updateLogFile")
    mkdir -p "$dir" || return 1
    tmp=$(mktemp "$dir/.update-log.XXXXXX") || return 1
    { [[ -n $updateSteps ]] && cat "$updateSteps"; printf '%s\n' "$last"; } \
        | LC_ALL=C tr -cd '\012\040-\176' | cut -c1-300 | tail -n 870 > "$tmp" \
        && chmod 0644 "$tmp" && mv -f "$tmp" "$updateLogFile" || { rm -f "$tmp"; return 1; }
}
# Sets lastSuccessEnded and lastSuccessVersion from the previous status file.
# A file that root does not own, or a value that is not one this script writes,
# leaves them empty.
loadLastSuccess() {
    local file="$updateStatusFile" key val was="" ended="" version=""
    lastSuccessEnded="" lastSuccessVersion=""
    [[ -f $file && ! -L $file && $(stat -c %u "$file") == "$updateOwner" ]] || return 0
    while IFS='=' read -r key val; do
        case $key in
            result) was="$val" ;;
            ended) ended="$val" ;;
            version_after) version="$val" ;;
            last_success_ended) lastSuccessEnded="$val" ;;
            last_success_version) lastSuccessVersion="$val" ;;
        esac
    done < <(sed -nE 's/^  "([a-z_]+)": "([^"\\]*)",?$/\1=\2/p' "$file" 2>/dev/null)
    # A file from before these two fields still names a success.
    [[ $was == success ]] && lastSuccessEnded="$ended" lastSuccessVersion="$version"
    [[ $lastSuccessEnded =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$ ]] || lastSuccessEnded=""
    [[ $lastSuccessVersion =~ ^[A-Za-z0-9._+-]{1,64}$ ]] || lastSuccessVersion=""
}
# Written atomically: temp file in the same directory, then renamed.
writeUpdateStatus() {
    local result="$1" detail="$2" after="$3" ended dir tmp lastSuccessEnded lastSuccessVersion
    ended=$(date -u +%Y-%m-%dT%H:%M:%SZ)
    loadLastSuccess
    [[ $result == success ]] && lastSuccessEnded="$ended" lastSuccessVersion="$after"
    dir=$(dirname "$updateStatusFile")
    mkdir -p "$dir" || return 1
    tmp=$(mktemp "$dir/.update-status.XXXXXX") || return 1
    {
        printf '{\n'
        printf '  "started": "%s",\n' "$updateStartedAt"
        printf '  "ended": "%s",\n' "$ended"
        printf '  "version_before": "%s",\n' "$(jsonEscape "$versionBefore")"
        printf '  "version_after": "%s",\n' "$(jsonEscape "$after")"
        printf '  "channel": "%s",\n' "$(jsonEscape "$FOG_update_channel")"
        printf '  "result": "%s",\n' "$result"
        printf '  "detail": "%s",\n' "$(jsonEscape "$detail")"
        printf '  "last_success_ended": "%s",\n' "$lastSuccessEnded"
        printf '  "last_success_version": "%s",\n' "$(jsonEscape "$lastSuccessVersion")"
        printf '  "log": "%s"\n' "$(jsonEscape "$error_log")"
        printf '}\n'
    } > "$tmp" && chmod 0644 "$tmp" && mv -f "$tmp" "$updateStatusFile" || { rm -f "$tmp"; return 1; }
}
finishUpdate() {
    local rc=$? result="$updateResult" detail="$updateDetail" after="$versionBefore"
    [[ -n $FOG_UPDATE_COPY ]] && rm -f "$FOG_UPDATE_COPY"
    [[ -n $unattended ]] || return 0
    if [[ -z $result ]]; then
        if [[ $rc -eq 0 ]]; then
            result=success
            after=$(fogVersionIn "${FOG_git_path}")
        else
            result=failure
            detail="exit status ${rc}"
        fi
    fi
    writeUpdateLog "$result" "$detail" "$after"
    [[ -n $updateTmpDir ]] && rm -rf "$updateTmpDir"
    writeUpdateStatus "$result" "$detail" "$after"
}
# The only configuration an unattended run accepts. Parsed, never sourced: a
# line that is not one of the three keys with a plain value refuses the run.
# $2 is the uid that must own the file (root, outside the tests).
loadUpdateConf() {
    local file="$1" uid="${2:-0}" line key val owner mode
    updateConfChannel="" updateConfFos="" updateConfEnabled=""
    if [[ ! -f $file || -L $file ]]; then
        updateSay "${file} is missing or not a regular file."
        return 1
    fi
    read -r owner mode < <(stat -c '%u %a' "$file")
    if [[ $owner != "$uid" ]] || (( 8#$mode & 8#022 )); then
        updateSay "${file} must be owned by root and not writable by anyone else."
        return 1
    fi
    while IFS= read -r line || [[ -n $line ]]; do
        [[ -z $line || $line == \#* ]] && continue
        if [[ ! $line =~ ^(channel|fos_channel|enabled)=([A-Za-z0-9]*)$ ]]; then
            updateSay "${file} holds a line this updater does not accept."
            return 1
        fi
        key="${BASH_REMATCH[1]}"
        val="${BASH_REMATCH[2]}"
        case $key in
            channel) updateConfChannel="$val" ;;
            fos_channel) updateConfFos="$val" ;;
            enabled) updateConfEnabled="$val" ;;
        esac
    done < "$file"
    case $updateConfChannel in
        stable | patches | beta | rc) ;;
        *)
            updateSay "${file}: channel must be one of stable, patches, beta, rc."
            return 1
            ;;
    esac
    case $updateConfFos in
        "" | release | latest) ;;
        *)
            updateSay "${file}: fos_channel must be release or latest."
            return 1
            ;;
    esac
    case $updateConfEnabled in
        0 | 1) ;;
        *)
            updateSay "${file}: enabled must be 0 or 1."
            return 1
            ;;
    esac
}
# Prints the answer of the query $1. Fails when no database answers.
fogQuery() {
    local db out
    local -a dbs=("${DB_name:-fog}")
    # A storage node reads the views without the secret columns in
    # ${DB_name}_node, and ${DB_name} only while the main server has not built
    # them (ADR 0063).
    [[ ${DB_user} == fogstorage ]] && dbs=("${DB_name:-fog}_node" "${DB_name:-fog}")
    while :; do
        for db in "${dbs[@]}"; do
            out=$(MYSQL_PWD="${DB_password}" $sqlclient ${DB_host:+--host="${DB_host}"} --user="${DB_user}" -N -s \
                $mysqlsslopt --execute="$1" "$db" 2>>"$error_log") || continue
            printf '%s\n' "$out"
            return 0
        done
        # GH-685: a client that insists on TLS is refused by a server without
        # it. Find the option once, then ask again.
        [[ -z $mysqlsslopt ]] || return 1
        MYSQL_PWD="${DB_password}" detectMysqlSslOption ${DB_host:+--host="${DB_host}"} --user="${DB_user}" -s || return 1
    done
}
# Prints the number of tasks that are queued, checked in or in progress -- the
# states TaskState::getQueuedStates() and getProgressState() name. Fails when
# the database cannot be asked.
activeTaskCount() {
    local n
    n=$(fogQuery "SELECT COUNT(*) FROM tasks WHERE taskStateID IN (0,1,2,3)") || return 1
    [[ $n =~ ^[0-9]+$ ]] || return 1
    echo "$n"
}
# Prints the version that the main server runs. Fails when it cannot be read.
mainServerVersion() {
    local host root url body scheme
    host=$(fogQuery "SELECT settingValue FROM globalSettings WHERE settingKey='FOG_WEB_HOST'") || return 1
    root=$(fogQuery "SELECT settingValue FROM globalSettings WHERE settingKey='FOG_WEB_ROOT'") || return 1
    [[ $host == *:*:* && $host != \[* ]] && host="[$host]"
    [[ $host != NULL && $host =~ ^(\[[0-9A-Fa-f:.]+\]|[A-Za-z0-9._-]+)(:[0-9]+)?$ ]] || return 1
    root="${root#"${root%%[!/]*}"}"
    root="${root%"${root##*[!/]}"}"
    [[ $root =~ ^[A-Za-z0-9._~/-]*$ ]] || return 1
    url="${host}/${root:+$root/}service/getversion.php"
    # -k, as the installer's other calls from a node to the main server: a node
    # may not trust its certificate. The number is public and only decides
    # whether to wait. A wrong one can make this node wait, or install what it
    # would install without this check. The code still comes from git.
    # http after any failure of https: a host:port can serve plain http only,
    # and another program can answer on 443.
    for scheme in https http; do
        body=$(curl -q -sS -f -k -g --noproxy '*' --connect-timeout "$inetConnectTimeout" --max-time "$inetMaxTime" \
            "${scheme}://${url}" 2>>"$error_log") || continue
        [[ $body =~ ^[0-9][0-9A-Za-z.-]{0,39}$ ]] || continue
        echo "$body"
        return 0
    done
    return 1
}
# The version in the web tree, which is what is installed. The web server owns
# those files, so a value that is no version prints nothing.
installedVersion() {
    local f v
    [[ -n $webdirdest ]] || return 1
    for f in "${webdirdest%/}/commons/version.php" "${webdirdest%/}/src/Base/System.php"; do
        [[ -r $f ]] || continue
        v=$(awk -F"'" "/define\\('FOG_VERSION'/ { print \$4; exit }" "$f")
        [[ $v =~ ^[A-Za-z0-9._+-]{1,64}$ ]] && { echo "$v"; return 0; }
    done
    return 1
}
# version.php is generated, and a server's checkout has no hooks that do it
# after the git update. Without this it names the version before.
writeCheckoutVersion() {
    [[ -x ${FOG_git_path}/.githooks/lib/write-version-file.sh ]] || return 0
    (cd "${FOG_git_path}" && asRepoOwner "${FOG_git_path}" sh .githooks/lib/write-version-file.sh) >/dev/null 2>&1
}
# ADR 0063: update the main server first. Returns 0, with the skip recorded,
# when this storage node must not install the checkout yet.
nodeMustWait() {
    local mine main release order="" why detail phpbin="php"
    if ! main=$(mainServerVersion); then
        why="Could not read the version of the main FOG server; skipping this run."
        detail="could not read the version of the main server"
    else
        mine=$(fogVersionIn "${FOG_git_path}")
        [[ -n $php_apk ]] && command -v "php${php_apk}" >/dev/null 2>&1 && phpbin="php${php_apk}"
        # A main server with no build count (a source archive, master, a shallow
        # clone) names a release only, so compare the release of this node.
        release="$mine"
        [[ $main =~ ^[0-9]+\.[0-9]+\.[0-9]+$ && $mine =~ ^([0-9]+\.[0-9]+\.[0-9]+)\.[0-9]+$ ]] \
            && release="${BASH_REMATCH[1]}"
        [[ -n $mine ]] && order=$("$phpbin" -r 'echo version_compare($argv[1], $argv[2]);' -- "$release" "$main" 2>>"$error_log")
        case $order in
            -1 | 0) return 1 ;;
            1)
                why="The main FOG server runs ${main}, which is older than ${mine}. This storage node updates after it."
                detail="the main server runs an older version"
                ;;
            *)
                why="Could not compare this version with the main FOG server's ${main}; skipping this run."
                detail="could not compare with the version of the main server"
                ;;
        esac
    fi
    updateSay "$why"
    updateResult=skipped
    updateDetail="$detail"
    return 0
}
# Returns 0 when this run may end without an installation, so nothingNew decides.
# An unattended run always asks it. A run by hand asks it with --yes, unless
# --force is given or the installer has a value to record that .fogsettings does
# not hold: an option, or the path of the checkout.
mayInstallNothing() {
    local channel here recorded
    [[ -n $unattended ]] && return 0
    [[ -n $autoYes && -z $forceInstall && -z $sautoupdate ]] || return 1
    if [[ -n $schannel ]]; then
        channel=$(normalizeChannel "$schannel") || return 1
        [[ $channel == "$(normalizeChannel "$recordedChannel")" ]] || return 1
    fi
    [[ -z $sfoschannel || $sfoschannel == "${BOOT_fos_channel:-release}" ]] || return 1
    # readlink fails on an empty path, so no recorded path installs.
    here=$(readlink -f "${FOG_git_path}") && recorded=$(readlink -f "$recordedGitPath") || return 1
    [[ $here == "$recorded" ]]
}
# Returns 0 when there is nothing to install: the last installer run,
# by hand or not, finished every step from this commit (finishInstallRecord), the
# web tree is from it too, the installer's folders are unchanged, and the FOS files
# are the ones the installer would download.
# Anything missing, unreadable or malformed returns 1, and the install runs.
nothingNew() {
    local head done version web changes body wanted got file branch fos unreleased=0
    head=$(repoGit "${FOG_git_path}" rev-parse HEAD 2>>"$error_log") || return 1
    [[ $head =~ ^[0-9a-f]{40}$ ]] || return 1
    [[ -f $installRecordFile && ! -L $installRecordFile \
        && $(stat -c %u "$installRecordFile") == "$updateOwner" ]] || return 1
    done=$(cat "$installRecordFile" 2>>"$error_log")
    [[ $head == "$done" ]] || return 1
    # A branch deployed by hand leaves another commit here, so it installs again.
    # The file is read, never run: the web server owns it.
    [[ -n $webdirdest ]] || return 1
    web=$(sed -n "s/^define('FOG_COMMIT', '\([0-9a-f]\{40\}\)');\$/\1/p" "${webdirdest%/}/commons/commit.php" 2>>"$error_log")
    [[ $web == "$head" ]] || return 1
    changes=$(installerChanges 2>>"$error_log") || return 1
    [[ -z $changes ]] || return 1
    # The same choice as downloadfiles(): a release takes the FOS release of its
    # own tag, unless the channel is latest. Everything else takes FOS Latest, and
    # so does a branch that only reads as a release (unreleasedCheckout).
    version=$(fogVersionIn "${FOG_git_path}")
    if [[ ! -f ${FOG_git_path}/packages/web/commons/version.php ]]; then
        branch=$(repoGit "${FOG_git_path}" branch --show-current 2>>"$error_log") || return 1
        [[ -n $branch && $branch != master ]] && unreleased=1
    fi
    fos="${sfoschannel:-$BOOT_fos_channel}"
    if [[ $version =~ ^[0-9]\.[0-9]\.[0-9]+$ && $fos != latest ]] \
        && [[ $unreleased -eq 0 || $fos == release ]]; then
        wanted="$version"
    else
        body=$(curl -sfL --connect-timeout "$inetConnectTimeout" --max-time "$inetMaxTime" \
            -H "Accept: application/vnd.github+json" \
            "https://api.github.com/repos/FOGProject/fos/releases/latest" 2>>"$error_log") || return 1
        wanted=$(jq -r '.tag_name' <<<"$body" 2>>"$error_log") || return 1
    fi
    # The installer stamps the tag with its JSON quotes.
    wanted=${wanted//\"/}
    for file in bzImage init.xz; do
        if ! got=$(attr -q -g tag_name "${webdirdest%/}/service/ipxe/${file}" 2>>"$error_log"); then
            # A storage node gets these files from the main server too
            # (BootFileMirror), and a copy has no tag.
            [[ ${FOG_install_type} == [Ss] && -s ${webdirdest%/}/service/ipxe/${file} ]] \
                && command -v attr >/dev/null 2>&1 || return 1
            continue
        fi
        got=${got//\"/}
        [[ $got =~ ^[A-Za-z0-9._-]+$ && $got != null && $got == "$wanted" ]] || return 1
    done
}
if [[ -n $unattended ]]; then
    updateStartedAt=$(date -u +%Y-%m-%dT%H:%M:%SZ)
    # Without it the update still runs, and the log holds only the result.
    if updateTmpDir=$(mktemp -d -t fog-update.XXXXXX); then
        updateScreen="$updateTmpDir/screen"
        updateSteps="$updateTmpDir/steps"
        updateRecord "Unattended update started ${updateStartedAt}"
    fi
fi
trap finishUpdate EXIT

# #4441: before the log is emptied, because it can be the log of the run that is
# busy. installfog.sh, started below, knows that it belongs to this run. After
# the trap, so that a refused unattended run leaves a status and an update log.
. ../lib/common/installlock.sh
lockSaid=$(takeInstallLock)
if [[ $? -ne 0 ]]; then
    if [[ -n $unattended ]]; then
        lockSaid=${lockSaid%%$'\n'*}
        updateSay "${lockSaid# \* }"
        # The status names the channel. A subshell that records nothing, so an
        # update.conf that does not load only leaves the channel empty.
        FOG_update_channel=$(updateSteps=""; loadUpdateConf "$updateConfFile" "$updateOwner" >/dev/null 2>&1 \
            && echo "$updateConfChannel")
        updateResult=skipped
        updateDetail="another FOG installation or update is running"
        exit 0
    fi
    # By hand, the refusal is added to the log.
    echo "$lockSaid" | tee -a "$error_log"
    exit 8
fi
# The warning when the lock cannot be made.
[[ -n $lockSaid ]] && echo "$lockSaid"
: > "$error_log"
# It holds the output of every tool, so only root may read it. What others may
# see is update-log.txt. The installer's own logs beside it keep their mode.
chmod 0600 "$error_log"


# Un-exported on purpose: it inverts errorStat so a failed git step returns
# control here instead of ending the process, and it must NOT leak into the
# child installfog.sh, which needs errorStat to exit on failure as usual.
exitFail=1

. ../lib/common/functions.sh

# Resolve which install this is updating -- same fog.conf pointer
# installfog.sh itself reads (GH-850), so this always finds the same install
# a fresh installfog.sh run on this box would.
[[ -z $fogprogramdir && -r /etc/fog/fog.conf ]] && . /etc/fog/fog.conf
[[ -z $fogprogramdir ]] && fogprogramdir="/opt/fog"
fogprogramdir="${fogprogramdir%/}"

if [[ ! -r "$fogprogramdir/.fogsettings" ]]; then
    updateSay "No existing FOG install found at $fogprogramdir (.fogsettings missing)."
    echo " * updatefog.sh updates an EXISTING install -- run installfog.sh first."
    exit 1
fi

# .fogsettings before config.sh (the opposite order installfog.sh uses on a
# fresh install): there is always a prior install here, so its recorded
# osid/osname/docroot/etc. should win over config.sh's first-run defaults,
# not the other way around. linuxReleaseName_lower is derived from osname
# rather than re-detected, since only doOSSpecificIncludes' per-distro
# config.sh actually needs it here.
. "$fogprogramdir/.fogsettings"
# Before the first read of a renamed key. On a .fogsettings written by a
# pre-GH-1120 installer FOG_os_name and FOG_os_id do not exist yet, and the
# doOSSpecificIncludes below is -n guarded, so without this the distro config
# is silently SKIPPED rather than failing loudly.
migrateDeprecatedKeys
# What .fogsettings holds, for mayInstallNothing. config.sh fills an empty channel
# from the branch, and replaces the path.
recordedChannel="${FOG_update_channel}"
recordedGitPath="${FOG_git_path}"
linuxReleaseName_lower="${FOG_os_name,,}"
. ../lib/common/config.sh
[[ -n ${FOG_os_id} ]] && doOSSpecificIncludes >/dev/null
. ../lib/common/update.sh

[[ -n $sgitpath ]] && FOG_git_path="$sgitpath"
versionBefore=$(fogVersionIn "${FOG_git_path}")
# A storage node's checkout can be ahead of what it installed, while it waits
# for its main server.
if [[ ${FOG_install_type} == [Ss] ]] && installed=$(installedVersion); then
    versionBefore="$installed"
fi

if [[ -n $unattended ]]; then
    loadUpdateConf "$updateConfFile" || exit 1
    schannel="$updateConfChannel"
    sfoschannel="$updateConfFos"
    autoYes=1
    FOG_update_channel="$schannel"
    if [[ $updateConfEnabled != 1 ]]; then
        updateSay "Unattended updates are disabled in ${updateConfFile}; nothing to do."
        updateResult=skipped
        updateDetail="disabled in update.conf"
        exit 0
    fi
    if ! activeCount=$(activeTaskCount); then
        updateSay "Could not check for active imaging tasks; skipping this run."
        updateResult=skipped
        updateDetail="could not check for active tasks"
        exit 0
    fi
    if [[ $activeCount -gt 0 ]]; then
        updateSay "${activeCount} imaging task(s) active; skipping this run."
        updateResult=skipped
        updateDetail="${activeCount} imaging task(s) active"
        exit 0
    fi
fi

# Forwarded to installfog.sh only when the admin actually asked for a channel,
# so a plain re-run never restates one and cannot overwrite what the server
# already holds.
channelArgs=()

if [[ -n $sbranch ]]; then
    # --branch is a one-off deviation for testing, not a channel switch -- it
    # deliberately leaves FOG_update_channel untouched, so a later run without
    # --branch goes right back to tracking whatever channel was configured.
    branch="$sbranch"
    echo " * FOG Update"
    echo "   Git path: ${FOG_git_path}"
    echo "   Branch:   $branch (custom -- not a tracked channel)"
    echo
else
    [[ -n $schannel ]] && FOG_update_channel="$schannel"

    if [[ -z ${FOG_update_channel} ]]; then
        echo " * No update channel configured for this server, and none given via --channel."
        echo " * Pass --channel stable|patches|beta|rc, or --branch for a one-off checkout."
        exit 1
    fi

    branch=$(channelToBranch "${FOG_update_channel}")
    case $? in
        0) updateRecord "Channel ${FOG_update_channel} (${branch}), installed version ${versionBefore}" ;;
        2)
            # A channel FOG knows, that has nothing to point at right now. Not
            # the admin's mistake, so it must not read like one -- and it is a
            # state that resolves on its own when the next RC or beta line is
            # published. Points at stable, the one line that always exists.
            updateRecord "The ${FOG_update_channel} channel has no branch to check out."
            if [[ $(normalizeChannel "${FOG_update_channel}") == beta ]]; then
                echo " * No beta line is currently published, so the beta channel"
                echo " | has nothing to check out. This is normal right after a release."
            else
                echo " * No release candidate is currently published, so the rc channel"
                echo " | has nothing to check out. This is normal between releases."
            fi
            echo " |"
            echo " | Track the stable line instead with --channel stable, or pass a"
            echo " | specific branch with --branch."
            exit 1
            ;;
        3)
            # The remote refused the question, so nothing is known about what
            # is published. Seen as root on a checkout with an SSH origin: root
            # holds no key for it. Saying "none published" there is wrong.
            # The log does not name the remote: its URL can hold a token.
            updateRecord "Could not ask the remote which branch the ${FOG_update_channel} channel tracks."
            rcremote=$(repoGit "${FOG_git_path}" remote get-url origin 2>/dev/null)
            echo " * Could not ask ${rcremote:-the remote} which branch the ${FOG_update_channel} channel tracks."
            echo " | git ls-remote failed: no network, or this user cannot authenticate"
            echo " | to it. An SSH remote needs a key or an agent that root can use."
            echo " |"
            echo " | Check with: git ls-remote --heads ${rcremote:-<remote>}"
            exit 1
            ;;
        *)
            # Names the retired spellings too. They still WORK -- normalizeChannel
            # folds them -- so anyone who reaches this line has a genuine typo, and
            # the two vocabularies were confusable enough to be worth a sentence.
            echo " * Unknown update channel: ${FOG_update_channel} (expected stable, patches, beta, or rc)"
            echo " * The retired names staging and dev are still accepted, and mean patches and beta."
            exit 1
            ;;
    esac

    [[ -n $schannel ]] && channelArgs=(--channel "${FOG_update_channel}")

    echo " * FOG Update"
    echo "   Git path: ${FOG_git_path}"
    echo "   Channel:  ${FOG_update_channel} ($branch)"
    echo
fi

# A run by hand does not stop for imaging tasks, as an unattended run does, so
# name them before the question. Also printed with --yes. It never stops the run.
if [[ -z $unattended ]]; then
    if ! activeCount=$(activeTaskCount); then
        echo " * Could not check for active imaging tasks."
    elif [[ $activeCount -gt 0 ]]; then
        echo " * ${activeCount} imaging task(s) are active. The update restarts FOG services and can interrupt them."
    fi
fi

# Kept even though installfog.sh has a confirmation of its own, and even now
# that the installer runs interactively and so actually shows it. The two ask
# different questions at different moments: the checkout is THIS script's own
# destructive act and happens before the installer runs at all, so by the time
# installfog.sh asks anything the working copy has already moved. --yes skips
# both.
if [[ -z $autoYes ]]; then
    # Refuse before asking, when there is nobody to ask.
    #
    # `read` gets EOF from cron or the GUI, confirmGo comes back empty, the
    # catch-all arm below fired and this exited 0 -- so the caller recorded a
    # successful update that never happened. A scheduled job reporting success
    # forever is worse than one reporting a failure, because nobody looks at
    # the first kind.
    #
    # The tty is tested by OPENING it, not by [[ -t 0 ]]: stdin can be
    # redirected for perfectly ordinary reasons while a terminal is still
    # there to prompt on, and /dev/tty exists in contexts where opening it
    # fails with ENXIO.
    if ! (exec < /dev/tty) 2>/dev/null; then
        echo " * No terminal is available to confirm this update on, and --yes"
        echo " | was not given, so nothing has been changed."
        echo " |"
        echo " | Pass -y/--yes to run unattended, which is what cron and the"
        echo " | web UI should do."
        exit 7
    fi
    echo -n " * Continue with this update? (Y/N) "
    read confirmGo
    case $confirmGo in
        [Yy] | [Yy][Ee][Ss]) ;;
        # A deliberate "no" is not a failure, so it stays exit 0. The EOF case
        # above never reaches here.
        [Nn] | [Nn][Oo])
            echo " * Update canceled."
            exit 0
            ;;
        *)
            echo " * Answer not recognized -- update canceled."
            exit 3
            ;;
    esac
fi

if [[ -n $updateScreen ]]; then
    # The pipe is a subshell, so $updatePrevCommit stays unset here.
    gitUpdateToBranch "$branch" | tee -a "$updateScreen"
    gitStatus=${PIPESTATUS[0]}
else
    gitUpdateToBranch "$branch"
    gitStatus=$?
fi
if [[ $gitStatus -ne 0 ]]; then
    updateSay "Git update failed -- nothing was installed."
    # SHOW it, do not just name it. errorStat's own non-exitFail path already
    # tails the log for exactly this reason, and this path is the one an admin
    # reaches most: the git error ("couldn't find remote ref", "would be
    # overwritten by checkout") is the whole diagnosis, and naming a file makes
    # them go and open it. exitFail is set here, so errorStat returned instead
    # of doing this itself.
    if [[ -s $error_log ]]; then
        echo " |"
        while IFS= read -r line; do
            echo " | $line"
        done < <(tail -n 5 "$error_log")
        echo " |"
    fi
    echo " * Full log: $error_log"
    exit 1
fi

# Before nothingNew, which takes the FOS release from the version.
# --unattended sets $autoYes too.
if [[ -n $autoYes && ${FOG_install_type} == [Ss] ]]; then
    writeCheckoutVersion
fi

# A nightly run, or one with --yes, does not reinstall what is already installed:
# the installer restarts the FOG services. Success, because "Last successful
# update" is what an admin reads.
if mayInstallNothing && nothingNew; then
    updateSay "This server is already up to date; nothing was installed."
    [[ -z $unattended ]] && echo " * To install it again, for example after a change in .fogsettings, add --force."
    updateResult=success
    updateDetail="already up to date"
    # The git update can have moved the checkout back to what is installed.
    versionBefore=$(fogVersionIn "${FOG_git_path}")
    exit 0
fi

# A storage node never gets ahead of its main server. The next run sees that the
# checkout is not the recorded install, and installs it then.
if [[ -n $unattended && ${FOG_install_type} == [Ss] ]] && nodeMustWait; then
    exit 0
fi

# INTERACTIVE by default, and -Y only when the admin asked for unattended.
#
# It was unconditionally -Y, which is defensible for a same-line update where
# .fogsettings already holds every answer -- and wrong for the case that
# matters most, a 1.5 server crossing to 1.6. That upgrade meets settings the
# old .fogsettings has never held, and -Y takes a default for each of them
# without ever saying so. An unattended install is a thing to opt into, not the
# thing that happens because you typed `updatefog.sh`.
#
# Teed rather than redirected, for the same reason: an install nobody can see
# cannot be answered, and even under --yes a long upgrade that prints nothing
# until it ends is worse for whoever is watching it. The log keeps everything
# it kept before.
#
# Everything else the installer does -- the backups, the restores, recording
# the channel, naming a commit to go back to if this fails -- is its own, and
# is identical whether or not this script invoked it.
yesFlag=()
[[ -n $autoYes ]] && yesFlag=(-Y)
# GH-2369: forwarded only when given, like --channel, so a plain run keeps the
# FOS channel .fogsettings holds. The installer that runs is the one just
# checked out, and a branch older than this option would refuse it as unknown
# and fail the whole update. So ask that installer first, and say so plainly
# when it cannot take the option.
fosChannelArgs=()
if [[ -n $sfoschannel ]]; then
    if grep -q 'fos-channel:' "${FOG_git_path}/bin/installfog.sh" 2>/dev/null; then
        fosChannelArgs=(--fos-channel "$sfoschannel")
    else
        updateSay "The installer on ${branch} does not support --fos-channel yet."
        echo " | Updating without it. The FOS channel is unchanged."
        echo
    fi
fi
# Same guard as --fos-channel: an older installer would refuse the option.
autoUpdateArgs=()
if [[ -n $sautoupdate ]]; then
    if grep -q 'auto-update' "${FOG_git_path}/bin/installfog.sh" 2>/dev/null; then
        case $sautoupdate in
            on) autoUpdateArgs=(--auto-update) ;;
            off) autoUpdateArgs=(--no-auto-update) ;;
            *) autoUpdateArgs=(--auto-update="$sautoupdate") ;;
        esac
    else
        echo " * The installer on ${branch} does not support --auto-update yet."
        echo " | Updating without it. Unattended updates are unchanged."
        echo
    fi
fi
# PIPESTATUS, not $?: piping into tee makes $? tee's status, which is 0 even
# when the installer failed.
(cd "${FOG_git_path}/bin" && bash installfog.sh "${yesFlag[@]}" "${channelArgs[@]}" "${fosChannelArgs[@]}" "${autoUpdateArgs[@]}" 2>&1 | tee -a "$error_log" ${updateScreen:+"$updateScreen"}; exit "${PIPESTATUS[0]}")
installStatus=$?
cd "$workingdir"

if [[ $installStatus -eq 0 ]]; then
    updateSay "Update completed successfully."
    exit 0
fi

# No revert. installfog.sh has already named the commit to go back to if there
# is one worth naming (offerRevert) -- but it printed that into $error_log,
# because this script redirects the child there, so say where to look.
updateSay "installfog.sh failed (exit $installStatus)."
echo " * The system has NOT been reverted. See $error_log -- if the checkout"
echo " | moved, the installer named the commit to reset to at the end of it."
echo " | bin/revertupdate.sh reports the same, and can do the checkout and the"
echo " | database restore for you."
exit $installStatus
