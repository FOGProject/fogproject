<?php
/**
 * Who may send and who may read the screen of a computer (#4012).
 *
 * FOS posts its text screen with no sign-in, so the report token of the task
 * is the only thing between a stranger and that row. A user reads it with
 * task.view, only in their own sites, and only while the task is active.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/fos-screen-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP fos screen: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Pages\TaskManagement;
use FOG\Router\RouteAgent;
use FOG\Service\NodeWrites;
use FOG\TaskHandling\FosScreen;

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

$pdo = efdBoot('fosscreen');
// As in PDODB: a statement that is left open makes the next one fail.
$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
class FscTaskPage extends TaskManagement
{
    use EfdPageStub;
}
$t = new FogChecks();

$tokens = [1 => str_repeat('a', 64), 2 => str_repeat('b', 64), 3 => str_repeat('c', 64)];
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'scoped', 'x') ON DUPLICATE KEY UPDATE `uName` = 'scoped'");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'a'), (11, 'b')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2)');
foreach ([1 => 10, 2 => 11, 3 => 10] as $id => $site) {
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES ($id, 'fsc-$id')");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES ($id, '00:11:22:33:44:0$id', '1', '0')");
    $pdo->exec("INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES ($site, $id)");
    $pdo->exec(
        "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskIsDebug`, `taskReportTokenHash`)"
        . " VALUES ($id, 't', $id, 3, 1, " . (3 === $id ? 1 : 0) . ", '" . hash('sha256', $tokens[$id]) . "')"
    );
}

/** The body of a screen of 2 rows and 40 columns that shows $text. */
$body = static function (int $host, ?string $token, string $text = 'Partclone', array $change = []): array {
    $cells = '';
    foreach (str_split(str_pad($text, 80)) as $char) {
        $cells .= $char . chr(7);
    }
    return $change + [
        'mac' => "00:11:22:33:44:0$host", 'fogreporttoken' => $token, 'rows' => 2, 'cols' => 40,
        'screen' => base64_encode((string)gzencode($cells))
    ];
};
/** @return int the HTTP status of a post */
$post = static function (array $body): int {
    FogTestHarness::setStatic('FOG\Router\RouteRequest', '_body', json_encode($body));
    try {
        return 'ok' === (RouteAgent::fosTaskScreen()['status'] ?? '') ? 200 : 0;
    } catch (\FOG\Router\RouteProblem $e) {
        return (int)$e->getCode();
    }
};
$stored = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT `tscTaskID` FROM `taskScreens` ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN));
};

// ------------------------------------------------------------- who may read
// Before the posts: _fosTask() defines FOG_MACHINE_REQUEST, which turns the
// sites off for the rest of the process.

$view = static function (int $id, int $user = 1, array $permissions = ['*']): array {
    foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
        FogTestHarness::setStatic('SiteScope', $prop, $value);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [$user => $permissions]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($user));
    $GLOBALS['filter_input_fixture'][INPUT_GET] = ['taskid' => (string)$id];
    $GLOBALS['node'] = 'task';
    try {
        (new FscTaskPage())->fosscreen();
    } catch (EfdSent $e) {
        return $e->body;
    }
    return [];
};
$text = static function (array $reply): string {
    return trim(implode('', array_map(static function ($line) {
        return implode('', array_column($line, 0));
    }, $reply['lines'] ?? [])));
};
$put = static function (int $id, string $text) use ($body, $tokens): int {
    return FosScreen::store($id, (array)FosScreen::parse($body($id, $tokens[$id], $text)));
};
$put(1, '<script>alert(1)</script>');
$put(2, 'x');
$t->check('the reader gets the text as it is, in JSON', '<script>alert(1)</script>' === $text($view(1)));
$t->check('a task that is not there has no screen', !isset($view(99)['lines']));
$t->check('a user of the site reads it', isset($view(1, 2, ['task.view', 'host.view'])['lines']));
$t->check('a user of another site does not', !isset($view(2, 2, ['task.view', 'host.view'])['lines']));
$t->check(
    'the page needs the right to view tasks',
    'task.view' === Authorization::resolvePagePermission('task', 'fosscreen', false)
);

// ------------------------------------------- how often, and when it ends

