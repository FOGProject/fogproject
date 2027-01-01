<?php
/**
 * Who may read GET /api/v2/tasks/{id}/screen (#4012), through the REAL router
 * on a REAL database.
 *
 * A screen shows what a computer shows, so it needs a sign-in, task.view, a
 * token with that scope and a task in the caller's sites. A task that the
 * caller cannot see, one that is not there and one with no screen give one
 * answer.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2-task-screen-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 task screen: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the access to the screen of a task was not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2-task-screen');
$t = new FogChecks();
$db = cfxBuild();
$pdo = wsafePdo($db);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");

// User 1 is in site 9801 only. Task 9801 is active and in it, 9802 is in the
// other site, 9803 is in it and has no screen, and 9804 is in it and ended.
$pdo->exec('DELETE FROM `siteUserMembers` WHERE `sumUserID` = 1');
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (9801, 'mine'), (9802, 'other')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (9801, 1)');
$put = $pdo->prepare('INSERT INTO `taskScreens` (`tscTaskID`, `tscRows`, `tscCols`, `tscData`, `tscTime`, `tscViewTime`) VALUES (?, 1, 2, ?, ?, 0)');
foreach ([9801 => [9801, 3], 9802 => [9802, 3], 9803 => [9801, 3], 9804 => [9801, 4]] as $id => list($site, $state)) {
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES ($id, 'screen-$id', 0)");
    $pdo->exec("INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES ($site, $id)");
    $pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES ($id, 't', $id, $state, 1)");
    if (9803 !== $id) {
        $put->bindValue(1, $id, \PDO::PARAM_INT);
        // "ok" in the color 7.
        $put->bindValue(2, gzencode("o\x07k\x07"), \PDO::PARAM_LOB);
        $put->bindValue(3, time() - 60, \PDO::PARAM_INT);
        $put->execute();
    }
}
$token = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
foreach (['fog_screen_without' => ['host.view'], 'fog_screen_with' => ['task.view']] as $name => $scopes) {
    $token->execute([$name, hash('sha256', $name), json_encode($scopes)]);
}
/** One read. $bearer '' sends no sign-in. */
$get = static function (int $id, array $perms = ['task.view', 'host.view'], string $bearer = WSAFE_BEARER) use ($db) {
    $env = ['SNAP_PERMS' => implode(',', $perms)];
    if ('' !== $bearer) {
        $env['HTTP_AUTHORIZATION'] = 'Bearer ' . $bearer;
    }
    $r = wsafeRequest(__FILE__, $db, 'GET', "/fog/api/v2/tasks/$id/screen", '', $env, false);

    return [$r['status'], (array)json_decode($r['body'], true)];
};
$viewTime = static function (int $id) use ($pdo): int {
    return (int)$pdo->query("SELECT `tscViewTime` FROM `taskScreens` WHERE `tscTaskID` = $id")->fetchColumn();
};

list($status) = $get(9801, ['task.view'], '');
$t->check("no sign-in: 401, got $status", 401 === $status);
list($status) = $get(9801, ['host.view']);
$t->check("no task.view: 403, got $status", 403 === $status);
list($status) = $get(9801, ['task.view', 'host.view'], 'fog_screen_without');
$t->check("a token without the scope: 403, got $status", 403 === $status);
$t->check('a refused read is no look', 0 === $viewTime(9801));

$answers = [];
foreach (['a task of another site' => 9802, 'no screen' => 9803, 'a task that is not there' => 9899] as $what => $id) {
    list($status, $body) = $get($id);
    $t->check("$what: 404 task.not_found, got $status", 404 === $status && 'task.not_found' === ($body['code'] ?? ''));
    // These two name the request, not the object.
    unset($body['instance'], $body['requestId']);
    $answers[$what] = $body;
}
$t->check('the three answers are one', 1 === count(array_unique(array_map('json_encode', $answers))));
$t->check('and the other site keeps its screen unread', 0 === $viewTime(9802));

list($status, $body) = $get(9801);
$age = $body['age'] ?? -1;
unset($body['age']);
$t->check(
    "the good answer: $status " . json_encode($body),
    200 === $status && $age >= 60
    && ['rows' => 1, 'cols' => 2, 'ended' => false, 'lines' => [[['ok', 7]]]] === $body
);
$t->check('and it counts as a look', 0 < $viewTime(9801));
list($status) = $get(9801, ['task.view', 'host.view'], 'fog_screen_with');
$t->check("a token with the scope: 200, got $status", 200 === $status);
list($status, $body) = $get(9804);
$t->check('the screen of an ended task, which is no look', 200 === $status && true === ($body['ended'] ?? null) && 0 === $viewTime(9804));

$t->finish();
