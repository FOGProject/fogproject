<?php
/**
 * Update firmware first needs the deploy permission AND tasktype.30, on every
 * path that can set it (#2457, phase 4).
 *
 * THE RISK. A deploy task that flashes firmware first changes the device, as a
 * Firmware Update task does. A role that holds tasktype.1 only must not start
 * one by ticking a box, or by writing `firmwareFirst` on a task row. The gate
 * is `Authorization::assertTaskType(TaskType::FIRMWARE_UPDATE)`.
 *
 * WHAT THIS DRIVES, with a user that holds tasktype.1 and not tasktype.30:
 *
 *  - REST, the real Route::create('task'), Route::edit('task', id) and
 *    RouteJoining::_joiningUpdate('task'), each in its own php-cgi child because the
 *    body comes from php://input. `firmwareFirst: "1"` is refused with the
 *    tasktype.30 message and no task row is written. The same body from a user
 *    that holds tasktype.30 is allowed, so the refusal is the gate and not
 *    something else. `firmwareFirst: "1"` on a type other than Deploy is
 *    refused with a 400 for any user. An edit that changes a flagged task into
 *    a type the gate does not cover is refused too.
 *  - CSV import: `task` is not an import class, so no CSV can create a task.
 *  - The three page handlers, HostManagement::deployPost() and
 *    deployMultiPost() and GroupManagement::deployPost(), each run for real in
 *    a CLI child with `firmwarefirst` posted: refused with 403, and the fake
 *    database logged no INSERT or UPDATE. The same post from a user with
 *    tasktype.30 is not refused by the gate.
 *  - A scheduled post with `firmwarefirst` is refused.
 *
 * DB-free. Needs php-cgi for the REST cases.
 *
 * Usage: php tests/firmware-first-access.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/winpe-media-row.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// A role that may start a deploy and nothing else, and one that may also
// start a Firmware Update task.
const FFA_DEPLOY_ONLY = 5;
const FFA_DEPLOY_AND_FIRMWARE = 6;

/**
 * Boots the harness as a user, with the task types and the grants.
 *
 * @param int $userID the user id
 *
 * @return object the fake database
 */
function ffaBoot($userID)
{
    FogTestHarness::boot('firmware-first-access-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic(
        'FOGBase',
        'reqmethod',
        (string)($_SERVER['REQUEST_METHOD'] ?? 'POST')
    );
    $user = (new User())->set('id', $userID)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_taskTypes', [
        1 => 'Deploy',
        2 => 'Capture',
        TaskType::DEPLOY_DEBUG => 'Deploy - Debug',
        TaskType::DEPLOY_NO_SNAPINS => 'Deploy - No Snapins',
        TaskType::FIRMWARE_UPDATE => 'Firmware Update',
        TaskType::DBX_UPDATE => 'Secure Boot dbx Update',
    ]);
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        FFA_DEPLOY_ONLY => [
            'task.*', 'host.*', 'group.*', 'tasktype.1', 'tasktype.2', 'tasktype.15', 'tasktype.17'
        ],
        FFA_DEPLOY_AND_FIRMWARE => [
            'task.*', 'host.*', 'group.*', 'tasktype.1', 'tasktype.2', 'tasktype.30'
        ],
    ]);
    return $db;
}

/**
 * The writes to a task table the fake database logged. A refusal writes
 * audit and hook rows of its own, and those are not a task.
 *
 * @param object $db the fake database
 *
 * @return array
 */
function ffaWrites($db)
{
    $wrote = [];
    foreach ($db->log as $sql) {
        if (preg_match('/^\s*(INSERT INTO|UPDATE|REPLACE INTO)\s+`(tasks|scheduledTasks)`/i', $sql)) {
            $wrote[] = preg_replace('/\s+/', ' ', substr($sql, 0, 400));
        }
    }
    return $wrote;
}

/**
 * Child: one REST case, `<verb>:<user>[:setting]`. With `setting`, task 7 is
 * a deploy that FOG_FIRMWARE_WITH_DEPLOY flagged (#3147).
 *
 * @param string $case the case
 *
 * @return void
 */
