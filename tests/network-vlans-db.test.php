<?php
/**
 * NetworkVlanManager against a real database: schema step 501 runs (twice),
 * the unique key refuses a duplicate and never overwrites a live row, and the
 * states move only the ways the daemon and the page may move them.
 *
 * #2313. A fake database cannot say whether a unique key refuses a write or
 * whether a conditional UPDATE changes a row, so this one runs the SQL. Like
 * tests/network-scopes-db.test.php it needs a server, and with no
 * FOG_TEST_DSN it prints SKIP and exits 0, which run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/network-vlans-db.test.php
 *
 * It makes its own scratch database and drops it. Only the tables the step
 * touches are made, from the schema step itself.
 *
 * Usage: php tests/network-vlans-db.test.php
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

use FOG\Managers\NetworkVlanManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the network VLAN SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netvlan_' . getmypid();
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
class RealLinkVlanDb extends FogFakeDb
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

FogTestHarness::boot('network-vlans-db');
$fake = new RealLinkVlanDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$fake->responder = function ($sql) use ($pdo) {
    return false === strpos($sql, 'networkVlans')
        ? null
        : $pdo->query($sql)->fetchAll();
};
$t = new FogChecks();

// The step touches globalSettings, which an install has long since made.
$pdo->exec(
    'CREATE TABLE `globalSettings` ( `settingID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`settingKey` varchar(255) NOT NULL, `settingDesc` longtext NOT NULL, '
    . '`settingValue` longtext NOT NULL, `settingCategory` varchar(255) DEFAULT NULL, '
    . 'PRIMARY KEY (`settingID`), UNIQUE KEY `settingKey` (`settingKey`) )'
);

// The schema step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 501\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 501 not found in schema.php\n");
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
$setting = $pdo->query("SELECT * FROM `globalSettings` WHERE `settingKey` = 'FOG_VLAN_CONFIRM_SECONDS'")->fetchAll();
$t->check(
    'the step adds FOG_VLAN_CONFIRM_SECONDS once, with the default 120',
    1 === count($setting) && '120' === $setting[0]['settingValue'] && 'FOG Service' === $setting[0]['settingCategory']
);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '300' WHERE `settingKey` = 'FOG_VLAN_CONFIRM_SECONDS'");
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
$t->check(
    'a second run keeps the value an administrator set (INSERT IGNORE)',
    '300' === $pdo->query("SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_VLAN_CONFIRM_SECONDS'")->fetchColumn()
);

$cols = $pdo->query(
    'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE`,`COLUMN_DEFAULT` FROM `information_schema`.`COLUMNS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkVlans' ORDER BY `ORDINAL_POSITION`"
)->fetchAll();
$byName = array_column($cols, null, 'COLUMN_NAME');
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$t->check(
    'the table has the columns the manifest lists, in its order',
    array_keys($manifest['tables']['networkVlans']['columns']) === array_keys($byName) && 12 === count($cols)
);
$t->check(
    'no ENUM; the VLAN id is smallint unsigned; the deadline and the author are nullable; the state starts pending and the action add',
    [] === array_filter($cols, function ($c) {
        return 0 === stripos($c['COLUMN_TYPE'], 'enum');
    })
    && 'smallint(5) unsigned' === $byName['nvVID']['COLUMN_TYPE']
    && 'YES' === $byName['nvDeadline']['IS_NULLABLE'] && 'YES' === $byName['nvCreatedBy']['IS_NULLABLE']
    // MariaDB reports a string default quoted ('pending'); MySQL reports it bare (pending).
    && 'pending' === trim($byName['nvState']['COLUMN_DEFAULT'], "'") && 'add' === trim($byName['nvAction']['COLUMN_DEFAULT'], "'")
);
$keys = $pdo->query(
    'SELECT `INDEX_NAME`,`NON_UNIQUE`,GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`) AS `c`'
    . ' FROM `information_schema`.`STATISTICS`'
    . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'networkVlans' GROUP BY `INDEX_NAME`,`NON_UNIQUE`"
)->fetchAll();
$keyMap = [];
foreach ($keys as $k) {
    $keyMap[$k['INDEX_NAME']] = [(int)$k['NON_UNIQUE'], $k['c']];
}
$t->check(
    'unique on (nvParent, nvVID), and a plain key on the author',
    [0, 'nvParent,nvVID'] === ($keyMap['nvParentVID'] ?? null) && [1, 'nvCreatedBy'] === ($keyMap['nvCreatedBy'] ?? null)
);

$mgr = new NetworkVlanManager();
$row = function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `networkVlans` WHERE `nvID` = ' . (int)$id)->fetch();
};
$count = function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `networkVlans`')->fetchColumn();
};
$v30 = ['parent' => 'enp0s8', 'vid' => 30, 'address' => '172.30.0.2/24'];
$v31 = ['parent' => 'enp0s8', 'vid' => 31, 'address' => '172.31.0.2/24'];

// ---- add ---------------------------------------------------------------------------------
$id1 = $mgr->add($v30, 7, '2026-12-02 10:00:00');
$r = $row($id1);
$t->check(
    'add(): stored pending, action add, with the fields, the author and the time',
    'enp0s8' === $r['nvParent'] && 30 === (int)$r['nvVID'] && '172.30.0.2/24' === $r['nvAddress']
    && 'pending' === $r['nvState'] && 'add' === $r['nvAction'] && 0 === (int)$r['nvConfirm']
    && null === $r['nvDeadline'] && '' === $r['nvMessage'] && 7 === (int)$r['nvCreatedBy']
    && '2026-12-02 10:00:00' === $r['nvCreatedAt'] && null === $r['nvUpdatedAt']
);
$id2 = $mgr->add($v31, 0, '2026-12-02 10:01:00');
$t->check('add(): no author is stored as NULL', null === $row($id2)['nvCreatedBy']);

// ---- a duplicate is an error, and overwrites nothing ------------------------------------------
$before = $row($id1);
$threw = '';
try {
    $mgr->add(['address' => '172.99.0.2/24'] + $v30, 1);
} catch (\Throwable $e) {
    $threw = NetworkVlanManager::duplicateField($e);
}
$t->check('add(): the same parent and VID is refused, and duplicateField() says "vid"', 'vid' === $threw);
$t->check('add(): the refused pair changed no row: the first row is as it was, and nothing was added', $before === $row($id1) && 2 === $count());
$t->check('duplicateField() is empty for an error that is not a duplicate', '' === NetworkVlanManager::duplicateField(new \RuntimeException('x')));
$idOther = $mgr->add(['parent' => 'eth1'] + $v30, 1);
$t->check('add(): the same VID on another parent is not a duplicate', $idOther > $id2 && 3 === $count());
$pdo->exec("DELETE FROM `networkVlans` WHERE `nvID` = $idOther");

// ---- the daemon takes a row ---------------------------------------------------------------------
$next = $mgr->next();
$t->check(
    'next(): the oldest pending add, in the shape the daemon reads',
    $id1 === $next['id'] && 'enp0s8' === $next['parent'] && 30 === $next['vid'] && 'add' === $next['action']
    && 'pending' === $next['state'] && false === $next['confirm'] && null === $next['deadline'] && 7 === $next['createdBy']
);
$t->check('claim(): an add becomes applying, once', true === $mgr->claim($id1, '2026-12-02 10:02:00') && false === $mgr->claim($id1) && 'applying' === $row($id1)['nvState']);
$t->check('claim(): a row that is not waiting is not taken', false === $mgr->claim(9999));
$t->check('next(): moves on to the next waiting row', $id2 === $mgr->next()['id']);
$t->check('active(): the row that is applying', [$id1] === array_column($mgr->active(), 'id'));
$t->check('requestConfirm(): a row that is not awaiting is not confirmed', false === $mgr->requestConfirm($id1, '2026-12-02 10:02:30'));

// ---- awaiting, confirm ----------------------------------------------------------------------------
$t->check('setAwaiting(): applying becomes awaiting with the deadline', true === $mgr->setAwaiting($id1, '2026-12-02 10:04:00', str_repeat('x', 400), '2026-12-02 10:02:10') && 'awaiting' === $row($id1)['nvState'] && '2026-12-02 10:04:00' === $row($id1)['nvDeadline'] && 255 === strlen($row($id1)['nvMessage']));
$t->check('setAwaiting(): a row that is not applying or removing is left alone', false === $mgr->setAwaiting($id2, '2026-12-02 10:04:00', ''));
$t->check('requestConfirm(): after the deadline it does nothing', false === $mgr->requestConfirm($id1, '2026-12-02 10:04:01') && 0 === (int)$row($id1)['nvConfirm']);
$t->check('requestConfirm(): at the deadline it does nothing (the platform is rolling back)', false === $mgr->requestConfirm($id1, '2026-12-02 10:04:00'));
$t->check('requestConfirm(): before the deadline the flag is set', true === $mgr->requestConfirm($id1, '2026-12-02 10:03:00') && 1 === (int)$row($id1)['nvConfirm'] && true === $mgr->find($id1)['confirm']);
$t->check('finish(): awaiting becomes confirmed, no deadline, no flag', true === $mgr->finish($id1, 'confirmed', 'add', 'ok', '2026-12-02 10:03:05') && 'confirmed' === $row($id1)['nvState'] && null === $row($id1)['nvDeadline'] && 0 === (int)$row($id1)['nvConfirm']);
$t->check('finish(): a finished row is not rewritten', false === $mgr->finish($id1, 'failed', 'add', 'late'));
$thrown = false;
try {
    $mgr->finish($id2, 'bogus', 'add', '');
} catch (\InvalidArgumentException $e) {
    $thrown = true;
}
$t->check('finish(): a state that is not an end state is refused', $thrown && 'pending' === $row($id2)['nvState']);
$t->check('confirmed(): the confirmed rows', [$id1] === array_column($mgr->confirmed(), 'id'));

// ---- remove ------------------------------------------------------------------------------------------
$t->check('requestRemove(): a row that is not confirmed is not asked for', false === $mgr->requestRemove($id2));
$t->check('requestRemove(): a confirmed row keeps its state and takes the action', true === $mgr->requestRemove($id1, '2026-12-02 10:10:00') && 'confirmed' === $row($id1)['nvState'] && 'remove' === $row($id1)['nvAction']);
$t->check('requestRemove(): a second ask changes nothing', false === $mgr->requestRemove($id1));
$t->check('next(): a confirmed row with a removal asked for waits for the daemon (the older add first)', $id1 === $mgr->next()['id']);
$t->check('claim(): a removal becomes removing', true === $mgr->claim($id1, '2026-12-02 10:11:00') && 'removing' === $row($id1)['nvState']);
$t->check('setAwaiting(): a removal becomes awaiting too', true === $mgr->setAwaiting($id1, '2026-12-02 10:13:00', ''));
$t->check('finish(): an unconfirmed removal comes back confirmed, as an add', true === $mgr->finish($id1, 'confirmed', 'add', 'The removal was rolled back') && 'confirmed' === $row($id1)['nvState'] && 'add' === $row($id1)['nvAction']);
$mgr->requestRemove($id1);
$mgr->claim($id1);
$mgr->setAwaiting($id1, '2026-12-02 10:20:00', '');
$mgr->finish($id1, 'removed', 'remove', 'removed');
$t->check('finish(): a confirmed removal is removed', 'removed' === $row($id1)['nvState'] && 'remove' === $row($id1)['nvAction']);
$t->check('a removed row does not block the same pair: add() replaces it, in a new row', ($new = $mgr->add($v30, 3)) > $id1 && null === $mgr->find($id1) && 'pending' === $row($new)['nvState'] && 2 === $count());

// ---- a finished row is replaced; a live row is not --------------------------------------------------------
$mgr->claim($id2);
$mgr->setAwaiting($id2, '2026-12-02 10:30:00', '');
$mgr->finish($id2, 'rolledback', 'add', 'not confirmed');
$t->check('a rolledback row is replaced by a new add of the pair', ($new2 = $mgr->add($v31, 3)) > $id2 && null === $mgr->find($id2));
$snapNew = $row($new);
$threw = '';
try {
    $mgr->add($v30, 3);
} catch (\Throwable $e) {
    $threw = NetworkVlanManager::duplicateField($e);
}
$t->check('a pending row of the pair is not replaced: the add is refused and the row is as it was', 'vid' === $threw && $snapNew === $row($new));

// ---- interrupted -----------------------------------------------------------------------------------------
$mgr->claim($new);
$mgr->claim($new2);
$pdo->exec("UPDATE `networkVlans` SET `nvState` = 'confirmed', `nvAction` = 'remove' WHERE `nvID` = $new2");
$mgr->claim($new2);
$t->check('claim(): states before the restart: one applying, one removing', 'applying' === $row($new)['nvState'] && 'removing' === $row($new2)['nvState']);
$t->check('failInterrupted(): closes both', 2 === $mgr->failInterrupted('2026-12-02 11:00:00'));
$t->check('failInterrupted(): an add is failed', 'failed' === $row($new)['nvState'] && '' !== $row($new)['nvMessage']);
$t->check('failInterrupted(): a removal is confirmed again, as an add', 'confirmed' === $row($new2)['nvState'] && 'add' === $row($new2)['nvAction']);
$t->check('failInterrupted(): a second call closes nothing', 0 === $mgr->failInterrupted());

// ---- a confirmed VLAN the daemon left out ----------------------------------------------------------------
$t->check('failKept(): a row that is not confirmed is not touched', false === $mgr->failKept($new, 'x') && 'failed' === $row($new)['nvState'] && 'x' !== $row($new)['nvMessage']);
$t->check('failKept(): a confirmed row is failed with the message, no deadline, no flag', true === $mgr->failKept($new2, 'left out: parent (nointerface)', '2026-12-02 11:05:00') && 'failed' === $row($new2)['nvState'] && 'left out: parent (nointerface)' === $row($new2)['nvMessage'] && null === $row($new2)['nvDeadline'] && 0 === (int)$row($new2)['nvConfirm']);
$t->check('failKept(): a second call changes nothing', false === $mgr->failKept($new2, 'again'));

// ---- listing, find ---------------------------------------------------------------------------------------
$t->check('listing(): every row, oldest first', [$new, $new2] === array_column($mgr->listing(), 'id'));
$t->check('find(): the row, and null for a row that is not there', $new2 === $mgr->find($new2)['id'] && null === $mgr->find(9999));

// ---- no upsert, ever ------------------------------------------------------------------------------------------
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkVlanManager.php');
$code = preg_replace(['#/\*.*?\*/#s', '#//[^\n]*#'], '', $src);
$t->check(
    'the manager has no ON DUPLICATE KEY, no REPLACE and no INSERT IGNORE in its code',
    1 !== preg_match('/ON\s+DUPLICATE\s+KEY|REPLACE\s+INTO|INSERT\s+IGNORE|\bREPLACE\s*\(/i', (string)$code)
);

$t->finish();
