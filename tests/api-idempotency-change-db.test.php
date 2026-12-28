<?php
/**
 * After a committed change, a repeat with the same Idempotency-Key never runs
 * the change again (#4158). The router and the database are the REAL ones.
 *
 * Each route of $routes runs with a failure at each of its writes in turn: at
 * the first write, at the second, until the request has no more. The failure is
 * a statement that the server refuses, or an end of the request with no answer.
 * Then the same request goes again, with no failure. The test compares the
 * checksums of all tables before and after each request, so it needs no
 * knowledge of what a route does:
 *
 *  - The first request changed a table: the repeat changes none. It gets the
 *    stored answer, or a 409 when there was no answer.
 *  - It changed no table, and it was a 5xx or had no answer: the repeat runs.
 *
 * The tables of PDODB::UNWATCHED_TABLES are not compared. They are what a
 * refusal writes too. The part "a refusal" checks that this list is complete.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-idempotency-change-db.test.php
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

use FOG\Db\PDODB;

require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';
require_once __DIR__ . '/lib/api-v2-fixture.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    define('FOG_PKI_DIR', (string)getenv('CFW_PKI'));
    define('FOG_BASE_DIR', (string)getenv('CFW_BASE'));
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api idempotency change: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('a repeat after a failure was not asked for');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-idempotency-change');
$t = new FogChecks();
$iso = cfwIsolate();
mkdir($iso['pki'] . '/secrets', 0700, true);
file_put_contents($iso['pki'] . '/secrets/webhook.key', str_repeat('ab', 32));
$db = cfxBuild();
$pdo = wsafePdo($db);
v2fSeed($pdo);
$one = static function ($sql) use ($pdo) {
    return (string)$pdo->query($sql)->fetchColumn();
};
$endpoint = (int)$one('SELECT MIN(`wepID`) FROM `webhookEndpoints`');

$timing = ['n' => 0, 'ms' => 0.0];
/** Sends one request. */
$send = static function ($uri, $body, $key, array $env = []) use ($db, $iso, &$timing) {
    $answer = null;
    $request = [
        'method' => 'POST',
        'script' => __FILE__,
        'work' => $iso['work'],
        'uri' => $uri,
        'body' => $body,
        'env' => wsafeEnv($db, $env + [
            'CFW_PKI' => $iso['pki'],
            'CFW_BASE' => $iso['base'],
            'FOG_TEST_DSN' => $iso['dsn'],
            'SNAP_PERMS' => '*',
            'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
            'HTTP_IDEMPOTENCY_KEY' => $key,
            'HTTPS' => 'on',
        ]),
    ];
    cfwRun([(static function () use ($request, &$answer) {
        $answer = yield $request;
    })()], 1, $timing);

    return $answer;
};

