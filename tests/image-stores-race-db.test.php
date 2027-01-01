<?php
/**
 * A rename of an image store while another request changes its folders (#4248).
 *
 * THE RISK. ImageStores::edit() may only name a store that the user can see,
 * and it must not store the automatic name. Both depend on the folders. A rename
 * that read them before it had the lock of the store would name a store that the
 * user lost a moment ago, or would store a name that is the automatic one now.
 *
 * This process holds the lock of the store on a connection of its own. A second
 * process renames the store, and waits for that lock. Then this process changes
 * the folders and commits.
 *
 * FOG_TEST_SERIAL: a second process must wait for a lock while this one polls for it; CPU load from tests beside it makes the timing flaky.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-stores-race-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image stores race DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Util\ImageStores;

// The rename of store 5: --rename <database> <name>. It prints what came of it.
if ('--rename' === ($argv[1] ?? '')) {
    FogTestHarness::boot('image-stores-race-db');
    efdBind(efdConnect($argv[2]), $argv[2]);
    try {
        $answer = ImageStores::edit(5, ['name' => $argv[3]]);
        fwrite(STDOUT, 'name ' . $answer['name'] . "\n");
    } catch (\Exception $e) {
        fwrite(STDOUT, 'refused ' . $e->getCode() . "\n");
    }
    FogTestHarness::markVerdict();
    exit(0);
}

$pdo = efdBoot('image_stores_race');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$holder = efdConnect($database);
$t = new FogChecks();
$pdo->exec('INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath, ngmSnapinPath, ngmSSLPath, ngmHostname,'
    . " ngmUser, ngmPass) VALUES (1, 'node1', 1, '/x', '/x', '/x', '/x', '192.0.2.1', 'u', 'p')");

/**
 * Renames the store in a second process while $change runs under the lock.
 *
 * @return array [what the rename printed, the stored name, the audit rows]
 */
$race = static function (string $name, string $change) use ($pdo, $holder, $database, $t): array {
    foreach (['imageStores', 'imageStorePlaces', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO imageStores (istID, istName, istStoreID, istCreatedTime) VALUES (5, 'before', 'x', NOW())");
    $pdo->exec('INSERT INTO imageStorePlaces (ispID, ispNodeID, ispPath, ispPathDigest, ispStoreID, ispCheckedTime, ispAttachedStoreID)'
        . " VALUES (1, 1, '/images', 'x', 'x', NOW(), 5)");
    $holder->beginTransaction();
    $holder->query('SELECT istID FROM imageStores WHERE istID = 5 FOR UPDATE')->fetchAll();
    $pipes = [];
    $child = proc_open([PHP_BINARY, __FILE__, '--rename', $database, $name], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $isWaiting = false;
    for ($i = 0; $i < 500 && !$isWaiting; $i++) {
        usleep(20000);
        $isWaiting = 0 < (int)$pdo->query(
            'SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `DB` = DATABASE() AND `ID` <> CONNECTION_ID()'
            . " AND `INFO` LIKE '%imageStores%FOR UPDATE'"
        )->fetchAll(\PDO::FETCH_COLUMN)[0];
    }
    $t->check("$change: the rename waits for the lock", $isWaiting);
    $holder->exec($change);
    $holder->commit();
    $answer = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($child);
    return [
        $answer,
        $pdo->query('SELECT istName FROM imageStores')->fetchAll(\PDO::FETCH_COLUMN)[0] ?? null,
        $pdo->query("SELECT alText FROM auditLog WHERE alType = 'imagestore.renamed'")->fetchAll(\PDO::FETCH_COLUMN)
    ];
};
foreach ([
    'with no change, the rename works' => [
        'Main NAS', 'DO 0', ['name Main NAS', 'Main NAS', ['image store 5: name "before" -> "Main NAS"']]
    ],
    'the last folder goes: 404, and the store keeps its name' => [
        'Main NAS', 'UPDATE imageStorePlaces SET ispAttachedStoreID = NULL', ['refused 404', 'before', []]
    ],
    'the store goes: 404' => ['Main NAS', 'DELETE FROM imageStores', ['refused 404', null, []]],
    'the folder moves: its new automatic name is not stored' => [
        'node1: /new', "UPDATE imageStorePlaces SET ispPath = '/new'", ['name node1: /new', '', ['image store 5: name "before" -> ""']]
    ]
] as $label => list($name, $change, $want)) {
    $got = $race($name, $change);
    $t->check("$label: got " . json_encode($got), $want === $got);
}
$t->finish();
