<?php
/**
 * Storage Sync -> Overview: add an image or a snapin to a storage group,
 * against a scratch database (#3844).
 *
 * The dialog sends the request of the Storage Groups tab of the item:
 * POST ?node=<image|snapin>&sub=edit&id=N&tab=<node>-storagegroup with
 * confirmadd=1 and additems[]. This test sends the same request through the
 * REAL dispatch, with the REAL permission, scope and CSRF gates, in a php-cgi
 * child for each request. The Overview then reads the REAL tables.
 *
 * THE RISK. The Overview offers the change of an item of another page. A user
 * who may not edit that item must change nothing, and an add must write one
 * row and touch no other group:
 *
 *  - who asks: the Storage Sync permissions alone, a user of another item
 *    page, an item out of scope, no CSRF token and a wrong one;
 *  - two at once: two people add the same item to the same group, and one adds
 *    a group while another removes a different one;
 *  - an error: a deleted item, and an image that waits for its first pull;
 *  - edge input: an item in no group, a group that the item is in, an image
 *    that uses the WIM file of another image, and no storage group.
 *
 * FOG_TEST_SERIAL: it holds a row lock in one connection until two others wait
 * for it.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi. It skips
 * without them. It makes its own scratch database, fog_editfield_addgroup_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/syncpath-add-to-group-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Pages\SyncPathManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP syncpath add to group DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// One request, in a php-cgi child: ?case=<base64 JSON>.
if (isset($_GET['case'])) {
    $case = (array)json_decode((string)base64_decode((string)$_GET['case']), true);
    FogTestHarness::boot('syncpath-add-to-group-db-child');
    $pdo = efdConnect($case['database']);
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $case['database']);
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    FogTestHarness::setStatic('FOGBase', 'post', true);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    foreach (['Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', FogTestHarness::getStatic('FOGBase', 'FOGUser'));
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $case['perms']]);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) use ($case) {
        if ($case['hidden'] === (int)$arguments['id']) {
            $arguments['allowed'] = false;
        }
    });
    foreach (['node', 'sub', 'id', 'tab'] as $name) {
        unset($GLOBALS[$name], $_GET[$name]);
        if (isset($case[$name])) {
            $GLOBALS[$name] = $_GET[$name] = $case[$name];
        }
    }
    session_save_path(sys_get_temp_dir());
    @session_start();
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'sag-token';
    register_shutdown_function('session_destroy');
    FogTestHarness::markVerdict();
    (new \FOG\Base\FOGPageManager())->render();
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the add requests did not run');
    echo "SKIP syncpath add to group DB: no php-cgi binary\n";
    exit(0);
}

$pdo = efdBoot('addgroup');
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");
ini_set('error_log', '/dev/null');
// The load of an image joins these.
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Linux')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all')");
$database = 'fog_editfield_addgroup_' . getmypid();
$t = new FogChecks();

/** The real page, with the auth gate off and the answer captured. */
class SagPage extends SyncPathManagement
{
    use EfdPageStub;
}

