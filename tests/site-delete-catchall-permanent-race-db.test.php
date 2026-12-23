<?php
/**
 * A permanent site delete racing a change of the catch-all site (#3377),
 * over the real router and a real scratch database.
 *
 * THE RISK. Only an unrestricted user may delete the catch-all site
 * (Site::assertCatchAllDeletable()). Route::deletemass() ran that check on
 * ids read outside the delete's transaction. An admin who made the site the
 * catch-all (the two UPDATEs of Site::makeCatchAll()) after that read, and
 * before the DELETE ran, let a restricted user delete the catch-all.
 * deletemass() now reads the ids FOR UPDATE and judges them inside the
 * transaction that holds the DELETE.
 *
 * The guard inputs:
 *  - who asks: a restricted member of the site (site.view, site.delete);
 *  - two at once: the flag commits after the delete read its ids and
 *    before its DELETE; the flag commits before the delete starts;
 *  - control: the same delete with no flag change is allowed.
 * And Site::destroy('name'): the delete is by id, the key it is given
 * does not choose the row.
 *
 * The order is forced by handshakes, not by sleeps: the admin holds the row
 * lock before the delete starts, and commits the flag once the server
 * reports the delete in LOCK WAIT on this test's database. Each wait has a
 * 30 s deadline, so a broken handshake fails a check instead of hanging.
 *
 * The database can refuse the locked read before the guard does: MariaDB
 * 11.6+ raises error 1020 for a row that changed after the snapshot, and
 * either server can pick the delete as a deadlock victim under load. The
 * delete then refuses with `server.database`, which is a refusal too.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * FOG_TEST_SERIAL: the race case holds a row lock between two connections
 * and reads the server's lock-wait list.
 *
 * Usage: FOG_TEST_DSN=... php tests/site-delete-catchall-permanent-race-db.test.php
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

/**
 * Waits until another connection on this database runs a statement on
 * `sites` that needs a lock. The caller holds the row that statement needs,
 * so a statement still running is waiting on that lock. PROCESSLIST and not
 * INNODB_TRX: MySQL 8.0.13 did not list the waiting transaction there.
 *
 * @param \PDO $pdo A connection to the scratch database, not the waiter.
 *
 * @return bool true when one was seen before the deadline
 */
function raceWaitForLockWait(\PDO $pdo)
{
    $until = microtime(true) + 30;
    do {
        $n = (int)$pdo->query(
            'SELECT COUNT(*) FROM information_schema.PROCESSLIST '
            . 'WHERE `DB` = DATABASE() AND `ID` != CONNECTION_ID() '
            . "AND `COMMAND` IN ('Query', 'Execute') AND `INFO` LIKE '%`sites`%' "
            . "AND (`INFO` LIKE '%FOR UPDATE%' OR `INFO` LIKE 'DELETE %')"
        )->fetchColumn();
        if ($n > 0) {
            return true;
        }
        usleep(20000);
    } while (microtime(true) < $until);
    return false;
}

/**
 * Waits for a file, 30 s at most.
 *
 * @param string $file The file.
 *
 * @return bool true when it exists
 */
function raceWaitForFile($file)
{
    $until = microtime(true) + 30;
    while (!is_file($file) && microtime(true) < $until) {
        usleep(10000);
    }
    return is_file($file);
}

/**
 * Waits at the wsafeConcurrent() barrier.
 *
 * @return void
 */
function raceBarrier()
{
    $barrier = (string)getenv('SNAP_BARRIER');
    touch($barrier . '.ready.' . getmypid());
    raceWaitForFile($barrier . '.go');
}

