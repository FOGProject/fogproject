#!/bin/bash
#
# The installer names the way back, and does not take it.
#
#   tests/revert-offer.test.sh
#
# bin/updatefog.sh used to git-reset the checkout and re-run installfog.sh
# automatically when an update failed. That is gone: reverting means running
# the installer a second time on a box that has just failed running it once,
# which is the least predictable moment to do the most invasive thing, and it
# only ever protected people who updated THROUGH updatefog.sh -- not the
# `git pull && ./installfog.sh` majority.
#
# offerRevert() replaces it. It prints the commit worth going back to and stops
# there, from any installfog.sh run however it was started. The value of the
# thing is entirely in WHEN IT STAYS QUIET: an offer that fires on a fresh
# install, or on a re-run at the same commit, is pointing at git for a failure
# that has nothing to do with the code having changed, and would send an admin
# to reset a working tree over a bad password prompt.
#
# So most of what is asserted here is silence.
#
# No root, no network, no FOG install -- but it does create throwaway git
# repositories under a temp dir, so it needs git.
#
# Usage: bash tests/revert-offer.test.sh
# Exit status 0 = pass, 1 = fail.

root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
functions="$root/lib/common/functions.sh"

pass=0
fail=0

check() {
    if [[ $2 -eq 0 ]]; then
        pass=$((pass + 1))
    else
        fail=$((fail + 1))
        printf '  FAIL  %s\n' "$1"
    fi
}

if [[ ! -r $functions ]]; then
    echo "FAIL: cannot read $functions" >&2
    exit 1
fi
if ! command -v git >/dev/null 2>&1; then
    echo "SKIP: git is not installed" >&2
    exit 0
fi

# ---------------------------------------------------------------------------
# The two functions, lifted out of functions.sh.
# ---------------------------------------------------------------------------
lift() {
    awk -v fn="$1" '
        $0 ~ "^" fn "\\(\\) \\{" { grab = 1 }
        grab { print }
        grab && /^\}/ { exit }
    ' "$functions"
}

snippet="$(lift markInstallCommit)
$(lift offerRevert)
$(lift schemaStateInDB)"

if ! grep -q 'offerRevert()' <<< "$snippet" || ! grep -q 'markInstallCommit()' <<< "$snippet" \
    || ! grep -q 'schemaStateInDB()' <<< "$snippet"; then
    echo "FAIL: could not find markInstallCommit/offerRevert/schemaStateInDB in" >&2
    echo "  lib/common/functions.sh. If they moved or were renamed, point this" >&2
    echo "  test at them -- do not delete the assertions." >&2
    exit 1
fi
# offerRevert asks the database what schema it is on: the version and the
# named step ledger (#2894). Both reads are stubbed: these tests have no
# mysql, and what is under test is the DECISION, not the query.
schemaVersionInDB() { echo "$FAKE_SCHEMA_NOW"; }
schemaNamedAppliedInDB() { [[ -n $FAKE_NAMED_NOW ]] && printf '%s\n' $FAKE_NAMED_NOW; return 0; }

# Both read HEAD through repoGit, which functions.sh takes from here (GH-2563).
. "$root/lib/common/repoowner.sh"
eval "$snippet"

work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT

# offerRevert reads the RECORDED commit out of .fogsettings rather than the
# in-memory variable, so the fixture has to be a file. That indirection is the
# point: markInstallCommit necessarily sets the variable before
# writeUpdateFile persists it -- writeUpdateFile emits the file FROM the
# variable -- so a failure between the two leaves memory holding HEAD while
# disk still names the last commit that actually got written down.
fogprogramdir="$work/opt"
mkdir -p "$fogprogramdir"

# An empty argument removes the record entirely, standing in for a fresh
# install that has never written one.
record() {
    if [[ -z $1 ]]; then
        rm -f "$fogprogramdir/.fogsettings"
        return 0
    fi
    printf "FOG_last_good_commit='%s'\n" "$1" > "$fogprogramdir/.fogsettings"
}

# A throwaway checkout with two commits, so there is a real "previous" one.
FOG_git_path="$work/repo"
mkdir -p "$FOG_git_path"
git -C "$FOG_git_path" init -q
git -C "$FOG_git_path" config user.email t@example.invalid
git -C "$FOG_git_path" config user.name t
echo one > "$FOG_git_path/f"
git -C "$FOG_git_path" add f && git -C "$FOG_git_path" commit -qm one
first=$(git -C "$FOG_git_path" rev-parse HEAD)
echo two > "$FOG_git_path/f"
git -C "$FOG_git_path" commit -qam two
second=$(git -C "$FOG_git_path" rev-parse HEAD)

