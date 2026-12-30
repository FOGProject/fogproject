<?php
/**
 * The two grids of the Host devices card against a real database (#4128).
 *
 * By host lists one row for each host, with counts made in SQL. The risks: a
 * device with two offered releases counts twice, a host that never reported
 * vanishes, a search by a device repeats the host or changes its counts, the
 * site limit misses one of the two record counts, and paging repeats or skips
 * a host. All of these are in the SQL, so this runs FirmwareApproval against
 * real tables.
 *
 * Set FOG_TEST_DSN and, if needed, FOG_TEST_USER and FOG_TEST_PASS.
 *
 * Usage: FOG_TEST_DSN=... php tests/firmware-hosts-grid-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP firmware hosts grid: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\RouteQuery;
use FOG\Util\FirmwareApproval;

require_once __DIR__ . '/lib/edit-field-db.php';

// efdBoot() names the database with getmypid().
$pdo = efdBoot('firmwarehosts');
$t = new FogChecks();

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`, `hwmFirmwarePolicy`) VALUES (1, 'Model Q', 'none')");
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostPending`, `hostMaintenanceOnly`) VALUES
        (12, 'alpha', 1, 0, 0), (13, 'beta', NULL, 0, 0), (14, 'gamma', NULL, 0, 0), (15, 'delta', NULL, 0, 0),
        (16, 'pending-reported', NULL, 1, 0), (17, 'pending-silent', NULL, 1, 0),
        (18, 'temporary', NULL, 0, 1), (20, 'remote', NULL, 0, 0)"
);
// The BIOS dates sort differently as SMBIOS text and by time. beta has none.
$pdo->exec(
    "INSERT INTO `inventory` (`iHostID`, `iSysman`, `iSysproduct`, `iOtherTag`, `iBiosvendor`, `iBiosversion`, `iBiosdate`) VALUES
        (12, 'Dell', '  ', 'INV-A', 'LENOVO', ' DJCN24WW ', ' 03/14/2022 '),
        (14, 'Acer', 'G', '', 'AMI', '<b>F1</b>', '12/01/2021'),
        (15, 'Acer', 'D', '', '', '  ', 'unknown'),
        (20, 'Acer', 'R', '', 'Phoenix', 'RMCN58WW', '13/45/2020')"
);
// Only the installed version of gamma has a "2" in it.
$pdo->exec(
    "INSERT INTO `hostFirmware` (`hfHostID`, `hfDeviceID`, `hfName`, `hfVendor`, `hfVersion`, `hfDate`) VALUES
        (12, 'bios', 'System BIOS', 'Dell Inc.', '1.0', '1999-11-30 03:00:00'),
        (12, 'tpm', 'TPM', 'Infineon', '7.1', '1999-10-30 10:00:00'),
        (12, 'ssd', 'SSD', 'Samsung', '5.5', '1999-10-30 10:00:00'),
        (13, 'bios', 'System BIOS', 'HP', '1.0', '1999-10-30 10:00:00'),
        (13, 'tpm', 'TPM', 'Infineon', '7.1', '1999-10-30 10:00:00'),
        (14, 'tpm', 'TPM', 'Nuvoton', '2.0', '1999-10-31 10:00:00'),
        (16, 'nic', 'Network card', 'Intel', '8.0', '1999-10-30 10:00:00'),
        (18, 'tpm', 'TPM', 'Infineon', '7.1', '1999-10-30 10:00:00'),
        (20, 'tpm', 'TPM', 'Infineon', '7.1', '1999-10-30 10:00:00')"
);
// gamma: an offer with no version, and one for a device it did not report.
$pdo->exec(
    "INSERT INTO `firmwareOffer` (`foHostID`, `foDeviceID`, `foVersion`, `foGuids`) VALUES
        (12, 'bios', '1.3', 'guid-1'), (12, 'bios', '1.4', 'guid-1'), (12, 'tpm', '7.3', 'guid-3'),
        (14, 'tpm', '', 'guid-3'), (14, 'gone', '9.9', 'guid-9'), (20, 'tpm', '7.3', 'guid-3')"
);

// A request as the By host table sends it.
$keys = [
    'host', 'manufacturer', 'model', 'hardwareModel', 'biosVendor', 'biosVersion', 'biosDate', 'devices', 'updates', 'date', 'policy',
    'device', 'vendor', 'installed', 'offered', 'otherTag1', 'otherTag2'
];
$request = static function (array $more = [], string $counts = 'false') use ($keys): array {
    $columns = [];
    foreach ($keys as $key) {
        $columns[] = [
            'data' => $key,
            'searchable' => 'true',
            'orderable' => in_array($key, ['device', 'vendor', 'installed', 'offered'], true) ? 'false' : 'true',
            'search' => ['value' => ''],
            'globalSearch' => in_array($key, ['devices', 'updates'], true) ? $counts : 'true'
        ];
    }
    return $more + ['columns' => $columns, 'start' => '0', 'length' => '25', 'order' => [['column' => '0', 'dir' => 'asc']]];
};
$search = static function (string $text): array {
    return ['search' => ['value' => $text]];
};
$rule = static function (string $key, string $condition, string ...$value): array {
    return ['searchBuilder' => ['logic' => 'AND', 'criteria' => [
        ['origData' => $key, 'condition' => $condition, 'value' => $value]
    ]]];
};
$ids = static function (array $grid): array {
    return array_map('intval', array_column($grid['data'], 'id'));
};
$regular = RouteQuery::_requestScopeWhere('host', '`hosts`.`hostID`');
// The percent sign must come through the query templates.
$site = "($regular) AND `hosts`.`hostName` LIKE '%' AND `hosts`.`hostID` IN (12, 13)";

$all = FirmwareApproval::hostGrid($regular, $request());
$rows = array_column($all['data'], null, 'id');
$t->check(
    'each regular host is one row, by name',
    [12, 13, 15, 14, 16, 20] === $ids($all)
);
$t->check('both record counts count hosts', 6 === $all['recordsTotal'] && 6 === $all['recordsFiltered']);
$t->check('a pending host that reported firmware is listed', isset($rows[16]) && 1 === $rows[16]['devices']);
$t->check('a pending host that did not report is not listed', !isset($rows[17]));
$t->check('a temporary firmware host is not listed', !isset($rows[18]));
$t->check(
    'three devices, one with two releases and one with one: Devices 3, Updates 2',
    3 === $rows[12]['devices'] && 2 === $rows[12]['updates'] && '2 updates offered' === $rows[12]['updatesText']
);
$t->check('one device with an offer reads 1 update offered', '1 update offered' === $rows[20]['updatesText']);
$t->check(
    'an empty version and an offer for a device that is not reported do not count',
    1 === $rows[14]['devices'] && 0 === $rows[14]['updates'] && 'No update offered' === $rows[14]['updatesText']
);
$t->check(
    'a host without a report says so, and has no Reported date',
    0 === $rows[15]['devices'] && 0 === $rows[15]['updates'] && 'No firmware report' === $rows[15]['updatesText']
        && null === $rows[15]['date'] && !isset($rows[15]['date__display'])
);
$t->check(
    'the host columns read as in the All devices table',
    ['alpha', 12, 'Dell', '(blank)', 'Model Q', 'No firmware updates (inventory only)', 'INV-A'] === [
        $rows[12]['host'], (int)$rows[12]['hostID'], $rows[12]['manufacturer'], $rows[12]['model'],
        $rows[12]['hardwareModel'], $rows[12]['policy'], $rows[12]['otherTag1']
    ] && '(blank)' === $rows[13]['manufacturer'] && '' === $rows[13]['hardwareModel']
);
$bios = static function (int $id) use ($rows): array {
    return [$rows[$id]['biosVendor'] ?? null, $rows[$id]['biosVersion'] ?? null, $rows[$id]['biosDate'] ?? null];
};
$t->check(
    'the BIOS columns come from the inventory, and the date sorts by time',
    ['LENOVO', 'DJCN24WW', '2022-03-14'] === $bios(12) && ['AMI', '<b>F1</b>', '2021-12-01'] === $bios(14)
);
$t->check(
    'a BIOS date that is not a date shows as it is stored, and an empty value is empty',
    ['', '', 'unknown'] === $bios(15) && ['Phoenix', 'RMCN58WW', '13/45/2020'] === $bios(20)
);
$t->check('a host without an inventory has three empty BIOS values', ['', '', ''] === $bios(13));
$types = $all['_searchtypes'];
$t->check(
    'the BIOS columns are text, and can group the list',
    ['string', 'string', 'string'] === [
        $types['biosVendor'] ?? null, $types['biosVersion'] ?? null, $types['biosDate'] ?? null
    ] && [true, true, true] === [
        $all['_groupable']['biosVendor'] ?? null, $all['_groupable']['biosVersion'] ?? null,
        $all['_groupable']['biosDate'] ?? null
    ]
);
$t->check(
    'the counts are numbers, Reported is a date, the device columns are text',
    ['num', 'num', 'date', 'string', 'string', 'string', 'string'] === [
        $types['devices'], $types['updates'], $types['date'],
        $types['device'], $types['vendor'], $types['installed'], $types['offered']
    ]
);

// Reported: the newest date of the host, in the zone and format of the viewer.
$read = static function (string $zone) use ($regular, $request) {
    FogTestHarness::setStatic('FOGBase', '_displayTimeZone', new \DateTimeZone($zone));
    $host = array_column(FirmwareApproval::hostGrid($regular, $request())['data'], null, 'id')[12];
    $devices = array_column(
        FirmwareApproval::hostDeviceGrid(null, ['hostID' => '12'])['data'],
        null,
        'device'
    );
    return [$host['date'], $host['date__display'], $devices['System BIOS']['date'], $devices['System BIOS']['date__display']];
};
$utc = $read('UTC');
$chicago = $read('America/Chicago');
$t->check(
    'Reported is the newest date, moved to the zone of the viewer in both grids',
    ['1999-11-30 03:00:00', '1999-11-29 21:00:00'] === [$utc[0], $chicago[0]]
        && ['1999-11-30 03:00:00', '1999-11-29 21:00:00'] === [$utc[2], $chicago[2]]
);
$t->check(
    'and both carry the text in the format of the viewer',
    '' !== $chicago[1] && $chicago[1] === $chicago[3] && $chicago[1] !== $utc[1] && $chicago[1] !== $chicago[0]
);
FogTestHarness::setStatic('FOGBase', '_displayTimeZone', new \DateTimeZone('UTC'));

// The search box finds a host by its own columns and by its devices.
foreach ([
    'TPM' => [12, 13, 14, 20],
    'Samsung' => [12],
    '5.5' => [12],
    '7.3' => [12, 20],
    '9.9' => [],
    'gamma' => [14],
    'INV-A' => [12],
    'DJCN24WW' => [12],
    'Phoenix' => [20],
    '2021-12' => [14],
] as $text => $expected) {
    $found = FirmwareApproval::hostGrid($regular, $request($search((string)$text)));
    $t->check(
        "a search for $text gives each host once",
        $expected === $ids($found) && count($expected) === $found['recordsFiltered'] && 6 === $found['recordsTotal']
    );
}
$found = array_column(FirmwareApproval::hostGrid($regular, $request($search('SSD')))['data'], null, 'id');
$t->check(
    'a host found by one device keeps its full counts',
    3 === ($found[12]['devices'] ?? null) && 2 === ($found[12]['updates'] ?? null)
);
$found = array_column(FirmwareApproval::hostGrid($regular, $request($search('DJCN24WW')))['data'], null, 'id');
$t->check(
    'and so does a host found by its BIOS version',
    3 === ($found[12]['devices'] ?? null) && 2 === ($found[12]['updates'] ?? null)
);
// Without the BIOS columns: their dates have a "2" too.
$counts = static function (string $flag) use ($request, $search): array {
    $sent = $request($search('2'), $flag);
    $sent['columns'] = array_values(array_filter($sent['columns'], static function ($column) {
        return 0 !== strpos($column['data'], 'bios');
    }));
    return $sent;
};
$t->check(
    'a search for 2 finds a version, not a host with two devices or updates',
    [14] === $ids(FirmwareApproval::hostGrid($regular, $counts('false')))
);
$t->check(
    'without the globalSearch flag the counts would match',
    [12, 13, 14] === $ids(FirmwareApproval::hostGrid($regular, $counts('true')))
);

// The Filter button.
foreach ([
    'Device = TPM lists each host with a TPM once' => [$rule('device', '=', 'TPM'), [12, 13, 14, 20]],
    'Device != TPM lists the hosts with no TPM' => [$rule('device', '!=', 'TPM'), [15, 16]],
    'Offered is empty lists the hosts with no offer' => [$rule('offered', 'null'), [13, 15, 14, 16]],
    'Updates >= 1 compares numbers' => [$rule('updates', '>=', '1'), [12, 20]],
    'Devices = 2 compares numbers' => [$rule('devices', '=', '2'), [13]],
    'Reported after a day compares dates' => [$rule('date', '>', '1999-10-30'), [12, 14]],
    'BIOS version = one version' => [$rule('biosVersion', '=', 'DJCN24WW'), [12]],
    'BIOS vendor is empty lists the hosts with no vendor' => [$rule('biosVendor', 'null'), [13, 15, 16]],
] as $name => [$filter, $expected]) {
    $t->check($name, $expected === $ids(FirmwareApproval::hostGrid($regular, $request($filter))));
}
$offered = FirmwareApproval::hostGrid($regular, $request(['offeredOnly' => 'true']));
$t->check(
    'Update offered only keeps the hosts with an update',
    [12, 20] === $ids($offered) && 2 === $offered['recordsFiltered'] && 6 === $offered['recordsTotal']
);

// Order and paging.
$byUpdates = ['order' => [['column' => '8', 'dir' => 'desc']]];
$t->check(
    'Updates sorts as a number, and the host ID orders equal values',
    [12, 20, 13, 14, 15, 16] === $ids(FirmwareApproval::hostGrid($regular, $request($byUpdates)))
);
$byBiosDate = $ids(FirmwareApproval::hostGrid(
    $regular,
    $request(['order' => [['column' => '6', 'dir' => 'asc']]])
));
$t->check(
    'BIOS date sorts 12/01/2021 before 03/14/2022',
    [13, 16, 20, 14, 12, 15] === $byBiosDate
);
$walk = [];
for ($start = 0; $start < 6; $start += 2) {
    $page = FirmwareApproval::hostGrid(
        $regular,
        $request(['start' => (string)$start, 'length' => '2', 'order' => [['column' => '3', 'dir' => 'asc']]])
    );
    $walk = array_merge($walk, $ids($page));
    $t->check("the page at $start holds two hosts", 2 === count($page['data']) && 6 === $page['recordsFiltered']);
}
$t->check('paging over equal values repeats and skips no host', [13, 14, 15, 16, 20, 12] === $walk);

// The site limit.
$scoped = FirmwareApproval::hostGrid($site, $request());
$t->check(
    'the site limit holds for the rows and both counts',
    [12, 13] === $ids($scoped) && 2 === $scoped['recordsTotal'] && 2 === $scoped['recordsFiltered']
);
$t->check(
    'a search inside the site limit does not find another site',
    [12] === $ids(FirmwareApproval::hostGrid($site, $request($search('7.3'))))
);
$t->check(
    'also not by its BIOS version',
    [12] === $ids(FirmwareApproval::hostGrid($site, $request($search('DJCN24WW'))))
        && [] === $ids(FirmwareApproval::hostGrid($site, $request($search('RMCN58WW'))))
);

// The devices of one host, as the open row reads them.
$deviceSite = '`hostFirmware`.`hfHostID` IN (12, 13)';
$one = FirmwareApproval::hostDeviceGrid(null, ['hostID' => '12']);
$t->check(
    'hostID gives each device and release of that host, by device',
    [['SSD', ''], ['System BIOS', '1.3'], ['System BIOS', '1.4'], ['TPM', '7.3']] === array_map(
        static function ($row) {
            return [$row['device'], $row['offered']];
        },
        $one['data']
    ) && 4 === $one['recordsTotal'] && 4 === $one['recordsFiltered']
);
$t->check(
    'hostID inside the site limit gives rows, outside it none',
    4 === count(FirmwareApproval::hostDeviceGrid($deviceSite, ['hostID' => '12'])['data'])
        && [] === FirmwareApproval::hostDeviceGrid($deviceSite, ['hostID' => '20'])['data']
        && 1 === count(FirmwareApproval::hostDeviceGrid(null, ['hostID' => '20'])['data'])
);
foreach (['an array' => ['12'], 'empty' => '', 'a word' => 'x', 'SQL' => '12 OR 1=1', 'a line end' => "12\n", 'negative' => '-12'] as $name => $bad) {
    $none = FirmwareApproval::hostDeviceGrid(null, ['hostID' => $bad]);
    $t->check("a hostID that is $name gives no row", [] === $none['data'] && 0 === $none['recordsTotal']);
}

// Without hostID the All devices table lists what it did before.
$plain = static function (array $list): array {
    $list = array_map(static function ($row) {
        return array_map('strval', array_intersect_key($row, array_flip([
            'hostID', 'host', 'manufacturer', 'model', 'hardwareModel', 'device',
            'vendor', 'installed', 'offered', 'decision', 'policy'
        ])));
    }, $list);
    foreach ($list as &$row) {
        ksort($row);
        $row = implode('|', $row);
    }
    unset($row);
    sort($list);
    return $list;
};
$devices = FirmwareApproval::hostDeviceGrid($deviceSite, ['start' => '0', 'length' => '25']);
$t->check(
    'without hostID the grid holds the rows of the unpaged read',
    6 === $devices['recordsTotal']
        && $plain(FirmwareApproval::hostDeviceRows($deviceSite)) === $plain($devices['data'])
        && ['alpha', 'alpha', 'alpha', 'alpha', 'beta', 'beta'] === array_column($devices['data'], 'host')
);
$t->check('Reported is a date in the All devices grid too', 'date' === $devices['_searchtypes']['date']);

$t->finish();
