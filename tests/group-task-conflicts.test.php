<?php
/**
 * A group task must show the member hosts it skips, and let the admin choose
 * (#2213).
 *
 * THE FAILURE. Group::createImagePackage() drops every member host that
 * already holds an active task of the same type family. It said nothing: the
 * admin tasked ten hosts and got eight tasks.
 *
 * THE RULE.
 *  - Group::getTaskConflicts() lists those hosts. Only a QUEUED task is
 *    cancelable; a checked-in or in-progress task is running and never is.
 *  - GroupManagement::deployPost() answers 409 with the list when an instant
 *    task finds conflicts and the admin has not chosen. 'replace' cancels the
 *    queued ones (task.task needed), 'exclude' leaves the hosts out.
 *  - The REST route takes `conflicts: "replace"` and never answers 409.
 *  - The browser shows the list and re-posts with the choice.
 *
 * The first half drives Group::getTaskConflicts() over the suite's fake
 * database. The rest pins the source of the callers, which need a session and
 * a browser to run.
 *
 * Usage: php tests/group-task-conflicts.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\Group;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('group-task-conflicts');
$db = FogTestHarness::fakeDb();

$fails = [];
$checks = 0;
function check($what, $ok, &$fails, &$checks)
{
    $checks++;
    if (!$ok) {
        $fails[] = $what;
    }
}

/**
 * One database row for $class: every column the model declares, '' unless
 * $values names it.
 */
function row($class, array $values)
{
    $obj = FOGCore::getClass($class);
    $p = new \ReflectionProperty($obj, 'databaseFields');
    $p->setAccessible(true);
    $row = [];
    foreach ($p->getValue($obj) as $column) {
        $row[$column] = '';
    }
    return array_merge($row, $values);
}

// Host 1 holds a queued task (state 1), host 2 an in-progress one (state 3),
// host 3 a checked-in one (state 2). A fourth host holds none.
$fixture = [
    'tasks' => [
        row('Task', ['taskID' => 11, 'taskHostID' => 1, 'taskTypeID' => 1,
            'taskStateID' => 1]),
        row('Task', ['taskID' => 12, 'taskHostID' => 2, 'taskTypeID' => 1,
            'taskStateID' => 3]),
        row('Task', ['taskID' => 13, 'taskHostID' => 3, 'taskTypeID' => 1,
            'taskStateID' => 2]),
    ],
    'hosts' => [
        row('Host', ['hostID' => 1, 'hostName' => 'host1']),
        row('Host', ['hostID' => 2, 'hostName' => 'host2']),
        row('Host', ['hostID' => 3, 'hostName' => 'host3']),
        row('Host', ['hostID' => 4, 'hostName' => 'host4']),
    ],
    'taskTypes' => [
        row('TaskType', ['ttID' => 1, 'ttName' => 'Deploy']),
    ],
    'taskStates' => [
        row('TaskState', ['tsID' => 1, 'tsName' => 'Queued']),
        row('TaskState', ['tsID' => 2, 'tsName' => 'Checked In']),
        row('TaskState', ['tsID' => 3, 'tsName' => 'In-Progress']),
    ],
];
$GLOBALS['taskRows'] = $fixture['tasks'];
$queries = [];
$db->responder = function ($sql, $params) use ($fixture, &$queries) {
    if (false !== stripos($sql, 'information_schema')) {
        return [];
    }
    // sitesInUse() needs a cnt row; no sites in use here (#2661).
    if (false !== strpos($sql, 'FROM `sites` WHERE `siteCatchAll` IS NULL')) {
        return ['cnt' => 0];
    }
    if (!preg_match('/FROM `(\w+)`/i', $sql, $m)) {
        return null;
    }
    $queries[] = $m[1];
    if ('tasks' === $m[1]) {
        return $GLOBALS['taskRows'];
    }
    return $fixture[$m[1]] ?? [];
};

