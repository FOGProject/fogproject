<?php
/**
 * A restricted site delete racing a change of the catch-all site (#3308),
 * over the real router and a real scratch database.
 *
 * THE RISK. Only an unrestricted user may delete the catch-all site
 * (Site::assertCatchAllDeletable()). The archive arm of
 * RouteEntityDelete::deletemass() used to run that check on ids read before
 * its transaction. An admin who made the site the catch-all (the two
 * UPDATEs of Site::makeCatchAll()) after that read, and before the delete
 * locked the row, let a restricted user delete the catch-all.
 *
 * The guard inputs:
 *  - who asks: a restricted member of the site (site.view, site.delete);
 *  - two at once: the flag commits after the delete read its ids and
 *    before its locking read; the flag commits before the delete starts;
 *  - control: the same delete with no flag change is allowed.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * FOG_TEST_SERIAL: the race case holds a row lock for a 3 s window, in
 * which the DELETE request must read its ids.
 *
 * Usage: FOG_TEST_DSN=... php tests/site-delete-catchall-race-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Runs the two UPDATEs of Site::makeCatchAll() for one site.
 *
 * @param \PDO $pdo    The connection, inside its transaction.
 * @param int  $siteID The site that becomes the catch-all.
 *
 * @return void
 */
function raceMakeCatchAll(\PDO $pdo, $siteID)
{
    $siteID = (int)$siteID;
    $pdo->exec("UPDATE `sites` SET `siteCatchAll` = NULL WHERE `siteCatchAll` IS NOT NULL AND `siteID` != $siteID");
    $pdo->exec("UPDATE `sites` SET `siteCatchAll` = 1 WHERE `siteID` = $siteID");
}

if ('1' === getenv('SNAP_CHILD')) {
    if ('flag' !== (string)getenv('RACE_ACTION')) {
        apiRouteChild();
        exit;
    }
    // The admin. The row lock is taken BEFORE this child says it is ready,
    // so the DELETE request cannot lock the row first.
    $siteID = (int)getenv('RACE_SITE');
    $hold = wsafePdo((string)getenv('SNAP_REAL_DB'));
    $hold->beginTransaction();
    $hold->query("SELECT `siteID` FROM `sites` WHERE `siteID` = $siteID FOR UPDATE")->fetchAll();
    $barrier = (string)getenv('SNAP_BARRIER');
    touch($barrier . '.ready.' . getmypid());
    $until = microtime(true) + 20;
    while (!is_file($barrier . '.go') && microtime(true) < $until) {
        usleep(1000);
    }
    // Wait while the DELETE request reads its ids (a plain read, which the
    // lock does not block), then make the site the catch-all and commit.
    usleep(3000000);
    raceMakeCatchAll($hold, $siteID);
    $hold->commit();
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP site delete catch-all race: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// A restricted caller: no '*'. User 1 is a member of site 2 only.
$restricted = ['SNAP_PERMS' => 'site.view,site.delete'];
$seed = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `siteUserMembers`');
    $pdo->exec('DELETE FROM `sites`');
    $pdo->exec('DELETE FROM `deletedObjects`');
    $pdo->exec('DELETE FROM `auditLog`');
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteCatchAll`) VALUES (1, 'race-catchall', 1), (2, 'race-site', NULL)");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
};
$sites = static function () use ($pdo) {
    return $pdo->query('SELECT `siteID`, `siteCatchAll` FROM `sites` ORDER BY 1')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$denied = static function () use ($pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'site.catchall' AND `alOutcome` = 'denied' AND `alSubjectID` = 2"
    )->fetchColumn();
};
$show = static function (array $r) {
    return $r['status'] . ' ' . substr($r['body'], 0, 200);
};

// Control: with no change of the flag, the member may delete their site.
$seed();
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/site/2', '', $restricted);
$t->check('control: a restricted member deletes their ordinary site: 200 (' . $show($r) . ')', 200 === $r['status']);
$t->check('control: site 2 is gone, the catch-all stays (' . json_encode($sites()) . ')', [1 => 1] === $sites());

// The flag commits before the delete starts.
$seed();
$pdo->beginTransaction();
raceMakeCatchAll($pdo, 2);
$pdo->commit();
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/site/2', '', $restricted);
$t->check('flag first: the restricted delete of the new catch-all is refused: 403 (' . $show($r) . ')', 403 === $r['status']);
$t->check('flag first: site 2 is still the catch-all (' . json_encode($sites()) . ')', 1 === (int)($sites()[2] ?? 0));

// The race: the flag commits after the delete read its ids and before its
// locking read returns.
$seed();
$race = wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', '', ['RACE_ACTION' => 'flag', 'RACE_SITE' => '2']],
    ['DELETE', '/fog/site/2', '', $restricted]
]);
$after = $sites();
$t->check('race: the restricted delete is refused: 403 (' . $show($race[1]) . ')', 403 === $race[1]['status']);
$t->check('race: site 2 is not deleted and is the catch-all (' . json_encode($after) . ')', 1 === (int)($after[2] ?? 0));
$t->check('race: there is a catch-all site', in_array(1, array_map('intval', $after), true));
$t->check('race: nothing is put in Recently Deleted', 0 === (int)$pdo->query(
    "SELECT COUNT(*) FROM `deletedObjects` WHERE BINARY `doType` = 'site' AND `doObjectID` = 2"
)->fetchColumn());
$t->check('race: one denied site.catchall row for site 2 (' . $denied() . ')', 1 === $denied());

$t->finish();
