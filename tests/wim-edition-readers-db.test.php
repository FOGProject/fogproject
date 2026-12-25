<?php
/**
 * Several images from one WIM file: who sees which image (#3571).
 *
 * THE RISK. The task of an edition stores its owner, the image that holds the
 * file. A user who may see the edition may be not allowed to see the owner. So
 * each text, row and reply that a person reads names the edition, and never
 * the owner, also when the edition is deleted. A filter, a search and a sort
 * are readers too: a match on the stored ID tells which task uses the file.
 *
 *  1. The API: a list, `ids`, `names` and `count`, one task, a filter, a sort,
 *     pages, the three searches and SearchBuilder, on each prefix.
 *  2. The two task grids of the management pages.
 *  3. The task log.
 *  4. The computer: the check-in, the check-out and an error report, with the
 *     e-mail, the notification and the time of the last deploy.
 *  5. The texts of the storage rules and the deploy policy.
 *
 * User 1 does not hold `*`, and a listener hides the owner, image 1, from each
 * read of one image and from each list.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid(). A
 * child process gets the name from its parent.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-edition-readers-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';

/** What user 1 holds. */
const WER_PERMS = ['host.*', 'group.*', 'image.*', 'task.*', 'tasklog.*', 'tasktype.1'];

/**
 * Gives a request in a child process the scope listener and a storage node
 * that always answers.
 *
 * @return void
 */
function apiRouteRigHook()
{
    wedRig();
    wedOnline();
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM edition readers: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Base\EventManager;
use FOG\Items\Host;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Router\Route;
use FOG\TaskHandling\TaskError;
use FOG\TaskHandling\TaskQueue;

/**
 * The boot of a process that binds the scratch database itself.
 *
 * @param string $database the scratch database
 *
 * @return \PDO
 */
function werBoot($database)
{
    FogTestHarness::boot('wim-edition-readers-db');
    error_reporting(E_ERROR | E_PARSE);
    foreach (['FOG_VERSION' => '1.6.0-snapshot', 'FOG_CHANNEL' => 'snapshot'] as $name => $value) {
        defined($name) || define($name, $value);
    }
    $pdo = wsafePdo($database);
    $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $database);
    wedRig();
    wedOnline();
    return $pdo;
}

/**
 * One request of the computer of a task. Each one can end the process.
 *
 * @param string $database the scratch database
 * @param string $what     checkIn, checkout or error
 * @param string $mac      the computer
 *
 * @return void prints 'WER:' and the answer and the notifications as JSON
 */
function werClient($database, $what, $mac)
{
    werBoot($database);
    require_once __DIR__ . '/lib/filter-input-request-shim.php';
    // Holds what a notification plugin gets.
    $events = new class extends EventManager {
        /** @var array[] */
        public $sent = [];

        public function __construct()
        {
        }

        public function notify($event, $eventData = [])
        {
            $image = $eventData['Image'] ?? null;
            $this->sent[] = [
                $event, (int)(is_object($image) ? $image->get('id') : 0), $eventData['ImageName'] ?? null
            ];
            return true;
        }
    };
    FogTestHarness::setStatic('FOGBase', 'EventManager', $events);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(0));
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['mac' => $mac, 'engine' => 'wim', 'winpever' => '1', 'type' => 'error', 'text' => 'The disk is too small.'];
    ob_start();
    register_shutdown_function(static function () use ($events) {
        $out = (string)ob_get_clean();
        echo 'WER:' . json_encode(['body' => $out, 'events' => $events->sent]);
    });
    if ('error' === $what) {
        new TaskError();
        return;
    }
    (new TaskQueue())->$what();
}

if ('--client' === ($argv[1] ?? '')) {
    werClient($argv[2], $argv[3], $argv[4]);
    exit(0);
}

/**
 * Serves $body for php://input, which the CLI leaves empty.
 */
