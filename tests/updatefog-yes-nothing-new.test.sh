#!/bin/bash
#
# updatefog.sh -y installs nothing when nothing is new, and --force installs
# anyway (#4482).
#
# The whole script runs, against a local origin, a stub installer, a stub FOS API
# and a stub attr. The root gate, the paths of the machine and the lock are the
# only things replaced. No root, no systemd, no network, no database.
#
# Usage: bash tests/updatefog-yes-nothing-new.test.sh
#        UPDATER=<another updatefog.sh> bash tests/updatefog-yes-nothing-new.test.sh
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
UPDATER="${UPDATER:-$REPO/bin/updatefog.sh}"

PASS=0
FAIL=0
ok()  { PASS=$((PASS + 1)); printf '  ok    %s\n' "$1"; }
bad() { FAIL=$((FAIL + 1)); printf '  FAIL  %s\n' "$1"; }
is()  { [[ "$1" == "$2" ]] && ok "$3" || bad "$3 (expected '$2', got '$1')"; }

WORK=$(mktemp -d) || exit 1
trap 'rm -rf "$WORK"' EXIT
# mayInstallNothing compares resolved paths.
WORK=$(readlink -f "$WORK")
origin="$WORK/origin" co="$WORK/box" fogdir="$WORK/fogdir" web="$WORK/web"
mkdir -p "$fogdir" "$WORK/tmp" "$WORK/stubs" "$WORK/var" "$web/commons" "$web/service/ipxe" \
    "$origin/bin" "$origin/lib/common" "$origin/packages/web/src/Base" "$origin/.githooks/lib"

echo "== the server =="

cat > "$WORK/stubs/curl" <<SH
#!/bin/sh
for url; do :; done
case \$url in
    *getversion.php) : > "$WORK/asked-main"; printf 1.0.0; exit 0 ;;
esac
[ "\$FAKE_FOS" = fail ] && exit 22
printf '{"tag_name":"%s"}\n' "\$FAKE_FOS"
SH
printf '#!/bin/sh\n[ "$1 $2 $3" = "-q -g tag_name" ] && cat "$4.tag"\n' > "$WORK/stubs/attr"
printf '#!/bin/sh\necho 0\n' > "$WORK/stubs/fakesql"
chmod +x "$WORK/stubs/"*

git init -q -b dev-branch "$origin"
git -C "$origin" config user.email t@example.invalid
git -C "$origin" config user.name t
git -C "$origin" config commit.gpgsign false
cp "$REPO"/lib/common/{functions,update,repoowner}.sh "$origin/lib/common/"
sed -i "s#^installRecordFile=.*#installRecordFile=$WORK/install-commit#" "$origin/lib/common/functions.sh"
echo 'takeInstallLock() { :; }' > "$origin/lib/common/installlock.sh"
# The real config.sh links systemd units on the host. These are its real lines
# for the path and the channel, which replace what .fogsettings holds.
sed -n '/^\[\[ -n \$workingdir \]\] && FOG_git_path=/,/^fi$/p' "$REPO/lib/common/config.sh" > "$origin/lib/common/config.sh"
grep -q branchToChannel "$origin/lib/common/config.sh" && ok "the fixture has the channel lines of config.sh" || bad "could not extract the channel lines of config.sh"
printf 'error_logs/\npackages/web/commons/version.php\n' > "$origin/.gitignore"
cat > "$origin/.githooks/lib/write-version-file.sh" <<'SH'
#!/bin/sh
mkdir -p packages/web/commons && cp packages/web/src/Base/System.php packages/web/commons/version.php
SH
chmod +x "$origin/.githooks/lib/write-version-file.sh"
sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' \
    -e "s#^updateConfFile=.*#updateConfFile=$WORK/update.conf#" \
    -e "s#^updateStatusFile=.*#updateStatusFile=$WORK/var/update-status.json#" \
    -e "s#^updateLogFile=.*#updateLogFile=$WORK/var/update-log.txt#" \
    -e "s#^updateOwner=0#updateOwner=$(id -u)#" \
    -e "s#uid=\"\${2:-0}\"#uid=\"\${2:-$(id -u)}\"#" "$UPDATER" > "$origin/bin/updatefog.sh"
printf 'channel=patches\nfos_channel=release\nenabled=1\n' > "$WORK/update.conf"
chmod 644 "$WORK/update.conf"
# It leaves its arguments and its folder, stamps the web tree and the FOS files,
# and keeps the record with the real functions. updatefog.sh looks for the texts
# "fos-channel:" and "auto-update" before it forwards those options.
cat > "$origin/bin/installfog.sh" <<SH
# longopts: fos-channel: auto-update::
echo "\$*" > "$WORK/args"; (cd .. && pwd) > "$WORK/ran-in"
. ../lib/common/functions.sh >/dev/null 2>&1
error_log=/dev/null exitFail=
FOG_git_path=\$(cd .. && pwd)
startInstallRecord
printf "<?php\ndefine('FOG_COMMIT', '%s');\n" "\$(git rev-parse HEAD)" > "$web/commons/commit.php"
for f in bzImage init.xz; do printf '"%s"\n' "\$FAKE_FOS" > "$web/service/ipxe/\$f.tag"; done
rc=\$(cat "$WORK/installer-exit")
[ "\$rc" = 0 ] && finishInstallRecord
exit "\$rc"
SH
echo 0 > "$WORK/installer-exit"

