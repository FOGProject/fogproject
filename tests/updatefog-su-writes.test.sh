#!/bin/bash
#
# Pins that the write-side git calls of the updatefog channel switch and of
# revertupdate.sh run as the checkout's owner under `su -`, and as plain git
# under sudo (GH-2584, follow-up to GH-2563).
#
#   tests/updatefog-su-writes.test.sh
#
# git older than 2.38 refuses a clone the caller does not own, and ignores
# safe.directory given on the command line. #2581 moved the reads onto
# repoGit (lib/common/repoowner.sh). This test covers the writes: fetch,
# checkout, merge and reset in gitUpdateToBranch (lib/common/update.sh), and
# checkout --detach in bin/revertupdate.sh.
#
# Both real code paths run. id, stat and runuser are stubbed: the runuser stub
# logs its arguments and then runs the command as this user. revertupdate.sh
# refuses to run as anyone but root, so that half uses `unshare -r` and SKIPS
# when unprivileged user namespaces are unavailable.
#
# Exit 0 = pass or skip, 1 = fail.

set -u

repo=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
lib="$repo/lib/common/repoowner.sh"

PASS=0
FAIL=0
ok() { echo "  ok   $1"; PASS=$((PASS + 1)); }
bad() { echo "  FAIL $1"; FAIL=$((FAIL + 1)); }
is() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (got '$1', want '$2')"; }
# as_owner <log> <git subcommand> <label>: the log holds that subcommand run as alice.
as_owner() { grep -qE -- "^-u alice -- git -C .* $2( |\$)" "$1" && ok "$3" || bad "$3"; }
# no_runuser <log> <label>: the log holds no runuser line at all.
no_runuser() { [[ ! -s $1 ]] && ok "$2" || bad "$2 (runuser ran: $(cat "$1"))"; }

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
log="$tmp/runuser.log"

mkrepo() { # <dir>: an upstream and a clone of it, with a second upstream commit
    local up="$1/upstream" co="$1/checkout"
    git init -q -b dev-branch "$up"
    git -C "$up" config user.email t@example.invalid
    git -C "$up" config user.name t
    git -C "$up" config commit.gpgsign false
    printf 'one\n' > "$up/file.txt"
    git -C "$up" add file.txt
    git -C "$up" commit -q -m one
    git clone -q "$up" "$co"
    printf 'two\n' > "$up/file.txt"
    git -C "$up" commit -q -am two
}

# --- gitUpdateToBranch --------------------------------------------------------
# $1 is the case's directory, $2 is "su" or "sudo", $3 is "clean" or "dirty".
update_case() {
    local dir="$1" mode="$2" tree="$3" co="$1/checkout"
    mkrepo "$dir"
    [[ $tree == dirty ]] && printf 'local edit\n' > "$co/file.txt"
    # A second remote that cannot be fetched, like an admin's private fork.
    [[ $tree == extra-remote ]] && git -C "$co" remote add stale "$dir/no-such-repo"
    : > "$log"
    (
        unset SUDO_UID
        [[ $mode == sudo ]] && SUDO_UID=1000
        id() { [[ $1 == -u ]] && echo 0 || builtin command id "$@"; }
        stat() { echo alice; }
        runuser() {
            echo "$*" >> "$log"
            shift 3
            "$@"
        }
        dots() { :; }
        errorStat() { :; }
        error_log="$dir/update-error.log"
        FOG_git_path="$co"
        . "$lib"
        . "$repo/lib/common/update.sh"
        gitUpdateToBranch dev-branch >/dev/null
    )
    echo $? > "$dir/rc"
}

echo "gitUpdateToBranch under su -, clean tree: fetch, checkout, merge run as the owner"
d="$tmp/su-clean"; mkdir "$d"
update_case "$d" su clean
is "$(cat "$d/rc")" "0" "returns 0"
is "$(cat "$d/checkout/file.txt")" "two" "the checkout reached the upstream commit"
as_owner "$log" fetch "fetch runs as the owner"
as_owner "$log" checkout "checkout runs as the owner"
as_owner "$log" merge "merge runs as the owner"

