<?php
/**
 * Several images from one WIM file: who may deploy an edition (#3571).
 *
 * THE RISK. A deploy of an edition puts the file of its owner on a computer.
 * A user who may see the edition, but not the owner, must not get that file.
 * So each place that lets a person deploy an image asks for both images, and
 * refuses with the answer that an image out of scope has there. The refusal
 * makes no task and no schedule, and does not name the owner.
 *
 *  1. The pages of a host, of the host list and of a group, now or scheduled.
 *  2. The API: a task of a host and of a group, and a scheduled task.
 *  3. The computer: iPXE Deploy Image, its list and its generations, the image
 *     PIN, a registration and Replace Host.
 *  4. A schedule that runs has no account, so it is not asked.
 *
 * Each place runs with both images in scope, with the edition only and with
 * the owner only. User 1 does not hold `*`, because no plugin limits a user
 * who does.
 *
 * FOG_TEST_SERIAL: a host replacement holds a server-wide GET_LOCK.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid(). A
 * child process gets the name from its parent.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-edition-scope-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';

/** What user 1 holds. */
const WEC_PERMS = ['host.*', 'group.*', 'image.*', 'task.*', 'scheduledtask.*', 'tasktype.1', 'tasktype.10'];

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
    echo "SKIP WIM edition deploy scope: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

use FOG\Boot\HostReplace;
use FOG\Boot\IpxeBootMenu;
use FOG\Boot\Registration;
use FOG\Items\BootPin;
use FOG\Items\Host;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;

/**
 * One post to one page method. A refusal ends the request, so it runs in a
 * child process.
 *
 * @param string $database the scratch database
 * @param array  $case     node, method, id, post
 *
 * @return void prints 'WEC:' and the answer as JSON
 */
function wecPage($database, array $case)
{
    FogTestHarness::boot('wim-edition-scope-page');
    error_reporting(E_ERROR | E_PARSE);
    $pdo = wsafePdo($database);
    $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $database);
    wedRig();
    wedOnline();
    wedCan(...WEC_PERMS);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wec-token';
    efdRequest($case['node'], '', $case['post']);
    $GLOBALS['filter_input_array_fixture'] = $case['post'];
    $GLOBALS['type'] = 1;
    // The router calls <sub>Post() for a POST.
    $GLOBALS['sub'] = strtolower((string)preg_replace('/Post$/', '', $case['method']));
    $GLOBALS['id'] = $case['id'];
    if ($case['id'] < 1) {
        unset($GLOBALS['id']);
    }
    // The page stubs, after the boot: their parents need the autoloader.
    $page = 'host' === $case['node']
        ? new class extends HostManagement {
            use EfdPageStub;
        }
        : new class extends GroupManagement {
            use EfdPageStub;
        };
    ob_start();
    register_shutdown_function(static function () {
        $out = (string)ob_get_clean();
        echo 'WEC:' . json_encode(['status' => (int)http_response_code(), 'body' => $out]);
    });
    try {
        $page->{$case['method']}();
    } catch (EfdSent $e) {
        http_response_code((int)$e->status);
        echo json_encode($e->body);
    }
}

if ('--page' === ($argv[1] ?? '')) {
    wecPage($argv[2], (array)json_decode($argv[3], true));
    exit(0);
}

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
$pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
FogTestHarness::boot('wim-edition-scope-db');
error_reporting(E_ERROR | E_PARSE);
foreach (['FOG_VERSION' => '1.6.0-snapshot', 'FOG_CHANNEL' => 'snapshot'] as $name => $value) {
    defined($name) || define($name, $value);
}
efdBind($pdo, $database);
wedRig();
wedOnline();
// The boot classes read the request of this process.
require_once __DIR__ . '/lib/boot-filter-input-fixture.php';
$root = wedRoot();
$pdo->exec("SET SESSION sql_mode = ''");
wedLookups($pdo);
wedTaskLookups($pdo);

