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
 * FOG_TEST_SERIAL: forces a race between two connections; CPU load from tests running beside it makes the timing flaky.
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

    /** @var string The statement text that fires the hook. */
    public static $match = 'INSERT INTO `apiRateLimits`';

    /**
     * @param array|null $params The parameters.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        $ok = parent::execute($params);
        if (null !== self::$after && false !== strpos($this->queryString, self::$match)) {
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
$prefix = FogTestHarness::callStatic('FOG\Router\RateLimit', '_auditPrefix', ['203.0.113.11', 'error=invalid_client', 0]);
$seed = $pdo->prepare('INSERT INTO `apiRateLimits` (`rlKey`, `rlWindow`, `rlCount`) VALUES (?, ?, ?)');
$seed->execute([$prefix . $old, $old, 5]);
$answers = $race('203.0.113.11', 'error=invalid_client', 0);
$t->check(
    'two concurrent requests over a rolled window: one writes, carrying 4, the other is suppressed (' . json_encode($answers) . ')',
    1 === $writers($answers) && in_array(4, $answers, true)
);
$t->check(
    'the carried count is cleared: the next refusal of the window writes nothing',
    null === RateLimit::auditSlot('203.0.113.11', 'error=invalid_client', 0)
);
$t->check(
    'the key is a:<ip>:<32 hex>:<window start>, 91 characters at most',
    1 === preg_match('/^a:203\.0\.113\.11:[0-9a-f]{32}:\d{10}$/', $prefix . $old) && strlen($prefix . $old) <= 91
);

// ---- The carry sums every older window and consumes the rows it summed, so
// a second writer in a later window does not count them again.
$pdo->exec('DELETE FROM `apiRateLimits`');
$minute();
$now = time();
$cur = $now - ($now % 60);
$prefix = FogTestHarness::callStatic('FOG\Router\RateLimit', '_auditPrefix', ['203.0.113.13', 'error=invalid_client', 0]);
$other = FogTestHarness::callStatic('FOG\Router\RateLimit', '_auditPrefix', ['203.0.113.130', 'error=invalid_client', 0]);
$seed->execute([$prefix . ($cur - 120), $cur - 120, 5]);
$seed->execute([$prefix . ($cur - 60), $cur - 60, 3]);
$seed->execute([$other . ($cur - 60), $cur - 60, 9]);
$use($connA);
$first = RateLimit::auditSlot('203.0.113.13', 'error=invalid_client', 0);
$t->check('the first writer carries (5 - 1) + (3 - 1) = 6 (' . json_encode($first) . ')', 6 === $first);
$t->check(
    'the rows it summed are deleted; another address is untouched',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE '" . $prefix . "%' AND `rlWindow` < $cur")->fetchColumn()
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` = '" . $other . ($cur - 60) . "'")->fetchColumn()
);
// Make the current window an older one, as if a minute passed: the next
// writer must carry only that window's own count, not the 6 again.
$pdo->prepare('UPDATE `apiRateLimits` SET `rlKey` = ?, `rlWindow` = ? WHERE `rlKey` = ?')
    ->execute([$prefix . ($cur - 180), $cur - 180, $prefix . $cur]);
$second = RateLimit::auditSlot('203.0.113.13', 'error=invalid_client', 0);
$t->check('a second writer in a later window does not count the first carry again (' . json_encode($second) . ')', 0 === $second);

// ---- The carry counts a row only when its own DELETE, at the count it read,
// removed it. A rival lands between the writer's SELECT and its DELETE.
$carryRace = static function ($ip, callable $rival) use ($pdo, $seed, $use, $connA, $connB) {
    $pdo->exec('DELETE FROM `apiRateLimits`');
    $now = time();
    $cur = $now - ($now % 60);
    $prefix = FogTestHarness::callStatic('FOG\Router\RateLimit', '_auditPrefix', [$ip, 'error=invalid_client', 0]);
    $old = $prefix . ($cur - 60);
    $seed->execute([$old, $cur - 60, 4]);
    AuditSlotRaceStatement::$match = 'SELECT `rlKey`';
    AuditSlotRaceStatement::$after = static function () use ($connB, $rival, $old) {
        $rival($connB, $old);
    };
    $use($connA);
    $carried = RateLimit::auditSlot($ip, 'error=invalid_client', 0);
    AuditSlotRaceStatement::$after = null;
    AuditSlotRaceStatement::$match = 'INSERT INTO `apiRateLimits`';
    $left = $pdo->prepare('SELECT `rlCount` FROM `apiRateLimits` WHERE `rlKey` = ?');
    $left->execute([$old]);

    return [$carried, $left->fetchColumn(), $prefix, $cur];
};
$minute();
// A late request of the old window adds one after the writer read the row.
list($carried, $left, $prefix, $cur) = $carryRace('203.0.113.14', static function ($conn, $key) {
    $conn->prepare('UPDATE `apiRateLimits` SET `rlCount` = `rlCount` + 1 WHERE `rlKey` = ?')->execute([$key]);
});
$t->check(
    'a row that grew after the read is not counted and is left in place (carried '
    . json_encode($carried) . ', row count ' . json_encode($left) . ')',
    0 === $carried && 5 === (int)$left
);
// The next writer, as if a minute passed, carries that row once.
$pdo->prepare('UPDATE `apiRateLimits` SET `rlKey` = ?, `rlWindow` = ? WHERE `rlKey` = ?')
    ->execute([$prefix . ($cur - 180), $cur - 180, $prefix . $cur]);
$use($connA);
$next = RateLimit::auditSlot('203.0.113.14', 'error=invalid_client', 0);
$t->check('the next writer carries the grown row once (5 - 1 = 4, got ' . json_encode($next) . ')', 4 === $next);
// Another writer deletes the row after this writer read it.
list($carried) = $carryRace('203.0.113.15', static function ($conn, $key) {
    $conn->prepare('DELETE FROM `apiRateLimits` WHERE `rlKey` = ?')->execute([$key]);
});
$t->check('a row another writer deleted after the read is not counted (got ' . json_encode($carried) . ')', 0 === $carried);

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

// ---- An empty address is deduplicated, keyed as '-'.
$pdo->exec('DELETE FROM `apiRateLimits`');
$use($connA);
$emptyFirst = RateLimit::auditSlot('', 'error=invalid_client', 0);
$emptySecond = RateLimit::auditSlot('', 'error=invalid_client', 0);
$t->check(
    'an empty address: the first refusal writes, the second in the minute does not ('
    . json_encode([$emptyFirst, $emptySecond]) . ')',
    0 === $emptyFirst && null === $emptySecond
);

// ---- An unvalidated, oversized REMOTE_ADDR is hashed, so the key fits rlKey.
$pdo->exec('DELETE FROM `apiRateLimits`');
$longIp = str_repeat('x', 200);
$longFirst = RateLimit::auditSlot($longIp, 'error=invalid_client', 0);
$longSecond = RateLimit::auditSlot($longIp, 'error=invalid_client', 0);
$t->check(
    'an oversized address: the first refusal writes, the second does not ('
    . json_encode([$longFirst, $longSecond]) . ')',
    0 === $longFirst && null === $longSecond
);
$keys = $pdo->query("SELECT `rlKey` FROM `apiRateLimits` WHERE `rlKey` LIKE 'a:h%'")->fetchAll(\PDO::FETCH_COLUMN);
$tooLong = array_filter($keys, static function ($k) {
    return strlen($k) > 191;
});
$rawStored = array_filter($keys, static function ($k) {
    return false !== strpos($k, 'xxxxxxxx');
});
$t->check(
    'the oversized address has one key, at most 191 characters, with no raw address text',
    1 === count($keys) && 0 === count($tooLong) && 0 === count($rawStored)
);
// A 60-character address is hashed too (over the 45-character IPv6 bound).
$sixty = str_repeat('y', 60);
$sixtyFirst = RateLimit::auditSlot($sixty, 'error=invalid_client', 0);
$sixtySecond = RateLimit::auditSlot($sixty, 'error=invalid_client', 0);
$sixtyKeys = $pdo->query("SELECT `rlKey` FROM `apiRateLimits` WHERE `rlKey` LIKE 'a:h%'")->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'a 60-character address: writes once, then null; every a:h key is at most 191 characters and holds no raw text ('
    . json_encode([$sixtyFirst, $sixtySecond]) . ')',
    0 === $sixtyFirst && null === $sixtySecond && 2 === count($sixtyKeys)
    && 0 === count(array_filter($sixtyKeys, static function ($k) use ($sixty) {
        return strlen($k) > 191 || false !== strpos($k, $sixty);
    }))
);

$t->finish();
