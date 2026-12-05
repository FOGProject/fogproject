<?php
/**
 * The image integrity tables and their managers, against a real database (#2429).
 *
 * Schema step 519 makes fileHashes, imageManifestFiles and imageVerifications.
 * A fake database cannot say whether a unique key turns an INSERT into an
 * upsert, whether a foreign key cascades or whether a prepared NULL is stored,
 * so this one runs the SQL. Like tests/network-dnsrecords-db.test.php it needs
 * a server, and with no FOG_TEST_DSN it prints SKIP and exits 0, which
 * run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/image-integrity-db.test.php
 *
 * It makes its own scratch database and drops it. Only what the step touches
 * is made: the step's own CREATE TABLE statements, and stand-ins for the two
 * parents (images and nfsGroupMembers) with the id types of the manifest. The
 * four foreign keys are added from commons/schema-constraints.php, as the
 * reconciler does.
 *
 *  - the step runs twice; the tables match the manifest, column for column;
 *  - FileHashManager::store() on the same node and path replaces the row;
 *  - ImageManifestFileManager::replace() replaces one generation and
 *    purgeOlder() keeps the generation named and after it;
 *  - ImageVerificationManager::record() creates, then updates only the keys
 *    it is given, and writes SQL NULL;
 *  - deleting an image or a node removes its rows.
 *
 * Usage: php tests/image-integrity-db.test.php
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

use FOG\Managers\FileHashManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Util\ImageIntegrity;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the image integrity SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_imgintegrity_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec('SET SESSION lock_wait_timeout = 5');
$admin->exec("CREATE DATABASE `$dbName`");
register_shutdown_function(function () use ($admin, $dbName) {
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
});
$pdo = new \PDO(
    $dsn . ';dbname=' . $dbName,
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    ]
);

/**
 * The harness's fake database, with the real connection behind link().
 */
class RealLinkDb extends FogFakeDb
{
    /** @var \PDO */
    public $real;

    /**
     * @return \PDO the real connection
     */
    public function link()
    {
        return $this->real;
    }

    /**
     * Runs ImageIntegrity::request()'s statement for real, and answers the
     * rest like the fake does.
     *
     * @param string $sql    the statement
     * @param array  $a      unused
     * @param array  $params the named values
     *
     * @return $this
     */
    public function query($sql, $a = [], $params = [])
    {
        if (0 === strpos($sql, 'INSERT INTO `imageVerifications`')) {
            self::assertBindable($sql, $params);
            $this->real->prepare($sql)->execute($params);
            return $this;
        }
        return parent::query($sql, $a, $params);
    }
}

FogTestHarness::boot('image-integrity-db');
$fake = new RealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$t = new FogChecks();

// The parents, with the id types the manifest gives them.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('CREATE TABLE `images` (`imageID` int(11) NOT NULL AUTO_INCREMENT, PRIMARY KEY (`imageID`)) ENGINE=InnoDB');
$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` (`ngmID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`ngmGroupID` int(11) NOT NULL DEFAULT 0, `ngmIsEnabled` tinyint(4) NOT NULL DEFAULT 1, '
    . 'PRIMARY KEY (`ngmID`)) ENGINE=InnoDB'
);
// Only what ImageIntegrity::request() reads of the image-group association.
$pdo->exec(
    'CREATE TABLE `imageGroupAssoc` (`igaImageID` int(11) NOT NULL, `igaStorageGroupID` int(11) NOT NULL) ENGINE=InnoDB'
);
$t->check(
    'the parent ids in the manifest are int(11) NOT NULL, as the stand-ins here',
    'int(11) NOT NULL' === $manifest['tables']['images']['columns']['imageID']
        && 'int(11) NOT NULL' === $manifest['tables']['nfsGroupMembers']['columns']['ngmID']
);

