<?php
/**
 * An image delete does not fail when another connection changes the storage
 * group link of a DIFFERENT image during the delete (#3327).
 *
 * THE BUG. The delete runs in one transaction. Its guards read without a
 * lock, which opens the transaction's read view. RecycleBin::captureDependents()
 * then locks the cascade rows with `WHERE igaImageID IN (...) ORDER BY igaID
 * FOR UPDATE`. On a small table the ORDER BY makes the server scan the whole
 * primary key, so the read locks the link rows of every image. On MariaDB
 * 11.6+ a locking read of a row that changed after the read view opened
 * raises error 1020, so a change to image 2's link failed the delete of
 * image 1 with 406 server.database. The contract walk hit it when it created
 * an image while it deleted another one.
 *
 * THE RULE. The lock reads only the rows of the deleted image. A rival write
 * to another image's row, after the guards' plain reads and before the lock,
 * leaves the delete to succeed. MySQL and MariaDB before 11.6 never raise
 * 1020; there the test passes on the old code too.
 *
 * A hardware model delete had the same fault in HardwareModel::dropOrphanRules(),
 * which swept the whole rule table: the last case changes model 2's rule
 * during the delete of model 1. A printer delete locked its bundleItems rows
 * with no usable index (schema step gh3327-owner-lookup-indexes): the printer
 * case changes a snapin's bundle row during the delete of printer 1.
 *
 * The rival runs on a second, autocommitting connection from a DELETEMASS_API
 * listener: it fires after the guards and before captureDependents().
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_imgdelrace_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-delete-concurrent-row-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image delete concurrent row DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/api-route-cgi.php';

$pdo = efdBoot('imgdelrace');
$t = new FogChecks();

$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$database = 'fog_editfield_imgdelrace_' . getmypid();
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';')
    . ';dbname=' . $database;
// The application's connection: ApiRouteSlowPdo runs SNAP_RACE_SQL on a
// second connection just before the first statement that matches
// SNAP_RACE_MATCH. The printer case needs that: its race window is inside
// the capture, where no hook fires. Only the link is swapped: a second
// efdBind() would destroy the bound PDODB, whose destructor clears the link.
FogTestHarness::setStatic(
    \FOG\Db\PDODB::class,
    '_link',
    new ApiRouteSlowPdo(
        $dsn,
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    )
);

// A router refusal comes back as an exception, not a terminal response.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$_SERVER['REQUEST_METHOD'] = 'DELETE';

// The rival: a second connection to the same scratch database. It must not
// wait for long on a lock the delete holds: that would hang this process.
$rival = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$rival->exec('SET SESSION innodb_lock_wait_timeout = 5');

/**
 * The rival statement for the current case, run once by the listener.
 */
class IdrRace
{
    /** @var string|null */
    private $_sql = null;
    /** @var string */
    private $_error = '';
    /** @var bool */
    private $_ran = false;

    /**
     * Arms the statement for the next image delete.
     *
     * @param string $sql the rival statement
     *
     * @return void
     */
    public function arm($sql)
    {
        $this->_sql = $sql;
        $this->_error = '';
        $this->_ran = false;
    }

    /**
     * Runs the armed statement once, on the rival connection.
     *
     * @param \PDO $rival the second connection
     *
     * @return void
     */
    public function fire(\PDO $rival)
    {
        if (null === $this->_sql) {
            return;
        }
        $sql = $this->_sql;
        $this->_sql = null;
        $this->_ran = true;
        try {
            $rival->exec($sql);
        } catch (\PDOException $e) {
            $this->_error = $e->getMessage();
        }
    }

    /**
     * Whether the statement ran without an error.
     *
     * @return bool
     */
    public function ran()
    {
        return $this->_ran && '' === $this->_error;
    }

    /**
     * The rival's error, or ''.
     *
     * @return string
     */
    public function error()
    {
        return $this->_error;
    }
}
$race = new IdrRace();
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'DELETEMASS_API',
    static function ($arguments) use ($race, $rival) {
        // The first one is the top-level delete's: the statement runs once.
        $race->fire($rival);
    }
);

$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'idr-type', 'n')");
$pdo->exec(
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) '
    . "VALUES (1, 'idr-part', 'all')"
);
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'idr-os')");

