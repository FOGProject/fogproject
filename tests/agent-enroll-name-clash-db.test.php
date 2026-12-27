<?php
/**
 * An agent enrollment never binds to a host that took its name (#2928,
 * scorecard row 76).
 *
 * THE BUG THIS GUARDS. Enrollment::_createPendingHost() picks a free name
 * with an exists() loop, then saved the host with the upsert (INSERT ... ON
 * DUPLICATE KEY UPDATE) on `hostName`. A host that took the name between the
 * loop and the save was not refused: it was set to pending, lost its image
 * and took the caller's MAC as a primary MAC, and the enrollment row bound to
 * its id, so an enrollment token could issue a certificate for it.
 *
 * Now the save is a plain INSERT. The clash throws a 409 RuntimeException
 * with the reason `enrollment_host_name_taken`, which Route::agentEnroll()
 * answers as {"status":"error","reason":...}. Nothing was written, so the
 * agent's next poll runs the loop again and picks the next free name.
 *
 * This drives the real Enrollment::handle() against a real scratch database
 * (tests/lib/api-write-safety-db.php), in process. The control runs first:
 * the race seam in tests/lib/api-route-cgi.php fires once per process.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/agent-enroll-name-clash-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent enroll name clash: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Agent\Enrollment;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('agent-enroll-name-clash-db');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
// Creating a pending host reaches MACAddress, which logs through FOGCore.
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

/**
 * A fresh enrollment request: its own key, and a poll that answers
 * "<code> <status> <reason>" or "<code> <exception message>".
 *
 * @param string $name the hostname the agent sends
 * @param string $mac  the machine's MAC
 *
 * @return array [poll closure, key fingerprint]
 */
$client = static function ($name, $mac) {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_csr_export(openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']), $csr);
    $body = [
        'protocol' => 1,
        'csr_pem' => $csr,
        'identity' => ['system_uuid' => '', 'system_serial' => '', 'macs' => [$mac]],
        'hostname' => $name,
        'token' => '',
    ];

    return [
        static function () use ($body) {
            try {
                list($code, $payload) = Enrollment::handle($body, '203.0.113.9');

                return $code . ' ' . ($payload['status'] ?? '') . ' ' . ($payload['reason'] ?? '');
            } catch (\RuntimeException $e) {
                return $e->getCode() . ' ' . $e->getMessage();
            }
        },
        Enrollment::fingerprint($csr),
    ];
};
$enrollRows = static function ($fingerprint) use ($pdo) {
    $s = $pdo->prepare('SELECT COUNT(*) FROM `agentEnrollment` WHERE `aeFingerprint` = ?');
    $s->execute([$fingerprint]);

    return (int)$s->fetchColumn();
};
$hostByName = static function ($name) use ($pdo) {
    $s = $pdo->prepare('SELECT `hostDesc`, `hostPending` FROM `hosts` WHERE `hostName` = ?');
    $s->execute([$name]);

    return $s->fetch(\PDO::FETCH_ASSOC);
};

// Control: a free name becomes a pending host.
list($poll, $fp) = $client('free-agent', '02:00:00:00:48:f1');
$answer = $poll();
$t->check('control: a free name enrolls as pending (got: ' . $answer . ')', 0 === strpos($answer, '202 pending'));
$row = $hostByName('free-agent');
$t->check('control: the pending host exists', false !== $row && 1 === (int)$row['hostPending']);
$t->check('control: the enrollment row is stored', 1 === $enrollRows($fp));
// #3089: it enrolled here, so it belongs to this server.
$t->check(
    'control: the pending host is marked local',
    'local' === $pdo->query("SELECT `hostExportOrigin` FROM `hosts` WHERE `hostName` = 'free-agent'")->fetchColumn()
);

// The race, last: the name is free when the loop looks, taken when the host
// is inserted.
$r1 = '02:00:00:00:48:c1';
list($poll, $fp) = $client('race-agent', $r1);
putenv('SNAP_RACE_MATCH=/^\s*INSERT INTO `hosts`/');
putenv(
    'SNAP_RACE_SQL=INSERT INTO `hosts` (`hostName`, `hostDesc`, `hostPending`) '
    . "VALUES ('race-agent', 'rival approved', 0)"
);
putenv('SNAP_RACE_OWN_CONN=1');
$answer = $poll();
putenv('SNAP_RACE_MATCH');
putenv('SNAP_RACE_SQL');
putenv('SNAP_RACE_OWN_CONN');
$t->check(
    'race: answers 409 enrollment_host_name_taken (got: ' . $answer . ')',
    '409 enrollment_host_name_taken' === $answer
);
$rival = $hostByName('race-agent');
$t->check(
    'race: the rival keeps its description and stays approved',
    false !== $rival && 'rival approved' === $rival['hostDesc'] && 0 === (int)$rival['hostPending']
);
$t->check('race: no enrollment row was stored', 0 === $enrollRows($fp));
$t->check(
    'race: the caller MAC is not bound to the rival',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `hostMAC` WHERE `hmMAC` = '" . $r1 . "'")->fetchColumn()
);

// The next poll heals: the loop sees the rival and picks the next name.
$answer = $poll();
$t->check('retry: the next poll answers pending (got: ' . $answer . ')', 0 === strpos($answer, '202 pending'));
$next = $hostByName('race-agent-1');
$t->check('retry: a pending host named race-agent-1 exists', false !== $next && 1 === (int)$next['hostPending']);

// The primary MAC row fails to store (#2968): a trigger refuses it. The host
// row is written; Host::save() reports the failure and no enrollment binds.
list($poll, $fp) = $client('nomac-agent', '02:00:00:00:48:e1');
$pdo->exec(
    'CREATE TRIGGER `fog_test_refuse_primary` BEFORE INSERT ON `hostMAC` FOR EACH ROW '
    . "BEGIN IF NEW.`hmPrimary` = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END"
);
$answer = $poll();
$direct = (new \FOG\Items\Host())
    ->set('name', 'nomac-direct')
    ->set('description', '')
    ->addPriMAC('02:00:00:00:48:e2')
    ->plainInsert()
    ->save();
$pdo->exec('DROP TRIGGER `fog_test_refuse_primary`');
$t->check('primary MAC fails: Host::save() returns false', false === $direct);
$t->check(
    'primary MAC fails: enrollment answers 409 enrollment_host_save_failed (got: ' . $answer . ')',
    '409 enrollment_host_save_failed' === $answer
);
$t->check('primary MAC fails: no enrollment row was stored', 0 === $enrollRows($fp));
$t->check('primary MAC fails: no MAC-less pending host is left behind', false === $hostByName('nomac-agent'));

$t->finish();
