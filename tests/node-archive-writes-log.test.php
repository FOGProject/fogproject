<?php
/**
 * What a node logs about its reports to the main server (#2974).
 *
 * Runs the real FOG\Service\ApiArchiveWrites with stubbed seams (no network,
 * no database). It checks that:
 *  - the log limit is per distinct line: "no report key" does not hide a later
 *    "did not take ... (HTTP 401)", and the same line again inside the hour is
 *    still dropped, while after the hour it is logged again;
 *  - the ok callback of an `archived` or `drop` operation runs only when the
 *    main server answers ok for that operation: not for a refusal, not for an
 *    HTTP 401, not for a report with no key.
 *
 * Usage: php tests/node-archive-writes-log.test.php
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

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('node-archive-writes-log');

use FOG\Net\NodeIdentity;
use FOG\Service\ApiArchiveWrites;

$t = new FogChecks();
$dir = (string)tempnam(sys_get_temp_dir(), 'fog-awlog-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
$keyFile = $dir . '/node.key';
$clock = 1000000;
$log = [];
$answer = [401, ''];
$make = static function (string $file) use (&$clock, &$log, &$answer) {
    return new ApiArchiveWrites(
        [3],
        [
            'keyFile' => static function () use ($file) {
                return $file;
            },
            'url' => static function () {
                return 'https://master.test/fog/service/nodereport.php';
            },
            'pin' => static function () {
                return str_repeat('A', 43) . '=';
            },
            'now' => static function () use (&$clock) {
                return $clock;
            },
            'log' => static function ($line) use (&$log) {
                $log[] = $line;
            },
            'post' => static function () use (&$answer) {
                return $answer;
            },
        ]
    );
};

// No key: one line, then silence inside the hour.
$w = $make($keyFile);
$w->broken(1);
$w->flush();
$t->check('no key: "no report key" is logged', 1 === count($log) && false !== strpos($log[0], 'no report key'));
$w->broken(1);
$w->flush();
$t->check('no key: the same line again inside the hour is dropped', 1 === count($log));

// A key, and the main server answers 401: a different line is logged at once.
NodeIdentity::ensureKey($keyFile);
$clock += 60;
$w->broken(1);
$w->flush();
$t->check(
    'the "did not take (HTTP 401)" line is not hidden by the earlier line',
    2 === count($log) && false !== strpos($log[1], 'HTTP 401')
);
$clock += 60;
$w->broken(1);
$w->flush();
$t->check('the 401 line again inside the hour is dropped', 2 === count($log));
$clock += 3600;
$w->broken(1);
$w->flush();
$t->check('the 401 line is logged again after the hour', 3 === count($log));

// The ok callback runs only for an operation the main server answered ok.
$ran = new \ArrayObject();
$cb = static function ($name) use ($ran) {
    return static function () use ($ran, $name) {
        $ran[] = $name;
    };
};
$answer = [401, ''];
$w->archived(5, 100, 7, $cb('archived-401'));
$w->flush();
$t->check('no callback when the main server answers 401', '' === implode(',', iterator_to_array($ran)));
$answer = [200, json_encode(['results' => [['ok' => false, 'error' => 'refused'], ['ok' => true]]])];
$w->archived(5, 100, 7, $cb('archived-refused'));
$w->drop(['id' => 6, 'imageID' => 7, 'generation' => 1], $cb('drop-ok'));
$w->flush();
$t->check('a refused archived op runs no callback; an accepted drop op does', 'drop-ok' === implode(',', iterator_to_array($ran)));
$ran->exchangeArray([]);
$answer = [200, json_encode(['results' => [['ok' => true], ['ok' => true]]])];
$w->archived(5, 100, 7, $cb('archived-ok'));
$w->drop(['id' => 6, 'imageID' => 7, 'generation' => 1], $cb('drop-ok'));
$w->flush();
$t->check('both accepted ops run their callbacks', 'archived-ok,drop-ok' === implode(',', iterator_to_array($ran)));
$ran->exchangeArray([]);
$w2 = $make($dir . '/missing.key');
$w2->archived(5, 100, 7, $cb('archived-nokey'));
$w2->flush();
$t->check('no callback when the node has no report key', '' === implode(',', iterator_to_array($ran)));

$t->finish();
