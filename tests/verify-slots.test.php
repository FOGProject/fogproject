<?php
/**
 * IMAGEVERIFYMAXJOBS: the cluster-wide cap on verifications (#2429, phase 3).
 *
 * A slot is a named database lock, `fog_imageverify_slot_<md5 of the database>_<i>`, taken with
 * GET_LOCK(name, 0) around one serveImage(). This runs the REAL
 * FOG\Service\VerifySlots and the real ImageVerify::withSlot() with a fake
 * lock function that behaves like the database's named locks (a name is held
 * by one owner at a time). It pins:
 *
 *  1. With N=1 the first acquire gets a slot and a second concurrent one gets
 *     null. After a release the second succeeds. N=2 gives two slots.
 *  2. N=0 (no cap) calls the lock function zero times, for acquire and for
 *     release.
 *  3. The default lock function binds the name as a parameter, and reads only
 *     1 as "taken" (0 is held elsewhere, NULL is an error).
 *  4. withSlot() releases the slot when the verification throws, waits and
 *     logs once when the cap is full, and takes no lock with no cap.
 *  5. _verifyImage() runs serveImage() inside withSlot() with the setting.
 *
 * Usage: php tests/verify-slots.test.php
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

FogTestHarness::boot('verify-slots');

use FOG\Service\ImageVerify;
use FOG\Service\VerifySlots;

/**
 * Named locks as the database keeps them: one holder for each name.
 */
class SlotsFakeLocks
{
    /** @var array<string, bool> name => true while held */
    public static $held = [];
    /** @var array<int, array{0: string, 1: string}> [op, name] of every call */
    public static $calls = [];

    public static function reset()
    {
        self::$held = [];
        self::$calls = [];
    }

    /**
     * How many locks are held now.
     *
     * @return int
     */
    public static function heldCount()
    {
        return count(self::$held);
    }

    public static function call($op, $name)
    {
        self::$calls[] = [$op, $name];
        if ('get' === $op) {
            if (isset(self::$held[$name])) {
                return false;
            }
            self::$held[$name] = true;
            return true;
        }
        $was = isset(self::$held[$name]);
        unset(self::$held[$name]);
        return $was;
    }
}

/**
 * A statement for the default lock function: answers a fixed column.
 */
class SlotsFakeStatement
{
    /** @var array */
    public $args = [];
    /** @var mixed */
    private $_answer;

    public function __construct($answer)
    {
        $this->_answer = $answer;
    }

    public function execute($args = [])
    {
        $this->args = $args;
        return true;
    }

    public function fetchColumn()
    {
        return $this->_answer;
    }
}

/**
 * A PDO handle that records the statement and the bound arguments.
 */
class SlotsFakePdo
{
    /** @var array [sql, statement] */
    public $prepared = [];
    /** @var mixed what fetchColumn() answers */
    public $answer = '1';

    public function prepare($sql)
    {
        $st = new SlotsFakeStatement($this->answer);
        $this->prepared[] = [$sql, $st];
        return $st;
    }
}

/**
 * A database that hands out the recording handle.
 */
class SlotsFakeDb
{
    /** @var SlotsFakePdo */
    public $pdo;

    public function __construct()
    {
        $this->pdo = new SlotsFakePdo();
    }

    public function link()
    {
        return $this->pdo;
    }

    /** @var string */
    public $name = 'fogtest';

    public function dbName()
    {
        return $this->name;
    }
}

$t = new FogChecks();
// The name of a slot has the name of the database.
FogTestHarness::setStatic('FOGBase', 'DB', new SlotsFakeDb());
VerifySlots::$lockFn = ['SlotsFakeLocks', 'call'];
ImageVerify::$log = sys_get_temp_dir() . '/fog-slots-' . getmypid() . '.log';
register_shutdown_function(function () {
    @unlink(ImageVerify::$log);
});

// ---- 1. N = 1 and N = 2 ----------------------------------------------------
SlotsFakeLocks::reset();
$slotOf = static function (int $i, string $db = 'fogtest'): string {
    return 'fog_imageverify_slot_' . md5($db) . '_' . $i;
};
$first = VerifySlots::acquire(1);
$second = VerifySlots::acquire(1);
$t->check(
    'N=1: the first acquire gets a slot, a second concurrent acquire gets null',
    $slotOf(1) === $first && null === $second
);
VerifySlots::release($first);
$third = VerifySlots::acquire(1);
$t->check(
    'after a release the next acquire succeeds',
    $slotOf(1) === $third
);
VerifySlots::release($third);
SlotsFakeLocks::reset();
$a = VerifySlots::acquire(2);
$b = VerifySlots::acquire(2);
$c = VerifySlots::acquire(2);
$t->check(
    'N=2: two different slots, then null',
    $slotOf(1) === $a && $slotOf(2) === $b
        && null === $c
);
VerifySlots::release($a);
VerifySlots::release($b);
$t->check(
    'release gives each lock back and nothing stays held',
    [] === SlotsFakeLocks::$held
);
SlotsFakeLocks::reset();
VerifySlots::release(null);
$t->check(
    'release(null) calls nothing (a pass that never got a slot)',
    [] === SlotsFakeLocks::$calls
);

// ---- 2. N = 0 ---------------------------------------------------------------
SlotsFakeLocks::reset();
$none = VerifySlots::acquire(0);
VerifySlots::release($none);
$neg = VerifySlots::acquire(-3);
VerifySlots::release($neg);
$t->check(
    'N=0 (and below) takes no lock and releases none: the lock function is called zero times',
    [] === SlotsFakeLocks::$calls && VerifySlots::UNCAPPED === $none
        && VerifySlots::UNCAPPED === $neg
);

