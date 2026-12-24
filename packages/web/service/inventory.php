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
// The client base64-encodes every value, so decode (and sanitize) the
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
    // the standalone inventory task sends. It throws on an unknown/invalid
    // host.
    FOGCore::getHostItem(false);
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
    // Register mode (forum 18319). After a registration, FOS posts the
    // inventory with the MAC of the NIC it booted through. The MAC of a
    // shared USB adapter belongs to another host. If the reported serial
    // contradicts the serial of that host, the firmware decides the host.
    // If the firmware names no host, nothing is written. The inventory of
    // one machine must not replace the inventory of another.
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
    $smbiosMode = strtolower(
        trim((string)FOGCore::getSetting('FOG_HOST_IDENTIFY_SMBIOS'))
    );
    if ($smbiosMode === 'register') {
        $posted = [];
        foreach (SmbiosIdentity::FIELDS as $field) {
            $posted[$field] = $field === 'memserials'
                ? (string)$memSerials
                : (string)FOGCore::requestParam($field, '');
        }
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
    }
    if (!$Inventory->save()) {
        Audit::markOutcome(Audit::FAILED, 'inventory save failed');
        throw new \Exception(
            _('Failed to create inventory for this host')
        );
    }
    // Also when no value changed: the computer reported its hardware now.
    if ($reported) {
        Inventory::recordCollected((int)FOGCore::$Host->get('id'));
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
    // The Secure Boot state FOS read on the way through (#3176), for the same
    // host and after the same save. Raw POST, as secureboot.report.php reads
    // it: stripAndDecode() above would try to base64-decode the plain word.
    // An older FOS sends none, and the last observation stays. Only the
    // observed pair is written, never the enrollment fields. Advisory only
    // (ADR 0029).
    $sbState = SecureBootState::fromFosReport(filter_input(INPUT_POST, 'sbstate'));
    if (SecureBootState::UNKNOWN !== $sbState) {
        (new HostManager())->update(
            ['id' => (int)FOGCore::$Host->get('id')],
            '',
            [
                'sbstate' => $sbState,
                'sbstatetime' => FOGCore::niceDate()->format('Y-m-d H:i:s'),
            ]
        );
    }
    echo _('Done');
} catch (\Exception $e) {
    echo Initiator::e($e->getMessage());
}
exit;
