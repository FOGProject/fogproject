<?php
/**
 * service/firmware.php replaces a host's firmware rows only for a host with
 * a checked-in Firmware Inventory task, and always answers `##` (#2457).
 *
 * THE RISK. The endpoint has no credential: FOS cannot present one. What
 * stops a stranger replacing a host's firmware is HostFirmware::refusal()
 * and the size limits. FOS retries on any body but `##`, so every path
 * answers the same bytes. tests/firmware-endpoint.test.php drives the static
 * rules. This test runs the real service.
 *
 * WHAT THIS PINS, by running the real service/firmware.php in a php-cgi
 * child with a real POST body, as tests/disk-health-endpoint.test.php does.
 * The child boots the harness with a fake database that answers the host,
 * MAC and task lookups the service really sends and records every write to
 * hostFirmware:
 *
 *   - an accepted post (the base64 holds + and /, URL-encoded) deletes the
 *     host's rows and inserts the new ones, with the host id the server
 *     resolved. The same post with each + arriving as a space (an encoder
 *     that did not escape it) is accepted too.
 *   - a post from a Firmware Update task in progress is accepted too: the
 *     task posts again after a flash (#2465).
 *   - a post from a Secure Boot dbx Update task in progress is accepted too
 *     (#2489), and one from a queued dbx task is refused.
 *   - an empty device list clears the rows.
 *   - an unknown MAC, no task, a wrong task type, a task not in progress:
 *     no write.
 *   - a field over MAX_RAW is refused before it is decoded; a body of
 *     MAX_BODY + 1 bytes is refused after it.
 *   - invalid base64, invalid JSON, and JSON with no Devices: no write, so
 *     the old rows stay.
 *   - the report token (#2549): every accepted post carries the token whose
 *     hash the task holds. No token, an empty, wrong or non-hex token,
 *     another host's token, an earlier boot's token, and a task with no
 *     token issued: no write. Another host's token is the valid token of
 *     host 13's task in progress (otherHostReportRows(), which the fake
 *     database answers), posted with host 12's MAC.
 *     A post with no credential or a wrong one is answered with HTTP 403
 *     and the body `##`; no row of hostFirmware or firmwareOffer changes
 *     (#2457, phase 3). A valid token with no running task is a 200 refusal.
 *   - a post with a Releases key replaces the host's firmwareOffer rows in
 *     the same request as its device rows; one with no Releases key leaves
 *     them alone.
 *   - every other path answers exactly `##`, status 200, with nothing in a
 *     log except an exception.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/firmware-endpoint-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\HostFirmware;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';

const FWE_MAC = 'aa:bb:cc:dd:ee:ff';
const FWE_MARK = "\n@@FWE ";
// The report token of the host's task (#2549). The task row holds its hash.
const FWE_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    // The log directory is the test's own, defined before the harness boots
    // so its constant wins. The harness removes its own temp directory in a
    // shutdown function that runs before the probe below would read it.
    $logRoot = sys_get_temp_dir() . '/fwe-log-' . getmypid();
    @mkdir($logRoot, 0700, true);
    define('FOG_LOG_DIR', $logRoot);
    FogTestHarness::boot('firmware-endpoint');
    error_reporting(E_ERROR | E_PARSE);
    $db = FogTestHarness::fakeDb();
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    $manifest = require dirname(__DIR__)
        . '/packages/web/commons/schema-expected.php';
    $hostRow = [];
    foreach ($manifest['tables']['hosts']['columns'] as $column => $type) {
        $hostRow[$column] = '';
    }
    $hostRow['hostID'] = 12;
    $hostRow['hostName'] = 'lab-12';
    $task = hostlessRow([
        'taskID' => 7,
        'taskHostID' => 12,
        'taskStateID' => $case['state'],
        'taskTypeID' => $case['type'],
        'taskReportTokenHash' => $case['reportHash'] ?? hash('sha256', FWE_TOKEN),
    ]);
    // Every write to hostFirmware, in order: 'DELETE' or the inserted row.
    $writes = [];
    // FOGBase::logFault() writes when it exists, and PHP's own error log,
    // which it falls back to. Both start empty.
    $faultDir = rtrim(FOG_LOG_DIR, '/') . '/'
        . (new \ReflectionClassConstant(
            \FOG\Base\FOGBase::class,
            'FAULT_LOG_SUBDIR'
        ))->getValue();
    @mkdir($faultDir, 0700, true);
    $errorLog = rtrim(FOG_LOG_DIR, '/') . '/php-error.log';
    ini_set('error_log', $errorLog);
    $db->responder = function ($sql, $params) use (
        $case,
        $hostRow,
        $task,
        &$writes
    ) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        // The second host and its task (#2549), before host 12's rows.
        $other = otherHostReportRows($sql, (array)$params, $case['type']);
        if (null !== $other) {
            return $other;
        }
        if (!empty($case['boom'])
            && false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')
        ) {
            throw new \RuntimeException('the database went away');
        }
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            return $case['known'] ? [['hmHostID' => 12]] : [];
        }
        if (0 === strpos($sql, 'SELECT `hosts`.*')) {
            return $hostRow;
        }
        if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
            return $case['hasTask'] ? [['taskID' => 7]] : [];
        }
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            return $task;
        }
        if (0 === strpos($sql, 'DELETE FROM `hostFirmware`')) {
            if (!empty($case['boomDelete'])) {
                throw new \RuntimeException('the delete failed');
            }
            $writes[] = ['DELETE', $params];
        }
        if (0 === strpos($sql, 'INSERT INTO `hostFirmware`')) {
            $writes[] = ['INSERT', $params];
        }
        if (false !== strpos($sql, 'FROM `firmwareOffer` WHERE `foHostID`') && 0 === strpos($sql, 'SELECT')) {
            return 12 === ($params[':host'] ?? null) ? ($case['offers'] ?? []) : [];
        }
        // The offer rows (#2457, phase 3), recorded apart from the device rows.
        if (0 === strpos($sql, 'DELETE FROM `firmwareOffer`')) {
            $writes[] = ['OFFER_DELETE', $params, $sql];
        }
        if (0 === strpos($sql, 'INSERT INTO `firmwareOffer`')) {
            $writes[] = ['OFFER_INSERT', $params];
        }
        return null;
    };
    $db->nextInsertId = 1;
    // Queued behind the service's own shutdown function, which sends the
    // answer, so the marker follows the response and never joins it.
    register_shutdown_function(function () use (&$writes, $faultDir, $errorLog) {
        register_shutdown_function(function () use (&$writes, $faultDir, $errorLog) {
            clearstatcache();
            $logged = is_file($errorLog) ? (int)filesize($errorLog) : 0;
            foreach ((array)glob($faultDir . '/*') as $file) {
                $logged += (int)filesize($file);
            }
            echo FWE_MARK . json_encode($writes) . "\n";
            echo "@@FWELOG " . $logged . "\n";
            foreach ((array)glob($faultDir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($faultDir);
            @unlink($errorLog);
            @rmdir(dirname($errorLog));
        });
    });
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/firmware.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

/**
 * The fwupdtool output for the given device names.
 *
 * @param array $names the device names
 *
 * @return string
 */
