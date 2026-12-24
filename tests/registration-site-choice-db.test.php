<?php
/**
 * Full registration asks for a site, and offers only the sites that no
 * address can choose (#3688).
 *
 * FOS asks the question that the retired Location plugin answered. The
 * callers have no login, so what these endpoints say and accept is the whole
 * risk: a list that names more than the sites with no network, or a posted
 * value that pins a host to anything else.
 *
 * WHAT THIS DRIVES. The real service files, each in a php-cgi child, against
 * real tables:
 *   - locationcheck.php answers '##' only when a site has no network;
 *   - locationlisting.php names those sites and nothing else, in the text
 *     FOS parses, and answers nothing when there is none;
 *   - oucheck.php and oulisting.php answer nothing, and write no PHP error;
 *   - imagelisting.php still answers as before;
 *   - auto.register.php pins a new host to a posted site with no network, and
 *     ignores every other value: the host is still registered;
 *   - a host that exists already keeps its site;
 *   - quick registration ignores the value;
 *   - hostinfo.php gives the deploy of that registration the site's node.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_named_<pid>, made by
 * tests/lib/named-schema-db.php.
 *
 * Usage: php tests/registration-site-choice-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP registration site choice: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
require __DIR__ . '/lib/portable-create.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const HOSTTOKEN = 'ab12ab12ab12ab12ab12ab12ab12ab12';

FogTestHarness::boot('registration-site-choice-db');

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    $name = (string)getenv('SITE_DB');
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $pdo = new \PDO(
        preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')) . ";dbname=$name",
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec("SET SESSION sql_mode = ''");
    foreach (['_link' => $pdo, '_dbName' => $name] as $property => $value) {
        $ref = new \ReflectionProperty(\FOG\Db\PDODB::class, $property);
        if (PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }
        $ref->setValue(null, $value);
    }
    define('DATABASE_NAME', $name);
    define('FOG_VERSION', '1.9.0-test');
    define('FOG_CHANNEL', 'test');
    $db = new \FOG\Db\PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    // hostinfo.php uses the global handle for the host token.
    $GLOBALS['DB'] = $db;
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '198.51.100.40');
    // LoadGlobals makes the SSH handle. This one reaches no node, and stdClass
    // takes the properties that callers set.
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class () extends \stdClass {
        public function connect()
        {
            throw new \Exception('no SSH in this test');
        }
    });
    // Both nodes answer the online check without a probe.
    FogTestHarness::setStatic('FOGBase', 'ips', ['192.0.2.10', '192.0.2.11']);
    // The entry point requires commons/base.inc.php relative to the current
    // directory. The harness has booted already, so that file is empty here.
    $root = sys_get_temp_dir() . '/fog-site-choice-' . getmypid();
    mkdir("$root/service", 0700, true);
    mkdir("$root/commons", 0700, true);
    file_put_contents("$root/commons/base.inc.php", "<?php\n");
    chdir("$root/service");
    register_shutdown_function(static function () use ($root) {
        unlink("$root/commons/base.inc.php");
        chdir(sys_get_temp_dir());
        rmdir("$root/service");
        rmdir("$root/commons");
        rmdir($root);
    });
    require dirname(__DIR__) . '/packages/web/service/' . basename((string)getenv('SITE_ENTRY'));
    exit;
}

// ----------------------------------------------------------------------- test

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the registration site choice cases did not run');
    echo "SKIP: no php-cgi binary, so the registration site choice cases were not run\n";
    $t->finish();
}

$pdo = namedDbOpen();
$name = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}
$pdo->exec("SET SESSION sql_mode = ''");

$password = 'site-choice-test';
$pdo->prepare("INSERT INTO users (uId, uName, uPass, uType) VALUES (3, 'technician', ?, 0)")
    ->execute([password_hash($password, PASSWORD_DEFAULT)]);
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (1, 'technician')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (1, 'host.create'), (1, 'tasktype.1')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (1, 3)');
$settings = [
    'FOG_REGISTRATION_ENABLED' => '1',
    'FOG_HOST_IDENTIFY_SMBIOS' => 'off',
    'FOG_QUICKREG_AUTOPOP' => '0',
    'FOG_WEB_HOST' => '192.0.2.10',
    'FOG_WEB_ROOT' => '/fog/',
    'FOG_USED_TASKS' => '1,15,17',
    'IMAGEVERIFYDEPLOYPOLICY' => 'off',
    'FOG_TFTP_PXE_KERNEL' => 'bzImage',
    'FOG_PXE_BOOT_IMAGE' => 'init.xz',
];
foreach ($settings as $key => $value) {
    $pdo->prepare('INSERT INTO globalSettings (settingKey, settingValue) VALUES (?, ?)')->execute([$key, $value]);
}
$pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES (1, 'Queued')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (1, 'Deploy', 'download', 'fog', 'type=down')");
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) '
    . "VALUES (1, 'Everything', 'all')"
);
$pdo->exec("INSERT INTO os (osID, osName) VALUES (9, 'Test OS')");
$pdo->exec(
    'INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, '
    . "imageEngine, imageEnabled) VALUES (10, 'test-image', 'test-image', 1, 1, 9, 'partclone', 1)"
);
// Node 7 is in the image's primary group. Node 8 is the site's, in another
// group of the image, so only a site rule can choose it.
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'main'), (2, 'branch')");
foreach ([7 => [1, '192.0.2.10'], 8 => [2, '192.0.2.11']] as $id => $node) {
    $pdo->prepare(
        'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmIsMasterNode, ngmGroupID, ngmRootPath, '
        . 'ngmFTPPath, ngmIsEnabled, ngmHostname, ngmUser, ngmPass, ngmMaxClients) '
        . "VALUES (?, ?, '1', ?, '/images', '/images', '1', ?, 'fog', 'fog', 10)"
    )->execute([$id, "node$id", $node[0], $node[1]]);
}
$pdo->exec(
    'INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 1, 1), (10, 2, 0)'
);

// The child does not inherit the environment.
$env = ['SITE_DB' => $name];
foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS'] as $key) {
    if (false !== getenv($key)) {
        $env[$key] = getenv($key);
    }
}
$request = static function (string $entry, ?array $post = null) use ($env): array {
    return problemCgi(
        __FILE__,
        'run',
        $env + [
            'SITE_ENTRY' => $entry,
            'REQUEST_METHOD' => null === $post ? 'GET' : 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_HOST' => '192.0.2.10',
        ],
        http_build_query($post ?? [])
    );
};
// The exact body, a 200, and no PHP error in the log. FOG's own log lines
// about the harness (no session directory, no SSH handle) are not errors.
$answers = static function (string $label, string $expected, array $reply) use ($t): void {
    $t->check(
        $label . ': ' . $reply['status'] . ' ' . var_export($reply['body'], true) . ' ' . $reply['log'],
        200 === $reply['status'] && $expected === $reply['body'] && false === strpos($reply['log'], '] PHP ')
    );
};
$scope = static function (int $id, string $label, ?string $network) use ($pdo): void {
    $pdo->prepare(
        'INSERT INTO networkScopes (nsID, nsName, nsDescription, nsKind, nsNetwork, nsPrefix, nsRangeStart, '
        . "nsRangeEnd, nsEnabled) VALUES (?, ?, 'not for a caller with no login', 'proxy', ?, ?, '', '', 0)"
    )->execute([$id, $label, $network, null === $network ? null : 24]);
};

// --- what a caller with no login can read -----------------------------------

$answers('no site: the check answers nothing', '', $request('locationcheck.php'));
$answers('no site: the listing answers nothing', '', $request('locationlisting.php'));
$scope(3, 'Has a network', '10.1.2.0');
$answers('only a site with a network: the check answers nothing', '', $request('locationcheck.php'));
$answers('only a site with a network: the listing answers nothing', '', $request('locationlisting.php'));
$scope(5, 'West', null);
$scope(6, 'East', null);
// Real names a person can type. FOS reads \c as "stop here" and \n as a line.
$scope(7, 'Bldg\cluster', null);
$scope(8, 'HQ\north', null);
$pdo->exec('INSERT INTO networkScopeNodes (nsnScopeID, nsnNodeID) VALUES (3, 8), (5, 8)');
$answers('a site with no network: the check answers ##', '##', $request('locationcheck.php'));
$listing = $request('locationlisting.php');
$answers(
    'the listing is the ID and the name of the sites with no network, by name',
    '\tID# 7\t-\tBldg\\\\cluster\n\tID# 6\t-\tEast\n\tID# 8\t-\tHQ\\\\north\n\tID# 5\t-\tWest\n',
    $listing
);
// fog.man.reg expands the text with echo -e and reads each line with this.
$items = [];
$expanded = (string)shell_exec('bash -c ' . escapeshellarg('echo -e "$1"') . ' _ ' . escapeshellarg($listing['body']));
foreach (explode("\n", $expanded) as $line) {
    if (preg_match('/ID# ([0-9]+)[[:space:]]+-[[:space:]]+(.*)$/', $line, $m)) {
        $items[$m[1]] = $m[2];
    }
}
$t->check(
    'FOS reads every site from it, also a name with a backslash',
    ['7' => 'Bldg\cluster', '6' => 'East', '8' => 'HQ\north', '5' => 'West'] == $items
);

$answers('no OU plugin: the check answers nothing', '', $request('oucheck.php'));
$answers('no OU plugin: the listing answers nothing', '', $request('oulisting.php'));
$answers('the image listing is as before', '\tID# 10\t-\ttest-image\n', $request('imagelisting.php'));

// --- what a caller with no login can set -------------------------------------

$count = 0;
/**
 * One full registration as fog.man.reg posts it: `echo value | base64`.
 */
