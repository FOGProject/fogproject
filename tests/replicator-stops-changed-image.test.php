<?php
/**
 * The replicator stops a running push of an image that is not ready any more
 * (#3806, part of #3643).
 *
 * THE RISK. A push can run longer than a cycle. An image that is deleted or
 * renamed, or whose imaging engine is changed, is not in the list of the push
 * any more, so nothing reaches its running transfer. That transfer then writes
 * files of the old engine into a folder that FOG empties. The other way is as
 * bad: a check that fails, or that reads one letter case as another image,
 * must not stop the copies of the images that are fine.
 *
 * This runs the REAL _stopChangedImages() and _commonOutput() of
 * FOGReplicator, lifted into the stub service of
 * tests/lib/replicate-items-harness.php. The database is a double that answers
 * one statement only, and compares names without the letter case, as the
 * collation of the images table does. The statement itself, and a transfer
 * that is a real process, run in tests/image-changing-guards-db.test.php.
 *
 *  1. State 1, state 2, a deleted image, another name, another letter case:
 *     stopped, in the group push and in the node push.
 *  2. State 0, also of a disabled image, and a snapin: never stopped.
 *  3. A failed query stops nothing, and says so.
 *  4. No running image push: no query.
 *  5. The cycle asks at its start, also when it then does nothing else.
 *
 * Usage: php tests/replicator-stops-changed-image.test.php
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

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicator-stops-changed-image');

// No file is copied here, so the FTP server has no members but its link.
ReplicateItemsHarness::load('public $_link;');

$replicator = dirname(__DIR__) . '/packages/web/src/Service/FOGReplicator.php';

/**
 * The images table, as the statement of _stopChangedImages() reads it.
 */
class RscImages
{
    /** @var array image name => imageDataState */
    public static $rows = [];
    /** @var string the call that fails, '' for none */
    public static $fail = '';
    /** @var array[] the names of each statement that ran */
    public static $asked = [];
    /** @var string[] the names of this statement */
    private $_names = [];

    public function link(): self
    {
        return $this;
    }
    public function prepare(string $sql): self
    {
        self::_failAt('prepare');
        // Another statement has another meaning, and this double cannot
        // answer it: a filter on imageEnabled would stop a disabled image.
        if (!preg_match('/^SELECT `imageName` FROM `images` WHERE `imageDataState` = 0 AND `imageName` IN \(\?(,\?)*\)$/', $sql)) {
            throw new \LogicException("the double does not know: $sql");
        }
        return new self();
    }
    public function execute(array $names): void
    {
        self::_failAt('execute');
        self::$asked[] = $names;
        $this->_names = array_map('strtolower', $names);
    }
    public function fetchAll(int $mode): array
    {
        self::_failAt('fetchAll');
        $found = [];
        foreach (self::$rows as $name => $state) {
            if (0 === $state && in_array(strtolower((string)$name), $this->_names, true)) {
                $found[] = (string)$name;
            }
        }
        return $found;
    }
    private static function _failAt(string $call): void
    {
        if ($call === self::$fail) {
            // A server puts the text of the query in some messages.
            throw new \PDOException("server has\ngone away");
        }
    }
}

eval(
    "namespace FOGTest;\n"
    . "use FOG\\Util\\ImagingEngine;\n"
    . 'class ChangedRep extends Svc {'
    . '  public static $DB; public static $_repOn = 1;'
    . '  public $steps = []; public $master = true;'
    . '  public function __construct() { self::$DB = new \RscImages(); }'
    . '  protected function stopTransfers($t, $n, ?int $i = null) { $this->steps[] = "stop"; parent::stopTransfers($t, $n, $i); }'
    . '  public function _purgeExpiredTransfers() { $this->steps[] = "purge"; }'
    . '  public function _handBackVerified() { $this->steps[] = "hand back"; }'
    . '  public function _d($key, $sub = "") { return "msg" === $key ? "disabled" : "SYNCREPLICATOR"; }'
    . '  public function checkIfNodeMaster() { if (!$this->master) { throw new \Exception("not the master"); } return [(object)["id" => 1]]; }'
    . '  public function _pushCycle($nodes) { $this->steps[] = "push"; }'
    . '  public function imagePullPass() { $this->steps[] = "pull"; }'
    . FogTestHarness::liftMethod($replicator, '_stopChangedImages')
    . FogTestHarness::liftMethod($replicator, '_commonOutput')
    . '}'
);

$t = new FogChecks();

/**
 * One look of the replicator at its running transfers.
 *
 * @param array  $running procRef: type => key => transfers
 * @param array  $rows    the images: name => imageDataState
 * @param string $fail    the database call that fails, '' for none
 *
 * @return array [the replicator, "type key" of each stop, the log lines]
 */
