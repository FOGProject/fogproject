<?php
/**
 * The management list grids never send a stored secret (storagenode.view
 * holders used to receive every node's FTP pass and key).
 *
 * FOGPage::index() answers ?node=<x>&sub=list over AJAX with Route::getData().
 * listem() returns rows whole on purpose (the LDAP bind, StorageGroup and the
 * Product Keys report read the values), so the grid emitter has to strip them,
 * as the REST emitter does. This test seeds one row for each class in the two
 * strip tiers that a FOGPage grid serves (storagenode, user, host), plus a
 * storage group whose master node embeds the node, and drives the real
 * FOGPage::index() AJAX branch for each. Every secret value and every secret
 * key must be absent from the output, and the row's name must be present as a
 * positive control (a grid that returned nothing would pass the absence check).
 *
 * index() ends with exit, so each page runs in a child process of this file
 * (GRIDSTRIP_NODE set) against the parent's scratch database
 * (GRIDSTRIP_DB, passed through the environment), and the parent reads the
 * child's stdout.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its own scratch database is fog_gridstrip_<pid>, dropped at the end.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/grid-strips-secrets-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Db\PDODB;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP grid strips secrets DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

// Boot first: the page classes below extend autoloaded classes.
FogTestHarness::boot(false === getenv('GRIDSTRIP_NODE') ? 'gridstrip' : 'gridstrip-child');

/**
 * The auth gate is a no-op under the CLI.
 */
trait GssPageStub
{
    public static function checkAuthAndCSRF()
    {
    }
}
class GssStorageNodePage extends \FOG\Pages\StorageNodeManagement
{
    use GssPageStub;
}
class GssUserPage extends \FOG\Pages\UserManagement
{
    use GssPageStub;
}
class GssHostPage extends \FOG\Pages\HostManagement
{
    use GssPageStub;
}
class GssStorageGroupPage extends \FOG\Pages\StorageGroupManagement
{
    use GssPageStub;
}

/**
 * The pending-host grid and the Product Keys report are not index() grids:
 * each has its own emitter. The child calls the method that echoes.
 */
class GssProductKeysReport extends \FOG\Reports\Product_Keys
{
    use GssPageStub;
}
// The task grids and the association tabs answer from their own methods.
class GssTaskPage extends \FOG\Pages\TaskManagement
{
    use GssPageStub;
}
class GssGroupPage extends \FOG\Pages\GroupManagement
{
    use GssPageStub;
}
class GssRolePage extends \FOG\Pages\RoleManagement
{
    use GssPageStub;
}

/**
 * Serves GssBodyStream::$body for php://input and passes every other php://
 * stream to the real wrapper (same stub as getids-ignores-request-body).
 */
class GssBodyStream
{
    /** @var string The request body php://input returns. */
    public static $body = '';
    /** @var resource|null */
    public $context;
    /** @var resource|false|null The real stream, for any path but input. */
    private $_real = null;
    /** @var int Read offset into $body. */
    private $_pos = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        if ('php://input' === strtolower($path)) {
            return true;
        }
        stream_wrapper_restore('php');
        $this->_real = fopen($path, $mode);
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);
        return false !== $this->_real;
    }

    public function stream_read($count)
    {
        if (is_resource($this->_real)) {
            return fread($this->_real, $count);
        }
        $chunk = substr(self::$body, $this->_pos, $count);
        $this->_pos += strlen($chunk);
        return $chunk;
    }

    public function stream_write($data)
    {
        return is_resource($this->_real) ? fwrite($this->_real, $data) : 0;
    }

    public function stream_eof()
    {
        if (is_resource($this->_real)) {
            return feof($this->_real);
        }
        return $this->_pos >= strlen(self::$body);
    }

    public function stream_stat()
    {
        return [];
    }

    public function stream_close()
    {
        if (is_resource($this->_real)) {
            fclose($this->_real);
        }
    }
}

$pages = [
    'storagenode' => 'GssStorageNodePage',
    'user' => 'GssUserPage',
    'host' => 'GssHostPage',
    'storagegroup' => 'GssStorageGroupPage',
];
// Grids that are not index() lists: [page node, page class, method, owner id].
$special = [
    'pendinghost' => ['host', 'GssHostPage', 'getPendingList', 0],
    'productkeys' => ['report', 'GssProductKeysReport', 'getList', 0],
    'activetasks' => ['task', 'GssTaskPage', 'getActiveTasks', 0],
    'recenttasks' => ['task', 'GssTaskPage', 'getRecentTasks', 0],
    'grouphosts' => ['group', 'GssGroupPage', 'getHostsList', 1],
    'roleusers' => ['role', 'GssRolePage', 'getUsersList', 1],
    'groupnodes' => ['storagegroup', 'GssStorageGroupPage', 'getStorageNodesList', 1],
];

