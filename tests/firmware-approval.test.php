<?php
/**
 * Firmware release approval: the resolver, the page rules, the permission,
 * the audit row and the setting guard (#2457, phase 3).
 *
 * THE RISK. The Firmware Update task flashes a release that an administrator
 * approved. One approval reaches every host, so the permission, the audit
 * trail and the fail-closed reads are the controls. This test drives the real
 * code over a fake database that holds the decision and offer rows:
 *
 *  - FirmwareApproval::mode() reads `off` only for a stored off: an empty
 *    value, a missing row and any other text read as required.
 *  - stateFor(): approved, excluded, none; a device with several GUIDs where
 *    one is excluded is excluded; an approved GUID with no exclusion is
 *    approved.
 *  - groups(): an offer with no decision, a decision with no offer (host
 *    count 0), two hosts that share a release, and no uefi_dbx row.
 *  - apply(): approve, exclude and clear on both kinds of group; one decision
 *    row per GUID, with the CAB name and SHA-256 copied from the offer row;
 *    a new decision replaces the old; clear deletes the group's rows; every
 *    action writes one audit row with the user, the GUIDs, the version, the
 *    CAB name and the new state; a key that names no group writes nothing.
 *  - the permission: the subs map to host.view and firmware.approve, a user
 *    with host.view only is refused approve, exclude and clear, a holder of
 *    firmware.approve is allowed, and firmware.view is not a permission.
 *  - no core API route writes a decision or an offer.
 *  - Setting::save() refuses a FOG_FIRMWARE_APPROVAL value other than off or
 *    required with 400, on create and on edit.
 *  - the FOG Settings page carries the select list and the save check.
 *  - each task creation path ends in a tasks row with taskTypeID 30. That is
 *    a source-shape check of the four callers, not a run of them.
 *
 * Needs no database.
 *
 * Usage: php tests/firmware-approval.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\Setting;
use FOG\Items\TaskType;
use FOG\Router\Route;
use FOG\Util\FirmwareApproval;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('firmware-approval');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
\FOG\Base\FOGBase::$settingsCacheTTL = 0;

/**
 * The tables, in memory.
 */
class FwaWorld
{
    /** @var string|null the FOG_FIRMWARE_APPROVAL value; null is no row */
    public $mode = 'off';
    /** @var array offer rows, as the fo* columns */
    public $offers = [];
    /** @var array decision rows, as the fd* columns */
    public $decisions = [];
    /** @var array audit rows written, as their bound values */
    public $audit = [];
    /** @var int */
    public $nextID = 1;

    /**
     * Sets one property, so an analyzer does not narrow it to a literal.
     *
     * @param string $name  the property
     * @param mixed  $value its new value
     *
     * @return void
     */
    public function setField($name, $value)
    {
        $this->$name = $value;
    }
}
$world = new FwaWorld();
$db->responder = function ($sql, $params) use ($world, $db) {
    $sql = (string)preg_replace('/\s+/', ' ', $sql);
    $p = (array)$params;
    if (false !== strpos($sql, 'INSERT INTO `auditLog`')) {
        $world->audit[] = $p;
        return [];
    }
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return null === $world->mode
            ? []
            : [['settingKey' => 'FOG_FIRMWARE_APPROVAL', 'settingValue' => $world->mode]];
    }
    if (false !== strpos($sql, 'FROM `firmwareOffer`')) {
        return $world->offers;
    }
    if (0 !== strpos($sql, 'SELECT')) {
        // DELETE and INSERT, below.
    } elseif (false !== strpos($sql, 'FROM `firmwareDecision` WHERE `fdSha256`')) {
        return array_values(array_filter(
            $world->decisions,
            function ($row) use ($p) {
                return $row['fdSha256'] === $p[':sha'];
            }
        ));
    }
    if (0 === strpos($sql, 'SELECT') && false !== strpos($sql, 'FROM `firmwareDecision`')) {
        return $world->decisions;
    }
    if (0 === strpos($sql, 'DELETE FROM `firmwareDecision`')) {
        $world->decisions = array_values(array_filter(
            $world->decisions,
            function ($row) use ($p) {
                return !($row['fdGuid'] === $p[':guid'] && $row['fdVersion'] === $p[':version']);
            }
        ));
        return [];
    }
    if (0 === strpos($sql, 'INSERT INTO `firmwareDecision`')) {
        $row = [];
        foreach ($p as $key => $value) {
            $row[preg_replace('/_insert$/', '', ltrim((string)$key, ':'))] = $value;
        }
        $world->decisions[] = $row;
        $db->nextInsertId = $world->nextID++;
        return [];
    }
    return null;
};

