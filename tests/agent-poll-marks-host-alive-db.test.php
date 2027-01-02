<?php
/**
 * The fog-agent's poll marks its host alive, the way the legacy client does.
 *
 * Route::agentPoll() ran only the seat write (agentCheckin, version, update
 * state). The host stayed at whatever FOGPingHosts last wrote -- an ENXIO from
 * a name that does not resolve -- with an empty hostIP, so the Hosts Overview
 * listed a host that polled every minute as Offline. A poll now resets
 * hostPingCode to 0, records the request's peer address in hostIP, and leaves
 * hostLastPing and hostPingMethod alone (those columns are the pinger's).
 *
 * This runs the REAL Route::agentPoll() over HTTP on a php -S router, the same
 * fixture the directory placement test uses. Nothing here sets the state a
 * poll would set.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The scratch database is fog_directory_test_<pid>, see tests/lib/directory-db.php.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/agent-poll-marks-host-alive-db.test.php
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent poll marks host alive: FOG_TEST_DSN not set\n";
    exit(0);
}

$directoryDbName = 'agent-poll-marks-host-alive-db';
require __DIR__ . '/lib/directory-db.php';
$pdo = $GLOBALS['pdo']; // left by directory-db.php
$manifest = $GLOBALS['manifest'];
$t = new FogChecks();

// The poll route loads a Host and reads the client module switches.
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table) {
    $pdo->exec(portableCreate($pdo, $table['create']));
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
$pdo->exec('DELETE FROM tasks');
$pdo->exec('DELETE FROM hostMAC');
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary,hmPending) VALUES (7,'02:00:00:00:00:71',1,0)");
// The poll route reads the client module switches from the settings table.
foreach (['AUTOLOGOFF', 'HOSTNAMECHANGER', 'HOSTREGISTER', 'POWERMANAGEMENT', 'PRINTERMANAGER', 'SNAPIN', 'SOFTWARE', 'TASKREBOOT', 'USERTRACKER', 'CERTIFICATES'] as $module) {
    $pdo->exec("REPLACE INTO globalSettings (settingKey,settingValue) VALUES ('FOG_CLIENT_" . $module . "_ENABLED','0')");
}
$pdo->exec('CREATE TABLE IF NOT EXISTS scHoldLdapCounts (id int NOT NULL PRIMARY KEY, connects int NOT NULL, moves int NOT NULL) ENGINE=InnoDB');
$pdo->exec('REPLACE INTO scHoldLdapCounts (id,connects,moves) VALUES (1,0,0)');
$fingerprint = str_repeat('a', 64);
directorySeat($pdo, 7, $fingerprint);

// The state FOGPingHosts leaves a host whose name does not resolve: ENXIO,
// an old ping, a stale probe name, and no address. 6 is ENXIO.
$pdo->prepare(
    'UPDATE hosts SET hostName=?, hostAgentFingerprint=?, hostPingCode=?, hostPingMethod=?, '
    . 'hostIP=?, hostLastPing=?, hostLastCheckin=NULL WHERE hostID=7'
)->execute(['WS-71', $fingerprint, '6', 'tcp', '', '2026-09-01 10:00:00']);

/** POST one request through the real Route::agentPoll() on a php -S router. */
$routePoll = static function () {
    $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if (false === $probe) {
        throw new \RuntimeException('cannot reserve a local port: ' . $error);
    }
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $port = (int)substr(strrchr((string)$address, ':'), 1);
    $log = tempnam(sys_get_temp_dir(), 'fog-poll-alive-');
    $process = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fixtures/agent-directory-poll-route.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        dirname(__DIR__)
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('cannot start the poll route server');
    }
    try {
        $payload = json_encode([
            'agent_version' => '1.6.0', 'want_state' => true,
            'identity' => ['macs' => ['02:00:00:00:00:71']]
        ]);
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/json\r\nConnection: close\r\n",
            'content' => $payload, 'timeout' => 10, 'ignore_errors' => true
        ]]);
        $response = false;
        for ($attempt = 0; $attempt < 30 && false === $response; $attempt++) {
            $response = @file_get_contents('http://127.0.0.1:' . $port . '/agent-poll', false, $context);
            if (false === $response) {
                usleep(100000);
            }
        }
        $decoded = false === $response ? null : json_decode($response, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Route::agentPoll did not answer JSON: ' . substr((string)$response, 0, 2000)
                . ' log=' . substr((string)file_get_contents($log), 0, 2000));
        }
        return $decoded;
    } finally {
        proc_terminate($process);
        proc_close($process);
        @unlink($log);
    }
};

$answer = $routePoll();
$t->check('the poll answers ok', 'ok' === ($answer['status'] ?? ''));
$row = $pdo->query(
    'SELECT hostPingCode, hostPingMethod, hostIP, hostLastPing, hostLastCheckin, hostAgentCheckin FROM hosts WHERE hostID=7'
)->fetch(\PDO::FETCH_ASSOC);
$t->check('the agent check-in is stamped', !empty($row['hostAgentCheckin']));
$t->check('a poll marks the host alive: hostPingCode 0', '0' === (string)$row['hostPingCode']);
$t->check('a poll leaves the probe name to the pinger: hostPingMethod tcp', 'tcp' === (string)$row['hostPingMethod']);
$t->check('a poll records the request peer: hostIP 127.0.0.1', '127.0.0.1' === $row['hostIP']);
$t->check('a poll leaves hostLastPing to the pinger', '2026-09-01 10:00:00' === $row['hostLastPing']);
$t->check('a poll does not write the legacy hostLastCheckin', null === $row['hostLastCheckin']);

$t->finish();
