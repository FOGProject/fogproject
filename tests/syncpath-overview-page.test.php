<?php
/**
 * Storage Sync -> Overview: the page, the list, the targets and the pane.
 *
 * SyncPathManagement::overview() renders the shared shell with its filters,
 * overviewItems() builds the list, overviewTargets() says which nodes the
 * service copies an item to, and overviewPaneData() is what the 10 minute poll
 * reads. The rules pinned:
 *
 *   - Storage Sync has an Overview menu entry, first, and the page needs
 *     syncpath.view on all four subs.
 *   - The selected item travels as item= with kind=, never id=. The node
 *     filter is named storagenode, never node (the routing parameter).
 *   - A kind that is not syncpath, snapin or image answers 404.
 *   - Snapins are listed only to a user who holds snapin.view, and kind=snapin
 *     takes the snapin list permission. The images and the buttons of the page
 *     are in tests/syncpath-overview-actions.test.php (#3844).
 *   - A sync item goes to every enabled member of every group that has an
 *     enabled master (nodesInEveryGroup), associated or not, and from the
 *     primary group's master to the master of each other associated group. A
 *     snapin goes only to the associated groups.
 *   - The group and node filters narrow the list, the table and the tiles.
 *   - An item that is disabled has no target and no badge, and its pane says
 *     Storage Sync does not copy it.
 *   - A sync item that is enabled and not set to replicate is manual only
 *     (#3848): it has the targets, the tiles and the badge of its recorded
 *     states, and its pane says that the schedule skips it. A snapin with
 *     Replicate off has no target, as before. The button Sync now is in
 *     tests/syncpath-sync-now-pane.test.php.
 *   - The badge is the count of failed, offline and refused nodes; it is red
 *     for a failed or offline node, otherwise yellow. A pending state is not a
 *     problem.
 *   - The script polls with a setInterval of 10 minutes that guards on its own
 *     element and sends the filters and the kind. The faster poll of a Sync now
 *     is in tests/syncpath-sync-now-js.test.sh.
 *
 * Usage: php tests/syncpath-overview-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Pages\SyncPathManagement;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/sync-now-fake-pdo.php';

FogTestHarness::boot('syncpath-overview-page');

$t = new FogChecks();
$root = dirname(__DIR__) . '/packages/web';

// The world of the brief's Example, plus a third group the sync item is not
// associated with.
//   group 1 "Default": master A(1), members B(2), C(3). Primary.
//   group 2 "Branch":  master D(4), member E(5).
//   group 3 "Extra":   master F(6), member G(7). Not associated.
//   sync item 2 "Drivers", snapin 2 "Agent", both in groups 1 and 2.
//   sync item 3 "Off" is disabled.
//   sync item 4 "Hand" is not set to replicate, and snapin 4 is not either. They
//   are there when $world->manual is true.
$world = new class {
    public $manual = false;
    /** @var string[] */
    public $sql = [];
    public $states = [
        // [item, node, state, lastCheck, lastChange, message]
        [2, 2, 'insync', '2026-12-05 10:30:00', '2026-12-05 10:00:00', ''],
        [2, 3, 'refused', '2026-12-05 10:30:00', '2026-12-05 09:00:00',
            'A folder in the path is a symlink.'],
        [2, 4, 'insync', '2026-12-05 10:30:00', '2026-12-05 08:00:00', ''],
        [2, 5, 'offline', '2026-12-05 10:30:00', '2026-12-05 07:00:00',
            'server does not appear to be online']
    ];
    public $snapinStates = [];
    public $cycle = '2026-12-05 10:31:00';
    public function reset()
    {
        $this->sql = [];
    }
    public function likeCount()
    {
        return count(
            array_filter(
                $this->sql,
                function ($sql) {
                    return false !== strpos($sql, 'LIKE');
                }
            )
        );
    }
    public function escapedLikeCount()
    {
        return count(
            array_filter(
                $this->sql,
                function ($sql) {
                    return false !== strpos($sql, "LIKE :search ESCAPE '!'")
                        && false === strpos($sql, '50%');
                }
            )
        );
    }
};
$db = FogTestHarness::fakeDb();
// What SyncNow reads for the pane of a sync item. No Sync now was asked for.
$raw = new SyncNowFakePdo();
$raw->nodes = [
    [1, 'A', 1, 'Default', true], [2, 'B', 1, 'Default', false], [3, 'C', 1, 'Default', false],
    [4, 'D', 2, 'Branch', true], [5, 'E', 2, 'Branch', false], [6, 'F', 3, 'Extra', true], [7, 'G', 3, 'Extra', false]
];
$raw->items = [
    2 => ['spName' => 'Drivers', 'spPath' => 'drivers', 'spIsEnabled' => '1', 'groups' => [1 => '1', 2 => '0']],
    4 => ['spName' => 'Hand', 'spPath' => 'hand', 'spIsEnabled' => '1', 'groups' => [1 => '1']]
];
$db->pdo = $raw;
$db->responder = function ($sql, $binds) use ($world) {
    $world->sql[] = $sql;
    if (false !== strpos($sql, 'FROM `nfsGroupMembers` JOIN `nfsGroups`')) {
        return [
            ['id' => '1', 'name' => 'A', 'grp' => '1', 'gname' => 'Default', 'master' => '1'],
            ['id' => '2', 'name' => 'B', 'grp' => '1', 'gname' => 'Default', 'master' => '0'],
            ['id' => '3', 'name' => 'C', 'grp' => '1', 'gname' => 'Default', 'master' => '0'],
            ['id' => '4', 'name' => 'D', 'grp' => '2', 'gname' => 'Branch', 'master' => '1'],
            ['id' => '5', 'name' => 'E', 'grp' => '2', 'gname' => 'Branch', 'master' => '0'],
            ['id' => '6', 'name' => 'F', 'grp' => '3', 'gname' => 'Extra', 'master' => '1'],
            ['id' => '7', 'name' => 'G', 'grp' => '3', 'gname' => 'Extra', 'master' => '0']
        ];
    }
    if (false !== strpos($sql, 'FROM `syncPaths`')) {
        $rows = [
            ['id' => '2', 'name' => 'Drivers', 'en' => '1', 'rep' => '1', 'path' => 'drivers'],
            ['id' => '3', 'name' => 'Off', 'en' => '0', 'rep' => '1', 'path' => 'off']
        ];
        if ($world->manual) {
            $rows[] = ['id' => '4', 'name' => 'Hand', 'en' => '1', 'rep' => '0', 'path' => 'hand'];
        }
        if (isset($binds[':item'])) {
            $rows = array_values(array_filter($rows, function ($r) use ($binds) {
                return (int)$r['id'] === (int)$binds[':item'];
            }));
        }
        return $rows;
    }
    if (false !== strpos($sql, 'FROM `snapins`')) {
        $rows = [['id' => '2', 'name' => 'Agent', 'en' => '1', 'rep' => '1']];
        return $world->manual ? [['id' => '4', 'name' => 'Skipped', 'en' => '1', 'rep' => '0']] : $rows;
    }
    if (false !== strpos($sql, 'FROM `syncPathGroupAssoc`')) {
        return [
            ['item' => '2', 'grp' => '1', 'prim' => '1'],
            ['item' => '2', 'grp' => '2', 'prim' => '0'],
            ['item' => '3', 'grp' => '1', 'prim' => '1'],
            ['item' => '4', 'grp' => '1', 'prim' => '1']
        ];
    }
    if (false !== strpos($sql, 'FROM `snapinGroupAssoc`')) {
        return [
            ['item' => '2', 'grp' => '1', 'prim' => '1'],
            ['item' => '2', 'grp' => '2', 'prim' => '0'],
            ['item' => '4', 'grp' => '1', 'prim' => '1']
        ];
    }
    if (false !== strpos($sql, 'FROM `syncStates`')) {
        $src = 'snapin' === $binds[':kind']
            ? $world->snapinStates
            : $world->states;
        $rows = [];
        foreach ($src as $s) {
            if (isset($binds[':item']) && (int)$binds[':item'] !== $s[0]) {
                continue;
            }
            $rows[] = [
                'item' => (string)$s[0], 'node' => (string)$s[1],
                'state' => $s[2], 'chk' => $s[3], 'chg' => $s[4], 'msg' => $s[5]
            ];
        }
        return $rows;
    }
    if (false !== strpos($sql, 'MAX(`ngmSyncCycleEnd`)')) {
        return [['cycle' => $world->cycle]];
    }
    return null;
};

