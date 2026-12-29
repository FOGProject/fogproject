<?php
/**
 * The archive tier, request side (#2331, S3 slice A): list, delete, and
 * restore-request of the archived generations of an image.
 *
 * The REST routes run through the REAL router against a real scratch
 * database (tests/lib/api-write-safety-db.php), with real Bearer tokens that
 * carry one permission each. The page subs run the REAL ImageManagement
 * *Post() methods in a php-cgi child against the same database. It checks:
 *
 *  1. Each REST route needs exactly the permission of the table (list
 *     image.view, restore image.create, delete image.delete), and each page
 *     sub resolves to the same permission, on GET and POST.
 *  2. An image out of the caller's scope is refused on every route and sub,
 *     and nothing is written.
 *  3. The list body: generations (generation, state, bytes, size, created,
 *     checked) and restores (id, generation, imageID, state, checked,
 *     message, created); `checked` is manifest or ingest.
 *  4. Delete: 404 with no row, 409 while pending or while a restore is
 *     queued or running, 202 and `deleting` otherwise, 202 again for a
 *     generation that is `deleting` already, and one audit row.
 *  5. Restore request: 404 when the generation is not archived, 409 when the
 *     archive node is not the master of the primary group, 409 on a duplicate
 *     name or path; else a disabled image with the copied fields, the same
 *     groups and primary group, a `queued` row, and one audit row.
 * 6. S5 (#2331): the policy of a generation. PATCH
 *    /image/{id}/generations/{gen} needs image.edit, sets and clears
 *    `protected` and `label`, refuses with 400, 404 and 409, and is atomic on
 *    the state; DELETE on a protected generation is 409; the list shows
 *    `protected` and `label`; PATCH /image/{id} refuses an archiveKeep that is
 *    not NULL or a whole number 0 to 100.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it. The database is
 * fog_archive_restore_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/image-archive-restore.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The router child calls this before the request runs. IAR_DENY_IMAGE puts a
 * listener on the object scope that refuses one image to everybody, as a
 * plugin that scopes images does.
 *
 * @param object $db The fake database of the harness.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    iarDenyListener();
}

/**
 * Registers the scope listener named by IAR_DENY_IMAGE.
 *
 * @return void
 */
function iarDenyListener()
{
    if ('' === (string)getenv('IAR_DENY_IMAGE')) {
        return;
    }
    $denied = (int)getenv('IAR_DENY_IMAGE');
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        function ($arguments) use ($denied) {
            if ('image' === $arguments['node'] && $denied === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
}

// A child that runs one real ImageManagement *Post() method against the
// scratch database, as user 1 with the permissions in SNAP_PERMS, and prints
// the status and the JSON it answered with.
if ('1' === (string)getenv('PAGE_CHILD')) {
    FogTestHarness::boot('archive-restore-page');
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    require_once __DIR__ . '/lib/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
    FogTestHarness::setStatic('FOGBase', '_initialized', true);
    $perms = '' !== (string)getenv('SNAP_PERMS') ? explode(',', (string)getenv('SNAP_PERMS')) : ['*'];
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms, 2 => ['*']]);
    iarDenyListener();
    // The page, with its constructor skipped (it needs a request), its
    // answer captured instead of echoed and exited, and the posted fields
    // taken from the environment.
    eval(
        'namespace FOGTest;'
        . 'class Captured extends \Exception {}'
        . 'class Page extends \FOG\Pages\ImageManagement {'
        . '  public function __construct() {}'
        . '  protected static function jsonSend($code, $body) { throw new Captured($body, $code); }'
        . '  protected function _postedImageID() { return (int)getenv("IAR_IMAGE"); }'
        . '  protected function _postedGeneration() { return (int)getenv("IAR_GEN"); }'
        . '  protected function _postedGenerationUpdate() { return (array)json_decode((string)getenv("IAR_BODY"), true); }'
        . '}'
    );
    $method = (string)getenv('IAR_METHOD');
    $page = new \FOGTest\Page();
    try {
        $page->$method();
        echo json_encode(['code' => 0, 'body' => 'no answer']);
    } catch (\FOGTest\Captured $c) {
        echo json_encode(['code' => $c->getCode(), 'body' => $c->getMessage()]);
    }
    exit(0);
}
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image archive restore: FOG_TEST_DSN not set\n";
    exit(0);
}

// The scratch database. Its name carries the process id (#2532).
$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$server = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
$db = 'fog_archive_restore_' . getmypid();
$admin = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec('CREATE DATABASE IF NOT EXISTS `' . $db . '`');
$creator = getmypid();
register_shutdown_function(static function () use ($db, $creator, $server, $user, $pass) {
    if (getmypid() !== $creator) {
        return;
    }
    $drop = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $drop->exec('DROP DATABASE IF EXISTS `' . $db . '`');
});
$pdo = wsafePdo($db);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $table) {
    $pdo->exec(portableCreate($pdo, $table['create']));
}
// The manifest holds the tables, not the foreign keys. Section 7a needs the
// one that makes the request row refuse a source image that is gone.
$pdo->exec(
    'ALTER TABLE `imageRestore` ADD CONSTRAINT `fk_iar_source` FOREIGN KEY (`irSourceImageID`) '
    . 'REFERENCES `images` (`imageID`) ON DELETE CASCADE'
);
wsafeSeed($pdo);

$t = new FogChecks();

// Two groups. Group 1 is the primary group of the source images; node 5 is
// its master, node 6 is not. Group 2 has its own master, node 7.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'group1'), (2, 'group2'), (3, 'group3')");
$node = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, '
    . '`ngmRootPath`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmWebroot`) '
    . "VALUES (?, ?, ?, ?, '/images/', '/images/', '1', ?, 'u', 'p', 'fog')"
);
$node->execute([5, 'master-a', '1', 1, '192.0.2.50']);
$node->execute([6, 'second-a', '0', 1, '192.0.2.51']);
$node->execute([7, 'master-b', '1', 2, '192.0.2.52']);
// Group 3 is not one of image 1's groups (#2961): its master is refused.
$node->execute([8, 'master-c', '1', 3, '192.0.2.53']);
// A master of group 2 that is disabled: refused.
$node->execute([9, 'master-off', '1', 2, '192.0.2.54']);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = 0 WHERE `ngmID` = 9');

