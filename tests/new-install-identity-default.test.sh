#!/bin/bash
#
# A new server starts with FOG_HOST_IDENTIFY_SMBIOS on `register`, and an
# existing one keeps its value (#1902).
#
# This runs the real function of the installer on a stand-in for the database
# client, which answers the count of the hosts and notes each UPDATE.
#
# Usage: bash tests/new-install-identity-default.test.sh
# Exit status 0 = pass, 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
eval "$(sed -n '/^applyNewInstallIdentityDefault() {/,/^}/p' lib/common/functions.sh)"

fails=0
client() {
    case "$*" in
        *'SELECT COUNT(*) FROM hosts'*) printf '%s' "$hostRows" ;;
        *UPDATE*) printf '%s\n' "$*" >>"$WORK/updates" ;;
    esac
}
dots() { :; }
errorStat() { :; }
sqlclient=client sqloptionsuser='' DB_password=x DB_name=fog error_log="$WORK/log"

# check <name> <priorInstall> <answer for the hosts> <number of UPDATEs>
check() {
    priorInstall=$2 hostRows=$3
    : >"$WORK/updates"
    applyNewInstallIdentityDefault
    local got
    got=$(wc -l <"$WORK/updates")
    if [[ $got -eq $4 ]]; then
        echo "ok: $1"
    else
        echo "FAIL: $1 (want $4 UPDATEs, got $got)"
        fails=1
    fi
}

check 'a new server gets register' 0 0 1
if grep "settingValue='register' WHERE settingKey='FOG_HOST_IDENTIFY_SMBIOS' AND settingValue='log'" "$WORK/updates" >/dev/null; then
    echo 'ok: and only when the value is still log'
else
    echo 'FAIL: and only when the value is still log'
    fails=1
fi
check 'an update changes nothing' 1 0 0
check 'nor does an install on a database with hosts' 0 3 0
check 'nor does an install that cannot read the hosts' 0 '' 0

# After the schema, which makes the setting.
schema=$(grep -n '^ *updateDB$' bin/installfog.sh | tail -1 | cut -d: -f1)
calls=$(grep -n '^ *applyNewInstallIdentityDefault$' bin/installfog.sh | cut -d: -f1)
if [[ -n $schema && -n $calls && $(tail -1 <<<"$calls") -gt $schema ]]; then
    echo 'ok: the installer calls it after the schema'
else
    echo "FAIL: the installer calls it after the schema (schema line $schema, call line $calls)"
    fails=1
fi
exit $fails
