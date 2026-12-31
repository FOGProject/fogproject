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
use FOG\Boot\HostReplace;
use FOG\Boot\SecureBootState;
use FOG\Db\PDODB;
use FOG\Exception\MacTie;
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
// The client base64-encodes inventory values, so decode (and sanitize) the
// request up front before any field is read. stripAndDecode() takes the
// array by reference and decodes it in place, so run it on both sources
// that FOGCore::requestParam() reads.
FOGCore::stripAndDecode($_POST);
FOGCore::stripAndDecode($_GET);
try {
    // Authenticate by host/MAC the same way the other FOS-facing service
    // endpoints do; getHostItem() reads the mac itself (via filter_input on
    // the raw request) and normalizes it, so it handles the base64-encoded
    // mac fog.inventory sends on registration/deploy as well as the plain mac
    // the standalone inventory task sends.
    //
    // A registration can use the hardware identity when the MACs name no
    // host, for example a new computer on shared adapters that got a
    // generated MAC. The inventory that FOS posts next must find the same
    // host, so it uses the same rules (#4522).
    //
    // The memory serials, one per line (#2329). FOS base64-encodes them. They
    // are read raw here, as Registration does: stripAndDecode() above
    // HTML-escapes what it decodes, so a serial with & < or " would hash
    // differently on the two paths. The fingerprint is computed once.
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
    }
    $posted = [];
    foreach (SmbiosIdentity::FIELDS as $field) {
        $posted[$field] = $field === 'memserials'
            ? (string)$memSerials
            : (string)FOGCore::requestParam($field, '');
    }
    $failedQueries = PDODB::$failedQueries;
    $smbiosMode = SmbiosIdentity::mode(FOGCore::getSetting('FOG_HOST_IDENTIFY_SMBIOS'));
    $byHardware = false;
    try {
        // The host is not required here, so "no host" is not an exception
        // that a database error could look like.
        FOGCore::getHostItem(false, false, true, false, false, false, true);
        if (!FOGCore::$requestMacs) {
            throw new \Exception(_('Invalid MAC Address!'));
        }
        if (FOGCore::$Host->get('pending')) {
            throw new \Exception(_('Invalid Host'));
        }
        // No host has a MAC of the computer. Registration then uses the
        // hardware in enforce and register mode only.
        if (!FOGCore::$Host->isValid() && SmbiosIdentity::enforces($smbiosMode)) {
            $hostID = (int)HostManager::resolveHostBySmbios($posted);
            if ($hostID > 0 && null === MachineIdentity::serialClash($hostID, $posted)) {
                FOGCore::$Host = new Host($hostID);
                $byHardware = true;
                error_log(
                    sprintf(
                        'FOG host identity (inventory, %s): MAC %s resolved no '
                        . 'host; SMBIOS resolved "%s" (id %d); SMBIOS decides',
                        $smbiosMode,
                        implode(',', FOGCore::$requestMacs),
                        FOGCore::$Host->get('name'),
                        $hostID
                    )
                );
            }
        }
    } catch (MacTie $tie) {
        $hostID = (int)HostManager::settleMacTie($tie, $posted, 'inventory');
        if ($hostID < 1 && !$tie->additional) {
            throw $tie;
        }
        FOGCore::$Host = new Host($hostID);
        $byHardware = true;
    }
    if (!FOGCore::$Host->isValid()) {
        throw new \Exception(_('Invalid Host'));
    }
    // A MAC alone writes nothing to a temporary maintenance host (#3146),
    // inside the registration window too. Its report goes to firmware.php.
    if (FOGCore::$Host->isMaintenanceOnly()) {
        throw new \Exception(_('Invalid Host'));
    }
    // The report token of the host's task (#2549). Before the register-mode
    // redirect and the audit row, so a refused post writes nothing. The
    // token is checked against the host found above, by its MACs or by its
    // hardware: the host that booted with the task. A post with no token is
    // accepted only in the registration window: the host is no older than
    // HOST_TOKEN_TTL, and no active task of it is older than the host. A post
    // that carries a token is decided by the token, inside the window too.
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
        $now = FOGCore::niceDate()->getTimestamp();
        $inWindow = ReportToken::registrationWindow(
            (string)FOGCore::$Host->get('createdTime'),
            $taskTimes,
            $now
        );
        // A host whose hardware was just replaced from PXE (#3049) is old,
        // and its new machine has only a MAC to post with. The window opens
        // again from the time of the replace, on the same terms. The time is
        // read by HostReplace::replacedAt(): '' for a host never replaced or
        // on a read error, which refuses.
        if (!$inWindow) {
            $inWindow = ReportToken::registrationWindow(
                HostReplace::replacedAt((int)FOGCore::$Host->get('id')),
                $taskTimes,
                $now
            );
        }
    }
    if (!$inWindow) {
        $reason = ReportToken::refusalForPost(FOGCore::$Host);
        if ('' !== $reason) {
            throw new \Exception($reason);
        }
    }
    // Most failed reads do not throw. They look like no host, no task or no
    // reservation, so the hardware must not pick a host after one.
    if ($byHardware && $failedQueries !== PDODB::$failedQueries) {
        throw new \Exception(_('Invalid Host'));
    }
    // Register mode (forum 18319). After a registration, FOS posts the
    // inventory with the MAC of the NIC it booted through. The MAC of a
    // shared USB adapter belongs to another host. If the reported serial
    // contradicts the serial of that host, the firmware decides the host.
    // If the firmware names no host, nothing is written. The inventory of
    // one machine must not replace the inventory of another. A host that the
    // hardware named above passed this check there.
    if ($smbiosMode === 'register' && !$byHardware) {
        $macID = (int)FOGCore::$Host->get('id');
        $clash = MachineIdentity::serialClash($macID, $posted);
        if (null !== $clash) {
            $otherID = (int)HostManager::resolveHostBySmbios($posted);
            $moved = $otherID > 0 && $otherID !== $macID;
            error_log(
                sprintf(
                    'FOG host identity (inventory, register): MAC resolved '
                    . '"%s" (id %d) but its %s contradicts the firmware; %s',
                    FOGCore::$Host->get('name'),
                    $macID,
                    $clash,
                    $moved
                        ? sprintf('stored on SMBIOS host id %d', $otherID)
                        : 'no SMBIOS host, nothing stored'
                )
            );
            if (!$moved) {
                throw new \Exception(
                    _('This machine is not the host its MAC belongs to')
                );
            }
            FOGCore::$Host = new Host($otherID);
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
    // Whether the post reports hardware: any value that is not blank and is
    // not one of the tags a person gives.
    $reported = false;
    $reportedValues = [];
    foreach ($allowedFields as $field) {
        if (!FOGCore::hasRequestParam($field)) {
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
        $reported = $reported
            || (!in_array($field, ['primaryUser', 'other1', 'other2'], true)
            && '' !== trim((string)$value));
        $Inventory->set($field, $value);
        $reportedValues[$field] = (string)$value;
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
        $reported = $reported || '' !== $hdmodel . $hdfirmware . $hdserial;
        $reportedValues += ['hdmodel' => $hdmodel, 'hdfirmware' => $hdfirmware, 'hdserial' => $hdserial];
    }
    if (!$Inventory->save()) {
        Audit::markOutcome(Audit::FAILED, 'inventory save failed');
        throw new \Exception(
            _('Failed to create inventory for this host')
        );
    }
    // Also when no value changed: the computer reported its hardware now.
    if ($reported) {
        Inventory::recordCollected((int)FOGCore::$Host->get('id'), true, $reportedValues);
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
            'sysserial' => (string)$Inventory->get('sysserial'),
            'caseasset' => (string)$Inventory->get('caseasset'),
        ],
        Audit::SOURCE_ANONYMOUS
    );
    SecureBootState::recordFosObservation(FOGCore::$Host);
    echo _('Done');
} catch (\Exception $e) {
    echo Initiator::e($e->getMessage());
}
exit;