// Image 1 is in both groups, group 1 primary. Image 2 has a 40-character
// name. Image 3 is the one a scope listener refuses. Image 9 holds the path
// image 1's generation 8 would take, image 10 the name of generation 7.
$image = $pdo->prepare(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageDesc`, `imageOSID`, `imageTypeID`, '
    . '`imagePartitionTypeID`, `imageCompress`, `imageFormat`, `imageEnabled`) VALUES (?, ?, ?, ?, 1, 2, 3, 9, ?, 1)'
);
// The Image model checks that its type, partition type and OS rows exist.
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (2, 'Multiple Partition', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (3, 'Everything', 'all')");
$long = str_repeat('L', 40);
$image->execute([1, 'src', 'src', 'the source', '4']);
$image->execute([2, $long, 'long', 'long one', '1']);
$image->execute([3, 'scoped', 'scoped', 'denied', '1']);
$image->execute([9, 'path holder', 'src_gen8', '', '1']);
$image->execute([10, 'src (generation 7)', 'name_holder', '', '1']);
// Images for the races and the path edges: 20 is the source a rival deletes
// or archives away mid-request, 21 has a trailing slash on its path, 22 has a
// control character in its path, which Image::save() refuses with a 400.
$image->execute([20, 'race', 'race', '', '1']);
$image->execute([21, 'slash', 'slash/', '', '1']);
$image->execute([22, 'ctl', "ct\nl", '', '1']);
$image->execute([23, 'race2', 'race2', '', '1']);
// 24: a rival renames the archive table mid-request, so the second read of
// the generation throws after the new image and the request row exist.
$image->execute([24, 'race3', 'race3', '', '1']);
// 30: primary group 1 and group 2; its archives are on group 2's masters
// (#2961): an enabled one (restores, and flags group 2) and a disabled one.
$image->execute([30, 'twogroups', 'twogroups', '', '1']);
$assoc = $pdo->prepare('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (?, ?, ?)');
foreach ([[1, 1, 1], [1, 2, 0], [2, 1, 1], [3, 1, 1], [9, 1, 1], [10, 1, 1], [20, 1, 1], [21, 1, 1], [22, 1, 1], [23, 1, 1], [24, 1, 1], [30, 1, 1], [30, 2, 0]] as $a) {
    $assoc->execute($a);
}
$archive = $pdo->prepare(
    'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`, `iaCreated`) '
    . "VALUES (?, ?, ?, ?, ?, '2026-12-14 08:00:00')"
);
foreach (
    [
        [1, 1, 5, 'archived', 2048],
        [1, 2, 5, 'pending', 0],
        [1, 3, 5, 'deleting', 10],
        [1, 4, 6, 'archived', 10],
        [1, 5, 5, 'archived', 10],
        [1, 6, 5, 'broken', 10],
        [1, 7, 5, 'archived', 10],
        [1, 8, 5, 'archived', 10],
        [1, 10, 5, 'archived', 10],
        [1, 11, 5, 'archived', 10],
        [1, 12, 5, 'archived', 10],
        [1, 14, 8, 'archived', 10],
        [1, 15, 5, 'archived', 10],
        [2, 3, 5, 'archived', 10],
        [3, 1, 5, 'archived', 10],
        [3, 2, 5, 'archived', 10],
        [3, 3, 5, 'archived', 10],
        [3, 4, 5, 'archived', 10],
        [20, 1, 5, 'archived', 10],
        [23, 1, 5, 'archived', 10],
        [24, 1, 5, 'archived', 10],
        [21, 1, 5, 'archived', 10],
        [22, 1, 5, 'archived', 10],
        [30, 1, 7, 'archived', 10],
        [30, 2, 9, 'archived', 10],
    ] as $row
) {
    $archive->execute($row);
}
$pdo->exec(
    "INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`) "
    . "VALUES (1, 1, 'd1.img', 5, '" . str_repeat('a', 64) . "', '2026-12-14 08:00:00'), "
    // A 40 GiB file, so restoreSize takes the 5% margin, not the 1 GiB one (S6).
    . "(1, 1, 'd2.img', 42949672960, '" . str_repeat('b', 64) . "', '2026-12-14 08:00:00')"
);
// A restore of generation 5 is queued, of 11 running, of 12 failed.
$restore = $pdo->prepare(
    'INSERT INTO `imageRestore` (`irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`, `irChecked`, '
    . "`irMessage`, `irCreated`) VALUES (1, ?, ?, ?, ?, ?, '2026-12-14 09:00:00')"
);
$restore->execute([5, 9, 'queued', '', '']);
$restore->execute([11, 9, 'running', '', '']);
$restore->execute([12, 9, 'failed', 'manifest', 'a file is missing']);

// One token per permission, and one that holds none of the three.
$issue = $pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)'
);
foreach (
    [
        'view' => '["image.view"]',
        'create' => '["image.create"]',
        'delete' => '["image.delete"]',
        'edit' => '["image.edit"]',
    ] as $name => $scopes
) {
    $issue->execute([$name, hash('sha256', 'fog_iar_' . $name), $scopes]);
}

$as = static function ($token, $method, $uri, array $env = []) use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        $uri,
        '',
        ['HTTP_AUTHORIZATION' => 'Bearer fog_iar_' . $token] + $env,
        false
    );
};
$json = static function ($r) {
    $b = json_decode($r['body'], true);
    return is_array($b) ? $b : [];
};
$state = static function ($image, $gen) use ($pdo) {
    $q = $pdo->prepare('SELECT `iaState` FROM `imageArchive` WHERE `iaImageID` = ? AND `iaGeneration` = ?');
    $q->execute([$image, $gen]);
    return $q->fetchColumn();
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
};
$audit = static function ($type) use ($pdo) {
    $q = $pdo->prepare('SELECT * FROM `auditLog` WHERE `alType` = ? ORDER BY `alID`');
    $q->execute([$type]);
    return $q->fetchAll(\PDO::FETCH_ASSOC);
};
$base = '/fog/api/v1/image/';

