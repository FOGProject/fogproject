<?php
/**
 * service/content.php serves a snapin to the token of its snapin task
 * (ADR 0046, step 5a).
 *
 * Drives the real FOG\Net\ContentEndpoint with a fake database (rows chosen by
 * the table in the SQL and the bound values), a temp snapin store, and seams
 * for the secret, the task marking and the send. It checks:
 *
 *  - 200: a good token marks the task once, then sends the one confined,
 *    absolute path once; the body is empty, as a ContentSender answer is;
 *  - 401: a token for task A sent with task=B, a token of host 1 replayed on
 *    host 2's task, an image task token or a transfer token sent with
 *    kind=snapin, a snapin token with no kind, a closed task, a task with no
 *    job row, a node with no secret, a database that answers nothing, task
 *    ids of the wrong shape, an upper-case token;
 *  - 401 also when no node of the snapin's groups is local: no key checks the
 *    token, and a 503 first would be a task id oracle;
 *  - 503 (after a key verified the token): a missing file, a file name
 *    of `../../etc/passwd`, a symlink that leaves the snapin root;
 *  - 404: kind=SNAPIN (case) and any other kind;
 *  - 503 also when the open fails, and then nothing is marked (open, mark,
 *    send is the order);
 *  - 500: the send seam fails after the marking, with one log line; a good
 *    send logs none.
 *
 * Needs no database.
 *
 * Usage: php tests/content-endpoint-snapin.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('content-endpoint-snapin');

use FOG\Agent\Snapins;
use FOG\Net\ContentEndpoint;

$t = new FogChecks();

// A unique root from tempnam(): turn the file it made into the directory.
$base = (string)tempnam(sys_get_temp_dir(), 'content-snapin-');
unlink($base);
mkdir($base, 0777, true);
$snaps = $base . '/snaps';
$outside = $base . '/outside';
mkdir($snaps, 0777, true);
mkdir($outside, 0777, true);
file_put_contents($snaps . '/ok.exe', 'SNAPIN-BYTES');
file_put_contents($outside . '/secret.txt', 'NOT A SNAPIN');
symlink($outside . '/secret.txt', $snaps . '/link.exe');
register_shutdown_function(function () use ($base, $snaps, $outside) {
    @unlink($snaps . '/link.exe');
    @unlink($snaps . '/ok.exe');
    @unlink($outside . '/secret.txt');
    @rmdir($snaps);
    @rmdir($outside);
    @rmdir($base);
});

$secret = bin2hex(random_bytes(32));
$open = [0, 1, 3];
$closed = 4;
$tables = [
    // task => job, snapin, state; the job joins to the host.
    'tasks' => [
        7 => ['stID' => 7, 'stJobID' => 70, 'stSnapinID' => 2, 'stState' => 1, 'sjHostID' => 1],
        8 => ['stID' => 8, 'stJobID' => 71, 'stSnapinID' => 2, 'stState' => 3, 'sjHostID' => 1],
        9 => ['stID' => 9, 'stJobID' => 72, 'stSnapinID' => 2, 'stState' => 1, 'sjHostID' => 2],
        10 => ['stID' => 10, 'stJobID' => 73, 'stSnapinID' => 2, 'stState' => $closed, 'sjHostID' => 1],
        11 => ['stID' => 11, 'stJobID' => 74, 'stSnapinID' => 3, 'stState' => 1, 'sjHostID' => 1],
        12 => ['stID' => 12, 'stJobID' => 75, 'stSnapinID' => 4, 'stState' => 1, 'sjHostID' => 1],
        16 => ['stID' => 16, 'stJobID' => 78, 'stSnapinID' => 7, 'stState' => 1, 'sjHostID' => 1],
        13 => ['stID' => 13, 'stJobID' => 76, 'stSnapinID' => 5, 'stState' => 1, 'sjHostID' => 1],
        14 => ['stID' => 14, 'stJobID' => 77, 'stSnapinID' => 6, 'stState' => 1, 'sjHostID' => 1],
        // A task with no job row: the join answers nothing for it.
    ],
    'snapins' => [
        2 => ['sFilePath' => 'ok.exe'],
        3 => ['sFilePath' => '../../etc/passwd'],
        4 => ['sFilePath' => 'link.exe'],
        5 => ['sFilePath' => 'missing.exe'],
        // Stored with a path in front: only the file name is read.
        6 => ['sFilePath' => '/opt/fog/snapins/ok.exe'],
        7 => ['sFilePath' => 'ok.exe'],
    ],
    // snapin => groups. Snapin 6 is in group 9, which has no local node.
    'groups' => [2 => [1], 3 => [1], 4 => [1], 5 => [1], 6 => [9], 7 => [10]],
    'nodes' => [
        ['ngmID' => 5, 'ngmGroupID' => 1, 'ngmHostname' => '192.0.2.50', 'ngmSnapinPath' => '/nowhere'],
        ['ngmID' => 6, 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.5', 'ngmSnapinPath' => $snaps],
        // A local node with no snapin path: realpath('') is the working directory.
        ['ngmID' => 8, 'ngmGroupID' => 10, 'ngmHostname' => '10.0.0.5', 'ngmSnapinPath' => ''],
        ['ngmID' => 7, 'ngmGroupID' => 9, 'ngmHostname' => '192.0.2.51', 'ngmSnapinPath' => $snaps],
    ],
];

$imageToken = bin2hex(random_bytes(32));
$transferToken = bin2hex(random_bytes(32));
// An image task token and a transfer token that the OLD paths accept. Sent with
// kind=snapin they must still be refused.
$tables['imageTask'] = ['taskID' => 1, 'taskImageID' => 10, 'taskNFSMemberID' => 6, 'taskReadTokenHash' => hash('sha256', $imageToken)];
$tables['transfer'] = ['ctID' => 1, 'ctTokenHash' => hash('sha256', $transferToken), 'ctImageID' => 10, 'ctGeneration' => 1, 'ctNodeID' => 6, 'ctAPITokenID' => 77, 'ctExpires' => '2026-12-15 11:00:00'];

$events = [];
$marked = [];
$sent = [];
/**
 * Whether the open and the send seams succeed; a test flips them.
 */
