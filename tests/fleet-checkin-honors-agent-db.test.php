<?php
/**
 * The Fleet report counts a fog-agent host as checked in.
 *
 * FleetStats read hostLastCheckin only, the legacy client's column. A host that
 * runs only the fog-agent has it NULL and hostAgentCheckin set, so it was
 * counted in "no check-in" and showed no last check-in. Both now take the
 * newer of the two columns.
 *
 * Also: hosts() lists the never imaged first, then the oldest deploy, so the
 * row limit does not drop them.
 *
 * Runs the real FleetStats::totals() and hosts() on a real server.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/fleet-checkin-honors-agent-db.test.php
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP fleet check-in honors agent: FOG_TEST_DSN not set\n";
    exit(0);
}

$directoryDbName = 'fleet-checkin-honors-agent-db';
require __DIR__ . '/lib/directory-db.php';
$pdo = $GLOBALS['pdo']; // left by directory-db.php
$manifest = $GLOBALS['manifest'];
directoryTestBindPdodb($pdo);
$t = new FogChecks();

$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (['images', 'inventory', 'storageEpoch'] as $table) {
    $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}
$pdo->exec('DELETE FROM hosts');
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

// Host 5 carries zero dates, as a 1.5 upgrade does. FOG's PDODB clears sql_mode
// (the NO_ZERO_DATE a stock MySQL 8 sets), and so does this session.
$pdo->exec("SET SESSION sql_mode = ''");
// 1 legacy only, 2 agent only, 3 both (agent newer), 4 neither, 5 zero dates.
$insert = $pdo->prepare(
    'INSERT INTO hosts (hostID, hostName, hostLastCheckin, hostAgentCheckin) VALUES (?, ?, ?, ?)'
);
$insert->execute([1, 'legacy', '2026-12-01 10:00:00', null]);
$insert->execute([2, 'agent', null, '2026-12-02 10:00:00']);
$insert->execute([3, 'both', '2026-12-01 10:00:00', '2026-12-03 10:00:00']);
$insert->execute([4, 'neither', null, null]);
$insert->execute([5, 'zero', '0000-00-00 00:00:00', '0000-00-00 00:00:00']);

$start = new \DateTimeImmutable('2026-01-01 00:00:00');
$end = new \DateTimeImmutable('2026-12-10 00:00:00');
$totals = \FOG\Audit\FleetStats::totals($start, $end);
$t->check(
    'only the hosts with neither client check-in count as never checked in',
    2 === $totals['noCheckin']
);
$byName = [];
foreach (\FOG\Audit\FleetStats::hosts($start, $end) as $row) {
    $byName[$row['hostName']] = $row['lastCheckin'];
}
$t->check('a legacy-only host shows its legacy check-in', '2026-12-01 10:00:00' === $byName['legacy']);
$t->check('an agent-only host shows its agent check-in', '2026-12-02 10:00:00' === $byName['agent']);
$t->check('a host with both shows the newer', '2026-12-03 10:00:00' === $byName['both']);
$t->check('a host with neither shows none', null === $byName['neither']);
$t->check('zero dates show none', null === $byName['zero']);

$pdo->exec("UPDATE hosts SET hostLastDeploy = '2026-11-01 10:00:00' WHERE hostID = 1");
$pdo->exec("UPDATE hosts SET hostLastDeploy = '2026-12-01 10:00:00' WHERE hostID = 2");
$t->check(
    'the never imaged hosts lead, then the oldest deploy',
    ['both', 'neither', 'zero', 'legacy', 'agent']
        === array_column(\FOG\Audit\FleetStats::hosts($start, $end), 'hostName')
);

$t->finish();