function fweJson(array $names)
{
    $devices = [];
    foreach ($names as $i => $name) {
        $devices[] = [
            'Name' => $name,
            'DeviceId' => sprintf('%040x', $i + 1),
            'Vendor' => 'ACME',
            'Version' => '1.' . $i,
            'Plugin' => 'uefi_capsule',
            'Guid' => ['guid-' . $i],
            'Flags' => ['updatable'],
        ];
    }
    return json_encode(['Devices' => $devices]);
}

/**
 * Runs one post in a php-cgi child.
 *
 * @param array  $case the fake database: known, hasTask, state, type
 * @param string $body the raw POST body, already form encoded
 *
 * @return array raw (the response before the marker), writes, logged
 */
function fweRun(array $case, $body)
{
    $case = array_merge(
        [
            'known' => true,
            'hasTask' => true,
            'state' => TaskState::getProgressState(),
            'type' => TaskType::FIRMWARE_INVENTORY,
        ],
        $case
    );
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'case=' . rawurlencode(json_encode($case)),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return ['raw' => 'spawn failed', 'writes' => null];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, FWE_MARK);
    if (false === $at) {
        return ['raw' => $out, 'writes' => null];
    }
    $tail = substr($out, $at + strlen(FWE_MARK));
    $logAt = strpos($tail, "@@FWELOG ");
    return [
        'raw' => substr($out, 0, $at),
        'writes' => json_decode(trim(substr($tail, 0, (int)$logAt)), true),
        'logged' => false === $logAt ? null : (int)substr($tail, $logAt + 9),
    ];
}

