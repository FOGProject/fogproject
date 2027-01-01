<?php
/**
 * FOS reports the SMART health of one disk.
 *
 * PHP version 7.4+
 *
 * @category Disk_Health_Report
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Items\HostDiskHealth;
use FOG\Net\ReportToken;

/**
 * FOS reports the SMART health of one disk.
 *
 * FOS reads SMART on a deploy or a capture and on the Disk Diagnostics
 * task, and posts one form per disk here. Each accepted report
 * adds one row to hostDiskHealth. The host page shows them.
 *
 * ADVISORY, like every other machine entry point. Nothing reads a row as a
 * security control. It is still narrowed: the caller must name the MAC of a
 * registered host, that host must have a Disk Diagnostics, deploy or
 * capture task that has checked in, the posted source must fit the task type, every
 * field is checked, and one task stores at most
 * HostDiskHealth::MAX_PER_TASK rows. The rules are in
 * HostDiskHealth::refusal(), so a test can drive them without a database.
 * The post must also carry the report token of the host's task
 * (ReportToken::refusal(), #2549). The host id and the task id come from the
 * rows the server resolved for the MAC. A posted host id, task id or date is
 * never read.
 *
 * The answer is exactly `##` with status 200 on every path: stored,
 * refused, an exception, an unknown MAC. FOS retries on anything else, and
 * a different body for a refusal would tell a caller which MACs have a task
 * in flight. A refusal is silent and writes no log line, like perftest.php:
 * an unauthenticated caller must not be able to fill a log. Only an
 * exception is logged.
 *
 * @category Disk_Health_Report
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
// the shutdown function. A try/finally is not enough: the router sends its
// own JSON error and calls exit(), which skips a finally block, and a fatal
// error skips it too. The shutdown function runs on every one of them.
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

    $in = [];
    foreach (
        [
            'mac', 'disk', 'source', 'result', 'model', 'serial', 'firmware',
            'wwn', 'protocol', 'sizebytes', 'tempc', 'wearpct', 'mediaerrors',
            'reallocated', 'pending', 'poweronhours', 'selftest'
        ] as $key
    ) {
        $in[$key] = (string)filter_input(INPUT_POST, $key);
    }

    FOGCore::getHostItem(false, false, true, false, false, $in['mac']);
    $Host = FOGBase::$Host;
    // The task checks are about the task that holds the token (#4576).
    ReportToken::selectTaskForPost($Host);

    $row = [];
    // The third answer is the per-task cap: the rows already stored.
    $reason = HostDiskHealth::refusal(
        $Host,
        $in,
        $row,
        [HostDiskHealth::class, 'storedForTask']
    );
    // The report token of the host's task (#2549), after the task checks,
    // so the answer for a MAC with no task stays the same.
    if ('' === $reason) {
        $reason = ReportToken::refusalForPost($Host);
    }
    // A refusal is silent: no log line, no body.
    if ('' === $reason) {
        $row['date'] = FOGBase::niceDate()->format('Y-m-d H:i:s');
        $Result = new HostDiskHealth();
        foreach ($row as $field => $value) {
            $Result->set($field, $value);
        }
        $Result->save();
    }
} catch (\Throwable $e) {
    // The ack is sent by the shutdown function above. One log path for a
    // real exception: logFault() when FOGBase loaded, else PHP's own log,
    // because the boot file may be what failed.
    $line = 'FOG: disk health report failed: ' . $e->getMessage();
    if (class_exists(FOGBase::class, false)) {
        FOGBase::logFault($line);
    } else {
        error_log($line);
    }
}
