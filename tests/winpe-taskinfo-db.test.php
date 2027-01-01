<?php
/**
 * service/winpe/taskinfo.php trades the boot token of a WIM task for its
 * values and one read token (#3576).
 *
 * The endpoint has no login. The test runs the real file under php-cgi on a
 * real database, and looks at the reply, the row of the task and the PHP
 * error log:
 *
 *  - who asks: only the token with its MAC opens the task. A registered host
 *    that has the MAC is never read, and its task never passes;
 *  - replay and two at once: until the check-in a new read token replaces the
 *    old one. After it, the token of the deploy that runs stays. A task that
 *    changes between the lookup and the write keeps its token too;
 *  - fails open: a read or a write that fails gives no token;
 *  - edge input: a bad token or MAC gives the one refusal text.
 *
 * Each refusal writes one log line, and no log has the token, its hash or
 * the MAC field.
 *
 * The tasks are made with SQL, so a case can hold a row that no code writes.
 * tests/hostless-wim-deploy-db.test.php makes them at the boot menu.
 *
 * Needs a MariaDB or MySQL server, as tests/hostinfo-local-winpe-db.test.php
 * does, and php-cgi. It creates and drops its own database.
 *
 * Usage: php tests/winpe-taskinfo-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WinPE task info: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
require __DIR__ . '/lib/portable-create.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const MAC = '02:46:00:00:35:76';
const TOKEN = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
const REMOTE = '198.51.100.40';
// The read token hash of a task before a request.
const HELD = '7777777777777777777777777777777777777777777777777777777777777777';

FogTestHarness::boot('winpe-taskinfo-db');
// A server can run PHP with the C locale, where escapeshellarg() drops the letters
// of a name that are not ASCII.
setlocale(LC_ALL, 'C');

use FOG\Boot\WinpeTaskInfo;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\ContentToken;
use FOG\Service\NodeWrites;
use FOG\Util\ImagingEngine;

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    $name = (string)getenv('WINPE_DB');
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $pdo = new \PDO(
        preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')) . ";dbname=$name",
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    foreach (['_link' => $pdo, '_dbName' => $name] as $property => $value) {
        $ref = new \ReflectionProperty(\FOG\Db\PDODB::class, $property);
        if (PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }
        $ref->setValue(null, $value);
    }
    define('DATABASE_NAME', $name);
    $db = new \FOG\Db\PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
    // A plugin that adds a value to the reply of hostinfo.php.
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'HOST_INFO_EXPOSE',
        static function ($args) {
            error_log('a plugin was asked');
            $args['repFields']['leak'] = 'x';
        }
    );
    if ('1' === getenv('WINPE_NODE')) {
        NodeWrites::useForTest(null, true);
    }
    error_reporting(E_ERROR | E_PARSE);
    $race = (string)getenv('WINPE_RACE');
    if ('' !== $race) {
        // The state changes after the lookup of the task, at the first read
        // of the storage tests. The write is the one of the endpoint.
        list($code, $body) = WinpeTaskInfo::answer(
            [
                'method' => 'POST',
                'fogtoken' => filter_input(INPUT_POST, 'fogtoken'),
                'mac' => filter_input(INPUT_POST, 'mac'),
                'remote' => $_SERVER['REMOTE_ADDR'],
            ],
            [
                'rows' => static function (string $sql, array $binds) use ($pdo, &$race): array {
                    if ('' !== $race) {
                        $pdo->exec($race);
                        $race = '';
                    }
                    return ContentToken::rows($sql, $binds);
                },
            ]
        );
        http_response_code($code);
        echo $body;
        exit;
    }
    // The entry point requires commons/base.inc.php relative to the current
    // directory. The harness has booted already, so that file is empty here.
    $root = sys_get_temp_dir() . '/fog-winpe-taskinfo-' . getmypid();
    mkdir("$root/service/winpe", 0700, true);
    mkdir("$root/commons", 0700, true);
    file_put_contents("$root/commons/base.inc.php", "<?php\n");
    chdir("$root/service/winpe");
    register_shutdown_function(static function () use ($root) {
        unlink("$root/commons/base.inc.php");
        chdir(sys_get_temp_dir());
        rmdir("$root/service/winpe");
        rmdir("$root/service");
        rmdir("$root/commons");
        rmdir($root);
    });
    ob_start();
    require dirname(__DIR__) . '/packages/web/service/winpe/taskinfo.php';
    exit;
}

// ----------------------------------------------------------------------- test

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the WinPE task info cases did not run');
    echo "SKIP: no php-cgi binary, so the WinPE task info cases were not run\n";
    $t->finish();
}

$pdo = namedDbOpen();
$name = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec("SET SESSION sql_mode = ''");

$pin = str_repeat('A', 43) . '=';
$queued = (int)TaskState::getQueuedState();
$ended = [
    'checked in' => (int)TaskState::getCheckedInState(),
    'in progress' => (int)TaskState::getProgressState(),
    'complete' => (int)TaskState::getCompleteState(),
    'canceled' => (int)TaskState::getCancelledState(),
    'failed' => (int)TaskState::getFailedState(),
];
foreach (['queued' => $queued] + $ended as $label => $id) {
    $pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$label')");
}
$types = [
    TaskType::DEPLOY => 'type=down',
    TaskType::CAPTURE => 'type=up',
    TaskType::MULTICAST => 'type=down mc=yes',
    TaskType::DEPLOY_DEBUG => 'type=down mode=debug',
];
foreach ($types as $id => $args) {
    $pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs) VALUES ($id, 't$id', 'download', '$args')");
}
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'whole disk', 'n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'everything', 'all')");
$pdo->exec("INSERT INTO os (osID, osName) VALUES (9, 'Windows 11')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostImage, hostPending) VALUES (1, 'registered-seat', 1, '')");

/**
 * The rows one case starts from. Task 9 is the queued deploy of the computer
 * with no host. Host 1 has the same MAC and its own queued task, 20.
 */
