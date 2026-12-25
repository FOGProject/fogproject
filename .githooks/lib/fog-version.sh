#!/usr/bin/env sh
#
# Computes what FOG_VERSION/FOG_CHANNEL should be for the given (or
# current) branch and prints three lines: version, channel, and whether
# that differs from what's currently committed (true/false) - so a caller
# can skip writing/committing entirely when nothing needs to change,
# instead of always writing and checking `git diff` afterward.
#
# Deliberately does NOT touch packages/web/src/Base/System.php or any
# other file - purely a function of git state, so it's safe to run ad hoc
# (locally or in CI) without leaving a dirty working tree behind. Pair with
# apply-fog-version.sh to actually write the result somewhere.
#
# Usage: fog-version.sh [branch-name] [mode]
#   branch-name defaults to the currently checked out branch.
#   mode  0     (default) report honestly; if drifted, print the version the
#               next commit should carry.
#         1     a commit is being written right now - always print the
#               version that commit should carry.
#         head  print what the commit that ALREADY EXISTS should carry, with
#               no +1 - i.e. verify rather than write.
#
#   No local hook calls this any more: FOG_VERSION is written only on a base
#   branch, after a merge, by CI. See the header of .githooks/pre-commit.

set -e

project_dir=$(git rev-parse --show-toplevel)
system_file="$project_dir/packages/web/src/Base/System.php"

gitbranch="${1:-$(git branch --show-current)}"
mode="${2:-0}"

# The base is the newest RELEASE tag reachable from this branch: 1.5.x.<y>
# measures against 1.5.x.<y> releases, 1.6.x.<y> against 1.6.x.<y>.
#
#   * '[0-9]*' -- a release tag is the version string itself (1.5.10.2253).
#     archive/feature-fog2-gui, pushed on 2026-09-06, is not, and its slash
#     broke the sed in apply-fog-version.sh.
#   * --exclude '*-*' -- a pre-release tag (1.6.0-RC-1) starts with a digit
#     too. A release tag never carries a '-'.
#   * REACHABLE, not newest anywhere -- the newest tag in the repository can
#     belong to another line. Taken repo-wide, 1.6.0-RC-1 turned dev-branch
#     and stable into 1.6.<count>.
#
# A HEAD that reaches no release tag -- CI's pull-request merge ref, with the
# dev arm run against it -- falls back to the newest release tag in the
# repository, as this used to do for every HEAD. dev-branch and stable always
# reach one, so the fallback never decides their version.
#
# Resolved only in the dev and stable arms, which are the only ones that use
# it: a checkout with no tags at all (CI clones without them) must still
# compute the working, rc and feature versions. With no release tag anywhere
# it fails, rather than hand back an empty base.
release_tag() {
    t=$(git describe --tags --abbrev=0 --match '[0-9]*' --exclude '*-*' HEAD 2>/dev/null) \
        || t=$(git tag -l '[0-9]*' --sort=-creatordate | grep -v -- - | head -n1)
    [ -n "$t" ] || return 1
    printf '%s\n' "$t"
}

# The base version a release tag gives the dev arm. A 1.5 tag
# carries the build count as a fourth field (1.5.10.2518 -> 1.5.10). The first
# release of a line has three (1.6.0), and is the base as it stands: stripping
# a field from it gave 1.6.<count>, which the installer then read as a pinned
# FOS release tag (downloadfiles() in lib/common/functions.sh).
release_base() {
    case "$1" in
        *.*.*.*) printf '%s\n' "${1%.*}" ;;
        *) printf '%s\n' "$1" ;;
    esac
}

# Where the Beta count starts: the 1.6.0 release commit. It must never move.
# Counted from master, the number DROPPED at every release, because a release
# moves master forward: 1.9.0-beta.1923 would have become about 1060 (GH-3648),
# and a Beta server on 1923 would have seen no update until the count passed
# 1923 again. Every working-* line contains this commit, so a new line needs no
# change here. UpdateInformation::BETA_BASE and tools/fetch-versions.sh in
# FOGProject/fogproject.org carry the same value.
beta_base=e445a422e9512ffe1a8e8ab57490dde1165f7de5

branchon=$(echo "$gitbranch" | awk -F'-' '{print $1}')
branchend=$(echo "$gitbranch" | awk -F'-' '{print $2}')

# stable reports its release tag and rc its committed suffix, so neither
# reads master, and neither may fail here: a plain stable clone offline has
# no local master, and set -e would end the script before the stable arm ran.
#
# The dev arm counts from its base release tag (1.6.1 for 1.6.1.N), when HEAD
# reaches that tag. The base comes from the tag, so the count must too. A
# local master is only as current as its last fetch, and the fetch below
# ignores a failure. master sits on the release commit, so the two counts
# agree when master is current.
#
# The working arm counts from beta_base, above. The feature arm counts from
# master. So does the working arm without that commit, and the dev arm when no
# tag has the base's name, or HEAD does not reach that tag (a pull request's
# merge ref).
gitcount=""
case "$branchon" in
    stable|rc) gitcount=0 ;;
    dev)
        if devtag=$(release_tag) \
            && devbase=$(release_base "$devtag") \
            && git rev-parse -q --verify "refs/tags/${devbase}^{commit}" >/dev/null \
            && git merge-base --is-ancestor "refs/tags/${devbase}" HEAD; then
            gitcount=$(git rev-list "refs/tags/${devbase}..HEAD" --count)
        fi
        ;;
    working)
        if git merge-base --is-ancestor "$beta_base" HEAD 2>/dev/null; then
            gitcount=$(git rev-list "$beta_base..HEAD" --count)
        fi
        ;;
