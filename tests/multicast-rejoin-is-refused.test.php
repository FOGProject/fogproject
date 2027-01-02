<?php
/**
 * A host that has already joined a multicast session cannot rejoin it.
 *
 * THE FAILURE. udpcast carries no metadata: the server chains one
 * udp-sender per image file on a shared portbase and the Nth receiver a
 * client opens gets the Nth stream. A host that reboots part way through a
 * session -- a power cut, a bad NIC, someone hitting reset -- is handed the
 * same task by the boot menu, opens its FIRST receiver against whichever
 * sender happens to be running now, and is one or more streams out of step
 * for the rest of the session. Before #1743 that silently restored one
 * partition's filesystem onto another; since #1743 FOS names the stream and
 * refuses it, but only after it has already laid down the partition table.
 * Either way the host is destroyed. Issue #1744.
 *
 * WHAT THIS PINS is the refusal in TaskQueue::checkIn(), which is where FOS
 * blocks before fog.download touches the disk -- fog.checkin POSTs
 * service/mc_checkin.php and waits for '##@GO', so a throw here costs the
 * host nothing at all.
 *
 * Both halves of the condition are load bearing, and two of the five cases
 * below exist only to hold them:
 *
 *   prior state    clients   meaning                        answer
 *   queued         0         first host, session idle       join
 *   queued         2         another host joining a live    join
 *                            session -- the normal way
 *                            multicast works
 *   checked in     0         this host retrying after a     join
 *                            transient failure later in
 *                            checkIn(); nobody got through
 *   checked in     1         REJOIN                         refuse
 *   in progress    2         REJOIN                         refuse
 *
 * State alone would lock a host out of its own retry, because taskCheckIn()
 * has already moved the state by the time anything else in checkIn() can
 * fail. A client count alone would refuse every host after the first, which
 * is multicast itself.
 *
 * These checks drive the REAL checkIn() over stand-in collaborators. The
 * database surface is stubbed; the branch, the condition and the echoed
 * answer are the shipped code.
 *
 * Usage: php tests/multicast-rejoin-is-refused.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG;

require_once __DIR__ . '/lib/verify-rows.php';

use FOG\Items\StorageNode;
use FOG\TaskHandling\TaskQueue;

defined('DS') || define('DS', DIRECTORY_SEPARATOR);

/**
 * Output escaper.
 *
 * checkIn()'s catch arm echoes through this, so it has to exist for the
 * refusal to be observable at all. Same call as the real one.
 */
class Initiator
{
    /**
     * Escapes a value for HTML output.
     *
     * @param mixed $value The value to escape.
     *
     * @return string
     */
    public static function e($value)
    {
        return htmlspecialchars(
            (string)($value ?? ''),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
            false
        );
    }
}

// checkIn()'s catch arm names it globally, and this file is namespaced.
class_alias('FOG\\Initiator', 'Initiator');

/**
 * Reads a task state id out of TaskState.php.
 *
 * The states are literals in the real class rather than constants, and that
 * class cannot be loaded here (FOGController wants a database). Parsing the
 * source keeps the numbers in this harness sourced from the one place that
 * emits them instead of from a belief about what they are.
 *
 * @param string $var The local variable the getter assigns.
 *
 * @return int
 */
function stateFromSource($var)
{
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/src/Items/TaskState.php'
    );
    if (preg_match('/\$' . $var . ' = ([0-9]+);/', $src, $m)) {
        return (int)$m[1];
    }
    fwrite(STDERR, "cannot read \$$var from TaskState.php\n");
    exit(1);
}

/** @var int $QUEUED The literal queued state. */
$QUEUED = stateFromSource('queuedState');
/** @var int $CHECKEDIN The checked-in state. */
$CHECKEDIN = stateFromSource('checkedInState');
/** @var int $PROGRESS The in-progress state. */
$PROGRESS = stateFromSource('progressState');

/**
 * Stand-in for the real base class.
 *
 * checkIn() reaches the parent for the three task states, for minId(), and
 * for the current host. Everything else it needs is on collaborators.
 */
