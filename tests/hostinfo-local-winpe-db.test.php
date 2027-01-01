<?php
/**
 * service/hostinfo.php chooses and binds the node of a locally staged WinPE
 * (#3388), as the boot menu does for a PXE one.
 *
 * THE RISK. The script's request carries no taskinfo, because no boot menu
 * chose a node for it. hostinfo.php mints the content and upload tokens only
 * for the node the task records, so it must choose that node the way
 * getTasking() does, save it, and mint nothing when it cannot. The other
 * requests must keep the node they had.
 *
 * WHAT THIS DRIVES. The real service/hostinfo.php and service/ipxe/boot.php
 * against real tables, each in a php-cgi child:
 *   - a group deploy takes the optimal node, not the recorded master, saves
 *     it, and the content token is for that node;
 *   - a deploy that asks for the target disk is admitted and sends
 *     diskselect (#3575);
 *   - a node a plugin sets is saved and gets the token;
 *   - a capture in a site scope saves the site master and gets the upload
 *     token;
 *   - no HTTPS node, a disabled node, a group that does not match, no
 *     verified copy under Require Verified, a hook that throws and a save
 *     that fails: no token, and the task keeps its node;
 *   - FOS with and without taskinfo=1, and WinPE with taskinfo=1, keep the
 *     recorded node and write nothing else to the task;
 *   - boot.php and hostinfo.php record the same node for the same task;
 *   - two editions and the image that holds their file (#3571) get the same
 *     file, each with its own index and size, and the name of the edition.
 *     After a change of the file, both refuse the task of an edition.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_named_<pid>, made by
 * tests/lib/named-schema-db.php.
 *
 * Usage: php tests/hostinfo-local-winpe-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hostinfo local WinPE: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
require __DIR__ . '/lib/portable-create.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const MAC = '02:46:00:00:33:88';
const HOSTTOKEN = 'ab12ab12ab12ab12ab12ab12ab12ab12';

FogTestHarness::boot('hostinfo-local-winpe-db');

use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\ReportToken;
use FOG\Util\FirmwareObservation;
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
    // hostinfo.php uses the global handle for the host token.
    $GLOBALS['DB'] = $db;
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '198.51.100.40');
    // Both nodes answer the online check without a probe.
    FogTestHarness::setStatic('FOGBase', 'ips', ['192.0.2.10', '192.0.2.11', '192.0.2.12']);
    // The node's storage login, for the staging folder of a capture.
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class {
        public $username;
        public $password;
        public $host;
        public function connect()
        {
            return true;
        }
        public function exists()
        {
            return true;
        }
        public function listDir()
        {
            return [];
        }
        public function disconnect()
        {
        }
    });
    $mode = (string)getenv('WINPE_HOOK');
    if ('' !== $mode) {
        $hooks = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager');
        if (PHP_VERSION_ID < 80100) {
            $hooks->setAccessible(true);
        }
        $hooks->getValue()->register(
            'BOOT_TASK_NEW_SETTINGS',
            static function ($args) use ($mode) {
                if ('throw' === $mode) {
                    throw new \RuntimeException('the hook failed');
                }
                // "node:<id>" or "node:<id>:group:<id>".
                $parts = explode(':', $mode);
                $args['StorageNode'] = new \FOG\Items\StorageNode((int)$parts[1]);
                if (isset($parts[3])) {
                    $args['StorageGroup'] = new \FOG\Items\StorageGroup((int)$parts[3]);
                }
            }
        );
    }
    error_reporting(E_ERROR | E_PARSE);
    // The entry point requires commons/base.inc.php relative to the current
    // directory. The harness has booted already, so that file is empty here.
    $root = sys_get_temp_dir() . '/fog-winpe-' . getmypid();
    mkdir("$root/service/ipxe", 0700, true);
    mkdir("$root/commons", 0700, true);
    file_put_contents("$root/commons/base.inc.php", "<?php\n");
    $entry = 'boot' === getenv('WINPE_ENTRY') ? 'service/ipxe/boot.php' : 'service/hostinfo.php';
    chdir($root . '/' . dirname($entry));
    register_shutdown_function(static function () use ($root) {
        unlink("$root/commons/base.inc.php");
        chdir(sys_get_temp_dir());
        rmdir("$root/service/ipxe");
        rmdir("$root/service");
        rmdir("$root/commons");
        rmdir($root);
    });
    ob_start();
    require dirname(__DIR__) . '/packages/web/' . $entry;
    exit;
}

// ----------------------------------------------------------------------- test

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the local WinPE hostinfo cases did not run');
    echo "SKIP: no php-cgi binary, so the local WinPE hostinfo cases were not run\n";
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
$progress = (int)TaskState::getProgressState();
foreach ([$queued => 'Queued', $progress => 'In-Progress'] as $id => $label) {
    $pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$label')");
}
foreach ([TaskType::DEPLOY => 'type=down', TaskType::CAPTURE => 'type=up'] as $id => $args) {
    $pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs) VALUES ($id, 't$id', 'download', '$args')");
}
$settings = [
    'FOG_WEB_HOST' => '192.0.2.10',
    'FOG_WEB_ROOT' => '/fog/',
    'FOG_USED_TASKS' => '1,15,17',
    'IMAGEVERIFYDEPLOYPOLICY' => 'off',
    'FOG_TFTP_PXE_KERNEL' => 'bzImage',
    'FOG_PXE_BOOT_IMAGE' => 'init.xz',
];
foreach ($settings as $key => $value) {
    $pdo->prepare('INSERT INTO globalSettings (settingKey, settingValue) VALUES (?, ?)')->execute([$key, $value]);
}
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'whole disk', 'n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) VALUES (1, 'everything', 'all')");
$pdo->exec("INSERT INTO os (osID, osName) VALUES (9, 'Windows 11')");
foreach ([1 => ImagingEngine::WIM, 2 => ImagingEngine::PARTCLONE] as $id => $engine) {
    $pdo->prepare(
        'INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, '
        . 'imageEngine, imageEnabled) VALUES (?, ?, ?, 1, 1, 9, ?, 1)'
    )->execute([$id, $engine, $engine, $engine]);
    $pdo->exec("INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES ($id, 1, 1)");
}
$pdo->exec(
    'INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSHA256) '
    . "SELECT imageID, imageGeneration, 'image.wim', 10, '" . str_repeat('b', 64) . "' FROM images"
);
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default'), (2, 'other')");
$pdo->exec(
    "INSERT INTO winpeMedia (wpmID, wpmName, wpmBcdSHA256, wpmBcdSize, wpmSdiSHA256, wpmSdiSize, "
    . "wpmWimSHA256, wpmWimSize, wpmWimImaging) VALUES (4, 'pe', '" . str_repeat('3', 64) . "', 1, '"
    . str_repeat('2', 64) . "', 1, '" . str_repeat('1', 64) . "', 1, 1)"
);
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (1, 'seat', 1)");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (1, '" . MAC . "', 1)");

/**
 * The tables one case starts from: node 1 is the recorded master and is busy,
 * node 2 is idle, node 3 is disabled.
 *
 * @param int $type  the task type
 * @param int $image the image
 */
