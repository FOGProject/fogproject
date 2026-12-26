<?php
/**
 * The WinPE script's progress body is one FosProgress::parse() accepts
 * (#3029 phase 2, U4).
 *
 * The FOG WinPE script posts imaging progress as JSON to
 * POST /fos/v1/task/progress, the route FOS uses. The body comes from its
 * New-FogProgressBody function; the server reads it with
 * FosProgress::parse(). This runs the script's own function on pwsh for a
 * deploy, a capture and the edge cases, and feeds each body to parse(), so
 * the two cannot drift:
 *
 *  - every body parses, and the numbers come back as the script sent them;
 *  - a capture sends partition_bytes, a deploy does not;
 *  - done above total, 0 seconds, 0 bytes and a 5 TiB disk stay inside
 *    parse()'s limits;
 *  - the body has no key parse() and the route do not read.
 *
 * A computer with no host record posts to service/progress.php instead, with
 * its boot token (#3576). That endpoint splits one status text on "@".
 * New-FogProgressStatus makes the text, and here it goes through the rules of
 * the endpoint: Task::normalizeRate(), and a percent of 0 to 100. Each size
 * is the text of FOGBase::formatByteSize().
 *
 * Fails without packages/web/service/winpe/fogwinpe.ps1. Needs pwsh: it
 * skips locally without it and fails in CI ($CI set). Needs no database.
 *
 * Usage: php tests/winpe-progress-body.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('winpe-progress-body');

use FOG\Items\Task;
use FOG\TaskHandling\FosProgress;

$t = new FogChecks();
$script = dirname(__DIR__) . '/packages/web/service/winpe/fogwinpe.ps1';
if (!$t->check('the WinPE script exists', is_file($script))) {
    $t->finish();
}
$pwsh = trim((string)shell_exec('command -v pwsh 2>/dev/null'));
if ('' === $pwsh) {
    if ('' !== (string)getenv('CI')) {
        $t->check('pwsh is installed (CI must run this test)', false);
        $t->finish();
    }
    $t->skip('pwsh is not installed');
}

$tib = 1099511627776;
// mac, token, done, total, elapsed seconds, partition bytes
$cases = [
    'deploy, mid-transfer' => ['52:54:00:30:29:03', str_repeat('cd', 32), 1073741824, 5368709120, 60, 0],
    'capture, with the volume used bytes' => ['52:54:00:30:29:03', str_repeat('cd', 32), 2147483648, 21474836480, 120, 21474836480],
    'done above total' => ['m', 't', 900, 100, 10, 0],
    'zero seconds' => ['m', 't', 50, 100, 0, 0],
    'nothing yet' => ['m', 't', 0, 0, 0, 0],
    'a 5 TiB disk, slow' => ['m', 't', 1, 5 * $tib, 2592000, 5 * $tib],
    'complete' => ['m', 't', 100, 100, 7, 0],
    'sizes that end in half of a hundredth' => ['m', 't', 352858406912, 353126842368, 60, 0],
];
$calls = [];
foreach ($cases as $args) {
    $quoted = array_map(function ($v) {
        return is_int($v) ? (string)$v : "'" . str_replace("'", "''", $v) . "'";
    }, $args);
    $calls[] = 'New-FogProgressBody ' . implode(' ', $quoted);
}
foreach ($cases as [, , $done, $total, $elapsed]) {
    $calls[] = "New-FogProgressStatus $done $total $elapsed";
}
$ps = '. ' . "'" . str_replace("'", "''", $script) . "'" . '; '
    . implode('; ', $calls);
// stderr goes to a file, so a full stderr pipe cannot stall pwsh.
$errFile = (string)tempnam(sys_get_temp_dir(), 'winpe-progress-');
$proc = proc_open(
    [$pwsh, '-NoProfile', '-NonInteractive', '-Command', $ps],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
    $pipes
);
$out = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$rc = proc_close($proc);
$err = (string)file_get_contents($errFile);
unlink($errFile);
$lines = array_values(array_filter(array_map('trim', explode("\n", (string)$out)), static function (string $l): bool {
    return '' !== $l;
}));
if (!$t->check(
    "pwsh printed one body and one status text per case (exit $rc, " . count($lines) . ' lines)' . ('' === trim((string)$err) ? '' : ': ' . trim((string)$err)),
    0 === $rc && count($lines) === 2 * count($cases)
)) {
    $t->finish();
}

$allowed = ['mac', 'fogreporttoken', 'bytes_done', 'bytes_total', 'rate_bps', 'elapsed_s', 'remaining_s', 'percent', 'partition_bytes'];
foreach (array_keys($cases) as $i => $label) {
    [$mac, $token, $done, $total, $elapsed, $partition] = $cases[$label];
    $body = json_decode($lines[$i], true);
    if (!$t->check("$label: the body is a JSON object", is_array($body))) {
        continue;
    }
    $report = FosProgress::parse($body);
    $t->check("$label: FosProgress::parse() accepts it" . (is_string($report) ? " ($report)" : ''), is_array($report));
    $t->check("$label: no key the server does not read", [] === array_diff(array_keys($body), $allowed));
    $t->check("$label: mac and token are strings, as the route reads them", $mac === ($body['mac'] ?? null) && $token === ($body['fogreporttoken'] ?? null));
    if (!is_array($report)) {
        continue;
    }
    $t->check("$label: bytes_total as sent", $total === $report['bytes_total']);
    $t->check("$label: bytes_done held to total", min($done, $total) === $report['bytes_done']);
    $t->check("$label: elapsed as sent", $elapsed === $report['elapsed_s']);
    $t->check(
        "$label: partition_bytes only on a capture",
        $partition > 0 ? $partition === $report['partition_bytes'] : null === $report['partition_bytes']
    );
    $want = $total > 0 ? round(100 * min($done, $total) / $total, 2) : 0.0;
    $t->check("$label: the percent", abs($want - $report['percent']) < 0.01);
}

// How service/progress.php reads the status text.
$endpoint = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/progress.php');
$t->check(
    'progress.php splits the status on "@" and keeps the rate with normalizeRate()',
    false !== strpos($endpoint, "explode('@', \$statusRaw)")
    && false !== strpos($endpoint, 'Task::normalizeRate($str[0])')
);
foreach (array_keys($cases) as $i => $label) {
    [, , $done, $total, $elapsed] = $cases[$label];
    $done = min($done, $total);
    $status = $lines[count($cases) + $i];
    $str = explode('@', $status);
    if (!$t->check("$label: the status text has six fields [$status]", 6 === count($str))) {
        continue;
    }
    $t->check(
        "$label: normalizeRate() keeps the rate and its unit",
        1 === preg_match('/\A(\d+\.\d\d)MiB\z/', $str[0], $m) && "$m[1] MiB" === Task::normalizeRate($str[0])
    );
    // Whole bytes for each second, as rate_bps in the JSON body.
    $rate = $elapsed > 0 ? round($done / $elapsed) * 60 / 1048576 : 0.0;
    $t->check("$label: the rate is MiB for each minute", abs($rate - (float)$str[0]) < 0.011);
    $t->check(
        "$label: the elapsed time",
        sprintf('%02d:%02d:%02d', intdiv($elapsed, 3600), intdiv($elapsed, 60) % 60, $elapsed % 60) === $str[1]
    );
    $t->check("$label: the remaining time is a time", 1 === preg_match('/\A\d{2,}:[0-5]\d:[0-5]\d\z/', $str[2]));
    $t->check(
        "$label: the sizes are those of formatByteSize()",
        [$str[3], $str[4]] === array_map(static function (int $bytes): string {
            return (string)FogTestHarness::callStatic('FOGBase', 'formatByteSize', [$bytes]);
        }, [$done, $total])
    );
    $t->check("$label: strip_tags() changes nothing", $status === strip_tags($status));
    $want = $total > 0 ? 100 * $done / $total : 0.0;
    $t->check(
        "$label: the percent, 0 to 100 with two decimals",
        1 === preg_match('/\A\d{1,3}\.\d\d\z/', $str[5]) && (float)$str[5] <= 100 && abs($want - (float)$str[5]) < 0.011
    );
}
$t->finish();