$reset = static function () use ($pdo, $pin, $queued): void {
    $pdo->exec('DROP TRIGGER IF EXISTS refuseTaskWrites');
    foreach ([
        'nfsGroupMembers', 'tasks', 'imageVerifications', 'images', 'imageGroupAssoc', 'imageManifestFiles',
        'globalSettings', 'storageNodePaths', 'imageOnNode', 'hostMAC'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([
        'FOG_WEB_HOST' => '192.0.2.10',
        'FOG_WEB_ROOT' => '/fog/',
        'FOG_USED_TASKS' => '1,15,17',
        'IMAGEVERIFYDEPLOYPOLICY' => 'off',
        'FOG_NONREG_DEVICE' => '',
        'FOG_HOSTKEY_ALLOWED_SOURCES' => '',
    ] as $key => $value) {
        $pdo->prepare('INSERT INTO globalSettings (settingKey, settingValue) VALUES (?, ?)')->execute([$key, $value]);
    }
    // Image 3 is one edition of the file of image 1.
    $pdo->prepare(
        'INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEngine, '
        . 'imageEnabled, imageGeneration, imageWimIndex, imageWimAppliedBytes, imageWimSourceID) VALUES '
        . "(1, ?, 'win', 1, 1, 9, 'wim', 1, 4, 0, 1000, NULL), (3, 'Pro', 'win-3', 1, 1, 9, 'wim', 1, 4, 3, 20000000000, 1)"
    )->execute(["Tom's \"Win 11\" Büro image"]);
    $pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, 1), (3, 1, 1)');
    $pdo->exec(
        "INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSHA256) "
        . "VALUES (1, 4, 'image.wim', 10, '" . str_repeat('b', 64) . "')"
    );
    foreach ([1 => '192.0.2.10', 2 => '192.0.2.11'] as $id => $address) {
        $pdo->prepare(
            'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsEnabled, ngmIsMasterNode, '
            . 'ngmHostname, ngmTlsPin, ngmServeHttps, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients) '
            . "VALUES (?, ?, 1, '1', ?, ?, ?, 1, '/images', '/images', 'fog', 'fog', 10)"
        )->execute([$id, "node$id", 1 === $id ? '1' : '0', $address, $pin]);
        $pdo->exec("INSERT INTO imageVerifications (ivImageID, ivNodeID, ivGeneration, ivState) VALUES (1, $id, 4, 'verified')");
    }
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (1, '" . MAC . "', 1)");
    // Node 2 is not the master, so a new choice of a node would show.
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskMAC, taskTokenHash, taskReadTokenHash, taskImageID, '
        . 'taskTypeID, taskStateID, taskNFSGroupID, taskNFSMemberID) VALUES '
        . "(9, 't', NULL, '" . MAC . "', '" . hash('sha256', TOKEN) . "', '" . HELD . "', 1, " . TaskType::DEPLOY . ", $queued, 1, 2), "
        . "(20, 'h', 1, '', '', '', 1, " . TaskType::DEPLOY . ", $queued, 1, 1)"
    );
};
$rowsOf = static function () use ($pdo): array {
    return $pdo->query('SELECT * FROM tasks ORDER BY taskID')->fetchAll(\PDO::FETCH_ASSOC);
};
$held = static function () use ($pdo): string {
    return (string)$pdo->query('SELECT taskReadTokenHash FROM tasks WHERE taskID = 9')->fetchColumn();
};

