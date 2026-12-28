#!/bin/bash
#
# Populate packages/web/lib/plugins from a pinned FOGProject/fog-plugins
# release.
#
# The bundled plugins live in their own repository (ADR 0009). They are not
# committed here; this fetches the release the pin names, verifies it, and
# unpacks it into the tree the installer then lays into the web root.
#
# Called by the installer (downloadplugins) and usable on its own after a
# fresh clone, which is why the real work is here rather than in
# lib/common/functions.sh: a developer wanting plugins in their working tree
# should not have to run an install to get them.
#
# Offline: pre-place the plugin directories in packages/web/lib/plugins and
# this leaves them alone, the same contract prepareiPXEsource offers.
#
set -u

pluginsgit="${pluginsgit:-https://github.com/FOGProject/fog-plugins}"
pluginsurl="${pluginsurl:-${pluginsgit}/releases/download}"

cwd="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(dirname "$cwd")"
dest="$root/packages/web/lib/plugins"
system="$root/packages/web/src/Base/System.php"

# Same extraction the installer uses for FOG_IPXE_VERSION, so the pin has one
# spelling and one home.
pluginsVer="${pluginsVer:-$(awk -F\' /"define\('FOG_PLUGINS_VERSION'[,](.*)"/'{print $4}' "$system" 2>/dev/null | tr -d '[[:space:]]')}"
[[ -z $pluginsVer ]] && pluginsVer="v1.6.0"

force=0
quiet=0
for arg in "$@"; do
    case "$arg" in
        --force) force=1 ;;
        --quiet) quiet=1 ;;
        --version) echo "$pluginsVer"; exit 0 ;;
        *)
            echo "Usage: ${0##*/} [--force] [--quiet] [--version]" >&2
            exit 2
            ;;
    esac
done

say() { [[ $quiet -eq 1 ]] || echo "$@"; }

# A stamp rather than "is the directory non-empty". Non-empty is true both for
# a pre-placed offline tree, which must be left alone, and for a tree left by
# an older pin, which must be replaced -- and those need opposite answers.
# The stamp is written only by this script, so its absence means "someone else
# put this here" and its contents answer "which release".
stamp="$dest/.fog-plugins-version"
manifest="$dest/.fog-plugins-manifest"

# The stamp answers "which release"; the manifest answers "is that release
# still all here". Both questions have to be asked, because this tree is
# gitignored on working-1.6 and TRACKED on dev-branch and stable -- so
# checking out either of those and coming back deletes every plugin file whose
# path the two branches share, and leaves the stamp behind saying the release
# is present. Seen on a 1.6 server: 85 of 278 files gone, including every
# class/ directory, while the plugins table still said installed. The hooks
# went on registering and host deletion died with
# `Class "locationassociation" does not exist` -- a fatal raised in core, by a
# plugin, with nothing anywhere naming the real cause.
#
# Presence, not content, deliberately. Deletion is the failure that actually
# happens; a re-fetch triggered by a CHANGED file would silently discard
# someone's local edit to a plugin. A tree carrying no manifest counts as
# incomplete, so installs already damaged by this heal on the next run, and
# nothing is removed before a replacement has been downloaded and checksummed
# -- a re-fetch that cannot reach the network leaves the existing tree exactly
# as it found it.
intact() {
    local path
    [[ -f $manifest ]] || return 1
    while IFS= read -r path; do
        [[ -z $path ]] && continue
        [[ -e "$dest/$path" ]] || return 1
    done < "$manifest"
    return 0
}

if [[ $force -eq 0 && -d $dest ]]; then
    if [[ -f $stamp ]] && [[ "$(<"$stamp")" == "$pluginsVer" ]]; then
        if intact; then
            say "Plugins already at $pluginsVer"
            exit 0
        fi
        say "Plugins at $pluginsVer are incomplete; refetching"
    fi
    if [[ ! -f $stamp ]] && [[ -n "$(ls -A "$dest" 2>/dev/null)" ]]; then
        say "Plugins pre-placed by hand; leaving them alone"
        exit 0
    fi
fi

tarball="fog-plugins-${pluginsVer}.tar.gz"
url="${pluginsurl}/${pluginsVer}/${tarball}"
tmp="$(mktemp -d)" || exit 1
trap 'rm -rf "$tmp"' EXIT

