<?php
/**
 * An image or a snapin in groups with no primary flag is copied from the
 * lowest of them on a storage node too, where the database is read only.
 *
 * A storage node holds SELECT on the views of `<db>_node` and nothing else
 * (NodeReadSchema). Image::getPrimaryGroup() and Snapin::getPrimaryGroup()
 * answer from the rows, and set the missing flag on the main server only. The
 * test makes the views and a user that holds SELECT on them, binds the
 * application's PDODB to that user, and requires:
 *  - the lowest group is the primary group, the other one is not;
 *  - a flag that is set wins over the lowest group;
 *  - no statement but a read is sent;
 *  - the real SyncReplicator pass of the lowest group's master copies the item
 *    to the other group, and the pass of the other group's master does not.
 * The transfer (replicateItems()) is replaced by a recorder. On the main
 * server the same call writes the flag.
 *
 * Needs FOG_TEST_DSN, and an account that may create databases, users and
 * grants. A run without it prints SKIP. FOG_TEST_SERIAL: it creates a user on
 * the server and names a per-run database and user with the process id.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' FOG_TEST_USER=root \
 *        php tests/primary-group-read-only-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP primary group read only: FOG_TEST_DSN not set\n";
    exit(0);
}

// A storage node install connects as this user (FOGService::isStorageNodeInstall()).
define('DATABASE_USERNAME', 'fogstorage');

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;
use FOG\Items\Image;
use FOG\Items\Snapin;
use FOG\Service\NodeWrites;
use FOG\Service\SyncReplicator;

$pdo = nodeReportRigOpen('primaryro');
// The fixture rows name the columns the test reads; the others take defaults.
$pdo->exec("SET SESSION sql_mode=''");
$t = new FogChecks();
$logFile = (string)tempnam(sys_get_temp_dir(), 'fog-primaryro-');
if (!defined('FOG_LOG_DIR')) {
    define('FOG_LOG_DIR', dirname($logFile));
}

/**
 * A connection that lists every statement that is not a read.
 */
class PrimaryRoPdo extends \PDO
{
    /**
     * The statements.
     *
     * @var array
     */
    private static $_writes = [];

    /**
     * Returns the statements listed so far and starts a new list.
     *
     * @return array
     */
    public static function takeWrites()
    {
        $writes = self::$_writes;
        self::$_writes = [];

        return $writes;
    }

    /**
     * @param string $statement The SQL.
     * @param array  $options   The driver options.
     *
     * @return \PDOStatement|false
     */
    #[\ReturnTypeWillChange]
    public function prepare($statement, $options = [])
    {
        if (1 !== preg_match('/^\s*(SELECT|SHOW|SET)\b/i', (string)$statement)) {
            self::$_writes[] = (string)$statement;
        }

        return parent::prepare($statement, $options);
    }
}

/**
 * The real replicator with the transfer replaced by a recorder.
 */
class PrimaryRoReplicator extends SyncReplicator
{
    /**
     * The copies it would make.
     *
     * @var array
     */
    public $copies = [];

    /**
     * No daemon set up: the test runs one pass.
     */
    public function __construct()
    {
    }

    /**
     * Records a copy instead of making it.
     *
     * @param int    $myStorageGroupID      The group that copies.
     * @param int    $myStorageNodeID       The node that copies.
     * @param object $Obj                   The item.
     * @param bool   $master                Group to group, or group to nodes?
     * @param bool   $deleteTargetOnlyFiles Not used.
     * @param array  $pullNodeIDs           Not used.
     *
     * @return void
     */
    protected function replicateItems(
        $myStorageGroupID,
        $myStorageNodeID,
        $Obj,
        $master = false,
        $deleteTargetOnlyFiles = true,
        array $pullNodeIDs = []
    ) {
        $groups = array_map('intval', $master ? (array)$Obj->get('storagegroups') : [$myStorageGroupID]);
        sort($groups);
        $this->copies[] = sprintf(
            '%s %s: node %d of group %d to %s of group %s',
            self::shortName($Obj),
            $Obj->get('name'),
            $myStorageNodeID,
            $myStorageGroupID,
            $master ? 'the masters' : 'the nodes',
            implode(', ', $master ? array_diff($groups, [(int)$myStorageGroupID]) : $groups)
        );
    }

    /**
     * Runs one pass of one group.
     *
     * @param int    $pass  The position in descriptors(): 1 snapins, 2 images.
     * @param object $Node  The master node of the group.
     *
     * @return array The copies.
     */
    public function pass($pass, $Node)
    {
        $this->copies = [];
        $current = new \ReflectionProperty(\FOG\Service\FOGReplicator::class, '_current');
        $run = new \ReflectionMethod(\FOG\Service\FOGReplicator::class, '_replicateGroup');
        if (PHP_VERSION_ID < 80100) {
            $current->setAccessible(true);
            $run->setAccessible(true);
        }
        $current->setValue($this, $this->descriptors()[$pass]);
        $run->invoke($this, $Node);

        return $this->copies;
    }
}
PrimaryRoReplicator::$log = $logFile;

$mainDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$nodeDb = NodeReadSchema::nodeDb($mainDb);
$server = rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$rootUser = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$rootPass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$admin = new \PDO($server, $rootUser, $rootPass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$nodeUser = 'fogp_' . getmypid();
$nodePass = bin2hex(random_bytes(12));
$creator = getmypid();
register_shutdown_function(static function () use ($admin, $nodeDb, $nodeUser, $creator, $logFile) {
    if (getmypid() === $creator) {
        $admin->exec("DROP DATABASE IF EXISTS `$nodeDb`");
        $admin->exec("DROP USER IF EXISTS '$nodeUser'@'%'");
        @unlink($logFile);
    }
});

// Groups 1 and 2, a master and a second node in each. Item 5 has no primary
// group, item 6 has group 2, item 7 is in no group.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
foreach ([[1, 1, true], [2, 1, false], [3, 2, true], [4, 2, false]] as $row) {
    nodeReportRigNode($pdo, $row[0], $row[1], $row[2], '127.0.0.' . $row[0]);
}
foreach ([5, 6, 7] as $item) {
    nodeReportRigImage($pdo, $item);
    $pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sEnabled`, `sReplicate`) VALUES ($item, 'snapin$item', '$item.ps1', '1', '1')");
}
$pdo->exec("UPDATE `images` SET `imageReplicate` = '1'");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (5, 2, 0), (5, 1, 0), (6, 1, 0), (6, 2, 1)');
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (5, 2, 0), (5, 1, 0), (6, 1, 0), (6, 2, 1)');
NodeReadSchema::rebuild($pdo, $mainDb);
$admin->exec("DROP USER IF EXISTS '$nodeUser'@'%'");
$admin->exec("CREATE USER '$nodeUser'@'%' IDENTIFIED BY '$nodePass'");
$admin->exec("GRANT SELECT ON `$nodeDb`.* TO '$nodeUser'@'%'");

/**
 * Binds the application's PDODB to a connection.
 *
 * @param \PDO   $link     The connection.
 * @param string $database Its database.
 *
 * @return void
 */
$bind = static function (\PDO $link, $database) {
    // The old PDODB closes the shared link when it goes, so set it twice.
    foreach ([1, 2] as $round) {
        FogTestHarness::setStatic('PDODB', '_link', $link);
        FogTestHarness::setStatic('PDODB', '_dbName', $database);
        if (1 === $round) {
            $db = new PDODB();
            FogTestHarness::setStatic('FOGBase', 'DB', $db);
            FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
        }
    }
};
$options = [
    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
    \PDO::ATTR_EMULATE_PREPARES => false,
    \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
];
$flags = static function () use ($pdo) {
    return json_encode(
        [
            $pdo->query('SELECT `igaImageID`, `igaStorageGroupID`, `igaPrimary` FROM `imageGroupAssoc` ORDER BY 1, 2')->fetchAll(\PDO::FETCH_NUM),
            $pdo->query('SELECT `sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary` FROM `snapinGroupAssoc` ORDER BY 1, 2')->fetchAll(\PDO::FETCH_NUM),
        ]
    );
};
$before = $flags();

// 1. A storage node.
$bind(new PrimaryRoPdo($server . ';dbname=' . $nodeDb . ';charset=utf8', $nodeUser, $nodePass, $options), $nodeDb);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
$t->check('the test runs as a storage node', NodeWrites::active());
$passes = [Snapin::class => 1, Image::class => 2];
$nodes = [];
foreach ([1 => 1, 2 => 3] as $group => $master) {
    $nodes[$group] = (object)['id' => $master, 'name' => 'node' . $master, 'storagegroupID' => $group];
}
foreach ($passes as $class => $pass) {
    $kind = substr((string)strrchr($class, '\\'), 1);
    PrimaryRoPdo::takeWrites();
    $t->check(
        "$kind with no primary flag: the lowest group is the primary group on a node",
        [true, false] === [$class::getPrimaryGroup(1, 5), $class::getPrimaryGroup(2, 5)]
    );
    $t->check(
        "$kind with a primary flag: the flag wins on a node",
        [false, true] === [$class::getPrimaryGroup(1, 6), $class::getPrimaryGroup(2, 6)]
    );
    $t->check(
        "$kind in no group: the lowest group on a node",
        [true, false] === [$class::getPrimaryGroup(1, 7), $class::getPrimaryGroup(2, 7)]
    );
    $replicator = new PrimaryRoReplicator();
    $name = strtolower($kind);
    $want = [
        1 => [
            "$kind {$name}5: node 1 of group 1 to the masters of group 2",
            "$kind {$name}5: node 1 of group 1 to the nodes of group 1",
            "$kind {$name}6: node 1 of group 1 to the nodes of group 1",
        ],
        2 => [
            "$kind {$name}6: node 3 of group 2 to the masters of group 1",
            "$kind {$name}5: node 3 of group 2 to the nodes of group 2",
            "$kind {$name}6: node 3 of group 2 to the nodes of group 2",
        ],
    ];
    foreach ($nodes as $group => $Node) {
        $got = $replicator->pass($pass, $Node);
        $t->check("$kind pass of the group $group master copies: " . implode('; ', $got), $want[$group] === $got);
    }
    $writes = PrimaryRoPdo::takeWrites();
    $t->check(
        "$kind on a node: only reads are sent, got " . implode(' ## ', $writes),
        count($writes) < 1
    );
}
$t->check('nothing changed in the association rows', $before === $flags());

// 2. The main server sets the flag, as before.
NodeWrites::useForTest(null, false);
$bind(new PrimaryRoPdo($server . ';dbname=' . $mainDb . ';charset=utf8', $rootUser, $rootPass, $options), $mainDb);
foreach ($passes as $class => $pass) {
    $t->check(
        "$class: the lowest group is the primary group on the main server",
        [false, true] === [$class::getPrimaryGroup(2, 5), $class::getPrimaryGroup(1, 5)]
    );
}
$rows = json_decode($flags(), true);
$t->check(
    'the main server wrote the flag of the lowest group: ' . json_encode($rows),
    [[5, 1, 1], [5, 2, 0]] == array_slice($rows[0], 0, 2) && [[5, 1, 1], [5, 2, 0]] == array_slice($rows[1], 0, 2)
);

$t->finish();
