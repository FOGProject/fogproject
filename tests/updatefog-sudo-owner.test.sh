#!/bin/bash
#
# After an update with sudo, the checkout belongs to its owner again (#3971).
#
#   tests/updatefog-sudo-owner.test.sh
#
# Under sudo, git runs as root in the clone of the user (repoOwner in
# lib/common/repoowner.sh says why). The new objects and files belonged to
# root, and the user's next `git pull` stopped with "insufficient permission
# for adding an object to repository database". giveBackCheckout() passes them
# to chown, after gitUpdateToBranch, in installfog.sh and in revertupdate.sh.
#
# The real functions and scripts run, on real clones. There is no root here, so
# these are scripts in PATH:
#
#   id      says that the user is root
#   stat    says who owns .git, and puts one folder on another device
#   find    replaces "-user 0" with this user, then runs the real find. So
#           every file of the fixture counts as a file of root.
#   chown   records its arguments, one path per line, quoted for the shell
#
# Exit status 0 = pass, 1 = fail.

set -u

repo=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

PASS=0
FAIL=0
ok() { echo "  ok   $1"; PASS=$((PASS + 1)); }
bad() { echo "  FAIL $1"; FAIL=$((FAIL + 1)); }
is() { [[ $1 == "$2" ]] && ok "$3" || bad "$3 (got '$1', want '$2')"; }
# given <path> <label>, kept <path> <label>: chown got that path, or did not.
given() { grep -qxF -- "$(printf 'path %q' "$1")" "$CHOWN_LOG" && ok "$2" || bad "$2"; }
kept() { ! grep -qxF -- "$(printf 'path %q' "$1")" "$CHOWN_LOG" && ok "$2" || bad "$2"; }
none() { [[ ! -s $CHOWN_LOG ]] && ok "$1" || bad "$1 (chown ran: $(head -n 3 "$CHOWN_LOG"))"; }

tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
stub="$tmp/stub"
mkdir "$stub"
export CHOWN_LOG="$tmp/chown.log" FIND_LOG="$tmp/find.log"
# What the stubs answer. A case overrides them.
export STUB_UID=0 STUB_OWNER=1000 STUB_FAIL=""
REAL_UID=$(command id -u)
REAL_ID=$(type -P id) REAL_STAT=$(type -P stat) REAL_FIND=$(type -P find)
export REAL_UID REAL_ID REAL_STAT REAL_FIND

cat > "$stub/id" <<'EOF'
#!/bin/bash
[[ $* == -u ]] && { echo "$STUB_UID"; exit 0; }
exec "$REAL_ID" "$@"
EOF
cat > "$stub/stat" <<'EOF'
#!/bin/bash
case "$*" in
    "-c %u "*/.git) echo "$STUB_OWNER" ;;
    "-c %U "*/.git) echo alice ;;
    "-c %d "*/other-device) echo 999999 ;;
    *) exec "$REAL_STAT" "$@" ;;
