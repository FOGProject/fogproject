<?php
/**
 * The checked-in schema must actually EXECUTE on the oldest server FOG supports.
 *
 * tests/schema-portable-collation.test.php is textual: it reads the two schema
 * files and rejects a collation name outside a portable allowlist. That catches
 * the shape of GH-1147, but only the shape. It cannot catch a statement that is
 * well-formed, names nothing unusual, and still will not run on MariaDB 10.5 --
 * and it cannot see what the schema RESOLVES to once a server has applied its
 * own defaults, which is the whole of GH-1152.
 *
 * Nothing in CI has ever run this schema against a database. Four reasons, all
 * of them still true when this was written:
 *
 *   1. fog-workflows' fogproject-tests.yml runs this suite on a PHP matrix with
 *      no database at all.
 *   2. schema-portable-collation.test.php is textual BY DESIGN -- its docblock
 *      says commons/schema.php "calls self::$DB->query() at file scope and
 *      cannot be included without a database".
 *   3. run_all_distros.yml is workflow_dispatch only, so distro installs never
 *      fire on a pull request.
 *   4. reusable_distro_workflow.yml hardcoded `git clone -b dev-branch`, so even
 *      a manual dispatch never installed the 1.6 schema.
 *
 * GH-1147's own commit message states the problem this closes: "this cannot be
 * caught by the person introducing it: on the generating server every one of
 * these statements is valid." Only an older server ever sees the failure. This
 * test is how an older server gets to see it.
 *
 * WHAT IT DOES
 *
 * Two independent scratch databases, because they model two different things
 * that reach a server by different routes:
 *
 *   DB 1 -- replays commons/schema.php's indexed steps in order. This is the
 *           FRESH INSTALL path: SchemaUpdaterPage::update() slices the step
 *           array from self::$mySchema, which is 0 on a new database, so a
 *           fresh install really does execute every step from the beginning.
 *
 *   DB 2 -- executes the `create` strings from commons/schema-expected.php into
 *           an EMPTY database. This is the RECONCILER path
 *           (SchemaReconciler::plan()). It gets its own database deliberately:
 *           run against DB 1 every table already exists, so `CREATE TABLE IF
 *           NOT EXISTS` may short-circuit and the collation names would never
 *           be resolved by the server at all. An empty database forces every
 *           one of them to be executed for real.
 *
 * Each database is then asserted on twice:
 *
 * SQL_MODE, and why this test is deliberately STRICTER than FOG's runtime.
 *
 * PDODB::_connect() issues `SET SESSION sql_mode=''` on every connection, so
 * every statement FOG itself runs -- the schema updater included -- executes
 * with all server-side validation switched off. This test connects with a
 * plain PDO and inherits whatever the server's own sql_mode is, which on
 * stock MySQL 8.0 and stock MariaDB 10.5+ is a strict one.
 *
 * That gap is deliberate and worth keeping: a statement that only executes
 * because validation was disabled is a latent dependency on FOG continuing
 * to disable it, and this is the only place that can see such a statement.
 *
 * But it means a failure here is NOT automatically an outage. Check whether
 * the statement also fails with sql_mode cleared before calling it one.
 * GH-1243 was reported as "FOG cannot be installed on MySQL 8.0" on the
 * strength of a failure here, and that was wrong: with sql_mode cleared, as
 * FOG really runs, MySQL 8.0 accepts it. The DDL was still worth fixing; the
 * severity was not what this test appeared to say. See GH-1245.
 *
 *   (a) every statement executed. This is the GH-1147 class -- an unknown
 *       collation, or any other DDL the target server cannot run.
 *   (b) every resulting table shares one collation. This is GH-1152. On a
 *       server below MariaDB 11.4 this passes; on 11.4+ it is expected to fail
 *       until the collation decision in GH-1152 lands, which is why the 11.4
 *       leg of the CI matrix is continue-on-error rather than blocking.
 *   (c) every data statement in schema.php (INSERT, UPDATE, DELETE) parses.
 *       The server prepares each one and runs nothing, and only a syntax
 *       error (1064) fails. A syntax error does not depend on sql_mode: it
 *       is an outage, the upgrade stops at that step. #2429 shipped one.
 *
 * HOW commons/schema.php IS LOADED
 *
 * tests/lib/fog-schema-collector.php, which carries the shim that gives
 * schema.php the context SchemaUpdaterPage::update() would -- $this->schema[],
 * self::$DB, self::getClass() -- and discovers its constants and classes rather
 * than listing them. It lived here until tests/schema-upgrade-replay.test.php
 * needed the same step array; there is one copy on purpose, because two
 * hand-kept descriptions of the schema drifting apart is the failure both of
 * these tests exist to catch.
 *
 * Every statement goes through SchemaReconciler::portableDdl() for the server
 * under test before it runs, as FOG's own runners (SchemaUpdaterPage and
 * SchemaReconciler::manifest()) do. The schema is written for MariaDB; MySQL
 * 8.0.13+ needs a TEXT/BLOB default in the expression form, and has no
 * ADD COLUMN ... IF NOT EXISTS.
 *
 * The 8 closure steps are NOT executed. They are data migrations that need the
 * full application, and they emit no DDL. That is a real limit of this test,
 * stated rather than hidden: it covers the schema's structure, and that its
 * data statements parse, not what those statements do.
 *
 * SKIPPING
 *
 * With no FOG_TEST_DSN this prints SKIP and exits 0, so `sh tests/run-all.sh`
 * on a machine with no database still reports a green suite. That is the same
 * convention secureboot-authvars.test.sh uses when efitools is absent, and
 * run-all.sh counts a skip as a pass.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-executes.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

$root = dirname(__DIR__) . '/packages/web';
$schemaFile = $root . '/commons/schema.php';
$manifestFile = $root . '/commons/schema-expected.php';

$dsn = getenv('FOG_TEST_DSN');
if ($dsn === false || $dsn === '') {
    echo "SKIP  no FOG_TEST_DSN set; schema execution not checked\n";
    exit(0);
}

if (!in_array('mysql', \PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

foreach ([$schemaFile, $manifestFile] as $path) {
    if (!is_readable($path)) {
        fwrite(STDERR, "FAIL: cannot read $path\n");
        exit(1);
    }
}

$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$user = ($user === false) ? 'root' : $user;
$pass = ($pass === false) ? '' : $pass;

// Per-run names (#2532).
$stepDb = 'fog_schema_steps_test_' . getmypid();
$manifestDb = 'fog_schema_manifest_test_' . getmypid();

// Boots FOG's autoloader so SchemaReconciler::portableDdl() can be called. It
// runs BEFORE the collector on purpose: the collector defines every constant
// schema.php names as '' when unset, and an empty BASEPATH breaks the
// autoloader. boot() defines FOG_SCHEMA as 0, so the PHP_INT_MAX passed to
// fogCollectSchemaSteps() below is ignored (that function only defines it when
// unset). That is safe: see the FOG_SCHEMA comment further down.
require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('schema-executes');

// Load the one real class this test needs, then unregister EVERY autoloader
// (boot()'s FOG autoloader is the only one registered at this point). The
// collector below stubs every FOG class schema.php names, and a live real
// autoloader would win over those stubs. Unregistering is safe because
// SchemaReconciler and its parents are already loaded, and portableDdl() is
// pure, so it loads nothing further.
class_exists(\FOG\Db\SchemaReconciler::class, true);
foreach (spl_autoload_functions() as $loader) {
    spl_autoload_unregister($loader);
}

require __DIR__ . '/lib/fog-schema-collector.php';

// FOG_SCHEMA is not the real constant (it is 0 from boot(); PHP_INT_MAX is
// requested but loses, see above) because this test executes DDL and does not
// care what the version gate says. schema.php's one use of it, step 29's
// `FOG_SCHEMA < $tmpSchema->get('value')`, is false either way: the stub's
// get() returns 0, and neither 0 < 0 nor PHP_INT_MAX < 0 is true.
// tests/schema-upgrade-replay.test.php passes the real value, which is where
// the constant is the subject rather than a dependency.
$steps = fogCollectSchemaSteps($schemaFile, $stepDb, PHP_INT_MAX);

$stepDdl = [];
// The INSERT, UPDATE and DELETE strings. They are not executed: what they do
// depends on the rows a real server holds. They are PREPARED below, which
// makes the server parse each one, so a statement that is not valid SQL
// fails here instead of in the first upgrade that reaches it.
$stepDml = [];
$closures = 0;
foreach ($steps as $updates) {
    foreach ((array)$updates as $update) {
        if (!$update) {
            continue;
        }
        if (is_string($update)) {
            // RENAME is DDL and it is load-bearing. schema.php performs the
            // table-rebuild dance three times -- groupMembers, globalSettings
            // and users -- as CREATE `x_new` / INSERT / DROP `x` / RENAME
            // `x_new` TO `x`. Omitting RENAME executed the DROP and not the
            // rename, so all three tables vanished mid-replay and every later
            // ALTER against them failed 1146. That was 8 of the 12 failures
            // this test was reporting, and none of them were the schema's.
            if (preg_match('/^\s*(CREATE|ALTER|DROP|RENAME)/i', $update)) {
                $stepDdl[] = $update;
            } else {
                $stepDml[] = $update;
            }
            continue;
        }
        if (is_callable($update)) {
            $closures++;
        }
    }
}

$manifest = include $manifestFile;
// ['tables'], not the top level: the manifest is ['renames' => …,
// 'tables' => …], so walking it directly finds no 'create' anywhere and
// collects nothing. This half of the file had therefore never run -- with a
// DSN set it failed on the "expected both to be non-empty" guard below, and
// the guard was doing its job; nobody had a DSN.
$manifestDdl = [];
foreach ((array)($manifest['tables'] ?? []) as $table => $spec) {
    if (!empty($spec['create'])) {
        $manifestDdl[] = $spec['create'];
    }
}

if (!$stepDdl || !$manifestDdl) {
    fwrite(
        STDERR,
        sprintf(
            "FAIL: collected %d step statements and %d manifest statements;"
            . " expected both to be non-empty.\n",
            count($stepDdl),
            count($manifestDdl)
        )
    );
    exit(1);
}


/**
 * The "this is already how we want it" error codes, read from the production
 * code that defines them.
 *
 * Both real paths tolerate a set of errors that mean the target state is
 * already reached: SchemaUpdaterPage::update() has a local $skiperrs, and
 * SchemaReconciler has a private static $_skiperrs whose docblock says it
 * "mirrors the updater's own tolerance list". Replaying decades of migrations
 * against a schema whose step 0 has since been updated to the end state HITS
 * those codes by design -- `ALTER TABLE groups ADD COLUMN groupInit` is 1060
 * on a fresh database because step 0 now creates the column outright.
 *
 * They are PARSED rather than copied. A hardcoded third copy would be one
 * more thing to drift, and drift is what this whole test exists to catch; a
 * copy that fell behind would make the test either reject valid schemas or
 * accept broken ones, silently, and the test would be the last place anyone
 * looked. Failing loudly when the list cannot be found is deliberate for the
 * same reason -- a tolerance list that quietly reads as empty turns every
 * fresh-install replay red, and one that quietly reads as everything turns
 * this test into decoration.
 *
 * @param string $file    file to read
 * @param string $varname variable name, without the sigil
 *
 * @return array list of integer error codes
 */
