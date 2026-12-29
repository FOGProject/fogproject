<?php
/**
 * User::networkAllows() refuses when it cannot read the role networks.
 *
 * A failed read gave an empty list, and an empty list means "no limit". So an
 * account could sign in from an address that its roles refuse.
 *
 * The real PDODB runs on in-memory SQLite. SQLite has its own error numbers,
 * so the cases set the code that MySQL gives.
 *
 * Requires no database server.
 *
 * Usage: php tests/role-networks-failed-read.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Db\PDODB;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('role-networks-failed-read');

/**
 * PDODB, with reads of the roles that fail on request.
 */
class FailingRolesDb extends PDODB
{
    /**
     * The MySQL error code of the next read of the roles, 0 for none.
     *
     * @var int
     */
    public $fail = 0;
    /**
     * Whether the read fails in execute(). It fails in prepare() otherwise.
     *
     * @var bool
     */
    public $inExecute = false;
    /**
     * Runs the statement, changed to one that fails when it is to fail.
     *
     * @param string $sql       the statement
     * @param array  $data      the values for vsprintf()
     * @param array  $paramvals the bound values
     *
     * @return PDODB
     */
    public function query($sql, $data = [], $paramvals = [])
    {
        if ($this->fail < 1 || false === strpos($sql, 'rAllowedNetworks')) {
            return parent::query($sql, $data, $paramvals);
        }
        parent::query(
            $this->inExecute
                ? $sql . ' AND abs(-9223372036854775807 - 1) > 0'
                : str_replace('`roles`', '`no_such_table`', $sql),
            $data,
            $paramvals
        );
        $this->errorCode = $this->fail;
        return $this;
    }
}

$t = new FogChecks();
if (!extension_loaded('pdo_sqlite')) {
    // Not a skip: this is the only test of the refusal.
    $t->check('pdo_sqlite is loaded', false);
    $t->finish();
}

$lite = new \PDO('sqlite::memory:');
$lite->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
foreach ([
    'CREATE TABLE `roles` (`rID` INTEGER PRIMARY KEY, `rAllowedNetworks` TEXT)',
    'CREATE TABLE `roleUserAssoc` (`ruaRoleID` INTEGER, `ruaUserID` INTEGER)',
    'CREATE TABLE `roleUserGroupAssoc` (`rugRoleID` INTEGER, `rugGroupID` INTEGER)',
    'CREATE TABLE `userGroupMembers` (`ugmGroupID` INTEGER, `ugmUserID` INTEGER)',
    "INSERT INTO `roles` VALUES (1, '10.0.0.0/8'), (2, '')",
    'INSERT INTO `roleUserAssoc` VALUES (1, 7), (2, 8)',
    // The failure in execute() needs a row to work on.
    'INSERT INTO `roleUserGroupAssoc` VALUES (2, 5)',
    'INSERT INTO `userGroupMembers` VALUES (5, 7), (5, 8)',
] as $sql) {
    $lite->exec($sql);
}
FogTestHarness::setStatic(PDODB::class, '_link', $lite);
FogTestHarness::setStatic(PDODB::class, '_dbName', 'main');
$db = new FailingRolesDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);

/**
 * Whether a user may come from an address, with no cached answer.
 *
 * @param int    $userID The user.
 * @param string $ip     The address.
 *
 * @return bool
 */
$allows = static function (int $userID, string $ip) use ($db): bool {
    FogTestHarness::setStatic(User::class, '_networkCache', []);
    $fail = $db->fail;
    $db->fail = 0;
    $user = new User();
    $user->set('id', $userID);
    $db->fail = $fail;
    return $user->networkAllows($ip);
};

$t->check('an address on the list is allowed', $allows(7, '10.1.2.3'));
$t->check('an address off the list is refused', !$allows(7, '192.0.2.1'));
$t->check('a user with no list is allowed', $allows(8, '192.0.2.1'));

foreach ([false, true] as $inExecute) {
    $db->inExecute = $inExecute;
    $where = $inExecute ? 'execute()' : 'prepare()';
    // 2006: the server has gone away. 1213: a deadlock.
    foreach ([2006, 1213] as $code) {
        $db->fail = $code;
        $t->check("error $code in $where refuses a user with a list", !$allows(7, '192.0.2.1'));
        $t->check("error $code in $where refuses a user with no list too", !$allows(8, '192.0.2.1'));
    }
}

$db->inExecute = false;
$db->fail = 2006;
FogTestHarness::setStatic(User::class, '_networkCache', []);
$user = new User();
$user->set('id', 7);
$t->check('the failed read refuses', !$user->networkAllows('10.1.2.3'));
$t->check(
    'the refusal names the database, not the network',
    false !== strpos($user->networkRefusalText('off the list'), 'could not be read')
);
$db->fail = 0;
$t->check('it is not kept: the next read decides', $user->networkAllows('10.1.2.3'));

// The administrator of a server that waits for its schema update.
foreach ([1146 => 'table', 1054 => 'column'] as $code => $what) {
    $db->fail = $code;
    $t->check("a missing $what is no limit, before the schema update", $allows(8, '192.0.2.1'));
}

$t->finish();
