<?php
/**
 * The "Serve boot files from site nodes" switch of a DHCP scope (#2892 phase 2):
 * the form, the save, the manager and the Boot files column.
 *
 * Two parts. The first needs no database: the form control, the help text, the
 * row data, the script and the shape of the save in netscopesPost(), and the
 * cell text. The second runs the manager against a real database, and with no
 * FOG_TEST_DSN it prints SKIP for that part only:
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/netscope-bootfiles-save.test.php
 *
 * It makes its own scratch database, named for the process, and drops it.
 *
 * Usage: php tests/netscope-bootfiles-save.test.php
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

use FOG\Managers\NetworkScopeManager;
use FOG\Pages\NetworkManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('netscope-bootfiles-save');
FogTestHarness::fakeDb();
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};
$pageSrc = $src('src/Pages/NetworkManagement.php');

/**
 * The body of one method.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function bootMethodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)(?::\s*\??\w+)?\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

// ---- The form -------------------------------------------------------------
$page = (new \ReflectionClass(NetworkManagement::class))->newInstanceWithoutConstructor();
$modals = new \ReflectionMethod(NetworkManagement::class, '_scopeModals');
$modals->setAccessible(true);
$helpText = 'Clients on this network load the FOS kernel and init from a site node that holds the same files '
    . 'as this server. HTTPS boots use a node only when it serves HTTPS with a certificate from this FOG server. '
    . 'Otherwise, and if the node does not answer, clients use this server.';
$nodes = [4 => ['name' => 'n4', 'group' => 'g', 'address' => '10.0.0.4']];
foreach ([false => 'full', true => 'site-only'] as $siteOnly => $mode) {
    $html = (string)$modals->invoke($page, ['NET_interface' => 'no-such-if'], [], $nodes, (bool)$siteOnly);
    $t->check(
        "the $mode form has the boot files checkbox: name bootFiles, value 1, id scope-bootFiles, unchecked, with its label",
        1 === preg_match(
            '#<input type="checkbox" class="form-check-input" name="bootFiles" id="scope-bootFiles" value="1"/>'
            . '<label class="form-check-label" for="scope-bootFiles">Serve boot files from site nodes</label>#',
            $html
        )
        && false === strpos($html, 'id="scope-bootFiles" value="1" checked')
    );
    $t->check(
        "the $mode form carries the help text exactly, and a feedback slot for the field",
        false !== strpos($html, '<div class="form-text">' . $helpText . '</div>')
        && false !== strpos($html, 'data-field="bootFiles"')
    );
    $t->check(
        "the $mode form puts the checkbox after the site storage nodes field",
        strpos($html, 'id="scope-storageNodeIDs"') < strpos($html, 'id="scope-bootFiles"')
    );
}

// ---- The save --------------------------------------------------------------
$post = bootMethodBody($pageSrc, 'netscopesPost');
$t->check(
    'the save stores bootFiles on only the posted value "1", through the string-only reader, so an array stores 0',
    false !== strpos($post, "'bootFiles' => '1' === \$read('bootFiles')")
    && 1 === preg_match('/\$read = function \(\$name\) \{\s*\$value = filter_input\(INPUT_POST, \$name, FILTER_UNSAFE_RAW\);\s*return is_string\(\$value\) \? \$value : \'\';/', $post)
);
// The value is read outside the field loop, so site-only mode saves it too.
$loopAt = strpos($post, 'foreach ($fields as $field)');
$valueAt = strpos($post, "'bootFiles' => '1' === \$read('bootFiles')");
$t->check(
    'the switch is read after the field loop and in no siteOnly branch, so site-only and full mode both save it',
    false !== $loopAt && false !== $valueAt && $loopAt < $valueAt
    && 0 === preg_match('/siteOnly[^;{]*\{[^}]*bootFiles/s', $post)
);
$t->check(
    'the audit text names the switch',
    1 === preg_match("/NetworkScopes::label\(\\\$values\) \. ' boot files '\s*\. \(\\\$values\['bootFiles'\] \? 'on' : 'off'\)/", $post)
);
$t->check(
    'the edit values of a row carry bootFiles as 1 or 0 and the script reads it back into the checkbox',
    false !== strpos(bootMethodBody($pageSrc, '_scopeRows'), "'bootFiles' => \$r['bootFiles'] ? '1' : '0'")
    && false !== strpos($src('management/js/fog/network/fog.network.netscopes.js'), "'storageNodeIDs', 'bootFiles',\n      'storageGroupID']")
    && false !== strpos($src('management/js/fog/network/fog.network.netscopes.js'), "\$('#scope-bootFiles').prop('checked', row.bootFiles === '1')")
);

// ---- The DHCP render does not change -----------------------------------------
$t->check(
    'the .fogscopes render does not name the switch: NetworkScopes::render() never reads bootFiles',
    false === strpos($src('src/Net/NetworkScopes.php'), 'bootFiles')
    && false === strpos($src('src/Service/NetworkServiceRunner.php'), 'bootFiles')
);
$scopes = new \ReflectionClass(\FOG\Net\NetworkScopes::class);
$base = [
    'id' => 1, 'name' => 'A', 'kind' => 'relay', 'interface' => '', 'network' => '10.5.0.0', 'prefix' => 24,
    'rangeStart' => '10.5.0.100', 'rangeEnd' => '10.5.0.200', 'router' => '10.5.0.1', 'dns' => '10.5.0.2',
    'leaseTime' => 3600, 'family' => 'v4', 'enabled' => true, 'state' => 'pending', 'message' => '', 'updatedAt' => null,
    'storageNodeIDs' => [], 'regProfileID' => null,
];
$render = new \ReflectionMethod(\FOG\Net\NetworkScopes::class, 'render');
$t->check(
    'render() gives the same text for a scope with the switch on and off',
    $render->invoke(null, [$base + ['bootFiles' => true]]) === $render->invoke(null, [$base + ['bootFiles' => false]])
    && $render->invoke(null, [$base + ['bootFiles' => true]]) === $render->invoke(null, [$base])
);

// ---- The Boot files cell ------------------------------------------------------
$cell = new class {
    public function invoke($page, ...$args)
    {
        $name = '_bootFilesCell';
        $m = new \ReflectionMethod(NetworkManagement::class, $name);
        $m->setAccessible(true);
        return $m->invoke($page, ...$args);
    }
};
$siteNodes = [
    4 => ['name' => 'a', 'group' => 'g', 'address' => '172.16.2.5'],
    5 => ['name' => 'b', 'group' => 'g', 'address' => '172.16.2.6'],
    6 => ['name' => 'c', 'group' => 'g', 'address' => '10.9.9.9'],
];
$addr = [4 => ['172.16.2.5'], 5 => ['172.16.2.6'], 6 => ['10.9.9.9']];
$scope = ['network' => '172.16.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => [], 'bootFiles' => true];
$t->check(
    'the cell says No with the switch off, whatever the ready list says',
    'No' === $cell->invoke($page, ['bootFiles' => false] + $scope, $siteNodes, $addr, [4, 5])
);
$t->check(
    'the cell counts the ready site nodes of the scope: Yes (1 of 2 nodes ready), and a ready node outside the scope does not count',
    'Yes (1 of 2 nodes ready)' === $cell->invoke($page, $scope, $siteNodes, $addr, [4, 6])
    && 'Yes (0 of 2 nodes ready)' === $cell->invoke($page, $scope, $siteNodes, $addr, [])
    && 'Yes (2 of 2 nodes ready)' === $cell->invoke($page, $scope, $siteNodes, $addr, [5, 4, 6])
);
$t->check(
    'an explicit node list is the M of the count',
    'Yes (1 of 3 nodes ready)' === $cell->invoke($page, ['storageNodeIDs' => [4, 5, 6]] + $scope, $siteNodes, $addr, [6])
);
$t->check(
    'a group scope counts the group nodes, not the network: group [4, 5] with 5 ready is Yes (1 of 2 nodes ready) (*)',
    'Yes (1 of 2 nodes ready)' === $cell->invoke(
        $page,
        ['storageGroupID' => 3, 'storageGroupNodeIDs' => [4, 5], 'network' => '10.50.0.0'] + $scope,
        $siteNodes,
        [],
        [5]
    )
);
$t->check(
    'with no count (the read failed or the table is missing) the cell says Yes alone, never an error',
    'Yes' === $cell->invoke($page, $scope, $siteNodes, $addr, null)
);

// ---- The manager, against a real database ----------------------------------------
$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the manager SQL of the boot files switch is not run\n";
    $t->finish();
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}
$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netscope_bootfiles_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$dbName`");
register_shutdown_function(function () use ($admin, $dbName) {
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
});
$pdo = new \PDO(
    $dsn . ';dbname=' . $dbName,
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]
);

/**
 * The harness's fake database, with the real connection behind link().
 */