say "Fetching plugins ${pluginsVer}"
# Verified by re-running sha256sum rather than trusting curl's exit code: a
# truncated download and an HTTP error page both exit zero often enough to
# matter, and unpacking either is worse than failing. --fail keeps an error
# page out of the tarball in the first place.
#
# Bounded so an unreachable host costs seconds rather than libcurl's 300 second
# default connect timeout, five rounds over. --speed-time/--speed-limit catch a
# connection that opens and then stalls; --max-time is deliberately absent,
# because a slow but working link must still be allowed to finish a
# multi-megabyte tarball. This script is runnable on its own, so the bounds are
# defaulted here rather than assumed to come from lib/common/config.sh.
: "${inetConnectTimeout:=5}"
checksum=1
cnt=0
# Five downloads, and a check after each one. The check runs at the top of the
# loop, so the loop runs six times: with five, the fifth download was never
# checked, and a good last attempt was reported as a failure.
tries=5
while [[ $checksum -ne 0 && $cnt -le $tries ]]; do
    [[ -f $tmp/$tarball.sha256 ]] && (cd "$tmp" && sha256sum -c "$tarball.sha256" >/dev/null 2>&1)
    checksum=$?
    if [[ $checksum -ne 0 && $cnt -lt $tries ]]; then
        # No -k. The sha256 fetched on the next line comes down the same
        # connection, so an unverified transport voids the checksum as well as
        # the tarball -- and this tarball becomes PHP that runs in the web tier.
        curl --silent -fL --connect-timeout "$inetConnectTimeout" \
            --speed-time 30 --speed-limit 1024 -o "$tmp/$tarball" "$url" >/dev/null 2>&1
        curl --silent -fL --connect-timeout "$inetConnectTimeout" \
            --speed-time 30 --speed-limit 1024 -o "$tmp/$tarball.sha256" "${url}.sha256" >/dev/null 2>&1
    fi
    let cnt+=1
done
if [[ $checksum -ne 0 ]]; then
    echo "Could not obtain verified plugins (${pluginsVer}) from ${pluginsgit}" >&2
    echo "For an offline install, place the plugin directories in $dest" >&2
    exit 1
fi

# Unpacked beside the target and swapped in, so a failure part way through
# leaves the previous tree intact rather than half of two releases.
staging="$tmp/unpack"
mkdir -p "$staging"
if ! tar -xzf "$tmp/$tarball" -C "$staging"; then
    echo "Could not unpack $tarball" >&2
    exit 1
fi
echo "$pluginsVer" > "$staging/.fog-plugins-version"
# Built in $tmp and moved in, so the manifest cannot end up listing itself.
(cd "$staging" && find . -type f | sed 's|^\./||' | grep -v '^\.fog-plugins-') \
    | sort > "$tmp/manifest"
mv "$tmp/manifest" "$staging/.fog-plugins-manifest"
# Checked, unlike the steps above, because this is the only point where a
# failure produces a WRONG ANSWER rather than an error. `set -e` is
# deliberately not on -- the download loop needs to tolerate failures and retry
# -- so an unguarded rm/mv here printed its error to stderr, fell through, and
# the script still announced success and exited 0. Hit for real on a tree left
# root-owned by a previous install: every operation failed, "Plugins at
# v1.6.15" was printed, and v1.6.14 was still on disk. The installer's
# downloadplugins reports that as done, so the run ships the OLD plugin release
# against the new core -- after the Font Awesome 7 migration, that is FA4 icon
# names against a core with no v4 shims, and the version stamp still names the
# old release, so nothing downstream can tell either.
if ! rm -rf "$dest"; then
    echo "Could not replace $dest" >&2
    echo "Check ownership and permissions on $(dirname "$dest")" >&2
    exit 1
fi
if ! mkdir -p "$(dirname "$dest")"; then
    echo "Could not create $(dirname "$dest")" >&2
    exit 1
fi
if ! mv "$staging" "$dest"; then
    echo "Could not move the unpacked plugins into $dest" >&2
    exit 1
fi
say "Plugins at $pluginsVer"
