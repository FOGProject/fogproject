<?php
/**
 * A WIM image is deployed to a computer with no host record: the boot menu,
 * WinPE and the end of the task, on a real database (#3576).
 *
 * THE RISK. A computer that no person approved gets a task that erases its
 * disk. So a login or a boot PIN must be behind each task, the token must open
 * only that task, and only until the check-in.
 *
 * Each request runs the real file of packages/web/service/ under php-cgi, and
 * passes on only what the one before it answered:
 *
 *   ipxe/boot.php -> the token in its `param` line -> winpe/config.php ->
 *   fog.ini -> winpe/taskinfo.php -> Pre_Stage1.php -> progress.php ->
 *   Post_Stage3.php
 *
 *  1. The chain, for a WIM image and for an edition of its file (#3571), after
 *     a login and with a boot PIN.
 *  2. Who asks: no login, a site, a PIN whose maker lost the right, a pending
 *     host, a registered host.
 *  3. Refusals before the task is made, and a task that cannot be saved.
 *  4. A cancel, two starts, an engine change, an edit of the stored task.
 *
 * Needs a MariaDB or MySQL server and php-cgi. It creates and drops its own
 * database.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/hostless-wim-deploy-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM deploy with no host: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
require __DIR__ . '/lib/portable-create.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// The computer has two cards. It booted from the second one, and the first
// one has no cable: iPXE posts both, WinPE posts only the second one.
const CARD_ONE = '02:46:00:00:35:71';
const CARD_TWO = '02:46:00:00:35:72';
const REGISTERED = '02:46:00:00:35:01';
const PENDING = '02:46:00:00:35:02';
const WEB = '192.0.2.10';
const PASSWORD = 'a+b c';

FogTestHarness::boot('hostless-wim-deploy-db');

use FOG\Items\BootPin;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\User;
use FOG\Managers\TaskManager;

/** Every storage node answers the online probe. */
class HwdOnline extends \FOG\Net\FOGURLRequests
{
    public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
    {
        return [true];
    }
}

/**
 * Hides images from every account, as a site does.
 *
 * @param array $ids the images, by reference
 *
 * @return void
 */
function hwdHide(array &$ids)
{
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) use (&$ids) {
            if ('image' === $arguments['node'] && in_array((int)$arguments['id'], $ids, true)) {
                $arguments['allowed'] = false;
            }
        }
    );
}

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    $name = (string)getenv('HWD_DB');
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
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HwdOnline());
    FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', $_SERVER['REMOTE_ADDR']);
    $hidden = array_map('intval', array_filter(explode(',', (string)getenv('HWD_HIDE'))));
    hwdHide($hidden);
    FogTestHarness::markVerdict();
    error_reporting(E_ERROR | E_PARSE);
    $file = (string)getenv('HWD_FILE');
    $files = [
        'ipxe/boot.php', 'winpe/config.php', 'winpe/taskinfo.php', 'Pre_Stage1.php', 'progress.php', 'Post_Stage3.php'
    ];
    if (!in_array($file, $files, true)) {
        exit('no such file');
    }
    // An entry point requires commons/base.inc.php relative to the current
    // directory. The harness has booted already, so that file is empty here.
    $root = (string)tempnam(sys_get_temp_dir(), 'fog-hostless-wim-');
    unlink($root);
    mkdir("$root/service/sub", 0700, true);
    mkdir("$root/commons", 0700, true);
    file_put_contents("$root/commons/base.inc.php", "<?php\n");
    chdir(false === strpos($file, '/') ? "$root/service" : "$root/service/sub");
    register_shutdown_function(static function () use ($root) {
        unlink("$root/commons/base.inc.php");
        chdir(sys_get_temp_dir());
        rmdir("$root/service/sub");
        rmdir("$root/service");
        rmdir("$root/commons");
        rmdir($root);
    });
    ob_start();
    require dirname(__DIR__) . "/packages/web/service/$file";
    exit;
}

