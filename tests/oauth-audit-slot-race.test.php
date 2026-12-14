<?php
/**
 * RateLimit::auditSlot() decides from its own atomic count (ADR 0054 D7).
 *
 * THE RISK. The unauthenticated token endpoint writes one refusal audit row
 * per address, client, reason and minute. If a request counted, then read
 * the count in a separate statement, two concurrent first requests would
 * both read 2 and both suppress: the window writes NO row, and the count
 * carried from the earlier window is lost. Exactly one request per key and
 * window must get "write the row", and only that request carries the count.
 *
 * Two real database connections. Connection A is the request under test.
 * Just after A's upsert statement executes (the exact point of the old race),
 * a hook runs a whole rival request on connection B, then A goes on. A race
 * through two OS processes is not deterministic, so the interleaving is made
 * by the statement hook. The hook is the only simulated part.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/oauth-audit-slot-race.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP oauth audit slot race: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\RateLimit;

/**
 * A statement that runs a callback once, just after the upsert executes.
 */
class AuditSlotRaceStatement extends \PDOStatement
{
    /** @var callable|null */
    public static $after = null;

    /**
     * @param array|null $params The parameters.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $ok = parent::execute($params);
        if (null !== self::$after && false !== strpos($this->queryString, 'INSERT INTO `apiRateLimits`')) {
            $hook = self::$after;
            self::$after = null;
            $hook();
        }

        return $ok;
    }
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

FogTestHarness::boot('oauth-audit-slot-race');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';')
    . ';dbname=' . $db . ';charset=utf8';
$opts = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false];
$connA = new \PDO($dsn, $user, $pass, $opts);
$connA->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [AuditSlotRaceStatement::class]);
$connB = new \PDO($dsn, $user, $pass, $opts);
$link = new \ReflectionProperty(FOG\Db\PDODB::class, '_link');
if (PHP_VERSION_ID < 80100) {
    $link->setAccessible(true);
}
$use = static function ($conn) use ($link) {
    $link->setValue(null, $conn);
};

/**
 * Runs one request on A with a rival request on B landing between A's
 * upsert and whatever A does next.
 *
 * @return array [A's answer, the rival's answer]
 */
$race = static function ($ip, $reason, $client) use ($use, $connA, $connB) {
    $rival = 'unset';
    AuditSlotRaceStatement::$after = static function () use ($use, $connA, $connB, $ip, $reason, $client, &$rival) {
        $use($connB);
        $rival = RateLimit::auditSlot($ip, $reason, $client);
        $use($connA);
    };
    $use($connA);
    $mine = RateLimit::auditSlot($ip, $reason, $client);
    AuditSlotRaceStatement::$after = null;

    return [$mine, $rival];
};
$writers = static function (array $answers) {
    return count(array_filter($answers, static function ($a) {
        return null !== $a;
    }));
};
$minute = static function () {
    $left = 60 - (time() % 60);
    if ($left < 5) {
        sleep($left + 1);
    }
};

// ---- Two concurrent first requests of a window: exactly one writes the row.
$minute();
$answers = $race('203.0.113.10', 'error=invalid_client', 0);
$t->check(
    'two concurrent first requests: exactly one is told to write the row (' . json_encode($answers) . ')',
    1 === $writers($answers)
);

// ---- The carried count goes to the one writer only.
$pdo->exec('DELETE FROM `apiRateLimits`');
$minute();
$now = time();
$old = $now - ($now % 60) - 60;
$key = FogTestHarness::callStatic('FOG\Router\RateLimit', '_auditKey', ['203.0.113.11', 'error=invalid_client', 0]);
$pdo->prepare('INSERT INTO `apiRateLimits` (`rlKey`, `rlWindow`, `rlCount`) VALUES (?, ?, 5)')->execute([$key, $old]);
$answers = $race('203.0.113.11', 'error=invalid_client', 0);
$t->check(
    'two concurrent requests over a rolled window: one writes, carrying 4, the other is suppressed (' . json_encode($answers) . ')',
    1 === $writers($answers) && in_array(4, $answers, true)
);
$t->check(
    'the carried count is cleared: the next refusal of the window writes nothing',
    null === RateLimit::auditSlot('203.0.113.11', 'error=invalid_client', 0)
);

// ---- The key holds the client row id.
$pdo->exec('DELETE FROM `apiRateLimits`');
$use($connA);
$clientOne = RateLimit::auditSlot('203.0.113.12', 'error=invalid_scope', 7);
$clientTwo = RateLimit::auditSlot('203.0.113.12', 'error=invalid_scope', 8);
$clientOneAgain = RateLimit::auditSlot('203.0.113.12', 'error=invalid_scope', 7);
$t->check(
    'two clients with the same address and reason each write a row',
    0 === $clientOne && 0 === $clientTwo && null === $clientOneAgain
);
$t->check(
    'the store key holds neither the reason nor the client id',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE '%invalid%' OR `rlKey` LIKE '%|%'")->fetchColumn()
);

$t->finish();
