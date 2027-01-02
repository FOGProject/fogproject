<?php
/**
 * A registered host that joins a multicast session by name takes the
 * session's Shutdown setting.
 *
 * Multicast Image stores the Session Shutdown box in msShutdown
 * (MulticastSession 'shutdown'). The hostless join already read it
 * (IpxeBootMenu, the $mc branch). A registered host that joins by name did
 * not: Host::createImagePackage() took $shutdown only from the caller, so
 * every registered host that joined rebooted after the deploy however the
 * box was set (fogproject#2213, part 3).
 *
 * Both callers reach the same method with sessionjoin true: the boot menu
 * join (IpxeBootMenu::multijoin()) and POST /host/{id}/task with a session
 * name. So the rule lives in Host::createImagePackage(), where the session is
 * looked up, and this test drives that method over the fake database. It
 * reads the shutdown value of the `tasks` INSERT, the row the client acts on.
 *
 * Usage: php tests/multijoin-honors-session-shutdown.test.php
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

use FOG\Base\FOGCore;
use FOG\Items\Host;
use FOG\Items\MulticastSession;
use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

// Host::createImagePackage() can end the process when it does not rethrow. A
// run that ends before its final report must fail, not read as a pass.
$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('multijoin-honors-session-shutdown');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * Stands in for FOGURLRequests: the master node lookup asks whether the node
 * is reachable, and the answer here is always yes.
 */
class AlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new AlwaysOnline());

/**
 * One database row for $class: every column the model declares, '' unless
 * $values names it. A load runs arrayChangeKey() over the whole field map, so
 * a row missing a column warns on every read.
 */
function row($class, array $values)
{
    $obj = FOGCore::getClass($class);
    $p = new \ReflectionProperty($obj, 'databaseFields');
    $p->setAccessible(true);
    $row = [];
    foreach ($p->getValue($obj) as $column) {
        $row[$column] = '';
    }
    return array_merge($row, $values);
}

// The fixture: host 1 is assigned image 7, whose primary storage group 3 has
// node 5 as its enabled master. Session 9, named "lab", is queued for that
// image and group, expects 2 clients and has none, so it is joinable. Its
// msShutdown is the value under test, read live from $GLOBALS['msShutdown'].
$GLOBALS['msShutdown'] = 0;
$imageRow = row('Image', ['imageID' => 7, 'imageName' => 'win',
    'imagePath' => 'win', 'imageEnabled' => 1, 'imageTypeID' => 1,
    'imagePartitionTypeID' => 1, 'imageOSID' => 9, 'imageFormat' => 0,
    'imageProtect' => 0,
    'imageTypeName' => 'Single Disk', 'imageTypeValue' => 1,
    'imagePartitionTypeName' => 'Everything', 'imagePartitionTypeValue' => 1]);
$macRow = row('MACAddressAssociation', ['hmID' => 1, 'hmHostID' => 1,
    'hmMAC' => '00:11:22:33:44:55', 'hmPrimary' => 1]);
$fixture = [
    'hosts' => [
        array_merge($imageRow, $macRow, row('Host', ['hostID' => 1,
            'hostName' => 'host1', 'hostImage' => 7, 'hostPending' => 0])),
    ],
    'hostMAC' => [$macRow],
    'images' => [$imageRow],
    'imageGroupAssoc' => [['igaID' => 1, 'igaImageID' => 7,
        'igaStorageGroupID' => 3, 'igaPrimary' => 1]],
    'nfsGroups' => [row('StorageGroup', ['ngID' => 3, 'ngName' => 'default'])],
    'nfsGroupMembers' => [row('StorageNode', ['ngmID' => 5,
        'ngmMemberName' => 'master', 'ngmGroupID' => 3, 'ngmIsMasterNode' => 1,
        'ngmIsEnabled' => 1, 'ngmHostname' => '10.0.0.1', 'ngmInterface' => 'eth0',
        'ngmRootPath' => '/images', 'ngmFTPPath' => '/images', 'ngmUser' => 'fog',
        'ngmPass' => 'x', 'ngmMaxClients' => 10])],
    'taskTypes' => [
        row('TaskType', ['ttID' => 8, 'ttName' => 'Multicast', 'ttIcon' => 'm.png',
            'ttType' => 'down', 'ttIsAccess' => 'both']),
    ],
];
// The session rows are built per read so the responder sees the live flag.
// With $GLOBALS['twin'], session 8 has the same name, comes first, and has its
// Shutdown box clear, so the shutdown value tells which session was joined.
$GLOBALS['twin'] = false;
$sessionRows = function () {
    $one = row('MulticastSession', ['msID' => 9, 'msName' => 'lab',
        'msImage' => 7, 'msNFSGroupID' => 3, 'msState' => 0,
        'msSessClients' => 2, 'msClients' => 0,
        'msShutdown' => $GLOBALS['msShutdown']]);
    return $GLOBALS['twin']
        ? [array_merge($one, ['msID' => 8, 'msShutdown' => 0]), $one]
        : [$one];
};
// Route::getList() prepares on the raw PDO handle, not on query(). Answer
// those from the same fixture.
$db->pdo = new class($fixture, $sessionRows) extends FogFakePdo {
    private $fx;
    private $session;
    public function __construct(array $fx, $session)
    {
        $this->fx = $fx;
        $this->session = $session;
    }
    public function prepare($sql)
    {
        $this->log[] = $sql;
        $lock = $this->lockStatement($sql);
        if (null !== $lock) {
            return $lock;
        }
        preg_match('/FROM `(\w+)`/', $sql, $m);
        $table = $m[1] ?? '';
        $rows = 'multicastSessions' === $table
            ? ($this->session)()
            : ($this->fx[$table] ?? []);
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            $n = count($rows);
            return new FogFakeStatement([[0 => $n, 'cnt' => $n, 'total' => $n]]);
        }
        if (preg_match_all('/JOIN `(\w+)`/', $sql, $j)) {
            foreach ($j[1] as $joined) {
                foreach ($rows as &$r) {
                    $r = array_merge($this->fx[$joined][0] ?? [], $r);
                }
                unset($r);
            }
        }
        return new FogFakeStatement($rows);
    }
};