$one = static function ($statement) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
$seed = static function () use ($pdo, $root) {
    wedTaskSeed($pdo, $root);
    wedCan(...WEC_PERMS);
    $_POST = $_GET = [];
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => [], INPUT_GET => [], INPUT_SERVER => []];
};
// The tasks and the schedules that a place made: host:image:edition, and
// target:type:image.
$left = static function () use ($one) {
    return trim(
        $one("SELECT CONCAT_WS(':', `taskHostID`, `taskImageID`, COALESCE(`taskWimEditionID`, '-')) FROM `tasks` WHERE `taskID` > 9 ORDER BY `taskID`")
        . '|' . $one("SELECT CONCAT_WS(':', IF(`stIsGroup` IN ('', '0'), 'host', 'group'), `stGroupHostID`, `stTaskTypeID`, COALESCE(`stImageID`, '-')) FROM `scheduledTasks` ORDER BY `stID`"),
        '|'
    );
};
/**
 * The checks of one place: $send(images out of scope) gives the answer as
 * text. $made is what it leaves with both images in scope, and $before does
 * more of the seed.
 */
$place = static function ($what, callable $send, $made, ?callable $more = null) use ($t, $seed, $left, $pdo) {
    $start = static function () use ($seed, $more) {
        $seed();
        if ($more) {
            $more();
        }
    };
    $start();
    $got = $send([]);
    $t->check("$what: with both images in scope it leaves '$made', got '{$left()}' " . substr($got, 0, 300), $made === $left());
    $refusals = [];
    foreach (['the edition only' => [1], 'the owner only' => [2, 5], 'neither' => [1, 2, 5]] as $scope => $deny) {
        $start();
        $before = wedTaskRows($pdo);
        $refusals[$scope] = $send($deny);
        $t->check(
            "$what: $scope in scope is refused, and nothing is written: '{$left()}' " . substr($refusals[$scope], 0, 300),
            $before === wedTaskRows($pdo) && $refusals[$scope] !== $got
        );
        $t->check("$what: $scope in scope: the answer does not name the owner", false === strpos($refusals[$scope], 'Win11 Home'));
    }
    if ('PATCH v2 scheduled task' === $what) {
        // The body names the hidden image, so v2 answers as for a missing one
        // (#4165). A hidden owner is found later, by the write service.
        $t->check("$what: a hidden image is answered as a missing one: " . json_encode($refusals), 0 === strpos($refusals['the owner only'], '422 ')
            && $refusals['the owner only'] === $refusals['neither']);
        return $refusals['the edition only'];
    }
    $t->check("$what: the refusal is that of an image out of scope: " . json_encode($refusals), $refusals['the edition only'] === $refusals['the owner only']);
    return $refusals['the edition only'];
};
// An answer with nothing in it that changes on each request.
$text = static function ($status, $body) {
    $body = json_decode($body, true) ?: ['raw' => $body];
    unset($body['instance']);
    return $status . ' ' . json_encode($body);
};

// ----------------------------------------------------------- 1. the pages

$post = static function (array $case, array $deny) use ($database, $text) {
    $env = getenv();
    $env['WED_DENY'] = implode(',', $deny);
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--page', $database, (string)json_encode($case)],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $answer = json_decode((string)substr($out, (int)strpos($out, 'WEC:') + 4), true) ?: ['status' => 0, 'body' => $out];
    return $text($answer['status'], $answer['body']);
};
$cron = [
    'scheduleType' => 'cron', 'scheduleCronMin' => '0', 'scheduleCronHour' => '1', 'scheduleCronDOM' => '*',
    'scheduleCronMonth' => '*', 'scheduleCronDOW' => '*'
];
$now = ['scheduleType' => 'instant', 'snapin' => -1];
foreach ([
    'the host page' => ['host', 'deployPost', 2, $now, '2:1:2'],
    'the host page, scheduled' => ['host', 'deployPost', 2, $cron, 'host:2:1:-'],
    // Host 1 has another image. The whole request is refused. The list skips
    // a host with a queued task, so that task goes first.
    'the host list' => ['host', 'deployMultiPost', 0, ['hosts' => ['1', '2']] + $now, '1:3:-,2:1:2'],
    'the group page' => ['group', 'deployPost', 2, ['image' => 5, 'conflicts' => 'replace'] + $now, '1:1:5'],
    'the group page, scheduled' => ['group', 'deployPost', 2, ['image' => 2] + $cron, 'group:2:1:2'],
] as $what => list($node, $method, $id, $fields, $made)) {
    $refusal = $place($what, static function (array $deny) use ($post, $node, $method, $id, $fields) {
        return $post(['node' => $node, 'method' => $method, 'id' => $id, 'post' => $fields], $deny);
    }, $made, 'deployMultiPost' !== $method ? null : static function () use ($pdo) {
        $pdo->exec('DELETE FROM `tasks`');
    });
    $t->check("$what: the refusal is a 403: $refusal", 0 === strpos($refusal, '403 '));
}
// The image of the host itself was never checked. That stays.
foreach ([4 => '4:1:-', 1 => '1:3:-'] as $hostID => $made) {
    $seed();
    $pdo->exec('DELETE FROM `tasks`');
    $got = $post(['node' => 'host', 'method' => 'deployPost', 'id' => $hostID, 'post' => $now], [1, 3]);
    $t->check("the host page, an image that is no edition: '{$left()}' $got", $made === $left());
}