$register = static function (?string $location, array $more = []) use ($request, $pdo, &$count): array {
    $count++;
    $host = 'site-choice-' . $count;
    $post = array_map(
        static function (string $value): string {
            return base64_encode($value . "\n");
        },
        $more + [
            'advanced' => '1',
            'host' => $host,
            'mac' => sprintf('02:00:00:00:36:%02x', $count),
            'imageid' => '10',
            'doimage' => '0',
        ]
    );
    if (null !== $location) {
        $post['location'] = $location;
    }
    $reply = $request('auto.register.php', $post);
    $row = $pdo->query("SELECT hostID, hostSiteScopeID FROM hosts WHERE hostName = '$host'")
        ->fetch(\PDO::FETCH_ASSOC);
    return [
        'reply' => $reply,
        'mac' => sprintf('02:00:00:00:36:%02x', $count),
        'id' => (int)($row['hostID'] ?? 0),
        'site' => $row ? $row['hostSiteScopeID'] : 'no host',
    ];
};
$encode = static function (string $value): string {
    return base64_encode($value . "\n");
};
$done = 'Done, without imaging!';

$pinned = $register($encode('5'));
$answers('a site with no network: registered', $done, $pinned['reply']);
$t->check('the new host is pinned to it: ' . var_export($pinned['site'], true), 5 === (int)$pinned['site']);

