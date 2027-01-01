<?php
/**
 * The Firmware page's Host devices table and the host site limit (#2457,
 * phase 3).
 *
 * THE RISK. The new table lists the firmware of every host. A query that
 * drops the host site limit shows a site-limited administrator the devices,
 * models and offered updates of hosts in other sites, and the release
 * table's Hosts count would still count them.
 *
 * WHAT THIS PINS, by running the real FirmwareApproval and Authorization
 * code over a fake database that holds the hostFirmware, firmwareOffer,
 * inventory, hosts and firmwareDecision rows. A scope listener
 * (API_SCOPE_WHERE, the event Authorization::scopedObjectWhere() fires)
 * limits the user to hosts 12 and 13. The fake joins the rows as the SQL
 * does, and applies the scope clause it finds in the SQL, so a query with
 * no clause returns every site:
 *
 *  - the site limit: host 20 (the other site) never appears, in the rows
 *    or in the release table's offer rows and Hosts count
 *  - with no scope listener every row appears
 *  - the offer join: a device with no offer has one row with Offered
 *    empty, a device with two offered releases has two rows
 *  - the Decision column: approved, excluded or empty, per release
 *  - a host with no inventory row lists with (blank) manufacturer and model
 *  - gethostdevicelist and gethostfirmwarelist map to host.view, and the
 *    page passes the scope
 *
 * Needs no database.
 *
 * Usage: php tests/firmware-host-devices.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\HookManager;
use FOG\Util\FirmwareApproval;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('firmware-host-devices');
error_reporting(E_ERROR | E_PARSE);
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

/**
 * Answers API_SCOPE_WHERE with the hosts of one site, as a site plugin
 * would. $on false is a server with no sites.
 */
class FwhScopeHooks extends HookManager
{
    public static $on = true;

    public function processEvent($event, $arguments = [])
    {
        if ('API_SCOPE_WHERE' === $event) {
            if (self::$on && 'host' === $arguments['classname']) {
                $arguments['where'] = $arguments['idExpr'] . ' IN (12,13)';
            }
            return;
        }
        parent::processEvent($event, $arguments);
    }
}

$user = new class {
    public function isValid()
    {
        return true;
    }

    public function get($key = '')
    {
        return 'id' === $key || '' === $key ? 777 : '';
    }
};
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [777 => ['host.view']]);
FogTestHarness::setStatic('FOGBase', 'HookManager', new FwhScopeHooks());

// Hosts 12 and 13 are in site A, host 20 is in site B. Host 13 has no
// inventory row.
$hosts = [12 => 'dell-1', 13 => 'hp-1', 20 => 'dell-b'];
$inventory = [
    12 => ['Dell Inc.', 'OptiPlex 7090'],
    20 => ['Dell Inc.', 'OptiPlex 7090'],
];
$hostFirmware = [
    ['hfHostID' => 12, 'hfDeviceID' => 'd-bios', 'hfName' => 'System BIOS', 'hfVendor' => 'Dell', 'hfVersion' => '1.20', 'hfDate' => '2026-12-01 10:00:00'],
    ['hfHostID' => 12, 'hfDeviceID' => 'd-tpm', 'hfName' => 'TPM', 'hfVendor' => 'Dell', 'hfVersion' => '7.2', 'hfDate' => '2026-12-01 10:00:00'],
    ['hfHostID' => 13, 'hfDeviceID' => 'h-bios', 'hfName' => 'System BIOS', 'hfVendor' => 'HP', 'hfVersion' => '2.0', 'hfDate' => '2026-12-01 10:00:00'],
    ['hfHostID' => 20, 'hfDeviceID' => 'd-bios', 'hfName' => 'System BIOS', 'hfVendor' => 'Dell', 'hfVersion' => '1.20', 'hfDate' => '2026-12-01 10:00:00'],
];
$offers = [
    ['foHostID' => 12, 'foDeviceID' => 'd-bios', 'foGuids' => "G1\nG2", 'foVersion' => '1.24'],
    ['foHostID' => 12, 'foDeviceID' => 'd-bios', 'foGuids' => "G1\nG2", 'foVersion' => '1.22'],
    ['foHostID' => 20, 'foDeviceID' => 'd-bios', 'foGuids' => "G1\nG2", 'foVersion' => '1.24'],
    // Offered only to the site B host, and decided by a site B admin.
    ['foHostID' => 20, 'foDeviceID' => 'd-bios', 'foGuids' => "G1\nG2", 'foVersion' => '1.30'],
];
$decided = ['fdCab' => '', 'fdSha256' => '', 'fdName' => 'System BIOS', 'fdVendor' => 'Dell', 'fdPlugin' => 'uefi_capsule', 'fdDate' => '2026-12-02 10:00:00'];
$decisions = [
    ['fdGuid' => 'g1', 'fdVersion' => '1.24', 'fdState' => 'approved', 'fdUser' => 'a-admin'] + $decided,
    ['fdGuid' => 'g2', 'fdVersion' => '1.22', 'fdState' => 'excluded', 'fdUser' => 'a-admin'] + $decided,
    ['fdGuid' => 'g1', 'fdVersion' => '1.30', 'fdState' => 'approved', 'fdUser' => 'b-admin'] + $decided,
    ['fdGuid' => 'g2', 'fdVersion' => '1.30', 'fdState' => 'approved', 'fdUser' => 'b-admin'] + $decided,
    // Decided, and offered to no host anywhere.
    ['fdGuid' => 'g9', 'fdVersion' => '9.9', 'fdState' => 'excluded', 'fdUser' => 'a-admin'] + $decided,
];

