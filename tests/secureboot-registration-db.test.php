<?php
/**
 * Registration completion over HTTP against an isolated database.
 * Usage: FOG_TEST_DSN=... php tests/secureboot-registration-db.test.php
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Boot\Registration;
use FOG\Items\Schema;

require __DIR__ . '/lib/api-write-safety-db.php';

if (PHP_SAPI === 'cli-server') {
    define('FOG_MACHINE_REQUEST', true);
    define('BASEPATH', getenv('FOG_REGSB_FIXTURE') . '/');
    set_error_handler(static function ($code, $message) {
        return $message === 'Constant BASEPATH already defined';
    }, E_WARNING);
    FogTestHarness::boot('secureboot-registration-http');
    restore_error_handler();
    apiRouteBindRealDb(getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    new Registration(($_SERVER['REQUEST_URI'] ?? '') === '/check');
    return;
}

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('secureboot-registration-schema');
apiRouteBindRealDb($db);
$root = dirname(FOG_CACHE_DIR);
symlink(dirname(__DIR__) . '/packages/web/src', $root . '/src');
mkdir($root . '/service/secureboot', 0700, true);
$hashes = [];
foreach (['MOK.der', 'db.auth', 'KEK.auth', 'PK.auth'] as $name) {
    $fixture = 'synthetic ' . $name;
    file_put_contents($root . '/service/secureboot/' . $name, $fixture);
    $hashes[] = hash('sha256', $fixture);
}

$originStep = 'gh3053-registration-secure-boot';
$repairStep = 'gh3053-registration-pending-type';
$step = array_column(Schema::namedSteps(), 'run', 'id')[$originStep];
$exec = static function ($statement) use ($pdo): bool {
    if (is_string($statement)) {
        return false !== $pdo->exec($statement);
    }
    return true === $statement();
};
$run = static function () use ($step, $exec): bool {
    foreach ($step() as $statement) {
        if (!$exec($statement)) {
            return false;
        }
    }
    return true;
};
$type = static function () use ($pdo): string {
    return strtolower((string) $pdo->query(
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
        . "AND TABLE_NAME = 'hosts' AND COLUMN_NAME = 'hostSbRegistrationPending'"
    )->fetchColumn());
};
$t->check('the original step is a no-op on the current column', $type() === 'varchar(85)' && $run());
$pdo->exec('ALTER TABLE hosts DROP COLUMN hostSbRegistrationPending');
$t->check('the original step adds a missing pending column', $run() && $type() === 'varchar(85)');

$pdo->exec('ALTER TABLE hosts MODIFY COLUMN hostSbRegistrationPending timestamp NULL DEFAULT NULL');
$t->check('the original step repairs a pre-existing timestamp', $run() && $type() === 'varchar(85)');
$pdo->exec('ALTER TABLE hosts MODIFY COLUMN hostSbRegistrationPending tinyint(1) NOT NULL DEFAULT 0');
$t->check('the original step repairs the earlier draft flag as well', $run() && $type() === 'varchar(85)');
$t->check('setting defaults off', '0' === $pdo->query(
    "SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_REGISTRATION_SB_SETUP'"
)->fetchColumn());

// Simulate an earlier draft install that already recorded the original ID.
// The real runner must skip it and execute only the newly named repair.
$t->check('the named ledger exists', null === Schema::ensureNamedLedger());
foreach (Schema::namedIds() as $stepID) {
    if ($stepID !== $repairStep && null !== Schema::recordNamed($stepID)) {
        throw new \RuntimeException('Could not seed the named schema ledger');
    }
}
$pdo->exec('ALTER TABLE hosts MODIFY COLUMN hostSbRegistrationPending timestamp NULL DEFAULT NULL');
$pdo->exec(
    "INSERT INTO hosts (hostName, hostSbRegistrationPending) VALUES "
    . "('old-regsb', '2030-01-01 00:00:00')"
);
$pdo->exec("UPDATE globalSettings SET settingValue = '1' WHERE settingKey = 'FOG_REGISTRATION_SB_SETUP'");
$out = Schema::runNamedSteps($exec);
$t->check('a previously recorded original step leaves the new repair pending and runnable',
    $out['ran'] === [$repairStep] && $out['failed'] === null && $out['error'] === null && $type() === 'varchar(85)');
$t->check('the repair leaves the older host and its transient deadline text intact',
    '2030-01-01 00:00:00' === $pdo->query(
        "SELECT hostSbRegistrationPending FROM hosts WHERE hostName = 'old-regsb'"
    )->fetchColumn());
$t->check('the named repair leaves the enabled setting unchanged', '1' === $pdo->query(
    "SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_REGISTRATION_SB_SETUP'"
)->fetchColumn());
$out = Schema::runNamedSteps($exec);
$t->check('a second updater run finds both steps recorded and does nothing',
    $out['ran'] === [] && $out['failed'] === null && $out['error'] === null);
$pdo->exec("UPDATE globalSettings SET settingValue = '0' WHERE settingKey = 'FOG_REGISTRATION_SB_SETUP'");

$setting = $pdo->prepare(
    "INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) VALUES (?, '', ?, 'Test') "
    . "ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);
$setting->execute(['FOG_REGISTRATION_ENABLED', '1']);
$setting->execute(['FOG_QUICKREG_AUTOPOP', '0']);

$startServer = static function () use ($root, $db): string {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open(
        [PHP_BINARY, '-S', $address, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/http.log', 'a'],
         2 => ['file', $root . '/http.log', 'a']],
        $pipes,
        __DIR__,
        wsafeEnv($db, ['FOG_REGSB_FIXTURE' => $root]) + getenv()
    );
    if (!is_resource($server)) {
        throw new \RuntimeException('Could not start HTTP test server');
    }
    register_shutdown_function(static function () use ($server) {
        proc_terminate($server);
        proc_close($server);
    });
    for ($attempt = 0; $attempt < 50; ++$attempt) {
        $conn = @stream_socket_client('tcp://' . $address, $code, $reason, 0.1);
        if ($conn) {
            fclose($conn);
            break;
        }
        usleep(20000);
    }
    return $address;
};
register_shutdown_function(static function () use ($root) {
    unlink($root . '/src');
    @rmdir($root);
});
$address = $startServer();
$post = static function (array $body, string $path = '/') use ($address, $root): string {
    $reply = file_get_contents('http://' . $address . $path, false, stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => 'Content-Type: application/x-www-form-urlencoded',
            'content' => http_build_query($body),
            'timeout' => 5,
        ],
    ]));
    if (false === $reply) {
        throw new \RuntimeException((string)file_get_contents($root . '/http.log'));
    }
    return trim($reply);
};
$host = static function (int $id) use ($pdo): array {
    $query = $pdo->prepare('SELECT * FROM hosts WHERE hostID = ?');
    $query->execute([$id]);
    return $query->fetch(\PDO::FETCH_ASSOC);
};
$mac = ['mac' => base64_encode('02:00:00:00:12:01')];
$old = $post($mac);
$t->check('old FOS sees the original response', 'Done, without imaging!' === $old);
$oldID = (int)$pdo->query("SELECT hostID FROM hosts WHERE hostName = '020000001201'")->fetchColumn();
$mac = ['mac' => base64_encode('02:00:00:00:12:02')];
$off = $post($mac + ['regsb' => '1', 'regsbnonce' => '1']);
$t->check('default off acknowledges registration without setup authorization', 1 === preg_match('/#!register-ok-v1 [0-9]+$/D', $off));
$setting->execute(['FOG_REGISTRATION_SB_SETUP', 'invalid']);
$off = $post(['mac' => base64_encode('02:00:00:00:12:03'), 'regsb' => '1', 'regsbnonce' => '1']);
$t->check('invalid setting gives no setup authorization', 1 === preg_match('/#!register-ok-v1 [0-9]+$/D', $off));
$setting->execute(['FOG_REGISTRATION_SB_SETUP', '1']);
$run();
$t->check('schema replay preserves an enabled setting', '1' === $pdo->query(
    "SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_REGISTRATION_SB_SETUP'"
)->fetchColumn());

$full = $post([
    'mac' => base64_encode('02:00:00:00:12:06'),
    'regsb' => '1', 'regsbnonce' => '1',
    'advanced' => base64_encode('1'),
    'host' => base64_encode('full-fixture'),
]);
$t->check('Full Registration authorizes only after the new host exists', false !== strpos($full, ' setup '));
$pdo->exec(
    "INSERT INTO regProfiles (rpName, rpSlug, rpMask, rpEnabled, rpDeploy) "
    . "VALUES ('Fixture', 'fixture', 'PROFILE-***', 1, 0)"
);
$profile = $post([
    'mac' => base64_encode('02:00:00:00:12:07'),
    'regsb' => '1', 'regsbnonce' => '1',
    'regprofile' => 'fixture',
]);
$t->check('a valid Quick Registration Profile uses the same acknowledgement', false !== strpos($profile, ' setup '));
$setting->execute(['FOG_QUICKREG_AUTOPOP', '1']);
$setting->execute(['FOG_QUICKREG_SYS_NAME', 'QUICK-***']);
$setting->execute(['FOG_QUICKREG_SYS_NUMBER', '1']);
$quick = $post(['mac' => base64_encode('02:00:00:00:12:08'), 'regsb' => '1', 'regsbnonce' => '1']);
$t->check('automatic Quick Registration authorizes', false !== strpos($quick, ' setup '));
$setting->execute(['FOG_QUICKREG_AUTOPOP', '0']);

$mac = ['mac' => base64_encode('02:00:00:00:12:04')];
$ack = $post($mac + ['regsb' => '1', 'regsbnonce' => '1']);
preg_match('/#!register-ok-v1 ([0-9]+) setup (.+) ([0-9a-f]{64})$/D', $ack, $matches);
$t->check('accepted registration publishes the four exact file hashes', ($matches[2] ?? '') === implode(' ', $hashes));
$id = (int)($matches[1] ?? 0);
$nonce = $matches[3] ?? '';
$initial = $host($id);
$t->check('server stores the nonce hash only', preg_match('/^[0-9]+:' . hash('sha256', $nonce) . '$/D', $initial['hostSbRegistrationPending']) === 1);
$t->check('duplicate registration sends an explicit refusal', false !== strpos(
    $post($mac + ['regsb' => '1', 'regsbnonce' => '1']), '#!register-refused-v1'
));
$t->check('refused profile receives an explicit refusal', false !== strpos($post([
    'mac' => base64_encode('02:00:00:00:12:05'),
    'regsb' => '1', 'regsbnonce' => '1',
    'regprofile' => 'missing-profile',
]), '#!register-refused-v1'));

$report = $mac + [
    'regcomplete' => 'sb-v1',
    'registeredid' => $id,
    'result' => 'db',
    'cert' => $hashes[0],
    'nonce' => $nonce,
];
$counts = static function () use ($pdo): array {
    return array_map(static function ($table) use ($pdo) {
        return $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }, ['hosts', 'hostMAC', 'inventory', 'tasks']);
};
$before = $counts();
foreach ([
    ['registeredid' => $oldID], ['result' => 'trusted'], ['result' => 'mok'],
    ['cert' => str_repeat('0', 64)], ['regcomplete' => 'unknown'],
    ['registeredid' => $oldID, 'mac' => base64_encode('02:00:00:00:12:01')],
] as $wrong) {
    $t->check('refuse ' . json_encode($wrong), '##refused' === $post($wrong + $report));
}
$missing = $report;
unset($missing['nonce']);
$t->check('missing nonce is refused', '##refused' === $post($missing));
$changed = $nonce;
$changed[0] = $nonce[0] === 'a' ? 'b' : 'a';
$t->check('tampered nonce is refused', '##refused' === $post(['nonce' => $changed] + $report));
$t->check('invalid reports leave enrollment and pending nonce unchanged', $initial === $host($id));
$setting->execute(['FOG_REGISTRATION_SB_SETUP', '0']);
$t->check('disabled setting refuses a valid success report', '##refused' === $post($report) && $initial === $host($id));
$t->check('disabled setting refuses a valid none report', '##refused' === $post(['result' => 'none'] + $report) && $initial === $host($id));
$setting->execute(['FOG_REGISTRATION_SB_SETUP', '1']);
$t->check('the check-only entry refuses a report without consuming the window',
    '##refused' === $post(['result' => 'none'] + $report, '/check')
    && $host($id)['hostSbRegistrationPending'] !== null);
$t->check('successful report acknowledged', '##ok' === $post($report));
$enrolled = $host($id);
$t->check('stores registration provenance', 'registration' === $enrolled['hostSbEnrollVia']);
$t->check('stores canonical fingerprint', strtoupper(implode(':', str_split($hashes[0], 2))) === $enrolled['hostSbEnrollCert']);
$t->check('stores a timestamp and leaves observed Secure Boot state untouched', !empty($enrolled['hostSbEnrolled']) && empty($enrolled['hostSbState']));
$t->check('retry returns the same result and leaves host untouched', '##ok' === $post($report) && $enrolled === $host($id));
$t->check('completion creates no host, MAC, inventory or task', $before === $counts());
$t->check('success replaces the nonce hash with a receipt', $enrolled['hostSbRegistrationPending'] !== $initial['hostSbRegistrationPending']);
$t->check('an existing client without the readiness flag never opens a window', $host($oldID)['hostSbRegistrationPending'] === null);
$t->check('an unreported accepted registration has a bounded window', (int)$pdo->query(
    "SELECT COUNT(*) FROM hosts WHERE hostName = 'full-fixture' "
    . "AND CAST(SUBSTRING_INDEX(hostSbRegistrationPending, ':', 1) AS UNSIGNED) BETWEEN UNIX_TIMESTAMP() AND UNIX_TIMESTAMP() + 900"
)->fetchColumn() === 1);

$unready = $post(['mac' => base64_encode('02:00:00:00:12:0c'), 'regsb' => '0', 'regsbnonce' => '1']);
preg_match('/#!register-ok-v1 ([0-9]+) setup-unavailable$/D', $unready, $unreadyMatch);
$t->check('a capable client outside Setup Mode is informed without opening a reporting window',
    isset($unreadyMatch[1]) && $host((int)$unreadyMatch[1])['hostSbRegistrationPending'] === null);

$open = static function (string $address) use ($post): array {
    $mac = ['mac' => base64_encode($address)];
    $ack = $post($mac + ['regsb' => '1', 'regsbnonce' => '1']);
    if (!preg_match('/#!register-ok-v1 ([0-9]+) setup .+ ([0-9a-f]{64})$/D', $ack, $matches)) {
        throw new \RuntimeException('Expected an open window');
    }
    return $mac + ['registeredid' => (int)$matches[1], 'regcomplete' => 'sb-v1', 'nonce' => $matches[2]];
};

$close = $open('02:00:00:00:12:09');
$closeID = $close['registeredid'];
$beforeClose = $host($closeID);
$t->check('another host cannot use this host nonce', '##refused' === $post(
    ['nonce' => $nonce] + $close + ['result' => 'none']
) && $beforeClose === $host($closeID));
$t->check('valid none closes the window', '##ok' === $post($close + ['result' => 'none']));
$closed = $host($closeID);
$t->check('duplicate terminal close is harmless', '##ok' === $post($close + ['result' => 'none'])
    && $closed === $host($closeID));
$t->check('closing replaces the pending hash without recording enrollment',
    $closed['hostSbRegistrationPending'] !== $beforeClose['hostSbRegistrationPending']
    && empty($closed['hostSbEnrollVia']) && $closed['hostSbEnrollCert'] === $beforeClose['hostSbEnrollCert']);
$t->check('a late success after an explicit close cannot change the host', '##refused' === $post(
    $close + ['result' => 'db', 'cert' => $hashes[0]]
) && $closed === $host($closeID));
$t->check('a consumed success nonce cannot change the result to none', '##refused' === $post(
    ['result' => 'none'] + $report
) && $enrolled === $host($id));
$t->check('only the authorized nonce can acknowledge a successful retry', '##refused' === $post(
    ['nonce' => $changed] + $report
) && $enrolled === $host($id));

$expired = $open('02:00:00:00:12:0a');
$expiredID = $expired['registeredid'];
$pdo->prepare(
    "UPDATE hosts SET hostSbRegistrationPending = CONCAT(UNIX_TIMESTAMP() - 1, ':', ?) WHERE hostID = ?"
)->execute([hash('sha256', $expired['nonce']), $expiredID]);
$oldWindow = $host($expiredID);
$t->check('an expired window refuses success after a disconnected registration', '##refused' === $post(
    $expired + ['result' => 'db', 'cert' => $hashes[0]]
) && $oldWindow === $host($expiredID));
$t->check('an expired window refuses a terminal close without changes', '##refused' === $post(
    $expired + ['result' => 'none']
) && $oldWindow === $host($expiredID));

$legacy = $post(['mac' => base64_encode('02:00:00:00:12:0d'), 'regsb' => '1']);
preg_match('/#!register-ok-v1 ([0-9]+) setup-unavailable$/D', $legacy, $legacyMatch);
$t->check('pre-nonce client registration still succeeds without issuing a nonce',
    isset($legacyMatch[1]) && $host((int)$legacyMatch[1])['hostSbRegistrationPending'] === null);

rename($root . '/service/secureboot/PK.auth', $root . '/PK.auth');
$unavailable = $post(['mac' => base64_encode('02:00:00:00:12:0b'), 'regsb' => '1', 'regsbnonce' => '1']);
preg_match('/#!register-ok-v1 ([0-9]+) setup-unavailable$/D', $unavailable, $unavailableMatch);
$t->check('missing enrollment files yield an explicit refusal without opening a window',
    isset($unavailableMatch[1]) && $host((int)$unavailableMatch[1])['hostSbRegistrationPending'] === null);
rename($root . '/PK.auth', $root . '/service/secureboot/PK.auth');
$otherAddress = $startServer();
$send = static function (string $target, array $fields) {
    $stream = stream_socket_client('tcp://' . $target, $code, $reason, 5);
    if (!$stream) {
        throw new \RuntimeException('Cannot connect to the registration test server');
    }
    stream_set_timeout($stream, 10);
    $body = http_build_query($fields);
    fwrite($stream, "POST / HTTP/1.0\r\nHost: $target\r\n"
        . "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: "
        . strlen($body) . "\r\n\r\n" . $body);
    return $stream;
};
$race = static function (array $first, array $second) use ($pdo, $send, $address, $otherAddress, $t): array {
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT hostID FROM hosts WHERE hostID = ? FOR UPDATE');
        $lock->execute([$first['registeredid']]);
        $lock->closeCursor();
        $streams = [$send($address, $first), $send($otherAddress, $second)];
        // Hold both conditional updates behind the same row lock.
        $waiting = 0;
        for ($i = 0; $i < 250; ++$i) {
            $waiting = 0;
            foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(\PDO::FETCH_ASSOC) as $process) {
                if (strpos((string)$process['Info'], 'UPDATE hosts SET hostSbRegistrationPending =') === 0) {
                    ++$waiting;
                }
            }
            if ($waiting >= 2) {
                break;
            }
            usleep(20000);
        }
        $t->check('both completion requests reached the atomic update concurrently', $waiting >= 2);
    } finally {
        $pdo->rollBack();
    }
    return array_map(static function ($stream): string {
        $reply = stream_get_contents($stream);
        fclose($stream);
        return trim(explode("\r\n\r\n", $reply, 2)[1] ?? '');
    }, $streams);
};
$identical = $open('02:00:00:00:12:0e') + ['result' => 'db', 'cert' => $hashes[0]];
$t->check('simultaneous identical requests both acknowledge the same enrollment',
    ['##ok', '##ok'] === $race($identical, $identical));
$conflict = $open('02:00:00:00:12:0f');
$success = $conflict + ['result' => 'db', 'cert' => $hashes[0]];
$skip = $conflict + ['result' => 'none'];
$replies = $race($success, $skip);
$winner = $replies[0] === '##ok' ? $success : $skip;
$t->check('simultaneous conflicting results leave only the winner retryable',
    count(array_keys($replies, '##ok', true)) === 1 && count(array_keys($replies, '##refused', true)) === 1
    && '##ok' === $post($winner));
$t->check('the winning result agrees with the stored enrollment',
    ($winner['result'] === 'db') === ($host($conflict['registeredid'])['hostSbEnrollVia'] === 'registration'));

$t->check('registration nonce is absent from the HTTP server log',
    false === strpos((string)file_get_contents($root . '/http.log'), $nonce));
$t->finish();
