<?php
/**
 * Storage Groups -> Overview: the group list, the counts, the nodes and the
 * imaging runs.
 *
 * StorageGroupManagement::overviewGroups() lists the groups for the left list,
 * overviewAssigned() counts a group's images and snapins, overviewGroupNodes()
 * lists its nodes with their live load, and overviewImagingKinds() reads the runs
 * of one group through ImagingStats. The rules pinned:
 *
 *   - The search is a literal name match: % and _ are not wildcards.
 *   - The list is capped, and 'more' says so. Core does not scope storage
 *     groups, so the list has no group clause unless a plugin supplies one.
 *   - An assignment row whose image or snapin was deleted does not count.
 *   - The node query names its columns: nfsGroupMembers holds the node's
 *     credentials in the same row.
 *   - The runs are one group's, found over the whole run (ImagingStats, with
 *     its own DB test), and carry the host scope when one is given.
 *   - The page needs storagegroup.view, as List All Storage Groups does, on
 *     all four subs. This slice changes no permission.
 *   - Overview is first in the Storage Groups menu, the pane polls with a
 *     setInterval that guards on its own element (ADR 0012), and the node's
 *     disk is asked once per pane open, never in the poll.
 *
 * Usage: php tests/storagegroup-overview-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Pages\StorageGroupManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('storagegroup-overview-page');

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';

/**
 * Records each statement and its binds. FogFakeDb answers with no rows, and
 * refuses a statement whose placeholders and binds disagree.
 */
class StorageGroupOverviewDb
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

$db = new StorageGroupOverviewDb();

// 1. The group list: scope, search, cap.
$out = StorageGroupManagement::overviewGroups('');
$t->check('one query for the list', 1 === count($db->sql));
$t->check(
    'the node count is a correlated COUNT over the group\'s members',
    false !== strpos(
        $db->sql[0],
        '(SELECT COUNT(*) FROM `nfsGroupMembers` WHERE '
        . '`nfsGroupMembers`.`ngmGroupID` = `nfsGroups`.`ngID`)'
    )
);
$t->check('no rows is an empty list, not [false]', [] === $out['groups']);
$t->check(
    'the groups themselves have no scope clause in core',
    false === strpos($db->sql[0], 'AND (')
);
$db->reset();
StorageGroupManagement::overviewGroups('', '`nfsGroups`.`ngID` IN (3)');
$t->check(
    'a group scope from a plugin bounds the list',
    1 === substr_count($db->sql[0], 'AND (`nfsGroups`.`ngID` IN (3))')
);
$db->reset();
StorageGroupManagement::overviewGroups('50%_a!');
$t->check(
    'the search is bound and its wildcards escaped',
    ['%50!%!_a!!%'] === array_values($db->binds[0])
        && false === strpos($db->sql[0], '50%')
        && false !== strpos($db->sql[0], "ESCAPE '!'")
);
$db->reset();
$db->db->responder = function ($sql, $binds) {
    $rows = [];
    for ($i = 1; $i <= StorageGroupManagement::OVERVIEW_GROUP_ROWS + 1; $i++) {
        $rows[] = ['id' => (string)$i, 'name' => 'G' . $i, 'nodes' => '2'];
    }
    return $rows;
};
$full = StorageGroupManagement::overviewGroups('');
$t->check(
    'a list over the cap is cut to the cap and says there is more',
    StorageGroupManagement::OVERVIEW_GROUP_ROWS === count($full['groups'])
        && true === $full['more']
        && 2 === $full['groups'][0]['nodes']
        && 1 === $full['groups'][0]['id']
);
$db->reset();
StorageGroupManagement::overviewGroups('');
$t->check(
    'the row limit is the cap plus one, in the query',
    1 === preg_match('/LIMIT 201$/', $db->sql[0])
);

