<?php
/**
 * The sweep seals the plain stored secrets, and the named step runs it (#3156).
 *
 * Runs StoredSecret::sweep() and the step gh3156-seal-stored-secrets against
 * a real database, with a key file this test owns:
 *
 *   - The sweep seals a plain host, node and setting value, and counts them.
 *   - A second sweep changes nothing.
 *   - A row that changes between the read and the update is not overwritten
 *     (the update only runs on the value that was read).
 *   - A column too narrow for the sealed text keeps its plain value and
 *     logs once.
 *   - A missing key seals nothing, and the step still succeeds.
 *   - The step widens the three columns, and a second run has nothing to do.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The rig makes the scratch database, named per run with getmypid(), and
 * drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' php tests/stored-secret-sweep-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\Schema;
use FOG\Util\StoredSecret;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP stored secret sweep DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// Before boot, so init.php's own default does not take the name.
$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-stored-sweep-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/stored.key';
mkdir($keyDir, 0700, true);
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
register_shutdown_function(function () use ($keyFile, $keyDir, $keyRoot) {
    @unlink($keyFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
});

require __DIR__ . '/lib/node-report-rig.php';

$pdo = nodeReportRigOpen('stsweep');
$t = new FogChecks();

$cls = StoredSecret::class;
$reset = function () use ($cls) {
    FogTestHarness::setStatic($cls, 'opened', []);
    FogTestHarness::setStatic($cls, 'usable', false);
    FogTestHarness::setStatic($cls, 'logged', []);
    StoredSecret::useCanary('');
};
$reset();

$raw = function (string $sql, array $args = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return $st->fetchColumn();
};

// A handle that changes a row between the sweep's read and its update.
class SweepRacePdo extends \PDO
{
    /** @var \PDO|null The other writer. */
    public $other = null;
    /** @var string The statement to run before the next update prepares. */
    public $before = '';

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        if ('' !== $this->before && 0 === strpos($query, 'UPDATE `hosts` SET `hostProductKey`')) {
            $this->other->exec($this->before);
            $this->before = '';
        }
        return parent::prepare($query, $options);
    }
}

$pdo->exec(
    "INSERT INTO hosts (hostName, hostADPass, hostProductKey, hostSecToken)"
    . " VALUES ('sweep1', 'ad-pass-1', 'KEY-1', ''), ('sweep2', '', '', '')"
);
$h1 = (int)$raw("SELECT hostID FROM hosts WHERE hostName = 'sweep1'");
$h2 = (int)$raw("SELECT hostID FROM hosts WHERE hostName = 'sweep2'");
nodeReportRigNode($pdo, 7, 1, true, '10.9.9.9');
$pdo->exec("UPDATE nfsGroupMembers SET ngmPass = 'node-pass', ngmKey = 'node-key' WHERE ngmID = 7");
$pdo->exec(
    "INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory)"
    . " VALUES ('FOG_PROXY_PASSWORD', 'x', 'proxy-pass', 'Proxy'),"
    . " ('FOG_TFTP_FTP_PASSWORD', 'x', '', 'TFTP')"
    . " ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);

// -------------------------------------------------------------------- sweep

$n = StoredSecret::sweep($pdo);
$t->check('the sweep seals the plain values', $n >= 5);
$sealed = (string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$h1]);
$t->check('a host password is sealed', StoredSecret::isSealed($sealed));
$t->check('and opens to the plain value', 'ad-pass-1' === StoredSecret::open($sealed));
$t->check(
    'a node password and key are sealed',
    StoredSecret::isSealed((string)$raw('SELECT ngmPass FROM nfsGroupMembers WHERE ngmID = 7'))
    && StoredSecret::isSealed((string)$raw('SELECT ngmKey FROM nfsGroupMembers WHERE ngmID = 7'))
);
$t->check(
    'a secret setting is sealed',
    StoredSecret::isSealed((string)$raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_PROXY_PASSWORD'"))
);
$t->check(
    'an empty value stays empty',
    '' === (string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$h2])
    && '' === (string)$raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_TFTP_FTP_PASSWORD'")
);
$t->check(
    'the canary is stored sealed',
    StoredSecret::isSealed((string)$raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_STORED_SECRET_CHECK'"))
);

$before = [
    $raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$h1]),
    $raw('SELECT ngmPass FROM nfsGroupMembers WHERE ngmID = 7'),
    $raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_PROXY_PASSWORD'"),
];
$t->check('a second sweep seals nothing', 0 === StoredSecret::sweep($pdo));
$after = [
    $raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$h1]),
    $raw('SELECT ngmPass FROM nfsGroupMembers WHERE ngmID = 7'),
    $raw("SELECT settingValue FROM globalSettings WHERE settingKey = 'FOG_PROXY_PASSWORD'"),
];
$t->check('and changes no stored text', $before === $after);

