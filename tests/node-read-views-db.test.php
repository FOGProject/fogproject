<?php
/**
 * A storage node reads the database through secret-free views (#2998, ADR 0063).
 *
 * Builds the schema in a scratch database, makes the views with
 * NodeReadSchema::rebuild(), and makes a scratch user that holds SELECT on the
 * node database `<db>_node` and nothing else. The application's own PDODB is
 * bound to that user, as a storage node's config binds it. Then it runs the
 * read paths of the node (the replication list of a group master, the ORM reads
 * of the multicast, verify and scheduler passes, BootFileMirror, content.php for
 * a node pull and a snapin, the status page signature check) and requires:
 *  - no read fails with 1142, 1143 or 1146;
 *  - ngmPass and every masked column come back as '';
 *  - the users table and the main database are denied;
 *  - no setting outside the allowlist is visible;
 *  - a node pull signed with the puller key passes, a pull signed with another
 *    node's key and a pull with the shared secret do not;
 *  - a snapin token minted for node A is refused by node B;
 *  - the status page accepts the cached own key only.
 *
 * Needs FOG_TEST_DSN, and an account that may create databases, users and
 * grants. A run without it prints SKIP. FOG_TEST_SERIAL: it creates a user on
 * the server and names a per-run database and user with the process id.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13306' FOG_TEST_USER=root \
 *        php tests/node-read-views-db.test.php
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

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node read views: FOG_TEST_DSN not set\n";
    exit(0);
}

$tmp = (string)tempnam(sys_get_temp_dir(), 'fog-nodeviews-');
unlink($tmp);
mkdir($tmp . '/pki/node', 0700, true);
@mkdir($tmp . '/snapins', 0700, true);
define('FOG_PKI_DIR', $tmp . '/pki');
// A storage node install connects as this user (FOGService::isStorageNodeInstall()).
define('DATABASE_USERNAME', 'fogstorage');

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Base\FOGBase;
use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;
use FOG\Net\ContentEndpoint;
use FOG\Net\NodeIdentity;
use FOG\Service\NodeCredsCache;

$pdo = nodeReportRigOpen('views');
// The fixture rows name the columns the test reads; the others take defaults.
$pdo->exec("SET SESSION sql_mode=''");
$t = new FogChecks();
$mainDb = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$nodeDb = NodeReadSchema::nodeDb($mainDb);
$serverDsn = rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$rootUser = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
$rootPass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
$admin = new \PDO($serverDsn, $rootUser, $rootPass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$nodeUser = 'fogn_' . getmypid();
$nodePass = 'np' . getmypid();
$creator = getmypid();
register_shutdown_function(static function () use ($admin, $nodeDb, $nodeUser, $creator, $tmp) {
    if (getmypid() === $creator) {
        $admin->exec("DROP DATABASE IF EXISTS `$nodeDb`");
        $admin->exec("DROP USER IF EXISTS '$nodeUser'@'%'");
        // Removes the temporary tree, directories included.
        $sweep = static function (string $dir) use (&$sweep): void {
            foreach ((array)scandir($dir) as $name) {
                if ('.' === $name || '..' === $name) {
                    continue;
                }
                is_dir($dir . '/' . $name) && !is_link($dir . '/' . $name)
                    ? $sweep($dir . '/' . $name)
                    : @unlink($dir . '/' . $name);
            }
            @rmdir($dir);
        };
        $sweep($tmp);
    }
});

// Rows: group 1 (master node 1, node 2), group 2 (master node 3). Secrets
// everywhere, so a view that leaks one shows.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,"
    . " `ngmRootPath`, `ngmFTPPath`, `ngmSnapinPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmKey`) VALUES"
    . " (1, 'n1', 1, '1', '1', '/images', '/images', '" . $tmp . "/snapins', '127.0.0.1', 'u1', 'ngmpass-1', 'ngmkey-1'),"
    . " (2, 'n2', 1, '0', '1', '/images', '/images', '" . $tmp . "/snapins', '127.0.0.2', 'u2', 'ngmpass-2', 'ngmkey-2'),"
    . " (3, 'n3', 2, '1', '1', '/images', '/images', '" . $tmp . "/snapins', '10.9.0.3', 'u3', 'ngmpass-3', 'ngmkey-3')"
);
nodeReportRigImage($pdo, 10);
$pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1), (10, 2, 0)");
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostADPass`, `hostProductKey`, `hostPubKey`, `hostSecToken`)"
    . " VALUES (1, 'h1', 'adpass', 'prodkey', 'pubkey', 'sectoken')"
);
$pdo->exec(
    "INSERT INTO `users` (`uID`, `uName`, `uPass`) VALUES (1, 'admin', 'hash-of-the-admin-password')"
);
$settings = [
    'FOG_WEB_HOST' => '10.0.0.9', 'FOG_STORAGENODE_MYSQLUSER' => 'fogstorage',
    'FOG_STORAGENODE_MYSQLPASS' => 'shared-storage-password', 'FOG_NODE_API_KEY' => 'node-api-key',
    'FOG_AGENT_CONTENT_SECRET' => 'content-root-secret', 'FOG_TFTP_FTP_PASSWORD' => 'tftp-pass',
    'FOG_API_TOKEN_SALT' => 'salt', 'MULTICASTSLEEPTIME' => '10',
];
foreach ($settings as $k => $v) {
    $pdo->prepare("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)")->execute([$k, $v]);
}
$pdo->exec(
    "INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sArgs`, `sRunWithArgs`)"
    . " VALUES (5, 's5', 'a.bin', '/pass=hunter2', '-key=abc')"
);
$pdo->exec("INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`) VALUES (5, 1)");
$pdo->exec("INSERT INTO `snapinJobs` (`sjID`, `sjHostID`) VALUES (1, 1)");
$pdo->exec("INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stSnapinID`, `stState`) VALUES (7, 1, 5, 0)");
file_put_contents($tmp . '/snapins/a.bin', 'snapin-bytes');

// Keys: node 1 and node 2 enroll their own keys.
list($file1, $pem1, $fp1) = nodeReportRigKey($tmp . '/pki/node', 'identity.key');
list($file2, $pem2, $fp2) = nodeReportRigKey($tmp, 'other.key');
NodeIdentity::enroll([1], $pem1);
NodeIdentity::enroll([2], $pem2);

// 0. An external database whose account may not create the node database,
// and none there yet: the deploy skips the views, it does not fail.
$extUser = 'fogx_' . getmypid();
$admin->exec("DROP USER IF EXISTS '$extUser'@'%'");
$admin->exec("CREATE USER '$extUser'@'%' IDENTIFIED BY '$nodePass'");
$admin->exec("GRANT ALL ON `$mainDb`.* TO '$extUser'@'%'");
try {
    $ext = new \PDO(
        $serverDsn . ';dbname=' . $mainDb,
        $extUser,
        $nodePass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $t->check(
        'external database, no CREATE right, no node database: skipped, not failed',
        true === NodeReadSchema::rebuildQuietly($ext) && NodeReadSchema::skipped()
            && '' !== NodeReadSchema::lastError()
    );
    $ext = null;
} finally {
    $admin->exec("DROP USER IF EXISTS '$extUser'@'%'");
}

// 1. The views.
$made = NodeReadSchema::rebuild($pdo, $mainDb);
$t->check('a rebuild that worked is not a skip', true === NodeReadSchema::rebuildQuietly($pdo) && !NodeReadSchema::skipped());
$t->check('rebuild made the views', $made >= 30);
$t->check('rebuild is safe to run again', NodeReadSchema::rebuild($pdo, $mainDb) === $made);
$admin->exec("DROP USER IF EXISTS '$nodeUser'@'%'");
$admin->exec("CREATE USER '$nodeUser'@'%' IDENTIFIED BY '$nodePass'");
$admin->exec("GRANT SELECT ON `$nodeDb`.* TO '$nodeUser'@'%'");

$node = new \PDO(
    $serverDsn . ';dbname=' . $nodeDb . ';charset=utf8',
    $nodeUser,
    $nodePass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
    ]
);
// The script of a password-protected menu item is gated content: the node
// view hides it; an unprotected item's script stays readable.
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeParams`) VALUES"
    . " (901, 'fog.gated', 'g', 'secret-gated-script'), (902, 'fog.open', 'o', 'open-script')"
);
// A submenu item two levels below the protected item is gated as well.
$pdo->exec(
    "INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeParams`, `pxeParentID`) VALUES"
    . " (903, 'fog.child', 'c', 'child-script', 901), (904, 'fog.grandchild', 'gc', 'grandchild-script', 903)"
);
$pdo->exec("INSERT INTO `pxeMenuPasswords` (`pmpMenuID`, `pmpHash`) VALUES (901, 'hash-901')");
$scripts = [];
foreach ($node->query('SELECT `pxeID`, `pxeParams` FROM `pxeMenu` WHERE `pxeID` IN (901, 902, 903, 904)')->fetchAll() as $r) {
    $scripts[(int)$r['pxeID']] = (string)$r['pxeParams'];
}
$t->check('a protected menu item script is empty in the node view', '' === ($scripts[901] ?? 'missing'));
$t->check('an item inside a protected submenu has an empty script in the node view', '' === ($scripts[903] ?? 'missing') && '' === ($scripts[904] ?? 'missing'));
$t->check('an unprotected menu item script is readable in the node view', 'open-script' === ($scripts[902] ?? 'missing'));
$denied = function (string $sql) use ($node): bool {
    try {
        $node->query($sql)->fetchAll();
        return false;
    } catch (\PDOException $e) {
        return in_array((int)($e->errorInfo[1] ?? 0), [1142, 1143, 1044, 1146], true);
    }
};
$t->check('the node account is denied the main database', $denied("SELECT * FROM `$mainDb`.`nfsGroupMembers`"));
$t->check('the node account is denied the users table', $denied('SELECT * FROM `users`'));
$t->check('the node account is denied the user view in the main database', $denied("SELECT * FROM `$mainDb`.`users`"));
$t->check('the node account cannot write a view', $denied("UPDATE `nfsGroupMembers` SET `ngmPass` = 'x'"));
$grants = implode("\n", $node->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(\PDO::FETCH_COLUMN));
$t->check('the node account holds SELECT on the node database only', 1 === preg_match('/GRANT SELECT ON `' . preg_quote($nodeDb, '/') . '`\.\*/', $grants)
    && false === strpos($grants, '`' . $mainDb . '`'));

