<?php
/**
 * Offline Remote FOG clone initialization on a scratch database.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP clone initialization: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/named-schema-db.php';
require dirname(__DIR__) . '/bin/fog-initialize-clone.php';

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('initialize-clone-db');
apiRouteBindRealDb($database);

try {
    fogInitializeClone($pdo, str_repeat('a', 32));
    $t->check('the command requires a recorded export schema', false);
} catch (\LogicException $e) {
    $t->check('the command requires a recorded export schema',
        'Apply the Remote FOG export schema before initializing the clone.' === $e->getMessage());
}
// The manifest already provides the other tables. Run the actual export steps
// so the clone operates on an identity and ledger produced by the updater.
$exportSteps = ['gh3089-peer-export', 'gh3089-peer-export-origins'];
$ledger = $pdo->prepare("INSERT INTO schemaNamedSteps (snsID, snsFogVersion) VALUES (?, 'test')");
foreach (array_diff(\FOG\Items\Schema::namedIds(), $exportSteps) as $step) {
    $ledger->execute([$step]);
}
$sink = new NamedErrorSink();
$migration = \FOG\Items\Schema::runNamedSteps(namedExecutor($sink));
$oldId = (string)$pdo->query('SELECT peiServerID FROM peerExportIdentity WHERE peiSlot = 1')->fetchColumn();
if (!$t->check('the merged export migrations provide the identity and ledger used by the command',
    $exportSteps === $migration['ran'] && null === $migration['error'] && null === $migration['failed']
    && 1 === preg_match('/^[0-9a-f]{32}$/D', $oldId))) {
    $t->finish();
}
$pdo->exec("INSERT INTO hosts (hostName, hostExportOrigin) VALUES ('source-host', 'local'), ('imported-host', 'imported')");
$pdo->exec("INSERT INTO `groups` (groupName, groupExportOrigin) VALUES ('source-group', 'local')");
$pdo->exec(
    "INSERT INTO deletedObjects (doType, doObjectID, doName, doSnapshot, doDeletedAt) VALUES"
    . " ('host', 7, 'deleted', '{\"root\":{\"row\":{\"hostID\":7,\"hostExportOrigin\":\"local\"}}}', NOW())"
);
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', 'archive-namespace')");
$oldToken = 'sha256:' . hash('sha256', 'copied-token');
$pdo->exec("DELETE FROM globalSettings WHERE settingKey = 'FOG_API_TOKEN'");
$pdo->prepare("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_API_TOKEN', ?)")->execute([$oldToken]);
$pdo->exec(
    "INSERT INTO oauthClients (ocClientID, ocSecretHash, ocUserID, ocName, ocScopes) VALUES"
    . " ('synthetic-client', 'test-hash', 1, 'fixture', '[]')"
);
$pdo->exec(
    "INSERT INTO remoteServers (rsName, rsURL, rsPin, rsPendingPin, rsTokenCipher, rsPeerApprovalPull, rsPeerApprovalTokenID,"
    . ' rsPullAll, rsPullAllUser, rsPullAllError) VALUES'
    . " ('peer', 'https://peer.example.test', 'fixture-pin', 'pending-pin', 'fixture-cipher', 1, 1, 1, 1, 'the refusal')"
);
$pdo->exec("INSERT INTO remoteImageOffers VALUES (1, 7, ''), (1, 8, 'An image named x exists already.')");
$pdo->exec("INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID, riAuto, riPullRequested)"
    . " VALUES (1, 7, 9, 1, 1)");
$pdo->exec("INSERT INTO remoteApplyPeers (rapServerID, rapRemoteID) VALUES ('" . str_repeat('c', 32) . "', 1)");
$pdo->exec("INSERT INTO remoteApplyObjects VALUES ('" . str_repeat('c', 32) . "', 'host', 7, 2, '{}', '{}', 0)");
$pdo->exec("INSERT INTO remoteApplySchedules (rasRemoteID,rasEnabled) VALUES (1,1)");

$checksums = static function () use ($pdo): array {
    return $pdo->query(
        'CHECKSUM TABLE peerExportIdentity, hosts, `groups`, deletedObjects, remoteServers, remoteImages, remoteImageOffers,'
        . ' remoteApplyPeers, remoteApplyObjects, remoteApplySchedules,'
        . ' apiTokens, oauthClients, users, globalSettings'
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$baseline = $checksums();
$refused = static function (\PDO $pdo, string $id): bool {
    try {
        fogInitializeClone($pdo, $id);
    } catch (\LogicException $e) {
        return true;
    }
    return false;
};
$t->check('a mismatched source ID changes nothing', $refused($pdo, str_repeat('b', 32)) && $baseline === $checksums());
$pdo->exec("CREATE TRIGGER clone_rollback BEFORE DELETE ON oauthClients FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rollback'");
$rolledBack = false;
try {
    fogInitializeClone($pdo, $oldId);
} catch (\PDOException $e) {
    $rolledBack = true;
}
$t->check('a late revocation failure rolls back the ID, origins and credentials', $rolledBack && $baseline === $checksums());
$pdo->exec('DROP TRIGGER clone_rollback');
$result = fogInitializeClone($pdo, $oldId);
$id = $pdo->query('SELECT peiServerID FROM peerExportIdentity WHERE peiSlot = 1')->fetchColumn();
$t->check('server identity rotates while the storage UUID stays stable',
    $result['id'] === $id && $oldId !== $id && 1 === preg_match('/^[0-9a-f]{32}$/D', $id)
    && 'archive-namespace' === $pdo->query("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_UUID'")->fetchColumn());
$t->check('all live origins and inherited recycle entries become unknown',
    2 === $result['hosts'] && 1 === $result['groups']
    && ['unknown', 'unknown'] === $pdo->query('SELECT hostExportOrigin FROM hosts ORDER BY hostID')->fetchAll(\PDO::FETCH_COLUMN)
    && 'unknown' === $pdo->query('SELECT groupExportOrigin FROM `groups`')->fetchColumn()
    && 'unknown' === json_decode($pdo->query('SELECT doSnapshot FROM deletedObjects')->fetchColumn(), true)['root']['row']['hostExportOrigin']);
$t->check('REST Bearer credentials, OAuth minting and legacy tokens are revoked',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM apiTokens')->fetchColumn()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM oauthClients')->fetchColumn()
    && 0 === (int)$pdo->query("SELECT COUNT(*) FROM users WHERE uAPIToken <> ''")->fetchColumn());
$newToken = (string)$pdo->query("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_API_TOKEN'")->fetchColumn();
$t->check('the server API token matches neither the copied token nor a request without one',
    $oldToken !== $newToken && 1 === preg_match('/^sha256:[0-9a-f]{64}$/D', $newToken));
$t->check('the copied pairing has no confirmed pin, credential, or automatic pull',
    1 === (int)$pdo->query("SELECT COUNT(*) FROM remoteServers WHERE rsEnabled = 0 AND rsPin = ''"
        . " AND rsPendingPin = '' AND rsTokenCipher IS NULL AND rsPeerApprovalPull = 0 AND rsPeerApprovalTokenID IS NULL")->fetchColumn()
    && 1 === (int)$pdo->query('SELECT COUNT(*) FROM remoteImages WHERE riAuto = 0 AND riPullRequested = 0 AND riWasEnabled = 1')->fetchColumn());
$t->check('the copied pairing does not pull all images and names no user for it',
    ['rsPullAll' => 0, 'rsPullAllUser' => 0, 'rsPullAllError' => '']
        == $pdo->query('SELECT rsPullAll, rsPullAllUser, rsPullAllError FROM remoteServers')->fetch(\PDO::FETCH_ASSOC));
$t->check('the handled images stay handled, and the reasons for another user are gone',
    [7] == $pdo->query('SELECT rioRemoteImageID FROM remoteImageOffers')->fetchAll(\PDO::FETCH_COLUMN));
$t->check('the clone holds no server ID and no binding of a peer',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM remoteApplyPeers')->fetchColumn()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM remoteApplyObjects')->fetchColumn());
$t->check('the independent clone inherits no scheduled Apply configuration or approval',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM remoteApplySchedules')->fetchColumn());
$after = $checksums();
$t->check('repeating the command with the former server ID leaves the clone alone', $refused($pdo, $oldId) && $after === $checksums());
if (preg_match('/(?:^mysql:|;)unix_socket=([^;]+)/', (string)getenv('FOG_TEST_DSN'), $match)) {
    $args = [
        PHP_BINARY, dirname(__DIR__) . '/bin/fog-initialize-clone.php',
        '--socket', $match[1], '--database', $database, '--expect-server-id', $id,
        '--user', (string)(getenv('FOG_TEST_USER') ?: 'root'), '--password-stdin',
    ];
    $run = static function (array $command): array {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to launch the clone CLI.');
        }
        fwrite($pipes[0], (string)getenv('FOG_TEST_PASS') . "\n");
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $out, $error];
    };
    [$code] = $run($args);
    $t->check('the CLI requires explicit offline confirmation', 2 === $code && $after === $checksums());
    [$code, $out, $error] = $run(array_merge($args, ['--offline']));
    $next = $pdo->query('SELECT peiServerID FROM peerExportIdentity WHERE peiSlot = 1')->fetchColumn();
    $t->check('the native CLI initializes the isolated unix-socket database: ' . $error,
        0 === $code && $id !== $next && false !== strpos((string)$out, 'New server ID: ' . $next));
}
$t->finish();
