<?php
/**
 * service/hostinfo.php hands FOS a node only after the deploy policy (#2429).
 *
 * hostinfo.php answers FOS with the node a task deploys from, and a value in
 * the reply overrides the kernel line. For a task that never went through the
 * boot menu (registration made it) this is the one place the node is chosen,
 * so it is a hand-off: under Require Verified a node with no verified copy is
 * refused, and the refusal reaches FOS as the text of the file's own catch
 * block, with exit status 1.
 *
 * The script has no function to call, so this runs the real block of
 * hostinfo.php that picks and checks the node, cut out by its anchors, with
 * the real DeployPolicy over a fake database that holds the verification rows.
 *
 * Usage: php tests/hostinfo-deploy-policy.test.php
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
require_once __DIR__ . '/lib/verify-rows.php';

FogTestHarness::boot('hostinfo-deploy-policy');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$source = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/service/hostinfo.php'
);
$from = strpos($source, '        // The image a deploy reads, for the deploy policy (#2429).');
$to = strpos($source, "    }\n    \$sameBoot = true;");
$block = (false === $from || false === $to || $from >= $to)
    ? ''
    : substr($source, $from, $to - $from);
$t->check('the pick and hand-off block is found by its anchors', '' !== $block);
$t->check(
    'the block ends in the hand-off call',
    false !== strpos($block, 'DeployPolicy::assertNodeVerified(')
);
$t->check(
    'a refusal reaches FOS through the file\'s catch, with exit status 1',
    1 === preg_match(
        '/\} catch \(\\\\Exception \$e\) \{\s+echo Initiator::e\(\$e->getMessage\(\)\);\s+exit\(1\);/',
        $source
    )
);

// The verification rows: node id => generation. The image is at generation 3.
$rows = verifiedCopies([2 => 3, 5 => 3, 4 => 2]);
$GLOBALS['verifyQueries'] = 0;
$db->responder = function ($sql, $binds) use (&$rows) {
    if (false === strpos($sql, 'imageVerifications')) {
        return null;
    }
    $GLOBALS['verifyQueries']++;
    return verifyRowsForBinds($binds, $rows);
};
$setMode = function ($value) {
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        [FOG\Util\DeployPolicy::SETTING => ['value' => $value, 'ts' => time()]]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};

/**
 * A stand-in for an item: get() answers from the fields, and the flags answer
 * the task and task type questions the block asks.
 */
class HostinfoPolicyThing
{
    /** @var array */
    public $f;
    public function __construct(array $f)
    {
        $this->f = $f;
    }
    public function get($key = '')
    {
        return $this->f[$key] ?? '';
    }
    public function isValid()
    {
        return ($this->f['id'] ?? 0) > 0;
    }
    public function isCapture()
    {
        return !empty($this->f['capture']);
    }
    public function isMulticast()
    {
        return !empty($this->f['multicast']);
    }
    public function isImagingTask()
    {
        return !isset($this->f['imaging']) || $this->f['imaging'];
    }
    /** @var array the image ids a pick was asked with */
    public static $asked = [];
    public function getOptimalStorageNode($imageID = null)
    {
        self::$asked[] = $imageID;
        return new HostinfoPolicyThing(['id' => 2, 'name' => 'node-2']);
    }
}

/**
 * Runs the block for one scenario.
 *
 * @param string $block    the block
 * @param object|null $recorded the node the task recorded, or null
 * @param array       $type     task type flags
 * @param array       $task     task flags
 *
 * @return array [the node id FOS gets or 0, the refusal message or '']
 */
