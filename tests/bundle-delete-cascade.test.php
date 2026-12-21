<?php
/**
 * Deleting a bundle, a group, a host, a software entry, a snapin or a
 * printer leaves no orphan row in the four bundle tables (#2707).
 *
 * `bundleItems.biItemID` points at three tables, so it has no foreign key and
 * the delete path of Software, Snapin and Printer has to remove its rows.
 * Some installs also run without foreign keys in effect. So the cascade is
 * written down twice and both are pinned here:
 *
 *   - the page path: the model's destroy();
 *   - the REST path: Route::delete(), which funnels to
 *     Route::deletemass() -> RouteEntityDelete::_removeItemsFor().
 *
 * The fake database holds the fixture tables and applies a DELETE to them, so
 * each case compares the rows that are LEFT, not the statements that ran.
 * The type filter case: deleting software 5 leaves snapin 5's item.
 *
 * Usage: php tests/bundle-delete-cascade.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Bundle;
use FOG\Items\Group;
use FOG\Items\Printer;
use FOG\Items\Snapin;
use FOG\Items\Software;
use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/fake-table-filter.php';

/**
 * The fixture every case starts from.
 *
 * Bundle 4 holds software 5, snapin 5 and printer 5: one id, three types.
 * Bundle 9 holds software 6 and snapin 6. Groups 5 and 6 and hosts 5 and 6
 * grant bundle 4.
 *
 * @return array table => rows
 */
function cascadeFixture()
{
    return [
        'bundleItems' => [
            ['biID' => 1, 'biBundleID' => 4, 'biType' => 'software',
                'biItemID' => 5],
            ['biID' => 2, 'biBundleID' => 4, 'biType' => 'snapin',
                'biItemID' => 5],
            ['biID' => 3, 'biBundleID' => 4, 'biType' => 'printer',
                'biItemID' => 5],
            ['biID' => 4, 'biBundleID' => 9, 'biType' => 'software',
                'biItemID' => 6],
            ['biID' => 5, 'biBundleID' => 9, 'biType' => 'snapin',
                'biItemID' => 6]
        ],
        'groupBundleAssoc' => [
            ['gbaID' => 1, 'gbaGroupID' => 5, 'gbaBundleID' => 4],
            ['gbaID' => 2, 'gbaGroupID' => 6, 'gbaBundleID' => 4]
        ],
        'bundleAssoc' => [
            ['baID' => 1, 'baHostID' => 5, 'baBundleID' => 4],
            ['baID' => 2, 'baHostID' => 6, 'baBundleID' => 4]
        ],
        'bundles' => [['bID' => 4], ['bID' => 9]],
        'software' => [['swID' => 5], ['swID' => 6]],
        'snapins' => [['sID' => 5], ['sID' => 6]],
        // Every column a real SELECT * returns: the printer archive refuses
        // a row that lacks one.
        'printers' => [
            ['pID' => 5, 'pPort' => '', 'pDefFile' => '', 'pModel' => '',
                'pAlias' => 'printer5', 'pConfig' => '', 'pConfigFile' => '',
                'pIP' => '', 'pDesc' => null, 'pURI' => ''],
            ['pID' => 6, 'pPort' => '', 'pDefFile' => '', 'pModel' => '',
                'pAlias' => 'printer6', 'pConfig' => '', 'pConfigFile' => '',
                'pIP' => '', 'pDesc' => null, 'pURI' => '']
        ],
        'hosts' => [['hostID' => 5], ['hostID' => 6]],
        'groups' => [['groupID' => 5], ['groupID' => 6]]
    ];
}

FogTestHarness::boot('bundle-delete-cascade');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
/** The fixture tables the responder reads and a DELETE edits. */
$tables = cascadeFixture();
$db->responder = function ($sql, $params) use (&$tables) {
    $bare = [];
    foreach ($params as $name => $value) {
        $bare[ltrim((string)$name, ':')] = $value;
    }
    if (preg_match('/^\s*DELETE FROM `(\w+)`/', $sql, $m)
        && isset($tables[$m[1]])
    ) {
        $drop = fakeTableFilter($tables[$m[1]], $sql, $bare);
        $tables[$m[1]] = array_values(array_filter(
            $tables[$m[1]],
            function ($row) use ($drop) {
                return !in_array($row, $drop, true);
            }
        ));
        return null;
    }
    if (0 === strpos(ltrim($sql), 'SELECT')
        && preg_match('/FROM `(\w+)`/', $sql, $m)
        && isset($tables[$m[1]])
    ) {
        return fakeTableFilter($tables[$m[1]], $sql, $bare);
    }
    return null;
};

