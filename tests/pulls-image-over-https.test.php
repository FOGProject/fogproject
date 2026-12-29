<?php
/**
 * Which images a storage node pulls over HTTPS, and the master's skip of
 * exactly those targets (ADR 0046, step 2).
 *
 * StorageNode::pullEligible() is the one rule the master, the node and
 * service/content.php ask. It is driven here over a fake database that
 * answers each query the way the SQL would. Starting from an eligible case,
 * each condition is flipped alone and must turn the answer false:
 *
 *  - the node: enabled, not a master, pullHttps = 1;
 *  - the group's master: enabled, serveHttps = 1, a non-empty tlsPin;
 *  - the image: enabled, toReplicate = 1, associated with the node's group;
 *  - a Verified imageVerifications row for the master at the image's
 *    current generation.
 *
 * Then the master side: FOGService::pullingNodeIDs() (lifted) names exactly
 * the nodes whose predicate is true, and the REAL replicateItems() (lifted by
 * tests/lib/replicate-items-harness.php) starts no FTP connection and no
 * lftp for them, logs one line for each, and pushes to every other target
 * as before.
 *
 * Usage: php tests/pulls-image-over-https.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('pulls-image-over-https');

use FOG\Items\StorageNode;

$t = new FogChecks();

// ---------------------------------------------------------------------------
// 1. The predicate.
// ---------------------------------------------------------------------------
$base = [
    'nodes' => [
        // Group 1: master 5, node 7. A second, later master 6 that a group
        // should not hold, to pin the lowest-id choice.
        5 => ['ngmID' => 5, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '1', 'ngmPullHttps' => 0, 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.5', 'ngmWebroot' => 'fog', 'ngmServeHttps' => 1, 'ngmTlsPin' => str_repeat('A', 43) . '='],
        6 => ['ngmID' => 6, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '1', 'ngmPullHttps' => 0, 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.6', 'ngmWebroot' => 'fog', 'ngmServeHttps' => 0, 'ngmTlsPin' => ''],
        7 => ['ngmID' => 7, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '0', 'ngmPullHttps' => 1, 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.7', 'ngmWebroot' => 'fog', 'ngmServeHttps' => 0, 'ngmTlsPin' => ''],
        // A disabled master and a disabled node of the group, which no
        // answer names.
        4 => ['ngmID' => 4, 'ngmIsEnabled' => '0', 'ngmIsMasterNode' => '1', 'ngmPullHttps' => 0, 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.4', 'ngmWebroot' => 'fog', 'ngmServeHttps' => 1, 'ngmTlsPin' => 'pin'],
        8 => ['ngmID' => 8, 'ngmIsEnabled' => '0', 'ngmIsMasterNode' => '0', 'ngmPullHttps' => 1, 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.8', 'ngmWebroot' => 'fog', 'ngmServeHttps' => 0, 'ngmTlsPin' => ''],
    ],
    'images' => [
        10 => ['imageEnabled' => 1, 'imageReplicate' => 1, 'imageGeneration' => 4, 'imageDataState' => 0],
    ],
    'assoc' => [[10, 1]],
    'verify' => [[10, 5, 4, 'verified']],
];
$db = $base;
$rows = function (string $sql, array $binds) use (&$db): array {
    FogFakeDb::assertBindable($sql, $binds);
    if (false !== strpos($sql, 'FROM `nfsGroupMembers`') && isset($binds[':group'])) {
        // WHERE group, master '1', enabled '1' ORDER BY ngmID LIMIT 1.
        $out = [];
        foreach ($db['nodes'] as $id => $r) {
            if ($r['ngmGroupID'] === $binds[':group'] && '1' === $r['ngmIsMasterNode'] && '1' === $r['ngmIsEnabled']) {
                $out[$id] = $r;
            }
        }
        ksort($out);
        return array_slice(array_values($out), 0, 1);
    }
    if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
        $r = $db['nodes'][$binds[':id']] ?? null;
        return $r ? [$r] : [];
    }
    if (false !== strpos($sql, 'FROM `images`')) {
        $r = $db['images'][$binds[':id']] ?? null;
        return $r ? [$r] : [];
    }
    if (false !== strpos($sql, 'FROM `imageGroupAssoc`')) {
        return in_array([$binds[':image'], $binds[':group']], $db['assoc'], true) ? [['igaID' => 1]] : [];
    }
    if (false !== strpos($sql, 'FROM `imageVerifications`')) {
        $ok = false !== strpos($sql, "`ivState` = 'verified'")
            && in_array([$binds[':image'], $binds[':node'], $binds[':gen'], 'verified'], $db['verify'], true);
        return $ok ? [['ivID' => 1]] : [];
    }
    throw new \LogicException('unexpected query: ' . $sql);
};
// The real methods are called by reflection: the tests/ phpstan pass sees
// the stand-in FOG\Items\StorageNode classes other tests declare, which do
// not have them.
$call = function (string $method, ?object $on, array $args) {
    return (new \ReflectionMethod(StorageNode::class, $method))->invokeArgs($on, $args);
};
$eligible = function () use ($rows, $call) {
    return $call('pullEligible', null, [7, 10, $rows]);
};

$t->check('the base case is eligible', true === $eligible());

$flips = [
    'the node is disabled' => function (&$d) {
        $d['nodes'][7]['ngmIsEnabled'] = '0';
    },
    'the node is a master' => function (&$d) {
        $d['nodes'][7]['ngmIsMasterNode'] = '1';
    },
    'the node has pullHttps = 0' => function (&$d) {
        $d['nodes'][7]['ngmPullHttps'] = 0;
    },
    'the node record is missing' => function (&$d) {
        unset($d['nodes'][7]);
    },
    'the node ip is a host name' => function (&$d) {
        $d['nodes'][7]['ngmHostname'] = 'node7.lab.local';
    },
    'the master is disabled (the other master serves nothing)' => function (&$d) {
        $d['nodes'][5]['ngmIsEnabled'] = '0';
    },
    'the group has no master' => function (&$d) {
        $d['nodes'][5]['ngmIsMasterNode'] = '0';
        $d['nodes'][6]['ngmIsMasterNode'] = '0';
    },
    'the master has serveHttps = 0' => function (&$d) {
        $d['nodes'][5]['ngmServeHttps'] = 0;
    },
    'the master has no tlsPin' => function (&$d) {
        $d['nodes'][5]['ngmTlsPin'] = '';
    },
    'the master tlsPin is blank' => function (&$d) {
        $d['nodes'][5]['ngmTlsPin'] = '  ';
    },
    'the image is disabled' => function (&$d) {
        $d['images'][10]['imageEnabled'] = 0;
    },
    'the image does not replicate' => function (&$d) {
        $d['images'][10]['imageReplicate'] = 0;
    },
    'the image is missing' => function (&$d) {
        unset($d['images'][10]);
    },
    'the image is not associated with the group' => function (&$d) {
        $d['assoc'] = [[10, 2]];
    },
    'the master has no Verified row' => function (&$d) {
        $d['verify'] = [];
    },
    'the master row is Failed' => function (&$d) {
        $d['verify'] = [[10, 5, 4, 'failed']];
    },
    'the master row is Pending' => function (&$d) {
        $d['verify'] = [[10, 5, 4, 'pending']];
    },
    'the master row is for an older generation' => function (&$d) {
        $d['verify'] = [[10, 5, 3, 'verified']];
    },
    'only another node has a Verified row' => function (&$d) {
        $d['verify'] = [[10, 7, 4, 'verified']];
    },
    'the image was recaptured since' => function (&$d) {
        $d['images'][10]['imageGeneration'] = 5;
    },
    // The imaging engine of the image was changed (#3690).
    'the image waits for data (state 1)' => function (&$d) {
        $d['images'][10]['imageDataState'] = 1;
    },
    'the image cannot be used now (state 2)' => function (&$d) {
        $d['images'][10]['imageDataState'] = 2;
    },
];
foreach ($flips as $label => $flip) {
    $db = $base;
    $flip($db);
    $t->check("not eligible: $label", false === $eligible());
}
// A database gives the column as a string.
$db = $base;
$db['images'][10]['imageDataState'] = '0';
$t->check('eligible: the image is in state 0', true === $eligible());
// The stand-in answers any column, so the statement itself must ask for this
// one.
$asked = '';
$call('pullEligible', null, [7, 10, function (string $sql, array $binds) use ($rows, &$asked) {
    if (false !== strpos($sql, 'FROM `images`')) {
        $asked = $sql;
    }
    return $rows($sql, $binds);
}]);
$t->check('pullEligible() selects imageDataState', false !== strpos($asked, '`imageDataState`'));
$db = $base;
$db['nodes'][5]['ngmIsEnabled'] = '0';
$db['nodes'][6]['ngmServeHttps'] = 1;
$db['nodes'][6]['ngmTlsPin'] = 'pin';
$db['verify'] = [[10, 6, 4, 'verified']];
$t->check('a disabled master is skipped: the next enabled master is the master', true === $eligible());
$db = $base;
$t->check(
    'groupMasterRow() takes the enabled master with the lowest id',
    5 === (int)($call('groupMasterRow', null, [1, $rows])['ngmID'] ?? 0)
);

// The instance method asks the same rule over the database.
$fake = FogTestHarness::fakeDb();
$fake->responder = function ($sql, $params) use ($rows) {
    // FOGController::get() asks FOG_LOG_INFO; no setting is set here.
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        return [];
    }
    return $rows($sql, $params);
};
$node = (new \ReflectionClass(StorageNode::class))->newInstanceWithoutConstructor();
$data = new \ReflectionProperty(\FOG\Base\FOGController::class, 'data');
$data->setAccessible(true);
$data->setValue($node, ['id' => 7]);
$image = (new \ReflectionClass(\FOG\Items\Image::class))->newInstanceWithoutConstructor();
$data->setValue($image, ['id' => 10]);
$db = $base;
$t->check('pullsImageOverHttps() is true for the eligible case', true === $call('pullsImageOverHttps', $node, [$image]));
$db['nodes'][7]['ngmPullHttps'] = 0;
$t->check('pullsImageOverHttps() follows the database', false === $call('pullsImageOverHttps', $node, [$image]));
$db = $base;

// ---------------------------------------------------------------------------
// 2. pullingNodeIDs(): the nodes of the group whose predicate is true.
// ---------------------------------------------------------------------------
$svcFile = dirname(__DIR__) . '/packages/web/src/Service/FOGService.php';
eval(
    "namespace FOGPullTest;\n"
    . "class Route {\n"
    . "    public static \$finds = [];\n"
    . "    public static function getIds(\$c, \$f) { self::\$finds[] = [\$c, \$f]; return [2, 3, 4]; }\n"
    . "}\n"
    . "class StorageNode {\n"
    . "    public static \$pulls = [];\n"
    . "    private \$id;\n"
    . "    public function __construct(\$id) { \$this->id = (int)\$id; }\n"
    . "    public function pullsImageOverHttps(\$o) { return !empty(self::\$pulls[\$this->id]); }\n"
    . "}\n"
    . "class Svc {\n"
    . "    public static function shortName(\$o) { return \$o->type; }\n"
    . "    public function ids(\$g, \$o) { return \$this->pullingNodeIDs(\$g, \$o); }\n"
    . FogTestHarness::liftMethod($svcFile, 'pullingNodeIDs')
    . "}\n"
);
$liftSvc = new \FOGPullTest\Svc();
\FOGPullTest\StorageNode::$pulls = [3 => true];
$t->check(
    'pullingNodeIDs() names the nodes whose predicate is true',
    [3] === $liftSvc->ids(1, (object)['type' => 'Image'])
);
$t->check(
    'pullingNodeIDs() asks only enabled pullHttps nodes of the group',
    [['storagenode', ['storagegroupID' => 1, 'isEnabled' => 1, 'pullHttps' => 1]]] === \FOGPullTest\Route::$finds
);
\FOGPullTest\Route::$finds = [];
$t->check(
    'pullingNodeIDs() names none for a snapin or a sync item',
    [] === $liftSvc->ids(1, (object)['type' => 'Snapin'])
    && [] === $liftSvc->ids(1, (object)['type' => 'SyncPath'])
    && [] === \FOGPullTest\Route::$finds
);

// ---------------------------------------------------------------------------
// 3. The master skips exactly those targets (the real replicateItems()).
// ---------------------------------------------------------------------------
ReplicateItemsHarness::load(
    "    public \$_link;\n"
    . "    public \$cwd = '';\n"
    . "    public \$hosts = [];\n"
    . "    public function connect() { \$this->hosts[] = \$this->host; \$this->_link = \$this; return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 1; }\n"
    . "    public function delete(\$p) { }\n"
    . "    public function chdirStub(\$p) { \$this->cwd = \$p; return true; }\n"
    . "    public function pwdStub() { return \$this->cwd; }\n"
    . "    public function rawlist(\$arg) { return []; }\n"
);
// A unique folder: tempnam() reserves the name, the folder sits beside it.
$reserved = tempnam(sys_get_temp_dir(), 'fog-pull-skip-');
$work = $reserved . '.d';
mkdir($work . '/ftp/img', 0777, true);
file_put_contents($work . '/ftp/img/d1.img', 'x');
register_shutdown_function(function () use ($work, $reserved) {
    @unlink($work . '/ftp/img/d1.img');
    @rmdir($work . '/ftp/img');
    @rmdir($work . '/ftp');
    @rmdir($work);
    @unlink($reserved);
});
$mk = function ($id, $master) use ($work) {
    return (object)[
        'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
        'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
        'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
        'ftppath' => $master ? $work . '/ftp' : '/images', 'snapinpath' => '/s'
    ];
};
\FOGTest\Route::$nodes = [1 => $mk(1, true), 2 => $mk(2, false), 3 => $mk(3, false), 4 => $mk(4, false)];
\FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
$item = new \FOGTest\Item('Image', ['id' => 10, 'name' => 'img', 'path' => 'img', 'storagegroups' => [1], 'generation' => 3]);
$push = function (array $pullIDs) use ($item) {
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$FOGFTP = new \FOGTest\Ftp();
    $svc = new \FOGTest\Svc();
    @$svc->replicateItems(1, 1, $item, false, true, $pullIDs);
    return $svc;
};

$svc = $push([]);
$t->check(
    'no node pulls: every target is pushed over FTP, as before',
    ['10.0.0.2', '10.0.0.3', '10.0.0.4'] === \FOGTest\Svc::$FOGFTP->hosts
    && 3 === count($svc->startedArgv)
    && [] === preg_grep('/pulls over HTTPS/', \FOGTest\Svc::$out)
);
$svc = $push([3]);
$t->check(
    'node 3 pulls: no FTP connection to it',
    ['10.0.0.2', '10.0.0.4'] === \FOGTest\Svc::$FOGFTP->hosts
);
$t->check(
    'node 3 pulls: lftp starts for the other two targets only',
    2 === count($svc->startedArgv)
    && 1 === count(preg_grep('/10\.0\.0\.2/', $svc->started))
    && 1 === count(preg_grep('/10\.0\.0\.4/', $svc->started))
    && [] === preg_grep('/10\.0\.0\.3/', $svc->started)
);
$t->check(
    'node 3 pulls: one log line names it',
    [' * Image img: node3 pulls over HTTPS, no FTP push']
        === array_values(preg_grep('/pulls over HTTPS/', \FOGTest\Svc::$out))
);
// A push that began before node 3 could pull is still running then. It must
// stop, or it writes into the folder that holds the pulled, verified copy.
$t->check(
    'node 3 pulls: a push to it that still runs is stopped, and no other push',
    [['node', 'Image:img', 2]] === $svc->stopped
);
// The box is on but the node is registered by host name: the real
// pullEligible() says no, so the node is not a pulling id and keeps its FTP
// push. Node 7 of the eligibility fixture stands for target 3 here.
$db = $base;
$db['nodes'][7]['ngmHostname'] = 'node7.lab.local';
$svc = $push($eligible() ? [3] : []);
$t->check(
    'box on, node ip a host name: not eligible, and the FTP push to it is not skipped',
    false === $eligible()
    && ['10.0.0.2', '10.0.0.3', '10.0.0.4'] === \FOGTest\Svc::$FOGFTP->hosts
    && 1 === count(preg_grep('/10\.0\.0\.3/', $svc->started))
);
$db = $base;
$svc = $push([2, 3, 4]);
$t->check(
    'every target pulls: no FTP connection and no lftp',
    [] === \FOGTest\Svc::$FOGFTP->hosts && [] === $svc->startedArgv
    && 3 === count(preg_grep('/pulls over HTTPS, no FTP push/', \FOGTest\Svc::$out))
);

$t->finish();
