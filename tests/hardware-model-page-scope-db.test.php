<?php
/**
 * The Hardware Models page keeps a site-scoped user inside their hosts
 * (#2651, ADR 0056 D9), through the real page against a real scratch
 * database.
 *
 * THE RISK. The page lists hosts and writes their model. For a user who
 * reaches only some hosts through a site:
 *  - the host count of the model list counts hosts the user cannot see;
 *  - the Hosts tab lists a host outside the scope;
 *  - the unassigned view lists a host outside the scope, with its inventory
 *    strings;
 *  - Apply rules now writes the model of a host outside the scope.
 *
 * The world: site 10 holds hosts 1, 2 and 5. Site 11 holds hosts 3 and 4.
 * User 2 reaches site 10 and holds the hardware model and host permissions.
 * Model 1 (T580) has an exact rule for a Lenovo ThinkPad T580.
 *  - host 1 (site 10): model 1, T580 inventory
 *  - host 2 (site 10): no model, Dell inventory
 *  - host 3 (site 11): model 1, Dell inventory (Apply would remove it)
 *  - host 4 (site 11): no model, T580 inventory (Apply would set it)
 *  - host 5 (site 10): no model, T580 inventory
 *  - hosts 6 and 7 (site 10): temporary firmware hosts, in no list
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-page-scope-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\HardwareModel;
use FOG\Items\User;
use FOG\Pages\HardwareModelManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model page scope db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('hwmscope');
$t = new FogChecks();

/**
 * The real page, stubbed as EfdPageStub says.
 */
class HmsPage extends HardwareModelManagement
{
    use EfdPageStub;

    public function showModel(int $id): void
    {
        $this->obj = new HardwareModel($id);
        $this->hardwaremodelGeneral();
    }
}

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'scoped', 'x')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580')");
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (1, 1, 'sysversion', 'exact', 'THINKPAD T580')"
);
$t580 = ['Lenovo', '20L9', 'ThinkPad T580', ''];
$dell = ['Dell Inc.', 'OptiPlex', '7090', ''];
$host = $pdo->prepare('INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`) VALUES (?, ?, ?)');
$inv = $pdo->prepare(
    'INSERT INTO `inventory` (`iHostID`, `iSysman`, `iSysproduct`, `iSysversion`, `iMbproductname`) VALUES (?, ?, ?, ?, ?)'
);
foreach ([
    1 => ['hms-in-model', 1, $t580],
    2 => ['hms-in-none', null, $dell],
    3 => ['hms-out-model', 1, $dell],
    4 => ['hms-out-none', null, $t580],
    5 => ['hms-in-apply', null, $t580],
] as $id => $h) {
    $host->execute([$id, $h[0], $h[1]]);
    $inv->execute([$id, $h[2][0], $h[2][1], $h[2][2], $h[2][3]]);
}
// Hosts 6 and 7 are temporary firmware hosts in site 10 (#3146): in no list.
$host->execute([6, 'fw-in-model', 1]);
$host->execute([7, 'fw-in-none', null]);
$inv->execute(array_merge([7], $dell));
$pdo->exec('UPDATE `hosts` SET `hostMaintenanceOnly` = 1 WHERE `hostID` IN (6, 7)');
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'hms-a'), (11, 'hms-b')");
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 6), (10, 7)');
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2)');
$pdo->exec(
    'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 1), (10, 2), (10, 5), (11, 3), (11, 4)'
);
foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
    FogTestHarness::setStatic('SiteScope', $prop, $value);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [
    1 => ['*'],
    2 => ['hardwaremodel.view', 'hardwaremodel.edit', 'host.view', 'host.edit'],
]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));

$state = static function ($id) use ($pdo) {
    $r = $pdo->query("SELECT `hostHardwareModelID`, `hostHardwareModelManual` FROM `hosts` WHERE `hostID` = $id")
        ->fetch(\PDO::FETCH_NUM);

    return [null === $r[0] ? null : (int)$r[0], (int)$r[1]];
};
/**
 * Calls a sub of the page and returns its sent body.
 */
$call = static function ($method) {
    efdRequest('hardwaremodel', '', []);
    $GLOBALS['sub'] = 'list';
    $page = new HmsPage();
    try {
        ob_start();
        $page->$method();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();

        return [$sent->status, $sent->body];
    }

    return [0, []];
};
$ids = static function (array $body) {
    $out = array_map('intval', array_column((array)($body['data'] ?? []), 'id'));
    sort($out);

    return $out;
};

