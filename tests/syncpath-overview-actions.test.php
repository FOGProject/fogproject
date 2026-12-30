<?php
/**
 * Storage Sync -> Overview and its list page: the images, the Type filter, and
 * which buttons each user gets (#3844).
 *
 * THE RISK. The page shows and changes items of other pages. A user with the
 * Storage Sync permissions and no image permission must not see an image name,
 * and must get no button that the page of the item refuses.
 *
 * WHAT THIS PINS.
 *  - image is a kind of this page and not of SyncStateManager: an image has no
 *    row in syncStates;
 *  - the list: images are last, only for a user with image.view, bounded by the
 *    scope of the image list, and with no problem badge. Type narrows the list.
 *    A kind that the user may not view gives an empty list, not the other kinds;
 *  - 201 items: 200 are listed, and the page says that there are more;
 *  - the pane of an image: the integrity of each target node, no tiles, and a
 *    link to the Overview of the image. The source is the group that
 *    ImageSource names;
 *  - an unknown kind is 404. kind=image without image.view, and kind=snapin
 *    without snapin.view, are 403, through the real dispatch in a php-cgi child;
 *  - the buttons of the pane, of the Overview and of the list page, for each
 *    permission set. A built-in item has none. An image that uses the WIM file
 *    of another image has no Replicate button and no Add to a storage group;
 *  - a name is text.
 *
 * tests/syncpath-add-to-group-db.test.php holds the add itself.
 * tests/syncpath-overview-js.test.sh holds the script.
 *
 * DB-free. The dispatch cases need php-cgi.
 *
 * Usage: php tests/syncpath-overview-actions.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Managers\SyncStateManager;
use FOG\Pages\ImageManagement;
use FOG\Pages\SyncPathManagement;
use FOG\Util\StorageScripts;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * What the database holds.
 *
 *   group 1 "Default": master A(1), member B(2).
 *   group 2 "Branch":  master C(3), member D(4).
 *   sync item 1 is built-in, 2 is "Drivers".
 *   snapin 2 "Agent", and images 2 (a name with <), 3 (disabled) and 4 (uses
 *   the WIM file of image 2). All are in both groups.
 */
class SoaWorld
{
    /** @var string[] Each statement. */
    public $sql = [];
    /** @var string[] The kinds that syncStates was asked for. */
    private $stateKinds = [];
    /** @var int More images than the four. */
    public $extraImages = 0;

    /**
     * The kinds that syncStates was asked for since the last call.
     *
     * @return string[]
     */
    public function takeStateKinds()
    {
        $kinds = $this->stateKinds;
        $this->stateKinds = [];
        return $kinds;
    }

