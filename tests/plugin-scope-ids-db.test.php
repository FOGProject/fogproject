<?php
/**
 * A plugin that bounds hosts with API_SCOPE_WHERE alone also protects the
 * hosts its user cannot see from a group edit.
 *
 * PUT /fog/group/<id> with a `hosts` list removes the members the list leaves
 * out, but never one the caller cannot see. It finds those with
 * Authorization::scopedObjectIDs(), which asked only API_SCOPE_IDS. A plugin
 * that answers only the fragment, as the plugin guide prefers, was not heard:
 * the edit removed the hidden host and answered 200.
 *
 * The request builds the REAL router in a php-cgi child against a scratch
 * database (tests/lib/api-write-safety-db.php), so the fragment runs as SQL.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/plugin-scope-ids-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Called by apiRouteChild() before the request runs: a plugin that hides
 * host 2, and answers no other scope event.
 *
 * @param object $db the fake database (unused: the child has a real one)
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    if ('1' !== (string)getenv('SNAP_HIDE_HOST_2')) {
        return;
    }
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class extends \FOG\Base\HookManager {
            public function processEvent($event, $arguments = [])
            {
                if ('API_SCOPE_WHERE' === $event && 'host' === $arguments['classname']) {
                    $arguments['where'] = $arguments['idExpr'] . ' <> 2';
                    return;
                }
                parent::processEvent($event, $arguments);
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP plugin scope ids db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'lab-1'), (2, 'lab-2'), (3, 'lab-3')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'lab')");

/**
 * Fills group 1 with hosts 1, 2 and 3, sends the edit, returns the members.
 */
$edit = static function (array $hosts, array $env) use ($db, $pdo, $t) {
    $pdo->exec('DELETE FROM `groupMembers`');
    $pdo->exec('INSERT INTO `groupMembers` (`gmGroupID`, `gmHostID`) VALUES (1, 1), (1, 2), (1, 3)');
    $r = wsafeRequest(
        __FILE__,
        $db,
        'PUT',
        '/fog/group/1',
        json_encode(['hosts' => $hosts]),
        $env + ['SNAP_PERMS' => 'group.view,group.edit,host.view,host.edit']
    );
    $t->check('the edit answers 200, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), 200 === $r['status']);

    return array_map(
        'intval',
        $pdo->query('SELECT `gmHostID` FROM `groupMembers` WHERE `gmGroupID` = 1 ORDER BY `gmHostID`')
            ->fetchAll(\PDO::FETCH_COLUMN)
    );
};

$left = $edit([1], ['SNAP_HIDE_HOST_2' => '1']);
$t->check('the hidden host stays and the visible one goes, got ' . json_encode($left), [1, 2] === $left);
$left = $edit([1], []);
$t->check('with no boundary both go, got ' . json_encode($left), [1] === $left);

$t->finish();