// ------------------------------------------------------------- a CAS loser

$pdo->exec("UPDATE hosts SET hostProductKey = 'KEY-RACE' WHERE hostID = " . $h1);
$race = new SweepRacePdo(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'))
    . ';dbname=' . $raw('SELECT DATABASE()') . ';charset=utf8',
    false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$race->other = $pdo;
$race->before = "UPDATE hosts SET hostProductKey = 'KEY-OTHER' WHERE hostID = " . $h1;
$n = StoredSecret::sweep($race);
$t->check('a row that changed after the read is not overwritten', 'KEY-OTHER' === (string)$raw('SELECT hostProductKey FROM hosts WHERE hostID = ?', [$h1]));
$t->check('and the loser seals nothing', 0 === $n);
$t->check('the next sweep seals the new value', 1 === StoredSecret::sweep($pdo));
$t->check(
    'and it opens',
    'KEY-OTHER' === StoredSecret::open((string)$raw('SELECT hostProductKey FROM hosts WHERE hostID = ?', [$h1]))
);

// ----------------------------------- a plain value that starts with the mark

$pdo->exec("UPDATE hosts SET hostProductKey = 'fogsec1:typed-by-a-person' WHERE hostID = " . $h1);
$t->check('the sweep seals a plain value that only starts with the mark', 1 === StoredSecret::sweep($pdo));
$markStored = (string)$raw('SELECT hostProductKey FROM hosts WHERE hostID = ?', [$h1]);
$t->check(
    'and it reads back exactly',
    StoredSecret::isSealed($markStored) && 'fogsec1:typed-by-a-person' === StoredSecret::open($markStored)
);

// ------------------------------------------------------- a too narrow column

$pdo->exec("ALTER TABLE hosts MODIFY hostPubKey varchar(40) NOT NULL DEFAULT ''");
$pdo->exec("UPDATE hosts SET hostPubKey = 'narrow-key' WHERE hostID = " . $h1);
$reset();
$n = StoredSecret::sweep($pdo);
$t->check(
    'the sweep widens a column too narrow for the sealed text, then seals it',
    1 === $n && StoredSecret::isSealed((string)$raw('SELECT hostPubKey FROM hosts WHERE hostID = ?', [$h1]))
);
$t->check(
    'and the stored value opens to the plain value',
    'narrow-key' === StoredSecret::open((string)$raw('SELECT hostPubKey FROM hosts WHERE hostID = ?', [$h1]))
);
$logged = FogTestHarness::getStatic($cls, 'logged');
$t->check('and logs the widening', isset($logged['widen-hosts-hostPubKey']));
// A column that stays narrow (the ALTER cannot run) keeps its plain value.
$pdo->exec("UPDATE hosts SET hostPubKey = 'narrow-again' WHERE hostID = " . $h1);
$reset();
$cols = new \ReflectionMethod($cls, '_sweepColumn');
$cols->setAccessible(true);
$pdo->exec("ALTER TABLE hosts MODIFY hostPubKey varchar(40) NOT NULL DEFAULT ''");
$n = $cols->invoke(null, $pdo, 'hosts', 'hostID', 'hostPubKey');
$t->check(
    'a column that is still too narrow keeps the plain value and logs once',
    0 === $n
    && 'narrow-again' === (string)$raw('SELECT hostPubKey FROM hosts WHERE hostID = ?', [$h1])
    && isset(FogTestHarness::getStatic($cls, 'logged')['width-hosts-hostPubKey'])
);
$pdo->exec("ALTER TABLE hosts MODIFY hostPubKey longtext NOT NULL");
$t->check('widened, the next sweep seals it', 1 === StoredSecret::sweep($pdo));

// -------------------------------------------------------------- the step

$steps = Schema::namedSteps();
$step = null;
foreach ($steps as $candidate) {
    if ('gh3156-seal-stored-secrets' === ($candidate['id'] ?? '')) {
        $step = $candidate;
    }
}
$t->check('the step is loaded', null !== $step);
$t->check('and requires the latest earlier step', ['gh3169-hash-api-tokens'] === ($step['requires'] ?? null));

$runStep = function () use ($step, $pdo) {
    $strings = 0;
    $ok = true;
    foreach ($step['run']() as $statement) {
        if (is_callable($statement)) {
            $ok = $ok && true === $statement();
        } else {
            ++$strings;
            $pdo->exec($statement);
        }
    }
    return [$strings, $ok];
};
$type = function (string $table, string $column) use ($raw) {
    return strtolower((string)$raw(
        'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
        . ' AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        [$table, $column]
    ));
};

// Put the three columns back as an older database holds them.
$pdo->exec("ALTER TABLE hosts MODIFY hostADPass varchar(250) NOT NULL DEFAULT ''");
$pdo->exec("ALTER TABLE nfsGroupMembers MODIFY ngmPass varchar(250) NOT NULL, MODIFY ngmKey varchar(250) NOT NULL DEFAULT ''");
$pdo->exec("UPDATE hosts SET hostADPass = 'ad-pass-old' WHERE hostID = " . $h2);
$reset();
list($strings, $ok) = $runStep();
$t->check('the step has no SQL string: the sweep widens', 0 === $strings);
$t->check('and succeeds', $ok);
$t->check(
    'the three columns are text',
    'text' === $type('hosts', 'hostADPass')
    && 'text' === $type('nfsGroupMembers', 'ngmPass')
    && 'text' === $type('nfsGroupMembers', 'ngmKey')
);
$t->check(
    'the plain value was sealed after the widening',
    StoredSecret::isSealed((string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$h2]))
);
$stmt = $pdo->query(
    "SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
    . " AND TABLE_NAME = 'nfsGroupMembers' AND COLUMN_NAME = 'ngmPass'"
);
$default = (string)$stmt->fetchColumn();
$t->check('ngmPass carries an empty default', in_array($default, ['', "''"], true));
list($strings, $ok) = $runStep();
$t->check('a second run has nothing to widen and succeeds', 0 === $strings && $ok);

