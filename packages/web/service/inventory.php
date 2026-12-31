<?php
/**
 * Inventory, stores the host inventory.
 *
 * PHP version 7.4+
 *
 * @category Inventory
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Agent\MachineIdentity;
use FOG\Audit\Audit;
use FOG\Base\FOGCore;
use FOG\Base\SmbiosIdentity;
use FOG\Boot\SecureBootState;
use FOG\Db\PDODB;
use FOG\Items\Host;
use FOG\Items\Inventory;
use FOG\Items\Task;
use FOG\Managers\HostManager;
use FOG\Net\ReportToken;
use FOG\Router\Route;
use FOG\Util\HardwareModelAssignment;

/**
 * Inventory, stores the host inventory.
 *
 * @category Inventory
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is a booting NIC, FOS, the fog-client
 * or a storage node, none of which can present a credential. Declared per
 * file rather than inferred from the absence of one -- see
 * Authorization::_hasNoPrincipal() for what it licenses and why the
 * distinction matters.
 */
define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';
header('Content-Type: text/plain');
// The observation uses the raw scalar POST field.
unset($_POST['sbstate'], $_GET['sbstate']);
// The client base64-encodes inventory values, so decode the request up front
// before any field is read, in both sources that FOGCore::requestParam() reads.
//
// Not stripAndDecode(): it HTML-escapes, and the boot menu, registration, the
// agent and the host page compare and store the plain value (#4546). Each page
// that shows a value escapes it.
$_POST = array_map([FOGCore::class, 'decodeItem'], $_POST);
$_GET = array_map([FOGCore::class, 'decodeItem'], $_GET);
try {
    // Authenticate by host/MAC the same way the other FOS-facing service
    // endpoints do; getHostItem() reads the mac itself (via filter_input on
    // the raw request) and normalizes it, so it handles the base64-encoded
    // mac fog.inventory sends on registration/deploy as well as the plain mac
    // the standalone inventory task sends. It throws on an unknown/invalid
    // host.
    //
    // Most failed reads do not throw. They look like no task or no stored
    // identity. So they are counted from the first read on (#4606).
    $failedQueries = PDODB::$failedQueries;
    FOGCore::getHostItem(false);
    if (!FOGCore::$Host->isValid()) {
        throw new \Exception(_('Invalid Host'));
    }
    // The report token of the host's task (#2549). Before the register-mode
    // redirect and the audit row, so a refused post writes nothing. The
    // token is checked against the host the MAC resolves to: the host that
    // booted with the task. A post with no token is accepted only in the
    // registration window: the host is no older than HOST_TOKEN_TTL, and no
    // active task of it is older than the host. A post that carries a token
    // is decided by the token, inside the window too.
    $inWindow = false;
    if ('' === ReportToken::posted()) {
        // Each task's own row, not Route::getList(): a grid row carries its
        // dates in the display zone, and the host date is in the storage
        // zone. Both must be the stored values.
        $taskTimes = [];
        foreach ((array)Route::getIds(
            'task',
            [
                'hostID' => (int)FOGCore::$Host->get('id'),
                'stateID' => FOGCore::fastmerge(
                    FOGCore::getQueuedStates(),
                    (array)FOGCore::getProgressState()
                ),
            ]
        ) as $taskID) {
            $taskTimes[] = (string)(new Task((int)$taskID))->get('createdTime');
        }
        $inWindow = ReportToken::registrationWindow(
            (string)FOGCore::$Host->get('createdTime'),
            $taskTimes,
            FOGCore::niceDate()->getTimestamp()
        );
    }
    if (!$inWindow) {
        $reason = ReportToken::refusalForPost(FOGCore::$Host);
        if ('' !== $reason) {
            throw new \Exception($reason);
        }
    }
    $smbiosMode = strtolower(
        trim((string)FOGCore::getSetting('FOG_HOST_IDENTIFY_SMBIOS'))
    );
    // Each read up to here decides the host or the refusal, for every post.
    if ($failedQueries !== PDODB::$failedQueries) {
        throw new \Exception(_('Invalid Host'));
    }
    // Register mode (forum 18319). After a registration, FOS posts the
    // inventory with the MAC of the NIC it booted through. The MAC of a
    // shared USB adapter belongs to another host. If the reported serial
    // contradicts the serial of that host, the firmware decides the host.
    // If the firmware names no host, nothing is written. The inventory of
    // one machine must not replace the inventory of another. With no serial
    // to compare, a UUID of another machine refuses the post too (#4642). It
    // moves the post only to the host that register mode made for this
    // firmware.
    // The memory serials, one per line (#2329). FOS base64-encodes them. They
    // are read raw here, as Registration does: the fingerprint needs the true
    // bytes, and decodeItem() can change them. It is computed once.
    $memSerials = null;
    if (FOGCore::hasRequestParam('memserials')) {
        $rawMem = (string)(
            filter_input(INPUT_POST, 'memserials')
            ?: filter_input(INPUT_GET, 'memserials')
            ?: ''
        );
        $decodedMem = base64_decode(str_replace(' ', '+', $rawMem), true);
        $memSerials = SmbiosIdentity::reported(
            'memserials',
            $decodedMem === false ? $rawMem : $decodedMem
        );
        // Without the placeholder list, a fingerprint of placeholders looks
        // like a real one. The stored fingerprint stays then.
        if ($failedQueries !== PDODB::$failedQueries) {
            $memSerials = '';
        }
    }
    // A post with no token shows no task, only a MAC. So in the window it never
    // replaces the inventory of another machine, whatever the mode (#4585). A
    // post with the token of the task does: it brings a new mainboard.
    if ($smbiosMode === 'register' || $inWindow) {
        $posted = $known = [];
        foreach (SmbiosIdentity::FIELDS as $field) {
            $posted[$field] = $field === 'memserials'
                ? (string)$memSerials
                : (string)FOGCore::requestParam($field, '');
            $known[$field] = FOGCore::$Host->get('inventory')->get($field);
        }
        $macID = (int)FOGCore::$Host->get('id');
        $clash = MachineIdentity::hardwareClash($macID, $posted, $smbiosMode);
        // Only a serial that differs moves the post to another host. A UUID
        // alone can be a copied one, so it only refuses, unless the host it
        // names has the MAC that register mode generated for this firmware.
        $mayMove = $smbiosMode === 'register' && null !== $clash;
        if (null === $clash && $inWindow
            && false === SmbiosIdentity::sameMachine($known, $posted)
        ) {
            $clash = 'sysuuid';
        }
        if (null !== $clash) {
            $otherID = $mayMove
                ? (int)HostManager::resolveHostBySmbios($posted)
                : 0;
            $moved = $otherID > 0 && $otherID !== $macID
                && ('sysuuid' !== $clash
                    || MachineIdentity::madeForFirmware($otherID, $posted));
            error_log(
                sprintf(
                    'FOG host identity (inventory, %s): MAC resolved '
                    . '"%s" (id %d) but its %s does not match the firmware; %s',
                    $smbiosMode,
                    FOGCore::$Host->get('name'),
                    $macID,
                    $clash,
                    $moved
                        ? sprintf('stored on SMBIOS host id %d', $otherID)
                        : 'nothing stored'
                )
            );
            if (!$moved) {
                throw new \Exception(
                    _('This machine is not the host its MAC belongs to')
                );
            }
            FOGCore::$Host = new Host($otherID);
        }
        // The placeholder list of the site counts too: the memory serials are
        // the first to read it. A post with a token in another mode is stored
        // without them.
        if ($failedQueries !== PDODB::$failedQueries) {
            throw new \Exception(_('Invalid Host'));
        }
    }
    // Before the fields are set, so the auditChange rows carry what moved.
    // On a re-inventory that is the whole point: a swapped disk, a changed
    // serial or a machine that came back as different hardware is exactly
    // the kind of thing this endpoint is asked about after the fact, and
    // the inventory row itself only ever holds the latest answer.
    Audit::record([
        'type' => 'host.inventory',
        'authSource' => Audit::SOURCE_ANONYMOUS,
        'subjectType' => 'host',
        'subjectID' => (int)FOGCore::$Host->get('id'),
        'subjectLabel' => (string)FOGCore::$Host->get('name'),
        'renderable' => 1
    ]);
    $Inventory = FOGCore::$Host->get('inventory');
    if (!$Inventory instanceof Inventory
        || !$Inventory->isValid()
    ) {
        $Inventory = (new Inventory())
            ->set('hostID', FOGCore::$Host->get('id'));
    } else {
        // The host filled this object without a load. The save compares with
        // the row that load() reads. Without it, each posted field is a change
        // from nothing, and gets an audit row (#4546).
        $Inventory->load()->reported();
    }
    // Register mode (#4642). A computer that can be another one
    // (sameMachine() is false) writes no identity field: an empty field or a
    // memory fingerprint that it fills would make it the host on every adapter.
    // One with nothing usable to say must not replace a usable identity.
    $keepStored = [];
    if ('register' === $smbiosMode) {
        $stored = [];
        foreach (SmbiosIdentity::FIELDS as $field) {
            $stored[$field] = $Inventory->get($field);
        }
        $keepStored = false === SmbiosIdentity::sameMachine($stored, $posted)
            ? array_flip(SmbiosIdentity::FIELDS)
            : array_diff_key(
                array_intersect_key(SmbiosIdentity::storable($stored), SmbiosIdentity::PRIMARY),
                SmbiosIdentity::storable($posted)
            );
    }
    // Explicit allowlist of fields a client is permitted to write. Server
    // managed fields (id, hostID, createdTime, deleteDate) are intentionally
    // excluded so a request cannot overwrite a different inventory row or
    // reassign this inventory to another host via mass-assignment.
    $allowedFields = [
        'primaryUser',
        'other1',
        'other2',
        'sysman',
        'sysproduct',
        'sysversion',
        'sysserial',
        'sysuuid',
        'systype',
        'biosversion',
        'biosvendor',
        'biosdate',
        'mbman',
        'mbproductname',
        'mbversion',
        'mbserial',
        'mbasset',
        'cpuman',
        'cpuversion',
        'cpucurrent',
        'cpumax',
        'mem',
        'caseman',
        'casever',
        'caseserial',
        'caseasset',
        'memserials',
        'gpuvendors',
        'gpuproducts',
    ];
    // Identifier fields that may be matched against iPXE/SMBIOS values at
    // boot time. Canonicalize on write so the stored value compares
    // reliably with what iPXE reports (see SmbiosIdentity::canonicalize).
    $identifierFields = ['sysuuid', 'sysserial', 'mbserial'];
    foreach ($allowedFields as $field) {
        if (!FOGCore::hasRequestParam($field) || isset($keepStored[$field])) {
            continue;
        }
        $value = FOGCore::requestParam($field);
        if (in_array($field, $identifierFields, true)) {
            $value = SmbiosIdentity::canonicalize($value);
        }
        // The column holds the fingerprint of the posted serials (#2329).
        // An empty fingerprint (no usable serial, or no sysfs to read) never
        // clears a stored one, the rule the iPXE boot path follows.
        if ($field === 'memserials') {
            if ($memSerials === '') {
                continue;
            }
            $value = $memSerials;
        }
        $Inventory->set($field, $value);
    }
    // hdinfo is a compound string that is parsed out into separate columns.
    if (FOGCore::hasRequestParam('hdinfo')) {
        $val = FOGCore::requestParam('hdinfo');
        preg_match(
            '#model=(.*?),#i',
            $val,
            $hdmodel
        );
        preg_match(
            '#fwrev=(.*?),#i',
            $val,
            $hdfirmware
        );
        preg_match(
            '#serialno=.*#i',
            $val,
            $hdserial
        );
        $hdmodel = (
            count($hdmodel) > 1 ?
            trim($hdmodel[1]) :
            ''
        );
        $hdfirmware = (
            count($hdfirmware) > 1 ?
            trim($hdfirmware[1]) :
            ''
        );
        $hdserial = (
            count($hdserial) ?
            trim(
                str_ireplace(
                    'serialno=',
                    '',
                    trim($hdserial[0])
                )
            ) :
            ''
        );
        $Inventory
            ->set('hdmodel', $hdmodel)
            ->set('hdfirmware', $hdfirmware)
            ->set('hdserial', $hdserial);
    }
    if (!$Inventory->save()) {
        Audit::markOutcome(Audit::FAILED, 'inventory save failed');
        throw new \Exception(
            _('Failed to create inventory for this host')
        );
    }
    // The model of the host, from the strings now stored (#2651). Only here,
    // after the save succeeded: a post the token gate refused threw above.
    // The host is the one saved, which register mode may have retargeted.
    // forHost() never throws and never changes a host whose model a person
    // chose, so the post still answers Done.
    HardwareModelAssignment::forHost(
        (int)FOGCore::$Host->get('id'),
        [
            'sysman' => (string)$Inventory->get('sysman'),
            'sysproduct' => (string)$Inventory->get('sysproduct'),
            'sysversion' => (string)$Inventory->get('sysversion'),
            'mbproductname' => (string)$Inventory->get('mbproductname'),
        ],
        Audit::SOURCE_ANONYMOUS
    );
    SecureBootState::recordFosObservation(FOGCore::$Host);
    echo _('Done');
} catch (\Exception $e) {
    echo Initiator::e($e->getMessage());
}
exit;