// ------------------------------------------------------------- 2. the API

$http = static function ($method, $uri, array $body, array $deny) use ($database) {
    $r = wsafeRequest(__FILE__, $database, $method, $uri, (string)json_encode($body), [
        'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
        'SNAP_PERMS' => implode(',', WEC_PERMS), 'WED_DENY' => implode(',', $deny)
    ], false);
    return [(int)$r['status'], $r['body']];
};
$plan = [
    'name' => 's', 'type' => 'C', 'minute' => '0', 'hour' => '1', 'dayOfMonth' => '*', 'month' => '*', 'dayOfWeek' => '*',
    'isGroupTask' => 0, 'taskTypeID' => 1, 'hostID' => 2
];
// A stored schedule, as host or group, target, type and image.
$stored = static function ($isGroup, $target, $typeID, $imageID) use ($pdo) {
    return static function () use ($pdo, $isGroup, $target, $typeID, $imageID) {
        $pdo->prepare(
            'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stMinute`, `stHour`, `stDOM`, `stMonth`, `stDOW`, `stIsGroup`,'
            . " `stGroupHostID`, `stTaskTypeID`, `stImageID`, `stActive`) VALUES (5, 'old', 'C', '0', '1', '*', '*', '*', ?, ?, ?, ?, '1')"
        )->execute([(string)$isGroup, $target, $typeID, $imageID]);
    };
};
$doors = [];
foreach (['/fog' => 'PUT', '/fog/api/v1' => 'PATCH'] as $base => $edit) {
    $doors += [
        "POST $base/host/2/task" => ['POST', "$base/host/2/task", ['taskTypeID' => 1], '2:1:2'],
        "POST $base/group/1/task" => ['POST', "$base/group/1/task", ['taskTypeID' => 1, 'conflicts' => 'replace'], '1:3:-,2:1:2'],
        "POST $base/group/2/task, a picked image" => ['POST', "$base/group/2/task", ['taskTypeID' => 1, 'imageID' => 5, 'conflicts' => 'replace'], '1:1:5'],
        "POST $base/scheduledtask, a host" => ['POST', "$base/scheduledtask", $plan, 'host:2:1:-'],
        "POST $base/scheduledtask, a group" => ['POST', "$base/scheduledtask", ['isGroupTask' => 1, 'hostID' => 1] + $plan, 'group:1:1:-'],
        "POST $base/scheduledtask, a picked image" => ['POST', "$base/scheduledtask", ['isGroupTask' => 1, 'imageID' => 2] + $plan, 'group:2:1:2'],
        "$edit $base/scheduledtask, the image" => [$edit, "$base/scheduledtask/5", ['imageID' => 2], 'group:2:1:2', $stored(1, 2, 1, 3)],
        "$edit $base/scheduledtask, the host" => [$edit, "$base/scheduledtask/5", ['hostID' => 2], 'host:2:1:-', $stored(0, 1, 1, null)],
        "$edit $base/scheduledtask, the type" => [$edit, "$base/scheduledtask/5", ['taskTypeID' => 1], 'host:2:1:-', $stored(0, 2, 10, null)],
        "$edit $base/scheduledtask, a host for a group" => [$edit, "$base/scheduledtask/5", ['isGroupTask' => 0], 'host:2:1:-', $stored(1, 2, 1, null)],
        // A flag can be any text: 'y' is on.
        "$edit $base/scheduledtask, a group for a host" => [$edit, "$base/scheduledtask/5", ['isGroupTask' => 'y'], 'group:1:1:-', $stored(0, 1, 1, null)],
        "PUT $base/scheduledtask/join, a group for a host" => ['PUT', "$base/scheduledtask/join", ['ids' => [5], 'isGroupTask' => 'y'], 'group:1:1:-', $stored(0, 1, 1, null)],
        "PUT $base/scheduledtask/join" => ['PUT', "$base/scheduledtask/join", ['ids' => [5], 'imageID' => 2], 'group:2:1:2', $stored(1, 2, 1, 3)],
    ];
}
$doors += [
    'POST v2 host task' => ['POST', '/fog/api/v2/hosts/2/tasks', ['taskTypeId' => 1], '2:1:2'],
    'POST v2 group task' => ['POST', '/fog/api/v2/groups/1/tasks', ['taskTypeId' => 1, 'conflicts' => 'replace'], '1:3:-,2:1:2'],
    'PATCH v2 scheduled task' => ['PATCH', '/fog/api/v2/scheduled-tasks/5', ['imageId' => 2], 'group:2:1:2', $stored(1, 2, 1, 3)],
];
foreach ($doors as $what => $door) {
    list($method, $uri, $body, $made) = $door;
    $refusal = $place($what, static function (array $deny) use ($http, $text, $method, $uri, $body) {
        return $text(...$http($method, $uri, $body, $deny));
    }, $made, $door[4] ?? null);
    $t->check("$what: the refusal is that of a missing image: " . substr($refusal, 0, 200), 0 === strpos($refusal, '404 '));
}
// A queued task of an edition that goes to another host.
$queued = static function () use ($pdo, $http) {
    $pdo->exec('DELETE FROM `tasks`');
    $http('POST', '/fog/api/v1/host/2/task', ['taskTypeID' => 1], []);
    $pdo->exec('UPDATE `tasks` SET `taskID` = 20');
};
foreach ([
    ['PUT', '/fog/task/20', ['hostID' => 4]], ['PATCH', '/fog/api/v1/task/20', ['hostID' => 4]],
    ['PATCH', '/fog/api/v2/tasks/20', ['hostId' => 4]], ['PUT', '/fog/api/v1/task/join', ['ids' => [20], 'hostID' => 4]],
] as list($method, $uri, $body)) {
    $refusal = $place("$method $uri, another host", static function (array $deny) use ($http, $text, $method, $uri, $body) {
        return $text(...$http($method, $uri, $body, $deny));
    }, '4:1:2', $queued);
    $t->check("$method $uri, another host: the refusal is that of a missing image: " . substr($refusal, 0, 200), 0 === strpos($refusal, '404 '));
}
// The host that it has, and another host with another image, need no owner.
foreach ([[['hostID' => 2, 'name' => 'n'], '2:1:2'], [['hostID' => 4, 'imageID' => 3], '4:3:-']] as list($body, $made)) {
    $seed();
    $queued();
    list($code, $answer) = $http('PATCH', '/fog/api/v1/task/20', $body, [1]);
    $t->check('PATCH task ' . json_encode($body) . ": $code '{$left()}' " . substr($answer, 0, 200), 200 === $code && $made === $left());
}
// Values that the schedule holds are no new reference.
foreach ([
    ['PUT', '/fog/scheduledtask/5', ['name' => 'new', 'taskTypeID' => 1, 'hostID' => 2, 'isGroupTask' => 0]],
    ['PATCH', '/fog/api/v1/scheduledtask/5', ['name' => 'new']],
    ['PATCH', '/fog/api/v2/scheduled-tasks/5', ['name' => 'new']],
] as list($method, $uri, $body)) {
    $seed();
    $stored(0, 2, 1, null)();
    list($code, $answer) = $http($method, $uri, $body, [1]);
    $t->check("$method $uri, stored values: $code " . substr($answer, 0, 200), 200 === $code && 'new' === $one('SELECT `stName` FROM `scheduledTasks`'));
}
// A task that is no deploy of the image is as before.
$seed();
$pdo->exec('DELETE FROM `tasks`');
list($code) = $http('POST', '/fog/api/v1/host/2/task', ['taskTypeID' => 10], [1]);
$t->check("an inventory task does not ask for the owner: $code '{$left()}'", $code < 300 && 0 === strpos($left(), '2:'));
$seed();
list($code) = $http('POST', '/fog/api/v1/host/4/task', ['taskTypeID' => 1], [1]);
$t->check("a deploy of the image of a host, which is no edition, is as before: $code '{$left()}'", $code < 300 && '4:1:-' === $left());

