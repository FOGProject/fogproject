<?php
/**
 * Deploy by Hardware Model (#3584), against a real scratch database.
 *
 * The boot menu deploys an image with no login to an unregistered or pending
 * machine whose SMBIOS strings match a hardware model. Three parts, each
 * through the real code:
 *
 *  MENU    one child per posted request, through getHostItem() and the menu
 *          constructor as service/ipxe/boot.php runs them: one image starts a hostless task; two
 *          give a list and no task; an id that is not an image of the model, a
 *          disabled image, a registered host, no match, two matches, blank
 *          strings, a menu password, a network limit and FOG_NO_MENU are all
 *          refused with no task and no host row written. A WIM image is
 *          refused too: that deploy needs a login or a boot PIN (#3576). A
 *          machine is also
 *          registered by an ignored, pending or filtered address and by its
 *          firmware. A task that cannot be saved boots nothing.
 *  STEP    the schema step puts the entry in a submenu in every menu layout,
 *          never at the top level, and does not bring back a deleted row.
 *  WRITES  the images of a model, over REST and from the page: who may change
 *          them, and what a delete of a model or an image removes. A restore,
 *          a rule and a manufacturer alias widen what a model reaches, and
 *          take the same check.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/deploy-by-model-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Called by apiRouteChild() before the request runs.
 *
 * SNAP_BOUND_HOSTS=<ids> bounds the caller to those hosts, as a site does.
 *
 * @param object $db the fake database (unused: the child has a real one)
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $bound = array_filter(
        array_map('intval', explode(',', (string)getenv('SNAP_BOUND_HOSTS')))
    );
    if (!$bound) {
        return;
    }
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class ($bound) extends \FOG\Base\HookManager {
            private $_bound;

            public function __construct(array $bound)
            {
                parent::__construct();
                $this->_bound = $bound;
            }

            public function processEvent($event, $arguments = [])
            {
                if ('API_SCOPE_IDS' === $event
                    && 'host' === $arguments['classname']
                ) {
                    $arguments['ids'] = $this->_bound;
                    return;
                }
                parent::processEvent($event, $arguments);
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP deploy by hardware model: FOG_TEST_DSN not set\n";
    exit(0);
}

/** The master node lookup asks whether the node answers: yes. */
class DeployModelOnline
{
    public function process($urls, $method = 'GET', $data = null)
    {
        return [];
    }

    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

/**
 * Binds a child to the scratch database, with no user signed in.
 *
 * @param string $database the scratch database
 *
 * @return void
 */
function dmChildBoot($database)
{
    // The folder of the .fognetwork file that a case writes (#4477).
    if ('' !== (string)getenv('DM_BASE_DIR')) {
        define('FOG_BASE_DIR', (string)getenv('DM_BASE_DIR'));
    }
    FogTestHarness::boot('deploy-by-model');
    apiRouteBindRealDb($database);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new DeployModelOnline());
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOG\Base\FOGCore());
}

// One posted request, as service/ipxe/boot.php runs it. argv: --menu or
// --false, database, form body.
if (in_array($argv[1] ?? '', ['--menu', '--false', '--quick', '--pin'], true)) {
    require __DIR__ . '/lib/filter-input-request-shim.php';
    dmChildBoot($argv[2]);
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '192.0.2.50');
    // A menu password is asked only on an https boot.
    FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
    $body = (string)tempnam(sys_get_temp_dir(), 'fog-deploy-model-');
    file_put_contents($body, (string)$argv[3]);
    register_shutdown_function(static function () use ($body) {
        @unlink($body);
    });
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
    parse_str((string)$argv[3], $_POST);
    FOG\Boot\IpxeForm::$source = $body;
    $macs = [];
    foreach (['mac', 'mac0', 'macboot', 'mac1'] as $field) {
        $macs = array_merge($macs, explode('|', (string)($_POST[$field] ?? '')));
    }
    FOG\Base\FOGCore::getHostItem(
        false,
        false,
        true,
        false,
        false,
        implode('|', array_unique(array_filter($macs)))
    );
    if ('--menu' === $argv[1]) {
        new FOG\Boot\IpxeBootMenu();
    } elseif ('--quick' === $argv[1]) {
        // Quick Image: the image a signed-in user picks.
        (new FOG\Boot\IpxeBootMenu())->setTasking(950);
    } elseif ('--pin' === $argv[1]) {
        // An image boot PIN.
        (new FOG\Boot\IpxeBootMenu())->deployImagePin(new FOG\Items\Image(950), 'pin');
    } else {
        // Another caller of falseTasking(): the menu, then the deploy.
        (new FOG\Boot\IpxeBootMenu())->falseTasking(false, new FOG\Items\Image(950), 'quick');
    }
    FogTestHarness::verdict(0);
}

// What FOS asks after the boot, with the address and the token of its kernel
// line. argv: --fos, database, address, token. Prints the task each lookup
// finds: the check-in, the secrets endpoint, and the ack of a retry.
if ('--fos' === ($argv[1] ?? '')) {
    require __DIR__ . '/lib/filter-input-request-shim.php';
    dmChildBoot($argv[2]);
    $_POST = ['mac' => $argv[3], 'fogtoken' => $argv[4], 'type' => 'down'];
    try {
        $task = FOG\TaskHandling\BootToken::resolve();
    } catch (\Exception $e) {
        // A token that finds no active task is refused (#3898).
        $task = null;
        echo "REFUSED\n";
    }
    echo 'CHECKIN=' . ($task ? (int)$task->get('id') : 0) . "\n";
    if ($task) {
        // What the completion reply tells FOS to do at the end (#2286).
        $headers = new \ReflectionMethod(FOG\TaskHandling\TaskQueue::class, '_finalActionHeaders');
        $headers->setAccessible(true);
        echo 'HEADERS=' . json_encode($headers->invoke(null, $task)) . "\n";
    }
    FOG\Net\FosSecretsEndpoint::handle(
        ['mac' => $argv[3], 'boottoken' => $argv[4], 'remote' => '192.0.2.50'],
        [
            'release' => static function (int $id, string $ip): string {
                echo "SECRETS=$id\n";
                return 'stop here';
            },
            'log' => static function (string $line) {
            }
        ]
    );
    if ($task) {
        FogTestHarness::getStatic('FOGBase', 'DB')->query(
            'UPDATE `tasks` SET `taskStateID` = ' . (int)FOG\Items\TaskState::getCompleteState()
            . ', `taskCheckIn` = NOW() WHERE `taskID` = ' . (int)$task->get('id')
        );
        // Prints ## and ends the request when it finds the task.
        FOG\TaskHandling\TaskQueue::ackIfAlreadyComplete();
    }
    FogTestHarness::verdict(0);
}

// The updater alone: it runs only the steps it has not recorded.
if ('--updater' === ($argv[1] ?? '')) {
    dmChildBoot($argv[2]);
    FOG\Items\Schema::runNamedSteps(static function () {
        return true;
    });
    echo "STEP-DONE\n";
    FogTestHarness::verdict(0);
}

// The schema step, as the updater runs it. argv: --step, database.
if ('--step' === ($argv[1] ?? '')) {
    dmChildBoot($argv[2]);
    $run = FOG\Items\Schema::runNamedSteps(static function () {
        return true;
    });
    $db = (new \ReflectionProperty(FOG\Base\FOGBase::class, 'DB'));
    $db->setAccessible(true);
    foreach (FOG\Items\Schema::namedSteps() as $step) {
        if ('gh3584-hardware-model-images' !== $step['id']) {
            continue;
        }
        foreach ($step['run']() as $statement) {
            if (is_string($statement)) {
                $db->getValue()->query($statement);
                $result = false === $db->getValue()->error ? true : $db->getValue()->error;
            } else {
                $result = $statement();
            }
            if (true !== $result) {
                echo "STEP-FAILED: $result\n";
                FogTestHarness::verdict(1);
            }
        }
    }
    echo "STEP-DONE\n";
    FogTestHarness::verdict(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the code reads.
$pdo->exec("SET SESSION sql_mode = ''");

$declared = 0;
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $fk) {
    if ('hardwareModelImageAssoc' !== $fk['child']) {
        continue;
    }
    ++$declared;
    $pdo->exec(
        'ALTER TABLE `' . $fk['child'] . '` ADD CONSTRAINT `fk_' . $fk['child'] . '_' . $fk['column'] . '` '
        . 'FOREIGN KEY (`' . $fk['column'] . '`) REFERENCES `' . $fk['parent'] . '` (`' . $fk['pcolumn'] . '`) '
        . 'ON DELETE ' . $fk['action']
    );
}
$t->check('the constraint map declares the two keys of the image table', 2 === $declared);

// --- the world ----------------------------------------------------------------
// Models: 1 one image (950), 2 two images (950, 951), 3 and 4 both match "Twin",
// 5 holds only a disabled image (952), 6 has no image. Host 911 is registered,
// 912 is pending. Image 953 belongs to no model.
foreach ([
    "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')",
    "INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'All', 'all')",
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES "
        . "(950, 'alpha', 'alpha', 1, 1, 1, '1'), (951, 'beta', 'beta', 1, 1, 1, '1'), (952, 'off', 'off', 1, 1, 1, '0'), (953, 'other', 'other', 1, 1, 1, '1')",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'g')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
        . "VALUES (961, 'n', '1', 960, '127.0.0.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
    "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (950, 960, '1'), (951, 960, '1'), (952, 960, '1'), (953, 960, '1')",
    "INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3), (4, 'Complete', 4), (5, 'Canceled', 5)",
    "INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`, `ttIsAccess`) VALUES (1, 'Deploy', 'download', 'type=down', 'fog', 'both')",
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (911, 'registered', '0'), (912, 'pending', '1')",
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`, `hmIgnoreClient`, `hmIgnoreImaging`) VALUES "
        . "(911, '02:aa:00:00:09:11', '1', '0', '0', '0'), (912, '02:aa:00:00:09:12', '1', '0', '0', '0')",
    "INSERT INTO `inventory` (`iHostID`, `iSysserial`) VALUES (911, 'SERIAL-911-XYZ')",
    "INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'acme')",
    "INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'One'), (2, 'Two'), (3, 'TwinA'), (4, 'TwinB'), (5, 'Off'), (6, 'Empty')",
    "INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES "
        . "(1, 1, 'sysproduct', 'exact', 'one+1'), (2, 1, 'sysversion', 'exact', 'two'), (3, 1, 'sysproduct', 'prefix', 'tw'), "
        . "(4, 1, 'sysproduct', 'suffix', 'in'), (5, 1, 'mbproductname', 'exact', 'off'), (6, 1, 'sysproduct', 'exact', 'empty')",
    "INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (1, 950), (2, 950), (2, 951), (2, 952), (3, 950), (4, 950), (5, 952)",
    "INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeSubmenu`, `pxeKeySequence`) VALUES (70, 'fog.menu.imaging', 'Imaging', 2, 1, '')",
    "INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeParentID`, `pxeKeySequence`) VALUES (71, 'fog.deploymodel', 'Deploy by Hardware Model', 2, 70, '')",
] as $sql) {
    $pdo->exec($sql);
}