/**
 * The fwupdtool output of one device that carries a Releases list.
 *
 * @param array $releases the Releases entries; the default is one valid one
 *
 * @return string
 */
function fweOfferJson(?array $releases = null)
{
    $releases = $releases ?? [
        [
            'Version' => '1.2.3',
            'FogCab' => 'abc-1.2.3.cab',
            'FogSha256' => str_repeat('ab', 32),
        ],
    ];
    return json_encode([
        'Devices' => [
            [
                'Name' => 'BIOS',
                'DeviceId' => sprintf('%040x', 1),
                'Vendor' => 'ACME',
                'Version' => '1.2.1',
                'Plugin' => 'uefi_capsule',
                'Guid' => ['guid-a', 'guid-b'],
                'Flags' => ['updatable'],
                'Releases' => $releases,
            ],
        ],
    ]);
}

/**
 * A POST body as FOS sends it: the base64 of the report, form encoded.
 *
 * @param string      $report the fwupdtool output, or any text
 * @param string      $mac    the posted MAC
 * @param string|null $token  the posted report token; null sends none
 *
 * @return string
 */
function fweBody($report, $mac = FWE_MAC, $token = FWE_TOKEN)
{
    $post = ['mac' => $mac, 'firmware' => base64_encode($report)];
    if (null !== $token) {
        $post['fogreporttoken'] = $token;
    }
    return http_build_query($post);
}

FogTestHarness::boot('firmware-endpoint-cgi-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the endpoint cases did not run');
    echo "SKIP: no php-cgi binary, so the endpoint cases were not run\n";
    $t->finish();
}

$service = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/service/firmware.php'
);
$t->check(
    'the service is a machine request that boots through the web boot file',
    false !== strpos($service, "define('FOG_MACHINE_REQUEST', true);")
        && 1 === substr_count($service, "require '../commons/base.inc.php';")
);
$t->check(
    'a temporary host report reads its boot proof from the POST body',
    1 === substr_count($service, 'filter_input(INPUT_POST, BootToken::FIELD)')
        && 1 !== preg_match('/fogtoken|\$_REQUEST|\$_POST|\$_GET/', $service)
        && false !== strpos($service, 'MaintenanceInventory::report(')
);
$t->check(
    'MAX_RAW is the base64 length of MAX_BODY',
    HostFirmware::MAX_RAW === 4 * (int)ceil(HostFirmware::MAX_BODY / 3)
);
$t->check(
    'the raw length check comes before the decode in the service',
    false !== strpos($service, 'HostFirmware::MAX_RAW')
        && strpos($service, 'HostFirmware::MAX_RAW')
            < strpos($service, 'base64_decode(')
);

$every = [];

// A name whose base64 holds both + and /: '>' encodes to + and '?' to /.
$tricky = null;
foreach (['', 'a', 'ab'] as $pad) {
    $candidate = fweJson([$pad . '>>>???>>>???']);
    $enc = base64_encode($candidate);
    if (false !== strpos($enc, '+') && false !== strpos($enc, '/')) {
        $tricky = $candidate;
        break;
    }
}
$t->check('the test report encodes to base64 with + and /', null !== $tricky);

