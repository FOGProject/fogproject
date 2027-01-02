<?php
/**
 * FOS reports the switch and port each network adapter of a host heard.
 *
 * PHP version 7.4+
 *
 * @category NetworkDiscovery_Report
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Items\HostNetworkNeighbor;
use FOG\Managers\HostNetworkNeighborManager;
use FOG\Net\ReportToken;

/**
 * FOS reports the switch and port each network adapter of a host heard.
 *
 * The Network Discovery task makes FOS listen for LLDP on each network
 * adapter and post what it heard here, as base64 JSON in the
 * `netdiscovery` field (#2480). An accepted report replaces the network
 * discovery rows of the host. The host page shows them.
 *
 * ADVISORY, like every other machine entry point. Nothing reads a row as a
 * security control: the switch sends the LLDP text, so it is display data
 * only. It is still narrowed: the caller must name the MAC of a registered
 * host, that host must have a Network Discovery task that has checked in,
 * the body must fit HostNetworkNeighbor::MAX_BODY, and it must hold an
 * interface list. The rules are in HostNetworkNeighbor::refusal(), so a
 * test can drive them without a database. The post must also carry the
 * report token of the host's task (ReportToken::refusal(), #2549). The host
 * id comes from the row the server resolved for the MAC. A posted host id or
 * date is never read.
 *
 * The answer is exactly `##` with status 200 on every path: stored,
 * refused, an exception, an unknown MAC. A refusal is silent and writes no
 * log line, like firmware.php. Only an exception is logged.
 *
 * @category NetworkDiscovery_Report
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
// the shutdown function, as in firmware.php.
ob_start();
register_shutdown_function(
    function () {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header_remove();
        http_response_code(200);
        header('Content-type: text/plain');
        echo '##';
    }
);

try {
    require '../commons/base.inc.php';

    // Read raw, as firmware.php reads its field: the request decoder
    // HTML-escapes what it decodes, which would alter the switch text.
    $raw = (string)filter_input(INPUT_POST, 'netdiscovery');
    // A field longer than the base64 form of the largest body is refused
    // before it is decoded, so a huge post costs no decode and no copy.
    $body = strlen($raw) > HostNetworkNeighbor::MAX_RAW
        ? false
        : base64_decode(str_replace(' ', '+', $raw), true);

    FOGCore::getHostItem(
        false,
        false,
        true,
        false,
        false,
        (string)filter_input(INPUT_POST, 'mac')
    );
    $Host = FOGBase::$Host;
    // The task checks are about the task that holds the token (#4576).
    ReportToken::selectTaskForPost($Host);

    $rows = [];
    // A refusal is silent: no log line, no body. An undecodable body is
    // refused the same way.
    $reason = false === $body
        ? 'The report is not base64'
        : HostNetworkNeighbor::refusal($Host, $body, $rows);
    // The report token of the host's task (#2549), after the task checks,
    // so the answer for a MAC with no task stays the same.
    if ('' === $reason) {
        $reason = ReportToken::refusalForPost($Host);
    }
    if ('' === $reason) {
        HostNetworkNeighborManager::replaceForHost(
            (int)$Host->get('id'),
            $rows,
            FOGBase::niceDate()->format('Y-m-d H:i:s')
        );
    }
} catch (\Throwable $e) {
    // The ack is sent by the shutdown function above.
    $line = 'FOG: network discovery report failed: ' . $e->getMessage();
    if (class_exists(FOGBase::class, false)) {
        FOGBase::logFault($line);
    } else {
        error_log($line);
    }
}
