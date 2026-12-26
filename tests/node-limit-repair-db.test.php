<?php
/**
 * The named step gh3443-node-limit-one, run on a real database (#3972).
 *
 * THE BUG. Until #3443 the installer gave a new storage node a replication
 * limit of 1 Kbps, so an image never arrived on it. New nodes get 0, but a
 * node that existed kept the 1.
 *
 * WHAT THIS RUNS. The shipped step, on nfsGroupMembers as the manifest makes
 * it, with a node at each of 0, 1, 10 and 1000:
 *  - the 1 becomes 0, and the other limits stay;
 *  - no other column of any node changes;
 *  - a second run changes nothing.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_named_<pid>, made by tests/lib/named-schema-db.php.
 *
 * Usage: php tests/node-limit-repair-db.test.php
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
    echo "SKIP node limit repair: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';

FogTestHarness::boot('node-limit-repair-db');
$pdo = namedDbOpen();

use FOG\Items\Schema;

$t = new FogChecks();

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['nfsGroupMembers']['create']));

$insert = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmGroupID`, `ngmRootPath`, '
    . '`ngmFTPPath`, `ngmHostname`, `ngmMaxClients`, `ngmBandwidthLimit`, `ngmUser`, `ngmPass`) '
    . "VALUES (?, 1, '/images', '/images', '192.0.2.1', 1, ?, 'fogproject', 'secret')"
);
foreach ([0, 1, 10, 1000] as $limit) {
    $insert->execute(['node' . $limit, $limit]);
}
$rows = static function () use ($pdo): array {
    return $pdo->query('SELECT * FROM `nfsGroupMembers` ORDER BY `ngmID`')
        ->fetchAll(\PDO::FETCH_ASSOC);
};
$limits = static function (array $rows): array {
    return array_map('intval', array_column($rows, 'ngmBandwidthLimit', 'ngmMemberName'));
};

$before = $rows();
$t->check(
    'the four nodes hold 0, 1, 10 and 1000 before the step',
    ['node0' => 0, 'node1' => 1, 'node10' => 10, 'node1000' => 1000] === $limits($before)
);

Schema::$namedFile = null;
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh3443-node-limit-one' === $candidate['id']) {
        $step = $candidate;
    }
}
$t->check('the step is shipped', null !== $step);

$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$runStep = static function () use ($step, $exec): bool {
    $statements = $step ? $step['run']() : [];
    foreach ($statements as $statement) {
        if (!$exec($statement, $step['id'], $statements)) {
            return false;
        }
    }
    return [] !== $statements;
};

$ran = $runStep();
$t->check('the step runs ' . $sink->first(), $ran);
$after = $rows();
$t->check(
    'the limit 1 is 0, and 0, 10 and 1000 stay, got ' . json_encode($limits($after)),
    ['node0' => 0, 'node1' => 0, 'node10' => 10, 'node1000' => 1000] === $limits($after)
);
$expected = $before;
$expected[1]['ngmBandwidthLimit'] = $after[0]['ngmBandwidthLimit'];
$t->check('no other column of any node changes', $expected === $after);

$ran = $runStep();
$t->check('a second run succeeds ' . $sink->first(), $ran);
$t->check('a second run changes nothing', $after === $rows());

$t->finish();
