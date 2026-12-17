<?php
/**
 * The capture hands the new master to FOGImageVerify (#2429, phase 4, slice 4).
 *
 * With IMAGEVERIFYREPAIR on, the replicator holds an image until its master
 * copy is Verified. A capture makes a new generation and purges the old
 * manifests, so without a handoff the master stays unverified until the next
 * full pass (up to an hour) and replication waits that long. TaskQueue's
 * _moveUpload() marks the node the capture wrote to as DUE after the purge, so
 * that node's 60 second look builds the manifest and verifies the master.
 *
 * This runs the REAL TaskQueue::_moveUpload() (lifted into a class whose
 * collaborators are doubles: the SSH session, the manifest and verification
 * managers, the audit writer). It pins:
 *
 *  1. Setting on: markDue() is called once, for the image and for the node
 *     the capture wrote to, AFTER the manifests of the older generations are
 *     purged.
 *  2. Setting off: markDue() is never called, and the purge runs as before.
 *  3. A markDue() that throws does not fail the capture: the move still
 *     finishes, and the run is marked PARTIAL.
 *  4. A task that is not a capture hands nothing off.
 *
 * Usage: php tests/capture-verify-handoff.test.php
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

FogTestHarness::boot('capture-verify-handoff');

$queue = dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskQueue.php';

// The doubles live in a namespace of their own, so the lifted method
// resolves Audit, Image and the two managers to them.
eval(
    'namespace FOGTest;'
    . 'class Audit extends \FOG\Audit\Audit {'
    . '  public static $outcomes = [];'
    . '  public static function markOutcome($outcome, $detail = "") { self::$outcomes[] = [$outcome, $detail]; }'
    . '}'
    . 'class Image {'
    . '  public static function parseSectorSize($dump) { return 0; }'
    . '}'
    . 'class ImageManifestFileManager {'
    . '  public function purgeOlder($imageID, $generation) { Q::$events[] = "purge"; }'
    . '}'
    // The newest-copy flag turns landed after the move (#2961); its SQL runs
    // in tests/image-source-db.test.php. Kept out of $events, which the
    // cases below compare as a whole.
    . 'class ImageSource {'
    . '  public static function landed($imageID, $groupID) { return true; }'
    . '}'
    . 'class ImageVerificationManager {'
    . '  public static $throw = false;'
    . '  public function markDue($imageID, $nodeID) {'
    . '    if (self::$throw) { throw new \RuntimeException("db gone"); }'
    . '    Q::$events[] = "due"; Q::$due[] = [$imageID, $nodeID];'
    . '  }'
    . '}'
    // A row of the image or the node: get() and the setters _moveUpload() uses.
    . 'class Row {'
    . '  public $d;'
    . '  public function __construct(array $d) { $this->d = $d; }'
    . '  public function get($k) { return $this->d[$k] ?? ""; }'
    . '  public function set($k, $v) { $this->d[$k] = $v; return $this; }'
    . '  public function save() { Q::$events[] = "save"; return true; }'
    . '  public function sshPort() { return 22; }'
    . '}'
    // _moveUpload() asks whether this is a storage node install: it is not.
    . 'class NodeWrites {'
    . '  public static function active() { return false; }'
    . '}'
    . 'class Task {'
    . '  public static $capture = true;'
    . '  public function isCapture() { return self::$capture; }'
    . '}'
    . 'class Ssh {'
    . '  public $username; public $password; public $host;'
    . '  public function connect($a, $port) { return true; }'
    . '  public function exists($p) { return false; }'
    . '  public function delete($p) { return true; }'
    . '  public function sftp_rename($a, $b) { return true; }'
    . '  public function sftp_chmod($p, $m) { return true; }'
    . '  public function readFile($p) { return ""; }'
    . '  public function size($p) { return 0; }'
    . '  public function disconnect() { }'
    . '}'
    . 'class Q {'
    . '  public static $events = []; public static $due = []; public static $settings = [];'
    . '  public static $FOGSSH; public static $Host;'
    . '  public $Task; public $Image; public $StorageNode;'
    . '  public static function getSetting($k) { return self::$settings[$k] ?? ""; }'
    . '  public static function hasRequestParam($k) { return true; }'
    . '  public static function requestParam($k) { return "aa:bb:cc:dd:ee:ff"; }'
    . '  public static function niceDate() { return new \DateTime("2030-01-01 10:00:00"); }'
    . FogTestHarness::liftMethod($queue, '_moveUpload')
    // The test calls the private method through this.
    . '  public function run() { $this->_moveUpload(); }'
    . '}'
);

/**
 * Runs the real _moveUpload() for a capture of image 7 to node 3.
 *
 * @param bool $setting IMAGEVERIFYREPAIR on.
 * @param bool $capture True when the task is a capture.
 * @param bool $throw   True when markDue() throws.
 * @param bool $https   True when the capture node has serveHttps on.
 *
 * @return array The events in order, and the exception message ('' for none).
 */
