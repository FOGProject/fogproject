<?php
/**
 * Registration completion over HTTP against an isolated database.
 * Usage: FOG_TEST_DSN=... php tests/secureboot-registration-db.test.php
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Boot\Registration;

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

$schema = require dirname(__DIR__) . '/packages/web/commons/schema-named.php';
$step = array_column($schema['steps'], 'run', 'id')['gh3053-registration-secure-boot'];
$run = static function () use ($step, $pdo, $t) {
    foreach ($step->bindTo(null, FOGBase::class)() as $statement) {
        if (is_string($statement)) {
            $pdo->exec($statement);
        } else {
            $t->check('named DDL succeeds twice', true === $statement());
        }
    }
};
// Exercise the existing-table upgrade and the fresh table shape in the
// manifest that the first run created.
$run();
$pdo->exec('ALTER TABLE hosts DROP COLUMN hostSbRegistrationPending');
$run();
$t->check('setting defaults off', '0' === $pdo->query(
    "SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_REGISTRATION_SB_SETUP'"
)->fetchColumn());

$setting = $pdo->prepare(
    "INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) VALUES (?, '', ?, 'Test') "
    . "ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);
$setting->execute(['FOG_REGISTRATION_ENABLED', '1']);
$setting->execute(['FOG_QUICKREG_AUTOPOP', '0']);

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
register_shutdown_function(static function () use ($server, $root) {
    proc_terminate($server);
    proc_close($server);
    unlink($root . '/src');
    @rmdir($root);
});
for ($attempt = 0; $attempt < 50; ++$attempt) {
    $conn = @stream_socket_client('tcp://' . $address, $code, $reason, 0.1);
    if ($conn) {
        fclose($conn);
        break;
    }
    usleep(20000);
}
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
$off = $post($mac + ['regsb' => '1']);
$t->check('default off acknowledges registration without setup authorization', 1 === preg_match('/#!register-ok-v1 [0-9]+$/D', $off));
$setting->execute(['FOG_REGISTRATION_SB_SETUP', 'invalid']);
$off = $post(['mac' => base64_encode('02:00:00:00:12:03'), 'regsb' => '1']);
$t->check('invalid setting gives no setup authorization', 1 === preg_match('/#!register-ok-v1 [0-9]+$/D', $off));
$setting->execute(['FOG_REGISTRATION_SB_SETUP', '1']);
$run();
$t->check('schema replay preserves an enabled setting', '1' === $pdo->query(
    "SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_REGISTRATION_SB_SETUP'"
)->fetchColumn());

$full = $post([
    'mac' => base64_encode('02:00:00:00:12:06'),
    'regsb' => '1',
    'advanced' => base64_encode('1'),
    'host' => base64_encode('full-fixture'),
]);
$t->check('Full Registration authorizes only after the new host exists (' . $full . ')', false !== strpos($full, ' setup '));
$pdo->exec(
    "INSERT INTO regProfiles (rpName, rpSlug, rpMask, rpEnabled, rpDeploy) "
    . "VALUES ('Fixture', 'fixture', 'PROFILE-***', 1, 0)"
);
$profile = $post([
    'mac' => base64_encode('02:00:00:00:12:07'),
    'regsb' => '1',
    'regprofile' => 'fixture',
]);
$t->check('a valid Quick Registration Profile uses the same acknowledgement', false !== strpos($profile, ' setup '));
$setting->execute(['FOG_QUICKREG_AUTOPOP', '1']);
$setting->execute(['FOG_QUICKREG_SYS_NAME', 'QUICK-***']);
$setting->execute(['FOG_QUICKREG_SYS_NUMBER', '1']);
$quick = $post(['mac' => base64_encode('02:00:00:00:12:08'), 'regsb' => '1']);
$t->check('automatic Quick Registration authorizes', false !== strpos($quick, ' setup '));
$setting->execute(['FOG_QUICKREG_AUTOPOP', '0']);

$mac = ['mac' => base64_encode('02:00:00:00:12:04')];
$ack = $post($mac + ['regsb' => '1']);
preg_match('/#!register-ok-v1 ([0-9]+) setup (.+)$/D', $ack, $matches);
$t->check('accepted registration publishes the four exact file hashes', ($matches[2] ?? '') === implode(' ', $hashes));
$id = (int)($matches[1] ?? 0);
$t->check('duplicate registration sends an explicit refusal', false !== strpos(
    $post($mac + ['regsb' => '1']), '#!register-refused-v1'
));
$t->check('refused profile receives an explicit refusal', false !== strpos($post([
    'mac' => base64_encode('02:00:00:00:12:05'),
    'regsb' => '1',
    'regprofile' => 'missing-profile',
]), '#!register-refused-v1'));

$report = $mac + [
    'regcomplete' => 'sb-v1',
    'registeredid' => $id,
    'result' => 'db',
    'cert' => $hashes[0],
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
$t->check('invalid reports leave enrollment blank', empty($host($id)['hostSbEnrollVia']));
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
$t->check('success clears the registration window', $enrolled['hostSbRegistrationPending'] === null);
$t->check('an existing client without the readiness flag never opens a window', $host($oldID)['hostSbRegistrationPending'] === null);
$t->check('an unreported accepted registration has a bounded window', (int)$pdo->query(
    "SELECT COUNT(*) FROM hosts WHERE hostName = 'full-fixture' "
    . "AND hostSbRegistrationPending BETWEEN CURRENT_TIMESTAMP AND TIMESTAMPADD(MINUTE, 15, CURRENT_TIMESTAMP)"
)->fetchColumn() === 1);

$unready = $post(['mac' => base64_encode('02:00:00:00:12:0c'), 'regsb' => '0']);
preg_match('/#!register-ok-v1 ([0-9]+) setup-unavailable$/D', $unready, $unreadyMatch);
$t->check('a capable client outside Setup Mode is informed without opening a reporting window',
    isset($unreadyMatch[1]) && $host((int)$unreadyMatch[1])['hostSbRegistrationPending'] === null);

$open = static function (string $address) use ($post): array {
    $mac = ['mac' => base64_encode($address)];
    $ack = $post($mac + ['regsb' => '1']);
    if (!preg_match('/#!register-ok-v1 ([0-9]+) setup /', $ack, $matches)) {
        throw new \RuntimeException('Expected an open window: ' . $ack);
    }
    return $mac + ['registeredid' => (int)$matches[1], 'regcomplete' => 'sb-v1'];
};

$close = $open('02:00:00:00:12:09');
$closeID = $close['registeredid'];
$certBefore = $host($closeID)['hostSbEnrollCert'];
$setting->execute(['FOG_REGISTRATION_SB_SETUP', '0']);
$t->check('terminal skip or failure closes the window even after disabling the option', '##ok' === $post($close + ['result' => 'none']));
$setting->execute(['FOG_REGISTRATION_SB_SETUP', '1']);
$t->check('duplicate terminal close is harmless', '##ok' === $post($close + ['result' => 'none']));
$closed = $host($closeID);
$t->check('closing the window does not record an enrollment', $closed['hostSbRegistrationPending'] === null
    && empty($closed['hostSbEnrollVia']) && $closed['hostSbEnrollCert'] === $certBefore);
$t->check('a late success after an explicit close cannot change the host', '##refused' === $post(
    $close + ['result' => 'db', 'cert' => $hashes[0]]
) && $closed === $host($closeID));
$t->check('a close after reported success cannot change the recorded result', '##ok' === $post(
    ['result' => 'none'] + $report
) && $enrolled === $host($id));

$expired = $open('02:00:00:00:12:0a');
$expiredID = $expired['registeredid'];
$pdo->prepare(
    'UPDATE hosts SET hostSbRegistrationPending = TIMESTAMPADD(SECOND, -1, CURRENT_TIMESTAMP) WHERE hostID = ?'
)->execute([$expiredID]);
$t->check('an expired window refuses success after a disconnected registration', '##refused' === $post(
    $expired + ['result' => 'db', 'cert' => $hashes[0]]
) && empty($host($expiredID)['hostSbEnrollVia']));
$t->check('an expired window can still be closed', '##ok' === $post($expired + ['result' => 'none'])
    && $host($expiredID)['hostSbRegistrationPending'] === null);

rename($root . '/service/secureboot/PK.auth', $root . '/PK.auth');
$unavailable = $post(['mac' => base64_encode('02:00:00:00:12:0b'), 'regsb' => '1']);
preg_match('/#!register-ok-v1 ([0-9]+) setup-unavailable$/D', $unavailable, $unavailableMatch);
$t->check('missing enrollment files yield an explicit refusal without opening a window',
    isset($unavailableMatch[1]) && $host((int)$unavailableMatch[1])['hostSbRegistrationPending'] === null);
rename($root . '/PK.auth', $root . '/service/secureboot/PK.auth');
$t->finish();
