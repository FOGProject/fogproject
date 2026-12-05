<?php
/**
 * Storage Nodes -> Overview: the node list, the live load, the runs and the
 * images.
 *
 * StorageNodeManagement::overviewNodes() lists the nodes for the left list
 * (name with its group, badge = the node's own used-slot count),
 * overviewImages() lists the images of the node's group, and
 * overviewImagingKinds() reads the runs of one node through ImagingStats. The
 * rules pinned:
 *
 *   - The search is a literal node-name match: % and _ are not wildcards.
 *   - The list is capped, and 'more' says so. Core does not scope storage
 *     nodes, so the list has no node clause unless a plugin supplies one.
 *   - The badge is StorageNode::getUsedSlotCount(), the Active Now tile's
 *     number, so the list and the tile cannot disagree.
 *   - The node's version says "Not reported" when the Dashboard route has no
 *     entry for the node (it skips a node with its graph off).
 *   - The images table names no node credential, is bound on the group, joins
 *     images (a deleted image does not list) and is capped.
 *   - The runs are one node's, found over the whole run (ImagingStats, with
 *     its own DB test), and carry the host scope when one is given.
 *   - The page needs storagenode.view, as List All Storage Nodes does, on all
 *     four subs. This slice changes no permission.
 *   - Overview is first in the Storage Nodes menu, the pane polls with a
 *     setInterval that guards on its own element (ADR 0012), and the node's
 *     disk and version are asked once per pane open, never in the poll.
 *
 * Usage: php tests/storagenode-overview-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\StorageNode;
use FOG\Pages\StorageNodeManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('storagenode-overview-page');

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';

/**
 * Records each statement and its binds. FogFakeDb answers with no rows, and
 * refuses a statement whose placeholders and binds disagree.
 */
class StorageNodeOverviewDb
{
    /** @var FogFakeDb */
    public $db;
    /** @var string[] */
    public $sql = [];
    /** @var array[] */
    public $binds = [];
    public function __construct()
    {
        $this->db = FogTestHarness::fakeDb();
        $this->record();
    }
    public function record()
    {
        $this->db->responder = function ($sql, $binds) {
            $this->sql[] = $sql;
            $this->binds[] = $binds;
            return null;
        };
    }
    public function reset()
    {
        $this->sql = [];
        $this->binds = [];
        $this->record();
    }
}

$db = new StorageNodeOverviewDb();
$src = file_get_contents($root . '/src/Pages/StorageNodeManagement.php');

