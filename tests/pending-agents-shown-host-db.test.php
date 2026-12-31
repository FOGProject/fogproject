<?php
/**
 * The Pending Agents page names the host that an approval binds the agent to,
 * and refuses the approval when the request names another host by then (#4507).
 *
 * THE RISK. A request with no host can be bound to one by the agent's next
 * poll. The row showed only the name the caller sent, so an admin who looked
 * at a request with no host could approve it for a host they never saw.
 *
 * A failure that is not a refusal shows the generic text and a reference
 * that the log has, never the text of the database or the signer (#4543).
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

// The REST decision shows no host, and a poll can bind one after its site
// check (#4545). approve() and deny() check the host of the locked row.
$decide = static function ($userID, $id, $method = 'approve') use ($pdo) {
    $got = siteWalkRun(__FILE__, $pdo, $userID, [
        'kind' => 'call', 'class' => \FOG\Agent\Enrollment::class,
        'method' => $method, 'args' => [$id, 'someone'],
    ]);

    return json_decode($got['body'], true);
};
$got = $decide(2, 2);
$t->check(
    'a host out of reach: the answer of the site check, got ' . json_encode($got),
    ['code' => 404, 'error' => 'no such enrollment'] === $got
);
foreach (['a host of the site' => [2, 1], 'the administrator' => [1, 2]] as $who => list($userID, $id)) {
    $got = $decide($userID, $id);
    $t->check(
        "$who: past the check, to the signer, got " . json_encode($got),
        'agent certificate issuance is not configured' === ($got['error'] ?? '')
    );
}

$stateOf = static function ($id) use ($pdo) {
    return $pdo->query('SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = ' . (int)$id)->fetchColumn();
};
$got = $decide(2, 2, 'deny');
$t->check(
    'deny, a host out of reach: the answer of the site check, got ' . json_encode($got),
    ['code' => 404, 'error' => 'no such enrollment'] === $got && 'pending' === $stateOf(2)
);
foreach (['a request with no host' => 3, 'a host of the site' => 1] as $what => $id) {
    $got = $decide(2, $id, 'deny');
    $t->check(
        "deny, $what: denied, got " . json_encode($got),
        ['code' => 0, 'error' => ''] === $got && 'denied' === $stateOf($id)
    );
    $pdo->exec("UPDATE `agentEnrollment` SET `aeState` = 'pending' WHERE `aeID` = $id");
}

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
/**
 * Runs one agent action and reads the log it wrote.
 *
 * @return array status, body, error (the text), log
 */
$act = static function ($method, array $post, array $lists, array $more = []) use ($run) {
    $log = (string)tempnam(sys_get_temp_dir(), 'shownhost-log-');
    $got = $run(1, $method, ['post' => $post, 'lists' => $lists, 'log' => $log] + $more);
    $got['error'] = (string)(json_decode($got['body'], true)['error'] ?? '');
    $got['log'] = (string)file_get_contents($log);
    unlink($log);

    return $got;
};
// Not the text of the API, which names a field of its answer (#4567).
$generic = 'An internal error occurred. Give the reference to your administrator.';
// The generic text, one reference, and a log line with that id and the cause.
$fault = static function ($what, array $got, $cause) use ($t, $generic) {
    $t->check("$what: answers 500 (got {$got['status']})", 500 === $got['status']);
    $t->check("$what: the generic text [{$got['error']}]", false !== strpos($got['error'], $generic));
    $t->check("$what: not the cause", false === strpos($got['body'], $cause));
    // $.notifyFromAPI() shows the reference from these two members.
    $body = (array)json_decode($got['body'], true);
    $one = 'server.internal' === ($body['code'] ?? '')
        && 1 === preg_match('/^urn:fog:request:([0-9a-f]{32})$/', (string)($body['instance'] ?? ''), $m);
    $t->check("$what: a code and a reference " . substr($got['body'], 0, 200), $one);
    $t->check(
        "$what: the log has that id and the cause",
        $one && 1 === preg_match('/FOG API ' . $m[1] . '[^\n]*agent page: [^\n]*' . preg_quote($cause, '/') . '/', $got['log'])
    );
};
// The host the row names gets past the check. This server has no signer, so
// the approval ends there.
$got = $act('pendingAgentsAjax', ['approvepending' => 1], ['pending' => [1], 'hosts' => [1 => 1]]);
$t->check(
    'the page showed the host: past the check, to the signer, got ' . substr($got['body'], 0, 160),
    500 === $got['status'] && false === strpos($got['body'], $plain) && false !== strpos($got['body'], 'agent certificate issuance is not configured')
);
$t->check('no signer: it is logged', 1 === preg_match('/agent page: [^\n]*agent certificate issuance is not configured/', $got['log']));

// A failed statement, and two rows: one reference for both.
$approval = [['approvepending' => 1], ['pending' => [1, 2], 'hosts' => [1 => 1, 2 => 2]]];
// An approval runs in a transaction, so the statement throws its own error.
$got = $act('pendingAgentsAjax', $approval[0], $approval[1], ['fail' => 'FROM `hostAgents`', 'cgi' => true]);
$fault('approve, a failed statement', $got, 'this read fails');
$t->check(
    'approve, a failed statement: both rows are named, by the computer',
    0 === strpos($got['error'], '0 decided, 2 not: says-it-is-pc9: ') && 2 === substr_count($got['error'], 'says-it-is-pc9: ')
);
$t->check('a failed approval leaves the request', 'pending' === $state());

// A refusal keeps its text and its status, and needs no reference.
$pdo->exec("UPDATE `agentEnrollment` SET `aeState` = 'denied' WHERE `aeID` = 1");
$got = $act('pendingAgentsAjax', ['deny' => 1], ['pending' => [1]]);
$t->check(
    "deny, a refusal: 400 with its text (got {$got['status']} {$got['error']})",
    400 === $got['status']
    && '0 decided, 1 not: says-it-is-pc9: This request no longer waits. Load the page again.' === $got['error']
);

// The token actions of the same page.
$token = ['tokenName' => 't', 'tokenUses' => 1, 'tokenExpires' => '2099-01-01T00:00'];
$got = $act('createAgentTokenAjax', $token, [], ['fail' => 'INTO `agentEnrollToken`']);
$fault('token create, a failed statement', $got, 'could not store the token');
$got = $act('createAgentTokenAjax', ['tokenName' => ''] + $token, []);
$t->check(
    "token create, a refusal keeps its text (got {$got['status']} {$got['error']})",
    400 === $got['status'] && 'name is required, at most 191 characters' === $got['error']
);
$got = $act('deleteAgentTokensAjax', ['x' => 1], ['tokens' => [77]]);
$t->check(
    "token revoke, a refusal keeps its text (got {$got['status']} {$got['error']})",
    400 === $got['status'] && '77: no such token' === $got['error']
);

$t->finish();
