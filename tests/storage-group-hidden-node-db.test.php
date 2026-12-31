<?php
/**
 * A node that a plugin hides from the user stays where it is (#4582).
 *
 * The Storage Nodes tab of a storage group moves nodes and picks a master. Its
 * list shows only the nodes that the user may see, but a post can name any ID.
 * The hidden node must not move, must not become the master, and must not lose
 * the master flag, there and on the node pages. The boundary is off in the CLI, so each case is a real post in one php-cgi process.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: php tests/storage-group-hidden-node-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\CSRF;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Pages\StorageGroupManagement;
use FOG\Pages\StorageNodeManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hidden node of a storage group: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/** Stands in for FOGURLRequests: no node answers, and nothing is sent. */
class HiddenNodeRequests
{
    /**
     * @param mixed $urls the addresses
     *
     * @return bool[]
     */
    public function isAvailable($urls)
    {
        return array_fill(0, count((array)$urls), false);
    }
}

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('hidden-node-child');
    $link = efdConnect((string)getenv('HN_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('HN_DB'));
    // A plugin never limits a user who may do everything.
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => json_decode((string)getenv('HN_CAN'), true)]);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HiddenNodeRequests());
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    \FOG\Base\FOGBase::$scriptname = '/fog/management/index.php';
    // The plugin: its answer for the storage nodes.
    $answer = json_decode((string)getenv('HN_ANSWER'), true);
    foreach ($answer as $event => $value) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            $event,
            static function ($arguments) use ($event, $value) {
                if ('storagenode' === $arguments['classname']) {
                    $arguments['API_SCOPE_IDS' === $event ? 'ids' : 'where'] = $value;
                }
            }
        );
    }
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $_POST;
    $GLOBALS['filter_input_array_fixture'] = $_POST;
    $_SESSION[CSRF::SESSION_KEY] = 'hn-token';
    list($node, $handler, $id) = explode(':', $_GET['case']);
    $GLOBALS['id'] = (int)$id;
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'edit';
    $isGroup = 'storagegroup' === $node;
    $GLOBALS['tab'] = $isGroup ? 'storagegroup-storagenode' : 'storagenode-general';
    $page = (new \ReflectionClass($isGroup ? StorageGroupManagement::class : StorageNodeManagement::class))
        ->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, $isGroup ? new StorageGroup(1) : new StorageNode((int)$id));
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->$handler();
    exit;
}

$pdo = efdBoot('hiddennode');
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the page cases did not run');
    $t->skip('no php-cgi binary');
}
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'one'), (2, 'two')");
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();

/**
 * Posts to a page, the tab of group 1 when $case names no other.
 * $rows is node ID => [group, is a master, is enabled].
 * Gives the status, the error or message, and the roles after it.
 */
$limited = ['storagegroup.view', 'storagegroup.edit', 'storagenode.view', 'storagenode.edit', 'storagenode.create'];
$ask = static function (
    array $answer,
    array $post,
    array $rows,
    string $case = 'storagegroup:editPost:1',
    ?array $can = null
) use ($pdo, $database, $limited) {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    foreach ($rows as $id => $row) {
        list($group, $master, $enabled) = $row + [2 => 1];
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,'
            . ' `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmSshPort`, `ngmFtpPort`)'
            . " VALUES ($id, 'node$id', $group, '$master', '$enabled', '/images', '/images', '192.0.2.$id', 'u', 'p', 10, 22, 21)"
        );
    }
    $env = [
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_CSRF_TOKEN' => 'hn-token',
        'HN_DB' => $database,
        'HN_ANSWER' => json_encode($answer),
        'HN_CAN' => json_encode($can ?? $limited),
    ];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    $got = problemCgi(__FILE__, $case, $env, http_build_query($post));
    $body = (array)json_decode($got['body'], true);
    $roles = [];
    foreach ($pdo->query('SELECT `ngmID`, `ngmGroupID`, `ngmIsMasterNode` FROM `nfsGroupMembers` ORDER BY `ngmID`')->fetchAll(\PDO::FETCH_NUM) as $row) {
        $roles[(int)$row[0]] = $row[1] . '/' . (int)$row[2];
    }
    return [$got['status'], (string)($body['error'] ?? $body['warning'] ?? $body['msg'] ?? $got['body'] . $got['log']), $roles];
};
$check = static function (string $what, array $got, int $status, array $roles, string $says) use ($t) {
    $t->check("$what: " . substr((string)json_encode($got), 0, 500), $status === $got[0] && $roles === $got[2] && false !== strpos($got[1], $says));
};

$rows = [1 => [1, 1], 2 => [2, 0], 3 => [2, 0]];
$move = static function (array $ids): array {
    return ['confirmadd' => '1', 'additems' => $ids];
};
$check('no plugin: both nodes move', $ask([], $move([2, 3]), $rows), 202, [1 => '1/1', 2 => '1/0', 3 => '1/0'], 'updated');
foreach ([
    'API_SCOPE_WHERE' => '`nfsGroupMembers`.`ngmID` <> 2',
    'API_SCOPE_IDS' => [1, 3],
] as $event => $value) {
    $hides = [$event => $value];
    $check("$event, the hidden node alone: nothing moves", $ask($hides, $move([2]), $rows), 202, [1 => '1/1', 2 => '2/0', 3 => '2/0'], 'updated');
    $check("$event, with another node: only that one moves", $ask($hides, $move([2, 3]), $rows), 202, [1 => '1/1', 2 => '2/0', 3 => '1/0'], 'updated');
    $check(
        "$event, the hidden node as the master",
        $ask($hides, ['confirmmaster' => '1', 'master' => '2'], [1 => [1, 1], 2 => [1, 0]]),
        400,
        [1 => '1/1', 2 => '1/0'],
        'not in this storage group'
    );
    $check(
        "$event, a node that the user sees as the master",
        $ask($hides, ['confirmmaster' => '1', 'master' => '3'], [1 => [1, 1], 3 => [1, 0]]),
        202,
        [1 => '1/0', 3 => '1/1'],
        'node1'
    );
}