// The schema step, run as the installer runs it: every statement in order.
// The closure that adds images.imageGeneration needs the application's own
// database object, so it is not run here; the column is checked in the
// manifest.
$schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
if (!preg_match('/\n\/\/ 519\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: step 519 not found in schema.php\n");
    exit(1);
}
$pdo->exec(
    'CREATE TABLE `globalSettings` (`settingID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`settingKey` varchar(255) NOT NULL, `settingDesc` longtext NOT NULL, '
    . '`settingValue` longtext NOT NULL, `settingCategory` varchar(255) NOT NULL, '
    . 'PRIMARY KEY (`settingID`), UNIQUE KEY `settingKey` (`settingKey`)) ENGINE=InnoDB'
);
$statements = array_filter(eval('return ' . $m[1] . ';'), 'is_string');
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
$ran = true;
try {
    foreach ($statements as $sql) {
        $pdo->exec($sql);
    }
} catch (\Throwable $e) {
    $ran = false;
}
$t->check('the step runs a second time without error', $ran);
$t->check(
    'the four settings are there once, with the values the plan names',
    [
        'IMAGEVERIFYDEVICEOUTPUT' => '/dev/tty7',
        'IMAGEVERIFYGLOBALENABLED' => '1',
        'IMAGEVERIFYLOGFILENAME' => 'fogimageverify.log',
        'IMAGEVERIFYSLEEPTIME' => '3600',
    ] === $pdo->query(
        "SELECT `settingKey`,`settingValue` FROM `globalSettings` WHERE `settingKey` LIKE 'IMAGEVERIFY%' ORDER BY `settingKey`"
    )->fetchAll(\PDO::FETCH_KEY_PAIR)
);

foreach (['fileHashes', 'imageManifestFiles', 'imageVerifications'] as $table) {
    $cols = $pdo->query(
        'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE`,`COLUMN_DEFAULT` FROM `information_schema`.`COLUMNS`'
        . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = '$table' ORDER BY `ORDINAL_POSITION`"
    )->fetchAll();
    $want = $manifest['tables'][$table]['columns'];
    $got = [];
    foreach ($cols as $c) {
        $got[$c['COLUMN_NAME']] = $c['COLUMN_TYPE']
            . ('NO' === $c['IS_NULLABLE'] ? ' NOT NULL' : '');
    }
    // The manifest spells a default and a nullable column its own way.
    $same = array_keys($want) === array_keys($got);
    foreach ($want as $name => $type) {
        $stem = preg_replace('/ (NOT NULL|DEFAULT .*)$/', '', $type);
        $same = $same && 0 === strpos($got[$name], $stem);
    }
    $t->check("$table: the columns are the manifest's, in its order", $same);
}

// The foreign keys, as the reconciler adds them.
$constraints = require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php';
$added = 0;
foreach ($constraints as $c) {
    if (!in_array($c['child'], ['fileHashes', 'imageManifestFiles', 'imageVerifications'], true)) {
        continue;
    }
    $pdo->exec(
        sprintf(
            'ALTER TABLE `%s` ADD CONSTRAINT `fk_%s_%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) ON DELETE %s',
            $c['child'],
            $c['child'],
            $c['column'],
            $c['column'],
            $c['parent'],
            $c['pcolumn'],
            $c['action']
        )
    );
    $added++;
}
$t->check('the four foreign keys of the map are added without error', 4 === $added);

$pdo->exec('INSERT INTO `images` (`imageID`) VALUES (1),(2)');
$pdo->exec('INSERT INTO `nfsGroupMembers` (`ngmID`) VALUES (5),(6)');
$pdo->exec('INSERT INTO `imageGroupAssoc` VALUES (1,0),(2,0)');

// ---------------------------------------------------------------------------
// FileHashManager: one row for each node and path.
// ---------------------------------------------------------------------------
$fh = new FileHashManager();
$path = '/images/img1/d1.img';
$ph = hash('sha256', $path);
$t->check('forPath() is null before any store', null === $fh->forPath(5, $ph));
$fh->store(5, $path, $ph, 100, 1000, 1100, str_repeat('a', 64), '2026-12-04 10:00:00');
$fh->store(5, $path, $ph, 200, 2000, 2100, str_repeat('b', 64), '2026-12-04 11:00:00');
$t->check(
    'store() twice on the same node and path leaves one row, the second, with its ctime',
    1 === (int)$pdo->query('SELECT COUNT(*) FROM `fileHashes`')->fetchColumn()
        && ['size' => 200, 'mtime' => 2000, 'ctime' => 2100, 'sha256' => str_repeat('b', 64)] === $fh->forPath(5, $ph)
);
$fh->store(6, $path, $ph, 300, 3000, 3100, str_repeat('c', 64), '2026-12-04 11:00:00');
$t->check(
    'another node has its own row for the same path',
    2 === (int)$pdo->query('SELECT COUNT(*) FROM `fileHashes`')->fetchColumn()
        && 200 === $fh->forPath(5, $ph)['size']
        && 300 === $fh->forPath(6, $ph)['size']
);
$fh->store(5, $path, $ph, 5000000000, 4000000000, 4000000001, str_repeat('d', 64), '2026-12-04 11:00:00');
$t->check(
    'a size above 4 GiB and an mtime and ctime above 2^31 are stored whole',
    ['size' => 5000000000, 'mtime' => 4000000000, 'ctime' => 4000000001, 'sha256' => str_repeat('d', 64)] === $fh->forPath(5, $ph)
);
$fh->forget(5, $ph);
$t->check(
    'forget() deletes the row of that node and path only (R5a)',
    null === $fh->forPath(5, $ph) && 300 === $fh->forPath(6, $ph)['size']
);
$fh->store(5, $path, $ph, 200, 2000, 2100, str_repeat('b', 64), '2026-12-04 11:00:00');

// ---------------------------------------------------------------------------
// ImageManifestFileManager: one generation at a time.
// ---------------------------------------------------------------------------
$mf = new ImageManifestFileManager();
$files1 = ['d1.img' => ['size' => 10, 'sha256' => str_repeat('1', 64)], 'sub/d2.img' => ['size' => 20, 'sha256' => str_repeat('2', 64)]];
$t->check('hasGeneration() is false before any manifest', !$mf->hasGeneration(1, 1));
$mf->replace(1, 1, $files1, '2026-12-04 10:00:00');
$mf->replace(1, 2, ['d1.img' => ['size' => 11, 'sha256' => str_repeat('3', 64)]], '2026-12-04 10:00:00');
$mf->replace(2, 1, $files1, '2026-12-04 10:00:00');
$t->check(
    'forGeneration() returns the files of that image and generation only',
    $files1 === $mf->forGeneration(1, 1)
        && 1 === count($mf->forGeneration(1, 2))
        && $mf->hasGeneration(1, 2)
);
$mf->replace(1, 1, ['only.img' => ['size' => 1, 'sha256' => str_repeat('4', 64)]], '2026-12-04 10:00:00');
$t->check(
    'replace() of a generation drops its earlier rows and keeps the others',
    ['only.img'] === array_keys($mf->forGeneration(1, 1))
        && 1 === count($mf->forGeneration(1, 2))
        && 2 === count($mf->forGeneration(2, 1))
);
$mf->purgeOlder(1, 2);
$t->check(
    'purgeOlder() drops the generations before the one named, of that image only',
    !$mf->hasGeneration(1, 1) && $mf->hasGeneration(1, 2) && $mf->hasGeneration(2, 1)
);

// ---------------------------------------------------------------------------
// ImageVerificationManager.
// ---------------------------------------------------------------------------
$iv = new ImageVerificationManager();
$t->check('isRequested() is false with no row', !$iv->isRequested(1, 5));
$iv->record(1, 5, ['state' => 'pending', 'requested' => 1, 'generation' => 2]);
$t->check('isRequested() is true after a request', $iv->isRequested(1, 5));
$iv->record(
    1,
    5,
    [
        'state' => 'failed',
        'requested' => 0,
        'lastAttempt' => '2026-12-04 12:00:00',
        'duration' => 42,
        'failures' => '[{"path":"d1.img","problem":"missing"}]',
        'message' => '1 problems found.',
    ]
);
$row = $pdo->query('SELECT * FROM `imageVerifications` WHERE `ivImageID` = 1 AND `ivNodeID` = 5')->fetch();
$t->check(
    'record() twice leaves one row; the second call changed only the keys it gave',
    1 === (int)$pdo->query('SELECT COUNT(*) FROM `imageVerifications`')->fetchColumn()
        && 'failed' === $row['ivState']
        && 2 === (int)$row['ivGeneration']
        && 0 === (int)$row['ivRequested']
        && 42 === (int)$row['ivDuration']
        && null === $row['ivLastSuccess']
        && 0 === (int)$row['ivLastSuccessGeneration']
        && !$iv->isRequested(1, 5)
);
$iv->record(1, 5, ['state' => 'verified', 'lastSuccess' => '2026-12-04 13:00:00', 'lastSuccessGeneration' => 2, 'failures' => null, 'message' => '']);
$row = $pdo->query('SELECT * FROM `imageVerifications` WHERE `ivImageID` = 1 AND `ivNodeID` = 5')->fetch();
$t->check(
    'a null value is stored as SQL NULL',
    'verified' === $row['ivState'] && null === $row['ivFailures']
        && '2026-12-04 13:00:00' === $row['ivLastSuccess']
);
$iv->record(1, 6, ['state' => 'verified']);
$iv->record(2, 5, ['state' => 'verified']);

// ---------------------------------------------------------------------------
// R6: a pass clears only the request it served.
// ---------------------------------------------------------------------------
$t->check('anyRequested() is false with no open request', !$iv->anyRequested(3600));
$pdo->exec(
    'UPDATE `imageVerifications` SET `ivRequested` = 1, `ivRequestedAt` = NOW() - INTERVAL 10 SECOND'
    . ' WHERE `ivImageID` = 1 AND `ivNodeID` = 5'
);
$pdo->exec(
    'UPDATE `imageVerifications` SET `ivRequested` = 1, `ivRequestedAt` = NOW() + INTERVAL 10 SECOND'
    . ' WHERE `ivImageID` = 1 AND `ivNodeID` = 6'
);
$pdo->exec(
    'UPDATE `imageVerifications` SET `ivRequested` = 1, `ivRequestedAt` = NULL'
    . ' WHERE `ivImageID` = 2 AND `ivNodeID` = 5'
);
$t->check(
    'anyRequested() sees an open request, and requestedImageIDs() lists them by node',
    $iv->anyRequested(3600)
        && [1, 2] === $iv->requestedImageIDs(5, 3600)
        && [1] === $iv->requestedImageIDs(6, 3600)
);
$passStart = $iv->dbNow();
$t->check('dbNow() is a datetime of the database clock', 1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $passStart));
$iv->clearRequested(1, 5, $passStart);
$iv->clearRequested(1, 6, $passStart);
$iv->clearRequested(2, 5, $passStart);
$flags = $pdo->query('SELECT CONCAT(`ivImageID`,"|",`ivNodeID`),`ivRequested` FROM `imageVerifications`')->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    'clearRequested() clears an older request and one with no time, and keeps one made after the pass began',
    0 === (int)$flags['1|5'] && 1 === (int)$flags['1|6'] && 0 === (int)$flags['2|5']
);
// F1: NOW() has a one-second resolution, so a request made in the second the
// pass began cannot be told from one made before it. It stays requested; the
// next pass serves it. The cost is one extra pass, never a lost request.
$pdo->exec(
    'UPDATE `imageVerifications` SET `ivRequested` = 1, `ivRequestedAt` = ' . $pdo->quote($passStart)
    . ' WHERE `ivImageID` = 1 AND `ivNodeID` = 5'
);
$iv->clearRequested(1, 5, $passStart);
$t->check(
    'a request stamped in the same second as the pass start keeps its flag (F1)',
    $iv->isRequested(1, 5)
);
$iv->clearRequested(1, 5, date('Y-m-d H:i:s', strtotime($passStart) + 1));
$t->check('and the next pass, one second later, clears it', !$iv->isRequested(1, 5));

