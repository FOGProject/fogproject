<?php
/**
 * GH-2523: a storage node the installer registers gets a storage group, and a
 * save the database refuses answers non-200.
 *
 * create_update_node.php's newNode branch saved the node with no group.
 * ngmGroupID is NOT NULL with no default, so the ORM wrote 0, and the foreign
 * key schema step 388 declares refused it (1452). Nothing checked save(), so
 * the endpoint answered 200 with an empty body and the installer printed
 * "Done" for a node that was never stored.
 *
 * A fake database cannot say whether a foreign key refuses a row, so this one
 * runs the SQL. Like tests/network-profiles-db.test.php it needs a server, and
 * with no FOG_TEST_DSN it prints SKIP and exits 0, which run-all.sh counts as
 * a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/node-registration-group-db.test.php
 *
 * It makes its own scratch database and drops it. Every table comes from the
 * schema manifest, and the ngmGroupID foreign key from
 * commons/schema-constraints.php. The application's own PDODB runs every
 * statement, so save() sees the refusal the way it does in production.
 *
 * The three functions run are the REAL bodies, lifted from the shipped file:
 * registerNewNode(), updateNodeCredentials() and moveNodeAddress(). A refused
 * save is a trigger that SIGNALs, which is a real refusal from the server.
 *
 * Usage: php tests/node-registration-group-db.test.php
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

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the node registration SQL is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_noderegister_' . getmypid();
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

FogTestHarness::boot('node-registration-group-db');

// Every table from the manifest, so whatever the ORM reads or writes on the
// way (settings, history, audit) exists as it does on a server.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table => $def) {
    if (isset($def['create'])) {
        $pdo->exec(portableCreate($pdo, $def['create']));
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');

// The one constraint under test, declared as the reconciler declares it.
$constraints = require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php';
$fk = null;
foreach ($constraints as $c) {
    if (is_array($c)
        && 'nfsGroupMembers' === ($c['child'] ?? '')
        && 'ngmGroupID' === ($c['column'] ?? '')
    ) {
        $fk = $c;
    }
}
if (null === $fk || empty($fk['enabled'])) {
    fwrite(STDERR, "FAIL: nfsGroupMembers.ngmGroupID is not an enabled constraint\n");
    exit(1);
}
$pdo->exec(
    sprintf(
        'ALTER TABLE `%s` ADD CONSTRAINT `fk_%s_%s` FOREIGN KEY (`%s`) REFERENCES `%s` (`%s`) ON DELETE %s',
        $fk['child'],
        $fk['child'],
        $fk['column'],
        $fk['column'],
        $fk['parent'],
        $fk['pcolumn'],
        $fk['action']
    )
);

// The application's own PDODB, on the scratch connection. Same binding as
// tests/lib/directory-db-connect.php, for this test's database.
if (!defined('DATABASE_NAME')) {
    define('DATABASE_NAME', $dbName);
}
$link = new \ReflectionProperty(FOG\Db\PDODB::class, '_link');
$link->setAccessible(true);
$link->setValue(null, $pdo);
$name = new \ReflectionProperty(FOG\Db\PDODB::class, '_dbName');
$name->setAccessible(true);
$name->setValue(null, $dbName);
$db = new FOG\Db\PDODB();
FogTestHarness::setStatic('FOGBase', 'DB', $db);
FogTestHarness::setStatic('DatabaseManager', 'DB', $db);

// Lift the shipped functions. The three under test come back as closures,
// like tests/node-address-move.test.php. nodeRegistrationName() is declared
// for real, because registerNewNode() calls it by name; this test never
// includes the endpoint, so the name does not collide. The file's own `use`
// lines come with each, so the class names resolve as they do there.
$src = dirname(__DIR__) . '/packages/web/maintenance/create_update_node.php';
$code = (string) file_get_contents($src);
preg_match_all('/^use [^;]+;$/m', $code, $uses);

/**
 * The source of one top-level function in $code.
 *
 * @param string $code The file.
 * @param string $fn   The function name.
 *
 * @return string|null
 */