/**
 * Images 1 and 2, each linked to storage group 1.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function idrSeed(\PDO $pdo)
{
    foreach (['images', 'imageGroupAssoc', 'deletedObjects', 'fileDeleteQueue'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, '
        . '`imagePartitionTypeID`, `imageOSID`) VALUES '
        . "(1, 'idr-one', 'idrone', 1, 1, 1), (2, 'idr-two', 'idrtwo', 1, 1, 1)"
    );
    $pdo->exec(
        'INSERT INTO `imageGroupAssoc` (`igaID`, `igaImageID`, `igaStorageGroupID`, `igaPrimary`) '
        . 'VALUES (1, 1, 1, 1), (2, 2, 1, 1)'
    );
}

$cases = [
    // The walk's own shape: image 2 made primary in its group.
    'update of image 2\'s link' => 'UPDATE `imageGroupAssoc` SET `igaPrimary` = 0 WHERE `igaImageID` = 2',
    // A new image linked to the group while image 1 is deleted.
    'insert of image 3\'s link' => 'INSERT INTO `imageGroupAssoc` (`igaID`, `igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (3, 3, 1, 1)',
];
foreach ($cases as $name => $sql) {
    idrSeed($pdo);
    $race->arm($sql);
    $status = 200;
    $text = '';
    try {
        \FOG\Router\Route::delete('image', 1);
    } catch (\Exception $e) {
        $status = (int)$e->getCode();
        $text = $e->getMessage();
        if ($e->getPrevious()) {
            $text .= ' / ' . $e->getPrevious()->getMessage();
        }
    }
    $t->check("$name: the rival write ran (" . ($race->error() ?: 'ok') . ')', $race->ran());
    $images = array_map('intval', $pdo->query('SELECT `imageID` FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_COLUMN));
    $links = array_map('intval', $pdo->query('SELECT `igaImageID` FROM `imageGroupAssoc` ORDER BY `igaID`')->fetchAll(\PDO::FETCH_COLUMN));
    $t->check(
        "$name during the delete of image 1: the delete succeeds, got $status $text",
        200 === $status && [2] === $images
    );
    $t->check(
        "$name: image 1's link is gone, the other links stay (" . implode(',', $links) . ')',
        !in_array(1, $links, true) && in_array(2, $links, true)
    );
    $entries = (int)$pdo->query("SELECT COUNT(*) FROM `deletedObjects` WHERE `doType` = 'image'")->fetchColumn();
    $t->check("$name: Recently Deleted holds one entry for image 1 ($entries)", 1 === $entries);
}

// --- a hardware model delete, while another model's rule changes -----------
// HardwareModel::dropOrphanRules() runs in the delete transaction, after the
// plain reads. It used to sweep the whole rule table, so a rule of model 2
// changed by another connection failed the delete of model 1 with 1020. The
// scratch database has no foreign keys, so the sweep is what removes model
// 1's rule here.
foreach (['hardwareModels', 'hardwareModelRules', 'hardwareManufacturers', 'deletedObjects'] as $table) {
    $pdo->exec("DELETE FROM `$table`");
}
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'idr-maker')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'idr-model-one'), (2, 'idr-model-two')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (1, 1, 1, 'product', 'exact', 'idr-one'), (2, 2, 1, 'product', 'exact', 'idr-two')"
);
$race->arm("UPDATE `hardwareModelRules` SET `hwrPattern` = 'idr-two-b' WHERE `hwrModelID` = 2");
$status = 200;
$text = '';
try {
    \FOG\Router\Route::delete('hardwaremodel', 1);
} catch (\Exception $e) {
    $status = (int)$e->getCode();
    $text = $e->getMessage();
    if ($e->getPrevious()) {
        $text .= ' / ' . $e->getPrevious()->getMessage();
    }
}
$t->check('model 2\'s rule update: the rival write ran (' . ($race->error() ?: 'ok') . ')', $race->ran());
$models = array_map('intval', $pdo->query('SELECT `hwmID` FROM `hardwareModels` ORDER BY `hwmID`')->fetchAll(\PDO::FETCH_COLUMN));
$t->check(
    "model 2's rule update during the delete of model 1: the delete succeeds, got $status $text",
    200 === $status && [2] === $models
);
$rules = array_map('intval', $pdo->query('SELECT `hwrModelID` FROM `hardwareModelRules` ORDER BY `hwrID`')->fetchAll(\PDO::FETCH_COLUMN));
$t->check(
    "model 2's rule update: model 1's rule is gone, model 2's stays (" . implode(',', $rules) . ')',
    [2] === $rules
);

// --- a printer delete, while another item's bundle row changes ---------------
// PrinterSnapshot::capture() locks the printer's bundleItems rows after the
// group link's owner check, which loads the group with a plain read. Without
// an index that starts with biItemID the lock scanned the whole table, so a
// change to a snapin's bundle row failed the delete of printer 1 with 1020
// (schema step gh3327-owner-lookup-indexes).
foreach (['printers', 'groups', 'groupPrinterAssoc', 'bundleItems', 'deletedObjects'] as $table) {
    $pdo->exec("DELETE FROM `$table`");
}
$pdo->exec("INSERT INTO `printers` (`pID`, `pAlias`) VALUES (1, 'idr-printer')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'idr-group')");
$pdo->exec('INSERT INTO `groupPrinterAssoc` (`gpaGroupID`, `gpaPrinterID`, `gpaIsDefault`) VALUES (1, 1, 0)');
$pdo->exec(
    'INSERT INTO `bundleItems` (`biID`, `biBundleID`, `biType`, `biItemID`, `biSequence`) '
    . "VALUES (2, 1, 'snapin', 7, 1)"
);
putenv('SNAP_RACE_MATCH=/FROM `bundleItems` WHERE .* FOR UPDATE$/');
putenv('SNAP_RACE_SQL=UPDATE `bundleItems` SET `biSequence` = 5 WHERE `biID` = 2');
putenv('SNAP_RACE_OWN_CONN=1');
$status = 200;
$text = '';
try {
    \FOG\Router\Route::delete('printer', 1);
} catch (\Exception $e) {
    $status = (int)$e->getCode();
    $text = $e->getMessage();
    if ($e->getPrevious()) {
        $text .= ' / ' . $e->getPrevious()->getMessage();
    }
}
putenv('SNAP_RACE_MATCH');
$t->check(
    'the snapin bundle row update ran during the delete',
    5 === (int)$pdo->query('SELECT `biSequence` FROM `bundleItems` WHERE `biID` = 2')->fetchColumn()
);
$printers = (int)$pdo->query('SELECT COUNT(*) FROM `printers`')->fetchColumn();
$t->check(
    "a snapin's bundle row update during the delete of printer 1: the delete succeeds, got $status $text",
    200 === $status && 0 === $printers
);

$t->finish();
