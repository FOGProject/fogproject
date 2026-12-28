#!/bin/bash
# An update must leave no FOG service on the code of the older release.
#
# startInitScript() leaves a running service alone, so every install path has
# to stop the services before it replaces the web root:
#   1. a storage node, in the [Ss]) branch of installfog.sh;
#   2. a full server with its own database, in configureMySql();
#   3. a full server with an external database, before the early return there.
set -u
root=$(cd "$(dirname "$0")/.." && pwd)
fail=0
check() {
    if [ "$2" = yes ]; then
        echo "ok   $1"
    else
        echo "FAIL $1"
        fail=1
    fi
}

# 1. The node branch: from checkDatabaseConnection to configureFOGService.
node=$(awk '
    /^ *\[Ss\]\)$/ { body = ""; in_node = 1; next }
    in_node { sub(/^ +/, ""); if ($0 !~ /^#/) body = body $0 " " }
    in_node && /^ *configureFOGService$/ && !out { out = body }
    in_node && /^ *;;$/ { in_node = 0 }
    END { print out }
' "$root/bin/installfog.sh")
r=no
case $node in
    *stopInitScript*configureMinHttpd*installFOGServices*configureFOGService*) r=yes ;;
esac
check "a storage node stops the services before the web root changes" "$r"

# 2 and 3. configureMySql() itself, with every command it could reach stubbed.
eval "$(awk '/^configureMySql\(\) \{/ { p = 1 } p { print } p && /^\}/ { exit }' "$root/lib/common/functions.sh")"
work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT
error_log="$work/log"
dots() { :; }
stopInitScript() { echo stopped >>"$work/calls"; }
fakeclient() { return 0; }
detectMysqlSslOption() { return 1; }
sqlclient=fakeclient
DB_external=yes DB_host=db.example DB_user=u DB_password='' DB_name=fog
fogprogramdir="$work"
: >"$work/calls"
configureMySql >/dev/null 2>&1
r=no
[ "$(cat "$work/calls")" = stopped ] && r=yes
check "a server with an external database stops the services" "$r"

n=$(awk '/^configureMySql\(\) \{/ { p = 1 } p && /^ *stopInitScript$/ { n++ } p && /^\}/ { print n + 0; exit }' "$root/lib/common/functions.sh")
r=no
[ "$n" = 2 ] && r=yes
check "configureMySql() stops the services on both of its paths" "$r"

exit "$fail"
