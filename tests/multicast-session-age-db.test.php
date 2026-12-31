<?php
/**
 * Multicast age decisions through the real grid and daemon (#2904).
 *
 * Requires FOG_TEST_DSN and creates a scratch database through the existing
 * page test harness. No multicast sender or receiver is launched.
 */

use FOG\Base\FOGBase;
use FOG\Items\MulticastSession;
use FOG\Pages\TaskManagement;
use FOG\Router\Route;
use FOG\Service\MulticastManager;
use FOG\Service\MulticastTask;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP multicast session ages: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';

$pdo = efdBoot('mc_age');

class MulticastAgeDbPage extends TaskManagement
{
    use EfdPageStub;
}

$pdo->exec("SET SESSION time_zone = '+00:00'");
// Exercise the values a permissive MariaDB connection can leave behind.
$pdo->exec("SET SESSION sql_mode = 'ALLOW_INVALID_DATES'");
$pdo->exec(
    "INSERT INTO storageEpoch (seBoundary, seZone) VALUES ('2025-01-01 00:00:00', 'Europe/Berlin')"
);
FogTestHarness::setStatic('StorageEpoch', '_row', false);
// An earlier read found no row, and that starts a pause.
FogTestHarness::setStatic('FOGBase', '_nextRead', []);
$queued = (int)MulticastSession::getQueuedState();
$canceled = (int)MulticastSession::getCancelledState();
$pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($queued, 'queued'), ($canceled, 'canceled')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (8, 'Multi-Cast', '')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'fixture')");
$pdo->exec(
    'INSERT INTO nfsGroupMembers (ngmID, ngmGroupID, ngmMemberName, ngmIsMasterNode, '
    . 'ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass) VALUES '
    . "(1, 1, 'master', '1', '1', '::1', '/unused', '/unused', 'fixture', 'fixture'),"
    . "(2, 1, 'site-new', '0', '1', '::1', '/unused', '/unused', 'fixture', 'fixture'),"
    . "(3, 1, 'site-expired', '0', '1', '::1', '/unused', '/unused', 'fixture', 'fixture')"
);
FogTestHarness::setStatic('FOGBase', 'ips', ['::1']);

$sessions = [
    // ID => age or fixed storage value, parent, site node, sender, preset.
    1 => [120, null, null, null, 1],
    2 => [0, 1, null, null, 1],
    3 => [-120, 1, null, null, 1],
    4 => [120, 8, 2, null, 1],
    5 => [120, 1, null, 2, 1],
    6 => ['2024-07-14 10:00:00', 1, null, null, 1],
    8 => [0, null, null, null, 0],
    9 => [120, null, null, null, 0],
    10 => [0, 1, 2, null, 0],
    11 => [120, 1, 3, null, 0],
    12 => ['2026-07-14 10:00:00', 1, null, null, 1],
    13 => ['2026-01-14 10:00:00', 1, null, null, 1],
    14 => [null, 1, null, null, 1],
    15 => ['0000-00-00 00:00:00', 1, null, null, 1],
    16 => ['2025-02-30 12:00:00', 1, null, null, 1],
    17 => ['0000-00-00 00:00:00', null, null, null, 0],
    18 => [null, 9, 2, null, 0],
    19 => ['2025-02-30 12:00:00', 9, 3, null, 0],
    20 => [-120, null, null, null, 0],
];
$insert = $pdo->prepare(
    'INSERT INTO multicastSessions (msID, msName, msState, msStartDateTime, msNFSGroupID, '
    . 'msParentID, msNodeID, msSenderNode, msSessClients, msMaxwait) '
    . 'VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, 600)'
);
$reset = static function (int $now) use ($pdo, $insert, $queued, $sessions): void {
    $pdo->exec('DELETE FROM multicastSessions');
    foreach ($sessions as $id => [$age, $parent, $node, $sender, $preset]) {
        $start = is_int($age) ? gmdate('Y-m-d H:i:s', $now - $age) : $age;
        $insert->execute([$id, 'session' . $id, $queued, $start, $parent, $node, $sender, $preset]);
    }
};

$page = (new \ReflectionClass(MulticastAgeDbPage::class))->newInstanceWithoutConstructor();
$daemon = new \ReflectionClass(MulticastManager::class);
$note = $daemon->getMethod('_noteUnclaimed');
if (PHP_VERSION_ID < 80100) {
    $note->setAccessible(true);
}
FogTestHarness::setStatic('MulticastManager', 'zzz', 10);
$log = FOG_LOG_DIR . '/multicast-age.log';
MulticastTask::$log = $log;
$pref = $pdo->prepare(
    'INSERT INTO userPrefs (upUserID, upKey, upValue) VALUES (1, ?, ?) '
    . 'ON DUPLICATE KEY UPDATE upValue = VALUES(upValue)'
);
// Optional stress run: cross wall-clock seconds between the actual calls.
$delay = (int)getenv('FOG_TEST_MULTICAST_DELAY_US');
$pause = static function () use ($delay): void {
    if ($delay > 0) {
        usleep($delay);
    }
};

