<?php
/**
 * Redeliver selected: Endpoints::redeliverMany() on a real database.
 *
 * The webhook deliveries grid selects rows and posts them in one request
 * (grid consistency plan, rule R2). This pins what that request may touch:
 *
 *   - every selected delivery of the named endpoint goes back to pending with
 *     no attempts, and the count comes back;
 *   - a crafted id that belongs to ANOTHER endpoint answers 404 and changes
 *     nothing at all (the rows of the selection that were fine stay as they
 *     were), the same as an id that does not exist;
 *   - one delivery that is still pending answers 409 and changes nothing;
 *   - an empty list answers 404;
 *   - a caller who does not own the endpoint answers 404 and changes nothing;
 *   - the page sub reads remitems[] and the webhookid of the open log.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_webhook_redeliver_<pid>, one per run (#2532).
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/webhook-redeliver-many-db.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP webhook redeliver many: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

use FOG\Base\FOGBase;
use FOG\Items\User;
use FOG\Exception\WebhookProblem;
use FOG\Webhook\Endpoints;

FogTestHarness::boot('webhook-redeliver-many-db');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED);

$db = 'fog_webhook_redeliver_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$user = false === $user ? 'root' : $user;
$pass = false === $pass ? '' : $pass;
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
register_shutdown_function(static function () use ($admin, $db) {
    try {
        $admin->exec("DROP DATABASE IF EXISTS `$db`");
    } catch (\Throwable $e) {
        fwrite(STDERR, 'cannot drop ' . $db . ': ' . $e->getMessage() . "\n");
    }
});
$pdo = new \PDO(
    directoryTestDsn($db),
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table) {
    $pdo->exec(portableCreate($pdo, $table['create']));
}
$pdo->exec("SET SESSION sql_mode=''");
directoryTestBindPdodb($pdo);

$t = new FogChecks();

// Two accounts. User 1 holds `*` and sees every endpoint. User 2 holds only
// webhook.edit and owns endpoint B, so it sees B and nothing else.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'admin', 'x'), (2, 'owner', 'x')");
$pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1), (2, 2)");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*'), (2, 'webhook.view'), (2, 'webhook.edit')");
$ep = $pdo->prepare(
    'INSERT INTO `webhookEndpoints` (`wepOwnerID`, `wepName`, `wepURL`, `wepEvents`, `wepSecretHash`, `wepSecretEnc`) '
    . "VALUES (?, ?, 'https://ok.example/hook', '[]', '" . str_repeat('a', 64) . "', 'x')"
);
$ep->execute([1, 'A']);
$endA = (int)$pdo->lastInsertId();
$ep->execute([2, 'B']);
$endB = (int)$pdo->lastInsertId();

$ev = $pdo->prepare("INSERT INTO `webhookEvents` (`wevUuid`, `wevTaskID`, `wevWireName`, `wevPayload`, `wevFannedOut`) VALUES (?, ?, 'task.failed', '{}', 1)");
$dl = $pdo->prepare("INSERT INTO `webhookDeliveries` (`wdlEventID`, `wdlEndpointID`, `wdlState`, `wdlAttempts`, `wdlNextAttempt`) VALUES (?, ?, ?, ?, '2020-01-01 00:00:00')");
$n = 0;
$make = static function ($endpoint, $state, $attempts) use ($ev, $dl, $pdo, &$n) {
    ++$n;
    $ev->execute([sprintf('00000000-0000-4000-8000-%012d', $n), 1000 + $n]);
    $dl->execute([(int)$pdo->lastInsertId(), $endpoint, $state, $attempts]);

    return (int)$pdo->lastInsertId();
};
$state = static function ($id) use ($pdo) {
    $row = $pdo->query('SELECT `wdlState`, `wdlAttempts` FROM `webhookDeliveries` WHERE `wdlID` = ' . (int)$id)
        ->fetch(\PDO::FETCH_NUM);

    return [(string)$row[0], (int)$row[1]];
};
$as = static function ($uid) {
    // The signed-in user is a protected static of the base class.
    $prop = new \ReflectionProperty(FOGBase::class, 'FOGUser');
    $prop->setAccessible(true);
    $prop->setValue(null, new User($uid));
};
/**
 * Runs redeliverMany() and returns the status of the refusal, or 0.
 *
 * @param int[] $ids      The delivery ids.
 * @param int   $endpoint The endpoint id.
 *
 * @return int[] [status, count]
 */
$run = static function (array $ids, $endpoint) {
    try {
        return [0, Endpoints::redeliverMany($ids, $endpoint)];
    } catch (WebhookProblem $e) {
        return [(int)$e->status, 0];
    }
};

$as(1);
$t->check('the unrestricted caller is bound', 1 === Endpoints::callerID() && Endpoints::seesAll());