/**
 * The page with no constructor, jsonSend() captured, and a user who holds the
 * permissions the test sets.
 */
$page = new class extends SyncPathManagement {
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
    public function run($sub)
    {
        self::$code = 0;
        self::$body = '';
        ob_start();
        try {
            $this->$sub();
        } catch (\RuntimeException $e) {
            if ('sent' !== $e->getMessage()) {
                ob_end_clean();
                throw $e;
            }
        }
        return ob_get_clean();
    }
};
$user = new class {
    public function isValid()
    {
        return true;
    }
    public function get($key)
    {
        return 5;
    }
};
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy']);
/**
 * Sets the permissions the user holds.
 *
 * @param array $perms permission strings
 *
 * @return void
 */
function setPerms(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [5 => $perms]);
}
setPerms(['syncpath.view', 'snapin.view']);

// 1. The permission and the menu.
foreach (['overview', 'overviewPane', 'getOverview', 'getOverviewSyncItems'] as $sub) {
    $t->check(
        "GET $sub needs syncpath.view",
        'syncpath.view' === Authorization::resolvePagePermission('syncpath', $sub, false)
    );
}
$menu = FogTestHarness::callStatic('FOG\Base\FOGPage', '_nodeMenuStrings', ['syncpath']);
$t->check(
    'Overview is the first Storage Sync menu entry, then the list',
    'overview' === array_key_first($menu) && 'list' === array_keys($menu)[1]
);

