<?php
/**
 * The script directories are copied to every group, from one group only (#2322).
 *
 * FOGReplicator::_replicateExtraPaths() copies each extra path within the
 * group, as it always did. When the descriptor sets extraPathsAllGroups it
 * also copies the path master-to-master to every other group, and only on the
 * master of the group that FOG_SCRIPTS_STORAGE_GROUP names. The web editor
 * writes the scripts on that one node, so a copy from any other group would
 * send an older copy over the newer one.
 *
 * This runs the REAL method, lifted from the shipped file, and the REAL
 * descriptor() of ImageReplicator and SnapinReplicator, against a fake that
 * records each replicateItems() call. Assertions are on the calls the method
 * makes, not on the shape of its source.
 *
 * Usage: php tests/replicator-scripts-all-groups.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

$svc = dirname(__DIR__) . '/packages/web/src/Service/';

/**
 * Lifts one method from a source file by brace matching.
 *
 * @param string $file   The source file.
 * @param string $signature The text the method starts with.
 *
 * @return string The method, made public.
 */
function liftMethod($file, $signature)
{
    $code = file_get_contents($file);
    $start = false === $code ? false : strpos($code, $signature);
    if (false === $start) {
        fwrite(STDERR, "FAIL: $signature not found in $file\n");
        exit(1);
    }
    $open = strpos($code, '{', $start);
    $depth = 0;
    for ($i = $open, $n = strlen($code); $i < $n; $i++) {
        if ('{' === $code[$i]) {
            $depth++;
        } elseif ('}' === $code[$i] && 0 === --$depth) {
            return str_replace(
                ['protected function', 'private function'],
                'public function',
                substr($code, $start, $i - $start + 1)
            );
        }
    }
    fwrite(STDERR, "FAIL: could not brace-match $signature\n");
    exit(1);
}

$harness = <<<'HARNESS'
namespace FOG\Service;

class Route
{
    public static $groupIds = [1, 2, 3];
    public static function getIds($class, $find)
    {
        return self::$groupIds;
    }
    public static function getItem($class, $id)
    {
        return (object)['id' => $id, 'name' => 'group'];
    }
}

class FakeItem
{
    public $groups = null;
    public function set($key, $value)
    {
        $this->groups = $value;
        return $this;
    }
}

class FakeBase
{
    public static $settings = [];
    public static $calls = [];
    public static $failMaster = false;
    public $desc = [];
    public static function getSetting($key)
    {
        return self::$settings[$key] ?? '';
    }
    public static function outall($msg)
    {
    }
    public static function wlog($msg, $file)
    {
    }
    public static $itemIDs = [];
    public function _itemsToReplicate($groupID)
    {
        return self::$itemIDs;
    }
    public function _d($key, $sub = null)
    {
        if (null !== $sub) {
            return $this->desc[$key][$sub] ?? '';
        }
        return $this->desc[$key];
    }
    public function _newItem()
    {
        return new FakeItem();
    }
    public function replicateItems($g, $n, $obj, $master, $path, $delete = true)
    {
        self::$calls[] = [
            'master' => $master,
            'path' => $path,
            'groups' => $obj->groups,
            'delete' => $delete,
        ];
        if ($master && self::$failMaster) {
            throw new \Exception('master copy failed');
        }
    }
}
HARNESS;
eval($harness);

// The method under test, in a subclass of the fake so $this and self work.
eval(
    "namespace FOG\\Service;\nclass Rep extends FakeBase {\n"
    . str_replace(
        '_replicateExtraPaths',
        'run',
        liftMethod($svc . 'FOGReplicator.php', 'private function _replicateExtraPaths(')
    )
    . "\n}\n"
);
// _replicateGroup(), lifted the same way, with the REAL _replicateExtraPaths()
// beside it. Only the outside world is faked: the item lookup, the settings,
// Route, and the replicateItems() recorder.
if (!defined('FOG_LOG_DIR')) {
    define('FOG_LOG_DIR', '/nonexistent');
}
if (!defined('DS')) {
    define('DS', DIRECTORY_SEPARATOR);
}
eval(
    "namespace FOG\\Service;\nclass Grp extends FakeBase {\n"
    . liftMethod($svc . 'FOGReplicator.php', 'private function _replicateGroup(')
    . liftMethod($svc . 'FOGReplicator.php', 'private function _replicateExtraPaths(')
    . "\n}\n"
);
// The real descriptors, one class each.
eval(
    "namespace FOG\\Service;\nclass ImageDesc {\n"
    . liftMethod($svc . 'ImageReplicator.php', 'protected function descriptor(')
    . "\n}\n"
);
eval(
    "namespace FOG\\Service;\nclass SnapinDesc {\n"
    . liftMethod($svc . 'SnapinReplicator.php', 'protected function descriptor(')
    . "\n}\n"
);