// 2. Images and snapins assigned: the group bind, and the join that drops a
// deleted image or snapin.
$db->reset();
StorageGroupManagement::overviewAssigned(5);
$t->check(
    'images and snapins: two counts, each bound on the group',
    2 === count($db->sql)
        && [[':group' => 5], [':group' => 5]] === $db->binds
);
$t->check(
    'images count joins images, so a deleted image does not count',
    false !== strpos($db->sql[0], 'FROM `imageGroupAssoc` JOIN '
        . '`images` ON `images`.`imageID` = `imageGroupAssoc`.`igaImageID`')
        && false !== strpos($db->sql[0], '`imageGroupAssoc`.`igaStorageGroupID` = :group')
);
$t->check(
    'snapins count joins snapins, so a deleted snapin does not count',
    false !== strpos($db->sql[1], 'FROM `snapinGroupAssoc` JOIN '
        . '`snapins` ON `snapins`.`sID` = `snapinGroupAssoc`.`sgaSnapinID`')
        && false !== strpos($db->sql[1], '`snapinGroupAssoc`.`sgaStorageGroupID` = :group')
);

// 3. The nodes: named columns, the group bind, the load from the node.
$db->reset();
$none = StorageGroupManagement::overviewGroupNodes(5);
$t->check(
    'the nodes query is bound on the group and names its columns',
    1 === count($db->sql) && [':group' => 5] === $db->binds[0]
        && false !== strpos($db->sql[0], '`ngmGroupID` = :group')
        && 1 !== preg_match('/ngm(User|Pass|Key)|SELECT \*/', $db->sql[0])
);
$t->check('no nodes is an empty list, not [false]', [] === $none);
$db->reset();
$db->db->responder = function ($sql, $binds) {
    if (false === strpos($sql, '`ngmGroupID` = :group')) {
        return null;
    }
    return [
        ['id' => '5', 'name' => 'n1', 'master' => '1', 'enabled' => '1', 'max' => '10'],
        ['id' => '6', 'name' => 'n2', 'master' => '0', 'enabled' => '0', 'max' => '4']
    ];
};
$nodes = StorageGroupManagement::overviewGroupNodes(3);
$t->check(
    'a node row becomes id, name, role, enabled, max and a used and queued count',
    2 === count($nodes)
        && 5 === $nodes[0]['id'] && 'n1' === $nodes[0]['name']
        && true === $nodes[0]['master'] && true === $nodes[0]['enabled']
        && 10 === $nodes[0]['max'] && is_int($nodes[0]['used'])
        && is_int($nodes[0]['queued'])
        && false === $nodes[1]['master'] && false === $nodes[1]['enabled']
        && 4 === $nodes[1]['max']
);
$src = file_get_contents($root . '/src/Pages/StorageGroupManagement.php');
$t->check(
    'the live load is the node\'s own slot counts',
    false !== strpos($src, '$node->getUsedSlotCount()')
        && false !== strpos($src, '$node->getQueuedSlotCount()')
        && false !== strpos($src, "'max' => (int)\$row['max']")
);

