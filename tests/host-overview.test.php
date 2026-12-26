<?php
/**
 * The Hosts Overview's numbers (#2375).
 *
 * HostManagement::overviewData() runs every query behind the page inside the
 * site-scope fragment it is given. The rules pinned:
 *
 *   - Every query carries the fragment when there is one, and none does
 *     when there is not. A count outside the user's sites tells them how
 *     much exists there (ADR 0019).
 *   - '1=0' (a user who reaches nothing) gives zeros, not the fleet.
 *   - Online, offline and not-checked follow the group Overview's rule
 *     (GroupManagement::overviewPingState()); lookup off counts neither.
 *   - Pending hosts are counted apart and are not in the Hosts tile.
 *   - Only active task states count; a hostless task counts unscoped only.
 *   - The offline list is capped, and the rest are reported as a number.
 *   - The agent census counts enrolled hosts only.
 *
 * The scope checks run on a recording DB stub. The counts run on MariaDB
 * when FOG_TEST_DSN is set (tables from the manifest, in a scratch database), else SKIP.
 *
 * Usage: php tests/host-overview.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\HostManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('host-overview');

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';
$manifest = include $root . '/commons/schema-expected.php';

/**
 * Records each statement and, with a PDO, runs it for real.
 */
class HostOverviewDb
{
    public $pdo;
    /** @var string[] */
    public $sql = [];
    public function reset()
    {
        $this->sql = [];
    }
    private $rows = [];
    private $all = false;
    public function query($sql, $data = [], $binds = [])
    {
        $this->sql[] = $sql;
        $this->rows = [];
        if ($this->pdo) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($binds);
            $this->rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        }
        return $this;
    }
    public function fetch($mode = null, $how = null)
    {
        $this->all = ('fetch_all' === $how);
        return $this;
    }
    public function get($key = '')
    {
        if ($this->all) {
            // PDODB answers no rows with false.
            return $this->rows ?: false;
        }
        return $this->rows[0][$key] ?? null;
    }
}

$db = new HostOverviewDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
$active = [1, 2, 3];

// 1. Scope reaches every query. Ping on, and the stub returns no rows, so
// the offline-list query is not run; section 3 covers it on a real DB.
// The fifth is the disk issues tile's list of hosts with a report (#2354);
// it finds none here, so the health query itself is not run.
$frag = '`hosts`.`hostID` IN (SELECT 7)';
HostManagement::overviewData($frag, true, $active);
$t->check('five queries run with no offline host', 5 === count($db->sql));
foreach ($db->sql as $i => $sql) {
    $t->check("query $i carries the scope fragment", false !== strpos($sql, $frag));
}
$db->reset();
HostManagement::overviewData(null, true, $active);
foreach ($db->sql as $i => $sql) {
    $t->check("unscoped query $i has no scope clause", false === strpos($sql, ' AND ('));
}
$t->check(
    'unscoped task count does not join hosts (hostless tasks count)',
    false === strpos($db->sql[2], 'JOIN `hosts`')
);

// 2. Pure counting.
$c = HostManagement::overviewCounts(
    [
        ['code' => '0', 'n' => 4],
        ['code' => (string)SOCKET_ECONNREFUSED, 'n' => 1],
        ['code' => (string)SOCKET_ETIMEDOUT, 'n' => 2],
        ['code' => null, 'n' => 3],
        ['code' => '', 'n' => 1]
    ],
    true
);
$t->check('hosts is every row', 11 === $c['hosts']);
$t->check('0 and ECONNREFUSED are online', 5 === $c['online']);
$t->check('ETIMEDOUT is offline', 2 === $c['offline']);
$t->check('NULL and empty are not checked', 4 === $c['unknown']);
$t->check(
    'the offline codes are listed for the name query',
    [(string)SOCKET_ETIMEDOUT] === $c['offlineCodes']
);
$c = HostManagement::overviewCounts([['code' => '113', 'n' => 2]], false);
$t->check(
    'lookup off: nothing online or offline, no code listed',
    0 === $c['online'] && 0 === $c['offline'] && [] === $c['offlineCodes']
        && 2 === $c['hosts']
);