// 2. The target nodes, from the brief's Example.
$nodes = SyncPathManagement::overviewNodes();
$names = function (array $targets) {
    return implode(',', array_column($targets, 'name'));
};
$both = [1 => true, 2 => false];
$t->check(
    'a sync item goes to B and C from A, to D from A, and to E from D',
    'B,C,D,E,G' === $names(SyncPathManagement::overviewTargets($nodes, $both, true))
);
$t->check(
    'a sync item reaches G, a member of a group it is not associated with',
    in_array('G', array_column(SyncPathManagement::overviewTargets($nodes, $both, true), 'name'), true)
);
$t->check(
    'a snapin goes only to the associated groups, and G and F are not targets',
    'B,C,D,E' === $names(SyncPathManagement::overviewTargets($nodes, $both, false))
);
$t->check(
    'the master of the primary group is not a target; the source is A',
    !in_array('A', array_column(SyncPathManagement::overviewTargets($nodes, $both, true), 'name'), true)
);
$t->check(
    'with no primary group there is no group pass, so no master is a target',
    'B,C,E,G' === $names(SyncPathManagement::overviewTargets($nodes, [1 => false, 2 => false], true))
);
$noMaster = array_values(array_filter($nodes, function ($n) {
    return !($n['group'] === 2 && $n['master']);
}));
$t->check(
    'a group with no enabled master runs no pass, so its members are no targets',
    'B,C,G' === $names(SyncPathManagement::overviewTargets($noMaster, $both, true))
);