/**
 * The form a machine posts.
 *
 * @param array $fields fields that replace or join the model One strings
 *
 * @return string
 */
function dmForm(array $fields = [])
{
    $fields += [
        'deploymodel' => '1',
        'manufacturer' => 'Acme',
        'product' => 'One+1',
        'sysversion' => '',
        'mbproductname' => '',
        'mac0' => '00:11:22:33:44:99',
    ];
    $out = [];
    foreach ($fields as $name => $value) {
        // Null leaves a field out, as for a menu request with no handler.
        if (null === $value) {
            continue;
        }
        // iPXE sends "+" unescaped.
        $out[] = $name . '=' . str_replace('%2B', '+', rawurlencode($value));
    }
    return implode('&', $out);
}
$child = static function (array $args) {
    $errFile = (string)tempnam(sys_get_temp_dir(), 'fog-deploy-model-err-');
    $proc = proc_open(
        array_merge([PHP_BINARY, __FILE__], array_map('strval', $args)),
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $out .= (string)file_get_contents($errFile);
    unlink($errFile);
    return $out;
};
$menu = static function (array $fields = [], $mode = '--menu') use ($child, $db, $pdo) {
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->exec('DELETE FROM `auditLog`');
    return $child([$mode, $db, dmForm($fields)]);
};
$tasks = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `taskImageID`, `taskHostID`, `taskTypeID`, `taskCreateBy` FROM `tasks`'
    )->fetchAll(\PDO::FETCH_ASSOC);
};
$audit = static function () use ($pdo) {
    return $pdo->query(
        "SELECT `alType`, `alOutcome`, `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alCreatedBy`, `alText` "
        . "FROM `auditLog` WHERE `alType` LIKE 'modeldeploy.%'"
    )->fetchAll(\PDO::FETCH_ASSOC);
};
$hostRows = static function () use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_ASSOC))
        . $pdo->query('SELECT COUNT(*) FROM `hostMAC`')->fetchColumn();
};
$hostsBefore = $hostRows();
$tail = static function ($out) {
    return ' [' . substr($out, -400) . ']';
};

// --- MENU ----------------------------------------------------------------------
$registered = ['mac0' => '02:aa:00:00:09:11'];
$pending = ['mac0' => '02:aa:00:00:09:12'];
foreach (['an unregistered' => [], 'a pending' => $pending] as $who => $posted) {
    $out = $menu($posted);
    $made = $tasks();
    $t->check(
        "one image, $who machine: one Deploy task of the image, by the machine actor " . json_encode($made) . $tail($out),
        1 === count($made) && 950 === (int)$made[0]['taskImageID'] && 1 === (int)$made[0]['taskTypeID']
        && '(system)' === $made[0]['taskCreateBy']
    );
    $t->check("one image, $who machine: the script boots the task" . $tail($out), false !== strpos($out, 'fogtoken='));
    $rows = $audit();
    $t->check(
        "one image, $who machine: one audit row names the model and image " . json_encode($rows),
        1 === count($rows) && 'modeldeploy.started' === $rows[0]['alType'] && 'allowed' === $rows[0]['alOutcome']
        && 950 === (int)$rows[0]['alSubjectID'] && 'One: alpha' === $rows[0]['alSubjectLabel']
        && '(system)' === $rows[0]['alCreatedBy'] && false !== strpos($rows[0]['alText'], 'sysproduct="One+1"')
    );
}
$t->check('no host row and no MAC row is written', $hostsBefore === $hostRows());

$matchedModel = (int)$pdo->query("SELECT `hwmID` FROM `hardwareModels` WHERE `hwmName` = 'One'")->fetchColumn();
$minimum = $pdo->prepare(
    'INSERT INTO `hardwareModelFirmwareMinimums` (`hfmModelID`, `hfmGuid`, `hfmVersion`, `hfmVersionFormat`) VALUES (?, ?, ?, ?)'
);
$minimum->execute([$matchedModel, '12345678-1111-2222-aaaa-123456789abc', '1.2.3', 'triplet']);
foreach (['an unregistered' => [], 'a pending' => $pending] as $who => $posted) {
    $out = $menu($posted);
    $rows = $audit();
    $t->check("$who device matching a model with a minimum must register first" . $tail($out),
        false !== strpos($out, 'Register this computer before deploying it.')
        && [] === $tasks() && false === strpos($out, 'fogtoken=') && $hostsBefore === $hostRows());
    $t->check("$who device with a minimum records one refusal",
        1 === count($rows) && 'modeldeploy.refused' === $rows[0]['alType'] && 'denied' === $rows[0]['alOutcome']);
}
foreach (['--quick' => 'Quick Image', '--pin' => 'an image PIN', '--false' => 'a hostless deployment'] as $mode => $label) {
    $out = $menu(['deploymodel' => null], $mode);
    $t->check("$label asks the matching unregistered device to register first" . $tail($out),
        false !== strpos($out, 'Register this computer before deploying it.')
        && [] === $tasks() && false === strpos($out, 'fogtoken=') && $hostsBefore === $hostRows());
    $out = $menu(['deploymodel' => null, 'product' => 'nothing'], $mode);
    $t->check("$label still deploys when no model matches" . $tail($out),
        1 === count($tasks()) && false !== strpos($out, 'fogtoken='));
}
$pdo->exec('DELETE FROM `hardwareModelFirmwareMinimums` WHERE `hfmModelID` = ' . $matchedModel);
$out = $menu([]);
$t->check('removing the minimum restores the existing hostless deploy' . $tail($out),
    1 === count($tasks()) && false !== strpos($out, 'fogtoken='));

$two = ['product' => 'nothing', 'sysversion' => 'Two'];
$out = $menu($two);
$t->check('two images: no task' . $tail($out), [] === $tasks());
$t->check(
    'two images: a list of the enabled images, with no audit row' . $tail($out),
    false !== strpos($out, 'item img950 alpha (950)') && false !== strpos($out, 'item img951 beta (951)')
    && false === strpos($out, 'img952') && [] === $audit()
);
$t->check(
    'two images: the pick posts the strings again, and Escape returns' . $tail($out),
    2 === substr_count($out, 'param imageID ${imageID}')
    && 2 === preg_match_all('/param imageID \$\{imageID\}\n[^:]*param sysversion \$\{smbios\/1\.6\.0\}\n[^:]*param mbproductname \$\{smbios\/2\.5\.0\}/', $out)
    && false !== strpos($out, 'choose target && goto ${target} || goto return')
);
$out = $menu($two + ['imageID' => '951']);
$made = $tasks();
$t->check(
    'a pick from the list starts that image ' . json_encode($made) . $tail($out),
    1 === count($made) && 951 === (int)$made[0]['taskImageID']
);

// A rule of any manufacturer, on the serial number and on the asset tag.
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Any')");
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (7, 951)');
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (7, NULL, 'sysserial', 'exact', 'SER 7'), (7, NULL, 'caseasset', 'prefix', 'LAB-')"
);
foreach (
    [
        'the serial number' => ['sysserial' => 'ser 7'],
        'the asset tag' => ['caseasset' => 'lab-0042'],
    ] as $label => $posted
) {
    $out = $menu($posted + ['manufacturer' => 'Nobody', 'product' => 'unknown']);
    $made = $tasks();
    $rows = $audit();
    $t->check(
        "a rule of any manufacturer on $label deploys to an unknown manufacturer " . json_encode($made) . $tail($out),
        1 === count($made) && 951 === (int)$made[0]['taskImageID']
    );
    $t->check(
        "the audit row holds $label " . json_encode($rows),
        1 === count($rows) && false !== strpos($rows[0]['alText'], key($posted) . '="' . current($posted) . '"')
    );
}
$out = $menu(['sysserial' => 'ser 7']);
$made = $tasks();
$t->check(
    'a rule of its own manufacturer wins over it ' . json_encode($made) . $tail($out),
    1 === count($made) && 950 === (int)$made[0]['taskImageID']
);
$pdo->exec('DELETE FROM `hardwareModelRules` WHERE `hwrModelID` = 7');
$pdo->exec('DELETE FROM `hardwareModelImageAssoc` WHERE `hmiaModelID` = 7');
$pdo->exec('DELETE FROM `hardwareModels` WHERE `hwmID` = 7');

