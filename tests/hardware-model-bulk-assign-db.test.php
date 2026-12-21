<?php
/**
 * Bulk hardware model assignment, "Set hardware model" (#3205), against a
 * real scratch database.
 *
 * THE RISK. One request writes the model of many hosts. Without the rules
 * of a single Host edit on every host, a site-bound account could set the
 * model of any host on the server, and a half-failed request would leave
 * some hosts changed. The write must also be the manual kind, or the next
 * inventory overwrites the choice.
 *
 * THE WORLD. Site 10 holds hosts 1 and 2 and 4. Site 11 holds host 3. User 1
 * is unbound. User 2 reaches site 10 and holds host.view and host.edit. User
 * 3 reaches site 10 and holds host.view only. Models 1 and 2 exist. Host 4
 * starts on model 1 as a manual choice.
 *
 * WHAT IS PINNED. Each case runs the real HostManagement::setHardwareModel()
 * in a child process, because a scope refusal ends the process with exit:
 *  - a model on in-scope hosts sets the id and Manual 1;
 *  - one id out of scope refuses the WHOLE request (403) and no host
 *    changes, the in-scope ones included;
 *  - an id that does not exist is refused: 403 for a site-bound caller, 404
 *    for an unbound one, and no host changes;
 *  - a model that does not exist, a malformed id and an empty selection each
 *    answer 400 and change nothing;
 *  - a duplicate id is one host;
 *  - a user without host.edit is refused, and a GET is refused;
 *  - Automatic clears the model and Manual, None clears the model and sets
 *    Manual;
 *  - two requests at once leave every host with one model, not a mix.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_hwbulk_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/hardware-model-bulk-assign-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Items\User;
use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model bulk assign DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

if (false === getenv('HBA_CHILD_DB')) {
    $pdo = efdBoot('hwbulk');
} else {
    $pdo = null;
    FogTestHarness::boot('hwbulk-child');
}

/** The real page, the terminal response captured. */
class HbaHostPage extends HostManagement
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new EfdSent('sent');
        $sent->status = $code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
}

define('HBA_MARKER', 'HBA-RESULT:');

/**
 * Put the whole world back, so each case starts the same.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function hbaSeed(\PDO $pdo)
{
    foreach (['hosts', 'sites', 'siteUserMembers', 'siteHostMembers', 'users', 'hardwareModels'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580'), (2, 'Yoga A')");
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'admin', 'x'), (2, 'scoped', 'x'), (3, 'viewer', 'x')");
    $pdo->exec(
        'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostHardwareModelManual`) VALUES '
        . "(1, 'hba-h1', NULL, 0), (2, 'hba-h2', NULL, 0), (3, 'hba-h3', NULL, 0), (4, 'hba-h4', 1, 1)"
    );
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'hba-a'), (11, 'hba-b')");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 2), (10, 3)');
    $pdo->exec(
        'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 1), (10, 2), (10, 4), (11, 3)'
    );
    SiteScope::forgetCaches();
}

/**
 * The (model, manual) pair of every host.
 *
 * @param \PDO $pdo the connection
 *
 * @return array id => [model|null, manual]
 */
function hbaState(\PDO $pdo)
{
    $out = [];
    foreach ($pdo->query('SELECT `hostID`, `hostHardwareModelID`, `hostHardwareModelManual` FROM `hosts` ORDER BY `hostID`') as $r) {
        $out[(int)$r['hostID']] = [null === $r['hostHardwareModelID'] ? null : (int)$r['hostHardwareModelID'], (int)$r['hostHardwareModelManual']];
    }

    return $out;
}

// Child: bind to the parent's database, run one request, print the answer.
// A child with no marker ended the process with exit: the refusal.
if (false !== getenv('HBA_CHILD_DB')) {
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    $conn = new \PDO(
        $dsn . ';dbname=' . getenv('HBA_CHILD_DB'),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    );
    efdBind($conn, (string)getenv('HBA_CHILD_DB'));
    $spec = json_decode((string)getenv('HBA_CASE'), true);
    foreach (['_sitesInUse' => null, '_userSites' => [], '_unreadableSites' => [], '_catchAll' => []] as $prop => $value) {
        FogTestHarness::setStatic('SiteScope', $prop, $value);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        1 => ['*'],
        2 => ['host.view', 'host.edit'],
        3 => ['host.view'],
    ]);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User((int)$spec['user']));
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    // The real CSRF gate runs: the request carries the session's token.
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'hba-token';
    $post = ['hardwaremodel' => $spec['model'], '_csrf' => 'hba-token'];
    efdRequest('host', '', $post);
    $GLOBALS['sub'] = 'setHardwareModel';
    unset($GLOBALS['id']);
    $GLOBALS['filter_input_array_fixture'] = ['hosts' => $spec['hosts']];
    $_SERVER['REQUEST_METHOD'] = $spec['http'];
    if ('POST' !== $spec['http']) {
        // A GET carries no token, and the gate lets it through.
        $_SESSION = [];
    }
    if (isset($spec['wait'])) {
        // Two requests at once: both start at the same wall-clock second.
        while (microtime(true) < $spec['wait']) {
            usleep(500);
        }
    }
    register_shutdown_function(static function () {
        echo "\nHBA-CODE:" . http_response_code() . "\n";
    });
    $result = ['status' => 0, 'error' => ''];
    try {
        (new HbaHostPage())->setHardwareModel();
    } catch (EfdSent $sent) {
        $result = ['status' => (int)$sent->status, 'error' => (string)($sent->body['error'] ?? '')];
    }
    echo HBA_MARKER . json_encode($result) . "\n";
    FogTestHarness::verdict(0);
}
$t = new FogChecks();

