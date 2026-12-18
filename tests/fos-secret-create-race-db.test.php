<?php
/**
 * Adding a FOS secret never replaces a secret another request just added
 * (#2928, scorecard row 76).
 *
 * THE BUG THIS GUARDS. FosSecretManagement::_write() checked idByName() for
 * an Add, then saved the new FosSecret with the upsert (INSERT ... ON
 * DUPLICATE KEY UPDATE) on `fsName`. A secret added in between was not
 * refused: the upsert replaced its value, a value FOS root scripts run with,
 * for a user who holds fossecret.create but not fossecret.edit. The audit row
 * said "created".
 *
 * Now an Add is a plain INSERT, and a clash answers 409 with the text the
 * pre-check already gives, "A secret with this name exists. Use Replace
 * value." The stored value is the rival's.
 *
 * The page's success path ends the request (its own jsonSend() exits), so each
 * Add, the control and the race, runs in a child process of this same file
 * (FSR_CHILD=1) that reports its status and body; a success on the old code
 * is then a failed check, not a dead test. The stubbed jsonSend() throws for a
 * failure. Both bind the real scratch database
 * (tests/lib/api-write-safety-db.php). The race seam in
 * tests/lib/api-route-cgi.php fires once per process, so there is one race.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/fos-secret-create-race-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP fos secret create race: FOG_TEST_DSN not set\n";
    exit(0);
}

$fsrChild = '1' === (string)getenv('FSR_CHILD');
if ($fsrChild) {
    $fsrKeyRoot = (string)getenv('FSR_PKI');
} else {
    // The seal key the page reads, in a directory of its own.
    $fsrKeyRoot = tempnam(sys_get_temp_dir(), 'fog-fsr-');
    unlink($fsrKeyRoot);
    mkdir($fsrKeyRoot . '/secrets', 0700, true);
    file_put_contents($fsrKeyRoot . '/secrets/bootpin.key', str_repeat('0123456789abcdef', 4) . "\n");
    register_shutdown_function(static function () use ($fsrKeyRoot) {
        @unlink($fsrKeyRoot . '/secrets/bootpin.key');
        @rmdir($fsrKeyRoot . '/secrets');
        @rmdir($fsrKeyRoot);
    });
}
define('FOG_PKI_DIR', $fsrKeyRoot);

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

$database = $fsrChild ? (string)getenv('FSR_DB') : wsafeSetup();
FogTestHarness::boot('fos-secret-create-race-db');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
/** What the stubbed page throws instead of ending the request. */
class FsrSent extends \Error
{
    public $status;
    public $body;
}

/**
 * The real FOS Secrets page. The auth gate is a no-op, and the terminal
 * response of a failure is captured instead of exiting.
 */
class FsrPage extends \FOG\Pages\FosSecretManagement
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new FsrSent('sent');
        $sent->status = $code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
}

apiRouteBindRealDb($database);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

/**
 * Posts one Add.
 *
 * @param string $name  the secret name
 * @param string $value the plain value
 *
 * @return void
 */
$fsrAdd = static function ($name, $value) {
    $GLOBALS['filter_input_fixture'][INPUT_POST] = ['name' => $name, 'value' => $value];
    (new FsrPage())->addsecretPost();
};

if ($fsrChild) {
    // One Add, named by FSR_NAME. A success ends the request inside the
    // page, so what the request answered is read when the process shuts down.
    $GLOBALS['fsrStatus'] = null;
    ob_start();
    register_shutdown_function(static function () {
        $body = (string)ob_get_clean();
        echo "\n@@FSR " . json_encode(
            ['status' => $GLOBALS['fsrStatus'] ?? http_response_code(), 'body' => $body]
        ) . "\n";
    });
    // A success ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    try {
        $fsrAdd((string)getenv('FSR_NAME'), (string)getenv('FSR_VALUE'));
    } catch (\FsrSent $sent) {
        $GLOBALS['fsrStatus'] = $sent->status;
        echo json_encode($sent->body);
    }
    FogTestHarness::verdict(0);
}

$t = new FogChecks();
$pdo = wsafePdo($database);
$row = static function ($name) use ($pdo) {
    $s = $pdo->prepare('SELECT `fsValue`, `fsUser` FROM `fosSecrets` WHERE `fsName` = ?');
    $s->execute([$name]);

    return $s->fetch(\PDO::FETCH_ASSOC);
};

/**
 * Runs one Add in a child process and returns what the request answered.
 *
 * @param string $name  the secret name
 * @param string $value the plain value
 * @param array  $more  more environment (the race seam)
 *
 * @return array status and body, or [] when the child answered nothing
 */
$fsrRun = static function ($name, $value, array $more = []) use ($database, $fsrKeyRoot) {
    $env = array_merge(
        getenv(),
        [
            'FSR_CHILD' => '1', 'FSR_DB' => $database, 'FSR_PKI' => $fsrKeyRoot,
            'FSR_NAME' => $name, 'FSR_VALUE' => $value,
        ],
        $more
    );
    $errFile = tempnam(sys_get_temp_dir(), 'fsr-err-');
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $marker = strrpos($out, "\n@@FSR ");
    if (false === $marker) {
        // No reply: show why the child died.
        fwrite(STDERR, (string)file_get_contents($errFile));
    }
    @unlink($errFile);

    return false === $marker ? [] : (array)json_decode(substr($out, $marker + 7), true);
};

// Control, in a child: a free name is added, sealed.
$reply = $fsrRun('CONTROL_SECRET', 'control-plain-value-1');
$t->check(
    'control: the add answers 202 (got ' . ($reply['status'] ?? 'no reply') . ')',
    202 === ($reply['status'] ?? 0)
);
$stored = $row('CONTROL_SECRET');
$t->check(
    'control: the value is stored sealed, never plain',
    false !== $stored && '' !== (string)$stored['fsValue'] && false === strpos((string)$stored['fsValue'], 'control-plain-value-1')
);

// The race, in a child of its own: the name is free when idByName() looks,
// taken when the INSERT runs. On the old code the add succeeds and ends the
// request, which the child reports as 202.
$reply = $fsrRun(
    'RACE_SECRET',
    'attacker-plain-value-2',
    [
        'SNAP_RACE_MATCH' => '/^\s*INSERT INTO `fosSecrets`/',
        'SNAP_RACE_SQL' => 'INSERT INTO `fosSecrets` (`fsName`, `fsValue`, `fsUser`) '
            . "VALUES ('RACE_SECRET', 'rival-sealed-value', 'rival-user')",
        'SNAP_RACE_OWN_CONN' => '1',
    ]
);
$body = (array)json_decode((string)($reply['body'] ?? ''), true);
$t->check('race: the page answered', isset($reply['status']));
$t->check('race: answers 409 (got ' . ($reply['status'] ?? 'nothing') . ')', 409 === ($reply['status'] ?? 0));
$t->check(
    'race: the answer is the existing text',
    'A secret with this name exists. Use Replace value.' === ($body['error'] ?? '')
);
$stored = $row('RACE_SECRET');
$t->check(
    'race: the stored value and user are the rival\'s',
    false !== $stored && 'rival-sealed-value' === $stored['fsValue'] && 'rival-user' === $stored['fsUser']
);

$t->finish();
