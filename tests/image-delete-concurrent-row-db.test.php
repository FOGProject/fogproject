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

$pdo = efdBoot('imgdelrace');
$t = new FogChecks();

// A router refusal comes back as an exception, not a terminal response.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$_SERVER['REQUEST_METHOD'] = 'DELETE';

// The rival: a second connection to the same scratch database. It must not
// wait for long on a lock the delete holds: that would hang this process.
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$rival = new \PDO(
    rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';')
    . ';dbname=fog_editfield_imgdelrace_' . getmypid(),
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
        if ('image' === $arguments['classname']) {
            $race->fire($rival);
        }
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

$t->finish();
