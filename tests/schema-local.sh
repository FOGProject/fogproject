#!/bin/sh
# Run the CI schema leg locally, against each database image in turn.
#
# Usage: sh tests/schema-local.sh [image ...]
# Default images: mariadb:10.5.29 mariadb:11.8 mysql:8.0.13
#
# WHY. A pull request gates only on `schema on mariadb:10.5`. The other
# database legs run nightly, so they fail after the merge. Run this before you
# open a pull request that touches the schema or a database test.
#
# It mirrors the `schema` job of fog-workflows
# .github/workflows/fogproject-tests.yml: a throwaway server with the datadir
# on tmpfs and --skip-log-bin, an empty root password, tests/schema-executes
# against a DSN with no dbname, then every other FOG_TEST_DSN test against the
# database `fogcitests` (walks first, through tests/run-all.sh).
#
# It is not named *.test.sh, so tests/run-all.sh never runs it.
# It touches no standing database container and no fixed port: each server
# publishes a random port on 127.0.0.1.
#
# STAMP. When every image passes and the tracked tree is clean, it writes
# `<tree hash> <images>` to `<git dir>/schema-local.pass`. A pre-push check
# reads that file. A dirty tree runs the tests but writes no stamp. A failed
# run removes any old stamp.
#
# Exit: 0 all legs passed, 1 a leg failed, 2 podman is missing.

command -v podman >/dev/null 2>&1 || { echo "podman is not installed" >&2; exit 2; }

root=$(cd "$(dirname "$0")/.." && pwd) || exit 1
cd "$root" || exit 1
[ "$#" -gt 0 ] || set -- mariadb:10.5.29 mariadb:11.8 mysql:8.0.13

logdir=$(mktemp -d "${TMPDIR:-/tmp}/fog-schema-local.XXXXXX") || exit 1
cname=
cleanup() {
    [ -n "$cname" ] && podman rm -f "$cname" >/dev/null 2>&1
    rm -rf "$logdir"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

# The DB-backed contract tests need opis/json-schema from require-dev.
if [ ! -f vendor/autoload.php ] && grep -q '"require-dev"' composer.json 2>/dev/null; then
    if command -v composer >/dev/null 2>&1; then
        composer install --no-interaction --no-progress --prefer-dist >&2 || exit 1
    else
        echo "composer is missing: the contract walks need vendor/" >&2
    fi
fi

# Run one image. Returns 0 pass, 1 fail. Output goes to the log file.
run_leg() {
    image=$1
    log=$2
    cname="fog-schema-local-$$-$3"
    # The same two sources CI tries: the mirror, then Docker Hub.
    src=
    for s in "mirror.gcr.io/library/$image" "docker.io/library/$image"; do
        if podman pull -q "$s" >/dev/null 2>&1; then src=$s; break; fi
    done
    [ -n "$src" ] || { echo "could not pull $image" >"$log"; return 1; }
    podman run -d --rm --name "$cname" -p 127.0.0.1::3306 --tmpfs /var/lib/mysql \
        -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=yes -e MYSQL_ALLOW_EMPTY_PASSWORD=yes \
        "$src" --skip-log-bin >/dev/null 2>"$log" || return 1
    port=$(podman port "$cname" 3306/tcp | sed 's/.*://' | head -n 1)
    [ -n "$port" ] || { echo "no published port" >>"$log"; return 1; }
    dsn="mysql:host=127.0.0.1;port=$port"
    export FOG_TEST_USER=root FOG_TEST_PASS=
    # Connect the way the tests will: ping answers before mysql:8.0 is ready.
    up=
    for i in $(seq 1 90); do
        if php -r 'new PDO($argv[1], "root", "");' "$dsn" 2>/dev/null; then up=1; break; fi
        sleep 1
    done
    [ -n "$up" ] || { echo "server never accepted a connection" >>"$log"; return 1; }

    fail=0
    if [ -f tests/schema-executes.test.php ]; then
        echo "== schema-executes" >>"$log"
        FOG_TEST_DSN=$dsn php tests/schema-executes.test.php >>"$log" 2>&1 || fail=1
    fi
    php -r '$p = new PDO($argv[1], "root", "");
            $p->exec("CREATE DATABASE IF NOT EXISTS `fogcitests`");' "$dsn" || fail=1
    export FOG_TEST_DSN="$dsn;dbname=fogcitests"
    # Walks first: they are the slowest, so they start at once.
    walks=$(ls tests/openapi-contract-*.test.php 2>/dev/null | xargs -r grep -l FOG_TEST_DSN || true)
    rest=$(grep -l FOG_TEST_DSN tests/*.test.php | grep -v schema-executes | grep -vxF "$walks" || true)
    if [ -z "$walks$rest" ]; then
        echo "No test names FOG_TEST_DSN." >>"$log"
        fail=1
    else
        # Unquoted on purpose: one argument per path.
        # shellcheck disable=SC2086
        sh tests/run-all.sh $walks $rest >>"$log" 2>&1 || fail=1
    fi
    unset FOG_TEST_DSN
    return $fail
}

status=0
n=0
for image in "$@"; do
    n=$((n + 1))
    start=$(date +%s)
    if run_leg "$image" "$logdir/$n.log" "$n"; then
        result=PASS
    else
        result=FAIL
        status=1
        echo "---- $image: last 40 lines of its log" >&2
        tail -n 40 "$logdir/$n.log" >&2
    fi
    podman rm -f "$cname" >/dev/null 2>&1
    cname=
    echo "$result $image ($(($(date +%s) - start))s)"
done

# The stamp. Tests ran against the working tree, so it counts only when the
# tracked tree equals HEAD.
gitdir=$(git rev-parse --absolute-git-dir 2>/dev/null)
if [ -n "$gitdir" ]; then
    stamp="$gitdir/schema-local.pass"
    if [ "$status" -ne 0 ]; then
        rm -f "$stamp"
    elif git diff --quiet HEAD && git diff --cached --quiet; then
        echo "$(git rev-parse 'HEAD^{tree}') $*" >"$stamp"
        echo "stamped $stamp"
    else
        echo "not stamped: uncommitted changes"
    fi
fi
exit $status