// The global mode and the policy of each host's model (#2651). Host 12 holds
// a model that says 'none', host 13 holds no model, host 20 holds a model
// with the global setting ''.
\FOG\Base\FOGBase::$settingsCacheTTL = 0;
$world = new \stdClass();
$world->mode = 'off';
$world->policies = [12 => 'none', 20 => ''];

$db->responder = function ($sql, $params) use ($hosts, $inventory, $hostFirmware, $offers, $decisions, $world) {
    $sql = (string)preg_replace('/\s+/', ' ', $sql);
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return [['settingKey' => 'FOG_FIRMWARE_APPROVAL', 'settingValue' => $world->mode]];
    }
    // The scope clause, as the SQL carries it. No clause: every host.
    $allowed = null;
    if (preg_match('/`(?:hfHostID|foHostID)` IN \(([\d,]+)\)/', $sql, $m)) {
        $allowed = array_map('intval', explode(',', $m[1]));
    }
    $inScope = function ($id) use ($allowed) {
        return null === $allowed || in_array($id, $allowed, true);
    };
    if (false !== strpos($sql, 'FROM `hostFirmware`')) {
        $out = [];
        foreach ($hostFirmware as $hf) {
            if (!$inScope($hf['hfHostID'])) {
                continue;
            }
            $id = $hf['hfHostID'];
            $row = $hf + [
                'hostName' => $hosts[$id],
                'iSysman' => $inventory[$id][0] ?? null,
                'iSysproduct' => $inventory[$id][1] ?? null,
                // The LEFT JOIN on hardwareModels: host 12 holds a model.
                'hwmName' => 12 === $id ? 'OptiPlex 7090 family' : null,
                'hwmFirmwarePolicy' => $world->policies[$id] ?? null,
                'foGuids' => null,
                'foVersion' => null,
            ];
            $matched = false;
            foreach ($offers as $o) {
                if ($o['foHostID'] === $id && $o['foDeviceID'] === $hf['hfDeviceID']) {
                    $out[] = ['foGuids' => $o['foGuids'], 'foVersion' => $o['foVersion']] + $row;
                    $matched = true;
                }
            }
            if (!$matched) {
                $out[] = $row;
            }
        }
        return $out;
    }
    // No host of this world is a temporary firmware host (#3146).
    if (false !== strpos($sql, 'IN (SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1')
        && false === strpos($sql, 'NOT IN (SELECT')
    ) {
        return [];
    }
    if (false !== strpos($sql, 'FROM `firmwareOffer`')) {
        return array_values(array_filter($offers, function ($o) use ($inScope) {
            return $inScope($o['foHostID']);
        }));
    }
    if (false !== strpos($sql, 'FROM `firmwareDecision`')) {
        return $decisions;
    }
    return null;
};

