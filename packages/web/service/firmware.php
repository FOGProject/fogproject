<?php
/**
 * FOS reports the firmware inventory of a host.
 *
 * PHP version 7.4+
 *
 * @category Firmware_Report
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Items\HostFirmware;
use FOG\Managers\HostFirmwareManager;
use FOG\Net\ReportToken;
use FOG\TaskHandling\BootToken;
use FOG\TaskHandling\MaintenanceInventory;
use FOG\Util\FirmwareObservation;
use FOG\Util\FirmwareDiscovery;
use FOG\Util\FirmwareUpdateHistory;

/**
 * FOS reports the firmware inventory of a host.
 *
 * The Firmware Inventory task makes FOS run `fwupdtool get-devices --json`
 * and post the output here, base64 encoded in the `firmware` field. An
 * accepted report replaces the firmware rows of the host. The host page
 * shows them. The Firmware Update task and the Secure Boot dbx Update task
 * post the same report after they flash, so the page shows the new versions
 * (#2465, #2489).
 *
 * The host snapshot is advisory. The caller must name the MAC of a
 * registered host, that host must have a Firmware Inventory, a Firmware
 * Update or a Secure Boot dbx Update task that has checked in, the body
 * must fit HostFirmware::MAX_BODY, and it must hold a device list. The
 * rules are in HostFirmware::refusal(), so a test can drive them without a
 * database. The post must also carry the report token of the host's task
 * (ReportToken::refusal(), #2549), checked inside refusal(). The host id
 * comes from the row the server resolved for the MAC. A posted host id or
 * date is never read.
 *
 * A Firmware Update post may carry a `Releases` list for each device, the
 * releases FOS was offered. They replace the host's firmwareOffer rows in the
 * same transaction as the device rows (#2457, phase 3). A post without one
 * drops only the offers that are now installed (#4335).
 *
 * A temporary maintenance host (#3146) posts its boot proof instead of a
 * report token, and `maintenance_status` for an availability task.
 * MaintenanceInventory::report() decides that post: 200 for a stored report,
 * 403 for no valid proof, 422 for a body or a status it cannot use.
 *
 * A post with `firmware_verification=final` records only the prepared
 * deployment attempt. A stored observation receives `##@OBSERVED`.
 * Other requests retain the `##` response. A final report with a refused
 * credential receives 403. An incomplete report or an attempt that is no
 * longer prepared receives 409. An observation acknowledgment does not
 * release the deployment.
 *
 * @category Firmware_Report
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is FOS, which cannot present a
 * credential. Declared per file -- see Authorization::_hasNoPrincipal().
 */
define('FOG_MACHINE_REQUEST', true);

// Everything the request prints is held back, and the answer is sent from
// the shutdown function, as in diskhealth.php. The status is 200. A post with
// no valid report token is 403, a final report that is refused is 409, and a
// fault is 500.
$status = 200;
$observed = false;
ob_start();
register_shutdown_function(
    function () use (&$status, &$observed) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header_remove();
        http_response_code($status);
        header('Content-type: text/plain');
        if ($observed) {
            echo '##@OBSERVED';
        } else {
            echo '##';
        }
    }
);

try {
    require '../commons/base.inc.php';

    // Read raw, as inventory.php reads memserials: the request decoder
    // HTML-escapes what it decodes, which would alter the device text.
    $raw = (string)filter_input(INPUT_POST, 'firmware');
    // A field longer than the base64 form of the largest body is refused
    // before it is decoded, so a huge post costs no decode and no copy.
    $body = strlen($raw) > HostFirmware::MAX_RAW
        ? false
        : base64_decode(str_replace(' ', '+', $raw), true);
    $staged = filter_input(INPUT_POST, 'firmware_history');
    $payload = $body === false ? null : json_decode($body, true);
    if (filter_has_var(INPUT_POST, 'firmware_history') || isset($payload['Discovery'])) {
        $status = 403;
    }

    $mac = (string)filter_input(INPUT_POST, 'mac');
    FOGCore::getHostItem(
        false,
        false,
        true,
        false,
        false,
        $mac
    );
    $Host = FOGBase::$Host;
    if ($Host->isMaintenanceOnly()) {
        $status = 500;
        $status = MaintenanceInventory::report(
            $mac,
            (string)filter_input(INPUT_POST, BootToken::FIELD),
            false === $body ? '' : $body,
            (string)filter_input(INPUT_POST, 'maintenance_status')
        );
        return;
    }

    if ('final' === filter_input(INPUT_POST, 'firmware_verification')) {
        $status = 500;
        $token = ReportToken::posted();
        if ('' !== ReportToken::refusal($Host, $token)) {
            $status = 403;
            return;
        }
        $Task = $Host->get('task');
        $observed = false !== $body && FirmwareObservation::record(
            (int)$Task->get('id'),
            (int)$Host->get('id'),
            $token,
            $body
        );
        $status = $observed ? 200 : 409;
        return;
    }

    if (filter_has_var(INPUT_POST, 'firmware_history')) {
        $status = 500;
        $rows = is_string($staged) ? FirmwareUpdateHistory::parse($staged, true) : null;
        $status = $rows === null ? 422 : FirmwareUpdateHistory::stage(
            $Host,
            (int)filter_input(INPUT_POST, 'taskid', FILTER_VALIDATE_INT),
            ReportToken::posted(),
            $rows
        );
        return;
    }

    if (isset($payload['Discovery'])) {
        if (!is_array($payload['Discovery'])) {
            $status = 422;
            return;
        }
        $status = 500;
        $status = FirmwareDiscovery::report(
            $Host,
            (int)filter_input(INPUT_POST, 'taskid', FILTER_VALIDATE_INT),
            ReportToken::posted(),
            $payload
        );
        return;
    }

    $rows = [];
    $offers = null;
    // A refusal is silent: no log line, no body. The report token of the
    // host's task (#2549) is checked inside refusal(): a post with none, or
    // a wrong one, is answered with 403. An undecodable body is passed on as
    // an empty one, so the token is still checked first.
    $reason = HostFirmware::refusal(
        $Host,
        false === $body ? '' : $body,
        $rows,
        ReportToken::posted(),
        $offers
    );
    if ('' !== $reason && HostFirmware::isCredentialRefusal($reason)) {
        $status = 403;
    } elseif (false === $body) {
        $reason = 'The report is not base64';
    }
    if ('' === $reason) {
        HostFirmwareManager::replaceForHost(
            (int)$Host->get('id'),
            $rows,
            FOGBase::niceDate()->format('Y-m-d H:i:s'),
            $offers
        );
    }
} catch (\Throwable $e) {
    // The ack is sent by the shutdown function above.
    $line = 'FOG: firmware report failed: ' . $e->getMessage();
    if (class_exists(FOGBase::class, false)) {
        FOGBase::logFault($line);
    } else {
        error_log($line);
    }
}