// 3. The list: the Example's badge, the filters, the kind label.
$kinds = ['syncpath', 'snapin'];
$list = SyncPathManagement::overviewItems('', $kinds, 0, 0);
$byKey = [];
foreach ($list['items'] as $i) {
    $byKey[$i['kind'] . ':' . $i['id']] = $i;
}
$t->check(
    'the list holds the sync items, then the snapins, each named by its kind',
    ['syncpath:2', 'syncpath:3', 'snapin:2'] === array_keys($byKey)
);
$t->check(
    'the row reads "Sync item: Drivers"',
    'Sync item: Drivers' === $byKey['syncpath:2']['name']
        && 'Snapin: Agent' === $byKey['snapin:2']['name']
);
$t->check(
    'refused C and offline E (G has no row) make a red badge 2',
    2 === $byKey['syncpath:2']['problems']
        && 'text-bg-danger' === $byKey['syncpath:2']['badgeClass']
);
$t->check(
    'a disabled item has no target, so no badge',
    0 === $byKey['syncpath:3']['problems']
);
$t->check(
    'a snapin with no recorded state has no problem',
    0 === $byKey['snapin:2']['problems']
);
$branch = SyncPathManagement::overviewItems('', $kinds, 2, 0);
$bk = [];
foreach ($branch['items'] as $i) {
    $bk[$i['kind'] . ':' . $i['id']] = $i;
}
$t->check(
    'with Storage Group Branch the badge is red 1',
    1 === $bk['syncpath:2']['problems'] && 'text-bg-danger' === $bk['syncpath:2']['badgeClass']
);
$t->check(
    'a group filter drops the item that has no target in the group',
    !isset($bk['syncpath:3'])
);
$nodeOnly = SyncPathManagement::overviewItems('', $kinds, 0, 3);
$t->check(
    'a node filter keeps the items that target the node, with the badge of that node',
    ['syncpath:2', 'snapin:2'] === array_map(
        function ($i) {
            return $i['kind'] . ':' . $i['id'];
        },
        $nodeOnly['items']
    )
        && 1 === $nodeOnly['items'][0]['problems']
        && 'text-bg-warning' === $nodeOnly['items'][0]['badgeClass']
);
$noSnap = SyncPathManagement::overviewItems('', ['syncpath'], 0, 0);
$t->check(
    'without the kind snapin the list holds no snapin',
    [] === array_filter($noSnap['items'], function ($i) {
        return 'snapin' === $i['kind'];
    })
);
$world->reset();
SyncPathManagement::overviewItems('50%_a!', $kinds, 0, 0);
$t->check(
    'the search is a bound, escaped LIKE on both kinds',
    2 === $world->likeCount() && 2 === $world->escapedLikeCount()
);
$t->check(
    'the list has a pending state that is not a problem',
    0 === SyncPathManagement::overviewSummary(
        [['state' => 'pending', 'lastChange' => '']]
    )['problems']
);
$sum = SyncPathManagement::overviewSummary(
    [
        ['state' => 'refused', 'lastChange' => ''],
        ['state' => 'insync', 'lastChange' => '2026-01-01 00:00:00'],
        ['state' => 'insync', 'lastChange' => '2026-02-01 00:00:00']
    ]
);
$t->check(
    'a refused node alone is a yellow badge; the last copy is the newest in-sync change',
    1 === $sum['problems'] && false === $sum['severe']
        && '2026-02-01 00:00:00' === $sum['lastCopy'] && 2 === $sum['insync']
);

// 4. The getOverviewSyncItems sub: the snapin gate on the list.
$_GET = [];
$page->run('getOverviewSyncItems');
$body = json_decode((string)$page::$body, true);
$t->check(
    'the list sub with snapin.view includes a snapin',
    200 === (int)$page::$code && in_array('snapin', array_column($body['items'], 'kind'), true)
);
setPerms(['syncpath.view']);
$page->run('getOverviewSyncItems');
$body = json_decode((string)$page::$body, true);
$t->check(
    'the list sub without snapin.view includes no snapin',
    !in_array('snapin', array_column($body['items'], 'kind'), true)
        && in_array('syncpath', array_column($body['items'], 'kind'), true)
);
$_GET = ['group' => '2', 'storagenode' => '0'];
$page->run('getOverviewSyncItems');
$body = json_decode((string)$page::$body, true);
$t->check(
    'the list sub reads group= from the request',
    ['Sync item: Drivers'] === array_column($body['items'], 'name')
);

