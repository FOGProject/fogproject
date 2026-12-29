#!/usr/bin/env bash
#
# Gate: a script that makes a temporary folder stops when it did not get one.
#
#   bash tests/sandbox-is-checked.test.sh
#
# With no check, the variable is empty after a failure (a full /tmp is enough).
# Then "$SANDBOX/tmp" is the real /tmp and "$SANDBOX/etc" the real /etc, on
# the computer of whoever runs the check, and these scripts delete and chmod
# what is in there.
#
# Write: SANDBOX="$(mktemp -d)" || exit 1
# Not with `local`, `export` or `readonly` on the same line: those hide the
# failure of mktemp.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/.." && pwd)"

# Apart, so that no pattern or sample line here looks like a command.
mt="mktemp"
mk="$mt -d"

# The command that makes a folder: variables, "command" or a path can be before
# the name, and options before -d. An argument can have one $(...) in it.
arg='([^[:space:]()]|\$\([^()]*\))+'
made="([A-Za-z_][A-Za-z0-9_]*=($arg)?[[:space:]]+)*(command[[:space:]]+)?([^[:space:]()=]*/)?$mt([[:space:]]+$arg)*[[:space:]]+(-[a-zA-Z]*d[a-zA-Z]*|--directory)"
# The same as the whole of NAME=$(...).
var="[A-Za-z_][A-Za-z0-9_]*=\"?\\\$\\($made([[:space:]]+$arg)*[[:space:]]*\\)\"?"

# unchecked <folder>   -> the lines that go on without a folder. Each command as
# above counts, and only the forms below have a check. A folder made in the
# middle of another command, as in A=$(readlink -f "$(...)"), has none: the
# other command hides the failure.
unchecked() {
    grep -rnE "(^|[(\`;&|{!]|then|do|else)[[:space:]]*$made([^A-Za-z0-9_-]|\$)" "$1" --include='*.sh' \
        | grep -vE '^[^:]*:[0-9]*:[[:space:]]*#' \
        | grep -vE "^[^:]*:[0-9]*:[[:space:]]*(local [a-z]+; )?$var[[:space:]]*(\\|\\||&&[^|]*\\|\\|)[[:space:]]*(\\{ .*)?(exit|return|die)" \
        | grep -vE "^[^:]*:[0-9]*:[[:space:]]*if $var; then\$"
}

# The gate itself, on lines with a known answer.
SANDBOX="$(mktemp -d)" || exit 1
trap 'rm -rf "$SANDBOX"' EXIT
forms=("$mt --directory" "$mt -t x.XXXXXX -d" "$mt -p /x -d" "$mt -q -d" "$mt -qd" "$mt -p \"\$(pwd)\" -d"
    "TMPDIR=/x $mk" "TMPDIR=\"\$(pwd)\" $mk" "command $mk" "/usr/bin/$mk")
{
    for form in "${forms[@]}"; do
        echo "A=\"\$($form)\" || exit 1"
        echo "if A=\$($form); then"
    done
    echo "A=\"\$($mk)\" || exit 1"
    echo "    B=\$($mk \"\$A/x.XXXXXX\") || return 1"
    echo "C=\"\$($mk)\" && [[ -n \$C ]] || exit 1"
    echo "D=\$($mk) || { echo no folder; exit 1; }"
    echo "if E=\$($mk -t x.XXXXXX); then"
    echo "F=\$($mk /tmp/x.XXXXXX) || exit 1; F=\$(readlink -f \"\$F\") || exit 1"
    echo "# G=\$(readlink -f \"\$($mk)\")"
    echo "G=\$($mt) # a file"
} > "$SANDBOX/good.sh"
{
    for form in "${forms[@]}"; do
        echo "A=\"\$($form)\""
        echo "$form"
        echo "A=\$(readlink -f \"\$($form)\") || exit 1"
    done
    echo "A=\"\$($mk)\""
    echo "B=\$($mk); trap 'rm -rf \"\$B\"' EXIT"
    echo "    local C=\$($mk) || return 1"
    echo "D=\$($mk) || true"
    echo "E=\$(readlink -f \"\$($mk /tmp/x.XXXXXX)\")"
    echo "F=\$(readlink -f \"\$($mk)\") || exit 1"
    echo "G=\"\$(cd \"\$($mk)\" && pwd)\" || exit 1"
    echo "cd \"\$($mk)\""
    echo "H=\`$mk\`"
    echo "$mk > \"\$LIST\""
    echo "I=(\"\$($mk)\")"
} > "$SANDBOX/bad.sh"
[[ $(unchecked "$SANDBOX" | grep -c 'good\.sh') -eq 0 ]] || { echo "FAIL: the gate refuses a checked folder"; exit 1; }
[[ $(unchecked "$SANDBOX" | grep -c 'bad\.sh') -eq $(wc -l < "$SANDBOX/bad.sh") ]] || { echo "FAIL: the gate misses an unchecked folder"; exit 1; }

found=$(unchecked "$ROOT/tests"; unchecked "$ROOT/bin")
if [[ -n $found ]]; then
    echo "FAIL: these lines go on without a temporary folder. Add: || exit 1"
    echo "$found"
    exit 1
fi
echo "PASS: every temporary folder is checked"