class SnapinSeamResults
{
    /** @var bool */
    public $open = true;
    /** @var bool */
    public $send = true;
}
$seam = new SnapinSeamResults();
$logged = [];
$io = [
    'readPool' => static function (): string {
        throw new \RuntimeException('Snapin requests must never resolve an image pool');
    },
    'rows' => function (string $sql, array $binds) use (&$tables): array {
        FogFakeDb::assertBindable($sql, $binds);
        if (false !== strpos($sql, 'FROM `tasks`')) {
            return $tables['imageTask']['taskReadTokenHash'] === $binds[':hash'] ? [$tables['imageTask']] : [];
        }
        if (false !== strpos($sql, 'FROM `contentTransfers`')) {
            return $tables['transfer']['ctTokenHash'] === $binds[':hash'] ? [$tables['transfer']] : [];
        }
        if (false !== strpos($sql, 'FROM `snapinTasks`')) {
            $r = $tables['tasks'][$binds[':id']] ?? null;
            return $r ? [$r] : [];
        }
        if (false !== strpos($sql, 'FROM `snapins`')) {
            $r = $tables['snapins'][$binds[':id']] ?? null;
            return $r ? [$r] : [];
        }
        if (false !== strpos($sql, 'FROM `snapinGroupAssoc`')) {
            $out = [];
            foreach ($tables['groups'][$binds[':id']] ?? [] as $g) {
                $out[] = ['sgaStorageGroupID' => $g];
            }
            return $out;
        }
        if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
            $out = [];
            foreach ($tables['nodes'] as $n) {
                if (in_array($n['ngmGroupID'], array_values($binds), true)) {
                    $out[] = $n;
                }
            }
            return $out;
        }
        // The task, node and transfer paths of the old kinds: nothing.
        return [];
    },
    'isLocal' => function (string $host): bool {
        return '10.0.0.5' === $host;
    },
    'liveStates' => function (): array {
        return [0, 1, 2, 3];
    },
    'storageNow' => function (): string {
        return '2026-12-15 10:00:00';
    },
    'transferAllowed' => function (int $a, int $i): bool {
        return true;
    },
    'snapinStates' => function () use ($open): array {
        return $open;
    },
    'snapinSecret' => function () use ($secret): string {
        return $secret;
    },
    // The handle is the path itself: the seam stands in for fopen().
    'openSnapin' => function (string $path) use (&$events, $seam) {
        $events[] = 'open';
        return $seam->open ? $path : false;
    },
    'markSnapin' => function (int $hostID, int $taskID) use (&$marked, &$events): void {
        $events[] = 'mark';
        $marked[] = [$hostID, $taskID];
    },
    'sendSnapin' => function ($fh, string $path) use (&$sent, $seam, &$events): bool {
        $events[] = 'send';
        $sent[] = $path;
        return $seam->send;
    },
    'log' => function (string $line) use (&$logged): void {
        $logged[] = $line;
    },
];