    /**
     * Answers one statement.
     *
     * @param string $sql   the statement
     * @param array  $binds its binds
     *
     * @return array|null
     */
    public function answer($sql, $binds)
    {
        $this->sql[] = $sql;
        $starts = static function ($start) use ($sql) {
            return false !== strpos($sql, $start);
        };
        $item = static function (array $rows) use ($binds) {
            return isset($binds[':item'])
                ? array_values(array_filter($rows, static function ($row) use ($binds) {
                    return (int)$row['id'] === (int)$binds[':item'];
                }))
                : $rows;
        };
        if ($starts('FROM `nfsGroupMembers` JOIN `nfsGroups`')) {
            return [
                ['id' => '1', 'name' => 'A', 'grp' => '1', 'gname' => 'Default', 'master' => '1'],
                ['id' => '2', 'name' => 'B', 'grp' => '1', 'gname' => 'Default', 'master' => '0'],
                ['id' => '3', 'name' => 'C', 'grp' => '2', 'gname' => 'Branch', 'master' => '1'],
                ['id' => '4', 'name' => 'D', 'grp' => '2', 'gname' => 'Branch', 'master' => '0']
            ];
        }
        if ($starts('AS `rep`, `spPath` AS `path` FROM `syncPaths`')) {
            return $item([
                ['id' => '1', 'name' => 'Post-download scripts', 'en' => '1', 'rep' => '1', 'path' => array_column(StorageScripts::ROOTS, 'dir')[0]],
                ['id' => '2', 'name' => 'Drivers', 'en' => '1', 'rep' => '1', 'path' => 'drivers']
            ]);
        }
        if ($starts('AS `rep` FROM `snapins`')) {
            return $item([['id' => '2', 'name' => 'Agent', 'en' => '1', 'rep' => '1']]);
        }
        if ($starts('AS `src` FROM `images`')) {
            $rows = [
                ['id' => '2', 'name' => 'Win <b>11', 'en' => '1', 'rep' => '1', 'src' => null],
                ['id' => '3', 'name' => 'Off', 'en' => '0', 'rep' => '1', 'src' => null],
                ['id' => '4', 'name' => 'Edition', 'en' => '1', 'rep' => '0', 'src' => '2']
            ];
            for ($i = 1; $i <= $this->extraImages; $i++) {
                $rows[] = ['id' => (string)(100 + $i), 'name' => "more $i", 'en' => '1', 'rep' => '1', 'src' => null];
            }
            return $item($rows);
        }
        foreach (['`syncPathGroupAssoc`', '`snapinGroupAssoc`', '`imageGroupAssoc` `a`'] as $table) {
            if ($starts('AS `prim` FROM ' . $table)) {
                // Group 2 is the source, though group 1 is the lower one.
                return [['item' => '2', 'grp' => '1', 'prim' => '0'], ['item' => '2', 'grp' => '2', 'prim' => '1']];
            }
        }
        if ($starts('LEFT OUTER JOIN `imageVerifications`')) {
            $out = [];
            // Node A holds a good copy, B a copy that failed. C and D have no row.
            foreach ([[1, 'A', 1, 'verified'], [2, 'B', 1, 'failed'], [3, 'C', 2, null], [4, 'D', 2, null]] as list($id, $name, $group, $state)) {
                $out[] = [
                    'gid' => $group, 'gname' => 'g', 'isprimary' => '0', 'nid' => $id, 'nname' => $name, 'master' => '0',
                    'enabled' => '1', 'imggen' => '3', 'iid' => '2', 'iname' => 'x', 'ivid' => null === $state ? null : $id,
                    'attempts' => '0', 'state' => $state, 'gen' => '3', 'requested' => '0', 'attempt' => null, 'success' => null,
                    'successgen' => '0', 'readat' => null, 'duration' => '0', 'failures' => '', 'message' => ''
                ];
            }
            return $out;
        }
        if ($starts('FROM `syncStates`')) {
            $this->stateKinds[] = $binds[':kind'];
            // A row that no service writes. It must not reach an image.
            return [['item' => '2', 'node' => '1', 'state' => 'failed', 'chk' => '', 'chg' => '', 'msg' => 'x']];
        }
        if ($starts('MAX(`ngmSyncCycleEnd`)')) {
            return [['cycle' => '2026-12-05 10:31:00']];
        }
        return null;
    }
}

/**
 * Signs in a user who holds the named permissions.
 *
 * @param array $perms the permissions
 *
 * @return void
 */
function soaUser(array $perms)
{
    $user = (new User())->set('id', 3)->set('name', 'viewer');
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 8 => 'Multi-Cast']);
}

// The dispatch, in a php-cgi child: ?case=<sub>:<kind>:<permissions>.
if (isset($_GET['case'])) {
    list($sub, $kind, $perms) = explode(':', (string)$_GET['case']);
    FogTestHarness::boot('syncpath-overview-actions-child');
    $world = new SoaWorld();
    FogTestHarness::fakeDb()->responder = [$world, 'answer'];
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'GET');
    FogTestHarness::setStatic('FOGBase', 'post', false);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    soaUser(explode(',', $perms));
    $_GET = ['node' => 'syncpath', 'sub' => $sub, 'item' => '2', 'kind' => $kind];
    $GLOBALS['node'] = 'syncpath';
    $GLOBALS['sub'] = $sub;
    unset($GLOBALS['id'], $GLOBALS['groupid']);
    session_save_path(sys_get_temp_dir());
    @session_start();
    register_shutdown_function(static function () use ($world) {
        echo "\nITEMS READ " . count(preg_grep('/FROM `(images|snapins)`/', $world->sql));
        session_destroy();
    });
    FogTestHarness::markVerdict();
    (new \FOG\Base\FOGPageManager())->render();
    exit(0);
}

