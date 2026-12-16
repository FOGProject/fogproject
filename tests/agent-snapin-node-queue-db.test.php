<?php
/**
 * Snapins::queue() and the snapin node source, on a real server (#2874, 5a).
 *
 * Drives the real queue() against real tables: a host with a queued snapin
 * task, a storage node in the snapin's group that the host's network scope
 * names, with serveHttps and a pin. It checks:
 *
 *  - an agent that does not declare the feature (queue() with its defaults, or
 *    with the flag false) gets entries with no `source` key, and the secret
 *    row is never made for it: the old-agent case, and the silent-failure
 *    side of the handshake;
 *  - an agent that declares the feature, from an address in the scope, gets
 *    `source` with the node's url and pin, and a token that is the
 *    deterministic HMAC of the task, host and snapin under the stored secret;
 *  - two polls give the same block (the revision does not move);
 *  - an address outside every scope gets no `source`.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_snapinnode_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/agent-snapin-node-queue-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent snapin node queue DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

FogTestHarness::boot('agent-snapin-node-queue-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_snapinnode_test_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
register_shutdown_function(static function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
});
$pdo = new \PDO(
    directoryTestDsn($db),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]
);
// The fixture rows name only the columns the case reads.
$pdo->exec("SET SESSION sql_mode=''");
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';

use FOG\Agent\Snapins;
use FOG\Items\Host;

$t = new FogChecks();

$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table => $spec) {
    if (empty($spec['create'])) {
        continue;
    }
    $pdo->exec(portableCreate($pdo, $spec['create']));
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

directoryTestBindPdodb($pdo);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_HOST_IDENTIFY_SMBIOS', 'off')");

$pin = str_repeat('A', 43) . '=';
$queued = (int)Snapins::getQueuedState();
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'snapin-node-host')");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '02:46:00:00:00:01', 1, 0)");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
// 10.9.0.5 is not an address of this machine, so the node is offered.
$pdo->exec(
    // ip, path, ftppath, user and pass are the fields a StorageNode needs to be valid.
    "INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, "
    . "ngmIsEnabled, ngmHostname, ngmMaxClients, ngmSnapinPath, ngmWebroot, ngmServeHttps, ngmTlsPin) VALUES "
    . "(5, 'site-node', 1, '/images', '/images', 'fogproject', 'x', '1', '10.9.0.5', 10, '/opt/fog/snapins', 'fog', 1, '$pin')"
);
$pdo->exec("INSERT INTO snapins (sID, sName, sFilePath) VALUES (2, 'probe', 'probe.exe')");
$pdo->exec("INSERT INTO snapinGroupAssoc (sgaSnapinID, sgaStorageGroupID, sgaPrimary) VALUES (2, 1, '1')");
$pdo->exec(
    "INSERT INTO networkScopes (nsID, nsName, nsKind, nsNetwork, nsPrefix, nsRangeStart, nsRangeEnd, nsEnabled) "
    . "VALUES (1, 'site', 'relay', '192.168.50.0', 24, '192.168.50.10', '192.168.50.200', 1)"
);
$pdo->exec('INSERT INTO networkScopeNodes (nsnScopeID, nsnNodeID) VALUES (1, 5)');
$pdo->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (5, 1, $queued)");
$pdo->exec("INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID) VALUES (1, 5, $queued, 2)");

$secretRows = function () use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM globalSettings WHERE settingKey='FOG_AGENT_CONTENT_SECRET'")->fetchColumn();
};
$host = function () {
    return new Host(1);
};

// (a) No feature: no `source`, and no secret is made.
$entries = Snapins::queue($host());
$t->check('premise: the host has one queued snapin entry', 1 === count($entries) && 1 === $entries[0]['task']);
$t->check('no feature (queue() defaults): the entry has no source key', !array_key_exists('source', $entries[0]));
$entries = Snapins::queue($host(), false, '192.168.50.7');
$t->check('feature flag false, address in the scope: no source key', 1 === count($entries) && !array_key_exists('source', $entries[0]));
$t->check('an agent without the feature never makes the secret', 0 === $secretRows());

// (b) The feature, an address in the scope: a source block.
$entries = Snapins::queue($host(), true, '192.168.50.7');
$source = $entries[0]['source'] ?? null;
$t->check(
    'feature and an address in the scope: source has url, pin and token',
    is_array($source) && ['url', 'pin', 'token'] === array_keys($source)
);
$t->check(
    'the url names the node and the task',
    'https://10.9.0.5/fog/service/content.php?kind=snapin&task=1' === ($source['url'] ?? null)
);
$t->check('the pin is the node\'s pin', $pin === ($source['pin'] ?? null));
$stored = (string)$pdo->query("SELECT settingValue FROM globalSettings WHERE settingKey='FOG_AGENT_CONTENT_SECRET'")->fetchColumn();
$t->check('the secret row was made, once, in the FOG Agent category', 1 === $secretRows() && 64 === strlen($stored));
$t->check(
    'the token is the HMAC of task 1, host 1, snapin 2 under the key of node 5 (#2998)',
    Snapins::contentToken(1, 1, 2, Snapins::nodeContentKey(5, $stored)) === ($source['token'] ?? null)
    && Snapins::contentToken(1, 1, 2, $stored) !== ($source['token'] ?? null)
);

// (c) A second poll is the same block.
$again = Snapins::queue($host(), true, '192.168.50.7');
$t->check('a second poll gives the same entries (the revision does not move)', $again === $entries);
$t->check('and does not make a second secret', 1 === $secretRows());

// (d) An address outside every scope: no source.
$entries = Snapins::queue($host(), true, '172.31.0.9');
$t->check('an address outside every scope: no source key', 1 === count($entries) && !array_key_exists('source', $entries[0]));

$t->finish();
