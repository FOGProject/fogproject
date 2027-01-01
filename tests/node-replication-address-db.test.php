<?php
/**
 * The installer keeps the replication address of a storage node (ADR 0076).
 *
 * `nodePass` and `nodeIp` of create_update_node.php save the node records of
 * this machine through StorageNode::save(). Both columns of the replication
 * network must come through as they were. Two records with one registered
 * address are one machine and can share a replication address: the first save of
 * `nodeIp` gives one of them another registered address than the other, and the
 * check of the address must not refuse it.
 *
 * The functions are the real bodies, lifted from the shipped file, as in
 * tests/node-registration-group-db.test.php.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it. The
 * name of its scratch database carries the process id.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/node-replication-address-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node replication address DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('noderepl');
$t = new FogChecks();

$code = (string)file_get_contents(dirname(__DIR__) . '/packages/web/maintenance/create_update_node.php');
preg_match_all('/^use [^;]+;$/m', $code, $uses);
$lifted = [];
foreach (['updateNodeCredentials', 'moveNodeAddress'] as $name) {
    // The functions of this file end at the first brace in column 1.
    if (1 !== preg_match('/^function ' . $name . '(\(.*?^\})/ms', $code, $found)) {
        fwrite(STDERR, "FAIL: $name() not found\n");
        exit(1);
    }
    $lifted[$name] = eval(implode("\n", $uses[0]) . "\nreturn function " . $found[1] . ';');
}

$seed = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM `nodeAddresses`');
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $pdo->exec("INSERT IGNORE INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'group1')");
    $insert = $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`,'
        . ' `ngmUser`, `ngmPass`, `ngmReplicationIP`, `ngmReplicationFallback`)'
        . " VALUES (?, ?, 1, '192.0.2.10', ?, ?, 'fogproject', 'old-not-a-secret', '192.168.50.2', 1)"
    );
    $insert->execute([1, 'first', '/images', '/images']);
    $insert->execute([2, 'second', '/images2', '/images2']);
};
$stored = static function () use ($pdo): array {
    return $pdo->query(
        'SELECT `ngmHostname`, `ngmReplicationIP`, `ngmReplicationFallback` FROM `nfsGroupMembers` ORDER BY `ngmID`'
    )->fetchAll(\PDO::FETCH_NUM);
};
$same = static function (string $ip, array $rows): bool {
    return [[$ip, '192.168.50.2', '1'], [$ip, '192.168.50.2', '1']] === array_map(static function (array $row): array {
        return array_map('strval', $row);
    }, $rows);
};

$seed();
list($status, $reason) = $lifted['updateNodeCredentials']('192.0.2.10', 'fogproject', 'new-not-a-secret');
$t->check("nodePass answers 200 (got $status '$reason')", 200 === $status);
$t->check(
    'nodePass wrote the password of both records',
    ['new-not-a-secret', 'new-not-a-secret'] === array_map(static function (int $id): string {
        return (string)(new \FOG\Items\StorageNode($id))->get('pass');
    }, [1, 2])
);
$t->check('nodePass keeps both columns: ' . json_encode($stored()), $same('192.0.2.10', $stored()));

$seed();
list($status, $reason) = $lifted['moveNodeAddress']('192.0.2.10', '192.0.2.20', 'eth1', true);
$t->check("nodeIp moves two records that share a replication address (got $status '$reason')", 200 === $status);
$t->check('nodeIp keeps both columns: ' . json_encode($stored()), $same('192.0.2.20', $stored()));

$t->finish();