abstract class RejoinBase
{
    /** @var object|null The host being checked in. */
    public static $Host;
    /** @var RejoinDb|null The database handle the REAL DeployPolicy queries. */
    public static $DB;
    /** @var array The settings the real DeployPolicy reads. */
    public static $settings = ['IMAGEVERIFYDEPLOYPOLICY' => 'off'];

    /**
     * Reads a setting.
     *
     * @param string $key The setting.
     *
     * @return mixed
     */
    public static function getSetting($key)
    {
        return self::$settings[$key] ?? null;
    }

    /**
     * A request field. FOS sends no fwstage here, so there is none.
     *
     * @param string $key     The field.
     * @param mixed  $default The value when it is missing.
     *
     * @return mixed
     */
    public static function requestParam($key, $default = null)
    {
        return $default;
    }

    /**
     * The checked-in state id.
     *
     * @return int
     */
    public static function getCheckedInState()
    {
        return stateFromSource('checkedInState');
    }

    /**
     * The current time.
     *
     * @return \DateTime
     */
    public static function niceDate()
    {
        // Only the clock the check-in time is stamped with.
        return new \DateTime();
    }

    /**
     * The canceled state id.
     *
     * @return int
     */
    public static function getCancelledState()
    {
        return stateFromSource('cancelledState');
    }

    /**
     * The in-progress state id.
     *
     * @return int
     */
    public static function getProgressState()
    {
        return stateFromSource('progressState');
    }

    /**
     * The states a task can sit in before it starts.
     *
     * Present so that a mutation swapping the refusal's list for this one
     * runs rather than fatals -- it must fail on behavior, not on a missing
     * method.
     *
     * @return array
     */
    public static function getQueuedStates()
    {
        return range(0, stateFromSource('checkedInState'));
    }

    /**
     * Smallest id in a list.
     *
     * @param array $ids The ids.
     *
     * @return int
     */
    public static function minId($ids)
    {
        return (int)min((array)$ids);
    }
}

/*
 * Declared under its own name and aliased into place. Four other tests
 * declare a flat FOG\FOGBase stub of their own, and PHPStan analyzes
 * tests/ as one program -- naming the shared class from this file would
 * measure the reference against whichever declaration it read first. The
 * alias is what tests/lib/stub-buckets.php then re-exports as
 * FOG\Base\FOGBase for the real TaskQueue to extend.
 */
class_alias('FOG\\RejoinBase', 'FOG\\FOGBase');

/**
 * Association lookup.
 */
class Route
{
    /**
     * Ids for a relation.
     *
     * checkIn() asks this for the session behind the task; one session, and
     * which id it is does not matter to anything under test.
     *
     * @param string $class  The class asked for.
     * @param array  $where  The filter.
     * @param string $field  The field wanted.
     *
     * @return array
     */
    public static function getIds($class, $where = [], $field = '')
    {
        return [1];
    }
}

/**
 * A task row.
 */
class Task
{
    /** @var array Field values. */
    public $data = [];
    /** @var bool Whether taskCheckIn() ran. */
    public $checkedIn = false;

    /**
     * Reads a field.
     *
     * @param string $key The field.
     *
     * @return mixed
     */
    public function get($key)
    {
        return isset($this->data[$key]) ? $this->data[$key] : '';
    }

    /**
     * Writes a field.
     *
     * @param string $key   The field.
     * @param mixed  $value The value.
     *
     * @return $this
     */
    public function set($key, $value)
    {
        $this->data[$key] = $value;
        return $this;
    }

    /**
     * Moves the task to the checked-in state.
     *
     * Mirrors the real Task::taskCheckIn(), which sets that state on every
     * call where the task is not already in it
     * (packages/web/src/Items/Task.php:384). That move is the reason
     * checkIn() has to read the state BEFORE calling this, so the stub has
     * to make it too or the mutation is invisible.
     *
     * @return void
     */
    public function taskCheckIn()
    {
        $this->checkedIn = true;
        $this->data['stateID'] = self::checkedInState();
    }

    /**
     * The checked-in state id.
     *
     * @return int
     */
    private static function checkedInState()
    {
        return stateFromSource('checkedInState');
    }