$reset = static function (int $type = TaskType::DEPLOY, int $image = 1) use ($pdo, $pin, $queued, $progress): void {
    $pdo->exec('DROP TRIGGER IF EXISTS refuseTaskWrites');
    foreach (['nfsGroupMembers', 'tasks', 'imageVerifications', 'networkScopes', 'networkScopeNodes', 'taskLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([1 => ['192.0.2.10', 1, '1'], 2 => ['192.0.2.11', 0, '1'], 3 => ['192.0.2.12', 0, '0']] as $id => $node) {
        $pdo->prepare(
            'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsEnabled, ngmIsMasterNode, '
            . 'ngmHostname, ngmTlsPin, ngmServeHttps, ngmAcceptUpload, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, '
            . "ngmMaxClients) VALUES (?, ?, 1, ?, ?, ?, ?, 1, 1, '/images', '/images', 'fog', 'fog', 10)"
        )->execute([$id, "node$id", $node[2], (string)$node[1], $node[0], $pin]);
    }
    $pdo->exec(
        'INSERT INTO imageVerifications (ivImageID, ivNodeID, ivGeneration, ivState) '
        . "SELECT i.imageID, n.ngmID, i.imageGeneration, 'verified' FROM images i JOIN nfsGroupMembers n"
    );
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskTypeID, taskStateID, taskNFSGroupID, '
        . "taskNFSMemberID) VALUES (9, 't', 1, $image, $type, $queued, 1, 1)"
    );
    // Two running deploys on node 1.
    foreach ([10, 11] as $id) {
        $pdo->exec(
            'INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskTypeID, taskStateID, taskNFSGroupID, '
            . "taskNFSMemberID) VALUES ($id, 't', $id, 1, 1, $progress, 1, 1)"
        );
    }
    $pdo->prepare(
        'UPDATE hosts SET hostInfoKey = ?, hostInfoLock = 1, hostInfoLockTime = ?, hostSiteScopeID = NULL'
    )->execute([hash('sha256', HOSTTOKEN), time()]);
    $pdo->exec("UPDATE globalSettings SET settingValue = 'off' WHERE settingKey = 'IMAGEVERIFYDEPLOYPOLICY'");
};