function fogParseSkipErrs($file, $varname)
{
    if (!is_readable($file)) {
        fwrite(STDERR, "FAIL: cannot read $file to learn the tolerated errors.\n");
        exit(1);
    }
    $src = file_get_contents($file);
    if (!preg_match('/\$' . preg_quote($varname, '/') . '\s*=\s*\[(.*?)\]\s*;/s', $src, $m)) {
        fwrite(
            STDERR,
            "FAIL: no \$$varname list found in $file.\n"
            . "  This test mirrors the tolerance the real updater applies; if\n"
            . "  that list moved or was renamed, point this at the new one --\n"
            . "  do not hardcode a copy here.\n"
        );
        exit(1);
    }
    preg_match_all('/\b(\d{4})\b/', $m[1], $codes);
    $out = array_map('intval', $codes[1]);
    if (!$out) {
        fwrite(STDERR, "FAIL: \$$varname in $file parsed as empty.\n");
        exit(1);
    }
    sort($out);
    return $out;
}

$updaterSkip = fogParseSkipErrs(
    $root . '/src/Pages/SchemaUpdaterPage.php',
    'skiperrs'
);
$reconcilerSkip = fogParseSkipErrs(
    $root . '/src/Db/SchemaReconciler.php',
    '_skiperrs'
);