$view(1);
$pdo->exec('UPDATE `taskScreens` SET `tscTime` = `tscTime` - 5');
$t->check('3 seconds while a person looks', 3 === $put(1, 'second'));
$t->check('a post at once after it is answered', 3 === $put(1, 'third'));
$t->check('and is not stored', 'second' === $text($view(1)));
$pdo->exec('UPDATE `taskScreens` SET `tscViewTime` = 0');
$t->check('15 seconds while nobody does', 15 === $put(1, 'x'));
$t->check('an active task has not ended', false === ($view(1)['ended'] ?? null));
$t->check('and the read counts as a look', 0 < (int)$pdo->query('SELECT `tscViewTime` FROM `taskScreens` WHERE `tscTaskID` = 1')->fetchColumn());

// ------------------------------------------------------- the task that ended

$pdo->exec('UPDATE `tasks` SET `taskStateID` = 4 WHERE `taskID` IN (1, 2)');
$pdo->exec('UPDATE `taskScreens` SET `tscViewTime` = 0');
$reply = $view(1, 2, ['task.view', 'host.view']);
$t->check(
    'a user of the site reads the last screen of an ended task',
    'second' === $text($reply) && true === ($reply['ended'] ?? null) && '' !== (string)($reply['text'] ?? '')
);
$t->check('a user of another site does not', !isset($view(2, 2, ['task.view', 'host.view'])['lines']));
$t->check(
    'a read of an ended task is no look',
    [0, 0] === array_map('intval', $pdo->query('SELECT `tscViewTime` FROM `taskScreens` ORDER BY `tscTaskID`')->fetchAll(\PDO::FETCH_COLUMN))
);
$age = static function (int $id, int $days) use ($pdo): void {
    $pdo->exec('UPDATE `taskScreens` SET `tscTime` = ' . (time() - $days * 86400) . " WHERE `tscTaskID` = $id");
};
$age(1, 6);
$age(2, 6);
FosScreen::purge();
$t->check('the screen of an ended task is kept for 6 days', [1, 2] === $stored());
$age(1, 8);
$age(2, 8);
$pdo->exec('UPDATE `tasks` SET `taskStateID` = 3 WHERE `taskID` = 2');
NodeWrites::useForTest(null, true);
FosScreen::purge();
$t->check('a storage node deletes nothing', [1, 2] === $stored());
NodeWrites::useForTest();
FosScreen::purge();
$t->check('after 8 days it is deleted, and an active task keeps its screen', [2] === $stored());

// ------------------------------------------------------------- who may send

$t->check('a task that ended takes no screen', 401 === $post($body(1, $tokens[1])));
$pdo->exec('UPDATE `tasks` SET `taskStateID` = 3');
$pdo->exec('DELETE FROM `taskScreens`');
$t->check('no token: 401', 401 === $post($body(1, null)));
$t->check('a wrong token: 401', 401 === $post($body(1, str_repeat('d', 64))));
$t->check('the token of another computer: 401', 401 === $post($body(1, $tokens[2])));
$t->check('an unknown computer: 401', 401 === $post($body(9, $tokens[1])));
$t->check('a debug task: 409', 409 === $post($body(3, $tokens[3])));
$gz = static function (string $data): string {
    return base64_encode((string)gzencode($data));
};
foreach ([
    '301 rows' => ['rows' => 301],
    '601 columns' => ['cols' => 601],
    '0 rows' => ['rows' => 0],
    'rows as text' => ['rows' => '2'],
    'text that is not base64' => ['screen' => '***'],
    'data that is not gzip' => ['screen' => base64_encode('hello')],
    'a screen over the limit' => ['screen' => str_repeat('A', FosScreen::MAX_BASE64 + 1)],
    'one byte short' => ['screen' => $gz(str_repeat('a', 159))],
    'one byte long' => ['screen' => $gz(str_repeat('a', 161))],
    'small data that becomes 32 MB' => ['screen' => $gz(str_repeat('a', 1 << 25))],
] as $what => $change) {
    $before = memory_get_peak_usage();
    $refused = 422 === $post($body(1, $tokens[1], 'x', $change));
    $t->check("$what: 422", $refused && memory_get_peak_usage() - $before < 1 << 23);
}
$t->check('a refused post stores nothing', [] === $stored());
$t->check('its own token: 200', 200 === $post($body(1, $tokens[1], '<script>alert(1)</script>')) && [1] === $stored());
$t->check('the second computer has a row of its own', 200 === $post($body(2, $tokens[2])) && [1, 2] === $stored());

$t->finish();