/**
 * An offer row of the world.
 *
 * @param int    $host    the host id
 * @param string $guids   the newline-joined GUIDs
 * @param string $version the version
 * @param array  $over    columns that replace the defaults
 *
 * @return array
 */
function fwaOffer($host, $guids, $version, array $over = [])
{
    return array_merge(
        [
            'foHostID' => $host,
            'foGuids' => $guids,
            'foName' => 'System BIOS',
            'foVendor' => 'Dell',
            'foPlugin' => 'uefi_capsule',
            'foVersion' => $version,
            'foCab' => 'bios-' . $version . '.cab',
            'foSha256' => hash('sha256', 'bios-' . $version),
        ],
        $over
    );
}

/**
 * The decision rows of one GUID, as a list of [version, state].
 *
 * @param FwaWorld $world the world
 * @param string   $guid  the GUID
 *
 * @return array
 */
function fwaStatesOf($world, $guid)
{
    $out = [];
    foreach ($world->decisions as $row) {
        if ($row['fdGuid'] === $guid) {
            $out[] = [$row['fdVersion'], $row['fdState']];
        }
    }
    sort($out);
    return $out;
}

// ---------------------------------------------------------------------------
// 1. mode(): off only for a stored off.
// ---------------------------------------------------------------------------
$modes = [
    'off' => 'off',
    'required' => 'required',
    ' OFF ' => 'off',
    'Required' => 'required',
    '' => 'required',
    'on' => 'required',
    'garbage' => 'required',
    '0' => 'required',
    'offf' => 'required',
];
foreach ($modes as $stored => $expect) {
    $world->setField('mode', $stored);
    $t->check(
        sprintf('a stored value of "%s" reads as %s', $stored, $expect),
        $expect === FirmwareApproval::mode()
    );
}
$world->setField('mode', null);
$t->check('a missing row reads as required (fails closed)', 'required' === FirmwareApproval::mode());
$t->check('isRequired() follows mode()', true === FirmwareApproval::isRequired());
$world->setField('mode', 'off');
$t->check('isRequired() is false for off', false === FirmwareApproval::isRequired());
$t->check(
    'isValidMode() takes only the strings off and required',
    FirmwareApproval::isValidMode('off') && FirmwareApproval::isValidMode('required')
        && !FirmwareApproval::isValidMode('')
        && !FirmwareApproval::isValidMode('Off')
        && !FirmwareApproval::isValidMode(' off')
        && !FirmwareApproval::isValidMode(null)
        && !FirmwareApproval::isValidMode(['off'])
        && !FirmwareApproval::isValidMode(0)
);

// ---------------------------------------------------------------------------
// 2. stateFor(): one device, one version, several GUIDs.
// ---------------------------------------------------------------------------
$d = [
    ['guid' => 'aaa', 'version' => '1.2.2', 'state' => 'approved'],
    ['guid' => 'bbb', 'version' => '1.2.2', 'state' => 'excluded'],
    ['guid' => 'ccc', 'version' => '1.2.3', 'state' => 'excluded'],
    ['guid' => 'ddd', 'version' => '1.2.4', 'state' => 'approved'],
];
$t->check('stateFor: approved', 'approved' === FirmwareApproval::stateFor(['ddd'], '1.2.4', $d));
$t->check('stateFor: excluded', 'excluded' === FirmwareApproval::stateFor(['ccc'], '1.2.3', $d));
$t->check('stateFor: no decision', null === FirmwareApproval::stateFor(['ddd'], '1.2.9', $d));
$t->check('stateFor: no decision for another GUID', null === FirmwareApproval::stateFor(['zzz'], '1.2.4', $d));
$t->check(
    'stateFor: a device with two GUIDs, one approved and one excluded, is excluded',
    'excluded' === FirmwareApproval::stateFor(['aaa', 'bbb'], '1.2.2', $d)
        && 'excluded' === FirmwareApproval::stateFor(['bbb', 'aaa'], '1.2.2', $d)
);
$t->check(
    'stateFor: a device with two GUIDs, one approved and one with no row, is approved',
    'approved' === FirmwareApproval::stateFor(['aaa', 'zzz'], '1.2.2', $d)
);
$t->check(
    'stateFor: a decision on one version does not carry to another',
    null === FirmwareApproval::stateFor(['aaa'], '1.2.3', $d)
);
$t->check(
    'stateFor: GUIDs compare in lower case',
    'approved' === FirmwareApproval::stateFor(['AAA'], '1.2.2', $d)
);
$t->check(
    'guidList splits, lower-cases and drops empties and repeats',
    ['aaa', 'bbb'] === FirmwareApproval::guidList("AAA\n\nbbb\r\naaa\n")
);
$t->check(
    'cabAllowed: off allows no row and an approved row, refuses an excluded one',
    FirmwareApproval::cabAllowed('off', [])
        && FirmwareApproval::cabAllowed('off', ['approved'])
        && !FirmwareApproval::cabAllowed('off', ['excluded'])
        && !FirmwareApproval::cabAllowed('off', ['approved', 'excluded'])
);
$t->check(
    'cabAllowed: required allows only an approved row with no excluded one',
    !FirmwareApproval::cabAllowed('required', [])
        && FirmwareApproval::cabAllowed('required', ['approved'])
        && !FirmwareApproval::cabAllowed('required', ['excluded'])
        && !FirmwareApproval::cabAllowed('required', ['approved', 'excluded'])
);