class WerBody
{
    /** @var string the request body */
    public static $body = '';
    /** @var resource|null */
    public $context;
    /** @var int */
    private $_pos = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        return 'php://input' === strtolower($path);
    }

    public function stream_read($count)
    {
        $chunk = substr(self::$body, $this->_pos, $count);
        $this->_pos += strlen($chunk);
        return $chunk;
    }

    public function stream_eof()
    {
        return $this->_pos >= strlen(self::$body);
    }

    public function stream_stat()
    {
        return [];
    }
}

/**
 * Where a decoded reply shows the owner, or a field that only FOG uses.
 *
 * @param mixed  $reply the reply
 * @param string $path  the place in the reply
 *
 * @return string[]
 */
function werOwner($reply, $path = '')
{
    if (is_string($reply)) {
        $shown = false !== stripos($reply, 'Win11 Home') || 'win11' === $reply
            || false !== strpos($reply, 'node=image&sub=edit&id=1"');
        return $shown ? [$path . '=' . $reply] : [];
    }
    if (!is_array($reply)) {
        return [];
    }
    $found = [];
    $isTask = isset($reply['typeID']) || isset($reply['typeId']);
    foreach ($reply as $key => $value) {
        $name = strtolower((string)$key);
        if (in_array($name, ['imageid', 'logimageid', 'image', 'imagename', 'wimsourceid', 'sourceimageid'], true)
            && 1 === (int)(is_array($value) ? ($value['id'] ?? 0) : (is_numeric($value) ? $value : 0))
        ) {
            $found[] = "$path/$key=1";
        }
        if (0 === strpos($name, 'taskwim')
            || ($isTask && in_array($name, ['wimindex', 'wimappliedbytes', 'wimgeneration', 'wimeditionid'], true))
        ) {
            $found[] = "$path/$key";
        }
        $found = array_merge($found, werOwner($value, "$path/$key"));
    }
    return $found;
}

$t = new FogChecks();
$database = wsafeSetup();
$pdo = werBoot($database);
$root = wedRoot();
wedLookups($pdo);
wedTaskLookups($pdo);
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
/** A task page that throws its reply. */
class WerTaskPage extends \FOG\Pages\TaskManagement
{
    use EfdPageStub;
}

$one = static function ($statement) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
/*
 * Tasks 10 (in progress) and 20 (complete) of the edition `Win11 Pro`, 11
 * (queued) and 21 (complete) of an edition that is deleted, and 8 and 9 of
 * wedTaskSeed(). With $owner also 12 (queued) and 22 (complete), which deploy
 * the owner itself.
 */
$seed = static function ($owner = false) use ($pdo, $root) {
    wedTaskSeed($pdo, $root);
    $rows = [
        [10, 2, 3, 3, 20000000000, 4, 2], [20, 2, 4, 3, 20000000000, 4, 2],
        [11, 3, 1, 6, 30000000000, 4, 5], [21, 3, 4, 6, 30000000000, 4, 5],
    ];
    if ($owner) {
        $rows = array_merge($rows, [[12, 4, 1, 0, 0, 0, null], [22, 4, 4, 0, 0, 0, null]]);
    }
    $insert = $pdo->prepare(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . ' `taskNFSMemberID`, `taskCreateBy`, `taskWimIndex`, `taskWimAppliedBytes`, `taskWimGeneration`, `taskWimEditionID`)'
        . " VALUES (?, 'deploy', ?, ?, 1, 1, 1, 1, 'someone', ?, ?, ?, ?)"
    );
    foreach ($rows as $row) {
        $insert->execute($row);
    }
    // The key of the task empties: the task of a deleted edition.
    $pdo->exec('DELETE FROM `images` WHERE `imageID` = 5');
    $pdo->exec('UPDATE `hosts` SET `hostImage` = 2 WHERE `hostID` = 3');
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'IMAGEVERIFYDEPLOYPOLICY'");
    \FOG\Base\FOGBase::clearSettingsCache();
    wedDeny([1], true);
    wedCan(...WER_PERMS);
};
$seed();
$t->check('the seed: tasks 11 and 21 have no edition any more', ',' === $one('SELECT `taskWimEditionID` FROM `tasks` WHERE `taskID` IN (11, 21)'));

// ------------------------------------------------------------- 1. the API