# A new commit with the version $1, on the branches of both channels.
release() {
    echo "define('FOG_VERSION', '$1');" > "$origin/packages/web/src/Base/System.php"
    git -C "$origin" add -A
    git -C "$origin" commit -q -m "$1"
    git -C "$origin" branch -f working-1.9
}
# .fogsettings: $1 the channel, $2 the FOS channel, $3 the path, $4 more lines.
settings() {
    printf '%s\n' "FOG_os_name='Test'" "sqlclient='$WORK/stubs/fakesql'" "webdirdest='$web/'" \
        "inetConnectTimeout=1" "inetMaxTime=1" "FOG_update_channel='$1'" "BOOT_fos_channel='$2'" \
        "FOG_git_path='$3'" "$4" > "$fogdir/.fogsettings"
}
# The server as a finished install of the newest commit leaves it. $1: the FOS tag.
current() {
    local head f
    head=$(git -C "$origin" rev-parse HEAD)
    echo "$head" > "$WORK/install-commit"
    printf "<?php\ndefine('FOG_COMMIT', '%s');\n" "$head" > "$web/commons/commit.php"
    for f in bzImage init.xz; do printf '"%s"\n' "${1:-20261201}" > "$web/service/ipxe/$f.tag"; done
}
from="$co" fos=20261201
# Runs "$@" in bin/ of the checkout $from. Sets out, rc, and ran: "no", or
# "yes" and the arguments of the installer.
inBin() {
    rm -f "$WORK/args" "$WORK/ran-in" "$WORK/asked-main"
    out=$(cd "$from/bin" && unset FOG_UPDATE_RELAUNCHED FOG_UPDATE_ORIGIN FOG_UPDATE_COPY \
        && PATH="$WORK/stubs:$PATH" FAKE_FOS="$fos" fogprogramdir="$fogdir" TMPDIR="$WORK/tmp" "$@" 2>&1)
    rc=$?
    ran=no
    [[ -e $WORK/args ]] && ran="yes $(cat "$WORK/args")"
}
# With no terminal, as cron.
run() { inBin setsid -w bash updatefog.sh "$@" < /dev/null; }
# With a terminal, where somebody answers "y".
runAsked() { inBin script -qec "bash updatefog.sh $*" /dev/null < <(echo y); }

said=" * This server is already up to date; nothing was installed."
hint=" * To install it again, for example after a change in .fogsettings, add --force."
# $1: what is tested.
stops() {
    is "$rc $ran" "0 no" "$1: nothing is installed"
    [[ $out == *"$said"$'\n'"$hint"* ]] || bad "$1: the two lines are missing: $out"
}
# $1: the arguments of the installer, $2: what is tested.
installs() {
    is "$rc $ran" "0 yes $1" "$2: it installs"
    [[ $out != *"up to date"* ]] || bad "$2: it says that the server is up to date"
}

release 1.9.0-beta.1
git clone -q "$origin" "$co"
git clone -q "$origin" "$WORK/other"
settings patches "" "$co"
current

echo "== -y and --force =="

run -y
stops "-y with nothing new"
is "$(grep -cxF -- "$said" <<<"$out") $(grep -cxF -- "$hint" <<<"$out")" "1 1" "and each line is printed once"
is "$(ls -A "$WORK/tmp")" "" "and no temporary file is left"
run --yes
stops "--yes with nothing new"
run -y --force
installs "-Y" "-y --force with nothing new"
run -y --branch dev-branch
stops "-y --branch with nothing new"

echo "== something is new, or the check fails =="

fos=20261227 run -y
installs "-Y" "-y with a new FOS tag"
current
fos=fail run -y
installs "-Y" "-y with a FOS API that fails"
current
rm -f "$web/commons/commit.php"
run -y
installs "-Y" "-y with a missing file"
release 1.9.0-beta.2
run -y
installs "-Y" "-y with a new commit"
run -y
stops "-y after that installation"
echo 4 > "$WORK/installer-exit"
run -y --force
is "$rc $ran" "4 yes -Y" "an installation of the same commit fails"
echo 0 > "$WORK/installer-exit"
run -y
installs "-Y" "-y after the failed installation"
run -y
stops "-y after the repeated installation"

echo "== an option that changes the record =="