// 2. The masks.
$row = $node->query('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetch(\PDO::FETCH_ASSOC);
$t->check('ngmPass is empty in the view', '' === $row['ngmPass']);
$t->check('ngmKey is empty in the view', '' === $row['ngmKey']);
$t->check('the other columns of the node record are there', 'n1' === $row['ngmMemberName'] && '127.0.0.1' === $row['ngmHostname']);
$h = $node->query('SELECT * FROM `hosts` WHERE `hostID` = 1')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the host secrets are empty in the view',
    '' === $h['hostADPass'] && '' === $h['hostProductKey'] && '' === $h['hostPubKey'] && '' === $h['hostSecToken']
);
$t->check('the host name is there', 'h1' === $h['hostName']);
// Which folders are attached to one image store (#4248), without the IDs.
$pdo->exec("INSERT INTO `imageStores` (`istID`, `istName`, `istStoreID`, `istCreatedTime`) VALUES (1, '', REPEAT('a', 32), NOW())");
// The main server writes it, and this process is a storage node.
\FOG\Service\NodeWrites::useForTest(null, false);
foreach ([1, 2] as $id) {
    \FOG\Util\StorePlaces::store($id, '/images', str_repeat('a', 32));
}
\FOG\Service\NodeWrites::useForTest();
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = 1');
$place = $node->query('SELECT * FROM `imageStorePlaces` WHERE `ispNodeID` = 1')->fetchAll(\PDO::FETCH_ASSOC)[0] ?? [];
$t->check('a node reads the folder of a store and its attachment', '/images' === ($place['ispPath'] ?? '') && 1 === (int)$place['ispAttachedStoreID']);
$t->check('the ID of the store is empty in the view', '' === ($place['ispStoreID'] ?? null));
$t->check('the view has every column of the table', array_keys($place) === $pdo->query('SHOW COLUMNS FROM `imageStorePlaces`')->fetchAll(\PDO::FETCH_COLUMN));
$t->check('the node account is denied the stores', $denied('SELECT * FROM `imageStores`'));
$sn = $node->query('SELECT * FROM `snapins` WHERE `sID` = 5')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the snapin arguments an admin typed are empty in the view, the name is there',
    '' === $sn['sArgs'] && '' === $sn['sRunWithArgs'] && 's5' === $sn['sName']
);
$keys = $node->query('SELECT `settingKey` FROM `globalSettings`')->fetchAll(\PDO::FETCH_COLUMN);
$t->check('the settings view shows the allowlisted key', in_array('FOG_WEB_HOST', $keys, true) && in_array('MULTICASTSLEEPTIME', $keys, true));
foreach (['FOG_STORAGENODE_MYSQLPASS', 'FOG_NODE_API_KEY', 'FOG_AGENT_CONTENT_SECRET', 'FOG_TFTP_FTP_PASSWORD', 'FOG_API_TOKEN_SALT'] as $k) {
    $t->check("the settings view hides $k", !in_array($k, $keys, true));
}
// A condition of the caller can run on a row before the WHERE of the view
// drops it. So a hidden row holds NULL in every column. First, a condition
// that collects each value it is given. IFNULL keeps the list when it meets a
// NULL.
$collect = static function (string $column) use ($node): string {
    $node->exec("SET @seen = ''");
    $node->query("SELECT COUNT(*) FROM `globalSettings` WHERE (@seen := CONCAT(@seen, ',', IFNULL(`$column`, ''))) IS NULL")->fetchAll();
    return ',' . $node->query('SELECT @seen')->fetchAll(\PDO::FETCH_COLUMN)[0] . ',';
};
// Then a question: the subquery gives error 1242 only when the condition
// holds for some row.
$holds = static function (string $condition) use ($node): bool {
    try {
        $node->query('SELECT 1 FROM `globalSettings` WHERE IF(' . $condition . ', (SELECT 1 UNION SELECT 2), 1) = 5')->fetchAll();
        return false;
    } catch (\PDOException $e) {
        if (1242 !== (int)($e->errorInfo[1] ?? 0)) {
            throw $e;
        }
        return true;
    }
};
$t->check('the condition collects a listed setting', false !== strpos($collect('settingValue'), ',10.0.0.9,'));
$t->check('the question finds a listed setting', $holds("`settingValue` = '10.0.0.9'"));
$hidden = array_filter(
    $pdo->query('SELECT * FROM `globalSettings`')->fetchAll(\PDO::FETCH_ASSOC),
    static function ($r) {
        return !in_array($r['settingKey'], NodeReadSchema::SETTINGS, true);
    }
);
$t->check('there are hidden settings to ask about', count($hidden) >= 5);
foreach (['settingID', 'settingKey', 'settingValue'] as $column) {
    $got = $collect($column);
    foreach ($hidden as $r) {
        $t->check(
            "a condition collects no $column of {$r['settingKey']}",
            false === strpos($got, ',' . $r[$column] . ',')
        );
        $t->check(
            "a condition does not find the $column of {$r['settingKey']}",
            !$holds("`$column` = " . $pdo->quote((string)$r[$column]))
        );
    }
}
// The server version decides which condition runs first, so the definition is
// checked too: each column has the filter of the WHERE.
$definition = (string)$pdo->query("SHOW CREATE VIEW `$nodeDb`.`globalSettings`")->fetch(\PDO::FETCH_ASSOC)['Create View'];
foreach ($pdo->query('SHOW COLUMNS FROM `globalSettings`')->fetchAll(\PDO::FETCH_COLUMN) as $column) {
    $t->check(
        "the settings view filters in the column $column",
        1 === preg_match(
            '/\bif\(+[^()]*`settingKey` in \([^()]*\)+,\s*[^(),]*`' . $column . '`,\s*NULL\) AS `' . $column . '`/i',
            $definition
        )
    );
}
$t->check('the settings view keeps its WHERE', 1 === preg_match('/ where \(*[^()]*`settingKey` in \(/i', $definition));
// Every listed setting reads as it does on the main server, value and type.
$add = $pdo->prepare(
    'INSERT IGNORE INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
    . " VALUES (?, 'about ü', ?, 'added-by-test')"
);
foreach (NodeReadSchema::SETTINGS as $n => $k) {
    // One value is longer than a text column holds, some are empty.
    $add->execute([$k, 0 === $n % 7 ? '' : (1 === $n ? str_repeat('ü', 70000) : "line $n\nü 'q' \"q\"")]);
}
$listed = array_values(array_filter(
    $pdo->query('SELECT * FROM `globalSettings` ORDER BY `settingID`')->fetchAll(\PDO::FETCH_ASSOC),
    static function ($r) {
        return in_array($r['settingKey'], NodeReadSchema::SETTINGS, true);
    }
));
$t->check('every listed setting has a row', count(array_unique(NodeReadSchema::SETTINGS)) === count($listed));
$t->check(
    'each listed setting reads with its value and type',
    $listed === $node->query('SELECT * FROM `globalSettings` ORDER BY `settingID`')->fetchAll(\PDO::FETCH_ASSOC)
);
$types = static function (string $db) use ($pdo): array {
    $st = $pdo->prepare(
        'SELECT `COLUMN_NAME`, `DATA_TYPE`, `COLLATION_NAME` FROM information_schema.COLUMNS'
        . " WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = 'globalSettings' ORDER BY `ORDINAL_POSITION`"
    );
    $st->execute([$db]);
    // MySQL gives an IF() of an int column the type bigint. PDO returns an
    // int for both.
    return array_map(
        static function ($r) {
            return [$r[0], 'bigint' === strtolower($r[1]) ? 'int' : strtolower($r[1]), $r[2]];
        },
        $st->fetchAll(\PDO::FETCH_NUM)
    );
};
$t->check(
    'the settings view has the column types of the table (' . json_encode($types($nodeDb)) . ')',
    $types($mainDb) === $types($nodeDb)
);
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingCategory` = 'added-by-test'");
$t->check('the token hash column of a task stays readable (content.php needs it)', in_array(
    'taskReadTokenHash',
    $node->query("SHOW COLUMNS FROM `tasks`")->fetchAll(\PDO::FETCH_COLUMN),
    true
));

// A column a later schema step adds appears in its view, with no edit.
$pdo->exec('ALTER TABLE `images` ADD COLUMN `imageNewCol` int(11) NOT NULL DEFAULT 4');
$pdo->exec('ALTER TABLE `nfsGroupMembers` ADD COLUMN `ngmNewSecretKey` varchar(10) NOT NULL DEFAULT \'abc\'');
NodeReadSchema::rebuild($pdo, $mainDb);
$cols = $node->query('SELECT * FROM `images` LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
$t->check('a new column appears in its view after rebuild', isset($cols['imageNewCol']));
$new = $node->query('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = 1')->fetch(\PDO::FETCH_ASSOC);
$t->check('a new column that looks secret is masked by the pattern', isset($new['ngmNewSecretKey']) && '' === $new['ngmNewSecretKey']);

// 3. The application's PDODB, bound to the node account.
$link = new \ReflectionProperty(PDODB::class, '_link');
$name = new \ReflectionProperty(PDODB::class, '_dbName');
if (PHP_VERSION_ID < 80100) {
    $link->setAccessible(true);
    $name->setAccessible(true);
}
$link->setValue(null, $node);
$name->setValue(null, $nodeDb);
$db = new PDODB();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
// LoadGlobals makes this in production. A node record is valid on a node now,
// so its online probe runs.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
// Replacing the old PDODB ran its destructor, which closes the shared link.
$link->setValue(null, $node);
$name->setValue(null, $nodeDb);
PDODB::$throwOnQueryError = true;

$probe = function (string $label, callable $f) use ($t) {
    try {
        $f();
        $t->check("read path: $label", true);
    } catch (\Throwable $e) {
        $t->check("read path: $label ($e)", false);
    }
};
$probe('storage node list of a group master', function () {
    $list = \FOG\Router\Route::getList('storagenode', ['isEnabled' => [1], 'storagegroupID' => 1]);
    if (count($list) < 1) {
        throw new \RuntimeException('no rows');
    }
});
$probe('storage node ids', function () {
    \FOG\Router\Route::getIds('storagenode', ['isEnabled' => 1, 'isMaster' => 1]);
});
$probe('storage node ip', function () {
    \FOG\Router\Route::getIds('storagenode', ['id' => 1], 'ip');
});
// Route::getItem() adds the "online" probe, a network call a scratch rig has no
// peer for; its database reads are getIds() and this list.
$probe('storage node row by id', function () {
    $rows = \FOG\Router\Route::getList('storagenode', ['id' => 1]);
    if (1 !== count($rows)) {
        throw new \RuntimeException('no node');
    }
});
$probe('storage node object', function () {
    new \FOG\Items\StorageNode(1);
});
$pdo->exec(
    "INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled)"
    . " VALUES (101, 2, '/extra-images', '/ftp-extra-images', 1)"
);
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (10, 2, 101)');
$t->check('a restricted site node reads its explicit image root and distinct alias',
    ['path' => '/extra-images', 'ftppath' => '/ftp-extra-images'] === \FOG\Util\StoragePaths::resolve(
        new \FOG\Items\Image(10),
        new \FOG\Items\StorageNode(2)
    ));
\FOG\Service\NodeWrites::useForTest(null, true);
$t->check('a storage node sees which folders are on one image store',
    \FOG\Util\StorePlaces::isAttachedTogether(1, '/images', 2, '/images')
    && !\FOG\Util\StorePlaces::isAttachedTogether(1, '/images', 3, '/images'));
\FOG\Service\NodeWrites::useForTest();
$t->check('the restricted account refuses the legacy pull root only on the assigned node',
    \FOG\Util\StoragePaths::usesLegacyImageRoot(10, 1)
    && !\FOG\Util\StoragePaths::usesLegacyImageRoot(10, 2));
$pdo->exec('UPDATE imageOnNode SET ionMoving = 1 WHERE ionImageID = 10 AND ionNodeID = 2');
try {
    \FOG\Util\StoragePaths::resolve(new \FOG\Items\Image(10), new \FOG\Items\StorageNode(2));
    $t->check('a restricted site node refuses a moving image', false);
} catch (\RuntimeException $error) {
    $t->check('a restricted site node refuses a moving image', strpos($error->getMessage(), 'being moved') !== false);
}
$probe('storage group', function () {
    \FOG\Router\Route::getList('storagegroup', []);
    $group = new \FOG\Items\StorageGroup(1);
    $enabled = $group->get('enablednodes');
    unset($enabled);
});
foreach (['image', 'snapin', 'syncpath', 'host', 'task', 'tasktype', 'scheduledtask', 'powermanagement', 'multicastsession'] as $class) {
    $probe("route list $class", function () use ($class) {
        \FOG\Router\Route::getList($class, []);
    });
}
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msImage`, `msState`) VALUES (1, 'mc', 10, 0)");
$pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskImageID`, `taskNFSMemberID`, `taskStateID`) VALUES (1, 't', 1, 10, 1, 1)");
$pdo->exec("UPDATE `tasks` SET `taskFirmwareVerification` = 'main server evidence' WHERE `taskID` = 1");
$t->check('the node task view masks the private firmware observation', '' === $node->query(
    'SELECT `taskFirmwareVerification` FROM `tasks` WHERE `taskID` = 1'
)->fetchColumn());
$pdo->exec("INSERT INTO `multicastSessionsAssoc` (`msaID`, `msID`, `tID`) VALUES (1, 1, 1)");
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES (1, 'Queued')");
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`) VALUES (1, 'Deploy')");
$probe('multicast session, task and host objects', function () {
    (new \FOG\Items\MulticastSession(1))->get('sendernode');
    (new \FOG\Items\Task(1))->get('hostID');
    (new \FOG\Items\Host(1))->get('name');
    \FOG\Router\Route::getIds('task', ['stateID' => [1]]);
    \FOG\Router\Route::getIds('multicastsession', ['stateID' => [0, 1]]);
});
$probe('verification summaries', function () {
    (new \FOG\Managers\ImageVerificationManager())->nodeSummaries([1], [10]);
});
$probe('image and snapin items with their group links', function () {
    (new \FOG\Items\Image(10))->get('storagegroups');
    (new \FOG\Items\Snapin(5))->get('storagegroups');
});
$probe('group master row and pull eligibility', function () {
    // Called by name: other tests declare stub StorageNode classes in this
    // namespace, and phpstan's tests pass sees those, not the real class.
    $node = \FOG\Items\StorageNode::class;
    call_user_func([$node, 'groupMasterRow'], 1, [\FOG\Net\ContentToken::class, 'rows']);
    call_user_func([$node, 'pullEligible'], 2, 10, [\FOG\Net\ContentToken::class, 'rows']);
});
$probe('verification rows and settings', function () {
    $m = new \FOG\Managers\ImageVerificationManager();
    $m->currentRow(10, 1);
    $m->requestedImageIDs(1, 3600);
    $m->anyRequested(3600);
    \FOG\Util\ImageIntegrity::rows(10);
    \FOG\Service\ImageVerify::currentGeneration(10);
    FOGBase::getSetting('IMAGEVERIFYGLOBALENABLED');
    FOGBase::getSetting('FOG_STORAGENODE_MYSQLUSER');
});
$probe('BootFileMirror reads', function () {
    $io = (new \ReflectionMethod(\FOG\Service\BootFileMirror::class, '_io'));
    if (PHP_VERSION_ID < 80100) {
        $io->setAccessible(true);
    }
    $seams = $io->invoke(null);
    $seams['wanted']([1]);
    $seams['localNodes']();
});
$probe('the node views the status pages and content.php boot through', function () {
    FOGBase::getSetting('FOG_WEB_ROOT');
    FOGBase::getSetting('FOG_DEFAULT_LOCALE');
});

