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

# unchecked <folder>   -> the lines that go on without a folder
unchecked() {
    grep -rnE '=[[:space:]]*"?(\$\(|`)mktemp -d' "$1" --include='*.sh' \
        | grep -vE '^[^:]*:[0-9]*:[[:space:]]*#' \
        | grep -vE '^[^:]*:[0-9]*:[[:space:]]*(local [a-z]+; )?[A-Za-z_][A-Za-z0-9_]*="?\$\(mktemp -d[^()]*\)"?[[:space:]]*(\|\||&&[^|]*\|\|)[[:space:]]*(\{ .*)?(exit|return|die)' \
        | grep -vE '^[^:]*:[0-9]*:[[:space:]]*if [A-Za-z_][A-Za-z0-9_]*="?\$\(mktemp -d[^()]*\)"?; then$'
}

# The gate itself, on lines with a known answer.
SANDBOX="$(mktemp -d)" || exit 1
trap 'rm -rf "$SANDBOX"' EXIT
mk="mktemp -d"
{
    echo "A=\"\$($mk)\" || exit 1"
    echo "    B=\$($mk \"\$A/x.XXXXXX\") || return 1"
    echo "C=\"\$($mk)\" && [[ -n \$C ]] || exit 1"
    echo "D=\$($mk) || { echo no folder; exit 1; }"
    echo "if E=\$($mk -t x.XXXXXX); then"
} > "$SANDBOX/good.sh"
{
    echo "A=\"\$($mk)\""
    echo "B=\$($mk); trap 'rm -rf \"\$B\"' EXIT"
    echo "    local C=\$($mk) || return 1"
    echo "D=\$($mk) || true"
} > "$SANDBOX/bad.sh"
[[ $(unchecked "$SANDBOX" | grep -c 'good\.sh') -eq 0 ]] || { echo "FAIL: the gate refuses a checked folder"; exit 1; }
[[ $(unchecked "$SANDBOX" | grep -c 'bad\.sh') -eq 4 ]] || { echo "FAIL: the gate misses an unchecked folder"; exit 1; }

found=$(unchecked "$ROOT/tests"; unchecked "$ROOT/bin")
if [[ -n $found ]]; then
    echo "FAIL: these lines go on without a temporary folder. Add: || exit 1"
    echo "$found"
    exit 1
fi
echo "PASS: every temporary folder is checked"