// ImageIntegrity::request(), its real statement: it creates the row a node
// lacks, sets the others, and stamps the request time. It also drops the
// message and the failure list of the last result, so Pending shows neither.
$pdo->exec(
    'UPDATE `imageVerifications` SET `ivMessage` = \'1 problem found.\', '
    . '`ivFailures` = \'{"count":1,"items":[{"path":"d1p1.img","problem":"checksum"}]}\' '
    . 'WHERE `ivImageID` = 2 AND `ivNodeID` = 5'
);
\FOG\Util\ImageIntegrity::request(2);
$cleared = $pdo->query(
    'SELECT `ivMessage`, `ivFailures` IS NULL AS nofail FROM `imageVerifications` '
    . 'WHERE `ivImageID` = 2 AND `ivNodeID` = 5'
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'request() clears the message and the failure list of the last result',
    '' === $cleared['ivMessage'] && 1 === (int)$cleared['nofail']
);
$rows = $pdo->query(
    'SELECT CONCAT(`ivImageID`,"|",`ivNodeID`) AS k,`ivState`,`ivRequested`,`ivRequestedAt` IS NOT NULL AS stamped '
    . 'FROM `imageVerifications` WHERE `ivImageID` = 2'
)->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
$t->check(
    'request() creates the row of node 6 and sets the row of node 5, both pending, requested and stamped',
    2 === count($rows)
        && 'pending' === $rows['2|5']['ivState'] && 1 === (int)$rows['2|5']['ivRequested'] && 1 === (int)$rows['2|5']['stamped']
        && 'pending' === $rows['2|6']['ivState'] && 1 === (int)$rows['2|6']['ivRequested'] && 1 === (int)$rows['2|6']['stamped']
);
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'verified\' WHERE `ivImageID` = 2');

