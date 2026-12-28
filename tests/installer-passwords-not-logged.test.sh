#!/bin/bash
#
# A password that the installer shows is on the terminal and never logged.
#
#   tests/installer-passwords-not-logged.test.sh
#
# installfog.sh sends its output through tee into error_logs/. The password
# goes to /dev/tty instead. Without a terminal the installer names the settings
# file. A password that an older installer logged is removed from the logs.
#
# Needs python3 for a terminal. No root, no install.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
FUNCS="$REPO/lib/common/functions.sh"
WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }

for fn in _showPasswordLine _scrubLoggedPasswords; do
    awk -v fn="$fn" '$0 == fn "() {" {p = 1} p {print} p && /^}/ {p = 0}' "$FUNCS"
done >"$WORK/fn.sh"
check 'both functions are in functions.sh' '[[ $(grep -c "^_" "$WORK/fn.sh") -eq 2 ]]'
# As installfog.sh does it: everything printed goes through tee into a log.
cat >"$WORK/run.sh" <<EOF
. "$WORK/fn.sh"
SVC_password='Tst/&\\9x'
exec &> >(tee -a "\$1")
_showPasswordLine "   Management Password: \$SVC_password" "   Management Password: see SVC_password in /opt/fog/.fogsettings"
sleep 1
EOF

if command -v python3 >/dev/null 2>&1; then
    python3 -c 'import pty, sys; pty.spawn(sys.argv[1:])' bash "$WORK/run.sh" "$WORK/tty.log" >"$WORK/screen" </dev/null
    check 'with a terminal: the screen shows the password' 'grep -qF "Management Password: Tst/&\\9x" "$WORK/screen"'
    check 'with a terminal: the log says that it is not there' 'grep -q "not in the install log" "$WORK/tty.log"'
    check 'with a terminal: the log does not hold it' '! grep -qF "Tst/" "$WORK/tty.log"'
else
    echo '  skip  python3 is not installed: no terminal case'
fi
setsid bash "$WORK/run.sh" "$WORK/notty.log" >"$WORK/out" 2>&1 </dev/null
sleep 2
check 'without a terminal: the output names the settings file' 'grep -q "see SVC_password in /opt/fog/.fogsettings" "$WORK/out"'
check 'without a terminal: neither the output nor the log holds it' '! grep -qF "Tst/" "$WORK/out" "$WORK/notty.log"'

. "$WORK/fn.sh"
printf 'before\n   Management Username: fogproject\n   Management Password: Old/&1\n   Database root password: Old/2\n   DB_password='"'"'Old/3'"'"'\nafter\n' >"$WORK/old.log"
printf 'nothing here\n' >"$WORK/clean.log"
inode=$(ls -i "$WORK/old.log")
sum=$(cksum <"$WORK/clean.log")
_scrubLoggedPasswords "$WORK/old.log" "$WORK/clean.log" "$WORK/missing.log"
check 'scrub: the old password is gone' '! grep -qF "Old/" "$WORK/old.log"'
check 'scrub: the other lines stay' '[[ $(cat "$WORK/old.log") == $'"'"'before\n   Management Username: fogproject\n   Management Password: (removed)\n   Database root password: (removed)\n   DB_password=(removed)\nafter'"'"' ]]'
check 'scrub: the file is the same file' '[[ $(ls -i "$WORK/old.log") == "$inode" ]]'
check 'scrub: a log without it is untouched' '[[ $(cksum <"$WORK/clean.log") == "$sum" ]]'

check 'no installer line prints one of the three itself' '! grep -nE "^ *echo.*(SVC_password|snmysqlrootpass|snmysqlstoragepass)\}?.?\"$" "$REPO/bin/installfog.sh" "$FUNCS"'
check 'each of the three goes through _showPasswordLine' '[[ $(cat "$REPO/bin/installfog.sh" "$FUNCS" | grep -cE "^ *_showPasswordLine .*(SVC_password|snmysqlrootpass|snmysqlstoragepass)") -eq 3 ]]'
check 'installfog.sh cleans the old logs' 'grep -q "_scrubLoggedPasswords \"" "$REPO/bin/installfog.sh"'

echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
