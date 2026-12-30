<?php
/**
 * A record with a long name keeps its audit rows (#4406).
 *
 * A name can have 250 characters or more. The history and the field changes
 * keep a copy of it in a column of 200, and the audit row in one of 255. The
 * server refused the whole row when the copy was too long.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_audit_label_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/audit-long-name-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\Audit;
use FOG\Db\PDODB;
use FOG\Items\Printer;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP audit of a long name DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('audit-long-name-db');

$database = 'fog_audit_label_' . getmypid();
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

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());
// The server refuses a value that is too long, and does not cut it.
$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");

// The user name has the full size of its column.
$userName = str_repeat('u', 255);
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, '$userName', 'x')");
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$t = new FogChecks();
$all = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
};

// Each character has two bytes: a cut by bytes gives another text.
$name = str_repeat("\u{00e9}", 210);
$cut = str_repeat("\u{00e9}", 200);

$audit = Audit::record(['type' => 'printer.create', 'subjectType' => 'printer', 'subjectLabel' => $name]);
$t->check('premise: the audit row is stored', is_object($audit) && $audit->isValid());
$t->check('the audit row keeps the whole name', [$name] === $all('SELECT `alSubjectLabel` FROM `auditLog`'));

$printer = (new Printer())->set('name', $name)->set('config', 'Local')->set('port', 'LPT1:');
$t->check('premise: the printer is saved', false !== $printer->save());
$t->check('the history has the row, with the cut name', [$cut] === $all('SELECT `hSubjectLabel` FROM `history` WHERE `hSubjectType` = "printer"'));
$t->check(
    'the history row has the cut name of the user',
    [str_repeat('u', 200)] === $all('SELECT `hUser` FROM `history` WHERE `hSubjectType` = "printer"')
);
$id = (int)$printer->get('id');
$t->check('the history row keeps the ID', [$id] === array_map('intval', $all('SELECT `hSubjectID` FROM `history` WHERE `hSubjectType` = "printer"')));

$pdo->exec('DELETE FROM `auditChange`');
$stored = Audit::changes($audit, $printer, $id, ['port' => ['LPT1:', 'LPT2:']]);
$t->check('the field change is stored', 1 === $stored);
$t->check('the field change has the cut name', [$cut] === $all('SELECT `acSubjectLabel` FROM `auditChange`'));

// A list of names can be longer than the audit row itself holds.
$long = str_repeat('n', 300);
$aside = Audit::recordAside(['type' => 'host.edit', 'subjectType' => 'host', 'subjectLabel' => $long]);
$t->check('a label over 255 characters is cut in one audit row', is_object($aside) && $aside->isValid());
$t->check(
    'a label over 255 characters is cut in many audit rows',
    true === Audit::recordMany([['type' => 'host.edit', 'subjectType' => 'host', 'subjectLabel' => $long]])
);
Audit::identify('host', 7, $long);
$t->check(
    'each of the three audit rows has 255 characters',
    array_fill(0, 3, str_repeat('n', 255)) === $all('SELECT `alSubjectLabel` FROM `auditLog` ORDER BY `alID`')
);

// 512 bytes end in the middle of a character here.
Audit::markOutcome(Audit::FAILED, 'x' . str_repeat("\u{00e9}", 600));
$t->check(
    'a long reason is cut between two characters',
    ['x' . str_repeat("\u{00e9}", 511) . '...'] === $all("SELECT `alText` FROM `auditLog` WHERE `alOutcome` = 'failed'")
);

$t->finish();
