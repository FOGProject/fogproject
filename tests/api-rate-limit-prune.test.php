<?php
/**
 * The rate limit table is pruned a few rows at a time (phase 4, item C).
 *
 * THE RISK. apiRateLimits gets one row for every principal and every IP that
 * ever calls the API. With no clean-up the table grows without bound, and a
 * scan of random IPv6 addresses fills the disk. RateLimit deletes rows whose
 * window ended more than an hour ago, at most 500 at a time, on about one
 * request in 100, so no request pays for a backlog.
 *
 * The clean-up is random, so a php-cgi request cannot show it. This test boots
 * FOG in this process against a real scratch database
 * (tests/lib/api-write-safety-db.php) and calls the private RateLimit::_prune()
 * that the random gate calls. One call deletes 500 of the 700 old rows and the
 * second deletes the other 200.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-rate-limit-prune.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api rate limit prune: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Router\RateLimit;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// A limit the loop never reaches: a request over the limit would end the test.
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");
$now = time();
$old = $pdo->prepare('INSERT INTO `apiRateLimits` (`rlKey`, `rlWindow`, `rlCount`) VALUES (?, ?, 1)');
$pdo->beginTransaction();
for ($i = 0; $i < 700; $i++) {
    // Windows that ended 2 hours ago: past the one hour the clean-up keeps.
    $old->execute(['old-' . $i, $now - 7200]);
}
// A window that ended 50 minutes ago is inside the hour and is kept.
$old->execute(['recent-1', $now - 3000]);
$pdo->commit();

FogTestHarness::boot('api-rate-limit-prune');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$count = static function ($like) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `apiRateLimits` WHERE `rlKey` LIKE '$like'")->fetchColumn();
};
$t->check('before: 700 old rows and one recent row', 700 === $count('old-%') && 1 === $count('recent-%'));
// The random gate is not under test. _prune() is the clean-up it calls.
FogTestHarness::callStatic('FOG\Router\RateLimit', '_prune', [$now]);
$t->check('one clean-up deletes at most 500 rows (' . $count('old-%') . ' left)', 200 === $count('old-%'));
FogTestHarness::callStatic('FOG\Router\RateLimit', '_prune', [$now]);
$t->check('the next clean-up deletes the rest (' . $count('old-%') . ' left)', 0 === $count('old-%'));
// Counted only now: a counted request runs the random gate, and a clean-up
// that fired inside it would make the two counts above wrong.
RateLimit::countPrincipal('u:1');
$t->check('a counted request writes its bucket', 1 === $count('p:u:1'));
$t->check('a window that ended less than an hour ago is kept', 1 === $count('recent-%'));
$t->check('the live bucket is kept', 1 === $count('p:u:1'));

$t->finish();
