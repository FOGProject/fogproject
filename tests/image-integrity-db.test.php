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
        $this->_rows = null;
        if (0 === strpos($sql, 'INSERT INTO `imageVerifications`')) {
            self::assertBindable($sql, $params);
            $this->real->prepare($sql)->execute($params);
            return $this;
        }
        // ImageIntegrity::_select(), the rows of the tab and the report.
        if (0 === strpos($sql, 'SELECT `nfsGroups`.`ngID` AS `gid`')) {
            $st = $this->real->prepare($sql);
            $st->execute($params);
            $this->_rows = $st->fetchAll(\PDO::FETCH_ASSOC);
            return $this;
        }
        return parent::query($sql, $a, $params);
    }

    /** @var array|null The rows of the last real SELECT, if it was one. */
    private $_rows = null;

    /**
     * The chain's fetch(): the real rows pass through.
     *
     * @param mixed  $mode as the fake's
     * @param string $type as the fake's
     *
     * @return $this|mixed
     */
    public function fetch($mode = null, $type = '')
    {
        if (null === $this->_rows) {
            return parent::fetch($mode, $type);
        }
        // _select() asks PDODB for every row; any other shape would get a
        // different answer from the real PDODB, so it must fail here too.
        if (\PDO::FETCH_ASSOC !== $mode || 'fetch_all' !== $type) {
            throw new \LogicException('the double serves only fetch(FETCH_ASSOC, fetch_all)');
        }
        return $this;
    }

    /**
     * The chain's get(): the real rows, all of them.
     *
     * @param string $field as the fake's
     *
     * @return mixed
     */
    public function get($field = '')
    {
        if (null === $this->_rows) {
            return parent::get($field);
        }
        if ('' !== $field) {
            throw new \LogicException('the double serves only get() with no field');
        }
        return $this->_rows;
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

// Step 558 (#2331): the imageArchive table, which purgeOlder() reads. Run
// twice, so a second run is shown to be safe.
if (!preg_match('/\n\/\/ 558\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m558)) {
    fwrite(STDERR, "FAIL: step 558 not found in schema.php\n");
    exit(1);
}
$step558 = array_filter(eval('return ' . $m558[1] . ';'), 'is_string');
$ran558 = true;
try {
    for ($round = 0; $round < 2; $round++) {
        foreach ($step558 as $sql) {
            $pdo->exec($sql);
        }
    }
} catch (\Throwable $e) {
    $ran558 = false;
    fwrite(STDERR, 'step 558: ' . $e->getMessage() . "\n");
}
$t->check('step 558 runs twice without error', $ran558);
// Step 565 (#2331, S5) adds the policy columns of imageArchive. Its statements
// are read out of the step text; the step guards each column, so it runs once.
require_once __DIR__ . '/lib/schema-step-text.php';
preg_match_all(
    '/"(ALTER TABLE `imageArchive` ADD COLUMN [^"]*)"/',
    fogSchemaStepText($schema, 565),
    $alters565
);
$ran565 = 2 === count($alters565[1]);
try {
    foreach ($alters565[1] as $sql) {
        $pdo->exec($sql);
    }
} catch (\Throwable $e) {
    $ran565 = false;
    fwrite(STDERR, 'step 565: ' . $e->getMessage() . "\n");
}
$t->check('step 565 adds the two imageArchive columns', $ran565);
// The manifest describes the current archive, including the named step.
// Run its actual guarded statements against the tables set up above.
require_once __DIR__ . '/lib/named-schema-db.php';
require_once __DIR__ . '/lib/directory-db-connect.php';
putenv('FOG_DIRECTORY_TEST_DB=' . $dbName);
directoryTestBindPdodb($pdo);
$namedSteps = array_column(\FOG\Items\Schema::namedSteps(), null, 'id');
$archiveStep = $namedSteps['gh3129-deployment-sources'];
$sink = new NamedErrorSink();
$runNamed = namedExecutor($sink);
$archiveStatements = $archiveStep['run']();
foreach ($archiveStatements as $statement) {
    if (!$runNamed($statement, $archiveStep['id'], $archiveStatements)) {
        fwrite(STDERR, 'Archive source schema: ' . $sink->first() . "\n");
        exit(1);
    }
}
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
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

// Step 524 (phase 3): the four settings, and the ivReadAt column. Its column
// closure asks the application's database object for information_schema, so it
// is bound to FOGBase and run with a small object over the real connection.
if (!preg_match('/\n\/\/ 524\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m524)) {
    fwrite(STDERR, "FAIL: step 524 not found in schema.php\n");
    exit(1);
}
$step524 = eval('return ' . $m524[1] . ';');
/**
 * The PDODB chain query()->fetch()->get($key), over a real connection.
 */
class RealStepDb
{
    /** @var \PDO */
    public $real;
    /** @var \PDOStatement|false */
    private $_st = false;

    public function query($sql)
    {
        $this->_st = $this->real->query($sql);
        return $this;
    }

    public function fetch()
    {
        return $this;
    }

    public function get($key)
    {
        $row = $this->_st ? $this->_st->fetch(\PDO::FETCH_ASSOC) : false;
        return is_array($row) ? $row[$key] : null;
    }
}
$stepDb = new RealStepDb();
$stepDb->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $stepDb);
$ran524 = true;
try {
    // Twice: the step is safe to run again.
    for ($round = 0; $round < 2; $round++) {
        foreach ($step524 as $item) {
            if (is_string($item)) {
                $pdo->exec($item);
            } else {
                \Closure::bind($item, null, \FOG\Base\FOGBase::class)();
            }
        }
    }
} catch (\Throwable $e) {
    $ran524 = false;
    fwrite(STDERR, 'step 524: ' . $e->getMessage() . "\n");
}
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
$t->check('step 524 runs twice without error', $ran524);
$t->check(
    'step 524 adds ivReadAt as a nullable datetime, once, and the four settings once each with the plan\'s defaults',
    1 === (int)$pdo->query(
        "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = '$dbName' "
        . "AND `TABLE_NAME` = 'imageVerifications' AND `COLUMN_NAME` = 'ivReadAt' "
        . "AND `COLUMN_TYPE` = 'datetime' AND `IS_NULLABLE` = 'YES'"
    )->fetchColumn()
        && [
            'IMAGEVERIFYMAXJOBS' => '0',
            'IMAGEVERIFYREADLIMIT' => '0',
            'IMAGEVERIFYSCHEDULE' => '',
            'IMAGEVERIFYVALIDDAYS' => '0',
        ] === $pdo->query(
            "SELECT `settingKey`,`settingValue` FROM `globalSettings` WHERE `settingKey` IN "
            . "('IMAGEVERIFYSCHEDULE','IMAGEVERIFYVALIDDAYS','IMAGEVERIFYMAXJOBS','IMAGEVERIFYREADLIMIT') "
            . 'ORDER BY `settingKey`'
        )->fetchAll(\PDO::FETCH_KEY_PAIR)
);

// Step 525 (phase 4): IMAGEVERIFYREPAIR, ivRepairAt and ivRepairAttempts. Run
// the same way as step 524, twice, so a second run is shown to be safe.
if (!preg_match('/\n\/\/ 525\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m525)) {
    fwrite(STDERR, "FAIL: step 525 not found in schema.php\n");
    exit(1);
}
$step525 = eval('return ' . $m525[1] . ';');
FogTestHarness::setStatic('FOGBase', 'DB', $stepDb);
$ran525 = true;
try {
    for ($round = 0; $round < 2; $round++) {
        foreach ($step525 as $item) {
            if (is_string($item)) {
                $pdo->exec($item);
            } else {
                \Closure::bind($item, null, \FOG\Base\FOGBase::class)();
            }
        }
    }
} catch (\Throwable $e) {
    $ran525 = false;
    fwrite(STDERR, 'step 525: ' . $e->getMessage() . "\n");
}
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
$t->check('step 525 runs twice without error', $ran525);
$repairCols = $pdo->query(
    "SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE`,`COLUMN_DEFAULT` FROM `information_schema`.`COLUMNS` "
    . "WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = 'imageVerifications' "
    . "AND `COLUMN_NAME` IN ('ivRepairAt','ivRepairAttempts') ORDER BY `COLUMN_NAME`"
)->fetchAll();
$t->check(
    'step 525 adds ivRepairAt (nullable datetime) and ivRepairAttempts (int NOT NULL DEFAULT 0), once each',
    2 === count($repairCols)
        && 'datetime' === $repairCols[0]['COLUMN_TYPE'] && 'YES' === $repairCols[0]['IS_NULLABLE']
        && 'int(11)' === $repairCols[1]['COLUMN_TYPE'] && 'NO' === $repairCols[1]['IS_NULLABLE']
        && '0' === (string)$repairCols[1]['COLUMN_DEFAULT']
);
$repairSetting = $pdo->query(
    "SELECT `settingValue`,`settingCategory`,`settingDesc` FROM `globalSettings` WHERE `settingKey` = 'IMAGEVERIFYREPAIR'"
)->fetchAll();
$t->check(
    'step 525 makes the IMAGEVERIFYREPAIR setting once: 0, in Image Verification, with the generation 0 warning in its description',
    1 === count($repairSetting)
        && '0' === $repairSetting[0]['settingValue']
        && 'Image Verification' === $repairSetting[0]['settingCategory']
        && false !== strpos($repairSetting[0]['settingDesc'], 'generation 0')
        && false !== strpos($repairSetting[0]['settingDesc'], 'Verify Image')
);

foreach (['fileHashes', 'imageManifestFiles', 'imageVerifications', 'imageArchive'] as $table) {
    $cols = $pdo->query(
        'SELECT `COLUMN_NAME`,`COLUMN_TYPE`,`IS_NULLABLE`,`COLUMN_DEFAULT` FROM `information_schema`.`COLUMNS`'
        . " WHERE `TABLE_SCHEMA` = '$dbName' AND `TABLE_NAME` = '$table' ORDER BY `ORDINAL_POSITION`"
    )->fetchAll();
    $want = $manifest['tables'][$table]['columns'];
    if ('imageArchive' === $table) {
        // This fixture replays the numbered steps. The named archive pool
        // upgrade is exercised separately by storage-paths-db.test.php.
        unset($want['iaPathID']);
    }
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
        && ['size' => 200, 'mtime' => 2000, 'ctime' => 2100, 'sha256' => str_repeat('b', 64), 'hashedAt' => '2026-12-04 11:00:00'] === $fh->forPath(5, $ph)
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
    ['size' => 5000000000, 'mtime' => 4000000000, 'ctime' => 4000000001, 'sha256' => str_repeat('d', 64), 'hashedAt' => '2026-12-04 11:00:00'] === $fh->forPath(5, $ph)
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

// purgeOlder() and the archive tier (step 558, #2331): a generation with an
// imageArchive row for the same image keeps its manifest. The table is made
// where the step is run, near the top.
$one = ['f.img' => ['size' => 1, 'sha256' => str_repeat('5', 64)]];
$mf->replace(1, 0, $one, '2026-12-04 10:00:00');
$mf->replace(1, 1, $one, '2026-12-04 10:00:00');
// Image 1 has generation 0 archived. Image 2 has generation 1 archived: that
// must not protect generation 1 of image 1.
$pdo->exec(
    "INSERT INTO `imageArchive` (`iaImageID`,`iaGeneration`,`iaNodeID`,`iaState`) VALUES (1,0,5,'archived'),(2,1,5,'pending')"
);
$mf->purgeOlder(1, 2);
$t->check(
    'purgeOlder() keeps the manifest of a generation the archive holds, and drops an unarchived older one',
    $mf->hasGeneration(1, 0) && !$mf->hasGeneration(1, 1) && $mf->hasGeneration(1, 2)
);
$t->check(
    'purgeOlder() does not let another image\'s archive row protect a generation',
    !$mf->hasGeneration(1, 1) && $mf->hasGeneration(2, 1)
);
// Put the rows back as the checks below expect them.
$pdo->exec('DELETE FROM `imageArchive`');
$mf->purgeOlder(1, 2);
$t->check('with no archive row, the same call drops generation 0', !$mf->hasGeneration(1, 0));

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
// message of the last result. The failure list stays in the row for
// sourceFailed(); rows() does not show it under Pending.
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
    'request() clears the message of the last result and keeps its failure list',
    '' === $cleared['ivMessage'] && 0 === (int)$cleared['nofail']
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
// demoteScheduled() lowers only a SCHEDULED row: a REQUESTED that arrived
// during the scheduled pass is never lowered (the guard is in the WHERE).
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = ' . ImageIntegrity::SCHEDULED . ' WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$iv->demoteScheduled(2, 5);
$iv->demoteScheduled(2, 6);
$t->check(
    'demoteScheduled() lowers a SCHEDULED row to DUE and leaves a REQUESTED row alone',
    ImageIntegrity::DUE === $iv->requestedFlag(2, 5)
        && ImageIntegrity::REQUESTED === $iv->requestedFlag(2, 6)
);
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'verified\', `ivRequested` = 0 WHERE `ivImageID` = 2');

// sourceFailed(): the replicator's guard against a damaged master. True only
// for this node's row at the current generation with the stored state failed.
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'failed\', `ivGeneration` = 4 WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$t->check(
    'sourceFailed() is true for a failed row at the current generation',
    true === $iv->sourceFailed(2, 5, 4)
);
$t->check(
    'sourceFailed() is false for a failed row at an older generation',
    false === $iv->sourceFailed(2, 5, 5)
);
$t->check(
    'sourceFailed() is false for another node and for a node with no row',
    false === $iv->sourceFailed(2, 6, 4) && false === $iv->sourceFailed(2, 77, 4)
);
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'verified\' WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$t->check(
    'sourceFailed() is false for a verified row at the current generation',
    false === $iv->sourceFailed(2, 5, 4)
);
// A Failed copy that waits for a new check is still no source: Pending says
// nothing good about its files.
$failedAgain = function () use ($pdo) {
    $pdo->exec(
        'UPDATE `imageVerifications` SET `ivState` = \'failed\', `ivGeneration` = 4, `ivRepairAt` = NULL,'
        . ' `ivFailures` = \'{"count":1,"items":[{"path":"d1p1.img","problem":"checksum"}]}\''
        . ' WHERE `ivImageID` = 2 AND `ivNodeID` = 5'
    );
};
$sourceState = function () use ($pdo) {
    return (string)$pdo->query(
        'SELECT `ivState` FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 5'
    )->fetchColumn();
};
foreach ([
    'a replicator mark that counts no attempt' => function () use ($iv) {
        $iv->markRepairing(2, 5, 4, false);
    },
    'a replicator mark that counts an attempt' => function () use ($iv) {
        $iv->markRepairing(2, 5, 4, true);
    },
    'a request for a check' => function () {
        \FOG\Util\ImageIntegrity::request(2);
    },
    'a pull that failed with no list, and a request for a check' => function () use ($iv) {
        $iv->record(2, 5, ['generation' => 4, 'state' => 'failed', 'failures' => null]);
        \FOG\Util\ImageIntegrity::request(2);
    }
] as $what => $mark) {
    $failedAgain();
    $mark();
    $mark();
    $t->check(
        'sourceFailed() stays true after ' . $what . ' made the failed copy Pending',
        'pending' === $sourceState() && true === $iv->sourceFailed(2, 5, 4)
    );
}
foreach (['unavailable', 'notverified'] as $state) {
    $failedAgain();
    \FOG\Util\ImageIntegrity::request(2);
    $iv->record(2, 5, ['generation' => 4, 'state' => $state, 'failures' => null, 'message' => '']);
    $t->check(
        "sourceFailed() stays true after a check that could not tell ($state)",
        $state === $sourceState() && true === $iv->sourceFailed(2, 5, 4)
    );
    $iv->record(2, 5, ['generation' => 5, 'state' => $state, 'failures' => null, 'message' => '']);
    $t->check(
        "and that check at a new capture ends it ($state)",
        false === $iv->sourceFailed(2, 5, 5)
    );
}
$failedAgain();
$iv->record(2, 5, ['generation' => 4, 'state' => 'verified', 'failures' => null]);
$t->check(
    'sourceFailed() is false once a check passed',
    'verified' === $sourceState() && false === $iv->sourceFailed(2, 5, 4)
);
$iv->markRepairing(2, 5, 4, false);
$t->check(
    'sourceFailed() is false for a Pending copy that did not fail',
    'pending' === $sourceState() && false === $iv->sourceFailed(2, 5, 4)
);
foreach ([false, true] as $count) {
    $failedAgain();
    $iv->markRepairing(2, 5, 5, $count);
    $t->check(
        'a new capture is not held by the failure of the old one, count ' . (int)$count,
        'pending' === $sourceState() && false === $iv->sourceFailed(2, 5, 5)
    );
}
$pdo->exec(
    'UPDATE `imageVerifications` SET `ivState` = \'verified\', `ivGeneration` = 4, `ivRequested` = 0,'
    . ' `ivRepairAt` = NULL, `ivRepairAttempts` = 0, `ivFailures` = NULL WHERE `ivImageID` = 2'
);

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
// Phase 4 (#2429): markRepairing(), the repair window, the attempt count.
// Image 2 is at generation 3. Node 5 is Verified at 3; node 7 has no row.
// ---------------------------------------------------------------------------
$repairRow = function ($image, $node) use ($pdo) {
    return $pdo->query(
        'SELECT * FROM `imageVerifications` WHERE `ivImageID` = ' . (int)$image
        . ' AND `ivNodeID` = ' . (int)$node
    )->fetch();
};
$pdo->exec("INSERT IGNORE INTO `nfsGroupMembers` (`ngmID`) VALUES (7)");
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 0, `ivRepairAt` = NULL, `ivRepairAttempts` = 0 WHERE `ivImageID` = 2');
// Node 5 verified at generation 3: a mark on it at 3 is a repair.
$pdo->exec('UPDATE `imageVerifications` SET `ivLastSuccess` = NOW(), `ivLastSuccessGeneration` = 3 WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$fake->responder = function ($sql, $params) use ($pdo) {
    if (0 !== strpos($sql, 'SELECT `images`.`imageGeneration`')) {
        return null;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(\PDO::FETCH_ASSOC);
};
$t->check(
    'premise: DeployPolicy::verifiedNodeIDs() lists node 5 before the repair',
    [5] === \FOG\Util\DeployPolicy::verifiedNodeIDs(2, [5])
);
$kind = $iv->markRepairing(2, 5, 3);
$row = $repairRow(2, 5);
$t->check(
    'markRepairing() on a row at the current generation is a REPAIR (true): Pending, DUE, stamps ivRepairAt, and counts one attempt',
    true === $kind
        && 'pending' === $row['ivState'] && ImageIntegrity::DUE === (int)$row['ivRequested']
        && null !== $row['ivRepairAt'] && 1 === (int)$row['ivRepairAttempts']
        && 3 === (int)$row['ivGeneration']
);
$t->check(
    'DeployPolicy::verifiedNodeIDs() excludes a repairing (Pending) row: Require Verified refuses it',
    [] === \FOG\Util\DeployPolicy::verifiedNodeIDs(2, [5])
        && 'pending' === \FOG\Util\DeployPolicy::nodeStates(2, [5])[5]['state']
);
$t->check(
    'copyIsVerified() is false for Pending, the rule Require Verified uses',
    false === \FOG\Util\DeployPolicy::copyIsVerified('pending', 3, 3)
);
$iv->markRepairing(2, 5, 3);
$t->check(
    'a second markRepairing() at the same generation adds one more attempt',
    2 === (int)$repairRow(2, 5)['ivRepairAttempts']
        && 2 === $iv->repairAttempts(2, 5, 3)
);
$t->check(
    'repairAttempts() is 0 at another generation and for a node with no row',
    0 === $iv->repairAttempts(2, 5, 4) && 0 === $iv->repairAttempts(2, 99, 3)
);
// A REQUESTED (1) and a SCHEDULED (3) are never lowered to DUE.
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = ' . ImageIntegrity::REQUESTED . ' WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$iv->markRepairing(2, 5, 3);
$kept1 = $iv->requestedFlag(2, 5);
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = ' . ImageIntegrity::SCHEDULED . ' WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$iv->markRepairing(2, 5, 3);
$kept3 = $iv->requestedFlag(2, 5);
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 0 WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$iv->markRepairing(2, 5, 3);
$t->check(
    'markRepairing() keeps a REQUESTED (1) and a SCHEDULED (3) and raises a 0 to DUE (2)',
    ImageIntegrity::REQUESTED === $kept1 && ImageIntegrity::SCHEDULED === $kept3
        && ImageIntegrity::DUE === $iv->requestedFlag(2, 5)
        && 5 === (int)$repairRow(2, 5)['ivRepairAttempts']
);
// A row of another generation starts its count over, and takes the generation.
$kind = $iv->markRepairing(2, 5, 4);
$row = $repairRow(2, 5);
$t->check(
    'markRepairing() on a row of an older generation is DISTRIBUTION (false): attempts 0, the new generation stored, Pending, DUE and the window still opened',
    false === $kind
        && 0 === (int)$row['ivRepairAttempts'] && 4 === (int)$row['ivGeneration']
        && 'pending' === $row['ivState'] && ImageIntegrity::DUE === (int)$row['ivRequested']
        && null !== $row['ivRepairAt'] && $iv->repairWindowOpen(2, 5, 3600)
);
// The copy never verified at 4 (a transfer that stopped part way): the next
// mark at 4 is still distribution, not a repair, and uses no attempt. It
// keeps the window it has, so a transfer that stops on every cycle cannot
// hold the window open for good (the copy would never show Failed).
$pdo->exec('UPDATE `imageVerifications` SET `ivRepairAt` = NOW() - INTERVAL 30 MINUTE WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$windowBefore = $repairRow(2, 5)['ivRepairAt'];
$kind = $iv->markRepairing(2, 5, 4);
$t->check(
    'an interrupted distribution marked again at the same generation is still DISTRIBUTION (false): no attempt, and its window is not moved',
    false === $kind && 0 === (int)$repairRow(2, 5)['ivRepairAttempts']
        && $windowBefore === $repairRow(2, 5)['ivRepairAt']
);
// The window closed and a full pass recorded the copy Failed at 4 (it
// cleared ivRepairAt). The next mark is a repair, or a transfer that always
// stops part way would loop Pending, Failed, Pending and never reach the
// cap.
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'failed\', `ivRepairAt` = NULL WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$kind = $iv->markRepairing(2, 5, 4);
$t->check(
    'a mark on a copy recorded Failed at this generation is a REPAIR: attempt 1, a new window, Pending',
    true === $kind && 1 === (int)$repairRow(2, 5)['ivRepairAttempts']
        && null !== $repairRow(2, 5)['ivRepairAt']
        && 'pending' === $repairRow(2, 5)['ivState']
);
// The next cycle finds the transfer stopped part way again and marks the
// copy inside that window: the row is Pending, so it is not a repair, but
// the count stays (a reset would hold it below the cap for good).
$kind = $iv->markRepairing(2, 5, 4);
$t->check(
    'a second mark inside the repair window keeps the count: still attempt 1',
    false === $kind && 1 === (int)$repairRow(2, 5)['ivRepairAttempts']
);
// Back to the interrupted distribution for the next case.
$pdo->exec('UPDATE `imageVerifications` SET `ivRepairAttempts` = 0, `ivRepairAt` = NOW() - INTERVAL 30 MINUTE WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$windowBefore = $repairRow(2, 5)['ivRepairAt'];
// Once the copy verified at 4, a mark at 4 is a repair: the first attempt.
$pdo->exec('UPDATE `imageVerifications` SET `ivLastSuccess` = NOW(), `ivLastSuccessGeneration` = 4 WHERE `ivImageID` = 2 AND `ivNodeID` = 5');
$kind = $iv->markRepairing(2, 5, 4);
$t->check(
    'a mark on a copy that verified at this generation is a REPAIR: attempt 1, and a new window',
    true === $kind && 1 === (int)$repairRow(2, 5)['ivRepairAttempts']
        && $windowBefore !== $repairRow(2, 5)['ivRepairAt']
        && $iv->repairWindowOpen(2, 5, 60)
);
// No generation given: always a repair, one more attempt, generation kept.
$kind = $iv->markRepairing(2, 5);
$row = $repairRow(2, 5);
$t->check(
    'markRepairing() with no generation is a repair that keeps the stored generation',
    true === $kind && 2 === (int)$row['ivRepairAttempts'] && 4 === (int)$row['ivGeneration']
);
// Generation 0: ivLastSuccessGeneration defaults to 0, so a copy that never
// verified must not read as "verified at 0".
$pdo->exec("INSERT IGNORE INTO `nfsGroupMembers` (`ngmID`) VALUES (8)");
$pdo->exec("INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`) VALUES (2, 8, 0, 'notverified')");
$kind = $iv->markRepairing(2, 8, 0);
$t->check(
    'a never-verified copy of a generation 0 image is DISTRIBUTION (false), not a repair: no attempt',
    false === $kind && 0 === (int)$repairRow(2, 8)['ivRepairAttempts']
);
$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 8');
// No row: the row is made, Pending, no attempt (distribution), with the generation.
$kind = $iv->markRepairing(2, 7, 3);
$row = $repairRow(2, 7);
$t->check(
    'markRepairing() makes the row a node lacks as DISTRIBUTION (false): Pending, DUE, no attempt, the generation, a window',
    false === $kind
        && 'pending' === $row['ivState'] && ImageIntegrity::DUE === (int)$row['ivRequested']
        && 0 === (int)$row['ivRepairAttempts'] && 3 === (int)$row['ivGeneration']
        && null !== $row['ivRepairAt']
);
// The repair window, on the database clock.
$t->check('repairWindowOpen() is true just after markRepairing()', $iv->repairWindowOpen(2, 7, 3600));
$pdo->exec('UPDATE `imageVerifications` SET `ivRepairAt` = NOW() - INTERVAL 2 HOUR WHERE `ivImageID` = 2 AND `ivNodeID` = 7');
$t->check(
    'repairWindowOpen() is false once the window has passed, and for a row never repaired',
    !$iv->repairWindowOpen(2, 7, 3600) && !$iv->repairWindowOpen(2, 6, 3600)
);
// Verified clears the window and the count (the keys serveImage() sends).
$iv->record(2, 7, ['state' => 'verified', 'generation' => 3, 'repairAt' => null, 'repairAttempts' => 0]);
$row = $repairRow(2, 7);
$t->check(
    'a Verified record() with the repair keys clears ivRepairAt and the attempts',
    'verified' === $row['ivState'] && null === $row['ivRepairAt'] && 0 === (int)$row['ivRepairAttempts']
);
// currentRow(): what the audit rows compare a result against (#2429).
$cur = $iv->currentRow(2, 7);
$t->check(
    'currentRow() of a verified row: its state, its generation, the due mark that record() leaves, and no window',
    ['state' => 'verified', 'generation' => 3, 'requested' => ImageIntegrity::DUE, 'lastSuccessGeneration' => 0, 'repairAt' => null, 'repairAttempts' => 0, 'readAt' => null] === $cur
);
$iv->record(2, 7, ['readAt' => '2026-12-30 04:05:06']);
$t->check('currentRow() has the time when the files were read', '2026-12-30 04:05:06' === $iv->currentRow(2, 7)['readAt']);
$iv->record(2, 7, ['readAt' => null]);
// Node 5 was marked for repair at generation 4 above.
$cur = $iv->currentRow(2, 5);
$t->check(
    'currentRow() of a row marked for repair: Pending, and a window time',
    'pending' === $cur['state'] && 4 === $cur['generation'] && null !== $cur['repairAt']
);
$t->check('currentRow() of a node with no row is null', null === $iv->currentRow(2, 99));
// "Verify now" on a verified copy: Pending and REQUESTED, and the last good
// generation stays, which is what the replicator keeps the copy by.
// Rolled back: the checks below count the rows of image 2.
$pdo->beginTransaction();
$iv->record(2, 7, ['state' => 'verified', 'generation' => 3, 'lastSuccessGeneration' => 3]);
\FOG\Util\ImageIntegrity::request(2);
$cur = $iv->currentRow(2, 7);
$t->check(
    'request() on a verified copy keeps its generation and its last good generation',
    'pending' === $cur['state'] && ImageIntegrity::REQUESTED === $cur['requested']
        && 3 === $cur['generation'] && 3 === $cur['lastSuccessGeneration']
);
$pdo->rollBack();
// A record() that writes a new generation resets the count and the window; at
// the same generation it keeps them (a Failed result after the window).
// Node 7 verified at 3, so these marks are repairs that count attempts.
$pdo->exec('UPDATE `imageVerifications` SET `ivLastSuccess` = NOW(), `ivLastSuccessGeneration` = 3 WHERE `ivImageID` = 2 AND `ivNodeID` = 7');
$iv->markRepairing(2, 7, 3);
$iv->markRepairing(2, 7, 3);
$iv->record(2, 7, ['state' => 'failed', 'generation' => 3]);
$row = $repairRow(2, 7);
$t->check(
    'a Failed record() at the same generation keeps the attempts and ivRepairAt',
    'failed' === $row['ivState'] && 2 === (int)$row['ivRepairAttempts'] && null !== $row['ivRepairAt']
);
// A Failed result after the window clears the window and keeps the count
// (the keys serveImage() sends); at a new generation the count restarts.
$iv->record(2, 7, ['state' => 'failed', 'generation' => 3, 'repairAt' => null]);
$row = $repairRow(2, 7);
$t->check(
    'a Failed record() with repairAt null clears ivRepairAt and keeps the attempts at the same generation',
    'failed' === $row['ivState'] && null === $row['ivRepairAt'] && 2 === (int)$row['ivRepairAttempts']
);
$iv->markRepairing(2, 7, 3);
$iv->record(2, 7, ['state' => 'failed', 'generation' => 4, 'repairAt' => null]);
$row = $repairRow(2, 7);
$t->check(
    'a Failed record() with repairAt null at a new generation still restarts the attempts',
    0 === (int)$row['ivRepairAttempts'] && null === $row['ivRepairAt'] && 4 === (int)$row['ivGeneration']
);
$iv->markRepairing(2, 7, 3);
$iv->markRepairing(2, 7, 3);
$iv->record(2, 7, ['state' => 'failed', 'generation' => 4]);
$row = $repairRow(2, 7);
$t->check(
    'a record() that writes a new generation resets the attempts and ivRepairAt',
    0 === (int)$row['ivRepairAttempts'] && null === $row['ivRepairAt']
        && 4 === (int)$row['ivGeneration']
);
// The guarded record(): a pass that began at $passStart writes its Verified
// result only if the copy was not marked as repairing at or after $passStart.
$passStart = '2026-12-04 10:00:00';
$verifiedValues = [
    'state' => 'verified', 'generation' => 3, 'lastAttempt' => '2026-12-04 10:05:00',
    'repairAt' => null, 'repairAttempts' => 0,
];
$pdo->exec(
    "UPDATE `imageVerifications` SET `ivState` = 'pending', `ivRequested` = 2, `ivGeneration` = 3,"
    . " `ivRepairAt` = '2026-12-04 10:03:00', `ivRepairAttempts` = 2 WHERE `ivImageID` = 2 AND `ivNodeID` = 7"
);
$iv->record(2, 7, $verifiedValues, $passStart);
$row = $repairRow(2, 7);
$t->check(
    'record() with a guard: a copy marked after the pass began is not written (Pending, DUE, ivRepairAt and the attempts stay, lastAttempt untouched)',
    'pending' === $row['ivState'] && 2 === (int)$row['ivRequested']
        && '2026-12-04 10:03:00' === $row['ivRepairAt'] && 2 === (int)$row['ivRepairAttempts']
        && null === $row['ivLastAttempt']
        && true === $iv->repairedAfter(2, 7, $passStart)
);
$pdo->exec("UPDATE `imageVerifications` SET `ivRepairAt` = '2026-12-04 10:00:00' WHERE `ivImageID` = 2 AND `ivNodeID` = 7");
$iv->record(2, 7, $verifiedValues, $passStart);
$t->check(
    'record() with a guard: a mark in the same second as the pass start is withheld too',
    'pending' === $repairRow(2, 7)['ivState']
);
// A second mark in one window moves ivRequestedAt and keeps ivRepairAt (#4321).
$pdo->exec("UPDATE `imageVerifications` SET `ivRepairAt` = '2026-12-04 09:00:00', `ivRequestedAt` = '2026-12-04 10:03:00' WHERE `ivImageID` = 2 AND `ivNodeID` = 7");
$iv->record(2, 7, $verifiedValues, $passStart);
$row = $repairRow(2, 7);
$t->check(
    'record() with a guard: a second mark after the pass began, in a window opened before it, is withheld (every column stays)',
    'pending' === $row['ivState'] && '2026-12-04 09:00:00' === $row['ivRepairAt']
        && 2 === (int)$row['ivRepairAttempts'] && null === $row['ivLastAttempt']
        && true === $iv->repairedAfter(2, 7, $passStart)
);
// A mark sets both times, so the last mark before the pass is 09:00 in both.
$pdo->exec("UPDATE `imageVerifications` SET `ivRequestedAt` = '2026-12-04 09:00:00' WHERE `ivImageID` = 2 AND `ivNodeID` = 7");
$iv->record(2, 7, $verifiedValues, $passStart);
$row = $repairRow(2, 7);
$t->check(
    'record() with a guard: a mark before the pass began is written, and it clears ivRepairAt and the attempts',
    'verified' === $row['ivState'] && null === $row['ivRepairAt'] && 0 === (int)$row['ivRepairAttempts']
        && '2026-12-04 10:05:00' === $row['ivLastAttempt']
        && false === $iv->repairedAfter(2, 7, $passStart)
);
$pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'pending', `ivRepairAt` = NULL WHERE `ivImageID` = 2 AND `ivNodeID` = 7");
$iv->record(2, 7, $verifiedValues, $passStart);
$t->check(
    'record() with a guard: a row that was never marked is written',
    'verified' === $repairRow(2, 7)['ivState']
);
$pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'pending', `ivRepairAt` = NULL, `ivRequestedAt` = '2026-12-04 10:03:00' WHERE `ivImageID` = 2 AND `ivNodeID` = 7");
$iv->record(2, 7, $verifiedValues, $passStart);
$t->check(
    'record() with a guard: a request during the pass, with no window open, does not withhold the result',
    'verified' === $repairRow(2, 7)['ivState'] && false === $iv->repairedAfter(2, 7, $passStart)
);
$pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'pending', `ivRepairAt` = '2026-12-04 09:00:00', `ivRequestedAt` = NULL WHERE `ivImageID` = 2 AND `ivNodeID` = 7");
$iv->record(2, 7, $verifiedValues, $passStart);
$t->check(
    'record() with a guard: a row with a window and no request time is tested by the window alone',
    'verified' === $repairRow(2, 7)['ivState']
);

// markRepairing(..., false): the mark with IMAGEVERIFYREPAIR off (#4321).
$offReset = function ($set) use ($pdo) {
    $pdo->exec('UPDATE `imageVerifications` SET ' . $set . ' WHERE `ivImageID` = 2 AND `ivNodeID` = 7');
};
$offReset("`ivState` = 'verified', `ivGeneration` = 3, `ivRequested` = 0, `ivRequestedAt` = NULL,"
    . ' `ivRepairAt` = NULL, `ivRepairAttempts` = 3, `ivLastSuccess` = NOW(), `ivLastSuccessGeneration` = 3');
$t->check(
    'premise: nodeStates() says verified before the uncounted mark',
    true === \FOG\Util\DeployPolicy::nodeStates(2, [7])[7]['verified']
);
$kind = $iv->markRepairing(2, 7, 3, false);
$row = $repairRow(2, 7);
$t->check(
    'markRepairing(..., false) on a Verified copy: false, Pending, DUE, a window, and the attempts go from 3 to 0',
    false === $kind && 'pending' === $row['ivState']
        && ImageIntegrity::DUE === (int)$row['ivRequested'] && null !== $row['ivRequestedAt']
        && $iv->repairWindowOpen(2, 7, 3600) && 0 === (int)$row['ivRepairAttempts']
        && 3 === (int)$row['ivGeneration']
);
$state = \FOG\Util\DeployPolicy::nodeStates(2, [7])[7];
$t->check(
    'nodeStates() says verified false after the uncounted mark',
    false === $state['verified'] && 'pending' === $state['state']
);
$offReset('`ivRepairAt` = NOW() - INTERVAL 30 MINUTE, `ivRequestedAt` = NOW() - INTERVAL 30 MINUTE');
$first = $repairRow(2, 7);
$kind = $iv->markRepairing(2, 7, 3, false);
$row = $repairRow(2, 7);
$t->check(
    'a second uncounted mark at the generation keeps the window, moves ivRequestedAt and counts nothing',
    false === $kind && $first['ivRepairAt'] === $row['ivRepairAt']
        && $row['ivRequestedAt'] > $first['ivRequestedAt'] && 0 === (int)$row['ivRepairAttempts']
);
foreach ([ImageIntegrity::REQUESTED, ImageIntegrity::SCHEDULED] as $flag) {
    $offReset('`ivRequested` = ' . $flag);
    $iv->markRepairing(2, 7, 3, false);
    $t->check("an uncounted mark keeps an ivRequested of $flag", $flag === $iv->requestedFlag(2, 7));
}
// After the window: serveImage() records Failed and clears it, and the next
// mark opens a new one.
$iv->record(2, 7, ['state' => 'failed', 'generation' => 3, 'repairAt' => null]);
$kind = $iv->markRepairing(2, 7, 3, false);
$row = $repairRow(2, 7);
$t->check(
    'an uncounted mark on a Failed copy opens a new window and is no repair',
    false === $kind && 'pending' === $row['ivState'] && 0 === (int)$row['ivRepairAttempts']
        && $iv->repairWindowOpen(2, 7, 60)
);
$offReset('`ivRepairAt` = NOW() - INTERVAL 30 MINUTE');
$iv->markRepairing(2, 7, 4, false);
$row = $repairRow(2, 7);
$t->check(
    'an uncounted mark at a new generation stores it and opens a new window',
    4 === (int)$row['ivGeneration'] && $iv->repairWindowOpen(2, 7, 60)
        && 0 === (int)$row['ivRepairAttempts']
);
$offReset('`ivRepairAt` = NOW() - INTERVAL 30 MINUTE, `ivRepairAttempts` = 3');
$kind = $iv->markRepairing(2, 7, null, false);
$row = $repairRow(2, 7);
$t->check(
    'an uncounted mark with no generation keeps the generation and the window, with no attempt',
    false === $kind && 4 === (int)$row['ivGeneration'] && 0 === (int)$row['ivRepairAttempts']
        && !$iv->repairWindowOpen(2, 7, 60) && $iv->repairWindowOpen(2, 7, 3600)
);
$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 7');
$kind = $iv->markRepairing(2, 7, 3, false);
$row = $repairRow(2, 7);
$t->check(
    'an uncounted mark makes the row a node lacks: Pending, DUE, a window, no attempt',
    false === $kind && 'pending' === $row['ivState'] && 3 === (int)$row['ivGeneration']
        && ImageIntegrity::DUE === (int)$row['ivRequested'] && null !== $row['ivRepairAt']
        && 0 === (int)$row['ivRepairAttempts']
);

// markRepairing(..., true, false): the last copy was interrupted (#4439).
$openRepair = '`ivState` = \'pending\', `ivGeneration` = 3, `ivRepairAt` = NOW() - INTERVAL 30 MINUTE,'
    . ' `ivRequestedAt` = NOW() - INTERVAL 30 MINUTE, `ivLastSuccess` = NOW(), `ivLastSuccessGeneration` = 3';
$offReset($openRepair . ', `ivState` = \'verified\', `ivRepairAt` = NULL, `ivRepairAttempts` = 0');
$kind = $iv->markRepairing(2, 7, 3, true, false);
$t->check(
    'the first mark on a Verified copy counts with ended false: true, attempt 1, a window',
    true === $kind && 1 === (int)$repairRow(2, 7)['ivRepairAttempts'] && $iv->repairWindowOpen(2, 7, 60)
);
$offReset($openRepair);
$first = $repairRow(2, 7);
$kinds = [];
for ($i = 0; $i < 3; $i++) {
    $kinds[] = $iv->markRepairing(2, 7, 3, true, false);
}
$row = $repairRow(2, 7);
$t->check(
    'three marks with ended false inside an open repair: false each time, still attempt 1, and the window is not moved',
    [false, false, false] === $kinds && 1 === (int)$row['ivRepairAttempts']
        && $first['ivRepairAt'] === $row['ivRepairAt'] && 'pending' === $row['ivState']
        && $row['ivRequestedAt'] > $first['ivRequestedAt']
);
$kind = $iv->markRepairing(2, 7, 3, true, true);
$t->check(
    'a mark with ended true inside an open repair counts: true, attempt 2, a new window',
    true === $kind && 2 === (int)$repairRow(2, 7)['ivRepairAttempts'] && $iv->repairWindowOpen(2, 7, 60)
);
// A copy that runs longer than the window: a full pass finds a file that is
// still written, and records Unavailable. The repair stays open (#4439).
foreach ([1, 3] as $attempts) {
    $offReset($openRepair . ", `ivRepairAttempts` = $attempts");
    $first = $repairRow(2, 7);
    $iv->record(2, 7, ['generation' => 3, 'state' => ImageIntegrity::UNAVAILABLE, 'message' => 'young']);
    $row = $repairRow(2, 7);
    $t->check(
        "premise: record() of Unavailable keeps the window and attempt $attempts",
        'unavailable' === $row['ivState'] && $first['ivRepairAt'] === $row['ivRepairAt']
            && $attempts === (int)$row['ivRepairAttempts']
    );
    $kind = $iv->markRepairing(2, 7, 3, true, false);
    $row = $repairRow(2, 7);
    $t->check(
        "Unavailable at attempt $attempts, a mark with ended false: false, still $attempts, Pending, the same window",
        false === $kind && $attempts === (int)$row['ivRepairAttempts'] && 'pending' === $row['ivState']
            && $first['ivRepairAt'] === $row['ivRepairAt']
    );
    $offReset($openRepair . ", `ivState` = 'unavailable', `ivRepairAttempts` = $attempts");
    $t->check(
        "Unavailable at attempt $attempts, a mark with ended true counts",
        true === $iv->markRepairing(2, 7, 3, true, true)
            && $attempts + 1 === (int)$repairRow(2, 7)['ivRepairAttempts']
    );
}
$offReset($openRepair . ', `ivState` = \'unavailable\', `ivRepairAt` = NULL, `ivRepairAttempts` = 1');
$t->check(
    'Unavailable with no window is no open repair: a mark with ended false counts',
    true === $iv->markRepairing(2, 7, 3, true, false) && 2 === (int)$repairRow(2, 7)['ivRepairAttempts']
);
$offReset($openRepair . ', `ivState` = \'unavailable\', `ivGeneration` = 2, `ivRepairAttempts` = 1');
$t->check(
    'Unavailable at another generation is no open repair: a mark with ended false counts',
    true === $iv->markRepairing(2, 7, 3, true, false) && 2 === (int)$repairRow(2, 7)['ivRepairAttempts']
);
foreach (['verified', 'expired', 'failed'] as $state) {
    foreach (['NULL', 'NOW() - INTERVAL 30 MINUTE'] as $at) {
        $offReset($openRepair . ", `ivState` = '$state', `ivRepairAt` = $at, `ivRepairAttempts` = 1");
        $kind = $iv->markRepairing(2, 7, 3, true, false);
        $t->check(
            "a mark with ended false on a $state copy counts, window $at",
            true === $kind && 2 === (int)$repairRow(2, 7)['ivRepairAttempts'] && $iv->repairWindowOpen(2, 7, 60)
        );
    }
}
// Verify Image makes the copy Pending with no window: no open repair. The
// count must read the window before the statement opens one.
$offReset($openRepair . ', `ivRepairAt` = NULL, `ivRepairAttempts` = 1');
$kind = $iv->markRepairing(2, 7, 3, true, false);
$t->check(
    'a mark with ended false on a Pending copy with no window counts',
    true === $kind && 2 === (int)$repairRow(2, 7)['ivRepairAttempts'] && $iv->repairWindowOpen(2, 7, 60)
);
// A new capture during the copy: the distribution of it, from 0.
foreach ([false, true] as $ended) {
    $offReset($openRepair . ', `ivRepairAttempts` = 3');
    $kind = $iv->markRepairing(2, 7, 4, true, $ended);
    $row = $repairRow(2, 7);
    $t->check(
        'a mark at a new generation starts at 0 with a new window, ended ' . (int)$ended,
        false === $kind && 0 === (int)$row['ivRepairAttempts'] && 4 === (int)$row['ivGeneration']
            && $iv->repairWindowOpen(2, 7, 60)
    );
}
// ended says nothing to a mark that counts no attempt, or has no generation.
$offReset($openRepair . ', `ivRepairAttempts` = 2');
$first = $repairRow(2, 7);
$kind = $iv->markRepairing(2, 7, 3, false, false);
$row = $repairRow(2, 7);
$t->check(
    'an uncounted mark with ended false is as before: false, no attempt, the window stays',
    false === $kind && 0 === (int)$row['ivRepairAttempts'] && $first['ivRepairAt'] === $row['ivRepairAt']
);
$offReset($openRepair . ', `ivRepairAttempts` = 1');
$t->check(
    'a mark with no generation counts, whatever ended says',
    true === $iv->markRepairing(2, 7, null, true, false) && 2 === (int)$repairRow(2, 7)['ivRepairAttempts']
);
$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 7');
$iv->record(2, 7, $verifiedValues, $passStart);
$t->check(
    'record() with a guard: a row that does not exist is created',
    'verified' === $repairRow(2, 7)['ivState']
);
$fake->responder = null;
$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` = 2 AND `ivNodeID` = 7');
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 7');
$pdo->exec('UPDATE `imageVerifications` SET `ivState` = \'verified\', `ivGeneration` = 3, `ivRequested` = 0, `ivRepairAt` = NULL, `ivRepairAttempts` = 0 WHERE `ivImageID` = 2 AND `ivNodeID` = 5');

// ---------------------------------------------------------------------------
// Phase 3 (#2429): readAt, the scheduled flag, the look's order, and the slots.
// Its own rows: images 31-34 (34 is disabled), node 41 in group 9, node 42 in
// group 8, and image 33 also in group 8. They are removed at the end of the
// section.
// ---------------------------------------------------------------------------
$pdo->exec('ALTER TABLE `images` ADD COLUMN `imageEnabled` tinyint(1) NOT NULL DEFAULT 1');
$pdo->exec('INSERT INTO `images` (`imageID`, `imageEnabled`) VALUES (31,1),(32,1),(33,1),(34,0)');
$pdo->exec('INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmGroupID`) VALUES (41,9),(42,8)');
$pdo->exec('INSERT INTO `imageGroupAssoc` VALUES (31,9),(32,9),(33,9),(34,9),(33,8)');
$iv->record(31, 41, ['state' => 'verified', 'requested' => 1, 'readAt' => '2026-12-01 10:00:00']);
$iv->record(32, 41, ['state' => 'failed', 'requested' => 0]);
$readAt = $pdo->query('SELECT `ivReadAt` FROM `imageVerifications` WHERE `ivImageID` = 31 AND `ivNodeID` = 41')->fetchColumn();
$t->check('record() writes readAt', '2026-12-01 10:00:00' === $readAt);
$iv->record(31, 41, ['state' => 'verified']);
$readAt = $pdo->query('SELECT `ivReadAt` FROM `imageVerifications` WHERE `ivImageID` = 31 AND `ivNodeID` = 41')->fetchColumn();
$t->check('a record() with no readAt key keeps the readAt', '2026-12-01 10:00:00' === $readAt);
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 1 WHERE `ivImageID` = 31 AND `ivNodeID` = 41');

// markScheduled([41]), twice: 1 stays 1, 0 becomes 3, a missing row is made,
// ivState never changes, a disabled image and another node get nothing.
$iv->markScheduled([41]);
$iv->markScheduled([41]);
$sched = [];
foreach ($pdo->query('SELECT `ivImageID`,`ivNodeID`,`ivRequested`,`ivState`,`ivRequestedAt` FROM `imageVerifications` WHERE `ivImageID` BETWEEN 31 AND 34 ORDER BY `ivImageID`,`ivNodeID`') as $r) {
    $sched[$r['ivImageID'] . '/' . $r['ivNodeID']] = $r;
}
$t->check(
    'markScheduled() twice: a 1 stays 1, a 0 becomes 3, and ivState is unchanged on both',
    1 === (int)$sched['31/41']['ivRequested'] && 'verified' === $sched['31/41']['ivState']
        && ImageIntegrity::SCHEDULED === (int)$sched['32/41']['ivRequested']
        && 'failed' === $sched['32/41']['ivState']
        && null !== $sched['32/41']['ivRequestedAt']
);
$t->check(
    'markScheduled() creates the row an enabled image lacks (3, Not Verified, stamped)',
    isset($sched['33/41'])
        && ImageIntegrity::SCHEDULED === (int)$sched['33/41']['ivRequested']
        && 'notverified' === $sched['33/41']['ivState']
        && null !== $sched['33/41']['ivRequestedAt']
);
$t->check(
    'markScheduled() makes no row for a disabled image, and none for another node',
    !isset($sched['34/41']) && !isset($sched['33/42']) && 3 === count($sched)
);
$fresh = (int)$pdo->query('SELECT COUNT(*) FROM `imageVerifications` WHERE `ivImageID` BETWEEN 31 AND 33 AND `ivRequestedAt` IS NOT NULL')->fetchColumn();
$t->check('every marked row has a request time (the seven day expiry needs it)', 3 === $fresh);

// markDue() keeps a 1 and a 3, and sets a 2 on a 0.
$iv->markDue(31, 41);
$iv->markDue(32, 41);
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 0 WHERE `ivImageID` = 33 AND `ivNodeID` = 41');
$iv->markDue(33, 41);
$t->check(
    'markDue() keeps a 1 and a 3 and sets a 2 on a 0',
    1 === $iv->requestedFlag(31, 41) && 3 === $iv->requestedFlag(32, 41)
        && 2 === $iv->requestedFlag(33, 41)
);

// The look's order is 1, then 3, then 2, whatever the image ids are.
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 2, `ivRequestedAt` = NOW() WHERE `ivImageID` = 31 AND `ivNodeID` = 41');
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 3, `ivRequestedAt` = NOW() WHERE `ivImageID` = 32 AND `ivNodeID` = 41');
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 1, `ivRequestedAt` = NOW() WHERE `ivImageID` = 33 AND `ivNodeID` = 41');
$t->check(
    'requestedImageIDs() orders a 1, then a 3, then a 2',
    [33, 32, 31] === $iv->requestedImageIDs(41, 3600)
);
// A 3 stays work for seven days. A 2 stays work for the full pass interval.
$pdo->exec('UPDATE `imageVerifications` SET `ivRequestedAt` = NOW() - INTERVAL 6 DAY WHERE `ivImageID` = 32 AND `ivNodeID` = 41');
$six = $iv->requestedImageIDs(41, 3600);
$pdo->exec('UPDATE `imageVerifications` SET `ivRequestedAt` = NOW() - INTERVAL 8 DAY WHERE `ivImageID` = 32 AND `ivNodeID` = 41');
$eight = $iv->requestedImageIDs(41, 3600);
$t->check(
    'a 3 set six days ago is still work; one set eight days ago is not, and a 2 from now still is',
    [33, 32, 31] === $six && [33, 31] === $eight
);
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 0 WHERE `ivImageID` BETWEEN 31 AND 33');
$t->check('with nothing open, anyRequested() is false', !$iv->anyRequested(3600));
$pdo->exec('UPDATE `imageVerifications` SET `ivRequested` = 3, `ivRequestedAt` = NOW() WHERE `ivImageID` = 32 AND `ivNodeID` = 41');
$t->check('a fresh 3 makes anyRequested() true', $iv->anyRequested(3600));

// VerifySlots with the real default lock function, on two connections. A named
// lock belongs to a connection, so the second one is a different service.
$pdo2 = new \PDO(
    $dsn . ';dbname=' . $dbName,
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$fake2 = new RealLinkDb();
$fake2->real = $pdo2;
\FOG\Service\VerifySlots::$lockFn = null;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
$slotOf = 'fog_imageverify_slot_' . md5($fake->dbName()) . '_';
$slotA = \FOG\Service\VerifySlots::acquire(1);
FogTestHarness::setStatic('FOGBase', 'DB', $fake2);
$slotB = \FOG\Service\VerifySlots::acquire(1);
$t->check(
    'N=1: the first connection gets slot 1, the second connection gets null',
    $slotOf . '1' === $slotA && null === $slotB
);
$slotB2 = \FOG\Service\VerifySlots::acquire(2);
$t->check(
    'N=2: the second connection gets slot 2 while the first holds slot 1',
    $slotOf . '2' === $slotB2
);
\FOG\Service\VerifySlots::release($slotB2);
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
\FOG\Service\VerifySlots::release($slotA);
FogTestHarness::setStatic('FOGBase', 'DB', $fake2);
$slotB3 = \FOG\Service\VerifySlots::acquire(1);
$t->check(
    'after the first connection releases, the second connection gets slot 1',
    $slotOf . '1' === $slotB3
);
\FOG\Service\VerifySlots::release($slotB3);
$free = $pdo->query("SELECT IS_FREE_LOCK('" . $slotOf . "1')")->fetchColumn();
$t->check('release leaves no lock held', 1 === (int)$free);
FogTestHarness::setStatic('FOGBase', 'DB', $fake);

$pdo->exec('DELETE FROM `imageVerifications` WHERE `ivImageID` BETWEEN 31 AND 34');
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` BETWEEN 31 AND 34');
$pdo->exec('DELETE FROM `images` WHERE `imageID` BETWEEN 31 AND 34');
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` IN (41,42)');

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

// ---------------------------------------------------------------------------
// The Image Integrity report: ImageIntegrity::reportRows() over the real
// query. The stand-in parents get the columns that query reads, and the
// storage groups a table of their own.
// ---------------------------------------------------------------------------
// (imageGeneration was added for the repair section above.)
$pdo->exec('ALTER TABLE `images` ADD COLUMN `imageName` varchar(40) NOT NULL DEFAULT \'\'');
$pdo->exec('ALTER TABLE `nfsGroupMembers` ADD COLUMN `ngmMemberName` varchar(40) NOT NULL DEFAULT \'\', ADD COLUMN `ngmIsMasterNode` enum(\'0\',\'1\') NOT NULL DEFAULT \'0\'');
$pdo->exec('ALTER TABLE `imageGroupAssoc` ADD COLUMN `igaPrimary` tinyint(1) NOT NULL DEFAULT 0');
$pdo->exec('CREATE TABLE `nfsGroups` (`ngID` int(11) NOT NULL, `ngName` varchar(40) NOT NULL, PRIMARY KEY (`ngID`)) ENGINE=InnoDB');
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imageGeneration`) VALUES (51, 'zeta', 2), (52, 'alpha', 1)");
$pdo->exec("INSERT INTO `nfsGroups` VALUES (60, 'grp')");
$pdo->exec("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmGroupID`, `ngmMemberName`, `ngmIsMasterNode`) VALUES (61, 60, 'master1', '1'), (62, 60, 'node2', '0')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (51, 60, 1), (52, 60, 1)');
// zeta: Verified at 2 on the master, Failed at 2 on node2 after 2 attempts.
$pdo->exec("INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivGeneration`, `ivRepairAttempts`) VALUES (51, 61, 'verified', 2, 0), (51, 62, 'failed', 2, 2)");
// The site boundary, injected the way a plugin answers API_SCOPE_WHERE
// (as disk-health-current.test.php does): the images of this section only,
// so the rows of the sections above do not count. The second call below
// narrows it to one image, to show an out-of-scope image is absent.
$scopeHook = function ($fragment) {
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', (new \FOG\Items\User())->set('id', 1)->set('name', 'scoped'));
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['image.view']]);
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class ($fragment) extends \FOG\Base\HookManager {
            private $_fragment;
            public function __construct($fragment)
            {
                parent::__construct();
                $this->_fragment = $fragment;
            }
            public function processEvent($event, $arguments = [])
            {
                if ('API_SCOPE_WHERE' === $event && 'image' === $arguments['classname']) {
                    $arguments['where'] = $arguments['idExpr'] . ' ' . $this->_fragment;
                    return;
                }
                parent::processEvent($event, $arguments);
            }
        }
    );
};
$scopeHook('IN (51,52)');
$report = ImageIntegrity::reportRows(100);
$keys = array_map(
    function ($r) {
        return $r['image'] . '|' . $r['node'] . '|' . $r['state'] . '|'
            . $r['repairAttempts'];
    },
    $report['rows']
);
$t->check(
    'report: one row per image and node, by image name, with the derived state and the repair attempts',
    [
        'alpha|master1|notverified|0',
        'alpha|node2|notverified|0',
        'zeta|master1|verified|0',
        'zeta|node2|failed|2',
    ] === $keys
        && false === $report['truncated']
        && 51 === $report['rows'][2]['imageID']
);
$capped = ImageIntegrity::reportRows(3);
$t->check(
    'report: the cap cuts the list and says so',
    3 === count($capped['rows']) && true === $capped['truncated']
);
$exact = ImageIntegrity::reportRows(4);
$t->check(
    'report: a list exactly at the cap is not marked cut',
    4 === count($exact['rows']) && false === $exact['truncated']
);
// Through the report page's own reportRows(): an out-of-scope image is
// absent, and the node notes are whole phrases.
$scopeHook('IN (51)');
$page = new \FOG\Reports\Image_Integrity();
$ref = new \ReflectionMethod($page, 'reportRows');
$ref->setAccessible(true);
$payload = $ref->invoke($page);
$names = array_map(
    function ($r) {
        return preg_replace('/ - \(\d+\)$/', '', trim(strip_tags($r['imageLink'])))
            . '|' . $r['node'] . '|' . $r['problems'] . '|' . $r['repairAttempts'];
    },
    $payload['data']
);
$t->check(
    'report page: the out-of-scope image (alpha) is absent; the master is named in one phrase',
    ['zeta|master1 (master node)||0', 'zeta|node2||2'] === $names
        && false === $payload['truncated']
);
$tab = ImageIntegrity::rows(51);
$t->check(
    'the Integrity tab rows keep their shape (no report keys) after the shared query',
    2 === count($tab) && !isset($tab[0]['repairAttempts'])
        && !isset($tab[0]['imageID']) && 'failed' === $tab[1]['state']
);

$t->finish();