// 1. Permissions, through the real router. Each route accepts its own
// permission and refuses the other two (and image.edit, which is not one).
$routes = [
    'list' => ['GET', $base . '1/generations', 'view'],
    'restore' => ['POST', $base . '3/generations/3/restore', 'create'],
    'delete' => ['DELETE', $base . '3/generations/4', 'delete'],
];
foreach ($routes as $name => list($method, $uri, $needs)) {
    foreach (['view', 'create', 'delete', 'edit'] as $have) {
        $r = $as($have, $method, $uri);
        if ($have === $needs) {
            $t->check(
                "REST $name with image.$have is allowed, got " . $r['status'] . ' ' . substr($r['body'], 0, 200)
                . ' log: ' . substr($r['log'], -500),
                $r['status'] >= 200 && $r['status'] < 300
            );
        } else {
            $t->check(
                "REST $name with image.$have is refused (403), got " . $r['status'],
                403 === $r['status']
            );
        }
    }
}
// The allowed calls did their work; the state shows the delete.
$t->check(
    'the allowed delete set the generation to deleting',
    'deleting' === $state(3, 4)
);
// The refused calls wrote nothing: only the allowed ones made a restore row
// and an image (image 3 generation 3 restore; the three rows seeded before).
$t->check(
    'the refused restores made no image or row (one restore made, 3 seeded)',
    4 === $count('imageRestore')
);

// 2. An image out of scope: every route is refused and writes nothing.
$before = [$count('imageRestore'), $count('images'), $state(3, 1), $state(3, 2)];
$deny = ['IAR_DENY_IMAGE' => '3'];
foreach (
    [
        ['GET', $base . '3/generations', 'view'],
        ['POST', $base . '3/generations/1/restore', 'create'],
        ['DELETE', $base . '3/generations/2', 'delete'],
    ] as list($method, $uri, $token)
) {
    $r = $as($token, $method, $uri, $deny);
    $t->check(
        "REST out of scope: $method $uri is refused, got " . $r['status'],
        in_array($r['status'], [403, 404], true)
    );
}
$t->check(
    'out of scope: nothing was written',
    $before === [$count('imageRestore'), $count('images'), $state(3, 1), $state(3, 2)]
);

// 3. The list body.
$auditRowsBefore = count($audit('image.generation.restore.requested')) + count($audit('image.generation.delete.requested'));
$r = $as('view', 'GET', $base . '1/generations');
$list = $json($r);
$t->check('list: 200, got ' . $r['status'], 200 === $r['status']);
$byGen = [];
foreach ((array)($list['generations'] ?? []) as $g) {
    $byGen[$g['generation']] = $g;
}
$t->check(
    'list: generation 1 has generation, state, bytes, size, created and checked',
    isset($byGen[1])
        && [] === array_diff(['generation', 'state', 'bytes', 'size', 'created', 'checked'], array_keys($byGen[1]))
        && 'archived' === $byGen[1]['state'] && 2048 === $byGen[1]['bytes']
        && '2.00 KiB' === $byGen[1]['size'] && '2026-12-14 08:00:00' === $byGen[1]['created']
);
$t->check(
    'list: checked is manifest with manifest rows, ingest without',
    'manifest' === ($byGen[1]['checked'] ?? '') && 'ingest' === ($byGen[4]['checked'] ?? '')
);
// S6: the manifest's 40 GiB + 5 bytes, plus 5% (2 GiB + 1), formatted; ''
// with no manifest. A 1 GiB margin would read 41.00 GiB.
$t->check(
    'list: restoreSize is the manifest size plus the margin, and empty with no manifest, got '
        . json_encode([$byGen[1]['restoreSize'] ?? null, $byGen[4]['restoreSize'] ?? null]),
    '42.00 GiB' === ($byGen[1]['restoreSize'] ?? null) && '' === ($byGen[4]['restoreSize'] ?? null)
);
$t->check(
    'list: the generations of this image only, oldest first',
    [1, 2, 3, 4, 5, 6, 7, 8, 10, 11, 12, 14, 15] === array_keys($byGen)
);
$restores = (array)($list['restores'] ?? []);
$failed = [];
foreach ($restores as $x) {
    if (12 === $x['generation']) {
        $failed = $x;
    }
}
$t->check(
    'list: a restore has id, generation, imageID, state, checked, message and created',
    3 === count($restores)
        && [] === array_diff(['id', 'generation', 'imageID', 'state', 'checked', 'message', 'created'], array_keys($failed))
        && 'failed' === $failed['state'] && 'manifest' === $failed['checked']
        && 'a file is missing' === $failed['message'] && 9 === $failed['imageID']
);
$r = $as('view', 'GET', $base . '99/generations');
$t->check('list: no such image is 404, got ' . $r['status'], 404 === $r['status']);
$t->check(
    'list wrote no audit row',
    $auditRowsBefore === count($audit('image.generation.restore.requested')) + count($audit('image.generation.delete.requested'))
);

// 4. Delete.
$del = static function ($image, $gen) use ($as) {
    return $as('delete', 'DELETE', '/fog/api/v1/image/' . $image . '/generations/' . $gen);
};
$r = $del(1, 99);
$t->check('delete: no row is 404, got ' . $r['status'], 404 === $r['status']);
$r = $del(99, 1);
$t->check('delete: no image is 404, got ' . $r['status'], 404 === $r['status']);
$r = $del(1, 2);
$t->check(
    'delete: a pending generation is 409 and stays pending, got ' . $r['status'],
    409 === $r['status'] && 'pending' === $state(1, 2)
);
$r = $del(1, 5);
$t->check(
    'delete: a queued restore is 409 and the generation stays archived, got ' . $r['status'],
    409 === $r['status'] && 'archived' === $state(1, 5)
);
$r = $del(1, 11);
$t->check(
    'delete: a running restore is 409, got ' . $r['status'],
    409 === $r['status'] && 'archived' === $state(1, 11)
);
$auditBefore = count($audit('image.generation.delete.requested'));
$r = $del(1, 10);
$body = $json($r);
$t->check(
    'delete: 202 with title and msg, and the state is deleting, got ' . $r['status'],
    202 === $r['status'] && isset($body['title'], $body['msg']) && 'deleting' === $state(1, 10)
);
$rows = $audit('image.generation.delete.requested');
$last = end($rows);
$t->check(
    'delete: one audit row for the image with image.delete and the generation',
    count($rows) === $auditBefore + 1 && 1 === (int)$last['alSubjectID'] && 'image' === $last['alSubjectType']
        && 'image.delete' === $last['alPermission'] && 'allowed' === $last['alOutcome']
        && false !== strpos((string)$last['alText'], '10') && 'src' === $last['alSubjectLabel']
);
$r = $del(1, 3);
$t->check(
    'delete: a generation that is deleting already answers 202 again, got ' . $r['status'],
    202 === $r['status'] && 'deleting' === $state(1, 3)
);
$r = $del(1, 12);
$t->check(
    'delete: a failed restore does not hold the generation (202), got ' . $r['status'],
    202 === $r['status'] && 'deleting' === $state(1, 12)
);
$r = $del(1, 6);
$t->check(
    'delete: a broken generation is deleted (202), got ' . $r['status'],
    202 === $r['status'] && 'deleting' === $state(1, 6)
);