// The child does not inherit the environment.
$db = ['WINPE_DB' => $name];
foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS'] as $key) {
    if (false !== getenv($key)) {
        $db[$key] = getenv($key);
    }
}
$good = ['mac' => MAC, 'fogtoken' => TOKEN];
/**
 * One request. A string is the raw body, for a field that http_build_query()
 * cannot make.
 */
$send = static function ($post, array $env = []) use ($db): array {
    $reply = problemCgi(
        __FILE__,
        'run',
        $env + $db + [
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_HOST' => '192.0.2.10',
            'REMOTE_ADDR' => REMOTE,
        ],
        is_string($post) ? $post : http_build_query($post)
    );
    preg_match_all('/^\[\[ -z \$(\w+) \]\] && export (\w+)=(.*)$/m', $reply['body'], $m);
    $reply['fields'] = $m[1] === $m[2] ? array_combine($m[1], $m[3]) : ['the names differ' => ''];
    return $reply;
};
// What a log can hold after a request: never the token, a hash or the MAC.
$quiet = static function (array $reply): bool {
    foreach ([TOKEN, hash('sha256', TOKEN), HELD, MAC, 'a plugin was asked', 'Fatal error'] as $text) {
        if (false !== stripos($reply['log'], $text)) {
            return false;
        }
    }
    return true;
};

$denied = 'The server refused the task token of this computer. Start the deploy again from the boot menu.';
$unread = 'The server could not read this task.';
/**
 * One refusal: its status, its text, one log line with this word, and no
 * change of a task row.
 */
$refuse = static function (string $label, int $status, string $text, string $word, $post, array $env = []) use ($t, $send, $quiet, $rowsOf): void {
    $before = $rowsOf();
    $reply = $send($post, $env);
    $t->check(
        "$label: $status and its text: " . $reply['status'] . ' ' . substr($reply['body'], 0, 300),
        $status === $reply['status'] && $text === $reply['body']
    );
    $t->check("$label: no task row changes", $before === $rowsOf());
    $remote = $env['REMOTE_ADDR'] ?? REMOTE;
    $t->check(
        "$label: one log line, with the caller and '$word': " . substr($reply['log'], 0, 500),
        1 === substr_count($reply['log'], 'FOG WinPE task info:')
        && 1 === preg_match('/FOG WinPE task info: refused ' . preg_quote($remote, '/') . ": $word\$/m", $reply['log'])
        && $quiet($reply)
    );
};