$http = static function ($uri, $body = '') use ($database) {
    $r = wsafeRequest(__FILE__, $database, 'GET', $uri, $body, [
        'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
        'SNAP_PERMS' => implode(',', WER_PERMS), 'WED_DENY' => '1', 'WED_LISTS' => '1'
    ], false);
    return [(int)$r['status'], json_decode($r['body'], true), $r['body']];
};
// The rows of a list, for each shape that a list has.
$rows = static function ($reply) {
    foreach (['data', 'items', 'tasks'] as $key) {
        if (is_array($reply) && isset($reply[$key]) && is_array($reply[$key])) {
            return array_values($reply[$key]);
        }
    }
    return is_array($reply) ? array_values($reply) : [];
};
$ids = static function ($reply) use ($rows) {
    $ids = array_map(static function ($row) {
        return is_array($row) ? (int)$row['id'] : (int)$row;
    }, $rows($reply));
    sort($ids);
    return implode(',', $ids);
};

TaskLog::recordStates([10, 11, 20, 21]);
$logID = (int)$one('SELECT MIN(`id`) FROM `taskLog`');
foreach ([
    '/fog/task', '/fog/api/v1/task', '/fog/api/v2/tasks', '/fog/task/list', '/fog/task/current', '/fog/api/v1/task/current',
    '/fog/task/10', '/fog/api/v1/task/10', '/fog/api/v2/tasks/10', '/fog/task/11', '/fog/api/v1/task/11', '/fog/api/v2/tasks/11',
    '/fog/task/names', '/fog/api/v1/task/names', '/fog/task/ids/typeID=1/imageID', '/fog/api/v1/task/ids/typeID=1/imageID',
    '/fog/task/search/deploy', '/fog/api/v1/task/search/deploy', '/fog/api/v1/task?fields=id,imageID', '/fog/task/10?fields=id,imageID',
    '/fog/api/v2/tasks?fields=id,imageId', '/fog/task?expand=image,host', '/fog/api/v1/task?expand=image,host',
    '/fog/host/2', '/fog/api/v1/host/3', '/fog/api/v2/hosts/2', '/fog/tasklog', "/fog/api/v1/tasklog/$logID",
    '/fog/api/v2/task-logs', '/fog/unisearch/deploy',
] as $uri) {
    list($code, $reply, $raw) = $http($uri);
    $found = werOwner($reply);
    $t->check("GET $uri answers and does not show the owner: $code " . json_encode($found) . substr($raw, 0, 160), 200 === $code && [] === $found);
}
$t->check('a reply that shows the owner is found', [] !== werOwner(['a' => [['imageID' => '1']]]) && [] !== werOwner(['host' => ['imagename' => ['id' => 1]]]));

// One task: the edition, and an empty image when it is deleted.
foreach (['/fog/task' => ['imageID', 'image'], '/fog/api/v1/task' => ['imageID', 'image'], '/fog/api/v2/tasks' => ['imageId', null]] as $base => list($key, $object)) {
    list(, $reply) = $http("$base/10");
    $t->check("GET $base/10: the image is the edition: " . json_encode($reply[$key] ?? 'none'), 2 === (int)($reply[$key] ?? 0));
    list(, $gone) = $http("$base/11");
    $t->check("GET $base/11: the image is empty: " . json_encode($gone[$key] ?? null), is_array($gone) && array_key_exists($key, $gone) && 0 === (int)$gone[$key]);
    if ($object) {
        $t->check("GET $base/10: image is the edition", 'Win11 Pro' === ($reply[$object]['name'] ?? null) && 2 === (int)$reply[$object]['id']);
        $t->check("GET $base/11: image is empty: " . json_encode($gone[$object] ?? null), '' === (string)($gone[$object]['name'] ?? '') && 0 === (int)($gone[$object]['id'] ?? 0));
    }
}
// A list: the edition and its link.
foreach (['/fog/task', '/fog/api/v1/task', '/fog/api/v2/tasks'] as $uri) {
    list(, $reply) = $http($uri);
    $shown = [];
    foreach ($rows($reply) as $row) {
        $shown[(int)$row['id']] = (int)($row['imageID'] ?? $row['imageId'] ?? 0);
        if (isset($row['imageLink']) && 10 === (int)$row['id']) {
            $t->check("GET $uri: the link is that of the edition: " . $row['imageLink'], false !== strpos($row['imageLink'], 'id=2">(2) - Win11 Pro</a>'));
        }
        if (isset($row['imageLink']) && 11 === (int)$row['id']) {
            $t->check("GET $uri: no link for a deleted edition: " . $row['imageLink'], false === strpos($row['imageLink'], '<a '));
        }
    }
    ksort($shown);
    $t->check("GET $uri: the image of each task: " . json_encode($shown), [8 => 0, 9 => 3, 10 => 2, 11 => 0, 20 => 2, 21 => 0] === $shown);
}

