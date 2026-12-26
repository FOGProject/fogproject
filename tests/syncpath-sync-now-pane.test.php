<?php
/**
 * Storage Sync -> Overview: which button, which text and which data of a Sync
 * now each item and each user gets (#3848, #3864).
 *
 * THE RISK. A Sync now replaces files on storage nodes. The page must offer it
 * only for an item that it can copy, and only to a user who may start it. A
 * user who may only view gets the results, and nothing to click.
 *
 * WHAT THIS PINS.
 *  - the button, for each kind of item and each permission set: only a custom
 *    sync item with Enabled on, and only for syncpath.edit. With one of the two
 *    sync switches off, the reason is there in place of the button;
 *  - the line of an item with Replicate off;
 *  - the dialog is drawn only for syncpath.edit, with its texts, and Start off;
 *  - the plan is in the data only for a user who can start a Sync now. It has
 *    the source of each node, and the reason of each node that is not offered.
 *    Two records of one place are one entry. The filters do not cut it;
 *  - the results: the source, the time, the user, the message, and the time of
 *    the last sign after 10 minutes with none. Two records of one place show
 *    the same result;
 *  - with no request there is no result and no fast poll;
 *  - the data of a snapin and of an image has none of it.
 *
 * tests/syncpath-sync-now-page-db.test.php holds the POST and the scope.
 * tests/syncpath-sync-now-js.test.sh holds the script.
 *
 * DB-free.
 *
 * Usage: php tests/syncpath-sync-now-pane.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Pages\SyncPathManagement;
use FOG\Util\StorageScripts;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/sync-now-fake-pdo.php';

FogTestHarness::boot('syncpath-sync-now-pane');
$t = new FogChecks();
// The create form of the page logs that no storage node answers.
ini_set('error_log', '/dev/null');

const SNP_VIEW = ['syncpath.view', 'snapin.view', 'image.view'];
const SNP_EDIT = ['syncpath.view', 'syncpath.edit', 'snapin.view', 'image.view'];

// Group 1 "Default" is the primary one: master A(1), members B(2), C(3), and
// C2(6), a second record of the place of C. Group 2 "Branch": master <D>(4),
// member E(5). F(7) of group 1 is disabled.
$raw = new SyncNowFakePdo();
$raw->nodes = [
    [4, '<D>', 2, 'Branch', true], [5, 'E', 2, 'Branch', false],
    [1, 'A', 1, 'Default', true], [2, 'B', 1, 'Default', false], [3, 'C', 1, 'Default', false],
    [6, 'C2', 1, 'Default', false, ['ngmHostname' => '10.0.0.3']],
    [7, 'F', 1, 'Default', false, ['ngmIsEnabled' => 0]]
];
$builtIn = array_column(StorageScripts::ROOTS, 'dir')[0];
// [ID, name, path, Enabled, Replicate]
$items = [
    [1, 'Scripts', $builtIn, 1, 1], [2, 'Drivers <b>', 'drivers', 1, 1], [3, 'Off', 'off', 0, 1],
    [4, 'Hand', 'hand', 1, 0], [5, 'Off by hand', 'offhand', 0, 0], [6, 'Scripts by hand', $builtIn, 1, 0]
];
foreach ($items as list($id, $name, $path, $enabled)) {
    $raw->items[$id] = ['spName' => $name, 'spPath' => $path, 'spIsEnabled' => $enabled, 'groups' => [1 => 1, 2 => 0]];
}
$db = FogTestHarness::fakeDb();
$db->pdo = $raw;
$db->responder = static function ($sql, $binds) use ($raw, $items) {
    $has = static function ($part) use ($sql) {
        return false !== strpos($sql, $part);
    };
    if ($has('FROM `nfsGroupMembers` JOIN `nfsGroups`')) {
        $rows = [];
        foreach ($raw->nodes as $node) {
            if (!isset($node[5]['ngmIsEnabled'])) {
                $rows[] = ['id' => $node[0], 'name' => $node[1], 'grp' => $node[2], 'gname' => $node[3], 'master' => (string)(int)$node[4]];
            }
        }
        return $rows;
    }
    if ($has('FROM `syncPaths`')) {
        $rows = [];
        foreach ($items as list($id, $name, $path, $enabled, $replicate)) {
            if (!isset($binds[':item']) || $id === (int)$binds[':item']) {
                $rows[] = ['id' => $id, 'name' => $name, 'path' => $path, 'en' => (string)$enabled, 'rep' => (string)$replicate];
            }
        }
        return $rows;
    }
    if ($has('FROM `snapins`')) {
        return [['id' => 2, 'name' => 'Agent', 'en' => '1', 'rep' => 4 === ($binds[':item'] ?? 0) ? '0' : '1']];
    }
    if ($has('FROM `images` WHERE')) {
        return [['id' => 2, 'name' => 'Win', 'en' => '1', 'rep' => '1', 'src' => null]];
    }
    foreach (['`syncPathGroupAssoc`', '`snapinGroupAssoc`', '`imageGroupAssoc` `a`'] as $table) {
        if ($has('AS `prim` FROM ' . $table)) {
            $rows = [];
            foreach ([1, 2, 3, 4, 5, 6] as $item) {
                $rows[] = ['item' => $item, 'grp' => 1, 'prim' => '1'];
                $rows[] = ['item' => $item, 'grp' => 2, 'prim' => '0'];
            }
            return $rows;
        }
    }
    if ($has('FROM `syncStates`')) {
        return [['item' => $binds[':item'] ?? 2, 'node' => 2, 'state' => 'failed', 'chk' => '2026-12-05 10:30:00', 'chg' => '2026-12-05 10:00:00', 'msg' => 'm']];
    }
    if ($has('LEFT OUTER JOIN `imageVerifications`')) {
        return [];
    }
    return null;
};

/** The page, with jsonSend() captured. */
class SyncNowPanePage extends SyncPathManagement
{
    /** @var array [status, body] */
    public static $sent = [0, []];
    protected static function jsonSend($code, $body)
    {
        self::$sent = [(int)$code, (array)json_decode((string)$body, true)];
        throw new \RuntimeException('sent');
    }
}
/** Sets the two switches. null is a setting with no row. */
$switches = static function ($all, $items) {
    $cache = [];
    foreach (['SYNCREPLICATORGLOBALENABLED' => $all, 'SYNCREPLICATORSYNCPATHSENABLED' => $items] as $key => $value) {
        $cache[$key] = ['value' => $value, 'ts' => time()];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};
/** One GET of the page: what it printed. SyncNowPanePage::$sent has its JSON. */
$run = static function ($sub, array $perms, array $get = []) {
    $user = (new User())->set('id', 3)->set('name', 'viewer');
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 8 => 'Multi-Cast']);
    $GLOBALS['node'] = 'syncpath';
    $GLOBALS['sub'] = $sub;
    unset($GLOBALS['id']);
    $_GET = $get;
    SyncNowPanePage::$sent = [0, []];
    ob_start();
    try {
        (new SyncNowPanePage())->$sub();
    } catch (\RuntimeException $e) {
        if ('sent' !== $e->getMessage()) {
            ob_end_clean();
            throw $e;
        }
    }
    return (string)ob_get_clean();
};
$data = static function (array $perms, $item, array $more = []) use ($run) {
    $run('getOverview', $perms, $more + ['item' => (string)$item, 'kind' => 'syncpath']);
    return SyncNowPanePage::$sent[1];
};
$button = 'id="syncpath-overview-syncnow"';
$manual = 'Manual only: the schedule skips this item. Use Sync now to copy it.';
$column = '<th>Message</th><th>Sync now</th></tr>';