$t = new FogChecks();
foreach ([
    'UTC' => ['UTC', '', 'UTC'],
    'Berlin default' => ['Europe/Berlin', '', 'Europe/Berlin'],
    'New York default' => ['America/New_York', '', 'America/New_York'],
    'New York override' => ['Europe/Berlin', 'America/New_York', 'America/New_York'],
    'UTC override' => ['Europe/Berlin', 'UTC', 'UTC'],
] as $label => [$default, $override, $viewer]) {
    FogTestHarness::setStatic('FOGBase', 'TimeZone', $default);
    $pref->execute([FOGBase::TIMEZONE_PREF, $override]);
    FOGBase::forgetDisplayPreferences();
    $t->check("$label resolves the viewer's zone", $viewer === FOGBase::displayTimeZone()->getName());

    // Keep real-clock cases well away from their thresholds. The exact
    // boundaries are checked with fixed Unix times.
    $now = time();
    $reset($now);
    $pause();
    $grid = [];
    try {
        $page->getActiveMulticastTasks();
    } catch (EfdSent $response) {
        $grid = $response->body;
    }
    $pause();
    file_put_contents($log, '');
    $note->invoke($daemon->newInstanceWithoutConstructor());
    $notices = (string)file_get_contents($log);
    $pause();
    // The empty sessions have no associations or preset count yet.
    MulticastTask::getAllMulticastTasks('/unused', 1, [$queued]);
    $pause();
    MulticastTask::getAllMulticastTasks('/unused', 2, [$queued]);
    $pause();
    MulticastTask::getAllMulticastTasks('/unused', 3, [$queued]);
    $rows = array_column($grid['data'] ?? [], null, 'id');
    $expectedNotice = [
        1 => false, 2 => false, 3 => false, 4 => true, 5 => false, 6 => true,
        14 => false, 15 => false, 16 => false
    ];
    foreach ($expectedNotice as $id => $expected) {
        $t->check(
            "$label grid session $id",
            isset($rows[$id]) && $expected === !empty($rows[$id]['unclaimed'])
                && !array_key_exists('_storedStarttime', $rows[$id])
        );
        $t->check(
            "$label daemon session $id",
            $expected === (false !== strpos($notices, "Name: session$id "))
        );
    }
    $states = $pdo->query('SELECT msID, msState FROM multicastSessions')->fetchAll(\PDO::FETCH_KEY_PAIR);
    foreach ([
        8 => $queued, 9 => $canceled, 10 => $queued, 11 => $canceled,
        17 => $canceled, 18 => $canceled, 19 => $canceled, 20 => $canceled
    ] as $id => $expected) {
        $t->check("$label grace state of session $id", $expected === (int)($states[$id] ?? 0));
    }
    $t->check(
        "$label parent wait window still uses the stored UTC start",
        $now - 120 + 600 === (new MulticastSession(1))->windowEnd()
    );
    $t->check(
        "$label MariaDB retained the three unusable start values",
        [14 => null, 15 => '0000-00-00 00:00:00', 16 => '2025-02-30 12:00:00']
            === $pdo->query(
                'SELECT msID, msStartDateTime FROM multicastSessions WHERE msID BETWEEN 14 AND 16 ORDER BY msID'
            )->fetchAll(\PDO::FETCH_KEY_PAIR)
    );
    foreach (Route::getIds(
        'multicastsession',
        ['id' => [12, 13]],
        ['id', 'stateID', 'parentID', 'sendernode', 'starttime']
    ) as $storedRow) {
        $id = (int)$storedRow['id'];
        $stored = new \DateTimeImmutable($sessions[$id][0], new \DateTimeZone('UTC'));
        $start = $stored->getTimestamp();
        $t->check(
            "$label seasonal session $id displays locally and keeps its elapsed threshold",
            $stored->setTimezone(new \DateTimeZone($viewer))->format('Y-m-d H:i:s')
                === ($rows[$id]['starttime'] ?? null)
                && !MulticastSession::isUnclaimed($storedRow, $start + 19, 10)
                && !MulticastSession::isUnclaimed($storedRow, $start + 20, 10)
                && MulticastSession::isUnclaimed($storedRow, $start + 21, 10)
        );
    }
}

$t->finish();