if ('1' === getenv('SNAP_CHILD')) {
    $action = (string)getenv('RACE_ACTION');
    if ('flag' === $action) {
        // The admin, by hand. The row lock is taken BEFORE this child says
        // it is ready, so the DELETE request cannot lock the row first. The
        // flag commits once the DELETE waits on that lock, which is after
        // it read its ids.
        $siteID = (int)getenv('RACE_SITE');
        $hold = wsafePdo((string)getenv('SNAP_REAL_DB'));
        $hold->beginTransaction();
        $hold->query("SELECT `siteID` FROM `sites` WHERE `siteID` = $siteID FOR UPDATE")->fetchAll();
        raceBarrier();
        $watch = wsafePdo((string)getenv('SNAP_REAL_DB'));
        $waited = raceWaitForLockWait($watch);
        raceMakeCatchAll($hold, $siteID);
        $hold->commit();
        echo "\n\n" . ($waited ? 'waited' : 'no lock wait');
        exit;
    }
    if ('destroyname' === $action) {
        // An unrestricted caller, through the real Site::destroy('name').
        // The in-memory name is another site's name, so a delete by the key
        // it was given would take that site.
        FogTestHarness::boot('site-delete-catchall-permanent-race');
        apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
        $site = new \FOG\Items\Site((int)getenv('RACE_SITE'));
        $site->set('name', (string)getenv('RACE_NAME'));
        try {
            $site->destroy('name');
            $result = 'destroyed';
        } catch (\Throwable $e) {
            $result = 'refused: ' . $e->getMessage();
        }
        echo "\n\n" . $result;
        exit;
    }
    if ('outertx' === $action) {
        // A restricted caller whose delete runs inside a transaction that
        // already read `sites` (a caller's transaction(), or a plugin
        // cascade that re-enters deletemass()). The snapshot is fixed by
        // that read. The flag then commits on another connection, and the
        // delete must still see it.
        FogTestHarness::boot('site-delete-catchall-permanent-race');
        apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['site.view', 'site.delete']]);
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
        $siteID = (int)getenv('RACE_SITE');
        $db = FogTestHarness::getStatic('FOGBase', 'DB');
        $result = 'no result';
        try {
            $db->transaction(static function () use ($db, $siteID, &$result) {
                $db->query('SELECT `siteID`, `siteCatchAll` FROM `sites`')->fetch(\PDO::FETCH_ASSOC, 'fetch_all');
                $other = wsafePdo((string)getenv('SNAP_REAL_DB'));
                raceMakeCatchAll($other, $siteID);
                \FOG\Router\Route::deletemass('site', ['id' => $siteID]);
                $result = 'deleted';
            });
        } catch (\Throwable $e) {
            $result = 'refused: ' . $e->getMessage();
        }
        echo "\n\n" . $result;
        exit;
    }
    apiRouteChild();
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP permanent site delete race: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// A restricted caller: no '*'. User 1 is a member of site 2 only.
$restricted = ['SNAP_PERMS' => 'site.view,site.delete'];
// Every case starts from this state.
$seed = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `siteUserMembers`');
    $pdo->exec('DELETE FROM `sites`');
    $pdo->exec('DELETE FROM `auditLog`');
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteCatchAll`) VALUES (1, 'race-catchall', 1), (2, 'race-site', NULL), (3, 'race-other', NULL)");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
    // Site 3 keeps site 2 from being the last ordinary site, which only a
    // user with full access may delete (b35079c3e3). It is not checked below.
};
// site id => flag, as ints. A driver may return either as a string.
$sites = static function () use ($pdo) {
    $out = [];
    foreach ($pdo->query('SELECT `siteID`, `siteCatchAll` FROM `sites` WHERE `siteID` IN (1, 2) ORDER BY 1')->fetchAll(\PDO::FETCH_NUM) as $row) {
        $out[(int)$row[0]] = (int)$row[1];
    }
    return $out;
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
$t->check('control: starts with site 1 the catch-all and site 2 not (' . json_encode($sites()) . ')', [1 => 1, 2 => 0] === $sites());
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
$t->check('flag first: site 2 is still the catch-all (' . json_encode($sites()) . ')', [1 => 0, 2 => 1] === $sites());

// The race: the flag commits after the delete read its ids, while the
// delete waits on the row lock.
$seed();
$race = wsafeConcurrent(__FILE__, $db, [
    ['POST', '/fog/management/index.php', '', ['RACE_ACTION' => 'flag', 'RACE_SITE' => '2']],
    ['DELETE', '/fog/site/2', '', $restricted]
]);
$after = $sites();
$t->check('race: the delete waited on the row lock (' . trim($race[0]['body']) . ')', 'waited' === trim($race[0]['body']));
// The database may refuse the locked read instead of the guard: MariaDB
// 11.6+ with error 1020 for the changed row, and either server with a
// deadlock under load (seen on MySQL 8.0.13 in CI). Both fail closed; the
// site check below is what must hold.
$refused = 403 === $race[1]['status']
    || false !== strpos($race[1]['body'], 'server.database');
$t->check('race: the restricted delete is refused (' . $show($race[1]) . ')', $refused);
$t->check('race: site 2 is not deleted and is the catch-all (' . json_encode($after) . ')', [1 => 0, 2 => 1] === $after);

$t->check('race: one denied site.catchall row for site 2 (' . $denied() . ')', 403 !== $race[1]['status'] || 1 === $denied());

// Site::destroy('name') deletes by id. The in-memory name is site 1's, the
// catch-all; site 2 goes and site 1 stays.
$seed();
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', '', ['RACE_ACTION' => 'destroyname', 'RACE_SITE' => '2', 'RACE_NAME' => 'race-catchall', 'SNAP_CHILD' => '1']);
$after = $sites();
$t->check('destroy(name): the call finishes (' . trim($r['body']) . ')', 'destroyed' === trim($r['body']));
$t->check('destroy(name): site 2 is gone and site 1 is untouched (' . json_encode($after) . ')', [1 => 1] === $after);

// A delete inside an outer transaction whose snapshot predates the flag.
$seed();
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/management/index.php', '', ['RACE_ACTION' => 'outertx', 'RACE_SITE' => '2']);
$after = $sites();
// MariaDB 11.6+ answers error 1020 for the row changed after the outer
// snapshot: a refusal too. The error ended the outer transaction, so
// transaction() throws it as the driver gave it (#3514).
$refused = (403 === $r['status'] && false !== strpos($r['body'], 'unrestricted user can delete the catch-all'))
    || false !== strpos($r['body'], 'server.database')
    || false !== strpos($r['body'], 'refused: SQLSTATE[HY000]: General error: 1020 ');
$t->check('outer transaction: the delete is refused (' . trim($r['body']) . ')', $refused);
$t->check('outer transaction: site 2 is not deleted and is the catch-all (' . json_encode($after) . ')', [1 => 0, 2 => 1] === $after);

// A delete the database refuses (a foreign key on `sites`) keeps the status
// and the explained text it had before the delete ran in a transaction.
$seed();
$pdo->exec('CREATE TABLE IF NOT EXISTS `raceSiteRef` (`rsrID` INT NOT NULL PRIMARY KEY, `rsrSiteID` INT NOT NULL, FOREIGN KEY (`rsrSiteID`) REFERENCES `sites` (`siteID`)) ENGINE=InnoDB');
$pdo->exec('DELETE FROM `raceSiteRef`');
$pdo->exec('INSERT INTO `raceSiteRef` (`rsrID`, `rsrSiteID`) VALUES (1, 2)');
$r = wsafeRequest(__FILE__, $db, 'DELETE', '/fog/site/2', '');
$t->check('constraint refusal: still 409 (' . $show($r) . ')', 409 === $r['status']);
$t->check('constraint refusal: not the generic database error (' . $show($r) . ')', false === strpos($r['body'], 'server.database'));
$t->check('constraint refusal: site 2 is still there (' . json_encode($sites()) . ')', [1 => 1, 2 => 0] === $sites());
$pdo->exec('DROP TABLE `raceSiteRef`');

$t->finish();
