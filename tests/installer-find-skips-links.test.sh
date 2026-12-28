#!/bin/bash
# tests/installer-find-skips-links.test.sh
#
# The installer's find -exec chmod/chown/chcon walks never follow a link.
#
# chmod, chown and chcon given a symlink path change the link's TARGET. The
# snapin and TFTP trees are owned by the storage account, whose FTP credential
# every FOS client holds. A link planted there (x -> /etc/shadow) would have
# root, on the next install, chmod or chown the target.
#
# Checks:
# - Class guard: every `find ... -exec chmod|chown|chcon|chgrp|setfacl` in
#   bin/, lib/ and utils/ restricts its own branch to `-type d` / `-type f`
#   (which never match a link without -L) or excludes `! -type l`.
# - Behavior: the snapin walk, extracted from the source and run against a
#   temp tree, leaves a planted link's target untouched.
#
# No install, no network, no root. Exit status 0 = pass, 1 = fail.
set -u
repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
src="$repo/lib/common/functions.sh"
fail=0

# Join continued lines, so a find split over several lines is one line.
joinLines() {
    awk '{ if (sub(/\\$/, "")) { buf = buf $0 } else { print buf $0; buf = "" } }' "$1"
}

# --- class guard. For each find that runs an ownership, mode or label command
# through -exec or -execdir, the filter must sit in the -exec's own branch: the
# text after the last " -o " before it. A filter in an earlier, pruned branch
# protects nothing.
guard() {
    local file="$1" line branch
    while IFS= read -r line; do
        case "$line" in
            *"find -L "*|*" -follow "*)
                echo "  FAIL  find -L/-follow walks into links: $file"
                echo "        $line"
                fail=1
                continue
                ;;
        esac
        # Drop \( ... \) groups first: an -o inside one (-name a -o -name b)
        # is not a branch point of the walk.
        branch=$(printf '%s' "${line%%-exec*}" | sed 's/\\([^)]*\\)//g')
        branch=${branch##* -o }
        # "! -type l" / "-not -type l" keeps links out of this branch.
        if printf '%s' "$branch" | grep -qE '(!|-not) -type l'; then
            continue
        fi
        # So does a positive -type d / f / d,f. Strip every negated -type
        # first ("! -type d" still matches a link), then look for one.
        if printf '%s' "$branch" | sed -E 's/(!|-not) -type [a-z,]+//g' \
            | grep -qE '(^|[[:space:]])-type [df](,[df])*([[:space:]]|$)'; then
            continue
        fi
        echo "  FAIL  find -exec without a type filter or ! -type l in its branch: $file"
        echo "        $line"
        fail=1
    done < <(joinLines "$file" \
        | grep -vE '^[[:space:]]*#' \
        | grep -E 'find .*-exec(dir)? ([^ ]*/)?(chmod|chown|chcon|chgrp|setfacl)' \
        | sed 's/^[[:space:]]*//; s/[[:space:]][[:space:]]*/ /g')
}
while IFS= read -r f; do
    guard "$f"
done < <(find "$repo/bin" "$repo/lib" "$repo/utils" -name '*.sh' -type f)
[ $fail -eq 0 ] && echo "  ok    every find -exec chmod/chown/chcon in bin/ lib/ utils/ skips links"
joined=$(joinLines "$src")

# --- behavior: run the snapin chmod walk against a planted link.
tmp=$(mktemp -d) || exit 1
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/snapins/a" "$tmp/outside"
echo secret > "$tmp/outside/target"
chmod 600 "$tmp/outside/target"
ln -s "$tmp/outside/target" "$tmp/snapins/a/x"
snapindir="$tmp/snapins"
PKI_client_cert_dir="$tmp/none-pki"
_snapinSslDir() { echo "$tmp/none-ssl"; }
error_log=/dev/null
cmd=$(printf '%s\n' "$joined" | grep -E 'find "\$snapindir".*-exec chmod 775' | head -1)
if [ -z "$cmd" ]; then
    echo "  FAIL  the snapin chmod walk was not found in $src"; fail=1
else
    eval "$cmd"
    mode=$(stat -c %a "$tmp/outside/target")
    if [ "$mode" = 600 ]; then
        echo "  ok    the snapin walk left a planted link's target at mode 600"
    else
        echo "  FAIL  the snapin walk changed a planted link's target to mode $mode"; fail=1
    fi
    dmode=$(stat -c %a "$tmp/snapins/a")
    [ "$dmode" = 775 ] && echo "  ok    the snapin walk still sets 775 on real entries" \
        || { echo "  FAIL  the snapin walk no longer sets 775 (got $dmode)"; fail=1; }
fi

# --- behavior: neither snapin walk enters the staging folder of a remote pick
# (#3089). The chown walk needs root, so it prints what it would change.
stage=$(sed -n "s/.*const SNAPIN_PICK_STAGE = '\(.*\)';/\1/p" "$repo/packages/web/src/Util/SyncPathRules.php")
mkdir -m 700 "$snapindir/${stage:?}"
echo part > "$snapindir/$stage/1.part"
chmod 600 "$snapindir/$stage/1.part"
eval "$cmd"
modes=$(stat -c %a "$snapindir/$stage" "$snapindir/$stage/1.part" | tr '\n' ' ')
[ "$modes" = "700 600 " ] && echo "  ok    the snapin chmod walk leaves the pick staging folder alone" \
    || { echo "  FAIL  the snapin chmod walk changed the pick staging folder ($modes)"; fail=1; }
walk=$(printf '%s\n' "$joined" | grep -E 'find "\$snapindir".*-exec chown ' | sed 's/-exec chown .*/-print/')
seen=$(eval "$walk")
case "$seen" in
    *"$stage"*) echo "  FAIL  the snapin chown walk enters the pick staging folder"; fail=1 ;;
    *"$snapindir/a"*) echo "  ok    the snapin chown walk leaves the pick staging folder alone" ;;
    *) echo "  FAIL  the snapin chown walk was not found in $src"; fail=1 ;;
esac
exit $fail