// 3b. Recently Deleted (#3523): the archive sweep reads the saved copies of
// deleted images, and the replicator where the files of deleted images and
// snapins are (#3834). A node sees those rows only, and of the copy of an image
// the archive rows, the image ID and the image path only.
$save = $pdo->prepare(
    'INSERT INTO `deletedObjects` (`doID`, `doType`, `doObjectID`, `doName`, `doSnapshot`, `doDeletedBy`, `doDeletedAt`,'
    . " `doFilePath`, `doFileGroups`) VALUES (?, ?, ?, 'canary-name', ?, 77, '2026-01-02 03:04:05', 'bin/files', '[2]')"
);
$archived = [
    ['iaID' => 1, 'iaImageID' => 40, 'iaGeneration' => 1, 'iaNodeID' => 1, 'iaState' => 'archived', 'iaPendingPath' => ''],
    ['iaID' => 2, 'iaImageID' => 40, 'iaGeneration' => 2, 'iaNodeID' => 1, 'iaState' => 'pending', 'iaPendingPath' => 'pending/ü "q"-2'],
    ['iaID' => 3, 'iaImageID' => 40, 'iaGeneration' => 3, 'iaNodeID' => 1, 'iaState' => 'deleting', 'iaPendingPath' => ''],
    ['iaID' => 4, 'iaImageID' => 40, 'iaGeneration' => 4, 'iaNodeID' => 2, 'iaState' => 'archived', 'iaPendingPath' => ''],
];
$copy = static function (int $id, array $tables): string {
    return (string)json_encode([
        'version' => 1,
        'root' => ['table' => 'images', 'row' => [
            'imageID' => $id, 'imageName' => 'canary-image', 'imagePath' => 'bin/ü' . $id, 'imageCreateBy' => 'canary-person'
        ]],
        'tables' => $tables + ['contentTransfers' => [['ctTokenHash' => 'canary-hash']]],
        'affected' => [['table' => 'hosts', 'rows' => [['id' => 1]]]],
        'extra' => ['plugin' => ['secret' => 'canary-extra', 'imageArchive' => 'canary-nested']]
    ]);
};
$save->execute([1, 'image', 40, $copy(40, ['imageArchive' => $archived])]);
$save->execute([2, 'image', 41, $copy(41, [])]);
$save->execute([3, 'image', 42, $copy(42, ['imageArchive' => null])]);
$save->execute([4, 'snapin', 43, $copy(43, ['imageArchive' => $archived])]);
foreach (['host', 'user', 'setting', 'storagenode', 'IMAGE', 'image ', 'SNAPIN', 'snapin '] as $n => $type) {
    $save->execute([10 + $n, $type, 40, $copy(40, ['imageArchive' => $archived])]);
}
$binned = [];
try {
    foreach ($node->query('SELECT * FROM `deletedObjects` ORDER BY `doID`')->fetchAll(\PDO::FETCH_ASSOC) as $r) {
        $binned[(int)$r['doID']] = $r;
    }
} catch (\PDOException $e) {
    $t->check('a node reads deletedObjects (' . $e->getMessage() . ')', false);
}
$t->check('a node sees the deleted images and snapins, and no row of another type', [1, 2, 3, 4] === array_keys($binned));
$t->check(
    'the view has every column of deletedObjects, in order, and the marker of its places (#3834)',
    array_merge($pdo->query('SHOW COLUMNS FROM `deletedObjects`')->fetchAll(\PDO::FETCH_COLUMN), ['doNodePlaces'])
        === array_keys($binned[1] ?? [])
);
$t->check(
    'the names and the accounts of the entries are not readable',
    [''] === array_values(array_unique(array_column($binned, 'doName')))
        && [null] === array_values(array_unique(array_column($binned, 'doDeletedBy')))
);
// Without the groups, a node takes the lowest group for an old entry, and its
// replicator replaces the files.
$t->check(
    'the place of the files is readable (#3834)',
    ['bin/files'] === array_values(array_unique(array_column($binned, 'doFilePath')))
        && ['[2]'] === array_values(array_unique(array_column($binned, 'doFileGroups')))
);
$t->check('nothing of the saved copy of a snapin is readable', '' === ($binned[4]['doSnapshot'] ?? null));
$t->check('nothing else of a saved copy is readable', $binned && false === strpos(serialize($binned), 'canary'));
$t->check(
    'a saved copy holds the image ID, the image path and the archive rows',
    ['root' => ['row' => ['imageID' => 40, 'imagePath' => 'bin/ü40']], 'tables' => ['imageArchive' => $archived]]
        == json_decode((string)($binned[1]['doSnapshot'] ?? ''), true)
);
$t->check(
    'no column of imageArchive is masked, so the saved rows show no more than its view',
    [] === array_filter(
        $pdo->query('SHOW COLUMNS FROM `imageArchive`')->fetchAll(\PDO::FETCH_COLUMN),
        static function ($column) {
            return NodeReadSchema::masked('imageArchive', (string)$column);
        }
    )
);
// A condition of the caller must not see a hidden row either. The subquery
// gives error 1242 only when the condition holds for some row.
$seen = static function (string $condition) use ($node): bool {
    try {
        $node->query('SELECT 1 FROM `deletedObjects` WHERE IF(' . $condition . ', (SELECT 1 UNION SELECT 2), 1)')->fetchAll();
        return false;
    } catch (\PDOException $e) {
        if (1242 !== (int)($e->errorInfo[1] ?? 0)) {
            throw $e;
        }
        return true;
    }
};
$hidden = $pdo->query("SELECT * FROM `deletedObjects` WHERE BINARY `doType` NOT IN ('image', 'snapin')")->fetchAll(\PDO::FETCH_ASSOC);
$t->check('there are hidden rows to ask about', count($hidden) > 0);
foreach ($hidden as $r) {
    $t->check(
        'a condition does not find the hidden row ' . $r['doID'] . ' (' . $r['doType'] . ')',
        !$seen('BINARY `doType` = ' . $pdo->quote((string)$r['doType']))
        && !$seen('`doID` = ' . (int)$r['doID'] . ' AND `doObjectID` = ' . (int)$r['doObjectID'])
        && !$seen('`doID` = ' . (int)$r['doID'] . ' AND `doDeletedAt` IS NOT NULL')
        && !$seen('`doID` = ' . (int)$r['doID'] . ' AND `doSnapshot` IS NOT NULL')
    );
}
$t->check('the same question finds an image row', $seen("BINARY `doType` = 'image'"));
// The sweep's own read, on the node connection.
$binnedKeep = static function (): array {
    try {
        return (new \FOG\Managers\ImageArchiveManager())->binnedKeep([1]);
    } catch (\Throwable $e) {
        return ['error' => get_class($e) . ': ' . $e->getMessage()];
    }
};
$kept = $binnedKeep();
$t->check(
    'binnedKeep() works on a node, and a copy with no archive rows adds none (' . json_encode($kept) . ')',
    ['keep' => ['40/1', '40/2'], 'pending' => ['pending/ü "q"-2']] === $kept
);
// The questions of the replicator before it writes to a node (#3834), on the
// node connection. The files are in group 2 only.
$atNode = static function (int $group) use ($tmp): array {
    // Every loopback address is this server, so node 3 has another one.
    $ip = 1 === $group ? '127.0.0.1' : '10.9.0.3';
    // Called by name, as above.
    $at = (object)['id' => 1 === $group ? 1 : 3, 'storagegroupID' => $group, 'ip' => $ip, 'ftppath' => '/images'];
    $refusal = call_user_func([\FOG\Items\Image::class, 'copyRefusal'], $at, '/images', 'bin/files', 10, []);
    try {
        $snapin = call_user_func([\FOG\Items\RecycleBin::class, 'itemNeedingAt'], 'snapin', 'bin/files', $group, $ip, $tmp . '/snapins');
    } catch (\RuntimeException $e) {
        $snapin = $e->getCode();
    }
    return [null === $refusal ? '' : $refusal, $snapin];
};
$t->check(
    'on a storage node, the folder and the file of a deleted item are refused in its group (' . json_encode($atNode(2)) . ')',
    'deleted' === $atNode(2)[0] && ['id' => 43, 'name' => ''] === $atNode(2)[1]
);
$t->check('and nowhere else (' . json_encode($atNode(1)) . ')', ['', null] === $atNode(1));
// The views of an older main server: no snapin, and no place of the files. A
// read of them says that nothing needs the files, so FOG must not take it.
// With no entry at all it still cannot know, so it refuses too.
$oldView = 'CREATE OR REPLACE SQL SECURITY DEFINER VIEW `' . $nodeDb . '`.`deletedObjects` AS SELECT `doID`, `doType`, `doObjectID`,'
    . " '' AS `doName`, `doDeletedAt`, `doSnapshot`, '' AS `doFilePath`, '' AS `doFileGroups` FROM `$mainDb`.`deletedObjects` WHERE `doType` = ";