// ---- 3. The default lock function ------------------------------------------
VerifySlots::$lockFn = null;
$db = new SlotsFakeDb();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
$slot = VerifySlots::acquire(1);
list($sql, $st) = $db->pdo->prepared[0];
$t->check(
    'the default takes GET_LOCK(name, 0) with the name bound as a parameter, never in the text',
    'SELECT GET_LOCK(?, 0)' === $sql && [$slotOf(1)] === $st->args
        && $slotOf(1) === $slot
);
VerifySlots::release($slot);
list($sql, $st) = $db->pdo->prepared[1];
$t->check(
    'the default releases with RELEASE_LOCK(name), the name bound',
    'SELECT RELEASE_LOCK(?)' === $sql && [$slotOf(1)] === $st->args
);
$db->pdo->answer = '0';
$held = VerifySlots::acquire(1);
$db->pdo->answer = null;
$err = VerifySlots::acquire(1);
$t->check(
    'GET_LOCK answering 0 (held elsewhere) or NULL (an error) is not a slot',
    null === $held && null === $err
);
VerifySlots::$lockFn = ['SlotsFakeLocks', 'call'];

// A storage node reads <database>_node. It shares the slots of the main server.
$db->pdo->answer = '1';
$db->name = 'fogtest_node';
\FOG\Service\NodeWrites::useForTest(null, true);
$onNode = VerifySlots::acquire(1);
\FOG\Service\NodeWrites::useForTest();
$db->name = 'other';
$elsewhere = VerifySlots::acquire(1);
$db->name = 'fogtest';
VerifySlots::$lockFn = ['SlotsFakeLocks', 'call'];
$t->check(
    'a storage node takes the slots of the main database, and another FOG takes its own: ' . json_encode([$onNode, $elsewhere]),
    $slotOf(1) === $onNode && $slotOf(1, 'other') === $elsewhere
);
// ---- 4. The wrapper ---------------------------------------------------------
SlotsFakeLocks::reset();
$ran = 0;
$out = ImageVerify::withSlot(
    function () use (&$ran) {
        $ran++;
        return 'result';
    },
    1,
    'img'
);
$t->check(
    'withSlot() returns what the verification returns and releases the slot',
    'result' === $out && 1 === $ran && [] === SlotsFakeLocks::$held
        && [['get', $slotOf(1)], ['release', $slotOf(1)]]
            === SlotsFakeLocks::$calls
);
SlotsFakeLocks::reset();
$thrown = null;
try {
    ImageVerify::withSlot(
        function () {
            throw new \RuntimeException('boom');
        },
        1,
        'img'
    );
} catch (\RuntimeException $e) {
    $thrown = $e->getMessage();
}
$t->check(
    'withSlot() releases the slot even when the verification throws, and the throw goes on',
    'boom' === $thrown && [] === SlotsFakeLocks::$held
        && ['release', $slotOf(1)] === end(SlotsFakeLocks::$calls)
);
// With the cap full the wrapper waits (SLOT_WAIT), logs once, and runs when a
// slot frees. The sleeper frees the slot on its third call.
SlotsFakeLocks::reset();
SlotsFakeLocks::$held[$slotOf(1)] = true;
$naps = [];
ImageVerify::$slotSleeper = function ($seconds) use (&$naps) {
    $naps[] = $seconds;
    if (3 === count($naps)) {
        SlotsFakeLocks::$held = [];
    }
};
@unlink(ImageVerify::$log);
$ran = 0;
ImageVerify::withSlot(
    function () use (&$ran) {
        $ran++;
    },
    1,
    'waits'
);
$logged = (string)file_get_contents(ImageVerify::$log);
$t->check(
    'with every slot taken it waits SLOT_WAIT seconds for each try, logs once, then runs',
    [ImageVerify::SLOT_WAIT, ImageVerify::SLOT_WAIT, ImageVerify::SLOT_WAIT] === $naps
        && 1 === $ran
        && 1 === substr_count($logged, 'All verification slots are in use')
        && 0 === SlotsFakeLocks::heldCount()
);
ImageVerify::$slotSleeper = function ($seconds) {
    throw new \LogicException('must not wait with no cap');
};
SlotsFakeLocks::reset();
$ran = 0;
ImageVerify::withSlot(
    function () use (&$ran) {
        $ran++;
    },
    0,
    'uncapped'
);
$t->check(
    'with no cap the wrapper runs at once and calls the lock function zero times',
    1 === $ran && [] === SlotsFakeLocks::$calls
);
ImageVerify::$slotSleeper = null;

// ---- 5. The wiring ----------------------------------------------------------
// The release on a throw and the wait are driven above through the real
// withSlot(). What stays a source pin is one small fact: _verifyImage() needs
// an Image row and the node table, so it is not driven here. Both the request
// path and the full pass reach serveImage() only through it.
$src = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Service/ImageVerify.php'
);
$verify = (int)strpos($src, 'function _verifyImage(');
$body = substr($src, $verify, (int)strpos($src, 'public static function withSlot(') - $verify);
$t->check(
    '_verifyImage() runs serveImage() inside withSlot() with IMAGEVERIFYMAXJOBS',
    1 === preg_match('/self::withSlot\(\s*function \(\) use \(.*?\$recorded = self::serveImage\(/s', $body)
        && false !== strpos($body, "(int)self::getSetting('IMAGEVERIFYMAXJOBS')")
);

$t->finish();
