<?php
/**
 * killTasking() must reap the WHOLE process tree, not just the handle.
 *
 * Multicast runs one sh that chains a udp-sender per partition. A canceled
 * session sent SIGTERM to the tree, sh died at once, the wait on the handle
 * succeeded, and the SIGKILL fallback never ran -- so a udp-sender that
 * ignored SIGTERM lived on as an orphan (ppid 1) holding its port base, while
 * the daemon logged the kill as done.
 *
 * These checks run REAL processes: an sh whose grandchild traps SIGTERM.
 * Each runs in a child interpreter on a wall clock, because a regression
 * here leaves an orphan behind and must fail legibly, not hang the suite.
 *
 * Usage: php tests/service-terminate-proc-tree.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG;

use FOG\Service\FOGService;

if (!function_exists('proc_open') || !function_exists('posix_kill')) {
    fwrite(STDERR, "SKIP: proc_open/posix_kill unavailable\n");
    exit(0);
}
if (!is_dir('/proc/self')) {
    fwrite(STDERR, "SKIP: no /proc on this platform\n");
    exit(0);
}
if (!defined('SIGTERM') || !defined('SIGKILL')) {
    fwrite(STDERR, "SKIP: ext-pcntl signal constants unavailable\n");
    exit(0);
}

/**
 * Stand-in for the real base class; the process methods touch no database.
 */
abstract class FOGBase
{
    // Declared so PHPStan, which merges same-named test stubs across the
    // suite, still resolves FOGBase::$HookManager for the other tests.
    public static $HookManager;
}

require_once __DIR__ . '/lib/stub-buckets.php';
require_once dirname(__DIR__)
    . '/packages/web/src/Service/FOGService.php';

/**
 * Concrete handle on the abstract service.
 */
class TreeProbe extends FOGService
{
    public static function outall($string)
    {
    }
}

/**
 * Is a pid present and not a zombie? An independent /proc read.
 *
 * @param int $pid The pid.
 *
 * @return bool
 */
function alive($pid)
{
    $stat = @file_get_contents(sprintf('/proc/%d/stat', $pid));
    if (false === $stat) {
        return false;
    }
    $fields = preg_split('/\s+/', trim(substr($stat, strrpos($stat, ')') + 1)));
    return 'Z' !== $fields[0];
}

// --- child mode: build the tree, kill it, say what happened ---------------

if (in_array('--run', (array)$argv, true)) {
    $svc = (new \ReflectionClass('FOG\TreeProbe'))
        ->newInstanceWithoutConstructor();
    // Same shape as the multicast command: an sh chaining senders. The
    // first one ignores SIGTERM, so it is a grandchild of this daemon.
    $gone = in_array('--gone', (array)$argv, true);
    $cmd = $gone
        ? 'true'
        : 'sh -c \'trap "" TERM; exec sleep 60\' ; sleep 60';
    $descriptor = [0 => ['pipe', 'r'], 2 => ['file', '/dev/null', 'a']];
    $svc->procRef = [0 => proc_open($cmd, $descriptor, $pipes)];
    $svc->procPipes = [0 => $pipes];
    $handle = (int)proc_get_status($svc->procRef[0])['pid'];
    // Wait for the trap to be installed: a TERM before it kills the child.
    $kids = [];
    for ($i = 0; $i < 100 && !$gone; $i++) {
        $kids = array_map('intval', array_filter(
            explode(
                ' ',
                (string)@file_get_contents(
                    sprintf('/proc/%d/task/%d/children', $handle, $handle)
                )
            )
        ));
        if ($kids) {
            $cmdline = (string)@file_get_contents(
                sprintf('/proc/%d/cmdline', $kids[0])
            );
            if (0 === strpos($cmdline, 'sleep')) {
                break;
            }
        }
        usleep(50000);
    }
    usleep(200000);
    // The handle is listed first so the parent can kill it before its
    // children: that stops it starting the chained second sleep.
    $listed = $gone ? $kids : array_merge([$handle], $kids);
    fwrite(STDOUT, 'pids=' . implode(',', $listed) . "\n");
    if ($gone) {
        usleep(300000);
    }
    $ret = $svc->killTasking();
    $left = array_filter($kids, __NAMESPACE__ . '\alive');
    fwrite(
        STDOUT,
        'ret=' . ($ret ? 'true' : 'false')
        . ' left=' . count($left) . "\n"
    );
    exit(0);
}

/**
 * Records one assertion, or with no label reports the tally.
 *
 * State is held in the function so the analyzer sees it change.
 *
 * @param string $label What is being asserted.
 * @param bool   $cond  Whether it held.
 *
 * @return array [checks run, failed labels]
 */
function check($label = '', $cond = true)
{
    static $checks = 0;
    static $failures = [];
    if ('' !== $label) {
        $checks++;
        if (!$cond) {
            $failures[] = $label;
        }
    }
    return [$checks, $failures];
}

/**
 * Runs one child-mode scenario on a wall clock and returns its output.
 *
 * @param array $args Extra flags for the child.
 *
 * @return array [output, timed out]
 */
function scenario(array $args)
{
    $child = proc_open(
        array_merge([PHP_BINARY, __FILE__, '--run'], $args),
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
        $pipes
    );
    stream_set_blocking($pipes[1], false);
    $out = '';
    $timedout = false;
    $began = microtime(true);
    while (true) {
        $out .= (string)stream_get_contents($pipes[1]);
        if (!proc_get_status($child)['running']) {
            $out .= (string)stream_get_contents($pipes[1]);
            break;
        }
        if (microtime(true) - $began > 30) {
            $timedout = true;
            proc_terminate($child, SIGKILL);
            break;
        }
        usleep(50000);
    }
    // Whatever happened, leave no sleeper behind. The handle sh is first in
    // the list, so it dies before it can start the chained second sleep.
    if (preg_match('/pids=([\d,]*)/', $out, $match)) {
        foreach (array_filter(explode(',', $match[1])) as $leftover) {
            @posix_kill((int)$leftover, SIGKILL);
        }
    }
    fclose($pipes[1]);
    proc_close($child);
    return [$out, $timedout];
}

list($out, $timedout) = scenario([]);
check('the tree kill returned at all', !$timedout);
check('a SIGTERM-ignoring grandchild case reports gone', false !== strpos($out, 'ret=true'));
check('and the grandchild is really gone (no orphan)', false !== strpos($out, 'left=0'));
check('the grandchild was found', (bool)preg_match('/pids=\d+/', $out));

list($out, $timedout) = scenario(['--gone']);
check('an already-gone tree returns at all', !$timedout);
check('an already-gone tree reports gone', false !== strpos($out, 'ret=true'));

list($checks, $failures) = check();
if (count($failures)) {
    fwrite(STDERR, sprintf("FAIL (%d of %d)\n", count($failures), $checks));
    foreach ($failures as $failure) {
        fwrite(STDERR, '  - ' . $failure . "\n");
    }
    exit(1);
}

printf("ok  %d checks passed\n", $checks);
exit(0);