    /**
     * Whether this is a capture.
     *
     * @return bool
     */
    public function isCapture()
    {
        return false;
    }

    public function isHostless(): bool
    {
        return true;
    }

    /**
     * Whether this is a multicast deploy.
     *
     * @return bool
     */
    public function isMulticast()
    {
        return true;
    }

    /**
     * Persists the row while the task is active; there is no row to lock.
     *
     * @param array         $fields The fields.
     * @param callable|null $also   The join of the session.
     *
     * @return bool
     */
    public function saveLive(array $fields, ?callable $also = null)
    {
        $this->data = $fields + $this->data;
        if (null !== $also) {
            $also();
        }
        return $this->save();
    }

    /**
     * Persists the row.
     *
     * @return bool
     */
    public function save()
    {
        // The clean stop. checkIn() saves the task right after the join, and
        // an unresolvable host no longer ends the method early (a hostless
        // task, found by its boot token, has no host and must check in like
        // any other). Everything past this save is task-log and event work
        // this harness has no business standing in for. The catch arm
        // echoes the message, so '##@GO' still means "the join was allowed".
        throw new \Exception('##@GO');
    }

    /**
     * Whether the task is forced.
     *
     * @return bool
     */
    public function isForced()
    {
        return false;
    }
}

/**
 * A multicast session row.
 */
class MulticastSession
{
    public function archiveGeneration(): ?int
    {
        return null;
    }

    /** @var array Field values. */
    public $data = [];
    /** @var bool Whether save() ran. */
    public $saved = false;
    /** @var mixed What checkIn() looked the session up by. */
    public $lookedUpBy;

    /**
     * Loads the session.
     *
     * The parameter is untyped because tests/lib/bootmenu-harness.php
     * declares a stand-in of the same name that is handed a row array --
     * PHPStan analyzes tests/ as one program and measures both call sites
     * against whichever declaration it reads first.
     *
     * @param mixed $id The session id.
     */
    public function __construct($id = null)
    {
        $this->data = $GLOBALS['fogSessionRow'];
        $this->lookedUpBy = $id;
        // checkIn() builds this itself, so the harness keeps a handle on
        // the instance to read back what the method did to the row.
        $GLOBALS['fogSession'] = $this;
    }

    /**
     * The site node that sends the session (#2892): the real rule. A check
     * at the end of this file compares it with the model's body.
     *
     * @return StorageNode|null
     */
    public function siteNode(): ?StorageNode
    {
        $nodeID = (int)$this->get('nodeID');
        if ($nodeID < 1) {
            return null;
        }
        $Node = new StorageNode($nodeID);
        return $Node->isValid() && 1 === (int)$Node->get('isEnabled')
            ? $Node
            : null;
    }

    /**
     * The session's image, which the deploy policy check reads (#2429).
     *
     * @return RejoinImage
     */
    public function getImage()
    {
        // The engine check loads the image before the counted scenarios
        // set this to 0, so start from 0 when it is unset.
        $GLOBALS['sessionImageLoads'] = ($GLOBALS['sessionImageLoads'] ?? 0) + 1;
        return new RejoinImage($GLOBALS['sessionImageEngine'] ?? 'partclone');
    }

    /**
     * Whether the session exists.
     *
     * @return bool
     */
    public function isValid()
    {
        return true;
    }

    /**
     * Reads a field.
     *
     * @param string $key The field.
     *
     * @return mixed
     */
    public function get($key)
    {
        return isset($this->data[$key]) ? $this->data[$key] : '';
    }

    /**
     * No scenario here has a host of an ended stream; that rule is in
     * multicast-ends-cleanly-db.test.php.
     *
     * @return bool
     */
    public function isFromEarlierStream()
    {
        return false;
    }

    /**
     * Writes a field.
     *
     * @param string $key   The field.
     * @param mixed  $value The value.
     *
     * @return $this
     */
    public function set($key, $value)
    {
        $this->data[$key] = $value;
        return $this;
    }

    /**
     * Persists the row.
     *
     * @return bool
     */
    public function save()
    {
        $this->saved = true;
        return true;
    }
}