$admin = (new User())->set('id', 3)->set('name', 'admin');
FogTestHarness::setStatic('FOGBase', 'FOGUser', $admin);
FogTestHarness::setStatic('Authorization', 'FOGUser', $admin);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);

/**
 * The ids left in each bundle table.
 *
 * @return array table => list of ids
 */
function left()
{
    global $tables;
    return [
        'bundleItems' => array_column($tables['bundleItems'], 'biID'),
        'groupBundleAssoc' => array_column($tables['groupBundleAssoc'], 'gbaID'),
        'bundleAssoc' => array_column($tables['bundleAssoc'], 'baID')
    ];
}

/**
 * Runs one delete on a fresh fixture and compares what is left.
 *
 * @param string   $label    the case
 * @param callable $delete   the delete
 * @param array    $expected the ids left, by table
 *
 * @return void
 */
function cascadeCase($label, callable $delete, array $expected)
{
    global $tables, $t;
    $tables = cascadeFixture();
    $error = '';
    try {
        $delete();
    } catch (\Throwable $e) {
        $error = get_class($e) . ' ' . $e->getMessage();
    }
    $got = left();
    $t->check(
        $label . ('' === $error ? '' : ' [' . $error . ']'),
        $expected === $got
    );
    if ($expected !== $got) {
        echo '    expected ' . json_encode($expected) . "\n";
        echo '    got      ' . json_encode($got) . "\n";
    }
}

// Software 5 takes only its own software item: snapin 5 and printer 5 stay.
$sw = ['bundleItems' => [2, 3, 4, 5], 'groupBundleAssoc' => [1, 2],
    'bundleAssoc' => [1, 2]];
$sn = ['bundleItems' => [1, 3, 4, 5], 'groupBundleAssoc' => [1, 2],
    'bundleAssoc' => [1, 2]];
$pr = ['bundleItems' => [1, 2, 4, 5], 'groupBundleAssoc' => [1, 2],
    'bundleAssoc' => [1, 2]];
$ho = ['bundleItems' => [1, 2, 3, 4, 5], 'groupBundleAssoc' => [1, 2],
    'bundleAssoc' => [2]];
$gr = ['bundleItems' => [1, 2, 3, 4, 5], 'groupBundleAssoc' => [2],
    'bundleAssoc' => [1, 2]];
$bu = ['bundleItems' => [4, 5], 'groupBundleAssoc' => [],
    'bundleAssoc' => []];

cascadeCase(
    'page: Software::destroy() leaves snapin 5 and printer 5 items',
    function () {
        (new Software())->set('id', 5)->destroy();
    },
    $sw
);
cascadeCase(
    'page: Snapin::destroy() takes only the snapin item',
    function () {
        (new Snapin())->set('id', 5)->destroy();
    },
    $sn
);
cascadeCase(
    'page: Printer::destroy() takes only the printer item',
    function () {
        (new Printer())->set('id', 5)->destroy();
    },
    $pr
);
// A host delete runs the whole host cascade, which reads through a real PDO
// (DirectoryPlacementIntent) that the fake cannot stand in for. Host::destroy()
// and DELETE /host/5 both run Route::deletemass('host'), whose map is
// RouteEntityDelete::_removeItemsFor('host'). So this case takes that map and runs the
// bundle entry the way deletemass() does.
cascadeCase(
    'host: the cascade map takes the host grant, and only that host',
    function () {
        $map = FogTestHarness::callStatic(
            'RouteEntityDelete',
            '_removeItemsFor',
            ['host', [5]]
        );
        if (!isset($map['bundleassociation'])) {
            throw new \RuntimeException('no bundleassociation entry');
        }
        Route::deletemass('bundleassociation', $map['bundleassociation']);
    },
    $ho
);
cascadeCase(
    'page: Group::destroy() takes the group grant',
    function () {
        (new Group())->set('id', 5)->destroy();
    },
    $gr
);
cascadeCase(
    'page: Bundle::destroy() takes its items and both kinds of grant',
    function () {
        (new Bundle())->set('id', 4)->destroy();
    },
    $bu
);
foreach (
    [
        'software' => $sw, 'snapin' => $sn, 'printer' => $pr,
        'group' => $gr
    ] as $class => $expected
) {
    cascadeCase(
        "REST: DELETE /$class/5 leaves exactly what the page path leaves",
        function () use ($class) {
            Route::delete($class, 5);
        },
        $expected
    );
}
cascadeCase(
    'REST: DELETE /bundle/4 takes its items and both kinds of grant',
    function () {
        Route::delete('bundle', 4);
    },
    $bu
);

$t->finish();