$group = (new Group())->set('name', 'g')->set('hosts', [1, 2, 3, 4]);
$list = $group->getTaskConflicts([1]);
$byTask = [];
foreach ($list as $c) {
    $byTask[$c['taskID']] = $c;
}
check('three hosts conflict (got ' . count($list) . ')', 3 === count($list), $fails, $checks);
check('the queued task is cancelable', !empty($byTask[11]['cancelable']), $fails, $checks);
check('the in-progress task is not cancelable', isset($byTask[12]) && false === $byTask[12]['cancelable'], $fails, $checks);
check('the checked-in task is not cancelable', isset($byTask[13]) && false === $byTask[13]['cancelable'], $fails, $checks);
check('the entry names the host', 'host1' === ($byTask[11]['hostName'] ?? null) && 1 === ($byTask[11]['hostID'] ?? null), $fails, $checks);
check('the entry names the task type', 'Deploy' === ($byTask[11]['typeName'] ?? null), $fails, $checks);
check('the entry names the state', 'Queued' === ($byTask[11]['stateName'] ?? null) && 3 === ($byTask[12]['stateID'] ?? null) && 'In-Progress' === ($byTask[12]['stateName'] ?? null), $fails, $checks);
// Two reads of the types for the custom deploys and captures (#3809), one
// query for the tasks, one each for the host, type and state names.
// (Settings and hook reads from the boot are not part of the lookup.)
$lookups = array_values(array_intersect($queries, ['tasks', 'hosts', 'taskTypes', 'taskStates']));
check('the lookup is bounded: ' . implode(',', $lookups), ['taskTypes', 'taskTypes', 'tasks', 'hosts', 'taskTypes', 'taskStates'] === $lookups, $fails, $checks);

$GLOBALS['taskRows'] = [];
check('no active task, no conflict', [] === $group->getTaskConflicts([1]), $fails, $checks);
check('no hosts, no conflict', [] === (new Group())->set('hosts', [])->getTaskConflicts([1]), $fails, $checks);

// ---- source pins ----------------------------------------------------------
$root = dirname(__DIR__) . '/packages/web';
$groupSrc = file_get_contents($root . '/src/Items/Group.php');
$page = file_get_contents($root . '/src/Pages/GroupManagement.php');
$route = fogRouteSource();
$openapi = file_get_contents($root . '/src/Router/OpenAPI.php');
$common = file_get_contents($root . '/management/js/fog/fog.common.js');
// The group task form loader is $.openGroupTaskForm() in fog.common.js,
// shared by the edit and Overview pages.
$edit = $common;

// createImagePackage() and getTaskConflicts() share one filter.
check('createImagePackage uses the shared active-task filter', 1 === preg_match('/function createImagePackage\(.*?activeTaskFilter\(\$hostids, \$TaskType->initIDs\)/s', $groupSrc), $fails, $checks);
check('getTaskConflicts uses the shared active-task filter', 1 === preg_match('/function getTaskConflicts\(.*?activeTaskFilter\(\$hostids, \$typeIDs\)/s', $groupSrc), $fails, $checks);
check('only the queued state is cancelable', 1 === preg_match('/\'cancelable\' => \$stateID === \$queued/', $groupSrc) && 1 === preg_match('/\$queued = \(int\)self::getQueuedState\(\)/', $groupSrc), $fails, $checks);

// deployPost().
$deploy = (string)substr($page, (int)strpos($page, 'function deployPost'));
$deploy = (string)substr($deploy, 0, (int)strpos($deploy, 'function getLoginHist'));
check('deployPost rejects an unknown choice', 1 === preg_match('/in_array\(\$conflictMode, \[\'\', \'replace\', \'exclude\'\], true\)/', $deploy), $fails, $checks);
check('deployPost answers 409 when there is no choice', 1 === preg_match('/if \(\$conflicts && \'\' === \$conflictMode\) \{\s+\$conflictCode = HTTPResponseCodes::HTTP_CONFLICT;/', $deploy), $fails, $checks);
check('the 409 carries the list and the labels', 1 === preg_match('/\'conflicts\' => \$conflicts,\s+\'canReplace\' => \$canReplace,\s+\'labels\' =>/', $deploy), $fails, $checks);
check('canReplace is task.task', 1 === preg_match('/\$canReplace = Authorization::can\(\'task\.task\'\)/', $deploy), $fails, $checks);
check('replace is refused without task.task, as a 403', 1 === preg_match('/\'replace\' === \$conflictMode\) \{\s+[^}]*?if \(!\$canReplace\) \{\s+throw new \\\\Exception\(\s+_\(\'[^\']+\'\),\s+HTTPResponseCodes::HTTP_FORBIDDEN/s', $deploy), $fails, $checks);
check('replace collects only the cancelable ids', 1 === preg_match('/\$replaceTaskIDs = Group::replaceableTaskIDs\(\$conflicts\);/', $deploy), $fails, $checks);
// A type that is not imaging never skips a host, so it must not ask.
check('only an imaging type asks in the legacy flow', 1 === preg_match('/\$conflicts = \$imagingTasks && !\$reportConflicts\s+\?\s\$this->obj->getTaskConflicts\(\(array\)\$tasktype->initIDs\)\s+: \[\];/', $deploy), $fails, $checks);
// $tasktype is Route::getItem()'s plain object: a method call on it is a
// fatal on every instant group task.
check('deployPost calls no method on the plain tasktype object', 0 === preg_match('/\$tasktype->\w+\(/', $deploy), $fails, $checks);
check('the helper keeps only the cancelable ids', 1 === preg_match('/function replaceableTaskIDs\(array \$conflicts\)\s+\{\s+\$ids = \[\];\s+foreach \(\$conflicts as \$conflict\) \{\s+if \(\$conflict\[\'cancelable\'\]\) \{\s+\$ids\[\] = \(int\)\$conflict\[\'taskID\'\];/', $groupSrc), $fails, $checks);
// The speed split answer (#2391) follows the storage group one.
check('deployPost passes the ids in and cancels nothing itself', 1 === preg_match('/\$imageID,\s+\$replaceTaskIDs,\s+\$leftOutIDs,\s+\/\/[^\n]*\n(?:\s+\/\/[^\n]*\n)*\s+\'1\' === \(string\)filter_input\(\s+INPUT_POST,\s+\'splitByStorageGroup\'\s+\),\s+(?:\/\/[^\n]*\n\s+)*\$speedSplit,\s+\$slowHostIDs,\s+\$firmwareFirst,\s+\$archiveGeneration,\s+\$reportConflicts \|\| null !== \$selected \? \$targets : null,\s+\$guard\s+\);/', $deploy) && false === strpos($deploy, '->cancel('), $fails, $checks);
check('the success message names the hosts left out', 1 === preg_match('/Left out %d hosts that already have a task: %s/', $deploy), $fails, $checks);
check('the conflict check is inside the instant branch', strpos($deploy, "\$scheduleType == 'instant'") < strpos($deploy, 'getTaskConflicts'), $fails, $checks);

