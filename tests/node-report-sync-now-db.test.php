<?php
/**
 * The signed operation syncNow of a storage node (#3848): take, report and
 * due.
 *
 * Runs the real NodeReportEndpoint::handle(), NodeReportOps and SyncNow
 * against a scratch database, with two keys. Key A is bound to node 1, the
 * master of group 1 (node 3 is a member). Key B is bound to node 2, the master
 * of group 2 (node 4 is a member). Sync item 5 belongs to both groups, and
 * group 1 is the primary one. It checks that:
 *  - a key takes and reports the requests of its own source node only;
 *  - a key asks only for the folders of its own nodes, and gets no more than
 *    the item and the folder;
 *  - the target rule holds for a report;
 *  - an unknown field, a bad value or a missing field is refused;
 *  - a refusal writes nothing.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_syncnowop_<pid>.
 *
 * Usage: php tests/node-report-sync-now-db.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node report sync now: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Service\NodeWrites;
use FOG\Util\SyncNow;

$pdo = nodeReportRigOpen('syncnowop');
$t = new FogChecks();
// This process is the main server: the endpoint writes directly.
NodeWrites::useForTest(null, false);

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-nodereport-sn-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigNode($pdo, 3, 1, false, '10.0.0.3');
nodeReportRigNode($pdo, 2, 2, true, '10.0.0.2');
nodeReportRigNode($pdo, 4, 2, false, '10.0.0.4');
$pdo->exec("INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`) VALUES (5, 'five', 'five')");
$pdo->exec(
    'INSERT INTO `syncPathGroupAssoc` (`spgaSyncPathID`, `spgaStorageGroupID`, `spgaPrimary`) VALUES (5, 1, 1), (5, 2, 0)'
);
$keys = ['A' => nodeReportRigKey($dir, 'a.key'), 'B' => nodeReportRigKey($dir, 'b.key')];
NodeIdentity::enroll([1], $keys['A'][1]);
NodeIdentity::enroll([2], $keys['B'][1]);

$path = '/fog/service/nodereport.php';
$clock = 1800000000;
/** Sends one operation as a node, and returns its result. */
$send = static function (string $who, array $op) use ($keys, $path, &$clock): array {
    $clock++;
    list($headers, $body) = nodeReportRigRequest($keys[$who][0], $keys[$who][2], $path, ['ops' => [['op' => 'syncNow'] + $op]], $clock);
    list($code, $out) = NodeReportEndpoint::handle($headers, 'POST', $path, $body, $clock);
    return 200 === $code ? $out['results'][0] : ['ok' => false, 'error' => "HTTP $code"];
};
/** The whole table, to see that a refusal writes nothing. */
$table = static function () use ($pdo): array {
    return $pdo->query('SELECT * FROM `syncNow` ORDER BY `snNodeID`')->fetchAll(\PDO::FETCH_ASSOC);
};
$refused = static function (string $label, string $who, array $op) use ($t, $send, $table): void {
    $before = $table();
    $answer = $send($who, $op);
    $t->check(
        "$label: refused, and nothing is written",
        true !== $answer['ok'] && !isset($answer['rows']) && !isset($answer['folders']) && $before === $table()
    );
};

// Node 3 and node 2 get the item from node 1. Node 4 gets it from node 2.
SyncNow::request(5, [2, 3, 4], 'five', [2 => 1, 3 => 1, 4 => 2], 'tom');
$pdo->exec('UPDATE `syncNow` SET `snSeen` = NOW() - INTERVAL 1 HOUR');
$rowOf = array_column($table(), 'snID', 'snNodeID');