// The child does not inherit the environment.
$env = ['WINPE_DB' => $name];
foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS'] as $key) {
    if (false !== getenv($key)) {
        $env[$key] = getenv($key);
    }
}
$request = static function (array $post, string $hook = '', string $entry = 'hostinfo') use ($env): array {
    return problemCgi(
        __FILE__,
        'run',
        $env + [
            'WINPE_HOOK' => $hook,
            'WINPE_ENTRY' => $entry,
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_HOST' => '192.0.2.10',
        ],
        http_build_query($post)
    );
};
/**
 * One hostinfo.php reply: its fields, or the text of its refusal.
 */
$hostinfo = static function (array $more = [], string $hook = '') use ($request): array {
    $reply = $request(
        $more + [
            'mac' => MAC,
            'hosttoken' => HOSTTOKEN,
            'content' => '1',
            'contentup' => '1',
            'report' => '1',
        ],
        $hook
    );
    preg_match_all('/^\[\[ -z \$(\w+) \]\] && export \w+=\'(.*)\'$/m', $reply['body'], $m);
    return [
        'fields' => array_combine($m[1], $m[2]),
        'text' => trim($reply['body']) . $reply['log'],
    ];
};
$winpe = ['engine' => 'wim', 'winpever' => '1'];
$task = static function () use ($pdo): array {
    return (array)$pdo->query('SELECT * FROM tasks WHERE taskID = 9')->fetch(\PDO::FETCH_ASSOC);
};
// The token of the reply is the one the task stores, for the named node.
$minted = static function (array $reply, string $field, string $column, string $address) use ($task): bool {
    $token = (string)($reply['fields'][$field . 'token'] ?? '');
    return 1 === preg_match('/\A[0-9a-f]{64}\z/', $token)
        && hash('sha256', $token) === $task()[$column]
        && "https://$address/fog/service/content.php" === ($reply['fields'][$field . 'url'] ?? '');
};
$node = static function () use ($task): int {
    return (int)$task()['taskNFSMemberID'];
};

// --- a group deploy ----------------------------------------------------------
$reset();
$reply = $hostinfo($winpe);
$t->check(
    'a group deploy takes the idle node, not the recorded master: ' . $reply['text'],
    '192.0.2.11:/images/' === ($reply['fields']['storage'] ?? '') && 2 === $node()
);
$t->check(
    'the content token is for that node',
    $minted($reply, 'fogcontent', 'taskReadTokenHash', '192.0.2.11')
);

// --- a target-disk task (#3575) ----------------------------------------------
foreach ([1 => '1', 2 => 'multi'] as $mode => $want) {
    $reset();
    $pdo->exec("UPDATE tasks SET taskDiskSelect = $mode");
    $reply = $hostinfo($winpe);
    $t->check(
        "a target-disk task (mode $mode) is admitted, and the script gets diskselect=$want: " . $reply['text'],
        $want === ($reply['fields']['diskselect'] ?? null)
        && $minted($reply, 'fogcontent', 'taskReadTokenHash', '192.0.2.11')
    );
}