class BootFilesRealLinkDb extends FogFakeDb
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
     * A transaction on the real connection.
     *
     * @param callable $work the writes
     *
     * @return mixed what $work returns
     */
    public function transaction(callable $work)
    {
        $this->real->beginTransaction();
        try {
            $result = $work();
            $this->real->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->real->rollBack();
            throw $e;
        }
    }
}
$fake = new BootFilesRealLinkDb();
$fake->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fake);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fake);
$fake->responder = function ($sql, $params) use ($pdo) {
    if (false !== strpos($sql, 'bootFileNodes') || false !== strpos($sql, 'nfsGroupMembers')) {
        // SiteBootFiles' own reads, with their named values, on the real database.
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll();
    }
    return false === strpos($sql, 'networkScope') ? null : $pdo->query($sql)->fetchAll();
};

// The scope table, from the schema steps that make it, as tests/network-scopes-db.test.php runs them.
$schema = (string)file_get_contents($web . '/commons/schema.php');
foreach ([494, 497, 505, 513] as $step) {
    if (!preg_match('/\n\/\/ ' . $step . '\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
        fwrite(STDERR, "FAIL: step $step not found in schema.php\n");
        exit(1);
    }
    foreach (eval('return ' . $m[1] . ';') as $sql) {
        $pdo->exec($sql);
    }
}
// The column and the table of the named step gh2892-site-boot-files, without the foreign key (no node table here).
$pdo->exec('ALTER TABLE `networkScopes` ADD COLUMN `nsBootFiles` tinyint(1) NOT NULL DEFAULT 0');
// The column of gh2960-scope-storage-group (#2960), without its foreign key.
$pdo->exec('ALTER TABLE `networkScopes` ADD COLUMN `nsStorageGroupID` int(11) NULL DEFAULT NULL');
$pdo->exec(
    'CREATE TABLE `bootFile` (`bfID` int NOT NULL AUTO_INCREMENT, `bfName` varchar(191) NOT NULL DEFAULT \'\', '
    . '`bfChecksum` varchar(64) NOT NULL DEFAULT \'\', PRIMARY KEY (`bfID`), UNIQUE KEY `bfName` (`bfName`)) '
    . 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci'
);
$bfnCreate = 'CREATE TABLE `bootFileNodes` (`bfnID` int(10) unsigned NOT NULL AUTO_INCREMENT, `bfnNodeID` int(11) NOT NULL, '
    . '`bfnName` varchar(191) NOT NULL, `bfnSHA256` char(64) NOT NULL DEFAULT \'\', `bfnHttp` tinyint(1) NOT NULL DEFAULT 0, '
    . '`bfnHttps` tinyint(1) NOT NULL DEFAULT 0, `bfnETagHttp` varchar(128) NOT NULL DEFAULT \'\', '
    . '`bfnETagHttps` varchar(128) NOT NULL DEFAULT \'\', `bfnTlsPin` varchar(128) NOT NULL DEFAULT \'\', '
    . '`bfnCheckedAt` datetime DEFAULT NULL, PRIMARY KEY (`bfnID`), '
    . 'UNIQUE KEY `bfnNodeName` (`bfnNodeID`,`bfnName`), KEY `bfnName` (`bfnName`)) '
    . 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC';

$mgr = new NetworkScopeManager();
// The status count is SiteBootFiles::readyNodeIDs(): the selector's rule on the real tables.
$ready = function (array $ids, $window) {
    return \FOG\Net\SiteBootFiles::readyNodeIDs(
        $ids,
        ['bzImage', 'init.xz'],
        [
            'window' => function () use ($window) {
                return $window;
            },
            'masterStatOk' => function (array $names) {
                return true;
            },
            'isLocal' => function ($host) {
                return false;
            },
        ]
    );
};
$v = ['description' => '', 'vlan' => null, 'kind' => 'relay', 'interface' => '', 'prefix' => 24, 'rangeStart' => '',
    'rangeEnd' => '', 'router' => '', 'dns' => '', 'leaseTime' => null, 'family' => 'v4'];
$stored = function ($id) use ($pdo) {
    return (int)$pdo->query('SELECT `nsBootFiles` FROM `networkScopes` WHERE `nsID` = ' . (int)$id)->fetchColumn();
};

// Add.
$a = $mgr->add(['name' => 'On', 'network' => '10.70.0.0', 'bootFiles' => true] + $v, 1);
$b = $mgr->add(['name' => 'Off', 'network' => '10.71.0.0', 'bootFiles' => false] + $v, 1);
$c = $mgr->add(['name' => 'Silent', 'network' => '10.72.0.0'] + $v, 1);
$t->check('add() stores 1 for true, 0 for false, and 0 for a row that says nothing', 1 === $stored($a) && 0 === $stored($b) && 0 === $stored($c));
$t->check('find() and all() shape bootFiles as a bool', true === ($mgr->find($a)['bootFiles'] ?? null) && false === ($mgr->find($b)['bootFiles'] ?? null)
    && true === (array_column($mgr->all(), 'bootFiles', 'id')[$a] ?? null));
// Edit.
$mgr->edit($b, ['name' => 'Off', 'network' => '10.71.0.0', 'bootFiles' => true] + $v, '2026-12-15 10:00:00');
$mgr->edit($a, ['name' => 'On', 'network' => '10.70.0.0', 'bootFiles' => false] + $v, '2026-12-15 10:00:01');
$t->check('edit() stores 1 and 0', 1 === $stored($b) && 0 === $stored($a));
$mgr->edit($b, ['name' => 'Off', 'network' => '10.71.0.0'] + $v, '2026-12-15 10:00:02');
$t->check('an edit that carries no bootFiles (a profile import) keeps the stored switch', 1 === $stored($b));
// Only true or 1 turns it on.
$i = 80;
$flags = [];
foreach (['1' => '1', 'on' => 'on', '0' => '0', 'array' => ['1'], 'null' => null, 'int1' => 1, 'int2' => 2] as $label => $value) {
    $id = $mgr->add(['name' => "F$label", 'network' => '10.' . $i++ . '.0.0', 'bootFiles' => $value] + $v, 1);
    $flags[$label] = $stored($id);
}
$t->check(
    'only true or the int 1 stores 1; the strings "1", "on", "0", an array, null and 2 store 0',
    ['1' => 0, 'on' => 0, '0' => 0, 'array' => 0, 'null' => 0, 'int1' => 1, 'int2' => 0] === $flags
);
// A refused save stores nothing, the switch included.
$refused = false;
try {
    $mgr->edit($b, ['name' => 'On', 'network' => '10.71.0.0', 'bootFiles' => false] + $v, '2026-12-15 10:00:03');
} catch (\PDOException $ex) {
    $refused = true;
}
$t->check('a duplicate name is refused and the switch stays as stored', $refused && 1 === $stored($b));

// The ready nodes: the Boot files column counts what pick() would accept.
$pinA = str_repeat('A', 43) . '=';
$pinB = str_repeat('B', 43) . '=';
$t->check('readyNodeIDs() is null while the tables do not exist, never an error', null === $ready([1, 2], 10800));
$pdo->exec($bfnCreate);
$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` (`ngmID` int NOT NULL, `ngmHostname` varchar(64) NOT NULL DEFAULT \'\', '
    . '`ngmWebroot` varchar(64) NOT NULL DEFAULT \'\', `ngmIsEnabled` tinyint NOT NULL DEFAULT 1, '
    . '`ngmServeHttps` tinyint NOT NULL DEFAULT 0, `ngmTlsPin` varchar(128) NOT NULL DEFAULT \'\', PRIMARY KEY (`ngmID`))'
);
$pdo->exec("INSERT INTO `bootFile` (`bfName`,`bfChecksum`) VALUES ('bzImage','aa'),('init.xz','bb')");
$node = function ($id, $https = 1, $pin = null, $enabled = 1) use ($pdo, $pinA) {
    $pdo->exec(
        "INSERT INTO `nfsGroupMembers` VALUES ($id, '10.8.0.$id', '/fog', $enabled, $https, '" . ($pin ?? $pinA) . "')"
    );
};
$row = function ($node, $name, $sha, $http, $https, $age, $pin = null) use ($pdo, $pinA) {
    $pdo->exec(
        "INSERT INTO `bootFileNodes` (`bfnNodeID`,`bfnName`,`bfnSHA256`,`bfnHttp`,`bfnHttps`,`bfnTlsPin`,`bfnCheckedAt`) "
        . "VALUES ($node,'$name','$sha',$http,$https,'" . ($pin ?? $pinA) . "',"
        . (null === $age ? 'NULL' : "DATE_SUB(UTC_TIMESTAMP(), INTERVAL $age SECOND)") . ')'
    );
};
$both = function ($node, $sha, $http, $https, $age, $pin = null) use ($row) {
    $row($node, 'bzImage', $sha, $http, $https, $age, $pin);
    $row($node, 'init.xz', 'aa' === $sha ? 'bb' : $sha, $http, $https, $age, $pin);
};
foreach (range(1, 9) as $id) {
    $node($id);
}
$both(1, 'aa', 1, 0, 60);                  // ready over http
$both(2, 'aa', 0, 1, 60);                  // ready over https, with the node's pin
$both(3, 'zz', 1, 1, 60);                  // a different checksum
$both(4, 'aa', 0, 0, 60);                  // the master proved neither scheme
$both(5, 'aa', 1, 1, 10801);               // stale
$both(6, 'aa', 1, 1, null);                // never checked
$row(7, 'bzImage', 'aa', 1, 1, 60);        // only one of the two files
$both(8, 'aa', 0, 1, 60, $pinB);           // proved over a pin the node no longer has
$both(9, 'aa', 1, 1, 10790);               // just inside the window
$t->check(
    'readyNodeIDs() lists the nodes with every file at the master checksum, a proven scheme, a fresh check and the live pin: '
    . 'just inside the window is fresh; stale, unchecked, one-file, mismatched and re-keyed rows are not',
    [1, 2, 9] === $ready(range(1, 9), 10800)
);
$t->check('a shorter window drops the node at the old boundary', [1, 2] === $ready(range(1, 9), 3600));
$t->check('only the asked nodes are judged', [2] === $ready([2, 3], 10800));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmTlsPin` = '$pinB' WHERE `ngmID` IN (2, 8)");
$t->check(
    'the node pin changing after the probe drops node 2 (proved over the old pin) and admits node 8 (proved over the new one)',
    [1, 8, 9] === $ready(range(1, 9), 10800)
);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 0 WHERE `ngmID` = 8');
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = 0 WHERE `ngmID` = 1');
$t->check('a node without serveHttps or a disabled node does not count', [9] === $ready(range(1, 9), 10800));
// The page reads this, not a second rule of its own.
$netscopes = bootMethodBody($pageSrc, '_scopeRows');
$t->check(
    'the page asks SiteBootFiles::readyNodeIDs() and has no window of its own',
    false !== strpos($netscopes, 'SiteBootFiles::readyNodeIDs(')
    && false === strpos($netscopes, 'AgentReleaseSync')
    && 1 !== preg_match('/\b3\s*\*/', $netscopes)
);

$t->finish();