# ---------------------------------------------------------------------------
# markInstallCommit records HEAD, and never fails a run that has no commit.
# ---------------------------------------------------------------------------
unset FOG_last_good_commit
record ""
markInstallCommit
check "markInstallCommit records the current HEAD" \
    "$([[ $FOG_last_good_commit == "$second" ]]; echo $?)"

# THE CASE THE DISK READ EXISTS FOR.
#
# markInstallCommit has just set the in-memory value to HEAD, and the run then
# fails before writeUpdateFile gets the file written -- so .fogsettings still
# names the previous good commit. Comparing against memory would find
# HEAD == HEAD and stay silent on exactly the run that needed the offer.
record "$first"
check "a stale in-memory value does not silence the offer" \
    "$(grep -q "checkout --detach ${first}" <<< "$(offerRevert 1)"; echo $?)"

notarepo="$work/tarball"
mkdir -p "$notarepo"
( FOG_git_path="$notarepo"; unset FOG_last_good_commit
  markInstallCommit; st=$?
  [[ $st -eq 0 && -z $FOG_last_good_commit ]] )
check "a tarball install records nothing and does not fail" "$?"

# ---------------------------------------------------------------------------
# The offer fires exactly once: failed run, recorded commit, HEAD moved.
# ---------------------------------------------------------------------------
record "$first"
out=$(offerRevert 1)

check "a failed run with a moved HEAD prints an offer" \
    "$(grep -q 'checkout --detach' <<< "$out"; echo $?)"

check "it names the RECORDED commit, not HEAD" \
    "$(grep -q "checkout --detach ${first}" <<< "$out"; echo $?)"

# --detach rather than `reset --hard`, which would point the CURRENT branch
# ref at the commit. The case this exists for is an update that switched
# channels and then failed, so the checkout is on working-1.6 while the good
# commit belongs to stable -- resetting there leaves a diverged branch that
# outlives the problem it was fixing.
check "it does not suggest moving the current branch ref" \
    "$(! grep -q 'reset --hard' <<< "$out"; echo $?)"

check "it names the checkout to run git in" \
    "$(grep -q -- "-C ${FOG_git_path}" <<< "$out"; echo $?)"

check "it says nothing was reverted" \
    "$(grep -qi 'has been reverted for you' <<< "$out"; echo $?)"

# It must not DO anything. This is the whole difference from revertUpdate().
check "the working tree is untouched" \
    "$([[ $(git -C "$FOG_git_path" rev-parse HEAD) == "$second" ]]; echo $?)"

check "the file on disk is untouched" \
    "$([[ $(cat "$FOG_git_path/f") == two ]]; echo $?)"

# ---------------------------------------------------------------------------
# And the silence. Each of these is a case where naming git would be a wrong
# diagnosis.
# ---------------------------------------------------------------------------
record "$first"
check "a SUCCESSFUL run offers nothing" \
    "$([[ -z $(offerRevert 0) ]]; echo $?)"

record "$second"
check "a re-run at the same commit offers nothing" \
    "$([[ -z $(offerRevert 1) ]]; echo $?)"

record ""
check "a first install, with nothing recorded, offers nothing" \
    "$([[ -z $(offerRevert 1) ]]; echo $?)"

record "$first"
check "a checkout that is not a git tree offers nothing" \
    "$([[ -z $(FOG_git_path="$notarepo" offerRevert 1) ]]; echo $?)"

# ---------------------------------------------------------------------------
# Wiring. The functions being correct is worth nothing if the installer does
# not call them -- which is exactly how restoreReports() sat dead (GH-1580).
# ---------------------------------------------------------------------------
installer=$(sed 's/#.*//' "$root/bin/installfog.sh")

check "installfog.sh arms offerRevert on exit" \
    "$(grep -qE "trap .*offerRevert.* EXIT" <<< "$installer"; echo $?)"

check "installfog.sh calls markInstallCommit" \
    "$(grep -qE '^[[:space:]]*markInstallCommit[[:space:]]*$' <<< "$installer"; echo $?)"

# Both install paths, and each immediately before the writeUpdateFile that
# persists it -- recording it later than that would mark a run successful that
# had not written the file, and earlier would mark one that had not finished.
marks=$(grep -nE '^[[:space:]]*markInstallCommit[[:space:]]*$' <<< "$installer" | cut -d: -f1)
check "it is recorded on both install paths" \
    "$([[ $(wc -w <<< "$marks") -eq 2 ]]; echo $?)"