function runHandoff($setting, $capture = true, $throw = false, $https = false)
{
    \FOGTest\Q::$events = [];
    \FOGTest\Q::$due = [];
    \FOGTest\Audit::$outcomes = [];
    \FOGTest\Task::$capture = $capture;
    \FOGTest\ImageVerificationManager::$throw = $throw;
    \FOGTest\Q::$settings = ['IMAGEVERIFYREPAIR' => $setting ? '1' : '0'];
    \FOGTest\Q::$FOGSSH = new \FOGTest\Ssh();
    \FOGTest\Q::$Host = new \FOGTest\Row(['archID' => 0]);
    $q = new \FOGTest\Q();
    $q->Task = new \FOGTest\Task();
    $q->Image = new \FOGTest\Row(['id' => 7, 'generation' => 2, 'path' => 'img7', 'format' => 0]);
    $q->StorageNode = new \FOGTest\Row(
        ['id' => 3, 'ftppath' => '/images', 'user' => 'u', 'pass' => 'p', 'ip' => '10.0.0.3',
            'serveHttps' => $https ? 1 : 0]
    );
    $error = '';
    try {
        $q->run();
    } catch (\Throwable $e) {
        $error = $e->getMessage();
    }
    return [\FOGTest\Q::$events, $error];
}

$t = new FogChecks();

list($events, $error) = runHandoff(true);
$t->check(
    'premise: the capture moved, bumped the generation (saved) and purged the old manifests',
    '' === $error && in_array('save', $events, true) && in_array('purge', $events, true)
);
$t->check(
    'setting on: markDue() is called once, for the image and the node the capture wrote to (7, 3)',
    [[7, 3]] === \FOGTest\Q::$due
);
$t->check(
    'setting on: the handoff comes after the purge of the older manifests',
    array_search('purge', $events, true) < array_search('due', $events, true)
);

list($events, $error) = runHandoff(false);
$t->check(
    'setting off: markDue() is never called; the purge runs as before',
    '' === $error && [] === \FOGTest\Q::$due && in_array('purge', $events, true)
);

// An HTTPS deploy needs a verified manifest of the current generation
// (ADR 0046), so a node that serves HTTPS is handed off with the setting off.
list($events, $error) = runHandoff(false, true, false, true);
$t->check(
    'setting off, node serves HTTPS: markDue() is called once for (7, 3) after the purge',
    '' === $error && [[7, 3]] === \FOGTest\Q::$due
        && array_search('purge', $events, true) < array_search('due', $events, true)
);

list($events, $error) = runHandoff(false, true, false, false);
$t->check(
    'setting off, node does not serve HTTPS: markDue() is never called',
    '' === $error && [] === \FOGTest\Q::$due
);

list($events, $error) = runHandoff(true, true, false, true);
$t->check(
    'setting on, node serves HTTPS: markDue() is called once, not twice',
    '' === $error && [[7, 3]] === \FOGTest\Q::$due
);

list($events, $error) = runHandoff(true, true, true);
$t->check(
    'setting on, markDue() throws: the capture does not fail, and the run is marked PARTIAL with the reason',
    '' === $error
        && 1 === count(\FOGTest\Audit::$outcomes)
        && 'partial' === \FOGTest\Audit::$outcomes[0][0]
        && false !== strpos(\FOGTest\Audit::$outcomes[0][1], 'db gone')
);

list($events, $error) = runHandoff(true, false);
$t->check(
    'setting on, a task that is not a capture: nothing is handed off',
    [] === \FOGTest\Q::$due && [] === $events
);

$t->finish();