// The reconciler's docblock claims it mirrors the updater's list. Two hand-kept
// copies of one constant is exactly the drift this test is for, so the claim is
// checked rather than trusted -- and it is checked HERE, where a database is
// already in hand, rather than being someone's job to remember.
if ($updaterSkip !== $reconcilerSkip) {
    fwrite(
        STDERR,
        "FAIL: the two tolerance lists have drifted apart.\n"
        . '  SchemaUpdaterPage::update()  $skiperrs:  ' . implode(', ', $updaterSkip) . "\n"
        . '  SchemaReconciler            $_skiperrs:  ' . implode(', ', $reconcilerSkip) . "\n\n"
        . "  SchemaReconciler's docblock says it mirrors the updater's list.\n"
        . "  One of the two paths now tolerates something the other does not,\n"
        . "  so the same statement can succeed on a fresh install and fail a\n"
        . "  reconcile, or the reverse.\n"
    );
    exit(1);
}

try {
    $pdo = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
} catch (\PDOException $e) {
    fwrite(STDERR, 'FAIL: cannot connect with FOG_TEST_DSN: ' . $e->getMessage() . "\n");
    exit(1);
}

$server = $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);

// This test needs to build two scratch databases from nothing, so it needs a
// user that may CREATE DATABASE -- which a FOG service account deliberately
// is not: fogmaster holds ALL PRIVILEGES on its own database and nothing
// above it. Probed once here rather than letting the first CREATE throw an
// uncaught PDOException mid-run, which reads as a broken test rather than an
// unsuitable account. Same shape as the no-DSN skip above.
try {
    $pdo->exec(sprintf('CREATE DATABASE IF NOT EXISTS `%s`', $stepDb));
    $pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $stepDb));
} catch (\PDOException $e) {
    printf(
        "SKIP  %s may not CREATE DATABASE; schema execution not checked\n",
        false === $user ? 'root' : $user
    );
    FogTestHarness::verdict(0);
}