// --- accepted ----------------------------------------------------------------
$run = fweRun([], fweBody(fweJson(['Dock', 'BIOS'])));
$every['accepted'] = $run['raw'];
$w = $run['writes'];
$t->check(
    'an accepted post deletes the host rows, then inserts one row per device',
    is_array($w) && 3 === count($w)
        && 'DELETE' === $w[0][0] && 'INSERT' === $w[1][0] && 'INSERT' === $w[2][0]
);
$t->check(
    'the delete and the rows carry the host the server resolved',
    12 === ($w[0][1][':host'] ?? null)
        && 12 === ($w[1][1][':hfHostID_insert'] ?? null)
        && 'Dock' === ($w[1][1][':hfName_insert'] ?? null)
        && 'BIOS' === ($w[2][1][':hfName_insert'] ?? null)
        && 1 == ($w[1][1][':hfUpdatable_insert'] ?? null)
        && 1 === preg_match(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string)($w[1][1][':hfDate_insert'] ?? '')
        )
);
$post = fweBody((string)$tricky);
$formattedDevice = json_decode(fweJson(['BIOS']), true);
$formattedDevice['Devices'][0]['VersionFormat'] = 'triplet';
$formattedPost = fweBody((string)json_encode($formattedDevice));
$run = fweRun([], $formattedPost);
$every['accepted with version format'] = $run['raw'];
$t->check(
    'the token-authenticated firmware endpoint stores the device version format',
    'triplet' === ($run['writes'][1][1][':hfVersionFormat_insert'] ?? null)
);
$t->check(
    'the encoded post holds %2B and %2F',
    false !== strpos($post, '%2B') && false !== strpos($post, '%2F')
);
$run = fweRun([], $post);
$every['accepted with + and /'] = $run['raw'];
$t->check(
    'a post whose base64 holds + and / stores the device',
    is_array($run['writes']) && 2 === count($run['writes'])
        && '>>>???>>>???' === substr(
            (string)($run['writes'][1][1][':hfName_insert'] ?? ''),
            -12
        )
);
$spaced = str_replace('%2B', '+', $post);
$run = fweRun([], $spaced);
$every['accepted with + as space'] = $run['raw'];
$t->check(
    'a post where each + arrived as a space stores the same device',
    is_array($run['writes']) && 2 === count($run['writes'])
        && '>>>???>>>???' === substr(
            (string)($run['writes'][1][1][':hfName_insert'] ?? ''),
            -12
        )
);
// The Firmware Update task posts the inventory again after a flash (#2465).
$run = fweRun(['type' => TaskType::FIRMWARE_UPDATE], fweBody(fweJson(['Dock'])));
$every['accepted from a Firmware Update task'] = $run['raw'];
$t->check(
    'a post from a Firmware Update task in progress replaces the rows too',
    is_array($run['writes']) && 2 === count($run['writes'])
        && 'DELETE' === $run['writes'][0][0]
        && 12 === ($run['writes'][1][1][':hfHostID_insert'] ?? null)
        && 'Dock' === ($run['writes'][1][1][':hfName_insert'] ?? null)
);
// The Secure Boot dbx Update task posts the inventory after the update too (#2489).
$run = fweRun(['type' => TaskType::DBX_UPDATE], fweBody(fweJson(['Dock'])));
$every['accepted from a Secure Boot dbx Update task'] = $run['raw'];
$t->check(
    'a post from a Secure Boot dbx Update task in progress replaces the rows too',
    is_array($run['writes']) && 2 === count($run['writes'])
        && 'DELETE' === $run['writes'][0][0]
        && 12 === ($run['writes'][1][1][':hfHostID_insert'] ?? null)
        && 'Dock' === ($run['writes'][1][1][':hfName_insert'] ?? null)
);
$run = fweRun([], fweBody('{"Devices":[]}'));
$every['accepted empty list'] = $run['raw'];
$t->check(
    'an empty device list deletes the rows and inserts none',
    is_array($run['writes']) && 1 === count($run['writes'])
        && 'DELETE' === $run['writes'][0][0]
);
$run = fweRun([], http_build_query([
    'mac' => FWE_MAC,
    'firmware' => base64_encode(fweJson(['Dock'])),
    'fogreporttoken' => FWE_TOKEN,
    'hostID' => '999',
    'hfHostID' => '999',
    'date' => '2000-01-01 00:00:00',
]));
$t->check(
    'a posted host id and date are ignored',
    is_array($run['writes']) && 2 === count($run['writes'])
        && 12 === ($run['writes'][1][1][':hfHostID_insert'] ?? null)
        && '2000-01-01 00:00:00' !== ($run['writes'][1][1][':hfDate_insert'] ?? null)
);