// The REST route.
$task = (string)substr($route, (int)strpos($route, 'public static function task('));
$task = (string)substr($task, 0, (int)strpos($task, 'public static function _requireFound(') ?: 6000);
check('the route replaces only for a group', 1 === preg_match('/\$class instanceof Group\s+&& \'replace\' === \(\$task->conflicts \?\? \'\'\)/', $task), $fails, $checks);
// assertPermission() throws the 403 and writes the DENIED row (#2559).
check('the route replace needs task.task', 1 === preg_match('/if \(\'replace\' === \$task->conflicts\) \{\s+try \{\s+Authorization::assertPermission\(\s+\'task\.task\',\s+_\(\'[^\']+\'\)\s+\);\s+\} catch \(\\\\Exception \$e\) \{\s+throw RouteProblem::caught\(\$e\);/', $task), $fails, $checks);
check('the route replace collects only the cancelable ids', 1 === preg_match('/\$replaceTaskIDs = Group::replaceableTaskIDs\(\s+\$class->getTaskConflicts\(\(array\)\$TaskType->initIDs\)\s+\);/', $task), $fails, $checks);
check('the route passes the ids in and cancels nothing itself', 1 === preg_match('/if \(\$class instanceof Group\) \{[^}]*\$packageArgs\[\] = \$replaceTaskIDs;.*?\$class->createImagePackage\(\.\.\.\$packageArgs\);/s', $task) && false === strpos($task, '->cancel('), $fails, $checks);
// The read has a try of its own, so the first one after the check is that one.
$indiv = (int)strpos($task, "RouteRead::indiv(\$scope, 'tasktype'");
$readTry = (int)strrpos(substr($task, 0, $indiv), 'try {');
check('the route checks outside the try, before the task type is read', $indiv > 0 && (int)strpos($task, "Authorization::assertPermission(") < $indiv && (int)strpos($task, 'HTTP_BAD_REQUEST') < $indiv && (int)strpos($task, 'try {', (int)strpos($task, 'Authorization::assertPermission(')) === $readTry, $fails, $checks);
check('the route refuses an unknown conflicts value with 400', 1 === preg_match('/!in_array\(\$task->conflicts, \[\'exclude\', \'replace\'\], true\)\) \{\s+throw RouteProblem::caught\(\s+new \\\\Exception\(\s+_\(\'[^\']+\'\),\s+HTTPResponseCodes::HTTP_BAD_REQUEST/', $task), $fails, $checks);
check('the route never answers 409 for this', false === strpos($task, 'HTTP_CONFLICT'), $fails, $checks);
check('the task body documents conflicts', 1 === preg_match("/'conflicts' => \[\s+'type' => 'string',\s+'enum' => \['exclude', 'replace'\]/", $openapi), $fails, $checks);

