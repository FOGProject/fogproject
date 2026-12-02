<?php
/**
 * The host and task counts of the DHCP Scopes page respect host visibility.
 *
 * #2313 phase 6. A user who may see only some hosts must get counts over
 * those hosts. hostAddresses() drops every host the user may not see, and
 * the task count follows the hosts, so a task of a hidden host counts
 * nowhere. The decision itself is _visibleHostIds(), the one hostsByMAC()
 * already used; two source checks pin that both read it and that it still
 * asks Authorization::isUnrestricted() and Route::getIds('host', false).
 * The full path against a real database is tests/network-leases-db.test.php.
 *
 * Usage: php tests/network-counts-visibility.test.php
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

use FOG\Managers\NetworkLeaseManager;
use FOG\Net\NetworkCounts;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-counts-visibility');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * A statement that answers one canned result.
 */
class CountsFakeStmt
{
    /** @var array */
    public $rows;
    /** @var array */
    public $bound = [];

    /**
     * @param array $rows the rows
     */
    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function execute($args = [])
    {
        $this->bound = $args;
        return true;
    }

    public function fetchAll($mode = null)
    {
        if (\PDO::FETCH_COLUMN === $mode) {
            return array_column($this->rows, 'taskHostID');
        }
        return $this->rows;
    }

    public function closeCursor()
    {
        return true;
    }
}

/**
 * A database whose link() answers the two reads and records the SQL.
 */
class CountsFakeDb extends FogFakeDb
{
    /** @var array */
    public $sql = [];
    /** @var array */
    public $stmts = [];
    /** @var array */
    public $hosts = [];
    /** @var array */
    public $tasks = [];

    public function link()
    {
        return $this;
    }

    public function prepare($sql)
    {
        $this->sql[] = $sql;
        $stmt = new CountsFakeStmt(
            false !== strpos($sql, 'FROM `tasks`') ? $this->tasks : $this->hosts
        );
        $this->stmts[] = $stmt;
        return $stmt;
    }
}

/**
 * The manager with the visible set injected.
 */
class CountsManager extends NetworkLeaseManager
{
    /** @var array|null */
    public $visible = null;

    protected function _visibleHostIds()
    {
        return $this->visible;
    }
}

$db = new CountsFakeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
$db->hosts = [
    ['hostID' => '1', 'hostIP' => '10.0.0.5'],
    ['hostID' => '2', 'hostIP' => '10.0.0.6'],
    ['hostID' => '3', 'hostIP' => '10.0.0.7'],
];
$db->tasks = [
    ['taskHostID' => '1'], ['taskHostID' => '2'], ['taskHostID' => '3'], ['taskHostID' => '3'],
];
$net = [['key' => 'a', 'network' => '10.0.0.0', 'prefix' => 24]];

// The constructor derives an entity class from the class name, and a test
// subclass has none. Neither read below uses what the constructor sets up.
$mgr = (new \ReflectionClass(CountsManager::class))->newInstanceWithoutConstructor();
$all = $mgr->hostAddresses();
$t->check('an unrestricted user gets every host', [1 => '10.0.0.5', 2 => '10.0.0.6', 3 => '10.0.0.7'] === $all);
$r = NetworkCounts::count($all, $mgr->activeTaskHostIDs(), [], [], $net);
$t->check('and counts 3 hosts and 4 tasks', 3 === $r['a']['hosts'] && 4 === $r['a']['tasks']);

$mgr->visible = [1 => true, 3 => true];
$some = $mgr->hostAddresses();
$t->check('a restricted user gets only the visible hosts', [1 => '10.0.0.5', 3 => '10.0.0.7'] === $some);
$r = NetworkCounts::count($some, $mgr->activeTaskHostIDs(), [], [], $net);
$t->check('the counts use only the 2 visible hosts and their 3 tasks', 2 === $r['a']['hosts'] && 3 === $r['a']['tasks']);

$mgr->visible = [];
$none = $mgr->hostAddresses();
$r = NetworkCounts::count($none, $mgr->activeTaskHostIDs(), [], [], $net);
$t->check('a user who sees no host counts no host and no task', [] === $none && 0 === $r['a']['hosts'] && 0 === $r['a']['tasks']);

$t->check('the reads are one host query and one task query per call, no per-row query', 6 === count($db->sql));
$t->check('the task query binds the queued, checked-in and progress states', [0, 1, 2, 3] === $db->stmts[1]->bound);
$t->check(
    'the task query reads the indexed taskState and no Host object is built',
    false !== strpos($db->sql[1], 'WHERE `taskState` IN (?,?,?,?)')
);

$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkLeaseManager.php');
$t->check(
    'hostsByMAC() and hostAddresses() both take the one visibility decision',
    2 === substr_count($src, '$this->_visibleHostIds()')
);
$t->check(
    'and that decision is still isUnrestricted() or the host ids Route::getIds returns',
    1 === preg_match(
        "/function _visibleHostIds\(\).*?if \(Authorization::isUnrestricted\(\)\) \{\s*return null;\s*\}.*?Route::getIds\('host', false\)/s",
        $src
    )
);

$t->finish();
