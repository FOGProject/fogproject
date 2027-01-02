<?php
/**
 * The WinPE media of the agent's task block (#3388), on a real server.
 *
 * THE RISK. The agent stages these files on the local disk and boots them
 * without PXE, and it trusts the hashes of the poll reply. A stale hash,
 * a media in the middle of a swap, a task the boot menu would refuse, or a
 * Linux seat must get no block. A failure in the block must never fail a
 * poll.
 *
 * WHAT THIS DRIVES. The real State::desired() against real tables:
 *   - a WIM deploy and a WIM capture on a Windows seat carry the stored
 *     hashes and sizes, the hashes of the script and winpeshl.ini on disk,
 *     and the fog.ini values; so does a deploy with a target-disk menu;
 *   - a script file changed on disk is seen by the next call; a missing or
 *     empty one, a web address with no https and a missing pin leave no key;
 *   - the fog.ini values name this host and its task (#4563), by the MAC that
 *     the boot menu uses, and never by one of another host. A host with no
 *     such MAC gets no key;
 *   - a task in progress leaves no key, and one that only checked in keeps it;
 *   - the key stays while one node of the image's groups (a master, for a
 *     capture) passes the transport check, and goes when none does; a node
 *     hook and a changed load change nothing;
 *   - a Partclone task, a Linux seat, a multicast task, a WIM task the
 *     creation rule refuses, a disabled image, no flagged media and a media
 *     in mid-swap carry no winpe key, and keep the rest of the block;
 *   - a re-upload (writeFiles()) is seen by the next call in the same
 *     process, and the revision moves;
 *   - an archived task of an image that is WIM now carries no winpe key;
 *   - a throw in the media read is logged and leaves no key.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/agent-task-winpe-media-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent task WinPE media: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
require __DIR__ . '/lib/portable-create.php';

FogTestHarness::boot('agent-task-winpe-media-db');
$pdo = namedDbOpen();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

use FOG\Agent\Seat;
use FOG\Agent\State;
use FOG\Items\Host;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Items\WinpeMedia;
use FOG\Util\ImagingEngine;

$t = new FogChecks();

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table => $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}

// The seed rows name only the columns the test reads, so the NOT NULL columns
// with no default are left to the server.
$pdo->exec("SET SESSION sql_mode = ''");

// Only the taskreboot capability is on, for this host.
foreach ([
    'AUTOLOGOFF', 'HOSTNAMECHANGER', 'HOSTREGISTER', 'POWERMANAGEMENT',
    'PRINTERMANAGER', 'SNAPIN', 'SOFTWARE', 'TASKREBOOT', 'USERTRACKER', 'CERTIFICATES'
] as $name) {
    $pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_CLIENT_{$name}_ENABLED', '1')");
}
$pdo->exec("INSERT INTO modules (id, name, short_name) VALUES (1, 'Task Reboot', 'taskreboot')");
// Host 2 owns the shared adapter that the seat can use.
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'seat'), (2, 'owner')");
$macs = static function (string $rows) use ($pdo): void {
    $pdo->exec('DELETE FROM hostMAC');
    $pdo->exec(
        'INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending, hmIgnoreImaging) '
        . "VALUES (2, '02:46:00:00:33:01', 1, 0, 0)" . ('' === $rows ? '' : ", $rows")
    );
};
$primary = "(1, '02:46:00:00:33:88', 1, 0, 0)";
$macs($primary);
$pdo->exec('INSERT INTO moduleStatusByHost (msHostID, msModuleID, msState) VALUES (1, 1, 1)');
$types = [
    'deploy' => TaskType::DEPLOY,
    'capture' => TaskType::CAPTURE,
    'multicast' => TaskType::MULTICAST
];
foreach ($types as $name => $id) {
    $pdo->prepare('INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (?, ?, ?)')->execute([$id, $name, 'download']);
}
$queued = (int)TaskState::getQueuedState();
$pdo->prepare('INSERT INTO taskStates (tsID, tsName) VALUES (?, ?)')->execute([$queued, 'Queued']);
// The image reads its type and OS through joins, so those rows exist too.
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName) VALUES (1, 'whole disk')");
$pdo->exec("INSERT INTO os (osID, osName) VALUES (9, 'Windows 11')");
foreach ([1 => ImagingEngine::WIM, 2 => ImagingEngine::PARTCLONE] as $id => $engine) {
    $pdo->prepare(
        'INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imageOSID, imageEngine, imageEnabled) '
        . 'VALUES (?, ?, ?, 1, 9, ?, 1)'
    )->execute([$id, $engine, $engine, $engine]);
}

// The stored values of the media: a different hash and size per file.
$stored = [
    'wim' => [str_repeat('1', 64), 300],
    'sdi' => [str_repeat('2', 64), 200],
    'bcd' => [str_repeat('3', 64), 100]
];
$pdo->prepare(
    'INSERT INTO winpeMedia (wpmID, wpmName, wpmBcdSHA256, wpmBcdSize, wpmSdiSHA256, wpmSdiSize, '
    . 'wpmWimSHA256, wpmWimSize, wpmWimImaging) VALUES (4, ?, ?, ?, ?, ?, ?, ?, 1)'
)->execute(array_merge(['pe'], $stored['bcd'], $stored['sdi'], $stored['wim']));

// fog.ini: the web host is another machine (TEST-NET) that is a storage node
// with a stored pin, so no TLS connection is made.
$pin = str_repeat('A', 43) . '=';
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_WEB_HOST', '192.0.2.10')");
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_WEB_ROOT', '/fog/')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
// Node 1 is the web host, the master and the node of the task: it serves
// images over HTTPS and holds a verified copy, so wimTransportRefusal() admits
// it. Node 2 does the same, on another address, and is no master.
foreach ([1 => '192.0.2.10', 2 => '192.0.2.11'] as $id => $address) {
    $pdo->prepare(
        'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsEnabled, ngmIsMasterNode, '
        . 'ngmHostname, ngmTlsPin, ngmServeHttps, ngmAcceptUpload, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, '
        . "ngmMaxClients) VALUES (?, ?, 1, '1', ?, ?, ?, 1, 1, '/images', '/images', 'fog', 'fog', 10)"
    )->execute([$id, "node$id", 1 === $id ? '1' : '0', $address, $pin]);
}
$verify = static function (int $node) use ($pdo): void {
    $pdo->exec(
        'INSERT INTO imageVerifications (ivImageID, ivNodeID, ivGeneration, ivState) '
        . "SELECT imageID, $node, imageGeneration, 'verified' FROM images WHERE imageID = 1"
    );
};
$verify(1);
FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');

$task = static function (int $type, int $image, array $extra = []) use ($pdo, $queued): void {
    $pdo->exec('DELETE FROM tasks');
    $row = array_merge(
        [
            'taskID' => 9,
            'taskName' => 't',
            'taskHostID' => 1,
            'taskImageID' => $image,
            'taskTypeID' => $type,
            'taskStateID' => $queued,
            'taskNFSGroupID' => 1,
            'taskNFSMemberID' => 1
        ],
        $extra
    );
    $q = $pdo->prepare(
        'INSERT INTO tasks (' . implode(', ', array_keys($row)) . ') VALUES ('
        . implode(', ', array_fill(0, count($row), '?')) . ')'
    );
    $q->execute(array_values($row));
};
$desired = static function (string $os = 'windows'): array {
    Seat::$current = ['hostID' => 1, 'os' => $os, 'fingerprint' => 'f'];
    $state = State::desired(new Host(1));
    Seat::$current = null;
    return $state;
};
$web = dirname(__DIR__) . '/packages/web/';
$config = [
    'web' => 'https://192.0.2.10/fog/',
    'pin' => $pin,
    'protocol' => '1',
    'fogmac' => '02:46:00:00:33:88',
    'fogtaskid' => '9'
];
$block = static function (array $files) use ($web, $config): array {
    $out = [];
    foreach (['bcd' => 'bcd', 'sdi' => 'boot.sdi', 'wim' => 'boot.wim'] as $key => $name) {
        $out[$key] = [
            'path' => 'service/ipxe/winpe/4/' . $name,
            'sha256' => $files[$key][0],
            'size' => $files[$key][1]
        ];
    }
    foreach (['script' => 'fogwinpe.ps1', 'shell' => 'winpeshl.ini'] as $key => $name) {
        $out[$key] = [
            'path' => 'service/winpe/' . $name,
            'sha256' => hash('sha256', (string)file_get_contents($web . 'service/winpe/' . $name)),
            'size' => strlen((string)file_get_contents($web . 'service/winpe/' . $name))
        ];
    }
    return ['id' => 4, 'files' => $out, 'config' => $config];
};
// The task block is present and has no winpe key.
$bare = static function (array $state): bool {
    return 9 === ($state['task']['id'] ?? null)
        && ['id', 'type', 'force'] === array_keys($state['task']);
};

// --- a WIM deploy and a WIM capture ---------------------------------------------
$task(TaskType::DEPLOY, 1);
$first = $desired();
$t->check('a WIM deploy carries the stored media', $block($stored) === ($first['task']['winpe'] ?? null));
$task(TaskType::CAPTURE, 1);
$t->check('a WIM capture carries the stored media', $block($stored) === ($desired()['task']['winpe'] ?? null));
// The WinPE script asks for the target disk itself (#3575).
$task(TaskType::DEPLOY, 1, ['taskDiskSelect' => 1]);
$t->check('a WIM deploy with a target-disk menu carries the stored media', $block($stored) === ($desired()['task']['winpe'] ?? null));

// --- no key ----------------------------------------------------------------------
$task(TaskType::DEPLOY, 2);
$t->check('a Partclone task has no winpe key', $bare($desired()));
$task(TaskType::DEPLOY, 1);
$t->check('a Linux seat has no winpe key', $bare($desired('linux')));
$task(TaskType::MULTICAST, 1);
$t->check('a multicast WIM task has no winpe key', $bare($desired()));
foreach ([
    'a firmware-first step' => ['taskFirmwareFirst' => 1],
    'a boot PIN task' => ['taskTokenHash' => str_repeat('a', 64)]
] as $label => $extra) {
    $task(TaskType::DEPLOY, 1, $extra);
    $t->check("a WIM task with $label has no winpe key", $bare($desired()));
}
// The image was changed to WIM after its generation 0 was archived. Zero is a
// generation, and an archive runs only in FOS (#3332).
foreach ([0, 3] as $generation) {
    $task(TaskType::DEPLOY, 1, ['taskArchiveGeneration' => $generation]);
    $t->check("an archived task (generation $generation) has no winpe key", $bare($desired()));
}
$task(TaskType::DEPLOY, 1);
$pdo->exec('UPDATE images SET imageEnabled = 0 WHERE imageID = 1');
$t->check('a disabled image has no winpe key', $bare($desired()));
$pdo->exec('UPDATE images SET imageEnabled = 1 WHERE imageID = 1');

$pdo->exec('UPDATE winpeMedia SET wpmWimImaging = 0');
$t->check('no flagged media: no winpe key, the task block stays', $bare($desired()));
$pdo->exec('UPDATE winpeMedia SET wpmWimImaging = 1');

// --- a task in progress ----------------------------------------------------------
$task(TaskType::DEPLOY, 1, ['taskStateID' => TaskState::getProgressState()]);
$t->check('a task in progress: no winpe key, the task block stays', $bare($desired()));
$task(TaskType::DEPLOY, 1, ['taskStateID' => TaskState::getCheckedInState()]);
$t->check('a task that waits for a slot: the winpe key', $block($stored) === ($desired()['task']['winpe'] ?? null));
$task(TaskType::DEPLOY, 1);
$t->check('the same task queued: the winpe key', $block($stored) === ($desired()['task']['winpe'] ?? null));

// --- no node the transport check admits ------------------------------------------
// Each case changes every node, or every copy, and puts it back.
$refused = static function (string $label, int $type, string $change, string $restore) use (
    $t,
    $pdo,
    $task,
    $desired,
    $block,
    $bare,
    $stored
): void {
    $task($type, 1);
    $t->check("premise: $label, before the change", $block($stored) === ($desired()['task']['winpe'] ?? null));
    $pdo->exec($change);
    $t->check("$label: no winpe key, the task block stays", $bare($desired()));
    $pdo->exec($restore);
};
$nodes = static function (string $set, string $where = '1 = 1'): string {
    return "UPDATE nfsGroupMembers SET $set WHERE $where";
};
$verify(2);
$refused('HTTPS serving off', TaskType::DEPLOY, $nodes('ngmServeHttps = 0'), $nodes('ngmServeHttps = 1'));
$refused(
    'uploads off on the master, for a capture',
    TaskType::CAPTURE,
    $nodes('ngmAcceptUpload = 0', 'ngmID = 1'),
    $nodes('ngmAcceptUpload = 1')
);
$refused(
    'a capture whose FTP path is not the image path',
    TaskType::CAPTURE,
    $nodes("ngmFTPPath = '/elsewhere'"),
    $nodes("ngmFTPPath = '/images'")
);
$refused(
    'no verified copy',
    TaskType::DEPLOY,
    "UPDATE imageVerifications SET ivState = 'notverified'",
    "UPDATE imageVerifications SET ivState = 'verified'"
);
$refused(
    'the only node that could serve it is disabled',
    TaskType::DEPLOY,
    $nodes("ngmServeHttps = IF(ngmID = 1, 0, 1), ngmIsEnabled = IF(ngmID = 2, '0', '1')"),
    $nodes("ngmServeHttps = 1, ngmIsEnabled = '1'")
);
$task(TaskType::DEPLOY, 1);
$pdo->exec($nodes('ngmServeHttps = 0', 'ngmID = 1'));
$t->check('one admitted node of several is enough', $block($stored) === ($desired()['task']['winpe'] ?? null));
$pdo->exec($nodes('ngmServeHttps = 1'));
$task(TaskType::DEPLOY, 1, ['taskNFSMemberID' => 0]);
$t->check('no node recorded on the task: the key stays', $block($stored) === ($desired()['task']['winpe'] ?? null));
$t->check(
    'the poll records no node on the task',
    0 === (int)$pdo->query('SELECT taskNFSMemberID FROM tasks WHERE taskID = 9')->fetchColumn()
);
// The image is in group 2, which holds node 2 only, so the web host keeps its
// pin and address while node 2 changes.
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (2, 'other')");
$task(TaskType::DEPLOY, 1);
$pdo->exec($nodes('ngmGroupID = 2', 'ngmID = 2'));
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 2, 1)');
foreach (['no pin on the node' => "ngmTlsPin = ''", 'no IP on the node' => "ngmHostname = ''"] as $label => $set) {
    $t->check("premise: $label, before the change", $block($stored) === ($desired()['task']['winpe'] ?? null));
    $pdo->exec($nodes($set, 'ngmID = 2'));
    $t->check("$label: no winpe key, the task block stays", $bare($desired()));
    $pdo->prepare("UPDATE nfsGroupMembers SET ngmTlsPin = ?, ngmHostname = '192.0.2.11' WHERE ngmID = 2")
        ->execute([$pin]);
}
// Node 1 would pass, and is not in the image's groups.
$pdo->exec($nodes('ngmServeHttps = 0', 'ngmID = 2'));
$t->check('a node outside the image groups does not count', $bare($desired()));
$pdo->exec($nodes('ngmServeHttps = 1, ngmGroupID = 1'));
$pdo->exec('DELETE FROM imageGroupAssoc');
$pdo->exec('DELETE FROM nfsGroups WHERE ngID = 2');

// --- a re-upload, in the same process --------------------------------------------
$before = $desired();
$t->check('premise: the key is back', $block($stored) === ($before['task']['winpe'] ?? null));
// The swap empties the hashes first, the way the upload does.
(new WinpeMedia(4))->clearFiles()->writeFiles();
$t->check('a media in mid-swap: no winpe key, the task block stays', $bare($desired()));
$new = [
    'wim' => [str_repeat('4', 64), 301],
    'sdi' => [str_repeat('5', 64), 201],
    'bcd' => [str_repeat('6', 64), 101]
];
(new WinpeMedia(4))->recordFiles($new)->writeFiles();
$after = $desired();
$t->check('a re-upload: the next call returns the new values', $block($new) === ($after['task']['winpe'] ?? null));
$t->check('a re-upload moves the state revision', $before['revision'] !== $after['revision']);

// --- the injected files, on a copy of the web root -------------------------------
$copy = sys_get_temp_dir() . '/winpe-root-' . getmypid() . '/';
mkdir($copy . 'service/winpe', 0700, true);
$scripts = ['service/winpe/fogwinpe.ps1', 'service/winpe/winpeshl.ini'];
register_shutdown_function(static function () use ($copy, $scripts) {
    foreach ($scripts as $path) {
        @unlink($copy . $path);
    }
    @rmdir($copy . 'service/winpe');
    @rmdir($copy . 'service');
    @rmdir($copy);
});
foreach ($scripts as $path) {
    copy($web . $path, $copy . $path);
}
State::useWinpeRoot($copy);
$before = $desired();
$t->check('premise: the copy gives the same block', $block($new) === ($before['task']['winpe'] ?? null));
file_put_contents($copy . $scripts[0], 'changed');
$after = $desired();
$t->check(
    'a changed script: the next call returns the new hash and size',
    hash('sha256', 'changed') === ($after['task']['winpe']['files']['script']['sha256'] ?? null)
    && 7 === ($after['task']['winpe']['files']['script']['size'] ?? null)
);
$t->check('a changed script moves the state revision', $before['revision'] !== $after['revision']);
foreach ($scripts as $path) {
    file_put_contents($copy . $path, '');
    $t->check("an empty $path: no winpe key", $bare($desired()));
    unlink($copy . $path);
    $t->check("a missing $path: no winpe key", $bare($desired()));
    copy($web . $path, $copy . $path);
}
State::useWinpeRoot(null);

// --- the fog.ini values ----------------------------------------------------------
$pdo->exec("UPDATE nfsGroupMembers SET ngmTlsPin = ''");
$t->check('an unpinned web address: no winpe key', $bare($desired()));
FogTestHarness::setStatic('FOGBase', 'httpproto', 'http');
$t->check('a plain http web address with no pin: no winpe key', $bare($desired()));
$pdo->prepare('UPDATE nfsGroupMembers SET ngmTlsPin = ?')->execute([$pin]);
$t->check('http to a pinned node: the https form', $block($new) === ($desired()['task']['winpe'] ?? null));
FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');

// --- the host and the task that WinPE asks for (#4563) ----------------------------
$named = static function () use ($desired): array {
    $config = $desired()['task']['winpe']['config'] ?? [];
    return [$config['fogmac'] ?? null, $config['fogtaskid'] ?? null];
};
$t->check('the primary MAC names the host: ' . json_encode($named()), ['02:46:00:00:33:88', '9'] === $named());
$before = $desired()['revision'];
$macs("(1, '02:46:00:00:33:AB', 1, 0, 0)");
$t->check('the MAC is in lowercase: ' . json_encode($named()), ['02:46:00:00:33:ab', '9'] === $named());
$t->check('another MAC moves the state revision', $before !== $desired()['revision']);
$more = "(1, '02:46:00:00:33:99', 0, 0, 0)";
foreach ([
    'no primary MAC' => $more,
    'a primary MAC that waits for approval' => "(1, '02:46:00:00:33:88', 1, 1, 0), $more"
] as $label => $rows) {
    $macs($rows);
    $t->check("$label: the additional one names the host: " . json_encode($named()), ['02:46:00:00:33:99', '9'] === $named());
}
foreach ([
    'no MAC' => '',
    'only a MAC that waits for approval' => "(1, '02:46:00:00:33:88', 1, 1, 0)",
    'only an additional MAC that is ignored for imaging' => "(1, '02:46:00:00:33:99', 0, 0, 1)",
    // The boot menu refuses each WIM task for this one.
    'a primary MAC that is ignored for imaging' => "(1, '02:46:00:00:33:88', 1, 0, 1), $more"
] as $label => $rows) {
    $macs($rows);
    $t->check("$label: no winpe key, the task block stays", $bare($desired()));
}
$macs($primary);
$t->check('premise: the key is back with the MAC', $block($new) === ($desired()['task']['winpe'] ?? null));

// --- a plugin that chooses the node, and a load that changes ----------------------
// hostinfo.php runs the hook and weighs the load when the script asks. The
// poll does neither, so a Location host gets the media and no revision flaps.
$hooks = (new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager'));
if (PHP_VERSION_ID < 80100) {
    $hooks->setAccessible(true);
}
$manager = $hooks->getValue();
$calls = 0;
$manager->register('BOOT_TASK_NEW_SETTINGS', static function ($args) use (&$calls) {
    $args['StorageNode'] = new \FOG\Items\StorageNode(1 + ($calls++ % 2));
});
$one = $desired();
$t->check('a listener that sets a node keeps the key', $block($new) === ($one['task']['winpe'] ?? null));
$pdo->exec(
    'INSERT INTO tasks (taskID, taskName, taskHostID, taskImageID, taskTypeID, taskStateID, taskNFSGroupID, '
    . "taskNFSMemberID) VALUES (10, 't', 2, 1, 1, 3, 1, 1), (11, 't', 3, 1, 1, 3, 1, 1)"
);
$two = $desired();
$t->check('two polls with a different load give the same revision', $one['revision'] === $two['revision']);
$t->check('the poll fires no node hook', 0 === $calls);
$manager->data['BOOT_TASK_NEW_SETTINGS'] = [];
$pdo->exec('DELETE FROM tasks WHERE taskID <> 9');

// --- a throw in the media read ---------------------------------------------------
$log = tempnam(sys_get_temp_dir(), 'winpelog');
$was = ini_set('error_log', $log);
$pdo->exec('RENAME TABLE winpeMedia TO winpeMediaAway');
$thrown = null;
$state = [];
try {
    $state = $desired();
} catch (\Throwable $e) {
    $thrown = $e->getMessage();
}
$pdo->exec('RENAME TABLE winpeMediaAway TO winpeMedia');
ini_set('error_log', (string)$was);
$t->check('a throw in the media read does not escape: ' . (string)$thrown, null === $thrown);
$t->check('a throw in the media read leaves no winpe key, the task block stays', $bare($state));
$t->check(
    'a throw in the media read is logged',
    false !== strpos((string)file_get_contents($log), 'FOG agent WinPE media: ')
);
unlink($log);

$t->finish();