// 3b. The Integrity column (#2429): one grouped read, counted in PHP through
// ImageIntegrity::derive().
$mgr = new FOG\Managers\ImageVerificationManager();
$db->reset();
$empty = $mgr->nodeSummaries([5, 6], []);
$t->check(
    'no image means no query and an empty summary for each node',
    [] === $db->sql && [5 => [], 6 => []] === $empty
);
$db->reset();
$db->db->responder = function ($sql, $binds) use ($db) {
    $db->sql[] = $sql;
    $db->binds[] = $binds;
    if (false === strpos($sql, '`imageVerifications`')) {
        return null;
    }
    return [
        ['node' => '5', 'image' => '1', 'state' => 'verified', 'gen' => '3', 'imggen' => '3'],
        ['node' => '5', 'image' => '2', 'state' => 'verified', 'gen' => '3', 'imggen' => '3'],
        ['node' => '5', 'image' => '3', 'state' => 'verified', 'gen' => '2', 'imggen' => '3'],
        ['node' => '5', 'image' => '4', 'state' => 'failed', 'gen' => '3', 'imggen' => '3'],
        ['node' => '6', 'image' => '1', 'state' => 'unavailable', 'gen' => '3', 'imggen' => '3']
    ];
};
$sum = $mgr->nodeSummaries([5, 6], [1, 2, 3, 4, 5]);
// nodeSummaries() also reads the validity setting (validCutoff()), which the
// fake database answers with no row; only the verification statement counts.
$sumSql = array_values(
    array_filter(
        $db->sql,
        function ($sql) {
            return false !== strpos($sql, '`imageVerifications`');
        }
    )
);
$t->check(
    'the counts come from one grouped query over the node and image ids',
    1 === count($sumSql)
        && false !== strpos($sumSql[0], '`ivNodeID` IN (5,6)')
        && false !== strpos($sumSql[0], '`ivImageID` IN (1,2,3,4,5)')
        && false !== strpos($sumSql[0], '`images`.`imageGeneration` AS `imggen`')
        && 1 !== preg_match('/ivMessage|ivFailures/', $sumSql[0])
);
$t->check(
    'a Verified, a Stale and a Not Verified copy are counted by derived state',
    2 === $sum[5]['verified'] && 1 === $sum[5]['stale']
        && 1 === $sum[5]['failed'] && 1 === $sum[5]['notverified']
        && 1 === $sum[6]['unavailable'] && 4 === $sum[6]['notverified']
);
$db->reset();
$db->db->responder = function ($sql, $binds) use ($db) {
    $db->sql[] = $sql;
    $db->binds[] = $binds;
    if (false !== strpos($sql, '`imageGroupAssoc`')) {
        return [['id' => '1'], ['id' => '2'], ['id' => '3']];
    }
    if (false !== strpos($sql, '`imageVerifications`')) {
        return [
            ['node' => '5', 'image' => '1', 'state' => 'verified', 'gen' => '3', 'imggen' => '3'],
            ['node' => '5', 'image' => '2', 'state' => 'verified', 'gen' => '2', 'imggen' => '3']
        ];
    }
    return null;
};
$withInteg = StorageGroupManagement::overviewNodeIntegrity(
    3,
    [['id' => 5, 'name' => 'n1'], ['id' => 6, 'name' => 'n2']]
);
$labels = array_column($withInteg[0]['integrity'], 'count', 'label');
$t->check(
    'the node summary is Verified 1, Stale 1, Not Verified 1, with no zero count',
    ['Verified' => 1, 'Not Verified' => 1, 'Stale' => 1] == $labels
        && 3 === count($withInteg[0]['integrity'])
        && ['Not Verified' => 3] === array_column($withInteg[1]['integrity'], 'count', 'label')
        && false !== strpos($db->sql[0], "`images`.`imageEnabled` = '1'")
        && [':group' => 3] === $db->binds[0]
);
// Expired (#2429, phase 3): with the validity period on, a Verified copy read
// before the cutoff, or at an unknown time, counts as Expired.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYVALIDDAYS' => ['value' => '30', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$now30 = FOG\Base\FOGBase::niceDate('now')->format('Y-m-d H:i:s');
$old90 = FOG\Base\FOGBase::niceDate('now')->modify('-90 days')->format('Y-m-d H:i:s');
$db->reset();
$db->db->responder = function ($sql, $binds) use ($db, $now30, $old90) {
    $db->sql[] = $sql;
    $db->binds[] = $binds;
    if (false === strpos($sql, '`imageVerifications`')) {
        return null;
    }
    return [
        ['node' => '5', 'image' => '1', 'state' => 'verified', 'gen' => '3', 'imggen' => '3', 'readat' => $now30],
        ['node' => '5', 'image' => '2', 'state' => 'verified', 'gen' => '3', 'imggen' => '3', 'readat' => $old90],
        ['node' => '5', 'image' => '3', 'state' => 'verified', 'gen' => '3', 'imggen' => '3', 'readat' => null]
    ];
};
$exp = $mgr->nodeSummaries([5], [1, 2, 3]);
$t->check(
    'the summary reads ivReadAt and counts an old or unknown read as Expired',
    false !== strpos($db->sql[0], '`imageVerifications`.`ivReadAt` AS `readat`')
        && 1 === $exp[5]['verified'] && 2 === $exp[5]['expired']
);
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$db->reset();
$db->record();
$noImages = StorageGroupManagement::overviewNodeIntegrity(3, [['id' => 5]]);
$t->check('a group with no enabled image gives an empty summary', [] === $noImages[0]['integrity']);
$t->check(
    'getOverview sends the summary and the page has an Integrity header',
    false !== strpos($src, 'self::overviewNodeIntegrity(')
        && false !== strpos($src, "_('Integrity')")
);

