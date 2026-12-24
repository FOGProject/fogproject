#!/usr/bin/env sh
#
# Regenerates the gettext translation template and merges it into every .po.
#
# Extracted from .githooks/pre-commit so the hook and CI run byte-identical
# commands. The version formula is already shared this way (fog-version.sh), and
# for the same reason: the moment there are two copies they drift, and the drift
# only shows up as churn in someone else's commit. fog-community-scripts'
# copytosvn.sh is the worked example -- its private copy of the version formula
# fell behind until it stamped FOG_CHANNEL='Alpha' on any branch it did not know.
#
# Like fog-version.sh this only does the work; it stages nothing and commits
# nothing, so the caller decides what to do with the result. The hook `git add`s
# the directory; CI commits it if the tree came back dirty.
#
# Requires xgettext, msgcat and msgmerge (the 'gettext' package). The caller
# checks for them -- see require-tools.sh -- because what to do when they are
# missing differs between the hook (skip, warn) and CI (fail the job).
#
# Usage: update-language.sh [project-dir]
#   project-dir defaults to the top level of the current git checkout.

set -e

project_dir="${1:-$(git rev-parse --show-toplevel)}"

langdir="$project_dir/packages/web/management/languages"
pot="$langdir/messages.pot"

# --no-location keeps the output a pure function of the source strings: without
# it every regeneration rewrites every source line number.
# The header stays (no --omit-header) because it is the only place xgettext can
# declare charset=UTF-8. Without a header xgettext writes pure ASCII, drops every
# non-ASCII character from a msgid, and the translations of those msgids never
# match at runtime (#2681). The POT-Creation-Date line is deleted right after
# xgettext because it changes on every run.
# The plugin tree is fetched, not committed (ADR 0009), and the find below is a
# filesystem walk -- so regenerating from a clone that has not run
# bin/fetch-plugins.sh quietly produces a catalogue with every plugin string
# missing. Measured on the first commit that hit it: 528 msgids gone, the whole
# of LDAP, Windows Key and WOL Broadcast among them, and the only symptom was a
# large diff in a file nobody reads closely.
#
# Refusing is right rather than fetching here: this script is deliberately
# side-effect free -- it stages nothing, commits nothing and touches no network
# -- and a translation regeneration is not the place to start downloading
# releases. The caller knows whether it can fetch.
plugindir="$project_dir/packages/web/lib/plugins"
if [ ! -d "$plugindir" ] || [ -z "$(ls -A "$plugindir" 2>/dev/null)" ]; then
    echo "update-language.sh: $plugindir is empty or missing." >&2
    echo "Regenerating now would drop every plugin string from the catalogue." >&2
    echo "Run bin/fetch-plugins.sh first." >&2
    exit 1
fi

# vendor/ is excluded, not merely uninteresting. Third-party packages are full
# of English prose in exceptions and docblocks; xgettext cannot tell that from
# a FOG string, so without this every one of them lands in messages.pot and
# then in every .po file, and a translator is asked to translate Composer's
# error messages. It also makes the catalogue change whenever a dependency is
# bumped, which is churn in a file nobody reads closely -- the same failure the
# --no-wrap note below exists to prevent.
#
# --add-comments=translators: carries each `/* translators: ... */` comment in
# the source into the catalog, where a translator reads it (#2681). Without
# it a translator sees "%1$s, %2$s and %3$s" with no hint that they are times.
#
# The file list is sorted (LC_ALL=C, so every locale agrees) because a msgid
# used in two files collects both comments in the order xgettext reads the
# files. find's order differs between machines, and msgcat --sort-output below
# sorts entries, not the comments inside one, so an unsorted list would make a
# local commit and the CI sweep reorder each other's comments forever.
xgettext --language=PHP --from-code=UTF-8 --output="$pot" \
    --no-location --add-comments=translators: \
    $(find "$project_dir/packages/web/" -name "*.php" -not -path "*/vendor/*" | LC_ALL=C sort)
# Delete only the creation date; the rest of the header is constant (#2681).
sed -i '/^"POT-Creation-Date: /d' "$pot"

# msgcat --sort-output orders the entries. The sorted find list above orders
# the comments inside one entry. Together they make the POT the same on every
# machine, whatever order it walked the source tree in.
#
# --no-wrap is what makes the output the same across gettext versions. Without
# it every entry is wrapped to ~80 columns, and different gettext releases choose
# different break points for the same string: 0.26 avoids breaking inside
# "php.ini" where the version on ubuntu-24.04 splits it after the dot. That is a
# pure formatting difference with no change in content, but it means a local
# commit and the CI sweep rewrite each other's wrapping forever. Observed on
# dev-branch in fog-workflows run 31320696246.
#
# Pinning gettext cannot fix this -- CI can only be pinned to one machine's
# version, and every other contributor's would still disagree. Emitting one
# msgstr per line removes the disagreement instead of arbitrating it.
msgcat --no-wrap --sort-output -o "$pot" "$pot"

# msguniq first: git can merge two branches that added the same msgid into a
# .po with two entries for it. msgmerge, msgcat and the installer's msgfmt all
# refuse that file, so without this step the language stays broken, and nothing
# here repairs it.
for PO_FILE in $(find "$langdir/" -type f -name "*.po"); do
    msguniq --no-wrap --use-first -o "$PO_FILE" "$PO_FILE"
    msgmerge --no-wrap --update --backup=none "$PO_FILE" "$pot" 2>/dev/null >/dev/null
    msgcat --no-wrap --sort-output -o "$PO_FILE" "$PO_FILE"
done
