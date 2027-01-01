<?php
/**
 * A host import row does not take an extra MAC that another host owns.
 *
 * THE BUG THIS GUARDS. importText() saved the host, then called addMAC() for
 * the extra MACs of the row. addMAC() upserts on the unique hmMAC, so an extra
 * MAC that another host owned moved to the imported host. The by-MAC lookup
 * before the save sees only a confirmed MAC (hmPending 0), so a MAC that
 * another host holds as a pending MAC reached addMAC(). The row now calls
 * Host::assertMacsFree() before the save. It fails the way an owned primary
 * fails: the duplicate sentence, and no host row is written.
 *
 * This drives the real FOGPage::importText() with a fake database. The fake
 * answers the owned-elsewhere SELECT of Host::macsOwnedElsewhere().
 *
 * Usage: php tests/host-import-owned-extra-mac.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Router\Route;

FogTestHarness::boot('host-import-owned-extra-mac');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
// Every by-MAC and by-name lookup answers "nothing": the row is a new host.
$db->pdo->rowCount = 0;
$db->pdo->countValue = 0;

$t = new FogChecks();

$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

/**
 * Imports one host row.
 *
 * @param FogFakeDb $db    the fake database
 * @param string    $cell  the primac cell
 * @param array     $owned the MACs another host owns
 * @param string    $name  the host name
 *
 * @return array [response body, host INSERTs, INSERTs of the extra MAC]
 */
function importRow($db, $cell, array $owned, $name)
{
    $hostInserts = 0;
    $macInserts = 0;
    $extra = explode('|', $cell)[1];
    $db->responder = function ($sql, $params) use (&$hostInserts, &$macInserts, $owned, $extra) {
        if (0 === stripos(ltrim($sql), 'SELECT `hmMAC` FROM `hostMAC`')
            && false !== strpos($sql, '`hmHostID` <> :id')
        ) {
            $rows = [];
            foreach ($params as $value) {
                if (in_array($value, $owned, true)) {
                    $rows[] = ['hmMAC' => $value];
                }
            }
            return $rows;
        }
        if (preg_match('/^\s*INSERT\s+INTO\s+`hosts`/i', $sql)) {
            ++$hostInserts;
        }
        if (preg_match('/^\s*INSERT\s+INTO\s+`hostMAC`/i', $sql) && in_array($extra, $params, true)) {
            ++$macInserts;
        }
        return null;
    };
    $page = Route::importExportPage('host', 'import');
    $csv = "primac,name\n$cell,$name\n";
    list($code, $body) = $page->importText($csv, false);
    return [$body, $hostInserts, $macInserts];
}

$free = '02:00:00:00:45:01';
$free2 = '02:00:00:00:45:02';
$owned = '02:00:00:00:45:03';

// Control: a row whose extra MAC is free imports, and writes the extra MAC.
list($body, $hosts, $macs) = importRow($db, "$free|$free2", [$owned], 'row45a');
$t->check(
    'control: a free extra MAC imports (got ' . json_encode($body) . ')',
    'Import Succeeded' === ($body['title'] ?? '')
);
$t->check('control: one host row is written (got ' . $hosts . ')', 1 === $hosts);
$t->check('control: the extra MAC is written (got ' . $macs . ')', 1 === $macs);

// The row: a free primary and an extra MAC another host owns.
list($body, $hosts, $macs) = importRow($db, "$free|$owned", [$owned], 'row45b');
$t->check(
    'an owned extra MAC fails the row (got ' . json_encode($body) . ')',
    'Import Failed' === ($body['title'] ?? '')
);
$t->check(
    'the failure is the duplicate sentence on macs (got ' . json_encode($body) . ')',
    false !== strpos((string)($body['warning'] ?? ''), 'The value of macs is already in use')
);
$t->check('no host row is written (got ' . $hosts . ')', 0 === $hosts);
$t->check('the extra MAC is not written (got ' . $macs . ')', 0 === $macs);

$t->finish();
