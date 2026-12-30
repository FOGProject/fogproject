<?php
/**
 * The main server's store of marked shares, and the node report operation
 * `shares` (#3818, ADR 0068).
 *
 * Runs the real NodeReportEndpoint::handle() and FOG\Net\NodeShares against a
 * scratch database with signed requests, and checks that:
 *  - a node replaces the rows of its own machine only, stored under the lowest
 *    record of its key; a report for another node is refused;
 *  - 0 and 100 shares are taken, 101 and every wrong form are refused, and a
 *    refused report changes nothing;
 *  - a wish waits until the state is reached, the rev differs or the node
 *    reports its failure; "on" ends after 24 hours and "off" does not;
 *  - each row has the records of its machine, and a wish needs the same ones;
 *  - a pending key gets no wish, and a statement that fails gives no wish and
 *    keeps the old rows;
 *  - the worker and the store work together, on a node and on the main server;
 *  - the schema step can run twice, the rows go with the node, and no view
 *    gives a node this table.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_shares_<pid>.
 *
 * Usage: php tests/node-shares-store-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node shares store DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';
require __DIR__ . '/lib/fake-fog-share.php';

use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Net\NodeShares;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeShareWorker;
use FOG\Service\NodeWrites;

$pdo = nodeReportRigOpen('shares');
$pdo->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();
$fake = new FakeFogShare();
$dir = $fake->dir;

const NSS_PATH = '/fog/service/nodereport.php';
$GLOBALS['clock'] = 1800000000;

// Node 1 has key A and node 2 key B. Nodes 3 and 7 are one machine, key C.
// Nodes 5 and 6 have no key.
foreach ([1, 2, 3, 5, 6, 7] as $id) {
    nodeReportRigNode($pdo, $id, 1, 1 === $id, '10.254.0.' . $id);
}
$keys = [];
foreach (['A' => [1], 'B' => [2], 'C' => [3, 7]] as $who => $ids) {
    $keys[$who] = nodeReportRigKey($dir, $who . '.key');
    NodeIdentity::enroll($ids, $keys[$who][1]);
}

/**
 * Sends one operation; returns its result, or the HTTP code as the error.
 */
function nssSend(array $key, array $op, ?array $nodeIDs = null): array
{
    $now = ++$GLOBALS['clock'];
    $doc = ['ops' => [$op]] + (null === $nodeIDs ? [] : ['nodeIDs' => $nodeIDs]);
    list($headers, $body) = nodeReportRigRequest($key[0], $key[2], NSS_PATH, $doc, $now);
    list($code, $out) = NodeReportEndpoint::handle($headers, 'POST', NSS_PATH, $body, $now);
    return 200 === $code ? $out['results'][0] : ['ok' => false, 'error' => 'HTTP ' . $code];
}
/**
 * The rows as "node name state wanted message", in order.
 */
function nssRows(\PDO $pdo): array
{
    return $pdo->query(
        "SELECT CONCAT_WS(' ', `nshNodeID`, `nshName`, `nshState`, IFNULL(`nshWanted`, '-'), IFNULL(`nshMessage`, '-'))"
        . ' FROM `nodeShares` ORDER BY `nshNodeID`, `nshName`'
    )->fetchAll(\PDO::FETCH_COLUMN);
}
/**
 * One share of an operation.
 */
function nssShare(string $name, string $rev = 'a', array $more = []): array
{
    $share = FakeFogShare::share($name, $rev, $more);
    unset($share['marked']);
    return $share;
}

$rev = FakeFogShare::rev('a');
$report = static function (string $who, array $shares) use ($keys): array {
    return nssSend($keys[$who], ['op' => 'shares', 'shares' => $shares]);
};
$wish = static function (string $want, int $node = 1, string $name = 'docs', string $digit = 'a'): ?string {
    return NodeShares::wish($node, $name, FakeFogShare::rev($digit), $want, 'jane', NodeShares::machineOf([$node]));
};
$age = static function (int $hours) use ($pdo): void {
    $pdo->exec("UPDATE `nodeShares` SET `nshWantedTime` = NOW() - INTERVAL $hours HOUR");
};
$clear = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM `nodeShares`');
};