// ---------------------------------------------------------------------------
// The due mark (#2429 gap B): the replicator recopied a file of the image on
// a node. ImageIntegrity::DUE is "due", REQUESTED is an administrator's.
// ---------------------------------------------------------------------------
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 0');
$t->check('premise: no request is open before the due mark', !$iv->anyRequested(3600));
$iv->markDue(2, 5);
$row = $pdo->query('SELECT * FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 5')->fetch();
$t->check(
    'markDue() sets ivRequested to DUE and stamps it, and keeps the last state (not Pending)',
    ImageIntegrity::DUE === (int)$row['ivRequested'] && null !== $row['ivRequestedAt']
        && 'verified' === $row['ivState']
        && \FOG\Util\ImageIntegrity::VERIFIED === \FOG\Util\ImageIntegrity::derive($row['ivState'], 0, 0)
);
$t->check(
    'a due row is not an administrator request: isRequested() is false, a pass is not forced',
    !$iv->isRequested(2, 5)
);
$t->check(
    'a due row is work for the 60 second look: anyRequested() and requestedImageIDs() see it',
    $iv->anyRequested(3600) && [2] === $iv->requestedImageIDs(5, 3600)
);
// A due flag that no full pass reached (a disabled image, one taken out of
// the group) must not stay work: after one full pass interval it is inert.
$pdo->exec('UPDATE `imageVerifications` SET `ivRequestedAt` = NOW() - INTERVAL 2 HOUR WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$t->check(
    'a due flag older than the full pass interval is no longer work for the look',
    !$iv->anyRequested(3600) && [] === $iv->requestedImageIDs(5, 3600)
);
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = ' . ImageIntegrity::REQUESTED . ' WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$t->check(
    'an administrator request of the same age is still work',
    $iv->anyRequested(3600) && [2] === $iv->requestedImageIDs(5, 3600)
);
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = ' . ImageIntegrity::DUE . ', `ivRequestedAt` = NOW() WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 6');
$iv->markDue(2, 6);
$row = $pdo->query('SELECT * FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 6')->fetch();
$t->check(
    'markDue() creates the row a node lacks: due, stamped, state notverified',
    ImageIntegrity::DUE === (int)$row['ivRequested'] && null !== $row['ivRequestedAt']
        && 'notverified' === $row['ivState']
);
$iv->clearRequested(2, 5, '2999-01-01 00:00:00');
$iv->clearRequested(2, 6, '2999-01-01 00:00:00');
$t->check(
    'the pass clears a due mark as it clears a request',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivRequested` >= ' . ImageIntegrity::REQUESTED)->fetchColumn()
);
// An administrator's request is never lowered to DUE, and the time is now: a
// forced pass that began before the recopy cannot clear the mark.
\FOG\Util\ImageIntegrity::request(2);
$pdo->exec(
    'UPDATE `imageVerifications` SET `ivRequestedAt` = NOW() - INTERVAL 30 SECOND WHERE `ivImageID` = 2 AND `ivNodeID` = 5'
);
$before = $pdo->query('SELECT * FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 5')->fetch();
$earlyPass = (string)$pdo->query('SELECT NOW() - INTERVAL 10 SECOND')->fetchColumn();
$iv->markDue(2, 5);
$after = $pdo->query('SELECT * FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 5')->fetch();
$t->check(
    'markDue() on a forced request keeps ivRequested REQUESTED and its Pending state, and moves its time to now',
    ImageIntegrity::REQUESTED === (int)$after['ivRequested']
        && $after['ivRequestedAt'] > $before['ivRequestedAt']
        && 'pending' === $after['ivState'] && $iv->isRequested(2, 5)
);
$iv->clearRequested(2, 5, $earlyPass);
$t->check(
    'a forced pass that began before the recopy cannot clear the mark',
    ImageIntegrity::REQUESTED === $iv->requestedFlag(2, 5)
);
// A request over a due mark: REQUESTED wins, and the row shows Pending.
$iv->clearRequested(2, 6, '2999-01-01 00:00:00');
$iv->markDue(2, 6);
\FOG\Util\ImageIntegrity::request(2);
$row = $pdo->query('SELECT * FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 6')->fetch();
$t->check(
    'request() after a due mark makes it REQUESTED and Pending',
    ImageIntegrity::REQUESTED === (int)$row['ivRequested'] && 'pending' === $row['ivState'] && $iv->isRequested(2, 6)
);
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'verified\', `ivRequested` = 0 WHERE `ivImageID` = 2');

// ---------------------------------------------------------------------------
// The deploy policy (#2429): DeployPolicy::nodeStates() runs its one LEFT JOIN
// for real. The stand-in images table gets the column the step-519 closure
// adds. Image 2 is at generation 3: node 5 is verified for 3, node 6 for 2
// (stale), node 7 has no row.
// ---------------------------------------------------------------------------
$pdo->exec('ALTER TABLE `images` ADD COLUMN `imageGeneration` int(11) NOT NULL DEFAULT 0');
$pdo->exec('UPDATE `images` SET `imageGeneration` = 3 WHERE `imageID` = 2');
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'verified\', `ivGeneration` = 3 WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'verified\', `ivGeneration` = 2 WHERE `ivImageID` = 2 AND `ivNodeID` = 6');
$fake->responder = function ($sql, $params) use ($pdo) {
    if (0 !== strpos($sql, 'SELECT `images`.`imageGeneration`')) {
        return null;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(\PDO::FETCH_ASSOC);
};
$states = \FOG\Util\DeployPolicy::nodeStates(2, [5, 6, 7]);
$t->check(
    'nodeStates(): verified at the current generation, stale one generation back, no row',
    true === $states[5]['verified'] && false === $states[6]['verified'] && false === $states[7]['verified']
        && 'stale' === $states[6]['state']
);
$pdo->exec('UPDATE `images` SET `imageGeneration` = 0 WHERE `imageID` = 1');
$states = \FOG\Util\DeployPolicy::nodeStates(1, [5]);
$t->check(
    'nodeStates(): a legacy generation 0 image with no row is not verified (the named legacy branch)',
    false === $states[5]['verified']
);
$fake->responder = null;

// ---------------------------------------------------------------------------
// The foreign keys cascade.
// ---------------------------------------------------------------------------
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 6');
$t->check(
    'deleting a node removes its hashes and its verifications',
    null === $fh->forPath(6, $ph)
        && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageVerifications` WHERE `ivNodeID` = 6')->fetchColumn()
        && null !== $fh->forPath(5, $ph)
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 1');
$t->check(
    'deleting an image removes its manifest and its verifications, and no other image\'s',
    !$mf->hasGeneration(1, 2) && $mf->hasGeneration(2, 1)
        && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageVerifications` WHERE `ivImageID` = 1')->fetchColumn()
        && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `imageVerifications` WHERE `ivImageID` = 2')->fetchColumn()
);
try {
    $pdo->exec("INSERT INTO `imageVerifications` (`ivImageID`,`ivNodeID`) VALUES (99,5)");
    $t->check('a verification for an image that does not exist is refused', false);
} catch (\PDOException $e) {
    $t->check('a verification for an image that does not exist is refused', true);
}

$t->finish();
