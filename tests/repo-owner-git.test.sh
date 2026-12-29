#!/bin/bash
#
# Pins that the installer's git reads on the FOG checkout run as the checkout's
# owner when the installer runs as root, and as plain git otherwise (GH-2563).
#
#   tests/repo-owner-git.test.sh
#
# Under `su -` or a root login git refuses a clone root does not own ("dubious
# ownership"), so the generator wrote no version.php, the unreleasedCheckout
# test read no branch, and markInstallCommit recorded no FOG_last_good_commit.
# safe.directory from -c or GIT_CONFIG_* does not help before git 2.38, so the
# reads run as the owner through runuser (lib/common/repoowner.sh).
#
# id -u, stat and runuser are stubbed, so this runs without root. The runuser
# stub records its arguments and then runs the command as this user.
#
# Exit 0 = pass, 1 = fail.

set -u

repo=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
lib="$repo/lib/common/repoowner.sh"
funcs="$repo/lib/common/functions.sh"

PASS=0
FAIL=0
ok() { echo "  ok   $1"; PASS=$((PASS + 1)); }
bad() { echo "  FAIL $1"; FAIL=$((FAIL + 1)); }
is() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (got '$1', want '$2')"; }

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
fx="$tmp/checkout"
git init -q -b dev-branch "$fx"
git -C "$fx" config user.email t@example.invalid
git -C "$fx" config user.name t
git -C "$fx" config commit.gpgsign false
git -C "$fx" commit -q --allow-empty -m one
want_head=$(git -C "$fx" rev-parse HEAD)

log="$tmp/runuser.log"

# Runs "$@" in a subshell with the stubs: EUID is $1, the checkout's owner is
# $2, and runuser exists unless $3 is "no-runuser".
stubbed() {
    # Names the code under test does not use: bash scoping is dynamic, so a
    # stub reading $owner would see repoOwner's own local.
    local stub_uid="$1" stub_owner="$2" have="$3"
    shift 3
    (
        # The caller's own sudo must not leak in; with_sudo sets it per case.
        unset SUDO_UID
        id() { [[ $1 == -u ]] && echo "$stub_uid" || builtin command id "$@"; }
        stat() { echo "$stub_owner"; }
        runuser() {
            echo "$*" >> "$log"
            [[ $1 == -u && $3 == -- ]] || return 99
            shift 3
            "$@"
        }
        if [[ $have == no-runuser ]]; then
            unset -f runuser
            command() {
                [[ $1 == -v && $2 == runuser ]] && return 1
                builtin command "$@"
            }
        fi
        . "$lib"
        "$@"
    )
}

echo "repoGit"
: > "$log"
is "$(stubbed 0 alice yes repoGit "$fx" rev-parse HEAD)" "$want_head" "root, checkout owned by alice: git still answers"
is "$(cat "$log")" "-u alice -- git -C $fx rev-parse HEAD" "root, checkout owned by alice: git runs as alice through runuser"
: > "$log"
stubbed 1000 alice yes repoGit "$fx" rev-parse HEAD >/dev/null
is "$(cat "$log")" "" "not root: plain git, no runuser"
: > "$log"
stubbed 0 root yes repoGit "$fx" rev-parse HEAD >/dev/null
is "$(cat "$log")" "" "root, checkout owned by root: plain git, no runuser"
# Under sudo git already accepts the clone through SUDO_UID, and the owner's
# credentials must not replace root's for fog-version.sh's fetch.
with_sudo() { SUDO_UID=1000 "$@"; }
: > "$log"
is "$(stubbed 0 alice yes with_sudo repoGit "$fx" rev-parse HEAD)" "$want_head" "root under sudo: git still answers"
is "$(cat "$log")" "" "root under sudo, checkout owned by alice: plain git, no runuser"
: > "$log"
is "$(stubbed 0 alice no-runuser repoGit "$fx" rev-parse HEAD)" "$want_head" "root, no runuser (Alpine): plain git still answers"
is "$(cat "$log")" "" "root, no runuser (Alpine): plain git, no runuser"

echo "asRepoOwner runs the version generator as the owner"
: > "$log"
stubbed 0 alice yes asRepoOwner "$fx" true
is "$(cat "$log")" "-u alice -- true" "root, checkout owned by alice: the command runs through runuser"

echo "markInstallCommit reads HEAD as the owner"
: > "$log"
mark() {
    # functions.sh is not written for set -u.
    set +u
    error_log="$tmp/error.log"
    . "$funcs" >/dev/null 2>&1
    FOG_git_path="$fx"
    markInstallCommit
    echo "$FOG_last_good_commit"
}
got=$(stubbed 0 alice yes mark)
is "$got" "$want_head" "markInstallCommit records HEAD"
is "$(cat "$log")" "-u alice -- git -C $fx rev-parse HEAD" "markInstallCommit reads HEAD through runuser"