// --- a plugin's node ---------------------------------------------------------
$reset();
$pdo->exec('DELETE FROM tasks WHERE taskID <> 9');
$reply = $hostinfo($winpe, 'node:2');
$t->check(
    'a node a plugin sets is saved and gets the token: ' . $reply['text'],
    2 === $node() && $minted($reply, 'fogcontent', 'taskReadTokenHash', '192.0.2.11')
);

// --- a storage pool that is off (#4172) ---------------------------------------
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled) VALUES (5, 1, '/secretpool', '/secretpool', 0), (6, 2, '/secretpool', '/secretpool', 0)");
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 1, 5), (1, 2, 6)');
foreach ([TaskType::DEPLOY, TaskType::CAPTURE] as $type) {
    $reset($type);
    $reply = $request($winpe + ['mac' => MAC, 'hosttoken' => HOSTTOKEN, 'content' => '1', 'contentup' => '1', 'report' => '1']);
    $t->check(
        "task type $type: the reply names no pool, and the log names it and the node: " . json_encode($reply),
        false !== strpos($reply['body'], 'The storage pool of the image is turned off.') && false === strpos($reply['body'], 'secretpool')
        && 1 === substr_count($reply['log'], '/secretpool') && 1 === preg_match('/A computer was refused\. Storage node node[12]: /', $reply['log'])
    );
}
$pdo->exec('DELETE FROM imageOnNode');
$pdo->exec('DELETE FROM storageNodePaths');

// --- a capture in a site scope -----------------------------------------------
$reset(TaskType::CAPTURE);
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsMasterNode = '1' WHERE ngmID = 2");
$pdo->exec(
    'INSERT INTO networkScopes (nsID, nsName, nsKind, nsNetwork, nsPrefix, nsRangeStart, nsRangeEnd) '
    . "VALUES (1, 'site', 'dhcp', '203.0.113.0', 24, '203.0.113.10', '203.0.113.20')"
);
$pdo->exec('INSERT INTO networkScopeNodes (nsnScopeID, nsnNodeID) VALUES (1, 2)');
$pdo->exec('UPDATE hosts SET hostSiteScopeID = 1');
$reply = $hostinfo($winpe);
$t->check(
    'a capture in a site scope saves the site master: ' . $reply['text'],
    2 === $node()
);
$t->check(
    'and gets the upload token for it',
    $minted($reply, 'fogcontentup', 'taskUploadTokenHash', '192.0.2.11')
);

// --- refusals: no token, and the task keeps its node --------------------------
$refused = static function (string $label, string $want, array $reply) use ($t, $task): void {
    $row = $task();
    $t->check(
        "$label: refused: " . $reply['text'],
        [] === $reply['fields'] && false !== strpos($reply['text'], $want)
    );
    $t->check(
        "$label: no token hash, and the task keeps its node",
        '' === $row['taskReadTokenHash'] . $row['taskUploadTokenHash'] . $row['taskReportTokenHash']
        && '1' === (string)$row['taskNFSMemberID'] && '1' === (string)$row['taskNFSGroupID']
    );
};
$reset();
$pdo->exec('UPDATE nfsGroupMembers SET ngmServeHttps = 0');
$refused('no HTTPS node', 'Serve images over HTTPS', $hostinfo($winpe));
$reset();
$refused('a disabled node', 'No eligible storage node', $hostinfo($winpe, 'node:3'));
$reset();
$refused('a group that does not match', 'No eligible storage node', $hostinfo($winpe, 'node:2:group:2'));
$reset();
$pdo->exec("UPDATE globalSettings SET settingValue = 'require' WHERE settingKey = 'IMAGEVERIFYDEPLOYPOLICY'");
$pdo->exec('DELETE FROM imageVerifications');
$refused('no verified copy under Require Verified', 'verified', $hostinfo($winpe));
$reset();
$refused('a hook that throws', 'the hook failed', $hostinfo($winpe, 'throw'));
$reset();
$pdo->exec(
    'CREATE TRIGGER refuseTaskWrites BEFORE UPDATE ON tasks FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
);
$reply = $hostinfo($winpe);
$pdo->exec('DROP TRIGGER refuseTaskWrites');
$refused('a save that fails', 'Could not bind the WinPE task', $reply);