// --- the offered releases (#2457, phase 3) ---------------------------------------
$run = fweRun(['type' => TaskType::FIRMWARE_UPDATE], fweBody(fweOfferJson()));
$every['accepted with releases'] = $run['raw'];
$w = (array)$run['writes'];
$kinds = array_column($w, 0);
$t->check(
    'a post with Releases replaces the offer rows in the same request: offers first, then the device rows',
    ['OFFER_DELETE', 'OFFER_INSERT', 'DELETE', 'INSERT'] === $kinds
);
$t->check(
    'the offer row carries the host the server resolved, the GUIDs, the CAB and the SHA-256',
    12 === ($w[0][1][':host'] ?? null)
        && 12 === ($w[1][1][':foHostID_insert'] ?? null)
        && "guid-a\nguid-b" === ($w[1][1][':foGuids_insert'] ?? null)
        && '1.2.3' === ($w[1][1][':foVersion_insert'] ?? null)
        && 'abc-1.2.3.cab' === ($w[1][1][':foCab_insert'] ?? null)
        && str_repeat('ab', 32) === ($w[1][1][':foSha256_insert'] ?? null)
        && 'BIOS' === ($w[1][1][':foName_insert'] ?? null)
);
$run = fweRun(['type' => TaskType::FIRMWARE_UPDATE], fweBody(fweOfferJson([])));
$kinds = array_column((array)$run['writes'], 0);
$t->check(
    'an empty Releases key deletes the offer rows and inserts none',
    ['OFFER_DELETE', 'DELETE', 'INSERT'] === $kinds
);
$run = fweRun(
    ['type' => TaskType::FIRMWARE_UPDATE],
    fweBody(fweOfferJson([
        ['Version' => '9', 'FogCab' => '../x.cab', 'FogSha256' => str_repeat('ab', 32)],
    ]))
);
$t->check(
    'an entry with a bad CAB name stores no offer row',
    ['OFFER_DELETE', 'DELETE', 'INSERT'] === array_column((array)$run['writes'], 0)
);
$run = fweRun(['type' => TaskType::FIRMWARE_UPDATE], fweBody(fweJson(['Dock'])));
$t->check(
    'a post with no Releases key and no installed offer leaves the offer rows alone',
    ['DELETE', 'INSERT'] === array_column((array)$run['writes'], 0)
);

// The report after an update has no Releases key. The installed offer goes, and
// the older ones with it (#4335).
$offerRow = static function ($id, $device, $version) {
    return ['foID' => $id, 'foDeviceID' => sprintf('%040x', $device), 'foVersion' => $version];
};
// fweJson() reports device 1 at 1.0, device 2 at 1.1 and device 10 at 1.9.
$stored = [
    'the installed release' => [
        [$offerRow(5, 2, '1.1'), $offerRow(6, 1, '1.1')],
        '5',
    ],
    'the installed release and an older one, not a newer one' => [
        [$offerRow(5, 2, '1.0.9'), $offerRow(6, 2, '1.1'), $offerRow(9, 2, '1.0.10'), $offerRow(7, 2, '1.10'), $offerRow(8, 1, '1.0.9')],
        '5,6,9',
    ],
    'the installed releases of two devices' => [
        [$offerRow(5, 1, '1.0'), $offerRow(6, 2, '1.1'), $offerRow(7, 9, '1.1')],
        '5,6',
    ],
    'a release that is offered with a leading zero' => [
        [$offerRow(5, 2, '1.01'), $offerRow(6, 2, '1.05'), $offerRow(7, 1, '1.00')],
        '5,7',
    ],
    'release 1.9, not the newer 1.10' => [
        [$offerRow(5, 10, '1.9'), $offerRow(6, 10, '1.10')],
        '5',
    ],
    'nothing for a version that was not offered' => [
        [$offerRow(5, 2, '1.0'), $offerRow(6, 2, '2.0')],
        null,
    ],
];
foreach ($stored as $what => [$offers, $ids]) {
    $run = fweRun(
        ['type' => TaskType::FIRMWARE_UPDATE, 'offers' => $offers],
        fweBody(fweJson(range('A', 'J')))
    );
    $sqls = array_column(array_filter((array)$run['writes'], static function ($write) {
        return 'OFFER_DELETE' === $write[0];
    }), 2);
    $t->check(
        "a report after an update drops $what",
        null === $ids
            ? [] === $sqls
            : ["DELETE FROM `firmwareOffer` WHERE `foID` IN ($ids)"] === $sqls
    );
}