/**
 * Start one case in a child process.
 *
 * @param string $database the scratch database
 * @param array  $spec     user, hosts, model, http, wait
 *
 * @return array [process, stdout pipe, stderr file]
 */
function hbaStart($database, array $spec)
{
    $env = array_merge(getenv(), ['HBA_CHILD_DB' => $database, 'HBA_CASE' => json_encode($spec)]);
    $errFile = (string)tempnam(sys_get_temp_dir(), 'hba-err-');
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );

    return [$proc, $pipes[1], $errFile];
}

/**
 * Finish a started case.
 *
 * @param array $h the start handle
 *
 * @return array status (the sent status, or the code of an exit), refused (no marker), out
 */
function hbaFinish(array $h)
{
    list($proc, $pipe, $errFile) = $h;
    $out = (string)stream_get_contents($pipe);
    fclose($pipe);
    proc_close($proc);
    $out .= (string)file_get_contents($errFile);
    @unlink($errFile);
    $result = null;
    $code = 0;
    foreach (preg_split('/\R/', $out) as $line) {
        if (0 === strpos($line, HBA_MARKER)) {
            $result = json_decode(substr($line, strlen(HBA_MARKER)), true);
        }
        if (0 === strpos($line, 'HBA-CODE:')) {
            $code = (int)substr($line, 9);
        }
    }

    return [
        'status' => null === $result ? $code : (int)$result['status'],
        'refused' => null === $result,
        'out' => $out,
    ];
}

$database = 'fog_editfield_hwbulk_' . getmypid();
$run = static function (array $spec) use ($database) {
    $spec += ['http' => 'POST', 'hosts' => [], 'model' => '2'];

    return hbaFinish(hbaStart($database, $spec));
};
$noChange = [1 => [null, 0], 2 => [null, 0], 3 => [null, 0], 4 => [1, 1]];

hbaSeed($pdo);
$r = $run(['user' => 2, 'hosts' => [1, 2], 'model' => '2']);
$s = hbaState($pdo);
$t->check(
    'bounded caller, in-scope hosts: 202 and model 2 with Manual 1, got ' . $r['status'] . ' ' . json_encode($s),
    202 === $r['status'] && [2, 1] === $s[1] && [2, 1] === $s[2] && [null, 0] === $s[3] && [1, 1] === $s[4]
);

hbaSeed($pdo);
$r = $run(['user' => 2, 'hosts' => [1, 3], 'model' => '2']);
$t->check(
    'bounded caller, one host of another site: refused 403 and NO host changes, got ' . $r['status'] . ' ' . json_encode(hbaState($pdo)),
    $r['refused'] && 403 === $r['status'] && $noChange === hbaState($pdo)
);

hbaSeed($pdo);
$r = $run(['user' => 2, 'hosts' => [1, 99999], 'model' => '2']);
$t->check(
    'bounded caller, an id that does not exist: refused and nothing changes, got ' . $r['status'],
    $r['refused'] && 403 === $r['status'] && $noChange === hbaState($pdo)
);

hbaSeed($pdo);
$r = $run(['user' => 1, 'hosts' => [1, 99999], 'model' => '2']);
$t->check(
    'unbound caller, an id that does not exist: 404 and nothing changes, got ' . $r['status'],
    404 === $r['status'] && $noChange === hbaState($pdo)
);

hbaSeed($pdo);
$r = $run(['user' => 1, 'hosts' => [1, 2, 3], 'model' => '2']);
$s = hbaState($pdo);
$t->check(
    'unbound caller reaches every site: 202, got ' . $r['status'] . ' ' . json_encode($s),
    202 === $r['status'] && [2, 1] === $s[1] && [2, 1] === $s[2] && [2, 1] === $s[3]
);