// What the boot menu refuses before it chooses a node. The media was staged
// earlier, so each of these can have changed since. An ignored MAC that sends
// the request itself is refused before this; here it is the host's primary.
foreach ([
    'an image disabled since the staging' => [
        'Image is not enabled',
        ['UPDATE images SET imageEnabled = 0'],
        ['UPDATE images SET imageEnabled = 1']
    ],
    'a primary MAC that ignores imaging' => [
        'ignored for imaging',
        [
            'UPDATE hostMAC SET hmPrimary = 0',
            "INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmIgnoreImaging) VALUES (1, '02:46:00:00:33:99', 1, 1)"
        ],
        ['DELETE FROM hostMAC WHERE hmIgnoreImaging = 1', 'UPDATE hostMAC SET hmPrimary = 1']
    ],
    'a firmware-first task' => ['firmware-first', ["UPDATE tasks SET taskFirmwareFirst = '1'"], []],
    // Its image was changed to WIM after generation 0 was archived (#3332).
    'an archived task' => ['needs the native FOS deployment runner', ['UPDATE tasks SET taskArchiveGeneration = 0'], []],
] as $label => $case) {
    $reset();
    array_map([$pdo, 'exec'], $case[1]);
    $reply = $hostinfo($winpe);
    array_map([$pdo, 'exec'], $case[2]);
    $refused($label, $case[0], $reply);
}

// --- the other requests keep the recorded node --------------------------------
foreach ([
    'FOS with no taskinfo' => [2, []],
    'FOS with taskinfo=1' => [2, ['taskinfo' => '1']],
    'WinPE with taskinfo=1' => [1, $winpe + ['taskinfo' => '1']],
] as $label => [$image, $post]) {
    $reset(TaskType::DEPLOY, $image);
    $before = $task();
    $reply = $hostinfo($post);
    $after = $task();
    // The token hashes and the boot arm are what a reply writes.
    foreach (['taskReadTokenHash', 'taskUploadTokenHash', 'taskReportTokenHash', 'taskBootIP', 'taskBootTime'] as $key) {
        unset($before[$key], $after[$key]);
    }
    $t->check(
        "$label: the recorded node, the same task row, and its ID (#4443): " . $reply['text'],
        '192.0.2.10:/images/' === ($reply['fields']['storage'] ?? '') && $before === $after
        && '9' === ($reply['fields']['fogtaskid'] ?? '')
    );
}

// --- the boot menu chooses the same node --------------------------------------
foreach ([
    'a deploy' => [TaskType::DEPLOY, ''],
    'a capture' => [TaskType::CAPTURE, ''],
    'a plugin node' => [TaskType::DEPLOY, 'node:2'],
] as $label => [$type, $hook]) {
    $reset($type);
    $menu = $request(['mac' => MAC, 'arch' => 'x86_64', 'platform' => 'efi'], $hook, 'boot');
    $byMenu = $node();
    $reset($type);
    $reply = $hostinfo($winpe, $hook);
    $t->check(
        "parity, $label: getTasking() records node $byMenu, hostinfo.php node " . $node() . ', and names the task',
        false !== strpos($menu['body'], 'ipxe/wimboot') && $byMenu === $node() && [] !== $reply['fields']
        && '9' === ($reply['fields']['fogtaskid'] ?? '')
    );
}