/**
 * The audit trail, which checkIn() writes to after the join.
 */
class Audit
{
    const SOURCE_ANONYMOUS = 'anonymous';

    public static function record(array $row)
    {
    }
}

/**
 * The task naming helper checkIn() asks for the audit label.
 */
class RejoinTokenStub
{
    public static function label($Task, $Host)
    {
        return '';
    }
}
/**
 * The one data source of the REAL FOG\Util\DeployPolicy (#2429) that checkIn()
 * runs on the session's master node: the verification query. A node in
 * `$copies` has a row; any other has none. Each query's node ids are kept.
 */
class RejoinDb extends \VerifyRowsDb
{
    /** @var array nodeID => [ivState, ivGeneration] */
    public static $copies = [];
    /** @var array the node ids of each query */
    public static $queries = [];

    /**
     * The copies set by the test.
     *
     * @return array
     */
    protected static function knownCopies()
    {
        return self::$copies;
    }

    /**
     * Does the join of the session (#3436); any other query is the policy's.
     *
     * @param string $sql   The statement.
     * @param array  $flags Unused.
     * @param array  $binds The bound values.
     *
     * @return static
     */
    public function query($sql, $flags = [], $binds = [])
    {
        if (0 !== strpos($sql, 'UPDATE `multicastSessions` SET')) {
            return parent::query($sql, $flags, $binds);
        }
        $clients = (int)$GLOBALS['fogSession']->get('clients');
        $GLOBALS['fogSession']
            ->set('clients', $clients < 0 ? 1 : $clients + 1)
            ->set('stateID', $binds[':progress']);
        return $this;
    }

    /**
     * The join above always changes the session row.
     *
     * @return int
     */
    public function affectedRows()
    {
        return 1;
    }

    /**
     * Forgets the queries seen so far.
     *
     * @return void
     */
    public static function reset()
    {
        self::$queries = [];
    }

    /**
     * The node ids of each query so far.
     *
     * @return array
     */
    public static function seen()
    {
        return self::$queries;
    }
}

/**
 * The session's image: id 7, named for the refusal message.
 */
class RejoinImage
{
    /** @var string */
    private $engine;

    public function __construct(string $engine = 'partclone')
    {
        $this->engine = $engine;
    }

    /**
     * Reads a field.
     *
     * @param string $key The field.
     *
     * @return mixed
     */
    public function get($key = '')
    {
        $f = ['id' => 7, 'name' => 'win11', 'engine' => $this->engine];
        return $f[$key] ?? '';
    }
}
// Aliased straight to the real name rather than declared as FOG\BootToken,
// which tests/lib/bootmenu-harness.php already declares as a different stub.
class_alias('FOG\\RejoinTokenStub', 'FOG\\TaskHandling\\BootToken');

/**
 * The storage node checkIn() reads after the join.
 */
class RejoinNode
{
    /** @var int The node id. */
    private $_id;
    /** @var array The ids of the nodes a scenario disables. */
    public static $disabled = [];

    /**
     * A node with an id and a name derived from it, 0 for none.
     *
     * @param int $id The node id.
     */
    public function __construct($id = 0)
    {
        $this->_id = $id;
    }

    public function get($key)
    {
        $f = [
            'id' => $this->_id,
            'name' => 'Node' . $this->_id,
            // A node a scenario disables is not an enabled site node.
            'isEnabled' => in_array($this->_id, self::$disabled, true) ? 0 : 1
        ];
        return $this->_id > 0 ? ($f[$key] ?? '') : '';
    }

    /**
     * Whether the node exists: checkIn() builds a session's site node with
     * `new StorageNode($id)` (#2892), which resolves to this class.
     *
     * @return bool
     */
    public function isValid()
    {
        return $this->_id > 0;
    }
}
class_alias('FOG\\RejoinNode', 'FOG\\Items\\StorageNode');

/**
 * The host.
 *
 * Deliberately invalid: nothing past the join in checkIn() reads it, and an
 * invalid host is what an unregistered machine's hostless task leaves
 * behind, which checkIn() must now carry through rather than stop at.
 */
