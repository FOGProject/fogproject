<?php
/**
 * A page says when a wake request did not go to every storage node (#4571).
 *
 * A node that does not load is left out of a wake request, and a wake request
 * that fails does not stop the task it came with. Both used to be visible in a
 * log only. The answer of the page now has a `warning` beside its `msg`, which
 * notifyFromAPI() shows together.
 *
 * Each case posts to the real handler in one php-cgi process: the task form of
 * a host, of the host list and of a group (the group list opens the same
 * form), and the wake action of the host list and of a group. No request is
 * sent: FOGURLRequests is a stub.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: php tests/wake-warning-pages-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\CSRF;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP wake warning pages DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/** Stands in for FOGURLRequests: each node answers, and nothing is sent. */
class WakeWarnRequests
{
    /**
     * @param string $ip      Unused.
     * @param int    $timeout Unused.
     * @param int    $port    Unused.
     *
     * @return bool[]
     */
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }

    /**
     * @return array
     */
    public function process()
    {
        if (getenv('WW_FAIL')) {
            throw new \RuntimeException('the network is gone');
        }
        return [];
    }
}

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('wake-warning-child');
    $link = efdConnect((string)getenv('WW_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('WW_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new WakeWarnRequests());
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    \FOG\Base\FOGBase::$scriptname = '/fog/management/index.php';
    if ('read' === getenv('WW_FAIL')) {
        // Where the group picks a node for the task.
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OPTIMAL_STORAGE_NODE',
            static function () {
                throw FogTestHarness::callStatic('StorageNode', 'readFailed', [1]);
            }
        );
    }
    // The rig replaces filter_input() of the pages.
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $_POST;
    $_SESSION[CSRF::SESSION_KEY] = 'ww-token';
    $GLOBALS['id'] = 1;
    $GLOBALS['type'] = 'read' === getenv('WW_FAIL') ? 1 : 10;
    list($node, $handler, $GLOBALS['tab']) = explode(':', $_GET['case']) + [2 => ''];
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $handler;
    $page = (new \ReflectionClass('host' === $node ? HostManagement::class : GroupManagement::class))
        ->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, 'host' === $node ? new Host(1) : new Group(1));
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->$handler();
    exit;
}

$pdo = efdBoot('wakewarn');
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the page cases did not run');
    $t->skip('no php-cgi binary');
}
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([
    'nfsGroups (ngID, ngName)' => "(1, 'g1')",
    'nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)'
        => "(1, 'node1', 1, '0', '1', '10.0.0.1', '/images', '/images', 'fog', 'x', 10),"
        . " (2, 'node2', 1, '1', '1', '10.0.0.2', '/images', '/images', 'fog', 'x', 10)",
    'taskStates (tsID, tsName)' => "(1, 'Queued'), (2, 'Checked In'), (3, 'In-Progress'), (4, 'Complete'), (5, 'Canceled'), (6, 'Failed')",
    'taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttKernelArgs)' => "(10, 'Inventory', 'i', 'fog', 'both', 'mode=autoreg')",
    'hosts (hostID, hostName, hostPending)' => "(1, 'pc1', '0')",
    'hostMAC (hmHostID, hmMAC, hmPrimary, hmPending)' => "(1, '00:11:22:33:44:55', '1', '0')",
    '`groups` (groupID, groupName)' => "(1, 'lab')",
    'groupMembers (gmHostID, gmGroupID)' => '(1, 1)',
] as $into => $values) {
    $pdo->exec("INSERT INTO $into VALUES $values");
}
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_WEB_HOST', '10.0.0.9')"
    . ' ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
);
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();

/**
 * Posts one form: the status and the decoded answer.
 */
$ask = static function ($case, array $post, $fail) use ($pdo, $database) {
    $pdo->exec('DELETE FROM `tasks`');
    $env = [
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_CSRF_TOKEN' => 'ww-token',
        'WW_DB' => $database,
        'WW_FAIL' => true === $fail ? '1' : (string)$fail,
    ];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    $got = problemCgi(__FILE__, $case, $env, http_build_query($post));
    return [$got['status'], (array)json_decode($got['body'], true), $got['body'] . $got['log']];
};
$task = ['scheduleType' => 'instant', 'wol' => '1'];
$cases = [
    'the task form of a host' => ['host:deployPost', $task, true],
    'the task form of the host list' => ['host:deployMultiPost', $task + ['hosts' => [1]], true],
    'the task form of a group' => ['group:deployPost', $task, true],
    // The wake is all they do, so a failed one is an error, as before.
    'the wake action of the host list' => ['host:taskPowerMultiPost', ['action' => 'wol', 'hosts' => [1]], false],
    'the wake action of a group' => ['group:editPost:group-powermanagement', ['pmaddod' => '1', 'action' => 'wol'], false],
];
foreach ($cases as $what => list($case, $post, $isTask)) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPass` = 'x'");
    list($status, $body, $raw) = $ask($case, $post, false);
    $t->check(
        "$what, all nodes good: no warning ($status " . substr($raw, 0, 300) . ')',
        $status >= 200 && $status < 300 && !empty($body['msg']) && !isset($body['warning'])
    );

    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPass` = '' WHERE `ngmID` = 1");
    list($status, $body, $raw) = $ask($case, $post, false);
    $t->check(
        "$what, a node that does not load: the message and a warning ($status " . substr($raw, 0, 300) . ')',
        $status >= 200 && $status < 300 && !empty($body['msg'])
        && 0 === strpos($body['warning'] ?? '', 'The wake request did not go to every storage node')
    );
    $t->check("$what: the warning does not name the node", false === strpos((string)json_encode($body), 'node1'));

    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPass` = 'x'");
    list($status, $body, $raw) = $ask($case, $post, true);
    $made = (int)$pdo->query('SELECT COUNT(*) FROM `tasks`')->fetchColumn();
    $t->check(
        "$what, a wake that fails: " . ($isTask ? 'the task is made, with a warning' : 'an error')
        . " ($status " . substr($raw, 0, 300) . ')',
        $isTask
            ? $status < 300 && 1 === $made && !empty($body['msg']) && !empty($body['warning'])
            : $status >= 400 && !empty($body['error'])
    );
}

// A storage node that cannot be read from the database. The page shows a
// reference, and the error log has it with the node.
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttKernelArgs`) VALUES (1, 'Deploy', 'i', 'fog', 'both', 'type=down')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`, `imageEnabled`) VALUES (1, 'i1', 'i1', 1, 9, '1')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (9, 'Windows')");
$pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)");
$pdo->exec('UPDATE `hosts` SET `hostImage` = 1');
list($status, $body, $raw) = $ask('host:deployPost', $task, 'read');
$id = str_replace('urn:fog:request:', '', (string)($body['instance'] ?? ''));
$t->check(
    'a node that cannot be read: 500, and its reference is in the log with the node (' . $status . ' ' . substr($raw, 0, 400) . ')',
    500 === $status && 32 === strlen($id) && false === strpos((string)json_encode($body), 'node 1')
    && 1 === preg_match("/FOG API $id .*Storage node 1 could not be read from the database/", $raw)
);

$t->finish();