echo "gitUpdateToBranch fails closed when the owner's status read fails"
# The status read decides whether the tree is clean. If it fails and that
# counted as clean, the root reset --hard would discard local changes without
# naming them. runuser is stubbed to refuse only the status read, as it would
# for a locked owner account; every other call runs.
up="$tmp/upstream"
git init -q -b dev-branch "$up"
git -C "$up" config user.email t@example.invalid
git -C "$up" config user.name t
git -C "$up" config commit.gpgsign false
printf 'one\n' > "$up/file.txt"
git -C "$up" add file.txt
git -C "$up" commit -q -m one
co="$tmp/update-checkout"
git clone -q "$up" "$co"
printf 'two\n' > "$up/file.txt"
git -C "$up" commit -q -am two
printf 'local edit\n' > "$co/file.txt"
before=$(git -C "$co" rev-parse HEAD)
update_as_root() {
    (
        unset SUDO_UID
        id() { [[ $1 == -u ]] && echo 0 || builtin command id "$@"; }
        stat() { echo alice; }
        runuser() {
            echo "$*" >> "$log"
            shift 3
            [[ " $* " == *" status "* ]] && return 1
            "$@"
        }
        dots() { :; }
        errorStat() { :; }
        error_log="$tmp/update-error.log"
        FOG_git_path="$co"
        . "$lib"
        . "$repo/lib/common/update.sh"
        gitUpdateToBranch dev-branch >/dev/null
    )
}
: > "$log"
update_as_root
is "$?" "1" "gitUpdateToBranch returns 1 when the status read fails"
is "$(cat "$co/file.txt")" "local edit" "the local change is not discarded"
is "$(git -C "$co" rev-parse HEAD)" "$before" "no reset or checkout moved HEAD"
grep -q "status --porcelain" "$log" && ok "the status read went through runuser" \
    || bad "the status read went through runuser"

echo "the installer's git calls on the checkout go through repoGit"
# update.sh and revertupdate.sh are checked below. Their writes go through
# repoGit too (GH-2584; tests/updatefog-su-writes.test.sh runs them).
for f in bin/installfog.sh bin/updatefog.sh lib/common/functions.sh lib/common/config.sh; do
    # echo lines are advice printed for the admin, not calls.
    n=$(grep -E 'git -C "?\$\{?(FOG_git_path|fogRepoDir)|git (-c [^ ]+ )?-C \.\. ' "$repo/$f" | grep -cv '^[[:space:]]*echo ')
    is "$n" "0" "$f: no plain git -C on the checkout"
done
# update.sh and revertupdate.sh: the reads go through repoGit.
n=$(grep -cE 'git -C "\$\{FOG_git_path\}" (rev-parse|status|diff)' "$repo/lib/common/update.sh")
is "$n" "0" "lib/common/update.sh: no plain git read on the checkout"
is "$(grep -cE 'repoGit "\$\{FOG_git_path\}" (rev-parse|status|diff)' "$repo/lib/common/update.sh")" "3" "lib/common/update.sh: rev-parse, status and diff go through repoGit"
n=$(grep -cE 'git -C "\$gitpath" (rev-parse|show)' "$repo/bin/revertupdate.sh")
is "$n" "0" "bin/revertupdate.sh: no plain git read on the checkout"
is "$(grep -cE 'repoGit "\$gitpath" (rev-parse|show)' "$repo/bin/revertupdate.sh")" "4" "bin/revertupdate.sh: rev-parse and the three shows (System.php, schema-named.php, each schema-named/ step) go through repoGit"
# Both get repoGit from functions.sh, so it must be loaded before their reads.
for f in bin/updatefog.sh bin/revertupdate.sh; do
    fl=$(grep -m1 -n '^\. \.\./lib/common/functions\.sh' "$repo/$f" | cut -d: -f1)
    case $f in
        bin/updatefog.sh) rl=$(grep -n '^\. \.\./lib/common/update\.sh' "$repo/$f" | cut -d: -f1) ;;
        *) rl=$(grep -m1 -n 'repoGit' "$repo/$f" | cut -d: -f1) ;;
    esac
    [[ -n $fl && -n $rl && $fl -lt $rl ]] \
        && ok "$f loads functions.sh before its first repoGit read" \
        || bad "$f loads functions.sh before its first repoGit read"
done
# One loader: functions.sh. installfog.sh sources functions.sh ahead of the
# generator instead of loading repoowner.sh itself.
is "$(grep -lE '^[^#]*repoowner\.sh' "$repo"/bin/*.sh "$repo"/lib/common/*.sh | sed "s#^$repo/##" | tr '\n' ' ')" "lib/common/functions.sh " "only functions.sh loads repoowner.sh"
fl=$(grep -m1 -n '^\. \.\./lib/common/functions\.sh' "$repo/bin/installfog.sh" | cut -d: -f1)
gl=$(grep -m1 -n 'asRepoOwner "\$fogRepoDir"' "$repo/bin/installfog.sh" | cut -d: -f1)
[[ -n $fl && -n $gl && $fl -lt $gl ]] \
    && ok "installfog.sh loads functions.sh before the generator" \
    || bad "installfog.sh loads functions.sh before the generator"
grep -qE 'asRepoOwner "\$fogRepoDir" sh \.\./\.githooks/lib/write-version-file\.sh' "$repo/bin/installfog.sh" \
    && ok "installfog.sh runs the version generator through asRepoOwner" \
    || bad "installfog.sh runs the version generator through asRepoOwner"
grep -q 'safe\.directory' "$repo/bin/installfog.sh" \
    && bad "installfog.sh still relaxes safe.directory" || ok "installfog.sh relaxes no safe.directory"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