// ---------------------------------------------------------------------------
// 3. groups(): the union of offers and decisions.
// ---------------------------------------------------------------------------
$world->setField('offers', [
    fwaOffer(1, "G1\nG2", '1.2.3'),
    fwaOffer(2, "g2\ng1", '1.2.3'),
    fwaOffer(1, "G1\nG2", '1.2.2'),
    fwaOffer(1, 'dbx-guid', '371', ['foPlugin' => 'uefi_dbx', 'foName' => 'UEFI dbx']),
    fwaOffer(3, 'other', '7.0', ['foName' => 'Dock']),
]);
$groups = FirmwareApproval::groups(FirmwareApproval::offerRows(), FirmwareApproval::fullDecisionRows());
$byVersion = [];
foreach ($groups as $g) {
    $byVersion[$g['name'] . ' ' . $g['version']] = $g;
}
$t->check('groups: three offered releases are listed, the uefi_dbx one is not', 3 === count($groups) && !isset($byVersion['UEFI dbx 371']));
$t->check(
    'groups: the same GUIDs in another order and case are one group, counted for two hosts',
    2 === $byVersion['System BIOS 1.2.3']['hosts'] && 1 === $byVersion['System BIOS 1.2.2']['hosts']
);
$t->check(
    'groups: an offer with no decision has no state',
    '' === $byVersion['System BIOS 1.2.3']['state'] && '' === $byVersion['Dock 7.0']['state']
);
$world->setField('offers', []);
$world->setField('decisions', [
    [
        'fdGuid' => 'x1', 'fdVersion' => '5.0', 'fdCab' => 'old-5.0.cab',
        'fdSha256' => str_repeat('1', 64), 'fdName' => 'Gone', 'fdVendor' => 'V',
        'fdPlugin' => 'uefi_capsule', 'fdState' => 'approved', 'fdUser' => 'ann',
        'fdDate' => '2026-12-01 10:00:00',
    ],
]);
$groups = FirmwareApproval::groups(FirmwareApproval::offerRows(), FirmwareApproval::fullDecisionRows());
$t->check(
    'groups: a decision with no offer row left is listed, with 0 hosts and its own columns',
    1 === count($groups) && 0 === $groups[0]['hosts']
        && 'Gone' === $groups[0]['name'] && 'old-5.0.cab' === $groups[0]['cab']
        && 'approved' === $groups[0]['state'] && 'ann' === $groups[0]['user']
        && '2026-12-01 10:00:00' === $groups[0]['date']
);