// The agent host table (#2385), on the stub.
$db->reset();
HostManagement::overviewAgentHosts('`hosts`.`hostID` <> 9');
$t->check(
    'agent hosts: enrolled only, with the host scope',
    1 === count($db->sql)
        && false !== strpos($db->sql[0], "`hostAgentFingerprint` <> ''")
        && false !== strpos($db->sql[0], 'AND (`hosts`.`hostID` <> 9)')
);
$db->reset();
$t->check('agent hosts: no rows is an empty list', [] === HostManagement::overviewAgentHosts(null));

$dsn = getenv('FOG_TEST_DSN');
if (false === $dsn || '' === $dsn) {
    echo "SKIP  no FOG_TEST_DSN set; SQL semantics not executed\n";
    $t->finish();
}

// 3. Real SQL.
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$pdo = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$pdo->exec("SET SESSION sql_mode = ''");
// A scratch database per run, not TEMPORARY tables: MySQL cannot reference one
// TEMPORARY table twice in a query (error 1137), and HostDiskHealthManager does.
// The name carries the pid (#2532) and the tables never touch the DSN's own
// database.
$scratchDb = 'fog_host_overview_' . getmypid();
$pdo->exec("DROP DATABASE IF EXISTS `$scratchDb`");
$pdo->exec("CREATE DATABASE `$scratchDb`");
register_shutdown_function(static function () use ($pdo, $scratchDb) {
    $pdo->exec("DROP DATABASE IF EXISTS `$scratchDb`");
});
$pdo->exec("USE `$scratchDb`");
foreach (['hosts', 'tasks', 'hostDiskHealth'] as $table) {
    $create = (string)($manifest['tables'][$table]['create'] ?? '');
    if (0 !== stripos($create, 'CREATE TABLE')) {
        fwrite(STDERR, "FAIL: no CREATE TABLE for $table in the manifest.\n");
        exit(1);
    }
    $pdo->exec(portableCreate($pdo, $create));
}
$db->pdo = $pdo;

$off = SOCKET_ETIMEDOUT;
// Hosts 1-30 are offline (30 of them, to pass the cap), 31-32 online,
// 33 not checked, 34 pending, 35 offline and out of scope.
$values = [];
for ($i = 1; $i <= 30; $i++) {
    $values[] = sprintf(
        "(%d, 'off%02d', '10.0.0.%d', 0, '%d', '2026-12-0%d 10:00:00', '', '')",
        $i,
        $i,
        $i,
        $off,
        1 + ($i % 3)
    );
}
$values[] = "(31, 'on31', '', 0, '0', NULL, 'fp', '0.1.40')";
$values[] = "(32, 'on32', '', 0, '" . SOCKET_ECONNREFUSED . "', NULL, 'fp', '0.1.39')";
$values[] = "(33, 'new33', '', 0, NULL, NULL, 'fp', '')";
$values[] = "(34, 'pend34', '', 1, NULL, NULL, '', '')";
$values[] = "(35, 'away35', '', 0, '$off', NULL, 'fp', '0.1.40')";
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostIP`, `hostPending`, '
    . '`hostPingCode`, `hostLastPing`, `hostAgentFingerprint`, '
    . '`hostAgentVersion`) VALUES ' . implode(', ', $values)
);
// "Last Seen" is the newest of hostLastPing, hostLastCheckin and
// hostAgentCheckin. off30 pinged on 12-01 but its agent checked in on 12-09
// with no legacy check-in (NULL); off29 has a legacy check-in on 12-08.
$pdo->exec(
    "UPDATE `hosts` SET `hostAgentCheckin` = '2026-12-09 08:00:00' "
    . "WHERE `hostID` = 30"
);
$pdo->exec(
    "UPDATE `hosts` SET `hostLastCheckin` = '2026-12-08 08:00:00' "
    . "WHERE `hostID` = 29"
);
$pdo->exec(
    'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`) VALUES '
    // active, in scope / active, out of scope / done / active, hostless
    . '(1, 31, 1), (2, 35, 3), (3, 32, 4), (4, 0, 2)'
);
// Disk health (#2354): 31 failing on its latest report, 32 failed once but
// passed on its latest, 35 failing but out of scope, 34 pending.
$pdo->exec(
    'INSERT INTO `hostDiskHealth` (`hdhHostID`, `hdhTaskID`, `hdhDisk`, '
    . '`hdhResult`) VALUES '
    . "(31, 10, '/dev/sda', 'failing'), (31, 10, '/dev/sdb', 'passed'), "
    . "(32, 11, '/dev/sda', 'failing'), (32, 12, '/dev/sda', 'passed'), "
    . "(35, 13, '/dev/sda', 'failing'), (34, 14, '/dev/sda', 'failing')"
);