echo "gitUpdateToBranch under su -, dirty tree: reset runs as the owner"
d="$tmp/su-dirty"; mkdir "$d"
update_case "$d" su dirty
is "$(cat "$d/rc")" "0" "returns 0"
is "$(cat "$d/checkout/file.txt")" "two" "the reset reached the upstream commit"
as_owner "$log" fetch "fetch runs as the owner"
as_owner "$log" checkout "checkout runs as the owner"
as_owner "$log" reset "reset runs as the owner"

echo "gitUpdateToBranch under sudo: plain git, no runuser"
d="$tmp/sudo-clean"; mkdir "$d"
update_case "$d" sudo clean
is "$(cat "$d/rc")" "0" "clean tree: returns 0"
is "$(cat "$d/checkout/file.txt")" "two" "clean tree: the checkout reached the upstream commit"
no_runuser "$log" "clean tree: fetch, checkout and merge run as plain git"
d="$tmp/sudo-dirty"; mkdir "$d"
update_case "$d" sudo dirty
is "$(cat "$d/rc")" "0" "dirty tree: returns 0"
no_runuser "$log" "dirty tree: fetch, checkout and reset run as plain git"

echo "gitUpdateToBranch fetches origin only: an unreachable second remote does not fail it"
d="$tmp/extra-remote"; mkdir "$d"
update_case "$d" sudo extra-remote
is "$(cat "$d/rc")" "0" "returns 0"
is "$(cat "$d/checkout/file.txt")" "two" "the checkout reached the upstream commit"

# --- channel switch: the new branch is not in the clone yet (GH-3449) ---------
switch_run() { # <dir>: the real function, on that case's checkout
    (
        dots() { :; }
        errorStat() { :; }
        error_log="$1/update-error.log"
        FOG_git_path="$1/checkout"
        . "$lib"
        . "$repo/lib/common/update.sh"
        gitUpdateToBranch working-1.9
    )
}
# switch_case <dir> <kind>: moves a checkout from dev-branch to working-1.9.
switch_case() {
    local dir="$1" kind="$2" up="$1/upstream" co="$1/checkout"
    mkdir "$dir"
    mkrepo "$dir"
    git -C "$up" checkout -q -b working-1.9
    printf 'beta\n' > "$up/file.txt"
    git -C "$up" commit -q -am beta
    rm -rf "$co"
    case $kind in
        narrow | gone) git clone -q --single-branch -b dev-branch "file://$up" "$co" ;;
        shallow) git clone -q --depth 1 -b dev-branch "file://$up" "$co" ;;
        *) git clone -q -b dev-branch "file://$up" "$co" ;;
    esac
    git -C "$up" tag 1.9.0
    git -C "$up" branch working-1.8
    [[ $kind == dirty ]] && printf 'local edit\n' > "$co/file.txt"
    [[ $kind == gone ]] && git -C "$up" branch -q -D dev-branch
    git -C "$co" config --get-all remote.origin.fetch > "$dir/fetch-before"
    switch_run "$dir" > "$dir/out"
    is "$?" "0" "$kind: returns 0"
    is "$(git -C "$co" rev-parse --abbrev-ref HEAD)" "working-1.9" "$kind: the checkout is on working-1.9"
    is "$(cat "$co/file.txt")" "beta" "$kind: it holds the code of that branch"
    is "$(git -C "$co" tag -l 1.9.0)" "1.9.0" "$kind: the release tag came with it"
    is "$(git -C "$co" config --get-all remote.origin.fetch)" "$(cat "$dir/fetch-before")" \
        "$kind: the fetch settings are unchanged"
    is "$(git -C "$co" rev-parse -q --verify refs/remotes/origin/working-1.8 >/dev/null && echo yes)" "yes" \
        "$kind: the other release branches are known, for the version file"
    printf 'beta two\n' > "$up/file.txt"
    git -C "$up" commit -q -am "beta two"
    # git itself refuses every fetch in a clone whose only branch is gone.
    if [[ $kind != gone ]]; then
        git -C "$co" pull -q --ff-only >/dev/null 2>&1
        is "$(cat "$co/file.txt")" "beta two" "$kind: git pull follows origin/working-1.9"
    fi
    switch_run "$dir" >/dev/null
    is "$(cat "$co/file.txt")" "beta two" "$kind: the next update follows it too"
}
echo "gitUpdateToBranch moves to a branch that the clone does not have yet"
for kind in narrow shallow gone wide dirty; do
    switch_case "$tmp/switch-$kind" "$kind"