list($status, $body) = $call('getModelList');
$count = (int)($body['data'][0]['hosts'] ?? -1);
$t->check("model list: host count is 1 (host 1 only), got $count (status $status)", 200 === $status && 1 === $count);

list($status, $body) = $call('getModelHosts');
$t->check('model hosts: only host 1, got ' . json_encode($ids($body)), 200 === $status && [1] === $ids($body));

list($status, $body) = $call('getUnassignedList');
$t->check('unassigned: hosts 2 and 5, not host 4, got ' . json_encode($ids($body)), 200 === $status && [2, 5] === $ids($body));

// A real temporary host has no inventory row, so the rules never meet one.
$pdo->exec('DELETE FROM `inventory` WHERE `iHostID` = 7');
list($status, $body) = $call('applyrulesPost');
$counts = (array)($body['counts'] ?? []);
$t->check(
    'apply: counts cover the in-scope hosts only, got ' . json_encode($counts) . " (status $status)",
    200 === $status && [
        'changed' => 1,
        'unchanged' => 1,
        'nomatch' => 1,
    ] === $counts
);
$t->check('apply: host 5 got the model, got ' . json_encode($state(5)), [1, 0] === $state(5));
$t->check('apply: out-of-scope host 4 is untouched, got ' . json_encode($state(4)), [null, 0] === $state(4));
$t->check('apply: out-of-scope host 3 keeps its model, got ' . json_encode($state(3)), [1, 0] === $state(3));

$pdo->exec("INSERT INTO hardwareModelFirmwareMinimums (hfmModelID, hfmGuid, hfmVersion, hfmVersionFormat) VALUES (1, '12345678-1111-2222-aaaa-123456789abc', '1.2.3', 'triplet')");
$guid = '12345678-1111-2222-aaaa-123456789abc';
$view = static function (int $user): string {
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($user));
    efdRequest('hardwaremodel', 'edit', []);
    ob_start();
    (new HmsPage())->showModel(1);
    return (string)ob_get_clean();
};
// The rows that a user gets, as [GUID, device name, version, format] each.
$minimums = static function (int $user) use ($call): array {
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($user));
    list($status, $body) = $call('getMinimumList');
    return [$status, array_map(static function ($row) {
        $row = (array)$row;
        return $row['id'] === $row['guid']
            ? [$row['guid'], $row['device'], $row['version'], $row['versionFormat']]
            : $row;
    }, (array)($body['data'] ?? []))];
};
$t->check(
    'the list of minimums takes hardwaremodel.view',
    'hardwaremodel.view' === Authorization::resolvePagePermission('hardwaremodel', 'getMinimumList', false)
);
$editor = $view(2);
$t->check('model edit without firmware approval can see the existing minimum but cannot submit changes',
    [200, [[$guid, '', '1.2.3', 'triplet']]] === $minimums(2)
        && false !== strpos($editor, 'hardwaremodel-minimums-table')
        && false === strpos($editor, 'hardwaremodel-minimum-form'));
$admin = $view(1);
$t->check('the authorized administrator gets the native model minimum form',
    false !== strpos($admin, 'hardwaremodel-minimum-form') && false !== strpos($admin, 'firmwareMinimumGuid'));