/**
 * Run a list of statements into a freshly created database.
 *
 * @param \PDO   $pdo        open connection
 * @param string $database   scratch database name, dropped and recreated
 * @param array  $statements statements to execute in order
 * @param array  $tolerated  MySQL error numbers that mean "already so"
 *
 * @return array list of ['sql' => string, 'error' => string] for each failure
 */
function fogRunInto($pdo, $database, array $statements, array $tolerated = [])
{
    $pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
    $pdo->exec(sprintf('CREATE DATABASE `%s`', $database));
    $pdo->exec(sprintf('USE `%s`', $database));

    // The version of THIS connection's server, as FOG's own runners read it.
    $version = (string)$pdo->query('SELECT VERSION()')->fetchColumn();

    $failures = [];
    foreach ($statements as $sql) {
        // The replay creates its own database in step 0; that statement names
        // DATABASE_NAME, which is this scratch database, so it is harmless --
        // but a stray CREATE DATABASE for anything else is not, and neither is
        // a USE that would move us off the scratch schema.
        if (preg_match('/^\s*CREATE\s+DATABASE/i', $sql)) {
            continue;
        }
        $sql = \FOG\Db\SchemaReconciler::portableDdl($sql, $version);
        try {
            $pdo->exec($sql);
        } catch (\PDOException $e) {
            // The driver-specific code, not the SQLSTATE: $skiperrs is a list
            // of MySQL error numbers, and errorInfo[1] is where PDO puts them.
            $code = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
            if (in_array($code, $tolerated, true)) {
                continue;
            }
            $failures[] = [
                'sql' => preg_replace('/\s+/', ' ', substr($sql, 0, 220)),
                'error' => $e->getMessage(),
            ];
        }
    }
    return $failures;
}

/**
 * Distinct table collations present in a database.
 *
 * @param \PDO   $pdo      open connection
 * @param string $database schema to inspect
 *
 * @return array collation name => table count
 */
function fogCollations($pdo, $database)
{
    $stmt = $pdo->prepare(
        'SELECT TABLE_COLLATION, COUNT(*) AS n FROM information_schema.TABLES'
        . ' WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = \'BASE TABLE\''
        . ' GROUP BY TABLE_COLLATION ORDER BY n DESC'
    );
    $stmt->execute([$database]);
    $out = [];
    foreach ($stmt->fetchAll(\PDO::FETCH_NUM) as $row) {
        $out[(string)$row[0]] = (int)$row[1];
    }
    return $out;
}

$problems = [];
$report = [];