// ------------------------------------------- the button, for each item and user

$switches('1', '1');
// [kind, item, can a Sync now copy it, does the schedule skip it]
$cases = [
    'a custom item' => ['syncpath', 2, true, false],
    'an item with Replicate off' => ['syncpath', 4, true, true],
    'a disabled item' => ['syncpath', 3, false, false],
    'a disabled item with Replicate off' => ['syncpath', 5, false, false],
    'a built-in item' => ['syncpath', 1, false, false],
    'a built-in item with Replicate off' => ['syncpath', 6, false, false],
    'a snapin' => ['snapin', 2, false, false],
    'a snapin with Replicate off' => ['snapin', 4, false, false],
    'an image' => ['image', 2, false, false]
];
$users = [
    'view only' => [SNP_VIEW, false],
    'syncpath.edit' => [SNP_EDIT, true],
    'every other right' => [array_merge(SNP_VIEW, ['syncpath.create', 'syncpath.delete', 'snapin.edit', 'image.edit', 'storagenode.edit']), false],
    'full access' => [['*'], true]
];
// Not $id: at file scope that is the global that the page reads.
foreach ($cases as $what => list($kind, $itemID, $can, $skipped)) {
    foreach ($users as $who => list($perms, $may)) {
        $html = $run('overviewPane', $perms, ['item' => (string)$itemID, 'kind' => $kind]);
        $t->check("$what, $who: " . ($can && $may ? 'the button' : 'no button'), ($can && $may) === (false !== strpos($html, $button)));
        $t->check("$what, $who: the line of a manual only item", $skipped === (false !== strpos($html, $manual)));
        $t->check("$what, $who: the column Sync now", $can === (false !== strpos($html, $column)));
        $t->check("$what, $who: no text about a switch", false === strpos($html, 'Sync now is not available'));
    }
}
$html = $run('overviewPane', SNP_EDIT, ['item' => '2', 'kind' => 'syncpath']);
$t->check(
    'the button is in the footer of the card, and off until the script has the plan',
    1 === preg_match(
        '#</table></div><div class="card-footer"><button id="syncpath-overview-syncnow" class="btn btn-primary float-end"[^>]* disabled[^>]*>\s*Sync now\s*</button>#',
        $html
    )
);
$t->check('the text about the refresh', false !== strpos($html, 'Refreshes every 10 minutes. While a Sync now runs, it refreshes every 5 seconds.'));

