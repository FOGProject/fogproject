<?php
/**
 * The callers of the storage group split ask, and answer, in one shape
 * (#2313 phase 5).
 *
 * THE RULE. Group::createImagePackage() throws MulticastSplitRequired when a
 * multicast deploy's hosts span storage groups and the caller did not
 * confirm. It creates nothing. Each caller turns that into its own answer:
 *
 *  - the group deploy page and the host list multi-select deploy answer 409
 *    with `splits` (each group and its host count) and the text of the
 *    question, and take `splitByStorageGroup=1` on the re-post;
 *  - the REST route never answers 409 for a task (the same rule as
 *    `conflicts`): it answers 400 naming the groups, and takes the body field
 *    `splitByStorageGroup`;
 *  - the OpenAPI document describes the field.
 *
 * The browser keeps the admin's answer to one question while it asks the
 * other, so a post is never asked twice for the same thing.
 *
 * The body builder is driven. The callers need a session and a browser, so
 * their source is pinned, as tests/group-task-conflicts.test.php does.
 *
 * Usage: php tests/multicast-split-confirm.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Exception\MulticastSplitRequired;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('multicast-split-confirm');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$root = dirname(__DIR__) . '/packages/web';
$read = function ($file) use ($root) {
    return (string)file_get_contents($root . '/' . $file);
};
$group = $read('src/Pages/GroupManagement.php');
$host = $read('src/Pages/HostManagement.php');
$render = $read('src/Base/FOGPageRender.php');
$route = fogRouteSource();
$common = $read('management/js/fog/fog.common.js');
// The group task form loader moved from fog.group.edit.js to fog.common.js
// ($.openGroupTaskForm), so the edit and Overview pages share it.
$edit = $read('management/js/fog/fog.common.js');
$list = $read('management/js/fog/host/fog.host.list.js');

// ---- the 409 body ----------------------------------------------------------
$buckets = [
    ['groupID' => 3, 'name' => 'Building 1', 'hostCount' => 60],
    ['groupID' => 4, 'name' => 'Building 2', 'hostCount' => 40],
];
$e = new MulticastSplitRequired('The hosts use 2 storage groups', $buckets);
$m = new \ReflectionMethod(\FOG\Base\FOGPageRender::class, 'multicastSplitBody');
$m->setAccessible(true);
$body = json_decode($m->invoke(null, $e), true);
$t->check('the body lists each group with its host count', ($body['splits'] ?? null) === $buckets);
$t->check('the body asks to start 2 sessions', 'Start 2 multicast sessions?' === ($body['labels']['question'] ?? ''));
$one = json_decode($m->invoke(null, new MulticastSplitRequired('x', [$buckets[0]])), true);
$t->check('the question counts the groups', 'Start 1 multicast session?' === ($one['labels']['question'] ?? ''));
$t->check('the body carries the error text and a title', 'The hosts use 2 storage groups' === ($body['error'] ?? '') && '' !== ($body['title'] ?? ''));
$t->check('the body has the labels the modal reads', 5 === count(array_filter(['heading', 'group', 'hosts', 'start', 'stop'], function ($k) use ($body) {
    return '' !== (string)($body['labels'][$k] ?? '');
})));
$t->check('the body has no `conflicts` list, so it is not the conflict modal\'s', !array_key_exists('conflicts', $body));

// A scheduled refusal offers no split: it has no start label and no question.
$sched = json_decode($m->invoke(null, new MulticastSplitRequired('A scheduled multicast must use one storage group', $buckets, 400, true)), true);
$t->check('a scheduled body lists the groups', ($sched['splits'] ?? null) === $buckets);
$t->check('a scheduled body has no start label and no question', !isset($sched['labels']['start']) && !isset($sched['labels']['question']));
$t->check('a scheduled body carries the rule as the heading, and a stop label', 'A scheduled multicast must use one storage group' === ($sched['labels']['heading'] ?? '') && '' !== ($sched['labels']['stop'] ?? ''));

// ---- the schedule is refused when it is saved -------------------------------
$gm = (string)substr($group, (int)strpos($group, 'function deployPost'));
$gm = (string)substr($gm, 0, (int)strpos($gm, 'function getLoginHist'));
$sPos = (int)strpos($gm, 'assertScheduledMulticastUsesOneGroup(');
$t->check('deployPost checks the schedule before the row is saved', $sPos > 0 && $sPos < (int)strpos($gm, '$ScheduledTask->save()') && $sPos > (int)strpos($gm, '$ScheduledTask = (new ScheduledTask())') - 600);
$t->check('the page answers the scheduled refusal through the same 409 catch', false !== strpos($gm, '$msg = self::multicastSplitBody($e);'));
$t->check('the route checks a scheduled group task on create, edit and join', 3 === preg_match_all('/(?:self|RouteEntityWrite)::_assertScheduledMulticastOneGroup\(\$/', $route));
$t->check('the route answers 400, whatever the body says', 1 === preg_match('/function _assertScheduledMulticastOneGroup.*?catch \(MulticastSplitRequired \$e\) \{\s+throw RouteProblem::message\(\s+\$e->getMessage\(\),\s+HTTPResponseCodes::HTTP_BAD_REQUEST/s', $route));
$schedSrc = $read('src/Service/TaskScheduler.php');
$t->check('the scheduler keeps its skip and names the reason', 1 === preg_match('/catch \(MulticastSplitRequired \$e\) \{.*?the multicast spans %d storage groups.*?\} catch \(\\\\Exception \$e\)/s', $schedSrc));

// ---- the group deploy page -------------------------------------------------
$deploy = (string)substr($group, (int)strpos($group, 'function deployPost'));
$deploy = (string)substr($deploy, 0, (int)strpos($deploy, 'function getLoginHist'));
$t->check('deployPost answers 409 for the split', 1 === preg_match('/catch \(MulticastSplitRequired \$e\) \{[^}]*\$code = HTTPResponseCodes::HTTP_CONFLICT;[^}]*\$msg = self::multicastSplitBody\(\$e\);/s', $deploy));
$t->check('that catch comes before the generic one', (int)strpos($deploy, 'catch (MulticastSplitRequired') < (int)strpos($deploy, 'catch (\Exception $e)'));
$t->check('deployPost reads splitByStorageGroup as exactly 1', 1 === preg_match('/\'1\' === \(string\)filter_input\(\s+INPUT_POST,\s+\'splitByStorageGroup\'\s+\)/', $deploy));
$t->check('the conflict check comes first, so its choice rides the split re-post', (int)strpos($deploy, "'conflicts' => \$conflicts") < (int)strpos($deploy, '$this->obj->createImagePackage('));

// ---- the host list deploy --------------------------------------------------
$multi = (string)substr($host, (int)strpos($host, 'function deployMultiPost'));
$multi = (string)substr($multi, 0, (int)strpos($multi, 'public function deploy()'));
$t->check('deployMultiPost answers 409 for the split', 1 === preg_match('/catch \(MulticastSplitRequired \$e\) \{[^}]*\$code = HTTPResponseCodes::HTTP_CONFLICT;[^}]*\$msg = self::multicastSplitBody\(\$e\);/s', $multi));
$t->check('that catch comes before the generic one', (int)strpos($multi, 'catch (MulticastSplitRequired') < (int)strpos($multi, 'catch (\Exception $e)'));
$t->check('deployMultiPost reads splitByStorageGroup as exactly 1', 1 === preg_match('/\'1\' === \(string\)filter_input\(\s+INPUT_POST,\s+\'splitByStorageGroup\'\s+\)/', $multi));
$t->check('deployMultiPost passes it to createImagePackage', 1 === preg_match('/\$imageID,\s+\[\],\s+\$leftOutIDs,\s+\/\/[^\n]*\n(?:\s+\/\/[^\n]*\n)*\s+\'1\' === /', $multi));

// ---- the body builder is shared -------------------------------------------
$t->check('both pages use the one builder', false !== strpos($deploy, 'self::multicastSplitBody') && false !== strpos($multi, 'self::multicastSplitBody') && 1 === substr_count($render, 'function multicastSplitBody'));

// ---- the REST route --------------------------------------------------------
$task = (string)substr($route, (int)strpos($route, 'public static function task('));
$task = (string)substr($task, 0, (int)strpos($task, 'public static function _requireFound(') ?: 8000);
$t->check('the route reads the field for a group only', 1 === preg_match('/\$class instanceof Group && isset\(\$task->splitByStorageGroup\)/', $task));
$t->check('the route takes a boolean and refuses anything else with 400', 1 === preg_match('/FILTER_VALIDATE_BOOLEAN,\s+FILTER_NULL_ON_FAILURE\s+\);\s+if \(null === \$splitByStorageGroup\) \{\s+throw RouteProblem::caught\(\s+new \\\\Exception\(\s+_\(\'[^\']+\'\),\s+HTTPResponseCodes::HTTP_BAD_REQUEST/', $task));
$t->check('the route checks it outside the try, before the task type is read', 0 < (int)strpos($task, 'FILTER_NULL_ON_FAILURE') && (int)strpos($task, 'FILTER_NULL_ON_FAILURE') < (int)strpos($task, "RouteRead::indiv(\$scope, 'tasktype'") && (int)strpos($task, "RouteRead::indiv(\$scope, 'tasktype'") < (int)strpos($task, 'try {', (int)strpos($task, "RouteRead::indiv(\$scope, 'tasktype'")));
$t->check('the route hands the value to a group only', 1 === preg_match('/if \(\$class instanceof Group\) \{[^}]*\$packageArgs\[\] = \$replaceTaskIDs;[^}]*\$packageArgs\[\] = &\$leftOut;\s*\$packageArgs\[\] = \$splitByStorageGroup;[^}]*\}/', $task));
$t->check('the route answers the split as 400', 1 === preg_match('/catch \(MulticastSplitRequired \$e\) \{.*?HTTPResponseCodes::HTTP_BAD_REQUEST\s+\);\s+\} catch \(ImageProtected \$e\)/s', $task));
$t->check('the answer names the groups and the field, in one msgid', 1 === preg_match('/sprintf\(\s*\/\*[^*]*\*\/\s*_\(\'%s Send splitByStorageGroup as true[^\']*\'\),\s*\$e->getMessage\(\)\s*\)/', $task));
$t->check('the route still never answers 409 for a task', false === strpos($task, 'HTTP_CONFLICT'));

// ---- the OpenAPI document --------------------------------------------------
$doc = \FOG\Router\OpenAPI::document();
$prop = $doc['components']['schemas']['TaskRequest']['properties']['splitByStorageGroup'] ?? null;
$t->check('the task body documents splitByStorageGroup', is_array($prop));
$types = array_column($prop['oneOf'] ?? [], 'type');
$t->check('as a boolean or a string', ['string', 'boolean'] === $types);
$t->check('and says what it does and that its absence answers 400', false !== strpos((string)($prop['description'] ?? ''), 'one session for each storage group') && false !== strpos((string)($prop['description'] ?? ''), 'answers 400'));
$op = $doc['paths']['/group/{id}/task']['post'] ?? [];
$t->check('the task operation names the field', false !== strpos((string)($op['description'] ?? ''), 'splitByStorageGroup'));
$t->check('the field is not required', !in_array('splitByStorageGroup', $doc['components']['schemas']['TaskRequest']['required'] ?? [], true));

// ---- the browser -----------------------------------------------------------
$t->check('the split helper keys on a 409 with a splits list', 1 === preg_match('/\$\.groupTaskSplit = function\(jqXHR, resubmit, onDismiss\) \{\s+if \(!jqXHR \|\| jqXHR\.status !== 409 \|\| !jqXHR\.responseJSON\s+\|\| !Array\.isArray\(jqXHR\.responseJSON\.splits\)\) \{\s+return false;/', $common));
$t->check('the conflict helper still keys on its own list, so each ignores the other\'s 409', 1 === preg_match('/!Array\.isArray\(jqXHR\.responseJSON\.conflicts\)/', $common));
$t->check('the split helper binds namespaced and unbinds first', 1 === preg_match('/\.off\(\'\.fogTaskSplit\'\)\s+\.on\(\'show\.bs\.modal\.fogTaskSplit\'/', $common));
$t->check('the split helper builds names with .text()', 1 === preg_match('/\$\(\'<td>\'\)\.text\(s\.name/', $common));
$t->check('confirming resubmits, stopping does not', 1 === preg_match('/#task-split-start\', function\(\) \{\s+confirmed = true;\s+resubmit\(\);/', $common) && 1 === preg_match('/#task-split-stop\', function\(\) \{\s+\$\.hideModal\(modal\);/', $common));
$t->check('the commit button is primary and floats end, as the dismiss floats start', 1 === preg_match('/id="task-split-start" \'\s+\+ \'class="btn btn-primary float-end"/', $common) && 1 === preg_match('/id="task-split-stop" \'\s+\+ \'class="btn btn-outline-secondary float-start"/', $common));
$t->check('no start label hides the start button and the question', 1 === preg_match('/\.text\(labels\.start \|\| \'\'\)\.toggle\(!!labels\.start\)/', $common) && 1 === preg_match('/task-split-question\'\)\.toggle\(!!labels\.question\)/', $common));
$t->check('a close with no confirmation calls onDismiss', 1 === preg_match('/if \(!confirmed && typeof onDismiss === \'function\'\) \{\s+onDismiss\(\);/', $common));
// Three since the speed split modal (#2391); four with the edit conflict
// modal, which stacks the same way; five with the task in the way (#4015).
$t->check('every stacked modal restores the modal below through one helper', 5 === substr_count($common, '$.restoreModalBelow(modal);') && 1 === substr_count($common, '$.restoreModalBelow = function(modal)'));

// The group task modal asks both questions and keeps both answers.
$t->check('the group modal re-posts a split confirmation as a hidden field', 1 === preg_match('/\$\.groupTaskSplit\(err, function\(\) \{\s+answer\(\'splitByStorageGroup\', \'1\'\);\s+send\(\);/', $edit));
$t->check('the group modal keeps one answer while it asks the other', 1 === preg_match('/answer\(\'conflicts\', choice\);\s+send\(\);\s+\}, clearAnswers\)\) \{\s+return;\s+\}\s+if \(\$\.groupTaskSplit/', $edit));
$t->check('the group modal does not clear an answer before a 409 is handled', 1 === preg_match('/processForm\(function\(err\) \{\s+if \(err\) \{\s+if \(\$\.taskConflictActions\(.*?\}\)\) \{\s+clearAnswers\(\);\s+return;\s+\}\s+if \(\$\.groupTaskConflicts/s', $edit));
// Three questions since the speed split (#2391), each dismissed the same way.
$t->check('a stop or a refusal clears every answer', 3 === substr_count($edit, 'clearAnswers)) {') && 1 === preg_match('/clearAnswers\(\);\s+return;\s+\}\s+\$\.hideModal\(taskModal\)/', $edit) && 1 === preg_match('/input\[name="conflicts"\],input\[name="splitByStorageGroup"\]/', $edit));

// The host list asks the same question.
$t->check('the host list re-posts the same form with the field', 1 === preg_match('/\$\.groupTaskSplit\(err, function\(\) \{\s+clearSplit\(\);\s+\$\(\'<input>\'\)\.attr\(\{\s+type: \'hidden\',\s+name: \'splitByStorageGroup\'\s+\}\)\.val\(\'1\'\)\.appendTo\(form\);\s+send\(\);/', $list));
$t->check('the host list re-reads the selection on the re-post', 1 === preg_match('/var send = function\(\) \{.*?\$\.getSelectedIds\(table\).*?form\.processForm/s', $list));
$t->check('a new click starts without an old confirmation', 1 === preg_match('/clearSplit\(\);\s+send\(\);\s+\}/', $list));

$t->finish();