function liftFunction($code, $fn)
{
    $start = strpos($code, "function $fn(");
    if (false === $start) {
        return null;
    }
    $depth = 0;
    for ($i = strpos($code, '{', $start), $n = strlen($code); $i < $n; $i++) {
        if ('{' === $code[$i]) {
            $depth++;
        } elseif ('}' === $code[$i] && 0 === --$depth) {
            return substr($code, $start, $i - $start + 1);
        }
    }
    return null;
}
$useLines = implode("\n", $uses[0]) . "\n";
$lifted = [];
foreach (['nodeRegistrationName', 'registerNewNode', 'updateNodeCredentials', 'moveNodeAddress'] as $fn) {
    $body = liftFunction($code, $fn);
    if (null === $body) {
        fwrite(STDERR, "FAIL: $fn() not found in $src\n");
        exit(1);
    }
    if ('nodeRegistrationName' === $fn) {
        eval($useLines . $body);
        continue;
    }
    $lifted[$fn] = eval(
        $useLines . 'return ' . str_replace("function $fn(", 'function (', $body) . ';'
    );
    if (!$lifted[$fn] instanceof \Closure) {
        fwrite(STDERR, "FAIL: $fn() did not lift as a closure\n");
        exit(1);
    }
}
$registerNewNode = $lifted['registerNewNode'];
$updateNodeCredentials = $lifted['updateNodeCredentials'];
$moveNodeAddress = $lifted['moveNodeAddress'];

$t = new FogChecks();

// The branches' wiring, which the lifted bodies cannot show. GH-2529: the
// script is a command-line one, so the status becomes the exit code (0 only
// for 200) instead of an HTTP response code.
$t->check(
    'the newNode command passes the parsed fields and exits on the status',
    1 === preg_match(
        "/'newNode' === \\\$command\).*?registerNewNode\(\\\$stripped\).*?exit\(200 === \\\$status \? 0 : 1\)/s",
        $code
    )
);
$t->check(
    'the nodePass command exits on the status updateNodeCredentials() returns',
    1 === preg_match(
        "/'nodePass' === \\\$command\).*?updateNodeCredentials\(\\\$ip, \\\$user, \\\$pass\).*?exit\(200 === \\\$status \? 0 : 1\)/s",
        $code
    )
);

$fields = [
    'name' => 'node1.example.com',
    'path' => '/images',
    'ftppath' => '/images',
    'snapinpath' => '/opt/fog/snapins',
    'sslpath' => '/opt/fog/snapins/ssl',
    'ip' => '192.0.2.10',
    'maxClients' => '10',
    'user' => 'fogproject',
    'pass' => 'not-a-real-secret',
    'interface' => 'eth0',
    'bandwidth' => '1',
    'webroot' => '/fog/',
];
$count = function () use ($pdo) {
    return (int) $pdo->query('SELECT COUNT(*) FROM `nfsGroupMembers`')->fetchColumn();
};

// A. Two groups, inserted out of order: the node gets the lowest id, the
// same fallback Storage Management's create path uses.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`,`ngName`) VALUES (5,'second'),(3,'default')");
[$status, $reason] = $registerNewNode($fields);
$t->check("a fresh node registers with 200 and no body (got $status '$reason')", 200 === $status && '' === $reason);
$row = $pdo->query('SELECT `ngmGroupID`,`ngmMemberName`,`ngmHostname` FROM `nfsGroupMembers`')->fetchAll();
$t->check('exactly one node row was stored', 1 === count($row));
$t->check(
    'the node is in the lowest storage group (3)',
    isset($row[0]) && 3 === (int) $row[0]['ngmGroupID']
);
$t->check(
    'the node keeps its posted name and address',
    isset($row[0]) && 'node1.example.com' === $row[0]['ngmMemberName'] && '192.0.2.10' === $row[0]['ngmHostname']
);

// B. A re-run at the same address adds nothing and is not an error.
[$status] = $registerNewNode($fields);
$t->check('a node already registered answers 200', 200 === $status);
$t->check('a re-run stores no second row', 1 === $count());

