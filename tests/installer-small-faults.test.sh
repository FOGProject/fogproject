#!/bin/bash
#
# Small faults of the installer, the reporting setup and FOGBackup.sh (#4084).
#
#   tests/installer-small-faults.test.sh
#
#   A. FOGBackup.sh with a relative -B path writes into that folder, not into a
#      second one inside it.
#   B. A ' in the program folder: fog.conf and fogpaths.php read back as the
#      same path.
#   C. setupFogReporting writes its settings from an awk script with Windows
#      line endings, which busybox awk refuses.
#   D. A fresh install writes no false error to its log: no mv of a missing
#      file, no checksum of a file that is not downloaded yet, and a guard at
#      each step that this test cannot run.
#
# The real functions run here, with stubs for curl, mv and the database client.
# No root, no network, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
[[ -f $FUNCS ]] || { echo "ERROR: $FUNCS not found" >&2; exit 1; }

PASS=0 FAIL=0
# check <name> <status>: status 0 is a pass.
check() {
    if [[ $2 -eq 0 ]]; then
        PASS=$((PASS + 1))
        printf '  ok    %s\n' "$1"
    else
        FAIL=$((FAIL + 1))
        printf '  FAIL  %s\n' "$1"
    fi
}

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

echo "A. FOGBackup.sh with a relative path"
mkdir -p "$WORK/a/utils/FOGBackup" "$WORK/a/lib/common" "$WORK/a/run/backups"
cp "$REPO/utils/FOGBackup/FOGBackup.sh" "$WORK/a/utils/FOGBackup/"
cat > "$WORK/a/lib/common/utils.sh" <<'EOF'
handleError() { echo "$1"; exit "$2"; }
dots() { :; }
EOF
(cd "$WORK/a/run" && bash "$WORK/a/utils/FOGBackup/FOGBackup.sh" -D -R -S -I -B backups) >/dev/null 2>&1
status=$?
made=("$WORK/a/run/backups/"*_0/mysql)
[[ $status -eq 0 && -d ${made[0]} && ! -e $WORK/a/run/backups/backups ]]
check "-B backups makes backups/<date>_0 and no backups/backups" $?

# shellcheck source=/dev/null
. "$FUNCS" >/dev/null 2>&1
dots() { :; }
errorStat() { :; }
error_log="$WORK/error.log"
: > "$error_log"
sqlclient=:
timestamp=1234

echo "B. a program folder with a quote"
eval "$(sed -n '/^settingsValue() {$/,/^}$/p' "$REPO/bin/bootstrap.sh")"
# Each function: the file reads back as folder $1, for the programs that read it.
confReadsBack() {
    local fogprogramdir="$1/" got
    rm -f "$WORK/fog.conf"
    writeBasePathConf "$WORK/fog.conf" 2>/dev/null
    got=$(fogprogramdir=""; . "$WORK/fog.conf" 2>/dev/null; printf '%s' "$fogprogramdir")
    [[ $got == "$1" ]] || { echo "        sourced: $got"; return 1; }
    got=$(settingsValue "$WORK/fog.conf" fogprogramdir)
    [[ $got == "$1" ]] || { echo "        bootstrap.sh: $got"; return 1; }
}
pathsReadBack() {
    local fogprogramdir="$1/" webdirdest="$1/web/" PKI_root_dir="$1/pki" got
    writeFogPaths "$WORK/fogpaths.php"
    php -l "$WORK/fogpaths.php" >/dev/null 2>&1 || { echo "        php -l refuses the file"; return 1; }
    got=$(php -r 'require $argv[1]; echo FOG_BASE_DIR, "|", FOG_WEB_DIR, "|", FOG_PKI_DIR;' "$WORK/fogpaths.php")
    [[ $got == "$1|$1/web|$1/pki" ]] || { echo "        PHP: $got"; return 1; }
}
for dir in "/opt/a'b" "/opt/a'b\\c\\'d&e \"f\" \$HOME'"; do
    confReadsBack "$dir"
    check "fog.conf reads back as $dir" $?
    pathsReadBack "$dir"
    check "fogpaths.php reads back as $dir" $?
done

echo "C. setupFogReporting, an awk script with Windows line endings"
# Busybox awk's refusal, on any machine: exit 2 for a carriage return in the
# program, and otherwise the real awk.
cat > "$WORK/awk" <<'EOF'
#!/bin/bash
[[ $1 == -f ]] || exit 2
program=$2
[[ $program == - ]] && program=/dev/stdin
cat "$program" > "$0.program"
LC_ALL=C grep -q $'\r' "$0.program" && exit 2
exec awk -f "$0.program"
EOF
chmod +x "$WORK/awk"
eval "$(declare -f setupFogReporting | sed \
    -e "s|/usr/bin/awk|$WORK/awk|" \
    -e "s|/etc/cron.d|$WORK/cron.d|g" \
    -e "s|/var/log/fog|$WORK/log|g")"
