<?php
/**
 * Calls DirectoryPlacementIntent::finish() once for a ticket the parent test
 * prepared and dispatched. Prints its connection ID, then its result as JSON.
 * Scratch DB only.
 *
 * Usage: php agent-directory-intent-finish-worker.php '<ticket json>'
 */
$input = isset($argv[1]) ? json_decode($argv[1], true) : null;
if (!is_array($input) || !isset($input['ticket']['guid_hex'])) {
    fwrite(STDERR, "invalid intent finish worker arguments\n");
    exit(2);
}

try {
    require_once dirname(__DIR__) . '/lib/directory-db-connect.php';
    FogTestHarness::boot('agent-directory-intent-finish-worker');
    $pdo = directoryTestPdo();
    directoryTestBindPdodb($pdo);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 30');
    $identity = $pdo->query('SELECT CONNECTION_ID()');
    $connectionId = (int)$identity->fetchColumn();
    $identity->closeCursor();
    fwrite(STDOUT, $connectionId . "\n");
    fflush(STDOUT);
    $ticket = $input['ticket'];
    $ticket['guid'] = hex2bin($ticket['guid_hex']);
    unset($ticket['guid_hex']);

    $reason = '';
    $code = 0;
    $mysqlCode = null;
    try {
        FOG\Agent\DirectoryPlacementIntent::finish($ticket, true, 'ldap_success');
    } catch (\Throwable $e) {
        $reason = $e->getMessage();
        $code = $e->getCode();
        $previous = $e->getPrevious();
        if ($previous instanceof \PDOException) {
            $mysqlCode = $previous->errorInfo[1] ?? null;
        }
    }
    echo json_encode([
        'reason' => $reason,
        'code' => $code,
        'mysql_code' => $mysqlCode,
        'in_transaction' => $pdo->inTransaction()
    ]), "\n";
    FogTestHarness::verdict(0);
} catch (\Throwable $e) {
    fwrite(STDERR, json_encode(['class' => get_class($e), 'reason' => $e->getMessage()]) . "\n");
    exit(1);
}