// ---------------------------------------------------------------------------
// 4. apply(): approve, exclude, clear, and the audit row.
// ---------------------------------------------------------------------------
$world->setField('decisions', []);
$world->setField('audit', []);
$world->setField('offers', [
    fwaOffer(1, "G1\nG2", '1.2.3'),
    fwaOffer(1, "G1\nG2", '1.2.2'),
]);
$keys = [];
foreach (FirmwareApproval::groups(FirmwareApproval::offerRows(), FirmwareApproval::fullDecisionRows()) as $g) {
    $keys[$g['version']] = $g['key'];
}
$cab = 'bios-1.2.3.cab';
$sha = hash('sha256', 'bios-1.2.3');
$done = FirmwareApproval::apply('approved', [$keys['1.2.3']], 'ann', '2026-12-08 09:00:00');
$t->check('apply: approve changes one group', 1 === $done);
$t->check(
    'apply: approve writes one row per GUID of the device',
    [['1.2.3', 'approved']] === fwaStatesOf($world, 'g1')
        && [['1.2.3', 'approved']] === fwaStatesOf($world, 'g2')
        && 2 === count($world->decisions)
);
$row = $world->decisions[0];
$t->check(
    'apply: the row copies the CAB, SHA-256 and device text from the offer, and holds the user and date',
    $cab === $row['fdCab'] && $sha === $row['fdSha256'] && 'System BIOS' === $row['fdName']
        && 'Dell' === $row['fdVendor'] && 'uefi_capsule' === $row['fdPlugin']
        && 'ann' === $row['fdUser'] && '2026-12-08 09:00:00' === $row['fdDate']
        && 'approved' === $row['fdState']
);
$t->check('apply: one audit row for one group', 1 === count($world->audit));
$auditText = implode(' | ', array_map('strval', $world->audit[0]));
$t->check(
    'apply: the audit row names the user, the GUIDs, the version, the CAB and the new state',
    false !== strpos($auditText, 'ann') && false !== strpos($auditText, 'g1 g2')
        && false !== strpos($auditText, '1.2.3') && false !== strpos($auditText, $cab)
        && false !== strpos($auditText, 'firmware approved')
        && false !== strpos($auditText, 'firmware.decision')
);
// A new decision replaces the old one.
FirmwareApproval::apply('excluded', [$keys['1.2.3']], 'bob', '2026-12-08 10:00:00');$t->check(
    'apply: exclude replaces the approval, with no second row for the GUID',
    [['1.2.3', 'excluded']] === fwaStatesOf($world, 'g1') && 2 === count($world->decisions)
        && 'bob' === $world->decisions[0]['fdUser']
);
$t->check(
    'apply: the audit row of the exclude says excluded',
    2 === count($world->audit)
        && false !== strpos(implode(' ', array_map('strval', $world->audit[1])), 'firmware excluded')
);
// An approval of the other version keeps the first decision.
FirmwareApproval::apply('approved', [$keys['1.2.2']], 'bob', '2026-12-08 10:05:00');
$t->check(
    'apply: a decision on another version leaves the first alone',
    [['1.2.2', 'approved'], ['1.2.3', 'excluded']] === fwaStatesOf($world, 'g1')
);
// Clear.
$world->setField('audit', []);
$done = FirmwareApproval::apply('cleared', [$keys['1.2.3']], 'ann', '2026-12-08 11:00:00');
$t->check(
    'apply: clear deletes the decision rows of the group and only that group',
    1 === $done && [['1.2.2', 'approved']] === fwaStatesOf($world, 'g1')
        && [['1.2.2', 'approved']] === fwaStatesOf($world, 'g2')
);
$t->check(
    'apply: clear writes one audit row with the state cleared',
    1 === count($world->audit)
        && false !== strpos(implode(' ', array_map('strval', $world->audit[0])), 'firmware cleared by ann')
);
// A decision with no offer row left still works.
$world->setField('offers', []);
$world->setField('audit', []);
$gone = FirmwareApproval::groups(FirmwareApproval::offerRows(), FirmwareApproval::fullDecisionRows());
$t->check('a decision with no offer is listed with 0 hosts', 1 === count($gone) && 0 === $gone[0]['hosts']);
$goneKey = $gone[0]['key'];
FirmwareApproval::apply('excluded', [$goneKey], 'ann', '2026-12-08 12:00:00');
$t->check(
    'apply: exclude works on a group with no offer row, and keeps the stored CAB and SHA-256',
    [['1.2.2', 'excluded']] === fwaStatesOf($world, 'g1')
        && 'bios-1.2.2.cab' === $world->decisions[0]['fdCab']
        && hash('sha256', 'bios-1.2.2') === $world->decisions[0]['fdSha256']
);
FirmwareApproval::apply('approved', [$goneKey], 'ann', '2026-12-08 12:05:00');
$t->check(
    'apply: approve works on a group with no offer row',
    [['1.2.2', 'approved']] === fwaStatesOf($world, 'g1')
);
FirmwareApproval::apply('cleared', [$goneKey], 'ann', '2026-12-08 12:10:00');
$t->check(
    'apply: clear works on a group with no offer row, and the list is then empty',
    [] === $world->decisions
        && [] === FirmwareApproval::groups(FirmwareApproval::offerRows(), FirmwareApproval::fullDecisionRows())
        && 3 === count($world->audit)
);
// Unknown keys, and a state that is not one.
$world->setField('audit', []);
$t->check(
    'apply: a key that names no group writes nothing and no audit row',
    0 === FirmwareApproval::apply('approved', ['nope', ''], 'ann', '2026-12-08 12:00:00')
        && [] === $world->decisions && [] === $world->audit
);
$threw = false;
try {
    FirmwareApproval::apply('maybe', [$goneKey], 'ann', '2026-12-08 12:00:00');
} catch (\InvalidArgumentException $e) {
    $threw = true;
}
$t->check('apply: a state that is not approved, excluded or cleared throws', $threw);

