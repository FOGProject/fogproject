<?php
/**
 * A write of a task type needs the right to start every task type (#4216):
 * through the API, and on the page of the Task Type Edit plugin.
 *
 * The API class tasktype asks for the permissions of `task`. A role with
 * task.edit that may start only Deploy could so give Deploy the kernel
 * arguments of another type, and start it.
 *
 * Pinned here, through the gate that every class route passes:
 *   - each write of tasktype is refused without tasktype.*, also for a role
 *     that lists types one by one, and passes with tasktype.* or '*';
 *   - tasktype.* alone, without the task permission, is still refused;
 *   - reads of tasktype, and writes of task, ask for nothing new;
 *   - a token's scope list without tasktype.* is refused too.
 *
 * Usage: php tests/task-type-writes-need-every-type.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('task-type-writes');
FogTestHarness::fakeDb();

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Items\User;
use FOG\Router\Route;

$t = new FogChecks();
$user = (new User())->set('id', 7)->set('name', 'operator');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
$registry = Authorization::coreRegistry();
$registry['tasktype'] = ['1', '2'];
FogTestHarness::setStatic('Authorization', '_registry', $registry);

/**
 * Does the API gate let user 7 through?
 *
 * @param array  $perms the permissions the user holds
 * @param string $route the matched route name
 * @param string $class the API class
 *
 * @return bool
 */
function gate(array $perms, $route, $class = 'tasktype')
{
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
    $passed = false;
    try {
        // asValue() turns the exit of a refusal into a throw.
        Route::asValue(
            function () use ($route, $class, &$passed) {
                Authorization::requireApiPermission(
                    Authorization::resolveApiPermission($route, $class),
                    $class,
                    1,
                    $route
                );
                $passed = true;
            }
        );
    } catch (\Throwable $e) {
        if (false === stripos($e->getMessage(), 'permission')) {
            throw $e;
        }
    }
    return $passed;
}

$task = ['task.view', 'task.create', 'task.edit', 'task.delete'];
foreach (['create', 'join', 'classimport', 'joinupdate', 'update', 'delete'] as $route) {
    $t->check("$route: refused with Deploy only", !gate(array_merge($task, ['tasktype.1']), $route));
    $t->check("$route: refused with each type listed", !gate(array_merge($task, ['tasktype.1', 'tasktype.2']), $route));
    $t->check("$route: allowed with tasktype.*", gate(array_merge($task, ['tasktype.*']), $route));
    $t->check("$route: allowed with *", gate(['*'], $route));
    $t->check("$route: tasktype.* alone is not enough", !gate(['tasktype.*'], $route));
}
foreach (['list', 'indiv', 'search', 'count', 'names', 'ids', 'classexport'] as $route) {
    $t->check("$route: a read needs task.view only", gate(['task.view'], $route));
}
$t->check('the class name is matched in any case', !gate($task, 'update', 'TaskType'));
$t->check('an edit of a task asks for nothing new', gate($task, 'update', 'task'));

// The page of the Task Type Edit plugin: the same rule for each way it writes.
$registry['tasktypeedit'] = ['view', 'create', 'edit', 'delete'];
FogTestHarness::setStatic('Authorization', '_registry', $registry);
/**
 * May user 7 use this sub of the plugin's page?
 *
 * @param array  $perms  the permissions the user holds
 * @param string $sub    the sub asked for
 * @param bool   $isPost is it a POST?
 *
 * @return bool
 */
function page(array $perms, $sub, $isPost)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
    return Authorization::can(Authorization::resolvePagePermission('tasktypeedit', $sub, $isPost));
}
$edit = ['tasktypeedit.view', 'tasktypeedit.create', 'tasktypeedit.edit', 'tasktypeedit.delete'];
$writes = [
    'add', 'addPost', 'addModal', 'edit', 'editPost', 'EDITPOST', 'import', 'importPost',
    'delete', 'deletemulti', 'some-new-sub'
];
foreach ($writes as $sub) {
    $t->check("page $sub: refused with Deploy only", !page(array_merge($edit, ['tasktype.1']), $sub, true));
    $t->check("page $sub: refused with each type listed", !page(array_merge($edit, ['tasktype.1', 'tasktype.2']), $sub, true));
    $t->check("page $sub: allowed with tasktype.*", page(array_merge($edit, ['tasktype.*']), $sub, true));
    $t->check("page $sub: allowed with *", page(['*'], $sub, true));
    $t->check("page $sub: tasktype.* alone is not enough", !page(['tasktype.*'], $sub, true));
}
foreach (['add', 'import'] as $sub) {
    $t->check("page $sub: the menu entry is hidden with Deploy only", !page(array_merge($edit, ['tasktype.1']), $sub, false));
}
foreach (['', 'list', 'edit', 'export'] as $sub) {
    $t->check("page '$sub': a read needs tasktypeedit.view only", page(['tasktypeedit.view'], $sub, false));
}
$t->check(
    'the refusal names the right that is missing',
    !page($edit, 'edit', true) && 'tasktype.*' === Authorization::resolvePagePermission('tasktypeedit', 'edit', true)
);

TokenScope::bind(7, ['task.edit', 'tasktype.1'], false);
$t->check('a token without the tasktype.* scope is refused', !gate(['*'], 'update'));
TokenScope::bind(7, ['task.edit', 'tasktype.*'], false);
$t->check('a token with the tasktype.* scope passes', gate(['*'], 'update'));

$t->finish();
