<?php
/**
 * A failed save's History row keeps the error and drops the bound values.
 *
 * PDODB::query() records every failure as
 * "<message>\nSQL: ...\nParams: ...\nErrorInfo: ...\nDebug: ...", and the
 * Params and Debug sections print each bound value of the statement. When
 * FOGController::save() fails it writes that text into the History row
 * through _historyText(). On `nfsGroupMembers` the bound values include the
 * storage node's password, so anyone who could read History could read it.
 *
 * This drives a real failed save through the real PDODB against a real
 * server, with a signed-in user so that logHistory() writes. The server
 * refuses the INSERT through a trigger, which fails at EXECUTE -- the same
 * place a real constraint or lock failure does -- so the statement handle,
 * its bound parameters and PDODB's whole tail are all there to leak.
 *
 * The same trigger then drives query()'s other failure branch, where
 * execute() returns false instead of throwing, and checks the PDOException
 * it rethrows carries no bound value either.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_history_redact_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/history-redacts-query-debug-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Db\PDODB;
use FOG\Items\StorageNode;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP history redacts query debug DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('history-redacts-query-debug-db');

$database = 'fog_history_redact_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$admin = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$database`");
$admin->exec("CREATE DATABASE `$database`");
$admin = null;

// The attributes PDODB::_connect() sets: native prepares are what put the
// placeholders, and not the values, into the statement text.
$pdo = new \PDO(
    $dsn . ';dbname=' . $database,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    ]
);
register_shutdown_function(static function () use ($pdo, $database) {
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
});

// Every table from the manifest, none by hand.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

// The server refuses every new storage node, at EXECUTE.
$pdo->exec(
    "CREATE TRIGGER `refuse_node` BEFORE INSERT ON `nfsGroupMembers` FOR EACH ROW "
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test trigger'"
);

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
$db = new PDODB();
FogTestHarness::setStatic('FOGBase', 'DB', $db);

// A signed-in user, read back from its row, or logHistory() writes nothing.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'history-tester', 'x')");
$acting = new User(1);
FogTestHarness::setStatic('FOGBase', 'FOGUser', $acting);
// Creating a storage node needs full access.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$t = new FogChecks();
$t->check('premise: the acting user is valid, so logHistory() writes', $acting->isValid());

// Obvious test values. The password is the credential GHSA-2hqx turns into
// root; the user name and path are bound beside it.
$secret = 'TEST-ONLY-node-pass';
$node = (new StorageNode())
    ->set('name', 'redact-node')
    ->set('ip', '192.0.2.10')
    ->set('path', '/images')
    ->set('ftppath', '/images')
    ->set('user', 'TEST-ONLY-ftp-user')
    ->set('pass', $secret);
$saved = $node->save();
$t->check('premise: the save failed', false === $saved);

$rows = $pdo->query('SELECT `hText`, `hType` FROM `history`')->fetchAll(\PDO::FETCH_ASSOC);
$t->check('one History row was written for the failed save', 1 === count($rows));
$text = (string)($rows[0]['hText'] ?? '');

$t->check(
    'the row keeps the error message',
    false !== strpos($text, 'refused by the test trigger')
);
$t->check('the row names the failure', false !== strpos($text, 'has failed to save'));
$t->check('the row carries no node password', false === strpos($text, $secret));
$t->check(
    'the row carries no other bound value',
    false === strpos($text, 'TEST-ONLY-ftp-user')
    && false === strpos($text, '192.0.2.10')
);
foreach (["\nSQL: ", "\nParams: ", "\nErrorInfo: ", "\nDebug: ", 'Params:', 'ErrorInfo:'] as $marker) {
    $t->check(
        'the row carries no ' . json_encode($marker) . ' section',
        false === strpos($text, $marker)
    );
}
if (count($t->failures)) {
    fwrite(STDERR, "History row was:\n" . $text . "\n");
}

// The exception query() throws when execute() answers false instead of
// throwing. ERRMODE_SILENT is how that branch is reached here; with
// throwOnQueryError on -- as inside transaction() -- query() rethrows it,
// and transaction()'s callers hand its message to a reply.
$pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
FogTestHarness::setStatic(PDODB::class, 'throwOnQueryError', true);
$thrown = '';
try {
    $db->query(
        'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmPass`) VALUES (:n, :p)',
        [],
        [':n' => 'redact-node', ':p' => $secret]
    );
} catch (\PDOException $e) {
    $thrown = $e->getMessage();
} finally {
    FogTestHarness::setStatic(PDODB::class, 'throwOnQueryError', false);
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
}
$t->check('premise: the silent execute() failure threw', '' !== $thrown);
// PDODB's own message starts this way; a PDO-native one starts "SQLSTATE[".
// Without this, a PDO throw at execute() would pass the checks below
// without ever reaching the branch under test.
$t->check(
    'premise: the throw came from PDODB\'s execute()===false branch',
    0 === strpos($thrown, 'Failed to query: ')
);
$t->check(
    'the thrown message keeps the error message',
    false !== strpos($thrown, 'refused by the test trigger')
);
$t->check('the thrown message carries no bound value', false === strpos($thrown, $secret));
$t->check(
    'the thrown message carries no debug section',
    false === strpos($thrown, "\nSQL: ") && false === strpos($thrown, 'Params:')
);
if ('' !== $thrown && count($t->failures)) {
    fwrite(STDERR, "Thrown message was:\n" . $thrown . "\n");
}

$t->finish();