// --- the trade ----------------------------------------------------------------
$keys = [
    'type', 'fogtaskid', 'imgid', 'imagename', 'wimindex', 'wimappliedbytes', 'wimrecovery', 'wimfaststartupoff',
    'diskselect', 'fdrive', 'shutdown', 'fogcontenturl', 'fogcontentpin', 'fogcontenttoken', 'fogcontentmanifest'
];
$body = json_encode(
    ['generation' => 4, 'files' => [['path' => 'image.wim', 'size' => 10, 'sha256' => str_repeat('b', 64)]]],
    JSON_UNESCAPED_SLASHES
);
$reset();
$before = $rowsOf();
$reply = $send($good);
$got = $reply['fields'];
$t->check('the token with its MAC: 200: ' . $reply['body'] . $reply['log'], 200 === $reply['status']);
$t->check('exactly the keys of the issue, and no other text: ' . json_encode(array_keys($got)), $keys === array_keys($got) && count($keys) === substr_count(trim($reply['body']), "\n") + 1);
$token = trim($got['fogcontenttoken'] ?? '', "'");
$want = [
    'type' => "'down'",
    'fogtaskid' => "'9'",
    'imgid' => "'1'",
    'imagename' => "'Tom'\\''s \"Win 11\" Büro image'",
    'wimindex' => "'0'",
    'wimappliedbytes' => "'1000'",
    'wimrecovery' => "''",
    'wimfaststartupoff' => "''",
    'diskselect' => "''",
    'fdrive' => "''",
    'shutdown' => "''",
    'fogcontenturl' => "'https://192.0.2.11/fog/service/content.php'",
    'fogcontentpin' => "'$pin'",
    'fogcontenttoken' => "'$token'",
    'fogcontentmanifest' => "'" . hash('sha256', $body) . "'",
];
$t->check('the values of the task, from its own node: ' . json_encode(array_diff_assoc($got, $want)), $want === $got);
$t->check(
    'the task stores the sha256 of the read token',
    1 === preg_match('/\A[0-9a-f]{64}\z/', $token) && hash('sha256', $token) === $held()
);
$after = $rowsOf();
$after[0]['taskReadTokenHash'] = $before[0]['taskReadTokenHash'];
$t->check('nothing else of a task changes', $before === $after);
$t->check('plain text that is not stored', 'no-store' === ($reply['headers']['cache-control'] ?? null)
    && 0 === strpos($reply['headers']['content-type'] ?? '', 'text/plain'));
$t->check('no plugin is asked, and the log has no token: ' . $reply['log'], $quiet($reply) && false === strpos($reply['log'], $token));

$again = trim($send($good)['fields']['fogcontenttoken'] ?? '', "'");
$t->check(
    'a second call before the check-in: a new token, and the first one stops working',
    '' !== $again && $again !== $token && hash('sha256', $again) === $held()
);

$pdo->exec("UPDATE tasks SET taskDiskSelect = 2, taskShutdown = '1' WHERE taskID = 9");
$pdo->exec("UPDATE globalSettings SET settingValue = '/dev/nvme0n1' WHERE settingKey = 'FOG_NONREG_DEVICE'");
$pdo->exec('UPDATE images SET imageWimRecovery = 1, imageWimFastStartupOff = 1 WHERE imageID = 1');
$got = $send($good)['fields'];
$t->check(
    'the choices of the task, the image and the settings: ' . json_encode($got),
    ["'multi'", "'/dev/nvme0n1'", "'1'", "'1'", "'1'"]
    === [$got['diskselect'] ?? null, $got['fdrive'] ?? null, $got['shutdown'] ?? null, $got['wimrecovery'] ?? null, $got['wimfaststartupoff'] ?? null]
);
$pdo->exec('UPDATE tasks SET taskDiskSelect = 1 WHERE taskID = 9');
$t->check('a disk select that is not the menu is empty', "''" === ($send($good)['fields']['diskselect'] ?? null));

$edition = 'UPDATE tasks SET taskWimIndex = 3, taskWimAppliedBytes = 20000000000, taskWimEditionID = 3, taskWimGeneration = 4 WHERE taskID = 9';
$reset();
$pdo->exec($edition);
$got = $send($good)['fields'];
$t->check(
    'an edition: its name, index and size, and the ID of the image with the file: ' . json_encode($got),
    ["'Pro'", "'3'", "'20000000000'", "'1'"]
    === [$got['imagename'] ?? null, $got['wimindex'] ?? null, $got['wimappliedbytes'] ?? null, $got['imgid'] ?? null]
);

