#!/bin/bash
#
# Upgrade a REAL 1.5 database to this tree, through the real updater.
#
#   tests/upgrade-from-15-ci.test.sh
#
# WHY THIS EXISTS (GH-2000). schemaVersion.vValue is a COUNT of applied
# $this->schema elements, and 1.5 and 1.6 fill the same positions with
# different migrations. So a 1.5 server's count lands on a different 1.6
# step every time 1.5 adds one, and the updater skips every 1.6 step below
# it. 1.5.10.2518 arrived at 288: 1.6's CREATE TABLE fileDeleteQueue (287)
# was skipped and the first upgrade failed, and step 279's widening of
# users.uName was skipped and the column kept 1.5's 40 characters.
#
# Nothing else in CI could see that. tests/upgrade-rehearsal-ci.test.sh
# builds its starting database from THIS tree's steps [0, N), which is a 1.6
# database at N, never a 1.5 one. Only 1.5's own step array produces a 1.5
# database, and 1.5's steps call 1.5's classes, so they have to run inside a
# 1.5 tree.
#
# WHAT IT DOES, both halves the way bin/installfog.sh does them:
#
#   1. Takes packages/web and the installer's functions.sh from FROM_REF
#      (default origin/stable) with `git archive`.
#   2. Renders each tree's config from ITS OWN installer template -- the
#      `echo "<?php ... class Config ..."` block in lib/common/functions.sh --
#      so the config cannot drift from what a real install writes.
#   3. Serves the 1.5 tree with `php -S` and POSTs ?node=schema with the
#      install token. The database lands where a fresh 1.5 install lands.
#   4. Serves a copy of THIS tree the same way and POSTs again: the upgrade.
#   5. Fails on a failed or partial update, on a schema version short of
#      FOG_SCHEMA, or on any column or UNIQUE index whose shape differs from
#      commons/schema-expected.php (bin/upgrade-rehearsal.php shape).
#      It also installs this tree fresh into a second database and fails on
#      any globalSettings row the fresh install has and the upgrade does not,
#      on any seeded row that only one of the two has, and on any index of a
#      core table that the fresh install has and the upgrade does not.
#
# FROM_REF=origin/dev-branch rehearses the NEXT 1.5 release: a 1.5 schema
# change lands there first, so that leg goes red before the change reaches
# stable.
#
# SKIPS, LOUDLY, when there is no database, like the other DB-backed tests.
#
# Environment:
#   UP15_HOST   e.g. 127.0.0.1;port=3306   (required; else SKIP)
#   UP15_USER   default root
#   UP15_PASS   default empty
#   UP15_DB     default up15_ci_<pid> (dropped and recreated, dropped on exit)
#   FROM_REF    default the pin in tests/fixtures/upgrade-from-15-stable.ref
#
# Exit status 0 = pass or skip, 1 = fail.

set -u

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"

HOST="${UP15_HOST:-}"
if [[ -z $HOST ]]; then
    echo "upgrade from 1.5: SKIP (UP15_HOST not set; no database)"
    exit 0
fi
DBUSER="${UP15_USER:-root}"
DBPASS="${UP15_PASS:-}"
# A per-run default: two runs at once on one server must not share a database
# (#2532). CI sets UP15_DB itself, so it keeps its own name.
DB="${UP15_DB:-up15_ci_$$}"
# The default is the same pinned 1.5 commit CI passes. origin/stable is the
# 1.6 line now, so it has no 1.5 tree to upgrade from (#2896).
FROM_REF="${FROM_REF:-$(tr -d '[:space:]' < "$REPO/tests/fixtures/upgrade-from-15-stable.ref")}"

# The database is dropped first, so it must never be a real install's.
case $DB in
    fog|fog-1.5|fog-1.6)
        echo "upgrade from 1.5: FAIL -- refusing live database name '$DB'"
        exit 1
        ;;
esac

fail() { echo "  FAIL  $*"; exit 1; }

