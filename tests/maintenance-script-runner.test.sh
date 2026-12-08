#!/bin/bash
#
# Guards how the installer runs the maintenance/ scripts (GH-2529).
#
#   tests/maintenance-script-runner.test.sh
#
# _runMaintenanceScript runs `php <webdirdest>/maintenance/<script> <args>` as
# the web user with `su -s "$BASH" "$apacheuser" -c <command>`. The command
# goes through a shell twice (the installer's, then su's), so the failure to
# guard is quoting: a password with a space, a quote, a dollar sign or a
# semicolon must reach the script as one argument, byte for byte, and must
# never be run. This runs the REAL function body out of functions.sh with a
# stand-in `su` (it parses -s SHELL USER -c COMMAND, as util-linux su and
# busybox su both accept, and runs SHELL -c COMMAND) and a stand-in `php` that
# prints each argument it received, and the first line of its stdin.
#
# It also pins the user switch itself: the call names ${apacheuser}, and never
# runs the script as the installer's own user (root).
#
# No root, no network, no FOG install.
#
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
FUNCS="lib/common/functions.sh"
[[ -r $FUNCS ]] || { echo "cannot read $FUNCS -- run this from the repository"; exit 1; }

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }

body() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { inside = 1 }
        inside { print }
        inside && /^}/ { exit }
    ' "$FUNCS" | grep -vE '^[[:space:]]*#'
}

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/bin"

body _runMaintenanceScript > "$tmp/under-test.sh"
if [[ ! -s $tmp/under-test.sh ]]; then
    bad "_runMaintenanceScript() is not in $FUNCS"
    printf '\n%d passed, %d failed\n' "$PASS" "$FAIL"
    exit 1
fi

# A su that records who it was asked to become, then runs the command in the
# shell it was given, as the real one does.
cat > "$tmp/bin/su" <<'SU'
#!/bin/bash
[[ $1 == -s ]] || exit 90
shell=$2
user=$3
[[ $4 == -c ]] || exit 91
echo "$user" > "$SU_USER_FILE"
exec "$shell" -c "$5"
SU
# A php that prints what it received, one argument per line, and its cwd.
cat > "$tmp/bin/php" <<'PHP'
#!/bin/bash
echo "PWD=$PWD"
for a in "$@"; do
    printf 'ARG=%s\n' "$a"
done
IFS= read -r line
printf 'STDIN=%s\n' "$line"
printf 'ENV=%s\n' "${_maintenanceStdin-unset}"
exit "${PHP_EXIT:-0}"
PHP
chmod +x "$tmp/bin/su" "$tmp/bin/php"

run() {
    PATH="$tmp/bin:$PATH" SU_USER_FILE="$tmp/user" PHP_EXIT="${PHP_EXIT:-0}" bash -c "
        apacheuser=testweb
        webdirdest=/var/www/fog/
        error_log=$tmp/error.log
        . '$tmp/under-test.sh'
        _runMaintenanceScript \"\$@\"
    " _ "$@"
}

nasty='p a"s$s'"'"'w;or`d'
out=$(run create_update_node.php nodePass --ip=10.0.0.5 "--name=$nasty" --user=fog)
if [[ $out == *"ARG=--name=$nasty"* ]]; then
    ok "a value with a space, quotes, a dollar sign, a semicolon and a backtick arrives as one argument"
else
    bad "the value did not survive the double shell -- got: $out"
fi
# The secret goes on stdin (--pass=-), never in the argument list that ps shows.
out=$(_maintenanceStdin="$nasty" run create_update_node.php nodePass --ip=10.0.0.5 --pass=- --user=fog)
if [[ $out == *"STDIN=$nasty"* ]]; then
    ok "a secret with a space, quotes, a dollar sign, a semicolon and a backtick arrives on stdin intact"
else
    bad "the secret did not arrive on stdin -- got: $out"
fi
if [[ $(grep '^ARG=' <<< "$out") != *'p a"s'* && $out == *"ARG=--pass=-"* ]]; then
    ok "the secret is not in the arguments the script receives, only --pass=-"
else
    bad "the secret leaked into the argument list -- got: $out"
fi
# The caller sets _maintenanceStdin as a prefix assignment, which bash exports
# to every child; the runner must drop it before su, or the secret sits in the
# environment of su, bash and php.
if [[ $out == *"ENV=unset"* ]]; then
    ok "the secret is not in the script's environment"
else
    bad "the secret leaked into the environment -- got: $out"
fi
if [[ $out == *"ARG=/var/www/fog/maintenance/create_update_node.php"* \
        && $out == *"ARG=nodePass"* && $out == *"ARG=--ip=10.0.0.5"* ]]; then
    ok "the script path is <webdirdest>/maintenance/<script>, and the command and fields follow"
else
    bad "the script path or the fields are wrong -- got: $out"
fi
if [[ $out == *'ARG=display_errors=stderr'* ]]; then
    ok "display_errors goes to stderr, so a PHP error stays out of the stdout the installer parses"
else
    bad "display_errors is not sent to stderr -- got: $out"
fi
[[ $(cat "$tmp/user") == testweb ]] && ok "the script runs as \${apacheuser}" \
    || bad "su was not asked to become \${apacheuser} -- got: $(cat "$tmp/user" 2>/dev/null)"
[[ $out == PWD=/* && $out == *$'\n'* && $(head -n1 <<< "$out") == "PWD=/" ]] \
    && ok "it runs from /, not the installer's own directory" \
    || bad "the working directory is not / -- got: $(head -n1 <<< "$out")"

PHP_EXIT=7 run check_node_exists.php --ip=10.0.0.5 >/dev/null
[[ $? -eq 7 ]] && ok "the script's exit status is the function's exit status" \
    || bad "the script's exit status was lost"

# A su that cannot run the command: the caller must see non-zero.
cat > "$tmp/bin/su" <<'SU'
#!/bin/bash
exit 125
SU
run check_node_exists.php --ip=10.0.0.5 >/dev/null
[[ $? -eq 125 ]] && ok "a failed user switch is a failed run, never a quiet success" \
    || bad "a failed su was reported as success"

echo
printf '%d passed, %d failed\n' "$PASS" "$FAIL"
[[ $FAIL -eq 0 ]]