// ---- take --------------------------------------------------------------------
$refused('take for a source of another key', 'A', ['kind' => 'take', 'nodes' => [2]]);
$refused('take for the own source and another one', 'A', ['kind' => 'take', 'nodes' => [1, 2]]);
$refused('take for no node', 'A', ['kind' => 'take', 'nodes' => []]);
$refused('take with no nodes', 'A', ['kind' => 'take']);
$refused('take for a node that is no number', 'A', ['kind' => 'take', 'nodes' => ['1 OR 1']]);
$refused('take with an unknown field', 'A', ['kind' => 'take', 'nodes' => [1], 'item' => 5]);
$refused('an unknown kind', 'A', ['kind' => 'cancel', 'nodes' => [1]]);
$refused('no kind', 'A', ['nodes' => [1]]);
$got = $send('A', ['kind' => 'take', 'nodes' => [1]]);
$t->check('a key takes the requests of its source', true === $got['ok'] && [2, 3] === array_column($got['rows'], 'node'));
$t->check('the copy to the master of another group is marked', [true, false] === array_column($got['rows'], 'master'));
$seen = array_column($table(), 'snSeen', 'snNodeID');
$t->check('take is a sign of life for these rows only', $seen[2] > $seen[4] && $seen[3] === $seen[2]);
$got = $send('B', ['kind' => 'take', 'nodes' => [2]]);
$t->check('the other key takes its own, which waits for its source', [4] === array_column($got['rows'], 'node') && true === $got['rows'][0]['hold']);

// ---- report ------------------------------------------------------------------
$report = static function (int $node, string $state, string $message = '') use ($rowOf): array {
    return ['kind' => 'report', 'row' => (int)$rowOf[$node], 'state' => $state, 'message' => $message];
};
$refused('a report for a request of another source', 'B', $report(3, 'done'));
$refused('a report of the target node about its own copy', 'B', $report(2, 'done'));
$refused('a report with an unknown field', 'A', $report(3, 'done') + ['node' => 3]);
$refused('a report with an unknown state', 'A', $report(3, 'happy'));
$refused('a report for a row that does not exist', 'A', ['row' => 99999] + $report(3, 'done'));
$refused('a report for a row that is no number', 'A', ['row' => 'x'] + $report(3, 'done'));
$refused('a report with no message', 'A', array_diff_key($report(3, 'done'), ['message' => 1]));
$refused('a report whose message is a list', 'A', ['message' => ['x']] + $report(3, 'done'));
$refused('a report whose message is too long', 'A', $report(3, 'failed', str_repeat('x', 4097)));
// The item leaves the group of node 2, so node 1 may not write about it.
$pdo->exec('DELETE FROM `syncPathGroupAssoc` WHERE `spgaStorageGroupID` = 2');
$refused('a report about a node outside the targets of the key', 'A', $report(2, 'done'));
$pdo->exec('INSERT INTO `syncPathGroupAssoc` (`spgaSyncPathID`, `spgaStorageGroupID`, `spgaPrimary`) VALUES (5, 2, 0)');

$got = $send('A', $report(3, 'checking', 'looking'));
$states = array_column($table(), 'snState', 'snNodeID');
$t->check('a report of the source changes its row only', true === $got['ok'] && [2 => 'waiting', 3 => 'checking', 4 => 'waiting'] === $states);

// ---- due ---------------------------------------------------------------------
$refused('due for a node of another key', 'A', ['kind' => 'due', 'nodes' => [3]]);
$refused('due with an unknown field', 'B', ['kind' => 'due', 'nodes' => [2], 'state' => 'done']);
$t->check('nothing is due', ['folders' => []] === array_intersect_key($send('B', ['kind' => 'due', 'nodes' => [2]]), ['folders' => 1]));
$t->check('a report about the master of another group of the item', true === $send('A', $report(2, 'checking'))['ok']);
$got = $send('B', ['kind' => 'due', 'nodes' => [2]]);
$t->check(
    'the target node gets the item and its folder, and nothing else',
    true === $got['ok'] && [['item' => 5, 'path' => 'five']] === $got['folders'] && !isset($got['rows'])
);
$t->check('due writes nothing', 'checking' === array_column($table(), 'snState', 'snNodeID')[2]);

// ---- the end -----------------------------------------------------------------
$t->check('a result of the source', true === $send('A', $report(3, 'done'))['ok']);
$refused('a report for a request that ended', 'A', $report(3, 'failed'));
$audit = $pdo->query("SELECT `alText` FROM `auditLog` WHERE `alType` = 'syncpath.syncnow.ended'")->fetchAll(\PDO::FETCH_COLUMN);
$t->check('one audit row for the one result', ['Sync now to node node3: done.'] === $audit);

$t->finish();