foreach (['with entries' => "'image'", 'with no entry' => "'none'"] as $what => $type) {
    $pdo->exec($oldView . $type);
    $got = $atNode(1);
    $t->check(
        "the view of an older main server, $what: an image and a snapin are refused (" . json_encode($got) . ')',
        ['views', \FOG\Items\RecycleBin::OLD_VIEWS] === $got
    );
    // The database user can have any name. Then FOG does not take the machine
    // for a storage node, but the connection still reads the views.
    \FOG\Service\NodeWrites::useForTest(null, false);
    $got = $atNode(1);
    \FOG\Service\NodeWrites::useForTest();
    $t->check(
        "and so for a database user of another name, $what (" . json_encode($got) . ')',
        ['views', \FOG\Items\RecycleBin::OLD_VIEWS] === $got
    );
}
$pdo->exec("DROP VIEW `$nodeDb`.`deletedObjects`");
$t->check('and so with no view at all', ['views', \FOG\Items\RecycleBin::OLD_VIEWS] === $atNode(1));
$t->check(
    'the text says what to do',
    false !== strpos((string)\FOG\Items\Image::refusalText('views', 'x'), 'Update the main FOG server first. If it is up to date, run its installer again.')
);
// With no node database, PDODB reads the main one, with the right that an
// older main server gave. It holds the table itself, so the node still knows.
$admin->exec("GRANT SELECT ON `$mainDb`.* TO '$nodeUser'@'%'");
$db->link()->exec("USE `$mainDb`");
$t->check(
    'a node that reads the main database still copies, and still refuses (' . json_encode([$atNode(1), $atNode(2)]) . ')',
    ['', null] === $atNode(1) && 'deleted' === $atNode(2)[0] && 43 === ($atNode(2)[1]['id'] ?? 0)
);
// A main database can have a name like that of a node database.
$likeNode = $mainDb . '_x_node';
$admin->exec("CREATE DATABASE `$likeNode`");
$admin->exec("CREATE TABLE `$likeNode`.`deletedObjects` LIKE `$mainDb`.`deletedObjects`");
$admin->exec("GRANT SELECT ON `$likeNode`.* TO '$nodeUser'@'%'");
$db->link()->exec("USE `$likeNode`");
$got = [];
foreach (['a table', 'a view'] as $what) {
    try {
        $got[$what] = call_user_func([\FOG\Items\RecycleBin::class, 'itemNeedingAt'], 'snapin', 'bin/files', 1, '127.0.0.1', $tmp . '/snapins');
    } catch (\RuntimeException $e) {
        $got[$what] = $e->getCode();
    }
    $admin->exec("DROP TABLE IF EXISTS `$likeNode`.`deletedObjects`");
    $admin->exec(str_replace("`$nodeDb`.", "`$likeNode`.", $oldView) . "'none'");
}
$admin->exec("DROP DATABASE `$likeNode`");
$t->check(
    'a table in a database with such a name is read, and a view is not (' . json_encode($got) . ')',
    ['a table' => null, 'a view' => \FOG\Items\RecycleBin::OLD_VIEWS] === $got
);
$db->link()->exec("USE `$nodeDb`");
$admin->exec("REVOKE SELECT ON `$mainDb`.* FROM '$nodeUser'@'%'");
NodeReadSchema::rebuild($pdo, $mainDb);
$t->check('a rebuild ends it', ['', null] === $atNode(1) && 'deleted' === $atNode(2)[0]);
$onMain = [];
foreach ($pdo->query("SELECT `doSnapshot` FROM `deletedObjects` WHERE BINARY `doType` = 'image' ORDER BY `doID`")->fetchAll() as $r) {
    $onMain[] = json_decode((string)$r['doSnapshot'], true)['tables']['imageArchive'] ?? [];
}
$t->check('the main server holds the same archive rows', [$archived, [], []] === $onMain);
// A copy that cannot be read stops the sweep, with or without the word that
// binnedKeep() looks for.
foreach (['{"tables":{"imageArchive":[', 'cut short', '', '"text"', '[1]', 'null'] as $bad) {
    $pdo->exec('DELETE FROM `deletedObjects` WHERE `doID` = 20');
    $save->execute([20, 'image', 43, $bad]);
    $kept = $binnedKeep();
    $t->check(
        'an unreadable copy stops the sweep: ' . json_encode($bad) . ' (' . json_encode($kept) . ')',
        0 === strpos((string)($kept['error'] ?? ''), 'RuntimeException')
    );
}
$pdo->exec('DELETE FROM `deletedObjects`');