ok=0
for n in $marks; do
    next=$(sed -n "$((n + 1))p" <<< "$installer" | tr -d '[:space:]')
    [[ $next == writeUpdateFile ]] || ok=1
done
check "each record is immediately followed by writeUpdateFile" "$ok"

# ---------------------------------------------------------------------------
# The automatic path is really gone.
# ---------------------------------------------------------------------------
# Comments stripped: update.sh's header explains that revertUpdate() is gone
# and why, which is worth keeping and would otherwise match this grep.
check "revertUpdate() no longer exists" \
    "$(! cat "$root"/lib/common/*.sh "$root"/bin/*.sh | sed 's/#.*//' | grep -q 'revertUpdate'; echo $?)"

check "updatefog.sh no longer offers --no-revert" \
    "$(! grep -q -- '--no-revert' "$root/bin/updatefog.sh"; echo $?)"

# ---------------------------------------------------------------------------
# --channel moved to the installer, so updatefog.sh stops writing .fogsettings
# ahead of the checkout to make an override stick.
# ---------------------------------------------------------------------------
check "installfog.sh accepts --channel" \
    "$(grep -q 'channel:' <<< "$installer"; echo $?)"

check "installfog.sh validates it through normalizeChannel" \
    "$(grep -q 'normalizeChannel' <<< "$installer"; echo $?)"

check "updatefog.sh no longer calls writeUpdateFile itself" \
    "$(! sed 's/#.*//' "$root/bin/updatefog.sh" | grep -qE '^[[:space:]]*writeUpdateFile[[:space:]]*$'; echo $?)"

check "updatefog.sh forwards --channel to the installer" \
    "$(grep -q 'channelArgs' "$root/bin/updatefog.sh"; echo $?)"

# ---------------------------------------------------------------------------
# updatefog.sh replaces itself.
#
# gitUpdateToBranch() checks out a different branch, which rewrites
# bin/updatefog.sh underneath a bash process still reading it. Bash reads a
# script incrementally and seeks by byte offset, so a file that changes length
# mid-run resumes in the middle of a different line -- silently, arbitrarily,
# and only AFTER the checkout has succeeded. Every channel switch changes this
# file, so it is not hypothetical.
#
# Exercised for real: the original is emptied while it runs, and it has to
# finish anyway.
# ---------------------------------------------------------------------------
updater="$root/bin/updatefog.sh"
uwork="$work/selfrewrite"
mkdir -p "$uwork/bin" "$uwork/lib/common"
# The lock of the whole machine has its own test, installer-lock.test.sh.
echo 'takeInstallLock() { :; }' > "$uwork/lib/common/installlock.sh"

# Built fresh each time, because running it is what destroys it.
#
# HONEST LIMIT OF THE BEHAVIORAL CHECK BELOW. Bash reads ahead in blocks, and
# this script is small enough that a given bash on a given filesystem may
# already hold the rest of it when the truncation lands -- so the run can
# survive WITHOUT the copy too, and this fixture was observed doing exactly
# that. It is a regression check (the guard must not break the ordinary path),
# not a proof that the guard is required.
#
# What pins the guard is the pair of structural assertions after it: that the
# re-exec exists, and that it happens before gitUpdateToBranch. Those do fail
# when the guard is removed, which was verified. The behavioral case is kept
# because the failure it describes is real -- it just cannot be provoked
# reliably on a file this size, and a check that only sometimes reproduces is
# worth having as long as nobody reads it as the proof.
buildFixture() {
    sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/'         -e 's#^\. \.\./lib/common/functions\.sh$#: > "$VICTIM"#'         "$updater" > "$uwork/bin/updatefog.sh"
    chmod +x "$uwork/bin/updatefog.sh"
    grep -q 'if false; then' "$uwork/bin/updatefog.sh" &&
        grep -q ': > "$VICTIM"' "$uwork/bin/updatefog.sh"
}