// The device names (#3148). Host 1 is in the scope of user 2 and host 3 is not.
$device = $pdo->prepare(
    'INSERT INTO `hostFirmware` (`hfHostID`, `hfDeviceID`, `hfName`, `hfGuids`, `hfVersion`, `hfVersionFormat`) '
    . "VALUES (?, ?, ?, ?, '1.0.0', 'triplet')"
);
$outside = '22222222-1111-2222-aaaa-123456789abc';
$device->execute([1, 'd1', 'Dock <b>in</b>', '11111111-1111-2222-aaaa-123456789abc' . "\n" . $guid]);
$device->execute([3, 'd3', 'Dock outside', $outside]);
$pdo->exec("INSERT INTO hardwareModelFirmwareMinimums (hfmModelID, hfmGuid, hfmVersion, hfmVersionFormat) VALUES (1, '$outside', '2.0.0', 'triplet')");
$named = static function (string $in, string $out) use ($guid, $outside): array {
    return [200, [[$guid, $in, '1.2.3', 'triplet'], [$outside, $out, '2.0.0', 'triplet']]];
};
$t->check('the administrator gets every device name', $named('Dock <b>in</b>', 'Dock outside') === $minimums(1));
$t->check('a user of one site gets no name from a host outside it', $named('Dock <b>in</b>', '') === $minimums(2));
$admin = $view(1);
$t->check(
    'the dialog offers each device with all its GUIDs, as text',
    false !== strpos($admin, 'Dock &lt;b&gt;in&lt;/b&gt; (newest installed version: 1.0.0)')
        && false !== strpos($admin, 'data-guids="[&quot;11111111-1111-2222-aaaa-123456789abc&quot;,&quot;' . $guid . '&quot;]"')
        && false !== strpos($admin, 'Dock outside')
);
// The same user, who may now approve firmware and gets the dialog.
$cache = [
    1 => ['*'],
    2 => ['hardwaremodel.view', 'hardwaremodel.edit', 'host.view', 'host.edit'],
];
$grant = static function (array $perms) use ($cache) {
    FogTestHarness::setStatic('Authorization', '_permCache', [2 => $perms] + $cache);
};
$grant(['hardwaremodel.view', 'hardwaremodel.edit', 'host.view', 'firmware.approve']);
$html = $view(2);
$t->check(
    'the dialog of a user of one site offers no device from outside it',
    false !== strpos($html, 'Dock &lt;b&gt;in') && false === strpos($html, 'Dock outside') && false === strpos($html, $outside)
);
$grant(['hardwaremodel.view', 'hardwaremodel.edit', 'firmware.approve']);
$html = $view(2);
$t->check(
    'without host.view there is no device name, and the dialog has no device',
    $named('', '') === $minimums(2) && false !== strpos($html, 'hardwaremodel-minimum-form')
        && false === strpos($html, 'firmware-minimum-device') && false === strpos($html, 'Dock')
);
FogTestHarness::setStatic('Authorization', '_permCache', $cache);

// A read that fails is an error, and the rest of the General tab still opens.
$pdo->exec('RENAME TABLE hardwareModelFirmwareMinimums TO hmsAway');
$pdo->exec('CREATE TABLE hardwareModelFirmwareMinimums (x int)');
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$failed = $call('getMinimumList');
$t->check(
    'a failed read is a 500 with its reason, and no list, got ' . json_encode($failed),
    500 === $failed[0] && 'The firmware minimums could not be read. Try again.' === ($failed[1]['error'] ?? '')
        && !isset($failed[1]['data'])
);
$t->check('and the General tab still opens', false !== strpos($view(1), 'hardwaremodel-general-form'));
$pdo->exec('DROP TABLE hardwareModelFirmwareMinimums');
$pdo->exec('RENAME TABLE hmsAway TO hardwareModelFirmwareMinimums');
$pdo->exec("DELETE FROM hardwareModelFirmwareMinimums WHERE hfmGuid = '$outside'");

$posted = [
    'firmwareMinimumGuid' => '12345678-1111-2222-aaaa-123456789abc',
    'firmwareMinimumVersion' => '1.2.4',
    'firmwareMinimumFormat' => 'triplet',
];
$postMinimum = static function (int $user, array $fields): int {
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($user));
    return efdPost(HmsPage::class, 'hardwaremodel', 'hardwaremodel-minimums', $fields)[0];
};
$version = static function () use ($pdo) {
    return $pdo->query('SELECT hfmVersion FROM hardwareModelFirmwareMinimums WHERE hfmModelID = 1')->fetchColumn();
};
$denied = $postMinimum(2, $posted);
$t->check("a direct model form post needs firmware approval ($denied)", 403 === $denied && '1.2.3' === $version());
$saved = $postMinimum(1, $posted);
$t->check("the administrator can save a minimum through the model form ($saved)", 202 === $saved && '1.2.4' === $version());
$removed = $postMinimum(1, $posted + ['firmwareMinimumRemove' => '1']);
$t->check("the administrator can remove a minimum through the model form ($removed)", 202 === $removed && false === $version());
$t->check('both model form changes are audited', 2 === (int)$pdo->query(
    "SELECT COUNT(*) FROM auditLog WHERE alType = 'hardwaremodel.firmwareminimum' AND alSubjectID = 1"
)->fetchColumn());
$t->finish();
