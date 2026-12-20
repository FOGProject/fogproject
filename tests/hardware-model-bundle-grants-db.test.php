<?php
/**
 * A hardware model grants bundles (#3178), against a real scratch database.
 *
 * A grant is one row of `hardwareModelBundleAssoc`: a model, a bundle, and an
 * optional image OS. It reaches every host of the model, in every site. Two
 * halves, each through the real code:
 *
 * RESOLVER (in this process, over a real PDO handle)
 *  - a host gets its own bundles, then its groups', then its model's, and a
 *    bundle granted twice keeps its first position;
 *  - a grant with no OS (NULL) reaches every host of the model;
 *  - a grant that names an OS reaches only a host whose image has that OS;
 *    a host with no image is not reached;
 *  - a host with no model, and a model with no grant, get nothing from it.
 *
 * ACCESS (the real router, one php-cgi child per request)
 *  - the guard inputs of the plan: who asks (an unbounded caller needs both
 *    bundle.edit and hardwaremodel.edit; a site-bounded caller is refused on
 *    create, edit and delete), two at once (the unique key refuses the same
 *    model and bundle twice, 409, and nothing is duplicated), and the edges
 *    (an empty, zero or absent osID is stored NULL; an osID that is not a
 *    whole number is a 400);
 *  - a bounded caller cannot add an item to, or delete, a bundle that a
 *    model grants, and cannot delete a model that grants bundles;
 *  - deleting a model or a bundle removes its grants.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-bundle-grants-db.test.php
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

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Called by apiRouteChild() before the request runs.
 *
 * SNAP_BOUND_HOSTS=<ids>: the caller is bounded to those hosts, as a site
 * plugin's API_SCOPE_IDS answer bounds them. Authorization::scopedObjectIDs()
 * then returns the list, so the caller is a site-bounded caller.
 *
 * @param object $db the fake database (unused: the child has a real one)
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    $bound = array_filter(
        array_map('intval', explode(',', (string)getenv('SNAP_BOUND_HOSTS')))
    );
    if (!$bound) {
        return;
    }
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        new class ($bound) extends \FOG\Base\HookManager {
            private $_bound;

            public function __construct(array $bound)
            {
                parent::__construct();
                $this->_bound = $bound;
            }

            public function processEvent($event, $arguments = [])
            {
                if ('API_SCOPE_IDS' === $event
                    && 'host' === $arguments['classname']
                ) {
                    $arguments['ids'] = $this->_bound;
                    return;
                }
                parent::processEvent($event, $arguments);
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model bundle grants db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

// The foreign keys of group 25, read from the reconciler's own declaration:
// the manifest creates tables without them.
$declared = 0;
foreach (require dirname(__DIR__) . '/packages/web/commons/schema-constraints.php' as $fk) {
    if ('hardwareModelBundleAssoc' !== $fk['child']) {
        continue;
    }
    ++$declared;
    $pdo->exec(
        'ALTER TABLE `' . $fk['child'] . '` ADD CONSTRAINT `fk_' . $fk['child'] . '_' . $fk['column'] . '` '
        . 'FOREIGN KEY (`' . $fk['column'] . '`) REFERENCES `' . $fk['parent'] . '` (`' . $fk['pcolumn'] . '`) '
        . 'ON DELETE ' . $fk['action']
    );
}
$t->check('the constraint map declares the three keys of the grant table', 3 === $declared);

// --- the world ----------------------------------------------------------------
// os 1 exists from the rig. 2 is Windows, 3 is Linux.
$pdo->exec("INSERT INTO `os` (`osID`, `osName`, `osDescription`) VALUES (2, 'Windows', 'd'), (3, 'Linux', 'd')");
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, "
    . "`imagePartitionTypeID`, `imageOSID`) "
    . "VALUES (1, 'win-image', 'win', 1, 1, 2), (2, 'lin-image', 'lin', 1, 1, 3)"
);
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'M1'), (2, 'M2'), (3, 'M3')");
// Bundles 51 to 54 each hold one snapin (5100 to 5400). Bundle 60 is granted
// by nobody.
foreach ([51, 52, 53, 54, 55, 60] as $b) {
    $pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES ($b, 'bundle-$b')");
    $pdo->exec(
        "INSERT INTO `bundleItems` (`biBundleID`, `biType`, `biItemID`, `biSequence`) "
        . "VALUES ($b, 'snapin', " . ($b * 100) . ', 1)'
    );
}
// Hosts: 10 Windows image, 11 Linux image, 12 no image, 13 no model, 14 a
// model with no grant, 15 Windows image with a host and a group grant.
$hosts = [
    [10, 1, 1], [11, 1, 2], [12, 1, null], [13, null, 1], [14, 2, 1], [15, 1, 1],
];
foreach ($hosts as $h) {
    $pdo->prepare(
        'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostImage`) VALUES (?, ?, ?, ?)'
    )->execute([$h[0], 'host-' . $h[0], $h[1], $h[2]]);
}
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g1')");
$pdo->exec("INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (15, 1)");
// Host 15 gets 54 directly and 53 from its group, so the model grants of 53
// and 54 are duplicates and 51 and 52 come after them.
$pdo->exec("INSERT INTO `bundleAssoc` (`baHostID`, `baBundleID`, `baSequence`) VALUES (15, 54, 1)");
$pdo->exec("INSERT INTO `groupBundleAssoc` (`gbaGroupID`, `gbaBundleID`, `gbaSequence`) VALUES (1, 53, 1)");
// Model 1 grants, in hmbaID order: 51 any OS, 52 Windows only, 53 any, 54 any.
$pdo->exec(
    'INSERT INTO `hardwareModelBundleAssoc` (`hmbaID`, `hmbaModelID`, `hmbaBundleID`, `hmbaOSID`) VALUES '
    . '(1, 1, 51, NULL), (2, 1, 52, 2), (3, 1, 53, NULL), (4, 1, 54, NULL)'
);

// --- the resolver ---------------------------------------------------------------
/**
 * The `self::$DB` the resolver talks to, over a real PDO handle. Mirrors the
 * PDODB contract the resolver depends on: ->error is a message on failure and
 * false on success.
 */