// --- MACs ----------------------------------------------------------------------
foreach ([
    'more than one MAC, and one is of the task' => '02:00:00:00:00:01|' . MAC . '|02:00:00:00:00:02',
    'the MAC in uppercase with dashes' => strtoupper(str_replace(':', '-', MAC)),
    '32 MACs' => str_repeat('02:00:00:00:00:01|', 31) . MAC,
    'a value that is not a MAC beside it' => 'x|' . MAC,
] as $label => $macs) {
    $reset();
    $reply = $send(['mac' => $macs] + $good);
    $t->check("$label: 200: " . $reply['log'], 200 === $reply['status'] && $keys === array_keys($reply['fields']));
}
$reset();
$refuse('a method that is not POST', 405, 'This address accepts only POST.', 'method', '', [
    'REQUEST_METHOD' => 'GET',
    'QUERY_STRING' => http_build_query($good),
]);
foreach ([
    'no input' => '',
    'the token with no MAC' => ['fogtoken' => TOKEN],
    'the MAC with no token' => ['mac' => MAC],
    'an empty token' => ['fogtoken' => ''] + $good,
    'a token of 63 characters' => ['fogtoken' => substr(TOKEN, 1)] + $good,
    'a token of 65 characters' => ['fogtoken' => TOKEN . '0'] + $good,
    'a token of 100,000 characters' => ['fogtoken' => str_repeat('a', 100000)] + $good,
    'the token in uppercase' => ['fogtoken' => strtoupper(TOKEN)] + $good,
    'the token with a space' => ['fogtoken' => TOKEN . ' '] + $good,
    'the token with a line end' => ['fogtoken' => TOKEN . "\n"] + $good,
    'the token as an array' => ['fogtoken' => [TOKEN]] + $good,
    'the MAC as an array' => ['mac' => [MAC]] + $good,
    'a text that is not a MAC' => ['mac' => "' OR 1=1 -- "] + $good,
    '33 MACs' => ['mac' => str_repeat('02:00:00:00:00:01|', 32) . MAC] + $good,
    'a MAC field that is too long' => ['mac' => MAC . '|' . str_repeat('x', 1024)] + $good,
] as $label => $post) {
    $refuse($label, 403, $denied, 'input', $post);
}
$t->check('a 405 names the method', 'POST' === ($send('', ['REQUEST_METHOD' => 'PUT'])['headers']['allow'] ?? null));
$refuse('the token in the URL', 403, $denied, 'input', ['mac' => MAC], ['QUERY_STRING' => 'fogtoken=' . TOKEN]);

// --- the wrong caller ------------------------------------------------------------
$refuse('a guessed token', 403, $denied, 'task', ['fogtoken' => str_repeat('0', 64)] + $good);
$refuse('the hash in place of the token', 403, $denied, 'task', ['fogtoken' => hash('sha256', TOKEN)] + $good);
$refuse('the token with another MAC', 403, $denied, 'task', ['mac' => '02:00:00:00:00:01'] + $good);
$refuse('a storage node', 403, $denied, 'node', $good, ['WINPE_NODE' => '1']);
$pdo->exec("UPDATE globalSettings SET settingValue = '203.0.113.0/24' WHERE settingKey = 'FOG_HOSTKEY_ALLOWED_SOURCES'");
$refuse('a source that is not in the list', 403, $denied, 'source', $good);
$t->check('a source in the list: 200', 200 === $send($good, ['REMOTE_ADDR' => '203.0.113.9'])['status']);
$reset();
$pdo->exec("UPDATE hosts SET hostPending = '1'");
$reply = $send($good);
$t->check('a pending host that has the MAC changes nothing: ' . $reply['log'], 200 === $reply['status'] && "'9'" === $reply['fields']['fogtaskid']);
$pdo->exec("UPDATE hosts SET hostPending = ''");

// --- the wrong task ----------------------------------------------------------------
$cases = [
    'the task of a registered host, with this token' => 'UPDATE tasks SET taskHostID = 1 WHERE taskID = 9',
    'a firmware-first task' => "UPDATE tasks SET taskFirmwareFirst = 1 WHERE taskID = 9",
    'an archived version' => 'UPDATE tasks SET taskArchiveGeneration = 0 WHERE taskID = 9',
    'a multicast' => 'UPDATE tasks SET taskTypeID = ' . TaskType::MULTICAST . ' WHERE taskID = 9',
    'a capture' => 'UPDATE tasks SET taskTypeID = ' . TaskType::CAPTURE . ' WHERE taskID = 9',
    'a debug type' => 'UPDATE tasks SET taskTypeID = ' . TaskType::DEPLOY_DEBUG . ' WHERE taskID = 9',
    'a debug deploy' => 'UPDATE tasks SET taskIsDebug = 1 WHERE taskID = 9',
    'a deleted task' => 'DELETE FROM tasks WHERE taskID = 9',
];
foreach ($ended as $label => $id) {
    $cases["a task that is $label"] = "UPDATE tasks SET taskStateID = $id WHERE taskID = 9";
}
foreach ($cases as $label => $sql) {
    $reset();
    $pdo->exec($sql);
    $refuse($label, 403, $denied, 'task', $good);
}
// The computer is registered while its old WinPE runs: the new task of the
// host has the MAC, and no token.
$reset();
$pdo->exec("UPDATE tasks SET taskStateID = {$ended['canceled']} WHERE taskID = 9");
$pdo->exec("UPDATE tasks SET taskMAC = '" . MAC . "' WHERE taskID = 20");
$refuse('canceled, then registered with a new task', 403, $denied, 'task', $good);