// 1. The node list: badge, scope, search, cap. The first call boots the
// hook and settings reads, so one call goes by before the log is read.
StorageNodeManagement::overviewNodes('');
$db->reset();
$out = StorageNodeManagement::overviewNodes('');
$t->check('one query for the list', 1 === count($db->sql));
$t->check(
    'the list query has no task count of its own and no bind without a search',
    false === strpos($db->sql[0], '`tasks`') && [] === $db->binds[0]
);
$t->check(
    'the badge is the node\'s own used-slot count, the Active Now tile\'s number',
    false !== strpos(
        $src,
        "'active' => (int)(new StorageNode((int)\$row['id']))"
    )
        && false !== strpos($src, '->getUsedSlotCount()')
);
$t->check(
    'the list reads the group name without a credential column',
    false !== strpos($db->sql[0], 'LEFT OUTER JOIN `nfsGroups`')
        && 1 !== preg_match('/ngm(User|Pass|Key)|SELECT \*/', $db->sql[0])
);
$t->check('no rows is an empty list, not [false]', [] === $out['nodes']);
$t->check(
    'the nodes themselves have no scope clause in core',
    false === strpos($db->sql[0], 'AND (')
);
$db->reset();
StorageNodeManagement::overviewNodes('', '`nfsGroupMembers`.`ngmID` IN (3)');
$t->check(
    'a node scope from a plugin bounds the list',
    1 === substr_count($db->sql[0], 'AND (`nfsGroupMembers`.`ngmID` IN (3))')
);
$db->reset();
StorageNodeManagement::overviewNodes('50%_a!');
$t->check(
    'the search is bound on the node name and its wildcards escaped',
    '%50!%!_a!!%' === ($db->binds[0][':search'] ?? null)
        && false === strpos($db->sql[0], '50%')
        && false !== strpos($db->sql[0], "ESCAPE '!'")
        && false !== strpos($db->sql[0], '`ngmMemberName` LIKE :search')
);
$db->reset();
// Only the list statement gets rows; each node's own slot counts read the
// fake's defaults.
$listOnly = function ($rows) {
    return function ($sql, $binds) use ($rows) {
        return false !== strpos($sql, 'LEFT OUTER JOIN `nfsGroups`')
            ? $rows
            : null;
    };
};
$many = [];
for ($i = 1; $i <= StorageNodeManagement::OVERVIEW_ROWS + 1; $i++) {
    $many[] = ['id' => (string)$i, 'name' => 'N' . $i, 'grp' => 'G'];
}
$db->db->responder = $listOnly($many);
$full = StorageNodeManagement::overviewNodes('');
$t->check(
    'a list over the cap is cut to the cap and says there is more',
    StorageNodeManagement::OVERVIEW_ROWS === count($full['nodes'])
        && true === $full['more']
        && is_int($full['nodes'][0]['active'])
        && 1 === $full['nodes'][0]['id']
        && 'N1 (G)' === $full['nodes'][0]['name']
);
$t->check(
    'the badge equals the node\'s own used-slot count',
    (new StorageNode(1))->getUsedSlotCount() === $full['nodes'][0]['active']
);
$db->reset();
$db->db->responder = $listOnly([['id' => '4', 'name' => 'N', 'grp' => null]]);
$t->check(
    'a node with no group is listed by its own name',
    'N' === StorageNodeManagement::overviewNodes('')['nodes'][0]['name']
);
$db->reset();
StorageNodeManagement::overviewNodes('');
$t->check(
    'the row limit is the cap plus one, in the query',
    1 === preg_match('/LIMIT 201$/', $db->sql[0])
);

// 2. The images of the node's group. overviewImages() also reads the
// validity setting (validCutoff()), which the fake database answers with no
// row and so reads again each time; only the images statement is counted.
$db->reset();
$none = StorageNodeManagement::overviewImages(5, 0);
$imgIdx = array_keys(
    array_filter(
        $db->sql,
        function ($sql) {
            return false !== strpos($sql, '`imageGroupAssoc`');
        }
    )
);
$imgSql = $db->sql[$imgIdx[0] ?? 0] ?? '';
$t->check(
    'the images query is bound on the group, joins images and is capped',
    1 === count($imgIdx)
        && [':group' => 5, ':node' => 0] === $db->binds[$imgIdx[0]]
        && false !== strpos($imgSql, 'JOIN `images` ON `images`.`imageID` = '
            . '`imageGroupAssoc`.`igaImageID`')
        && false !== strpos($imgSql, '`igaStorageGroupID` = :group')
        && 1 === preg_match('/LIMIT 201$/', $imgSql)
);
$t->check('no images is an empty list, not [false]', [] === $none['images']);
$db->reset();
$db->db->responder = function ($sql, $binds) {
    return [['id' => '9', 'name' => 'Lab', 'size' => '1073741824']];
};
$imgs = StorageNodeManagement::overviewImages(5, 0);
$t->check(
    'an image row becomes id, name and a readable size',
    1 === count($imgs['images']) && 9 === $imgs['images'][0]['id']
        && 'Lab' === $imgs['images'][0]['name']
        && '1.00 GiB' === $imgs['images'][0]['size']
        && false === $imgs['more']
);