foreach ([
    'the field is not sent' => null,
    'an empty value (the question was not asked)' => '',
    'the bare 0 that FOS sends for a blank answer' => '0',
    'an encoded 0' => $encode('0'),
    'an ID that no site has' => $encode('99'),
    'a site WITH a network' => $encode('3'),
    'a negative ID' => $encode('-5'),
    'an ID with text after it' => $encode('5 OR 1=1'),
    'a decimal' => $encode('5.0'),
    'a number past the integer range' => $encode('99999999999999999999999'),
    'a name' => $encode('West'),
] as $label => $value) {
    $case = $register($value);
    $answers($label . ': registered', $done, $case['reply']);
    $t->check($label . ': no site: ' . var_export($case['site'], true), $case['id'] > 0 && null === $case['site']);
}

// An existing host keeps its site, whatever is posted for its MAC.
$again = $request('auto.register.php', [
    'advanced' => $encode('1'),
    'host' => $encode('renamed'),
    'mac' => $encode($pinned['mac']),
    'imageid' => $encode('10'),
    'doimage' => $encode('0'),
    'location' => $encode('6'),
]);
$t->check(
    'a registered host keeps its site: ' . $again['body'],
    5 === (int)$pdo->query('SELECT hostSiteScopeID FROM hosts WHERE hostID = ' . $pinned['id'])->fetchColumn()
    && 0 === (int)$pdo->query("SELECT COUNT(*) FROM hosts WHERE hostName = 'renamed'")->fetchColumn()
);

// Quick registration has no such question.
$request('auto.register.php', ['mac' => $encode('02:00:00:00:36:f0'), 'location' => $encode('5')]);
$quick = $pdo->query("SELECT hostSiteScopeID FROM hosts WHERE hostName = '0200000036f0'")->fetchAll(\PDO::FETCH_COLUMN);
$t->check('quick registration ignores the value: ' . json_encode($quick), [null] === $quick);

// --- the deploy at the end of the registration -------------------------------

$login = ['username' => 'technician', 'password' => $password, 'doimage' => '1'];
/**
 * The storage that FOS gets for the deploy it runs in the same boot, and the
 * node and group its task then records.
 */
$deploy = static function (array $case) use ($request, $pdo): array {
    $pdo->prepare('UPDATE hosts SET hostInfoKey = ?, hostInfoLock = 1, hostInfoLockTime = ? WHERE hostID = ?')
        ->execute([hash('sha256', HOSTTOKEN), time(), $case['id']]);
    $reply = $request('hostinfo.php', ['mac' => $case['mac'], 'hosttoken' => HOSTTOKEN]);
    preg_match('/export storage=\'(.*)\'$/m', $reply['body'], $m);
    $task = $pdo->query('SELECT taskNFSMemberID, taskNFSGroupID FROM tasks WHERE taskHostID = ' . $case['id'])
        ->fetch(\PDO::FETCH_NUM);
    return [$m[1] ?? $reply['body'] . $reply['log'], array_map('intval', (array)$task)];
};
$case = $register($encode('5'), $login);
$answers('a registration that deploys at a site', 'Done, with imaging', $case['reply']);
$got = $deploy($case);
$t->check(
    'the deploy uses the node of the site: ' . json_encode($got),
    ['192.0.2.11:/images/', [8, 2]] === $got
);
$case = $register($encode('3'), $login);
$answers('a registration that deploys with a refused site', 'Done, with imaging', $case['reply']);
$got = $deploy($case);
$t->check(
    'the deploy uses the usual node: ' . json_encode($got),
    ['192.0.2.10:/images/', [7, 1]] === $got
);

$t->finish();
