#!/usr/bin/env sh
#
# Pins the contract introduced by GH-1513: FOG_VERSION is GENERATED into
# packages/web/commons/version.php and is NOT a tracked value.
#
# Why this needs a gate rather than a comment. The failure mode of putting the
# version back into git is invisible for exactly as long as only one branch is
# open, and then costs a hand-resolved conflict on every open pull request
# every time anything merges -- and the quantity is self-perturbing, so
# bringing a branch up to date moves it again (GH-1510). By the time it is
# noticed it is a busy afternoon, not a diff.
#
# Four things are checked, and each one has been made to fail:
#
#   A  the generated file is gitignored, and is not tracked;
#   B  the generator writes it in the shape the shell parsers read;
#   C  src/Base/System.php defines the version only as a FALLBACK -- it must
#      not unconditionally define it, or the include can never win;
#   D  nothing under .githooks/ writes the version into a tracked file.
#
# Exit 0 = pass, 1 = fail.

set -u

repo=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
generated="$repo/packages/web/commons/version.php"
system="$repo/packages/web/src/Base/System.php"
writer="$repo/.githooks/lib/write-version-file.sh"

rc=0
bad() {
    printf 'FAIL: %s\n' "$1" >&2
    rc=1
}

# --- A. generated, not tracked -------------------------------------------
if git -C "$repo" ls-files --error-unmatch packages/web/commons/version.php >/dev/null 2>&1; then
    bad "packages/web/commons/version.php is TRACKED. It is generated from the commit graph and must stay out of git -- see GH-1510 for what tracking it costs."
fi
if ! git -C "$repo" check-ignore -q packages/web/commons/version.php 2>/dev/null; then
    bad "packages/web/commons/version.php is not gitignored."
fi

# --- B. the generator produces the shape the shell parsers read ----------
# bin/installfog.sh, bin/updatefog.sh and lib/common/utils.sh all awk for
# `define('FOG_VERSION', '...');`. If the generator's output stops matching
# that, the installer silently falls back to the release constant and every
# error log and banner names the wrong build.
shallow=no
[ "$(git -C "$repo" rev-parse --is-shallow-repository 2>/dev/null)" = "true" ] && shallow=yes
if [ ! -x "$writer" ]; then
    bad "$writer is missing or not executable."