/** Puts the world back. */
$seed = static function () use ($pdo) {
    efdClear($pdo, [
        'images', 'imageGroupAssoc', 'imageVerifications', 'remoteImages', 'snapins', 'snapinGroupAssoc', 'syncPaths',
        'syncPathGroupAssoc', 'syncStates', 'nfsGroups', 'nfsGroupMembers', 'auditLog', 'auditChange', 'history'
    ]);
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'Default'), (2, 'Branch'), (3, 'Extra')");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`) VALUES'
        . " (1, 'A', 1, '1', '1'), (2, 'B', 1, '0', '1'), (3, 'C', 2, '1', '1'), (4, 'D', 3, '1', '1')"
    );
    // Image 2 waits for its first pull. Image 3 uses the WIM file of image 1.
    // Image 4 is off. Image 5 and snapin 2 are in no group.
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageEnabled`, `imageReplicate`, `imageEngine`, `imageWimSourceID`, `imageGeneration`) VALUES'
        . " (1, 'one', 'one', 1, 1, 'wim', NULL, 4), (2, 'pull', 'pull', 0, 1, 'partclone', NULL, 0), (3, 'edition', 'edition', 1, 0, 'wim', 1, 0),"
        . " (4, 'off', 'off', 0, 0, 'partclone', NULL, 0), (5, 'alone', 'alone', 1, 1, 'partclone', NULL, 0)"
    );
    $pdo->exec('UPDATE `images` SET `imageTypeID` = 1, `imagePartitionTypeID` = 1, `imageOSID` = 1');
    $pdo->exec('INSERT INTO `remoteImages` (`riID`, `riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`) VALUES (1, 1, 1, 2)');
    // Group 2 is the primary one of each, so the lowest group is not the answer by chance.
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 0), (1, 2, 1), (2, 2, 1), (4, 2, 1)');
    $pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (1, 'snap one', 'a.msi'), (2, 'snap alone', 'b.msi')");
    $pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (1, 1, 0), (1, 2, 1)');
};
/** The groups of an item: "group:primary", joined with commas. */
$groups = static function ($node, $id) use ($pdo) {
    $sql = 'image' === $node
        ? "SELECT CONCAT(`igaStorageGroupID`, ':', `igaPrimary`) FROM `imageGroupAssoc` WHERE `igaImageID` = $id ORDER BY `igaStorageGroupID`"
        : "SELECT CONCAT(`sgaStorageGroupID`, ':', `sgaPrimary`) FROM `snapinGroupAssoc` WHERE `sgaSnapinID` = $id ORDER BY `sgaStorageGroupID`";
    return implode(',', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
};
/** Every row that a request here could write. */
$state = static function () use ($pdo) {
    $out = [];
    foreach (['images', 'snapins', 'imageGroupAssoc', 'snapinGroupAssoc', 'syncPaths'] as $table) {
        $rows = array_map('json_encode', $pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC));
        sort($rows);
        $out[$table] = $rows;
    }
    return $out;
};

/** Starts one request, and returns what $answer() reads. */
$start = static function (array $case, array $post) use ($database) {
    $body = http_build_query($post);
    $pipes = [];
    $process = proc_open(
        array_merge([problemCgiBinary(), '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => (string)strlen($body),
            'QUERY_STRING' => 'case=' . rawurlencode(base64_encode((string)json_encode($case + ['database' => $database, 'hidden' => 0]))),
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        ] + array_filter(['FOG_TEST_USER' => getenv('FOG_TEST_USER'), 'FOG_TEST_PASS' => getenv('FOG_TEST_PASS')], 'is_string')
    );
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    return [$process, $pipes[1]];
};
/** The answer of a request: [status, body as an array]. */
$answer = static function (array $run) {
    $out = (string)stream_get_contents($run[1]);
    fclose($run[1]);
    proc_close($run[0]);
    $parts = preg_split("/\r?\n\r?\n/", $out, 2);
    $code = preg_match('/^Status: (\d+)/mi', $parts[0], $m) ? (int)$m[1] : 200;
    return [$code, (array)json_decode((string)($parts[1] ?? ''), true)];
};
/** The request of the dialog. */
$adds = static function ($node, $id, $group, $perms = null, array $more = []) use ($start) {
    return $start(
        ['node' => $node, 'sub' => 'edit', 'id' => $id, 'tab' => "$node-storagegroup", 'perms' => $perms ?: ["$node.view", "$node.edit"]]
            + array_intersect_key($more, ['hidden' => 1]),
        ['confirmadd' => 1, 'additems' => [$group]] + ($more['post'] ?? ['_csrf' => 'sag-token'])
    );
};
/** One GET of the Overview page, in this process: [status, body or markup]. */
$overview = static function ($sub, array $get) {
    $GLOBALS['node'] = 'syncpath';
    $GLOBALS['sub'] = $sub;
    unset($GLOBALS['id']);
    $_GET = $get;
    ob_start();
    try {
        (new SagPage())->$sub();
    } catch (EfdSent $sent) {
        ob_end_clean();
        return [(int)$sent->status, $sent->body];
    }
    return [200, (string)ob_get_clean()];
};

// ------------------------------------------------------- the add, and who asks

// Not $node: at file scope that is the global that the page reads.
foreach (['image', 'snapin'] as $kind) {
    $other = 'image' === $kind ? 'snapin' : 'image';
    $seed();
    $before = $state();
    // Run at the same time: none of them writes.
    $refused = [
        'every syncpath permission, and only view of the item' => $adds($kind, 1, 3, ['syncpath.view', 'syncpath.create', 'syncpath.edit', 'syncpath.delete', "$kind.view"]),
        "the edit right of the $other page" => $adds($kind, 1, 3, ["$kind.view", "$other.view", "$other.edit"]),
        'an item out of scope' => $adds($kind, 1, 3, null, ['hidden' => 1]),
        'no CSRF token' => $adds($kind, 1, 3, null, ['post' => []]),
        'a wrong CSRF token' => $adds($kind, 1, 3, null, ['post' => ['_csrf' => 'other']])
    ];
    foreach ($refused as $who => $run) {
        $got = $answer($run);
        $t->check("$kind, $who: 403 (" . json_encode($got) . ')', 403 === $got[0]);
    }
    $t->check("$kind: a refused request writes nothing", $before === $state());

    $got = $answer($adds($kind, 1, 3));
    $t->check("$kind: the add is saved: " . json_encode($got), 202 === $got[0]);
    $t->check("$kind: one new group, and the primary group stays: " . $groups($kind, 1), '1:0,2:1,3:0' === $groups($kind, 1));
    $after = $state();
    $assoc = $kind . 'GroupAssoc';
    unset($after[$assoc], $before[$assoc]);
    $t->check("$kind: the item itself does not change", $before === $after);
    list($code, $data) = $overview('getOverview', ['item' => '1', 'kind' => $kind]);
    $t->check(
        "$kind: the Overview has the node of the new group: " . json_encode(array_column($data['rows'] ?? [], 'name')),
        200 === $code && ['A', 'D', 'B'] === [$data['rows'][0]['name'] ?? '', $data['rows'][2]['name'] ?? '', $data['rows'][1]['name'] ?? '']
    );
    $got = $answer($adds($kind, 1, 3));
    $t->check("$kind: the same group again: one row (" . json_encode($got) . ')', 202 === $got[0] && '1:0,2:1,3:0' === $groups($kind, 1));

    // In no group: the page shows the default group, and the add must not save it.
    $alone = 'image' === $kind ? 5 : 2;
    $got = $answer($adds($kind, $alone, 3));
    $t->check(
        "$kind in no group: the chosen group only: " . $groups($kind, $alone),
        202 === $got[0] && '3:0' === $groups($kind, $alone)
    );

    // Deleted while the dialog was open.
    $seed();
    $pdo->exec('image' === $kind ? 'DELETE FROM `images` WHERE `imageID` = 1' : 'DELETE FROM `snapins` WHERE `sID` = 1');
    $before = $state();
    $got = $answer($adds($kind, 1, 3));
    $t->check(
        "$kind that is deleted: 404 with a reason, and nothing is written: " . json_encode($got),
        404 === $got[0] && '' !== (string)($got[1]['error'] ?? '') && $before === $state()
    );
    $t->check("$kind that is deleted: its pane is 404", 404 === $overview('overviewPane', ['item' => '1', 'kind' => $kind])[0]);

    // ------------------------------------------------------------ two at once

    list($table, $itemColumn, $groupColumn) = 'image' === $kind
        ? ['imageGroupAssoc', 'igaImageID', 'igaStorageGroupID']
        : ['snapinGroupAssoc', 'sgaSnapinID', 'sgaStorageGroupID'];
    /**
     * Waits until $want connections wait for a lock: the write of the groups,
     * or the read that locks the item and its groups before it.
     */
    $waiting = static function ($want) use ($pdo, $database, $table) {
        for ($i = 0; $i < 200; $i++) {
            usleep(50000);
            $found = 0;
            foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $found += (int)($database === $row['db'] && 1 === preg_match("/^\s*((INSERT|DELETE)\b.*`$table`|SELECT\b.*\bFOR UPDATE\s*$)/is", (string)$row['Info']));
            }
            if ($found >= $want) {
                return true;
            }
        }
        return false;
    };
    $lock = efdConnect($database);

    // The first person's row is written and not committed. The second request
    // read the groups without it, and waits to write the same row.
    $seed();
    $lock->beginTransaction();
    $lock->exec("INSERT INTO `$table` (`$itemColumn`, `$groupColumn`) VALUES (1, 3)");
    $run = $adds($kind, 1, 3);
    $waited = $waiting(1);
    $lock->commit();
    $got = $answer($run);
    $t->check("$kind, the same add twice at once: the second one waited for the first", $waited);
    $t->check(
        "$kind, the same add twice at once: saved, with one row: " . $groups($kind, 1) . ' ' . json_encode($got),
        202 === $got[0] && '1:0,2:1,3:0' === $groups($kind, 1)
    );

    // One adds group 3 while another removes group 1.
    $seed();
    $lock->beginTransaction();
    $lock->exec("INSERT INTO `$table` (`$itemColumn`, `$groupColumn`) VALUES (1, 3)");
    $lock->exec("UPDATE `$table` SET `$groupColumn` = 99 WHERE `$itemColumn` = 1 AND `$groupColumn` = 1");
    $runs = [
        $adds($kind, 1, 3),
        $start(
            ['node' => $kind, 'sub' => 'edit', 'id' => 1, 'tab' => "$kind-storagegroup", 'perms' => ["$kind.view", "$kind.edit"]],
            ['confirmdel' => 1, 'remitems' => [1], '_csrf' => 'sag-token']
        )
    ];
    $both = $waiting(2);
    $lock->rollBack();
    $got = [$answer($runs[0]), $answer($runs[1])];
    $t->check("$kind, an add and a removal at once: both waited", $both);
    $t->check(
        "$kind, an add and a removal at once: both are kept: " . $groups($kind, 1) . ' ' . json_encode($got),
        [202, 202] === array_column($got, 0) && '2:1,3:0' === $groups($kind, 1)
    );
    $lock = null;
}

// ------------------------------------------------------------------ the image

$seed();
$before = $state();
$got = $answer($adds('image', 3, 3));
$t->check(
    'an image that uses the WIM file of another image refuses the group, with the reason: ' . json_encode($got),
    400 === $got[0] && false !== strpos((string)($got[1]['error'] ?? ''), 'WIM file of another image') && $before === $state()
);
$got = $answer($start(
    ['node' => 'image', 'sub' => 'itemswitch', 'perms' => ['image.view', 'image.edit']],
    ['items' => [2], 'field' => 'isEnabled', 'value' => 1, '_csrf' => 'sag-token']
));
$t->check(
    'an image that waits for its first pull refuses Enable, with the reason: ' . json_encode($got),
    400 === $got[0] && false !== strpos((string)($got[1]['error'] ?? ''), 'until its first pull finishes') && $before === $state()
);

// The add turns nothing on, and the pane then shows the switches.
$got = $answer($adds('image', 4, 3));
$pane = $overview('overviewPane', ['item' => '4', 'kind' => 'image'])[1];
$t->check(
    'an add to a disabled image does not enable it: ' . json_encode($got),
    202 === $got[0] && ['0:0'] === $pdo->query("SELECT CONCAT(`imageEnabled`, ':', `imageReplicate`) FROM `images` WHERE `imageID` = 4")->fetchAll(\PDO::FETCH_COLUMN)
);
$t->check(
    '... and its pane has Enable, Replicate on, and the reason why it is not copied',
    1 === preg_match('/<button id="image-itemswitch-isEnabled-1" class="[^"]*item-switch"/', $pane)
    && 1 === preg_match('/<button id="image-itemswitch-toReplicate-1" class="[^"]*item-switch"/', $pane)
    && false !== strpos($pane, 'Storage Sync does not copy this item: it is disabled or not set to replicate.')
);

// The integrity of the image, and the group that the service copies from.
$seed();
$pdo->exec(
    'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivState`, `ivGeneration`) VALUES'
    . " (1, 1, 'verified', 4), (1, 2, 'verified', 3)"
);
$rows = static function () use ($overview) {
    $out = [];
    foreach ($overview('getOverview', ['item' => '1', 'kind' => 'image'])[1]['rows'] ?? [] as $row) {
        $out[$row['name']] = $row['integrity']['label'] ?? '?';
    }
    return $out;
};
$got = $rows();
$t->check('the integrity of each target node, from the real tables: ' . json_encode($got), ['A' => 'Verified', 'B' => 'Stale'] === $got);
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaNewest` = 1 WHERE `igaImageID` = 1 AND `igaStorageGroupID` = 1');
$got = $rows();
$t->check('the newest copy is in group 1, so its master A is the source and C is a target: ' . json_encode($got), ['C', 'B'] === array_keys($got));

// The scope of the list, on the real tables. It does not bind a full administrator.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['syncpath.view', 'snapin.view', 'image.view']]);
/** @var \ArrayObject<string, int[]> $scope The IDs in scope, by class. */
$scope = new \ArrayObject();
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('API_SCOPE_IDS', static function ($arguments) use ($scope) {
    if (isset($scope[$arguments['classname']])) {
        $arguments['ids'] = $scope[$arguments['classname']];
    }
});
$names = static function () use ($overview) {
    return array_column($overview('getOverviewSyncItems', [])[1]['items'], 'name');
};
$t->check('with no scope the list has each one', 7 === count($names()));
$scope['image'] = [1];
$t->check('an image out of scope is not in the list: ' . json_encode($names()), ['Snapin: snap alone', 'Snapin: snap one', 'Image: one'] === $names());
$t->check('... and its pane is 404', 404 === $overview('overviewPane', ['item' => '4', 'kind' => 'image'])[0]);
unset($scope['image']);

// No storage group on the server.
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$pdo->exec('DELETE FROM `nfsGroups`');
$pdo->exec('DELETE FROM `nfsGroupMembers`');
$html = $overview('overview', [])[1];
$t->check(
    'no storage group: the dialog says so, and has no group to send',
    is_string($html) && false !== strpos($html, 'id="syncpath-addgroup-modal"') && false === strpos($html, 'id="syncpath-addgroup-group"')
    && 1 === preg_match('/for="syncpath-addgroup-group".*?No items found/s', $html)
);

$t->finish();