// Each pass carries the tolerance its own real path applies. They are equal
// today -- checked above -- but they are read separately so that if one path
// ever legitimately diverges, each half of this test still models the path it
// is named after rather than whichever list happened to be picked.
foreach ([
    [
        'label' => 'schema.php steps (fresh install path)',
        'db' => $stepDb,
        'sql' => $stepDdl,
        'skip' => $updaterSkip,
    ],
    [
        'label' => 'schema-expected.php (reconciler path)',
        'db' => $manifestDb,
        'sql' => $manifestDdl,
        'skip' => $reconcilerSkip,
    ],
] as $pass) {
    $failures = fogRunInto($pdo, $pass['db'], $pass['sql'], $pass['skip']);
    $collations = fogCollations($pdo, $pass['db']);

    $report[] = sprintf(
        '  %-38s %3d statements, %2d tables, %d collation(s)',
        $pass['label'],
        count($pass['sql']),
        array_sum($collations),
        count($collations)
    );

    if ($failures) {
        $lines = [];
        foreach (array_slice($failures, 0, 5) as $f) {
            $lines[] = '      ' . $f['error'] . "\n        " . $f['sql'];
        }
        $problems[] = sprintf(
            "  %d of %d statements failed on %s (%s):\n%s%s",
            count($failures),
            count($pass['sql']),
            $pass['label'],
            $server,
            implode("\n", $lines),
            count($failures) > 5 ? sprintf("\n      ... and %d more\n", count($failures) - 5) : "\n"
        );
    }

    if (count($collations) > 1) {
        $parts = [];
        foreach ($collations as $name => $n) {
            $parts[] = sprintf('%s (%d table%s)', $name, $n, $n === 1 ? '' : 's');
        }
        $problems[] = sprintf(
            "  %s resolved to MORE THAN ONE collation on %s:\n      %s\n",
            $pass['label'],
            $server,
            implode("\n      ", $parts)
        );
    }
}

// Every data statement must at least parse. A server-side prepare parses the
// statement and runs nothing. Only a syntax error (1064) fails: a statement
// may name a table or column a later step drops or renames, so a prepare
// against the end state can fail for a reason that is no fault of the step.
// #2429: an apostrophe in a setting's description ended the string literal,
// and only the CI upgrade from stable saw it.
$pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$pdo->exec(sprintf('USE `%s`', $stepDb));
$unparsed = [];
foreach ($stepDml as $sql) {
    try {
        $pdo->prepare($sql);
    } catch (\PDOException $e) {
        // 1064 is the server's syntax error. No server code at all means PDO
        // refused the text before the server saw it -- a stray quote can
        // leave a `?` and a `:name` outside quotes (HY093) -- which is the
        // same broken statement, caught one layer earlier.
        $code = (int)($e->errorInfo[1] ?? 0);
        if (1064 === $code || 0 === $code) {
            $unparsed[] = '      ' . $e->getMessage() . "\n        " . substr($sql, 0, 200);
        }
    }
}
$report[] = sprintf('  %-38s %3d statements prepared', 'schema.php data statements', count($stepDml));
if ($unparsed) {
    $problems[] = sprintf(
        "  %d data statement(s) in schema.php are not valid SQL on %s.\n"
        . "  A syntax error does not depend on sql_mode: the upgrade stops at\n"
        . "  this step on every server.\n%s%s",
        count($unparsed),
        $server,
        implode("\n", array_slice($unparsed, 0, 5)),
        count($unparsed) > 5 ? sprintf("\n      ... and %d more\n", count($unparsed) - 5) : "\n"
    );
}

$pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $stepDb));
$pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $manifestDb));

if ($problems) {
    fwrite(
        STDERR,
        "FAIL: the schema did not execute cleanly on " . $server . "\n\n"
        . implode("\n", $problems) . "\n"
        . "  The DDL passes run under the SERVER'S OWN sql_mode. PDODB::_connect()\n"
        . "  clears sql_mode on every FOG connection, so a failure here is a\n"
        . "  latent dependency on that clearing rather than a guaranteed\n"
        . "  outage -- check whether the statement also fails with\n"
        . "  sql_mode='' before calling it one (GH-1245).\n\n"
        . "  What IS unconditional: a statement the server cannot run at all,\n"
        . "  such as an unknown collation, fails the reconcile, which stops\n"
        . "  the schema version being recorded -- after which\n"
        . "  DatabaseManager::establish() 308-redirects every request to\n"
        . "  ?node=schema. See GH-1147.\n\n"
        . "  More than one collation means a varchar join across the split will\n"
        . "  raise \"Illegal mix of collations\". See GH-1152.\n"
    );
    FogTestHarness::verdict(1);
}

printf("ok  schema executes on %s\n", $server);
foreach ($report as $line) {
    echo $line . "\n";
}
printf("    %d closure step(s) skipped (data migrations, no DDL)\n", $closures);
FogTestHarness::verdict(0);