/**
 * Connect to a database on the test server.
 *
 * @param string|null $database the database, or null for none
 *
 * @return \PDO
 */
function gssConnect($database)
{
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    if (null !== $database) {
        $dsn .= ';dbname=' . $database;
    }
    return new \PDO(
        $dsn,
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    );
}

/**
 * Bind the framework to a database and sign in a user who may do anything.
 *
 * @param \PDO   $pdo      the connection
 * @param string $database the database name
 *
 * @return void
 */
function gssBind(\PDO $pdo, $database)
{
    FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
    FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
    FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    // The group grid loads its master node, which probes the node's address.
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    $_SESSION = [];
}

// Child: run one page's index() as an AJAX list request. It exits.
if (false !== getenv('GRIDSTRIP_NODE')) {
    $node = (string)getenv('GRIDSTRIP_NODE');
    gssBind(gssConnect((string)getenv('GRIDSTRIP_DB')), (string)getenv('GRIDSTRIP_DB'));
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'list';
    unset($GLOBALS['id']);
    $_POST = ['draw' => '1', 'start' => '0', 'length' => '100'];
    // GRIDSTRIP_ORDER is "<column>:<asc|desc>": a DataTables order[] on a
    // secret column, as a browser (or an attacker) would send it. Route reads
    // the grid request from php://input, which the CLI leaves empty, so the
    // body goes through a stream wrapper.
    if (false !== getenv('GRIDSTRIP_ORDER')) {
        list($orderColumn, $orderDir) = explode(':', (string)getenv('GRIDSTRIP_ORDER'));
        GssBodyStream::$body = http_build_query([
            'draw' => '1',
            'start' => '0',
            'length' => '100',
            'columns' => [
                ['data' => 'name', 'orderable' => 'true'],
                ['data' => $orderColumn, 'orderable' => 'true'],
            ],
            'order' => [['column' => '1', 'dir' => $orderDir]],
        ]);
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', GssBodyStream::class);
    }
    $_GET = ['node' => $node, 'sub' => 'list'];
    // Every emitter ends with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    if (isset($special[$node])) {
        // [page node, page class, method that echoes, owner id or 0]
        list($pageNode, $class, $method, $ownerId) = $special[$node];
        $GLOBALS['node'] = $pageNode;
        if ($ownerId > 0) {
            $GLOBALS['id'] = $ownerId;
        }
        (new $class())->$method();
    } else {
        $class = $pages[$node];
        (new $class())->index();
    }
    // Every emitter ends with exit: reaching here means it did not.
    echo "CHILD-DID-NOT-EXIT";
    FogTestHarness::verdict(0);
}

// Parent: the scratch database, the seed rows, one child per page.
$t = new FogChecks();
$database = 'fog_gridstrip_' . getmypid();
$admin = gssConnect(null);
$admin->exec("DROP DATABASE IF EXISTS `$database`");
$admin->exec("CREATE DATABASE `$database`");
$pdo = gssConnect($database);
register_shutdown_function(static function () use ($admin, $database) {
    $admin->exec("DROP DATABASE IF EXISTS `$database`");
});
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}