// 4. A setting that is not on the allowlist is not readable.
$t->check('a held setting reads as absent', null === FOGBase::getSetting('FOG_STORAGENODE_MYSQLPASS'));
$t->check('the root content secret reads as absent', null === FOGBase::getSetting('FOG_AGENT_CONTENT_SECRET'));
$t->check('the global signing key reads as absent', null === FOGBase::getSetting('FOG_NODE_API_KEY'));
$t->check('an allowlisted setting reads', '10.0.0.9' === FOGBase::getSetting('FOG_WEB_HOST'));

// 4b. An update that changes only the list: the view of the older release does
// not hold the switch of the replicator, and rebuildQuietly(), which every
// installer run calls, shows it with no schema step and no new grant.
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('SYNCREPLICATORGLOBALENABLED', '1')");
$pdo->exec(
    "CREATE OR REPLACE SQL SECURITY DEFINER VIEW `$nodeDb`.`globalSettings` AS SELECT * FROM `$mainDb`.`globalSettings`"
    . " WHERE `settingKey` IN ('FOG_WEB_HOST')"
);
$switch = static function () use ($node) {
    $st = $node->query("SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'SYNCREPLICATORGLOBALENABLED'");
    $value = $st->fetchColumn();
    $st->closeCursor();
    return $value;
};
$before = $switch();
$rebuilt = NodeReadSchema::rebuildQuietly($pdo);
$t->check(
    'the rebuild shows a setting that the older view did not hold',
    false === $before && true === $rebuilt && '1' === $switch()
);