// 5. The kind: unknown is 404, a snapin needs snapin.view.
foreach (['overview', 'overviewPane', 'getOverview'] as $sub) {
    $_GET = ['item' => '2', 'kind' => 'host'];
    setPerms(['syncpath.view', 'snapin.view']);
    $page->run($sub);
    $t->check("$sub with kind=host answers 404", 404 === (int)$page::$code);
}
$_GET = ['item' => '2', 'kind' => 'snapin'];
$t->check(
    'the snapin kind takes the permission of the snapin list',
    'snapin.view' === Authorization::resolvePagePermission('snapin', 'list', false)
);
// The 403 itself is in tests/syncpath-overview-actions.test.php, through the dispatch.
$src = file_get_contents($root . '/src/Pages/SyncPathManagement.php');

// 6. The shell: item= and the filters.
$_GET = ['item' => '2', 'kind' => 'syncpath'];
setPerms(['syncpath.view', 'snapin.view']);
$html = $page->run('overview');
$t->check(
    'the shell is the Storage Sync overview and carries data-id-param="item"',
    false !== strpos($html, 'id="syncpath-overview"')
        && false !== strpos($html, ' data-id-param="item"')
        && false !== strpos($html, ' data-selected="2"')
        && false !== strpos($html, 'data-list-sub="getOverviewSyncItems"')
);
$t->check(
    'the Storage Group filter lists the groups',
    false !== strpos($html, 'data-filter-name="group"')
        && false !== strpos($html, '<option value="1">Default</option>')
        && false !== strpos($html, '<option value="3">Extra</option>')
);
$t->check(
    'the Storage Node filter is storagenode, not node, and each option has its group',
    false !== strpos($html, 'data-filter-name="storagenode"')
        && false === strpos($html, 'data-filter-name="node"')
        && false !== strpos($html, '<option value="5" data-group="2">E</option>')
);
$t->check('the title is Storage Sync Overview', 'Storage Sync Overview' === $page->title);

// 7. The pane: markup and data.
$pane = $page->run('overviewPane');
$t->check(
    'the pane has the card, three tiles, the node table and the refresh text',
    false !== strpos($pane, 'id="syncpath-overview-card"')
        && false !== strpos($pane, 'data-item-id="2"')
        && false !== strpos($pane, 'data-kind="syncpath"')
        && false !== strpos($pane, 'id="syncpath-overview-tile-insync"')
        && false !== strpos($pane, 'id="syncpath-overview-tile-problems"')
        && false !== strpos($pane, 'id="syncpath-overview-tile-lastcopy"')
        && false !== strpos($pane, 'Nodes in Sync')
        && false !== strpos($pane, 'Last Copy')
        && false !== strpos($pane, '<th>Storage Node</th><th>Storage Group</th><th>Role</th><th>State</th><th>Last Check</th><th>Message</th>')
        && false !== strpos($pane, 'Refreshes every 10 minutes.')
);
$t->check(
    'the pane title links to the sync item\'s edit page, escaped',
    false !== strpos($pane, '<a href="?node=syncpath&sub=edit&id=2">Sync item: Drivers</a>')
);
$_GET = ['item' => '3', 'kind' => 'syncpath'];
$off = $page->run('overviewPane');
$t->check(
    'a disabled item shows the "does not copy" line, with no tiles and no table',
    false !== strpos($off, 'Storage Sync does not copy this item: it is disabled or not set to replicate.')
        && false === strpos($off, 'syncpath-overview-card')
        && false === strpos($off, 'syncpath-overview-nodes')
);
$_GET = ['item' => '99', 'kind' => 'syncpath'];
$page->run('overviewPane');
$t->check('an item that does not exist answers 404', 404 === (int)$page::$code);