if buildFixture; then
    mkdir -p "$uwork/tmp"
    # fogprogramdir: on a computer with FOG, the script must not find that install.
    out=$( cd "$uwork/bin" && VICTIM="$uwork/bin/updatefog.sh" TMPDIR="$uwork/tmp" fogprogramdir="$uwork/none"            bash ./updatefog.sh --channel beta --yes 2>&1 )
    st=$?
    check "updatefog.sh keeps executing after its own file is emptied mid-run"         "$(grep -q 'No existing FOG install found' <<< "$out"; echo $?)"
    check "and exits deliberately rather than falling off the end of a lost file"         "$([[ $st -eq 1 ]]; echo $?)"
    check "the original really was emptied, so that proved something"         "$([[ ! -s $uwork/bin/updatefog.sh ]]; echo $?)"
    # Counted inside this run's own TMPDIR, not /tmp: a global count picks up
    # copies left by anything else on the machine -- including an earlier
    # manual run of this very script -- and fails for reasons that have
    # nothing to do with the code under test.
    check "no temporary copy is left behind"         "$([[ $(ls "$uwork"/tmp/fog-updatefog.* 2>/dev/null | wc -l) -eq 0 ]]; echo $?)"
else
    check "could not build the self-rewrite fixture (a source line moved)" 1
fi

# Invoked by a RELATIVE path, which is how a cron entry or a hand-typed
# `bash bin/updatefog.sh` from the repository root reaches it.
#
# The self-copy reads the script off disk, and the script cd's to its own bin/
# before that point -- so copying from "$0" resolved the caller's relative path
# against the new directory and failed, breaking an invocation form that worked
# before the copy existed. It must read the path resolved before the cd.
relwork="$work/relative"
mkdir -p "$relwork/repo/bin" "$relwork/repo/lib/common"
cp "$uwork/lib/common/installlock.sh" "$relwork/repo/lib/common/"
sed -e 's/^if \[\[ ! \$EUID -eq 0 \]\]; then$/if false; then/' \
    -e 's#^\. \.\./lib/common/functions\.sh$#echo reached-past-the-relaunch; exit 0#' \
    "$updater" > "$relwork/repo/bin/updatefog.sh"

if grep -q 'reached-past-the-relaunch' "$relwork/repo/bin/updatefog.sh"; then
    relout=$( cd "$relwork/repo" && bash bin/updatefog.sh --channel beta --yes 2>&1 )
    check "a relative invocation can still copy itself" \
        "$(grep -q 'reached-past-the-relaunch' <<< "$relout"; echo $?)"
    check "and does not report that it could not copy itself" \
        "$(! grep -q 'Could not copy this script' <<< "$relout"; echo $?)"
else
    check "could not build the relative-invocation fixture" 1
fi


u=$(sed 's/#.*//' "$updater")

check "updatefog.sh re-execs from a copy before touching git" \
    "$(grep -q 'FOG_UPDATE_RELAUNCHED' <<< "$u"; echo $?)"

# The re-exec has to happen BEFORE the git work, or it protects nothing.
relaunchAt=$(grep -n 'exec bash' <<< "$u" | head -1 | cut -d: -f1)
gitAt=$(grep -n 'gitUpdateToBranch' <<< "$u" | head -1 | cut -d: -f1)
check "the re-exec comes before gitUpdateToBranch" \
    "$([[ -n $relaunchAt && -n $gitAt && $relaunchAt -lt $gitAt ]]; echo $?)"

# $error_log is read by gitUpdateToBranch and by the tee that shows the
# installer. Unset, `>>$error_log` redirects into a file named "".
check "updatefog.sh sets error_log" \
    "$(grep -q '^error_log=' <<< "$u"; echo $?)"
logAt=$(grep -n '^error_log=' <<< "$u" | head -1 | cut -d: -f1)
firstUse=$(grep -n '[$]error_log' <<< "$u" | head -1 | cut -d: -f1)
check "and sets it before its first use" \
    "$([[ -n $logAt && -n $firstUse && $logAt -lt $firstUse ]]; echo $?)"


# ---------------------------------------------------------------------------
# A run with nobody to answer must not report success.
#
# `read confirmGo` gets EOF from cron or the web UI, confirmGo comes back
# empty, and the catch-all arm used to print "Update canceled." and exit 0 --
# so the caller recorded a successful update that never happened. A scheduled
# job reporting success forever is worse than one reporting a failure, because
# nobody looks at the first kind.
# ---------------------------------------------------------------------------
check "updatefog.sh refuses when there is no terminal to confirm on" \
    "$(grep -q 'exec < /dev/tty' <<< "$u"; echo $?)"