class Host
{
    /**
     * Whether the host exists.
     *
     * @return bool
     */
    public function isValid()
    {
        return false;
    }

    /**
     * Reads a field.
     *
     * @param string $key The field.
     *
     * @return mixed
     */
    public function get($key)
    {
        return '';
    }
}

require_once __DIR__ . '/lib/stub-buckets.php';
// The deploy policy is the real class (#2429), over the RejoinBase stub and
// the RejoinDb handle. Loaded after stub-buckets.php, so its `use FOG\Base\FOGBase`
// finds the alias.
require_once dirname(__DIR__) . '/packages/web/src/Exception/DeployRefused.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/ImageIntegrity.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/ImagingEngine.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/WimEdition.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/DeployPolicy.php';
// checkIn() asks it whether the task is held (#2457). It asks
// FirmwareApproval whether a deploy carries the firmware first flag.
require_once dirname(__DIR__) . '/packages/web/src/Util/FirmwareApproval.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/FirmwareCompliance.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/FirmwareHold.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/ArchiveUnicast.php';
// TaskType provides the real task IDs without constructing a controller.
class_alias(RejoinBase::class, \FOG\Base\FOGController::class);
require_once dirname(__DIR__) . '/packages/web/src/Items/TaskType.php';
require_once dirname(__DIR__) . '/packages/web/src/Util/BiosProfileTask.php';
require_once dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskingElement.php';
require_once dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskQueue.php';

/**
 * Drives checkIn() without the tasking constructor behind it.
 */
class CheckInProbe extends TaskQueue
{
    /**
     * Sets up just the state checkIn() reads.
     *
     * @param object $Task       The task.
     * @param int    $masterNode The id of the session's master node, the
     *                           node TaskingElement chose for a multicast.
     */
    public function __construct($Task, $masterNode = 0)
    {
        $this->Task = $Task;
        $this->imagingTask = true;
        $this->Image = new RejoinImage();
        $this->StorageNode = new RejoinNode($masterNode);
    }
}

/** @var string[] $failures Labels of the checks that did not hold. */
$failures = [];
/** @var int $checks How many assertions ran. */
$checks = 0;

/**
 * Records one assertion.
 *
 * @param string $label What is being asserted.
 * @param bool   $cond  Whether it held.
 *
 * @return void
 */
function check($label, $cond)
{
    global $failures, $checks;
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
}

/**
 * Runs one check-in and reports what came back.
 *
 * @param int $priorState The task's state when the host posts.
 * @param int $clients    Hosts already in the session.
 *
 * @return array The echoed answer, and the session as checkIn() left it.
 */
function checkInWith($priorState, $clients, $masterNode = 0, $siteNode = 0)
{
    $GLOBALS['fogSessionRow'] = [
        'id' => 1,
        'clients' => $clients,
        'image' => 7,
        'stateID' => 1,
        // The site node that sends the session, 0 for none (#2892).
        'nodeID' => $siteNode
    ];
    $Task = new Task();
    $Task->set('id', 41)->set('stateID', $priorState);
    $GLOBALS['fogTask'] = $Task;
    RejoinBase::$Host = new Host();
    RejoinBase::$DB = new RejoinDb();
    $Probe = new CheckInProbe($Task, $masterNode);
    ob_start();
    $Probe->checkIn();
    $answer = (string)ob_get_clean();
    return [$answer, $GLOBALS['fogSession']->data];
}

// --- 1. a host arriving at the session -----------------------------------

list($answer, $session) = checkInWith($QUEUED, 0);
check(
    'the first host is let in',
    '##@GO' === $answer
);
check(
    'and is counted',
    1 === (int)$session['clients']
);

// The normal shape of multicast: host two through host N all arrive at a
// session that already has clients in it. A refusal keyed on the client
// count alone would break every one of them.
list($answer, $session) = checkInWith($QUEUED, 2);
check(
    'a second host joining a live session is let in',
    '##@GO' === $answer
);
check(
    'and is counted',
    3 === (int)$session['clients']
);

// --- 2. a host coming back to a session under way ------------------------

