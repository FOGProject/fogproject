<?php
/**
 * The current disk health of a host (#2354): HostDiskHealthManager::currentWorst().
 *
 * Three pages read one definition: the group Overview, the Hosts Overview
 * and the Disk Health report. "Current" is the rows of the host's most
 * recent report (highest hdhTaskID), and the worst result among them,
 * ranked failing > hot > unknown > passed. What is pinned:
 *
 *   - THE LATEST TASK ONLY. A disk that was in an older report and not in
 *     the newest one (replaced or removed) must not count, even though its
 *     row is still in the table and was failing.
 *   - THE RANKING, and a result this version does not know ranks as unknown.
 *   - THE LIST of failing or hot disks, with model and serial, and the
 *     report date and the disk count.
 *   - THE ID LIST. Ids are cast to int; no ids runs no query; a host with
 *     no report is absent.
 *
 * The statement runs for real on an in-memory SQLite table with the columns
 * of hostDiskHealth, because a stub that answers from the test's own belief
 * about "latest task" would pass whatever the SQL said.
 *
 * Usage: php tests/disk-health-current.test.php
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

use FOG\Managers\HostDiskHealthManager;
use FOG\Items\User;
use FOG\Pages\GroupManagement;
use FOG\Pages\ReportManagement;
use FOG\Reports\Disk_Health;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('disk-health-current');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

if (!extension_loaded('pdo_sqlite')) {
    $t->skip("pdo_sqlite is not loaded");
}

$lite = new \PDO('sqlite::memory:');
$lite->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$lite->exec(
    'CREATE TABLE `hostDiskHealth` ('
    . '`hdhID` INTEGER PRIMARY KEY AUTOINCREMENT, `hdhHostID` INTEGER, '
    . '`hdhTaskID` INTEGER, `hdhDate` TEXT, `hdhDisk` TEXT, '
    . '`hdhModel` TEXT, `hdhSerial` TEXT, `hdhResult` TEXT)'
);
$insert = $lite->prepare(
    'INSERT INTO `hostDiskHealth` (`hdhHostID`, `hdhTaskID`, `hdhDate`, '
    . '`hdhDisk`, `hdhModel`, `hdhSerial`, `hdhResult`) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
);
$put = function ($host, $task, $date, $disk, $result, $model = 'M', $serial = 'S') use ($insert) {
    $insert->execute([$host, $task, $date, $disk, $model, $serial, $result]);
};

// Host 1: the newest task (20) reports one disk, passed. The older task (10)
// had /dev/sdb failing. The disk was removed, so the host is passed.
$put(1, 10, '2026-11-01 10:00:00', '/dev/sda', 'passed');
$put(1, 10, '2026-11-01 10:00:00', '/dev/sdb', 'failing');
$put(1, 20, '2026-12-01 10:00:00', '/dev/sda', 'passed');
// Host 2: every rank in one report. Failing is the worst.
$put(2, 30, '2026-12-02 08:00:00', '/dev/sda', 'passed');
$put(2, 30, '2026-12-02 08:00:00', '/dev/sdb', 'hot', 'Hot Model', 'HOT1');
$put(2, 30, '2026-12-02 08:00:00', '/dev/sdc', 'failing', 'Bad Model', 'BAD1');
$put(2, 30, '2026-12-02 08:00:00', '/dev/sdd', 'unknown');
// Host 3: hot, unknown and passed. Hot beats unknown.
$put(3, 40, '2026-12-02 09:00:00', '/dev/sda', 'unknown');
$put(3, 40, '2026-12-02 09:00:00', '/dev/sdb', 'hot', 'H3', 'SER3');
$put(3, 40, '2026-12-02 09:00:00', '/dev/sdc', 'passed');
// Host 4: unknown beats passed. A result this version does not know is
// unknown. Not an issue.
$put(4, 50, '2026-12-02 10:00:00', '/dev/sda', 'passed');
$put(4, 50, '2026-12-02 10:00:00', '/dev/sdb', 'something-new');
// Host 5: an older task failing and a newer one failing too: still failing.
$put(5, 60, '2026-10-01 10:00:00', '/dev/sda', 'passed');
$put(5, 61, '2026-12-03 10:00:00', '/dev/sda', 'failing', 'F5', 'SER5');
// Host 7: FOS posted /dev/sda twice in the one task, passed then failing.
// Host 8: the same, failing then passed. Each is ONE disk, failing.
$put(7, 80, '2026-12-02 11:00:00', '/dev/sda', 'passed', 'D7', 'SER7');
$put(7, 80, '2026-12-02 11:00:00', '/dev/sda', 'failing', 'D7', 'SER7');
$put(8, 81, '2026-12-02 11:00:00', '/dev/sda', 'failing', 'D8', 'SER8');
$put(8, 81, '2026-12-02 11:00:00', '/dev/sda', 'passed', 'D8', 'SER8');
// Host 10: two rows with no disk path have no key to dedupe on, so both stay.
$put(10, 90, '2026-12-02 11:00:00', '', 'failing', 'N1', 'A');
$put(10, 90, '2026-12-02 11:00:00', '', 'failing', 'N2', 'B');
// Host 9 has rows but is never asked for.
$put(9, 70, '2026-12-02 10:00:00', '/dev/sda', 'failing');

$db->responder = function ($sql) use ($lite) {
    if (false === strpos($sql, 'hostDiskHealth')
        && false === strpos($sql, '`hosts`')
    ) {
        return null;
    }
    return $lite->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
};

$out = HostDiskHealthManager::currentWorst([1, 2, 3, 4, 5, 6]);

$t->check('host 1: the removed failing disk is not current', 'passed' === ($out[1]['result'] ?? ''));
$t->check('host 1: one disk in the latest report', 1 === ($out[1]['disks'] ?? 0));
$t->check('host 1: no issue disks listed', [] === ($out[1]['issues'] ?? null));
$t->check('host 1: date is the latest report date', '2026-12-01 10:00:00' === ($out[1]['date'] ?? ''));
$t->check('host 2: failing is the worst of four', 'failing' === ($out[2]['result'] ?? ''));
$t->check('host 2: four disks counted', 4 === ($out[2]['disks'] ?? 0));
$t->check(
    'host 2: failing and hot disks listed with model and serial',
    [
        ['disk' => '/dev/sdb', 'result' => 'hot', 'model' => 'Hot Model', 'serial' => 'HOT1'],
        ['disk' => '/dev/sdc', 'result' => 'failing', 'model' => 'Bad Model', 'serial' => 'BAD1']
    ] === ($out[2]['issues'] ?? null)
);
$t->check('host 3: hot beats unknown', 'hot' === ($out[3]['result'] ?? ''));
$t->check('host 4: unknown beats passed', 'unknown' === ($out[4]['result'] ?? ''));
$t->check('host 4: an unknown result is not an issue', [] === ($out[4]['issues'] ?? null));
$t->check('host 5: the newest task decides', 'failing' === ($out[5]['result'] ?? '') && 1 === ($out[5]['disks'] ?? 0));
$dup = HostDiskHealthManager::currentWorst([7, 8, 10]);
$t->check(
    'host 7: the same disk twice in one task counts once, as failing',
    1 === ($dup[7]['disks'] ?? 0) && 'failing' === ($dup[7]['result'] ?? '')
);
$t->check(
    'host 7: listed once, as failing',
    [['disk' => '/dev/sda', 'result' => 'failing', 'model' => 'D7', 'serial' => 'SER7']]
    === ($dup[7]['issues'] ?? null)
);
$t->check(
    'host 8: the worst wins whatever the row order',
    1 === ($dup[8]['disks'] ?? 0) && 'failing' === ($dup[8]['result'] ?? '')
    && 1 === count($dup[8]['issues'] ?? [])
);
$t->check(
    'host 10: rows with an empty disk path are each kept',
    2 === ($dup[10]['disks'] ?? 0) && 2 === count($dup[10]['issues'] ?? [])
);
$t->check('host 6 has no report, so it is absent', !array_key_exists(6, $out));
$t->check('a host not asked for is absent', !array_key_exists(9, $out));
$t->check('is an issue: failing and hot only',
    HostDiskHealthManager::isIssue('failing') && HostDiskHealthManager::isIssue('hot')
    && !HostDiskHealthManager::isIssue('unknown') && !HostDiskHealthManager::isIssue('passed')
    && !HostDiskHealthManager::isIssue('')
);

// The id list.
$before = count($db->log);
$t->check(
    'no ids answers [] and runs no query',
    [] === HostDiskHealthManager::currentWorst([]) && count($db->log) === $before
);
$t->check(
    'ids that cast to 0 run no query',
    [] === HostDiskHealthManager::currentWorst(['abc', 0]) && count($db->log) === $before
);
HostDiskHealthManager::currentWorst(['2; DROP TABLE hosts', '3']);
$sql = (string)end($db->log);
$t->check(
    'ids are cast to int in the IN list',
    false !== strpos($sql, 'IN (2,3)') && false === strpos($sql, 'DROP')
);
$t->check('one statement for all the hosts', count($db->log) === $before + 1);

// ---------------------------------------------------------------------------
// The readers of the definition.
// ---------------------------------------------------------------------------
$web = dirname(__DIR__) . '/packages/web';
$rows = GroupManagement::overviewHostRows(
    [
        ['id' => 1, 'name' => 'a', 'imageID' => 0, 'ip' => '', 'pingstatus' => null, 'deployed' => ''],
        ['id' => 6, 'name' => 'f', 'imageID' => 0, 'ip' => '', 'pingstatus' => null, 'deployed' => '']
    ],
    [],
    [],
    [],
    [],
    [],
    0,
    [],
    false,
    $out
);
$t->check(
    'group hosts grid: the row carries the worst result, empty for no report',
    'passed' === $rows[0]['disk'] && '' === $rows[1]['disk']
);
$rows = GroupManagement::overviewHostRows(
    [['id' => 1, 'imageID' => 0, 'pingstatus' => null]],
    [],
    [],
    [],
    [],
    [],
    0,
    [],
    false
);
$t->check('group hosts grid: health is optional, so old callers still work', '' === $rows[0]['disk']);

$src = (string)file_get_contents($web . '/src/Pages/GroupManagement.php');
$from = strpos($src, 'public function getOverview()');
$body = substr($src, $from, strpos($src, 'public static function overviewVisibleIds', $from) - $from);
$t->check(
    'group getOverview() asks currentWorst() for the visible ids, and sends diskIssues',
    false !== strpos($body, 'HostDiskHealthManager::currentWorst($ids)')
    && false !== strpos($body, "\$data['diskIssues']")
);
$t->check(
    'group Overview draws the Disk issues tile',
    false !== strpos($src, "'id' => 'group-overview-tile-disk'")
);

$host = (string)file_get_contents($web . '/src/Pages/HostManagement.php');
$t->check(
    'Hosts Overview has a disk tile beside Offline that links to the report',
    1 === preg_match(
        "/'offline' => \[_\('Offline'\), ''\],\s*(?:\/\/[^\n]*\s*)*'disk' => \[\s*"
        . "_\('Disk issues'\),\s*'\?node=report&sub=file&f='/",
        $host
    )
);
$t->check(
    'Hosts Overview sends diskIssues from the scoped ids',
    false !== strpos(
        $host,
        'HostDiskHealthManager::reportedHostIds(RouteQuery::_andWhere($where, $regular))'
    )
    && false !== strpos($host, "'diskIssues' => \$diskIssues")
);
$js = (string)file_get_contents($web . '/management/js/fog/host/fog.host.overview.js');
$t->check("host overview script fills the disk tile", false !== strpos($js, "setTile('disk'"));

$t->check(
    'the report has a title and a host.view node',
    'Disk Health' === ReportManagement::reportTitles()['disk health']
    && 1 === preg_match(
        "/const REPORT_NODES = \[.*?'disk_health' => 'host'/s",
        (string)file_get_contents($web . '/src/Auth/Authorization.php')
    )
);

// The report: failing and hot hosts only, scoped, failing first.
$lite->exec(
    'CREATE TABLE `hosts` (`hostID` INTEGER PRIMARY KEY, `hostName` TEXT, '
    . '`hostPending` INTEGER DEFAULT 0)'
);
foreach ([1 => 'one', 2 => 'two', 3 => 'three', 4 => 'four', 5 => 'five', 9 => 'nine'] as $id => $name) {
    $lite->exec("INSERT INTO `hosts` VALUES ($id, '$name', 0)");
}
$report = new Disk_Health();
$ref = new \ReflectionMethod($report, 'reportRows');
$ref->setAccessible(true);
$payload = $ref->invoke($report);
$names = array_map(
    function ($r) {
        // entityLink() writes "name - (id)".
        return preg_replace('/ - \(\d+\)$/', '', trim(strip_tags($r['hostLink'])));
    },
    $payload['data']
);
$t->check(
    'report: only failing or hot hosts, failing first, then by name',
    ['five', 'nine', 'two', 'three'] === $names
);
$t->check(
    'report: host 1 (removed disk) and host 4 (unknown) are not listed',
    !in_array('one', $names, true) && !in_array('four', $names, true)
);
$two = null;
foreach ($payload['data'] as $r) {
    if (false !== strpos($r['hostLink'], 'two')) {
        $two = $r;
    }
}
$t->check(
    'report: the disks cell names path, model, serial and result',
    null !== $two
    && false !== strpos($two['disks'], '/dev/sdc Bad Model (BAD1)')
    && false !== strpos($two['disks'], '/dev/sdb Hot Model (HOT1)')
    && '2026-12-02 08:00:00' === $two['date']
);
$t->check('report: not truncated', false === $payload['truncated']);

// The date is in the zone and the format of the person (#4401). hdhDate is a
// DATETIME, so one from before the move to UTC is in the old zone of the
// server. This boundary is after the stored value for that reason.
FogTestHarness::setStatic(
    'FOGBase',
    '_displayTimeZone',
    new \DateTimeZone('America/Chicago')
);
FogTestHarness::setStatic('FOGBase', '_displayTimeFormat', 'mdy12');
FogTestHarness::setStatic('FOG\Base\StorageEpoch', '_row', [
    'seBoundary' => '2027-01-01 00:00:00',
    'seZone' => 'Asia/Tokyo',
    'seDbZone' => 'SYSTEM',
    'seSchema' => '1'
]);
$dates = [];
foreach ($ref->invoke($report)['data'] as $r) {
    if (false !== strpos($r['hostLink'], 'two')) {
        $dates = [$r['date'] ?? null, $r['date__display'] ?? null];
    }
}
$t->check(
    'report: the date is in the zone and format of the person: '
    . json_encode($dates),
    ['2026-12-01 17:00:00', '12/01/2026 5:00:00 PM CST'] === $dates
);

// The same query path, scoped. A plugin boundary answers API_SCOPE_WHERE with
// a fragment on the id expression the report passes, as host-overview.test.php
// injects its fragment. Host 9 is failing and out of scope, so it must be
// absent. Without $where in the report's host query it would be listed.
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', (new User())->set('id', 1)->set('name', 'scoped'));
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.view']]);
FogTestHarness::setStatic(
    'FOGBase',
    'HookManager',
    new class extends \FOG\Base\HookManager {
        public function processEvent($event, $arguments = [])
        {
            if ('API_SCOPE_WHERE' === $event && 'host' === $arguments['classname']) {
                $arguments['where'] = $arguments['idExpr'] . ' <> 9';
                return;
            }
            parent::processEvent($event, $arguments);
        }
    }
);
$scoped = $ref->invoke($report);
$scopedNames = array_map(
    function ($r) {
        return preg_replace('/ - \(\d+\)$/', '', trim(strip_tags($r['hostLink'])));
    },
    $scoped['data']
);
$t->check(
    'report scoped: the out-of-scope failing host is absent, the rest stay',
    ['five', 'two', 'three'] === $scopedNames
);

$t->finish();