// ---- who the rows belong to ---------------------------------------------------
$r = $report('A', []);
$t->check('an empty list is taken: ' . json_encode($r), true === $r['ok'] && [] === $r['wishes'] && [] === nssRows($pdo));
$r = $report('A', [nssShare('docs')]);
$t->check('a list is taken, with no wish: ' . json_encode($r), true === $r['ok'] && [] === $r['wishes']);
$row = $pdo->query('SELECT * FROM `nodeShares`')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the row holds what the node sent: ' . json_encode($row),
    ['1', 'docs', 'smb', 'read-only', '/srv/docs', 'off', $rev] === [
        (string)$row['nshNodeID'], $row['nshName'], $row['nshKind'], $row['nshAccess'],
        $row['nshPath'], $row['nshState'], $row['nshRev']
    ] && ['users' => ['jane', '@staff', 'CORP\Domain Users'], 'guest' => false, 'networks' => ['10.0.5.0/24']] === json_decode($row['nshWho'], true)
);
$report('B', [nssShare('music', 'b')]);
$report('C', [nssShare('video', 'c')]);
$t->check(
    'a machine with two records has its rows under the lowest one: ' . json_encode(nssRows($pdo)),
    ['1 docs off - -', '2 music off - -', '3 video off - -'] === nssRows($pdo)
);
$pdo->exec("INSERT INTO `nodeShares` (`nshNodeID`, `nshName`, `nshRev`) VALUES (7, 'old', '$rev')");
nssSend($keys['C'], ['op' => 'shares', 'shares' => [nssShare('video', 'c')]], [7]);
$t->check(
    'also when the request names the other record only, and the rows of that one go',
    ['1 docs off - -', '2 music off - -', '3 video off - -'] === nssRows($pdo)
);

$before = nssRows($pdo);
foreach (['node' => 2, 'nodeIDs' => [2], 'id' => 2] as $field => $value) {
    $r = nssSend($keys['A'], ['op' => 'shares', 'shares' => [], $field => $value]);
    $t->check("a report with the field $field, for another node, is refused", false === $r['ok'] && $before === nssRows($pdo));
}
$r = nssSend($keys['A'], ['op' => 'shares', 'shares' => []], [2]);
$t->check('a request for the record of another key is a 403', 'HTTP 403' === $r['error'] && $before === nssRows($pdo));
nssSend($keys['A'], ['op' => 'shares', 'shares' => [nssShare('docs')]], [1, 2]);
$t->check('a request for both changes the own rows only', $before === nssRows($pdo));

// A different key for node 2 waits for approval: it signs nothing.
$pending = nodeReportRigKey($dir, 'pending.key');
NodeIdentity::enroll([2], $pending[1]);
$wish('on', 2, 'music', 'b');
$before = nssRows($pdo);
$r = nssSend($pending, ['op' => 'shares', 'shares' => []]);
$t->check('a pending key gets no wish and changes nothing', 'HTTP 401' === $r['error'] && $before === nssRows($pdo));

// ---- the form of a list ---------------------------------------------------------
$clear();
$many = static function (int $count): array {
    return array_map(static function (int $i): array {
        return nssShare('s' . $i);
    }, range(1, $count));
};
$t->check('100 shares are taken', true === $report('A', $many(100))['ok'] && 100 === count(nssRows($pdo)));
$t->check('101 shares are refused, and the rows stay', false === $report('A', $many(101))['ok'] && 100 === count(nssRows($pdo)));
$report('A', [nssShare('docs')]);
$t->check('the list replaces the rows', ['1 docs off - -'] === nssRows($pdo));

