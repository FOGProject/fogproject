<?php
/**
 * A node that a plugin hides from the user stays where it is (#4582).
 *
 * The Storage Nodes tab of a storage group moves nodes and picks a master. Its
 * list shows only the nodes that the user may see, but a post can name any ID.
 * The hidden node must not move, and must not become the master. The boundary
 * is off in the CLI, so each case is a real post in one php-cgi process.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: php tests/storage-group-hidden-node-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\CSRF;
use FOG\Items\StorageGroup;
use FOG\Pages\StorageGroupManagement;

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
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['storagegroup.view', 'storagegroup.edit', 'storagenode.view']]);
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
    $GLOBALS['id'] = 1;
    $GLOBALS['node'] = 'storagegroup';
    $GLOBALS['sub'] = 'edit';
    $GLOBALS['tab'] = 'storagegroup-storagenode';
    $page = (new \ReflectionClass(StorageGroupManagement::class))->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, new StorageGroup(1));
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->editPost();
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
 * Posts the tab of group 1. $rows is node ID => [group, is a master].
 * Gives the status, the error or message, and the roles after it.
 */
$ask = static function (array $answer, array $post, array $rows) use ($pdo, $database) {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    foreach ($rows as $id => list($group, $master)) {
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,'
            . ' `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
            . " VALUES ($id, 'node$id', $group, '$master', '1', '/images', '/images', '192.0.2.$id', 'u', 'p', 10)"
        );
    }
    $env = [
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_CSRF_TOKEN' => 'hn-token',
        'HN_DB' => $database,
        'HN_ANSWER' => json_encode($answer),
    ];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    $got = problemCgi(__FILE__, 'post', $env, http_build_query($post));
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
// The read of the visible nodes fails.
$broken = ['API_SCOPE_WHERE' => '`no_such_column` = 1'];
$check('a failed read moves nothing', $ask($broken, $move([2, 3]), $rows), 500, [1 => '1/1', 2 => '2/0', 3 => '2/0'], 'Storage Group Update Failed');
$check(
    'a failed read picks no master',
    $ask($broken, ['confirmmaster' => '1', 'master' => '2'], [1 => [1, 1], 2 => [1, 0]]),
    500,
    [1 => '1/1', 2 => '1/0'],
    'Storage Group Update Failed'
);
$t->finish();