// The sign-in writes the last use of the token, before the key is read.
$tables = array_diff(
    $pdo->query("SHOW FULL TABLES WHERE `Table_type` = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN),
    PDODB::UNWATCHED_TABLES,
    ['apiTokens']
);
$checksums = 'CHECKSUM TABLE `' . implode('`, `', $tables) . '`';
/** The checksum of each table. */
$state = static function () use ($pdo, $checksums) {
    return $pdo->query($checksums)->fetchAll(\PDO::FETCH_KEY_PAIR);
};
/** The tables that differ. */
$differ = static function (array $was, array $now) {
    return implode(' ', array_map(static function ($name) {
        return substr($name, strpos($name, '.') + 1);
    }, array_keys(array_diff_assoc($now, $was))));
};
$isReplay = static function ($r) {
    return 'true' === ($r['headers']['idempotent-replayed'] ?? '');
};
$isKept = static function ($key) use ($pdo) {
    $row = $pdo->prepare('SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikKey` = ?');
    $row->execute([$key]);

    return 1 === (int)$row->fetchColumn();
};

$noTasks = [
    'DELETE FROM `multicastSessionsAssoc`', 'DELETE FROM `multicastSessions`', 'DELETE FROM `snapinTasks`',
    'DELETE FROM `snapinJobs`', 'DELETE FROM `tasks`',
];
$task = "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskCreateBy`) VALUES (77, 'icc', 1, 1, 4, 'icc')";
$seat = "INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES (1, 'linux', 'icc-seat')";
/*
 * name => the path, the body and the statements that make the state again.
 */
$routes = [
    'a create' => ['/fog/os', '{"name":"icc"}', ["DELETE FROM `os` WHERE `osName` = 'icc'"]],
    'a create on v2' => ['/fog/api/v2/hosts', '{"name":"icc"}', ["DELETE FROM `hosts` WHERE `hostName` = 'icc'"]],
    'a task' => ['/fog/host/1/task', '{"taskTypeID":4}', $noTasks],
    'a task on v1' => ['/fog/api/v1/host/1/task', '{"taskTypeID":4}', $noTasks],
    'a task on v2' => ['/fog/api/v2/hosts/1/tasks', '{"taskTypeId":4}', $noTasks],
    'a cancel on v2' => ['/fog/api/v2/tasks/77/actions/cancel', '', array_merge($noTasks, [$task])],
    'a new secret' => ["/fog/api/v2/webhooks/$endpoint/actions/rotate-secret", '', []],
    'a seat' => ['/fog/host/1/seat/remove', '{"os":"linux"}', ['DELETE FROM `hostAgents`', $seat]],
];
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$prepare = static function (array $sql) use ($pdo) {
    foreach ($sql as $one) {
        $pdo->exec($one);
    }
};

// The first use of a hook event writes its name, so each route runs once.
foreach ($routes as $name => list($uri, $body, $sql)) {
    $prepare($sql);
    $was = $state();
    $r = $send($uri, $body, "icc-first-$name");
    $t->check("$name works and changes something: " . $r['status'] . ' ' . $r['body'], $r['status'] < 300 && '' !== $differ($was, $state()));
}

$seen = ['kept' => 0, 'gone' => 0];
foreach ($routes as $name => list($uri, $body, $sql)) {
    foreach (['a refused statement' => 'icc broken statement', 'an end' => 'EXIT'] as $what => $race) {
        $late = 0;
        for ($skip = 0; $skip < 40; $skip++) {
            $prepare($sql);
            $key = "icc-$name-$what-$skip";
            $label = "$name, $what at write $skip";
            $was = $state();
            $first = $send($uri, $body, $key, [
                'SNAP_RACE_MATCH' => '/^\s*(?:INSERT|REPLACE|UPDATE|DELETE|START|COMMIT)\b/i',
                'SNAP_RACE_SQL' => $race,
                'SNAP_RACE_SKIP' => (string)$skip,
            ]);
            $made = $state();
            $changed = $differ($was, $made);
            $kept = $isKept($key);
            $r = $send($uri, $body, $key);
            $again = $differ($made, $state());
            $got = $first['status'] . ' ' . $first['body'] . ', then ' . $r['status'] . ' ' . $r['body'];
            $failed = 'EXIT' === $race ? '' === $first['body'] : $first['status'] >= 500;
            if ('' !== $changed) {
                $t->check("$label: it changed [$changed], and the repeat changes nothing: [$again] $got", '' === $again && $kept);
                $t->check(
                    "$label: the repeat is the stored answer or a 409: $got",
                    409 === $r['status'] || ($isReplay($r) && $first['body'] === $r['body'] && $first['status'] === $r['status']
                        && ($first['headers']['content-type'] ?? '') === ($r['headers']['content-type'] ?? ''))
                );
                $late += $failed ? 1 : 0;
                $seen['kept'] += $failed ? 1 : 0;
            } elseif ($failed) {
                $t->check("$label: it changed nothing, and the repeat runs: $got", !$kept && !$isReplay($r) && 409 !== $r['status']);
                $seen['gone']++;
            }
            // The request has no more writes to fail at.
            if (!isset($first['headers']['x-snap-raced'])) {
                break;
            }
        }
        $t->check("$name, $what: the loop reached the last write: $skip", $skip > 0 && $skip < 40);
        echo "  $name, $what: $late failures after a change, $skip writes\n";
    }
}
$t->check('some failures came after a change: ' . $seen['kept'], $seen['kept'] > 0);
$t->check('and some before: ' . $seen['gone'], $seen['gone'] > 0);

// ---- Host::createImagePackage() sends its own refusal, with echo and exit. A
// 400 is stored, as every other 400 is: the repeat gets it, also when the task
// that was in the way is gone.
foreach (['/fog/host/1/task', '/fog/api/v1/host/1/task'] as $n => $uri) {
    $prepare(array_merge($noTasks, [str_replace("1, 1, 4, 'icc'", "1, 1, 1, 'icc'", $task)]));
    $first = $send($uri, '{"taskTypeID":1}', "icc-echo-$n");
    $t->check(
        "$uri: the refusal is the one of the host: " . $first['status'] . ' ' . $first['body'],
        400 === $first['status'] && ['error', 'title'] === array_keys((array)json_decode($first['body'], true))
    );
    $prepare($noTasks);
    $r = $send($uri, '{"taskTypeID":1}', "icc-echo-$n");
    $t->check(
        "$uri: the repeat is the same answer: " . $r['status'] . ' ' . $r['body']
            . ' as ' . ($first['headers']['content-type'] ?? '') . ' and ' . ($r['headers']['content-type'] ?? ''),
        $isReplay($r) && 400 === $r['status'] && $first['body'] === $r['body']
            && ($first['headers']['content-type'] ?? '') === ($r['headers']['content-type'] ?? '')
    );
}

// ---- a refusal writes only what PDODB::UNWATCHED_TABLES names, and it leaves
// no key.
$pdo->exec('DELETE FROM `hookEvents`');
foreach (
    [
        ['/fog/host/1/task', '{"taskTypeID":4}', ['SNAP_PERMS' => 'host.view'], 403],
        ['/fog/host/99999/task', '{"taskTypeID":4}', [], 404],
        ['/fog/api/v1/image/99999/verify', '', [], 404],
        ['/fog/api/v2/hosts', '{"name":"icc-no"}', ['SNAP_PERMS' => 'host.view'], 403],
        // A caller with * is not asked for a hidden object.
        ['/fog/image/1/verify', '', ['SNAP_HIDE' => 'image:1', 'SNAP_PERMS' => 'image.view,image.edit'], 403],
    ] as $n => list($uri, $body, $env, $status)
) {
    $was = $state();
    $r = $send($uri, $body, "icc-refused-$n", $env);
    $t->check("$uri is a $status: " . $r['status'] . ' ' . $r['body'], $status === $r['status']);
    $t->check("$uri: the $status writes no other table: [" . $differ($was, $state()) . ']', '' === $differ($was, $state()));
    $t->check("$uri: the $status leaves no key", !$isKept("icc-refused-$n"));
}
$t->finish(' in ' . $timing['n'] . ' requests');