function rscLook(array $running, array $rows, string $fail = ''): array
{
    RscImages::$rows = $rows;
    RscImages::$fail = $fail;
    RscImages::$asked = [];
    \FOGTest\Svc::$out = [];
    $rep = new \FOGTest\ChangedRep();
    $rep->procRef = $running;
    $rep->_stopChangedImages();
    return [
        $rep,
        array_map(static function ($stop) {
            return "$stop[0] $stop[1]" . (null === $stop[2] ? '' : " $stop[2]");
        }, $rep->stopped),
        \FOGTest\Svc::$out
    ];
}

$stopLine = static function (string $name): string {
    return " * Stopping the copy of image $name: it is not there any more, or its imaging engine was changed";
};

// ------------------------------------------- 1. an image that is not ready

foreach ([
    'an image in state 1' => ['img1' => 1],
    'an image in state 2' => ['img1' => 2],
    'an image in a state FOG does not know' => ['img1' => 3],
    'a deleted image' => [],
    'an image with another name now' => ['img1 old' => 0],
    'a name that differs in the letter case only' => ['IMG1' => 0],
] as $what => $rows) {
    list(, $stops, $log) = rscLook(
        ['group' => ['Image:img1' => [5 => 'stub', 6 => 'stub']], 'node' => ['Image:img1' => [7 => 'stub']]],
        $rows
    );
    $t->check(
        "1 $what: every transfer of the group push and of the node push is stopped: " . json_encode($stops),
        ['group Image:img1', 'node Image:img1'] === $stops
    );
    $t->check("1 $what: the log names the image, once for each push: " . json_encode($log), [$stopLine('img1'), $stopLine('img1')] === $log);
}
list(, $stops, $log) = rscLook(['group' => ["Image:a:b\nc" => [5 => 'stub'], 'Image:7' => [5 => 'stub']]], ['7' => 0]);
$t->check(
    '1 a name with a colon and a line break is stopped, and is one line in the log: ' . json_encode([$stops, $log]),
    ["group Image:a:b\nc"] === $stops && [$stopLine('a:b\nc')] === $log
);

// ------------------------------------------------ 2. what is never stopped

list(, $stops, $log) = rscLook(
    ['group' => ['Image:img1' => [5 => 'stub'], 'Image:gone' => [5 => 'stub'], 'Snapin:gone' => [5 => 'stub']]],
    ['img1' => 0]
);
$t->check(
    '2 an image in state 0 and a snapin go on beside an image that is stopped: ' . json_encode([$stops, $log]),
    ['group Image:gone'] === $stops && [$stopLine('gone')] === $log
);
$t->check(
    '2 the statement asks for the images only: ' . json_encode(RscImages::$asked),
    [['img1', 'gone']] === RscImages::$asked
);
// The double refuses a statement that also reads imageEnabled.
list(, $stops, $log) = rscLook(['node' => ['Image:off' => [5 => 'stub']]], ['off' => 0]);
$t->check('2 a disabled image in state 0 is not stopped: ' . json_encode([$stops, $log]), [] === $stops && [] === $log);

// ------------------------------------------------------- 3. a failed query

foreach (['prepare', 'execute', 'fetchAll'] as $call) {
    list(, $stops, $log) = rscLook(
        ['group' => ['Image:img1' => [5 => 'stub'], 'Image:gone' => [5 => 'stub']]],
        ['img1' => 0],
        $call
    );
    $t->check(
        "3 a query that fails at $call() stops nothing, and the log says so in one line: " . json_encode([$stops, $log]),
        [] === $stops && [' * Could not check the running image copies: server has\ngone away'] === $log
    );
}

// --------------------------------------------------- 4. nothing to ask for

foreach ([
    'no transfer' => [],
    'a snapin only' => ['group' => ['Snapin:img1' => [5 => 'stub']], 'node' => ['Snapin:img1' => [5 => 'stub']]],
    // stopTransfers() leaves the key until the next housekeeping.
    'an image whose transfers were stopped' => ['group' => ['Image:gone' => []]],
] as $what => $running) {
    list(, $stops, $log) = rscLook($running, []);
    $t->check("4 $what: no query, no stop and no line: " . json_encode([RscImages::$asked, $stops, $log]), [[], [], []] === [RscImages::$asked, $stops, $log]);
}

// ----------------------------------------------------------- 5. the caller

foreach ([
    'a normal cycle' => ['1', true, ['purge', 'stop', 'hand back', 'push', 'pull']],
    'the service is off' => ['0', true, ['purge', 'stop']],
    'a machine that masters no node' => ['1', false, ['purge', 'stop', 'hand back', 'pull']],
] as $what => list($enabled, $master, $want)) {
    RscImages::$rows = [];
    RscImages::$fail = '';
    \FOGTest\Svc::$settings = ['SYNCREPLICATORGLOBALENABLED' => $enabled];
    $rep = new \FOGTest\ChangedRep();
    $rep->master = $master;
    $rep->procRef = ['group' => ['Image:gone' => [5 => 'stub']]];
    $rep->_commonOutput();
    $t->check("5 $what: the running push is stopped before the cycle goes on: " . json_encode($rep->steps), $want === $rep->steps);
}

$t->finish();