hbaSeed($pdo);
$r = $run(['user' => 1, 'hosts' => [1, 2], 'model' => '999']);
$t->check('a model that does not exist: 400, nothing changes, got ' . $r['status'], 400 === $r['status'] && $noChange === hbaState($pdo));
$r = $run(['user' => 1, 'hosts' => [1, 2], 'model' => 'abc']);
$t->check('a model that is no number: 400, nothing changes, got ' . $r['status'], 400 === $r['status'] && $noChange === hbaState($pdo));
$r = $run(['user' => 1, 'hosts' => [1, 2], 'model' => '']);
$t->check('no model chosen: 400, nothing changes, got ' . $r['status'], 400 === $r['status'] && $noChange === hbaState($pdo));
$r = $run(['user' => 1, 'hosts' => [], 'model' => '2']);
$t->check('an empty selection: 400, nothing changes, got ' . $r['status'], 400 === $r['status'] && $noChange === hbaState($pdo));
$r = $run(['user' => 1, 'hosts' => [1, 'abc'], 'model' => '2']);
$t->check('a non-numeric host id: 400, nothing changes, got ' . $r['status'], 400 === $r['status'] && $noChange === hbaState($pdo));
$r = $run(['user' => 1, 'hosts' => [1, '2; DROP TABLE hosts'], 'model' => '2']);
$t->check('an id that holds SQL is a malformed id: 400, nothing changes, got ' . $r['status'], 400 === $r['status'] && $noChange === hbaState($pdo));
$r = $run(['user' => 1, 'hosts' => [1, 0], 'model' => '2']);
$t->check('host id 0: 400, nothing changes, got ' . $r['status'], 400 === $r['status'] && $noChange === hbaState($pdo));

hbaSeed($pdo);
$r = $run(['user' => 1, 'hosts' => [1, 1, '1', 2], 'model' => '2']);
$s = hbaState($pdo);
$t->check(
    'a duplicate id is one host: 202, got ' . $r['status'] . ' ' . json_encode($s),
    202 === $r['status'] && [2, 1] === $s[1] && [2, 1] === $s[2]
);

hbaSeed($pdo);
$r = $run(['user' => 3, 'hosts' => [1], 'model' => '2']);
$t->check(
    'host.view alone: refused 403, nothing changes, got ' . $r['status'],
    403 === $r['status'] && $noChange === hbaState($pdo)
);
$r = $run(['user' => 1, 'hosts' => [1], 'model' => '2', 'http' => 'GET']);
$t->check('a GET is refused (405), nothing changes, got ' . $r['status'], 405 === $r['status'] && $noChange === hbaState($pdo));

hbaSeed($pdo);
$r = $run(['user' => 1, 'hosts' => [1, 4], 'model' => 'auto']);
$s = hbaState($pdo);
$t->check(
    'Automatic clears the model and Manual (a pinned host too), got ' . json_encode($s),
    202 === $r['status'] && [null, 0] === $s[1] && [null, 0] === $s[4]
);
$r = $run(['user' => 1, 'hosts' => [1, 4], 'model' => 'none']);
$s = hbaState($pdo);
$t->check(
    'None clears the model and sets Manual, got ' . json_encode($s),
    202 === $r['status'] && [null, 1] === $s[1] && [null, 1] === $s[4]
);

// Two requests at once, different models: every host ends on one model.
// No FOG_TEST_SERIAL marker: the assertion holds whichever request lands
// last, so a drift in the start times under load cannot make it flaky.
hbaSeed($pdo);
$when = microtime(true) + 1.5;
$h1 = hbaStart($database, ['user' => 1, 'hosts' => [1, 2, 3, 4], 'model' => '1', 'http' => 'POST', 'wait' => $when]);
$h2 = hbaStart($database, ['user' => 1, 'hosts' => [4, 3, 2, 1], 'model' => '2', 'http' => 'POST', 'wait' => $when]);
$a = hbaFinish($h1);
$b = hbaFinish($h2);
$models = array_unique(array_map(static function ($p) {
    return json_encode($p);
}, hbaState($pdo)));
$t->check(
    'two at once: both answer 202 and every host holds the same model, got ' . $a['status'] . '/' . $b['status'] . ' ' . json_encode(hbaState($pdo)),
    202 === $a['status'] && 202 === $b['status'] && 1 === count($models)
);

// The router resolves the sub to host.edit for a POST, so no new permission.
$t->check(
    'the sub resolves to host.edit for a POST',
    'host.edit' === \FOG\Auth\Authorization::resolvePagePermission('host', 'setHardwareModel', true)
);

$t->finish();