// The replace parameters of createImagePackage().
check('createImagePackage keeps the replace ids and left-out out-param positions', 1 === preg_match('/\$imageID = 0,\s+array \$replaceTaskIDs = \[\],\s+&\$leftOutHostIDs = null,\s+\$splitByStorageGroup = false,\s+\$speedSplit = \'keep\',\s+array \$slowHostIDs = \[\],\s+\$firmwareFirst = false,\s+\?int \$archiveGeneration = null,\s+\?array \$onlyHostIDs = null,\s+\?callable \$guard = null\s+\) \{/', $groupSrc), $fails, $checks);
check('a host whose only tasks are to be replaced is not skipped', 1 === preg_match('/if \(!in_array\(\(int\)\$active\[\'id\'\], \$replaceTaskIDs, true\)\) \{\s+\$busy\[\] = \$active\[\'hostID\'\];/', $groupSrc), $fails, $checks);
check('the cancel re-reads the state and takes only a queued task', 1 === preg_match('/\$cancelable = in_array\(\(int\)\$task\[\'id\'\], \$replaceTaskIDs, true\)\s+&& \(int\)\$task\[\'stateID\'\] === \$queued;\s+if \(!\$cancelable\) \{\s+\$dropped\[/', $groupSrc), $fails, $checks);
check('the cancel lives in the helper', 1 === preg_match('/function _cancelReplaced\(.*?\(new TaskManager\(\)\)->cancel\(\$cancelIDs\)/s', $groupSrc), $fails, $checks);
$cip = (string)substr($groupSrc, (int)strpos($groupSrc, 'public function createImagePackage('));
$cip = (string)substr($cip, 0, (int)strpos($cip, 'private function _cancelReplaced'));
$calls = [];
preg_match_all('/\$hostids = \$this->_cancelReplaced\(/', $cip, $calls, PREG_OFFSET_CAPTURE);
check('both imaging arms cancel through the helper', 2 === count($calls[0]), $fails, $checks);
$first = $calls[0][0][1] ?? 0;
$second = $calls[0][1][1] ?? 0;
check('the multicast arm cancels after its capacity and node checks', $first > (int)strpos($cip, 'MulticastSession::assertCapacity(count($buckets))') && $first > (int)strpos($cip, 'Unable to find master Storage Node'), $fails, $checks);
check('the unicast arm cancels after its one-host check', $second > (int)strpos($cip, 'can only be run on one host at a time'), $fails, $checks);
check('each cancel comes before the snapin cancel and the task rows', 2 === preg_match_all('/_cancelReplaced\([^;]*\);\s+if \(\$cancelFirst\) \{\s+Host::cancelQueuedSnapins/', $cip) && $second < (int)strpos($cip, 'insertBatch', $second) && $first < (int)strpos($cip, 'insertBatch', $first), $fails, $checks);
check('the left-out hosts are reported back', 1 === preg_match('/\$leftOutHostIDs = array_map\(\'intval\', array_keys\(\$dropped\)\);/', $cip), $fails, $checks);

// The browser.
check('the JS helper exists and keys on a 409 with a list', 1 === preg_match('/\$\.groupTaskConflicts = function\(jqXHR, resubmit, onDismiss\) \{\s+if \(!jqXHR \|\| jqXHR\.status !== 409 \|\| !jqXHR\.responseJSON\s+\|\| !Array\.isArray\(jqXHR\.responseJSON\.conflicts\)\) \{\s+return false;/', $common), $fails, $checks);
check('the helper binds namespaced and unbinds first', 1 === preg_match('/\.off\(\'\.fogTaskConflict\'\)\s+\.on\(\'show\.bs\.modal\.fogTaskConflict\'/', $common), $fails, $checks);
check('the helper builds names with .text()', 1 === preg_match('/\$\(\'<td>\'\)\.text\(c\.hostName/', $common), $fails, $checks);
check('the quick task uses the helper', 1 === preg_match('/\$\.groupTaskConflicts\(err, post, function\(\) \{\s+running\[key\] = false;/', $common), $fails, $checks);
check('the quick task re-posts with the choice', 1 === preg_match('/body\.conflicts = choice;/', $common), $fails, $checks);
check('the group task modal uses the helper', 1 === preg_match('/\$\.groupTaskConflicts\(err, function\(choice\) \{\s+answer\(\'conflicts\', choice\);\s+send\(\);/s', $edit), $fails, $checks);

// The scroll lock is restored by Bootstrap's own close. A second
// _scrollBar.hide() makes the lock outlive both modals.
check('hiding the conflict modal restores the focus trap below it, and leaves the scroll lock to Bootstrap', 1 === preg_match('/inst\._focustrap\.deactivate\(\);\s+inst\._focustrap\.activate\(\);/', $common) && 0 === preg_match('/[\w\]\)]\._scrollBar\.hide\(\)\s*;/', $common) && 1 === preg_match("/\\\$\('body'\)\.addClass\('modal-open'\)/", $common), $fails, $checks);

if (count($fails)) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    echo count($fails) . " of $checks checks failed\n";
    FogTestHarness::verdict(1);
}
echo "PASS: $checks checks\n";
FogTestHarness::verdict(0);