foreach (
    [
        'an image of no model' => [$two + ['imageID' => '953'], 'not one of the images'],
        'a disabled image of the model' => [$two + ['imageID' => '952'], 'not one of the images'],
        'an id that is not a number' => [$two + ['imageID' => '950 OR 1=1'], 'not one of the images'],
        'an image of another model' => [['imageID' => '951'], 'not one of the images'],
        'a model with only a disabled image' => [['product' => 'x', 'mbproductname' => 'off'], 'has no enabled image'],
        'a model with no image' => [['product' => 'empty'], 'has no enabled image'],
        'no matching model' => [['product' => 'nothing'], 'No hardware model matches'],
        'an unknown manufacturer' => [['manufacturer' => 'Other'], 'No hardware model matches'],
        'blank strings' => [['manufacturer' => '', 'product' => ''], 'no hardware model strings'],
    ] as $label => list($fields, $says)
) {
    $out = $menu($fields);
    $rows = $audit();
    $t->check(
        "$label is refused with its sentence and no task" . $tail($out),
        false !== strpos($out, $says) && [] === $tasks() && false === strpos($out, 'fogtoken=')
    );
    $t->check(
        "$label writes one denied audit row " . json_encode($rows),
        1 === count($rows) && 'modeldeploy.refused' === $rows[0]['alType'] && 'denied' === $rows[0]['alOutcome']
    );
}
$out = $menu(['product' => 'twin']);
$rows = $audit();
$t->check(
    'a machine that two models match gets the first in the rule list (#3829) ' . json_encode($rows) . $tail($out),
    1 === count($tasks()) && 1 === count($rows) && 'TwinA: alpha' === $rows[0]['alSubjectLabel']
);
$out = $menu(['product' => "\${x} && chain http://evil/" . str_repeat('a', 500)]);
$rows = $audit();
$t->check(
    'a hostile string is not echoed into the script, and is capped in the audit row' . $tail($out),
    false === strpos($out, 'evil') && 1 === count($rows) && strlen($rows[0]['alText']) < 500
);

$out = $menu($registered);
$t->check(
    'a registered host is refused: no task, no audit row' . $tail($out),
    false !== strpos($out, 'for a computer that is not registered') && [] === $tasks() && [] === $audit()
);

$pdo->exec("INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`) VALUES (71, " . $pdo->quote(password_hash('pw', PASSWORD_DEFAULT)) . ')');
$out = $menu();
$t->check('a menu password with none posted: no task' . $tail($out), [] === $tasks() && false !== stripos($out, 'password'));
$out = $menu(['menupass71' => 'wrong']);
$t->check('a wrong menu password: no task' . $tail($out), [] === $tasks() && false !== strpos($out, 'That password is not valid.'));
$out = $menu(['menupass71' => 'pw']);
$t->check('the right menu password starts the task' . $tail($out), 1 === count($tasks()));
$pdo->exec('DELETE FROM `pxeMenuPasswords`');

$pdo->exec(
    "INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, `nsRangeStart`, `nsRangeEnd`) "
    . "VALUES (80, 'elsewhere', 'subnet', '10.9.8.0', 24, '10.9.8.1', '10.9.8.2')"
);
$pdo->exec('INSERT INTO `pxeMenuScopes` (`pmsMenuID`, `pmsScopeID`) VALUES (71, 80)');
$out = $menu();
$t->check(
    'an entry limited to another network is refused: no task' . $tail($out),
    false !== strpos($out, 'That menu is not available.') && [] === $tasks()
);
$pdo->exec('DELETE FROM `pxeMenuScopes`');

$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) "
    . "VALUES ('FOG_NO_MENU', '', '1', 'x') ON DUPLICATE KEY UPDATE `settingValue` = '1'"
);
$out = $menu();
$t->check('FOG_NO_MENU: no task' . $tail($out), [] === $tasks());
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '0' WHERE `settingKey` = 'FOG_NO_MENU'");
$out = $menu();
$t->check('control: with the gates gone the task starts again' . $tail($out), 1 === count($tasks()));

// --- A registered machine by any sign, and no address ------------------------
$started = static function ($out) use ($tasks) {
    return 1 === count($tasks()) && false !== strpos($out, 'fogtoken=');
};
$isRegistered = static function ($out) use ($tasks) {
    return [] === $tasks() && false === strpos($out, 'fogtoken=')
        && false !== strpos($out, 'for a computer that is not registered');
};
$setting = static function ($key, $value) use ($pdo) {
    $q = $pdo->prepare(
        "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) "
        . "VALUES (?, '', ?, 'x') ON DUPLICATE KEY UPDATE `settingValue` = ?"
    );
    $q->execute([$key, $value, $value]);
};
$addMac = static function ($host, $mac, $pendingFlag, $ignore) use ($pdo) {
    $pdo->exec(
        "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`, `hmIgnoreClient`, `hmIgnoreImaging`) "
        . "VALUES ($host, '$mac', '0', '$pendingFlag', '0', '$ignore')"
    );
};
$dropMac = static function ($mac) use ($pdo) {
    $pdo->exec("DELETE FROM `hostMAC` WHERE `hmMAC` = '$mac'");
};
$extra = '02:bb:00:00:00:01';
foreach (['an image-ignored address' => ['0', '1'], 'a pending address' => ['1', '0']] as $label => list($pend, $ignore)) {
    $addMac(911, $extra, $pend, $ignore);
    $out = $menu(['mac0' => $extra]);
    $t->check("$label of a registered host: refused" . $tail($out), $isRegistered($out));
    // With an unknown first address, so the second one alone decides.
    $out = $menu(['mac1' => $extra]);
    $t->check("$label of a registered host, posted second: refused" . $tail($out), $isRegistered($out));
    $dropMac($extra);
    $addMac(912, $extra, $pend, $ignore);
    $out = $menu(['mac0' => $extra]);
    $t->check("$label of a pending host: allowed" . $tail($out), $started($out));
    $dropMac($extra);
}

// What the menu shows is what a request is allowed. The entry is alone in the
// Imaging submenu, so a hidden entry drops the submenu.
$drawn = ['deploymodel' => null];
$shows = static function ($out) {
    return false !== strpos($out, 'item fog.menu.imaging');
};
$out = $menu($drawn);
$t->check('the menu offers it to an unknown machine' . $tail($out), $shows($out));
$out = $menu($drawn + $registered);
$t->check('the menu does not offer it to a registered host' . $tail($out), !$shows($out));
$addMac(911, $extra, '0', '1');
$out = $menu($drawn + ['mac0' => $extra]);
$t->check('the menu does not offer it for an image-ignored address of a registered host' . $tail($out), !$shows($out));
$dropMac($extra);

$setting('FOG_QUICKREG_PENDING_MAC_FILTER', '02:bb');
$addMac(911, $extra, '0', '0');
$out = $menu(['mac0' => $extra]);
$t->check('a filtered address of a registered host: refused' . $tail($out), $isRegistered($out));
$dropMac($extra);
$out = $menu(['mac0' => $extra]);
$rows = $audit();
$t->check(
    'a filtered address of no host: the task takes the posted address ' . json_encode($rows) . $tail($out),
    $started($out) && false !== strpos($out, 'mac=' . $extra)
    && 1 === count($rows) && false !== strpos($rows[0]['alText'], 'mac ' . $extra)
);
// The same filter runs on every later request of FOS, so each of them must
// look the token up by the address the machine sent.
preg_match('/fogtoken=([0-9a-f]{64})/', $out, $found);
$token = $found[1] ?? '';
$taskID = (int)$pdo->query('SELECT MAX(`taskID`) FROM `tasks`')->fetchColumn();
$setting('FOG_HOSTKEY_ALLOWED_SOURCES', '192.0.2.0/24');
foreach (['another address' => ['02:cc:00:00:00:01', $token], 'a wrong token' => [$extra, str_repeat('0', 64)]] as $label => $sent) {
    $fos = $child(['--fos', $db, $sent[0], $sent[1]]);
    $t->check(
        "FOS with $label is refused and finds no task" . $tail($fos),
        false !== strpos($fos, "REFUSED\nCHECKIN=0") && false === strpos($fos, 'SECRETS=') && false === strpos($fos, '##')
    );
}
$fos = $child(['--fos', $db, $extra, $token]);
$t->check('FOS checks in from the filtered address' . $tail($fos), $taskID > 0 && false !== strpos($fos, "CHECKIN=$taskID\n"));
$t->check('the secrets endpoint finds its task' . $tail($fos), false !== strpos($fos, "SECRETS=$taskID\n"));
$t->check('a retry of its finished task is answered' . $tail($fos), false !== strpos($fos, '##'));
// Every other hostless deploy has the same need.
$out = $menu($drawn + ['mac0' => $extra], '--false');
preg_match('/fogtoken=([0-9a-f]{64})/', $out, $found);
$fos = $child(['--fos', $db, $extra, $found[1] ?? '']);
$t->check(
    'another hostless deploy from a filtered address: FOS checks in' . $tail($out) . $tail($fos),
    false !== strpos($out, 'mac=' . $extra) && 1 === preg_match('/CHECKIN=[1-9]/', $fos)
);
$setting('FOG_QUICKREG_PENDING_MAC_FILTER', '');

foreach (['no address' => '', 'an address that is not one' => 'zz:zz'] as $label => $mac) {
    $out = $menu(['mac0' => $mac]);
    $rows = $audit();
    $t->check(
        "$label: refused with its sentence, no task" . $tail($out),
        false !== strpos($out, 'no valid network address') && [] === $tasks()
    );
    $t->check(
        "$label: one denied audit row " . json_encode($rows),
        1 === count($rows) && 'modeldeploy.refused' === $rows[0]['alType'] && 'denied' === $rows[0]['alOutcome']
    );
}