$scope = Authorization::scopedObjectWhere('host', '`hostFirmware`.`hfHostID`');
$rows = FirmwareApproval::hostDeviceRows($scope);
$t->check(
    'the scope listener answers a clause on the host id',
    false !== strpos((string)$scope, '`hostFirmware`.`hfHostID` IN (12,13)')
);
$hostIDs = array_unique(array_column($rows, 'hostID'));
sort($hostIDs);
$t->check('the other site host never appears', [12, 13] === $hostIDs);

// The offer join and the decision column.
$bios = array_values(array_filter($rows, function ($r) {
    return 12 === $r['hostID'] && 'System BIOS' === $r['device'];
}));
usort($bios, function ($a, $b) {
    return strcmp($a['offered'], $b['offered']);
});
$t->check(
    'a device with two offered releases gives two rows, each with its own decision',
    2 === count($bios)
        && '1.22' === $bios[0]['offered'] && 'excluded' === $bios[0]['decision']
        && '1.24' === $bios[1]['offered'] && 'approved' === $bios[1]['decision']
        && '1.20' === $bios[0]['installed'] && '1.20' === $bios[1]['installed']
);
$tpm = array_values(array_filter($rows, function ($r) {
    return 'TPM' === $r['device'];
}));
$t->check(
    'a device with no offer gives one row with Offered and Decision empty',
    1 === count($tpm) && '' === $tpm[0]['offered'] && '' === $tpm[0]['decision']
);
$hp = array_values(array_filter($rows, function ($r) {
    return 13 === $r['hostID'];
}));
$t->check(
    'a host with no inventory row lists with (blank) manufacturer and model',
    1 === count($hp) && '(blank)' === $hp[0]['manufacturer'] && '(blank)' === $hp[0]['model']
);
$t->check(
    'the manufacturer, model, host name and report date come from their tables',
    'Dell Inc.' === $bios[0]['manufacturer'] && 'OptiPlex 7090' === $bios[0]['model']
        && 'dell-1' === $bios[0]['host'] && '2026-12-01 10:00:00' === $bios[0]['date']
);

// The Hardware model column (#2651): the model the host holds, empty for a
// host with none, between Model and Installed in the table, and the offered
// filter reads the column after it.
$t->check(
    'the hardware model comes from the join, empty for a host with none',
    'OptiPlex 7090 family' === $bios[0]['hardwareModel'] && '' === $hp[0]['hardwareModel']
);
$sql = (string)file_get_contents($web . '/src/Util/FirmwareApproval.php');
$t->check(
    'the host devices query joins hardwareModels on the host model id',
    false !== strpos($sql, "LEFT JOIN `hardwareModels` ON `hardwareModels`.`hwmID` = '")
        && false !== strpos($sql, "'`hosts`.`hostHardwareModelID` '")
);
$fwPage = (string)file_get_contents($web . '/src/Pages/FirmwareManagement.php');
$t->check(
    'the Host devices table has the Hardware model header after Model',
    1 === preg_match("/_\('Model'\),\s*_\('Hardware model'\)/", $fwPage)
);
$js = (string)file_get_contents($web . '/management/js/fog/firmware/fog.firmware.list.js');
$t->check(
    'the JS keeps Hardware model in place and sends the offered filter to the server',
    1 === preg_match("/escaped\('model'\)[^;]*?escaped\('hardwareModel'\)/s", $js)
        && false !== strpos($js, "request.offeredOnly = offeredOnly.is(':checked')")
        && false !== strpos($js, 'serverSide: true')
);