// ---------------------------------------------------------------------------
// 5. The permission.
// ---------------------------------------------------------------------------
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [
        5 => ['host.view'],
        6 => ['host.view', 'firmware.approve'],
        7 => ['*'],
        8 => ['firmware.approve'],
    ]
);
$byHost = Authorization::resolvePagePermission('firmware', 'getHostFirmwareList', true);
$t->check(
    'the By host list takes host.view: with it allowed, without it refused',
    Authorization::can($byHost, 5) && !Authorization::can($byHost, 8)
);
$t->check(
    'the empty sub, list and getfirmwarelist resolve to host.view',
    'host.view' === Authorization::resolvePagePermission('firmware', '', false)
        && 'host.view' === Authorization::resolvePagePermission('firmware', 'list', false)
        && 'host.view' === Authorization::resolvePagePermission('firmware', 'getFirmwareList', false)
        && 'host.view' === Authorization::resolvePagePermission('firmware', 'getFirmwareList', true)
);
$all = true;
foreach (['approve', 'exclude', 'clear'] as $sub) {
    foreach ([true, false] as $post) {
        $all = $all && 'firmware.approve' === Authorization::resolvePagePermission('firmware', $sub, $post);
    }
}
$t->check('approve, exclude and clear resolve to firmware.approve on GET and POST', $all);
$t->check(
    'the sub names compare in lower case, as the dispatcher passes them',
    'firmware.approve' === Authorization::resolvePagePermission('firmware', 'Approve', true)
);
$refused = true;
foreach (['approve', 'exclude', 'clear'] as $sub) {
    $perm = Authorization::resolvePagePermission('firmware', $sub, true);
    $refused = $refused && !Authorization::can($perm, 5);
}
$t->check('a user with host.view only is refused approve, exclude and clear', $refused);
$t->check(
    'a user with host.view only can open the page and its list',
    Authorization::can(Authorization::resolvePagePermission('firmware', '', false), 5)
        && Authorization::can(Authorization::resolvePagePermission('firmware', 'getfirmwarelist', false), 5)
);
$allowed = true;
foreach (['approve', 'exclude', 'clear'] as $sub) {
    $allowed = $allowed && Authorization::can(Authorization::resolvePagePermission('firmware', $sub, true), 6);
}
$t->check('a user with firmware.approve is allowed approve, exclude and clear', $allowed);
$t->check(
    'an administrator holding * has firmware.approve',
    Authorization::can('firmware.approve', 7)
);
$t->check(
    'firmware.approve is a declared action, and firmware.view and firmware.edit are not',
    ['approve'] === ($registry = Authorization::coreRegistry())['firmware']
        && !Authorization::can('firmware.view', 7)
        && !Authorization::can('firmware.edit', 7)
        && !Authorization::can('firmware.view', 5)
);
$t->check(
    'no sub of the firmware node falls to the default view or edit mapping',
    1 === preg_match(
        "/'firmware' => \[\s*'' => 'host\.view',\s*'list' => 'host\.view',\s*'getfirmwarelist' => 'host\.view',"
        . "\s*'gethostdevicelist' => 'host\.view',\s*'gethostfirmwarelist' => 'host\.view',\s*'approve' => 'firmware\.approve',\s*'exclude' => 'firmware\.approve',\s*'clear' => 'firmware\.approve',\s*'fetchapproved' => 'firmware\.approve'\s*\]/",
        $src('src/Auth/Authorization.php')
    )
);
$menu = $src('src/Base/FOGPage.php');
$t->check(
    'the menu entry sits after software',
    1 === preg_match(
        "/'software' => \[\s*_\('Software'\),\s*'fas fa-box-open'\s*\],.*?'firmware' => \[\s*_\('Firmware'\),\s*'fas fa-microchip'\s*\]/s",
        $menu
    )
);
$page = $src('src/Pages/FirmwareManagement.php');
$t->check(
    'the page is node firmware and every write is a POST handler behind a GET anchor',
    false !== strpos($page, "public \$node = 'firmware';")
        && false !== strpos($page, 'public function approve()')
        && false !== strpos($page, 'public function exclude()')
        && false !== strpos($page, 'public function clear()')
        && false !== strpos($page, 'public function fetchapproved()')
        && 4 === substr_count($page, '$this->_postOnlyAnswer();')
        && false !== strpos($page, 'public function approvePost()')
        && false !== strpos($page, 'public function excludePost()')
        && false !== strpos($page, 'public function clearPost()')
        && false !== strpos($page, 'public function fetchapprovedPost()')
);
$t->check(
    'the post handler checks auth and CSRF first and reads groups from the post as a list of keys',
    1 === preg_match('/private function _decide\(\$state\)\s*\{\s*self::checkAuthAndCSRF\(\);/', $page)
        && false !== strpos($page, "'groups',")
);

