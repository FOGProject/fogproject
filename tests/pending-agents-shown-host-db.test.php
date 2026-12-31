<?php
/**
 * The Pending Agents page names the host that an approval binds the agent to,
 * and refuses the approval when the request names another host by then (#4507).
 *
 * THE RISK. A request with no host can be bound to one by the agent's next
 * poll. The row showed only the name the caller sent, so an admin who looked
 * at a request with no host could approve it for a host they never saw.
 *
 * Needs FOG_TEST_DSN. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/pending-agents-shown-host-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP pending agents shown host: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/site-walk.php';
siteWalkChild();

$pdo = efdBoot('shownhost');
$t = new FogChecks();
siteWalkSeed($pdo);
$pdo->exec("UPDATE `agentEnrollment` SET `aeHostname` = 'says-it-is-pc9'");
// Request 3 has no host, and a MAC of north-1, so the person of the north sees it.
$pdo->exec("UPDATE `agentEnrollment` SET `aeIdentity` = '{\"macs\":[\"02:00:00:00:00:04\"]}' WHERE `aeID` = 3");
$run = static function ($userID, $method, array $more = []) use ($pdo) {
    return siteWalkRun(__FILE__, $pdo, $userID, ['kind' => 'page', 'class' => HostManagement::class, 'method' => $method] + $more);
};
$names = static function ($userID) use ($run) {
    $rows = json_decode($run($userID, 'getPendingAgentList')['body'], true)['data'] ?? [];

    return array_column($rows, 'hostName', 'id');
};
$got = $names(1);
ksort($got);
$t->check('the list names the bound host of each row, got ' . json_encode($got), [1 => 'north-1', 2 => 'south-1', 3 => ''] === $got);
$got = $names(2);
ksort($got);
$t->check('a person of one site gets no name of the other, got ' . json_encode($got), [1 => 'north-1', 3 => ''] === $got);
$got = $run(1, 'getPendingAgentList', []);
$t->check('the reported name stays in the row', false !== strpos($got['body'], 'says-it-is-pc9'));
$route = siteWalkRun(__FILE__, $pdo, 1, ['kind' => 'route', 'method' => 'agentEnrollments', 'args' => []]);
$t->check('the REST answer has no new field', false === strpos($route['body'], 'hostName') && 3 === count((array)$route['ids']));

$approve = static function (array $lists) use ($run) {
    return $run(1, 'pendingAgentsAjax', ['post' => ['approvepending' => 1], 'lists' => $lists]);
};
$state = static function () use ($pdo) {
    return $pdo->query('SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = 1')->fetchColumn();
};
$plain = 'This request names another host now. Load the page again and check it.';
// Row 1 names host 1. The page showed no host, another host, or sent nothing.
foreach (['no host' => ['hosts' => [1 => 0]], 'another host' => ['hosts' => [1 => 3]], 'nothing' => []] as $what => $hosts) {
    $got = $approve(['pending' => [1]] + $hosts);
    $t->check(
        "the page showed $what: refused, got {$got['status']} " . substr($got['body'], 0, 160),
        400 === $got['status'] && false !== strpos($got['body'], $plain)
    );
    $t->check("the page showed $what: the request still waits", 'pending' === $state());
}
// The host the row names gets past the check. This server has no signer, so
// the approval ends there.
$got = $approve(['pending' => [1], 'hosts' => [1 => 1]]);
$t->check(
    'the page showed the host: past the check, to the signer, got ' . substr($got['body'], 0, 160),
    500 === $got['status'] && false === strpos($got['body'], $plain) && false !== strpos($got['body'], 'agent certificate issuance is not configured')
);

$t->finish();