$long = str_repeat('a', 255);
$bad = [
    'a name with a path' => ['name' => '../docs'],
    'a name with shell characters' => ['name' => 'docs;id'],
    'a name with a line end' => ['name' => "docs\n"],
    'an empty name' => ['name' => ''],
    'a name of 65 characters' => ['name' => str_repeat('a', 65)],
    'a name that is a number' => ['name' => 5],
    'a relative path' => ['path' => 'srv/docs'],
    'a path with a command' => ['path' => '/srv/$(id)'],
    'an unknown kind' => ['kind' => 'ftp'],
    'an unknown access' => ['access' => 'full'],
    'an unknown state' => ['state' => 'maybe'],
    'an empty rev' => ['rev' => ''],
    'a rev in capitals' => ['rev' => strtoupper($rev)],
    'no rev' => ['rev' => null],
    'who as text' => ['who' => 'everybody'],
    'who without networks' => ['who' => ['users' => [], 'guest' => true]],
    'who with one more field' => ['who' => ['users' => [], 'guest' => true, 'networks' => [], 'x' => 1]],
    'a guest flag that is text' => ['who' => ['users' => [], 'guest' => 'no', 'networks' => []]],
    'a user with a line end' => ['who' => ['users' => ["a\nb"], 'guest' => false, 'networks' => []]],
    'an unknown field' => ['node' => 2],
    'a failure without a message' => ['failed' => 'on'],
    'a message without a failure' => ['message' => 'x'],
    'an unknown failure' => ['failed' => 'remove', 'message' => 'x'],
    'an empty message' => ['failed' => 'on', 'message' => ''],
    'a message of 256 characters' => ['failed' => 'on', 'message' => $long . 'a'],
    'a message with two lines' => ['failed' => 'on', 'message' => "a\nb"],
];
foreach ($bad as $label => $more) {
    $r = $report('A', [nssShare('good', 'b'), nssShare('docs', 'a', $more)]);
    $t->check("$label is refused, and the rows stay", false === $r['ok'] && !isset($r['wishes']) && ['1 docs off - -'] === nssRows($pdo));
}
foreach ([
    'no list' => null,
    'text' => 'docs',
    'a map' => ['docs' => nssShare('docs')],
    'a list of names' => ['docs'],
    'one name twice, in other letters' => [nssShare('docs'), nssShare('DOCS', 'b')],
] as $label => $list) {
    $r = nssSend($keys['A'], ['op' => 'shares', 'shares' => $list]);
    $t->check("$label is refused", false === $r['ok'] && ['1 docs off - -'] === nssRows($pdo));
}

// ---- a wish -----------------------------------------------------------------------
$waits = static function (array $result, string $want) use ($rev): bool {
    return [['name' => 'docs', 'want' => $want, 'rev' => $rev]] === ($result['wishes'] ?? null);
};
$t->check('a wish for another rev is not recorded', null === $wish('on', 1, 'docs', 'b') && ['1 docs off - -'] === nssRows($pdo));
$t->check('nor for an unknown share or node', null === $wish('on', 1, 'nope') && null === $wish('on', 2));
$t->check('nor for another word', null === $wish('remove'));
$t->check('a wish for the rev of the share is recorded', 'docs' === $wish('on') && ['1 docs off on -'] === nssRows($pdo));
$t->check('the answer holds it, and nothing more', $waits($report('A', [nssShare('docs')]), 'on'));
$t->check('and again, while it waits', $waits($report('A', [nssShare('docs')]), 'on'));
$r = $report('A', [nssShare('docs', 'a', ['state' => 'on'])]);
$t->check('it ends when the state is reached', [] === $r['wishes'] && ['1 docs on - -'] === nssRows($pdo));
$wish('off');
$r = $report('A', [nssShare('docs', 'a', ['state' => 'still shared'])]);
$t->check('"still shared" does not end a wish for "off"', $waits($r, 'off'));

$report('A', [nssShare('docs')]);
$wish('on');
$r = $report('A', [nssShare('docs', 'b')]);
$t->check('it ends when root changed the share (another rev)', [] === $r['wishes'] && ['1 docs off - -'] === nssRows($pdo));

$report('A', [nssShare('docs')]);
$wish('on');
$report('A', []);
$r = $report('A', [nssShare('docs', 'b', ['path' => '/srv/other'])]);
$t->check('a share that was removed and added again with another folder has no wish', [] === $r['wishes'] && ['1 docs off - -'] === nssRows($pdo));

$report('A', [nssShare('docs')]);
$wish('on');
$wish('off');
$r = $report('A', [nssShare('docs')]);
$t->check('"off" replaces an "on" that waits, so the share is not turned on', [] === $r['wishes'] && ['1 docs off - -'] === nssRows($pdo));