// ----------------------------------------------------------------------- test

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the WIM deploy with no host was not run');
    echo "SKIP: no php-cgi binary, so the WIM deploy with no host was not run\n";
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
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new HwdOnline());
$hiddenHere = [];
hwdHide($hiddenHere);

$sha = str_repeat('b', 64);
$pin = str_repeat('A', 43) . '=';
foreach ([
    "INSERT INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3),"
        . " (4, 'Complete', 4), (5, 'Canceled', 5), (6, 'Failed', 6), (7, 'No Report', 7)",
    "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttKernelArgs`) VALUES"
        . " (1, 'Deploy', 'd', 'fog', 'both', 'type=down'), (2, 'Capture', 'c', 'fog', 'host', 'type=up'),"
        . " (8, 'Multi-Cast', 'm', 'fog', 'group', 'type=down mc=yes')",
    "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')",
    "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all')",
    "INSERT INTO `os` (`osID`, `osName`) VALUES (9, 'Windows 11')",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')",
    'INSERT INTO `winpeMedia` (`wpmID`, `wpmName`, `wpmWimImaging`, `wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, `wpmSdiSize`, `wpmWimSHA256`, `wpmWimSize`)'
        . " VALUES (5, 'pe', 1, '$sha', 1, '$sha', 1, '$sha', 1)",
    // Each item is shown to a computer with no host record.
    "INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeKeySequence`) VALUES"
        . " (1, 'fog.deployimage', 'Deploy Image', 2, ''), (2, 'fog.deployimagepin', 'Deploy Image by PIN', 2, '')",
    // Not '*': no site limits that account. Role 2 may start no deploy.
    "INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'deploys'), (2, 'reads')",
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, 'task.task'), (1, 'tasktype.1'), (1, 'image.view'), (2, 'image.view')",
] as $sql) {
    $pdo->exec($sql);
}
$hash = password_hash(PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);

/**
 * The rows one case starts from. Image 1 is a WIM image with an imported file,
 * image 3 is one edition of that file, image 6 is a Partclone image.
 */