// Every secret has a value no other field carries.
$secrets = [
    'storagenode' => [
        'ngmPass' => 'GSS-NODE-FTP-PASS-7f3a',
        'ngmKey' => 'GSS-NODE-KEY-91bc',
    ],
    'user' => [
        'uAPIToken' => 'GSS-USER-TOKEN-55de',
        'uPass' => 'GSS-USER-PWHASH-a0c4',
    ],
    'host' => [
        'hostADPass' => 'GSS-HOST-ADPASS-3b71',
        'hostADPassLegacy' => 'GSS-HOST-ADLEGACY-c812',
        'hostProductKey' => 'GSS-HOST-PRODKEY-2e90',
        'hostPubKey' => 'GSS-HOST-PUBKEY-64af',
        'hostSecToken' => 'GSS-HOST-SECTOK-d5b3',
        'hostSecTokenPrev' => 'GSS-HOST-SECTOKPREV-18f6',
        'hostInfoKey' => 'GSS-HOST-INFOKEY-7c42',
    ],
];
// The friendly keys the emitter must not send, per grid.
$keys = [
    'storagenode' => ['pass', 'key'],
    'user' => ['token', 'password'],
    'host' => [
        'ADPass', 'ADPassLegacy', 'productKey', 'pub_key', 'sec_tok',
        'prev_sec_tok', 'token',
    ],
];
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`, `ngDesc`) VALUES (1, 'gss-group', 'd')");
$pdo->prepare(
    "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`,"
    . " `ngmIsEnabled`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmKey`)"
    . " VALUES (1, 'gss-node', 1, 1, 1, '127.0.0.1', '/images', '/images', 'fog', ?, ?)"
)->execute(array_values($secrets['storagenode']));
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'field-tester', 'x')");
$pdo->prepare(
    "INSERT INTO `users` (`uId`, `uName`, `uAPIToken`, `uPass`) VALUES (2, 'gss-user', ?, ?)"
)->execute(array_values($secrets['user']));
$pdo->prepare(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostADPass`, `hostADPassLegacy`, `hostProductKey`,"
    . " `hostPubKey`, `hostSecToken`, `hostSecTokenPrev`, `hostInfoKey`) VALUES (1, 'gss-host', ?, ?, ?, ?, ?, ?, ?)"
)->execute(array_values($secrets['host']));
// A pending host: the pending grid's own emitter must strip it too.
$secrets['pendinghost'] = [
    'hostADPass' => 'GSS-PEND-ADPASS-4d18',
    'hostProductKey' => 'GSS-PEND-PRODKEY-b6e2',
    'hostInfoKey' => 'GSS-PEND-INFOKEY-09ca',
];
$keys['pendinghost'] = ['ADPass', 'productKey', 'token'];
$pdo->prepare(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`, `hostADPass`, `hostProductKey`, `hostInfoKey`)"
    . " VALUES (2, 'gss-pending', '1', ?, ?, ?)"
)->execute(array_values($secrets['pendinghost']));
// The Product Keys report lists every host and exists to show productKey:
// that one value stays, every other host secret goes.
$secrets['productkeys'] = array_merge(
    array_diff_key($secrets['host'], ['hostProductKey' => 1]),
    array_diff_key($secrets['pendinghost'], ['hostProductKey' => 1])
);
$keys['productkeys'] = array_diff($keys['host'], ['productKey']);
// A host with NO product key: the report's rows must still carry the key.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostProductKey`) VALUES (3, 'gss-nokey', NULL)");
// Rows for the order check. Their secret order (ZZ > MM > AA) differs from
// their id order and from their name order, so a sort that honors the secret
// column changes the row order.
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostProductKey`) VALUES"
    . " (4, 'ord-host-a', 'ORD-ZZ'), (5, 'ord-host-b', 'ORD-AA'), (6, 'ord-host-c', 'ORD-MM')"
);
$pdo->exec(
    "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`,"
    . " `ngmIsEnabled`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmKey`) VALUES"
    . " (2, 'ord-node-a', 1, 0, 1, '127.0.0.2', '/images', '/images', 'fog', 'ORD-ZZ', 'k2'),"
    . " (3, 'ord-node-b', 1, 0, 1, '127.0.0.3', '/images', '/images', 'fog', 'ORD-AA', 'k3'),"
    . " (4, 'ord-node-c', 1, 0, 1, '127.0.0.4', '/images', '/images', 'fog', 'ORD-MM', 'k4')"
);
// One active and one finished task on the seeded host and node, with their
// type and state rows, for the two task grids.
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`, `tsDescription`, `tsOrder`, `tsIcon`) VALUES (1, 'Queued', 'd', 1, 'q'), (4, 'Complete', 'd', 4, 'c')");
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`) VALUES (1, 'Deploy', 'download')");
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskNFSMemberID`,"
    . " `taskCreateBy`) VALUES (1, 'gss-task-active', 1, 1, 1, 1, 'field-tester'),"
    . " (2, 'gss-task-recent', 1, 4, 1, 1, 'field-tester')"
);
// A host group and a role, for the association tabs.
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'gss-hostgroup')");
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'gss-role')");
// The task grids join the host and the node: both secret sets, by friendly key.
$taskSecrets = array_merge($secrets['host'], $secrets['storagenode']);
$taskKeys = array_merge(
    array_map(function ($k) {
        return 'host' . $k;
    }, $keys['host']),
    ['storagenodepass', 'storagenodekey']
);
$secrets['activetasks'] = $secrets['recenttasks'] = $taskSecrets;
$keys['activetasks'] = $keys['recenttasks'] = $taskKeys;
$secrets['grouphosts'] = $secrets['host'];
$keys['grouphosts'] = $keys['host'];
$secrets['roleusers'] = $secrets['user'];
$keys['roleusers'] = $keys['user'];
$secrets['groupnodes'] = $secrets['storagenode'];
$keys['groupnodes'] = $keys['storagenode'];
// The group grid's master node embeds the node: its values must not appear.
$secrets['storagegroup'] = $secrets['storagenode'];
// The name each grid must carry (the positive control).
$names = [
    'pendinghost' => 'gss-pending',
    'productkeys' => 'gss-host',
    'storagenode' => 'gss-node',
    'user' => 'gss-user',
    'host' => 'gss-host',
    'storagegroup' => 'gss-group',
    'activetasks' => 'gss-task-active',
    'recenttasks' => 'gss-task-recent',
    'grouphosts' => 'gss-host',
    'roleusers' => 'gss-user',
    'groupnodes' => 'gss-node',
];

/**
 * Run one page's grid in a child and return what it printed.
 *
 * @param string $node     the page's node
 * @param string $database the scratch database
 *
 * @return string
 */
function gssGrid($node, $database, &$err = '', array $extraEnv = [])
{
    $env = array_merge(getenv(), $extraEnv);
    $env['GRIDSTRIP_NODE'] = $node;
    $env['GRIDSTRIP_DB'] = $database;
    // Stderr goes to a temp file, not a pipe: a child that writes more than
    // the pipe buffer would block while the parent reads stdout.
    $errFile = tmpfile();
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errFile],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        fwrite(STDERR, "FAIL: could not start the $node child\n");
        exit(1);
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    rewind($errFile);
    $err = (string)stream_get_contents($errFile);
    fclose($errFile);
    return (string)$out;
}

foreach (array_merge(array_keys($pages), array_keys($special)) as $node) {
    $failedBefore = count($t->failures);
    $out = $outputs[$node] = gssGrid($node, $database, $err);
    $json = json_decode($out, true);
    $t->check("$node grid answers JSON", is_array($json));
    $t->check(
        "$node grid carries the seeded row (positive control)",
        false !== strpos($out, $names[$node])
    );
    foreach ($secrets[$node] as $column => $value) {
        $t->check("$node grid does not send the $column value", false === strpos($out, $value));
    }
    // The keys are checked on the rows, not the whole text: the envelope's
    // _searchtypes lists column names ("pass":"string") and carries no value.
    foreach ($keys[$node] ?? [] as $key) {
        $sent = false;
        foreach ((array)($json['data'] ?? []) as $row) {
            $sent = $sent || array_key_exists($key, (array)$row);
        }
        $t->check("$node grid rows do not carry the '$key' key", !$sent);
    }
    if (count($t->failures) > $failedBefore) {
        fwrite(STDERR, "$node grid output starts: " . substr($out, 0, 300) . "\n");
        fwrite(STDERR, "$node child stderr: " . substr($err, 0, 1000) . "\n");
    }
}
// A grid cannot be sorted by a stored credential: the order[] on the secret
// column is ignored, so ascending and descending give the same row order.
// Without that, the row order would rank the secrets even though the payload
// no longer carries them.
foreach (['host' => 'productKey', 'storagenode' => 'pass'] as $node => $column) {
    $rowOrder = [];
    foreach (['asc', 'desc'] as $dir) {
        $res = gssGrid($node, $database, $err, ['GRIDSTRIP_ORDER' => "$column:$dir"]);
        $rows = (array)(json_decode($res, true)['data'] ?? []);
        $rowOrder[$dir] = array_map(static function ($row) {
            return $row['id'] ?? null;
        }, $rows);
    }
    $t->check("$node order check lists the seeded rows", count($rowOrder['asc']) >= 4);
    $t->check(
        "$node grid ignores an order[] on the secret column '$column'",
        $rowOrder['asc'] === $rowOrder['desc']
    );
}
// The report's own purpose still works: the product keys are in its rows.
$keysOut = $outputs['productkeys'];
$t->check(
    'product keys report still carries both productKey values',
    false !== strpos($keysOut, 'GSS-HOST-PRODKEY-2e90')
    && false !== strpos($keysOut, 'GSS-PEND-PRODKEY-b6e2')
);
// A host with no key keeps a productKey field (null) in the report's rows.
$noKeyRow = null;
foreach ((array)(json_decode($keysOut, true)['data'] ?? []) as $row) {
    if ('gss-nokey' === ($row['name'] ?? null)) {
        $noKeyRow = $row;
    }
}
$t->check('product keys report lists the host with no key', null !== $noKeyRow);
$t->check(
    'product keys report keeps a null productKey field for it',
    null !== $noKeyRow && array_key_exists('productKey', $noKeyRow) && null === $noKeyRow['productKey']
);
// The group's master node is named, and its secrets are not (both values,
// not only the pass).
$t->check(
    'storagegroup grid carries the master node name',
    false !== strpos($outputs['storagegroup'], 'gss-node')
);
$t->check(
    'storagegroup grid does not send the master node key',
    false === strpos($outputs['storagegroup'], 'GSS-NODE-KEY-91bc')
);

$t->finish();