$_GET = ['item' => '2', 'kind' => 'syncpath'];
$page->run('getOverview');
$d = json_decode((string)$page::$body, true);
$byName = [];
foreach ($d['rows'] as $r) {
    $byName[$r['name']] = $r;
}
$t->check(
    'the data is B C D E G, in the order of the table',
    ['B', 'C', 'D', 'E', 'G'] === array_column($d['rows'], 'name')
);
$t->check(
    'Nodes in Sync is 2 of 5 with G not checked, Problems is 2',
    2 === $d['insync'] && 5 === $d['total'] && 2 === $d['problems']
        && '' === $byName['G']['state']
);
$t->check(
    'a row carries the group, the role, the state, the message and the times',
    'Branch' === $byName['D']['group'] && true === $byName['D']['master']
        && false === $byName['E']['master'] && 'offline' === $byName['E']['state']
        && 'server does not appear to be online' === $byName['E']['message']
        && '' !== $byName['E']['lastCheck']
);
$t->check(
    'the cycle is the newest end of the masters in scope, and Last Copy is set',
    '' !== $d['cycle'] && '' !== $d['lastCopy']
);
$_GET = ['item' => '2', 'kind' => 'syncpath', 'group' => '2'];
$page->run('getOverview');
$d = json_decode((string)$page::$body, true);
$t->check(
    'with Storage Group Branch the table is D and E, and Nodes in Sync is 1 of 2',
    ['D', 'E'] === array_column($d['rows'], 'name')
        && 1 === $d['insync'] && 2 === $d['total'] && 1 === $d['problems']
);
$_GET = ['item' => '2', 'kind' => 'syncpath', 'storagenode' => '3'];
$page->run('getOverview');
$d = json_decode((string)$page::$body, true);
$t->check(
    'with Storage Node C the table is C only',
    ['C'] === array_column($d['rows'], 'name') && 0 === $d['insync'] && 1 === $d['total']
);
$_GET = ['item' => '2', 'kind' => 'syncpath', 'group' => '2', 'storagenode' => '3'];
$page->run('getOverview');
$d = json_decode((string)$page::$body, true);
$t->check('a node outside the chosen group leaves no row', [] === $d['rows']);
$world->snapinStates = [[2, 2, 'pending', '2026-12-05 10:30:00', '2026-12-05 10:00:00', '1 files not yet confirmed']];
$_GET = ['item' => '2', 'kind' => 'snapin'];
$page->run('getOverview');
$d = json_decode((string)$page::$body, true);
$t->check(
    'a snapin pane reads the snapin states, and pending is not a problem',
    ['B', 'C', 'D', 'E'] === array_column($d['rows'], 'name')
        && 'pending' === $d['rows'][0]['state'] && 0 === $d['problems']
);
$t->check(
    'the pane and the poll are escaped client side; the data holds raw values',
    false !== strpos($src, "'message' => \$r['message']")
);

// 7b. An item with Replicate off is manual only: the schedule skips it, and a
// Sync now copies it (#3848).
$world->manual = true;
$world->states = [
    [4, 2, 'insync', '2026-12-05 10:30:00', '2026-12-05 10:00:00', ''],
    [4, 3, 'failed', '2026-12-05 10:30:00', '2026-12-05 09:00:00', 'Cannot connect to C']
];
$world->snapinStates = [[4, 2, 'failed', '2026-12-05 10:30:00', '2026-12-05 10:00:00', 'x']];
$_GET = ['item' => '4', 'kind' => 'syncpath'];
$hand = $page->run('overviewPane');
$t->check(
    'the pane of a manual only item says so, and has the tiles and the node table',
    false !== strpos($hand, 'Manual only: the schedule skips this item. Use Sync now to copy it.')
        && false === strpos($hand, 'Storage Sync does not copy this item')
        && false !== strpos($hand, 'id="syncpath-overview-tile-insync"')
        && false !== strpos($hand, 'id="syncpath-overview-nodes"')
);
$page->run('getOverview');
$d = json_decode((string)$page::$body, true);
$t->check(
    'its data has the nodes that a Sync now can copy to, and their recorded states: '
        . json_encode(array_column($d['rows'], 'state', 'name')),
    ['B' => 'insync', 'C' => 'failed', 'E' => '', 'G' => ''] === array_column($d['rows'], 'state', 'name')
        && 1 === $d['insync'] && 4 === $d['total'] && 1 === $d['problems']
);
$byKey = array_column(SyncPathManagement::overviewItems('', $kinds, 0, 0)['items'], 'problems', 'name');
$t->check(
    'the list has its badge, and a snapin with Replicate off has none: ' . json_encode($byKey),
    1 === $byKey['Sync item: Hand'] && 0 === $byKey['Snapin: Skipped']
);
$t->check(
    'a node filter keeps the manual only item, and not the snapin with Replicate off',
    ['Sync item: Hand'] === array_values(array_intersect(
        ['Sync item: Hand', 'Snapin: Skipped'],
        array_column(SyncPathManagement::overviewItems('', $kinds, 0, 3)['items'], 'name')
    ))
);
$_GET = ['item' => '4', 'kind' => 'snapin'];
$skipped = $page->run('overviewPane');
$t->check(
    'the pane of a snapin with Replicate off stays as it was',
    false !== strpos($skipped, 'Storage Sync does not copy this item: it is disabled or not set to replicate.')
        && false === strpos($skipped, 'syncpath-overview-card') && false === strpos($skipped, 'Manual only')
);
$world->manual = false;