// 5. Restore request.
$req = static function ($image, $gen) use ($as) {
    return $as('create', 'POST', '/fog/api/v1/image/' . $image . '/generations/' . $gen . '/restore');
};
$imagesBefore = $count('images');
$restoresBefore = $count('imageRestore');
$r = $req(1, 99);
$t->check('restore: no row is 404, got ' . $r['status'], 404 === $r['status']);
$r = $req(1, 2);
$t->check('restore: a pending generation is 404, got ' . $r['status'], 404 === $r['status']);
$r = $req(1, 3);
$t->check('restore: a deleting generation is 404, got ' . $r['status'], 404 === $r['status']);
$r = $req(1, 6);
$t->check('restore: a broken generation is 404, got ' . $r['status'], 404 === $r['status']);
$r = $req(99, 1);
$t->check('restore: no image is 404, got ' . $r['status'], 404 === $r['status']);
$r = $req(1, 4);
$t->check(
    'restore: an archive on a node that is not a master is 409 and names the node, got ' . $r['status'],
    409 === $r['status'] && false !== strpos($r['body'], 'second-a')
);
$r = $req(1, 14);
$t->check(
    'restore: an archive on the master of a group the image is not in is 409, got ' . $r['status'],
    409 === $r['status'] && false !== strpos($r['body'], 'master-c')
        && false !== strpos($r['body'], 'one of this image')
);
$r = $req(1, 7);
$t->check('restore: a duplicate name is 409, got ' . $r['status'], 409 === $r['status']);
$r = $req(1, 8);
$t->check('restore: a duplicate path is 409, got ' . $r['status'], 409 === $r['status']);
$t->check(
    'the refusals made no image and no row',
    $imagesBefore === $count('images') && $restoresBefore === $count('imageRestore')
);

$auditBefore = count($audit('image.generation.restore.requested'));
$r = $req(1, 1);
$body = $json($r);
$t->check(
    'restore: 202 with title, msg, restoreID and imageID, got ' . $r['status'] . ' ' . substr($r['log'], 0, 400),
    202 === $r['status'] && [] === array_diff(['title', 'msg', 'restoreID', 'imageID'], array_keys($body))
);
$new = $pdo->prepare('SELECT * FROM `images` WHERE `imageID` = ?');
$new->execute([(int)($body['imageID'] ?? 0)]);
$img = $new->fetch(\PDO::FETCH_ASSOC) ?: [];
$t->check(
    'restore: the new image is disabled, named and pathed for the generation',
    'src (generation 1)' === ($img['imageName'] ?? '') && 'src_gen1' === ($img['imagePath'] ?? '')
        && 0 === (int)($img['imageEnabled'] ?? 1)
);
$t->check(
    'restore: the new image copies os, type, partition type, compress, format and description',
    1 === (int)($img['imageOSID'] ?? 0) && 2 === (int)($img['imageTypeID'] ?? 0)
        && 3 === (int)($img['imagePartitionTypeID'] ?? 0) && 9 === (int)($img['imageCompress'] ?? 0)
        && '4' === (string)($img['imageFormat'] ?? '') && 'the source' === ($img['imageDesc'] ?? '')
);
$g = $pdo->prepare('SELECT `igaStorageGroupID`, `igaPrimary` FROM `imageGroupAssoc` WHERE `igaImageID` = ? ORDER BY 1');
$g->execute([(int)($body['imageID'] ?? 0)]);
$groups = $g->fetchAll(\PDO::FETCH_ASSOC);
$t->check(
    'restore: the new image has the same groups and the same primary group, got ' . json_encode($groups),
    [[1, 1], [2, 0]] === array_map(
        static function ($row) {
            return [(int)$row['igaStorageGroupID'], (int)$row['igaPrimary']];
        },
        $groups
    )
);
$q = $pdo->prepare('SELECT * FROM `imageRestore` WHERE `irID` = ?');
$q->execute([(int)($body['restoreID'] ?? 0)]);
$row = $q->fetch(\PDO::FETCH_ASSOC) ?: [];
$t->check(
    'restore: one queued row names the source, the generation and the new image',
    'queued' === ($row['irState'] ?? '') && 1 === (int)($row['irSourceImageID'] ?? 0)
        && 1 === (int)($row['irGeneration'] ?? 0) && (int)($body['imageID'] ?? -1) === (int)($row['irNewImageID'] ?? 0)
        && '' === ($row['irChecked'] ?? 'x') && '' === ($row['irMessage'] ?? 'x')
);
$t->check('restore: one image and one row were made', $imagesBefore + 1 === $count('images') && $restoresBefore + 1 === $count('imageRestore'));
$rows = $audit('image.generation.restore.requested');
$last = end($rows);
$t->check(
    'restore: one audit row for the source image with image.create',
    count($rows) === $auditBefore + 1 && 1 === (int)$last['alSubjectID'] && 'image.create' === $last['alPermission']
        && 'allowed' === $last['alOutcome']
);
// The same request again: the name and path exist now.
$r = $req(1, 1);
$t->check('restore: asking again is a 409 duplicate, got ' . $r['status'], 409 === $r['status']);

// The name is cut so the whole name fits the 40 characters of the column.
$r = $req(2, 3);
$body = $json($r);
$new->execute([(int)($body['imageID'] ?? 0)]);
$img = $new->fetch(\PDO::FETCH_ASSOC) ?: [];
$t->check(
    'restore: a 40-character name is cut to 40 with the suffix, got ' . $r['status'],
    202 === $r['status'] && str_repeat('L', 25) . ' (generation 3)' === ($img['imageName'] ?? '')
);