$inserts = [];
$db->responder = function ($sql, $params) use ($fixture, $sessionRows, &$inserts) {
    if (preg_match('/^\s*INSERT INTO `(\w+)`/i', $sql, $m)) {
        $inserts[] = ['table' => $m[1], 'sql' => $sql, 'params' => $params];
        return [];
    }
    if (preg_match('/^\s*UPDATE `(\w+)`/i', $sql, $m)) {
        return [];
    }
    if (false !== stripos($sql, 'information_schema')) {
        return [];
    }
    if (!preg_match('/FROM `(\w+)`/i', $sql, $m)) {
        return null;
    }
    $table = $m[1];
    if (preg_match('/SELECT\s+COUNT/i', $sql)) {
        return [['total' => 0, 'cnt' => 0, 0 => 0]];
    }
    if ('globalSettings' === $table || 'tasks' === $table) {
        return [];
    }
    $rows = 'multicastSessions' === $table
        ? $sessionRows()
        : ($fixture[$table] ?? []);
    // A single-entity load reads fetch()->get() as ONE row; a manager find
    // reads a list. Tell them apart by the load's shape.
    if (preg_match('/WHERE `(\w+)`=:id\b/', $sql, $m)) {
        $id = $params[':id'] ?? $params['id'] ?? null;
        foreach ($rows as $row) {
            if ((string)($row[$m[1]] ?? '') === (string)$id) {
                return $row;
            }
        }
        return [];
    }
    return $rows;
};

/**
 * Task host 1 into session "lab" by name, the way both callers do. Returns the
 * shutdown value of the `tasks` INSERT, or a string saying what went wrong.
 *
 * @param mixed $flag   msShutdown as the database returns it
 * @param bool  $caller the $shutdown argument the caller passes
 * @param mixed $join   the $sessionjoin argument the caller passes
 *
 * @return mixed
 */
function joinLab($flag, $caller, $join = true)
{
    global $inserts;
    $GLOBALS['msShutdown'] = $flag;
    $inserts = [];
    Route::indiv('tasktype', 8);
    $multicast = json_decode(Route::getData());
    try {
        (new Host(1))->createImagePackage(
            $multicast,
            'lab',
            $caller,
            false,
            false,
            false,
            'user',
            '',
            $join
        );
    } catch (\Exception $e) {
        return 'threw: ' . $e->getMessage();
    }
    // The responder fills $inserts by reference; read it back through
    // $GLOBALS so the analyzer does not take it for the empty array above.
    foreach ($GLOBALS['inserts'] as $ins) {
        if ('tasks' !== $ins['table']) {
            continue;
        }
        foreach ($ins['params'] as $key => $val) {
            if (preg_match('/^:?taskShutdown_insert$/', $key)) {
                return (int)$val;
            }
        }
        // An unset flag is left out of the INSERT, so the column default (0)
        // applies.
        return 0;
    }
    return 'no tasks INSERT';
}

$got = joinLab(1, false);
$t->check(
    'session Shutdown ticked: the joined host task shuts down (got: '
    . var_export($got, true) . ')',
    1 === $got
);
$got = joinLab('1', false);
$t->check(
    "session Shutdown ticked, read back as '1': shutdown (got: "
    . var_export($got, true) . ')',
    1 === $got
);
$got = joinLab('0', false);
$t->check(
    "session Shutdown not ticked, read back as '0': reboots (got: "
    . var_export($got, true) . ')',
    0 === $got
);
$got = joinLab(0, true);
$t->check(
    'caller asks for shutdown, session box not ticked: still shutdown (got: '
    . var_export($got, true) . ')',
    1 === $got
);

// Two sessions named "lab". The boot menu knows which one the PIN opens.
$GLOBALS['twin'] = true;
$t->check('the name alone takes the first of two sessions', 0 === joinLab(1, false));
$got = joinLab(1, false, new MulticastSession(9));
$t->check('a known session is joined, not its namesake (got: ' . var_export($got, true) . ')', 1 === $got);
$got = joinLab(1, false, (new MulticastSession())->set('id', 99));
$t->check(
    'a session of another storage group falls back to the name (got: ' . var_export($got, true) . ')',
    0 === $got
);

$GLOBALS['reported'] = true;
$t->finish();