FogTestHarness::boot('syncpath-overview-actions');
$t = new FogChecks();
$world = new SoaWorld();
FogTestHarness::fakeDb()->responder = [$world, 'answer'];
// The create form logs that no storage node answers.
ini_set('error_log', '/dev/null');
const SOA_SYNC = ['syncpath.view', 'syncpath.create', 'syncpath.edit', 'syncpath.delete'];
const SOA_VIEW = ['syncpath.view', 'snapin.view', 'image.view'];

/** The page, with jsonSend() captured. */
class SoaPage extends SyncPathManagement
{
    /** @var array [status, body] */
    public static $sent = [0, ''];
    protected static function jsonSend($code, $body)
    {
        self::$sent = [(int)$code, (string)$body];
        throw new \RuntimeException('sent');
    }
}
/**
 * One request of the page.
 *
 * @param string $sub   the sub
 * @param array  $perms the permissions of the user
 * @param array  $get   the query
 *
 * @return string what the page printed
 */
function soaRun($sub, array $perms, array $get = [])
{
    soaUser($perms);
    $GLOBALS['node'] = 'syncpath';
    $GLOBALS['sub'] = 'index' === $sub ? 'list' : $sub;
    unset($GLOBALS['id']);
    $_GET = $get;
    SoaPage::$sent = [0, ''];
    $page = new SoaPage();
    ob_start();
    try {
        $page->$sub();
    } catch (\RuntimeException $e) {
        if ('sent' !== $e->getMessage()) {
            ob_end_clean();
            throw $e;
        }
    }
    return (string)ob_get_clean();
}
/** The items of the list, as kind:id. */
$listed = static function (array $perms, array $get = []) {
    soaRun('getOverviewSyncItems', $perms, $get);
    return array_map(static function (array $item) {
        return $item['kind'] . ':' . $item['id'];
    }, json_decode(SoaPage::$sent[1], true)['items']);
};
/** The IDs of the buttons that the user can see, sorted. */
$buttons = static function ($html) {
    // makeSplitButton() writes the class first, and its menu items are links.
    $html = preg_replace('/<(?:button type="button"|a) class="([^"]*)"(?: href="#")? id="([^"]+)"/', '<button id="$2" class="$1"', $html);
    preg_match_all('/<button id="([^"]+)" class="([^"]*)"/', $html, $m, PREG_SET_ORDER);
    $ids = [];
    foreach ($m as $button) {
        if (false === strpos($button[2], 'd-none')) {
            $ids[] = $button[1];
        }
    }
    sort($ids);
    return $ids;
};

// ------------------------------------------------------------------ the kind

$t->check(
    'image is a kind of the page and not of SyncStateManager',
    [1 => 'syncpath', 2 => 'snapin', 3 => 'image'] === (new \ReflectionClass(SyncPathManagement::class))->getConstant('OVERVIEW_KINDS')
    && ['syncpath', 'snapin'] === (new \ReflectionClass(SyncStateManager::class))->getConstant('KINDS')
);
foreach (['overview', 'overviewPane', 'getOverview'] as $sub) {
    soaRun($sub, ['*'], ['item' => '2', 'kind' => 'host']);
    $t->check("$sub with an unknown kind: 404", 404 === SoaPage::$sent[0]);
}

// ------------------------------------------------------------------ the list