// 6. The page subs: the permission each resolves to, and the real handlers.
$page = static function ($method, $image, $gen, $perms = 'image.view,image.create,image.delete', $body = '') use ($db) {
    // GET: CSRF::requireForStateChanging() skips it by design, and the CSRF
    // check is not what is under test. The handlers are called directly.
    $r = apiRouteRun(
        __FILE__,
        'GET',
        '/fog/management/index.php',
        '',
        false,
        wsafeEnv(
            $db,
            [
                'PAGE_CHILD' => '1', 'IAR_METHOD' => $method, 'IAR_IMAGE' => (string)$image,
                // Not '*': an unrestricted user is in scope of every object
                // before the scope listener is asked.
                'IAR_GEN' => (string)$gen, 'SNAP_PERMS' => $perms, 'IAR_BODY' => $body,
                'IAR_DENY_IMAGE' => '3',
            ]
        )
    );
    $out = json_decode(strrchr("\n" . $r['body'], "\n") ?: '', true);
    return is_array($out) ? $out + ['log' => $r['log']] : ['code' => 0, 'body' => $r['raw'], 'log' => $r['log']];
};
$perm = static function ($sub, $post) {
    return \FOG\Auth\Authorization::resolvePagePermission('image', $sub, $post);
};
// The resolver runs in this process: it needs the harness.
FogTestHarness::boot('archive-restore-perms');
FogTestHarness::fakeDb();
foreach (
    [
        'generations' => 'image.view',
        'restoregeneration' => 'image.create',
        'deletegeneration' => 'image.delete',
    ] as $sub => $needs
) {
    $t->check(
        "the $sub sub needs $needs on POST and on GET",
        $needs === $perm($sub, true) && $needs === $perm($sub, false)
    );
}
$t->check(
    'the REST route names resolve to the same permissions',
    'image.view' === \FOG\Auth\Authorization::resolveApiPermission('imagegenerations')
        && 'image.create' === \FOG\Auth\Authorization::resolveApiPermission('imagerestore')
        && 'image.delete' === \FOG\Auth\Authorization::resolveApiPermission('imagegenerationdelete')
);