// --- a change between the lookup and the write -----------------------------------
foreach ([
    'a check-in' => "taskStateID = {$ended['checked in']}",
    'the start of the deploy' => "taskStateID = {$ended['in progress']}",
    'a cancel' => "taskStateID = {$ended['canceled']}",
    'a registration that takes the task' => 'taskHostID = 1',
    'a new boot token' => "taskTokenHash = '" . str_repeat('9', 64) . "'",
] as $label => $set) {
    $reset();
    $reply = $send($good, ['WINPE_RACE' => "UPDATE tasks SET $set WHERE taskID = 9"]);
    $t->check(
        "$label after the lookup: 403, and the read token stays: " . $reply['body'] . $reply['log'],
        403 === $reply['status'] && $denied === $reply['body'] && HELD === $held()
        && false !== strpos($reply['log'], 'refused ' . REMOTE . ': race') && $quiet($reply)
    );
}
$reset();
$reply = $send($good, ['WINPE_RACE' => 'DELETE FROM tasks WHERE taskID = 9']);
$t->check('a delete after the lookup: 403: ' . $reply['body'], 403 === $reply['status'] && $denied === $reply['body']);
$reset();
$reply = $send($good, ['WINPE_RACE' => "UPDATE tasks SET taskReadTokenHash = '" . str_repeat('8', 64) . "' WHERE taskID = 9"]);
$t->check(
    'another call after the lookup: the last one has the token that works',
    200 === $reply['status'] && hash('sha256', trim($reply['fields']['fogcontenttoken'] ?? '', "'")) === $held()
);

// --- the image or the storage refuses ---------------------------------------------
$changed = 'The WIM file changed after this task was created. Create the task again.';
foreach ([
    'a disabled image' => ['image', 'Image is not enabled', ['UPDATE images SET imageEnabled = 0 WHERE imageID = 1']],
    'an image of the other engine' => [
        'image',
        'This task is a Partclone image; it boots FOS, not WinPE.',
        ["UPDATE images SET imageEngine = 'partclone' WHERE imageID = 1"]
    ],
    'an image that was reset' => [
        'image',
        'This image has no data. Capture or import it before you deploy it.',
        ['UPDATE images SET imageDataState = ' . ImagingEngine::DATA_AWAITING . ' WHERE imageID = 1']
    ],
    'an edition of a new file' => ['image', $changed, [$edition, 'UPDATE images SET imageGeneration = 5 WHERE imageID = 1']],
    'an edition with a new index in the same file' => [
        'image',
        'The edition of this image changed after this task was created. Create the task again.',
        [$edition, 'UPDATE images SET imageWimIndex = 5 WHERE imageID = 3']
    ],
    'an edition that is disabled' => ['image', 'Image is not enabled', [$edition, 'UPDATE images SET imageEnabled = 0 WHERE imageID = 3']],
    'no verified copy' => [
        'storage',
        'WIM deploy needs a verified copy of the image on the storage node node2.',
        ['DELETE FROM imageVerifications WHERE ivNodeID = 2']
    ],
    'a disabled node' => [
        'storage',
        'WIM imaging found no usable storage node for this task.',
        ["UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 2"]
    ],
    'a node with no HTTPS' => [
        'storage',
        'WIM imaging needs "Serve images over HTTPS" on the storage node node2.',
        ['UPDATE nfsGroupMembers SET ngmServeHttps = 0 WHERE ngmID = 2']
    ],
    'a disabled pool on the node' => [
        'storage',
        'The storage pool of the image is turned off.',
        [
            "INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled) VALUES (5, 2, '/pool', '/pool', 0)",
            'INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 2, 5)'
        ]
    ],
    'an image that is being moved' => [
        'storage',
        'The image is being moved on this storage node.',
        [
            "INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath) VALUES (5, 2, '/pool', '/pool')",
            'INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID, ionMoving) VALUES (1, 2, 5, 1)'
        ]
    ],
] as $label => [$word, $text, $sql]) {
    $reset();
    array_map([$pdo, 'exec'], $sql);
    $refuse($label, 409, $text, $word, $good);
}
$reset();
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath) VALUES (5, 2, '/pool', '/pool')");
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 2, 5)');
$reply = $send($good);
$t->check(
    'an image on an extra pool: a token for the same node: ' . $reply['body'] . $reply['log'],
    200 === $reply['status'] && $want['fogcontenturl'] === $reply['fields']['fogcontenturl']
);
foreach (['a read token that is held' => HELD, 'no read token' => ''] as $label => $hash) {
    $reset();
    $pdo->exec('DELETE FROM imageManifestFiles');
    $pdo->exec("UPDATE tasks SET taskReadTokenHash = '$hash' WHERE taskID = 9");
    $reply = $send($good);
    $t->check(
        "no list of the files, $label: 409, and no token works: " . $reply['body'],
        409 === $reply['status'] && 'The server has no list of the files of this image.' === $reply['body'] && '' === $held()
    );
}