// C. A save the database refuses answers non-200, with a plain reason.
$pdo->exec(
    "CREATE TRIGGER `refuse_node_insert` BEFORE INSERT ON `nfsGroupMembers` FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by test'"
);
[$status, $reason] = $registerNewNode(['ip' => '192.0.2.11', 'name' => 'node2.example.com'] + $fields);
$t->check("a refused insert answers 500 (got $status)", 500 === $status);
$t->check('the 500 reason is not empty', '' !== $reason);
$t->check('the 500 reason carries no markup', false === strpos($reason, '<'));
$t->check('a refused insert stores nothing', 1 === $count());
$pdo->exec('DROP TRIGGER `refuse_node_insert`');

// D. No storage group at all: refused before the save, not stored as 0.
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->exec('DELETE FROM `nfsGroups`');
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
[$status, $reason] = $registerNewNode(['ip' => '192.0.2.12', 'name' => 'node3.example.com'] + $fields);
$t->check("no storage group answers 409 (got $status)", 409 === $status);
$t->check('the 409 reason carries no markup', '' !== $reason && false === strpos($reason, '<'));
$t->check('no storage group stores nothing', 1 === $count());
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`,`ngName`) VALUES (3,'default')");

// E. nodePass: a refused update answers non-200.
$pdo->exec(
    "CREATE TRIGGER `refuse_node_update` BEFORE UPDATE ON `nfsGroupMembers` FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by test'"
);
[$status, $reason] = $updateNodeCredentials('192.0.2.10', 'fogproject', 'changed-not-a-secret');
$t->check("a refused credential update answers 500 (got $status)", 500 === $status);
$t->check('the credential 500 reason carries no markup', '' !== $reason && false === strpos($reason, '<'));

// F. moveNodeAddress: a refused update answers non-200.
[$status, $reason] = $moveNodeAddress('192.0.2.10', '192.0.2.20', '', '192.0.2.20');
$t->check("a refused address move answers 500 (got $status)", 500 === $status);
$t->check('the move 500 reason carries no markup', '' !== $reason && false === strpos($reason, '<'));
$pdo->exec('DROP TRIGGER `refuse_node_update`');

// G. The same two calls succeed once nothing refuses them.
// Read through the model: a server with a secret key seals the column.
$passOf = static function (string $ip) use ($pdo): string {
    $st = $pdo->prepare('SELECT `ngmID` FROM `nfsGroupMembers` WHERE `ngmHostname` = ?');
    $st->execute([$ip]);
    return (string) (new FOG\Items\StorageNode((int) $st->fetchColumn()))->get('pass');
};
[$status] = $updateNodeCredentials('192.0.2.10', 'fogproject', 'changed-not-a-secret');
$t->check('a credential update answers 200', 200 === $status);
$t->check(
    'the credential update was stored',
    'changed-not-a-secret' === $passOf('192.0.2.10')
);
// #4065: the record can hold another address of this machine than the one the
// installer uses. A record of another machine is never written.
[$status] = $updateNodeCredentials('192.0.2.99', 'fogproject', 'for-this-machine');
$t->check(
    'with no record of this machine, no record is written',
    200 === $status && 'changed-not-a-secret' === $passOf('192.0.2.10')
);
$registerNewNode(['ip' => '127.0.0.1', 'name' => 'thismachine', 'user' => 'fogproject', 'pass' => 'old-not-a-secret', 'path' => '/images', 'ftppath' => '/images', 'snapinpath' => '/opt/fog/snapins', 'interface' => 'lo', 'bandwidth' => '1']);
$t->check('the record of this machine starts with the old password', 'old-not-a-secret' === $passOf('127.0.0.1'));
[$status] = $updateNodeCredentials('192.0.2.99', 'fogproject', 'for-this-machine');
$t->check(
    'the record at another address of this machine is written, and no other one',
    200 === $status && 'for-this-machine' === $passOf('127.0.0.1') && 'changed-not-a-secret' === $passOf('192.0.2.10')
);
$pdo->exec("DELETE FROM `nfsGroupMembers` WHERE `ngmHostname` = '127.0.0.1'");
[$status] = $moveNodeAddress('192.0.2.10', '192.0.2.20', '', '192.0.2.20');
$t->check('an address move answers 200', 200 === $status);
$t->check(
    'the address move was stored',
    1 === (int) $pdo->query("SELECT COUNT(*) FROM `nfsGroupMembers` WHERE `ngmHostname`='192.0.2.20'")->fetchColumn()
);

// #3995: two records at one address move together or not at all. The folder of
// the second one is in a pool of a node that has the new address too.
$insert = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`)'
    . ' SELECT ?, ?, MIN(`ngID`), ?, ?, ?, \'fogproject\', \'not-a-secret\' FROM `nfsGroups`'
);
foreach ([[901, 'a-first', '192.0.2.60', '/first'], [902, 'b-second', '192.0.2.60', '/disk/pool/in'], [903, 'c-third', '192.0.2.61', '/third']] as $row) {
    $insert->execute([$row[0], $row[1], $row[2], $row[3], $row[3]]);
}
$pdo->exec("INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`) VALUES (901, 903, '/disk/pool', '/disk/pool')");
$pdo->exec("INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (903, '192.0.2.62', 4)");
$addresses = static function () use ($pdo) {
    return $pdo->query('SELECT `ngmHostname` FROM `nfsGroupMembers` WHERE `ngmID` IN (901, 902) ORDER BY `ngmID`')->fetchAll(\PDO::FETCH_COLUMN);
};
[$status, $reason] = $moveNodeAddress('192.0.2.60', '192.0.2.62', '', true);
$t->check(
    "a move that refuses the second record moves neither: $status $reason",
    409 === $status && ['192.0.2.60', '192.0.2.60'] === $addresses()
);
[$again] = $moveNodeAddress('192.0.2.60', '192.0.2.62', '', true);
$t->check('...so a second try gets the same reason', 409 === $again);
$pdo->exec('DELETE FROM `nodeAddresses`');
// The pool is now on the first record, so the two overlap before the move.
// After the first save alone they look like two machines.
$pdo->exec('UPDATE `storageNodePaths` SET `snpNodeID` = 901');
[$status, $reason] = $moveNodeAddress('192.0.2.60', '192.0.2.62', '', true);
$t->check(
    "two records that overlapped before the move both move: $status $reason",
    200 === $status && ['192.0.2.62', '192.0.2.62'] === $addresses()
);
$pdo->exec('DELETE FROM `storageNodePaths`');
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` > 900');

// H. #2928: a node whose NAME is the IP the installer falls back to. The old
// node moved to another address and kept the name; a new node at that IP, with
// no usable name of its own, would register under the same name. The upsert
// overwrote the old node's address, paths, user and password. A plain INSERT
// refuses it and the old row is byte-identical.
[$status] = $registerNewNode(
    ['ip' => '192.0.2.50', 'name' => '', 'user' => 'olduser', 'pass' => 'old-not-a-secret'] + $fields
);
[$moved] = $moveNodeAddress('192.0.2.50', '192.0.2.99', '', '192.0.2.99');
$t->check(
    'setup: a node named 192.0.2.50 now lives at 192.0.2.99',
    200 === $status && 200 === $moved
    && 1 === (int) $pdo->query(
        "SELECT COUNT(*) FROM `nfsGroupMembers` WHERE `ngmMemberName`='192.0.2.50' AND `ngmHostname`='192.0.2.99'"
    )->fetchColumn()
);
$dumpNodes = function () use ($pdo) {
    return json_encode($pdo->query('SELECT * FROM `nfsGroupMembers` ORDER BY `ngmID`')->fetchAll());
};
$nodesBefore = $dumpNodes();
[$status, $reason] = $registerNewNode(
    ['ip' => '192.0.2.50', 'name' => '', 'user' => 'newuser', 'pass' => 'new-not-a-secret'] + $fields
);
$t->check("an IP-named clash answers 409 (got $status)", 409 === $status);
$t->check(
    "the clash reason says refused (got '$reason')",
    0 === strpos($reason, 'refused: another storage node already has the name')
);
$t->check('the clash reason carries no markup and no posted value', false === strpos($reason, '<') && false === strpos($reason, '192.0.2.50'));
$t->check('the clash leaves every node row byte-identical', $nodesBefore === $dumpNodes());

$t->finish();
