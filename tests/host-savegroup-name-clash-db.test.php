<?php
/**
 * The host list's "add to a new group" never merges into a group that took
 * the name (#2928, scorecard row 76).
 *
 * THE BUG THIS GUARDS. HostManagement::saveGroup() resolves a typed name that
 * already names a group to that group, and creates the rest. It saved each new
 * group with the upsert (INSERT ... ON DUPLICATE KEY UPDATE) on `groupName`.
 * A group made between the lookup and the save was not refused: the new Group
 * object has no baseline, so the whole-list diff dropped the other group's
 * members and added the selected hosts, on a group the scope check never saw.
 *
 * Now the save is a plain INSERT through FOGPage::savePlainInsert(). A clash
 * answers 400 "Could not create the group" and the rival group keeps its
 * members.
 *
 * This drives the real saveGroup() through the page, against a real scratch
 * database, with the page's response captured (tests/lib/edit-field-db.php).
 * The control runs first: the race seam in tests/lib/api-route-cgi.php fires
 * once per process.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-savegroup-name-clash-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host saveGroup name clash: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

$pdo = efdBoot('sgclash');
// After efdBoot(): included first, it leaves the framework unable to bind.
require_once __DIR__ . '/lib/api-route-cgi.php';
$t = new FogChecks();

// The race seam needs the connection that carries it. Same database, same
// binding as efdBoot() made.
$database = 'fog_editfield_sgclash_' . getmypid();
// Hold the PDODB efdBoot() bound: PDODB's destructor closes the shared static
// link, so letting go of it would null the link the next line sets.
$keepDbProp = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'DB');
$keepDbProp->setAccessible(true);
$keepDb = $keepDbProp->getValue();
apiRouteBindRealDb($database);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

/** The real host page, stubbed as EfdPageStub says. */
class SgcHostPage extends \FOG\Pages\HostManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'sgc-host-one'), (2, 'sgc-host-two')");
$members = static function ($groupID) use ($pdo) {
    $s = $pdo->prepare('SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` = ? ORDER BY 1');
    $s->execute([$groupID]);

    return json_encode(array_map('intval', $s->fetchAll(\PDO::FETCH_COLUMN)));
};
/**
 * Posts the host list's modal for one host and one new group name.
 *
 * @param string $name the new group's name
 *
 * @return array [status, body]
 */
$post = static function ($name) {
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'saveGroup';
    $GLOBALS['filter_input_array_fixture'] = [
        'groups' => [],
        'hosts' => ['1'],
        'groups_new' => [$name],
    ];
    $GLOBALS['filter_input_fixture'][INPUT_POST] = [];
    try {
        (new SgcHostPage())->saveGroup();
    } catch (\EfdSent $sent) {
        return [$sent->status, $sent->body];
    }

    return [0, []];
};

// Control: a free name creates the group with the selected host.
list($status, $body) = $post('sgc-fresh');
$t->check('control: a new group answers 202 (got ' . $status . ')', 202 === $status);
$fresh = (int)$pdo->query("SELECT `groupID` FROM `groups` WHERE `groupName` = 'sgc-fresh'")->fetchColumn();
$t->check('control: the group exists with the selected host', $fresh > 0 && '[1]' === $members($fresh));

// The race, last: no group has the name when saveGroup() looks, a group with
// its own member has it when saveGroup() inserts.
$pdo->exec("INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (2, 900)");
putenv('SNAP_RACE_MATCH=/^\s*INSERT INTO `groups`/');
putenv(
    'SNAP_RACE_SQL=INSERT INTO `groups` (`groupID`, `groupName`, `groupDesc`) '
    . "VALUES (900, 'sgc-race', 'rival')"
);
putenv('SNAP_RACE_OWN_CONN=1');
list($status, $body) = $post('sgc-race');
putenv('SNAP_RACE_MATCH');
putenv('SNAP_RACE_SQL');
putenv('SNAP_RACE_OWN_CONN');
$t->check('race: answers 400 (got ' . $status . ')', 400 === $status);
$t->check(
    'race: the error says "Could not create the group" (got ' . json_encode($body) . ')',
    0 === strpos((string)($body['error'] ?? ''), 'Could not create the group "sgc-race"')
);
$t->check('race: the rival group keeps its members', '[2]' === $members(900));
$t->check(
    'race: the rival group keeps its description',
    'rival' === (string)$pdo->query('SELECT `groupDesc` FROM `groups` WHERE `groupID` = 900')->fetchColumn()
);

$t->finish();
