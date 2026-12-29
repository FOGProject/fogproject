<?php
/**
 * The Reservations page says "Not in your sites" on a reservation whose MAC
 * belongs to a host of another site, also when the row holds no host id
 * (#4203).
 *
 * THE FAULT. netreservationsPost() looks up the MAC of a row with no host id
 * and refuses a change when the host is of another site. listing() did not
 * look, so the person saw a dash, and then "This reservation does not exist."
 *
 * THE WORLD is tests/lib/site-walk.php: site 10 (north) and site 11 (south).
 * Host 1 is of the north. Host 2, renamed pc-7 here, is of the south. The
 * member reaches site 10 only. roshSeed() adds the reservations:
 *
 *   1  host id 1                 the member's own host
 *   2  host id 2                 a host of the south
 *   3  no host id, MAC of pc-7   the row of the issue
 *   4  no host id, MAC of host 1
 *   5  no host id, a MAC no host has
 *   6  no host id, an IPv6 DUID
 *
 * Each request runs in a child under php-cgi, because Route::ids() has no
 * site rule in a CLI process.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The scratch database is fog_editfield_reshost_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/reservation-host-of-another-site-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Managers\NetworkReservationManager;
use FOG\Pages\NetworkManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP reservation of a host of another site: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/site-walk.php';
siteWalkChild();

$pdo = efdBoot('reshost');
$t = new FogChecks();

/**
 * Puts the world back, with the reservations of this test.
 *
 * @param \PDO $pdo   the connection
 * @param bool $sites false for an install with no sites
 *
 * @return void
 */
function roshSeed(\PDO $pdo, $sites = true)
{
    siteWalkSeed($pdo, $sites);
    foreach ([
        'DELETE FROM `networkReservations`',
        "UPDATE `hosts` SET `hostName` = 'pc-7' WHERE `hostID` = 2",
        "INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPending`, `hmPrimary`) VALUES (70, 2, '52:54:00:12:34:56', 0, 1)",
        'INSERT INTO `networkReservations` (`nrID`, `nrFamily`, `nrClient`, `nrAddress`, `nrHostID`) VALUES '
            . "(1, 'v4', '02:00:00:00:00:01', '192.0.2.21', 1), (2, 'v4', '02:00:00:00:00:02', '192.0.2.22', 2), "
            . "(3, 'v4', '52:54:00:12:34:56', '192.0.2.23', NULL), (4, 'v4', '02:00:00:00:00:04', '192.0.2.24', NULL), "
            . "(5, 'v4', '02:00:00:00:00:77', '192.0.2.25', NULL), (6, 'v6', '00:01:00:01:aa:bb:cc:dd', 'fd00::26', NULL)",
    ] as $sql) {
        $pdo->exec($sql);
    }
}

// Runs one method as one person.
$ask = static function ($user, $class, $method) use ($pdo) {
    return siteWalkRun(__FILE__, $pdo, $user, [
        'kind' => 'page', 'cgi' => true, 'class' => $class, 'method' => $method,
        'perms' => ['settings.view', 'settings.edit', 'host.view'],
    ]);
};
$is = static function ($label, $want, $got) use ($t) {
    $t->check($label . ', want ' . json_encode($want) . ', got ' . json_encode($got), $want === $got);
};
// listing() as one person: row id => [hostID, hostName, hostHidden].
$listing = static function ($user) use ($ask) {
    $got = $ask($user, NetworkReservationManager::class, 'listing');
    $hosts = [];
    foreach ((array)json_decode($got['body'], true) as $row) {
        $hosts[$row['id'] ?? 0] = [$row['hostID'] ?? null, $row['hostName'] ?? null, $row['hostHidden'] ?? null];
    }
    ksort($hosts);
    // The statements that match a MAC to its host, as hostsByMAC() does.
    $matches = array_values(array_filter($got['sql'], static function ($sql) {
        return false !== strpos($sql, '`m`.`hmMAC` IN (');
    }));
    return [$hosts, $matches, $got['body']];
};
$none = [0, '', false];
$hidden = [0, '', true];
$all = [1 => [1, 'north-1', false], 2 => [2, 'pc-7', false], 3 => $none, 4 => $none, 5 => $none, 6 => $none];

// ---- 1. The person of the north -------------------------------------------
roshSeed($pdo);
list($hosts, $matches, $body) = $listing(2);
$is('member: every row is still listed', [1, 2, 3, 4, 5, 6], array_keys($hosts));
$is('member: a row with the id of a visible host has its id and name', [1, 'north-1', false], $hosts[1] ?? null);
$is('member: a row with the id of a hidden host is hidden', $hidden, $hosts[2] ?? null);
$is('NO HOST ID, member: the MAC of a hidden host makes the row hidden, with no id and no name', $hidden, $hosts[3] ?? null);
$is('NO HOST ID, member: the MAC of a visible host leaves the row as it was', $none, $hosts[4] ?? null);
$is('NO HOST ID, member: a MAC no host has leaves the row as it was', $none, $hosts[5] ?? null);
$is('NO HOST ID, member: a DUID leaves the row as it was', $none, $hosts[6] ?? null);
$t->check('member: the name pc-7 is not in the answer', '' !== $body && false === strpos($body, 'pc-7'));
$is('member: one query matches the MACs of all four rows with no host id', [4], array_map(static function ($sql) {
    return substr_count($sql, '?');
}, $matches));

// ---- 2. The page they read ------------------------------------------------
$page = $ask(2, NetworkManagement::class, 'netreservations');
// The Host cell is the sixth of a row.
$cell = static function ($html, $id) {
    if (!preg_match('/<tr data-id="' . $id . '".*?<\/tr>/s', $html, $m)) {
        return null;
    }
    preg_match_all('/<td>(.*?)<\/td>/s', $m[0], $cells);
    return $cells[1][5] ?? null;
};
$is('member: the Host column of the row says so', 'Not in your sites', $cell($page['body'], 3));
$is('member: the Host column of a MAC no host has is a dash', '&mdash;', $cell($page['body'], 5));
$t->check('member: the name pc-7 is not in the page', '' !== $page['body'] && false === strpos($page['body'], 'pc-7'));

// ---- 3. The people with no limit ------------------------------------------
list($hosts, $matches) = $listing(1);
$is('admin: the rows are as before', $all, $hosts);
$is('admin: no MAC is looked up', [], $matches);
roshSeed($pdo, false);
list($hosts) = $listing(2);
$is('an install with no sites: the rows are as before', $all, $hosts);

// ---- 4. No row without a host id ------------------------------------------
roshSeed($pdo);
$pdo->exec('DELETE FROM `networkReservations` WHERE `nrHostID` IS NULL');
list($hosts, $matches) = $listing(2);
$is('member: rows that all have a host id are as before', [1 => [1, 'north-1', false], 2 => $hidden], $hosts);
$is('member: and no MAC is looked up', [], $matches);

// ---- 5. One call, outside the row loop ------------------------------------
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Managers/NetworkReservationManager.php');
$code = preg_match('/function listing\([^)]*\)\s*\{(.*?)\n    \}\n/s', $src, $m) ? $m[1] : '';
$t->check('listing() has one hostsByMAC( call', 1 === substr_count($code, 'hostsByMAC('));
$loops = preg_match_all('/\n        foreach \(.*?\n        \}\n/s', $code, $m) ? implode('', $m[0]) : '';
$t->check(
    'and it is in no loop',
    false !== strpos($loops, '$this->_shape($r)') && false === strpos($loops, 'hostsByMAC(')
);

$t->finish();