// ------------------------------------------------------------ 3. the computer

$seed();
foreach ([
    'both images' => [[], true], 'the edition only' => [[1], false], 'the owner only' => [[2], false],
] as $what => list($deny, $want)) {
    wedDeny($deny);
    $got = [BootPin::imageInScope(2), BootPin::imageInScope(2, 1)];
    // The question of the acting user reads a list too, which a plugin limits.
    wedDeny($deny, true);
    $got[] = BootPin::imageInScope(2);
    $t->check("the image PIN, $what: " . json_encode($got), [$want, $want, $want] === $got);
}
wedDeny([]);

/** The boot menu, without the request that it answers. */
$menu = static function ($hostID) {
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($hostID));
    FogTestHarness::setStatic('FOGBase', 'requestMacs', []);
    $menu = new class extends IpxeBootMenu {
        public function __construct()
        {
            $this->_kernel = '';
            $this->_storage = '';
        }
    };
    $url = new \ReflectionProperty(IpxeBootMenu::class, '_booturl');
    if (PHP_VERSION_ID < 80100) {
        $url->setAccessible(true);
    }
    $url->setValue($menu, 'http://192.0.2.1/fog/service/ipxe/boot.php');
    return $menu;
};
$screen = static function (callable $call) {
    ob_start();
    try {
        $call();
    } finally {
        $out = (string)ob_get_clean();
    }
    return $out;
};
$out = $place('iPXE Deploy Image', static function (array $deny) use ($menu, $screen) {
    wedDeny($deny);
    return $screen(static function () use ($menu) {
        $menu(4)->setTasking(2, 1);
    });
}, '4:1:2');
$t->check("iPXE Deploy Image: the refusal: $out", false !== strpos($out, 'That image is not in a site this account manages.'));
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_IMAGE_LIST_MENU', '1'), ('FOG_PXE_ARCHIVE_DEPLOY', '1')");
\FOG\Base\FOGBase::clearSettingsCache();
foreach (['both images' => [[], true], 'the edition only' => [[1], false], 'the owner only' => [[2], false]] as $what => list($deny, $want)) {
    $seed();
    wedDeny($deny);
    $out = $screen(static function () use ($menu) {
        $menu(4)->printImageList(1);
    });
    $t->check("the list of iPXE Deploy Image, $what: " . json_encode($want), $want === (false !== strpos($out, 'Win11 Pro')) && false !== strpos($out, 'Linux'));
    $out = $screen(static function () use ($menu) {
        $Menu = $menu(4);
        $select = new \ReflectionMethod(IpxeBootMenu::class, '_selectPxeDeploy');
        if (PHP_VERSION_ID < 80100) {
            $select->setAccessible(true);
        }
        $select->invoke($Menu, 2, 1);
    });
    $t->check("the generations of iPXE Deploy Image, $what: $out", $want === (false === strpos($out, 'That image is not in a site this account manages.')));
}

