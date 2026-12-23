<?php
/**
 * An agent enrollment token ends at the time that was asked for (#3410).
 *
 * THE BUG. strtotime() read the stored end in PHP's own time zone, and the
 * web form stored the typed time as it was. So a token of a server in Chicago
 * ended hours too early, and one of a server east of UTC hours too late.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/agent-token-end-time-db.test.php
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
use FOG\Items\APIToken;
use FOG\Items\Host;
use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP agent token end time: FOG_TEST_DSN not set\n";
    exit(0);
}

// The page method under test ends the request, so it runs in a child.
$child = 'list' === ($argv[1] ?? '');
require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('tokenend');
$t = new FogChecks();
$pdo->exec("SET sql_mode = ''");

// Storage is UTC, and the pages show this zone.
$zones = static function ($display) {
    FogTestHarness::setStatic('FOGBase', 'TimeZone', $display);
    FogTestHarness::setStatic('FOGBase', '_displayTimeZone', null);
    FogTestHarness::setStatic('StorageEpoch', '_row', ['seBoundary' => '2020-01-01 00:00:00', 'seZone' => $display, 'seDbZone' => 'UTC', 'seSchema' => 1]);
};
if ($child) {
    $zones('America/Chicago');
    $pdo->exec("INSERT INTO `agentEnrollToken` (`atName`, `atHash`, `atUses`, `atExpires`, `atCreated`) VALUES "
        . "('t', 'h', 1, '2027-01-10 23:00:00', '2026-12-01 23:00:00')");
    (new \ReflectionClass(HostManagement::class))->newInstanceWithoutConstructor()->getAgentTokenList();
}

$consume = new \ReflectionMethod(Enrollment::class, '_consumeToken');
$consume->setAccessible(true);
$at = static function ($change, $zone = 'UTC') {
    return (new \DateTime('now', new \DateTimeZone($zone)))->modify($change)->format('Y-m-d H:i:s');
};
$mint = static function ($expires) {
    try {
        return Token::mint('t', 1, $expires, 'admin')['token'];
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
};
$state = static function () {
    $rows = Token::rows();

    return end($rows)['state'];
};

$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_AGENT_ENROLL_DEPLOY_WINDOW', '2')");
// One zone on each side of the storage zone, and PHP on the other side.
foreach (['America/Chicago' => 'Asia/Tokyo', 'Asia/Tokyo' => 'America/Chicago'] as $zone => $phpZone) {
    date_default_timezone_set($phpZone);
    $zones($zone);
    $t->check("$zone: an end one hour ago is refused", 0 === strpos($mint($at('-1 hour')), 'expires must be'));

    $wanted = $at('+1 hour');
    $token = $mint($wanted);
    $t->check("$zone: an end in one hour is taken", 48 === strlen($token));
    $stored = $pdo->query('SELECT `atExpires` FROM `agentEnrollToken` ORDER BY `atID` DESC LIMIT 1')->fetchColumn();
    $t->check("$zone: and stored unchanged, got $stored", $wanted === $stored);
    $t->check("$zone: the list calls it active", 'active' === $state());
    FogTestHarness::setStatic('Route', 'apiRequest', true);
    $t->check("$zone: so does the API", 'active' === $state());
    FogTestHarness::setStatic('Route', 'apiRequest', false);
    $t->check("$zone: and it works", true === (bool)$consume->invoke(null, $token));

    $token = $mint($at('+1 hour'));
    $pdo->exec("UPDATE `agentEnrollToken` SET `atExpires` = '" . $at('-1 hour') . "' ORDER BY `atID` DESC LIMIT 1");
    $t->check("$zone: the list calls an ended token expired", 'expired' === $state());
    FogTestHarness::setStatic('Route', 'apiRequest', true);
    $t->check("$zone: so does the API", 'expired' === $state());
    FogTestHarness::setStatic('Route', 'apiRequest', false);
    $t->check("$zone: and it does not work", false === (bool)$consume->invoke(null, $token));

    $mint('2037-06-10T17:00:00-05:00');
    $stored = $pdo->query('SELECT `atExpires` FROM `agentEnrollToken` ORDER BY `atID` DESC LIMIT 1')->fetchColumn();
    $t->check("$zone: an end with an offset is stored in UTC, got $stored", '2037-06-10 22:00:00' === $stored);

    // The same fault in the other code that reads a stored time.
    $host = new Host();
    $t->check("$zone: a deploy one hour ago is recent", Enrollment::recentDeploy($host->set('deployed', $at('-1 hour'))));
    $t->check("$zone: a deploy three hours ago is not", !Enrollment::recentDeploy($host->set('deployed', $at('-3 hours'))));
    foreach (['-1 minute' => false, '-3 hours' => true] as $ago => $written) {
        $last = $at($ago);
        $key = (new APIToken())->set('lastUsed', $last);
        $key->touch();
        $t->check("$zone: a last use of $ago is " . ($written ? 'replaced' : 'kept'), $written === ($last !== $key->get('lastUsed')));
    }
}

// 23:00 UTC is 17:00 in Chicago.
$list = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' list 2>/dev/null');
$t->check(
    "the page shows both times in the viewer's zone, got " . substr($list, 0, 300),
    false !== strpos($list, '"expires":"2027-01-10 17:00:00"') && false !== strpos($list, '"created":"2026-12-01 17:00:00"')
);
$page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/HostManagement.php');
$from = strpos($page, 'function createAgentTokenAjax(');
$create = substr($page, $from, strpos($page, '::mint(', $from) - $from);
$t->check('the page converts the typed time before it makes the token', false !== strpos($create, 'self::displayToStorage($expires)'));

$form = substr($page, strpos($page, "'tokenName', _('Name')") - 400, 400);
$t->check("the form starts from the viewer's time", false !== strpos($form, "self::toDisplay()->modify('+7 days')"));

// The file deleter waits for the whole delay. [stored, shown, the right time in UTC]
$zones('Asia/Tokyo');
$queuedAt = new \ReflectionMethod(\FOG\Service\FileDeleter::class, '_queuedAt');
$queuedAt->setAccessible(true);
$utc = static function ($stored, $shown) use ($queuedAt) {
    return $queuedAt->invoke(null, $stored, $shown)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i');
};
$t->check('Tokyo: a normal row', '2026-06-01 03:00' === $utc('2026-06-01 03:00:00', '2026-06-01 12:00:00'));
$t->check('Tokyo: a row near the epoch, which the list shows as stored', '2026-06-01 03:00' === $utc('2026-06-01 03:00:00', '2026-06-01 03:00:00'));
$t->check('an item with no time does not wait', '2000' > $utc('0000-00-00 00:00:00', 'No Data'));
$zones('America/Chicago');
$t->check('Chicago: a normal row', '2026-06-01 17:00' === $utc('2026-06-01 17:00:00', '2026-06-01 12:00:00'));
$t->check('Chicago: a row from before the epoch, in the old zone', '2026-06-01 17:00' === $utc('2026-06-01 12:00:00', '2026-06-01 12:00:00'));
$t->check('Chicago: the hour that comes twice in autumn', '2026-11-01 07:30' === $utc('2026-11-01 07:30:00', '2026-11-01 01:30:00'));

$t->finish();