// ---- a failure ---------------------------------------------------------------------
$failed = static function (string $want, string $message = 'It did not work.') use ($report): array {
    return $report('A', [nssShare('docs', 'a', ['failed' => $want, 'message' => $message])]);
};
$wish('on');
$r = $failed('on', $long);
$t->check('a failure ends the wish and keeps 255 characters', [] === $r['wishes'] && ['1 docs off - ' . $long] === nssRows($pdo));
$report('A', [nssShare('docs')]);
$t->check('the message stays while nothing changes', ['1 docs off - ' . $long] === nssRows($pdo));
$wish('on');
$t->check('a new wish clears it', ['1 docs off on -'] === nssRows($pdo));
$r = $report('A', [nssShare('docs', 'a', ['state' => 'on', 'failed' => 'on', 'message' => 'Still on.'])]);
$t->check('a failed "on" that left the share on shows its message', [] === $r['wishes'] && ['1 docs on - Still on.'] === nssRows($pdo));
$report('A', [nssShare('docs')]);
$wish('on');
$failed('on');
$report('A', [nssShare('docs', 'a', ['state' => 'on'])]);
$t->check('a new state clears it', ['1 docs on - -'] === nssRows($pdo));
$pdo->exec("UPDATE `nodeShares` SET `nshState` = 'still shared'");
$wish('off');
$r = $report('A', [nssShare('docs', 'a', ['state' => 'still shared', 'failed' => 'on', 'message' => 'late'])]);
$t->check(
    'an "off" that came while "on" ran is not ended by the failure of "on"',
    $waits($r, 'off') && ['1 docs still shared off -'] === nssRows($pdo)
);

// ---- age ----------------------------------------------------------------------------
$report('A', [nssShare('docs')]);
$wish('on');
$age(23);
$t->check('"on" of 23 hours waits', $waits($report('A', [nssShare('docs')]), 'on'));
$age(25);
$t->check('the page does not show "on" of 25 hours as waiting', null === NodeShares::rows(1)[0]['wanted']);
$r = $report('A', [nssShare('docs')]);
$t->check('"on" of 25 hours is never handed out, and ends', [] === $r['wishes'] && ['1 docs off - -'] === nssRows($pdo));
$report('A', [nssShare('docs', 'a', ['state' => 'on'])]);
$wish('off');
$age(25);
$t->check('"off" of 25 hours still waits', $waits($report('A', [nssShare('docs', 'a', ['state' => 'on'])]), 'off'));

// ---- a failed statement ----------------------------------------------------------------
$clear();
$report('A', [nssShare('docs'), nssShare('gone', 'b')]);
$wish('on');
$before = nssRows($pdo);
$pdo->exec('ALTER TABLE `nodeShares` CHANGE `nshWho` `nshWhoX` text NOT NULL');
$r = $report('A', [nssShare('docs')]);
$t->check(
    'a statement that fails gives no wish, and rolls the deleted row back: ' . json_encode($r),
    false === $r['ok'] && !isset($r['wishes']) && $before === nssRows($pdo)
);
$pdo->exec('ALTER TABLE `nodeShares` CHANGE `nshWhoX` `nshWho` text NOT NULL');
$t->check('and the wish is still there after that', $waits($report('A', [nssShare('docs')]), 'on'));