// 5. content.php: a node pull signed with the puller key.
$now = time();
$pull = function (string $sigFile, ?string $mac, string $id = '2', bool $mainServer = false) use ($now) {
    $q = ['op' => 'manifest', 'imageid' => '10', 'nodeid' => '1', 'path' => ''];
    $time = (string)$now;
    $peer = ['id' => $id, 'time' => $time, 'addr' => '127.0.0.2'];
    $text = ContentEndpoint::nodeText('manifest', '10', '1', '', $id, $time);
    $sig = NodeIdentity::signText($sigFile, $text);
    if (null !== $sig) {
        $peer['sig'] = $sig;
    }
    if (null !== $mac) {
        $peer['mac'] = $mac;
    }
    $io = ['now' => function () use ($now) {
        return $now;
    }];
    if ($mainServer) {
        // The main server holds the shared secret; a node install does not.
        $io['secret'] = function () {
            return 'shared-storage-password';
        };
    }
    return ContentEndpoint::handle(null, $q, $io, $peer)['status'];
};
$t->check('a pull signed with the puller key is authenticated', 401 !== $pull($file2, null));
$t->check('a pull signed with the key of another node is refused', 401 === $pull($file1, null));
$sharedMac = ContentEndpoint::nodeMac('shared-storage-password', 'manifest', '10', '1', '', '2', (string)$now);
$t->check(
    'the main server refuses the shared secret for a node that has a key',
    401 === $pull($tmp . '/no-such.key', $sharedMac, '2', true)
);
$t->check(
    'the main server takes the shared secret for a node that has no key (one release)',
    401 !== $pull($tmp . '/no-such.key', ContentEndpoint::nodeMac('shared-storage-password', 'manifest', '10', '1', '', '3', (string)$now), '3', true)
);
$t->check('a storage node install takes no shared secret at all', 503 === $pull($tmp . '/no-such.key', $sharedMac));