$all = ['syncpath:1', 'syncpath:2', 'snapin:2', 'image:2', 'image:3', 'image:4'];
$t->check('the images are last', $all === $listed(SOA_VIEW));
$t->check('every syncpath permission and no other one: the sync items only', ['syncpath:1', 'syncpath:2'] === $listed(SOA_SYNC));
$t->check('image.view and no snapin.view', ['syncpath:1', 'syncpath:2', 'image:2', 'image:3', 'image:4'] === $listed(['syncpath.view', 'image.view']));
foreach ([
    '0' => $all,
    '1' => ['syncpath:1', 'syncpath:2'],
    '2' => ['snapin:2'],
    '3' => ['image:2', 'image:3', 'image:4'],
    '4' => []
] as $type => $want) {
    $t->check("Type $type: " . json_encode($want), $want === $listed(SOA_VIEW, ['itemtype' => (string)$type]));
}
$t->check('Type Images without image.view: an empty list, not the other kinds', [] === $listed(SOA_SYNC, ['itemtype' => '3']));
$t->check(
    'the group filter takes the images that have a target in the group',
    ['image:2'] === $listed(SOA_VIEW, ['itemtype' => '3', 'group' => '1'])
);
$world->takeStateKinds();
soaRun('getOverviewSyncItems', SOA_VIEW);
$items = json_decode(SoaPage::$sent[1], true)['items'];
$image = array_values(array_filter($items, static function ($item) {
    return 'image' === $item['kind'];
}))[0];
$t->check('an image has no problem badge: ' . json_encode($image), 0 === $image['problems'] && 'Image: Win <b>11' === $image['name']);
$t->check('syncStates is not asked for images', ['syncpath', 'snapin'] === $world->takeStateKinds());

$world->extraImages = 195;
$t->check('201 items: 200 are listed, and the last one is an image', 200 === count($listed(SOA_VIEW)) && 'image' === json_decode(SoaPage::$sent[1], true)['items'][199]['kind']);
$t->check('... and the answer says that there are more', true === json_decode(SoaPage::$sent[1], true)['more']);
$world->extraImages = 194;
$t->check('200 items: all are listed', 200 === count($listed(SOA_VIEW)) && false === json_decode(SoaPage::$sent[1], true)['more']);
$world->extraImages = 0;

// ------------------------------------------------------------------ the pane

$pane = soaRun('overviewPane', SOA_VIEW, ['item' => '2', 'kind' => 'image']);
$t->check(
    'the pane of an image links to the Overview of the image, and its name is text',
    false !== strpos($pane, '<a href="?node=image&sub=overview&id=2">Image: Win &lt;b&gt;11</a>')
    && false === strpos($pane, '<b>') && false !== strpos($pane, 'data-name="Win &lt;b&gt;11"')
);
$t->check(
    'it says what the table is, and has no tile',
    false !== strpos($pane, 'FOG does not record a copy state for an image. This is the result of the last integrity check.')
    && false !== strpos($pane, '<th>Storage Node</th><th>Storage Group</th><th>Role</th><th>Integrity</th></tr>')
    && false === strpos($pane, 'syncpath-overview-tile-') && false === strpos($pane, 'syncpath-overview-cycle')
);
soaRun('getOverview', SOA_VIEW, ['item' => '2', 'kind' => 'image']);
$data = json_decode(SoaPage::$sent[1], true);
$integrity = [];
foreach ($data['rows'] as $row) {
    $integrity[$row['name']] = $row['integrity'];
}
$t->check(
    'each target node has the integrity of the image. The master of the source group is no target: ' . json_encode($integrity),
    [
        'A' => ['label' => 'Verified', 'color' => 'success'],
        'B' => ['label' => 'Failed', 'color' => 'danger'],
        'D' => ['label' => 'Not Verified', 'color' => 'secondary']
    ] === $integrity
);
$t->check(
    'the source is the group that ImageSource names',
    [] !== preg_grep('/\(SELECT `b`\.`igaStorageGroupID`.*`igaNewest`.*\) AS `prim` FROM `imageGroupAssoc` `a`$/', $world->sql)
);
soaRun('getOverview', SOA_VIEW, ['item' => '2', 'kind' => 'snapin']);
$t->check('a row of a snapin has no integrity', !array_key_exists('integrity', json_decode(SoaPage::$sent[1], true)['rows'][0]));