esac
if [ -z "$gitcount" ]; then
    git fetch origin master:master 2>/dev/null || true
    gitcount=$(git rev-list master..HEAD --count)
fi

current_version=$(grep "define('FOG_VERSION'" "$system_file" | sed "s/.*FOG_VERSION', '\([^']*\)');/\1/")
current_channel=$(grep "define('FOG_CHANNEL'" "$system_file" | sed "s/.*FOG_CHANNEL', '\([^']*\)');/\1/")

# Computes trunkversion/channel using the given commit count for the
# count-based branch types (dev/working/feature). rc ignores it (it
# increments off the currently committed suffix, not a commit count) and
# stable ignores it and reports the release tag it sits on.
compute_version() {
    count="$1"
    verbegin=""
    channel="$current_channel"
    trunkversion="$current_version"

    # The channel labels below are the title-case form of the SAME vocabulary
    # lib/common/functions.sh uses for fog_update_channel (GH-1279):
    #
    #   stable -> Stable   patches -> Patches   beta -> Beta   rc -> Release Candidate
    #
    # rc is the one label that is not its channel's title-case form: the stored
    # channel is the abbreviation, this label spells it out. Deliberate, and
    # pinned as a pair in tests/update-channel-vocabulary.test.sh rather than
    # derived -- "Release Candidate" is already in released version strings and
    # nobody reads it as naming something other than rc.
    #
    # feature is the only label left with no update channel: nobody tracks a
    # feature branch as a standing preference. rc used to be in that sentence
    # too; see channelToBranch in lib/common/functions.sh for why it no longer
    # is. tests/update-channel-vocabulary.test.sh fails if the halves drift.
    case "$branchon" in
        dev)
            tagversion=$(release_tag)
            baseversion=$(release_base "$tagversion")
            trunkversion="${baseversion}.${count}"
            channel="Patches"
            ;;
        stable)
            # A stable checkout sits on a release, so it reports that release
            # tag; 1.6.0 reads as build 0. Not master..dev-branch: a plain
            # clone has no local dev-branch to count.
            tagversion=$(release_tag)
            case "$tagversion" in
                *.*.*.*) trunkversion="$tagversion" ;;
                *) trunkversion="${tagversion}.0" ;;
            esac
            # "Stable", not "Patches" -- one channel vocabulary now, shared with
            # fog_update_channel (GH-1279). stable and dev-branch used to
            # compute the SAME label while their update channels differed, so
            # the label could not have distinguished them. Nothing released
            # changes: stable carries no FOG_CHANNEL line, so the sed in
            # apply-fog-version.sh matches nothing and writes nothing there.
            # This is what the commit message and the job summary say.
            channel="Stable"
            ;;
        working)
            verbegin="${branchend}.0-beta"
            trunkversion="${verbegin}.${count}"
            channel="Beta"
            ;;
        rc)
            channel="Release Candidate"
            version_prefix="${branchend}.0-RC"
            n=$(printf '%s\n' "$current_version" | sed -n "s/^${version_prefix}-\([0-9][0-9]*\)\$/\1/p")
            if [ -n "$n" ]; then
                trunkversion="${version_prefix}-$((n + 1))"
            else
                trunkversion="${version_prefix}-1"
            fi
            ;;
        feature)
            verbegin="${branchend}.0-feature"
            trunkversion="${verbegin}.${count}"
            channel="Feature"
            ;;
    esac
}

# First pass: what the version already correctly is, if nothing writes a
# new commit right now.
compute_version "$gitcount"

# rc is the one branch type with no count-verifiable answer: it increments
# off whatever suffix is already committed rather than off a commit count,
# so the pass above always returns "one more than what is there". For the
# modes that are about to write a commit that is exactly right. For head
# mode, which asks whether the committed value is already correct, it would
# be a permanent false positive - so there, the committed value stands.
if [ "$mode" = "head" ] && [ "$branchon" = "rc" ]; then
    trunkversion="$current_version"
fi

drifted=false
[ "$trunkversion" != "$current_version" ] && drifted=true
# dev-branch and stable deliberately carry no FOG_CHANNEL line at all (a
# clean version string, no channel text) - current_channel is empty there
# by design, not by omission, so it's excluded from drift detection rather
# than treated as permanently "wrong".
if { [ -n "$current_channel" ] && [ "$channel" != "$current_channel" ]; }; then
    drifted=true
fi
if [ "$mode" = "1" ]; then
    drifted=true
fi

# head mode stops here. Every other mode answers "what should the NEXT
# commit say"; head answers "what should the commit that already exists
# say", so adding 1 for a commit nobody is writing would defeat the whole
# point of it.
if [ "$mode" != "head" ] && [ "$drifted" = true ]; then
    # What's committed disagrees, so whatever calls this script is about
    # to add one more real commit to this branch to fix it. Recompute with
    # gitcount+1 - the count that will actually be true once that commit
    # exists - so the fix is correct the instant it lands instead of being
    # wrong by exactly the commit that made it. Without this, the very next
    # check finds "drift" again and fixes it again, forever.
    #
    # This is also why mode=1 lands one too high on an --amend: an amend
    # REPLACES HEAD rather than extending it, so the +1 counts a commit that
    # will never exist. That was the standing hazard of stamping a version
    # from a local hook, and is one of the reasons no local hook does it now.
    compute_version "$((gitcount + 1))"
fi

printf '%s\n' "$trunkversion"
printf '%s\n' "$channel"
printf '%s\n' "$drifted"
