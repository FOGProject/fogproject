<?php
/**
 * A real InnoDB deadlock hits the write that stores the outcome of a sent
 * Move. The write answers 409 rejoin_deadlock_retry and rolls back, the row
 * stays MAY_HAVE_RUN so the object stays protected, and storing the same
 * outcome again succeeds. Nothing sends the Move again.
 *
 * The deadlock needs a writer that takes the intent row before the host
 * rows, the opposite of this code's order. The parent is that writer. It
 * also holds many other host rows, so InnoDB picks the lighter worker as the
 * victim.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * FOG_TEST_SERIAL: deliberately creates an InnoDB deadlock between two connections.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/agent-directory-intent-deadlock-db.test.php
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP directory intent deadlock DB: FOG_TEST_DSN not set\n";
    exit(0);
}

$directoryDbName = 'agent-directory-intent-deadlock-db';
require __DIR__ . '/lib/directory-db.php';
$database = directoryTestDatabase();
$pdo = $GLOBALS['pdo']; // left by directory-db.php
directoryTestBindPdodb($pdo);
require __DIR__ . '/lib/directory-intent-fixture.php';
$t = new FogChecks();

use FOG\Agent\DirectoryPlacementIntent as Intent;

$fixture = intentFixtureCreate($pdo);
$ticket = Intent::prepare($fixture['payload']);
Intent::dispatch($ticket);
$before = intentFixtureRow($pdo, $fixture['target']['guid']);

$heavy = [];
for ($i = 0; $i < 50; $i++) {
    $heavy[] = 9000 + $i;
    $pdo->prepare('INSERT INTO hosts (hostID,hostName) VALUES (?,?)')->execute([9000 + $i, 'HEAVY' . $i]);
}

$process = null;
$outFile = null;
$errFile = null;
$workerId = 0;
$parentOutcome = 'completed';
$server = (string)$pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
$me = (int)intentFixtureAll($pdo, 'SELECT CONNECTION_ID() AS id')[0]['id'];
// Observe the actual lock edge, using the metadata each server exposes.
$mariaDb = false !== stripos($server, 'MariaDB');
if ($mariaDb) {
    // Concurrent readers can keep MariaDB's server-wide InnoDB lock metadata
    // cache stale. Read live transaction state from the engine instead.
    $waitSql = 'SHOW ENGINE INNODB STATUS';
    $lockTarget = [];
} else {
    $waitSql = 'SELECT 1 FROM performance_schema.data_lock_waits w'
        . ' JOIN performance_schema.threads r ON r.THREAD_ID = w.REQUESTING_THREAD_ID'
        . ' JOIN performance_schema.threads b ON b.THREAD_ID = w.BLOCKING_THREAD_ID'
        . ' JOIN performance_schema.data_locks l ON l.ENGINE = w.ENGINE AND l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID'
        . " WHERE r.PROCESSLIST_ID = ? AND b.PROCESSLIST_ID = ? AND l.LOCK_TYPE = 'RECORD'"
        . " AND l.OBJECT_SCHEMA = ? AND l.OBJECT_NAME = 'directoryPlacementIntent'";
    $lockTarget = [$database];
}
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 5');
try {
    $pdo->beginTransaction();
    // One equality write per row. InnoDB weighs a transaction by its locks
    // and its undo records, so these writes make the parent the heavier one.
    // A range or IN list on hosts would scan, and lock, every host row,
    // including the one the worker needs first.
    foreach ($heavy as $id) {
        $pdo->exec('UPDATE hosts SET hostDesc = \'deadlock weight\' WHERE hostID = ' . (int)$id);
    }
    intentFixtureAll($pdo, 'SELECT dpiGUID FROM directoryPlacementIntent WHERE dpiGUID = ? FOR UPDATE', [intentFixtureBytes($fixture['target']['guid'])]);

    $workerTicket = $ticket;
    $workerTicket['guid_hex'] = bin2hex($workerTicket['guid']);
    unset($workerTicket['guid']);
    // Files let the parent read the connection ID while the worker is running
    // and capture both streams without blocking on a full pipe.
    $outFile = tempnam(sys_get_temp_dir(), 'adid-out-');
    $errFile = tempnam(sys_get_temp_dir(), 'adid-err-');
    if (false === $outFile || false === $errFile) {
        throw new \RuntimeException('cannot create finish worker output files');
    }
    $process = proc_open(
        [PHP_BINARY, '-d', 'error_reporting=E_ALL & ~E_DEPRECATED', __DIR__ . '/fixtures/agent-directory-intent-finish-worker.php',
            json_encode(['ticket' => $workerTicket], JSON_UNESCAPED_SLASHES)],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        dirname(__DIR__)
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('cannot start the finish worker');
    }

    // Wait until the worker is blocked on the intent row this parent holds.
    $blocked = false;
    $deadline = hrtime(true) + 20 * 1000000000;
    $wait = $pdo->prepare($waitSql);
    while (hrtime(true) < $deadline && proc_get_status($process)['running']) {
        if (0 === $workerId) {
            $hello = explode("\n", (string)file_get_contents($outFile), 2);
            if (2 === count($hello) && ctype_digit($hello[0])) {
                $workerId = (int)$hello[0];
            }
        }
        if ($workerId > 0) {
            $wait->execute($mariaDb ? [] : array_merge([$workerId, $me], $lockTarget));
            if ($mariaDb) {
                // Stay within the worker's live transaction block. A second
                // transaction's record lock cannot satisfy the wait.
                $status = (string)($wait->fetch(\PDO::FETCH_ASSOC)['Status'] ?? '');
                $blocked = 1 === preg_match(
                    '/^LOCK WAIT [^\n]*\n(?:MariaDB|MySQL) thread id ' . $workerId
                    . ',(?:(?!\n---TRANSACTION |\n------------).)*?FOR THIS LOCK TO BE GRANTED:\nRECORD LOCKS [^\n]*table `'
                    . preg_quote($database, '/') . '`\.`directoryPlacementIntent`/ms',
                    $status
                );
            } else {
                $blocked = false !== $wait->fetchColumn();
            }
            $wait->closeCursor();
            if ($blocked) {
                break;
            }
        }
        usleep(100000);
    }
    $t->check('the worker is waiting on the intent row the parent holds', $blocked);
    if (!$blocked) {
        throw new \RuntimeException('worker exited or timed out before the expected InnoDB lock wait');
    }

    // Close the cycle: the worker holds this host's directory row.
    try {
        $pdo->prepare('UPDATE hostDirectory SET hdPlacementError = hdPlacementError WHERE hdHostID = ?')->execute([$fixture['host_id']]);
    } catch (\PDOException $e) {
        $parentOutcome = (string)($e->errorInfo[1] ?? $e->getMessage());
    }
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $deadline = hrtime(true) + 10 * 1000000000;
    while (($status = proc_get_status($process))['running'] && hrtime(true) < $deadline) {
        usleep(20000);
    }
    if ($status['running'] || 0 !== $status['exitcode']) {
        throw new \RuntimeException('finish worker did not exit successfully: ' . json_encode($status));
    }
    $out = (string)file_get_contents($outFile);
    $err = (string)file_get_contents($errFile);
} catch (\Throwable $e) {
    throw new \RuntimeException(
        sprintf('%s (server %s, database %s, parent %d, worker %d, parent outcome %s; stdout: %s; stderr: %s)',
            $e->getMessage(), $server, $database, $me, $workerId, $parentOutcome,
            is_string($outFile) ? trim((string)file_get_contents($outFile)) : '',
            is_string($errFile) ? trim((string)file_get_contents($errFile)) : ''),
        0,
        $e
    );
} finally {
    if (is_resource($process)) {
        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);
    }
    foreach ([$outFile, $errFile] as $file) {
        if (is_string($file)) {
            unlink($file);
        }
    }
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

$worker = json_decode(explode("\n", $out, 2)[1] ?? '', true);
if ('completed' !== $parentOutcome || 1213 !== ($worker['mysql_code'] ?? null)) {
    fwrite(STDERR, "parent outcome: $parentOutcome; worker output: " . trim($out) . "\n");
}
$t->check('InnoDB chose the lighter worker as the victim and the parent went on', 'completed' === $parentOutcome);
$t->check(
    'the worker answered 409 rejoin_deadlock_retry and left no open transaction',
    is_array($worker) && 'rejoin_deadlock_retry' === $worker['reason'] && 409 === $worker['code'] && false === $worker['in_transaction']
);
$t->check('InnoDB returned native deadlock error 1213 to the worker', 1213 === ($worker['mysql_code'] ?? null));
// The boot notice about the session directory depends on the machine, not on the code under test.
$err = preg_replace('/^FOG: session directory [^\n]*\n?/m', '', (string)$err);
$t->check('the worker printed nothing to stderr', '' === trim((string)$err));
$t->check('the row is unchanged and still MAY_HAVE_RUN', $before === intentFixtureRow($pdo, $fixture['target']['guid']) && 'MAY_HAVE_RUN' === $before['dpiStatus']);

// The same outcome can be stored once the other writer is gone. Report an
// unexpected failure through FogChecks so it does not hide earlier assertions.
try {
    Intent::finish($ticket, true, 'ldap_success');
    $t->check('storing the outcome again succeeds', 'SUCCEEDED' === intentFixtureStatus($pdo, $fixture['target']['guid']));
} catch (\Throwable $e) {
    $t->check('storing the outcome again succeeds: ' . $e->getMessage(), false);
}

$t->finish();