$t = new FogChecks();

/**
 * Runs the method for a descriptor and returns the recorded calls.
 *
 * @param object $descObj     ImageDesc or SnapinDesc.
 * @param int    $scriptGroup FOG_SCRIPTS_STORAGE_GROUP.
 * @param int    $myGroup     The group of the node we master.
 * @param array  $groupIds    Every storage group id.
 * @param bool   $failMaster  Make the master-to-master copy throw.
 *
 * @return array
 */
function runFor($descObj, $scriptGroup, $myGroup, array $groupIds, $failMaster = false)
{
    \FOG\Service\FakeBase::$settings = [
        'FOG_SCRIPTS_STORAGE_GROUP' => (string)$scriptGroup,
    ];
    \FOG\Service\FakeBase::$calls = [];
    \FOG\Service\FakeBase::$failMaster = $failMaster;
    \FOG\Service\Route::$groupIds = $groupIds;
    $rep = new \FOG\Service\Rep();
    $rep->desc = $descObj->descriptor();
    $rep->run($myGroup, 10);
    return \FOG\Service\FakeBase::$calls;
}

$image = new \FOG\Service\ImageDesc();
$snapin = new \FOG\Service\SnapinDesc();
$paths = ['postdownloadscripts', 'dev/postinitscripts'];

$t->check(
    'the image descriptor sets extraPathsAllGroups',
    true === ($image->descriptor()['extraPathsAllGroups'] ?? null)
);
$t->check(
    'the snapin descriptor sets extraPathsAllGroups to false',
    false === ($snapin->descriptor()['extraPathsAllGroups'] ?? null)
);

// The scripts group's master: master-to-master first, then within the group,
// for each path.
$calls = runFor($image, 2, 2, [1, 2, 3]);
$want = [];
foreach ($paths as $p) {
    // Neither copy deletes a script that exists only on the target node.
    $want[] = ['master' => true, 'path' => $p, 'groups' => [1, 2, 3], 'delete' => false];
    $want[] = ['master' => false, 'path' => $p, 'groups' => null, 'delete' => false];
}
$t->check('the scripts group master copies to all groups, then within its group', $calls === $want);

// Any other group's master only copies within its own group.
$calls = runFor($image, 1, 2, [1, 2, 3]);
$t->check(
    'a master of another group makes no master-to-master copy',
    2 === count($calls) && [false] === array_values(array_unique(array_column($calls, 'master')))
);
// Inside any group, the script copy keeps a member's own scripts: a file
// only the member has is not deleted. ssl/CA (below) keeps the mirror.
$t->check(
    'a master of another group copies its scripts within the group without deleting member-only files',
    [false] === array_values(array_unique(array_column($calls, 'delete')))
);

// The snapin replicator never crosses groups, even on the scripts group.
$calls = runFor($snapin, 1, 1, [1, 2, 3]);
$t->check(
    'the snapin replicator makes no master-to-master copy',
    [false] === array_values(array_unique(array_column($calls, 'master')))
        && [['master' => false, 'path' => 'ssl/CA', 'groups' => null, 'delete' => true]] === $calls
);

// One group: there is no other master to copy to.
$calls = runFor($image, 1, 1, [1]);
$t->check(
    'with one group there is no master-to-master copy',
    2 === count($calls) && [false] === array_values(array_unique(array_column($calls, 'master')))
);

// An unset setting never matches a group.
$calls = runFor($image, 0, 1, [1, 2]);
$t->check(
    'an unset scripts group makes no master-to-master copy',
    [false] === array_values(array_unique(array_column($calls, 'master')))
);

// A failed cross-group copy does not stop the within-group copy.
$calls = runFor($image, 1, 1, [1, 2], true);
$t->check(
    'a failed master-to-master copy still lets the within-group copy run',
    4 === count($calls) && 2 === count(array_filter($calls, function ($c) {
        return !$c['master'];
    }))
);

// A group with no replicable item still copies its extra paths (the scripts,
// and ssl/CA for snapins). _replicateGroup() used to return on the empty
// item list before it got there.
\FOG\Service\FakeBase::$itemIDs = [];
\FOG\Service\FakeBase::$calls = [];
\FOG\Service\FakeBase::$failMaster = false;
\FOG\Service\FakeBase::$settings = ['FOG_SCRIPTS_STORAGE_GROUP' => '2'];
\FOG\Service\Route::$groupIds = [2];
$grp = new \FOG\Service\Grp();
$grp->desc = $image->descriptor();
$grp->_replicateGroup((object)['storagegroupID' => 2, 'id' => 10, 'name' => 'node']);
$t->check(
    'a group with no replicable item still replicates its extra paths',
    $paths === array_values(array_unique(array_column(\FOG\Service\FakeBase::$calls, 'path')))
);

$t->finish();