$inScope = '`hosts`.`hostID` <> 35';
$d = HostManagement::overviewData($inScope, true, $active);
$t->check('scoped: 33 hosts (pending and out-of-scope excluded)', 33 === $d['hosts']);
$t->check('scoped: 2 online', 2 === $d['online']);
$t->check('scoped: 30 offline', 30 === $d['offline']);
$t->check('scoped: 1 not checked', 1 === $d['unknown']);
$t->check('scoped: 1 pending', 1 === $d['pending']);
$t->check('scoped: 1 active task (no hostless, no out-of-scope)', 1 === $d['tasks']);
$t->check(
    'the offline list is capped',
    HostManagement::OVERVIEW_OFFLINE_ROWS === count($d['offlineHosts'])
);
$t->check(
    'the rest are counted',
    30 - HostManagement::OVERVIEW_OFFLINE_ROWS === $d['offlineMore']
);
$t->check(
    'Last Seen is the agent check-in when it is newer than the ping, and sorts first',
    'off30' === $d['offlineHosts'][0]['name']
        && 1 === preg_match('/^2026-12-09 (08:00:00|8:00:00 AM)/', $d['offlineHosts'][0]['lastseen'])
);
$t->check(
    'Last Seen is the legacy check-in when it is the newest, and sorts second',
    'off29' === $d['offlineHosts'][1]['name']
        && 1 === preg_match('/^2026-12-08 (08:00:00|8:00:00 AM)/', $d['offlineHosts'][1]['lastseen'])
);
$t->check(
    'then the ping, most recently seen first',
    '2026-12-03' === substr($d['offlineHosts'][2]['lastseen'], 0, 10)
);
$names = array_column($d['offlineHosts'], 'name');
$t->check('an out-of-scope host is never listed', !in_array('away35', $names, true));
$t->check('scoped agents: enrolled only', 3 === $d['agents']['total']);
$t->check(
    'scoped disk issues: 31 only (32 passed latest, 35 out of scope, 34 pending)',
    1 === $d['diskIssues']
);

$d = HostManagement::overviewData(null, true, $active);
$t->check('unscoped: 34 hosts', 34 === $d['hosts']);
$t->check('unscoped: 3 active tasks, hostless included', 3 === $d['tasks']);
$t->check('unscoped agents: 4 enrolled', 4 === $d['agents']['total']);
$t->check('unscoped disk issues: 31 and 35', 2 === $d['diskIssues']);
$v = array_column($d['agents']['versions'], 'count', 'version');
$t->check('version census: 2 on 0.1.40', 2 === $v['0.1.40']);
$t->check(
    'version order: highest first, unknown last',
    ['0.1.40', '0.1.39', ''] === array_map('strval', array_keys($v))
);

// The hide rule for temporary firmware hosts (#3146) takes hosts off the page
// and no task: a hostless task and the task of a hidden host still count.
$d = HostManagement::overviewData(null, true, $active, $inScope);
$t->check('a hidden host is not counted', 33 === $d['hosts'] && 3 === $d['agents']['total'] && 1 === $d['diskIssues']);
$t->check('every active task still counts', 3 === $d['tasks']);

$d = HostManagement::overviewData('1=0', true, $active);
$t->check(
    "'1=0' reaches nothing",
    0 === $d['hosts'] && 0 === $d['pending'] && 0 === $d['tasks']
        && 0 === $d['agents']['total'] && [] === $d['offlineHosts']
);

$d = HostManagement::overviewData(null, false, $active);
$t->check(
    'lookup off: no offline list',
    [] === $d['offlineHosts'] && 0 === $d['offline']
);

// The agent host table (#2385): the same hosts the census counts.
$rows = HostManagement::overviewAgentHosts($inScope);
$t->check('agent hosts: scoped rows match the census', 3 === count($rows));
$t->check(
    'agent hosts: an out-of-scope host is never listed',
    !in_array('away35', array_column($rows, 'name'), true)
);
$rows = HostManagement::overviewAgentHosts(null);
$t->check('agent hosts: unscoped, every enrolled host', 4 === count($rows));
$t->check("agent hosts: '1=0' lists nothing", [] === HostManagement::overviewAgentHosts('1=0'));

$t->finish();
