<?php

use FOG\Db\SchemaReconciler;
use FOG\Items\Inventory;
use FOG\Items\User;
use FOG\Service\NodeWrites;
use FOG\Util\HardwareCompliance;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware compliance DB: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('hwcompliance');
$tests = new FogChecks();
// The manifest fixture creates tables without constraints. Apply the native
// imaging-history and hardware-model constraints exercised by the deletes.
foreach ([15, 23] as $group) {
    $tests->check('native deletion constraints are present', true === SchemaReconciler::applyConstraints($group));
}
$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (10, 'Classroom'), (11, 'Hidden'), (12, 'Mixed')");
$pdo->exec("INSERT INTO hardwareModels (hwmID, hwmName) VALUES (1, 'Expected model')");
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostHardwareModelID) VALUES
    (1, 'reference', 1), (2, 'different', 1), (3, 'hidden-host', 1), (4, 'missing', NULL)");
$pdo->exec('INSERT INTO groupMembers (gmGroupID, gmHostID) VALUES (10,1),(10,2),(10,4),(11,3),(12,1),(12,3)');
$tables = ['hardwareComplianceGroups', 'hardwareComplianceModels', 'hardwareComplianceRevisions', 'hardwareComplianceProfiles'];
foreach ($tables as $table) {
    $pdo->exec("DROP TABLE `$table`");
}
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh4670-hardware-compliance.php';
for ($run = 0; $run < 2; $run++) {
    foreach ($step['run']() as $operation) {
        if (is_string($operation)) {
            $pdo->exec(portableCreate($pdo, $operation));
        } else {
            $tests->check('compliance foreign key application succeeds', true === $operation());
        }
    }
}
$tests->check('migration preserves existing hosts and membership', 4 === (int)$pdo->query('SELECT COUNT(*) FROM hosts')->fetchColumn()
    && 6 === (int)$pdo->query('SELECT COUNT(*) FROM groupMembers')->fetchColumn());
$insert = $pdo->prepare('INSERT INTO inventory (iHostID, iSysproduct, iCpuversion, iMem) VALUES (?, ?, ?, ?)');
foreach ([1 => 'Model AB', 2 => 'Model BC', 3 => 'Model AB', 4 => 'Model AB'] as $id => $product) {
    $insert->execute([$id, $product, 'Processor Alpha', 'MemTotal: 16252928 kB']);
    if ($id < 4) {
        Inventory::recordCollected($id, true, [
            'sysproduct' => $product,
            'cpuversion' => 'Processor Alpha',
            'mem' => 'MemTotal: 16252928 kB'
        ]);
    }
}
$now = HardwareCompliance::storageNow();
$stale = HardwareCompliance::niceDate()->modify('-40 days')->format('Y-m-d H:i:s');
$link = $pdo->prepare('INSERT INTO hostImagingRates (hirHostID, hirTaskTypeID, hirLinkMbps, hirRecordedAt, hirRateBytes) VALUES (?, 1, ?, ?, ?)');
foreach ([[1, 100, $now, 0], [1, 1000, $now, 10000000], [1, null, $now, 0],
    [2, 100, $now, 125000000], [4, 1000, $stale, 0]] as $rate) {
    $link->execute($rate);
}
$profile = static function (string $field, string $op, $value): array {
    return [['name' => 'Standard', 'rules' => [['metric' => $field, 'op' => $op, 'values' => [$value]]]]];
};
$id = HardwareCompliance::save(0, 0, 'Classroom network', $profile('link', 'min', '1000'));
HardwareCompliance::assign($id, 'group', 10, true);
$base = HardwareCompliance::save(0, 0, 'Manufacturer model', $profile('product', 'eq', 'Model AB'));
HardwareCompliance::assign($base, 'hardwaremodel', 1, true);
$filters = ['group' => 10, 'model' => 0, 'profile' => 0, 'age' => 30, 'host' => '', 'state' => '', 'metric' => '', 'reason' => ''];
$report = array_column(HardwareCompliance::report($filters), null, 'host');
$tests->check('group only reports its hosts, in name order', ['different', 'missing', 'reference'] === array_keys($report));
$tests->check('most recent suitable row wins even with a later null at tied time', 'Compliant' === $report['reference']['state']);
$tests->check('different hardware and slower imaging link are deviations', 'Non-compliant' === $report['different']['state']);
$slowLink = array_column($report['different']['rows'], null, 'metric')['link'];
$tests->check('100 Mbps link fails a 1 Gbps rule even when recorded throughput reaches 1 Gbps',
    'Non-compliant' === $slowLink['state'] && 100 === (int)$slowLink['observed'] && $now === $slowLink['time']);
