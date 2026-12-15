<?php
/**
 * The Dashboard "Active tasks" card.
 *
 * The card lists running and queued tasks from the Tasks page's own list
 * (?node=task&sub=getActiveTasks). What can go wrong is quiet:
 *
 *   - the card shows for a user who may not read that list, and then draws a
 *     permission error where a table should be;
 *   - the card is absent for a user who may read it;
 *   - the card sits under the imaging chart and not above it;
 *   - the poll is a setTimeout chain with no guard on its own element, which
 *     outlives the page (ADR 0012).
 *
 * DashboardPage::activeTasksCard() runs here with plain permissions. The
 * placement and the poll are read from source, because both are a place in a
 * file and not a value.
 *
 * Usage: php tests/dashboard-active-tasks-card.test.php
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

use FOG\Items\User;
use FOG\Pages\DashboardPage;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('dashboard-active-tasks-card');
FogTestHarness::fakeDb();
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$user = (new User())->set('id', 3)->set('name', 'dash');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
/**
 * The card for a user holding these permissions.
 *
 * @param array $perms the permission names
 *
 * @return string
 */
function cardFor(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    return DashboardPage::activeTasksCard();
}

$with = cardFor(['task.view']);
$t->check(
    'a user who may view tasks gets the card',
    false !== strpos($with, 'id="dashboard-active-tasks"')
);
$t->check(
    'the card says what it is, and what an empty list reads like',
    false !== strpos($with, 'Active tasks')
    && false !== strpos($with, 'data-empty="No active tasks"')
    && false !== strpos($with, 'data-all="View all tasks"')
);
$t->check(
    'a user with no task permission gets no card at all',
    '' === cardFor(['host.view'])
);
$t->check(
    'a user holding only task.task is judged by the list route (task.view)',
    '' === cardFor(['task.task'])
);
$t->check(
    'the global wildcard gets the card',
    false !== strpos(cardFor(['*']), 'dashboard-active-tasks')
);

// The permission is what the list route itself resolves to.
$t->check(
    'the card gate is the permission getActiveTasks resolves to',
    'task.view' === \FOG\Auth\Authorization::resolvePagePermission(
        'task',
        'getActiveTasks',
        true
    )
);

// Placement: the card is echoed before the imaging chart's card.
$page = (string)file_get_contents($web . '/src/Pages/DashboardPage.php');
$indexAt = (int)strpos($page, 'public function index(');
$cardAt = strpos($page, 'self::activeTasksCard()', $indexAt);
$chartAt = strpos($page, "_('Imaging Over the last')", $indexAt);
$t->check(
    'the card is emitted above the "Imaging Over the last" card',
    false !== $cardAt && false !== $chartAt && $cardAt < $chartAt
);

// The poll: a setInterval, with a guard on the card's own element.
$js = (string)file_get_contents(
    $web . '/management/js/fog/dashboard/fog.dashboard.js'
);
$fnAt = strpos($js, 'function setupActiveTasks()');
$fn = false === $fnAt ? '' : (string)substr(
    $js,
    $fnAt,
    (int)strpos($js, '// --- Storage Node Disk Usage', $fnAt) - $fnAt
);
$t->check('the card has a setup function', '' !== $fn);
$t->check(
    'it polls with setInterval, which doPageLoad() tears down',
    false !== strpos($fn, 'setInterval(poll')
    && false === strpos($fn, 'setTimeout(')
);
$t->check(
    'the poll guards on its own element before it requests',
    1 === preg_match(
        '/function poll\(\) \{\s*(?:\/\/[^\n]*\s*)*if \(!alive\(SEL\)\)/',
        $fn
    )
);
$t->check(
    'it reads the Tasks page list, asks for ten rows, and links to all',
    false !== strpos($fn, 'sub=getActiveTasks')
    && false !== strpos($fn, 'length: ROWS')
    && false !== strpos($fn, 'ROWS = 10')
    && false !== strpos($fn, 'node=task&sub=active')
);
$t->check(
    'every cell is escaped',
    false !== strpos($fn, '$.escapeHtml(r.hostname)')
    && false !== strpos($fn, '$.escapeHtml(r.tasktypename')
    && false !== strpos($fn, '$.escapeHtml(r.taskstatename')
);
$t->check(
    'the setup runs on page ready',
    false !== strpos($js, "setupActiveTasks();\n    setupActivity();")
);

$t->finish();
