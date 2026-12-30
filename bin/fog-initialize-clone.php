#!/usr/bin/env php
<?php
/**
 * Give an offline FOG database clone its own export identity.
 *
 * PHP version 7.4+
 *
 * @category Utility
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Rotate a schema-current clone with a verified previous export identity.
 *
 * @param PDO    $pdo      The isolated clone connection.
 * @param string $expected The old export server ID.
 *
 * @return array The new identity and counts, without credential material.
 */
function fogInitializeClone(\PDO $pdo, string $expected): array
{
    $tables = [
        'peerExportIdentity', 'hosts', 'groups', 'deletedObjects', 'remoteServers',
        'remoteImages', 'remoteImageOffers', 'remoteApplyPeers', 'remoteApplyObjects', 'apiTokens', 'oauthClients', 'globalSettings', 'users',
    ];
    $engine = $pdo->prepare(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('
        . implode(',', array_fill(0, count($tables), '?')) . ')'
    );
    $engine->execute($tables);
    if ($engine->fetchAll(\PDO::FETCH_COLUMN) !== array_fill(0, count($tables), 'InnoDB')) {
        throw new \LogicException('The database must have the complete transactional FOG schema.');
    }
    $schema = $pdo->query(
        "SELECT COUNT(*) FROM schemaNamedSteps WHERE snsID IN ('gh3089-peer-export', 'gh3089-peer-export-origins')"
    );
    if (2 !== (int)$schema->fetchColumn()) {
        throw new \LogicException('Apply the Remote FOG export schema before initializing the clone.');
    }

    $pdo->beginTransaction();
    try {
        $previous = $pdo->query('SELECT peiServerID FROM peerExportIdentity WHERE peiSlot = 1 FOR UPDATE')->fetchColumn();
        if ($expected !== $previous) {
            throw new \LogicException("The database's current server ID differs from --expect-server-id. No changes were made.");
        }
        $id = bin2hex(random_bytes(16));
        if ($id === $previous) {
            throw new \RuntimeException('The generated ID matched the source.');
        }
        $pdo->prepare('UPDATE peerExportIdentity SET peiServerID = ? WHERE peiSlot = 1')->execute([$id]);
        $hosts = $pdo->exec("UPDATE hosts SET hostExportOrigin = 'unknown' WHERE hostExportOrigin <> 'unknown'");
        $groups = $pdo->exec("UPDATE `groups` SET groupExportOrigin = 'unknown' WHERE groupExportOrigin <> 'unknown'");
        // A restore must not bring back ownership from before the rotation.
        $pdo->exec(
            "UPDATE deletedObjects SET doSnapshot = CASE"
            . " WHEN JSON_VALID(doSnapshot) AND doType = 'host'"
            . " THEN JSON_SET(doSnapshot, '$.root.row.hostExportOrigin', 'unknown')"
            . " WHEN JSON_VALID(doSnapshot) AND doType = 'group'"
            . " THEN JSON_SET(doSnapshot, '$.root.row.groupExportOrigin', 'unknown')"
            . " ELSE doSnapshot END WHERE doType IN ('host', 'group')"
        );
        $pairs = $pdo->exec(
            "UPDATE remoteServers SET rsEnabled = 0, rsPin = '', rsPendingPin = '', rsTokenCipher = NULL,"
            . ' rsPeerApprovalPull = 0, rsPeerApprovalTokenID = NULL, rsLastContact = NULL, rsUnreachableSince = NULL,'
            . " rsLastError = '', rsPullAll = 0, rsPullAllUser = 0, rsPullAllError = ''"
        );
        // The reasons were written for the user of the source server.
        $pdo->exec("DELETE FROM remoteImageOffers WHERE rioReason <> ''");
        // riWasEnabled stays: the first pull of a new pairing enables the image
        // by it, so a 0 would leave a good image disabled.
        $pdo->exec('UPDATE remoteImages SET riAuto = 0, riPullRequested = 0');
        // The clone has a new identity, so the source's bindings are not its own.
        $pdo->exec('DELETE FROM remoteApplyPeers');
        $pdo->exec('DELETE FROM remoteApplyObjects');
        $hasSchedules = $pdo->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='remoteApplySchedules'")->fetchColumn();
        if (false !== $hasSchedules) {
            if ('InnoDB' !== $hasSchedules) {
                throw new \LogicException('The schedule table must be transactional.');
            }
            $pdo->exec('DELETE FROM remoteApplySchedules');
        }
        $tokens = $pdo->exec('DELETE FROM apiTokens');
        $clients = $pdo->exec('DELETE FROM oauthClients');
        $pdo->exec("UPDATE users SET uAPIToken = '' WHERE uAPIToken <> ''");
        // Not '': an empty server token accepts a request with no token header,
        // so a user name and password alone would open the API. The hash of a
        // random value that nobody keeps refuses every token until an
        // administrator makes a new one.
        $pdo->prepare("UPDATE globalSettings SET settingValue = ? WHERE settingKey = 'FOG_API_TOKEN'")
            ->execute(['sha256:' . hash('sha256', random_bytes(32))]);
        $pdo->commit();
        return compact('id', 'hosts', 'groups', 'tokens', 'clients', 'pairs');
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$usage = "Usage: php bin/fog-initialize-clone.php --offline --socket PATH --database NAME"
    . " --expect-server-id ID [--user USER] [--password-stdin]\n";
$opts = getopt('', ['offline', 'socket:', 'database:', 'expect-server-id:', 'user:', 'password-stdin', 'help'], $rest);
if (isset($opts['help'])) {
    fwrite(STDOUT, $usage);
    exit(0);
}
$socket = $opts['socket'] ?? null;
$database = $opts['database'] ?? null;
$expected = $opts['expect-server-id'] ?? null;
$user = $opts['user'] ?? 'root';
if (false !== ($opts['offline'] ?? null) || $rest !== $argc
    || !is_string($socket) || 1 !== preg_match('#^/[^;=\x00-\x1f]+$#D', $socket)
    || 'socket' !== @filetype($socket)
    || !is_string($database) || 1 !== preg_match('/^[a-zA-Z0-9_-]+$/D', $database)
    || !is_string($expected) || 1 !== preg_match('/^[0-9a-f]{32}$/D', $expected)
    || !is_string($user) || '' === $user
) {
    fwrite(STDERR, $usage);
    exit(2);
}
$line = isset($opts['password-stdin']) ? fgets(STDIN) : '';
if (false === $line) {
    fwrite(STDERR, "No database password was supplied on standard input.\n");
    exit(2);
}

try {
    $pdo = new \PDO(
        'mysql:unix_socket=' . $socket . ';dbname=' . $database . ';charset=utf8mb4',
        $user,
        rtrim($line, "\r\n"),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
    );
    unset($line);
    $result = fogInitializeClone($pdo, $expected);
    printf("New server ID: %s\n", $result['id']);
    printf(
        "Marked %d hosts and %d groups unknown. Revoked %d API tokens and %d OAuth clients. Cleared %d pairings.\n",
        $result['hosts'],
        $result['groups'],
        $result['tokens'],
        $result['clients'],
        $result['pairs']
    );
} catch (\LogicException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, "Clone initialization failed. Verify the offline database and its schema before retrying.\n");
    exit(1);
}
