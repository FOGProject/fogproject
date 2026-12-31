<?php
/**
 * An agent decision that the database does not store is a failure, and an
 * enrollment token gives each use to one request only (#4545).
 *
 * THE RISK. deny() and approve() did not read the result of save(). A denial
 * that was not stored said "Denied" and wrote its audit line, and the request
 * still waited. A token use was read, lowered and saved: a failed save kept
 * the use, and two requests could both take the last one.
 *
 * A trigger refuses each write. The signer is a fake `sudo` first on PATH,
 * which puts a certificate in the staging directory.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/agent-decision-write-fails-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Agent\Enrollment;
use FOG\Agent\Token;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent decision write fails: FOG_TEST_DSN not set\n";
    exit(0);
}

$consume = static function ($token) {
    $method = new \ReflectionMethod(Enrollment::class, '_consumeToken');
    $method->setAccessible(true);

    return $method->invoke(null, $token);
};

require_once __DIR__ . '/lib/edit-field-db.php';

// The second request of the token race: its own process and connection.
if (false !== getenv('ADW_TOKEN')) {
    FogTestHarness::boot('agent-decision-child');
    efdBind(efdConnect((string)getenv('ADW_DB')), (string)getenv('ADW_DB'));
    echo $consume((string)getenv('ADW_TOKEN')) ? 'ADW-GOT' : 'ADW-NOT';
    FogTestHarness::verdict(0);
}

// The signer's staging directory, and a sudo that signs.
$base = sys_get_temp_dir() . '/fog-adw-' . bin2hex(random_bytes(8));
mkdir($base . '/nodecert-staging', 0700, true);
mkdir($base . '/bin', 0700);
$owner = getmypid();
register_shutdown_function(static function () use ($base, $owner) {
    if (getmypid() !== $owner) {
        return;
    }
    array_map('unlink', (array)glob($base . '/nodecert-staging/*'));
    @unlink($base . '/bin/sudo');
    @unlink($base . '/cert.pem');
    @rmdir($base . '/nodecert-staging');
    @rmdir($base . '/bin');
    @rmdir($base);
});
define('FOG_BASE_DIR', $base);
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$csr = openssl_csr_new(['commonName' => 'adw'], $key, ['digest_alg' => 'sha256']);
openssl_x509_export(openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']), $cert);
file_put_contents($base . '/cert.pem', $cert);
file_put_contents(
    $base . '/bin/sudo',
    "#!/bin/sh\ncp " . escapeshellarg($base . '/cert.pem') . ' '
    . escapeshellarg($base . '/nodecert-staging') . '/"$4".pem' . "\n"
);
chmod($base . '/bin/sudo', 0700);
putenv('PATH=' . $base . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin'));

$pdo = efdBoot('agentwrite');
$t = new FogChecks();
$pdo->exec("SET sql_mode = ''");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (1, 'adw-host', 1)");

$seed = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `agentEnrollment`');
    $pdo->exec('DELETE FROM `hostAgents`');
    $pdo->exec('DELETE FROM `auditLog`');
    $pdo->exec('UPDATE `hosts` SET `hostPending` = 1 WHERE `hostID` = 1');
    $pdo->exec(
        'INSERT INTO `agentEnrollment` (`aeID`, `aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeState`, '
        . "`aeOS`, `aeCert`) VALUES (1, 1, 'f1', 'csr', '{}', 'pending', 'linux', '')"
    );
};
$value = static function ($sql) use ($pdo) {
    return (string)$pdo->query($sql)->fetchColumn();
};
$row = static function () use ($value) {
    return [
        'state' => $value('SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = 1'),
        'cert' => '' !== $value('SELECT `aeCert` FROM `agentEnrollment` WHERE `aeID` = 1'),
        'seats' => (int)$value('SELECT COUNT(*) FROM `hostAgents`'),
        'pending' => (int)$value('SELECT `hostPending` FROM `hosts` WHERE `hostID` = 1'),
        'audit' => (int)$value("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'agent.enroll'"),
    ];
};
$untouched = ['state' => 'pending', 'cert' => false, 'seats' => 0, 'pending' => 1, 'audit' => 0];
$decide = static function ($approve) {
    try {
        $approve ? Enrollment::approve(1, 'admin') : Enrollment::deny(1, 'admin');
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
    return 'success';
};

// what => [approve or deny, table, the write the trigger refuses]
$writes = [
    'deny' => [false, 'agentEnrollment', "NEW.`aeState` = 'denied'"],
    'approve, the row' => [true, 'agentEnrollment', "NEW.`aeState` = 'issued' AND NEW.`aeCert` = ''"],
    'approve, the certificate' => [true, 'agentEnrollment', "NEW.`aeCert` <> ''"],
    'approve, the host' => [true, 'hosts', 'NEW.`hostPending` = 0'],
];
foreach ($writes as $what => list($approve, $table, $when)) {
    $seed();
    $pdo->exec(
        "CREATE TRIGGER `adw_refuse` BEFORE UPDATE ON `$table` FOR EACH ROW BEGIN IF $when THEN "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'adw'; END IF; END"
    );
    $got = $decide($approve);
    $pdo->exec('DROP TRIGGER `adw_refuse`');
    $t->check("$what, a failed write: not a success [$got]", 'success' !== $got);
    $now = $row();
    $t->check("$what, a failed write: nothing is stored, got " . json_encode($now), $untouched === $now);
    $got = $decide($approve);
    $want = $approve
        ? ['state' => 'issued', 'cert' => true, 'seats' => 1, 'pending' => 0, 'audit' => 1]
        : ['state' => 'denied', 'cert' => false, 'seats' => 0, 'pending' => 1, 'audit' => 1];
    $now = $row();
    $t->check(
        "$what, then again: decided [$got] " . json_encode($now),
        'success' === $got && $want === $now
    );
}

// --- Token uses. ---
$mint = static function ($uses) use ($pdo) {
    $pdo->exec('DELETE FROM `agentEnrollToken`');

    return Token::mint('t', $uses, '2037-01-01 00:00:00', 'admin')['token'];
};
$uses = static function () use ($value) {
    return (int)$value('SELECT `atUses` FROM `agentEnrollToken`');
};

$token = $mint(1);
$pdo->exec(
    'CREATE TRIGGER `adw_refuse` BEFORE UPDATE ON `agentEnrollToken` FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'adw'"
);
$got = $consume($token);
$pdo->exec('DROP TRIGGER `adw_refuse`');
$t->check('a one-time token whose use is not stored does not count', false === $got);
$t->check('... and keeps its use', 1 === $uses());
$t->check('it then works once', true === $consume($token) && 0 === $uses());
$t->check('and not twice', false === $consume($token));

$token = $mint(Token::UNLIMITED);
$t->check('an unlimited token works again and again', $consume($token) && $consume($token) && -1 === $uses());

/**
 * Lets a second request take the token just before this one writes.
 */
class AdwStatement extends \PDOStatement
{
    /** @var callable|null Runs once, before the first write of a token. */
    public static $second = null;

    protected function __construct()
    {
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        if (self::$second && preg_match('/^\s*(UPDATE|INSERT)\b.*agentEnrollToken/is', $this->queryString)) {
            $second = self::$second;
            self::$second = null;
            $second();
        }
        return parent::execute($params);
    }
}

$token = $mint(1);
$other = '';
$database = $value('SELECT DATABASE()');
$pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [AdwStatement::class]);
AdwStatement::$second = static function () use (&$other, $token, $database) {
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['ADW_TOKEN' => $token, 'ADW_DB' => $database] + getenv()
    );
    $other = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
};
$mine = $consume($token);
$t->check("the second request ran in the race [$other]", false !== strpos($other, 'ADW-'));
$t->check(
    'two requests, one one-time token: exactly one gets it',
    1 === (int)$mine + (int)(false !== strpos($other, 'ADW-GOT'))
);
$t->check('... and no use is left', 0 === $uses());

$t->finish();