// ---- the worker and the store ---------------------------------------------------------
$seams = [
    'script' => $fake->script,
    'owner' => posix_geteuid(),
    'lock' => $dir . '/lock',
    'shareLock' => $dir . '/share.lock',
    'log' => static function (string $line): void {
    },
];
$node = $seams + [
    'client' => static function (callable $log) use ($keys): NodeReportClient {
        return new NodeReportClient([], [
            'log' => $log,
            'keyFile' => static function () use ($keys): string {
                return $keys['C'][0];
            },
            'url' => static function (): string {
                return 'https://main.example.test' . NSS_PATH;
            },
            'pin' => static function (): string {
                return str_repeat('A', 43) . '=';
            },
            'now' => static function (): int {
                return ++$GLOBALS['clock'];
            },
            'post' => static function ($url, array $lines, $body): array {
                $headers = [];
                foreach ($lines as $line) {
                    list($name, $value) = explode(': ', $line, 2);
                    $headers[strtolower($name)] = $value;
                }
                list($code, $out) = NodeReportEndpoint::handle($headers, 'POST', NSS_PATH, $body, $GLOBALS['clock']);
                return [$code, (string)json_encode($out)];
            },
        ]);
    },
];
$pass = static function (array $io) use ($fake): array {
    $fake->reset();
    (new NodeShareWorker($io))->run('one');
    return $fake->calls();
};
$clear();
$fake->shares([FakeFogShare::share('docs'), FakeFogShare::share('own', 'b', ['marked' => false, 'rev' => null])]);
NodeWrites::useForTest(null, true);
$calls = $pass($node);
$t->check('a node reports its marked share, and runs nothing', ['list --json'] === $calls && ['3 docs off - -'] === nssRows($pdo));
$wish('on', 3);
$calls = $pass($node);
$t->check(
    'the next pass does what was asked, and the second report ends the wish: ' . json_encode(nssRows($pdo)),
    ['list --json', "on docs --if-rev $rev", 'list --json'] === $calls && ['3 docs on - -'] === nssRows($pdo)
);
$t->check('and the pass after that runs nothing', ['list --json'] === $pass($node));