else
    tmp=$(mktemp -d) || exit 1
    saved=""
    if [ -f "$generated" ]; then
        saved="$tmp/saved.php"
        cp "$generated" "$saved"
    fi
    rm -f "$generated"
    sh "$writer" >/dev/null 2>&1
    # A shallow checkout (CI's actions/checkout is depth 1) has a truncated
    # commit graph, so the generator writes nothing there (GH-2563). The shape
    # is then checked in a small non-shallow fixture on master instead.
    gfile="$generated"
    if [ "$shallow" = "yes" ]; then
        [ -f "$generated" ] &&
            bad "the generator wrote version.php in a shallow checkout, where any count is taken from a truncated graph (GH-2563)."
        fx="$tmp/fixture"
        mkdir -p "$fx/.githooks/lib" "$fx/packages/web/src/Base" "$fx/packages/web/commons"
        cp "$writer" "$repo/.githooks/lib/fog-version.sh" "$fx/.githooks/lib/"
        cp "$system" "$fx/packages/web/src/Base/System.php"
        touch "$fx/packages/web/commons/.keep"
        git init -q -b master "$fx" &&
            git -C "$fx" config user.email t@example.invalid &&
            git -C "$fx" config user.name t &&
            git -C "$fx" config commit.gpgsign false &&
            git -C "$fx" add -A &&
            git -C "$fx" commit -q -m fixture ||
            bad "could not build the non-shallow fixture for check B."
        (cd "$fx" && sh .githooks/lib/write-version-file.sh >/dev/null 2>&1)
        gfile="$fx/packages/web/commons/version.php"
    fi
    if [ ! -f "$gfile" ]; then
        if [ "$shallow" = "yes" ]; then
            bad "the generator wrote nothing in a non-shallow fixture."
        else
            bad "the generator wrote nothing in a git checkout."
        fi
    else
        got=$(awk -F\' /"define\('FOG_VERSION'[,](.*)"/'{print $4}' "$gfile" | tr -d '[[:space:]]')
        [ -n "$got" ] || bad "the generated file carries no FOG_VERSION the installer's awk can read."
        got=$(awk -F\' /"define\('FOG_CHANNEL'[,](.*)"/'{print $4}' "$gfile" | tr -d '[[:space:]]')
        [ -n "$got" ] || bad "the generated file carries no FOG_CHANNEL."
        cfile="$(dirname "$gfile")/commit.php"
        got=$(awk -F\' "/define\('FOG_COMMIT'[,]/{print \$4; exit}" "$cfile")
        want=$(git -C "$(dirname "$gfile")" rev-parse HEAD)
        [ "$got" = "$want" ] || bad "commit.php names commit '$got', not HEAD '$want'."
        got=$(awk -F\' "/define\('FOG_COMMIT_TIME'[,]/{print \$4; exit}" "$cfile")
        want=$(git -C "$(dirname "$gfile")" log -1 --format=%ct)
        [ "$got" = "$want" ] || bad "commit.php carries commit time '$got', not '$want'."
        php -l "$cfile" >/dev/null 2>&1 || bad "commit.php is not valid PHP."
        php -l "$gfile" >/dev/null 2>&1 || bad "the generated file is not valid PHP."

        # The generated value must not be the FALLBACK value.
        #
        # fog-version.sh derives the version prefix from the BRANCH NAME, and
        # a name it does not recognize takes no arm of its case, leaving the
        # committed value standing. A working branch is called something like
        # `generated-version-file`, so without the resolution step in
        # write-version-file.sh every feature branch generated the bare
        # release string and the whole mechanism silently did nothing.
        #
        # Only meaningful where a prefix COULD have been resolved. CI checks
        # out a detached merge ref with none of the long-lived branches
        # fetched, so the generator correctly resolves nothing and falls back
        # -- the two coinciding there is right, not a regression. Same for a
        # checkout with no master ref, where the count is not computable.
        #
        # An rc-* branch is the exception: in head mode fog-version.sh keeps
        # the committed 1.6.0-RC-<n> on purpose, so there the generated value
        # MUST equal the fallback. Without this skip the check failed on every
        # rc-1.6.0 checkout, RC-1 and RC-2 alike.
        resolvable=no
        case "$(git -C "$repo" branch --show-current 2>/dev/null)" in
            rc-*|master) resolvable=rc ;;
            working-*|dev-*|stable|feature-*) resolvable=yes ;;
        esac
        if [ "$resolvable" = "no" ]; then
            # The same candidates the generator walks: dev-branch, stable and
            # every working-* line.
            for ref in refs/heads/dev-branch refs/remotes/origin/dev-branch \
                refs/heads/stable refs/remotes/origin/stable \
                $(git -C "$repo" for-each-ref --format='%(refname)' \
                    'refs/heads/working-*' 'refs/remotes/origin/working-*' 2>/dev/null); do
                git -C "$repo" rev-parse --verify --quiet "$ref" >/dev/null 2>&1 &&
                    resolvable=yes
            done
        fi
        count=$(git -C "$repo" rev-list master..HEAD --count 2>/dev/null || true)
        if [ "$shallow" = "no" ] && [ "$resolvable" = "yes" ] && [ -n "$count" ] && [ "$count" -gt 0 ] 2>/dev/null; then
            gen=$(awk -F\' /"define\('FOG_VERSION'[,](.*)"/'{print $4}' "$generated" | tr -d '[[:space:]]')
            fallback=$(awk -F\' /"define\('FOG_VERSION'[,](.*)"/'{print $4}' "$system" | tr -d '[[:space:]]')
            if [ "$gen" = "$fallback" ]; then
                bad "the generated version ($gen) is identical to the release fallback, so no build count was resolved -- see the branch-name resolution in write-version-file.sh."
            fi
        fi
    fi
    [ -n "$saved" ] && cp "$saved" "$generated"
    rm -rf "$tmp"
fi

# --- B2. a master checkout reports the release pin ------------------------
# master is the release pin, and at a release it shares its commit with
# dev-branch. Resolved by distance, it reported dev-branch's 1.6.0.0 and
# Patches instead of the committed 1.6.0 and Stable (seen on the 1.6.0 lab
# install of master, 2026-11-02). Built in a scratch clone so the check does
# not depend on which branch this checkout is on.
if [ -x "$writer" ]; then
    scratch=$(mktemp -d) || exit 1
    if git clone -q --shared --no-checkout "$repo" "$scratch/r" 2>/dev/null &&
        git -C "$scratch/r" checkout -q -B master HEAD 2>/dev/null &&
        git -C "$scratch/r" branch -q -f dev-branch HEAD 2>/dev/null; then
        (cd "$scratch/r" && sh "$writer" >/dev/null 2>&1)
        mgen="$scratch/r/packages/web/commons/version.php"
        msys="$scratch/r/packages/web/src/Base/System.php"
        # A clone of a shallow checkout is shallow too. The generator writes
        # nothing there (GH-2563), so the committed release values apply.
        if [ "$shallow" = "yes" ]; then
            [ -f "$mgen" ] && bad "the generator wrote version.php in a shallow master clone."
            mgen="$msys"
        fi
        for key in FOG_VERSION FOG_CHANNEL; do
            want=$(awk -F\' "/define\('$key'[,]/{print \$4; exit}" "$msys")
            got=$(awk -F\' "/define\('$key'[,]/{print \$4; exit}" "$mgen" 2>/dev/null)
            [ "$got" = "$want" ] ||
                bad "a master checkout generated $key '$got', not the committed release value '$want'."
        done
    else
        bad "could not build the scratch master clone for check B2."
    fi
    rm -rf "$scratch"
fi

# --- B3. a feature branch cut from a newer working-* line reports Beta ----
# The generator resolves a feature branch to the nearest long-lived branch.
# It once named only working-1.6, so a branch cut from working-1.8 resolved
# to dev-branch and reported Patches. Built from existing history so no
# commit is needed: master and dev-branch sit further back than working-1.8,
# and the feature branch is one first-parent step past working-1.8.
if [ -x "$writer" ] && [ "$shallow" = "no" ] &&
    git -C "$repo" rev-parse --verify --quiet HEAD~3 >/dev/null 2>&1; then
    scratch=$(mktemp -d) || exit 1
    # The remote is removed so its tracking refs (the real dev-branch and
    # working-* tips) cannot stand in for the branches set up here.
    if git clone -q --shared --no-checkout "$repo" "$scratch/r" 2>/dev/null &&
        git -C "$scratch/r" remote remove origin 2>/dev/null &&
        git -C "$scratch/r" branch -q -f master HEAD~3 2>/dev/null &&
        git -C "$scratch/r" branch -q -f dev-branch HEAD~2 2>/dev/null &&
        git -C "$scratch/r" branch -q -f working-1.8 HEAD~1 2>/dev/null &&
        git -C "$scratch/r" checkout -q -B topic-off-working HEAD 2>/dev/null; then
        (cd "$scratch/r" && sh "$writer" >/dev/null 2>&1)
        got=$(awk -F\' "/define\('FOG_CHANNEL'[,]/{print \$4; exit}" \
            "$scratch/r/packages/web/commons/version.php" 2>/dev/null)
        [ "$got" = "Beta" ] ||
            bad "a branch cut from working-1.8 generated FOG_CHANNEL '$got', not 'Beta'."
    else
        bad "could not build the scratch clone for check B3."
    fi
    rm -rf "$scratch"
fi

# --- B2. a git that cannot answer leaves no old build behind (#3660) ------
# The old files named the previous build and commit as the installed one.
fx2=$(mktemp -d) || exit 1
mkdir -p "$fx2/.githooks/lib" "$fx2/packages/web/commons" "$fx2/bin"
cp "$writer" "$repo/.githooks/lib/fog-version.sh" "$fx2/.githooks/lib/"
git init -q -b master "$fx2"
for f in version commit; do echo '<?php' > "$fx2/packages/web/commons/$f.php"; done
printf '#!/bin/sh\nexit 128\n' > "$fx2/bin/git"
chmod +x "$fx2/bin/git"
(cd "$fx2" && PATH="$fx2/bin:$PATH" sh .githooks/lib/write-version-file.sh >/dev/null 2>&1)
for f in version commit; do
    [ -f "$fx2/packages/web/commons/$f.php" ] &&
        bad "a failing git left the old commons/$f.php in place (#3660)."
done

# --- B3. a source archive names its commit -------------------------------
# GitHub builds its downloads with git archive, which fills in export-subst.
cp "$repo/.gitattributes" "$fx2/"
cp "$repo/packages/web/commons/archive-commit.php" "$fx2/packages/web/commons/"
git -C "$fx2" add -A
git -C "$fx2" -c user.email=t@example.invalid -c user.name=t -c commit.gpgsign=false commit -q -m fixture
git -C "$fx2" archive HEAD packages/web/commons/archive-commit.php | tar -xO |
    grep -q "FOG_COMMIT', '$(git -C "$fx2" rev-parse HEAD)'" ||
    bad "a source archive does not carry its commit in archive-commit.php."
rm -rf "$fx2"

# --- C. System.php defines the version only as a fallback ----------------
# The include has to come first and the defines have to be guarded, or the
# generated value can never take effect: PHP keeps the FIRST definition of a
# constant and warns about the second.
grep -q "commons/version.php" "$system" ||
    bad "src/Base/System.php no longer includes the generated commons/version.php."
grep -q "if (!defined('FOG_VERSION'))" "$system" ||
    bad "src/Base/System.php defines FOG_VERSION unguarded, so the generated file can never win."
grep -q "if (!defined('FOG_CHANNEL'))" "$system" ||
    bad "src/Base/System.php defines FOG_CHANNEL unguarded."

# --- D. no hook writes the version into a tracked file -------------------
# apply-fog-version.sh edits src/Base/System.php in place. CI still uses it to
# stamp a RELEASE; a local hook calling it would reintroduce exactly the
# per-commit churn GH-1510 removed.
for hook in "$repo"/.githooks/pre-commit "$repo"/.githooks/pre-merge-commit \
            "$repo"/.githooks/post-commit "$repo"/.githooks/post-checkout \
            "$repo"/.githooks/post-merge; do
    [ -f "$hook" ] || continue
    if grep -q "apply-fog-version.sh" "$hook"; then
        bad "$(basename "$hook") calls apply-fog-version.sh, which writes the version into the tracked src/Base/System.php."
    fi
done

[ "$rc" -eq 0 ] && echo "generated-version-file: version is generated, gitignored and read as a fallback"
exit "$rc"