// --- the editions of one WIM file (#3571) --------------------------------------
$pdo->exec("UPDATE images SET imageGeneration = 4, imageWimAppliedBytes = 1000, imageDesc = 'the owner' WHERE imageID = 1");
$pdo->exec('UPDATE imageManifestFiles SET imfGeneration = 4 WHERE imfImageID = 1');
$pdo->exec(
    'INSERT INTO images (imageID, imageName, imageDesc, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEngine, imageEnabled, '
    . 'imageGeneration, imageWimIndex, imageWimAppliedBytes, imageWimSourceID) VALUES '
    . "(3, 'Pro', 'the pro one', 'wim-edition-03', 1, 1, 9, 'wim', 1, 4, 3, 20000000000, 1),"
    . "(6, 'Edu', 'the edu one', 'wim-edition-06', 1, 1, 9, 'wim', 1, 4, 6, 30000000000, 1)"
);
$files = [];
foreach ([
    'the owner' => ['', ['1', '1000', 'wim', 'the owner']],
    'one edition' => ['taskWimIndex = 3, taskWimAppliedBytes = 20000000000, taskWimEditionID = 3', ['3', '20000000000', 'Pro', 'the pro one']],
    'another edition' => ['taskWimIndex = 6, taskWimAppliedBytes = 30000000000, taskWimEditionID = 6', ['6', '30000000000', 'Edu', 'the edu one']],
    'a deleted edition' => ['taskWimIndex = 6, taskWimAppliedBytes = 30000000000, taskWimEditionID = NULL', ['6', '30000000000', '', '']],
] as $label => [$set, $want]) {
    $reset();
    $pdo->exec('UPDATE hosts SET hostImage = ' . ['the owner' => 1, 'one edition' => 3, 'another edition' => 6, 'a deleted edition' => 6][$label]);
    if ('' !== $set) {
        $pdo->exec("UPDATE tasks SET $set, taskWimGeneration = 4 WHERE taskID = 9");
    }
    $menu = $request(['mac' => MAC, 'arch' => 'x86_64', 'platform' => 'efi'], '', 'boot');
    $reply = $hostinfo($winpe);
    $got = [];
    foreach (['wimindex', 'wimappliedbytes', 'imagename', 'imagedesc'] as $field) {
        $got[] = $reply['fields'][$field] ?? null;
    }
    $t->check("$label: its own index, size and name: " . json_encode($got) . $reply['text'], $want === $got);
    $t->check("$label: the boot menu starts WinPE", false !== strpos($menu['body'], 'ipxe/wimboot'));
    $t->check("$label: the content token", $minted($reply, 'fogcontent', 'taskReadTokenHash', '192.0.2.11'));
    $files[] = [$reply['fields']['img'] ?? null, $reply['fields']['imgid'] ?? null, $reply['fields']['imagepath'] ?? null, $reply['fields']['imageosid'] ?? null];
}
$t->check('the tasks read one file: ' . json_encode($files), ['wim', '1'] === array_slice($files[0], 0, 2) && [$files[0]] === array_values(array_unique($files, SORT_REGULAR)));
// The file changes after the task was made.
$changed = 'The WIM file changed after this task was created. Create the task again.';
$edit = static function () use ($pdo, $reset): void {
    $reset();
    $pdo->exec('UPDATE tasks SET taskWimIndex = 6, taskWimAppliedBytes = 30000000000, taskWimEditionID = 6, taskWimGeneration = 4 WHERE taskID = 9');
    $pdo->exec('UPDATE images SET imageGeneration = 5 WHERE imageID = 1');
};
$edit();
$refused('the file of an edition changed', $changed, $hostinfo($winpe));
// A boot menu chose the node of this one, before the change.
$edit();
$refused('the file changed after the boot menu', $changed, $hostinfo($winpe + ['taskinfo' => '1']));
$edit();
$menu = $request(['mac' => MAC, 'arch' => 'x86_64', 'platform' => 'efi'], '', 'boot');
$t->check('the boot menu refuses it too', false === strpos($menu['body'], 'ipxe/wimboot') && false !== strpos($menu['body'], $changed));
$pdo->exec('UPDATE tasks SET taskWimIndex = 0, taskWimAppliedBytes = 0, taskWimEditionID = NULL, taskWimGeneration = 0 WHERE taskID = 9');
$reply = $hostinfo($winpe);
$t->check('a task of the image itself takes the changed file: ' . $reply['text'], '1' === ($reply['fields']['wimindex'] ?? null));

