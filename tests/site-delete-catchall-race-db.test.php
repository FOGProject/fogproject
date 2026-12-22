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
 * The other order: an unrestricted delete locks the site row first, and
 * the real Site::makeCatchAll() waits on it. makeCatchAll() used to clear
 * the old catch-all, then set the flag on a row that was gone, and the
 * install was left with no catch-all. It now finds no row, refuses and
 * rolls back, so the old catch-all keeps its flag.
 *
 * The order is forced by handshakes, not by sleeps: a side waits for a
 * file the other side writes, or for the server to report the other
 * connection in LOCK WAIT on this test's database. Each wait has a 30 s
 * deadline, so a broken handshake fails a check instead of hanging.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * FOG_TEST_SERIAL: the race cases hold row locks between two connections
 * and read the server's lock-wait list.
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

/**
 * Waits until another connection on this database runs a locking statement
 * on `sites`. The caller holds the row that statement needs, so a statement
 * still running is waiting on that lock. PROCESSLIST and not INNODB_TRX:
 * MySQL 8.0.13 did not list the waiting transaction there.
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
            . "AND (`INFO` LIKE '%FOR UPDATE%' OR `INFO` LIKE 'UPDATE %')"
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
 * The router child calls this before the request runs. With RACE_DIR set,
 * a RECYCLEBIN_CAPTURE listener runs after the site delete's locking read:
 * it writes RACE_DIR/locked, then holds the transaction open until another
 * connection waits on the lock.
 *
 * @param object $db The fake database of the harness.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $dir = (string)getenv('RACE_DIR');
    if ('' === $dir) {
        return;
    }
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'RECYCLEBIN_CAPTURE',
        static function ($args) use ($dir) {
            if ('site' !== $args['type']) {
                return;
            }
            touch($dir . '/locked');
            if (!raceWaitForLockWait(wsafePdo((string)getenv('SNAP_REAL_DB')))) {
                touch($dir . '/no-lock-wait');
            }
        }
    );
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
    if ('makecatchall' === $action) {
        // The admin, through the real Site::makeCatchAll(). It starts once
        // the delete holds the row lock.
        FogTestHarness::boot('site-delete-catchall-race');
        apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
        $site = new \FOG\Items\Site((int)getenv('RACE_SITE'));
        raceBarrier();
        if (!raceWaitForFile((string)getenv('RACE_DIR') . '/locked')) {
            echo "\n\nno lock";
            exit;
        }
        try {
            $site->makeCatchAll(true);
            $result = 'set';
        } catch (\Throwable $e) {
            $result = 'refused: ' . $e->getMessage();
        }
        echo "\n\n" . $result;
        exit;
    }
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
    apiRouteChild();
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
// Every case starts from this state.
$seed = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `siteUserMembers`');
    $pdo->exec('DELETE FROM `sites`');
    $pdo->exec('DELETE FROM `deletedObjects`');
    $pdo->exec('DELETE FROM `auditLog`');
    // Site 3 is only there so that site 2 is never the last site, which only
    // full access may delete.
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteCatchAll`) VALUES (1, 'race-catchall', 1), (2, 'race-site', NULL), (3, 'race-other', NULL)");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
};
// site id => flag, as ints. A driver may return either as a string.
$sites = static function () use ($pdo) {
    $out = [];
    foreach ($pdo->query('SELECT `siteID`, `siteCatchAll` FROM `sites` WHERE `siteID` < 3 ORDER BY 1')->fetchAll(\PDO::FETCH_NUM) as $row) {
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
// A fresh handshake directory per case.
$dirs = [];
$newDir = static function () use (&$dirs) {
    $dir = tempnam(sys_get_temp_dir(), 'fog-race-');
    unlink($dir);
    mkdir($dir, 0700);
    $dirs[] = $dir;
    return $dir;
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
// The database can refuse the locked read before the guard does: MariaDB
// 11.6+ with error 1020 for the changed row, and either server with a
// deadlock under load (seen on MySQL 8.0.13 in CI). Both fail closed; the
// site checks below are what must hold.
$refused = 403 === $race[1]['status']
    || false !== strpos($race[1]['body'], 'server.database');
$t->check('race: the restricted delete is refused (' . $show($race[1]) . ')', $refused);
$t->check('race: site 2 is not deleted and is the catch-all (' . json_encode($after) . ')', [1 => 0, 2 => 1] === $after);
$t->check('race: nothing is put in Recently Deleted', 0 === (int)$pdo->query(
    "SELECT COUNT(*) FROM `deletedObjects` WHERE BINARY `doType` = 'site' AND `doObjectID` = 2"
)->fetchColumn());
$t->check('race: one denied site.catchall row for site 2 (' . $denied() . ')', 403 !== $race[1]['status'] || 1 === $denied());

// The other order: the delete locks site 2 first and holds it until the
// real makeCatchAll() on site 2 waits on the row. makeCatchAll() then finds
// the row gone. The old catch-all keeps its flag.
$seed();
$dir = $newDir();
$race = wsafeConcurrent(__FILE__, $db, [
    ['DELETE', '/fog/site/2', '', ['RACE_DIR' => $dir]],
    ['POST', '/fog/management/index.php', '', ['RACE_ACTION' => 'makecatchall', 'RACE_SITE' => '2', 'RACE_DIR' => $dir]]
]);
$after = $sites();
$t->check(
    'delete first: the delete held the lock until makeCatchAll() waited on it',
    is_file($dir . '/locked') && !is_file($dir . '/no-lock-wait')
);
$t->check('delete first: the delete of site 2 succeeds (' . $show($race[0]) . ')', 200 === $race[0]['status']);
$t->check(
    'delete first: makeCatchAll() on the deleted site is refused (' . trim($race[1]['body']) . ')',
    0 === strpos(trim($race[1]['body']), 'refused:')
);
$t->check('delete first: site 1 is still the catch-all (' . json_encode($after) . ')', [1 => 1] === $after);

foreach ($dirs as $dir) {
    foreach ((array)glob($dir . '/*') as $file) {
        @unlink($file);
    }
    @rmdir($dir);
}

$t->finish();