// 4. The activity: the group id binds into every runs statement, the host
// scope rides beside it, and the four kinds come back.
$hostFrag = '`taskLog`.`logHostID` IN (SELECT 7)';
$db->reset();
$kinds = StorageGroupManagement::overviewImagingKinds(
    $hostFrag,
    null,
    null,
    ['group' => 12]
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
    'the runs statement filters on the group over the whole run (HAVING)',
    1 === count($runsSql)
        && 1 === preg_match(
            '/HAVING\s+SUM\(`taskStateID` <> :canceled\)\s*>\s*0\s+'
            . 'AND SUM\(`logStorageGroupID` = :storageID\)\s*>\s*0/',
            $db->sql[$runsSql[0]]
        )
        && 12 === ($db->binds[$runsSql[0]][':storageID'] ?? null)
);
$t->check(
    'the group filter is not a WHERE on the row, and no node filter is added',
    1 !== preg_match(
        '/WHERE[^H]*logStorageGroupID/s',
        $db->sql[$runsSql[0]]
    )
        && false === strpos($db->sql[$runsSql[0]], 'logStorageNodeID')
);
$t->check(
    'the host scope rides beside the group filter',
    false !== strpos($db->sql[$runsSql[0]], 'AND (' . $hostFrag . ')')
);
$t->check(
    'four kinds, each a zero filled series of the chart days',
    ['deploy', 'capture', 'multicast', 'other'] === array_column($kinds, 'key')
        && StorageGroupManagement::OVERVIEW_CHART_DAYS === count($kinds[0]['data'])
);
$db->reset();
StorageGroupManagement::overviewImagingKinds(null, null, null, ['group' => 12]);
$t->check(
    'unscoped: no host scope on the runs statement',
    false === strpos(implode("\n", $db->sql), 'AND (')
);

