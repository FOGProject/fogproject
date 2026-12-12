<?php
/**
 * Route::createdTaskIDs(): the ids a task create reports (ADR 0050 section 9,
 * phase 4).
 *
 * POST /{class}/{id}/task on v1 answers `{"tasks": [{"id", "url"}, ...]}`.
 * The ids come from what Host::createImagePackage() and
 * Group::createImagePackage() leave behind:
 *
 *  - a Host keeps the task it holds after the call in its `task` relation.
 *    When that id is the id it held BEFORE the call, the call converted a
 *    task (a snapin task) and made none: tasksWereCreated() says so;
 *  - a Group multicast deploy returns `sessions`, each with its `taskIDs`;
 *  - any other Group task returns the batch insert's exact `ids`;
 *  - a task type that makes no task (a group Wake-up) gives no id.
 *
 * The end-to-end answer, with the status and the Location, is in
 * tests/api-task-handle.test.php (it needs a database).
 *
 * DB-free. Usage: php tests/api-task-ids.test.php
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

FogTestHarness::boot('api-task-ids');
FogTestHarness::fakeDb();

use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Task;
use FOG\Router\Route;

$t = new FogChecks();

/**
 * A Task that isValid(), with the given id.
 *
 * @param int $id The task id.
 *
 * @return Task
 */
function validTask($id)
{
    $task = new Task();
    $vars = \FOG\Base\FOGCore::getClass('Task', '', true);
    foreach ((array)$vars['databaseFieldsRequired'] as $field) {
        $task->set($field, 1);
    }
    // A task has a host or a boot token to be valid.
    $task->set('hostID', 1)->set('id', $id);

    return $task;
}

// A Host: the task it holds.
$host = new Host();
$host->set('task', validTask(41));
$t->check('a Host with a task reports its id', [41] === Route::createdTaskIDs($host, true));
$t->check('a Host ignores what createImagePackage returned', [41] === Route::createdTaskIDs($host, [9, 9]));
$host = new Host();
$host->set('task', new Task());
$t->check('a Host whose task is not valid reports none', [] === Route::createdTaskIDs($host, true));

// A Group multicast deploy: the sessions' task ids, in order.
$group = new Group();
$made = [
    'sessions' => [
        ['sessionID' => 3, 'taskIDs' => [10, 11, 12], 'hostIDs' => [1, 2, 3]],
        ['sessionID' => 4, 'taskIDs' => ['13'], 'hostIDs' => [4]],
    ],
];
$t->check('a multicast group lists every session\'s tasks, as integers', [10, 11, 12, 13] === Route::createdTaskIDs($group, $made));
$t->check('a multicast group with no session reports none', [] === Route::createdTaskIDs($group, ['sessions' => []]));

// Any other group task: the batch insert's exact ids, not a range from the
// first id (tests/api-task-handle.test.php proves them against the server).
$t->check('a batch reports its exact ids, whatever the step', [20, 22, 24] === Route::createdTaskIDs($group, [20, 3, 'ids' => [20, 22, 24]]));
$t->check('a batch across chunks reports every chunk\'s ids', [1, 2, 900, 901] === Route::createdTaskIDs($group, [1, 4, 'ids' => [1, 2, 900, 901]]));
$t->check('a batch whose ids are unknown reports none, never a guess', [] === Route::createdTaskIDs($group, [20, 3, 'ids' => []]));
$t->check('the first id and count alone report none', [] === Route::createdTaskIDs($group, [20, 3]));

// The multicast session and the snapin jobs read the batch insert's exact ids
// (a multicast deploy cannot run without an image and a storage node here).
foreach (['Items/MulticastSession.php', 'Items/Group.php'] as $file) {
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/' . $file);
    $t->check("$file does not guess ids with range(first, first + rows)", false === strpos($src, 'range($first_id') && 1 === preg_match("/insertBatch\\([^;]*\\)\\['ids'\\]/s", $src));
}