function runHostinfoBlock($block, $recorded, array $type, array $task, $archive = null)
{
    $Image = new HostinfoPolicyThing(['id' => 7, 'name' => 'win11', 'osID' => 50, 'path' => 'win11']);
    $Task = new HostinfoPolicyThing($task);
    $TaskType = new HostinfoPolicyThing($type);
    $StorageGroup = new HostinfoPolicyThing(['id' => 4]);
    $StorageNode = null;
    $archived = null !== $archive;
    $RecordedNode = $recorded;
    HostinfoPolicyThing::$asked = [];
    try {
        // The block assigns $StorageNode; the eval hands its id back.
        $id = eval(
            "namespace FOG\\HostinfoPolicyRun;\n"
            . "use FOG\\Util\\DeployPolicy;\n"
            . $block
            . "\n\$GLOBALS['hostinfoOut'] = [\$osid, \$img];"
            . "\nreturn (int)\$StorageNode->get('id');"
        );
    } catch (\FOG\Exception\DeployRefused $e) {
        return [0, $e->getMessage()];
    }
    return [(int)$id, ''];
}

$stale = new HostinfoPolicyThing(['id' => 4, 'name' => 'node-4']);
$good = new HostinfoPolicyThing(['id' => 5, 'name' => 'node-5']);

$setMode('require');
list($id, $why) = runHostinfoBlock($block, $stale, [], []);
$t->check(
    'require: the node the task recorded, with a stale copy, is refused with the reason',
    0 === $id && false !== strpos($why, 'Image win11 on node node-4 is not verified (Stale)')
        && false !== strpos($why, '(policy Require Verified)')
);
list($id, $why) = runHostinfoBlock($block, $good, [], []);
$t->check('require: a verified recorded node is the node FOS gets', 5 === $id && '' === $why);
list($id, $why) = runHostinfoBlock($block, null, [], []);
$t->check(
    'require: with no recorded node the pick is asked with the image id',
    [7] === HostinfoPolicyThing::$asked && 2 === $id && '' === $why
);
list($id, $why) = runHostinfoBlock($block, $stale, ['multicast' => true], []);
$t->check(
    'require: a multicast task is checked as the session master',
    false !== strpos($why, 'on master node node-4 is not verified')
        && false !== strpos($why, 'multicast session')
);
list($id, $why) = runHostinfoBlock($block, $stale, ['capture' => true], []);
$t->check('require: a capture is not checked', 4 === $id && '' === $why);
list($id, $why) = runHostinfoBlock($block, $stale, ['imaging' => false], []);
$t->check('require: a task that images nothing is not checked', 4 === $id && '' === $why);
list($id, $why) = runHostinfoBlock($block, $stale, [], ['capture' => true]);
$t->check('require: a task flagged as a capture is not checked', 4 === $id && '' === $why);
foreach (['warn', 'off'] as $mode) {
    $setMode($mode);
    $GLOBALS['verifyQueries'] = 0;
    list($id, $why) = runHostinfoBlock($block, $stale, [], []);
    $t->check(
        $mode . ': an unverified recorded node is the node FOS gets, with no query and no log here',
        4 === $id && '' === $why && 0 === $GLOBALS['verifyQueries']
            && [] === FogTestHarness::getStatic('DeployPolicy', '_warned')
    );
}

// The reply's imageosid and imagepath: an archived task reports its snapshot,
// the same source the kernel line's osid and img use (ArchiveUnicast::ready).
$setMode('off');
$snapshot = '.chunks/fog-test/deploy/21';
runHostinfoBlock($block, $good, [], [], null);
$t->check(
    'a task with no archive reports the current image OS and path',
    [50, 'win11'] === $GLOBALS['hostinfoOut']
);
runHostinfoBlock($block, $good, [], [], ['path' => $snapshot, 'settings' => ['osID' => 7]]);
$t->check(
    'an archived task reports the snapshot path and its recorded OS, not the current image',
    [7, $snapshot] === $GLOBALS['hostinfoOut']
);
runHostinfoBlock($block, $good, [], [], ['path' => $snapshot, 'settings' => ['osID' => null]]);
$t->check(
    'an archived task with a recorded null OS reports osid 0',
    [0, $snapshot] === $GLOBALS['hostinfoOut']
);

$t->finish();