// The firmware names host 911. The address is unknown.
$serial = ['sysserial' => 'SERIAL-911-XYZ'];
$other = ['sysserial' => 'SERIAL-OTHER-77'];
$setting('FOG_HOST_IDENTIFY_SMBIOS', 'log');
$out = $menu($serial);
$t->check('log mode, the firmware names a registered host: refused' . $tail($out), $isRegistered($out));
$out = $menu($other);
$t->check('log mode, a serial of no host: allowed' . $tail($out), $started($out));
$setting('FOG_HOST_IDENTIFY_SMBIOS', 'off');
$out = $menu($serial);
$t->check('off, the same serial is not read: allowed' . $tail($out), $started($out));

// A shared adapter: the address is on host 911, the serial is another's.
foreach (['register' => ['0', '0'], 'log' => ['0', '1']] as $mode => list($pend, $ignore)) {
    $addMac(911, $extra, $pend, $ignore);
    $setting('FOG_HOST_IDENTIFY_SMBIOS', $mode);
    $out = $menu($other + ['mac0' => $extra]);
    $t->check("$mode mode, a shared adapter with a serial clash: gets the deploy" . $tail($out), $started($out));
    $out = $menu($serial + ['mac0' => $extra]);
    $t->check("$mode mode, the same address and the host's serial: refused" . $tail($out), $isRegistered($out));
    $setting('FOG_HOST_IDENTIFY_SMBIOS', 'off');
    $out = $menu($other + ['mac0' => $extra]);
    $t->check("$mode address with off, no serial is read: refused" . $tail($out), $isRegistered($out));
    $dropMac($extra);
}

// --- A task that cannot be saved ---------------------------------------------
$pdo->exec(
    "CREATE TRIGGER `dm_no_task` BEFORE INSERT ON `tasks` FOR EACH ROW "
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no task'"
);
$out = $menu();
$rows = $audit();
$t->check(
    'no token: no kernel line for the image and a refusal sentence' . $tail($out),
    false === strpos($out, 'img=alpha') && false !== strpos($out, 'The deploy task could not be saved.')
);
$t->check(
    'no token: one denied audit row ' . json_encode($rows),
    1 === count($rows) && 'modeldeploy.refused' === $rows[0]['alType'] && 'denied' === $rows[0]['alOutcome']
);
$out = $menu([], '--false');
$t->check(
    'another caller of falseTasking() still boots without a token' . $tail($out),
    false !== strpos($out, 'img=alpha') && false === strpos($out, 'fogtoken=')
);
$pdo->exec('DROP TRIGGER `dm_no_task`');
$out = $menu();
$t->check('control: the same request starts with the trigger gone' . $tail($out), $started($out));

// --- A WIM image (#3576) -------------------------------------------------------
$pdo->exec("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageID` = 950");
foreach (['an unregistered' => [], 'a pending' => $pending] as $who => $posted) {
    $out = $menu($posted);
    $rows = $audit();
    $t->check(
        "a WIM image, $who machine: refused with no task and no token" . $tail($out),
        [] === $tasks() && false !== strpos($out, 'echo A WIM task needs a registered host.')
        && false === strpos($out, 'fogtoken') && false === strpos($out, '/ipxe/wimboot')
    );
    $t->check(
        "a WIM image, $who machine: one denied audit row with the reason " . json_encode($rows),
        1 === count($rows) && 'modeldeploy.refused' === $rows[0]['alType'] && 'denied' === $rows[0]['alOutcome']
        && false !== strpos($rows[0]['alText'], 'A WIM task needs a registered host.')
    );
}
$pdo->exec("UPDATE `images` SET `imageEngine` = 'partclone' WHERE `imageID` = 950");

// --- A two-image pick behind a password --------------------------------------
$pdo->exec("INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`) VALUES (71, " . $pdo->quote(password_hash('pw', PASSWORD_DEFAULT)) . ')');
$out = $menu($two + ['imageID' => '951', 'menupass71' => 'wrong']);
$t->check('a pick with a wrong menu password: no task' . $tail($out), [] === $tasks());
$out = $menu($two + ['imageID' => '951', 'menupass71' => 'pw']);
$t->check('a pick with the right menu password starts it' . $tail($out), $started($out));
$pdo->exec('DELETE FROM `pxeMenuPasswords`');

// --- The last enabled image goes after the menu is drawn ----------------------
$pdo->exec("UPDATE `images` SET `imageEnabled` = '0'");
$out = $menu();
$rows = $audit();
$t->check(
    'no enabled image at all: that sentence, not "must be registered"' . $tail($out),
    false !== strpos($out, 'No hardware model has an enabled image.')
    && false === strpos($out, 'must be registered') && [] === $tasks()
);
$t->check(
    'no enabled image at all: one denied audit row ' . json_encode($rows),
    1 === count($rows) && 'modeldeploy.refused' === $rows[0]['alType'] && 'denied' === $rows[0]['alOutcome']
);
$out = $menu($registered);
$t->check('no enabled image, a registered host: still the registered refusal' . $tail($out), $isRegistered($out));
$pdo->exec("UPDATE `images` SET `imageEnabled` = '1' WHERE `imageID` <> 952");
$out = $menu();
$t->check('control: an enabled image again: allowed' . $tail($out), $started($out));

// --- Shut down after deploy ---------------------------------------------------
// The flag of the model reaches the task and the kernel line. It is a task
// flag and not a forced one, so an administrator can still change it.
$powersOff = static function ($out) {
    return 1 === preg_match('/[ \t]shutdown=1(?=\s|$)/', $out);
};
$taskFlag = static function () use ($pdo) {
    return (string)$pdo->query('SELECT `taskShutdown` FROM `tasks`')->fetchColumn();
};
// What FOS gets when it completes the task of this output.
$fosEnd = static function ($out) use ($child, $db) {
    preg_match('/fogtoken=([0-9a-f]{64})/', $out, $found);
    preg_match('/[ \t]mac=([0-9a-f:]{17})/', $out, $mac);
    return $child(['--fos', $db, $mac[1] ?? '', $found[1] ?? '']);
};
$pdo->exec('UPDATE `hardwareModels` SET `hwmShutdown` = 1 WHERE `hwmID` IN (1, 2)');
$out = $menu();
$t->check('flag on: the task starts' . $tail($out), $started($out));
$t->check('flag on: the kernel line has shutdown=1' . $tail($out), $powersOff($out));
$t->check('flag on: the flag is not a forced one' . $tail($out), false === strpos($out, 'shutdownforced'));
$t->check('flag on: the task has the flag, got "' . $taskFlag() . '"', '1' === $taskFlag());
$fos = $fosEnd($out);
$t->check('flag on: the completion answers X-FOG-Shutdown 1' . $tail($fos), false !== strpos($fos, 'HEADERS={"X-FOG-Shutdown":"1"}'));
$out = $menu($two + ['imageID' => '951']);
$t->check(
    'flag on, after the choice of an image: line and task' . $tail($out),
    $started($out) && $powersOff($out) && '1' === $taskFlag()
);
foreach (['--quick' => 'Quick Image', '--pin' => 'a boot PIN'] as $mode => $label) {
    // $drawn: the request draws the menu and does not itself deploy by model.
    $out = $menu($drawn, $mode);
    $t->check(
        "flag on: $label does not shut down" . $tail($out),
        $started($out) && !$powersOff($out) && '' === $taskFlag()
    );
}
$pdo->exec('UPDATE `hardwareModels` SET `hwmShutdown` = 0');
$out = $menu();
$t->check('flag off: no shutdown=1' . $tail($out), $started($out) && !$powersOff($out));
$t->check('flag off: the task has no flag, got "' . $taskFlag() . '"', '' === $taskFlag());
$fos = $fosEnd($out);
$t->check('flag off: the completion sends no header' . $tail($fos), false !== strpos($fos, 'HEADERS=[]'));

// --- The network driver of iPXE (#4477) -----------------------------------------
// The first request of a boot leaves the task of a registered host as it is.
$baseDir = sys_get_temp_dir() . '/fog-deploy-model-base-' . getmypid();
mkdir($baseDir);
file_put_contents($baseDir . '/.fognetwork', "NET_boot_uefi64='snponly.efi'\n");
putenv('DM_BASE_DIR=' . $baseDir);
$pdo->exec('UPDATE `hardwareModels` SET `hwmIpxeDriver` = 1 WHERE `hwmID` = 1');
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 1 WHERE `hostID` = 911');
$pdo->exec('DELETE FROM `tasks`');
$pdo->exec(
    'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskImageID`, `taskStateID`, `taskTypeID`, `taskNFSGroupID`, `taskNFSMemberID`) '
    . "VALUES (980, 'queued', 911, 950, 1, 1, 960, 961)"
);
$taskRow = static function () use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `tasks`')->fetchAll(\PDO::FETCH_ASSOC));
};
$before = $taskRow();
$first = $registered + $drawn + ['platform' => 'efi', 'arch' => 'x86_64', 'buildarch' => 'x86_64'];
$out = $child(['--menu', $db, dmForm($first + ['netchip' => 'SNP'])]);
$t->check(
    'the first request loads ipxe.efi and starts no task' . $tail($out),
    0 === strpos($out, "#!ipxe\necho A message about a missing image CMDLINE is normal here.\nimgfree <CMDLINE> && goto fognetdriver ||\n")
    && false !== strpos($out, "\nchain --autofree tftp://\${next-server}/ipxe.efi fog-netdriver ||\n")
    && false === strpos($out, "\nkernel ")
);
$t->check('the first request leaves the task as it is, got ' . $taskRow(), $before === $taskRow());
$out = $child(['--menu', $db, dmForm($first)]);
$t->check('control: the next request boots the task' . $tail($out), false !== strpos($out, "\nkernel "));
$t->check('control: and changes its row', $before !== $taskRow());
$pdo->exec('DELETE FROM `tasks`');
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = NULL WHERE `hostID` = 911');
$pdo->exec('UPDATE `hardwareModels` SET `hwmIpxeDriver` = 0');
putenv('DM_BASE_DIR');
unlink($baseDir . '/.fognetwork');
// FOG makes this one at its boot.
@rmdir($baseDir . '/sessions');
rmdir($baseDir);

