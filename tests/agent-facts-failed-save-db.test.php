<?php
/**
 * A hardware report that the database refused is asked for again, on a real
 * server (#4554).
 *
 * State::facts() stored the hash of a report also when the save behind it
 * failed, so the values stayed missing until they changed on the computer,
 * and the host's history said that they were reported. This drives the real
 * State::facts() against real tables, with a trigger that refuses the write:
 *
 *   - a report that works, and an identical second one: want false, one audit
 *     row, the hash of the block (as before the change);
 *   - a refused update of the inventory, the directory and the Secure Boot
 *     state: want true, the old hash, the old values, no audit row;
 *   - the same block again without the trigger: stored, one audit row, want
 *     false;
 *   - a refused first inventory report (an INSERT): want true and no hash;
 *   - one refused and one good report in one poll: each gets its own answer;
 *   - a query that fails after the save: FOG asks once more.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_factsfailed_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/agent-facts-failed-save-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent facts failed save DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

FogTestHarness::boot('agent-facts-failed-save-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_factsfailed_test_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
// A per-run name leaves one database per run unless it is dropped (#2532).
register_shutdown_function(static function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
});
$pdo = new \PDO(
    directoryTestDsn($db),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]
);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';

use FOG\Agent\Seat;
use FOG\Agent\State;
use FOG\Items\Host;

$t = new FogChecks();

$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table => $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

directoryTestBindPdodb($pdo);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'known'), (2, 'first-report')");
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_AGENT_INVENTORY_ENABLED', '1')");
// The Windows seat of host 1 is the seat that may report the directory.
$fingerprint = str_repeat('1', 64);
$pdo->prepare('INSERT INTO hostAgents (haHostID, haOS, haFingerprint) VALUES (1, ?, ?)')
    ->execute(['windows', $fingerprint]);
Seat::$current = ['hostID' => 1, 'os' => 'windows', 'fingerprint' => $fingerprint];

// One poll of a host. The failed save writes to the error log: keep it out of
// the output of the test.
$poll = static function (array $body, $hostID = 1) {
    $answer = [];
    FogTestHarness::errorLogOf(static function () use ($body, $hostID, &$answer) {
        $answer = State::facts(new Host($hostID), $body);
    });

    return $answer;
};
$value = static function ($sql, array $params = []) use ($pdo) {
    $q = $pdo->prepare($sql);
    $q->execute($params);

    return $q->fetchColumn();
};
$hash = static function ($kind, $hostID = 1) use ($value) {
    return $value('SELECT hfsHash FROM hostFactState WHERE hfsHostID = ? AND hfsKind = ?', [$hostID, $kind]);
};
$audits = static function ($type, $hostID = 1) use ($value) {
    return (int)$value('SELECT COUNT(*) FROM auditLog WHERE alType = ? AND alSubjectID = ?', [$type, $hostID]);
};
$hashOf = static function (array $block) {
    return substr(hash('sha256', (string)json_encode($block)), 0, 16);
};
$refuse = static function ($table, $event, $when = '1 = 1') use ($pdo) {
    $pdo->exec(
        "CREATE TRIGGER factsRefuse BEFORE $event ON `$table` FOR EACH ROW "
        . "BEGIN IF $when THEN "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='refused by the test'; END IF; END"
    );
};
$allow = static function () use ($pdo) {
    $pdo->exec('DROP TRIGGER factsRefuse');
};

// kind => the table of its values, the query that reads one of them, two
// blocks, and what the query answers for each block.
$kinds = [
    'inventory' => [
        'table' => 'inventory',
        'read' => 'SELECT iSysproduct FROM inventory WHERE iHostID = 1',
        'old' => ['sysman' => 'Maker', 'sysproduct' => 'Old'],
        'new' => ['sysman' => 'Maker', 'sysproduct' => 'New'],
        'stored' => ['Old', 'New'],
    ],
    'directory' => [
        'table' => 'hostDirectory',
        'read' => 'SELECT hdDomain FROM hostDirectory WHERE hdHostID = 1',
        'old' => ['joined' => true, 'kind' => 'ad', 'domain' => 'old.example'],
        'new' => ['joined' => true, 'kind' => 'ad', 'domain' => 'new.example'],
        'stored' => ['old.example', 'new.example'],
    ],
    'secureboot' => [
        'table' => 'hosts',
        'read' => 'SELECT hostSbState FROM hosts WHERE hostID = 1',
        'old' => ['platform' => 'efi', 'secure_boot' => '00', 'setup_mode' => '00'],
        'new' => ['platform' => 'efi', 'secure_boot' => '01', 'setup_mode' => '00'],
        'stored' => ['disabled', 'enforcing'],
    ],
];

foreach ($kinds as $kind => $case) {
    $type = "agent.$kind";
    $want = "want_$kind";

    // -----------------------------------------------------------------------
    // 1. A report that works, and an identical second one.
    // -----------------------------------------------------------------------
    $t->check("$kind: with nothing stored, an empty poll wants it", true === $poll([])[$want]);
    $answer = $poll([$kind => $case['old']]);
    $t->check("$kind: a good first report wants nothing", false === $answer[$want]);
    $t->check("$kind: a good first report is stored", $case['stored'][0] === $value($case['read']));
    $t->check("$kind: a good first report stores its hash", $hashOf($case['old']) === $hash($kind));
    $t->check("$kind: a good first report writes one audit row", 1 === $audits($type));
    $t->check("$kind: an identical second report gives the same answer", $answer === $poll([$kind => $case['old']]));
    $t->check(
        "$kind: an identical second report keeps the hash and adds no audit row",
        $hashOf($case['old']) === $hash($kind) && 1 === $audits($type)
    );

    // -----------------------------------------------------------------------
    // 2. A refused update.
    // -----------------------------------------------------------------------
    $refuse($case['table'], 'UPDATE');
    foreach (['refused', 'refused again'] as $label) {
        $t->check("$kind $label: the poll wants it", true === $poll([$kind => $case['new']])[$want]);
        $t->check("$kind $label: the old hash stays", $hashOf($case['old']) === $hash($kind));
        $t->check("$kind $label: the old value stays", $case['stored'][0] === $value($case['read']));
        $t->check("$kind $label: no audit row", 1 === $audits($type));
    }
    $allow();

    // -----------------------------------------------------------------------
    // 3. The same block again, and the database takes it.
    // -----------------------------------------------------------------------
    $t->check("$kind sent again: the poll wants nothing", false === $poll([$kind => $case['new']])[$want]);
    $t->check("$kind sent again: the new value is stored", $case['stored'][1] === $value($case['read']));
    $t->check("$kind sent again: the new hash is stored", $hashOf($case['new']) === $hash($kind));
    $t->check("$kind sent again: exactly one more audit row", 2 === $audits($type));
    $t->check("$kind sent again: the next empty poll wants nothing", false === $poll([])[$want]);
}

// ---------------------------------------------------------------------------
// 4. A refused first report: the row is an INSERT, and there is no old hash.
// ---------------------------------------------------------------------------
$block = ['sysman' => 'Maker', 'sysproduct' => 'First'];
$refuse('inventory', 'INSERT');
$t->check('first report refused: the poll wants it', true === $poll(['inventory' => $block], 2)['want_inventory']);
$t->check('first report refused: no hash', false === $hash('inventory', 2));
$t->check('first report refused: no row', 0 === (int)$value('SELECT COUNT(*) FROM inventory WHERE iHostID = 2'));
$t->check('first report refused: no audit row', 0 === $audits('agent.inventory', 2));
$allow();
$t->check('first report sent again: the poll wants nothing', false === $poll(['inventory' => $block], 2)['want_inventory']);
$t->check(
    'first report sent again: stored, with one audit row',
    'First' === $value('SELECT iSysproduct FROM inventory WHERE iHostID = 2') && 1 === $audits('agent.inventory', 2)
);

// ---------------------------------------------------------------------------
// 5. Two reports in one poll. The refused one comes first, so its failure
//    must not count against the good one after it.
// ---------------------------------------------------------------------------
$refused = ['sysman' => 'Maker', 'sysproduct' => 'Newer'];
$good = $kinds['secureboot']['old'];
$refuse('inventory', 'UPDATE');
$answer = $poll(['inventory' => $refused, 'secureboot' => $good]);
$allow();
$t->check('two reports: the refused one is wanted', true === $answer['want_inventory']);
$t->check('two reports: the good one is not', false === $answer['want_secureboot']);
$t->check('two reports: the refused one keeps its old hash', $hashOf($kinds['inventory']['new']) === $hash('inventory'));
$t->check('two reports: the hash of the good one is stored', $hashOf($good) === $hash('secureboot'));
$t->check('two reports: the good one is stored', 'disabled' === $value($kinds['secureboot']['read']));

// ---------------------------------------------------------------------------
// 6. The save works and a later query of the report fails: ask once more.
// ---------------------------------------------------------------------------
$refuse('auditLog', 'INSERT', "NEW.alType = 'agent.inventory'");
$t->check('audit refused: the poll wants it', true === $poll(['inventory' => $refused])['want_inventory']);
$t->check('audit refused: the value is stored', 'Newer' === $value($kinds['inventory']['read']));
$t->check('audit refused: the old hash stays', $hashOf($kinds['inventory']['new']) === $hash('inventory'));
$allow();
$t->check('audit refused: the next report ends it', false === $poll(['inventory' => $refused])['want_inventory']);
$t->check('audit refused: and stores the hash', $hashOf($refused) === $hash('inventory'));

Seat::$current = null;

$t->finish();
