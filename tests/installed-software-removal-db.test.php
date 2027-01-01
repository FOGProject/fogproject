<?php
/**
 * Exercise the Installed Software picker and host Absent mutation on a scratch database.
 *
 * PHP version 7.4+
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP installed software removal DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

use FOG\Agent\SoftwareSet;
use FOG\Assign\InstalledSoftwareRemoval;
use FOG\Assign\Resolver;
use FOG\Items\Host;
use FOG\Pages\HostManagement;
use FOG\Router\Problem;

$pdo = efdBoot('installed_software_removal');

class InstalledSoftwareRemovalPage extends HostManagement
{
    use EfdPageStub;
}

$checks = new FogChecks();
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh2145-installed-software-mappings.php';
// Recreate this scratch table through the real named step and run it twice.
$pdo->exec('DROP TABLE IF EXISTS `installedSoftwareMappings`');
foreach ([1, 2] as $run) {
    foreach ($step['run']() as $sql) {
        $pdo->exec($sql);
    }
}
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'dual-boot'), (2, 'second-host')");
$pdo->exec("INSERT INTO hostAgents (haHostID, haOS, haVersion, haFingerprint) VALUES "
    . "(1, 'windows', '0.1.51', 'a'), (1, 'linux', '0.1.51', 'b'), "
    . "(2, 'windows', '0.1.51', 'c')");
$pdo->exec("INSERT INTO hostSoftware (hsID, hsHostID, hsOS, hsSource, hsName, hsVersion) VALUES "
    . "(1, 1, 'windows', 'registry', 'Example App', '1'), (2, 1, 'linux', 'dpkg', 'Example App', '1'), "
    . "(3, 2, 'windows', 'registry', 'Example App', '2'), (4, 1, 'linux', 'rpm', 'Example RPM', '1')");
$pdo->exec("INSERT INTO software (swID, swName, swBackend, swPackage, swState, swEnabled) VALUES "
    . "(1, 'Store package', 'winget', 'Example.App', 'present', 1), "
    . "(2, 'Linux package', 'flatpak', 'org.example.App', 'present', 1), "
    . "(3, 'Alternate store entry', 'winget', 'Example.App', 'present', 1), "
    . "(4, 'Custom package', 'snapin', 'custom-app', 'present', 1), "
    . "(5, 'Snap package', 'snap', 'example-snap', 'present', 1)");
$pdo->exec("INSERT INTO snapins (sID, sName, sFilePath, sEnabled, sOS) VALUES (1, 'remove custom app', 'dummy.ps1', 1, 'windows')");
$pdo->exec("UPDATE software SET swUninstallSnapinID=1, swDetectType='msi', "
    . "swDetectValue='{12345678-90AB-CDEF-1234-567890ABCDEF}' WHERE swID=4");
$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (1, 'example group')");
$pdo->exec("INSERT INTO groupMembers (gmHostID, gmGroupID) VALUES (1, 1), (2, 1)");
$pdo->exec("INSERT INTO groupSoftwareAssoc (gswaGroupID, gswaSoftwareID, gswaState) VALUES (1, 1, 'present')");
$pdo->exec("INSERT INTO bundles (bID, bName) VALUES (1, 'example bundle')");
$pdo->exec("INSERT INTO bundleItems (biBundleID, biType, biItemID, biState) VALUES (1, 'software', 4, 'present')");
$pdo->exec("INSERT INTO bundleAssoc (baHostID, baBundleID) VALUES (1, 1), (2, 1)");

$request = static function (string $method, int $host, int $row, $software = null): EfdSent {
    $GLOBALS['filter_input_fixture'][INPUT_GET] = ['id' => $host, 'row' => $row];
    $GLOBALS['filter_input_fixture'][INPUT_POST] = ['row' => $row, 'software' => $software];
    $page = (new \ReflectionClass(InstalledSoftwareRemovalPage::class))->newInstanceWithoutConstructor();
    try {
        $page->{$method}();
    } catch (EfdSent $sent) {
        return $sent;
    }
    throw new \RuntimeException('Expected an installed software response');
};

$picker = $request('getInstalledSoftwareRemoval', 1, 1);
$choices = array_column($picker->body['choices'] ?? [], null, 'id');
$checks->check('Windows picker includes WinGet', 200 === $picker->status && isset($choices[1]) && null === $choices[1]['reason']);
$checks->check('Windows picker includes a Windows-only custom package', isset($choices[4]) && null === $choices[4]['reason']);
$checks->check('Windows picker omits Flatpak and Snap', !isset($choices[2]) && !isset($choices[5]));
$linux = $request('getInstalledSoftwareRemoval', 1, 2);
$linuxChoices = array_column($linux->body['choices'] ?? [], null, 'id');
$checks->check('Linux sibling cannot select WinGet or the custom Windows snapin', !empty($linuxChoices[1]['reason']) && !empty($linuxChoices[4]['reason']));
$checks->check('Linux sibling cannot select Flatpak or Snap', !isset($linuxChoices[2]) && !isset($linuxChoices[5]));
$checks->check('Linux picker explains the inventory mismatch', 'No software backend removes dpkg or RPM packages yet.' === ($linuxChoices[1]['reason'] ?? null));
$checks->check('picker refuses a row from another host', 404 === $request('getInstalledSoftwareRemoval', 2, 1)->status);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.view', 'software.view']]);
$checks->check('a host viewer cannot load the removal picker', 403 === $request('getInstalledSoftwareRemoval', 1, 1)->status);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.edit']]);
$checks->check('picker requires software view permission', 403 === $request('getInstalledSoftwareRemoval', 1, 1)->status);
$checks->check('mutation requires software view permission', 403 === $request('removeInstalledSoftwarePost', 1, 1, 1)->status);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$checks->check('mutation refuses a row from another host', 404 === $request('removeInstalledSoftwarePost', 2, 1, 1)->status);
$checks->check('mutation refuses a missing package selection', 400 === $request('removeInstalledSoftwarePost', 1, 1)->status);
$checks->check('mutation refuses an incompatible package', 422 === $request('removeInstalledSoftwarePost', 1, 1, 2)->status);
foreach ([2 => 'dpkg', 4 => 'rpm'] as $rowID => $source) {
    foreach ([1 => 'WinGet', 2 => 'Flatpak', 4 => 'Snapin', 5 => 'Snap'] as $packageID => $backend) {
        $refused = $request('removeInstalledSoftwarePost', 1, $rowID, $packageID);
        $checks->check("$source cannot schedule $backend removal", 422 === $refused->status
            && 'No software backend removes dpkg or RPM packages yet.' === ($refused->body['error'] ?? null));
    }
}
$checks->check('refused writes leave no mappings or host overrides', 0 === (int)$pdo->query('SELECT COUNT(*) FROM softwareAssoc')->fetchColumn()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM installedSoftwareMappings')->fetchColumn());

// A fault is in the log with its label, and the answer has only the generic
// text (#4622). The stub replaces jsonSend(), so its reference is not here.
$logFile = tempnam(sys_get_temp_dir(), 'isr-log-') ?: exit(1);
register_shutdown_function(static function () use ($logFile) {
    @unlink($logFile);
});
$logged = static function (string $method, int $host, int $row, int $software) use ($request, $logFile): array {
    file_put_contents($logFile, '');
    $before = ini_set('error_log', $logFile);
    $sent = $request($method, $host, $row, $software);
    ini_set('error_log', (string)$before);
    return [$sent, (string)file_get_contents($logFile)];
};
$faults = [
    'getInstalledSoftwareRemoval' => 'software removal picker: RuntimeException: Installed software removal query failed',
    'removeInstalledSoftwarePost' => 'software removal: PDOException: SQLSTATE[42S02]'
];
$pdo->exec('RENAME TABLE `hostSoftware` TO `hostSoftwareAway`');
foreach ($faults as $method => $entry) {
    list($sent, $log) = $logged($method, 1, 1, 1);
    $checks->check("$method: a fault answers 500 with the generic text only", 500 === $sent->status
        && ['error' => Problem::genericText()] === $sent->body);
    $checks->check("$method: the fault has one log entry, with its label and message: $log", 1 === substr_count($log, 'FOG API ')
        && false !== strpos($log, ': ' . $entry));
}
$checks->check('the log entry of the removal names the table', false !== strpos($log, 'hostSoftware'));
$pdo->exec('RENAME TABLE `hostSoftwareAway` TO `hostSoftware`');
foreach (array_keys($faults) as $method) {
    list($sent, $log) = $logged($method, 2, 1, 1);
    $checks->check("$method: a refused row keeps its sentence, and is not in the log", 404 === $sent->status
        && ['error' => 'That installed software record is no longer available for this host.'] === $sent->body
        && '' === $log);
}
list($sent, $log) = $logged('removeInstalledSoftwarePost', 1, 1, 2);
$checks->check('an incompatible package keeps its sentence, and is not in the log', 422 === $sent->status
    && ['error' => 'This software backend cannot remove packages from the reported inventory source.'] === $sent->body
    && '' === $log);

for ($attempt = 0; $attempt < 2; $attempt++) {
    $checks->check('successful explicit removal or repeat', 200 === $request('removeInstalledSoftwarePost', 1, 1, 1)->status);
}
$checks->check('one direct Absent assignment after a retry', 1 === (int)$pdo->query("SELECT COUNT(*) FROM softwareAssoc WHERE swaHostID=1 AND swaState='absent'")->fetchColumn());
$checks->check('package global state remains Present', 'present' === $pdo->query('SELECT swState FROM software WHERE swID=1')->fetchColumn());
$checks->check('inventory stays open until a new report', 4 === (int)$pdo->query('SELECT COUNT(*) FROM hostSoftware WHERE hsRemovedAt IS NULL')->fetchColumn());
$resolved = Resolver::resolveSoftwareDetail([1, 2]);
$checks->check('direct Absent beats group Present for the selected host only', 'absent' === $resolved[1][0]['effective'] && 'present' === $resolved[2][0]['effective']);
$checks->check('native desired state carries Absent', 'absent' === SoftwareSet::desired(new Host(1), true)['entries'][0]['state']);
$checks->check('legacy agents are not sent the non-Chocolatey assignment', [] === SoftwareSet::desired(new Host(1), false)['entries']);
$other = $request('getInstalledSoftwareRemoval', 2, 3);
$otherChoices = array_column($other->body['choices'] ?? [], null, 'id');
$checks->check('a second host with another observed version gets the suggestion only', !empty($otherChoices[1]['suggested'])
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM softwareAssoc WHERE swaHostID=2')->fetchColumn());
$checks->check('the same name under another source has no mapping', 0 === InstalledSoftwareRemoval::suggestion(InstalledSoftwareRemoval::observation(1, 2)));

$pdo->exec('UPDATE snapins SET sEnabled=0 WHERE sID=1');
$checks->check('disabled uninstall snapin is refused on confirmation', 422 === $request('removeInstalledSoftwarePost', 1, 1, 4)->status);
$pdo->exec("UPDATE snapins SET sEnabled=1, sOS='' WHERE sID=1");
$unrestricted = $request('getInstalledSoftwareRemoval', 1, 1);
$unrestrictedChoices = array_column($unrestricted->body['choices'] ?? [], null, 'id');
$checks->check('picker explains an unrestricted uninstall snapin', !empty($unrestrictedChoices[4]['reason']));
$checks->check('an unrestricted uninstall snapin is refused on confirmation', 422 === $request('removeInstalledSoftwarePost', 1, 1, 4)->status);
$pdo->exec("UPDATE snapins SET sOS='linux' WHERE sID=1");
$checks->check('an uninstall snapin limited to a different OS is refused', 422 === $request('removeInstalledSoftwarePost', 1, 1, 4)->status);
$pdo->exec("UPDATE snapins SET sOS='windows' WHERE sID=1");
$checks->check('an eligible custom Snapin package can be set Absent', 200 === $request('removeInstalledSoftwarePost', 1, 1, 4)->status);
$firstStates = array_column(Resolver::resolveSoftwareDetail([1])[1], 'effective', 'id');
$secondStates = array_column(Resolver::resolveSoftwareDetail([2])[2], 'effective', 'id');
$checks->check('Windows removal overrides a bundle for only the selected host', 'absent' === $firstStates[4] && 'present' === $secondStates[4]);
$entries = array_column(SoftwareSet::desired(new Host(1), true)['entries'], null, 'id');
$checks->check('native desired state carries the uninstall snapin', 'absent' === $entries[4]['state']
    && 1 === $entries[4]['snapin']['uninstall']['id']);
SoftwareSet::report(new Host(1), 4, ['status' => 'removed', 'exit_code' => 0]);
$checks->check('the existing Software Status row records removal', 'removed' === $pdo->query(
    'SELECT sstStatus FROM softwareStatus WHERE sstHostID=1 AND sstSoftwareID=4'
)->fetchColumn());
SoftwareSet::report(new Host(1), 4, ['status' => 'converged', 'exit_code' => 0]);
$checks->check('the existing Software Status row also records convergence', 'converged' === $pdo->query(
    'SELECT sstStatus FROM softwareStatus WHERE sstHostID=1 AND sstSoftwareID=4'
)->fetchColumn());

$pdo->exec("UPDATE softwareAssoc SET swaSequence=10 WHERE swaHostID=1 AND swaSoftwareID=1");
$pdo->exec("INSERT INTO softwareAssoc (swaHostID, swaSoftwareID, swaSequence, swaState) VALUES (1, 3, 1, 'present')");
$checks->check('a higher-precedence direct entry prevents a misleading Remove success', 409 === $request('removeInstalledSoftwarePost', 1, 1, 1)->status);
$checks->check('shadowed removal leaves the previous suggestion', 4 === InstalledSoftwareRemoval::suggestion(InstalledSoftwareRemoval::observation(1, 1)));
$pdo->exec("UPDATE hostSoftware SET hsRemovedAt=NOW() WHERE hsID=1");
$checks->check('mutation refuses a closed inventory observation', 404 === $request('removeInstalledSoftwarePost', 1, 1, 4)->status);
$pdo->exec('DELETE FROM software WHERE swID=4');
$checks->check('deleting a package clears its suggestion', 0 === InstalledSoftwareRemoval::suggestion(InstalledSoftwareRemoval::observation(2, 3)));
$checks->finish();