function ffaRestChild($case)
{
    list($verb, $userID, $stored) = explode(':', $case) + [2 => ''];
    $db = ffaBoot((int)$userID);
    $db->pdo->rowCount = 1;
    $db->pdo->countValue = 0;
    // Every column of tasks, so a load leaves no field undefined.
    $manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
    $taskRow = [];
    foreach ($manifest['tables']['tasks']['columns'] as $column => $type) {
        $taskRow[$column] = '';
    }
    $taskRow['taskID'] = 7;
    $taskRow['taskHostID'] = 12;
    $taskRow['taskStateID'] = 1;
    $taskRow['taskTypeID'] = 1;
    $taskRow['taskFirmwareFirst'] = 'setting' === $stored ? '1' : '0';
    $taskRow['taskFirmwareBySetting'] = $taskRow['taskFirmwareFirst'];
    $db->responder = function ($sql, $params) use ($taskRow) {
        // A bulk update's row query: the fixture holds task 7.
        $ids = fogFakeJoinIds($sql, $params, 'tasks', 'taskID');
        if (null !== $ids) {
            return in_array(7, $ids, true) ? [['taskID' => 7]] : [];
        }
        if (false !== strpos($sql, 'FROM `tasks`')
            && false !== strpos($sql, ':id')
        ) {
            return $taskRow;
        }
        return null;
    };
    try {
        Route::asValue(
            function () use ($verb) {
                if ('create' === $verb) {
                    Route::create('task');
                } elseif ('edit' === $verb) {
                    Route::edit('task', 7);
                } else {
                    $body = json_decode((string)file_get_contents('php://input'));
                    $vars = FogTestHarness::callStatic('RouteRead', '_classVars', ['Task']);
                    FogTestHarness::callStatic(
                        'RouteJoining',
                        '_joiningUpdate',
                        ['task', $vars, $body]
                    );
                }
            }
        );
        echo 'ALLOWED ' . implode(' ;; ', ffaWrites($db)) . "\n";
    } catch (\Throwable $e) {
        echo 'REFUSED ' . str_replace("\n", ' ', $e->getMessage())
            . ' ' . str_replace("\n", ' ', (string)Route::getData())
            . ' WRITES ' . count(ffaWrites($db)) . ' ' . implode(' ;; ', ffaWrites($db)) . "\n";
    }
}

/**
 * Stands in for FOGURLRequests: the storage node is always reachable.
 */
class FfaAlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }

    public function process($urls, $method = 'GET', $data = null, $sendAsJSON = false, $auth = false, $callback = false, $file = false, $timeout = false, $headers = false)
    {
        return [];
    }
}

/**
 * A fake PDO that answers a SELECT from a table fixture.
 */
class FfaFixturePdo extends FogFakePdo
{
    private $_fx;

    public function __construct(array $fx)
    {
        $this->_fx = $fx;
    }

    public function prepare($sql)
    {
        $lock = $this->lockStatement($sql);
        if (null !== $lock) {
            return $lock;
        }
        $placement = $this->legacyPlacementStatement($sql) ?? winpeMediaList($sql);
        if (null !== $placement) {
            return $placement;
        }
        $this->log[] = $sql;
        preg_match('/FROM `(\w+)`/', $sql, $m);
        $rows = $this->_fx[$m[1] ?? ''] ?? [];
        if (preg_match('/`(\w+ID)` IN \(([^)]*)\)/', $sql, $in)) {
            $ids = array_map(function ($v) {
                return trim($v, "' ");
            }, explode(',', $in[2]));
            $rows = array_values(array_filter($rows, function ($r) use ($in, $ids) {
                return in_array((string)($r[$in[1]] ?? ''), $ids, true);
            }));
        }
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            $n = count($rows);
            return new FogFakeStatement([[0 => $n, 'cnt' => $n, 'total' => $n]]);
        }
        return new FogFakeStatement($rows);
    }
}

/**
 * One database row for a model: every column it declares, '' unless named.
 *
 * @param string $class  the model class
 * @param array  $values the columns to set
 *
 * @return array
 */
function ffaRow($class, array $values)
{
    $obj = \FOG\Base\FOGCore::getClass($class);
    $p = new \ReflectionProperty($obj, 'databaseFields');
    $p->setAccessible(true);
    $row = [];
    foreach ($p->getValue($obj) as $column) {
        $row[$column] = '';
    }
    return array_merge($row, $values);
}

/**
 * The tables Route::task() reads for host 12 and group 3: one enabled image
 * on one storage node, and the one task type asked for.
 *
 * @param int $type the task type id
 *
 * @return array
 */
function ffaTaskFixture($type)
{
    $image = ffaRow('Image', ['imageID' => 7, 'imageName' => 'win',
        'imagePath' => 'win', 'imageEnabled' => 1, 'imageTypeID' => 1,
        'imagePartitionTypeID' => 1, 'imageOSID' => 9, 'imageFormat' => 0,
        'imageProtect' => 0, 'imageTypeName' => 'Single Disk',
        'imageTypeValue' => 'n', 'imagePartitionTypeName' => 'Everything',
        'imagePartitionTypeValue' => 1]);
    $mac = ffaRow('MACAddressAssociation', ['hmID' => 1, 'hmHostID' => 12,
        'hmMAC' => '00:11:22:33:44:55', 'hmPrimary' => 1]);
    return [
        'hosts' => [
            array_merge($image, $mac, ffaRow('Host', ['hostID' => 12,
                'hostName' => 'lab-12', 'hostImage' => 7, 'hostPending' => 0])),
        ],
        'groups' => [ffaRow('Group', ['groupID' => 3, 'groupName' => 'g'])],
        'groupMembers' => [['gmID' => 1, 'gmHostID' => 12, 'gmGroupID' => 3]],
        'hostMAC' => [$mac],
        'images' => [$image],
        'imageGroupAssoc' => [['igaID' => 1, 'igaImageID' => 7,
            'igaStorageGroupID' => 3, 'igaPrimary' => 1]],
        'winpeMedia' => [winpeMediaRow()],
        'nfsGroups' => [ffaRow('StorageGroup', ['ngID' => 3, 'ngName' => 'default'])],
        'nfsGroupMembers' => [ffaRow('StorageNode', ['ngmID' => 5,
            'ngmMemberName' => 'master', 'ngmGroupID' => 3,
            'ngmIsMasterNode' => 1, 'ngmIsEnabled' => 1,
            'ngmHostname' => '10.0.0.1', 'ngmInterface' => 'eth0',
            'ngmRootPath' => '/images', 'ngmFTPPath' => '/images',
            'ngmUser' => 'fog', 'ngmPass' => 'x', 'ngmMaxClients' => 10])],
        'taskTypes' => [ffaRow('TaskType', ['ttID' => $type,
            'ttName' => 'type ' . $type, 'ttIcon' => 'd.png', 'ttType' => 'down',
            'ttIsAccess' => 'both'])],
    ];
}