class GrantsTestDB
{
    public $pdo;
    public $error = false;
    private $_stmt = null;

    public function __construct(\PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function query($sql = null, $data = [], $params = [])
    {
        $this->error = false;
        $this->_stmt = null;
        try {
            $this->_stmt = $this->pdo->prepare((string)$sql);
            $this->_stmt->execute($params ?: null);
        } catch (\PDOException $e) {
            $this->_stmt = null;
            $this->error = $e->getMessage();
        }
        return $this;
    }

    public function fetch($type = null, $fetchType = null, $params = false)
    {
        return $this;
    }

    public function get($key = null)
    {
        return null === $this->_stmt ? null : $this->_stmt->fetchAll(\PDO::FETCH_ASSOC);
    }
}

$dbProp = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'DB');
$dbProp->setAccessible(true);
$previousDb = $dbProp->getValue();
$dbProp->setValue(null, new GrantsTestDB($pdo));
$resolved = \FOG\Assign\Resolver::resolveSnapins([10, 11, 12, 13, 14, 15]);
$dbProp->setValue(null, $previousDb);

$t->check(
    'a Windows host gets every model grant, in hmbaID order: ' . json_encode($resolved[10] ?? null),
    [5100, 5200, 5300, 5400] === ($resolved[10] ?? [])
);
$t->check(
    'a Linux host is not reached by the Windows-only grant: ' . json_encode($resolved[11] ?? null),
    [5100, 5300, 5400] === ($resolved[11] ?? [])
);
$t->check(
    'a host with no image is not reached by a grant that names an OS: ' . json_encode($resolved[12] ?? null),
    [5100, 5300, 5400] === ($resolved[12] ?? [])
);
$t->check('a host with no model gets nothing from a model', [] === ($resolved[13] ?? []));
$t->check('a model with no grant gives a host nothing', [] === ($resolved[14] ?? []));
$t->check(
    'host grant, then group grant, then model grant; a duplicate keeps its first place: '
    . json_encode($resolved[15] ?? null),
    [5400, 5300, 5100, 5200] === ($resolved[15] ?? [])
);

// --- the Software overview reads the same grant ---------------------------------
// Model 4 grants bundle 56, which holds software 700, to Windows images only.
// Host 16 (Windows image) is reached; 17 (Linux image) and 18 (no image) are
// not. The statement runs against the real tables here.
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (4, 'M4')");
$pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES (56, 'bundle-56')");
$pdo->exec(
    "INSERT INTO `bundleItems` (`biBundleID`, `biType`, `biItemID`, `biSequence`) VALUES (56, 'software', 700, 1)"
);
$pdo->exec("INSERT INTO `software` (`swID`, `swName`, `swPackage`) VALUES (700, 'overview-sw', 'pkg')");
foreach ([[16, 1], [17, 2], [18, null]] as $h) {
    $pdo->prepare(
        'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostImage`) VALUES (?, ?, 4, ?)'
    )->execute([$h[0], 'host-' . $h[0], $h[1]]);
}
$pdo->exec('INSERT INTO `hardwareModelBundleAssoc` (`hmbaModelID`, `hmbaBundleID`, `hmbaOSID`) VALUES (4, 56, 2)');
$overviewDb = new GrantsTestDB($pdo);
$dbProp->setValue(null, $overviewDb);
$overview = \FOG\Pages\SoftwareManagement::overviewSoftware('overview-sw');
$dbProp->setValue(null, $previousDb);
$t->check(
    'the Software overview counts only the host whose image OS matches the model grant: '
    . json_encode($overview) . ' ' . json_encode($overviewDb->error),
    1 === count($overview['software'] ?? []) && 1 === (int)$overview['software'][0]['hosts']
);