// 4c. getOverview() itself, with a stub group of id 12. jsonSend() exits, so a
// subclass captures the body and ends the call with an exception.
$page = new class extends StorageGroupManagement {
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
            return ['id' => 12, 'name' => 'Main'][$key] ?? '';
        }
        public function isValid()
        {
            return true;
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
    'getOverview answers the tiles, the chart and the nodes',
    is_array($body)
        && [] === array_diff(
            ['nodesEnabled', 'nodesTotal', 'images', 'snapins', 'kinds', 'nodes'],
            array_keys($body)
        )
);
$groupBinds = [];
foreach ($db->sql as $i => $sql) {
    if (false !== strpos($sql, 'FROM `taskLog`')) {
        $groupBinds[] = $db->binds[$i][':storageID'] ?? null;
    }
}
$t->check(
    'getOverview binds the id of its own group on the runs statement',
    [12] === $groupBinds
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

// 5. Permission: storagegroup.view on all four subs, as List All Storage
// Groups. No Authorization change is part of this page.
foreach (
    ['overview', 'overviewPane', 'getOverview', 'getOverviewStoragegroups'] as $sub
) {
    $t->check(
        "GET $sub needs storagegroup.view",
        'storagegroup.view' === Authorization::resolvePagePermission(
            'storagegroup',
            $sub,
            false
        )
    );
}
$t->check(
    'List All Storage Groups needs the same permission',
    Authorization::resolvePagePermission('storagegroup', 'list', false)
        === Authorization::resolvePagePermission('storagegroup', 'overview', false)
);
$t->check(
    'the disk call is the Dashboard\'s own route, on the exempt home node',
    null === Authorization::resolvePagePermission('home', 'diskusage', false)
);

// 6. The menu: Overview first.
$menu = FogTestHarness::callStatic(
    'FOG\Base\FOGPage',
    '_nodeMenuStrings',
    ['storagegroup']
);
$t->check(
    'Overview is the first Storage Groups menu entry',
    'overview' === array_key_first($menu) && 'list' === array_keys($menu)[1]
);

// 7. The script: guarded poll on its own element, one setInterval, the disk
// asked once.
$js = file_get_contents(
    $root . '/management/js/fog/storagegroup/fog.storagegroup.overview.js'
);
$t->check(
    'the script calls the shared $.fogOverview and keeps no copy of the list',
    false !== strpos($js, '$.fogOverview({')
        && false === strpos($js, 'function renderList')
);
$t->check(
    'the poll guards on the pane element before the request',
    1 === preg_match(
        "/function loadStoragegroupOverview\(\) \{.*?"
        . "querySelector\('#storagegroup-overview-card'\).*?return;.*?\\\$\.ajax/s",
        $js
    )
);
$t->check(
    'the pane refreshes on setInterval, not a setTimeout chain',
    1 === preg_match('/setInterval\(loadStoragegroupOverview,/', $js)
        && false === strpos($js, 'setTimeout(loadStoragegroupOverview')
);
$t->check(
    'an answer for a group the user has left is dropped',
    1 === preg_match(
        '/if \(id === overview\.selectedId\(\)\) \{\s*renderStoragegroupOverview\(d, id\)/',
        $js
    )
);
$t->check(
    'the chart and the tiles are the shared ones, with no copy here',
    false !== strpos($js, '$.fogOverview.renderStackedChart(')
        // All three tiles are clickable counts now, so none goes through
        // setTile(); the shared count script draws them.
        && false !== strpos($js, '$.overviewListCount(')
        && false === strpos($js, 'function renderChart')
);
$t->check(
    'the disk is asked once per pane open: behind a flag the pane resets',
    1 === preg_match(
        '/if \(!diskAsked\) \{\s*diskAsked = true;\s*loadDisks\(/',
        $js
    )
        && 1 === preg_match(
            '/beforePane: function\(\) \{.*?diskAsked = false;/s',
            $js
        )
        && 1 === substr_count($js, 'sub=diskusage')
);
$t->check(
    'the disk call is made only from loadDisks, never from the poll function',
    1 !== preg_match('/function loadStoragegroupOverview\(\)[^}]*diskusage/s', $js)
);
$t->check(
    'the script escapes the node name and every cell it writes',
    false !== strpos($js, '$.escapeHtml(n.name)')
        && false !== strpos($js, '$.escapeHtml(disk[id]')
        && false !== strpos($js, '$.escapeHtml(n.master ? i18n.master : i18n.member)')
);

$t->check(
    'the script escapes each summary label and renders a dash for none',
    false !== strpos($js, '$.escapeHtml(s.label)')
        && false !== strpos($js, "parts.join(' &middot; ') : '—'")
        && false !== strpos($js, 'integritySummary(n.integrity)')
        && false !== strpos($js, '<td colspan="6" class="text-muted">')
);

// 8. Text and headers.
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
        "_('Runs from before FOG recorded the storage group are not counted.')"
    )
);
$t->check(
    'the pane title links to the edit page, escaped',
    false !== strpos($src, "'<a href=\"?node=storagegroup&sub=edit&id=' . \$groupID")
        && false !== strpos($src, "\\Initiator::e((string)\$this->obj->get('name'))")
);

$t->finish();