/**
 * Child: the real Route::task() on a host or a group,
 * `<subject>:<user>:<type>[:<setting>[:<engine>]]`.
 *
 * <setting> is the FOG_FIRMWARE_WITH_DEPLOY value (#3147). <engine> is the
 * engine of image 7; `mixed` adds host 13 with the WIM image 8 to the group.
 *
 * Prints the status and body of a refusal, the number of task rows written,
 * and the taskFirmwareFirst values bound into them.
 *
 * @param string $case the case
 *
 * @return void
 */
function ffaTaskChild($case)
{
    list($subject, $userID, $type, $setting, $engine) = explode(':', $case) + [3 => null, 4 => ''];
    $db = ffaBoot((int)$userID);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new FfaAlwaysOnline());
    if (null !== $setting) {
        FogTestHarness::setStatic('FOGBase', '_settingsCache', [
            'FOG_FIRMWARE_WITH_DEPLOY' => ['value' => $setting, 'ts' => time()],
        ]);
        FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    }
    $fixture = ffaTaskFixture((int)$type);
    if ('mixed' === $engine) {
        $wim = ['imageID' => 8, 'imageName' => 'wim', 'imagePath' => 'wim', 'imageEngine' => 'wim'];
        $fixture['images'][] = array_merge($fixture['images'][0], $wim);
        $fixture['hosts'][] = array_merge(
            $fixture['hosts'][0],
            $wim,
            ['hostID' => 13, 'hostName' => 'lab-13', 'hostImage' => 8]
        );
        $fixture['groupMembers'][] = ['gmID' => 2, 'gmHostID' => 13, 'gmGroupID' => 3];
        $fixture['imageGroupAssoc'][] = ['igaID' => 2, 'igaImageID' => 8,
            'igaStorageGroupID' => 3, 'igaPrimary' => 1];
    } elseif ('' !== $engine) {
        $fixture['images'][0]['imageEngine'] = $engine;
        $fixture['hosts'][0]['imageEngine'] = $engine;
    }
    $db->pdo = new FfaFixturePdo($fixture);
    $bound = [];
    $db->responder = function ($sql, $params) use ($fixture, &$bound) {
        if (preg_match('/^\s*INSERT INTO `(\w+)`/i', $sql, $m)) {
            if ('tasks' === $m[1]) {
                $bound[] = $params;
            }
            return [];
        }
        if (preg_match('/^\s*UPDATE `(\w+)`/i', $sql)
            || false !== stripos($sql, 'information_schema')
        ) {
            return [];
        }
        // sitesInUse() needs a cnt row; no sites in use here (#2661).
        if (false !== strpos($sql, 'FROM `sites` WHERE `siteCatchAll` IS NULL')) {
            return ['cnt' => 0];
        }
        if (!preg_match('/FROM `(\w+)`/i', $sql, $m)) {
            return null;
        }
        $table = $m[1];
        if (preg_match('/SELECT\s+COUNT/i', $sql)) {
            $n = count($fixture[$table] ?? []);
            return [['total' => $n, 'cnt' => $n, 0 => $n]];
        }
        if (in_array($table, ['globalSettings', 'tasks', 'snapinJobs', 'snapinTasks'], true)) {
            return [];
        }
        $rows = $fixture[$table] ?? [];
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
    $status = 'ALLOWED';
    try {
        Route::asValue(
            function () use ($subject) {
                Route::task($subject, 'host' === $subject ? 12 : 3);
            }
        );
    } catch (\Throwable $e) {
        $status = 'REFUSED ' . $e->getCode() . ' '
            . str_replace("\n", ' ', $e->getMessage());
    }
    $flags = [];
    $markers = [];
    foreach ($bound as $params) {
        foreach ((array)$params as $key => $val) {
            // A single insert names the column, a batch the field.
            if (false !== stripos((string)$key, 'firmwareFirst')) {
                $flags[] = (string)$val;
            }
            if (false !== stripos((string)$key, 'firmwareBySetting')) {
                $markers[] = (string)$val;
            }
        }
    }
    echo 'MARKER ' . json_encode([
        'status' => $status,
        'inserts' => count($bound),
        'flags' => $flags,
        'markers' => $markers,
    ]) . "\n";
}

/**
 * Child: one page handler, `<handler>:<user>:<extra>`.
 *
 * Runs in the CLI. The handler ends with exit, so a shutdown function prints
 * the marker: the response, the status and the writes.
 *
 * @param string $case the case
 *
 * @return void
 */