// --- a read or a write that fails --------------------------------------------------
foreach (['FOG_NONREG_DEVICE', 'FOG_HOSTKEY_ALLOWED_SOURCES'] as $key) {
    $reset();
    $pdo->exec("DELETE FROM globalSettings WHERE settingKey = '$key'");
    $refuse("no value for $key", 503, $unread, 'setting', $good);
}
foreach ([
    'globalSettings' => [503, $unread, 'setting'],
    'images' => [403, $denied, 'task'],
    'nfsGroupMembers' => [403, $denied, 'task'],
    'imageOnNode' => [503, $unread, 'storage PDOException'],
    'imageVerifications' => [503, $unread, 'storage'],
    'imageManifestFiles' => [503, $unread, 'manifest RuntimeException'],
] as $table => [$status, $text, $word]) {
    $reset();
    $pdo->exec("RENAME TABLE `$table` TO `gone_$table`");
    $refuse("the read of $table fails", $status, $text, $word, $good);
    $pdo->exec("RENAME TABLE `gone_$table` TO `$table`");
}
// A deleted edition clears the ID in the task, so an ID with no row is a read
// that failed.
$reset();
$pdo->exec($edition);
$pdo->exec('DELETE FROM images WHERE imageID = 3');
$refuse('the edition of the task cannot be read', 503, $unread, 'edition', $good);
$pdo->exec('UPDATE tasks SET taskWimEditionID = NULL WHERE taskID = 9');
$got = $send($good)['fields'];
$t->check(
    'a deleted edition: its index and size, and no name: ' . json_encode($got),
    ["''", "'3'", "'20000000000'"] === [$got['imagename'] ?? null, $got['wimindex'] ?? null, $got['wimappliedbytes'] ?? null]
);
$reset();
$pdo->exec('RENAME TABLE `tasks` TO `gone_tasks`');
$reply = $send($good);
$pdo->exec('RENAME TABLE `gone_tasks` TO `tasks`');
$t->check(
    'the read of tasks fails: a refusal, no token, and the task stays: ' . $reply['status'] . ' ' . $reply['body'],
    in_array([$reply['status'], $reply['body']], [[403, $denied], [503, $unread]], true) && HELD === $held()
);
$t->check('and the log has no token or hash: ' . substr($reply['log'], 0, 600), $quiet($reply));
$reset();
$pdo->exec(
    'CREATE TRIGGER refuseTaskWrites BEFORE UPDATE ON tasks FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
);
$refuse('the write fails', 503, $unread, 'write RuntimeException', $good);
$pdo->exec('DROP TRIGGER refuseTaskWrites');

$t->finish();