done
is "$(grep -c 'file.txt' "$tmp/switch-dirty/out")" "1" "dirty: the discarded change is named"

# --- revertupdate.sh ----------------------------------------------------------
if ! unshare -r true >/dev/null 2>&1; then
    echo "  SKIP  unprivileged user namespaces unavailable; cannot run revertupdate.sh as root"
else
    stub="$tmp/stub"
    mkdir -p "$stub"
    cat > "$stub/stat" <<'EOF'
#!/bin/bash
echo alice
EOF
    cat > "$stub/runuser" <<'EOF'
#!/bin/bash
echo "$*" >> "$RUNUSER_LOG"
shift 3
exec "$@"
EOF
    for c in mysql mysqldump systemctl; do
        printf '#!/bin/bash\nexit 0\n' > "$stub/$c"
    done
    chmod +x "$stub"/*

    rv="$tmp/revert"
    prog="$rv/fog"
    co="$rv/checkout"
    mkdir -p "$prog" "$co/packages/web/src/Base"
    export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@x GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@x
    git -C "$co" init -q -b working-1.6
    printf '<?php\n        define('"'"'FOG_SCHEMA'"'"', 410);\n' > "$co/packages/web/src/Base/System.php"
    git -C "$co" add -A && git -C "$co" commit -q -m old
    old=$(git -C "$co" rev-parse HEAD)
    printf '<?php\n        define('"'"'FOG_SCHEMA'"'"', 415);\n' > "$co/packages/web/src/Base/System.php"
    git -C "$co" commit -q -am new
    cat > "$prog/.fogsettings" <<EOF
## Start of FOG Settings
FOG_install_type='N'
FOG_os_id='2'
FOG_os_name='Debian'
FOG_program_dir='$prog'
FOG_git_path='$co'
FOG_last_good_commit='$old'
DB_name='fog'
DB_host='localhost'
DB_user='fogmaster'
DB_password='secret'
DB_external='no'
DB_backup_path='$rv/backups/'
WEB_docroot='$rv/www/'
WEB_root='/fog/'
WEB_server_engine='apache2'
SVC_user='fogproject'
## End of FOG Settings
EOF
    # The script runs from a copy whose lock is a stub: the lock belongs to the
    # whole machine, and it has its own test, installer-lock.test.sh.
    tree="$rv/tree"
    mkdir "$tree"
    cp -r "$repo/bin" "$repo/lib" "$tree/"
    ln -s "$repo/packages" "$tree/packages"
    echo 'takeInstallLock() { :; }' > "$tree/lib/common/installlock.sh"
    # run <su|sudo>: --checkout from the newer commit back to the recorded one.
    revert_case() {
        git -C "$co" checkout -q working-1.6
        : > "$log"
        local sudo_uid=""
        [[ $1 == sudo ]] && sudo_uid=1000
        (cd "$tree/bin" && unshare -r env \
            PATH="$stub:$PATH" RUNUSER_LOG="$log" SUDO_UID="$sudo_uid" \
            fogprogramdir="$prog" systemctl=yes \
            bash ./revertupdate.sh --checkout --yes >"$rv/out" 2>&1)
        echo $? > "$rv/rc"
    }

    echo "revertupdate.sh --checkout under su -: checkout --detach runs as the owner"
    revert_case su
    is "$(cat "$rv/rc")" "0" "exits 0"
    is "$(git -C "$co" rev-parse HEAD)" "$old" "HEAD is the recorded commit"
    as_owner "$log" checkout "checkout --detach runs as the owner"

    echo "revertupdate.sh --checkout under sudo: plain git, no runuser for the write"
    revert_case sudo
    is "$(cat "$rv/rc")" "0" "exits 0"
    is "$(git -C "$co" rev-parse HEAD)" "$old" "HEAD is the recorded commit"
    no_runuser "$log" "the reads and the checkout run as plain git"
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
