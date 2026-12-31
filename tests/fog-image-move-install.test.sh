#!/bin/bash
#
# The installer step of fog-image-move (#3128, ADR 0072).
#
#   tests/fog-image-move-install.test.sh
#
# Runs the installer functions as the current user on a scratch folder:
#   - the first line of the installed program is the full path of PHP, also on
#     Alpine, which has no unversioned php;
#   - root owns the program and its folder, and nobody else can write them;
#   - a failure is one warning, never an error status, and leaves no program;
#   - the uninstaller names the program and removes it.
#
# No root, no network. Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
command -v php >/dev/null 2>&1 || { echo "SKIP: no php"; exit 0; }

PASS=0 FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
# shellcheck source=/dev/null
. "$REPO/lib/common/functions.sh" >/dev/null 2>&1
# shellcheck source=/dev/null
. "$REPO/lib/common/uninstall.sh" >/dev/null 2>&1
declare -F _installImageMove _removePoolRead _ifPresent >/dev/null \
    || { echo "ERROR: a function is missing" >&2; exit 1; }
error_log="$WORK/error.log"
: >"$error_log"
fogprogramdir="$WORK/opt fog"
workingdir="$REPO/bin"
bin="$fogprogramdir/bin"
mkdir -p "$bin" "$WORK/path"
# Needs root. Each call is written down.
chown() { echo "chown $*" >>"$WORK/calls"; }
run() { : >"$WORK/calls"; out=$(_installImageMove 2>&1); rc=$?; }

echo "install:"
[[ $(declare -f installUtilities | grep -c '^ *_installImageMove;\?$') -eq 1 ]] \
    && ok "installUtilities installs the program" || bad "installUtilities does not install the program"
FOG_os_id=1
chmod 777 "$bin"
run
is "$rc [$out]" "0 []" "it works and says nothing"
is "$(head -n 1 "$bin/fog-image-move")" "#!$(command -v php)" "the first line is the full path of PHP"
is "$(tail -n +2 "$bin/fog-image-move" | sha256sum)" "$(sha256sum <"$REPO/bin/fog-image-move.php")" "the rest is the file of the repository"
is "$(stat -c %a "$bin") $(stat -c %a "$bin/fog-image-move")" "755 755" "only the owner can write the folder and the program"
is "$(cat "$WORK/calls")" "chown root:root $bin"$'\n'"chown root:root $bin/.fog-image-move.new" "root owns both"
is "$(ls -A "$bin")" "fog-image-move" "no other file stays"
is "$("$bin/fog-image-move" version)" $'\nfog-image-move 1' "the installed program starts"

echo "Alpine:"
ln -s "$(command -v php)" "$WORK/path/php84"
real="$PATH"
PATH="$WORK/path:$PATH"
FOG_os_id=3 php_apk=84
run
is "$rc [$out] $(head -n 1 "$bin/fog-image-move")" "0 [] #!$WORK/path/php84" "the versioned program of the distribution"
PATH="$real"
php_apk=none
run
is "$rc [$out] $(head -n 1 "$bin/fog-image-move")" "0 [] #!$(command -v php)" "php, when there is no versioned one"
FOG_os_id=1

echo "failures:"
fails() { is "$rc $(grep -c 'fog-image-move was not installed' <<<"$out") $(ls -A "$bin")" "0 1 " "$1: one warning, and no program is left"; }
chown() { return 1; }
run
fails "root cannot own it"
chown() { :; }
run
workingdir="$WORK/none"
run
fails "the file is not in the checkout"
workingdir="$REPO/bin"
run
command() { return 1; }
run
unset -f command
fails "there is no PHP"

echo "uninstall:"
run
[[ $(_ifPresent "$bin/fog-image-move") == *"$bin/fog-image-move"* ]] \
    && grep -q '_ifPresent "$fogprogramdir/bin/fog-image-move"' "$REPO/lib/common/uninstall.sh" \
    && ok "the plan names the program" || bad "the plan does not name the program"
_poolReadKeysFile() { :; }
_removePoolRead
is "$? $(ls -A "$bin")" "0 " "the program goes"
_removePoolRead
is "$?" "0" "a second time is no failure"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