// The main server: its own records, found by address, and no HTTP.
$clear();
@unlink($dir . '/lock');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = CONCAT('127.0.0.', `ngmID`) WHERE `ngmID` IN (5, 6)");
FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.6', '127.0.0.5']);
$fake->shares([FakeFogShare::share('docs')]);
NodeWrites::useForTest(null, false);
$calls = $pass($seams);
$t->check('the main server stores its own list under its lowest record', ['list --json'] === $calls && ['5 docs off - -'] === nssRows($pdo));
$t->check(
    'the row has both records of the machine, and a wish for one of them alone is not recorded',
    '5,6' === $pdo->query('SELECT `nshMachine` FROM `nodeShares`')->fetchColumn()
    && null === NodeShares::wish(5, 'docs', $rev, 'on', 'jane', [5]) && ['5 docs off - -'] === nssRows($pdo)
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.254.0.5' WHERE `ngmID` = 5");
$t->check(
    'a record that reported as this server counts as one, whatever its name says now',
    [5, 6] === NodeShares::machineOf([5], true) && [5] === NodeShares::machineOf([5])
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.5' WHERE `ngmID` = 5");
$wish('on', 5);
$calls = $pass($seams);
$t->check('and acts on a wish for it', in_array("on docs --if-rev $rev", $calls, true) && ['5 docs on - -'] === nssRows($pdo));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` IN (5, 6)");
$wish('off', 5);
$t->check('a disabled record gets no wish', ['list --json'] === $pass($seams) && ['5 docs on off -'] === nssRows($pdo));

// Record 5 stays disabled for a while, and the shares are under record 6.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 6");
$pass($seams);
$t->check(
    'the shares move to the lowest enabled record, with the wish: ' . json_encode(nssRows($pdo)),
    ['6 docs off - -'] === nssRows($pdo)
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 5");
$calls = $pass($seams);
$t->check(
    'and back when the lower one is enabled again, and nothing runs',
    ['list --json'] === $calls && ['5 docs off - -'] === nssRows($pdo)
);
NodeWrites::useForTest();

// A machine with rows under both of its records (3 and 7), one of them old.
$put = static function (int $node, string $digit, string $wanted, int $minutes) use ($pdo): void {
    $pdo->prepare(
        'INSERT INTO `nodeShares` (`nshNodeID`, `nshName`, `nshRev`, `nshState`, `nshWanted`, `nshWantedRev`, `nshWantedTime`,'
        . " `nshReported`, `nshMachine`) VALUES (?, 'docs', ?, 'off', NULLIF(?, ''), ?, NOW(), NOW() - INTERVAL ? MINUTE, '3,7')"
    )->execute([$node, FakeFogShare::rev($digit), $wanted, FakeFogShare::rev($digit), $minutes]);
};
$clear();
$put(3, 'a', 'on', 60);
$put(7, 'a', '', 1);
$r = $report('C', [nssShare('docs')]);
$t->check(
    'an old "on" of a record that comes back does not win over the newer row',
    [] === $r['wishes'] && ['3 docs off - -'] === nssRows($pdo)
);
$clear();
$put(3, 'a', 'on', 60);
$put(7, 'a', 'off', 1);
$r = $report('C', [nssShare('docs', 'a', ['state' => 'on'])]);
$t->check('and the wish of the newer row is kept', $waits($r, 'off') && ['3 docs on off -'] === nssRows($pdo));
$clear();
$put(3, 'b', '', 1);
$put(7, 'a', 'off', 60);
$r = $report('C', [nssShare('docs', 'a', ['state' => 'on'])]);
$t->check(
    'a row of another share with the same name does not take its place',
    $waits($r, 'off') && ['3 docs on off -'] === nssRows($pdo)
);

// ---- the home record ------------------------------------------------------------------
$clear();
$t->check('no shares: no home record', 0 === NodeShares::homeOf(1));
$report('A', [nssShare('docs')]);
$report('C', [nssShare('video', 'c')]);
$t->check('a record with rows is its own home', 1 === NodeShares::homeOf(1) && 3 === NodeShares::homeOf(3));
$t->check('another record of the same key has that home', 3 === NodeShares::homeOf(7));
$t->check('a record of another machine has none', 0 === NodeShares::homeOf(2) && 0 === NodeShares::homeOf(5));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.1' WHERE `ngmID` IN (2, 5, 6)");
NodeShares::store([5, 6], [nssShare('own', 'd')]);
$t->check('two records at addresses of this server are one machine', 5 === NodeShares::homeOf(6));
// The installer gives the main server's record a key (main_node_key.php).
$t->check('also when only the other record has a key', 5 === NodeShares::homeOf(2));
NodeIdentity::enroll([5], nodeReportRigKey($dir, 'main.key')[1]);
$t->check('and when only the home record has one', 5 === NodeShares::homeOf(6));

// ---- the schema -------------------------------------------------------------------------
$web = dirname(__DIR__) . '/packages/web/';
$step = require $web . 'commons/schema-named/gh3818-node-shares.php';
$t->check('the step has the name of its file', 'gh3818-node-shares' === $step['id']);
$create = array_values(array_filter($step['run'](), 'is_string'));
$rows = count(nssRows($pdo));
foreach ($create as $statement) {
    $pdo->exec(portableCreate($pdo, $statement));
}
$t->check('the step can run again, and keeps the rows', 1 === count($create) && $rows === count(nssRows($pdo)) && $rows > 0);
try {
    $pdo->exec("INSERT INTO `nodeShares` (`nshNodeID`, `nshName`) VALUES (1, 'DOCS')");
    $twice = true;
} catch (\PDOException $e) {
    $twice = false;
}
$t->check('one name of one node is stored once, whatever its letters', !$twice);
$map = array_values(array_filter(require $web . 'commons/schema-constraints.php', static function (array $key): bool {
    return 'nodeShares' === $key['child'];
}));
$t->check(
    'the foreign key is to the node, CASCADE, and of the class work',
    1 === count($map) && ['nshNodeID', 'nfsGroupMembers', 'work', 'CASCADE', true, 37] === [
        $map[0]['column'], $map[0]['parent'], $map[0]['class'], $map[0]['action'], $map[0]['enabled'], $map[0]['group']
    ]
);
$pdo->exec(
    'ALTER TABLE `nodeShares` ADD CONSTRAINT `fk_nodeShares_nshNodeID` FOREIGN KEY (`nshNodeID`)'
    . " REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE {$map[0]['action']}"
);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
$t->check('the rows go with the node', [] === preg_grep('/^1 /', nssRows($pdo)) && [] !== nssRows($pdo));
$t->check(
    'no view gives a storage node this table',
    false === strpos((string)file_get_contents($web . 'src/Db/NodeReadSchema.php'), 'nodeShares')
);

$t->finish();