// ------------------------------------------------------------------ the switches

$off = 'Sync now is not available, because Storage Sync is turned off in FOG Settings (SYNCREPLICATORGLOBALENABLED).';
$offItems = 'Sync now is not available, because the copy of sync items is turned off in FOG Settings (SYNCREPLICATORSYNCPATHSENABLED).';
foreach (
    [
        'Storage Sync off' => ['0', '1', $off],
        'Storage Sync with no row' => [null, '1', $off],
        'sync items off' => ['1', '0', $offItems],
        'both off' => ['0', '0', $off],
        // As the service: a missing row of the kind is on.
        'sync items with no row' => ['1', null, '']
    ] as $what => list($all, $kind, $reason)
) {
    $switches($all, $kind);
    $html = $run('overviewPane', SNP_EDIT, ['item' => '4', 'kind' => 'syncpath']);
    $t->check("$what: the button or the reason, not both", ('' === $reason) === (false !== strpos($html, $button)));
    $t->check("$what: the reason is '$reason'", '' === $reason ? false === strpos($html, 'is not available') : false !== strpos($html, ">$reason</p>"));
    $t->check("$what: the plan is " . ('' === $reason ? '' : 'not ') . 'in the data', ('' === $reason) === isset($data(SNP_EDIT, 4)['plan']));
    $html = $run('overviewPane', SNP_VIEW, ['item' => '4', 'kind' => 'syncpath']);
    $t->check("$what: a user who may only view reads no reason", false === strpos($html, 'is not available') && false === strpos($html, 'card-footer"><p'));
}
$switches('1', '1');

// -------------------------------------------------------------------- the dialog

foreach ($users as $who => list($perms, $may)) {
    $t->check("$who: the dialog", $may === (false !== strpos($run('overview', $perms), 'id="syncpath-syncnow-modal"')));
}
$html = (string)strstr($run('overview', SNP_EDIT), 'id="syncpath-syncnow-modal"');
$t->check('one checkbox in the header, for all nodes, and it is off', 1 === preg_match('/<th><input type="checkbox"[^>]*id="syncpath-syncnow-all"[^>]*>/', $html, $m) && false === strpos($m[0], 'checked'));
$t->check(
    'the columns',
    false !== strpos($html, '</th><th>Storage Node</th><th>Storage Group</th><th>Copied from</th><th>State</th></tr></thead><tbody></tbody>')
);
foreach (
    [
        'FOG replaces the files that differ on the selected nodes.',
        'The folder can hold old and new files while the copy runs.',
        'The schedule also copies this item to its other nodes.',
        '%1$s gets the files that %2$s has now.'
    ] as $text
) {
    $t->check("the dialog has the text: $text", false !== strpos($html, $text));
}
$t->check('Cancel is on the left', 1 === preg_match('/<button id="syncpath-syncnow-cancel" class="btn btn-outline-secondary float-start"/', $html));
$t->check(
    'Start is on the right, and off',
    1 === preg_match('/<button id="syncpath-syncnow-start" class="btn btn-primary float-end"[^>]* disabled/', $html)
);

// The script finds its parts by these IDs, and its texts by these keys.
foreach (['name', 'path', 'nodes', 'refused', 'replicate', 'follows', 'error'] as $part) {
    $t->check("the dialog has the part $part of the script", 1 === substr_count($html, "id=\"syncpath-syncnow-$part\""));
}
/** The keys of the texts in the first data-i18n after $from. */
$texts = static function ($html, $from) {
    preg_match('/data-i18n="([^"]*)"/', (string)strstr($html, $from), $m);
    return array_keys((array)json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true));
};
$t->check('the texts of the dialog', ['follows', 'noNodes', 'selectOne'] === $texts($html, 'id="syncpath-syncnow"'));
$wanted = ['syncNow', 'waitsFor', 'lastSign', 'tryAgain'];
foreach (['syncpath' => $wanted, 'snapin' => []] as $kind => $keys) {
    $got = $texts($run('overviewPane', SNP_EDIT, ['item' => '2', 'kind' => $kind]), 'id="syncpath-overview-card"');
    $t->check("the texts of the results in the pane of a $kind", $keys === array_values(array_intersect($wanted, $got)) && in_array('states', $got, true));
}

// ---------------------------------------------------------------------- the plan