esac
EOF
cat > "$stub/find" <<'EOF'
#!/bin/bash
echo "$*" >> "$FIND_LOG"
[[ $STUB_FAIL == find ]] && { echo "find: stub failure" >&2; exit 1; }
args=()
while [[ $# -gt 0 ]]; do
    args+=("$1")
    [[ $1 == -user && ${2:-} == 0 ]] && { args+=("$REAL_UID"); shift; }
    shift
done
exec "$REAL_FIND" "${args[@]}"
EOF
cat > "$stub/chown" <<'EOF'
#!/bin/bash
echo "options $1 $2" >> "$CHOWN_LOG"
shift 2
printf 'path %q\n' "$@" >> "$CHOWN_LOG"
[[ $STUB_FAIL == chown ]] && { echo "chown: stub failure" >&2; exit 1; }
exit 0
EOF
cat > "$stub/runuser" <<'EOF'
#!/bin/bash
shift 3
exec "$@"
EOF
for c in mysql mysqldump systemctl; do
    printf '#!/bin/bash\nexit 0\n' > "$stub/$c"
done
chmod +x "$stub"/*
PATH="$stub:$PATH"
export GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.invalid
export GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.invalid
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=commit.gpgsign GIT_CONFIG_VALUE_0=false

# --- gitUpdateToBranch --------------------------------------------------------
# update_case <name> <sudo uid, or "" for none> [branch]: a clone that is one
# commit behind, with an entry for each exclusion, and the real update on it.
# The "[1]" in the path would break a find that matches on absolute paths.
update_case() {
    local dir="$tmp/$1" up co
    up="$dir/upstream"
    co="$dir/check out[1]"
    mkdir "$dir"
    git init -q -b dev-branch "$up"
    printf 'one\n' > "$up/file.txt"
    git -C "$up" add file.txt
    git -C "$up" commit -q -m one
    git clone -q "$up" "$co"
    mkdir "$up/new folder"
    printf 'two\n' | tee "$up/file.txt" > "$up/new folder/a file.txt"
    git -C "$up" add -A
    git -C "$up" commit -q -m two
    new_object=$(git -C "$up" rev-parse HEAD)
    new_object="./.git/objects/${new_object:0:2}/${new_object:2}"

    mkdir -p "$co/tmp" "$co/bin/error_logs" "$co/lib/tmp" "$co/other-device" "$dir/outside"
    echo secret > "$co/tmp/password"
    echo log > "$co/bin/error_logs/old.log"
    echo x > "$co/lib/tmp/a"
    echo x > "$co/hard-a"
    ln "$co/hard-a" "$co/hard-b"
    echo x > "$dir/outside/target"
    ln -s "$dir/outside/target" "$co/link"
    ln -s "$dir/outside" "$co/link-to-folder"
    echo x > "$co/"$'line\nbreak'

    : > "$CHOWN_LOG"
    : > "$FIND_LOG"
    (
        set +u
        unset SUDO_UID
        [[ -n $2 ]] && export SUDO_UID="$2"
        dots() { :; }
        errorStat() { :; }
        error_log="$dir/update.log"
        FOG_git_path="$co"
        . "$repo/lib/common/repoowner.sh"
        . "$repo/lib/common/update.sh"
        gitUpdateToBranch "${3:-dev-branch}"
    ) > "$dir/out" 2>&1
    rc=$?
    updated=$(cat "$co/file.txt")
}

echo "gitUpdateToBranch under sudo gives the checkout back to its owner"
update_case sudo 1000
is "$rc" "0" "returns 0"
is "$updated" "two" "the checkout reached the upstream commit"
is "$(grep '^options' "$CHOWN_LOG" | sort -u)" "options -h 1000" "chown -h to the owner of the checkout"
given "./file.txt" "a file that the update changed"
given "./new folder" "a folder that the update made, with a space in its name"
given "./new folder/a file.txt" "a file in it"
given "./.git" "the .git folder"
given "$new_object" "a new object of git"
given "./.git/refs/remotes/origin/dev-branch" "a ref"
given $'./line\nbreak' "a path with a line break, as one argument"
given "./lib/tmp" "a folder named tmp that is not the one of the installer"
given "./lib/tmp/a" "a file in it"
given "./link" "a symbolic link itself (chown -h)"
kept "./tmp" "not tmp"
kept "./tmp/password" "not a file in tmp"
kept "./bin/error_logs" "not bin/error_logs"
kept "./bin/error_logs/old.log" "not a file in bin/error_logs"
kept "./hard-a" "not a file with two hard links"
kept "./hard-b" "not its other name"
kept "./other-device" "not the mount point of another file system"
grep -q 'outside' "$CHOWN_LOG" && bad "nothing outside the checkout" || ok "nothing outside the checkout"
grep -q 'link-to-folder/' "$CHOWN_LOG" && bad "nothing through a symbolic link" || ok "nothing through a symbolic link"
grep -q -- '-xdev .*-user 0' "$FIND_LOG" && ok "find stays on one file system and asks for the files of root" \
    || bad "find stays on one file system and asks for the files of root (find ran with: $(cat "$FIND_LOG"))"

echo "an update that stops early gives it back too, and keeps its status"
update_case early 1000 no-such-branch
is "$rc" "1" "returns 1"
given "./file.txt" "the files are given back"

echo "nothing is changed when a condition does not hold"
update_case other-user 1001
is "$rc" "0" "another sudo user: the update works"
none "another sudo user: no chown"
update_case no-sudo ""
is "$rc" "0" "no SUDO_UID: the update works"
none "no SUDO_UID: no chown"
STUB_OWNER=0 update_case root-owner 1000
none "root owns the checkout: no chown"
STUB_OWNER=0 update_case root-sudo 0
none "root ran sudo in a checkout of root: no chown"
STUB_UID=1000 update_case not-root 1000
none "not root: no chown"

echo "a failure goes to the error log and does not stop the update"
STUB_FAIL=chown update_case chown-fails 1000
is "$rc" "0" "chown fails: returns 0"
is "$updated" "two" "chown fails: the checkout reached the upstream commit"
grep -q 'chown: stub failure' "$tmp/chown-fails/update.log" && ok "chown fails: the error log has the line" \
    || bad "chown fails: the error log has the line"
STUB_FAIL=find update_case find-fails 1000
is "$rc" "0" "find fails: returns 0"
is "$updated" "two" "find fails: the checkout reached the upstream commit"
grep -q 'find: stub failure' "$tmp/find-fails/update.log" && ok "find fails: the error log has the line" \
    || bad "find fails: the error log has the line"
none "find fails: no chown"

# --- the scripts --------------------------------------------------------------
# A scratch copy of both scripts and of lib/, in a git checkout of its own, with
# the root gate turned off (as tests/usage-exit-status.test.sh does).
fx="$tmp/scripts"
mkdir -p "$fx/bin" "$fx/tmp" "$fx/packages/web/src/Base" "$fx/packages/web/commons"
cp -r "$repo/lib" "$repo/.githooks" "$fx/"
# The lock of the whole machine has its own test, installer-lock.test.sh.
printf 'takeInstallLock() { :; }\notherInstallRuns() { return 1; }\n' > "$fx/lib/common/installlock.sh"
for s in installfog.sh revertupdate.sh; do
    sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' "$repo/bin/$s" > "$fx/bin/$s"
    grep -q '^if false; then$' "$fx/bin/$s" || bad "$s: root gate line not found, fixture is wrong"
done
echo secret > "$fx/tmp/password"
printf "<?php\n        define('FOG_VERSION', '1.8.1');\n        define('FOG_SCHEMA', 410);\n" > "$fx/packages/web/src/Base/System.php"
git init -q -b master "$fx"
git -C "$fx" add lib packages
git -C "$fx" commit -q -m old
old=$(git -C "$fx" rev-parse HEAD)
echo two > "$fx/file.txt"
git -C "$fx" add file.txt
git -C "$fx" commit -q -m new

echo "installfog.sh gives back what its version file step wrote"
: > "$CHOWN_LOG"
# A bad option stops it right after the first steps.
(cd "$fx/bin" && SUDO_UID=1000 timeout 60 bash ./installfog.sh --no-such-option </dev/null >"$fx/install.out" 2>&1)
is "$?" "3" "it stopped at the option, as the fixture wants"
given "./packages/web/commons/commit.php" "the generated file is given back"
kept "./tmp/password" "not a file in tmp"

prog="$tmp/fog"
mkdir "$prog"
cat > "$prog/.fogsettings" <<EOF
FOG_install_type='N'
FOG_os_id='2'
FOG_os_name='Debian'
FOG_program_dir='$prog'
FOG_git_path='$fx'
FOG_last_good_commit='$old'
DB_name='fog'
DB_host='localhost'
DB_user='fogmaster'
DB_password='secret'
DB_external='no'
DB_backup_path='$tmp/backups/'
WEB_docroot='$tmp/www/'
WEB_root='/fog/'
WEB_server_engine='apache2'
SVC_user='fogproject'
EOF
revert() {
    : > "$CHOWN_LOG"
    (cd "$fx/bin" && SUDO_UID=1000 fogprogramdir="$prog" systemctl=yes \
        timeout 60 bash ./revertupdate.sh "$@" </dev/null >"$tmp/revert.out" 2>&1)
    rc=$?
}
echo "revertupdate.sh gives back what its checkout wrote"
revert
is "$rc" "0" "a report only: exits 0"
none "a report only: no chown"
revert --checkout --yes --restore-db /no/such/dump
is "$rc" "1" "a checkout, then a restore that is refused: exits 1"
is "$(git -C "$fx" rev-parse HEAD)" "$old" "the checkout is at the recorded commit"
given "./.git/HEAD" "...and the files are given back all the same"
git -C "$fx" checkout -q master
revert --checkout --yes
is "$rc" "0" "a checkout: exits 0"
given "./.git/HEAD" "the files are given back"
kept "./tmp/password" "not a file in tmp"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