// --- the router -------------------------------------------------------------------
$call = static function ($method, $path, $body = null, array $env = []) use ($db) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : json_encode($body),
        $env
    );
    $r['json'] = json_decode($r['body'], true);

    return $r;
};
$ok = static function ($r) {
    return $r['status'] >= 200 && $r['status'] < 300;
};
$grants = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelBundleAssoc`')->fetchColumn();
};
$osOf = static function ($bundleID, $modelID = 3) use ($pdo) {
    $q = $pdo->prepare(
        'SELECT `hmbaOSID` FROM `hardwareModelBundleAssoc` WHERE `hmbaModelID` = ? AND `hmbaBundleID` = ?'
    );
    $q->execute([$modelID, $bundleID]);
    $row = $q->fetch(\PDO::FETCH_NUM);

    return false === $row ? 'none' : (null === $row[0] ? null : (int)$row[0]);
};
// An unbounded caller who holds both edit rights.
$both = ['SNAP_PERMS' => 'bundle.view,bundle.create,bundle.edit,bundle.delete,'
    . 'hardwaremodel.view,hardwaremodel.edit,hardwaremodel.delete'];
// The same caller, bounded to hosts 1 and 2.
$bounded = $both + ['SNAP_BOUND_HOSTS' => '1,2'];

// Model 3 is the model the access arms write to, so the resolver world stays.
$r = $call('POST', 'hardwaremodelbundleassociation', ['modelID' => 3, 'bundleID' => 51, 'osID' => 2]);
$t->check('an administrator creates a grant with an OS, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200), $ok($r));
$t->check('the OS is stored', 2 === $osOf(51));
foreach ([[52, 0], [53, ''], [54, null]] as $case) {
    $body = ['modelID' => 3, 'bundleID' => $case[0]];
    if (null !== $case[1]) {
        $body['osID'] = $case[1];
    }
    $r = $call('POST', 'hardwaremodelbundleassociation', $body);
    $t->check(
        'osID ' . json_encode($case[1] ?? 'absent') . ' is stored NULL (any), got ' . $r['status'] . ' ' . substr($r['body'], 0, 160),
        $ok($r) && null === $osOf($case[0])
    );
}
$before = $grants();
$r = $call('POST', 'hardwaremodelbundleassociation', ['modelID' => 3, 'bundleID' => 51, 'osID' => 3]);
$t->check('the same model and bundle twice is 409, got ' . $r['status'], 409 === $r['status']);
$t->check('and nothing is duplicated or changed', $before === $grants() && 2 === $osOf(51));
foreach (['abc', '5.6', '2 OR 1=1'] as $bad) {
    $r = $call('POST', 'hardwaremodelbundleassociation', ['modelID' => 3, 'bundleID' => 55, 'osID' => $bad]);
    $t->check(
        'an osID of ' . json_encode($bad) . ' is 400 and writes nothing, got ' . $r['status'],
        400 === $r['status'] && 'none' === $osOf(55)
    );
}
$id = (int)$pdo->query('SELECT `hmbaID` FROM `hardwareModelBundleAssoc` WHERE `hmbaModelID` = 3 AND `hmbaBundleID` = 52')->fetchColumn();
$r = $call('PUT', 'hardwaremodelbundleassociation/' . $id, ['osID' => 3]);
$t->check('an administrator edits the OS of a grant, got ' . $r['status'], $ok($r) && 3 === $osOf(52));
$r = $call('PUT', 'hardwaremodelbundleassociation/' . $id, ['osID' => '']);
$t->check('an empty osID on edit stores NULL, got ' . $r['status'], $ok($r) && null === $osOf(52));

// who asks: an unbounded caller needs both edit rights.
$before = $grants();
foreach (
    [
        'bundle.create,bundle.edit,hardwaremodel.view' => 'no hardwaremodel.edit',
        'bundle.create,hardwaremodel.edit' => 'no bundle.edit',
    ] as $perms => $label
) {
    $r = $call('POST', 'hardwaremodelbundleassociation', ['modelID' => 3, 'bundleID' => 55], ['SNAP_PERMS' => $perms]);
    $t->check("a caller with $label: create is 403, got " . $r['status'], 403 === $r['status'] && 'none' === $osOf(55));
    $r = $call('PUT', 'hardwaremodelbundleassociation/' . $id, ['osID' => 2], ['SNAP_PERMS' => $perms . ',bundle.view']);
    $t->check("a caller with $label: edit is 403, got " . $r['status'], 403 === $r['status'] && null === $osOf(52));
    $r = $call('DELETE', 'hardwaremodelbundleassociation/' . $id, null, ['SNAP_PERMS' => $perms . ',bundle.delete']);
    $t->check("a caller with $label: delete is 403, got " . $r['status'], 403 === $r['status'] && null === $osOf(52));
}
$r = $call('POST', 'hardwaremodelbundleassociation', ['modelID' => 3, 'bundleID' => 55], $both);
$t->check('a caller with both edit rights, unbounded, creates, got ' . $r['status'] . ' ' . substr($r['body'], 0, 160), $ok($r) && null === $osOf(55));
$pdo->exec('DELETE FROM `hardwareModelBundleAssoc` WHERE `hmbaBundleID` = 55 AND `hmbaModelID` = 3');

// who asks: a bounded caller, a page or a REST token, is refused on every write.
$before = $grants();
$r = $call('POST', 'hardwaremodelbundleassociation', ['modelID' => 3, 'bundleID' => 55], $bounded);
$t->check('a bounded caller: create is 403, got ' . $r['status'], 403 === $r['status'] && 'none' === $osOf(55));
$r = $call('PUT', 'hardwaremodelbundleassociation/' . $id, ['osID' => 2], $bounded);
$t->check('a bounded caller: edit is 403, got ' . $r['status'], 403 === $r['status'] && null === $osOf(52));
$r = $call('DELETE', 'hardwaremodelbundleassociation/' . $id, null, $bounded);
$t->check('a bounded caller: delete is 403, got ' . $r['status'], 403 === $r['status'] && null === $osOf(52));
$t->check('no row changed', $before === $grants());

// the class of the guard: a bounded caller cannot change what a model grant reaches.
$items = (int)$pdo->query('SELECT COUNT(*) FROM `bundleItems`')->fetchColumn();
$r = $call('POST', 'bundleitem', ['bundleID' => 51, 'type' => 'snapin', 'itemID' => 9999], $bounded);
$t->check('a bounded caller cannot add an item to a bundle a model grants, got ' . $r['status'], 403 === $r['status']);
$t->check('and no item row was written', $items === (int)$pdo->query('SELECT COUNT(*) FROM `bundleItems`')->fetchColumn());
$r = $call('DELETE', 'bundle/51', null, $bounded);
$t->check('a bounded caller cannot delete a bundle a model grants, got ' . $r['status'], 403 === $r['status']);
$t->check('and the bundle is still there', 1 === (int)$pdo->query('SELECT COUNT(*) FROM `bundles` WHERE `bID` = 51')->fetchColumn());
$r = $call('DELETE', 'hardwaremodel/3', null, $bounded);
$t->check('a bounded caller cannot delete a model that grants bundles, got ' . $r['status'], 403 === $r['status']);
$t->check('and the model and its grants are still there', 1 === (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = 3')->fetchColumn() && 4 <= $grants());
$r = $call('DELETE', 'bundle/60', null, $bounded);
$t->check('a bounded caller still deletes a bundle that no model grants, got ' . $r['status'], $ok($r) && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `bundles` WHERE `bID` = 60')->fetchColumn());
$r = $call('DELETE', 'hardwaremodel/2', null, $bounded);
$t->check('a bounded caller still deletes a model that grants nothing, got ' . $r['status'], $ok($r) && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` = 2')->fetchColumn());

// deleting removes the grants.
$r = $call('DELETE', 'hardwaremodelbundleassociation/' . $id, null, $both);
$t->check('a grant is deleted by its id, got ' . $r['status'], $ok($r) && 'none' === $osOf(52));
$r = $call('DELETE', 'bundle/53', null, $both);
$t->check(
    'deleting a bundle removes the grants that name it, got ' . $r['status'],
    $ok($r) && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelBundleAssoc` WHERE `hmbaBundleID` = 53')->fetchColumn()
);
$r = $call('DELETE', 'hardwaremodel/3', null, $both);
$t->check(
    'deleting a model removes its grants, got ' . $r['status'],
    $ok($r) && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelBundleAssoc` WHERE `hmbaModelID` = 3')->fetchColumn()
);

$t->finish();