$reset = static function () use ($pdo, $pin, $sha, $hash): void {
    $pdo->exec('DROP TRIGGER IF EXISTS `refuseTasks`');
    foreach ([
        'nfsGroupMembers', 'tasks', 'taskLog', 'imageVerifications', 'images', 'imageGroupAssoc', 'imageManifestFiles',
        'globalSettings', 'storageNodePaths', 'imageOnNode', 'hosts', 'hostMAC', 'bootPins', 'bootPinFailures', 'users',
        'roleUserAssoc', 'auditLog'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([
        'FOG_WEB_HOST' => WEB,
        'FOG_WEB_ROOT' => '/fog/',
        'FOG_USED_TASKS' => '1,15,17',
        'IMAGEVERIFYDEPLOYPOLICY' => 'required',
        'FOG_NONREG_DEVICE' => '',
        'FOG_DISKSELECT_CONSOLE' => '1',
        'FOG_HOSTKEY_ALLOWED_SOURCES' => '',
        'FOG_BOOT_PIN_LENGTH' => '6',
        'FOG_BOOT_PIN_MINUTES' => '60',
    ] as $key => $value) {
        $pdo->prepare('INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)')->execute([$key, $value]);
    }
    \FOG\Base\FOGBase::clearSettingsCache();
    $pdo->exec('UPDATE `winpeMedia` SET `wpmWimImaging` = 1');
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageEngine`, '
        . '`imageEnabled`, `imageGeneration`, `imageWimIndex`, `imageWimAppliedBytes`, `imageWimSourceID`) VALUES '
        . "(1, 'Home', 'win', 1, 1, 9, 'wim', 1, 4, 1, 1000, NULL), (3, 'Pro', 'win-3', 1, 1, 9, 'wim', 1, 4, 3, 20000000000, 1), "
        . "(6, 'Linux', 'linux', 1, 1, 9, 'partclone', 1, 2, 0, 0, NULL)"
    );
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (6, 1, 1)');
    $pdo->exec("INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSHA256`) VALUES (1, 4, 'image.wim', 10, '$sha')");
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsEnabled`, `ngmIsMasterNode`, `ngmHostname`, '
        . '`ngmTlsPin`, `ngmServeHttps`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmInterface`) '
        . "VALUES (1, 'node1', 1, '1', '1', ?, ?, 1, '/images', '/images', 'fog', 'fog', 10, 'lo')"
    )->execute([WEB, $pin]);
    $pdo->exec(
        'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivLastSuccessGeneration`) '
        . "VALUES (1, 1, 4, 'verified', 4), (6, 1, 2, 'verified', 2)"
    );
    $pdo->exec(
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostPending`) VALUES (1, 'registered', 6, '0'), (2, 'waits', 6, '1')"
    );
    $pdo->exec(
        "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '" . REGISTERED . "', '1'), (2, '" . PENDING . "', '1')"
    );
    $pdo->prepare("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'technician', ?), (2, 'maker', ?)")->execute([$hash, $hash]);
    $pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1), (1, 2)');
};

// The child does not inherit the environment.
$environment = ['HWD_DB' => $name];
foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $key) {
    if (false !== getenv($key)) {
        $environment[$key] = getenv($key);
    }
}
// One posted request to one file of packages/web/service/.
$send = static function (string $file, array $post, array $env = []) use ($environment): array {
    return problemCgi(__FILE__, 'run', $env + $environment + [
        'HWD_FILE' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_HOST' => WEB,
        'SERVER_ADDR' => WEB,
        'REMOTE_ADDR' => '198.51.100.40',
    ], http_build_query($post, '', '&', PHP_QUERY_RFC3986));
};
$machine = ['arch' => 'x86_64', 'platform' => 'efi', 'mac0' => CARD_ONE, 'macboot' => CARD_TWO];
// One request of the boot menu, with the token that it printed.
$menu = static function (array $post, array $env = []) use ($send, $machine): array {
    $reply = $send('ipxe/boot.php', $post + $machine, $env);
    $reply['token'] = 1 === preg_match_all('/^param fogtoken ([0-9a-f]{64}) \|\| goto winpetaskfailed$/m', $reply['body'], $m)
        ? $m[1][0] : '';
    return $reply;
};
$login = static function (int $imageID): array {
    return ['username' => 'technician', 'password' => PASSWORD, 'qihost' => '1', 'imageID' => (string)$imageID];
};
// A PIN of user 2 for an image, or 'refused: ' and why there is none.
$issue = static function (int $imageID, bool $unattended = false): string {
    $maker = new User(2);
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $maker);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', []);
    try {
        return BootPin::issueForImage($imageID, 2, 60, $unattended)['pin'];
    } catch (\Exception $e) {
        return 'refused: ' . $e->getCode() . ' ' . $e->getMessage();
    }
};
$rowsOf = static function (string $table) use ($pdo): array {
    return $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
};
// What a failed check shows of a reply: what it says, its end and the log.
$end = static function (array $reply): string {
    preg_match_all('/^echo (?!Booting).*$/m', $reply['body'], $m);
    return ' [' . $reply['status'] . ' ' . implode(' | ', array_slice($m[0], 0, 4)) . ' ... ' . substr($reply['body'], -400) . '] '
        . substr($reply['log'], -500);
};
// Does this reply boot neither WinPE nor a deploy, and hold no token?
$bootsNothing = static function (array $reply): bool {
    foreach (['/ipxe/wimboot', 'fogtoken', 'winpetaskfailed', 'type=down', 'img='] as $text) {
        if (false !== strpos($reply['body'], $text)) {
            return false;
        }
    }
    return 0 === strpos($reply['body'], '#!ipxe');
};
$denied = 'The server refused the task token of this computer. Start the deploy again from the boot menu.';

// --------------------------------------------------------------- 1. the chain

/**
 * The deploy, from the menu to the end.
 *
 * @param string   $label the case
 * @param callable $start boots the menu, and gives its last reply
 * @param array    $want  what the task and WinPE must have
 */
$chain = static function (string $label, callable $start, array $want) use ($t, $pdo, $reset, $send, $rowsOf, $end, $denied): void {
    $reset();
    $reply = $start();
    $token = $reply['token'];
    if (!$t->check("$label: the menu prints one token" . $end($reply), '' !== $token)) {
        return;
    }
    $service = 'https://' . WEB . '/fog/service';
    $fail = ' || goto winpetaskfailed';
    $t->check(
        "$label: WinPE gets the token in the request of fog.ini alone" . $end($reply),
        false !== strpos(
            $reply['body'],
            "params$fail\nparam fogtoken $token$fail\ninitrd -n fog.ini $service/winpe/config.php##params fog.ini$fail\nboot$fail\n"
        )
        && 1 === substr_count($reply['body'], $token)
        && false !== strpos($reply['body'], "kernel $service/ipxe/wimboot$fail\ninitrd $service/ipxe/winpe/5/bcd BCD$fail\n")
    );
    $rows = $rowsOf('tasks');
    $row = $rows[0] ?? [];
    $expect = $want['task'] + [
        'taskHostID' => null, 'taskMAC' => CARD_TWO, 'taskTokenHash' => hash('sha256', $token), 'taskStateID' => 1, 'taskTypeID' => 1,
        'taskImageID' => 1, 'taskNFSGroupID' => 1, 'taskNFSMemberID' => 1, 'taskBootIP' => null
    ];
    $made = array_replace(array_fill_keys(array_keys($expect), 'no such column'), array_intersect_key($row, $expect));
    $t->check(
        "$label: one queued task, for the card that booted: " . json_encode($rows),
        1 === count($rows) && array_map('strval', $expect) === array_map('strval', $made)
    );
    $state = static function () use ($pdo): int {
        return (int)$pdo->query('SELECT `taskStateID` FROM `tasks`')->fetchColumn();
    };

    // iPXE writes fog.ini. The WinPE script reads the token there.
    $reply = $send('winpe/config.php', ['fogtoken' => $token]);
    $ini = preg_match('/^fogtoken=(.*)$/m', $reply['body'], $m) ? trim($m[1]) : '';
    $t->check("$label: fog.ini has the token" . $end($reply), 200 === $reply['status'] && $token === $ini && 1 === $state());

    $winpe = ['mac' => CARD_TWO, 'fogtoken' => $ini];
    $reply = $send('winpe/taskinfo.php', $winpe);
    preg_match_all('/ export (\w+)=\'(.*)\'$/m', $reply['body'], $m);
    $values = array_combine($m[1], $m[2]);
    $expect = $want['winpe'] + ['fogtaskid' => (string)$row['taskID'], 'imgid' => '1'];
    $t->check(
        "$label: the token opens the task that the menu made" . $end($reply),
        200 === $reply['status'] && 1 === $state()
        && $expect === array_replace(array_fill_keys(array_keys($expect), 'not sent'), array_intersect_key($values, $expect))
        && hash('sha256', $values['fogcontenttoken'] ?? '') === $pdo->query('SELECT `taskReadTokenHash` FROM `tasks`')->fetchColumn()
    );

    $winpe += ['engine' => 'wim', 'winpever' => '1', 'type' => 'down'];
    $reply = $send('Pre_Stage1.php', $winpe);
    $t->check("$label: the check-in is accepted" . $end($reply), 0 === strpos(trim($reply['body']), '##@GO') && 3 === $state());
    $kept = $rowsOf('tasks');
    $reply = $send('winpe/taskinfo.php', ['mac' => CARD_TWO, 'fogtoken' => $token]);
    $t->check(
        "$label: after the check-in the token opens nothing, and the read token stays" . $end($reply),
        403 === $reply['status'] && $denied === $reply['body'] && $kept === $rowsOf('tasks')
    );

    $reply = $send('progress.php', ['status' => base64_encode('110 MB/s@00:01:00@00:03:00@5 GB@20 GB@25@@1000')] + $winpe);
    $now = $rowsOf('tasks')[0];
    $t->check(
        "$label: the progress is stored" . $end($reply) . json_encode($now),
        '' === trim($reply['body']) && 3 === $state()
        && ['00:01:00', '00:03:00', '5 GB', '20 GB', 25, 1000] === [
            $now['taskTimeElapsed'], $now['taskTimeRemaining'], $now['taskDataCopied'], $now['taskDataTotal'],
            (int)$now['taskPercentText'], (int)$now['taskLinkMbps']
        ]
    );

    $reply = $send('Post_Stage3.php', $winpe);
    $rows = $rowsOf('tasks');
    $t->check(
        "$label: the end completes that one task" . $end($reply),
        '##' === trim($reply['body']) && 4 === $state() && 1 === count($rows) && null === $rows[0]['taskHostID']
    );
    $reply = $send('winpe/taskinfo.php', ['mac' => CARD_TWO, 'fogtoken' => $token]);
    $t->check("$label: a finished task opens nothing", 403 === $reply['status'] && $denied === $reply['body']);
};

// A plain image has its own index and size, so its task names none.
$plain = [
    'task' => ['taskWimIndex' => 0, 'taskWimAppliedBytes' => 0, 'taskWimGeneration' => 0, 'taskWimEditionID' => null],
    'winpe' => ['imagename' => 'Home', 'wimindex' => '1', 'wimappliedbytes' => '1000', 'diskselect' => 'multi'],
];
$edition = [
    'task' => ['taskWimIndex' => 3, 'taskWimAppliedBytes' => 20000000000, 'taskWimGeneration' => 4, 'taskWimEditionID' => 3],
    'winpe' => ['imagename' => 'Pro', 'wimindex' => '3', 'wimappliedbytes' => '20000000000', 'diskselect' => 'multi'],
];
$byLogin = static function (int $imageID) use ($login, $menu): callable {
    return static function () use ($imageID, $login, $menu): array {
        return $menu($login($imageID));
    };
};
$byPin = static function (int $imageID) use ($issue, $menu): callable {
    return static function () use ($imageID, $issue, $menu): array {
        return $menu(['bootpin' => $issue($imageID), 'imagePinConfirm' => '1']);
    };
};
$task = static function (array $want, string $owner, int $disk = 2): array {
    $want['task'] += ['taskCreateBy' => $owner, 'taskDiskSelect' => $disk];
    if (0 === $disk) {
        $want['winpe']['diskselect'] = '';
    }
    return $want;
};
$chain('a login, a WIM image', $byLogin(1), $task($plain, 'technician'));
$chain('a login, an edition', $byLogin(3), $task($edition, 'technician'));
$chain('a boot PIN, a WIM image', $byPin(1), $task($plain, 'maker'));
// Nobody is at the computer to choose the disk, and there is no confirm menu.
$chain('an unattended boot PIN, an edition', static function () use ($issue, $menu): array {
    return $menu(['bootpin' => $issue(3, true), 'imagePinDeploy' => '1']);
}, $task($edition, 'maker', 0));

// --------------------------------------------------------------- 2. who asks

/**
 * One boot that must make no task, boot nothing and show its text.
 *
 * @param string $label the case
 * @param array  $reply the last reply of the menu
 * @param string $text  a part of the text on screen
 *
 * @return void
 */
$refuse = static function (string $label, array $reply, string $text) use ($t, $rowsOf, $bootsNothing, $end): void {
    $t->check(
        "$label: refused with its text, no task, no WinPE line and no token" . $end($reply),
        [] === $rowsOf('tasks') && $bootsNothing($reply) && false !== strpos($reply['body'], $text)
    );
};
$outOfScope = 'That image is not in a site this account manages.';
$gone = 'That image is no longer available.';
$lost = 'The account that requested this PIN may no longer start deploy tasks.';

$reset();
$refuse('no login', $menu(['qihost' => '1', 'imageID' => '1']), 'item fog.deployimage Deploy Image');
$refuse('a wrong password', $menu(['password' => 'x'] + $login(1)), 'Invalid login!');
$refuse('no PIN', $menu(['bootpin' => '', 'imagePinConfirm' => '1']), 'Enter the PIN.');
$refuse('a wrong PIN', $menu(['bootpin' => '000000', 'imagePinConfirm' => '1']), 'That PIN is not valid.');
$refuse('a login, an image of another site', $menu($login(1), ['HWD_HIDE' => '1']), $outOfScope);
$refuse('a login, an edition whose file is of another site', $menu($login(3), ['HWD_HIDE' => '1']), $outOfScope);

foreach (['a WIM image' => 1, 'an edition' => 3] as $what => $imageID) {
    $reset();
    $code = $issue($imageID);
    $post = ['bootpin' => $code, 'imagePinConfirm' => '1'];
    $t->check("a boot PIN for $what is made, and names the image that the maker picked: $code", $rowsOf('bootPins')[0]['bpTargetID'] == $imageID);
    $refuse("a PIN of $what, before the person confirms", $menu(['bootpin' => $code, 'imagePinDeploy' => '1']), 'menu Deploy this image?');
    $refuse("a PIN of $what, a site hides the file", $menu($post, ['HWD_HIDE' => '1']), $gone);
    $pdo->exec("UPDATE `images` SET `imageEnabled` = 0 WHERE `imageID` = $imageID");
    $refuse("a PIN of $what, the image is disabled", $menu($post), $gone);
    $pdo->exec('UPDATE `images` SET `imageEnabled` = 1');
    $pdo->exec('UPDATE `users` SET `uDisabled` = 1 WHERE `uId` = 2');
    $refuse("a PIN of $what, the account of its maker is disabled", $menu($post), $lost);
    $pdo->exec('UPDATE `users` SET `uDisabled` = 0');
    $pdo->exec('UPDATE `roleUserAssoc` SET `ruaRoleID` = 2 WHERE `ruaUserID` = 2');
    $refuse("a PIN of $what, its maker lost the right", $menu($post), $lost);
    $pdo->exec('UPDATE `roleUserAssoc` SET `ruaRoleID` = 1');
    $t->check("control: the same PIN of $what deploys", '' !== $menu($post)['token'] && 1 === count($rowsOf('tasks')));
}

// A PIN that could deploy nothing is not made.
foreach ([
    'an edition whose file is of another site' => [3, [1], '', '404 No such image.'],
    'an edition that is hidden' => [3, [3], '', '404 No such image.'],
    'an edition of an older file' => [
        3, [], 'UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1',
        '400 The WIM file changed after Pro chose its edition. Choose the edition again on the WIM File tab of this image.'
    ],
] as $what => list($imageID, $hide, $change, $text)) {
    $reset();
    if ('' !== $change) {
        $pdo->exec($change);
    }
    $hiddenHere = $hide;
    $got = $issue($imageID);
    $hiddenHere = [];
    $t->check("no boot PIN for $what: $got", "refused: $text" === $got && [] === $rowsOf('bootPins'));
}

// A pending host has a record that nobody approved, so it gets the same task.
$reset();
$before = $rowsOf('hosts');
$reply = $menu(['mac0' => PENDING, 'macboot' => PENDING] + $login(1));
$rows = $rowsOf('tasks');
$t->check(
    'a pending host: a task with no host, for its address' . $end($reply),
    '' !== $reply['token'] && 1 === count($rows) && null === $rows[0]['taskHostID'] && PENDING === $rows[0]['taskMAC']
);
$t->check('a pending host: its record does not change', $before === $rowsOf('hosts'));

// A registered host gets its normal task, which needs no token.
$reset();
$before = $rowsOf('hosts');
$known = ['mac0' => REGISTERED, 'macboot' => REGISTERED];
$reply = $menu($known + ['bootpin' => $issue(3), 'imagePinConfirm' => '1']);
$rows = $rowsOf('tasks');
$t->check(
    'a registered host and a PIN: the normal task of the host ' . json_encode($rows) . $end($reply),
    1 === count($rows) && '1' === (string)$rows[0]['taskHostID'] && '' === (string)$rows[0]['taskTokenHash']
    && '1' === (string)$rows[0]['taskImageID'] && '3' === (string)$rows[0]['taskWimEditionID'] && $bootsNothing($reply)
);
$t->check('a registered host and a PIN: the host keeps its own image', $before[0]['hostImage'] === $rowsOf('hosts')[0]['hostImage']);
$reply = $menu($known);
$t->check(
    'and its next boot starts WinPE with its MAC and its task, and with no token' . $end($reply),
    false !== strpos(
        $reply['body'],
        'param fogmac ' . REGISTERED . " || goto winpetaskfailed\nparam fogtaskid {$rows[0]['taskID']} || goto winpetaskfailed\n"
    )
    && false !== strpos($reply['body'], '/winpe/config.php##params fog.ini || goto winpetaskfailed') && false === strpos($reply['body'], 'fogtoken')
);

// --------------------------------- 3. refusals before and at the save of a task

foreach ([
    'a pool that is off' => [
        ["INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (7, 1, '/pool', '/pool', 0)",
            'INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (1, 1, 7)'],
        'The storage pool of the image is turned off.', [],
    ],
    'an image that moves' => [
        ["INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (7, 1, '/pool', '/pool', 1)",
            'INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`, `ionMoving`) VALUES (1, 1, 7, 1)'],
        'The image is being moved on this storage node.', [],
    ],
    'no media for WIM imaging' => [
        ['UPDATE `winpeMedia` SET `wpmWimImaging` = 0'], 'No complete WinPE media is set to "Use for WIM imaging".', [],
    ],
    'a node that does not serve images over HTTPS' => [
        ['UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 0'],
        'WIM imaging needs "Serve images over HTTPS" on the storage node node1.', [],
    ],
    'a copy that is not verified, with the policy off' => [
        ["UPDATE `imageVerifications` SET `ivState` = 'queued', `ivLastSuccessGeneration` = 3",
            "UPDATE `globalSettings` SET `settingValue` = 'off' WHERE `settingKey` = 'IMAGEVERIFYDEPLOYPOLICY'"],
        'WIM deploy needs a verified copy of the image on the storage node node1.', [],
    ],
    'an ARM computer' => [[], 'WIM imaging needs an x86_64 client', ['arch' => 'arm64']],
    'a boot with no network address' => [[], 'This computer sent no valid network address.', ['macboot' => 'x']],
] as $what => list($changes, $text, $post)) {
    foreach (['the WIM image' => 1, 'an edition' => 3] as $picked => $imageID) {
        $reset();
        foreach ($changes as $change) {
            $pdo->exec($change);
        }
        $refuse("$what, $picked", $menu($post + $login($imageID)), $text);
    }
}
$reset();
$pdo->exec('UPDATE `images` SET `imageEnabled` = 0 WHERE `imageID` = 1');
$refuse('a login, a WIM image that is disabled', $menu($login(1)), 'Image is not enabled');
foreach ([
    'the image with its file is disabled' => ['UPDATE `images` SET `imageEnabled` = 0 WHERE `imageID` = 1',
        'The image that holds the WIM file of Pro is missing or not enabled.'],
    'its file is another one now' => ['UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1',
        'The WIM file changed after Pro chose its edition.'],
] as $what => list($change, $text)) {
    $reset();
    $pdo->exec($change);
    $refuse("an edition, $what", $menu($login(3)), $text);
}