function ffaPageChild($case)
{
    $parts = explode(':', $case);
    $handler = $parts[0];
    $userID = (int)$parts[1];
    $db = ffaBoot($userID);
    // The CSRF token the post carries as `_csrf`.
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'ffa-token';
    $GLOBALS['type'] = 1;
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'deploy';
    $GLOBALS['id'] = 12;
    $db->pdo->rowCount = 1;
    $db->pdo->countValue = 0;
    // The Deploy task type, as the handlers read it: the id, then the row.
    $manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
    $typeRow = [];
    foreach ($manifest['tables']['taskTypes']['columns'] as $column => $type) {
        $typeRow[$column] = '';
    }
    $typeRow = array_merge($typeRow, [
        'ttID' => 1, 'ttName' => 'Deploy', 'ttIcon' => 'arrow-down',
        'ttType' => 'fog', 'ttIsAdvanced' => '0', 'ttIsAccess' => 'both',
    ]);
    $db->responder = function ($sql, $params) use ($typeRow) {
        if (false !== strpos($sql, 'SELECT `ttID` FROM `taskTypes`')) {
            return [['ttID' => 1]];
        }
        if (false !== strpos($sql, 'FROM `taskTypes`')
            && false !== strpos($sql, ':id')
        ) {
            return $typeRow;
        }
        if (false !== strpos($sql, 'SELECT `hostID` FROM `hosts`')) {
            return [['hostID' => 12]];
        }
        if (false !== strpos($sql, 'FROM `groupMembers`')) {
            return [['gmHostID' => 12]];
        }
        return null;
    };
    $db->pdo->rowFactory = function ($columns, $n) {
        if (in_array('ttID', $columns, true)) {
            return [
                'ttID' => 1, 'ttName' => 'Deploy', 'ttDescription' => '',
                'ttIcon' => '', 'ttKernel' => '', 'ttKernelArgs' => '',
                'ttType' => 'fog', 'ttIsAdvanced' => '0', 'ttIsAccess' => 'both',
            ];
        }
        return FogFakePdo::defaultRow($columns, $n);
    };
    ob_start();
    register_shutdown_function(function () use ($db) {
        $out = (string)ob_get_clean();
        $json = json_decode($out, true);
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'error' => is_array($json) ? ($json['error'] ?? '') : $out,
            'msg' => is_array($json) ? ($json['msg'] ?? '') : '',
            'writes' => ffaWrites($db),
        ]) . "\n";
    });
    if ('host' === $handler || 'hostmulti' === $handler) {
        $page = (new \ReflectionClass(\FOG\Pages\HostManagement::class))
            ->newInstanceWithoutConstructor();
        $obj = (new \FOG\Items\Host())->set('id', 12)->set('name', 'lab-12');
        $obj->set('pending', 0);
        $p = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
        $p->setAccessible(true);
        $p->setValue($page, $obj);
        if ('hostmulti' === $handler) {
            $page->deployMultiPost();
        } else {
            $page->deployPost();
        }
        return;
    }
    $page = (new \ReflectionClass(\FOG\Pages\GroupManagement::class))
        ->newInstanceWithoutConstructor();
    $obj = (new \FOG\Items\Group())->set('id', 3)->set('name', 'g');
    $p = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $p->setAccessible(true);
    $p->setValue($page, $obj);
    $page->deployPost();
}