// ---------------------------------------------------------------------------
// 6. No core API route reaches a decision or an offer.
// ---------------------------------------------------------------------------
$valid = array_map('strtolower', Route::$validClasses);
$t->check(
    'firmwaredecision and firmwareoffer are not in Route::$validClasses',
    !in_array('firmwaredecision', $valid, true) && !in_array('firmwareoffer', $valid, true)
        && !in_array('firmwaredecisions', $valid, true) && !in_array('firmwareoffers', $valid, true)
);
$routeSrc = fogRouteSource();
$t->check(
    'Route.php names neither class',
    false === stripos($routeSrc, 'firmwaredecision') && false === stripos($routeSrc, 'firmwareoffer')
);

// ---------------------------------------------------------------------------
// 7. Setting::save() and the settings page.
// ---------------------------------------------------------------------------
/**
 * The fake database holding one stored globalSettings row.
 *
 * @param int    $id    the row id
 * @param string $value the stored value
 *
 * @return void
 */
function fwaStoredSetting($id, $value)
{
    global $db;
    $db->responder = function ($sql, $params) use ($id, $value) {
        if (false !== stripos($sql, '`globalSettings`.*')) {
            return [
                'settingID' => $id,
                'settingKey' => 'FOG_FIRMWARE_APPROVAL',
                'settingDesc' => '',
                'settingValue' => $value,
                'settingCategory' => 'Firmware',
            ];
        }
        return null;
    };
}
/**
 * The exception Setting::save() throws for a value, or null.
 *
 * @param int|null $id    the row id; null is a create
 * @param string   $value the value
 *
 * @return \Throwable|null
 */