$tests->check('old imaging observation remains unknown', 'Unknown' === $report['missing']['state']
    && 'stale_observation' === $report['missing']['rows'][0]['reason']
    && $stale === $report['missing']['rows'][0]['time']);
$tests->check('filters use evaluated status and reason', ['missing'] === array_column(HardwareCompliance::report(array_replace(
    $filters,
    ['state' => 'Unknown', 'reason' => 'stale_observation']
)), 'host'));
$tests->check('metric and reason must describe the same report row', [] === HardwareCompliance::report(array_replace(
    $filters,
    ['metric' => 'product', 'reason' => 'stale_observation']
)));
$suggestions = array_column(HardwareCompliance::reference(10, 1, 30), null, 'metric');
$tests->check('reference proposes valid observed values and link minimum', ['product', 'cpu', 'fos_ram', 'link'] === array_keys($suggestions)
    && [1000] === $suggestions['link']['values'] && 'min' === $suggestions['link']['op']);
$tests->check('reference ignores imported evidence and old measurements', [] === HardwareCompliance::reference(10, 4, 30));
$testRefusal = static function (int $code, callable $work): bool {
    try {
        $work();
        return false;
    } catch (\Exception $error) {
        return $code === $error->getCode();
    }
};
$tests->check('reference must belong to selected group', $testRefusal(404, static function (): void {
    HardwareCompliance::reference(10, 3, 30);
}));
$tests->check('stale profile revisions cannot overwrite current rules', $testRefusal(409, static function () use ($id, $profile): void {
    HardwareCompliance::save($id, 2, 'Classroom network', $profile('link', 'min', '10'));
}));
$conflict = HardwareCompliance::save(0, 0, 'Different model', $profile('product', 'eq', 'Model BC'));
$tests->check('contradictory existing assignment rolls back', $testRefusal(409, static function () use ($conflict): void {
    HardwareCompliance::assign($conflict, 'group', 10, true);
}) && [] === HardwareCompliance::attachments($conflict));
$pdo->exec('INSERT INTO hardwareComplianceGroups (hcaTargetID,hcaProfileID) VALUES (10,' . $conflict . ')');
$runtime = array_column(HardwareCompliance::report($filters), null, 'host');
$tests->check('existing conflicts explain the visible sources', 'policy_conflict' === $runtime['reference']['reason']
    && in_array('Different model (Group / Classroom)', $runtime['reference']['profiles'], true));
$pdo->exec('DELETE FROM hardwareComplianceGroups WHERE hcaProfileID = ' . $conflict);
$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (13, 'Disposable')");
HardwareCompliance::assign($id, 'group', 13, true);
$pdo->exec('DELETE FROM `groups` WHERE groupID = 13');
$tests->check('deleting a native group removes its link but retains the profile', [10] === array_map(
    'intval',
    array_column(HardwareCompliance::attachments($id), 'id')
));
$pdo->exec("UPDATE inventory SET iSysproduct = 'Model changed manually' WHERE iHostID = 1");
$tests->check('a manual edit cannot inherit native observation time', !in_array('product', array_column(HardwareCompliance::reference(10, 1, 30), 'metric'), true));

$retired = HardwareCompliance::save(0, 0, 'Retired example', $profile('cpu', 'eq', 'Processor Alpha'));
HardwareCompliance::assign($retired, 'group', 10, true);
HardwareCompliance::assign($retired, 'hardwaremodel', 1, true);
HardwareCompliance::save($retired, 1, 'Retired example', $profile('cpu', 'eq', 'Processor Alpha'));
$tests->check('a stale editor cannot remove a newer policy', $testRefusal(409, static function () use ($retired): void {
    HardwareCompliance::retire($retired, 1);
}));
HardwareCompliance::retire($retired, 2);
$tests->check('removal withdraws the profile and both assignments', !isset(array_column(HardwareCompliance::profiles(), null, 'id')[$retired])
    && [] === HardwareCompliance::attachments($retired));
$tests->check('removal retains published revisions and audits the detached targets', 2 === (int)$pdo->query(
    'SELECT COUNT(*) FROM hardwareComplianceRevisions WHERE hcrProfileID = ' . $retired
)->fetchColumn() && 7 === (int)$pdo->query(
    "SELECT COUNT(*) FROM auditLog WHERE alType = 'hardwarecompliance.change' AND alSubjectID = " . $retired
)->fetchColumn());
$tests->check('an archived profile cannot be reopened by posting revision zero', $testRefusal(409, static function () use ($retired, $profile): void {
    HardwareCompliance::save($retired, 0, 'Retired example', $profile('cpu', 'eq', 'Processor Alpha'));
}));

