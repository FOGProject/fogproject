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

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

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

    // No link: the columns of a table are then "not known".
    public function link()
    {
        return null;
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

// --- the one query the resolver and the host Bundles tab share ----------------
// Resolver::modelBundleGrants() is the model arm of _bundleGrants(), after the
// OS condition: a matching image OS is listed, another OS is not, no image is
// not listed for a grant that names an OS, and a grant with no OS is listed.
$dbProp->setValue(null, new GrantsTestDB($pdo));
$shared = \FOG\Assign\Resolver::modelBundleGrants([10, 11, 12, 13, 14, 15]);
$dbProp->setValue(null, $previousDb);
$bundlesOf = static function ($hostID) use ($shared) {
    return array_column($shared[$hostID] ?? [], 'bundleID');
};
$t->check(
    'model grants: the Windows host gets the OS grant and the any-OS grants: ' . json_encode($shared[10] ?? null),
    [51, 52, 53, 54] === $bundlesOf(10) && [1] === array_values(array_unique(array_column($shared[10], 'modelID')))
);
$t->check('model grants: the Linux host is not given the Windows-only grant', [51, 53, 54] === $bundlesOf(11));
$t->check('model grants: a host with no image is not given it either', [51, 53, 54] === $bundlesOf(12));
$t->check('model grants: no model and a model with no grant give nothing', [] === $bundlesOf(13) && [] === $bundlesOf(14));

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
// An id that is not a whole number is a 400 for every caller, not only osID.
foreach (['modelID' => ['abc', '3.5'], 'bundleID' => ['abc', '55.5']] as $field => $values) {
    foreach ($values as $bad) {
        $body = ['modelID' => 3, 'bundleID' => 55];
        $body[$field] = $bad;
        $r = $call('POST', 'hardwaremodelbundleassociation', $body);
        $t->check(
            'a ' . $field . ' of ' . json_encode($bad) . ' is 400 and writes nothing, got ' . $r['status'],
            400 === $r['status'] && 'none' === $osOf(55)
        );
    }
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
// A mass edit (PUT /join) is refused to a bounded caller and changes nothing;
// an allowed caller saves it. A caller without one right is refused too.
$r = $call('PUT', 'hardwaremodelbundleassociation/join', ['ids' => [$id], 'osID' => 2], $bounded);
$t->check('a bounded caller: join is 403, got ' . $r['status'], 403 === $r['status'] && null === $osOf(52));
$r = $call('PUT', 'hardwaremodelbundleassociation/join', ['ids' => [$id], 'osID' => 2], ['SNAP_PERMS' => 'bundle.view,bundle.edit,hardwaremodel.view']);
$t->check('a caller with no hardwaremodel.edit: join is 403, got ' . $r['status'], 403 === $r['status'] && null === $osOf(52));
$r = $call('PUT', 'hardwaremodelbundleassociation/join', ['ids' => [$id], 'osID' => 2], $both);
$t->check('an allowed caller: join saves, got ' . $r['status'] . ' ' . substr($r['body'], 0, 160), $ok($r) && 2 === $osOf(52));
$call('PUT', 'hardwaremodelbundleassociation/' . $id, ['osID' => ''], $both);
$t->check('no row changed in count', $before === $grants());

// the class of the guard: a bounded caller cannot change what a model grant reaches.
$items = (int)$pdo->query('SELECT COUNT(*) FROM `bundleItems`')->fetchColumn();
$r = $call('POST', 'bundleitem', ['bundleID' => 51, 'type' => 'snapin', 'itemID' => 9999], $bounded);
$t->check('a bounded caller cannot add an item to a bundle a model grants, got ' . $r['status'], 403 === $r['status']);
$t->check('and no item row was written', $items === (int)$pdo->query('SELECT COUNT(*) FROM `bundleItems`')->fetchColumn());
$itemID = (int)$pdo->query('SELECT `biID` FROM `bundleItems` WHERE `biBundleID` = 51')->fetchColumn();
$r = $call('DELETE', 'bundleitem/' . $itemID, null, $bounded);
$t->check('a bounded caller cannot remove an item from a bundle a model grants, got ' . $r['status'], 403 === $r['status']);
$t->check('and the item is still there', 1 === (int)$pdo->query('SELECT COUNT(*) FROM `bundleItems` WHERE `biID` = ' . $itemID)->fetchColumn());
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
// The two cascades below must hold on a server that lacks the foreign keys
// (the reconciler logs and goes on when it cannot add one), so the keys of
// the grant table are dropped for these arms. The rows then go only through
// Route's `case 'bundle'` cascade and HardwareModel::dropOrphanRules().
foreach (['hmbaModelID', 'hmbaBundleID', 'hmbaOSID'] as $column) {
    $pdo->exec('ALTER TABLE `hardwareModelBundleAssoc` DROP FOREIGN KEY `fk_hardwareModelBundleAssoc_' . $column . '`');
}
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

// --- the page subs of the Bundles tab ------------------------------------------
// The real page class, driven in this process the way
// tests/hardware-model-page-scope-db.test.php drives its subs: the auth gate
// is a no-op and the terminal response is captured as an EfdSent.
efdBind($pdo, $db);
FogTestHarness::setStatic('Authorization', '_registry', null);

/**
 * The hardware model page with the stubs of tests/lib/edit-field-db.php.
 */
class GrantsPage extends \FOG\Pages\HardwareModelManagement
{
    use EfdPageStub;
}

/**
 * A HookManager that answers API_SCOPE_IDS for hosts: a site-bounded caller.
 */
class GrantsBoundHooks extends \FOG\Base\HookManager
{
    public function processEvent($event, $arguments = [])
    {
        if ('API_SCOPE_IDS' === $event && 'host' === $arguments['classname']) {
            $arguments['ids'] = [1, 2];
            return;
        }
        parent::processEvent($event, $arguments);
    }
}

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (5, 'M5')");
$pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES (61, 'bundle-61')");
$pageGrants = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelBundleAssoc` WHERE `hmbaModelID` = 5')->fetchColumn();
};
/**
 * One page sub: [status, body]. $perms is what user 1 holds; $bound makes the
 * caller site-bounded.
 */
$page = static function ($method, array $post, array $perms, $bound = false) {
    efdRequest('hardwaremodel', '', $post);
    // The sub the request names: addbundlePost -> addbundle.
    $GLOBALS['sub'] = strtolower(substr($method, 0, -4));
    // The model of the URL, and the selected row ids of Remove selected.
    $GLOBALS['id'] = 5;
    $GLOBALS['filter_input_array_fixture']['remitems'] = $post['remitems'] ?? null;
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    FogTestHarness::setStatic('FOGBase', 'HookManager', $bound ? new GrantsBoundHooks() : new \FOG\Base\HookManager());
    $p = new GrantsPage();
    try {
        ob_start();
        $p->$method();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();

        return [$sent->status, $sent->body];
    }

    return [0, []];
};
$full = ['bundle.view', 'bundle.edit', 'hardwaremodel.view', 'hardwaremodel.edit'];
$good = ['modelID' => 5, 'bundleID' => 61, 'osID' => 2];

list($status, $body) = $page('addbundlePost', $good, $full);
$t->check('page: an allowed caller grants a bundle with an OS: 201, got ' . $status . ' ' . json_encode($body), 201 === $status && 2 === $osOf(61, 5));
list($status, $body) = $page('addbundlePost', $good, $full);
$t->check('page: the same model and bundle again is 409, got ' . $status, 409 === $status && 1 === $pageGrants());
$t->check(
    'page: the 409 says it in words, not column names: ' . json_encode($body),
    false !== strpos((string)($body['error'] ?? ''), 'already granted to this model')
);
list($status, $body) = $page('addbundlePost', ['osID' => 0] + $good, $full);
$t->check('page: the same model and bundle with another OS is 409 too, got ' . $status, 409 === $status && 1 === $pageGrants());
foreach (
    [
        'an unknown model' => ['modelID' => 9999, 'bundleID' => 61],
        'an unknown bundle' => ['modelID' => 5, 'bundleID' => 9999],
        'an unknown OS' => ['modelID' => 5, 'bundleID' => 60, 'osID' => 9999],
    ] as $label => $post
) {
    list($status, $body) = $page('addbundlePost', $post, $full);
    $t->check("page: $label is 404, got $status", 404 === $status && 1 === $pageGrants());
}
list($status, $body) = $page('addbundlePost', ['modelID' => 5, 'bundleID' => 62, 'osID' => 'abc'], $full);
$t->check('page: an osID that is not a whole number is 400, got ' . $status, 400 === $status && 1 === $pageGrants());
list($status, $body) = $page('addbundlePost', ['modelID' => 5, 'bundleID' => 62], $full, true);
$t->check('page: a bounded caller is refused with 403 (not a 500), got ' . $status . ' ' . json_encode($body), 403 === $status && 1 === $pageGrants());
foreach (
    [
        'no bundle.edit' => ['bundle.view', 'hardwaremodel.view', 'hardwaremodel.edit'],
        'no hardwaremodel.edit' => ['bundle.view', 'bundle.edit', 'hardwaremodel.view'],
    ] as $label => $perms
) {
    list($status, $body) = $page('addbundlePost', ['modelID' => 5, 'bundleID' => 62], $perms);
    $t->check("page: a caller with $label cannot grant: 403, got $status", 403 === $status && 1 === $pageGrants());
}
$gid = (int)$pdo->query('SELECT `hmbaID` FROM `hardwareModelBundleAssoc` WHERE `hmbaModelID` = 5')->fetchColumn();
list($status, $body) = $page('deletebundlePost', ['remitems' => [$gid]], $full, true);
$t->check('page: a bounded caller cannot remove a grant: 403, got ' . $status, 403 === $status && 1 === $pageGrants());
list($status, $body) = $page('deletebundlePost', ['remitems' => [$gid]], ['bundle.view', 'hardwaremodel.view', 'hardwaremodel.edit']);
$t->check('page: a caller with no bundle.edit cannot remove a grant: 403, got ' . $status, 403 === $status && 1 === $pageGrants());
list($status, $body) = $page('deletebundlePost', ['remitems' => [$gid]], ['bundle.view', 'bundle.edit', 'hardwaremodel.view']);
$t->check('page: a caller with no hardwaremodel.edit cannot remove a grant: 403, got ' . $status, 403 === $status && 1 === $pageGrants());
list($status, $body) = $page('deletebundlePost', ['remitems' => [999999]], $full);
$t->check('page: removing an unknown grant is 404, got ' . $status, 404 === $status);
list($status, $body) = $page('deletebundlePost', ['remitems' => ['abc']], $full);
$t->check('page: an id that is not a whole number is 400, got ' . $status, 400 === $status);
list($status, $body) = $page('deletebundlePost', ['remitems' => [$gid]], $full);
$t->check('page: an allowed caller removes the grant: 200, got ' . $status, 200 === $status && 0 === $pageGrants());

// The model list's Delete selected (A7) deletes the selected models.
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (6, 'M6'), (7, 'M7')");
$pdo->exec('INSERT INTO `hardwareModelBundleAssoc` (`hmbaModelID`, `hmbaBundleID`) VALUES (6, 61)');
$modelRows = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModels` WHERE `hwmID` IN (6, 7)')->fetchColumn();
};
// A bounded caller's Delete selected is refused by Route::deletemass() itself
// (a 403 that ends the request), the same call the REST DELETE test above
// drives, so it is not repeated here.
list($status, $body) = $page('deletemulti', ['remitems' => [6, 7]], $full);
$t->check('page: Delete selected by an unbounded caller deletes the models, got ' . $status . ' ' . json_encode($body), 200 === $status && 0 === $modelRows());

// --- the host Bundles tab lists what the model grants ---------------------------
// The card is read only, and renders from Resolver::modelBundleGrants(). Host
// 10 (Windows image, model M1) gets bundles 51, 52 and 54 (53 was deleted
// above); host 11 (Linux image) does not get 52; host 13 has no model.
$hostCard = static function ($hostID, array $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    $hp = (new \ReflectionClass(\FOG\Pages\HostManagement::class))->newInstanceWithoutConstructor();
    $ref = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $ref->setAccessible(true);
    $ref->setValue($hp, new \FOG\Items\Host($hostID));
    ob_start();
    try {
        $hp->hostBundleModelGrants();
    } finally {
        $out = ob_get_clean();
    }

    return $out;
};
$out = $hostCard(10, ['bundle.view', 'hardwaremodel.view']);
$t->check(
    'host tab: the card lists the bundles of the model, each linked, and the model linked',
    false !== strpos($out, 'Bundles from the hardware model')
    && false !== strpos($out, 'node=bundle&sub=edit&id=51')
    && false !== strpos($out, 'node=bundle&sub=edit&id=52')
    && false !== strpos($out, 'node=bundle&sub=edit&id=54')
    && false !== strpos($out, 'node=hardwaremodel&sub=edit&id=1')
    && false !== strpos($out, 'M1')
);
$out = $hostCard(11, ['bundle.view', 'hardwaremodel.view']);
$t->check(
    'host tab: the Windows-only bundle is not listed for the Linux host',
    false !== strpos($out, 'node=bundle&sub=edit&id=51') && false === strpos($out, 'node=bundle&sub=edit&id=52')
);
$out = $hostCard(10, ['bundle.view']);
$t->check(
    'host tab: without hardwaremodel.view the model is plain text',
    false !== strpos($out, 'M1') && false === strpos($out, 'node=hardwaremodel')
);
$out = $hostCard(13, ['bundle.view', 'hardwaremodel.view']);
$t->check(
    'host tab: a host with no model sees the empty text',
    false !== strpos($out, 'This host gets no bundles from a hardware model.') && false === strpos($out, '<table')
);
$t->check('host tab: without bundle.view there is no card', '' === $hostCard(10, ['hardwaremodel.view']));
$t->check('host tab: the card has no button and no form', false === strpos($hostCard(10, ['bundle.view']), '<button') && false === strpos($hostCard(10, ['bundle.view']), '<form'));

// --- the Bundles list counts the granting model ------------------------------------
// Bundle 52 is granted by model 1 (the resolver fixture). The count reads the
// grant table through Route.
$counts = \FOG\Pages\BundleManagement::countsFor([52, 61]);
$t->check('the bundle list counts a granting model: ' . json_encode($counts), 1 === ($counts[52]['models'] ?? -1) && 0 === ($counts[61]['models'] ?? -1));

$t->finish();
