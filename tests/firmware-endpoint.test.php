<?php
/**
 * The firmware inventory report: the fwupdtool parser, the refusal rules,
 * and the schema step that seeds the task type (#2457).
 *
 * The report token of the checked-in task authenticates each post.
 * HostFirmware::refusal() enforces that and HostFirmware::parse() validates
 * the device rows. Both can run without a database.
 *
 * WHAT THIS PINS:
 *   - parse(): a valid list, invalid JSON and a missing Devices list (null,
 *     so nothing changes), an empty list (empty array, so the rows clear),
 *     a bad DeviceId or a missing Name skipped, the updatable flag, column
 *     truncation, control characters stripped, and the 256 row cap.
 *   - refusal(): an unknown host, no task, the wrong task type (Disk
 *     Diagnostics, deploy), a task that has not checked in, an oversize
 *     body, a body with no device list, and the accepted case with the host
 *     id the server resolved, for a Firmware Inventory and a Firmware Update
 *     task (#2465). ttID 32, Secure Boot dbx Update, is accepted too once it
 *     has checked in (#2489).
 *   - the schema step seeds task type 29 (mode=firmware) and the table, the
 *     manifest agrees, and the service answers `##` from one shutdown
 *     function.
 *
 * Usage: php tests/firmware-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\HostFirmware;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('firmware-endpoint');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// The report token of the host's task (#2549). The stub task holds its hash.
const FWT_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

$id = str_repeat('a1', 20);
$json = function (array $devices) {
    return json_encode(['Devices' => $devices]);
};
$device = [
    'Name' => 'UEFI dbx',
    'DeviceId' => $id,
    'Vendor' => 'UEFI:Microsoft',
    'Version' => '371',
    'Plugin' => 'uefi_dbx',
    'Guid' => ['a-guid', 'b-guid'],
    'Flags' => ['internal', 'updatable'],
];

// ---------------------------------------------------------------------------
// 1. parse()
// ---------------------------------------------------------------------------
$rows = HostFirmware::parse($json([$device]));
$t->check(
    'parse reads a valid device',
    is_array($rows) && 1 === count($rows)
        && $id === $rows[0]['deviceID']
        && 'UEFI dbx' === $rows[0]['name']
        && 'UEFI:Microsoft' === $rows[0]['vendor']
        && '371' === $rows[0]['version']
        && 'uefi_dbx' === $rows[0]['plugin']
        && "a-guid\nb-guid" === $rows[0]['guids']
        && 1 === $rows[0]['updatable']
);
$t->check(
    'a device from an older report has no version format',
    '' === ($rows[0]['versionFormat'] ?? null)
);
foreach (['number', 'triplet', 'intel-me2', 'future-format'] as $format) {
    $formatted = HostFirmware::parse($json([
        array_merge($device, ['VersionFormat' => $format]),
    ]));
    $t->check(
        'parse preserves the reported format ' . $format,
        $format === ($formatted[0]['versionFormat'] ?? null)
    );
}
foreach ([null, 3, ['triplet'], 'Triplet', "triplet\n", str_repeat('a', 33)] as $format) {
    $formatted = HostFirmware::parse($json([
        array_merge($device, ['VersionFormat' => $format]),
    ]));
    $t->check('parse leaves malformed formats unspecified', '' === ($formatted[0]['versionFormat'] ?? null));
}
foreach ([null, '', 371, "1\x00.2", str_repeat('1', 129)] as $version) {
    $formatted = HostFirmware::parse($json([
        array_merge($device, ['Version' => $version, 'VersionFormat' => 'number']),
    ]));
    $t->check(
        'a missing or altered version has no version format',
        '' === ($formatted[0]['versionFormat'] ?? null)
    );
}
$t->check('parse returns null for invalid JSON', null === HostFirmware::parse('{nope'));
$t->check('parse returns null for text that is not an object', null === HostFirmware::parse('"x"'));
$t->check('parse returns null with no Devices', null === HostFirmware::parse('{"Other":[]}'));
$t->check('parse returns null when Devices is not a list', null === HostFirmware::parse('{"Devices":"x"}'));
$t->check('parse returns an empty list for no devices', [] === HostFirmware::parse('{"Devices":[]}'));
$rows = HostFirmware::parse($json([
    array_merge($device, ['DeviceId' => 'xyz']),
    array_merge($device, ['DeviceId' => str_repeat('a', 39)]),
    array_merge($device, ['DeviceId' => str_repeat('g', 40)]),
    array_merge($device, ['DeviceId' => str_repeat('a', 41)]),
    array_diff_key($device, ['DeviceId' => 1]),
    array_merge($device, ['Name' => '']),
    array_diff_key($device, ['Name' => 1]),
    'not a device',
]));
$t->check('parse skips a bad DeviceId, a missing Name and a non-device', [] === $rows);
$rows = HostFirmware::parse($json([
    array_merge($device, ['Flags' => ['internal']]),
    array_diff_key($device, ['Flags' => 1]),
    array_merge($device, ['Flags' => 'updatable']),
]));
$t->check(
    'updatable is 0 without the updatable flag',
    3 === count($rows)
        && 0 === $rows[0]['updatable']
        && 0 === $rows[1]['updatable']
        && 0 === $rows[2]['updatable']
);
$rows = HostFirmware::parse($json([array_merge($device, [
    'Name' => str_repeat('n', 300),
    'Vendor' => str_repeat('v', 300),
    'Version' => str_repeat("\xC3\xA9", 200),
    'Plugin' => str_repeat('p', 100),
])]));
$t->check(
    'parse truncates each string to its column width, multibyte safe',
    255 === strlen($rows[0]['name'])
        && 255 === strlen($rows[0]['vendor'])
        && 128 === mb_strlen($rows[0]['version'], 'UTF-8')
        && 64 === strlen($rows[0]['plugin'])
);
$rows = HostFirmware::parse($json([array_merge($device, [
    'Name' => "Dev\x00ice\n\x07 A",
    'Version' => "1\x1b[31m.2",
])]));
$t->check(
    'parse strips control characters',
    'Device A' === $rows[0]['name'] && '1[31m.2' === $rows[0]['version']
);
$many = [];
for ($i = 0; $i < 300; $i++) {
    $many[] = array_merge($device, ['DeviceId' => sprintf('%040x', $i)]);
}
$rows = HostFirmware::parse($json($many));
$t->check(
    'parse caps the list at MAX_DEVICES',
    256 === count($rows)
);

// ---------------------------------------------------------------------------
// 2. refusal()
// ---------------------------------------------------------------------------
$stub = function ($valid, array $data = []) {
    return new class($valid, $data) {
        private $_valid;
        private $_data;

        public function __construct($valid, $data)
        {
            $this->_valid = $valid;
            $this->_data = $data;
        }

        public function isValid()
        {
            return $this->_valid;
        }

        public function get($key)
        {
            return $this->_data[$key] ?? null;
        }
    };
};
$progress = TaskState::getProgressState();
// Any state other than In-Progress: the task has not checked in.
$queued = (int)$progress + 1000;
$taskOf = function ($type, $state) use ($stub) {
    return $stub(
        true,
        [
            'id' => 77,
            'typeID' => $type,
            'stateID' => $state,
            'reportTokenHash' => hash('sha256', FWT_TOKEN)
        ]
    );
};
$hostWith = function ($task) use ($stub) {
    return $stub(true, ['id' => 12, 'task' => $task]);
};
$body = $json([$device]);
$rows = [];
$t->check(
    'refusal accepts a checked-in Firmware Inventory task, with the resolved host id',
    '' === HostFirmware::refusal(
        $hostWith($taskOf(TaskType::FIRMWARE_INVENTORY, $progress)),
        $body,
        $rows,
        FWT_TOKEN
    )
        && 1 === count($rows)
        && 12 === $rows[0]['hostID']
        && $id === $rows[0]['deviceID']
);
$t->check(
    'refusal accepts a checked-in Firmware Update task, which posts after a flash (#2465)',
    '' === HostFirmware::refusal(
        $hostWith($taskOf(TaskType::FIRMWARE_UPDATE, $progress)),
        $body,
        $rows,
        FWT_TOKEN
    )
        && 1 === count($rows)
        && 12 === $rows[0]['hostID']
);
$t->check(
    'refusal accepts a checked-in Secure Boot dbx Update task (#2489)',
    '' === HostFirmware::refusal(
        $hostWith($taskOf(TaskType::DBX_UPDATE, $progress)),
        $body,
        $rows,
        FWT_TOKEN
    )
        && 1 === count($rows)
        && 12 === $rows[0]['hostID']
);
$t->check(
    'refusal refuses a Secure Boot dbx Update task that has not checked in (#2489)',
    '' !== HostFirmware::refusal(
        $hostWith($taskOf(TaskType::DBX_UPDATE, $queued)),
        $body,
        $rows,
        FWT_TOKEN
    )
        && [] === $rows
);
$t->check(
    'refusal refuses a Firmware Update task that has not checked in',
    '' !== HostFirmware::refusal(
        $hostWith($taskOf(TaskType::FIRMWARE_UPDATE, $queued)),
        $body,
        $rows,
        FWT_TOKEN
    )
        && [] === $rows
);
$t->check(
    'refusal accepts an empty device list, so the rows clear',
    '' === HostFirmware::refusal(
        $hostWith($taskOf(TaskType::FIRMWARE_INVENTORY, $progress)),
        '{"Devices":[]}',
        $rows,
        FWT_TOKEN
    )
        && [] === $rows
);
$t->check(
    'refusal refuses a null host and an invalid host',
    'Unknown host' === HostFirmware::refusal(null, $body, $rows, FWT_TOKEN)
        && 'Unknown host' === HostFirmware::refusal(
            $stub(false, ['id' => 12, 'task' => $taskOf(29, $progress)]),
            $body,
            $rows,
            FWT_TOKEN
        )
        && [] === $rows
);
$t->check(
    'refusal refuses a host with no task and a host whose task is invalid',
    '' !== HostFirmware::refusal($hostWith(null), $body, $rows, FWT_TOKEN)
        && '' !== HostFirmware::refusal(
            $hostWith($stub(false, ['id' => 77, 'typeID' => 29, 'stateID' => $progress])),
            $body,
            $rows,
            FWT_TOKEN
        )
        && [] === $rows
);
$t->check(
    'refusal refuses the Disk Diagnostics task and a deploy task',
    '' !== HostFirmware::refusal(
        $hostWith($taskOf(TaskType::DISK_DIAGNOSTICS, $progress)),
        $body,
        $rows,
        FWT_TOKEN
    )
        && '' !== HostFirmware::refusal(
            $hostWith($taskOf(TaskType::DEPLOY, $progress)),
            $body,
            $rows,
            FWT_TOKEN
        )
        && [] === $rows
);
$t->check(
    'refusal refuses a Firmware Inventory task that has not checked in',
    '' !== HostFirmware::refusal(
        $hostWith($taskOf(TaskType::FIRMWARE_INVENTORY, $queued)),
        $body,
        $rows,
        FWT_TOKEN
    )
        && [] === $rows
);
$big = $json([array_merge($device, ['Name' => str_repeat('n', HostFirmware::MAX_BODY)])]);
$t->check(
    'refusal refuses a body over 1 MiB',
    strlen($big) > 1048576
        && '' !== HostFirmware::refusal(
            $hostWith($taskOf(TaskType::FIRMWARE_INVENTORY, $progress)),
            $big,
            $rows,
            FWT_TOKEN
        )
        && [] === $rows
);
$t->check(
    'refusal refuses a body that parse() rejects',
    '' !== HostFirmware::refusal(
        $hostWith($taskOf(TaskType::FIRMWARE_INVENTORY, $progress)),
        'not json',
        $rows,
        FWT_TOKEN
    )
        && [] === $rows
);

// ---------------------------------------------------------------------------
// 2b. The report token (#2549) inside refusal(), and the Releases key
// (#2457, phase 3).
// ---------------------------------------------------------------------------
$goodHost = $hostWith($taskOf(TaskType::FIRMWARE_UPDATE, $progress));
$credential = [];
foreach ([
    'no token' => '',
    'a wrong token' => str_repeat('0', 64),
    'a token that is not hex' => str_repeat('z', 64),
    'an upper-case token' => strtoupper(FWT_TOKEN),
] as $what => $posted) {
    $reason = HostFirmware::refusal($goodHost, $body, $rows, $posted);
    $credential[$what] = HostFirmware::isCredentialRefusal($reason)
        && [] === $rows;
}
$t->check(
    'refusal gives a credential reason for no token, a wrong one, a non-hex one and an upper-case one',
    !in_array(false, $credential, true)
);
$t->check(
    'refusal accepts the token the task holds',
    '' === HostFirmware::refusal($goodHost, $body, $rows, FWT_TOKEN)
);
$t->check(
    'a host whose task holds no token hash refuses even an empty token',
    HostFirmware::isCredentialRefusal(
        HostFirmware::refusal(
            $hostWith($stub(true, [
                'id' => 77,
                'typeID' => TaskType::FIRMWARE_UPDATE,
                'stateID' => $progress,
                'reportTokenHash' => ''
            ])),
            $body,
            $rows,
            ''
        )
    )
);
$t->check(
    'a valid token but a task of another type is a plain refusal, not a credential one',
    '' !== ($other = HostFirmware::refusal(
        $hostWith($taskOf(TaskType::DEPLOY, $progress)),
        $body,
        $rows,
        FWT_TOKEN
    ))
        && !HostFirmware::isCredentialRefusal($other)
);
$t->check(
    'a valid token but a task not in progress is a plain refusal, not a credential one',
    '' !== ($other = HostFirmware::refusal(
        $hostWith($taskOf(TaskType::FIRMWARE_UPDATE, $queued)),
        $body,
        $rows,
        FWT_TOKEN
    ))
        && !HostFirmware::isCredentialRefusal($other)
);
$t->check(
    'an unknown host and a host with no task are plain refusals, so the answer does not reveal them',
    !HostFirmware::isCredentialRefusal(HostFirmware::refusal(null, $body, $rows, ''))
        && !HostFirmware::isCredentialRefusal(
            HostFirmware::refusal($hostWith(null), $body, $rows, '')
        )
);

$cab = 'abcdef12-1.2.3.cab';
$sha = str_repeat('ab', 32);
$release = ['Version' => '1.2.3', 'FogCab' => $cab, 'FogSha256' => $sha];
$withReleases = $json([array_merge($device, ['Releases' => [$release]])]);
$offers = null;
$rows = HostFirmware::parse($withReleases, $offers);
$t->check(
    'parse builds one offer row from a Releases entry, with the device text',
    is_array($offers) && 1 === count($offers)
        && 1 === count($rows)
        && '1.2.3' === $offers[0]['version']
        && $cab === $offers[0]['cab']
        && $sha === $offers[0]['sha256']
        && $id === $offers[0]['deviceID']
        && "a-guid\nb-guid" === $offers[0]['guids']
        && 'UEFI dbx' === $offers[0]['name']
        && 'uefi_dbx' === $offers[0]['plugin']
);
$offers = ['stale'];
HostFirmware::parse($json([$device]), $offers);
$t->check('parse sets the offers to null for a post with no Releases key', null === $offers);
HostFirmware::parse($json([array_merge($device, ['Releases' => []])]), $offers);
$t->check(
    'parse sets the offers to an empty list for an empty Releases key, so the offers clear',
    [] === $offers
);
$bad = [
    'a CAB with a slash' => ['Version' => '1', 'FogCab' => 'a/b.cab', 'FogSha256' => $sha],
    'a CAB with no .cab' => ['Version' => '1', 'FogCab' => 'abc', 'FogSha256' => $sha],
    'a CAB that starts with a dot' => ['Version' => '1', 'FogCab' => '.a.cab', 'FogSha256' => $sha],
    'a short SHA-256' => ['Version' => '1', 'FogCab' => $cab, 'FogSha256' => 'abcd'],
    'an upper-case SHA-256' => ['Version' => '1', 'FogCab' => $cab, 'FogSha256' => strtoupper($sha)],
    'no SHA-256' => ['Version' => '1', 'FogCab' => $cab],
    'no CAB' => ['Version' => '1', 'FogSha256' => $sha],
    'no version' => ['FogCab' => $cab, 'FogSha256' => $sha],
    'a release that is not a map' => 'x',
];
$dropped = [];
foreach ($bad as $what => $entry) {
    $offers = null;
    HostFirmware::parse(
        $json([array_merge($device, ['Releases' => [$entry]])]),
        $offers
    );
    $dropped[$what] = [] === $offers;
}
$t->check(
    'parse drops an entry whose CAB or SHA-256 fails the FirmwareCache patterns, or that has no version',
    !in_array(false, $dropped, true)
);
$offers = null;
HostFirmware::parse(
    $json([array_merge($device, ['Releases' => [$release, $bad['a short SHA-256']]])]),
    $offers
);
$t->check('parse keeps the valid entry beside a dropped one', 1 === count((array)$offers));
$many = [];
for ($i = 0; $i < 100; $i++) {
    $many[] = ['Version' => "1.$i", 'FogCab' => "c$i.cab", 'FogSha256' => $sha];
}
HostFirmware::parse($json([array_merge($device, ['Releases' => $many])]), $offers);
$t->check(
    'parse caps the offers of one device at MAX_RELEASES',
    HostFirmware::MAX_RELEASES === count((array)$offers)
);
$ok = HostFirmware::refusal($goodHost, $withReleases, $rows, FWT_TOKEN, $offers);
$t->check(
    'refusal returns the offer rows with the host the server resolved',
    '' === $ok && 1 === count((array)$offers) && 12 === $offers[0]['hostID']
);
HostFirmware::refusal($goodHost, $body, $rows, FWT_TOKEN, $offers);
$t->check('refusal returns null offers for a post with no Releases key', null === $offers);
HostFirmware::refusal($goodHost, $withReleases, $rows, '', $offers);
$t->check('a refused post returns no offers', null === $offers && [] === $rows);

// ---------------------------------------------------------------------------
// 3. The schema step, the manifest and the service.
// ---------------------------------------------------------------------------
$schema = (string)file_get_contents($web . '/commons/schema.php');
$start = strpos($schema, "// 522\n");
$step = false === $start ? '' : substr($schema, $start);
$t->check('schema.php carries a step 522', '' !== $step);
$t->check(
    'the step seeds task type 29 as a Basic Firmware Inventory task, mode=firmware',
    1 === preg_match(
        "/\(29,'Firmware Inventory','(?:[^']|'')*','microchip','','mode=firmware','fog','0','both'\)/",
        $step
    )
        && 29 === (new \ReflectionClassConstant(TaskType::class, 'FIRMWARE_INVENTORY'))->getValue()
);
$manifest = require $web . '/commons/schema-expected.php';
$created = '';
if (preg_match(
    '/"(CREATE TABLE IF NOT EXISTS `hostFirmware` \(.*?ROW_FORMAT=DYNAMIC)"/s',
    $step,
    $m
)) {
    $created = (string)preg_replace(
        '/"\s*\.\s*"/',
        '',
        str_replace("\n", ' ', $m[1])
    );
    $created = preg_replace('/\s+/', ' ', $created);
}
$expected = $manifest['tables']['hostFirmware']['create'] ?? '';
$formatColumn = "varchar(32) NOT NULL DEFAULT ''";
$namedSchema = (string)file_get_contents($web . '/commons/schema-named/gh3148-firmware-version-format.php');
$formatStep = strpos($namedSchema, "'id' => 'gh3148-firmware-version-format'");
$t->check(
    'the named step adds the format column only if it is absent',
    false !== $formatStep
        && false !== strpos($namedSchema, "DatabaseManager::getColumns('hostFirmware', 'hfVersionFormat')", $formatStep)
        && false !== strpos($namedSchema, 'ADD COLUMN `hfVersionFormat` ' . $formatColumn, $formatStep)
);
$t->check(
    'the manifest create differs from the positional step only by the format column',
    '' !== $created && $created === str_replace(
        ' `hfVersionFormat` ' . $formatColumn . ',',
        '',
        (string)preg_replace('/\s+/', ' ', $expected)
    )
);
$t->check(
    'the manifest gives pre-existing rows an empty format',
    $formatColumn === ($manifest['tables']['hostFirmware']['columns']['hfVersionFormat'] ?? null)
);
$t->check(
    'every ORM field is a manifest column',
    (function () use ($manifest) {
        $fields = (new \ReflectionClass(HostFirmware::class))
            ->getProperty('databaseFields');
        $fields->setAccessible(true);
        $cols = array_keys($manifest['tables']['hostFirmware']['columns']);
        $map = $fields->getValue((new \ReflectionClass(HostFirmware::class))->newInstanceWithoutConstructor());
        return [] === array_diff(array_values($map), $cols)
            && [] === array_diff($cols, array_values($map));
    })()
);
$service = (string)file_get_contents($web . '/service/firmware.php');
$t->check(
    'the service answers ## from a shutdown function and reads the body raw',
    false !== strpos($service, "echo '##';")
        && false !== strpos($service, 'register_shutdown_function')
        && false !== strpos($service, "filter_input(INPUT_POST, 'firmware')")
        && false === strpos($service, 'stripAndDecode')
        && false !== strpos($service, 'HostFirmware::refusal(')
);

// ---------------------------------------------------------------------------
// 4. The host page: the tab, the grid feed and the grid script.
// ---------------------------------------------------------------------------
$hostSrc = (string)file_get_contents($web . '/src/Pages/HostManagement.php');
$t->check(
    'the Firmware tab sits right after Disk Health and calls hostFirmware()',
    1 === preg_match(
        "/'id' => 'host-diskhealth',\s*'generator' => function \(\) \{\s*"
        . "\\\$this->hostDiskHealth\(\);\s*\}\s*\],\s*\[[^\]]*?"
        . "'name' => _\('Firmware'\),\s*'id' => 'host-firmware',\s*"
        . "'generator' => function \(\) \{\s*\\\$this->hostFirmware\(\);\s*\}\s*\]/",
        $hostSrc
    )
);
$t->check(
    'the feed takes the host id from the loaded host, never the request',
    1 === preg_match(
        '/function getFirmware\(\).*?\$hostID = \(int\)\$this->obj->get\(\'id\'\);'
        . '.*?sprintf\(\'`hostFirmware`\.`hfHostID` = %d\', \$hostID\)/s',
        $hostSrc
    )
);
$t->check(
    'getFirmware resolves to host.view, like getDiskHealth',
    'host.view' === Authorization::resolvePagePermission('host', 'getFirmware', true)
        && 'host.view' === Authorization::resolvePagePermission('host', 'getFirmware', false)
        && Authorization::resolvePagePermission('host', 'getDiskHealth', true)
            === Authorization::resolvePagePermission('host', 'getFirmware', true)
);
$js = (string)file_get_contents($web . '/management/js/fog/host/fog.host.edit.js');
$block = '';
if (preg_match(
    "/\\\$\('#host-firmware-table'\)\.registerTable\(null, \{(.*?)\n    \}\);/s",
    $js,
    $m
)) {
    $block = $m[1];
}
$t->check('the grid script registers the firmware table', '' !== $block);
preg_match_all("/\\\$\.escapedColumn\('(\w+)'\)/", $block, $cols);
$t->check(
    'the grid has one escaped column for each header, in order, and no raw render',
    ['name', 'vendor', 'version', 'plugin', 'updatable', 'guids', 'status', 'date'] === $cols[1]
        && false === strpos($block, 'render:')
        && 8 === substr_count($block, '$.escapedColumn')
);
$t->check(
    'the grid asks getFirmware and shows the translated empty state',
    false !== strpos($block, '&sub=getFirmware&id=')
        && false !== strpos($block, "emptyTable: \$('#host-firmware-empty').text()")
);

$t->finish();