// --- a database error in a FOS deploy with a firmware minimum (#3148) ----------
$pdo->exec("INSERT INTO hardwareModels (hwmID, hwmName) VALUES (5, 'model')");
$pdo->exec("INSERT INTO hardwareModelFirmwareMinimums VALUES (5, '12345678-1111-2222-aaaa-123456789abc', '1.2.3', 'triplet')");
$pdo->exec('UPDATE hosts SET hostImage = 2, hostHardwareModelID = 5');
foreach ([
    'the minimums' => [
        ['hardwareModelFirmwareMinimums', 'hfmGuid'],
        'The firmware minimums could not be read. Try again.'
    ],
    'the task' => [
        ['tasks', 'taskReportTokenHash'],
        'The server could not read its database. Try again.'
    ],
] as $label => [[$table, $column], $want]) {
    $reset(TaskType::DEPLOY, 2);
    $pdo->exec("ALTER TABLE `$table` RENAME COLUMN `$column` TO `away`");
    $body = $request(['mac' => MAC, 'hosttoken' => HOSTTOKEN, 'taskinfo' => '1', 'report' => '1'])['body'];
    $pdo->exec("ALTER TABLE `$table` RENAME COLUMN `away` TO `$column`");
    $t->check("$label cannot be read: a plain text, no database error: " . substr($body, 0, 300), $want === $body);
}

// --- a second deploy in one boot (#3148) ---------------------------------------
$reset(TaskType::DEPLOY, 2);
$report = ReportToken::forTask(new Task(9), true);
$content = static function (array $more = []) use ($pdo, $request, $report): array {
    // Each request uses up the host token.
    $pdo->prepare('UPDATE hosts SET hostInfoKey = ?, hostInfoLock = 1, hostInfoLockTime = ?')
        ->execute([hash('sha256', HOSTTOKEN), time()]);
    $reply = $request($more + ['mac' => MAC, 'hosttoken' => HOSTTOKEN, 'taskinfo' => '1', 'content' => '1',
        'firmwarecontent' => '1', 'fogreporttoken' => $report]);
    return [$reply['status'], 1 === preg_match("/export fogcontenttoken='[^']+'/", $reply['body'])];
};
$admit = static function () use ($pdo, $task): void {
    $stored = ['admitted' => true] + json_decode((string)$task()['taskFirmwareVerification'], true);
    $pdo->prepare('UPDATE tasks SET taskFirmwareVerification = ? WHERE taskID = 9')->execute([json_encode($stored)]);
};
FirmwareObservation::prepare(9, 1, $report);
$t->check('a prepared deploy gets no content', [409, false] === $content());
$admit();
$got = $content();
$t->check('an admitted deploy gets it ' . json_encode($got), [200, true] === $got);
FirmwareObservation::prepare(9, 1, $report);
$t->check('the next deploy in that boot gets none before its own admission', [409, false] === $content());
$admit();
$t->check('and gets it after that', [200, true] === $content());
// A second active deploy of the host sorts first (#4587).
$pdo->exec(
    'INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskTypeID, taskStateID, taskNFSGroupID, '
    . "taskNFSMemberID) VALUES (12, 'a', 1, 2, 1, $progress, 1, 1)"
);
$second = static function () use ($pdo): array {
    return (array)$pdo->query('SELECT * FROM tasks WHERE taskID = 12')->fetch(\PDO::FETCH_ASSOC);
};
$other = $second();
foreach (['no number' => [], 'its number' => ['taskid' => '9']] as $label => $more) {
    $got = $content($more);
    $t->check("two deploys, $label: the content of the task of the token " . json_encode($got), [200, true] === $got);
}
$before = $task();
$got = $content(['taskid' => '12']);
$t->check('the number of one task and the token of the other: 409 ' . json_encode($got), [409, false] === $got);
$t->check('no answer changes the second task, and the 409 changes none', $other === $second() && $before === $task());

$t->finish();