$tok = function (int $task, int $host, int $snapin) use ($secret): string {
    return Snapins::contentToken($task, $host, $snapin, $secret);
};
$ask = function (?string $auth, array $q, array $over = []) use ($io, &$marked, &$sent, &$logged, &$events) {
    $events = [];
    $marked = [];
    $sent = [];
    $logged = [];
    return ContentEndpoint::handle($auth, $q, $over + $io);
};
$snapinQ = function ($task) {
    return ['kind' => 'snapin', 'task' => (string)$task];
};
$refused = function (array $r, int $status) use (&$marked, &$sent): bool {
    return $status === $r['status'] && [] === $marked && [] === $sent;
};

// 200: marks once, then sends the confined absolute path once.
$r = $ask($tok(7, 1, 2), $snapinQ(7));
$t->check(
    '200: a good token, empty body (content.php emits nothing more)',
    200 === $r['status'] && '' === $r['type'] && '' === $r['body']
);
$t->check('the task is marked in progress once, with its host and id', [[1, 7]] === $marked);
$t->check(
    'the confined absolute path is sent once',
    [realpath($snaps . '/ok.exe')] === $sent
);
$t->check('a successful send logs nothing', [] === $logged);
$t->check('the file opens, then the task is marked, then the file is sent', ['open', 'mark', 'send'] === $events);
$r = $ask($tok(8, 1, 2), $snapinQ(8));
$t->check('200: a task in progress is still open', 200 === $r['status'] && [[1, 8]] === $marked);
$r = $ask($tok(14, 1, 6), $snapinQ(14), []);
// No key of this machine can verify the token, so the answer is the uniform
// 401 and not a 503 that tells a caller without a token which task ids are
// open (#2998).
$t->check('401: the snapin\'s group has no local node (no 503 before a token is verified)', $refused($r, 401));
$r = $ask(str_repeat('f', 64), $snapinQ(14), []);
$t->check('401: a wrong token and no local node: the same answer', $refused($r, 401));

// Who asks.
$r = $ask($tok(7, 1, 2), $snapinQ(8));
$t->check('401: a token for task A sent with task=B', $refused($r, 401));
$r = $ask($tok(7, 1, 2), $snapinQ(9));
$t->check('401: host 1\'s token replayed on host 2\'s task', $refused($r, 401));
$r = $ask($tok(9, 1, 2), $snapinQ(9));
$t->check('401: a token minted with the wrong host for the task', $refused($r, 401));
$r = $ask($imageToken, $snapinQ(7));
$t->check('401: an image task token sent with kind=snapin', $refused($r, 401));
$r = $ask($transferToken, $snapinQ(7));
$t->check('401: a transfer token sent with kind=snapin', $refused($r, 401));
$r = $ask($imageToken, ['op' => 'manifest', 'imageid' => '10']);
$t->check('control: the old path does not answer 401 to the image task token (the fake works)', 401 !== $r['status']);
$r = $ask(bin2hex(random_bytes(32)), $snapinQ(7));
$t->check('401: an unknown token', $refused($r, 401));
$r = $ask($tok(7, 1, 2), ['task' => '7']);
$t->check('401: a snapin token with no kind falls to the old paths', $refused($r, 401));
$r = $ask($tok(7, 1, 2), ['op' => 'manifest', 'imageid' => '1', 'kind' => '']);
$t->check('401: a snapin token with an empty kind falls to the old paths', $refused($r, 401));
$r = $ask(null, $snapinQ(7));
$t->check('401: no token', $refused($r, 401));
$r = $ask(strtoupper($tok(7, 1, 2)), $snapinQ(7));
$t->check('401: an upper-case token', $refused($r, 401));
$r = $ask(substr($tok(7, 1, 2), 0, 63), $snapinQ(7));
$t->check('401: a token of the wrong length', $refused($r, 401));

