<?php
/**
 * An agent token that v2 makes ends at the time its answer says (#3410).
 *
 * v2 answers a time with a zone, so the state and the sign-up must read the
 * stored end in the storage zone, whatever the time zone of PHP is.
 * tests/api-v2-secrets.test.php has the create and the list over HTTP.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/api-v2-agent-token-end-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Agent\Enrollment;
use FOG\Agent\Token;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 agent token end: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('v2tokenend');
$t = new FogChecks();
$pdo->exec("SET sql_mode = ''");
// Storage is UTC.
FogTestHarness::setStatic('StorageEpoch', '_row', ['seBoundary' => '2020-01-01 00:00:00', 'seZone' => 'UTC', 'seDbZone' => 'UTC', 'seSchema' => 1]);
$consume = new \ReflectionMethod(Enrollment::class, '_consumeToken');
$consume->setAccessible(true);
$end = static function () use ($pdo) {
    return (string)$pdo->query('SELECT `atExpires` FROM `agentEnrollToken` ORDER BY `atID` DESC LIMIT 1')->fetchColumn();
};

foreach (['America/Chicago', 'Asia/Tokyo'] as $zone) {
    date_default_timezone_set($zone);
    foreach (['active' => 3600, 'expired' => -3600] as $state => $seconds) {
        $token = Token::mint('t', 1, gmdate('Y-m-d H:i:s', time() + 86400), 'admin')['token'];
        $pdo->exec("UPDATE `agentEnrollToken` SET `atExpires` = '" . gmdate('Y-m-d H:i:s', time() + $seconds) . "' ORDER BY `atID` DESC LIMIT 1");
        $t->check("$zone: the state of the stored end is $state", $state === Token::state(1, $end()));
        $t->check("$zone: and the sign-up agrees", ('active' === $state) === (bool)$consume->invoke(null, $token));
    }
    Token::mint('t', 1, '2037-06-10T17:00:00-05:00', 'admin');
    $t->check("$zone: an end with an offset is stored in UTC, got " . $end(), '2037-06-10 22:00:00' === $end());
}
$t->check('a token with no use left is spent', 'spent' === Token::state(0, '2037-06-10 22:00:00'));

$t->finish();