// ---- every id of the endpoint goes back to pending ------------------------
$a1 = $make($endA, 'dead', 6);
$a2 = $make($endA, 'delivered', 1);
list($status, $count) = $run([$a1, $a2], $endA);
$t->check('two deliveries of the endpoint are queued again, and the count is 2', 0 === $status && 2 === $count);
$t->check('both are pending with no attempts', ['pending', 0] === $state($a1) && ['pending', 0] === $state($a2));
$due = $pdo->query('SELECT COUNT(*) FROM `webhookDeliveries` WHERE `wdlID` IN (' . $a1 . ',' . $a2 . ") AND `wdlNextAttempt` > '2020-01-01 00:00:00'")->fetchColumn();
$t->check('and both are due now, not at their old time', 2 === (int)$due);

// ---- a crafted id of another endpoint: 404, nothing changes ---------------
$a3 = $make($endA, 'dead', 6);
$b1 = $make($endB, 'dead', 6);
list($status) = $run([$a3, $b1], $endA);
$t->check('a delivery of another endpoint answers 404', 404 === $status);
$t->check('and the good id of the same request is kept as it was', ['dead', 6] === $state($a3));
$t->check('and the other endpoint\'s delivery is kept as it was', ['dead', 6] === $state($b1));

// ---- an id that does not exist: 404 ---------------------------------------
list($status) = $run([$a3, 99999], $endA);
$t->check('an id that does not exist answers 404 as well, and changes nothing', 404 === $status && ['dead', 6] === $state($a3));

// ---- a pending delivery: 409, nothing changes -----------------------------
$p1 = $make($endA, 'pending', 0);
list($status) = $run([$a3, $p1], $endA);
$t->check('a delivery that is still pending answers 409', 409 === $status);
$t->check('and the dead one of the same request is kept as it was', ['dead', 6] === $state($a3));

// ---- empty and junk lists -------------------------------------------------
list($status) = $run([], $endA);
$t->check('an empty list answers 404', 404 === $status);
list($status) = $run([0, -3], $endA);
$t->check('ids that are not positive count as an empty list', 404 === $status);
list($status, $count) = $run([$a3, $a3], $endA);
$t->check('an id sent twice is queued once', 0 === $status && 1 === $count);

// ---- a caller who does not own the endpoint --------------------------------
$a4 = $make($endA, 'dead', 6);
$b2 = $make($endB, 'dead', 6);
$as(2);
$t->check('the owner of B does not see every endpoint', !Endpoints::seesAll() && 2 === Endpoints::callerID());
list($status) = $run([$a4], $endA);
$t->check('a caller who does not own the endpoint answers 404', 404 === $status);
$t->check('and the delivery is kept as it was', ['dead', 6] === $state($a4));
list($status) = $run([$a4, $b2], $endB);
$t->check('a crafted id of A in a request for the owner\'s own endpoint answers 404', 404 === $status);
$t->check('and the owner\'s own delivery is kept as it was', ['dead', 6] === $state($b2));
list($status, $count) = $run([$b2], $endB);
$t->check('the owner redelivers their own endpoint\'s delivery', 0 === $status && 1 === $count && ['pending', 0] === $state($b2));

// ---- a plugin hides one delivery of the owner's endpoint -------------------
$b3 = $make($endB, 'dead', 6);
$b4 = $make($endB, 'dead', 6);
$hidden = $b4;
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register('OBJECT_SCOPE_CHECK', static function ($arguments) use (&$hidden) {
    if ('webhookdelivery' === $arguments['node'] && $hidden === (int)$arguments['id']) {
        $arguments['allowed'] = false;
    }
});
list($status) = $run([$b3, $b4], $endB);
$t->check("a batch with one hidden delivery answers 404 (got $status)", 404 === $status);
$t->check(
    'and nothing is queued: ' . json_encode([$state($b3), $state($b4)]),
    ['dead', 6] === $state($b3) && ['dead', 6] === $state($b4)
);
list($status, $count) = $run([$b3], $endB);
$t->check('the delivery beside it is queued', 0 === $status && 1 === $count && ['pending', 0] === $state($b3));
$as(1);
list($status, $count) = $run([$b4], $endB);
$t->check('full access queues the hidden one', 0 === $status && 1 === $count && ['pending', 0] === $state($b4));

// ---- the page sub ---------------------------------------------------------
$page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/WebhookManagement.php');
preg_match('/function webhookredeliverPost\(\).*?\n    \}\n/s', $page, $m);
$body = $m[0] ?? '';
$t->check(
    'the page sub requires webhook.edit, reads remitems[] and the webhookid of the open log',
    false !== strpos($body, "_webhookRequire('webhook.edit')")
    && false !== strpos($body, 'self::postedRemItems()')
    && false !== strpos($body, 'Endpoints::redeliverMany($many, self::_webhookID())')
);
$t->check(
    'and the single deliveryid form is still accepted',
    false !== strpos($body, "'deliveryid'") && false !== strpos($body, 'Endpoints::redeliver(')
);

$t->finish();