$reset();
$pdo->exec(
    "CREATE TRIGGER `refuseTasks` BEFORE INSERT ON `tasks` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no task'"
);
$refuse('a task that cannot be saved', $menu($login(1)), 'The deploy task could not be saved.');
$reply = $menu($login(6));
$t->check(
    'control: a Partclone image still boots FOS with no saved task' . $end($reply),
    false !== strpos($reply['body'], 'img=linux') && false === strpos($reply['body'], 'fogtoken')
);

// ------------------------------------------------------------ 4. after the boot

// A cancel before the check-in. fog.ini only gives back what was posted.
$reset();
$token = $menu($login(1))['token'];
$id = (int)$rowsOf('tasks')[0]['taskID'];
$t->check('an engine change waits for the task that runs', (new Image(1))->hasActiveTask());
(new Task($id))->cancel();
$t->check('the cancel ends the task', '5' === (string)$rowsOf('tasks')[0]['taskStateID'] && !(new Image(1))->hasActiveTask());
$reply = $send('winpe/config.php', ['fogtoken' => $token]);
$t->check('canceled: fog.ini still has the token' . $end($reply), 1 === preg_match("/^fogtoken=$token\\s*\$/m", $reply['body']));
$winpe = ['mac' => CARD_TWO, 'fogtoken' => $token];
$reply = $send('winpe/taskinfo.php', $winpe);
$t->check('canceled: the token opens nothing' . $end($reply), 403 === $reply['status'] && $denied === $reply['body']);
$kept = $rowsOf('tasks');
$reply = $send('Pre_Stage1.php', $winpe + ['engine' => 'wim', 'winpever' => '1', 'type' => 'down']);
$t->check('canceled: no check-in' . $end($reply), false === strpos($reply['body'], '##@GO') && $kept === $rowsOf('tasks'));