$world->sql = [];
SyncPathManagement::overviewItems('', ['image'], 0, 0);
$t->check('an image list with no filter reads no storage group of an image', [] === preg_grep('/FROM `imageGroupAssoc` `a`/', $world->sql));
$world->sql = [];
SyncPathManagement::overviewItems('', ['image'], 0, 1);
$t->check('a node filter reads them', [] !== preg_grep('/FROM `imageGroupAssoc` `a`/', $world->sql));

// ----------------------------------------------------- the buttons of the pane

$add = 'syncpath-overview-addgroup';
$off = static function ($kind) {
    return ["$kind-itemswitch-isEnabled-0", "$kind-itemswitch-toReplicate-0"];
};
foreach (
    [
        'view only' => [SOA_VIEW, [], [], []],
        'every syncpath permission' => [array_merge(SOA_SYNC, SOA_VIEW), $off('syncpath'), [], []],
        'snapin.edit' => [array_merge(SOA_VIEW, ['snapin.edit']), [], array_merge($off('snapin'), [$add]), []],
        'image.edit' => [array_merge(SOA_VIEW, ['image.edit']), [], [], array_merge($off('image'), [$add])],
        'full access' => [['*'], $off('syncpath'), array_merge($off('snapin'), [$add]), array_merge($off('image'), [$add])]
    ] as $who => list($perms, $sync, $snapin, $img)
) {
    foreach (['syncpath' => $sync, 'snapin' => $snapin, 'image' => $img] as $kind => $want) {
        $html = soaRun('overviewPane', $perms, ['item' => '2', 'kind' => $kind]);
        $got = $buttons($html);
        $t->check("pane of a $kind, $who: " . json_encode($got), $want === $got);
        $t->check(
            "pane of a $kind, $who: each switch posts to the page of the item",
            substr_count($html, 'item-switch') === substr_count($html, ' data-node="' . $kind . '"')
        );
        $t->check("pane of a $kind, $who: it shows both settings", 2 === substr_count($html, '<span class="badge text-bg-success">Yes</span>'));
    }
}
$html = soaRun('overviewPane', ['*'], ['item' => '1', 'kind' => 'syncpath']);
$t->check(
    'a built-in item: its settings, no button, and the reason',
    [] === $buttons($html) && false === strpos($html, 'item-switch') && 2 === substr_count($html, '>Yes</span>')
    && false !== strpos($html, 'The FOG server serves this built-in item from its script store. Storage Sync does not copy it.')
    && false === strpos($html, 'syncpath-overview-card')
);
$html = soaRun('overviewPane', ['*'], ['item' => '4', 'kind' => 'image']);
$t->check(
    'an image that uses the WIM file of another image: Disable only',
    ['image-itemswitch-isEnabled-0'] === $buttons($html) && false === strpos($html, 'toReplicate')
);
$html = soaRun('overviewPane', ['*'], ['item' => '3', 'kind' => 'image']);
$t->check('a disabled image: Enable, and Replicate off', ['image-itemswitch-isEnabled-1', 'image-itemswitch-toReplicate-0', $add] === $buttons($html));
$line = strpos($html, 'Storage Sync does not copy this item: it is disabled or not set to replicate.');
$t->check(
    'the switches are above the line that says it is not copied',
    0 < strpos($html, 'item-switch') && strrpos($html, 'item-switch') < $line
);
$question = static function ($html, $id) {
    return preg_match('/<(?:button|a) [^>]*id="' . $id . '"[^>]* data-confirm="([^"]*)"/', $html, $m) ? $m[1] : '';
};
$text = $question($html, 'image-itemswitch-toReplicate-0');
$t->check('Replicate off asks first', '' !== $text && $text === $question(ImageManagement::itemSwitchActions()['button'], 'itemswitch-toReplicate-0'));
$html = soaRun('overviewPane', ['*'], ['item' => '2', 'kind' => 'image']);
$text = $question($html, 'image-itemswitch-isEnabled-0');
$t->check(
    'Disable asks what the image page asks: ' . $text,
    false !== strpos($text, 'deploy') && $text === $question(ImageManagement::itemSwitchActions()['button'], 'itemswitch-isEnabled-0')
);

