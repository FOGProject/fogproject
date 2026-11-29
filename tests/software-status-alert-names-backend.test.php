<?php
/**
 * The host software status alert names the package managers the host needs.
 *
 * HostManagement::hostSoftwareStatus() shows one warning when every
 * softwareStatus row of the host's resolved entries says 'cannot_run' (the
 * agent never found a package manager). The warning used to say "Chocolatey
 * must be installed" for every host, which is wrong for a WinGet, Flatpak or
 * Snap entry. It now names the backends of the resolved entries
 * (Software::BACKENDS labels; an empty backend is Software::DEFAULT_BACKEND).
 * The cases:
 *
 *   one winget entry                 -> "Install WinGet", no "Chocolatey"
 *   one entry with an empty backend  -> "Install Chocolatey"
 *   choco + flatpak entries          -> both names, once each
 *   two choco entries                -> "Chocolatey" once
 *   choco cannot_run + flatpak, no row -> "Chocolatey" only
 *   one status that is not cannot_run -> no alert
 *
 * It drives the real page method against a fake database. The Resolver's
 * SELECTs and Route::getIds()'s are answered by the responder, keyed on the
 * statement text.
 *
 * Usage: php tests/software-status-alert-names-backend.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Host;
use FOG\Pages\HostManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('software-status-alert-names-backend');
$db = FogTestHarness::fakeDb();
// Fatals only: the fixture rows are thinner than a real database's.
error_reporting(E_ERROR | E_PARSE);

/**
 * A valid host with a fixed id and no database row.
 */
class AlertNamesHost extends Host
{
    public function isValid()
    {
        return true;
    }

    public function get($key = '')
    {
        $fixed = ['id' => 12, 'name' => 'labhost'];
        return $fixed[$key] ?? parent::get($key);
    }
}

/**
 * Renders hostSoftwareStatus() for a host whose resolved entries are given.
 *
 * @param array $entries software id => backend ('' is the column default)
 * @param array $statuses software id => sstStatus of its softwareStatus row;
 *                        an id left out has no row
 *
 * @return string the output
 */
function renderStatus(array $entries, array $statuses)
{
    global $db;
    // Resolver::resolveSoftwareDetail(): direct links only, no groups.
    $db->responder = function ($sql, $params) use ($entries, $statuses) {
        if (false !== strpos($sql, 'FROM `softwareAssoc`')) {
            $rows = [];
            foreach (array_keys($entries) as $id) {
                $rows[] = [
                    'swaHostID' => 12,
                    'swaSoftwareID' => $id,
                    'swaState' => null
                ];
            }
            return $rows;
        }
        if (false !== strpos($sql, 'FROM `groupMembers`')) {
            return [];
        }
        // Route::getIds() reads the status and backend columns alone.
        if (0 === strpos($sql, 'SELECT `sstStatus` FROM `softwareStatus`')) {
            $rows = [];
            foreach ($statuses as $status) {
                $rows[] = ['sstStatus' => $status];
            }
            return $rows;
        }
        // The softwareIDs of the rows saying cannot_run.
        if (0 === strpos($sql, 'SELECT `sstSoftwareID` FROM `softwareStatus`')) {
            $rows = [];
            foreach ($statuses as $id => $status) {
                if ('cannot_run' === $status) {
                    $rows[] = ['sstSoftwareID' => $id];
                }
            }
            return $rows;
        }
        // The backends of the software ids the query binds, as the WHERE
        // swID IN (...) would filter them.
        if (0 === strpos($sql, 'SELECT `swBackend` FROM `software`')) {
            $want = array_map('intval', array_values($params));
            $rows = [];
            foreach ($entries as $id => $backend) {
                if (in_array($id, $want, true)) {
                    $rows[] = ['swBackend' => $backend];
                }
            }
            return $rows;
        }
        // Resolver::_onePerPackage() reads the entries; one package each so
        // none is dropped as a duplicate.
        if (false !== strpos($sql, 'FROM `software` WHERE `swID`')) {
            $rows = [];
            foreach ($entries as $id => $backend) {
                $rows[] = [
                    'swID' => $id,
                    'swBackend' => $backend,
                    'swPackage' => 'pkg' . $id,
                    'swEnabled' => 1,
                    'swState' => ''
                ];
            }
            return $rows;
        }
        return null;
    };
    $page = (new \ReflectionClass(HostManagement::class))
        ->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(
        'FOG\Base\FOGPage',
        'obj'
    );
    $obj->setAccessible(true);
    $obj->setValue($page, new AlertNamesHost());
    ob_start();
    try {
        $page->hostSoftwareStatus();
    } catch (\Throwable $e) {
        // The history table below the alert needs a full page; the alert
        // is written before it, and that is what this test reads.
    }
    return (string)ob_get_clean();
}

$t = new FogChecks();

$out = renderStatus([1 => 'winget'], [1 => 'cannot_run']);
$t->check(
    'a winget entry shows the alert (got: ' . $out . ')',
    false !== strpos($out, 'alert-warning')
);
$t->check(
    'a winget entry names WinGet',
    false !== strpos($out, 'Install WinGet')
);
$t->check(
    'a winget entry does not name Chocolatey',
    false === strpos($out, 'Chocolatey')
);

$out = renderStatus([1 => ''], [1 => 'cannot_run']);
$t->check(
    'an entry with an empty backend names Chocolatey (got: ' . $out . ')',
    false !== strpos($out, 'Install Chocolatey')
);

$out = renderStatus(
    [1 => 'choco', 2 => 'flatpak'],
    [1 => 'cannot_run', 2 => 'cannot_run']
);
$t->check(
    'choco and flatpak entries name both (got: ' . $out . ')',
    1 === substr_count($out, 'Chocolatey')
    && 1 === substr_count($out, 'Flatpak')
);

$out = renderStatus(
    [1 => 'choco', 2 => 'choco'],
    [1 => 'cannot_run', 2 => 'cannot_run']
);
$t->check(
    'two choco entries name Chocolatey once (got: ' . $out . ')',
    1 === substr_count($out, 'Chocolatey')
);

// An entry with no status row was never sent to the agent: it names nothing.
$out = renderStatus([1 => 'choco', 2 => 'flatpak'], [1 => 'cannot_run']);
$t->check(
    'a choco cannot_run row and a flatpak entry with no row name only '
    . 'Chocolatey (got: ' . $out . ')',
    1 === substr_count($out, 'Chocolatey')
    && false === strpos($out, 'Flatpak')
);

$out = renderStatus(
    [1 => 'winget', 2 => 'choco'],
    [1 => 'cannot_run', 2 => 'ok']
);
$t->check(
    'one status that is not cannot_run shows no alert (got: ' . $out . ')',
    false === strpos($out, 'alert-warning')
);

$t->finish();