// A master that the user may not see keeps the flag. Node 2 is hidden.
$refusal = 'Another storage node is the master node of this storage group';
$hides = ['API_SCOPE_WHERE' => '`nfsGroupMembers`.`ngmID` <> 2'];
$choose = static function (string $master): array {
    return ['confirmmaster' => '1', 'master' => $master];
};
// The General tab of node 1, as a browser posts it. $boxes are the ticked boxes.
$form = static function (array $boxes, int $group = 1): array {
    return array_fill_keys($boxes, 'on') + ['storagenode' => 'node1', 'ip' => '192.0.2.1', 'user' => 'u',
        'storagegroupID' => (string)$group, 'maxClients' => '11', 'path' => '/images', 'ftppath' => '/images',
        'sshport' => '22', 'ftpport' => '21'];
};
$on = ['isMaster', 'isEnabled'];
$edit = 'storagenode:editPost:1';
$hidden = [1 => [1, 0], 2 => [1, 1], 3 => [2, 1]];
$check('group page, a pick', $ask($hides, $choose('1'), $hidden), 400, [1 => '1/0', 2 => '1/1', 3 => '2/1'], $refusal);
$check('group page, the blank choice', $ask($hides, $choose(''), $hidden), 400, [1 => '1/0', 2 => '1/1', 3 => '2/1'], $refusal);
$both = [1 => [1, 1], 2 => [1, 1]];
$check('group page, one master of two', $ask($hides, $choose('1'), $both), 400, [1 => '1/1', 2 => '1/1'], $refusal);
$check('group page, the blank choice with two masters', $ask($hides, $choose(''), $both), 400, [1 => '1/1', 2 => '1/1'], $refusal);
$check('node page, the box goes on', $ask($hides, $form($on), $hidden, $edit), 400, [1 => '1/0', 2 => '1/1', 3 => '2/1'], $refusal);
$t->check('and no other field is stored', 10 === (int)$pdo->query('SELECT `ngmMaxClients` FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetchColumn());
$check('node page, a master moves into the group', $ask($hides, $form($on), [1 => [2, 1], 2 => [1, 1]], $edit), 400, [1 => '2/1', 2 => '1/1'], $refusal);
$check('node page, a disabled master goes on', $ask($hides, $form($on), [1 => [1, 1, 0], 2 => [1, 1]], $edit), 400, [1 => '1/1', 2 => '1/1'], $refusal);
$check('node page, a save that makes no master', $ask($hides, $form(['isEnabled']), $hidden, $edit), 202, [1 => '1/0', 2 => '1/1', 3 => '2/1'], 'updated');
$check('node page, one master of two stays one', $ask($hides, $form($on), $both, $edit), 202, [1 => '1/1', 2 => '1/1'], 'updated');
// A hidden master that is disabled does not count, and nobody changes it.
$off = [1 => [1, 0], 2 => [1, 1, 0]];
$check('group page, a hidden disabled master keeps its flag', $ask($hides, $choose('1'), $off), 202, [1 => '1/1', 2 => '1/1'], 'updated');
$check('node page, a hidden disabled master keeps its flag', $ask($hides, $form($on), $off, $edit), 202, [1 => '1/1', 2 => '1/1'], 'updated');
// A user with full access has no limit. Only that user can add a node.
$check('full access, the pick', $ask($hides, $choose('1'), $both, 'storagegroup:editPost:1', ['*']), 202, [1 => '1/1', 2 => '1/0'], 'node2');
$check('full access, the blank choice', $ask($hides, $choose(''), $both, 'storagegroup:editPost:1', ['*']), 202, [1 => '1/0', 2 => '1/0'], 'updated');
$check('full access, the box goes on', $ask($hides, $form($on), $hidden, $edit, ['*']), 202, [1 => '1/1', 2 => '1/0', 3 => '2/1'], 'node2');
$new = ['storagenode' => 'added', 'ip' => '192.0.2.9', 'pass' => 'p'] + $form($on);
$got = $ask($hides, $new, [2 => [1, 1]], 'storagenode:addPost:0', ['*']);
$check('full access, a new master', [$got[0], $got[1], array_values($got[2])], 201, ['1/0', '1/1'], 'node2');
$check('a limited user adds no node', $ask($hides, $new, [2 => [1, 1]], 'storagenode:addPost:0'), 403, [2 => '1/1'], 'full access');

// The read of the visible nodes fails.
$broken = ['API_SCOPE_WHERE' => '`no_such_column` = 1'];
$check('a failed read makes no master on the node page', $ask($broken, $form($on), $hidden, $edit), 500, [1 => '1/0', 2 => '1/1', 3 => '2/1'], 'Storage Node Update Failed');
$check('a failed read clears no master', $ask($broken, $choose(''), $hidden), 500, [1 => '1/0', 2 => '1/1', 3 => '2/1'], 'Storage Group Update Failed');
$check('a failed read moves nothing', $ask($broken, $move([2, 3]), $rows), 500, [1 => '1/1', 2 => '2/0', 3 => '2/0'], 'Storage Group Update Failed');
$check(
    'a failed read picks no master',
    $ask($broken, ['confirmmaster' => '1', 'master' => '2'], [1 => [1, 1], 2 => [1, 0]]),
    500,
    [1 => '1/1', 2 => '1/0'],
    'Storage Group Update Failed'
);
$t->finish();