function fwaSaveSetting($id, $value)
{
    $Setting = new Setting();
    if (null !== $id) {
        $Setting->set('id', $id);
    }
    try {
        $Setting->set('name', 'FOG_FIRMWARE_APPROVAL')->set('value', $value)->save();
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
}
fwaStoredSetting(9, 'off');
foreach (['bogus', '', 'Required', 'on', 'off required', '1'] as $bad) {
    $e = fwaSaveSetting(9, $bad);
    $t->check(
        sprintf('Setting::save() refuses "%s" on an edit with 400', $bad),
        $e instanceof \InvalidArgumentException && 400 === $e->getCode()
    );
}
$e = fwaSaveSetting(null, 'bogus');
$t->check('Setting::save() refuses a bad value on a create with 400', $e instanceof \InvalidArgumentException && 400 === $e->getCode());
foreach (['off', 'required', '  required  '] as $good) {
    $e = fwaSaveSetting(9, $good);
    $t->check(
        sprintf('Setting::save() accepts "%s"', $good),
        !($e instanceof \InvalidArgumentException)
    );
}
// FOG_FIRMWARE_WITH_DEPLOY (#3147) has the same guard.
foreach (['off' => true, 'before' => true, 'after' => true, '' => false, 'Before' => false] as $value => $ok) {
    $refused = false;
    try {
        (new Setting())->set('name', 'FOG_FIRMWARE_WITH_DEPLOY')->set('value', $value)->save();
    } catch (\InvalidArgumentException $e) {
        $refused = 400 === $e->getCode();
    }
    $t->check(
        sprintf('Setting::save() %s FOG_FIRMWARE_WITH_DEPLOY "%s"', $ok ? 'accepts' : 'refuses', $value),
        $refused === !$ok
    );
}
$e = new Setting();
$t->check(
    'another setting is not checked',
    !(function () {
        try {
            (new Setting())->set('name', 'SOME_OTHER_SETTING')->set('value', 'bogus')->save();
        } catch (\InvalidArgumentException $e) {
            return true;
        }
        return false;
    })()
);
$conf = $src('src/Pages/FOGConfigurationPage.php');
$t->check(
    'the FOG Settings page shows FOG_FIRMWARE_APPROVAL as a select list with Off and Required only',
    1 === preg_match(
        "/case 'FOG_FIRMWARE_APPROVAL':[^}]*?\\\$vals = \[\s*_\('Off'\) => 'off',\s*_\('Required'\) => 'required'\s*\];"
        . "\s*\\\$input = self::_selectInput\(/s",
        $conf
    )
);
$t->check(
    'settingsPost() refuses a value that is not off or required',
    1 === preg_match(
        "/case 'FOG_FIRMWARE_APPROVAL':\s*\/\/ \\\$set is unset[^\n]*\n\s*if \(!\\\\FOG\\\\Util\\\\FirmwareApproval::isValidMode\(\\\$set \?\? ''\)\) \{\s*throw new \\\\Exception\(/",
        $conf
    )
);

// ---------------------------------------------------------------------------
// 8. Every creation path ends in a tasks row with taskTypeID 30.
// A source-shape check of the four callers, not a run of them.
// ---------------------------------------------------------------------------
$t->check(
    'TaskType::FIRMWARE_UPDATE is 30',
    30 === (new \ReflectionClassConstant(TaskType::class, 'FIRMWARE_UPDATE'))->getValue()
);
$hostPage = $src('src/Pages/HostManagement.php');
$t->check(
    'host page: Host::createImagePackage() is called with the task type of the request first',
    1 === preg_match('/\$this->obj->createImagePackage\(\s*\$TaskType,\s*\$taskName,/', $hostPage)
);
$groupPage = $src('src/Pages/GroupManagement.php');
$t->check(
    'group page: Group::createImagePackage() is called with the task type of the request first',
    1 === preg_match('/\$this->obj->createImagePackage\(\s*\$tasktype,\s*\$taskName,/', $groupPage)
);
$sched = $src('src/Service/TaskScheduler.php');
$t->check(
    'scheduled: both the group and the host call pass the scheduled task type first',
    2 === preg_match_all('/\$Item->createImagePackage\(\s*\$tasktype,\s*\$Task->get\(\'name\'\),/', $sched)
);
$t->check(
    'API: Route::task() builds the arguments with the task type first and calls createImagePackage()',
    1 === preg_match('/\$packageArgs = \[\s*\$TaskType,\s*\(\$task->taskName \?\? \'\'\),/', $routeSrc)
        && false !== strpos($routeSrc, '$class->createImagePackage(...$packageArgs);')
);
$hostItem = $src('src/Items/Host.php');
$t->check(
    'Host::createImagePackage() writes the task row with typeID from the task type, through Task::save()',
    1 === preg_match('/->set\(\'typeID\', \$taskTypeID\)/', $hostItem)
);
$groupItem = $src('src/Items/Group.php');
$t->check(
    'Group::createImagePackage() writes typeID through TaskManager::insertBatch(), from the task type id',
    2 <= preg_match_all("/'typeID',\s*'storagegroupID'|'typeID',\s*'wol',\s*'shutdown'/", $groupItem)
        && 2 <= substr_count($groupItem, '$TaskType->id,')
        && 3 <= substr_count($groupItem, 'self::_insertBatch(new TaskManager(), $batchFields, $batchTask)')
        && 1 === substr_count($groupItem, '$manager->insertBatch($fields, $rows)')
);
$cacheSrc = $src('src/Net/FirmwareCache.php');
$t->check(
    'FirmwareCache reads the host\'s active task row, not the path that made it, and never an offer row',
    false !== strpos($cacheSrc, "\$Task = \$Host->get('task');")
        && false === stripos($cacheSrc, 'firmwareOffer')
        && false !== strpos($cacheSrc, 'TaskType::FIRMWARE_UPDATE === $type')
);

$t->finish();