// Reused or made: a host that held task 41 before the call.
$t->check('heldTaskID reads a host\'s valid task', 41 === Route::heldTaskID($host41 = (new Host())->set('task', validTask(41))));
$t->check('heldTaskID is 0 for a host with no valid task', 0 === Route::heldTaskID((new Host())->set('task', new Task())));
$t->check('heldTaskID is 0 for a group', 0 === Route::heldTaskID($group));
$t->check('the same id before and after is reused, nothing created', false === Route::tasksWereCreated([41], 41));
$t->check('a new id after a held task is created', true === Route::tasksWereCreated([42], 41));
$t->check('a first task for a host with none is created', true === Route::tasksWereCreated([42], 0));
$t->check('no id is nothing created', false === Route::tasksWereCreated([], 41) && false === Route::tasksWereCreated([], 0));
$t->check('a group that made one task with an id equal to a host\'s is still created (had is 0)', true === Route::tasksWereCreated([41], 0));
$t->check('several ids are always created', true === Route::tasksWereCreated([41, 42], 41));
$t->check('a group Wake-up, which returns an empty array, reports none', [] === Route::createdTaskIDs($group, []));
$t->check('a group that returned nothing reports none', [] === Route::createdTaskIDs($group, null));
$t->check('a group that returned true reports none', [] === Route::createdTaskIDs($group, true));

// The OpenAPI document says the same. The unversioned operation is unchanged.
$placeholder = 'Success. No object or message is returned; the body is a '
    . 'placeholder ("" or []) to ignore.';
$plain = \FOG\Router\OpenAPI::document(false);
$v1 = \FOG\Router\OpenAPI::document(true);
$checked = 0;
foreach ($plain['paths'] as $path => $ops) {
    if ('/{id}/task' === substr($path, -10) && isset($ops['post'])) {
        ++$checked;
        $r = $ops['post']['responses'];
        $t->check("unversioned $path answers 200 with the placeholder", $placeholder === ($r['200']['description'] ?? '') && !isset($r['200']['content']));
        $t->check("unversioned $path documents no 201", !isset($r['201']));
        $t->check("unversioned $path says a success has no body content", false !== strpos($ops['post']['description'], 'error. A success answers 200 with no body content, so read the queued task from the task list. Wake-on-lan is this route'));
        // The msgid the 1.7.1 document had, byte for byte, so its translations
        // stay (md5 of the whole description from the 1.7.1 source).
        $t->check("unversioned $path description is the 1.7.1 msgid, byte for byte", 'af830630b9e9e9f8b440558a0dbfd680' === md5($ops['post']['description']));
        $s = $v1['paths'][$path]['post']['responses'] ?? [];
        $schema = $s['201']['content']['application/json']['schema'] ?? [];
        $t->check("v1 $path documents 201 with the tasks body", 'array' === ($schema['properties']['tasks']['type'] ?? '') && ['id', 'url'] === ($schema['properties']['tasks']['items']['required'] ?? []));
        $t->check("v1 $path documents the Location header on 201", '#/components/headers/Location' === ($s['201']['headers']['Location']['$ref'] ?? ''));
        $t->check("v1 $path documents Idempotent-Replayed on 201", isset($s['201']['headers']['Idempotent-Replayed']));
        $t->check("v1 $path documents 200 for no task made, with the same body", $schema === ($s['200']['content']['application/json']['schema'] ?? null) && false !== strpos((string)($s['200']['description'] ?? ''), 'no task was made'));
        $t->check("v1 $path no longer calls the 200 a placeholder", $placeholder !== ($s['200']['description'] ?? ''));
        $t->check("v1 $path says a success answers 201 with tasks", false !== strpos($v1['paths'][$path]['post']['description'], 'A success answers 201 with `tasks`'));
    }
}
$t->check('the task operation was found on both classes that take a task (' . $checked . ')', $checked >= 2);

$t->finish();
