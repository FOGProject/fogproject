#!/bin/bash
#
# A bad option must not exit 0 (usage() used to end in `exit 0`).
#
# usage() ended in `exit 0`, so every `usage; exit N` pair was dead code and a
# typo'd option read as success to cron and the web UI updater. This runs each
# of the five scripts for real, as a non-root user with the root gate turned
# off, and checks the exit status. Every case stops in option parsing, before
# the script does any work.
#
# Usage: bash tests/usage-exit-status.test.sh
#        SCRIPTS_DIR=<dir holding the five scripts> bash tests/usage-exit-status.test.sh
# Exit status 0 = pass, 1 = fail.

cd "$(dirname "$0")/.." || exit 1
root="$(pwd)"
SCRIPTS_DIR="${SCRIPTS_DIR:-$root/bin}"

PASS=0
FAIL=0
ok() { echo "  ok   $1"; PASS=$((PASS + 1)); }
bad() { echo "  FAIL $1"; FAIL=$((FAIL + 1)); }

work="$(mktemp -d)" || exit 1
trap 'rm -rf "$work"' EXIT

# installfog.sh sources ../lib/common/*.sh before it parses options, so the
# fixture mirrors bin/ and lib/ in a scratch tree. Nothing is written outside it.
mkdir -p "$work/bin" "$work/lib"
cp -r "$root/lib/." "$work/lib/"
# The lock of the whole machine has its own test, installer-lock.test.sh.
printf 'takeInstallLock() { :; }\notherInstallRuns() { return 1; }\n' > "$work/lib/common/installlock.sh"

scripts=(installfog.sh updatefog.sh restorekernel.sh revertfog.sh revertupdate.sh)
for s in "${scripts[@]}"; do
    if [[ ! -r $SCRIPTS_DIR/$s ]]; then
        bad "cannot read $SCRIPTS_DIR/$s"
        continue
    fi
    # The root gate is the only thing neutralized.
    sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' "$SCRIPTS_DIR/$s" > "$work/bin/$s"
    grep -q '^if false; then$' "$work/bin/$s" || bad "$s: root gate line not found, fixture is wrong"
done

# expect <label> <want> <script> <args...>
expect() {
    local label="$1" want="$2" s="$3"
    shift 3
    [[ -f $work/bin/$s ]] || { bad "$label (no fixture)"; return; }
    local out st
    out="$(cd "$work/bin" && timeout 60 bash "./$s" "$@" </dev/null 2>&1)"
    st=$?
    if [[ $st -eq $want ]]; then
        ok "$label: exit $st"
    else
        bad "$label: want exit $want, got $st: $(tail -n 2 <<<"$out" | tr '\n' ' ')"
    fi
}

echo "1. an unknown option exits non-zero"
expect "installfog.sh --definitely-bogus-option" 3 installfog.sh --definitely-bogus-option
for s in updatefog.sh restorekernel.sh revertfog.sh revertupdate.sh; do
    expect "$s --definitely-bogus-option" 1 "$s" --definitely-bogus-option
done

echo "2. --help still exits 0"
for s in "${scripts[@]}"; do
    expect "$s --help" 0 "$s" --help
done

echo "3. a validation error exits with its intended code"
expect "installfog.sh --kernel-backup-count abc" 3 installfog.sh --kernel-backup-count abc
expect "updatefog.sh --git-path relative/path" 1 updatefog.sh --git-path relative/path
expect "updatefog.sh --fos-channel bogus" 1 updatefog.sh --fos-channel bogus

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