// The person starts the menu twice.
$reset();
$one = $menu($login(1))['token'];
$two = $menu($login(3))['token'];
$rows = $rowsOf('tasks');
$t->check(
    'two starts: two queued tasks, each with its own token',
    2 === count($rows) && '' !== $one && '' !== $two && $one !== $two
    && ['1', '1'] === array_map('strval', array_column($rows, 'taskStateID'))
);
$t->check('two starts: neither takes an imaging slot', 0 === (new StorageNode(1))->getUsedSlotCount());
$pdo->exec('UPDATE `tasks` SET `taskCreateTime` = NOW() - INTERVAL 25 HOUR WHERE `taskID` = ' . (int)$rows[0]['taskID']);
$ended = (new TaskManager())->reapSilentHostless();
$t->check(
    'two starts: the reaper ends the first one after 24 hours ' . json_encode($ended),
    [(int)$rows[0]['taskID']] === array_map('intval', array_keys($ended))
    && ['7', '1'] === array_map('strval', array_column($rowsOf('tasks'), 'taskStateID'))
);
$t->check('two starts: the old token opens nothing', 403 === $send('winpe/taskinfo.php', ['fogtoken' => $one] + $winpe)['status']);
$t->check('two starts: the new one opens its task', 200 === $send('winpe/taskinfo.php', ['fogtoken' => $two] + $winpe)['status']);

