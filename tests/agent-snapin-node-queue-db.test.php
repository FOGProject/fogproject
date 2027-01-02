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

// commons/base.inc.php gives PHP 7.4 this function. The test does not load it,
// and SnapinClient::json() calls the function.
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle)
    {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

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
use FOG\Agent\State;
use FOG\Base\FOGBase;
use FOG\Client\Jobs;
use FOG\Client\SnapinClient;
use FOG\Items\Host;
use FOG\Items\TaskType;
use FOG\Net\FOGURLRequests;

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

// Test both native client responses after host authentication. Admission and
// transport have their own tests. The same saved queue is used for both polls.
$module = $pdo->prepare('INSERT INTO modules (id, name, short_name) VALUES (?, ?, ?)');
$module->execute([1, 'Task reboot', 'taskreboot']);
$module->execute([2, 'Snapin client', 'snapinclient']);
$setting = $pdo->prepare('INSERT INTO globalSettings (settingKey, settingValue) VALUES (?, ?)');
foreach (['AUTOLOGOFF', 'HOSTNAMECHANGER', 'HOSTREGISTER', 'POWERMANAGEMENT', 'PRINTERMANAGER',
    'SNAPIN', 'SOFTWARE', 'TASKREBOOT', 'USERTRACKER'] as $name
) {
    $setting->execute(['FOG_CLIENT_' . $name . '_ENABLED', in_array($name, ['SNAPIN', 'TASKREBOOT'], true) ? '1' : '0']);
}
$payloadDir = sys_get_temp_dir() . '/' . $db;
mkdir($payloadDir);
$payload = $payloadDir . '/probe.exe';
file_put_contents($payload, 'snapin fixture');
register_shutdown_function(static function () use ($payload, $payloadDir): void {
    unlink($payload);
    rmdir($payloadDir);
});
$pdo->prepare("UPDATE nfsGroupMembers SET ngmIsMasterNode = '1', ngmSnapinPath = ? WHERE ngmID = 5")
    ->execute([$payloadDir]);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends FOGURLRequests {
    public function isAvailable($urls, $timeout = 30, $port = -1): array
    {
        return [true];
    }
});
$type = $pdo->prepare('INSERT INTO taskTypes (ttID, ttName, ttType, ttIcon) VALUES (?, ?, ?, ?)');
foreach ([TaskType::DEPLOY => 'Deploy', TaskType::CAPTURE => 'Capture', TaskType::SINGLE_SNAPIN => 'Snapin'] as $id => $name) {
    $type->execute([$id, $name, 'fog', 'i']);
}
$agentHost = static function (): Host {
    return new class (1) extends Host {
        public function resolvedModules()
        {
            return [1, 2];
        }
    };
};
$jobs = (new \ReflectionClass(Jobs::class))->newInstanceWithoutConstructor();
$legacy = (new \ReflectionClass(SnapinClient::class))->newInstanceWithoutConstructor();
$insertTask = $pdo->prepare(
    'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskCreateTime) VALUES (?, ?, 1, ?, ?, ?)'
);
$deploy = [83, 'z-first', 1, TaskType::DEPLOY, '2026-01-01 10:00:00'];
$capture = [84, 'a-second', 1, TaskType::CAPTURE, '2026-01-01 10:00:01'];
$snapin = [85, 'a-snapin', 1, TaskType::SINGLE_SNAPIN, '2026-01-01 10:00:02'];
$runningDeploy = array_replace($deploy, [2 => 3]);
$runningSnapin = array_replace($snapin, [2 => 3]);
$cases = [
    'P01 running snapin' => [[$deploy, $runningSnapin], 3, null, true],
    'P02 running deploy' => [[$runningDeploy, $snapin], 1, null, false],
    'P03 queued deploy' => [[$deploy, $snapin], 1, 83, false],
    'P04 deploy without capacity' => [[$deploy, $snapin], 1, 83, false],
    'P05 queued capture' => [[$capture, $snapin], 1, 84, false],
    'P06 names reversed' => [[$capture, $deploy, $snapin], 1, 83, false],
    'P07 earlier snapin canceled by deploy' => [[$deploy, array_replace($snapin, [2 => 5])], 5, 83, false],
    'P08a refused capture leaves queued snapin' => [[$snapin], 1, null, true],
    'P08b explicit cancellation before capture' => [[$capture, array_replace($snapin, [2 => 5])], 5, 84, false],
    'P09a canceled deploy releases snapin' => [[array_replace($deploy, [2 => 5]), $snapin], 1, null, true],
    'P09b completed deploy releases snapin' => [[array_replace($deploy, [2 => 4]), $snapin], 1, null, true],
    'P10 standalone deploy' => [[$deploy], 5, 83, false],
    'P10 standalone capture' => [[$capture], 5, 84, false],
    'P10 standalone snapin' => [[$snapin], 1, null, true],
];
foreach ($cases as $label => [$tasks, $jobState, $rebootID, $snapinReady]) {
    $pdo->exec('DELETE FROM tasks');
    foreach ($tasks as $task) {
        $insertTask->execute($task);
    }
    $capacity = 'P04 deploy without capacity' === $label ? 0 : 10;
    $pdo->exec("UPDATE nfsGroupMembers SET ngmMaxClients = $capacity WHERE ngmID = 5");
    $pdo->exec("UPDATE snapinJobs SET sjTaskID = 85, sjStateID = $jobState WHERE sjID = 5");
    $pdo->exec("UPDATE snapinTasks SET stState = $jobState WHERE stID = 1");

    $state = State::desired($agentHost());
    $agentJobs = $state['snapins'] ?? null;
    $t->check(
        "$label: Agent reboot task, and exact snapin task when ready",
        array_key_exists('task', $state) && ($state['task']['id'] ?? null) === $rebootID
        && is_array($agentJobs) && ($snapinReady ? 1 === ($agentJobs[0]['task'] ?? null) : [] === $agentJobs)
    );

    FOGBase::$Host = $host();
    FOGBase::$scriptname = 'jobs.php';
    $jobAnswer = $jobs->json();
    FOGBase::$scriptname = 'snapins.checkin.php';
    // The legacy client reads the serialized response, not the PHP value.
    $snapinAnswer = json_decode(json_encode($legacy->json(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    $t->check(
        "$label: Legacy reboot response and unchanged snapin task ID",
        (null === $rebootID ? ['error' => 'nj'] : ['job' => 'ok']) === $jobAnswer
        && ($snapinReady
            ? is_array($snapinAnswer) && 1 === (int)($snapinAnswer['snapins'][0]['jobtaskid'] ?? 0)
            : ['error' => 'it'] === $snapinAnswer)
    );
}

// A canceled parent can still have a live job after a failed job update.
// The job must never be shipped to the pre-deployment OS on either path.
$pdo->exec('DELETE FROM tasks');
$insertTask->execute(array_replace($deploy, [2 => 5]));
$pdo->exec('UPDATE snapinJobs SET sjTaskID = 83, sjStateID = 1 WHERE sjID = 5');
$pdo->exec('UPDATE snapinTasks SET stState = 1 WHERE stID = 1');
$state = State::desired($agentHost());
FOGBase::$Host = $host();
$t->check('a leftover job of a canceled deploy is withheld from the Agent', [] === ($state['snapins'] ?? null));
$t->check('a leftover job of a canceled deploy is withheld from the Legacy Client', ['error' => 'ns'] === $legacy->json());
$t->check('the refused client polls left the child queued', 1 === (int)$pdo->query('SELECT stState FROM snapinTasks WHERE stID = 1')->fetchColumn());

// Standalone jobs can have IDs in a different order than their owning tasks.
$pdo->exec('DELETE FROM tasks');
$insertTask->execute($snapin);
$insertTask->execute([86, 'z-older-snapin', 1, TaskType::SINGLE_SNAPIN, '2026-01-01 09:00:00']);
$pdo->exec('UPDATE snapinJobs SET sjTaskID = 85, sjStateID = 1 WHERE sjID = 5');
$pdo->exec('INSERT INTO snapinJobs (sjID, sjHostID, sjStateID, sjTaskID) VALUES (6, 1, 1, 86)');
$pdo->exec('INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID) VALUES (2, 6, 1, 2)');
$state = State::desired($agentHost());
$t->check('P06: Agent offers the job of the older standalone task', 2 === ($state['snapins'][0]['task'] ?? null));
FOGBase::$Host = $host();
$answer = json_decode(json_encode($legacy->json(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
$t->check('P06: legacy offers the same job with its original task ID', 2 === (int)($answer['snapins'][0]['jobtaskid'] ?? 0));
$t->check('P06: the younger job stays queued', 1 === (int)$pdo->query('SELECT sjStateID FROM snapinJobs WHERE sjID = 5')->fetchColumn());

$t->finish();