// A filter, with the tasks of the owner itself.
$seed(true);
$search = static function (array $columns, $value, array $more = []) {
    $request = ['draw' => 1, 'start' => 0, 'length' => 50, 'search' => ['value' => $value], 'columns' => []] + $more;
    foreach ($columns as $data => $text) {
        $request['columns'][] = ['data' => $data, 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => $text]];
    }
    return http_build_query($request + $more);
};
$builder = static function ($field, $condition, array $values) use ($search) {
    return $search([$field => ''], '', ['searchBuilder' => [
        'logic' => 'AND',
        'criteria' => [['origData' => $field, 'data' => $field, 'condition' => $condition, 'type' => 'num', 'value' => $values, 'value1' => $values[0]]]
    ]]);
};
foreach ([1 => '12,22', 2 => '10,20', 3 => '9'] as $imageID => $want) {
    foreach ([
        "/fog/task?filter=imageID=$imageID", "/fog/api/v1/task?filter=imageID=$imageID", "/fog/task/list/imageID=$imageID",
        "/fog/task/ids/imageID=$imageID", "/fog/api/v1/task/ids?filter=imageID=$imageID", "/fog/task/names/imageID=$imageID",
        "/fog/api/v1/task/names?filter=imageID=$imageID", "/fog/api/v1/task?filter=" . rawurlencode("imageID[gte]=$imageID&imageID[lte]=$imageID"),
        "/fog/api/v2/tasks?filter%5BimageId%5D=$imageID", "/fog/api/v2/tasks?filter%5BimageId%5D%5Bgte%5D=$imageID&filter%5BimageId%5D%5Blte%5D=$imageID",
    ] as $uri) {
        list($code, $reply, $raw) = $http($uri);
        $t->check("GET $uri finds the tasks $want: $code {$ids($reply)} " . substr($raw, 0, 120), 200 === $code && $want === $ids($reply));
    }
    list($code, $reply, $raw) = $http("/fog/api/v1/task/count?filter=imageID=$imageID");
    $t->check("the count for image $imageID: $code $raw", 200 === $code && 1 === preg_match('/\b' . count(explode(',', $want)) . '\b/', $raw));
    foreach ([
        'the global search' => $search(['imageID' => ''], (string)$imageID),
        'the search of the column' => $search(['imageID' => (string)$imageID], ''),
        'SearchBuilder' => $builder('imageID', '=', [(string)$imageID]),
        'the search of the link column' => $search(['imageLink' => (string)$imageID], ''),
    ] as $what => $body) {
        list($code, $reply, $raw) = $http('/fog/task', $body);
        $t->check("$what for image $imageID finds the tasks $want: $code {$ids($reply)} " . substr($raw, 0, 120), 200 === $code && $want === $ids($reply));
    }
}
foreach (['/fog/task/ids/id=10/imageID' => '2', '/fog/api/v1/task/ids/id=11/imageID' => '0', '/fog/api/v1/task/ids/id=12/imageID' => '1'] as $uri => $want) {
    list(, $reply, $raw) = $http($uri);
    $t->check("GET $uri answers the shown image: $raw", $want === $ids($reply) || ('0' === $want && '' === $ids($reply)));
}
// A sort, whole and in pages. The empty images come first.
$order = [[8, 11, 21], [12, 22], [10, 20], [9]];
$groups = static function (array $list) use ($order) {
    $at = 0;
    foreach ($order as $want) {
        $got = array_slice($list, $at, count($want));
        sort($got);
        if ($got !== $want) {
            return false;
        }
        $at += count($want);
    }
    return $at === count($list);
};
foreach (['/fog/task?sort=imageID', '/fog/api/v1/task?sort=imageID'] as $uri) {
    list($code, $reply) = $http($uri);
    $got = array_map('intval', array_column($rows($reply), 'id'));
    $t->check("GET $uri sorts on the shown image: $code " . json_encode($got), $groups($got));
}
foreach (['/fog/task?sort=imageID&length=3&start=0', '/fog/api/v1/task?sort=imageID&length=3&start=0'] as $first) {
    $got = [];
    for ($uri = $first, $page = 0; $uri && $page < 9; $page++) {
        list(, $reply) = $http($uri);
        $got = array_merge($got, array_map('intval', array_column($rows($reply), 'id')));
        $uri = (string)($reply['nextUrl'] ?? $reply['links']['next'] ?? '');
        $uri = $uri ? (string)parse_url($uri, PHP_URL_PATH) . '?' . parse_url($uri, PHP_URL_QUERY) : '';
    }
    $t->check("GET $first: each task once, over $page pages: " . json_encode($got), $page > 2 && $groups($got));
}
list($code) = $http('/fog/api/v2/tasks?sort=imageId');
$t->check("v2 has no sort on a field that can be empty: $code", 422 === $code);
// The code of FOG asks for the image that holds the file.
$stored = Route::getIds('task', ['imageID' => 1]);
sort($stored);
$t->check('Route::getIds() in PHP keeps the owner: ' . json_encode($stored), [10, 11, 12, 20, 21, 22] === array_map('intval', $stored));