WORK="$(mktemp -d)" || exit 1
cleanup() {
    # Files the container wrote belong to its www-data; they are a+rwX here.
    rm -rf "$WORK" 2>/dev/null || true
    # A per-run name would otherwise leave two databases per run (#2532). sql
    # does not exist if the test failed before it was defined.
    if declare -F sql >/dev/null; then
        sql "DROP DATABASE IF EXISTS \`$DB\`" >/dev/null 2>&1 || true
        sql "DROP DATABASE IF EXISTS \`${DB}_fresh\`" >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

if ! git -C "$REPO" rev-parse --verify -q "$FROM_REF^{commit}" >/dev/null; then
    fail "$FROM_REF is not a commit here. Fetch it first (git fetch origin ${FROM_REF#origin/})."
fi
echo "upgrade from 1.5: $FROM_REF ($(git -C "$REPO" rev-parse --short "$FROM_REF")) -> this tree"

# var/log/web is what the installer creates: the 1.6 updater writes
# fog_schema_update_error.log there, outside the web tree.
mkdir -p "$WORK/src15" "$WORK/var/log/web"
git -C "$REPO" archive "$FROM_REF" packages/web lib/common/functions.sh | tar -x -C "$WORK/src15" \
    || fail "could not extract $FROM_REF"
cp -r "$REPO/packages/web" "$WORK/web16" || fail "could not copy this tree"
web15="$WORK/src15/packages/web"
web16="$WORK/web16"

# Run a PHP snippet against the server with the credential in the
# environment, never on a command line.
sql() {
    UP15_HOST="$HOST" UP15_USER="$DBUSER" UP15_PASS="$DBPASS" php -r '
        $pdo = new PDO("mysql:host=" . getenv("UP15_HOST"), getenv("UP15_USER"), getenv("UP15_PASS"));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $r = $pdo->query($argv[1]);
        if ($r && $r->columnCount()) { foreach ($r->fetchAll(PDO::FETCH_NUM) as $row) { echo implode("\t", $row), "\n"; } }
    ' "$1"
}
sql "DROP DATABASE IF EXISTS \`$DB\`" || fail "cannot reach the database server at $HOST"

# Render the installer's own config template from $1 (a functions.sh) into $2.
# The template is one bash double-quoted string, `echo "<?php ... }" > path`.
# It is evaluated with the variables an install would have set, and with the
# redirect replaced by our target.
render_config() {
    local functions=$1 target=$2 end start body
    # 1.5 and older 1.6 redirect to the path; writeFogConfig() redirects to "$dest".
    end=$(grep -n -E '^\}" > ("\$\{webdirdest\}/(lib/fog|commons)/config\.class\.php"|"\$dest")$' "$functions" | head -1 | cut -d: -f1)
    [[ -n $end ]] || fail "no config template end marker in $functions"
    start=$(head -n "$end" "$functions" | grep -n -E '^    echo "<\?php$' | tail -1 | cut -d: -f1)
    [[ -n $start ]] || fail "no config template start marker in $functions"
    body="$(sed -n "${start},$((end - 1))p" "$functions")"$'\n}"'
    grep -q 'class Config' <<<"$body" || fail "the block found in $functions is not the config template"
    # 1.5's installer names these one way and 1.6's another; both are set.
    local snmysqlhost="$HOST" mysqldbname="$DB" snmysqluser="$DBUSER"
    local DB_host="$HOST" DB_name="$DB" DB_user="$DBUSER"
    # writeFogConfig() derives this before the template body (#2998): the
    # database a main server names is DB_name; only a node's is DB_name_node.
    local confignodedb="$DB"
    local phpescsnmysqlpass="${DBPASS//\\/\\\\}"
    phpescsnmysqlpass="${phpescsnmysqlpass//\'/\\\'}"
    local installToken="$TOKEN" confighostip=127.0.0.1 snapindir=/opt/fog/snapins
    local interface=lo NET_interface=lo username=fogproject SVC_user=fogproject
    local password="" SVC_password="" webdirdest="${target%/*/*}"
    local storageLocation=/images STORAGE_image_share_path=/images
    local storageLocationCapture=/images/dev storageDefaultCidr=127.0.0.0/8
    local webroot=/fog/ WEB_root=/fog/ tftpdirdst=/tftpboot
    mkdir -p "$(dirname "$target")"
    # set +u: a template variable added later must render empty, as it would
    # for an install that never set it, not abort the gate.
    set +u
    eval "$body" > "$target" || fail "could not render $target"
    set -u
    php -l "$target" >/dev/null || fail "rendered $target is not valid PHP"
}

TOKEN="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
render_config "$WORK/src15/lib/common/functions.sh" "$web15/lib/fog/config.class.php"
render_config "$REPO/lib/common/functions.sh" "$web16/commons/config.class.php"
printf "<?php\ndefine('FOG_BASE_DIR', '%s/var');\n" "$WORK" > "$web16/commons/fogpaths.php"

# The web server. Apache with mod_php, as a real install runs it, and not
# `php -S` or php-cgi: 1.5 reads REQUEST_METHOD and QUERY_STRING through
# filter_input(INPUT_SERVER), which both of those leave NULL, so 1.5 never sees
# the POST and redirects it. 7.4 is the supported floor; mysqli and gettext are
# what both trees' extension checks require.
CT="${UP15_CONTAINER:-docker}"
command -v "$CT" >/dev/null || fail "no $CT to run the web server (set UP15_CONTAINER)"
IMAGE=fog-upgrade-from-15:php74
mkdir -p "$WORK/image"
# The base comes from mirror.gcr.io (Google's pull-through copy of Docker
# Hub's library images) first, then Docker Hub. Both throttle anonymous pulls
# from CI runners with 429: Docker Hub often, the mirror sometimes (fogproject
# #3000, 2026-12-16). So each attempt tries both, and three attempts back off.
# The build's own output is kept and printed only if every attempt fails.
built=
for wait in 0 20 60; do
    sleep "$wait"
    for base in mirror.gcr.io/library/php:7.4-apache docker.io/library/php:7.4-apache; do
        printf 'FROM %s\nRUN docker-php-ext-install pdo_mysql mysqli gettext >/dev/null\n' \
            "$base" > "$WORK/image/Containerfile"
        if "$CT" build -q -t "$IMAGE" -f "$WORK/image/Containerfile" "$WORK/image" \
            > "$WORK/image/build.log" 2>&1; then
            built=$base
            break 2
        fi
        echo "  base $base did not build; trying the next source"
    done
done
[ -n "$built" ] || { cat "$WORK/image/build.log"; fail "could not build the web server image"; }
echo "  web server image built from $built"
# Apache runs as www-data, and the 1.5 updater writes its error log into the
# tree, while the 1.6 one writes its logs under FOG_BASE_DIR.
chmod -R a+rwX "$WORK"

# Serve $1 at /fog/ and POST the schema deploy, the way the installer does.
# Prints the HTTP status. Host networking, so the database address in the
# config means the same thing inside the container as it does here.
deploy() {
    local root=$1 log=$2 port name code i
    port=$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')
    name="fog-upgrade-from-15-$$-$port"
    "$CT" run -d --rm --name "$name" --network host \
        -v "$root:/var/www/html/fog:Z" -v "$WORK/var:$WORK/var:Z" "$IMAGE" \
        sh -c "sed -i 's/^Listen 80\$/Listen $port/' /etc/apache2/ports.conf && exec apache2-foreground" \
        >/dev/null || fail "could not start the web server"
    for i in $(seq 1 60); do
        curl -s -o /dev/null "http://127.0.0.1:$port/" && break
        sleep 0.5
    done
    code=$(curl -s -o "$log.body" -w '%{http_code}' -X POST \
        -H "X-Fog-Install-Token: $TOKEN" -d 'schemaupdate=1' \
        "http://127.0.0.1:$port/fog/management/index.php?node=schema")
    "$CT" logs "$name" >"$log" 2>&1
    "$CT" stop -t 2 "$name" >/dev/null 2>&1
    echo "$code"
}

version() { sql "SELECT vValue FROM \`$DB\`.schemaVersion" 2>/dev/null | head -1; }
want15=$(awk -F'[(,)]' "/define\\('FOG_SCHEMA'/{gsub(/ /,\"\",\$3); print \$3; exit}" "$web15/lib/fog/system.class.php")
want16=$(awk -F'[(,)]' "/define\\('FOG_SCHEMA'/{gsub(/ /,\"\",\$3); print \$3; exit}" "$web16/src/Base/System.php")

# --- 1. a fresh 1.5 install ----------------------------------------------
code=$(deploy "$web15" "$WORK/deploy15.log")
got=$(version)
if [[ $code != 2* || -z $got ]]; then
    sed 's/^/        /' "$WORK/deploy15.log" "$WORK/deploy15.log.body" 2>/dev/null | tail -20
    fail "the 1.5 schema deploy answered HTTP $code and left schema '${got:-none}'"
fi
echo "  ok    1.5 install: schema $got (FOG_SCHEMA $want15)"

# --- 1b. real 1.5 data ------------------------------------------------------
# 1.5 wrote '' into multicastSessions.msAnon3 and msAnon4 (VARCHAR(250) NOT
# NULL). This 1.5 database sits past 1.6's step 268, so the reconciler does
# the msShutdown (ENUM) and msMaxwait (INT) renames, and under 1.6's strict
# sql_mode they fail with 1265 / 1292 unless it normalizes those rows first.
# INSERT IGNORE fills the other NOT NULL columns, which have no default.
# The rows belong to 1.5's seeded 'default' storage group: a session with no
# group is an orphan, and 1.6's foreign-key sweep deletes it before the
# values could be checked.
sql "INSERT IGNORE INTO \`$DB\`.multicastSessions (msAnon3, msAnon4, msNFSGroupID) VALUES
     ('', '', (SELECT MIN(ngID) FROM \`$DB\`.nfsGroups)),
     ('1', '30', (SELECT MIN(ngID) FROM \`$DB\`.nfsGroups))" \
    || fail "could not seed the 1.5 multicastSessions rows"
# INSERT IGNORE can insert nothing without an error, so count what landed,
# and only rows that carry a real storage group.
seeded=$(sql "SELECT COUNT(*) FROM \`$DB\`.multicastSessions m JOIN \`$DB\`.nfsGroups g ON m.msNFSGroupID = g.ngID")
[[ ${seeded:-0} -ge 2 ]] || fail "seeded ${seeded:-0} multicastSessions rows, expected 2"
echo "  ok    seeded 2 multicastSessions rows: ('','') and ('1','30') in msAnon3, msAnon4"

# --- 2. the upgrade --------------------------------------------------------
code=$(deploy "$web16" "$WORK/deploy16.log")
got=$(version)
# The updater writes this log as the web server's user with mode 0200, so it
# is read back through the container.
schemaerr="$WORK/var/log/web/fog_schema_update_error.log"
errlog() {
    "$CT" run --rm -v "$WORK/var:$WORK/var:Z" "$IMAGE" \
        sh -c 'cat "$1" 2>/dev/null' sh "$schemaerr" | sed 's/^/        /' | tail -40
}
if [[ $code != 2* ]]; then
    sed 's/^/        /' "$WORK/deploy16.log.body" 2>/dev/null | tail -20
    echo
    errlog
    fail "the upgrade answered HTTP $code and left schema ${got:-none}"
fi
if [[ -e $schemaerr ]]; then
    errlog
    fail "the upgrade answered HTTP $code but wrote fog_schema_update_error.log"
fi
[[ $got == "$want16" ]] || fail "the upgrade landed on schema $got, not FOG_SCHEMA $want16"
echo "  ok    upgrade: HTTP $code, schema $got, no update error"

# The rename must keep the data: the '' row becomes 0/0, the ('1','30') row
# stays 1/30. Read as strings, so it holds whether msShutdown is still ENUM or
# a later step has made it TINYINT.
rows=$(sql "SELECT msShutdown, msMaxwait FROM \`$DB\`.multicastSessions ORDER BY msID")
[[ -n $rows ]] || fail "multicastSessions is empty after the upgrade: the seeded rows were deleted"
row1=$(sed -n 1p <<<"$rows")
row2=$(sed -n 2p <<<"$rows")
[[ $row1 == $'0\t0' ]] || fail "multicastSessions row ('','') has msShutdown/msMaxwait '${row1//$'\t'/ / }', expected '0 / 0'"
[[ $row2 == $'1\t30' ]] || fail "multicastSessions row ('1','30') has msShutdown/msMaxwait '${row2//$'\t'/ / }', expected '1 / 30'"
echo "  ok    multicastSessions values survived the rename: 0/0 and 1/30"

# --- 3. the structure matches a fresh 1.6 install ---------------------------
cp -r "$REPO/packages/web" "$WORK/webshape"
printf "<?php\ndefine('FOG_BASE_DIR', '%s/var');\n" "$WORK" > "$WORK/webshape/commons/fogpaths.php"
R() { REHEARSAL_DB="$DB" php "$REPO/bin/upgrade-rehearsal.php" "$WORK/webshape" "$@" 2>&1 | grep -v '^PHP Warning'; }
R makeconfig --host="$HOST" --user="$DBUSER" --pass="$DBPASS" >/dev/null || fail "makeconfig did not write a lab config"
shape="$(R shape --db="$DB")"
n=$(sed -n 's/.*differences from the manifest: \([0-9]*\).*/\1/p' <<<"$shape")
[[ -n $n ]] || { echo "$shape" | sed 's/^/        /'; fail "the shape check did not run"; }
if [[ $n -ne 0 ]]; then
    echo "$shape" | sed 's/^/        /'
    fail "$n column(s) or UNIQUE index(es) differ from a fresh install"
fi
echo "  ok    structure matches commons/schema-expected.php"

# --- 4. every AUTO_INCREMENT a fresh install has ------------------------------
# shapeDrift() compares a column's type and nullability, not AUTO_INCREMENT,
# and a MODIFY that leaves it out drops it silently. The next INSERT that omits
# the id then fails with 1364. The manifest's CREATE statements declare it.
lost=$(UP15_HOST="$HOST" UP15_USER="$DBUSER" UP15_PASS="$DBPASS" UP15_DB="$DB" \
    php -r '
    $m = include $argv[1];
    $pdo = new PDO("mysql:host=" . getenv("UP15_HOST"), getenv("UP15_USER"), getenv("UP15_PASS"));
    $live = [];
    $q = $pdo->prepare("SELECT LOWER(TABLE_NAME), LOWER(COLUMN_NAME) FROM information_schema.COLUMNS"
        . " WHERE TABLE_SCHEMA = ? AND EXTRA LIKE \"%auto_increment%\"");
    $q->execute([getenv("UP15_DB")]);
    foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) { $live[$r[0] . "." . $r[1]] = true; }
    $tables = $pdo->prepare("SELECT LOWER(TABLE_NAME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?");
    $tables->execute([getenv("UP15_DB")]);
    $have = array_flip($tables->fetchAll(PDO::FETCH_COLUMN));
    foreach ((array)$m["tables"] as $t => $spec) {
        if (!isset($have[strtolower($t)])) { continue; }
        if (preg_match("/[(,]\\s*`([^`]+)` [^,]*AUTO_INCREMENT/i", (string)($spec["create"] ?? ""), $c)
            && !isset($live[strtolower($t) . "." . strtolower($c[1])])) {
            echo "$t.$c[1]\n";
        }
    }' "$REPO/packages/web/commons/schema-expected.php")
if [[ -n $lost ]]; then
    sed 's/^/        /' <<<"$lost"
    fail "column(s) that are AUTO_INCREMENT on a fresh install are not after the upgrade"
fi
echo "  ok    every AUTO_INCREMENT column a fresh install has"

# --- 5. every setting a fresh install has -------------------------------------
# The shape check above compares columns, not rows. A 1.6 step that INSERTs a
# globalSettings row at an index below the 1.5 count never runs on an upgrade,
# and the row is simply absent: the code falls back to a default, and FOG
# Settings has nothing to change. Forum 18303 hit it with FOG_SSH_PORT. So build
# a real fresh 1.6 install beside the upgraded one and compare the keys.
FRESH="${DB}_fresh"
sql "DROP DATABASE IF EXISTS \`$FRESH\`" || fail "could not drop $FRESH"
cp -r "$REPO/packages/web" "$WORK/webfresh" || fail "could not copy this tree"
DB="$FRESH" render_config "$REPO/lib/common/functions.sh" "$WORK/webfresh/commons/config.class.php"
printf "<?php\ndefine('FOG_BASE_DIR', '%s/var');\n" "$WORK" > "$WORK/webfresh/commons/fogpaths.php"
chmod -R a+rwX "$WORK/webfresh"
code=$(deploy "$WORK/webfresh" "$WORK/deployfresh.log")
freshver=$(sql "SELECT vValue FROM \`$FRESH\`.schemaVersion" 2>/dev/null | head -1)
if [[ $code != 2* || $freshver != "$want16" ]]; then
    sed 's/^/        /' "$WORK/deployfresh.log" "$WORK/deployfresh.log.body" 2>/dev/null | tail -20
    fail "the fresh 1.6 install answered HTTP $code and left schema '${freshver:-none}'"
fi
# set -e is off, so a failed query would leave $missing empty and pass. Check
# the exit status, and that the fresh install has rows to compare at all.
freshrows=$(sql "SELECT COUNT(*) FROM \`$FRESH\`.globalSettings") \
    || fail "could not count the fresh install's globalSettings"
[[ ${freshrows:-0} -gt 0 ]] || fail "the fresh install has no globalSettings rows to compare"
missing=$(sql "SELECT f.settingKey FROM \`$FRESH\`.globalSettings f
    LEFT JOIN \`$DB\`.globalSettings u ON u.settingKey = f.settingKey
    WHERE u.settingKey IS NULL ORDER BY f.settingKey") \
    || fail "could not compare globalSettings between the fresh and upgraded databases"
if [[ -n $missing ]]; then
    sed 's/^/        /' <<<"$missing"
    fail "globalSettings row(s) a fresh install has are missing after the upgrade (add them to Schema::_requiredRows())"
fi
echo "  ok    every globalSettings row a fresh install has"

# --- 6. every seeded row and every index a fresh install has -----------------
# Steps 264-288 never run on a 1.5 database, and two more things are lost
# besides the settings above (GH-2069). One is the rows those steps insert or
# delete. The other is a non-unique key: shapeDrift() reads UNIQUE keys only,
# so the shape check in section 3 cannot see one. So compare the two
# databases on both:
#   - the identity of each row FOG seeds, in both directions. A row the
#     upgrade lacks is a skipped INSERT; a row only the upgrade has is a
#     skipped DELETE.
#   - every (table, index) of a core table, meaning a table in
#     commons/schema-expected.php, that the fresh install has.
# Both comparisons fill one list, and fail() runs once after both, so one run
# names every gap of either kind. A failed query exits non-zero, so it cannot
# pass as an empty list.
gaps=$(UP15_HOST="$HOST" UP15_USER="$DBUSER" UP15_PASS="$DBPASS" \
    php -r '
    $m = include $argv[1];
    $fresh = $argv[2];
    $up = $argv[3];
    try {
        $pdo = new PDO("mysql:host=" . getenv("UP15_HOST"), getenv("UP15_USER"), getenv("UP15_PASS"));
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $gaps = [];
        $seeded = [
            ["os", "osID"],
            ["pxeMenu", "pxeName"],
            ["dmidecodeKeys", "dkName"],
            ["taskTypes", "ttID"],
            ["taskStates", "tsID"],
        ];
        foreach ($seeded as list($t, $c)) {
            $f = $pdo->query("SELECT DISTINCT `$c` FROM `$fresh`.`$t`")->fetchAll(PDO::FETCH_COLUMN);
            $u = $pdo->query("SELECT DISTINCT `$c` FROM `$up`.`$t`")->fetchAll(PDO::FETCH_COLUMN);
            if (!$f) {
                $gaps[] = "the fresh install has no $t rows to compare";
            }
            foreach (array_diff($f, $u) as $v) {
                $gaps[] = "row missing after the upgrade: $t.$c = $v";
            }
            foreach (array_diff($u, $f) as $v) {
                $gaps[] = "row a fresh install does not have: $t.$c = $v";
            }
        }
        // fogproject#2083: each os row carries its family, and an upgrade
        // must reach the same family per osID as a fresh install. A row only
        // one side has is already named by the seeded comparison above.
        $f = $pdo->query("SELECT `osID`, `osFamily` FROM `$fresh`.`os`")->fetchAll(PDO::FETCH_KEY_PAIR);
        $u = $pdo->query("SELECT `osID`, `osFamily` FROM `$up`.`os`")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($f as $id => $fam) {
            if (isset($u[$id]) && $u[$id] !== $fam) {
                $gaps[] = "os.osFamily differs after the upgrade: osID $id is $u[$id], a fresh install has $fam";
            }
        }
        $q = $pdo->prepare("SELECT DISTINCT TABLE_NAME, INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ?");
        $idx = [];
        foreach (["fresh" => $fresh, "up" => $up] as $side => $db) {
            $q->execute([$db]);
            foreach ($q->fetchAll(PDO::FETCH_NUM) as $r) {
                $idx[$side][strtolower($r[0])][strtolower($r[1])] = "$r[0].$r[1]";
            }
        }
        if (empty($idx["fresh"])) {
            $gaps[] = "the fresh install has no indexes to compare";
        }
        foreach (array_keys((array)$m["tables"]) as $t) {
            foreach ($idx["fresh"][strtolower($t)] ?? [] as $k => $name) {
                if (!isset($idx["up"][strtolower($t)][$k])) {
                    $gaps[] = "index missing after the upgrade: $name";
                }
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    echo implode("\n", $gaps);
    ' "$REPO/packages/web/commons/schema-expected.php" "$FRESH" "$DB") \
    || fail "could not compare seeded rows and indexes between the fresh and upgraded databases"
if [[ -n $gaps ]]; then
    sed 's/^/        /' <<<"$gaps"
    fail "$(grep -c . <<<"$gaps") seeded row(s) or index(es) above differ from a fresh install"
fi
echo "  ok    every seeded row and every index a fresh install has"

# --- 7. every named schema step, in the ledger (#2894) ------------------------
# A named step never moves schemaVersion, so the version check in section 3
# cannot see one that did not run. The ledger is the record: both the upgraded
# database and the fresh one must hold the ledger table, and an ID for every
# step this tree carries. The IDs are read as text, as the installer reads
# them (schemaNamedIdsFromText in lib/common/functions.sh): a step is an
# `'id' => '...'` line of its own.
# The whole of functions.sh is not sourced: it has side effects. The three
# ID functions are taken from it as text, so the pattern is the installer's.
eval "$(sed -n '/^isSchemaNamedId() {/,/^}/p;/^schemaNamedIdFilter() {/,/^}/p;/^schemaNamedIdsFromText() {/,/^}/p' \
    "$REPO/lib/common/functions.sh")"
# A renamed or reshaped function would leave nothing defined, `named` empty,
# and the ledger check passing on "0 known". Refuse that instead.
declare -F isSchemaNamedId schemaNamedIdFilter schemaNamedIdsFromText >/dev/null \
    || fail "could not load the named step ID functions from lib/common/functions.sh"
# The frozen file and the steps directory, one file per step (#3193).
named=$(cat "$REPO/packages/web/commons/schema-named.php" \
    "$REPO"/packages/web/commons/schema-named/*.php 2>/dev/null | schemaNamedIdsFromText)
for side in "$DB" "$FRESH"; do
    have=$(sql "SHOW TABLES FROM \`$side\` LIKE 'schemaNamedSteps'") \
        || fail "could not look for the named step ledger in $side"
    [[ -n $have ]] || fail "$side has no schemaNamedSteps table: the updater did not reach the named steps"
    recorded=$(sql "SELECT snsID FROM \`$side\`.schemaNamedSteps") \
        || fail "could not read the named step ledger in $side"
    for id in $named; do
        grep -qxF -- "$id" <<<"$recorded" \
            || fail "named step $id is not recorded in $side"
    done
done
echo "  ok    the named step ledger exists, and holds every named step ($(grep -c . <<<"$named") known)"
sql "DROP DATABASE IF EXISTS \`$FRESH\`" >/dev/null 2>&1 || true
echo
echo "  upgrade from $FROM_REF: pass"
exit 0
