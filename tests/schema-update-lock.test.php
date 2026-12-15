<?php
/**
 * One schema updater at a time for a database (#2894).
 *
 * FOG_TEST_SERIAL: this test holds a server-wide GET_LOCK, and two copies of
 * it at once would meet each other's lock.
 *
 * THE RISK. Two updaters that run together (two admins, or an admin and the
 * installer) run the same steps at once. A named step that guards itself
 * survives that, but the order of the ledger rows and the positional version
 * do not. The updater takes a lock named for the database, and the loser
 * answers 409 and runs nothing.
 *
 * WHAT THIS RUNS. Schema::acquireUpdateLock() and releaseUpdateLock() on a
 * scratch database, with a second connection as the other updater:
 *  - the first caller gets the lock, and the second connection cannot;
 *  - after the release the second connection gets it;
 *  - the lock name holds the database name, so another database is free;
 * and the page wiring, as source text:
 *  - indexPost() takes the lock before it includes schema.php, answers 409
 *    on a miss, and releases it in a finally;
 *  - the named steps run only when no positional step failed and the
 *    positional steps reached FOG_SCHEMA, before the reconcile.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/schema-update-lock.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema update lock: FOG_TEST_DSN not set\n";
    exit(0);
}

define('FOG_SCHEMA', 570);
require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('schema-update-lock');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();

$db = 'fog_named_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$other = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')) . ';dbname=' . $db,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$grab = static function (PDO $c, string $name) {
    return (int)$c->query('SELECT GET_LOCK(' . $c->quote($name) . ', 0)')->fetchColumn();
};

$t->check('the first updater gets the lock', true === Schema::acquireUpdateLock());
$t->check('another connection cannot take it', 0 === $grab($other, 'fog_schema_update.' . $db));
$t->check('a lock on another database is free', 1 === $grab($other, 'fog_schema_update.some_other_db'));
$other->query('SELECT RELEASE_LOCK(' . $other->quote('fog_schema_update.some_other_db') . ')');
Schema::releaseUpdateLock();
$t->check('after the release another connection gets it', 1 === $grab($other, 'fog_schema_update.' . $db));
$t->check('and the first updater now misses', false === Schema::acquireUpdateLock());
$other->query('SELECT RELEASE_LOCK(' . $other->quote('fog_schema_update.' . $db) . ')');
$t->check('free again, the first updater gets it', true === Schema::acquireUpdateLock());
Schema::releaseUpdateLock();

// The page wiring.
$src = file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/SchemaUpdaterPage.php');
$at = strpos($src, 'public function indexPost()');
$post = false === $at ? '' : substr($src, $at);
$lockAt = strpos($post, 'Schema::acquireUpdateLock()');
$includeAt = strpos($post, "include sprintf(");
$t->check(
    'indexPost() takes the lock before it includes schema.php',
    false !== $lockAt && false !== $includeAt && $lockAt < $includeAt
);
$t->check(
    'a miss answers 409',
    (bool)preg_match('/!Schema::acquireUpdateLock\(\)\)\s*\{\s*\$this->jsonSend\(HTTPResponseCodes::HTTP_CONFLICT/', $post)
);
$t->check(
    'the lock is released in a finally',
    (bool)preg_match('/finally\s*\{\s*Schema::releaseUpdateLock\(\);/', $post)
);
$named = strpos($post, 'Schema::runNamedSteps(');
$reconcile = strpos($post, 'SchemaReconciler::reconcile()');
$t->check(
    'named steps run only after a clean positional run that reached FOG_SCHEMA',
    (bool)preg_match('/if \(!\$errors && \$lastApplied >= FOG_SCHEMA\)\s*\{\s*\$namedRun = Schema::runNamedSteps\(/', $post)
);
$t->check('and before the reconcile', false !== $named && false !== $reconcile && $named < $reconcile);
$t->check(
    'the "update not required" reply counts a pending named step as work',
    false !== strpos($post, '[] !== $named[\'pending\']') && false !== strpos($post, '!$hasWork')
);

$t->finish();