$plan = $data(SNP_EDIT, 2)['plan'];
$t->check('the name, the folder and Replicate', ['Drivers <b>', 'drivers', true] === [$plan['name'], $plan['path'], $plan['replicate']]);
$t->check('Replicate is off for the manual only item', false === $data(SNP_EDIT, 4)['plan']['replicate']);
$nodes = array_map(static function (array $node) {
    return [$node['id'], $node['ids'], $node['name'], $node['group'], $node['source'], $node['sourceName'], $node['state']];
}, $plan['nodes']);
$t->check(
    'each node with its source. Two records of one place are one entry: ' . json_encode($nodes),
    [
        [4, [4], '<D>', 'Branch', 1, 'A', ''], [5, [5], 'E', 'Branch', 4, '<D>', ''],
        [2, [2], 'B', 'Default', 1, 'A', 'failed'], [3, [3, 6], 'C, C2', 'Default', 1, 'A', '']
    ] === $nodes
);
$t->check(
    'the nodes that are not offered, each with the reason: ' . json_encode($plan['refused']),
    [
        ['name' => 'A', 'reason' => 'This node is the source of the sync item.'],
        ['name' => 'F', 'reason' => 'The node is disabled.']
    ] === $plan['refused']
);
$t->check('a filter does not cut the plan', $plan === $data(SNP_EDIT, 2, ['group' => '2'])['plan']);
$t->check('a user who may only view gets no plan', !isset($data(SNP_VIEW, 2)['plan']) && isset($data(SNP_VIEW, 2)['rows']));
$t->check('a disabled item and a built-in item have no plan', !isset($data(['*'], 3)['plan']) && !isset($data(['*'], 1)['plan']));

// ------------------------------------------------------------------- the results

$t->check(
    'no request: no result, and no fast poll',
    false === $data(SNP_EDIT, 2)['active'] && [] === array_column($data(SNP_EDIT, 2)['rows'], 'syncNow')
);
$raw->row(2, 5, 'waiting', ['snSourceID' => 4]);
$raw->row(2, 2, 'failed', ['snMessage' => 'Cannot connect to <B>', 'snBy' => 'bob']);
$raw->row(2, 3, 'copying', ['silence' => 600]);
$raw->row(2, 4, 'copying', ['silence' => 599]);
$raw->row(4, 2, 'done');
foreach (['view only' => SNP_VIEW, 'syncpath.edit' => SNP_EDIT] as $who => $perms) {
    $got = $data($perms, 2);
    $results = array_column($got['rows'], 'syncNow', 'name');
    $t->check("$who: a row runs", true === $got['active']);
    $t->check(
        "$who: the waiting row names the source: " . json_encode($results['E']),
        ['waiting', true, '<D>', 'ann', ''] === [
            $results['E']['state'], $results['E']['active'], $results['E']['source'], $results['E']['by'], $results['E']['lastSign']
        ]
    );
    $t->check(
        "$who: the failed row has the message, the user and the time of the end: " . json_encode($results['B']),
        ['failed', false, 'Cannot connect to <B>', 'bob'] === [
            $results['B']['state'], $results['B']['active'], $results['B']['message'], $results['B']['by']
        ] && false !== strpos($results['B']['time'], '10:02')
    );
    $t->check(
        "$who: 10 minutes with no sign: the time of the last one. Not before: " . json_encode($results['C']),
        false !== strpos($results['C']['lastSign'], '10:01') && '' === $results['<D>']['lastSign']
        && false !== strpos($results['C']['time'], '10:00')
    );
    $t->check("$who: the second record of a place shows the same result", $results['C'] === ($results['C2'] ?? null));
}
$t->check('the node filter: a row of another node does not count', false === $data(SNP_VIEW, 2, ['storagenode' => '2'])['active']);
$t->check(
    'the item with Replicate off has its own results',
    ['B' => 'done'] === array_map(static function (array $result) {
        return $result['state'];
    }, array_column($data(SNP_VIEW, 4)['rows'], 'syncNow', 'name'))
);
foreach (['snapin', 'image'] as $kind) {
    $run('getOverview', ['*'], ['item' => '2', 'kind' => $kind]);
    $got = SyncNowPanePage::$sent[1];
    $t->check(
        "the data of the $kind with the same ID has no Sync now",
        [] !== $got['rows'] && [] === array_column($got['rows'], 'syncNow') && !array_key_exists('active', $got) && !array_key_exists('plan', $got)
    );
}

// ------------------------------------------------------------------ no target at all

$raw->nodes = [[1, 'A', 1, 'Default', true]];
$got = $data(SNP_EDIT, 4);
$t->check(
    'no target at all: the plan has no node, and says why',
    [] === $got['rows'] && [] === $got['plan']['nodes'] && ['A'] === array_column($got['plan']['refused'], 'name')
);

$t->finish();