// ------------------------------------------------- the buttons of the Overview

/** The ids of the markup that occur twice. */
$twice = static function ($html) {
    preg_match_all('/\sid="([^"]+)"/', $html, $m);
    return array_keys(array_filter(array_count_values($m[1]), static function ($n) {
        return $n > 1;
    }));
};
foreach (
    [
        // The permissions, Create, Add image or snapin, the options of Type, the kinds of the dialog.
        'syncpath.view' => [['syncpath.view'], false, false, ['0', '1'], []],
        'view only' => [SOA_VIEW, false, false, ['0', '1', '2', '3'], []],
        'every syncpath permission' => [SOA_SYNC, true, false, ['0', '1'], []],
        'image.edit' => [['syncpath.view', 'image.view', 'image.edit'], false, true, ['0', '1', '3'], ['image']],
        'image.edit without image.view' => [['syncpath.view', 'image.edit'], false, false, ['0', '1'], []],
        'full access' => [['*'], true, true, ['0', '1', '2', '3'], ['snapin', 'image']]
    ] as $who => list($perms, $create, $item, $types, $kinds)
) {
    $html = soaRun('overview', $perms);
    $t->check("Overview, $who: Create New Storage Sync Item and its dialog", [$create, $create, $create] === [
        false !== strpos($html, 'id="createnew"'), false !== strpos($html, 'id="createnewModal"'), false !== strpos($html, 'id="create-form"')
    ]);
    $t->check("Overview, $who: Add image or snapin and its dialog", [$item, $item] === [
        false !== strpos($html, 'id="syncpath-overview-additem"'), false !== strpos($html, 'id="syncpath-addgroup-modal"')
    ]);
    preg_match('/data-filter-name="itemtype"[^>]*>(.*?)<\/select>/s', $html, $m);
    preg_match_all('/<option value="(\d+)"/', $m[1] ?? '', $options);
    $t->check("Overview, $who: Type has " . implode(',', $types), $types === $options[1]);
    preg_match('/<select[^>]* id="syncpath-addgroup-kind"[^>]*>(.*?)<\/select>/s', $html, $m);
    preg_match_all('/<option value="(\w+)"/', $m[1] ?? '', $options);
    $t->check("Overview, $who: the dialog offers " . json_encode($kinds), $kinds === $options[1]);
    $t->check("Overview, $who: no ID is there twice: " . json_encode($twice($html)), [] === $twice($html));
    $t->check(
        "Overview, $who: at most one primary button above the list",
        1 >= substr_count((string)strstr($html, 'id="syncpath-overview"', true), 'btn btn-primary')
    );
}
$t->check(
    'the title and the texts name the images',
    false !== strpos($html, '>Create New Storage Sync Item</button>') && false !== strpos($html, 'Sync Items, Snapins and Images')
    && false === strpos($html, 'Sync Items and Snapins')
);

// ------------------------------------------------- the buttons of the list page

