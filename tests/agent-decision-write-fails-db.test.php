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

// The write that another request makes while the signer runs.
if (false !== getenv('ADW_SQL')) {
    efdConnect((string)getenv('ADW_DB'))->exec((string)getenv('ADW_SQL'));
    touch((string)getenv('ADW_DONE'));
    exit(0);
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
    @unlink($base . '/meanwhile');
    @unlink($base . '/done');
    @unlink($base . '/log');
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
 * Lets a second request act just before this one runs a statement.
 */
class AdwStatement extends \PDOStatement
{
    /** @var callable|null Runs once, before the first statement that matches. */
    public static $second = null;

    /** @var string The statement it waits for: a write of a token. */
    public static $before = '/^\s*(UPDATE|INSERT)\b.*agentEnrollToken/is';

    protected function __construct()
    {
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        if (self::$second && preg_match(self::$before, $this->queryString)) {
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

// --- A revoke that the database refuses. ---
$mint(1);
$id = (int)$value('SELECT `atID` FROM `agentEnrollToken`');
$revoked = static function () use ($value) {
    return (int)$value("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'agent.token' AND `alText` LIKE 'revoked%'");
};
$revoke = static function () use ($id) {
    try {
        Token::revoke($id, 'admin');
    } catch (\RuntimeException $e) {
        return $e->getCode();
    }
    return 'success';
};
$pdo->exec(
    'CREATE TRIGGER `adw_refuse` BEFORE DELETE ON `agentEnrollToken` FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'adw'"
);
$got = $revoke();
$pdo->exec('DROP TRIGGER `adw_refuse`');
$t->check("a revoke that is not stored fails with 500 [$got]", 500 === $got);
$t->check('... and writes no audit line', 0 === $revoked());
$t->check('it then revokes', 'success' === $revoke() && 1 === $revoked()
    && 0 === (int)$value('SELECT COUNT(*) FROM `agentEnrollToken`'));

// --- The request changed between the automatic decision and its lock. ---
$call = static function ($method, ...$args) {
    $reflect = new \ReflectionMethod(Enrollment::class, $method);
    $reflect->setAccessible(true);

    return $reflect->invoke(null, ...$args);
};
// The automatic decision, with the ID that it sets for _issueNow().
$approval = static function ($Row, $token, &$tokenID) {
    $reflect = new \ReflectionMethod(Enrollment::class, '_autoApproval');
    $reflect->setAccessible(true);
    $args = [$Row, $token, &$tokenID];

    return $reflect->invokeArgs(null, $args);
};
$pdo->exec("UPDATE `hosts` SET `hostPending` = 0 WHERE `hostID` = 1");
foreach (['seat-removed' => 202, 'identity-conflict' => 202, 'rebind' => 202, 'known-host-no-agent' => 200] as $now => $want) {
    $seed();
    $pdo->exec("UPDATE `agentEnrollment` SET `aeReason` = 'known-host-no-agent' WHERE `aeID` = 1");
    $token = $mint(1);
    $Row = new \FOG\Items\AgentEnrollment(1);
    $tokenID = 0;
    $via = $approval($Row, $token, $tokenID);
    $pdo->exec("UPDATE `agentEnrollment` SET `aeReason` = '$now' WHERE `aeID` = 1");
    $got = $call('_issueNow', $Row, $via, '127.0.0.1', $tokenID);
    if (202 === $want) {
        $t->check("reason now $now: the agent waits, got " . json_encode($got), 202 === $got[0] && 'pending' === $got[1]['status']);
        $t->check("reason now $now: no seat, and the token keeps its use", 0 === $row()['seats'] && 1 === $uses());
    } else {
        $t->check("reason unchanged: issued, got {$got[0]}", 200 === $got[0] && 1 === $row()['seats'] && 0 === $uses());
    }
}

// --- The use of a token when the automatic approval fails (#4569). It comes
// back when no certificate went out, and never when one can be stored. ---
$sudo = (string)file_get_contents($base . '/bin/sudo');
$signer = static function ($script) use ($base) {
    file_put_contents($base . '/bin/sudo', $script);
};
$automatic = static function ($token) use ($call, $approval) {
    $Row = new \FOG\Items\AgentEnrollment(1);
    $tokenID = 0;
    $via = $approval($Row, $token, $tokenID);
    try {
        return [$via, $call('_issueNow', $Row, $via, '127.0.0.1', $tokenID)[0]];
    } catch (\Error $e) {
        return [$via, $e->getMessage()];
    }
};
// The server ends the transaction, and refuses the statement.
$ended = static function ($code) use ($pdo) {
    return static function () use ($pdo, $code) {
        $pdo->exec('ROLLBACK');
        $error = new \PDOException("adw $code");
        $error->errorInfo = ['40001', $code, 'adw'];
        throw $error;
    };
};
$other = static function ($sql) use ($database) {
    return static function () use ($sql, $database) {
        efdConnect($database)->exec($sql);
    };
};
$refused = static function () {
    $error = new \PDOException('adw 1644');
    $error->errorInfo = ['45000', 1644, 'adw'];
    throw $error;
};
$seat = '/^\s*(INSERT|UPDATE)\b.*hostAgents/is';
$last = '/^\s*(INSERT|UPDATE)\b.*auditLog/is';
$host = '/FROM hosts WHERE hostID = :id FOR UPDATE/';
$mustReturn = [
    'the signer fails' => ["#!/bin/sh\necho no\nexit 1\n", null, null, 503],
    'the signer passes its time limit' => ["#!/bin/sh\nexit 124\n", null, null, 503],
    'a deadlock before the seat' => [$sudo, $seat, $ended(1213), 503],
    'error 1020 before the seat' => [$sudo, $seat, $ended(1020), 503],
    // The audit catches its own errors, so only the COMMIT notices this one.
    'a deadlock in the audit line' => [$sudo, $last, $ended(1213), 503],
    'the certificate is not stored' => [$sudo, '/^\s*UPDATE\b.*agentEnrollment\b/is', $refused, 503],
    // As a Galera node does. No other server gives this answer.
    'the server answers the COMMIT with a rollback' => [$sudo, '/^\s*COMMIT\b/', $ended(1213), 503],
    'the read before the transaction is refused' => [$sudo, '/^SELECT aeHostID, aeOS FROM agentEnrollment/', $ended(1213), 503],
    'the first lock is refused' => [$sudo, $host, $ended(1213), 503],
    'the request names another host' => [$sudo, $host, $other('UPDATE `agentEnrollment` SET `aeHostID` = 2 WHERE `aeID` = 1'), 503],
    'an admin denied it first' => [$sudo, $host, $other("UPDATE `agentEnrollment` SET `aeState` = 'denied' WHERE `aeID` = 1"), 503],
    'an admin approved it first' => [$sudo, $host, $other("UPDATE `agentEnrollment` SET `aeState` = 'issued' WHERE `aeID` = 1"), 503],
    'a fault in the code' => [$sudo, $seat, static function () {
        throw new \Error('adw fault');
    }, 'adw fault'],
];
$ready = static function () use ($seed, $pdo) {
    $seed();
    $pdo->exec("UPDATE `agentEnrollment` SET `aeReason` = 'known-host-no-agent' WHERE `aeID` = 1");
    // An earlier transaction of this request did commit. That says nothing
    // about ours.
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(static function () {
    });
};
foreach ($mustReturn as $what => list($script, $before, $second, $want)) {
    foreach ([1, 3, Token::UNLIMITED] as $count) {
        $ready();
        $token = $mint($count);
        $signer($script);
        AdwStatement::$before = $before;
        AdwStatement::$second = $second;
        $got = $automatic($token);
        $t->check("$what, $count use(s): no certificate, got " . json_encode($got), ['token', $want] === $got && 0 === $row()['seats']);
        $t->check("$what, $count use(s): it happened", null === AdwStatement::$second);
        $t->check("$what, $count use(s): the use comes back, got " . $uses(), $count === $uses());
        AdwStatement::$second = null;
    }
}
// The error comes from the COMMIT: nobody knows if the server stored it.
foreach (['COMMIT' => 1, 'ROLLBACK' => 0] as $stored => $seats) {
    $ready();
    $token = $mint(1);
    $signer($sudo);
    AdwStatement::$before = '/^\s*COMMIT\b/';
    AdwStatement::$second = static function () use ($pdo, $stored) {
        $pdo->exec($stored);
        $error = new \PDOException('adw gone');
        $error->errorInfo = ['HY000', 2013, 'adw'];
        throw $error;
    };
    $got = $automatic($token);
    $t->check("no answer to the COMMIT ($stored): got " . json_encode($got), ['token', 503] === $got && $seats === $row()['seats']);
    $t->check("no answer to the COMMIT ($stored): the use stays spent", 0 === $uses());
}
// The reason changed, so no seat was made: the use comes back once, also when
// the COMMIT fails, stored or not.
foreach (['COMMIT', 'ROLLBACK'] as $stored) {
    $ready();
    $token = $mint(1);
    $Row = new \FOG\Items\AgentEnrollment(1);
    $tokenID = 0;
    $via = $approval($Row, $token, $tokenID);
    $pdo->exec("UPDATE `agentEnrollment` SET `aeReason` = 'seat-removed' WHERE `aeID` = 1");
    AdwStatement::$before = '/^\s*COMMIT\b/';
    AdwStatement::$second = static function () use ($pdo, $stored) {
        $pdo->exec($stored);
        $error = new \PDOException('adw gone');
        $error->errorInfo = ['HY000', 2013, 'adw'];
        throw $error;
    };
    $got = $call('_issueNow', $Row, $via, '127.0.0.1', $tokenID);
    $t->check("reason changed, the COMMIT fails ($stored): 503, got {$got[0]}", 503 === $got[0] && 0 === $row()['seats']);
    $t->check("reason changed, the COMMIT fails ($stored): one use, got " . $uses(), 1 === $uses());
}

// The agent asks again with the same one-time token.
$ready();
$token = $mint(1);
$signer("#!/bin/sh\nexit 1\n");
$t->check('the signer fails', ['token', 503] === $automatic($token) && 1 === $uses());
$signer($sudo);
$t->check('asked again, it gets its certificate', ['token', 200] === $automatic($token) && 1 === $row()['seats']);
$t->check('... and no use is left', 0 === $uses());

// An administrator revokes the token while the signer runs.
$ready();
$token = $mint(1);
putenv('ADW_DB=' . $database);
putenv('ADW_DONE=' . $base . '/done');
$signer(
    "#!/bin/sh\nADW_SQL='DELETE FROM agentEnrollToken' " . escapeshellarg(PHP_BINARY) . ' '
    . escapeshellarg(__FILE__) . " >/dev/null 2>&1\nexit 1\n"
);
$got = $automatic($token);
$t->check('revoked while signing: 503', ['token', 503] === $got && file_exists($base . '/done'));
@unlink($base . '/done');
$t->check('... and it stays revoked', 0 === (int)$value('SELECT COUNT(*) FROM `agentEnrollToken`'));

// The database refuses the refund.
$ready();
$token = $mint(1);
$signer("#!/bin/sh\nexit 1\n");
$pdo->exec(
    'CREATE TRIGGER `adw_refund` BEFORE UPDATE ON `agentEnrollToken` FOR EACH ROW BEGIN '
    . "IF NEW.`atUses` > OLD.`atUses` THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'adw refund'; END IF; END"
);
$logged = (string)ini_get('error_log');
ini_set('error_log', $base . '/log');
$got = $automatic($token);
ini_set('error_log', $logged);
$pdo->exec('DROP TRIGGER `adw_refund`');
$log = (string)@file_get_contents($base . '/log');
@unlink($base . '/log');
$t->check('a refused refund: still 503, got ' . json_encode($got), ['token', 503] === $got);
$t->check('... with a line that names the enrollment', false !== strpos($log, 'enrollment 1 got no certificate'));
$t->check('... beside the line of the signer', false !== strpos($log, 'signing for host 1 from 127.0.0.1 failed'));
$t->check(
    '... and neither the token nor its hash',
    false === strpos($log, $token) && false === strpos($log, hash('sha256', $token))
);

// A deploy vouches: no token was used, so none gets a use.
$ready();
$token = $mint(1);
$pdo->exec('UPDATE `agentEnrollToken` SET `atUses` = 0');
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_AGENT_ENROLL_DEPLOY_WINDOW', '24')");
FOG\Base\FOGBase::setSetting('FOG_AGENT_ENROLL_DEPLOY_WINDOW', '24');
$pdo->prepare('UPDATE `hosts` SET `hostLastDeploy` = ? WHERE `hostID` = 1')
    ->execute([FOG\Base\FOGBase::niceDate()->format('Y-m-d H:i:s')]);
$got = $automatic($token);
$t->check('approved by a deploy, the signer fails: got ' . json_encode($got), ['deploy', 503] === $got);
$t->check('... and the used token stays used', 0 === $uses());
$pdo->exec('UPDATE `hosts` SET `hostLastDeploy` = NULL WHERE `hostID` = 1');
$signer($sudo);

// Nor a use for a certificate that went out.
$ready();
$token = $mint(1);
$t->check('a use that made a certificate stays spent', ['token', 200] === $automatic($token) && 0 === $uses());

// Two agents, one token with one use. The signer of the first one fails while
// the second one asks.
$ready();
$token = $mint(1);
$child = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__);
$signer("#!/bin/sh\nADW_TOKEN=$token ADW_DB=$database $child > " . escapeshellarg($base . '/done') . " 2>/dev/null\nexit 1\n");
$got = $automatic($token);
$asked = (string)file_get_contents($base . '/done');
unlink($base . '/done');
$t->check("while the first one signs, the second one gets no use [$asked]", ['token', 503] === $got && false !== strpos($asked, 'ADW-NOT'));
$t->check('after it failed there is one use, not two', 1 === $uses());
// Now the second one takes it while the first one asks again.
$signer($sudo);
AdwStatement::$before = '/^\s*UPDATE\b.*agentEnrollToken/is';
AdwStatement::$second = static function () use (&$asked, $token, $database, $child) {
    $asked = (string)shell_exec("ADW_TOKEN=$token ADW_DB=$database $child 2>/dev/null");
};
$got = $call('_autoApproval', new \FOG\Items\AgentEnrollment(1), $token);
$t->check("the second one has it, so the first one waits [$asked]", '' === $got && false !== strpos($asked, 'ADW-GOT'));
$t->check('and no use is left', 0 === $uses() && 0 === $row()['seats']);

// --- A seat removed between a poll's read and its reissue write. ---
$seed();
$pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_csr_export(openssl_csr_new(['commonName' => 'adw'], $pair, ['digest_alg' => 'sha256']), $pem);
$pdo->prepare(
    "UPDATE `agentEnrollment` SET `aeFingerprint` = ?, `aeCSR` = ?, `aeState` = 'issued', "
    . "`aeReason` = 'known-host-no-agent' WHERE `aeID` = 1"
)->execute([Enrollment::fingerprint($pem), $pem]);
$token = $mint(1);
$poll = static function () use ($pem, $token) {
    return Enrollment::handle(['protocol' => 1, 'csr_pem' => $pem, 'os' => 'linux', 'token' => $token], '127.0.0.1');
};
$reason = static function () use ($value) {
    return $value('SELECT `aeReason` FROM `agentEnrollment` WHERE `aeID` = 1');
};
AdwStatement::$before = '/^\s*UPDATE `agentEnrollment` .*`aeState`/s';
AdwStatement::$second = static function () use ($database) {
    efdConnect($database)->exec(
        "UPDATE `agentEnrollment` SET `aeState` = 'pending', `aeReason` = 'seat-removed' WHERE `aeID` = 1"
    );
};
$got = $poll();
$t->check('the removal ran between the read and the write', null === AdwStatement::$second);
$t->check(
    'a poll answers from what is stored, got ' . json_encode($got),
    202 === $got[0] && 'seat-removed' === $got[1]['reason']
);
$t->check('the reason stays seat-removed, got ' . $reason(), 'seat-removed' === $reason());
$got = $poll();
$t->check('the next poll with a token still waits, got ' . $got[0], 202 === $got[0] && 1 === $uses());

// Without a removal, the same poll is a reissue as before.
$pdo->exec("UPDATE `agentEnrollment` SET `aeState` = 'issued', `aeReason` = 'known-host-no-agent' WHERE `aeID` = 1");
$got = $poll();
$t->check(
    'an issued row with no certificate left: reissue, got ' . json_encode($got),
    202 === $got[0] && 'reissue' === $got[1]['reason'] && 'reissue' === $reason()
);

// --- The request names another host by the time it is locked. ---
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (2, 'adw-other')");
$seed();
AdwStatement::$before = '/FROM hosts WHERE hostID = :id FOR UPDATE/';
AdwStatement::$second = static function () use ($database) {
    efdConnect($database)->exec('UPDATE `agentEnrollment` SET `aeHostID` = 2 WHERE `aeID` = 1');
};
$got = $decide(true);
$t->check("approve, the host moved: refused [$got]", 0 === strpos($got, 'This request names another host now.'));
$t->check('approve, the host moved: no seat', 0 === $row()['seats'] && 'pending' === $row()['state']);
AdwStatement::$second = null;

// --- Another request writes a row while the signer runs (1020 on MariaDB
// 11.6.2 and later). The fake signer starts it and waits a moment. ---
putenv('ADW_DB=' . $database);
putenv('ADW_DONE=' . $base . '/done');
file_put_contents(
    $base . '/bin/sudo',
    "#!/bin/sh\nif [ -f " . escapeshellarg($base . '/meanwhile') . ' ]; then '
    . 'ADW_SQL="$(cat ' . escapeshellarg($base . '/meanwhile') . ')" '
    . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " >/dev/null 2>&1 &\nsleep 2\nfi\n"
    . 'cp ' . escapeshellarg($base . '/cert.pem') . ' '
    . escapeshellarg($base . '/nodecert-staging') . '/"$4".pem' . "\n"
);
$meanwhile = [
    'the host row' => ["UPDATE `hosts` SET `hostDesc` = 'meanwhile' WHERE `hostID` = 1", 'SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1'],
    'the seat' => ["UPDATE `hostAgents` SET `haUpdateState` = 'meanwhile' WHERE `haHostID` = 1", null],
];
foreach ($meanwhile as $what => list($sql, $kept)) {
    $seed();
    $pdo->exec("UPDATE `hosts` SET `hostDesc` = '' WHERE `hostID` = 1");
    $pdo->exec("INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES (1, 'linux', 'old')");
    @unlink($base . '/done');
    file_put_contents($base . '/meanwhile', $sql);
    $got = $decide(true);
    for ($i = 0; $i < 300 && !file_exists($base . '/done'); $i++) {
        usleep(100000);
    }
    unlink($base . '/meanwhile');
    $t->check("$what written while signing: approved [$got]", 'success' === $got && 'issued' === $row()['state']);
    $t->check("$what written while signing: the other write ran", file_exists($base . '/done'));
    if ($kept) {
        $t->check("$what written while signing: and is kept", 'meanwhile' === $value($kept));
    }
}

$t->finish();