mkdir -p "$WORK/cron.d" "$WORK/tree/bin" "$WORK/tree/utils"
cp -R "$REPO/utils/reporting" "$WORK/tree/utils/"
sed -i 's/$/\r/' "$WORK/tree/utils/reporting/reportingcronrandom.awk"
workingdir="$WORK/tree/bin"
fogprogramdir="$WORK/fog"
FOG_send_reports=yes
FOG_os_id=2
# mv, and a list of the missing files that it was asked to move.
: > "$WORK/missing"
mv() {
    local from="${*: -2:1}"
    [[ -e $from ]] || echo "$from" >> "$WORK/missing"
    command mv "$@"
}
setupFogReporting >/dev/null 2>&1
grep -qE '^day_of_week=[0-9]+$' "$WORK/fog/reporting/settings"
check "settings holds day_of_week=" $?

echo "D. no false error on a fresh install"
cron="$WORK/cron.d/fog_reporting" report="$WORK/fog/reporting/report.sh"
missing=$(<"$WORK/missing")
[[ -z $missing && -s $cron && -s $report ]]
fresh=$?
# A second run still backs up what it replaces.
echo "# an earlier file" | tee "$cron" > "$report"
setupFogReporting >/dev/null 2>&1
[[ $fresh -eq 0 && $(<"$cron.$timestamp") == "# an earlier file" \
    && $(<"$report.$timestamp") == "# an earlier file" ]]
check "setupFogReporting: mv gets no missing file, and an earlier file is backed up" $?
[[ -z $missing ]] || sed 's/^/        /' <<< "$missing"

# downloadfiles, with a .sha256 file and no payload file. Each payload is asked
# for first, and is checked after that.
mkdir -p "$WORK/dl" "$WORK/web/service/ipxe" "$WORK/web/client"
: > "$WORK/calls"
_installerTmpDir() { echo "$WORK/dl"; }
curl() {
    local url="${*: -1}" name
    name=${url##*/}
    case $url in
        *api.github.com*) printf '{}\n200' ;;
        *.sha256) echo "stub" > "$name" ;;
        *) echo "get $name" >> "$WORK/calls"; echo "stub" > "$name" ;;
    esac
}
sha256sum() {
    [[ $1 == -c ]] || return 0
    echo "check ${2%.sha256}" >> "$WORK/calls"
    [[ -f ${2%.sha256} ]]
}
for fn in _stampFosAttr _stampFogSum _ensureSecureBootKeys _ensureSecureBootPlatformKeys \
    _resignKernels _installSecureBootSigner _publishSecureBootKit _publishSecureBootAuthVars; do
    eval "$fn() { :; }"
done
names=(init.xz init_32.xz bzImage bzImage32 FOGService.msi SmartInstaller.exe arm_init.cpio.gz arm_Image)
want=""
for name in "${names[@]}"; do
    echo "stub" > "$WORK/dl/$name.sha256"
    want+="get $name"$'\n'"check $name"$'\n'
done
version="1.8.0-test"
internet_ok=1
inetConnectTimeout=1
inetMaxTime=1
webdirdest="$WORK/web"
(cd "$REPO/bin" && downloadfiles) >/dev/null 2>&1
[[ $(<"$WORK/calls") == "${want%$'\n'}" ]]
check "downloadfiles: each file is downloaded, and only then checked" $?

# guarded <name> <step> <guard> <count>: the source has <count> lines with
# <step>, and each has <guard> on the same line or on the line before it.
guarded() {
    local got
    got=$(STEP="$2" GUARD="$3" awk '
        /^[[:space:]]*#/ { next }
        index($0, ENVIRON["STEP"]) {
            seen++
            if ((before $0) ~ ENVIRON["GUARD"]) held++
        }
        { before = $0 }
        END { print seen + 0, held + 0 }
    ' "$FUNCS")
    [[ $got == "$4 $4" ]]
    check "$1 has its guard" $?
}
guarded "configureHttpd: find in the backup" \
    'find "${DB_backup_path}/fog_web_${version}.BACKUP/management/other/"' \
    '\[\[ -d [$][{]DB_backup_path[}]/fog_web_[$][{]version[}][.]BACKUP/management/other/ \]\]' 1
guarded "createSSLCA: mv of the virtual host, nginx and Apache" \
    'mv -fv "${etcconf}" "${etcconf}.${timestamp}"' \
    '\[\[ -e [$]etcconf \]\]' 2
# The nginx branch had its guard, on sites-enabled.
guarded "createSSLCA: a2dissite 001-fog, nginx and Apache" \
    'a2dissite 001-fog' \
    '-e .*/etc/apache2/sites-(available|enabled)/001-fog[.]conf' 2
guarded "configureTFTPandPXE: cp of the earlier TFTP files" \
    'cp -Rf $tftpdirdst/* ${tftpdirdst}.prev/' \
    'compgen -G "[$]tftpdirdst/[*]"' 1

echo
echo "$PASS passed, $FAIL failed"
(( FAIL == 0 ))