// An edit of the stored task. Its token opens the image that was picked, and
// a new image, or a capture, was never judged for it.
$keep = '400 The image of a WIM deploy to an unregistered computer cannot be changed. Cancel the task and start the deploy again.';
$host = '400 A WIM task needs a registered host.';
$edit = static function (array $changes) use ($rowsOf): string {
    $Task = new Task((int)$rowsOf('tasks')[0]['taskID']);
    foreach ($changes as $field => $value) {
        $Task->set($field, $value);
    }
    try {
        return $Task->save() ? 'saved' : 'not saved';
    } catch (\Exception $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
};
foreach ([
    'WIM to Partclone' => [1, ['imageID' => 6], $keep],
    'WIM to an edition of it' => [1, ['imageID' => 3], $keep],
    'an edition to Partclone' => [3, ['imageID' => 6], $keep],
    'WIM to Partclone, with a host' => [1, ['imageID' => 6, 'hostID' => 1], $keep],
    'a WIM deploy to a capture' => [1, ['typeID' => 2], $host],
    'Partclone to WIM' => [6, ['imageID' => 1], $host],
    'Partclone to WIM, with a new token' => [6, ['imageID' => 1, 'tokenHash' => str_repeat('a', 64)], $host],
] as $what => list($imageID, $changes, $text)) {
    $reset();
    $menu($login($imageID));
    $before = $rowsOf('tasks');
    $got = 1 === count($before) ? $edit($changes) : 'no task';
    $t->check("an edit of a stored task with no host, $what: $got", $text === $got && $before === $rowsOf('tasks'));
}
$t->check('control: another field of that task is saved', 'saved' === $edit(['percent' => 5]));

$t->finish();