list($answer, $session) = checkInWith($CHECKEDIN, 1);
check(
    'a host that already checked in to a running session is refused',
    false !== stripos($answer, 'cannot rejoin')
);
check(
    'and the refusal names the session, not some generic failure',
    false !== stripos($answer, 'multicast session')
);
check(
    'and the client count is left alone',
    1 === (int)$session['clients']
);

list($answer, $session) = checkInWith($PROGRESS, 2);
check(
    'a host coming back while the session is in progress is refused',
    false !== stripos($answer, 'cannot rejoin')
);
check(
    'and the client count is left alone',
    2 === (int)$session['clients']
);

// --- 3. a retry is not a rejoin -----------------------------------------

// taskCheckIn() moves the state on the FIRST call, so any failure later in
// checkIn() leaves the task looking exactly like a returning host. What
// separates them is that nobody got through: clients is still zero.
list($answer, $session) = checkInWith($CHECKEDIN, 0);
check(
    'a host retrying a session nobody has joined is let in',
    '##@GO' === $answer
);
check(
    'and is counted',
    1 === (int)$session['clients']
);

// --- 4. the refusal is worded for the person reading it ------------------

$src = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskQueue.php'
);
check(
    'the refusal tells the operator what to do about it',
    (bool)preg_match('/Cancel the task and re-create it/', $src)
);
check(
    'and the refusal is translatable',
    (bool)preg_match(
        "/throw new \\\\Exception\\(\\s*_\\('This host has already joined/",
        $src
    )
);

// --- the deploy policy hand-off (#2429) ----------------------------------
// The REAL DeployPolicy runs here; only its verification query is answered
// (RejoinDb) and the mode is the setting. The session's master is node 5.
// Verified copies: node 5 at the image's generation 3, node 6 stale (2).
RejoinBase::$DB = new RejoinDb();
RejoinDb::$copies = verifiedCopies([5 => 3, 6 => 2]);

// Off still checks the session's imaging engine without reading verification.
$GLOBALS['sessionImageLoads'] = 0;
RejoinDb::reset();
list($answer) = checkInWith($QUEUED, 0, 6);
check(
    'off: the check-in loads only the session image and runs no verification query',
    '##@GO' === $answer && 1 === $GLOBALS['sessionImageLoads'] && [] === RejoinDb::seen()
);
$GLOBALS['sessionImageEngine'] = 'wim';
list($answer) = checkInWith($QUEUED, 0, 6);
check(
    'off: WIM is refused before checking in',
    'WIM images do not support multicast.' === $answer && !$GLOBALS['fogTask']->checkedIn
);
unset($GLOBALS['sessionImageEngine']);

// Require loads the image and asks about the session's master: the node the
// session's sender and image files come from.
RejoinBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'require';
$GLOBALS['sessionImageLoads'] = 0;
RejoinDb::reset();
list($answer) = checkInWith($QUEUED, 0, 5);
check(
    'require: a verified session master is let in',
    '##@GO' === $answer && 1 === $GLOBALS['sessionImageLoads']
);
check(
    'require: the master node (5) is the one the policy was asked about',
    [[5]] === RejoinDb::seen()
);
RejoinDb::reset();
list($answer, $session) = checkInWith($QUEUED, 2, 6);
check(
    'require: an unverified session master is refused with the real message naming the master',
    'Image win11 on master node Node6 is not verified (Stale); the multicast session is refused (policy Require Verified)' === $answer
);
check(
    'require: the refused host is not counted into the session',
    2 === (int)$session['clients'] && [[6]] === RejoinDb::seen()
);
// A master with no row at all is refused too.
list($answer) = checkInWith($QUEUED, 0, 8);
check(
    'require: a session master with no verification row is refused',
    false !== strpos($answer, 'Image win11 on master node Node8 is not verified (Not Verified)')
);
// A refused host keeps its state, so the rejoin rule cannot lock it out:
// host B is refused, the master is then verified, host A gets in first
// (clients 1), and B's retry must be let in, not taken for a rejoin.
$GLOBALS['fogSessionRow'] = ['id' => 1, 'clients' => 0, 'image' => 7, 'stateID' => 1];
$TaskB = new Task();
$TaskB->set('id', 41)->set('stateID', $QUEUED);
RejoinBase::$Host = new Host();
ob_start();
(new CheckInProbe($TaskB, 6))->checkIn();
$refusal = (string)ob_get_clean();
check(
    'require: a refused host is not checked in, and keeps its queued state',
    false !== strpos($refusal, 'Node6 is not verified')
        && false === $TaskB->checkedIn
        && $QUEUED === (int)$TaskB->get('stateID')
);
RejoinDb::$copies = verifiedCopies([5 => 3, 6 => 3]);
list($answer) = checkInWith((int)$TaskB->get('stateID'), 1, 6);
check(
    'require: once the master is verified, the refused host\'s retry is let in, not refused as a rejoin',
    '##@GO' === $answer
);
RejoinDb::$copies = verifiedCopies([5 => 3, 6 => 2]);
RejoinBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'warn';
list($answer) = checkInWith($QUEUED, 0, 6);
check('warn: an unverified master is let in', '##@GO' === $answer);
RejoinBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'off';