// Canceled between the read of the task and the mark (#3447).
$r = $ask($tok(7, 1, 2), $snapinQ(7), ['markSnapin' => function (int $hostID, int $taskID): bool {
    return false;
}]);
$t->check('401: a task that ended while the file opened is not sent', $refused($r, 401));

// Two at once, and errors.
$r = $ask($tok(10, 1, 2), $snapinQ(10));
$t->check('401: a closed task', $refused($r, 401));
$r = $ask($tok(15, 1, 2), $snapinQ(15));
$t->check('401: a task with no job row or no row at all', $refused($r, 401));
$r = $ask($tok(7, 1, 2), $snapinQ(7), ['rows' => function (string $s, array $b): array {
    return [];
}]);
$t->check('401: the database answers nothing (fails closed)', $refused($r, 401));
$r = $ask($tok(7, 1, 2), $snapinQ(7), ['snapinSecret' => function (): string {
    return '';
}]);
$t->check('401: no secret on the node', $refused($r, 401));
$r = $ask(Snapins::contentToken(7, 1, 2, ''), $snapinQ(7), ['snapinSecret' => function (): string {
    return '';
}]);
$t->check('401: no secret, even for a token signed with the empty key', $refused($r, 401));

// Edge: the task id.
foreach (['0x1', '-1', '12345678901', '', ' 7', '7 ', '7.0'] as $bad) {
    $r = $ask($tok(7, 1, 2), ['kind' => 'snapin', 'task' => $bad]);
    $t->check('401: task=' . var_export($bad, true), $refused($r, 401));
}
$r = $ask($tok(7, 1, 2), ['kind' => 'snapin']);
$t->check('401: no task at all', $refused($r, 401));

// 503: the file.
$r = $ask($tok(11, 1, 3), $snapinQ(11));
$t->check('503: a file name of ../../etc/passwd (only its basename is read)', $refused($r, 503));
$r = $ask($tok(12, 1, 4), $snapinQ(12));
$t->check('503: a symlink that leaves the snapin root', $refused($r, 503));
$r = $ask($tok(13, 1, 5), $snapinQ(13));
$t->check('503: a file that is not there', $refused($r, 503));

$r = $ask($tok(16, 1, 7), $snapinQ(16));
$t->check('503: a local node with an empty snapin path', $refused($r, 503));

// 404.
$r = $ask($tok(7, 1, 2), ['kind' => 'SNAPIN', 'task' => '7']);
$t->check('404: kind=SNAPIN (case)', $refused($r, 404));
$r = $ask($tok(7, 1, 2), ['kind' => 'image', 'task' => '7']);
$t->check('404: any other kind', $refused($r, 404));

// 500: the send fails after the marking.
$seam->send = false;
$r = $ask($tok(7, 1, 2), $snapinQ(7));
$t->check('500: the send seam fails', 500 === $r['status'] && [[1, 7]] === $marked);
$t->check(
    'a failed send logs exactly one line, naming the snapin task',
    1 === count($logged) && false !== strpos($logged[0], 'snapin task 7')
);
$seam->send = true;

// 503: the file cannot be opened, and nothing is marked.
$seam->open = false;
$r = $ask($tok(7, 1, 2), $snapinQ(7));
$t->check('503: the open fails; nothing is marked or sent', $refused($r, 503) && ['open'] === $events);
$t->check('a failed open logs nothing here', [] === $logged);
$seam->open = true;

// The old kinds are unchanged: an absent kind still answers 401 for no token.
$r = $ask(null, ['op' => 'manifest', 'imageid' => '10']);
$t->check('an absent kind keeps the old paths (no token is 401)', 401 === $r['status']);

$t->finish();