$ip = '198.18.' . mt_rand(0, 255) . '.' . mt_rand(1, 254);
register_shutdown_function(static function () use ($ip) {
    @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fog_auth_ratelimit_' . md5($ip));
});
$login = bin2hex(random_bytes(8));
$pdo->prepare('UPDATE `users` SET `uPass` = ? WHERE `uId` = 1')->execute([password_hash($login, PASSWORD_DEFAULT)]);
$account = $one('SELECT `uName` FROM `users` WHERE `uId` = 1');
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_REGISTRATION_ENABLED', '1'), ('FOG_HOST_IDENTIFY_SMBIOS', 'off')");
\FOG\Base\FOGBase::clearSettingsCache();
$_SERVER['REQUEST_METHOD'] = 'POST';
$noDeploy = 'Done, without imaging: that account may not deploy.';

// The deploy at the end of a registration, for a host that has the edition.
$register = static function (array $fields, $quick, array $deny) use ($ip) {
    wedDeny($deny);
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => array_map('base64_encode', $fields), INPUT_GET => [], INPUT_SERVER => ['REMOTE_ADDR' => $ip]];
    FogTestHarness::setStatic('FOGBase', 'Host', new Host(2));
    FogTestHarness::setStatic(Registration::class, '_registrant', null);
    $deploy = new \ReflectionMethod(Registration::class, '_deployHost');
    if (PHP_VERSION_ID < 80100) {
        $deploy->setAccessible(true);
    }
    return (string)wedAsk(static function () use ($deploy, $quick) {
        $deploy->invoke(null, $quick);
    });
};
$good = ['username' => $account, 'password' => $login];
foreach (['full' => false, 'quick, with a login' => true] as $what => $quick) {
    $refusal = $place("a registration, $what", static function (array $deny) use ($register, $good, $quick) {
        return $register($good, $quick, $deny);
    }, '2:1:2');
    $t->check("a registration, $what: the refusal: $refusal", "0 $noDeploy" === $refusal);
}
// Quick registration without an account: the administrator chose the image.
$seed();
$got = $register([], true, [1]);
$t->check("a quick registration has no account to ask: $got '{$left()}'", '2:1:2' === $left());