// The Firmware policy column (#2651): the effective mode, the stricter of
// the global mode and the policy of the host's model, last in the row.
$policyOf = function ($rows, $id) {
    foreach ($rows as $r) {
        if ($id === $r['hostID']) {
            return $r['policy'] ?? null;
        }
    }
    return null;
};
$t->check(
    'a host in a model set to none under global off has policy none',
    'No firmware updates (inventory only)' === $policyOf($rows, 12)
);
$t->check(
    'a host with no model has the global mode (off)',
    'Flash any offered release' === $policyOf($rows, 13)
);
$world->mode = 'required';
$world->policies[12] = 'off';
$t->check(
    'global required and model off gives required',
    'Flash approved releases only' === $policyOf(FirmwareApproval::hostDeviceRows($scope), 12)
);
$world->mode = 'off';
$world->policies[12] = 'none';
$t->check(
    'the site limit still drops the out-of-scope host with the policy column',
    [12, 13] === array_values(array_unique(array_column(FirmwareApproval::hostDeviceRows($scope), 'hostID')))
        && null === $policyOf(FirmwareApproval::hostDeviceRows($scope), 20)
);
$t->check(
    'the Host devices table and the script carry the policy column last',
    1 === preg_match("/'firmware-hosts',[^;]*?_\('Reported'\),\s*_\('Firmware policy'\)\s*\]\s*\);/", $fwPage)
        && 1 === preg_match("/escaped\('date'\),\s*escaped\('policy'\)\s*\],/", $js)
);

// The release table: the same limit on the offer rows and the Hosts count.
$groups = FirmwareApproval::groups(
    FirmwareApproval::offerRows(Authorization::scopedObjectWhere('host', '`firmwareOffer`.`foHostID`')),
    []
);
$counts = [];
foreach ($groups as $g) {
    $counts[$g['version']] = $g['hosts'];
}
ksort($counts);
$t->check(
    'the release table counts only the hosts in scope',
    ['1.22' => 1, '1.24' => 1] === $counts
);

// The page's release list: a release decided at site B and offered only
// there does not list for a site A user; a decided release offered nowhere
// still lists.
$listed = array_column(
    FirmwareApproval::scopedGroups(Authorization::scopedObjectWhere('host', '`firmwareOffer`.`foHostID`')),
    'user',
    'version'
);
$t->check(
    'a release decided and offered only outside the site limit is not listed',
    !isset($listed['1.30'])
);
$t->check(
    'a decided release offered to no host still lists',
    isset($listed['9.9'])
);

// A server with no sites: no clause, every row.
FwhScopeHooks::$on = false;
$none = Authorization::scopedObjectWhere('host', '`hostFirmware`.`hfHostID`');
$all = FirmwareApproval::hostDeviceRows($none);
$allIDs = array_unique(array_column($all, 'hostID'));
sort($allIDs);
$t->check(
    'with no site limit the scope is null and every host appears',
    null === $none && [12, 13, 20] === $allIDs
);
$groups = FirmwareApproval::groups(FirmwareApproval::offerRows(null), []);
$counts = [];
foreach ($groups as $g) {
    $counts[$g['version']] = $g['hosts'];
}
$t->check('with no limit the release table counts every host', 2 === ($counts['1.24'] ?? 0));

// The permission and the page.
$t->check(
    'gethostdevicelist maps to host.view on GET',
    'host.view' === Authorization::resolvePagePermission('firmware', 'getHostDeviceList', false)
);
foreach ([false, true] as $isPost) {
    $t->check(
        'gethostfirmwarelist maps to host.view on ' . ($isPost ? 'POST' : 'GET'),
        'host.view' === Authorization::resolvePagePermission('firmware', 'getHostFirmwareList', $isPost)
    );
}
$page = (string)file_get_contents($web . '/src/Pages/FirmwareManagement.php');
$t->check(
    'the page passes the host scope to both lists',
    1 === preg_match(
        "/\\\$scope = RouteQuery::_requestScopeWhere\(\s*'host',\s*'`hostFirmware`\.`hfHostID`'/",
        $page
    )
        && 1 === preg_match(
            "/scopedGroups\(\s*RouteQuery::_requestScopeWhere\(\s*'host',\s*'`firmwareOffer`\.`foHostID`'/",
            $page
        )
);

$t->finish();