// --- STEP ----------------------------------------------------------------------
$row = static function ($name) use ($pdo) {
    $q = $pdo->prepare('SELECT `pxeID`, `pxeParentID`, `pxeSubmenu` FROM `pxeMenu` WHERE `pxeName` = ?');
    $q->execute([$name]);
    return $q->fetchAll(\PDO::FETCH_ASSOC);
};
/**
 * Seeds one menu layout, drops the image table and runs the step.
 *
 * @param array $rows [id, name, parent id or null, submenu 0 or 1]
 *
 * @return string the child's output
 */
$step = static function (array $rows) use ($pdo, $child, $db) {
    $pdo->exec('DELETE FROM `pxeMenu`');
    $pdo->exec('DROP TABLE IF EXISTS `hardwareModelImageAssoc`');
    $add = $pdo->prepare(
        'INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeRegOnly`, `pxeParentID`, `pxeSubmenu`, `pxeKeySequence`) '
        . "VALUES (?, ?, 'd', 2, ?, ?, '')"
    );
    foreach ($rows as $r) {
        $add->execute($r);
    }
    return $child(['--step', $db]);
};
foreach (
    [
        'the stock layout' => [
            [[70, 'fog.menu.imaging', null, 1], [72, 'fog.deployimage', 70, 0]],
            70,
        ],
        'the stock submenu, Deploy Image moved elsewhere' => [
            [[70, 'fog.menu.imaging', null, 1], [73, 'custom', null, 1], [72, 'fog.deployimage', 73, 0]],
            70,
        ],
        'no Imaging submenu, Deploy Image in another submenu' => [
            [[73, 'custom', null, 1], [72, 'fog.deployimage', 73, 0]],
            73,
        ],
        'no Imaging submenu, Deploy Image on top' => [
            [[72, 'fog.deployimage', null, 0]],
            null,
        ],
        'no Imaging submenu and no Deploy Image' => [
            [[74, 'fog.local', null, 0]],
            null,
        ],
    ] as $layout => list($rows, $want)
) {
    $out = $step($rows);
    $t->check("$layout: the step runs" . $tail($out), false !== strpos($out, 'STEP-DONE'));
    $made = $row('fog.deploymodel');
    $parent = $made ? (int)$made[0]['pxeParentID'] : 0;
    $t->check("$layout: one entry, never at the top level " . json_encode($made), 1 === count($made) && $parent > 0);
    $q = $pdo->query('SELECT `pxeName`, `pxeSubmenu`, `pxeParentID` FROM `pxeMenu` WHERE `pxeID` = ' . $parent);
    $holder = $q->fetch(\PDO::FETCH_ASSOC);
    if (null === $want) {
        $t->check(
            "$layout: the stock Imaging submenu is made and holds only this entry " . json_encode($holder),
            $holder && 'fog.menu.imaging' === $holder['pxeName'] && 1 === (int)$holder['pxeSubmenu']
            && null === $holder['pxeParentID']
            && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `pxeMenu` WHERE `pxeParentID` = ' . $parent)->fetchColumn()
        );
        foreach ($rows as $r) {
            $now = $row($r[1]);
            $t->check("$layout: {$r[1]} did not move", $now && (int)$r[2] === (int)$now[0]['pxeParentID']);
        }
    } else {
        $t->check("$layout: it is in submenu $want, got $parent", $want === $parent);
    }
    $t->check(
        "$layout: the table is made",
        0 === (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelImageAssoc`')->fetchColumn()
    );
}
$pdo->exec("DELETE FROM `pxeMenu` WHERE `pxeName` = 'fog.deploymodel'");
$out = $child(['--updater', $db]);
$t->check(
    'the updater has recorded the step, so a deleted entry stays deleted' . $tail($out),
    false !== strpos($out, 'STEP-DONE') && [] === $row('fog.deploymodel')
);
// The table is there, as after a reconcile, and the step has not run.
$out = $child(['--step', $db]);
$t->check(
    'a step run with the table already made still writes the entry ' . json_encode($row('fog.deploymodel')) . $tail($out),
    false !== strpos($out, 'STEP-DONE') && 1 === count($row('fog.deploymodel'))
);

// --- WRITES: the router --------------------------------------------------------
// The last step run made the table again, with its keys (group 29).
$pdo->exec('DELETE FROM `hardwareModelImageAssoc`');
$call = static function ($method, $path, $body = null, array $env = []) use ($db) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        $env
    );
    $r['json'] = json_decode($r['body'], true);
    return $r;
};
$ok = static function ($r) {
    return $r['status'] >= 200 && $r['status'] < 300;
};
$links = static function ($modelID = null) use ($pdo) {
    return (int)$pdo->query(
        'SELECT COUNT(*) FROM `hardwareModelImageAssoc`'
        . (null === $modelID ? '' : ' WHERE `hmiaModelID` = ' . (int)$modelID)
    )->fetchColumn();
};
$class = 'hardwaremodelimageassociation';
$both = ['SNAP_PERMS' => 'image.view,image.create,image.edit,image.delete,'
    . 'hardwaremodel.view,hardwaremodel.edit,hardwaremodel.delete'];
$bounded = $both + ['SNAP_BOUND_HOSTS' => '911'];

$r = $call('POST', $class, ['modelID' => 1, 'imageID' => 950], $both);
$t->check('both edit rights, unbounded: create, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r) && 1 === $links(1));
$r = $call('POST', $class, ['modelID' => 1, 'imageID' => 950], $both);
$t->check('the same model and image twice is 409, got ' . $r['status'], 409 === $r['status'] && 1 === $links(1));
foreach (['modelID' => 'abc', 'imageID' => '95.5'] as $field => $bad) {
    $r = $call('POST', $class, [$field => $bad] + ['modelID' => 1, 'imageID' => 951], $both);
    $t->check("a $field of $bad is 400 and writes nothing, got " . $r['status'], 400 === $r['status'] && 1 === $links(1));
}
$id = (int)$pdo->query('SELECT `hmiaID` FROM `hardwareModelImageAssoc`')->fetchColumn();
$imageOf = static function () use ($pdo, &$id) {
    return (int)$pdo->query('SELECT `hmiaImageID` FROM `hardwareModelImageAssoc` WHERE `hmiaID` = ' . $id)->fetchColumn();
};
foreach (
    [
        'no hardwaremodel.edit' => ['SNAP_PERMS' => 'image.view,image.create,image.edit,image.delete,hardwaremodel.view'],
        'no image.edit' => ['SNAP_PERMS' => 'image.view,image.create,image.delete,hardwaremodel.view,hardwaremodel.edit'],
        'a bounded caller' => $bounded,
    ] as $label => $env
) {
    $r = $call('POST', $class, ['modelID' => 1, 'imageID' => 951], $env);
    $t->check("$label: create is 403, got " . $r['status'], 403 === $r['status'] && 1 === $links(1));
    $r = $call('PUT', "$class/$id", ['imageID' => 951], $env);
    $t->check("$label: edit is 403, got " . $r['status'], 403 === $r['status'] && 950 === $imageOf());
    $r = $call('PUT', "$class/join", ['ids' => [$id], 'imageID' => 951], $env);
    $t->check("$label: join is 403, got " . $r['status'], 403 === $r['status'] && 950 === $imageOf());
    $r = $call('DELETE', "$class/$id", null, $env);
    $t->check("$label: delete is 403, got " . $r['status'], 403 === $r['status'] && 1 === $links(1));
}
$r = $call('DELETE', 'hardwaremodel/1', null, $bounded);
$t->check(
    'a bounded caller cannot delete a model that holds images, got ' . $r['status'],
    403 === $r['status'] && 1 === $links(1)
);
$r = $call('DELETE', 'hardwaremodel/6', null, $bounded);
$t->check('a bounded caller still deletes a model with no image, got ' . $r['status'], $ok($r));
$r = $call('DELETE', "$class/$id", null, $both);
$t->check('an allowed caller deletes by id, got ' . $r['status'], $ok($r) && 0 === $links(1));

$pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES (500, 'b')");

$held = static function ($table, $where) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table` WHERE $where")->fetchColumn();
};

// --- A rule or an alias widens what a model reaches -----------------------------
// Model 30 holds an image, 31 nothing, 32 a bundle. Manufacturer 2 has a rule
// on 31 only, manufacturer 3 on 30.
foreach ([
    "INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (30, 'Holds'), (31, 'Bare'), (32, 'Grants')",
    "INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (30, 950)",
    "INSERT INTO `hardwareModelBundleAssoc` (`hmbaModelID`, `hmbaBundleID`) VALUES (32, 500)",
    "INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (2, 'plain'), (3, 'holder')",
    "INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES "
        . "(3000, 31, 2, 'sysproduct', 'exact', 'BARE'), (3001, 30, 3, 'sysproduct', 'exact', 'HOLDS')",
] as $sql) {
    $pdo->exec($sql);
}
$fullEnv = [
    'SNAP_PERMS' => $both['SNAP_PERMS'] . ',image.create,hardwaremodel.create,hardwaremodel.view,'
    . 'bundle.view,bundle.create,bundle.edit'
];
$writer = $fullEnv;
$writerBound = $writer + ['SNAP_BOUND_HOSTS' => '911'];
$rule = static function ($model, $pattern) {
    return [
        'modelID' => $model, 'manufacturerID' => 2, 'source' => 'sysproduct',
        'mode' => 'exact', 'pattern' => $pattern
    ];
};
$ruleCount = static function () use ($held) {
    return $held('hardwareModelRules', '1');
};
$before = $ruleCount();
$r = $call('POST', 'hardwaremodelrule', $rule(30, 'aaaa'), $writerBound);
$t->check('bounded: a rule of a model with images is 403, got ' . $r['status'], 403 === $r['status'] && $before === $ruleCount());
$r = $call('POST', 'hardwaremodelrule', $rule('30.6', 'aaaa'), $writerBound);
$t->check('a model id that is not a whole number is 400, got ' . $r['status'], 400 === $r['status'] && $before === $ruleCount());
$r = $call('PUT', 'hardwaremodelrule/3000', ['modelID' => 30], $writerBound);
$t->check('bounded: moving a rule to it is 403, got ' . $r['status'], 403 === $r['status'] && 1 === $held('hardwareModelRules', 'hwrID = 3000 AND hwrModelID = 31'));
$r = $call('PUT', 'hardwaremodelrule/join', ['ids' => [3000], 'modelID' => 30], $writerBound);
$t->check('bounded: a join edit to it is 403, got ' . $r['status'], 403 === $r['status'] && 1 === $held('hardwareModelRules', 'hwrID = 3000 AND hwrModelID = 31'));
$r = $call('POST', 'hardwaremodelrule', $rule(31, 'bbbb'), $writerBound);
$t->check('bounded: a rule of a model with nothing is allowed, got ' . $r['status'], $ok($r));
$r = $call('POST', 'hardwaremodelrule', $rule(30, 'aaaa'), $writer);
$t->check('an allowed caller makes the rule, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$noBundle = ['SNAP_PERMS' => 'hardwaremodel.view,hardwaremodel.create,hardwaremodel.edit,image.edit,bundle.view'];
$r = $call('POST', 'hardwaremodelrule', $rule(32, 'cccc'), $noBundle);
$t->check('no bundle.edit: a rule of a model with a bundle is 403, got ' . $r['status'], 403 === $r['status']);
$r = $call('POST', 'hardwaremodelrule', $rule(32, 'cccc'), $writerBound);
$t->check('bounded: a rule of a model with a bundle is 403, got ' . $r['status'], 403 === $r['status']);
$r = $call('POST', 'hardwaremodelrule', $rule(32, 'cccc'), $writer);
$t->check('with bundle.edit the rule is made, got ' . $r['status'], $ok($r));

$aliases = static function () use ($held) {
    return $held('hardwareManufacturerAliases', '1');
};
$before = $aliases();
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => 3, 'alias' => 'h-two'], $writerBound);
$t->check('bounded: an alias of its manufacturer is 403, got ' . $r['status'], 403 === $r['status'] && $before === $aliases());
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => 2, 'alias' => 'p-two'], $writerBound);
$t->check('bounded: manufacturer 2 now has rules on models 30 and 32, so its alias is 403, got ' . $r['status'], 403 === $r['status']);
$pdo->exec('DELETE FROM `hardwareModelRules` WHERE `hwrModelID` IN (30, 32) AND `hwrManufacturerID` = 2');
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => 2, 'alias' => 'p-two'], $writerBound);
$t->check('bounded: with only bare models it is allowed, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$aliasID = (int)$pdo->query("SELECT `hwaID` FROM `hardwareManufacturerAliases` WHERE `hwaManufacturerID` = 2")->fetchColumn();
$r = $call('PUT', "hardwaremanufactureralias/$aliasID", ['manufacturerID' => 3], $writerBound);
$t->check('bounded: moving an alias is 403, got ' . $r['status'], 403 === $r['status'] && 1 === $held('hardwareManufacturerAliases', "hwaID = $aliasID AND hwaManufacturerID = 2"));
$r = $call('PUT', 'hardwaremanufactureralias/join', ['ids' => [$aliasID], 'manufacturerID' => 3], $writerBound);
$t->check('bounded: a join edit of an alias is 403, got ' . $r['status'], 403 === $r['status'] && 1 === $held('hardwareManufacturerAliases', "hwaID = $aliasID AND hwaManufacturerID = 2"));
$r = $call('POST', 'hardwaremanufactureralias', ['manufacturerID' => 3, 'alias' => 'h-two'], $writer);
$t->check('an allowed caller makes the alias, got ' . $r['status'], $ok($r));
// A rename widens the rules in the same way.
$named = static function ($name) use ($held) {
    return 1 === $held('hardwareManufacturers', "hwfID = 3 AND BINARY hwfName = '$name'");
};
$r = $call('PUT', 'hardwaremanufacturer/3', ['name' => 'renamed'], $writerBound);
$t->check('bounded: a rename of the manufacturer is 403, got ' . $r['status'], 403 === $r['status'] && $named('holder'));
$r = $call('PUT', 'hardwaremanufacturer/join', ['ids' => [3], 'name' => 'renamed'], $writerBound);
$t->check('bounded: a join rename is 403, got ' . $r['status'], 403 === $r['status'] && $named('holder'));
$r = $call('PUT', 'hardwaremanufacturer/3', ['name' => 'Holder'], $writerBound);
$t->check('bounded: a change of case only is allowed, got ' . $r['status'], $ok($r) && $named('Holder'));
$r = $call('POST', 'hardwaremanufacturer', ['name' => 'brand new'], $writerBound);
$t->check('bounded: a new manufacturer is allowed, got ' . $r['status'], $ok($r));
$r = $call('PUT', 'hardwaremanufacturer/3', ['name' => 'holder'], $writer);
$t->check('an allowed caller renames it, got ' . $r['status'], $ok($r) && $named('holder'));

// --- A rule of any manufacturer takes the same checks -----------------------------
$anyRules = static function ($model) use ($held) {
    return $held('hardwareModelRules', 'hwrModelID = ' . (int)$model . ' AND hwrManufacturerID IS NULL');
};
foreach (['0' => 0, 'null' => null] as $label => $none) {
    $r = $call('POST', 'hardwaremodelrule', ['manufacturerID' => $none] + $rule(30, 'any30'), $writerBound);
    $t->check("bounded: a rule of any ($label) of a model with images is 403, got " . $r['status'], 403 === $r['status'] && 0 === $anyRules(30));
    $r = $call('POST', 'hardwaremodelrule', ['manufacturerID' => $none] + $rule(32, 'any32'), $noBundle);
    $t->check("no bundle.edit: a rule of any ($label) of a model with a bundle is 403, got " . $r['status'], 403 === $r['status'] && 0 === $anyRules(32));
    // Rule 3001 is a rule of manufacturer 3 on model 30, which holds an image.
    $r = $call('PUT', 'hardwaremodelrule/3001', ['manufacturerID' => $none], $writerBound);
    $t->check("bounded: an edit of its rule to any ($label) is 403, got " . $r['status'], 403 === $r['status'] && 0 === $anyRules(30));
    $r = $call('PUT', 'hardwaremodelrule/join', ['ids' => [3001], 'manufacturerID' => $none], $writerBound);
    $t->check("bounded: a join edit of its rule to any ($label) is 403, got " . $r['status'], 403 === $r['status'] && 0 === $anyRules(30));
    // An edit ignores a null, so only 0 makes it a rule of any.
    $r = $call('PUT', 'hardwaremodelrule/3001', ['manufacturerID' => $none], $writer);
    $t->check(
        'an allowed caller ' . (null === $none ? 'changes nothing' : 'makes it a rule of any') . " ($label), got "
            . $r['status'] . ' ' . substr($r['body'], 0, 200),
        $ok($r) && (null === $none ? 0 : 1) === $anyRules(30)
    );
    $pdo->exec('UPDATE `hardwareModelRules` SET `hwrManufacturerID` = 3 WHERE `hwrID` = 3001');
}
$r = $call('POST', 'hardwaremodelrule', ['manufacturerID' => 0] + $rule(31, 'any31'), $writerBound);
$t->check('bounded: a rule of any of a model with nothing is allowed, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r) && 1 === $anyRules(31));
// Model 31 now has a rule of any manufacturer, so what is added to it goes to
// every machine with that string.
$grants = 'hardwaremodelbundleassociation';
$bundles = static function () use ($held) {
    return $held('hardwareModelBundleAssoc', 'hmbaModelID = 31');
};
$r = $call('POST', $class, ['modelID' => 31, 'imageID' => 950], $writerBound);
$t->check('bounded: an image for a model with a rule of any is 403, got ' . $r['status'], 403 === $r['status'] && 0 === $links(31));
$r = $call('POST', $grants, ['modelID' => 31, 'bundleID' => 500], $writerBound);
$t->check('bounded: a bundle for a model with a rule of any is 403, got ' . $r['status'], 403 === $r['status'] && 0 === $bundles());
$r = $call('POST', $class, ['modelID' => 31, 'imageID' => 950], $writer);
$t->check('an allowed caller adds the image, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r) && 1 === $links(31));
$r = $call('POST', $grants, ['modelID' => 31, 'bundleID' => 500], $writer);
$t->check('an allowed caller adds the bundle, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r) && 1 === $bundles());
$pdo->exec('DELETE FROM `hardwareModelImageAssoc`');
$pdo->exec('DELETE FROM `hardwareModelBundleAssoc`');

// A delete of a model or an image removes the rows, also on a server that
// could not add the keys.
foreach (['hmiaModelID', 'hmiaImageID'] as $column) {
    $pdo->exec('ALTER TABLE `hardwareModelImageAssoc` DROP FOREIGN KEY `fk_hardwareModelImageAssoc_' . $column . '`');
}
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (1, 953), (2, 950), (2, 951)');
$r = $call('DELETE', 'image/953', null, $both);
$t->check('deleting an image removes it from its models, got ' . $r['status'], $ok($r) && 0 === $links(1) && 2 === $links(2));
$r = $call('DELETE', 'hardwaremodel/2', null, $both);
$t->check('deleting a model removes its images, got ' . $r['status'], $ok($r) && 0 === $links());

// --- WRITES: the page subs of the Images tab -----------------------------------
efdBind($pdo, $db);
FogTestHarness::setStatic('Authorization', '_registry', null);

/** The hardware model page with the stubs of tests/lib/edit-field-db.php. */
class DeployModelPage extends \FOG\Pages\HardwareModelManagement
{
    use EfdPageStub;
}

/** A HookManager that answers API_SCOPE_IDS for hosts: a bounded caller. */
class DeployModelBoundHooks extends \FOG\Base\HookManager
{
    public function processEvent($event, $arguments = [])
    {
        if ('API_SCOPE_IDS' === $event && 'host' === $arguments['classname']) {
            $arguments['ids'] = [911];
            return;
        }
        parent::processEvent($event, $arguments);
    }
}

$page = static function ($method, array $post, array $perms, $bound = false, $id = 5) {
    efdRequest('hardwaremodel', '', $post);
    $GLOBALS['sub'] = strtolower(preg_replace('/Post$/', '', $method));
    $GLOBALS['id'] = $id;
    $GLOBALS['filter_input_array_fixture']['remitems'] = $post['remitems'] ?? null;
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    FogTestHarness::setStatic('FOGBase', 'HookManager', $bound ? new DeployModelBoundHooks() : new \FOG\Base\HookManager());
    $p = new DeployModelPage();
    try {
        ob_start();
        $p->$method();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();
        return [$sent->status, $sent->body];
    }
    return [0, []];
};
$full = ['image.view', 'image.edit', 'hardwaremodel.view', 'hardwaremodel.edit'];
$good = ['modelID' => 5, 'imageID' => 950];
list($status, $body) = $page('addimagePost', $good, $full);
$t->check('page: an allowed caller adds an image: 201, got ' . $status . ' ' . json_encode($body), 201 === $status && 1 === $links(5));
list($status, $body) = $page('addimagePost', $good, $full);
$t->check(
    'page: the same image again is 409 in words, got ' . $status . ' ' . json_encode($body),
    409 === $status && 1 === $links(5) && false !== strpos((string)($body['error'] ?? ''), 'already has this image')
);
foreach (['an unknown model' => ['modelID' => 9999, 'imageID' => 951], 'an unknown image' => ['modelID' => 5, 'imageID' => 9999]] as $label => $post) {
    list($status) = $page('addimagePost', $post, $full);
    $t->check("page: $label is 404, got $status", 404 === $status && 1 === $links(5));
}
list($status) = $page('addimagePost', ['modelID' => 5, 'imageID' => 'abc'], $full);
$t->check('page: an id that is not a whole number is 400, got ' . $status, 400 === $status);
$gid = (int)$pdo->query('SELECT `hmiaID` FROM `hardwareModelImageAssoc` WHERE `hmiaModelID` = 5')->fetchColumn();
foreach (
    [
        'a bounded caller' => [$full, true],
        'no image.edit' => [['image.view', 'hardwaremodel.view', 'hardwaremodel.edit'], false],
        'no hardwaremodel.edit' => [['image.view', 'image.edit', 'hardwaremodel.view'], false],
    ] as $label => list($perms, $bound)
) {
    list($status) = $page('addimagePost', ['modelID' => 5, 'imageID' => 951], $perms, $bound);
    $t->check("page: $label cannot add: 403, got $status", 403 === $status && 1 === $links(5));
    list($status) = $page('deleteimagePost', ['remitems' => [$gid]], $perms, $bound);
    $t->check("page: $label cannot remove: 403, got $status", 403 === $status && 1 === $links(5));
}
list($status, $body) = $page('getImageList', [], $full);
$t->check('page: the list answers the image, got ' . $status . ' ' . json_encode($body), 200 === $status && 1 === count($body['data'] ?? []));
list($status) = $page('getImageList', [], ['hardwaremodel.view']);
$t->check('page: the list needs image.view: 403, got ' . $status, 403 === $status);
list($status) = $page('deleteimagePost', ['remitems' => [999999]], $full);
$t->check('page: removing a row the model does not have is 404, got ' . $status, 404 === $status && 1 === $links(5));
list($status) = $page('deleteimagePost', ['remitems' => [$gid]], $full);
$t->check('page: an allowed caller removes the image: 200, got ' . $status, 200 === $status && 0 === $links(5));

// Shut down after deploy: the create form and the General tab. An unchecked
// box posts nothing.
$save = static function ($method, $tab, array $post, $id) {
    efdRequest('hardwaremodel', $tab, $post);
    $GLOBALS['id'] = $id;
    // A create names no model: id 0 would answer "not found" and exit.
    if (null === $id) {
        unset($GLOBALS['id']);
    }
    $GLOBALS['sub'] = 'addPost' === $method ? 'add' : 'edit';
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    $p = new DeployModelPage();
    try {
        ob_start();
        $p->$method();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();
        return [$sent->status, $sent->body];
    }
    return [0, []];
};
$saved = static function ($name, $column) use ($pdo) {
    $q = $pdo->prepare("SELECT `$column` FROM `hardwareModels` WHERE `hwmName` = ?");
    $q->execute([$name]);
    $value = $q->fetchColumn();
    return false === $value ? null : (int)$value;
};
// The network driver of iPXE (#4477) is a box of the same kind.
foreach (['shutdown' => 'hwmShutdown', 'ipxeDriver' => 'hwmIpxeDriver'] as $field => $column) {
    foreach (['ticked' => [[$field => ''], 1], 'not ticked' => [[], 0]] as $label => list($box, $want)) {
        list($status, $body) = $save('addPost', '', ['hardwaremodel' => "New $label", 'description' => ''] + $box, null);
        $t->check(
            "page: a create with $field $label stores $want, got " . json_encode([$status, $body, $saved("New $label", $column)]),
            201 === $status && $want === $saved("New $label", $column)
        );
    }
    $newID = (int)$pdo->query("SELECT `hwmID` FROM `hardwareModels` WHERE `hwmName` = 'New not ticked'")->fetchColumn();
    foreach (['ticked' => [[$field => 'on'], 1], 'unticked' => [[], 0]] as $label => list($box, $want)) {
        list($status, $body) = $save(
            'editPost',
            'hardwaremodel-general',
            ['hardwaremodel' => 'New not ticked', 'description' => ''] + $box,
            $newID
        );
        $t->check(
            "page: the General tab with $field $label stores $want, got "
            . json_encode([$status, $body, $saved('New not ticked', $column)]),
            202 === $status && $want === $saved('New not ticked', $column)
        );
    }
    $pdo->exec("DELETE FROM `hardwareModels` WHERE `hwmName` LIKE 'New %'");
}

// --- WRITES: the rule and alias page subs -------------------------------------
/** The manufacturer page with the same stubs. */
class DeployModelMakerPage extends \FOG\Pages\HardwareManufacturerManagement
{
    use EfdPageStub;
}
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (30, 950)');
$perms = ['image.edit', 'hardwaremodel.view', 'hardwaremodel.create', 'hardwaremodel.edit', 'bundle.edit',
    'hardwaremanufacturer.view', 'hardwaremanufacturer.create', 'hardwaremanufacturer.edit'];
$post = ['modelID' => 30, 'manufacturerID' => 2, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'page'];
list($status, $body) = $page('addrulePost', $post, $perms, true);
$t->check('page: bounded cannot add a rule: 403, got ' . $status . ' ' . json_encode($body), 403 === $status && 0 === $held('hardwareModelRules', "hwrPattern = 'PAGE'"));
list($status, $body) = $page('addrulePost', $post, $perms);
$t->check('page: an allowed caller adds it: 201, got ' . $status . ' ' . json_encode($body), 201 === $status);
$anyPost = ['manufacturerID' => '0', 'pattern' => 'page any'] + $post;
list($status, $body) = $page('addrulePost', $anyPost, $perms, true);
$t->check('page: bounded cannot add a rule of any manufacturer: 403, got ' . $status . ' ' . json_encode($body), 403 === $status && 0 === $anyRules(30));
list($status, $body) = $page('addrulePost', $anyPost, $perms);
$t->check('page: an allowed caller adds it: 201, got ' . $status . ' ' . json_encode($body), 201 === $status && 1 === $anyRules(30));
// editrule (#3827): the page edits a rule of the model of its URL.
$ruleOf = static function ($pattern) use ($pdo) {
    $q = $pdo->prepare('SELECT `hwrID` FROM `hardwareModelRules` WHERE `hwrModelID` = 30 AND `hwrPattern` = ?');
    $q->execute([$pattern]);
    return (int)$q->fetchColumn();
};
$editPost = ['ruleID' => $ruleOf('PAGE'), 'pattern' => 'page edit'] + $post;
foreach (['its pattern' => $editPost, 'to any manufacturer' => ['manufacturerID' => '0'] + $editPost] as $label => $sent) {
    list($status, $body) = $page('editrulePost', $sent, $perms, true, 30);
    $t->check(
        "page: bounded cannot edit a rule of a model with an image ($label): 403, got $status " . json_encode($body),
        403 === $status && $editPost['ruleID'] === $ruleOf('PAGE') && 0 === $ruleOf('PAGE EDIT') && 1 === $anyRules(30)
    );
}
list($status) = $page('editrulePost', $editPost, array_values(array_diff($perms, ['image.edit'])), false, 30);
$t->check('page: a caller without image.edit cannot edit it: 403, got ' . $status, 403 === $status && 0 === $ruleOf('PAGE EDIT'));
list($status, $body) = $page('editrulePost', $editPost, $perms, false, 30);
$t->check('page: an allowed caller edits it: 200, got ' . $status . ' ' . json_encode($body), 200 === $status && $editPost['ruleID'] === $ruleOf('PAGE EDIT'));
// Model 31 has a rule of any manufacturer.
$t->check('setup: model 31 has a rule of any manufacturer and no image', 1 === $anyRules(31) && 0 === $links(31));
list($status) = $page('addimagePost', ['modelID' => 31, 'imageID' => 950], $full, true);
$t->check("page: bounded cannot add an image to a model with a rule of any: 403, got $status", 403 === $status && 0 === $links(31));
list($status) = $page('addbundlePost', ['modelID' => 31, 'bundleID' => 500], array_merge($full, ['bundle.view', 'bundle.edit']), true);
$t->check("page: bounded cannot add a bundle to it: 403, got $status", 403 === $status && 0 === $bundles());
$maker = static function (array $post, array $perms, $bound) {
    efdRequest('hardwaremanufacturer', '', $post);
    $GLOBALS['sub'] = 'addalias';
    $GLOBALS['id'] = 3;
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    FogTestHarness::setStatic('FOGBase', 'HookManager', $bound ? new DeployModelBoundHooks() : new \FOG\Base\HookManager());
    $p = new DeployModelMakerPage();
    try {
        ob_start();
        $p->addaliasPost();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();
        return [$sent->status, $sent->body];
    }
    return [0, []];
};
list($status, $body) = $maker(['alias' => 'page-alias'], $perms, true);
$t->check('page: bounded cannot add an alias: 403, got ' . $status . ' ' . json_encode($body), 403 === $status && 0 === $held('hardwareManufacturerAliases', "hwaAlias = 'PAGE-ALIAS'"));
list($status, $body) = $maker(['alias' => 'page-alias'], $perms, false);
$t->check('page: an allowed caller adds the alias: 201, got ' . $status . ' ' . json_encode($body), 201 === $status);

// The General tab of the same page renames the manufacturer.
$rename = static function (array $perms, $bound) {
    efdRequest('hardwaremanufacturer', '', ['hardwaremanufacturer' => 'page-renamed']);
    $GLOBALS['sub'] = 'edit';
    $GLOBALS['id'] = 3;
    $GLOBALS['tab'] = 'hardwaremanufacturer-general';
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    FogTestHarness::setStatic('FOGBase', 'HookManager', $bound ? new DeployModelBoundHooks() : new \FOG\Base\HookManager());
    $p = new DeployModelMakerPage();
    try {
        ob_start();
        $p->editPost();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();
        return [$sent->status, $sent->body];
    }
    return [0, []];
};
list($status, $body) = $rename($perms, true);
$t->check('page: bounded cannot rename it: 403, got ' . $status . ' ' . json_encode($body), 403 === $status && 0 === $held('hardwareManufacturers', "hwfName = 'page-renamed'"));
list($status, $body) = $rename($perms, false);
$t->check('page: an allowed caller renames it, got ' . $status . ' ' . json_encode($body), 1 === $held('hardwareManufacturers', "hwfName = 'page-renamed'"));

// --- WRITES: a restore of what a model holds --------------------------------
/** The Recently Deleted page with the same stubs. */
class DeployModelBinPage extends \FOG\Pages\RecycleBinManagement
{
    use EfdPageStub;
}
$restore = static function ($type, $objectID, array $perms, $bound) use ($pdo) {
    $doID = (int)$pdo->query(
        "SELECT `doID` FROM `deletedObjects` WHERE `doType` = '$type' AND `doObjectID` = " . (int)$objectID
    )->fetchColumn();
    efdRequest('recyclebin', '', ['remitems' => [$doID]]);
    $GLOBALS['sub'] = 'recyclebinrestore';
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    FogTestHarness::setStatic('FOGBase', 'HookManager', $bound ? new DeployModelBoundHooks() : new \FOG\Base\HookManager());
    $p = new DeployModelBinPage();
    // Set after the page is built, so only the sub sees a POST.
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = \FOG\Auth\CSRF::token();
    try {
        ob_start();
        $p->recyclebinrestorePost();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();
        unset($_SERVER['REQUEST_METHOD']);
        return ['status' => $sent->status, 'body' => (string)json_encode($sent->body)];
    }
    return ['status' => 0, 'body' => ''];
};
// The recycle bin keeps the rows of the keys that are installed.
$pdo->exec('DELETE FROM `hardwareModelImageAssoc`');
$pdo->exec('DELETE FROM `hardwareModelBundleAssoc`');
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $fk) {
    if (in_array($fk['child'], ['hardwareModelImageAssoc', 'hardwareModelBundleAssoc'], true)
        && in_array($fk['parent'], ['hardwareModels', 'images', 'bundles'], true)
    ) {
        $pdo->exec(
            'ALTER TABLE `' . $fk['child'] . '` ADD CONSTRAINT `fk_' . $fk['child'] . '_' . $fk['column'] . '` '
            . 'FOREIGN KEY (`' . $fk['column'] . '`) REFERENCES `' . $fk['parent'] . '` (`' . $fk['pcolumn'] . '`) '
            . 'ON DELETE ' . $fk['action']
        );
    }
}
$binPerms = [
    'image.view', 'image.create', 'image.edit', 'hardwaremodel.view', 'hardwaremodel.create',
    'hardwaremodel.edit', 'bundle.view', 'bundle.edit', 'recyclebin.view'
];
foreach (['a bounded caller' => true, 'an allowed caller' => false] as $who => $bound) {
    $back = 'an allowed caller' === $who ? 1 : 0;
    $pdo->exec("DELETE FROM `deletedObjects`");
    $pdo->exec("DELETE FROM `hardwareModels` WHERE `hwmID` = 20");
    $pdo->exec("DELETE FROM `images` WHERE `imageID` = 970");
    $pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (20, 'Restored')");
    $pdo->exec(
        "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) "
        . "VALUES (970, 'bin', 'bin', 1, 1, 1, '1')"
    );
    $pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (20, 970)');
    $pdo->exec('INSERT INTO `hardwareModelBundleAssoc` (`hmbaModelID`, `hmbaBundleID`) VALUES (20, 500)');

    $r = $call('DELETE', 'image/970', null, $fullEnv);
    $r = $restore('image', 970, $binPerms, $bound);
    $t->check(
        "$who restores an image, got {$r['status']} " . substr($r['body'], 0, 300),
        200 === $r['status'] && 1 === $held('images', 'imageID = 970')
        && $back === $held('hardwareModelImageAssoc', 'hmiaImageID = 970')
        && !$back === (false !== strpos($r['body'], 'Image #970 of hardware model #20 was not restored'))
    );
    if (!$back) {
        $pdo->exec('INSERT IGNORE INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (20, 970)');
    }
    $r = $call('DELETE', 'hardwaremodel/20', null, $fullEnv);
    $r = $restore('hardwaremodel', 20, $binPerms, $bound);
    $t->check(
        "$who restores a model, got {$r['status']} " . substr($r['body'], 0, 400),
        200 === $r['status'] && 1 === $held('hardwareModels', 'hwmID = 20')
        && $back === $held('hardwareModelImageAssoc', 'hmiaModelID = 20')
        && $back === $held('hardwareModelBundleAssoc', 'hmbaModelID = 20')
        && !$back === (false !== strpos($r['body'], 'Bundle #500 of hardware model #20 was not restored'))
    );
    $pdo->exec('DELETE FROM `hardwareModelImageAssoc`');
    $pdo->exec('DELETE FROM `hardwareModelBundleAssoc`');
}

// A restored rule of any manufacturer that a newer one repeats is left out: no
// unique key stops the pair. The rest of the model comes back.
$pdo->exec('DELETE FROM `hardwareModelRules`');
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $fk) {
    if ('hardwareModelRules' === $fk['child'] && 'hardwareModels' === $fk['parent']) {
        $pdo->exec(
            'ALTER TABLE `hardwareModelRules` ADD CONSTRAINT `fk_hardwareModelRules_hwrModelID` FOREIGN KEY (`' . $fk['column'] . '`) '
            . 'REFERENCES `hardwareModels` (`hwmID`) ON DELETE ' . $fk['action']
        );
    }
}
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES '
    . "(4001, 20, NULL, 'sysserial', 'exact', 'REPEATED'), (4002, 20, NULL, 'sysserial', 'exact', 'ALONE'), "
    . "(4003, 20, 2, 'sysserial', 'exact', 'REPEATED')"
);
$pdo->exec('DELETE FROM `deletedObjects`');
$r = $call('DELETE', 'hardwaremodel/20', null, $fullEnv);
$t->check('setup: the model and its rules are deleted, got ' . $r['status'], $ok($r) && 0 === $ruleCount());
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (4010, 31, NULL, 'sysserial', 'exact', 'REPEATED')"
);
$r = $restore('hardwaremodel', 20, $binPerms, false);
$t->check(
    "the model is restored without the repeated rule, got {$r['status']} " . substr($r['body'], 0, 400),
    200 === $r['status'] && 1 === $held('hardwareModels', 'hwmID = 20') && 0 === $held('hardwareModelRules', 'hwrID = 4001')
);
$t->check(
    'the other rules came back, the rule of any manufacturer as NULL',
    1 === $held('hardwareModelRules', 'hwrID = 4002 AND hwrManufacturerID IS NULL')
    && 1 === $held('hardwareModelRules', 'hwrID = 4003 AND hwrManufacturerID = 2')
);
$t->check(
    'the answer names the rule that was left out',
    false !== strpos($r['body'], 'Rule #4001 of hardware model #20 was not restored')
    && false === strpos($r['body'], 'Rule #4002') && false === strpos($r['body'], 'Rule #4003')
);

$t->finish();