$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (14, 'Large synthetic group')");
$pdo->exec("INSERT INTO hardwareModels (hwmID, hwmName) VALUES (2, 'Temporary model')");
for ($first = 100; $first < 5200; $first += 100) {
    $values = [];
    $members = [];
    foreach (range($first, $first + 99) as $host) {
        $values[] = "($host, 'synthetic-$host', 2)";
        $members[] = "(14,$host)";
    }
    $pdo->exec('INSERT INTO hosts (hostID, hostName, hostHardwareModelID) VALUES ' . implode(',', $values));
    $pdo->exec('INSERT INTO groupMembers (gmGroupID,gmHostID) VALUES ' . implode(',', $members));
}
HardwareCompliance::assign($id, 'group', 14, true);
HardwareCompliance::assign($base, 'hardwaremodel', 2, true);
$link->execute([5199, 100, $now, 125000000]);
$largeFilters = array_replace($filters, ['group' => 14]);
$total = 0;
HardwareCompliance::eachReportedHost($largeFilters, static function (array $host) use (&$total): void {
    $total += 2 === count($host['profiles']) ? 1 : 0;
});
$tests->check('all hosts beyond the former limit are evaluated with both profiles', 5100 === $total);
$tests->check('evaluated filters reach hosts beyond the first batch', ['synthetic-5199'] === array_column(
    HardwareCompliance::report(array_replace($largeFilters, ['state' => 'Non-compliant', 'metric' => 'link'])),
    'host'
));
$pdo->exec('DELETE FROM hosts WHERE hostID = 5199');
$tests->check('native host deletion removes the host and its imaging measurement', 0 === (int)$pdo->query(
    'SELECT COUNT(*) FROM hostImagingRates WHERE hirHostID = 5199'
)->fetchColumn() && [] === HardwareCompliance::report(array_replace($largeFilters, ['host' => 'synthetic-5199'])));
$pdo->exec('DELETE FROM hardwareModels WHERE hwmID = 2');
$tests->check('deleting a native model clears the host model, removes its link and retains the profile', 0 === (int)$pdo->query(
    'SELECT COUNT(*) FROM hosts WHERE hostHardwareModelID = 2'
)->fetchColumn() && [1] === array_map(
    'intval',
    array_column(HardwareCompliance::attachments($base), 'id')
));

FogTestHarness::setStatic(NodeWrites::class, '_node', true);
try {
    $tests->check('storage nodes refuse profile and assignment writes before the transaction',
        !HardwareCompliance::canEdit() && !HardwareCompliance::canAssign('group')
        && $testRefusal(403, static function () use ($profile): void {
            HardwareCompliance::save(0, 0, 'Node profile', $profile('link', 'min', '1000'));
        }) && $testRefusal(403, static function () use ($id): void {
            HardwareCompliance::retire($id, 1);
        }) && $testRefusal(403, static function () use ($id): void {
            HardwareCompliance::assign($id, 'group', 10, false);
        }));
} finally {
    FogTestHarness::setStatic(NodeWrites::class, '_node', null);
}

$pdo->exec("INSERT INTO users (uId, uName, uPass) VALUES (2, 'scoped', 'fixture')");
$pdo->exec("INSERT INTO sites (siteID, siteName) VALUES (1, 'Visible'), (2, 'Other')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (1, 2)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (1,1),(2,2),(2,3),(1,4)');
$pdo->exec('INSERT INTO siteGroupMembers (sgmSiteID, sgmGroupID) VALUES (1,10),(2,11),(1,12)');
foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $property => $value) {
    FogTestHarness::setStatic('SiteScope', $property, $value);
}
FogTestHarness::setStatic('Authorization', '_permCache', [
    1 => ['*'], 2 => ['host.view', 'group.view', 'group.edit', 'hardwaremodel.view', 'hardwaremodel.edit']
]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(2));
$tests->check('site scope precedes group filter and counts', ['missing', 'reference'] === array_column(
    HardwareCompliance::report($filters),
    'host'
));
$tests->check('hidden group is not discoverable through filtering', $testRefusal(404, static function () use ($filters): void {
    HardwareCompliance::report(array_replace($filters, ['group' => 11]));
}));
$tests->check('scoped editor cannot create global policies or copy reference data', !HardwareCompliance::canEdit()
    && $testRefusal(403, static function (): void {
        HardwareCompliance::reference(10, 1, 30);
    }));
$tests->check('scoped editor cannot remove a policy', $testRefusal(403, static function () use ($id): void {
    HardwareCompliance::retire($id, 1);
}));
$tests->check('delegated group editor cannot assign over mixed site membership', $testRefusal(403, static function () use ($id): void {
    HardwareCompliance::assign($id, 'group', 12, true);
}));
$tests->check('the report creates no tasks', 0 === (int)$pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn());
$tests->finish();
