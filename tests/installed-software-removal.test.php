<?php
/**
 * Validate the software removal backend and agent seat matrix.
 *
 * PHP version 7.4+
 */

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('installed-software-removal');

use FOG\Assign\InstalledSoftwareRemoval;
use FOG\Items\Software;

$checks = new FogChecks();
$entry = new Software([
    'id' => 1,
    'name' => 'Example',
    'package' => 'Example.Package',
    'isEnabled' => 1
]);
$windows = ['name' => 'Example', 'os' => 'windows', 'source' => 'registry', 'agentVersion' => '0.1.51'];
$linux = ['name' => 'Example', 'os' => 'linux', 'source' => 'dpkg', 'agentVersion' => 'v0.1.22'];

$entry->set('backend', 'winget');
$checks->check('WinGet is eligible on Windows', null === InstalledSoftwareRemoval::refusal($entry, $windows));
$checks->check('WinGet is refused on Linux', null !== InstalledSoftwareRemoval::refusal($entry, $linux));
$old = ['agentVersion' => '0.1.28'] + $windows;
$checks->check('agent before WinGet support is refused', null !== InstalledSoftwareRemoval::refusal($entry, $old));
$unbound = ['agentVersion' => null] + $windows;
$checks->check('missing matching seat is refused', null !== InstalledSoftwareRemoval::refusal($entry, $unbound));
$ambiguous = ['os' => '', 'source' => 'registry'] + $windows;
$checks->check('legacy observation with no OS is refused', null !== InstalledSoftwareRemoval::refusal($entry, $ambiguous));

foreach (array_keys(Software::BACKENDS) as $backend) {
    $entry->set('backend', $backend);
    foreach (['dpkg', 'rpm'] as $source) {
        $checks->check(
            "$backend cannot remove a $source observation",
            'No software backend removes dpkg or RPM packages yet.'
                === InstalledSoftwareRemoval::refusal($entry, ['source' => $source] + $linux)
        );
    }
}
$entry->set('backend', 'choco');
$checks->check('Chocolatey is refused before an Absent entry can trigger bootstrap', null !== InstalledSoftwareRemoval::refusal($entry, $windows));
$entry->set('backend', 'winget')->set('stopSnapins', 1);
$checks->check('a queue-blocking package is refused', null !== InstalledSoftwareRemoval::refusal($entry, $windows));
$entry->set('stopSnapins', 0)->set('isEnabled', 0);
$checks->check('disabled software is refused', null !== InstalledSoftwareRemoval::refusal($entry, $windows));

$entry->set('isEnabled', 1)->set('backend', 'snapin')->set('detectType', 'script')->set('detectValue', 'exit 0');
$checks->check('a script detector does not establish an OS boundary', null !== InstalledSoftwareRemoval::refusal($entry, $windows));
$entry->set('detectType', 'msi')->set('detectValue', 'not-an-msi-code');
$checks->check('invalid MSI detection is refused', null !== InstalledSoftwareRemoval::refusal($entry, $windows));
$entry->set('detectType', 'registry')->set('detectValue', 'HKLM\\Software\\Example\\Version');
$checks->check(
    'a Windows detection rule still needs an enabled uninstall snapin',
    'The software package needs an enabled uninstall snapin.' === InstalledSoftwareRemoval::refusal($entry, $windows)
);
$checks->finish();