// A child runs under php-cgi, which fills php://input and the POST filter.
if (isset($_GET['rest'])) {
    ffaRestChild((string)$_GET['rest']);
    exit(0);
}
if (isset($_GET['task'])) {
    ffaTaskChild((string)$_GET['task']);
    exit(0);
}
if (isset($_GET['page'])) {
    ffaPageChild((string)$_GET['page']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $kind   rest or page
 * @param string $case   the case
 * @param string $raw    the raw request body
 * @param string $type   the Content-Type
 * @param string $method the request method
 *
 * @return string the marker line
 */
function ffaCgi($kind, $case, $raw, $type, $method)
{
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $method,
        'CONTENT_TYPE' => $type,
        'CONTENT_LENGTH' => (string)strlen($raw),
        'QUERY_STRING' => $kind . '=' . rawurlencode($case),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'ffa-err-');
    $proc = proc_open(
        array_merge(['php-cgi', '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return 'SPAWN FAILED';
    }
    fwrite($pipes[0], $raw);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    foreach (preg_split('/\r?\n/', $out) as $line) {
        if (preg_match('/^(REFUSED|ALLOWED|MARKER)/', trim($line))) {
            return trim($line);
        }
    }
    return 'NO MARKER: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err));
}

/**
 * Runs one REST case, with the body on php://input.
 *
 * @param string $case   `<verb>:<user>`
 * @param array  $body   the request body
 * @param string $method the request method
 *
 * @return string the marker line
 */
function ffaRest($case, array $body, $method = 'PUT')
{
    return ffaCgi('rest', $case, (string)json_encode($body), 'application/json', $method);
}

/**
 * Runs one page handler with a form post.
 *
 * @param string $case  `<handler>:<user>`
 * @param array  $post  the form fields
 *
 * @return array code, error, msg, writes
 */
function ffaPage($case, array $post)
{
    $line = ffaCgi(
        'page',
        $case,
        http_build_query($post + ['_csrf' => 'ffa-token']),
        'application/x-www-form-urlencoded',
        'POST'
    );
    if (0 === strpos($line, 'MARKER ')) {
        return (array)json_decode(substr($line, 7), true);
    }
    return ['error' => $line, 'code' => 0, 'writes' => null, 'msg' => ''];
}

$parentDb = ffaBoot(FFA_DEPLOY_ONLY);
$t = new FogChecks();

$noPermission = 'You do not have permission to start Firmware Update tasks.';
$flagged = ['hostID' => 12, 'stateID' => 1, 'typeID' => 1, 'firmwareFirst' => '1'];

// ---- REST -----------------------------------------------------------------
if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the REST cases did not run');
    echo "SKIP: no php-cgi binary; the REST cases cannot be driven\n";
} else {
    $u = FFA_DEPLOY_ONLY;
    $f = FFA_DEPLOY_AND_FIRMWARE;

    // create
    $line = ffaRest("create:$u", $flagged, 'POST');
    $t->check("REST create: tasktype.1 only, firmwareFirst 1: refused by the gate and no write ($line)",
        0 === strpos($line, 'REFUSED') && false !== strpos($line, $noPermission) && false !== strpos($line, 'WRITES 0'));
    $line = ffaRest("create:$f", $flagged, 'POST');
    $t->check("REST create: with tasktype.30 the same body is not refused by the gate ($line)",
        false === strpos($line, $noPermission));
    $line = ffaRest("create:$u", array_merge($flagged, ['firmwareFirst' => '0']), 'POST');
    $t->check("REST create: tasktype.1 only, firmwareFirst 0: not refused by the gate ($line)",
        false === strpos($line, $noPermission));
    $line = ffaRest("create:$f", array_merge($flagged, ['typeID' => 2]), 'POST');
    $t->check("REST create: firmwareFirst 1 on a Capture is refused with a 400 even with tasktype.30 ($line)",
        0 === strpos($line, 'REFUSED') && false !== strpos($line, 'firmwareFirst applies only to a Deploy task'));

    // update
    $line = ffaRest("edit:$u", ['firmwareFirst' => '1'], 'PUT');
    $t->check("REST update: tasktype.1 only, firmwareFirst 1: refused by the gate and no write ($line)",
        0 === strpos($line, 'REFUSED') && false !== strpos($line, $noPermission) && false !== strpos($line, 'WRITES 0'));
    $line = ffaRest("edit:$f", ['firmwareFirst' => '1'], 'PUT');
    $t->check("REST update: with tasktype.30 the same body is not refused by the gate ($line)",
        false === strpos($line, $noPermission));
    $line = ffaRest("edit:$f", ['typeID' => 2, 'firmwareFirst' => '1'], 'PUT');
    $t->check("REST update: firmwareFirst 1 with the type changed to Capture is refused ($line)",
        0 === strpos($line, 'REFUSED') && false !== strpos($line, 'firmwareFirst applies only to a Deploy task'));

    // /join
    $line = ffaRest("join:$u", ['ids' => [7], 'firmwareFirst' => '1'], 'PUT');
    $t->check("REST /join: tasktype.1 only, firmwareFirst 1: refused by the gate and no write ($line)",
        0 === strpos($line, 'REFUSED') && false !== strpos($line, $noPermission) && false !== strpos($line, 'WRITES 0'));
    $line = ffaRest("join:$f", ['ids' => [7], 'firmwareFirst' => '1'], 'PUT');
    $t->check("REST /join: with tasktype.30 the same body is not refused by the gate ($line)",
        false === strpos($line, $noPermission));

    $badSpellings = ['01', ' 1', '+1', '1.0', '2', 'yes', '', 2, [1]];
    // POST /host/{id}/task and /group/{id}/task: the real Route::task(). The
    // flag reaches the task row, a bad value is a 400, and a caller without
    // tasktype.30 is refused; a refusal writes no task row.
    $taskRoute = function ($case, array $body) {
        $line = ffaCgi('task', $case, (string)json_encode($body), 'application/json', 'POST');
        $r = 0 === strpos($line, 'MARKER ') ? (array)json_decode(substr($line, 7), true) : [];
        return $r + ['status' => $line, 'inserts' => -1, 'flags' => [], 'markers' => []];
    };
    $r = $taskRoute("host:$f:1", ['taskTypeID' => 1, 'firmwareFirst' => 1]);
    $t->check('REST host task: tasktype.30 holder, firmwareFirst 1 creates the task flagged ' . json_encode($r),
        'ALLOWED' === $r['status'] && 1 === $r['inserts'] && ['1'] === $r['flags']);
    $r = $taskRoute("host:$f:1", ['taskTypeID' => 1, 'firmwareFirst' => '1']);
    $t->check('REST host task: firmwareFirst "1" creates the task flagged ' . json_encode($r),
        'ALLOWED' === $r['status'] && 1 === $r['inserts'] && ['1'] === $r['flags']);
    $r = $taskRoute("host:$f:1", ['taskTypeID' => 1]);
    $t->check('REST host task: no firmwareFirst creates the task unflagged ' . json_encode($r),
        'ALLOWED' === $r['status'] && 1 === $r['inserts'] && ['0'] === $r['flags']);
    $r = $taskRoute("host:$u:1", ['taskTypeID' => 1, 'firmwareFirst' => 0]);
    $t->check('REST host task: tasktype.1 only, firmwareFirst 0 creates the task unflagged ' . json_encode($r),
        'ALLOWED' === $r['status'] && 1 === $r['inserts'] && ['0'] === $r['flags']);
    $r = $taskRoute("group:$f:1", ['taskTypeID' => 1, 'firmwareFirst' => 1]);
    $t->check('REST group task: tasktype.30 holder, firmwareFirst 1 creates the tasks flagged ' . json_encode($r),
        'ALLOWED' === $r['status'] && $r['inserts'] >= 1 && [] !== $r['flags']
            && ['1'] === array_values(array_unique($r['flags'])));
    foreach (['host', 'group'] as $subject) {
        $r = $taskRoute("$subject:$u:1", ['taskTypeID' => 1, 'firmwareFirst' => 1]);
        $t->check("REST $subject task: tasktype.1 only, firmwareFirst 1 is refused 403 and no task " . json_encode($r),
            false !== strpos($r['status'], 'REFUSED 403')
                && false !== strpos($r['status'], $noPermission)
                && 0 === $r['inserts']);
        foreach ($badSpellings as $spelling) {
            foreach ([$u, $f] as $user) {
                $r = $taskRoute("$subject:$user:1", ['taskTypeID' => 1, 'firmwareFirst' => $spelling]);
                $t->check("REST $subject task: user $user, firmwareFirst " . json_encode($spelling) . ' is refused 400 and no task ' . json_encode($r),
                    false !== strpos($r['status'], 'REFUSED 400')
                        && false !== strpos($r['status'], 'firmwareFirst must be 0 or 1')
                        && 0 === $r['inserts']);
            }
        }
        $r = $taskRoute("$subject:$f:2", ['taskTypeID' => 2, 'firmwareFirst' => 1]);
        $t->check("REST $subject task: firmwareFirst 1 on a Capture is refused 400 and no task " . json_encode($r),
            false !== strpos($r['status'], 'REFUSED 400')
                && false !== strpos($r['status'], 'firmwareFirst applies only to a Deploy task')
                && 0 === $r['inserts']);
    }

    // Spellings that MySQL stores as 1 but a string compare does not read as
    // 1: refused with a 400 on every path, for every user, and no write.
    $paths = [
        'create' => [$flagged, 'POST'],
        'edit' => [[], 'PUT'],
        'join' => [['ids' => [7]], 'PUT'],
    ];
    foreach ($paths as $verb => list($base, $method)) {
        foreach ([$u, $f] as $user) {
            foreach ($badSpellings as $spelling) {
                $line = ffaRest("$verb:$user", array_merge($base, ['firmwareFirst' => $spelling]), $method);
                $t->check(
                    "REST $verb: user $user, firmwareFirst " . json_encode($spelling) . ' is refused with the 400 and no write (' . $line . ')',
                    0 === strpos($line, 'REFUSED')
                        && false !== strpos($line, 'firmwareFirst must be 0 or 1')
                        && false !== strpos($line, 'WRITES 0')
                );
            }
        }
        // The strict forms still reach the gate: 1, true and "1" need
        // tasktype.30, and 0 and false do not.
        foreach ([1, true, '1'] as $good) {
            $line = ffaRest("$verb:$u", array_merge($base, ['firmwareFirst' => $good]), $method);
            $t->check(
                "REST $verb: tasktype.1 only, firmwareFirst " . json_encode($good) . ' is refused by the gate (' . $line . ')',
                false !== strpos($line, $noPermission) && false !== strpos($line, 'WRITES 0')
            );
        }
        foreach ([0, false, '0'] as $good) {
            $line = ffaRest("$verb:$u", array_merge($base, ['firmwareFirst' => $good]), $method);
            $t->check(
                "REST $verb: tasktype.1 only, firmwareFirst " . json_encode($good) . ' is not refused by the gate (' . $line . ')',
                false === strpos($line, $noPermission)
                    && false === strpos($line, 'firmwareFirst must be 0 or 1')
            );
        }
    }
    // ---- FOG_FIRMWARE_WITH_DEPLOY (#3147) ----
    // `before` flags every Deploy and Deploy - No Snapins, for a caller who
    // holds no tasktype.30 and does not ask. It never flags another type or a WIM image, and it never
    // refuses either.
    foreach ([
        ["host:$u:1:off", ['0'], 'off: a host deploy is unflagged'],
        ["host:$u:1:", ['0'], 'an empty value is off'],
        ["host:$u:1:after", ['0'], 'an unknown value is off'],
        ["host:$u:1:before", ['1'], 'before: a host deploy is flagged'],
        ["group:$u:1:off", ['0'], 'off: a group deploy is unflagged'],
        ["group:$u:1:before", ['1'], 'before: a group deploy is flagged'],
        ["host:$u:17:before", ['1'], 'before: a host Deploy - No Snapins is flagged'],
        ["group:$u:17:before", ['1'], 'before: a group Deploy - No Snapins is flagged'],
        ["host:$u:15:before", ['0'], 'before: a Deploy - Debug is unflagged'],
        ["host:$u:2:before", ['0'], 'before: a Capture is unflagged'],
        ["host:$u:1:before:wim", ['0'], 'before: a WIM deploy is made, unflagged'],
        ["group:$u:1:before:mixed", ['1', '0'], 'before: a mixed group flags only the host without a WIM image'],
    ] as list($case, $want, $label)) {
        $r = $taskRoute($case, ['taskTypeID' => (int)explode(':', $case)[2]]);
        $t->check("REST task, setting $label " . json_encode($r), 'ALLOWED' === $r['status'] && $want === $r['flags'] && $want === $r['markers']);
    }
    foreach (['host', 'group'] as $subject) {
        $r = $taskRoute("$subject:$u:1:before", ['taskTypeID' => 1, 'debug' => 1]);
        $t->check("REST task, setting before: a debug $subject deploy is unflagged " . json_encode($r),
            'ALLOWED' === $r['status'] && ['0'] === $r['flags'] && ['0'] === $r['markers']);
    }
    $r = $taskRoute("host:$u:1:off", ['taskTypeID' => 1, 'firmwareFirst' => 1]);
    $t->check('setting off: asking still needs tasktype.30 ' . json_encode($r),
        0 === strpos($r['status'], 'REFUSED 403') && 0 === $r['inserts']);
    $r = $taskRoute("host:$u:1:before", ['taskTypeID' => 1, 'firmwareFirst' => 1]);
    $t->check('setting before: asking still needs tasktype.30 ' . json_encode($r),
        0 === strpos($r['status'], 'REFUSED 403') && 0 === $r['inserts']);
    foreach (['host', 'group'] as $subject) {
        $r = $taskRoute("$subject:$f:1:before", ['taskTypeID' => 1, 'firmwareFirst' => 1]);
        $t->check("setting before: a $subject deploy that a person asked for is not the setting's " . json_encode($r),
            'ALLOWED' === $r['status'] && ['1'] === $r['flags'] && ['0'] === $r['markers']);
    }
    // An edit of a deploy that the setting flagged.
    foreach (['edit', 'join'] as $verb) {
        $ids = 'join' === $verb ? ['ids' => [7]] : [];
        foreach ([
            ['an edit of the name', $u, ['name' => 'x'], true],
            ['the flag sent back as it is', $u, ['name' => 'x', 'firmwareFirst' => 1], true],
            ['a change to a Capture', $u, ['typeID' => 2], true],
            ['the flag turned off', $u, ['firmwareFirst' => 0], false],
            ['the flag turned off by a tasktype.30 holder', $f, ['firmwareFirst' => 0], true],
        ] as list($label, $user, $body, $ok)) {
            $line = ffaRest("$verb:$user:setting", $ids + $body, 'PUT');
            $t->check(
                "REST $verb, a flag of the setting: $label is " . ($ok ? 'allowed' : 'refused') . " ($line)",
                // The edit child ends in the harness after its one write.
                $ok ? 0 === strpos($line, 'ALLOWED UPDATE') || false !== strpos($line, 'WRITES 1')
                    : 0 === strpos($line, 'REFUSED') && false !== strpos($line, $noPermission) && false !== strpos($line, 'WRITES 0')
            );
        }
        // Who a 1 belongs to: the marker column is in the UPDATE only when it
        // becomes a person's request.
        $line = ffaRest("$verb:$f:setting", $ids + ['firmwareFirst' => 1], 'PUT');
        $t->check("REST $verb, a flag of the setting: a 1 from a tasktype.30 holder makes it their request ($line)",
            false !== strpos($line, 'taskFirmwareBySetting') && false === strpos($line, 'REFUSED You'));
        $line = ffaRest("$verb:$u:setting", $ids + ['name' => 'x', 'firmwareFirst' => 1], 'PUT');
        $t->check("REST $verb, a flag of the setting: a 1 from a deploy-only user changes nothing ($line)",
            false === strpos($line, 'taskFirmwareBySetting'));
        $line = ffaRest("$verb:$f", $ids + ['firmwareBySetting' => 1], 'PUT');
        $t->check("REST $verb: a caller cannot set firmwareBySetting ($line)", false === strpos($line, 'taskFirmwareBySetting'));
    }
    // What a holder of tasktype.30 stores is 0 or 1, never the raw body.
    $t->check(
        'Task::set() stores only 0 or 1',
        1 === \FOG\Items\Task::normalizeFirmwareFirst('1')
            && 1 === \FOG\Items\Task::normalizeFirmwareFirst(true)
            && 0 === \FOG\Items\Task::normalizeFirmwareFirst('0')
            && null === \FOG\Items\Task::normalizeFirmwareFirst('01')
            && null === \FOG\Items\Task::normalizeFirmwareFirst(' 1')
            && null === \FOG\Items\Task::normalizeFirmwareFirst('1.0')
    );
    $threw = false;
    try {
        (new \FOG\Items\Task())->set('firmwareFirst', '+1');
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    $stored = (new \FOG\Items\Task())->set('firmwareFirst', '1')->get('firmwareFirst');
    $t->check('Task::set() refuses "+1" and stores "1" as int 1', $threw && 1 === $stored);
}

// ---- CSV import -----------------------------------------------------------
$t->check(
    'CSV import: task is not an import class, so no CSV can create a task row',
    null === Route::importExportPage('task', 'import')
);

// ---- The page handlers ----------------------------------------------------
$noWrites = function ($r) {
    return [] === ($r['writes'] ?? null);
};
foreach (['host' => 'HostManagement::deployPost',
          'hostmulti' => 'HostManagement::deployMultiPost',
          'group' => 'GroupManagement::deployPost'] as $handler => $label) {
    $post = ['firmwarefirst' => '1', 'hosts' => [12]];
    $r = ffaPage("$handler:" . FFA_DEPLOY_ONLY, $post);
    $t->check(
        "$label: tasktype.1 only, firmwarefirst posted: refused 403, no write ("
        . json_encode($r) . ')',
        403 === ($r['code'] ?? 0)
            && false !== strpos((string)($r['error'] ?? ''), $noPermission)
            && $noWrites($r)
    );
    $r = ffaPage("$handler:" . FFA_DEPLOY_AND_FIRMWARE, $post);
    $t->check(
        "$label: with tasktype.30 the post is not refused by the gate ("
        . json_encode($r) . ')',
        false === strpos((string)($r['error'] ?? ''), $noPermission)
            && 403 !== ($r['code'] ?? 0)
    );
}

// ---- The checkbox ----------------------------------------------------------
// taskingOptionFields() builds the options of the host, multi-host and group
// forms. It renders for a tasktype.30 holder on a Deploy and for nobody else.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$parentDb->responder = function ($sql, $params) use ($manifest) {
    if (false !== strpos($sql, 'FROM `taskTypes`') && false !== strpos($sql, ':id')) {
        $row = [];
        foreach ($manifest['tables']['taskTypes']['columns'] as $column => $type) {
            $row[$column] = '';
        }
        $id = (int)reset($params);
        return array_merge($row, [
            'ttID' => $id, 'ttName' => 'type ' . $id, 'ttIcon' => 'arrow-down',
            'ttType' => 'fog', 'ttIsAdvanced' => '0', 'ttIsAccess' => 'both',
        ]);
    }
    return null;
};
$page = (new \ReflectionClass(\FOG\Pages\GroupManagement::class))->newInstanceWithoutConstructor();
$options = new \ReflectionMethod(\FOG\Pages\GroupManagement::class, 'taskingOptionFields');
$options->setAccessible(true);
$renders = function ($userID, $type) use ($page, $options) {
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', (new User())->set('id', $userID)->set('name', 'probe'));
    }
    $fields = (array)$options->invoke($page, $type, 'col-sm-3 col-form-label');
    return false !== strpos(implode('', array_keys($fields)) . implode('', $fields), 'name="firmwarefirst"');
};
$t->check('checkbox: a tasktype.30 holder sees it on a Deploy', $renders(FFA_DEPLOY_AND_FIRMWARE, TaskType::DEPLOY));
FogTestHarness::setStatic('FOGBase', '_settingsCache', [
    'FOG_FIRMWARE_WITH_DEPLOY' => ['value' => 'before', 'ts' => time()],
]);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$t->check('checkbox: with the setting on before, it asks to wait for the window',
    $renders(FFA_DEPLOY_AND_FIRMWARE, TaskType::DEPLOY)
        && false !== strpos(implode('', array_keys((array)$options->invoke($page, TaskType::DEPLOY, ''))), 'Wait for the firmware update window'));
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$t->check('checkbox: a user without tasktype.30 does not see it on a Deploy', !$renders(FFA_DEPLOY_ONLY, TaskType::DEPLOY));
$t->check('checkbox: not on a Capture, even for a tasktype.30 holder', !$renders(FFA_DEPLOY_AND_FIRMWARE, TaskType::CAPTURE));
$t->check('checkbox: not on a multicast deploy, even for a tasktype.30 holder', !$renders(FFA_DEPLOY_AND_FIRMWARE, TaskType::MULTICAST));
$t->check('checkbox: not on a Firmware Update task', !$renders(FFA_DEPLOY_AND_FIRMWARE, TaskType::FIRMWARE_UPDATE));

// ---- A scheduled post -----------------------------------------------------
foreach (['host' => 'HostManagement::deployPost', 'group' => 'GroupManagement::deployPost'] as $handler => $label) {
    $r = ffaPage(
        "$handler:" . FFA_DEPLOY_AND_FIRMWARE,
        [
            'firmwarefirst' => '1',
            'image' => 1,
            'scheduleType' => 'single',
            'scheduleSingleTime' => '2099-01-01 00:00:00',
        ]
    );
    $t->check(
        "$label: a scheduled post with firmwarefirst is refused ("
        . json_encode($r) . ')',
        false !== strpos((string)($r['error'] ?? ''), 'Updating firmware first needs an instant task')
            && $noWrites($r)
    );
}

$t->finish();