// --- a session a site node sends (#2892) ---------------------------------
// The session names site node 9 (msNodeID); TaskingElement chose the group
// master, node 6. The task records the site node, and under Require Verified
// the policy asks about the site node, not the master.
list($answer) = checkInWith($QUEUED, 0, 6, 9);
check(
    'a site session: the task records the site node, not the master',
    '##@GO' === $answer && 9 === (int)$GLOBALS['fogTask']->get('storagenodeID')
);
list($answer) = checkInWith($QUEUED, 0, 6, 0);
check(
    'a session with no site node: the task records the master, as before',
    '##@GO' === $answer && 6 === (int)$GLOBALS['fogTask']->get('storagenodeID')
);
RejoinBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'require';
RejoinDb::$copies = verifiedCopies([9 => 3, 6 => 2]);
RejoinDb::reset();
list($answer) = checkInWith($QUEUED, 0, 6, 9);
check(
    'require: a site session asks about the site node, which is verified, and lets the host in',
    '##@GO' === $answer && [[9]] === RejoinDb::seen()
);
RejoinDb::$copies = verifiedCopies([9 => 2, 6 => 3]);
RejoinDb::reset();
list($answer) = checkInWith($QUEUED, 0, 6, 9);
check(
    'require: an unverified site node is refused even when the master is verified',
    false !== strpos($answer, 'Node9 is not verified') && [[9]] === RejoinDb::seen()
);
RejoinBase::$settings['IMAGEVERIFYDEPLOYPOLICY'] = 'off';
// A site node that is disabled is not the node the task records: the master
// is, as in hostinfo.php, TaskingElement and BootMenuBase (#2892 D1).
RejoinNode::$disabled = [9];
list($answer) = checkInWith($QUEUED, 0, 6, 9);
check(
    'a disabled site node is not used: the task records the master',
    '##@GO' === $answer && 6 === (int)$GLOBALS['fogTask']->get('storagenodeID')
);
RejoinNode::$disabled = [];

// The stub's siteNode() is a copy of the real rule: it must stay the real body.
$norm = function ($file) {
    return preg_match(
        '/    public function siteNode\(.*?\n    }\n/s',
        (string)file_get_contents($file),
        $m
    ) ? preg_replace('/\s+/', ' ', trim($m[0])) : '';
};
check(
    'the stub siteNode() is the real body',
    '' !== $norm(__DIR__ . '/../packages/web/src/Items/MulticastSession.php')
    && $norm(__DIR__ . '/../packages/web/src/Items/MulticastSession.php') === $norm(__FILE__)
);

// --- report -------------------------------------------------------------

if (count($failures)) {
    fwrite(STDERR, sprintf("FAIL (%d of %d)\n", count($failures), $checks));
    foreach ($failures as $failure) {
        fwrite(STDERR, "  - $failure\n");
    }
    exit(1);
}
fwrite(STDOUT, "PASS ($checks checks)\n");
exit(0);
