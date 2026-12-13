<?php
/**
 * Per-request timing for the contract walks (CFW_TRACE=1).
 *
 * The walk starts every php-cgi child with this as auto_prepend_file. At
 * shutdown the child appends one JSON line to CFW_TRACE_FILE: the time from
 * process start to this file (php startup), the time to the end of the
 * request, the CPU the process used, the files it included, and the load
 * average. Wall time far above CPU time means the child waited (CPU
 * contention or the database); CPU time far above a developer box means the
 * request itself is slow.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$cfwTraceFile = (string)getenv('CFW_TRACE_FILE');
if ('' === $cfwTraceFile) {
    return;
}
$cfwTraceStart = microtime(true);
register_shutdown_function(static function () use ($cfwTraceFile, $cfwTraceStart) {
    $ru = getrusage();
    $cpu = ($ru['ru_utime.tv_sec'] + $ru['ru_stime.tv_sec']) * 1000 + ($ru['ru_utime.tv_usec'] + $ru['ru_stime.tv_usec']) / 1000;
    $load = sys_getloadavg();
    $line = json_encode([
        'uri' => (string)getenv('REQUEST_URI'),
        'startup_ms' => round(($cfwTraceStart - $_SERVER['REQUEST_TIME_FLOAT']) * 1000, 1),
        'request_ms' => round((microtime(true) - $cfwTraceStart) * 1000, 1),
        'cpu_ms' => round($cpu, 1),
        'files' => count(get_included_files()),
        'load' => $load ? round($load[0], 2) : null,
        'php' => PHP_VERSION,
    ]);
    file_put_contents($cfwTraceFile, $line . "\n", FILE_APPEND | LOCK_EX);
});