# Before the git work, not after it: refusing once the checkout has moved
# leaves the server on a different commit than its install.
ttyAt=$(grep -n 'exec < /dev/tty' <<< "$u" | head -1 | cut -d: -f1)
gitAt2=$(grep -n 'gitUpdateToBranch' <<< "$u" | head -1 | cut -d: -f1)
check "and refuses before the checkout is moved" \
    "$([[ -n $ttyAt && -n $gitAt2 && $ttyAt -lt $gitAt2 ]]; echo $?)"

# An unrecognized answer is not the same as "no", and neither is EOF.
check "an unrecognized answer does not exit 0" \
    "$(grep -qE 'Answer not recognized' <<< "$u"; echo $?)"

check "a deliberate no is still exit 0" \
    "$(grep -qE '\[Nn\] \| \[Nn\]\[Oo\]\)' <<< "$u"; echo $?)"


# ---------------------------------------------------------------------------
# The code is only half the state.
#
# updateDB() migrates the schema and many install steps run after it, so a
# failure is quite likely to be one where the database has already moved.
# Telling somebody to check out the old commit and re-run, without saying so,
# sends old code at a newer schema.
#
# Said only when it actually happened -- the common case is a failure before
# the migration, and a warning there would be false.
# ---------------------------------------------------------------------------
record "$first"

fogPreUpgradeSchema=""
FAKE_SCHEMA_NOW="270"
fogPreUpgradeDump=""
check "no recorded pre-migration schema means no database warning" \
    "$(! grep -qi 'DATABASE HAS ALREADY BEEN MIGRATED' <<< "$(offerRevert 1)"; echo $?)"

fogPreUpgradeSchema="270"
FAKE_SCHEMA_NOW="270"
check "a schema that did not move means no database warning" \
    "$(! grep -qi 'DATABASE HAS ALREADY BEEN MIGRATED' <<< "$(offerRevert 1)"; echo $?)"

fogPreUpgradeSchema="270"
FAKE_SCHEMA_NOW="284"
dbout=$(offerRevert 1)
check "a schema that DID move is reported" \
    "$(grep -qi 'DATABASE HAS ALREADY BEEN MIGRATED' <<< "$dbout"; echo $?)"

check "and both schema numbers are named" \
    "$(grep -q '270 to 284' <<< "$dbout"; echo $?)"

check "and it says the checkout alone is not enough" \
    "$(grep -qi 'NOT enough' <<< "$dbout"; echo $?)"

# A named step (#2894) never moves the version. A run that applied only a
# named step has still migrated the database, and must say so.
fogPreUpgradeSchema="570"
FAKE_SCHEMA_NOW="570"
FAKE_NAMED_NOW="gh2-b gh1-a"
dbout=$(offerRevert 1)
check "a named step alone is reported as a migration" \
    "$(grep -qi 'DATABASE HAS ALREADY BEEN MIGRATED' <<< "$dbout"; echo $?)"
check "and the state names the recorded steps, sorted" \
    "$(grep -q '570 to 570+gh1-a,gh2-b' <<< "$dbout"; echo $?)"

fogPreUpgradeSchema="570+gh1-a,gh2-b"
check "the same recorded steps mean no database warning" \
    "$(! grep -qi 'DATABASE HAS ALREADY BEEN MIGRATED' <<< "$(offerRevert 1)"; echo $?)"
FAKE_NAMED_NOW=""

# With a dump, name it. Without one, say there is none rather than pointing at
# a file that is not there.
dumpfile="$work/fog_sql_test.sql"
echo "-- dump" > "$dumpfile"
fogPreUpgradeDump="$dumpfile"
DB_user=fogmaster
DB_name=fog
check "the pre-migration dump is named when there is one" \
    "$(grep -q "$dumpfile" <<< "$(offerRevert 1)"; echo $?)"

fogPreUpgradeDump=""
check "and its absence is stated rather than implied" \
    "$(grep -qi 'No pre-migration dump was written' <<< "$(offerRevert 1)"; echo $?)"

# revertfog.sh restores a pre-upgrade 1.5 dump and refuses anything that looks
# like 1.6 (_dumpNotFifteenReason). Pointing at it here would send someone to a
# tool that turns them away.
fogPreUpgradeDump="$dumpfile"
check "revertfog.sh is not offered for an intra-1.6 failure" \
    "$(! grep -q 'revertfog' <<< "$(offerRevert 1)"; echo $?)"

fogPreUpgradeSchema=""
FAKE_SCHEMA_NOW=""


printf '\n%s: %d passed, %d failed\n' "$(basename "$0")" "$pass" "$fail"
[[ $fail -eq 0 ]]