// 8. The script.
$js = file_get_contents($root . '/management/js/fog/syncpath/fog.syncpath.overview.js');
$t->check(
    'the script calls the shared $.fogOverview and keeps no copy of the list',
    false !== strpos($js, '$.fogOverview({')
        && false === strpos($js, 'function renderList')
);
$t->check(
    'the poll is a setInterval of 10 minutes, not a setTimeout chain',
    1 === preg_match('/PANE_POLL_MS = 600000,/', $js)
        && 1 === preg_match('/setInterval\(loadSyncOverview, PANE_POLL_MS\)/', $js)
        && false === strpos($js, 'setTimeout(loadSyncOverview')
);
$t->check(
    'the poll guards on the pane element before the request',
    1 === preg_match(
        "/function loadSyncOverview\(\) \{.*?querySelector\('#syncpath-overview-card'\).*?return;.*?\\\$\.ajax/s",
        $js
    )
);
$t->check(
    'the poll sends the item, the kind and the filters of the shared script',
    false !== strpos($js, 'overview.selectedKind()')
        && false !== strpos($js, 'overview.filters()')
        && false !== strpos($js, '{item: id, kind: kind}')
);
$t->check(
    'an answer for an item the user has left is dropped',
    1 === preg_match('/if \(id === overview\.selectedId\(\)/', $js)
);
$t->check(
    'the script escapes every cell it writes',
    false !== strpos($js, '$.escapeHtml(r.name)')
        && false !== strpos($js, '$.escapeHtml(r.group)')
        && false !== strpos($js, '$.escapeHtml(r.lastCheck)')
        && false !== strpos($js, '$.escapeHtml(r.message)')
        && false !== strpos($js, '$.escapeHtml(label)')
);
$t->check(
    'a node pick with no group sets the group, and a group pick hides other nodes',
    false !== strpos($js, 'function groupFromNode()')
        && false !== strpos($js, "prop('hidden', !show)")
        && false !== strpos($js, "$(NODE).on('change'")
        && false !== strpos($js, "$(GROUP).on('change', fitNodes)")
);
$t->check(
    'the script file is the one the page loads: js/fog/syncpath/fog.syncpath.overview.js',
    is_file($root . '/management/js/fog/syncpath/fog.syncpath.overview.js')
);

// 9. Text.
$t->check(
    'the getOverview and list subs send the JSON content type',
    2 === preg_match_all(
        "/function (getOverview|getOverviewSyncItems)\(\)\s*\{\s*header\('Content-type: application\/json'\)/",
        $src
    )
);
$t->check(
    'the page reads item, kind, group and storagenode with requestParam, never $_REQUEST',
    false === strpos($src, '$_REQUEST')
        && false !== strpos($src, "self::requestParam('storagenode', 0)")
        && false !== strpos($src, "self::requestParam('item', 0)")
);

$t->finish();
