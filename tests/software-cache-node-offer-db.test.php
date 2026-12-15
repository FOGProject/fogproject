<?php
/**
 * The holder query and the node writes of the software cache, on a real
 * server (#2874, slice 5b).
 *
 * THE RISK. The main server names a node in a manifest only for a row that
 * is 'held', carries the current manifest hash and is fresh. The query is
 * SQL, so the rules (hash, state, freshness window, lowest id, candidate
 * list) are only proved on a database. The node writes its rows with one
 * upsert and keeps a held row fresh with one UPDATE, and the foreign keys
 * must remove a row when its entry or node is deleted.
 *
 * WHAT THIS DRIVES. SoftwareCache::_holder() and the default `record` and
 * `restamp` seams of mirror(), on the table the manifest creates, with the
 * two foreign keys of schema-constraints.php added.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_swcnode_<pid>, named per run.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/software-cache-node-offer-db.test.php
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
    echo "SKIP software cache node offer DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/software-snapin-fixture.php';

FogTestHarness::boot('software-cache-node-offer-db');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED);

list($admin, $pdo, $db) = swSnapinFixture('swcnode');
directoryTestBindPdodb($pdo);

$t = new FogChecks();
$eq = function ($label, $want, $got) use ($t) {
    return $t->check(
        $label . ' [want ' . var_export($want, true)
            . ', got ' . var_export($got, true) . ']',
        $want === $got
    );
};

// The two foreign keys the map declares for the table.
$map = require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php';
foreach ($map as $rel) {
    if ('softwareCacheNodes' !== $rel['child']) {
        continue;
    }
    $pdo->exec(
        'ALTER TABLE `softwareCacheNodes` ADD CONSTRAINT `fk_scn_' . $rel['column'] . '` '
        . 'FOREIGN KEY (`' . $rel['column'] . '`) REFERENCES `' . $rel['parent']
        . '` (`' . $rel['pcolumn'] . '`) ON DELETE ' . $rel['action']
    );
}

$pdo->exec("INSERT INTO software (swID, swName, swBackend, swPackage, swEnabled) VALUES (1, 'a', 'winget', 'a.a', 1), (2, 'b', 'winget', 'b.b', 1)");
foreach ([2, 3, 4, 5, 6] as $n) {
    $pdo->exec("INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID) VALUES ($n, 'node$n', 1)");
}
$shaA = str_repeat('a', 64);
$shaB = str_repeat('b', 64);
// One clock: the database server's UTC_TIMESTAMP(), which the node writes and
// the holder query compares. An age is in database time.
$row = function ($sw, $node, $sha, $state, $age) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO softwareCacheNodes (scnSoftwareID, scnNodeID, scnManifestSHA256, scnState, scnCheckedAt) '
        . 'VALUES (?, ?, ?, ?, UTC_TIMESTAMP() - INTERVAL ? SECOND)'
    )->execute([$sw, $node, $sha, $state, $age]);
};
$setAge = function ($node, $age) use ($pdo) {
    $pdo->prepare(
        'UPDATE softwareCacheNodes SET scnCheckedAt = UTC_TIMESTAMP() - INTERVAL ? SECOND WHERE scnNodeID = ?'
    )->execute([$age, $node]);
};
$ageOf = function ($sw, $node) use ($pdo) {
    return (int)$pdo->query(
        'SELECT TIMESTAMPDIFF(SECOND, scnCheckedAt, UTC_TIMESTAMP()) FROM softwareCacheNodes '
        . "WHERE scnSoftwareID = $sw AND scnNodeID = $node"
    )->fetchColumn();
};
$row(1, 2, $shaA, 'held', 60);
$row(1, 3, $shaA, 'held', 60);
$row(1, 4, $shaA, 'held', 4 * 3600);
$row(1, 5, $shaA, 'failed', 60);
$row(1, 6, $shaB, 'held', 60);
$holder = function ($sw, $sha, array $ids) {
    return FogTestHarness::callStatic('FOG\Agent\SoftwareCache', '_holder', [$sw, $sha, $ids]);
};

$eq('two holders: the lowest id wins', 2, $holder(1, $shaA, [2, 3, 4, 5, 6]));
$eq('the lowest id among the candidates asked about', 3, $holder(1, $shaA, [3, 4, 5, 6]));
$eq('candidates given in any order: still the lowest', 2, $holder(1, $shaA, [6, 3, 2]));
$eq('a held row older than three sync intervals (default 3 h) is ignored', null, $holder(1, $shaA, [4]));
$eq('a failed row with the right hash is ignored', null, $holder(1, $shaA, [5]));
$eq('a held row with an old hash is ignored', null, $holder(1, $shaA, [6]));
$eq('the new hash finds the node that holds it', 6, $holder(1, $shaB, [2, 3, 6]));
$eq('a node that is not a candidate is never named', null, $holder(1, $shaA, [9]));
$eq('no candidates: null, without a query error', null, $holder(1, $shaA, []));
$eq('another entry has no rows', null, $holder(2, $shaA, [2, 3]));

// The window follows AGENTRELEASESYNCSLEEPTIME: 100 s makes it 300 s.
$pdo->exec("INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) VALUES ('AGENTRELEASESYNCSLEEPTIME', 'x', '100', 'Services')");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$eq('with a 100 s interval a 60 s old row is fresh', 2, $holder(1, $shaA, [2]));
$setAge(2, 400);
$eq('and a 400 s old row (database time) is stale and not offered', 3, $holder(1, $shaA, [2, 3]));
$eq('a stale row alone is never offered', null, $holder(1, $shaA, [2]));
$setAge(2, 290);
$eq('a row just inside the window is offered', 2, $holder(1, $shaA, [2, 3]));
$setAge(2, 310);
$eq('a row just outside the window is not', 3, $holder(1, $shaA, [2, 3]));

// The node's writes, through the default seams.
$io = FogTestHarness::callStatic('FOG\Agent\SoftwareCache', '_mirrorIo');
$io['record'](2, 3, $shaA, 'held', '');
$io['record'](2, 3, $shaB, 'failed', 'x');
$rows = $pdo->query('SELECT scnManifestSHA256, scnState, scnMessage FROM softwareCacheNodes WHERE scnSoftwareID = 2')
    ->fetchAll(\PDO::FETCH_ASSOC);
$eq(
    'record is an upsert: one row for the pair, with the last write',
    [['scnManifestSHA256' => $shaB, 'scnState' => 'failed', 'scnMessage' => 'x']],
    $rows
);
$eq('record stamps the database clock', true, abs($ageOf(2, 3)) <= 5);
$setAge(3, 1000);
$io['restamp'](2, 3, $shaA);
$eq('restamp changes nothing for a row that is failed or has another hash', true, $ageOf(2, 3) >= 1000);
$io['record'](2, 3, $shaA, 'held', '');
$setAge(3, 1000);
$io['restamp'](2, 3, $shaA);
$eq('restamp keeps a held row with the same hash fresh', true, abs($ageOf(2, 3)) <= 5);
$io['record'](2, 3, $shaA, 'held', str_repeat('m', 300));
$eq(
    'a message longer than the column is cut, not refused',
    255,
    (int)$pdo->query('SELECT CHAR_LENGTH(scnMessage) FROM softwareCacheNodes WHERE scnSoftwareID = 2')->fetchColumn()
);

// The foreign keys.
$count = function ($where) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM softwareCacheNodes WHERE $where")->fetchColumn();
};
$pdo->exec('DELETE FROM nfsGroupMembers WHERE ngmID = 2');
$eq('deleting a node deletes its rows', 0, $count('scnNodeID = 2'));
$eq('and leaves the rows of other nodes', true, $count('scnNodeID = 3') > 0);
$pdo->exec('DELETE FROM software WHERE swID = 1');
$eq('deleting a software entry deletes its rows', 0, $count('scnSoftwareID = 1'));
$eq('and leaves the rows of other entries', 1, $count('scnSoftwareID = 2'));

$t->finish();