// --- refused: no write, same answer ---------------------------------------------
$good = fweBody(fweJson(['Dock']));
$maxBody = fweJson(['Dock']);
$maxBody .= str_repeat(' ', HostFirmware::MAX_BODY + 1 - strlen($maxBody));
$refused = [
    'an unknown MAC' => [['known' => false], $good],
    'a host with no active task' => [['hasTask' => false], $good],
    'the Disk Diagnostics task' => [['type' => TaskType::DISK_DIAGNOSTICS], $good],
    'a deploy task' => [['type' => TaskType::DEPLOY], $good],
    'a queued task' => [['state' => TaskState::getQueuedState()], $good],
    'a queued Firmware Update task' => [
        [
            'type' => TaskType::FIRMWARE_UPDATE,
            'state' => TaskState::getQueuedState(),
        ],
        $good,
    ],
    'a queued Secure Boot dbx Update task' => [
        [
            'type' => TaskType::DBX_UPDATE,
            'state' => TaskState::getQueuedState(),
        ],
        $good,
    ],
    'a task checked in but not started' => [
        ['state' => TaskState::getCheckedInState()],
        $good,
    ],
    'a complete task' => [['state' => TaskState::getCompleteState()], $good],
    'no MAC at all' => [[], fweBody(fweJson(['Dock']), '')],
    'a field over MAX_RAW, refused before the decode' => [
        [],
        http_build_query([
            'mac' => FWE_MAC,
            // A small valid report padded with newlines past MAX_RAW. Strict
            // base64_decode skips whitespace, so this decodes to a body far
            // under MAX_BODY: only the length check before the decode
            // refuses it. A field of plain 'A's would also fail the check
            // after the decode, and so would pass with the first check gone.
            'firmware' => base64_encode(fweJson(['Dock']))
                . str_repeat("\n", HostFirmware::MAX_RAW),
            'fogreporttoken' => FWE_TOKEN,
        ]),
    ],
    'a body of MAX_BODY + 1 bytes, refused after the decode' => [
        [],
        fweBody($maxBody),
    ],
    'invalid base64' => [
        [],
        http_build_query([
            'mac' => FWE_MAC,
            'firmware' => '!!not base64!!',
            'fogreporttoken' => FWE_TOKEN,
        ]),
    ],
    'no firmware field' => [
        [],
        http_build_query(['mac' => FWE_MAC, 'fogreporttoken' => FWE_TOKEN]),
    ],
    'invalid JSON' => [[], fweBody('{nope')],
    'JSON with no Devices' => [[], fweBody('{"Other":[]}')],
    'JSON where Devices is not a list' => [[], fweBody('{"Devices":"x"}')],
    'an exception while looking the host up' => [['boom' => true], $good],
];
// The report token (#2549), inside HostFirmware::refusal(). These are the
// credential refusals: HTTP 403, body ##, and no write.
$credentialRefused = [
    'a version format without a report token' => [
        [],
        fweBody((string)json_encode($formattedDevice), FWE_MAC, ''),
    ],
    'no report token' => [[], fweBody(fweJson(['Dock']), FWE_MAC, null)],
    'an empty report token' => [[], fweBody(fweJson(['Dock']), FWE_MAC, '')],
    'a wrong report token' => [[], fweBody(fweJson(['Dock']), FWE_MAC, str_repeat('0', 64))],
    'a report token that is not hex' => [[], fweBody(fweJson(['Dock']), FWE_MAC, str_repeat('z', 64))],
    // Host 13's valid token, for its own task in progress, posted with host
    // 12's MAC.
    'another host\'s report token' => [
        [],
        fweBody(fweJson(['Dock']), FWE_MAC, OTHER_HOST_REPORT_TOKEN),
    ],
    // A later hostinfo.php call replaced the hash: the earlier boot's token.
    'the report token of an earlier boot' => [
        ['reportHash' => hash('sha256', str_repeat('c', 64))],
        $good,
    ],
    'a task with no report token issued' => [['reportHash' => ''], $good],
    // The same, for a Firmware Update task and its offers.
    'no report token on a Firmware Update task with releases' => [
        ['type' => TaskType::FIRMWARE_UPDATE],
        fweBody(fweOfferJson(), FWE_MAC, null),
    ],
    'a wrong report token on a Firmware Update task with releases' => [
        ['type' => TaskType::FIRMWARE_UPDATE],
        fweBody(fweOfferJson(), FWE_MAC, str_repeat('0', 64)),
    ],
];
foreach ($credentialRefused as $what => $spec) {
    $run = fweRun($spec[0], $spec[1]);
    $t->check(
        "$what is answered with HTTP 403 and the body ##",
        1 === preg_match('/^Status: 403\b/m', (string)$run['raw'])
            && 1 === preg_match('/\r?\n\r?\n##$/', (string)$run['raw'])
    );
    $t->check(
        "$what writes no hostFirmware row and no firmwareOffer row",
        is_array($run['writes']) && [] === $run['writes']
    );
    $t->check(
        "$what writes nothing to the fault log or the error log",
        0 === ($run['logged'] ?? -1)
    );
}
foreach ($refused as $what => $spec) {
    $run = fweRun($spec[0], $spec[1]);
    $every["refused $what"] = $run['raw'];
    $t->check(
        "$what writes nothing, so the old rows stay",
        is_array($run['writes']) && [] === $run['writes']
    );
    // An exception is logged; a plain refusal is not, or an unauthenticated
    // caller could fill the log.
    if (empty($spec[0]['boom'])) {
        $t->check(
            "$what writes nothing to the fault log or the error log",
            0 === ($run['logged'] ?? -1)
        );
    }
}
// A body of exactly MAX_BODY bytes is accepted: the limit is inclusive.
$exact = fweJson(['Dock']);
$exact .= str_repeat(' ', HostFirmware::MAX_BODY - strlen($exact));
$run = fweRun([], fweBody($exact));
$every['accepted MAX_BODY bytes'] = $run['raw'];
$t->check(
    'a body of exactly MAX_BODY bytes is accepted',
    is_array($run['writes']) && 2 === count($run['writes'])
);
// An exception inside the replace: the delete fails and the answer holds.
$run = fweRun(['boomDelete' => true], $good);
$every['exception in the service'] = $run['raw'];
$t->check(
    'a real exception is logged, so the log probe can see a write',
    ($run['logged'] ?? 0) > 0
);
$t->check(
    'and it writes nothing',
    is_array($run['writes']) && [] === $run['writes']
);
$run = fweRun([], $good);
$t->check(
    'an accepted post writes nothing to the logs either',
    0 === ($run['logged'] ?? -1)
);

// --- the answer is the same everywhere ------------------------------------------
$first = reset($every);
$same = true;
$odd = '';
foreach ($every as $what => $raw) {
    if ($raw !== $first) {
        $same = false;
        $odd = $what . ' => ' . json_encode($raw);
        break;
    }
}
$t->check(
    'the response is byte-equal on all ' . count($every)
        . " paths (first odd: $odd)",
    $same
);
$t->check(
    'and it is HTTP 200 with the body exactly ##',
    1 === preg_match('/\r?\n\r?\n##$/', (string)$first)
        && false === stripos((string)$first, 'Status:')
);

$t->finish();
