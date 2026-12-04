<?php
/**
 * NetworkDnsRecordManager against a real database: the schema step runs
 * (twice), the unique key refuses a duplicate, and a duplicate never
 * overwrites another row.
 *
 * #2267, DNS Records. A fake database cannot say whether a unique key refuses
 * a write, so this one runs the SQL. Like tests/network-reservations-db.test.php
 * it needs a server, and with no FOG_TEST_DSN it prints SKIP and exits 0, which
 * run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/network-dnsrecords-db.test.php
 *
 * It makes its own scratch database and drops it. Only the table the manager
 * reads is made: networkDnsRecords, from the schema step itself.
 *
 * Usage: php tests/network-dnsrecords-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Managers\NetworkDnsRecordManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the network DNS record SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netdnsrec_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec('SET SESSION lock_wait_timeout = 5');
$admin->exec("CREATE DATABASE `$dbName`");
register_shutdown_function(function () use ($admin, $dbName) {
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
});
$pdo = new \PDO(
    $dsn . ';dbname=' . $dbName,
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    ]
);

/**
 * The harness's fake database, with the real connection behind link().
 */
class RealLinkDb extends FogFakeDb
{
    /** @var \PDO */
    public $real;

    /**
     * @return \PDO the real connection
     */
    public function link()
    {
        return $this->real;
    }
}

FogTestHarness::boot('network-dnsrecords-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$fake->responder = function ($sql) use ($pdo) {
    return false === strpos($sql, 'networkDnsRecords')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

// The schema step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 517\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 517 not found in schema.php\n");
    exit(1);
}
$statements = eval('return ' . $m[1] . ';');
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
$ran = true;
try {
    foreach ($statements as $sql) {
        $pdo->exec($sql);
    }
} catch (\Throwable $e) {
    $ran = false;
}
$t->check('the step runs a second time without error', $ran);

$cols = $pdo->query(
    'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE` FROM `information_schema`.`COLUMNS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkDnsRecords' ORDER BY `ORDINAL_POSITION`"
)->fetchAll();
$byName = array_column($cols, null, 'COLUMN_NAME');
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$t->check(
    'the table has the columns the manifest lists, in its order',
    array_keys($manifest['tables']['networkDnsRecords']['columns']) === array_keys($byName) && 11 === count($cols)
);
$t->check(
    'no ENUM; the name is varchar(253); the author is nullable',
    [] === array_filter($cols, function ($c) {
        return 0 === stripos($c['COLUMN_TYPE'], 'enum');
    })
    && 'varchar(253)' === $byName['ndrName']['COLUMN_TYPE']
    && 'YES' === $byName['ndrCreatedBy']['IS_NULLABLE']
);
$keys = $pdo->query(
    'SELECT `INDEX_NAME`,`NON_UNIQUE`,GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) AS `c`'
    . ' FROM `information_schema`.`STATISTICS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkDnsRecords' GROUP BY `INDEX_NAME`,`NON_UNIQUE`"
)->fetchAll();
$keyMap = [];
foreach ($keys as $k) {
    $keyMap[$k['INDEX_NAME']] = [(int)$k['NON_UNIQUE'], $k['c']];
}
$t->check(
    'unique on (type, name), and a plain key on the author',
    [0, 'ndrType,ndrName'] === ($keyMap['ndrTypeName'] ?? null)
    && [1, 'ndrCreatedBy'] === ($keyMap['ndrCreatedBy'] ?? null)
);

$mgr = new NetworkDnsRecordManager();
$row = function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `networkDnsRecords` WHERE `ndrID` = ' . (int)$id)->fetch();
};
$count = function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `networkDnsRecords`')->fetchColumn();
};
$h1 = ['type' => 'host', 'name' => 'pc1.lab.test', 'value' => '192.0.2.50', 'value6' => 'fd00::50'];
$c1 = ['type' => 'cname', 'name' => 'files.lab.test', 'value' => 'pc1.lab.test', 'value6' => ''];
$f1 = ['type' => 'forward', 'name' => 'corp.example', 'value' => '198.51.100.53', 'value6' => ''];