run -y --auto-update
installs "-Y --auto-update" "--auto-update"
# The copy that updatefog.sh runs of itself gets the value too.
run -y --auto-update=beta
installs "-Y --auto-update=beta" "--auto-update=beta"
run -y --no-auto-update
installs "-Y --no-auto-update" "--no-auto-update"

run -y --channel patches
stops "the recorded channel"
run -y --channel staging
stops "the old name of the recorded channel"
settings staging "" "$co"
run -y --channel patches
stops "the new name of a channel recorded under its old name"
settings dev "" "$co"
run -y --channel beta
stops "also for dev and beta"
settings patches "" "$co"
run -y --channel beta
installs "-Y --channel beta" "another channel"
# The checkout is on working-1.9 now, so config.sh fills in "beta".
is "$(git -C "$co" branch --show-current)" "working-1.9" "the checkout is on the branch of the beta channel"
settings "" "" "$co"
run -y --channel beta
installs "-Y --channel beta" "a channel with none recorded"
run -y
stops "no option, with no channel recorded"

settings patches latest "$co"
run --fos-channel latest -y
stops "the recorded FOS channel"
run -y --fos-channel release
installs "-Y --fos-channel release" "--fos-channel release with latest recorded"
settings patches "" "$co"
run -y --fos-channel release
stops "--fos-channel release with none recorded"
run -y --fos-channel latest
installs "-Y --fos-channel latest" "--fos-channel latest with none recorded"

echo "== the path of the checkout =="

run -y --git-path "$co/"
stops "--git-path with the recorded path"
run -y --git-path "$WORK/other"
installs "-Y" "--git-path with another checkout"
is "$(cat "$WORK/ran-in")" "$WORK/other" "and it is the installer of that checkout"
ln -s "$co" "$WORK/link"
settings patches "" "$WORK/link"
run -y
stops "a link to the recorded path"
settings patches "" ""
run -y
installs "-Y" "no recorded path"
settings patches "" "$co"
mv "$co" "$WORK/moved"
from="$WORK/moved" run -y
installs "-Y" "a moved checkout, with no option"
is "$(cat "$WORK/ran-in")" "$WORK/moved" "and it is the installer of the moved checkout"
mv "$WORK/moved" "$co"
# The names from before GH-1120.
settings "" "" "" "fog_update_channel='staging' fog_git_path='$co'"
run -y --channel patches
stops "a channel and a path under their old keys"

echo "== the question =="

settings patches "" "$co"
run --force
is "$rc $ran" "7 no" "--force does not imply --yes: with no terminal it stops"
if command -v script >/dev/null 2>&1; then
    runAsked
    [[ $out == *"Continue with this update? (Y/N)"* ]] && ok "a run without -y asks" || bad "a run without -y does not ask: $out"
    installs "" "a run without -y, with nothing new"
    runAsked --force
    [[ $out == *"Continue with this update? (Y/N)"* ]] && ok "--force without -y asks" || bad "--force without -y does not ask: $out"
    installs "" "--force without -y"
else
    echo "  SKIP  script is not installed; cannot answer the question on a terminal"
fi

echo "== --unattended =="

# Nothing recorded: --unattended does not look at it.
settings "" "" ""
run --unattended
is "$rc $ran" "0 no" "--unattended with nothing new installs nothing"
[[ $out == *"$said"* && $out != *--force* ]] && ok "and prints the first line only" || bad "wrong output: $out"
run --unattended --force
is "$rc $ran" "1 no" "--unattended --force is refused"
[[ $out == *"--unattended takes no other option"* ]] && ok "and the message says why" || bad "wrong message: $out"

echo "== a storage node =="

# A release takes the FOS release of its own tag, so a version.php of the version
# before asks for another one.
settings patches "" "$co" "FOG_install_type='S'"
release 1.9.1
current 1.9.1
mkdir -p "$co/packages/web/commons"
version="$co/packages/web/commons/version.php"
echo "define('FOG_VERSION', '1.9.0-beta.2');" > "$version"
run -y
stops "a node with an old version.php"
is "$(cat "$version")" "define('FOG_VERSION', '1.9.1');" "and version.php is written again"
[[ ! -e $WORK/asked-main ]] && ok "and the main server is not asked" || bad "the main server was asked"
release 1.9.2
run -y
installs "-Y" "a node with a new commit"
[[ ! -e $WORK/asked-main ]] && ok "and the main server is not asked" || bad "the main server was asked"

echo "== --help =="

run --help
is "$rc" "0" "--help exits 0"
[[ $(grep -c -- --force <<<"$out") -ge 2 ]] && ok "it names --force in the synopsis and in the list" || bad "--force is missing: $out"
[[ $out == *"Installs nothing when nothing is new"* ]] && ok "and -y says that it installs nothing when nothing is new" || bad "the text of -y is wrong: $out"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