// Replace Host, through the whole request.
$replace = static function ($action, $host, array $more, array $deny) use ($ip, $login, $account) {
    wedDeny($deny);
    $fields = array_map('base64_encode', ['username' => $account, 'password' => $login, 'host' => $host, 'mac' => '02:00:00:00:92:f1'] + $more);
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => ['action' => $action] + $fields, INPUT_GET => [], INPUT_SERVER => ['REMOTE_ADDR' => $ip]];
    \FOG\Base\FOGBase::$requestMacs = [];
    ob_start();
    try {
        (new \ReflectionClass(HostReplace::class))->newInstanceWithoutConstructor()->handle();
    } finally {
        $body = (string)ob_get_clean();
    }
    return $body;
};
foreach ([
    'both images' => ['h2', [], 'deploy=1', 'Done, with imaging', '2:1:2'],
    'the edition only' => ['h2', [1], "deploy=0\ndeploynote=that account may not deploy", $noDeploy, ''],
    'the owner only' => ['h2', [2], "deploy=0\ndeploynote=that account may not deploy", $noDeploy, ''],
    'an image that is no edition' => ['h4', [1], 'deploy=1', 'Done, with imaging', '4:1:-'],
] as $what => list($host, $deny, $preview, $outcome, $made)) {
    $seed();
    // A host with an active task cannot be replaced.
    $pdo->exec('DELETE FROM `tasks`');
    $before = wedTaskRows($pdo);
    $body = $replace('preview', $host, [], $deny);
    $t->check("Replace Host, preview, $what: " . json_encode($body), false !== strpos($body, "\n$preview") && $before === wedTaskRows($pdo));
    $macs = preg_match('/^macs=(.*)$/m', $body, $m) ? $m[1] : '';
    $body = $replace('commit', $host, ['expectmacs' => $macs, 'doimage' => '1'], $deny);
    $t->check("Replace Host, commit, $what: " . json_encode($body) . " '{$left()}'", "#!ok\n$outcome" === $body && $made === $left());
    $t->check("Replace Host, commit, $what: the computer is replaced", '02:00:00:00:92:f1' === $one('SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = ' . substr($host, 1)));
}

// ------------------------------------------------------ 4. a schedule that runs

$log = tempnam(sys_get_temp_dir(), 'wec');
register_shutdown_function(static function () use ($log) {
    @unlink($log);
});
FogTestHarness::setStatic('FOGService', 'log', $log);
FogTestHarness::setStatic('FOGService', 'zzz', 60);
$seed();
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('SCHEDULERGLOBALENABLED', '1')");
\FOG\Base\FOGBase::clearSettingsCache();
$stored(0, 2, 1, null)();
$pdo->exec("UPDATE `scheduledTasks` SET `stMinute` = '*', `stHour` = '*'");
wedDeny([1]);
$class = new \ReflectionClass(\FOG\Service\TaskScheduler::class);
$run = $class->getMethod('_commonOutput');
if (PHP_VERSION_ID < 80100) {
    $run->setAccessible(true);
}
$run->invoke($class->newInstanceWithoutConstructor());
$t->check("a schedule that runs asks for no scope: '{$left()}'", 0 === strpos($left(), '2:1:2'));

$t->finish();