// ---- add -------------------------------------------------------------------
$idF = $mgr->add($f1, 0, '2026-12-01 10:02:00');
$idC = $mgr->add($c1, 0, '2026-12-01 10:01:00');
$idH = $mgr->add($h1, 7, '2026-12-01 10:00:00');
$r = $row($idH);
$t->check(
    'add(): stored enabled and pending, with the author and the time',
    'host' === $r['ndrType'] && 'pc1.lab.test' === $r['ndrName'] && '192.0.2.50' === $r['ndrValue']
    && 'fd00::50' === $r['ndrValue6'] && 7 === (int)$r['ndrCreatedBy']
    && 1 === (int)$r['ndrEnabled'] && 'pending' === $r['ndrState'] && '' === $r['ndrMessage']
    && '2026-12-01 10:00:00' === $r['ndrCreatedAt'] && null === $r['ndrUpdatedAt']
);
$t->check('add(): no author is stored as NULL', null === $row($idC)['ndrCreatedBy']);

// ---- a duplicate is an error, and overwrites nothing --------------------------------
$before = $row($idH);
$threw = '';
try {
    $mgr->add(['value' => '192.0.2.99', 'value6' => ''] + $h1, 1);
} catch (\Throwable $e) {
    $threw = NetworkDnsRecordManager::duplicateField($e);
}
$t->check('add(): the same type and name is refused, and duplicateField() says "name"', 'name' === $threw);
$t->check('add(): the refused row changed no row: the first row is as it was, and nothing was added', $before === $row($idH) && 3 === $count());
$idH2 = $mgr->add(['type' => 'forward'] + $h1, 1);
$t->check('add(): the same name for another type is not a duplicate', $idH2 > $idH && 4 === $count());
$t->check('duplicateField() is empty for an error that is not a duplicate', '' === NetworkDnsRecordManager::duplicateField(new \RuntimeException('x')));
$mgr->remove($idH2);

// ---- edit ---------------------------------------------------------------------------------
$mgr->setStates([$idH => ['state' => 'applied', 'message' => '', 'updatedAt' => $row($idH)['ndrUpdatedAt']]]);
$mgr->edit($idH, ['value' => '192.0.2.60'] + $h1, '2026-12-01 11:00:00');
$r = $row($idH);
$t->check(
    'edit(): the new values, pending again with no message, and the update time set',
    '192.0.2.60' === $r['ndrValue'] && 'pending' === $r['ndrState'] && '' === $r['ndrMessage']
    && '2026-12-01 11:00:00' === $r['ndrUpdatedAt']
);
$snapC = $row($idC);
$threw = '';
try {
    $mgr->edit($idH, $c1, '2026-12-01 11:30:00');
} catch (\Throwable $e) {
    $threw = NetworkDnsRecordManager::duplicateField($e);
}
$t->check('edit(): taking the type and name of another row is refused', 'name' === $threw);
$t->check('edit(): the other row is untouched, and so is the first', $snapC === $row($idC) && 'host' === $row($idH)['ndrType']);