$four = static function ($kind) {
    return ["$kind-itemswitch-isEnabled-0", "$kind-itemswitch-isEnabled-1", "$kind-itemswitch-toReplicate-0", "$kind-itemswitch-toReplicate-1"];
};
foreach (
    [
        'view only' => [SOA_VIEW, [], false],
        'every syncpath permission' => [array_merge(SOA_SYNC, SOA_VIEW), $four('syncpath'), true],
        'snapin.edit' => [array_merge(SOA_VIEW, ['snapin.edit']), $four('snapin'), false],
        'image.edit' => [array_merge(SOA_VIEW, ['image.edit']), $four('image'), false],
        'full access' => [['*'], array_merge($four('image'), $four('snapin'), $four('syncpath')), true]
    ] as $who => list($perms, $want, $create)
) {
    $html = soaRun('index', $perms);
    $got = array_values(preg_grep('/itemswitch/', $buttons($html)));
    $t->check("list page, $who: " . json_encode($got), $want === $got);
    $t->check("list page, $who: Add", $create === (false !== strpos($html, 'id="createnew"')));
    $t->check("list page, $who: no Delete selected", false === strpos($html, 'deleteSelected') && false === strpos($html, 'deleteModal'));
    $t->check("list page, $who: no ID is there twice: " . json_encode($twice($html)), [] === $twice($html));
}
$t->check('list page: the title of the create dialog', false !== strpos($html, 'Create New Storage Sync Item'));
$cards = [];
foreach (['syncpath-snapins' => 'snapin', 'syncpath-images' => 'image'] as $table => $kind) {
    $card = (string)strstr($html, 'id="' . $table . '"');
    // To the end of the last split button and of the box.
    preg_match('/<div class="btn-actionbox"[^>]*>(.*?)<\/div>\s*<\/div>/s', $card, $m);
    $cards[$kind] = $buttons($m[1] ?? '');
}
$t->check('list page: each card has the buttons of its own kind', ['snapin' => $four('snapin'), 'image' => $four('image')] === $cards);

// ------------------------------------------------------------------ the scope

FogTestHarness::getStatic('FOGBase', 'HookManager')->register('API_SCOPE_IDS', static function ($arguments) {
    if ('image' === $arguments['classname']) {
        $arguments['ids'] = [2];
    }
});
$world->sql = [];
$listed(SOA_VIEW);
soaRun('overviewPane', SOA_VIEW, ['item' => '3', 'kind' => 'image']);
$t->check(
    'the list and the pane of the images are bounded as the image list is',
    2 === count(preg_grep('/AS `src` FROM `images` WHERE 1=1 AND \(.*`images`\.`imageID` IN \(2\)/', $world->sql))
);
// The Item box of the add dialog reads this request.
$world->sql = [];
$images = new class () extends ImageManagement {
    public function __construct()
    {
    }
    protected static function jsonSend($code, $body)
    {
        throw new \RuntimeException('sent');
    }
};
try {
    $images->getOverviewImages();
} catch (\RuntimeException $e) {
    $t->check('the image search answers', 'sent' === $e->getMessage());
}
$t->check(
    'the image search of the add dialog is bounded as the image list is',
    1 === count(preg_grep('/FROM `images` WHERE 1=1 AND \(.*`images`\.`imageID` IN \(2\)/', $world->sql))
);

// ------------------------------------------------------- through the dispatch

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the dispatch cases did not run');
    echo "SKIP: no php-cgi binary; the dispatch cases cannot be driven\n";
    $t->finish();
    exit(0);
}
foreach (['image' => 'snapin', 'snapin' => 'image'] as $kind => $other) {
    foreach (['overview', 'overviewPane', 'getOverview'] as $sub) {
        $perms = implode(',', array_merge(SOA_SYNC, ["$other.view", "$other.edit"]));
        $got = problemCgi(__FILE__, "$sub:$kind:$perms", ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $t->check(
            "dispatch, $sub of kind $kind, every syncpath permission and no $kind.view: 403, no item is read ({$got['status']})",
            403 === $got['status'] && false !== strpos($got['body'], 'ITEMS READ 0')
        );
    }
}
$got = problemCgi(__FILE__, 'overviewPane:image:syncpath.view,image.view', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
$t->check(
    "dispatch, the control: with image.view the pane is there ({$got['status']})",
    200 === $got['status'] && false !== strpos($got['body'], 'Image: Win &lt;b&gt;11')
);
$got = problemCgi(__FILE__, 'overviewPane:image:image.view,image.edit', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
$t->check("dispatch, image.edit without syncpath.view: 403 ({$got['status']})", 403 === $got['status']);

$t->finish();
