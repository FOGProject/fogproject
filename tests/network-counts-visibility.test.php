<?php
/**
 * The reads behind the DHCP Scopes counts, and the visibility decision they
 * share.
 *
 * #2313 phase 6. No test here overrides the access decision. What runs the
 * real decision, for a scoped and an unrestricted user, is
 * tests/network-leases-db.test.php against a real database (it runs when
 * FOG_TEST_DSN is set). This file pins what a fake database can: the task
 * read binds the four active states in one query, and hostsByMAC() and
 * hostAddresses() both take the one private visibility decision, which still
 * asks Authorization::isUnrestricted() and Route::getIds('host', false).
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

use FOG\Managers\TaskManager;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-counts-visibility');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * A statement that answers one canned list of host IDs.
 */
class CountsFakeStmt
{
    /** @var array */
    public $bound = [];

    public function execute($args = [])
    {
        $this->bound = $args;
        return true;
    }

    public function fetchAll($mode = null)
    {
        return ['1', '1', '3'];
    }

    public function closeCursor()
    {
        return true;
    }
}

/**
 * A database whose link() records the SQL it is asked to prepare.
 */
class CountsFakeDb extends FogFakeDb
{
    /** @var array */
    public $sql = [];
    /** @var array */
    public $stmts = [];

    public function link()
    {
        return $this;
    }

    public function prepare($sql)
    {
        $this->sql[] = $sql;
        return $this->stmts[] = new CountsFakeStmt();
    }
}

$db = new CountsFakeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);

$ids = (new TaskManager())->activeTaskHostIDs();
$t->check('activeTaskHostIDs() returns one int host ID per task', [1, 1, 3] === $ids);
$t->check('and runs one query', 1 === count($db->sql));
$t->check('which binds the queued, checked-in and progress states', [0, 1, 2, 3] === $db->stmts[0]->bound);
$t->check(
    'and reads taskStateID (the real column; the DB test builds tasks from the manifest) with no per-row query',
    false !== strpos($db->sql[0], 'WHERE `taskStateID` IN (?,?,?,?)')
);

$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkLeaseManager.php');
$t->check(
    'hostsByMAC(), hostAddresses() and hostPins() take the one visibility decision',
    3 === substr_count($src, '$this->_visibleHostIds()')
);
$t->check(
    'the decision is private, so nothing overrides it',
    1 === preg_match('/private function _visibleHostIds\(\)/', $src)
    && false === strpos($src, 'protected function _visibleHostIds')
);
$t->check(
    'and it is still isUnrestricted() or the host ids Route::getIds returns',
    1 === preg_match(
        "/function _visibleHostIds\(\).*?if \(Authorization::isUnrestricted\(\)\) \{\s*return null;\s*\}.*?Route::getIds\('host', false\)/s",
        $src
    )
);
$t->check('the task read is not on the lease manager', false === strpos($src, 'activeTaskHostIDs'));

$t->finish();