// ---------------------------------------------------- 2. the grids of the pages

$GLOBALS['node'] = 'task';
$page = new WerTaskPage();
$grid = static function ($method, $body = '') use ($page) {
    WerBody::$body = $body;
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', WerBody::class);
    try {
        $page->$method();
    } catch (EfdSent $e) {
        return $e->body;
    } finally {
        stream_wrapper_restore('php');
    }
    return [];
};
foreach (['getActiveTasks' => [10, 11, 12], 'getRecentTasks' => [20, 21, 22]] as $method => list($pro, $gone, $owner)) {
    $seed();
    $reply = $grid($method);
    $found = werOwner($reply);
    $t->check("$method does not show the owner: " . json_encode($found), [] === $found);
    $byID = array_column($reply['data'] ?? [], null, 'id');
    $t->check(
        "$method shows the edition: " . json_encode([$byID[$pro]['imageID'] ?? null, $byID[$pro]['imagename'] ?? null]),
        2 === (int)($byID[$pro]['imageID'] ?? 0) && 'Win11 Pro' === ($byID[$pro]['imagename'] ?? null)
    );
    $t->check(
        "$method shows no image for a deleted edition: " . json_encode([$byID[$gone]['imageID'] ?? null, $byID[$gone]['imagename'] ?? null]),
        isset($byID[$gone]) && 0 === (int)$byID[$gone]['imageID'] && '' === (string)$byID[$gone]['imagename']
    );
    $seed(true);
    foreach ([
        'the owner, by name' => [$search(['imagename' => ''], 'Win11 Home'), "$owner"],
        'the owner, by ID' => [$search(['imageID' => '1'], ''), "$owner"],
        'the owner, in SearchBuilder' => [$builder('imageID', '=', ['1']), "$owner"],
        'the edition, by name' => [$search(['imagename' => ''], 'Win11 Pro'), "$pro"],
        'the edition, in SearchBuilder' => [$builder('imageID', '=', ['2']), "$pro"],
    ] as $what => list($body, $want)) {
        $got = $ids($grid($method, $body));
        $t->check("$method, a search for $what finds $want, got $got", $want === $got);
    }
}

// ------------------------------------------------------------ 3. the task log

