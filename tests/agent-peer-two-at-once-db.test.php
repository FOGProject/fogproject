<?php
/**
 * Two agents that a peer vouches for at the same moment do not deadlock.
 *
 * THE RISK. The peer path looked for a seat of the host with a locked search.
 * A host with no seat has no row, so the search locked a gap. Two requests can
 * hold one gap together, and then each waits for the other to insert its seat.
 * The database ends one of them, and that agent stays pending.
 *
 * Each agent is its own process and connection. Both ask the peer before
 * either opens its transaction, and the signer takes a moment.
 *
 * FOG_TEST_SERIAL: forces a lock race between two processes; CPU load from tests running beside it makes the timing flaky.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/agent-peer-two-at-once-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Agent\Enrollment;
use FOG\Service\ImagePull;
use FOG\Service\RemotePull;
use FOG\Util\RemoteSecret;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP two peer enrollments at once: FOG_TEST_DSN not set\n";
    exit(0);
}

$child = getenv('PTO_AGENT');
$base = false !== $child ? (string)getenv('PTO_BASE') : sys_get_temp_dir() . '/fog-pto-' . bin2hex(random_bytes(8));
define('FOG_PKI_DIR', $base);
define('FOG_BASE_DIR', $base);
require_once __DIR__ . '/lib/edit-field-db.php';
// The time limit of the peer path does not run out on a slow machine.
require_once __DIR__ . '/lib/agent-peer-approval-clock.php';

/**
 * Notes each statement that the database ends for a deadlock, a timeout or a
 * changed row. The peer path turns those into "pending".
 */
class PtoStatement extends \PDOStatement
{
    /** @var array */
    public static $errors = [];

    protected function __construct()
    {
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        try {
            return parent::execute($params);
        } catch (\PDOException $e) {
            if (in_array((int)($e->errorInfo[1] ?? 0), [1020, 1205, 1213], true)) {
                self::$errors[] = $e->errorInfo[1] . ' ' . substr($this->queryString, 0, 60);
            }
            throw $e;
        }
    }
}

if (false !== $child) {
    FogTestHarness::boot('peer-two-child');
    $pdo = efdConnect((string)getenv('PTO_DB'));
    $pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [PtoStatement::class]);
    efdBind($pdo, (string)getenv('PTO_DB'));
    RemotePull::$resolver = static function () {
        return ['192.0.2.10'];
    };
    ImagePull::$fetcher = static function ($url, $options, $receive) use ($base, $child) {
        // Neither goes on before the other one asks.
        touch("$base/asked-$child");
        for ($i = 0; $i < 3000 && count((array)glob("$base/asked-*")) < 2; $i++) {
            usleep(10000);
        }
        if (count((array)glob("$base/asked-*")) < 2) {
            PtoStatement::$errors[] = 'the other agent did not ask';
        }
        $receive(json_encode(['approved' => true] + json_decode($options[CURLOPT_POSTFIELDS], true)), 200);

        return ['status' => 200, 'error' => ''];
    };
    $request = json_decode((string)file_get_contents("$base/request-$child"), true);
    $code = Enrollment::handle($request, '192.0.2.20')[0];
    echo 'PTO' . json_encode(['code' => $code, 'errors' => PtoStatement::$errors]) . 'PTO';
    FogTestHarness::verdict(0);
}

mkdir($base . '/nodecert-staging', 0700, true);
mkdir($base . '/secrets', 0700);
mkdir($base . '/bin', 0700);
register_shutdown_function(static function () use ($base) {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir((string)$file) : unlink((string)$file);
    }
    rmdir($base);
});
file_put_contents($base . '/secrets/remote.key', bin2hex(random_bytes(32)));
file_put_contents(
    $base . '/bin/sudo',
    "#!/bin/sh\nsleep 1\nprintf test-leaf > '$base/nodecert-staging/'\"\$4\".pem\n"
);
chmod($base . '/bin/sudo', 0700);

$pdo = efdBoot('peertwo');
$t = new FogChecks();
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$pdo->exec(
    'ALTER TABLE `hostAgents` ADD CONSTRAINT `fk_pto` FOREIGN KEY (`haHostID`) '
    . 'REFERENCES `hosts` (`hostID`) ON DELETE CASCADE'
);
$pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_HOST_IDENTIFY_SMBIOS', 'off')");
$pdo->prepare(
    'INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`, `rsPin`, `rsTokenCipher`, `rsPeerApprovalPull`)'
    . ' VALUES (3, ?, ?, ?, ?, 1)'
)->execute(['Server A', 'https://server-a.example.test/fog', str_repeat('A', 43) . '=', RemoteSecret::encrypt('test-peer-token')]);

/**
 * Runs two agents at once.
 *
 * @param array $agents two of [host ID, OS]
 *
 * @return array [the codes, sorted, the database errors, the number of seats]
 */
$both = static function (array $agents) use ($pdo, $base, $database) {
    $pdo->exec('DELETE FROM `agentEnrollment`');
    $pdo->exec('DELETE FROM `hosts`');
    $pdo->exec('DELETE FROM `hostMAC`');
    array_map('unlink', (array)glob("$base/asked-*"));
    $procs = [];
    foreach ($agents as $i => list($hostID, $os)) {
        $mac = sprintf('02:00:00:45:44:%02x', $hostID);
        $pdo->exec("INSERT IGNORE INTO `hosts` (`hostID`, `hostName`) VALUES ($hostID, 'pto-$hostID')");
        if ('0' === (string)$pdo->query("SELECT COUNT(*) FROM `hostMAC` WHERE `hmHostID` = $hostID")->fetchColumn()) {
            $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($hostID, '$mac', 1)");
        }
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_csr_export(openssl_csr_new(['commonName' => 'pto'], $key, ['digest_alg' => 'sha256']), $csr);
        file_put_contents("$base/request-$i", json_encode([
            'protocol' => 1, 'csr_pem' => $csr, 'hostname' => "pto-$hostID", 'os' => $os, 'identity' => ['macs' => [$mac]],
        ]));
        $proc = proc_open(
            [PHP_BINARY, __FILE__],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [
                'PTO_AGENT' => (string)$i, 'PTO_BASE' => $base, 'PTO_DB' => $database,
                'PATH' => $base . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin')
            ] + getenv()
        );
        $procs[] = [$proc, $pipes[1]];
    }
    $codes = [];
    $errors = [];
    foreach ($procs as list($proc, $pipe)) {
        $out = (string)stream_get_contents($pipe);
        fclose($pipe);
        proc_close($proc);
        $got = json_decode(explode('PTO', $out)[1] ?? '', true) ?: ['code' => 'no answer: ' . substr($out, 0, 300), 'errors' => []];
        $codes[] = $got['code'];
        $errors = array_merge($errors, $got['errors']);
    }
    sort($codes);

    return [$codes, $errors, (int)$pdo->query('SELECT COUNT(*) FROM `hostAgents`')->fetchColumn()];
};

foreach (
    [
        'two keys for one host with no seat: one gets it, the other waits' => [[[20, 'linux'], [20, 'linux']], [200, 202], 1],
        'two systems of one host with no seat: a seat for each' => [[[20, 'linux'], [20, 'darwin']], [200, 200], 2],
        'two hosts with no seat: a seat for each' => [[[20, 'linux'], [21, 'linux']], [200, 200], 2],
    ] as $what => list($agents, $codes, $seats)
) {
    $got = $both($agents);
    $t->check("$what, got " . json_encode($got), [$codes, [], $seats] === $got);
}

$t->finish();