// ---- enabled, states, find, all ------------------------------------------------------
$mgr->setStates([
    $idH => ['state' => 'applied', 'message' => '', 'updatedAt' => $row($idH)['ndrUpdatedAt']],
    $idC => ['state' => 'failed', 'message' => str_repeat('x', 2000), 'updatedAt' => $row($idC)['ndrUpdatedAt']],
]);
$t->check(
    'setStates(): the state is stored, and a long message is cut to the column',
    'applied' === $row($idH)['ndrState'] && 'failed' === $row($idC)['ndrState'] && 1024 === strlen($row($idC)['ndrMessage'])
);
$thrown = false;
try {
    $mgr->setStates([$idH => ['state' => 'bogus', 'message' => '', 'updatedAt' => $row($idH)['ndrUpdatedAt']]]);
} catch (\InvalidArgumentException $e) {
    $thrown = true;
}
$t->check('setStates(): a state that is not pending, applied or failed is refused', $thrown && 'applied' === $row($idH)['ndrState']);
$mgr->setEnabled($idC, false, '2026-12-01 12:00:00');
$r = $row($idC);
$t->check('setEnabled(false): disabled, pending again, message cleared', 0 === (int)$r['ndrEnabled'] && 'pending' === $r['ndrState'] && '' === $r['ndrMessage']);
$en = $mgr->enabled();
$t->check(
    'enabled(): only the enabled rows, hosts first, in the shape the daemon reads',
    [$idH, $idF] === array_column($en, 'id') && 'host' === $en[0]['type'] && true === $en[0]['enabled']
    && '192.0.2.60' === $en[0]['value'] && 'fd00::50' === $en[0]['value6']
);
$mgr->setEnabled($idC, true);
$en = $mgr->enabled();
$t->check('enabled(): the order is hosts, then cnames, then forwards, whatever the ids', [$idH, $idC, $idF] === array_column($en, 'id'));
$t->check('all() and listing(): every row, in the same order', [$idH, $idC, $idF] === array_column($mgr->all(), 'id') && [$idH, $idC, $idF] === array_column($mgr->listing(), 'id'));
$f = $mgr->find($idH);
$t->check('find(): the row, and null for a row that is not there', $idH === $f['id'] && null === $mgr->find(9999));

// ---- the lost edit: the daemon read a row, an edit came, the daemon writes ----------------
$readNull = $mgr->add(['type' => 'host', 'name' => 'pc9.lab.test', 'value' => '192.0.2.70', 'value6' => ''], 0);
$readAt = $mgr->find($readNull)['updatedAt'];
$t->check('a new row has no update time, as the daemon reads it', null === $readAt);
$mgr->edit($readNull, ['value' => '192.0.2.71', 'type' => 'host', 'name' => 'pc9.lab.test', 'value6' => ''], '2026-12-01 13:00:00');
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $readAt]]);
$t->check(
    'setStates(): an edit between the read and the write survives: no row is written, and the row is pending with the new value',
    0 === $n && 'pending' === $row($readNull)['ndrState'] && '192.0.2.71' === $row($readNull)['ndrValue']
);
// The same second twice: the second edit still moves the update time.
$first = $row($readNull)['ndrUpdatedAt'];
$mgr->setEnabled($readNull, false, '2026-12-01 13:00:00');
$second = $row($readNull)['ndrUpdatedAt'];
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $first]]);
$t->check(
    'a toggle in the same second as the last edit still sets a later update time, so a pass that read the first one cannot overwrite it',
    $second > $first && 0 === $n && 'pending' === $row($readNull)['ndrState']
);
$n = $mgr->setStates([$readNull => ['state' => 'applied', 'message' => '', 'updatedAt' => $second]]);
$t->check('setStates(): the value the daemon read still matches when nothing changed, and the row is written', 1 === $n && 'applied' === $row($readNull)['ndrState']);
$mgr->remove($readNull);

// ---- remove ---------------------------------------------------------------------------------
$gone = [$mgr->remove($idF), $mgr->remove($idF)];
$t->check('remove(): the row is deleted, once', [true, false] === $gone && 2 === $count());

// ---- no upsert, ever -----------------------------------------------------------------------------
// The write SQL of setEnabled(), remove() and setStates() lives in the base.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkDnsRecordManager.php')
    . (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkRowManager.php');
$code = preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', $src);
$t->check(
    'the manager has no ON DUPLICATE KEY, no REPLACE and no INSERT IGNORE in its code',
    1 !== preg_match('/ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO|INSERT\s+IGNORE|\bREPLACE\s*\(/i', (string)$code)
);

$t->finish();