$seed();
foreach ([10, 11] as $taskID) {
    TaskLog::recordState(new Task($taskID));
}
$log = $one("SELECT CONCAT_WS(':', `taskID`, `logImageName`, COALESCE(`logImageID`, 0)) FROM `taskLog` ORDER BY `id`");
$t->check("a state row names the edition, and nothing for a deleted one: $log", '10:Win11 Pro:2,11::0' === $log);
$pdo->exec('DELETE FROM `taskLog`');
TaskLog::recordStates([10, 11, 9]);
$log = $one("SELECT CONCAT_WS(':', `taskID`, `logImageName`, COALESCE(`logImageID`, 0)) FROM `taskLog` ORDER BY `taskID`");
$t->check("the rows of a bulk change name the edition too: $log", '9:Linux:3,10:Win11 Pro:2,11::0' === $log);

// ------------------------------------------------------------ 4. the computer

$mail = "$root.mail";
$capture = "$root.sh";
file_put_contents($capture, "#!/bin/sh\ncat >> \"$mail\"\n");
chmod($capture, 0700);
register_shutdown_function(static function () use ($mail, $capture) {
    widRemove($mail);
    widRemove($capture);
});
$setting = static function ($key, $value) use ($pdo) {
    $pdo->prepare('REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)')->execute([$key, $value]);
    \FOG\Base\FOGBase::clearSettingsCache();
};
// $what of the computer of host $hostID, after the $setup statements.
$client = static function ($what, $hostID, array $setup = []) use ($seed, $pdo, $database, $setting, $mail, $capture) {
    $seed();
    $pdo->exec('DELETE FROM `inventory`');
    $pdo->exec("INSERT INTO `inventory` (`iHostID`, `iPrimaryUser`) VALUES ($hostID, 'someone')");
    $pdo->exec("INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (6, 'Failed', 6)");
    $setting('FOG_EMAIL_ACTION', '1');
    $setting('FOG_EMAIL_ADDRESS', 'imaging@example.test');
    foreach ($setup as $sql) {
        $pdo->exec($sql);
    }
    file_put_contents($mail, '');
    $proc = proc_open(
        [
            PHP_BINARY, '-d', 'sendmail_path=' . escapeshellarg($capture) . ' -t -i', __FILE__,
            '--client', $database, $what, "02:00:00:00:92:0$hostID"
        ],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $answer = json_decode((string)substr($out, (int)strpos($out, 'WER:') + 4), true) ?: ['body' => $out, 'events' => []];
    return $answer + ['mail' => (string)file_get_contents($mail)];
};
$images = static function () use ($pdo) {
    $all = $pdo->query('SELECT * FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_ASSOC);
    return array_column($all, null, 'imageID');
};

$got = $client('checkout', 2);
$t->check('the check-out of the task of an edition works: ' . json_encode($got['body']) . $one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 10'), '##' === $got['body'] && '4' === $one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 10'));
$t->check('the notification of a complete deploy has the edition: ' . json_encode($got['events']), [['HOST_IMAGE_COMPLETE', 2, 'Win11 Pro']] === $got['events']);
$t->check('the e-mail has the edition: ' . $got['mail'], 1 === preg_match('/^Image Used: Win11 Pro\s*$/m', $got['mail']) && false === strpos($got['mail'], 'Win11 Home'));
$log = $one("SELECT DISTINCT CONCAT_WS(':', `logImageName`, `logImageID`) FROM `taskLog` WHERE `taskID` = 10");
$t->check("the log of the check-out has the edition: $log", 'Win11 Pro:2' === $log);
$after = $images();
$t->check(
    'both images get the time of the deploy: ' . json_encode([$after[1]['imageLastDeploy'], $after[2]['imageLastDeploy']]),
    $after[1]['imageLastDeploy'] === $after[2]['imageLastDeploy'] && $after[2]['imageLastDeploy'] === $one('SELECT `hostLastDeploy` FROM `hosts` WHERE `hostID` = 2')
        && 0 === strpos((string)$after[2]['imageLastDeploy'], substr(date('Y'), 0, 2))
);
$seed();
$before = $images();
unset($before[2]['imageLastDeploy'], $after[2]['imageLastDeploy']);
$t->check('nothing else changes in the edition', $before[2] === $after[2]);

$got = $client('checkout', 3, ['UPDATE `tasks` SET `taskStateID` = 3 WHERE `taskID` = 11']);
$t->check('the check-out after the edition was deleted works: ' . json_encode($got['body']), '##' === $got['body']);
$t->check('its notification has no image: ' . json_encode($got['events']), [['HOST_IMAGE_COMPLETE', 0, '']] === $got['events']);
$t->check('its e-mail has no image: ' . $got['mail'], 1 === preg_match('/^Image Used: *\r?$/m', $got['mail']) && false === strpos($got['mail'], 'Win11 Home'));
$t->check('no other image gets the time', $before[2] === array_diff_key($images()[2], ['imageLastDeploy' => 1]) && $one('SELECT `imageLastDeploy` FROM `images` WHERE `imageID` = 2') !== $one('SELECT `imageLastDeploy` FROM `images` WHERE `imageID` = 1'));

foreach ([2 => ['HOST_IMAGE_FAIL', 2, 'Win11 Pro'], 3 => ['HOST_IMAGE_FAIL', 0, '']] as $hostID => $want) {
    $got = $client('error', $hostID);
    $t->check("the notification of an error on host $hostID: " . json_encode($got), [$want] === $got['events']);
    $log = $one('SELECT COUNT(*) FROM `taskLog` WHERE `logImageID` = 1 OR `logImageName` = \'Win11 Home\'');
    $t->check("the log rows of an error on host $hostID do not name the owner: $log", '0' === $log && '0' !== $one('SELECT COUNT(*) FROM `taskLog`'));
}
// A check-in that the storage node ends.
$got = $client('checkIn', 2, [
    "REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('IMAGEVERIFYDEPLOYPOLICY', 'require')",
    'DELETE FROM `imageVerifications`', 'UPDATE `tasks` SET `taskStateID` = 1 WHERE `taskID` = 10'
]);
$t->check('a check-in that the policy refuses names the edition: ' . json_encode($got), false !== strpos($got['body'], 'Win11 Pro') && false === strpos(json_encode($got), 'Win11 Home'));
$got = $client('checkIn', 2, [
    "REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('IMAGEVERIFYDEPLOYPOLICY', 'warn')",
    'DELETE FROM `imageVerifications`', 'UPDATE `tasks` SET `taskStateID` = 1 WHERE `taskID` = 10'
]);
$log = $one("SELECT `logText` FROM `taskLog` WHERE `logText` <> ''");
$t->check("the warning of the policy names the edition: $log " . json_encode($got), false !== strpos($log, 'Image Win11 Pro on node node1 is not verified'));

// ------------------------------------------------- 5. the texts of the storage

$create = static function ($hostID) {
    return wedAsk(static function () use ($hostID) {
        return (new Host($hostID))->createImagePackage(Route::getItem('tasktype', 1), 'Task', false, false, false, false, 't');
    });
};
$seed();
$pdo->exec('DELETE FROM `tasks`');
$pdo->exec('DELETE FROM `imageVerifications`');
$setting('IMAGEVERIFYDEPLOYPOLICY', 'require');
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$got = $create(2);
$t->check('the policy names the edition: ' . json_encode($got), is_string($got) && false !== strpos($got, 'Image Win11 Pro has no verified copy') && false === strpos($got, 'Win11 Home'));
$seed();
$pdo->exec('DELETE FROM `tasks`');
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`, `ngmIsEnabled`,'
    . " `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`) VALUES (2, 'node2', 2, '1', '/images', '/images', '1', '127.0.0.1', 'u', 'p', 10)"
);
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('HOST_NEW_SETTINGS', static function ($arguments) {
    $arguments['StorageNode'] = new StorageNode(2);
});
$got = $create(2);
$t->check('a node with no copy: the text names the edition: ' . json_encode($got), is_string($got) && false !== strpos($got, 'Win11 Pro -> g2') && false === strpos($got, 'Win11 Home'));

$t->finish();