// The archive on a master of another of the image's groups (#2961): it
// restores, the new image keeps primary group 1, and group 2 holds the
// newest copy. A disabled master is refused and writes nothing.
$imagesBefore = $count('images');
$r = $req(30, 2);
$t->check(
    'restore: an archive on a disabled master is 409, got ' . $r['status'],
    409 === $r['status'] && false !== strpos($r['body'], 'master-off') && $imagesBefore === $count('images')
);
$r = $req(30, 1);
$body = $json($r);
$t->check(
    'restore: an archive on an enabled master of group 2, an image group that is not primary, is 202, got ' . $r['status'] . ' ' . substr($r['log'], 0, 300),
    202 === $r['status'] && isset($body['imageID'])
);
$g = $pdo->prepare('SELECT `igaStorageGroupID`, `igaPrimary`, `igaNewest` FROM `imageGroupAssoc` WHERE `igaImageID` = ? ORDER BY 1');
$g->execute([(int)($body['imageID'] ?? 0)]);
$rowsOf30 = array_map(
    static function ($row) {
        return array_map('intval', array_values($row));
    },
    $g->fetchAll(\PDO::FETCH_ASSOC)
);
$t->check(
    'restore: the new image keeps primary group 1 and group 2 holds the newest copy, got ' . json_encode($rowsOf30),
    [[1, 1, 0], [2, 0, 1]] === $rowsOf30
);
$t->check(
    'restore: the restore of image 1 from the primary master flagged nothing',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaNewest` = 1')->fetchColumn() - 1
);

$p = $page('generationsPost', 1, 0);
$pl =json_decode((string)($p['body'] ?? ''), true) ?: [];
$t->check(
    'page generations: 200 with generations and restores, got ' . ($p['code'] ?? '?') . ' ' . substr((string)($p['body'] ?? ''), 0, 600)
    . ' log: ' . substr((string)($p['log'] ?? ''), -600),
    200 === ($p['code'] ?? 0) && 13 === count($pl['generations'] ?? []) && 4 === count($pl['restores'] ?? [])
);
$zone = '/^(?!2026-12-14 08:00:00$).+ [A-Z+-][A-Z0-9:+-]*$/';
$times = array_merge(array_column($pl['generations'] ?? [], 'created'), array_column($pl['restores'] ?? [], 'created'));
$t->check(
    'page generations: each time is in the time zone and format of the viewer, got ' . json_encode($times),
    17 === count($times) && [] === preg_grep($zone, $times, PREG_GREP_INVERT)
);
$stored = array_merge(array_column($pl['generations'] ?? [], 'createdSort'), array_column($pl['restores'] ?? [], 'createdSort'));
$t->check(
    'page generations: each row has the stored time to sort by, got ' . json_encode($stored),
    17 === count($stored) && [] === preg_grep('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $stored, PREG_GREP_INVERT)
        && in_array('2026-12-14 08:00:00', $stored, true)
);
$t->check(
    'the REST list has no createdSort',
    [] !== $byGen && [] === array_column($byGen, 'createdSort')
        && [] === array_column((array)($list['restores'] ?? []), 'createdSort')
);
$p = $page('generationsPost', 3, 0);
$t->check('page generations: an image out of scope is 404, got ' . ($p['code'] ?? '?'), 404 === ($p['code'] ?? 0));
$p = $page('generationsPost', 99, 0);
$t->check('page generations: no such image is 404', 404 === ($p['code'] ?? 0));

$imagesBefore = $count('images');
$rowsBefore = $count('imageRestore');
$p = $page('restoregenerationPost', 3, 1);
$t->check('page restore: an image out of scope is 404, got ' . ($p['code'] ?? '?'), 404 === ($p['code'] ?? 0));
$p = $page('restoregenerationPost', 1, 4);
$t->check('page restore: a node that is not the master is 409, got ' . ($p['code'] ?? '?'), 409 === ($p['code'] ?? 0));
$p = $page('restoregenerationPost', 1, 2);
$t->check('page restore: a pending generation is 404', 404 === ($p['code'] ?? 0));
$t->check('page restore: the refusals wrote nothing', $imagesBefore === $count('images') && $rowsBefore === $count('imageRestore'));
$auditBefore = count($audit('image.generation.restore.requested'));
$p = $page('restoregenerationPost', 1, 15);
$pb = json_decode((string)($p['body'] ?? ''), true) ?: [];
$t->check(
    'page restore: 202 with restoreID and imageID, got ' . ($p['code'] ?? '?') . ' ' . substr((string)($p['log'] ?? ''), 0, 300),
    202 === ($p['code'] ?? 0) && isset($pb['restoreID'], $pb['imageID'])
);
$t->check(
    'page restore: one audit row',
    count($audit('image.generation.restore.requested')) === $auditBefore + 1
);

$p = $page('deletegenerationPost', 3, 1);
$t->check('page delete: an image out of scope is 404, got ' . ($p['code'] ?? '?'), 404 === ($p['code'] ?? 0));
$p = $page('deletegenerationPost', 1, 99);
$t->check('page delete: no row is 404', 404 === ($p['code'] ?? 0));
$p = $page('deletegenerationPost', 1, 2);
$t->check('page delete: a pending generation is 409', 409 === ($p['code'] ?? 0));
$t->check('page delete: the out-of-scope image kept its generation 1', 'archived' === $state(3, 1));
$auditBefore = count($audit('image.generation.delete.requested'));
$p = $page('deletegenerationPost', 1, 8);
$t->check(
    'page delete: 202 and deleting, got ' . ($p['code'] ?? '?') . ' ' . substr((string)($p['log'] ?? ''), 0, 300),
    202 === ($p['code'] ?? 0) && 'deleting' === $state(1, 8)
);
$t->check(
    'page delete: one audit row',
    count($audit('image.generation.delete.requested')) === $auditBefore + 1
);
foreach (['generations', 'restoregeneration', 'deletegeneration'] as $sub) {
    $p = $page($sub, 1, 1);
    $t->check("page $sub by GET answers 405 and writes nothing", 405 === ($p['code'] ?? 0));
}

// 7. Races and edges of the restore request.
$findImage = $pdo->prepare('SELECT COUNT(*) FROM `images` WHERE `imageName` = ?');
// Image 20's own group row stays when section 7a deletes the image (the
// scratch table has no key), so it is not an orphan of the code under test.
$noOrphanGroups = static function () use ($pdo) {
    return 0 === (int)$pdo->query(
        'SELECT COUNT(*) FROM `imageGroupAssoc` WHERE `igaImageID` <> 20 '
        . 'AND `igaImageID` NOT IN (SELECT `imageID` FROM `images`)'
    )->fetchColumn();
};
$insertRestore = '/INSERT INTO `?imageRestore`?/i';

// 7a. The source image is deleted after the validity check and before the
// request row is inserted. The row insert throws (the foreign key). The new
// image is destroyed and the answer is a 409, not a 500 with an orphan.
$imagesBefore = $count('images');
$rowsBefore = $count('imageRestore');
$r = $as(
    'create',
    'POST',
    $base . '20/generations/1/restore',
    ['SNAP_RACE_MATCH' => $insertRestore, 'SNAP_RACE_SQL' => 'DELETE FROM `images` WHERE `imageID` = 20']
);
$findImage->execute(['race (generation 1)']);
$t->check(
    'race: the source image deleted mid-request answers 409, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
    409 === $r['status']
);
$t->check(
    'race: no new image is left (only the source went), no orphan group row, no restore row',
    0 === (int)$findImage->fetchColumn() && $imagesBefore - 1 === $count('images')
        && $rowsBefore === $count('imageRestore') && $noOrphanGroups()
);

// 7b. The generation is marked deleting after the archived check and before
// the request row is inserted. The row is deleted, the new image destroyed.
$imagesBefore = $count('images');
$rowsBefore = $count('imageRestore');
$auditBefore = count($audit('image.generation.restore.requested'));
$r = $as(
    'create',
    'POST',
    $base . '23/generations/1/restore',
    ['SNAP_RACE_MATCH' => $insertRestore, 'SNAP_RACE_SQL' => "UPDATE `imageArchive` SET `iaState` = 'deleting' WHERE `iaImageID` = 23 AND `iaGeneration` = 1"]
);
$t->check(
    'race: a generation marked deleting mid-request answers 409, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
    409 === $r['status']
);
$t->check(
    'race: the request row and the new image are removed, and nothing is audited',
    $imagesBefore === $count('images') && $rowsBefore === $count('imageRestore')
        && $noOrphanGroups() && $auditBefore === count($audit('image.generation.restore.requested'))
);

// 7b2. The second read of the generation throws after the new image and
// the request row are written. Fail just that statement so the compensating
// image delete can still read the archive and check its deployment holds.
$imagesBefore = $count('images');
$rowsBefore = $count('imageRestore');
$r = $as(
    'create',
    'POST',
    $base . '24/generations/1/restore',
    [
        'SNAP_RACE_MATCH' => '/SELECT `iaID`, `iaGeneration`, `iaNodeID`.*FROM `imageArchive`/i',
        'SNAP_RACE_SKIP' => '1',
        'SNAP_RACE_SQL' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced archive read failure'",
    ]
);
$t->check(
    'race: a throw after the image and the request row exist answers 500, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
    500 === $r['status']
);
$t->check(
    'race: after that throw, the request row and the new image are removed',
    $imagesBefore === $count('images') && $rowsBefore === $count('imageRestore') && $noOrphanGroups()
);

// 7c. A trailing slash on the source path: `slash/` gives `slash_gen1`.
$r = $as('create', 'POST', $base . '21/generations/1/restore');
$body = $json($r);
$new->execute([(int)($body['imageID'] ?? 0)]);
$img = $new->fetch(\PDO::FETCH_ASSOC) ?: [];
$t->check(
    'path: a source path with a trailing slash gets a sibling path, got ' . $r['status'] . ' ' . ($img['imagePath'] ?? ''),
    202 === $r['status'] && 'slash_gen1' === ($img['imagePath'] ?? '')
);

// 7d. A derived path that Image::save() refuses is a 400 on REST and on the
// page sub, and leaves nothing behind.
$imagesBefore = $count('images');
$rowsBefore = $count('imageRestore');
$r = $as('create', 'POST', $base . '22/generations/1/restore');
$t->check('REST: a path Image::save() refuses is 400, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), 400 === $r['status']);
$p = $page('restoregenerationPost', 22, 1);
$t->check('page: a path Image::save() refuses is 400, got ' . ($p['code'] ?? '?'), 400 === ($p['code'] ?? 0));
$t->check('400: nothing was written', $imagesBefore === $count('images') && $rowsBefore === $count('imageRestore') && $noOrphanGroups());

// 8. S5 (#2331): protect and label a generation, and the keep number.
// Images 130 (policy), 131 (a pending row) and 132 (the keep number).
foreach ([[130, 'pol', 'pol'], [131, 'pend', 'pend'], [132, 'keep', 'keep']] as $im) {
    $image->execute([$im[0], $im[1], $im[2], '', '1']);
    $assoc->execute([$im[0], 1, 1]);
}
foreach ([[130, 1, 5, 'archived', 10], [130, 2, 5, 'archived', 10], [130, 3, 5, 'archived', 10], [130, 4, 5, 'broken', 10],
    [130, 5, 5, 'archived', 10], [130, 6, 5, 'archived', 10], [131, 1, 5, 'pending', 0]] as $row) {
    $archive->execute($row);
}
$patch = static function ($image, $gen, $body, $token = 'edit', array $env = []) use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        'PATCH',
        '/fog/api/v1/image/' . $image . '/generations/' . $gen,
        is_string($body) ? $body : json_encode($body),
        ['HTTP_AUTHORIZATION' => 'Bearer fog_iar_' . $token, 'CONTENT_TYPE' => 'application/json'] + $env,
        false
    );
};
$flags = static function ($image, $gen) use ($pdo) {
    $q = $pdo->prepare('SELECT `iaProtected`, `iaLabel` FROM `imageArchive` WHERE `iaImageID` = ? AND `iaGeneration` = ?');
    $q->execute([$image, $gen]);
    $row = $q->fetch(\PDO::FETCH_NUM);
    return [(int)$row[0], (string)$row[1]];
};

// Permissions: only image.edit is allowed.
foreach (['view', 'create', 'delete', 'edit'] as $have) {
    $r = $patch(130, 6, ['label' => 'perm ' . $have], $have);
    if ('edit' === $have) {
        $t->check('PATCH with image.edit is allowed, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), 200 === $r['status']);
    } else {
        $t->check("PATCH with image.$have is refused (403), got " . $r['status'], 403 === $r['status']);
    }
}
$t->check('the refused PATCH wrote nothing, the allowed one did', [0, 'perm edit'] === $flags(130, 6));

// Scope: an image the listener refuses is 404 or 403 and nothing is written.
$r = $patch(3, 1, ['protected' => true], 'edit', ['IAR_DENY_IMAGE' => '3']);
$t->check(
    'PATCH out of scope is refused, got ' . $r['status'],
    in_array($r['status'], [403, 404], true) && [0, ''] === $flags(3, 1)
);

// Set, read back, clear.
$auditBefore = count($audit('image.generation.update.requested'));
$r = $patch(130, 1, ['protected' => true, 'label' => "  before the upgrade  "]);
$body = $json($r);
$t->check(
    'PATCH sets protected and a trimmed label: 200 with the row, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
    200 === $r['status'] && true === ($body['protected'] ?? null) && 'before the upgrade' === ($body['label'] ?? null)
        && 1 === ($body['generation'] ?? 0) && 'archived' === ($body['state'] ?? '')
        && [1, 'before the upgrade'] === $flags(130, 1)
);
$rows = $audit('image.generation.update.requested');
$last = end($rows);
$t->check(
    'PATCH writes one audit row with image.edit',
    count($rows) === $auditBefore + 1 && 130 === (int)$last['alSubjectID'] && 'image.edit' === $last['alPermission']
        && 'allowed' === $last['alOutcome'] && false !== strpos((string)$last['alText'], '1')
);
$list = $json($as('view', 'GET', $base . '130/generations'));
$g1 = [];
foreach ((array)($list['generations'] ?? []) as $g) {
    if (1 === $g['generation']) {
        $g1 = $g;
    }
}
$t->check(
    'the list shows protected (bool) and label (string)',
    true === ($g1['protected'] ?? null) && 'before the upgrade' === ($g1['label'] ?? null)
);
$r = $patch(130, 1, ['protected' => false]);
$t->check(
    'PATCH clears protected and keeps the label, got ' . $r['status'],
    200 === $r['status'] && [0, 'before the upgrade'] === $flags(130, 1)
);
$r = $patch(130, 1, ['label' => '']);
$t->check('PATCH clears the label, got ' . $r['status'], 200 === $r['status'] && [0, ''] === $flags(130, 1));

// Refusals.
$r = $patch(130, 1, []);
$t->check('PATCH with no key is 400, got ' . $r['status'], 400 === $r['status']);
$r = $patch(130, 1, 'not json');
$t->check('PATCH with no JSON object is 400, got ' . $r['status'], 400 === $r['status']);
$r = $patch(130, 1, ['label' => "tab\there"]);
$t->check('PATCH with a control character in the label is 400, got ' . $r['status'], 400 === $r['status'] && [0, ''] === $flags(130, 1));
$r = $patch(130, 1, ['label' => str_repeat('x', 256)]);
$t->check('PATCH with a 256-character label is 400, got ' . $r['status'], 400 === $r['status'] && [0, ''] === $flags(130, 1));
$r = $patch(130, 1, ['protected' => 'maybe']);
$t->check('PATCH with protected "maybe" is 400, got ' . $r['status'], 400 === $r['status']);
// A null or "" is refused, not read as false: it would silently unprotect.
$patch(130, 1, ['protected' => true]);
$r = $patch(130, 1, ['protected' => null]);
$t->check('PATCH with protected null is 400 and the row stays protected, got ' . $r['status'], 400 === $r['status'] && [1, ''] === $flags(130, 1));
$r = $patch(130, 1, ['protected' => '']);
$t->check('PATCH with protected "" is 400 and the row stays protected, got ' . $r['status'], 400 === $r['status'] && [1, ''] === $flags(130, 1));
$patch(130, 1, ['protected' => false]);
$r = $patch(130, 99, ['protected' => true]);
$t->check('PATCH on a generation with no row is 404, got ' . $r['status'], 404 === $r['status']);
$r = $patch(99, 1, ['protected' => true]);
$t->check('PATCH on no image is 404, got ' . $r['status'], 404 === $r['status']);
$r = $patch(131, 1, ['protected' => true]);
$t->check(
    'PATCH on a pending generation is 409 and changes nothing, got ' . $r['status'],
    409 === $r['status'] && [0, ''] === $flags(131, 1)
);
$r = $patch(130, 4, ['protected' => true]);
$t->check('PATCH on a broken generation is allowed, got ' . $r['status'], 200 === $r['status'] && [1, ''] === $flags(130, 4));

// DELETE on a protected generation: 409, nothing changes, no audit row.
$r = $patch(130, 2, ['protected' => true]);
$auditBefore = count($audit('image.generation.delete.requested'));
$r = $del(130, 2);
$t->check(
    'DELETE on a protected generation is 409 "Protected: remove the protection first" and changes nothing, got '
    . $r['status'] . ' ' . substr($r['body'], 0, 200),
    409 === $r['status'] && false !== strpos($r['body'], 'Protected: remove the protection first')
        && 'archived' === $state(130, 2) && $auditBefore === count($audit('image.generation.delete.requested'))
);
$patch(130, 2, ['protected' => false]);
$r = $del(130, 2);
$t->check('after the protection is removed the DELETE is 202, got ' . $r['status'], 202 === $r['status'] && 'deleting' === $state(130, 2));

// Atomic on the state: a trim marks the row deleting between the PATCH's
// reads and its UPDATE. The PATCH answers 409 and protects nothing.
$r = $patch(
    130,
    3,
    ['protected' => true],
    'edit',
    ['SNAP_RACE_MATCH' => '/UPDATE `?imageArchive`? SET `iaProtected`/i',
     'SNAP_RACE_SQL' => "UPDATE `imageArchive` SET `iaState` = 'deleting' WHERE `iaImageID` = 130 AND `iaGeneration` = 3"]
);
$t->check(
    'a trim that marks the row deleting first makes the PATCH answer 409 and protects nothing, got '
    . $r['status'] . ' ' . substr($r['body'], 0, 200),
    409 === $r['status'] && 'deleting' === $state(130, 3) && [0, ''] === $flags(130, 3)
);

// The keep number, through the generic PATCH /image/{id} and PUT.
$keepOf = static function ($image) use ($pdo) {
    $q = $pdo->prepare('SELECT `imageArchiveKeep` FROM `images` WHERE `imageID` = ?');
    $q->execute([$image]);
    $v = $q->fetchColumn();
    return null === $v ? null : (int)$v;
};
$setKeep = static function ($value, $method = 'PATCH') use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/api/v1/image/132',
        json_encode(['archiveKeep' => $value]),
        ['HTTP_AUTHORIZATION' => 'Bearer fog_iar_edit', 'CONTENT_TYPE' => 'application/json'],
        false
    );
};
foreach ([500, -1, 101] as $bad) {
    $r = $setKeep($bad);
    $t->check(
        'REST PATCH /image/132 with archiveKeep ' . json_encode($bad) . ' is 400 and saves nothing, got '
        . $r['status'] . ' ' . substr($r['body'], 0, 160),
        400 === $r['status'] && null === $keepOf(132)
    );
}
// Text and a fraction do not pass the router's own integer check (422), and
// reach Image::save() only from the page, which the next block runs.
foreach (['abc', 2.5] as $bad) {
    $r = $setKeep($bad);
    $t->check(
        'REST PATCH /image/132 with archiveKeep ' . json_encode($bad) . ' is refused (4xx) and saves nothing, got '
        . $r['status'],
        $r['status'] >= 400 && $r['status'] < 500 && null === $keepOf(132)
    );
}
// The edit page sets the posted text and saves through Image::save(): every
// value that is not empty or a whole number 0 to 100 throws a 400 there.
foreach (['abc', '2.5', '101', '-1', '1e2', ' 5x'] as $bad) {
    $code = 0;
    try {
        (new \FOG\Items\Image())->set('name', 'x')->set('path', 'x')->set('archiveKeep', $bad)->save();
    } catch (\InvalidArgumentException $e) {
        $code = $e->getCode();
    }
    $t->check('Image::save() refuses archiveKeep ' . json_encode($bad) . ' with 400, got ' . $code, 400 === $code);
}
$r = $setKeep(500, 'PUT');
$t->check('REST PUT /image/132 with archiveKeep 500 is 400 too, got ' . $r['status'], 400 === $r['status'] && null === $keepOf(132));
foreach ([[5, 5], [0, 0], [100, 100], ['7', 7]] as list($in, $want)) {
    $r = $setKeep($in);
    $t->check(
        'REST PATCH /image/132 with archiveKeep ' . json_encode($in) . ' saves ' . $want . ', got ' . $r['status'] . ' ' . substr($r['body'], 0, 160),
        200 === $r['status'] && $want === $keepOf(132)
    );
}
$r = $setKeep('');
$t->check('REST PATCH /image/132 with an empty archiveKeep saves NULL, got ' . $r['status'], 200 === $r['status'] && null === $keepOf(132));
$r = $setKeep(null);
$t->check('REST PATCH /image/132 with a null archiveKeep keeps NULL, got ' . $r['status'], 200 === $r['status'] && null === $keepOf(132));

// The page sub: permission, the real handler, GET.
$t->check(
    'the updategeneration sub needs image.edit on POST and on GET',
    'image.edit' === $perm('updategeneration', true) && 'image.edit' === $perm('updategeneration', false)
        && 'image.edit' === \FOG\Auth\Authorization::resolveApiPermission('imagegenerationupdate')
);
$p = $page('updategenerationPost', 130, 5, 'image.view,image.edit', json_encode(['protected' => '1', 'label' => 'page label']));
$t->check(
    'page update: 200, protected and labeled, got ' . ($p['code'] ?? '?') . ' ' . substr((string)($p['body'] ?? ''), 0, 200)
    . ' ' . substr((string)($p['log'] ?? ''), -300),
    200 === ($p['code'] ?? 0) && [1, 'page label'] === $flags(130, 5)
);
// $.notifyFromAPI reads title and msg: a bare row shows a red "Bad Response".
$pb = json_decode((string)($p['body'] ?? ''), true);
$t->check(
    'page update: the answer carries a title and a msg, and keeps the row',
    is_array($pb) && '' !== trim((string)($pb['title'] ?? '')) && '' !== trim((string)($pb['msg'] ?? ''))
        && 5 === ($pb['generation'] ?? 0) && 'page label' === ($pb['label'] ?? '')
);
$auditBefore = count($audit('image.generation.update.requested'));
$p = $page('updategenerationPost', 130, 5, 'image.view,image.edit', json_encode(['label' => 'second']));
$t->check(
    'page update: one audit row, the label changes and protected stays',
    200 === ($p['code'] ?? 0) && [1, 'second'] === $flags(130, 5)
        && count($audit('image.generation.update.requested')) === $auditBefore + 1
);
$p = $page('updategenerationPost', 3, 1, 'image.view,image.edit', json_encode(['protected' => '1']));
$t->check('page update: an image out of scope is 404, got ' . ($p['code'] ?? '?'), 404 === ($p['code'] ?? 0));
$p = $page('updategenerationPost', 131, 1, 'image.view,image.edit', json_encode(['protected' => '1']));
$t->check('page update: a pending generation is 409, got ' . ($p['code'] ?? '?'), 409 === ($p['code'] ?? 0));
$p = $page('updategenerationPost', 130, 5, 'image.view,image.edit', json_encode([]));
$t->check('page update: no key is 400, got ' . ($p['code'] ?? '?'), 400 === ($p['code'] ?? 0));
$p = $page('updategeneration', 130, 5);
$t->check('page update by GET answers 405', 405 === ($p['code'] ?? 0));

$t->finish();