// ------------------------------------------------------------ key missing

$pdo->exec("UPDATE hosts SET hostADPass = 'ad-pass-new' WHERE hostID = " . $h2);
$keyBody = (string)file_get_contents($keyFile);
unlink($keyFile);
$reset();
$t->check('with no key the sweep seals nothing', 0 === StoredSecret::sweep($pdo));
list($strings, $ok) = $runStep();
$t->check('and the step still succeeds', 0 === $strings && $ok);
$t->check(
    'the value stays plain',
    'ad-pass-new' === (string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$h2])
);
file_put_contents($keyFile, $keyBody);
$reset();
$t->check('with the key back the sweep seals it', StoredSecret::sweep($pdo) >= 1);

// ------------------------------------------------------------- wrong key

$pdo->exec("UPDATE hosts SET hostADPass = 'ad-pass-wrong' WHERE hostID = " . $h2);
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
$reset();
$t->check('under another key the sweep seals nothing', 0 === StoredSecret::sweep($pdo));
list($strings, $ok) = $runStep();
$t->check('and the step still succeeds', $ok);
$t->check(
    'the value stays plain',
    'ad-pass-wrong' === (string)$raw('SELECT hostADPass FROM hosts WHERE hostID = ?', [$h2])
);
file_put_contents($keyFile, $keyBody);
$reset();

// #4504: the sweep says what it left plain. The key goes after the check that
// it is there.
file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
$pdo->exec("UPDATE hosts SET hostProductKey = 'KEY-LEFT-PLAIN' WHERE hostID = " . $h1);
$reset();
StoredSecret::usable();
unlink($keyFile);
$log = implode("\n", FogTestHarness::errorLogOf(static function () use ($cols, $pdo, $cls) {
    $cols->invoke(null, $pdo, 'hosts', 'hostID', 'hostProductKey');
    $canary = new \ReflectionMethod($cls, '_createCanary');
    $canary->setAccessible(true);
    $canary->invoke(null, $pdo);
}));
$t->check('a value that did not encrypt is logged with its column: ' . $log, false !== strpos($log, 'A secret of hosts.hostProductKey was not sealed'));
$t->check(
    'the check value has its own line: it is no secret, and nothing was stored',
    false !== strpos($log, 'FOG_STORED_SECRET_CHECK, the value that tests stored.key, was not stored')
    && false === strpos($log, 'A secret of FOG_STORED_SECRET_CHECK')
);
$t->check('and the line never has the value', false === strpos($log, 'KEY-LEFT-PLAIN')
    && 'KEY-LEFT-PLAIN' === (string)$raw('SELECT hostProductKey FROM hosts WHERE hostID = ?', [$h1]));
$pdo->exec('RENAME TABLE `plugins` TO `pluginsAway`');
$targets = new \ReflectionMethod($cls, '_pluginTargets');
$targets->setAccessible(true);
$log = implode("\n", FogTestHarness::errorLogOf(static function () use ($targets, $pdo) {
    $targets->invoke(null, $pdo);
}));
$pdo->exec('RENAME TABLE `pluginsAway` TO `plugins`');
$t->check('a plugin list that cannot be read is logged: ' . $log, false !== strpos($log, 'The stored secrets of plugins were not sealed'));
$log = FogTestHarness::errorLogOf(static function () use ($targets, $pdo) {
    $targets->invoke(null, $pdo);
});
$t->check('one that can be read is not', [] === $log);

$t->finish();