// 6. content.php: a snapin token is minted for one node and fails on the other.
$root = 'content-root-secret';
$keyA = \FOG\Agent\Snapins::nodeContentKey(1, $root);
$keyB = \FOG\Agent\Snapins::nodeContentKey(2, $root);
$t->check('the derived keys differ by node', $keyA !== $keyB && $keyA !== $root);
$tokenA = \FOG\Agent\Snapins::contentToken(7, 1, 5, $keyA);
$tokenB = \FOG\Agent\Snapins::contentToken(7, 1, 5, $keyB);
// This machine is one node record. The cache holds that record's key only.
$machine = function (string $host, int $id, string $key) use ($now) {
    NodeCredsCache::write(['nodes' => [(string)$id => ['key' => 'own-' . $id, 'contentKey' => $key]], 'targets' => []], $now);
    return [
        'isLocal' => function ($h) use ($host) {
            return $h === $host;
        },
        'snapinStates' => function () {
            return [0];
        },
        'markSnapin' => function () {
        },
        'sendSnapin' => function ($fh) {
            fclose($fh);
            return true;
        },
    ];
};
$get = function (string $token, array $io) {
    return ContentEndpoint::handle($token, ['kind' => 'snapin', 'task' => '7'], $io)['status'];
};
$t->check('node A serves a token minted for node A', 200 === $get($tokenA, $machine('127.0.0.1', 1, $keyA)));
$t->check('node B refuses a token minted for node A', 401 === $get($tokenA, $machine('127.0.0.2', 2, $keyB)));
$t->check('node B serves a token minted for node B', 200 === $get($tokenB, $machine('127.0.0.2', 2, $keyB)));
$t->check('node A refuses a token minted for node B', 401 === $get($tokenB, $machine('127.0.0.1', 1, $keyA)));
$t->check('the root secret is no token key', 401 === $get(\FOG\Agent\Snapins::contentToken(7, 1, 5, $root), $machine('127.0.0.1', 1, $keyA)));

// 7. The status page signature: the cached own key only.
$sigOf = function (string $key, string $uri, string $stamp) {
    $m = new \ReflectionMethod(FOGBase::class, '_nodeSignaturePayload');
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }
    return hash_hmac('sha256', $m->invoke(null, 'GET', $uri, $stamp), $key);
};
$check = function (string $key) use ($sigOf) {
    $stamp = (string)time();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/fog/status/getsize.php?path=x';
    $_SERVER['HTTP_X_FOG_NODE_TIMESTAMP'] = $stamp;
    $_SERVER['HTTP_X_FOG_NODE_SIGNATURE'] = $sigOf($key, $_SERVER['REQUEST_URI'], $stamp);
    return FOGBase::validNodeSignature();
};
NodeCredsCache::write(['nodes' => ['1' => ['key' => 'own-1', 'contentKey' => 'x']], 'targets' => []], $now);
$t->check('the status page accepts the own key', true === $check('own-1'));
$t->check('the status page refuses the key of another node', false === $check('ngmkey-3'));
$t->check('the status page refuses the shared signing key', false === $check('node-api-key'));

$t->finish();