// 2b. The Integrity column (#2429): this node's row, joined on the node id,
// derived through ImageIntegrity::derive().
$db->reset();
StorageNodeManagement::overviewImages(5, 12);
$t->check(
    'the images query LEFT JOINs this node\'s verification row and reads the generation',
    [':group' => 5, ':node' => 12] === $db->binds[0]
        && false !== strpos($db->sql[0], 'LEFT OUTER JOIN `imageVerifications` ON '
            . '`imageVerifications`.`ivImageID` = `images`.`imageID` '
            . 'AND `imageVerifications`.`ivNodeID` = :node')
        && false !== strpos($db->sql[0], '`images`.`imageGeneration` AS `imggen`')
        && 1 !== preg_match('/ivMessage|ivFailures/', $db->sql[0])
);
$db->reset();
$db->db->responder = function ($sql, $binds) {
    return [
        ['id' => '1', 'name' => 'Ok', 'size' => '0', 'imggen' => '3',
            'state' => 'verified', 'gen' => '3'],
        ['id' => '2', 'name' => 'Old', 'size' => '0', 'imggen' => '4',
            'state' => 'verified', 'gen' => '3'],
        ['id' => '3', 'name' => '<script>alert(1)</script>', 'size' => '0',
            'imggen' => '1', 'state' => null, 'gen' => null]
    ];
};
$integ = StorageNodeManagement::overviewImages(5, 12)['images'];
$t->check(
    'a Verified, a Stale and a no-row image get Verified, Stale and Not Verified',
    'verified' === $integ[0]['integrity']['state']
        && 'Verified' === $integ[0]['integrity']['label']
        && 'success' === $integ[0]['integrity']['color']
        && 'stale' === $integ[1]['integrity']['state']
        && 'Stale' === $integ[1]['integrity']['label']
        && 'notverified' === $integ[2]['integrity']['state']
        && 'Not Verified' === $integ[2]['integrity']['label']
);
// 2c. Expired (#2429, phase 3): with the validity period on, a Verified copy
// read before the cutoff, or at an unknown time, shows Expired. A copy read
// inside the period stays Verified.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYVALIDDAYS' => ['value' => '30', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$db->reset();
$db->db->responder = function ($sql, $binds) use ($db) {
    $db->sql[] = $sql;
    $db->binds[] = $binds;
    // Only the images statement gets rows; a settings read gets none.
    if (false === strpos($sql, '`imageGroupAssoc`')) {
        return null;
    }
    return [
        ['id' => '1', 'name' => 'Fresh', 'size' => '0', 'imggen' => '3',
            'state' => 'verified', 'gen' => '3',
            'readat' => FOG\Base\FOGBase::niceDate('now')->format('Y-m-d H:i:s')],
        ['id' => '2', 'name' => 'Old', 'size' => '0', 'imggen' => '3',
            'state' => 'verified', 'gen' => '3',
            'readat' => FOG\Base\FOGBase::niceDate('now')
                ->modify('-90 days')->format('Y-m-d H:i:s')],
        ['id' => '3', 'name' => 'Unknown', 'size' => '0', 'imggen' => '3',
            'state' => 'verified', 'gen' => '3', 'readat' => null]
    ];
};
$exp = StorageNodeManagement::overviewImages(5, 12);
$t->check(
    'the images query reads ivReadAt',
    false !== strpos($db->sql[0], '`imageVerifications`.`ivReadAt` AS `readat`')
);
$t->check(
    'with the validity period on, an old read and an unknown read show Expired, a fresh read Verified',
    'verified' === $exp['images'][0]['integrity']['state']
        && 'expired' === $exp['images'][1]['integrity']['state']
        && 'Expired' === $exp['images'][1]['integrity']['label']
        && 'warning' === $exp['images'][1]['integrity']['color']
        && 'expired' === $exp['images'][2]['integrity']['state']
);
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
// A disabled image is listed (name and size) but has no integrity state: the
// group summary leaves it out, so this page shows a dash and no badge.
$db->reset();
$db->db->responder = function ($sql, $binds) use ($db) {
    $db->sql[] = $sql;
    $db->binds[] = $binds;
    if (false === strpos($sql, '`imageGroupAssoc`')) {
        return null;
    }
    return [
        ['id' => '1', 'name' => 'On', 'size' => '0', 'imggen' => '3',
            'enabled' => '1', 'state' => 'verified', 'gen' => '3'],
        ['id' => '2', 'name' => 'Off', 'size' => '0', 'imggen' => '3',
            'enabled' => '0', 'state' => null, 'gen' => null]
    ];
};
$dis = StorageNodeManagement::overviewImages(5, 12);
$t->check(
    'the images query reads imageEnabled; a disabled image stays listed with no integrity (null), an enabled one keeps its state',
    false !== strpos($db->sql[0], '`images`.`imageEnabled` AS `enabled`')
        && 2 === count($dis['images'])
        && null === $dis['images'][1]['integrity']
        && 'verified' === $dis['images'][0]['integrity']['state']
        && 'Off' === $dis['images'][1]['name']
);
$t->check(
    'the table shows a dash, with no badge, for a null integrity',
    1 === preg_match(
        "/\\\$badge = '—';\s*if \(null !== \\\$image\['integrity'\]\) \{/",
        $src
    )
);
$t->check(
    'the table has an Integrity column, the badge links to the Integrity tab and is escaped',
    false !== strpos($src, "_('Integrity')")
        && false !== strpos($src, "'#image-integrity\"><span class=\"badge text-bg-'")
        && false !== strpos($src, "\\Initiator::e(\$image['integrity']['label'])")
        && false !== strpos($src, "\\Initiator::e(\$image['integrity']['color'])")
        && false !== strpos($src, '<td colspan="3" class="text-muted">')
);
$t->check(
    'the image name is escaped, so a script tag in it renders as text',
    // The same call Initiator::e() makes. The harness does not load
    // init.php, so phpstan cannot see Initiator::e(); the source pin below
    // holds that the page calls it.
    '&lt;script&gt;' === substr(
        htmlspecialchars((string)$integ[2]['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false),
        0,
        14
    )
        && false !== strpos($src, "\\Initiator::e(\$image['name'])")
);

// 3. The activity: the node id binds into the runs statement, the host scope
// rides beside it, and no group filter is added.
$hostFrag = '`taskLog`.`logHostID` IN (SELECT 7)';
$db->reset();
$kinds = StorageNodeManagement::overviewImagingKinds(
    $hostFrag,
    null,
    null,
    ['node' => 12]
);
$runsSql = array_keys(
    array_filter(
        $db->sql,
        function ($sql) {
            return false !== strpos($sql, 'FROM `taskLog`');
        }
    )
);
$t->check(
    'the runs statement filters on the node over the whole run (HAVING)',
    1 === count($runsSql)
        && 1 === preg_match(
            '/HAVING\s+SUM\(`taskStateID` <> :canceled\)\s*>\s*0\s+'
            . 'AND SUM\(`logStorageNodeID` = :storageID\)\s*>\s*0/',
            $db->sql[$runsSql[0]]
        )
        && 12 === ($db->binds[$runsSql[0]][':storageID'] ?? null)
);
$t->check(
    'the node filter is not a WHERE on the row, and no group filter is added',
    1 !== preg_match(
        '/WHERE[^H]*logStorageNodeID/s',
        $db->sql[$runsSql[0]]
    )
        && false === strpos($db->sql[$runsSql[0]], 'logStorageGroupID')
);
$t->check(
    'the host scope rides beside the node filter',
    false !== strpos($db->sql[$runsSql[0]], 'AND (' . $hostFrag . ')')
);
$t->check(
    'four kinds, each a zero filled series of the chart days',
    ['deploy', 'capture', 'multicast', 'other'] === array_column($kinds, 'key')
        && StorageNodeManagement::OVERVIEW_CHART_DAYS === count($kinds[0]['data'])
);
$db->reset();
StorageNodeManagement::overviewImagingKinds(null, null, null, ['node' => 12]);
$t->check(
    'unscoped: no host scope on the runs statement',
    false === strpos(implode("\n", $db->sql), 'AND (')
);

// 3c. getOverview() itself, with a stub node of id 12. jsonSend() exits, so a
// subclass captures the body and ends the call with an exception.
$page = new class extends StorageNodeManagement {
    public static $body = '';
    public static $code = 0;
    public function __construct()
    {
    }
    protected static function jsonSend($code, $body)
    {
        self::$code = $code;
        self::$body = $body;
        throw new \RuntimeException('sent');
    }
    public function useObj($obj)
    {
        $this->obj = $obj;
    }
};
$page->useObj(
    new class {
        public function get($key)
        {
            return ['id' => 12, 'name' => 'n1', 'maxClients' => 8][$key] ?? '';
        }
        public function isValid()
        {
            return true;
        }
        public function getUsedSlotCount()
        {
            return 3;
        }
        public function getQueuedSlotCount()
        {
            return 2;
        }
    }
);
$db->reset();
$sent = false;
try {
    $page->getOverview();
} catch (\RuntimeException $e) {
    // Only the stub's own exception is the expected way out; any other
    // RuntimeException is a real fault and must fail the run.
    if ('sent' !== $e->getMessage()) {
        throw $e;
    }
    $sent = true;
}
$t->check('getOverview() reached jsonSend()', $sent);
$body = json_decode((string)$page::$body, true);
$t->check(
    'getOverview answers the used, queued and max numbers and the chart',
    is_array($body) && 3 === $body['used'] && 2 === $body['queued']
        && 8 === $body['max'] && 4 === count($body['kinds'])
);
$nodeBinds = [];
foreach ($db->sql as $i => $sql) {
    if (false !== strpos($sql, 'FROM `taskLog`')) {
        $nodeBinds[] = $db->binds[$i][':storageID'] ?? null;
    }
}
$t->check(
    'getOverview binds the id of its own node on the runs statement',
    [12] === $nodeBinds
);

// A request with no id builds an invalid object: getOverview() answers 404
// and runs no query, so the storage filter never sees id 0.
$page->useObj(
    new class {
        public function isValid()
        {
            return false;
        }
        public function get($key)
        {
            return 0;
        }
        // A real StorageNode has these, so without the guard the call
        // reaches the storage filter and its id-0 refusal, as in production.
        public function getUsedSlotCount()
        {
            return 0;
        }
        public function getQueuedSlotCount()
        {
            return 0;
        }
    }
);
$db->reset();
$page::$code = 0;
try {
    $page->getOverview();
} catch (\RuntimeException $e) {
    if ('sent' !== $e->getMessage()) {
        throw $e;
    }
}
$t->check(
    'getOverview() with no valid object answers 404 and runs no query',
    404 === (int)$page::$code && [] === $db->sql
);

// 4. Permission: storagenode.view on all four subs, as List All Storage Nodes.
// No Authorization change is part of this page.
foreach (
    ['overview', 'overviewPane', 'getOverview', 'getOverviewStoragenodes'] as $sub
) {
    $t->check(
        "GET $sub needs storagenode.view",
        'storagenode.view' === Authorization::resolvePagePermission(
            'storagenode',
            $sub,
            false
        )
    );
}
$t->check(
    'List All Storage Nodes needs the same permission',
    Authorization::resolvePagePermission('storagenode', 'list', false)
        === Authorization::resolvePagePermission('storagenode', 'overview', false)
);
$t->check(
    'the disk and version calls are the Dashboard\'s routes, on the exempt home node',
    null === Authorization::resolvePagePermission('home', 'diskusage', false)
        && null === Authorization::resolvePagePermission('home', 'nodeversions', false)
);

// 5. The menu: Overview first.
$menu = FogTestHarness::callStatic(
    'FOG\Base\FOGPage',
    '_nodeMenuStrings',
    ['storagenode']
);
$t->check(
    'Overview is the first Storage Nodes menu entry',
    'overview' === array_key_first($menu) && 'list' === array_keys($menu)[1]
);

// 6. The script.
$js = file_get_contents(
    $root . '/management/js/fog/storagenode/fog.storagenode.overview.js'
);
$t->check(
    'the script calls the shared $.fogOverview and keeps no copy of the list',
    false !== strpos($js, '$.fogOverview({')
        && false === strpos($js, 'function renderList')
);
$t->check(
    'the poll guards on the pane element before the request',
    1 === preg_match(
        "/function loadStoragenodeOverview\(\) \{.*?"
        . "querySelector\('#storagenode-overview-card'\).*?return;.*?\\\$\.ajax/s",
        $js
    )
);
$t->check(
    'the pane refreshes on setInterval, not a setTimeout chain',
    1 === preg_match('/setInterval\(loadStoragenodeOverview,/', $js)
        && false === strpos($js, 'setTimeout(loadStoragenodeOverview')
);
$t->check(
    'an answer for a node the user has left is dropped',
    1 === preg_match(
        '/if \(id === overview\.selectedId\(\)\) \{\s*renderStoragenodeOverview\(d, id\)/',
        $js
    )
);
$t->check(
    'the chart and the tiles are the shared ones, with no copy here',
    false !== strpos($js, '$.fogOverview.renderStackedChart(')
        && false !== strpos($js, '$.fogOverview.setTile(')
        && false === strpos($js, 'function renderChart')
);
$t->check(
    'the disk and version are asked once per pane open: behind a flag the pane resets',
    1 === preg_match(
        '/if \(!nodeAsked\) \{\s*nodeAsked = true;\s*loadNodeFacts\(/',
        $js
    )
        && 1 === preg_match(
            '/beforePane: function\(\) \{.*?nodeAsked = false;/s',
            $js
        )
        && 1 === substr_count($js, 'sub=diskusage')
        && 1 === substr_count($js, 'sub=nodeversions')
);
$t->check(
    'the node calls are made only from loadNodeFacts, never from the poll function',
    1 !== preg_match(
        '/function loadStoragenodeOverview\(\)[^}]*(diskusage|nodeversions)/s',
        $js
    )
);

// 7. Text and headers.
$t->check(
    'the chart days come from OVERVIEW_CHART_DAYS, not a hardcoded 30',
    false === strpos($src, 'last 30 days')
        && false === strpos($src, 'Last 30 Days')
);
$t->check(
    'getOverview sends the JSON content type',
    1 === preg_match(
        "/function getOverview\(\)\s*\{\s*header\('Content-type: application\/json'\)/",
        $src
    )
);
$t->check(
    'the page has no taskLog query of its own: ImagingStats owns the rule',
    false === strpos($src, 'FROM `taskLog`')
);
$t->check(
    'the page states that runs before the ids were recorded are not counted',
    false !== strpos(
        $src,
        "_('Runs from before FOG recorded the storage node are not counted.')"
    )
);
$t->check(
    'the group name is read through StorageGroup, with no query of its own',
    false !== strpos($src, "(new StorageGroup(\$groupID))->get('name')")
        && false === strpos($src, 'overviewGroupName')
);
$t->check(
    'a node with no version entry says "Not reported", not "Unavailable"',
    false !== strpos($src, "'notReported' => _('Not reported')")
        && 1 === preg_match(
            '/\(map && map\[id\]\) \|\| i18n\.notReported/',
            $js
        )
);
$t->check(
    'the pane title links to the edit page, escaped',
    false !== strpos($src, "'<a href=\"?node=storagenode&sub=edit&id=' . \$nodeID")
        && false !== strpos($src, "\\Initiator::e((string)\$this->obj->get('name'))")
);
$t->check(
    'the line under the title and the image rows are escaped in PHP',
    false !== strpos($src, "\\Initiator::e(\n                implode(")
        && false !== strpos($src, "\\Initiator::e(\$image['name'])")
        && false !== strpos($src, "\\Initiator::e(\$image['size'])")
);

$t->finish();
