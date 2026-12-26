<?php
/**
 * The Storage Sync page lists the images the service copies (#2336 step 5).
 *
 * The page shows the images in an Images card, under the Snapins card. The
 * switches of the card are in tests/syncpath-overview-actions.test.php (#3844).
 * The card and its endpoint, getImageList(), answer only to a user who
 * holds image.view, the permission of the image list. Each case runs in its
 * own process because the endpoint ends the request with exit. This pins:
 *
 *  - without image.view the endpoint answers 403 and reads no image;
 *  - with it, the rows carry the primary and the other storage groups: the
 *    flag on the higher group wins, no flag shows None, two flags show both;
 *  - the group names, the path and the name link are escaped;
 *  - the list writes nothing (Image::getPrimaryGroup() would);
 *  - without image.view the page renders no Images card, with it the page
 *    renders the card, and the Snapins card renders as before.
 *
 * Gate: remove the Authorization check from getImageList() and the first
 * check fails. Remove the can('image.view') test in index() and the page
 * check without image.view fails.
 *
 * Usage: php tests/syncpath-image-list.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/assoc-where.php';

$childCase = null;
foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if (0 === strpos($arg, '--child=')) {
        $childCase = substr($arg, 8);
    }
}
if (null !== $childCase) {
    runChild($childCase);
    FogTestHarness::verdict(0);
}

/**
 * One request, in its own process.
 *
 * @param string $case `<scenario>:<request>`. Scenario: `denied` (the user
 *                     holds syncpath.view and snapin.view), `allowed` (it
 *                     holds those and image.view) or `imageonly` (it holds
 *                     syncpath.view and image.view). Request: `list`
 *                     (getImageList() as an XHR) or `page` (index()).
 *
 * @return void
 */
function runChild($case)
{
    list($scenario, $request) = explode(':', $case);
    FogTestHarness::boot('syncpath-image-list-child');
    $db = FogTestHarness::fakeDb();
    $user = (new \FOG\Items\User())->set('id', 1)->set('name', 'viewer');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    $perms = [
        'denied' => ['syncpath.view', 'snapin.view'],
        'allowed' => ['syncpath.view', 'snapin.view', 'image.view'],
        'newest' => ['syncpath.view', 'snapin.view', 'image.view'],
        'stuck' => ['syncpath.view', 'snapin.view', 'image.view'],
        'imageonly' => ['syncpath.view', 'image.view']
    ];
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [1 => $perms[$scenario]]
    );
    // Image 1 is in groups 5 and 6, and 6 is flagged primary, so the flag
    // and the lowest id differ. Image 2 has groups 7 and 8 and no flag.
    // Image 3 has two flagged groups, 9 and 10. Group names hold markup.
    // In the `newest` scenario a capture landed in group 5 of image 1, so
    // group 5 holds the newest copy (flag 2, landing) and group 6 is the
    // primary (#2961).
    $newest = in_array($scenario, ['newest', 'stuck'], true) ? 5 : 0;
    $assoc = [
        ['image' => 1, 'group' => 5, 'primary' => 0, 'newest' => 5 === $newest ? 2 : 0],
        ['image' => 1, 'group' => 6, 'primary' => 1, 'newest' => 0],
        ['image' => 2, 'group' => 7, 'primary' => 0, 'newest' => 0],
        ['image' => 2, 'group' => 8, 'primary' => 0, 'newest' => 0],
        ['image' => 3, 'group' => 9, 'primary' => 1, 'newest' => 0],
        ['image' => 3, 'group' => 10, 'primary' => 1, 'newest' => 0],
    ];
    $db->responder = function ($sql, $params) use ($assoc, $scenario) {
        // stuckLandingImageIDs(): the `stuck` scenario has image 1 stuck
        // (its 2 is older than 15 minutes, no capture pending). The SQL of
        // the rule runs in tests/image-source-db.test.php.
        if (0 === strpos($sql, 'SELECT') && false !== strpos($sql, 'igaNewestSince')) {
            return 'stuck' === $scenario ? [['iid' => 1]] : [];
        }
        // A storage group load: the id is the one bound value.
        if (0 === strpos($sql, 'SELECT') && false !== strpos($sql, 'nfsGroups')
            && false === strpos($sql, 'imageGroupAssoc')
        ) {
            // A model load reads one row, not a list of rows.
            $gid = (int)reset($params);
            return ['ngID' => $gid, 'ngName' => '<u>group-' . $gid . '</u>'];
        }
        if (false === strpos($sql, 'imageGroupAssoc')
            || 0 !== strpos($sql, 'SELECT')
        ) {
            return null;
        }
        $out = [];
        foreach ($assoc as $row) {
            if (!AssocWhere::matches(
                $row,
                $sql,
                $params,
                [
                    'igaImageID' => 'image',
                    'igaStorageGroupID' => 'group',
                    'igaPrimary' => 'primary',
                    'igaNewest' => 'newest',
                ]
            )) {
                continue;
            }
            $out[] = [
                'igaID' => 1,
                'igaImageID' => $row['image'],
                'igaStorageGroupID' => $row['group'],
                'igaPrimary' => $row['primary'],
                'igaNewest' => $row['newest'],
            ];
        }
        return $out;
    };
    $db->pdo->rowCount = 3;
    // Every SELECT COUNT answers 0, so no image has a primary flag by count
    // and Image::getPrimaryGroup()'s promote-and-write branch is reachable.
    // The default 3 would hide a write there.
    $db->pdo->countValue = 0;
    $db->pdo->rowFactory = function ($columns, $n) {
        $row = FogFakePdo::defaultRow($columns, $n);
        foreach ($columns as $col) {
            if ('imageName' === $col) {
                $row[$col] = '<b>img' . $n . '</b>';
            }
            if ('imagePath' === $col) {
                $row[$col] = '<i>path' . $n . '</i>';
            }
            if ('ngName' === $col) {
                $row[$col] = '<u>group-' . $n . '</u>';
            }
        }
        return $row;
    };
    register_shutdown_function(function () use ($db) {
        // Only the image reads and writes: the whole log would fill the
        // stderr pipe before the parent reads it.
        // Both logs: listem()'s SELECT goes to the PDO log, not the DB log.
        $all = array_merge($db->log, $db->pdo->log);
        $reads = array_values(array_filter($all, function ($sql) {
            return false !== stripos((string)$sql, 'FROM `images`');
        }));
        // The framework writes its own hookEvents and history rows; a list
        // must write no image row and no image association row.
        $writes = array_values(array_filter($all, function ($sql) {
            return 1 === preg_match(
                '/^\s*(INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+'
                . '`(images|imageGroupAssoc)`/i',
                (string)$sql
            );
        }));
        fwrite(
            STDERR,
            'SQL:' . json_encode($reads) . "\n"
            . 'WRITES:' . json_encode($writes) . "\n"
        );
    });
    // The endpoint ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page = new \FOG\Pages\SyncPathManagement();
    if ('list' === $request) {
        FogTestHarness::setStatic('FOGBase', 'ajax', true);
        $page->getImageList();
        return;
    }
    $page->index();
}

/**
 * Runs one case.
 *
 * @param string $case the case
 *
 * @return array [stdout, the image reads, the writes]
 */
function runImageCase($case)
{
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'spil-err-');
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--child=' . $case],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    $log = [];
    if (preg_match('/^SQL:(.*)$/m', $err, $m)) {
        $log = (array)json_decode($m[1], true);
    }
    $writes = [];
    if (preg_match('/^WRITES:(.*)$/m', $err, $m)) {
        $writes = (array)json_decode($m[1], true);
    }
    return [$out, $log, $writes];
}

$t = new FogChecks();

list($out, $reads) = runImageCase('denied:list');
$t->check(
    'without image.view the endpoint answers 403',
    isset(json_decode($out, true)['error'])
);
$t->check(
    'without image.view the endpoint reads no image',
    0 === count($reads)
);

list($out, , $writes) = runImageCase('allowed:list');
$doc = json_decode($out);
$rows = is_object($doc) ? (array)$doc->data : [];
$t->check(
    'with image.view the endpoint answers the image rows',
    3 === count($rows)
);
$g = function ($id) {
    return '&lt;u&gt;group-' . $id . '&lt;/u&gt;';
};
$first = $rows ? $rows[0] : new \stdClass();
$t->check(
    'the flag on the higher group wins; the other group shows under Other',
    $g(6) === ($first->primarygroup ?? null)
    && $g(5) === ($first->othergroups ?? null)
);
$second = isset($rows[1]) ? $rows[1] : new \stdClass();
$t->check(
    'an image with groups and no flag shows None, and all groups as other',
    'None' === ($second->primarygroup ?? null)
    && $g(7) . ', ' . $g(8) === ($second->othergroups ?? null)
);
$third = isset($rows[2]) ? $rows[2] : new \stdClass();
$t->check(
    'an image with two flagged groups shows both as primary',
    $g(9) . ', ' . $g(10) === ($third->primarygroup ?? null)
    && '' === ($third->othergroups ?? null)
);
$t->check(
    'no capture landed outside the primary group: the Newest copy field is empty on every row',
    '' === ($first->newestgroup ?? null)
    && '' === ($second->newestgroup ?? null)
    && '' === ($third->newestgroup ?? null)
);
// A capture is landing in group 5 of image 1 (flag 2, #2961): the Primary
// column still shows the real primary group, 6, and the Newest copy field
// names group 5. Group 5 stays under Other.
list($out) = runImageCase('newest:list');
$doc = json_decode($out);
$rows2 = is_object($doc) ? (array)$doc->data : [];
$first2 = $rows2 ? $rows2[0] : new \stdClass();
$t->check(
    'the Primary column keeps the real primary group, and the Newest copy field names the other group',
    $g(6) === ($first2->primarygroup ?? null)
    && $g(5) === ($first2->othergroups ?? null)
    && $g(5) === ($first2->newestgroup ?? null)
);
// The same landing is stuck (#2961): the Newest copy field says so.
list($out) = runImageCase('stuck:list');
$doc = json_decode($out);
$rows3 = is_object($doc) ? (array)$doc->data : [];
$t->check(
    '(*) a stuck landing marks the Newest copy field "(landing not confirmed)"; a landing that is not stuck does not',
    isset($rows3[0]) && $g(5) . ' (landing not confirmed)' === ($rows3[0]->newestgroup ?? null)
    && $g(5) === ($first2->newestgroup ?? null)
    && '' === ($rows3[1]->newestgroup ?? null)
);
$t->check(
    'an image with no newest flag keeps the stored primary flag and an empty Newest copy field',
    isset($rows2[1], $rows2[2])
    && 'None' === ($rows2[1]->primarygroup ?? null)
    && $g(9) . ', ' . $g(10) === ($rows2[2]->primarygroup ?? null)
    && '' === ($rows2[1]->newestgroup ?? null)
    && '' === ($rows2[2]->newestgroup ?? null)
);
$t->check(
    'the group names, the path and the name link are escaped',
    false === strpos($out, '<u>')
    && false === strpos((string)($first->path ?? ''), '<i>')
    && false === strpos((string)($first->mainlink ?? ''), '<b>')
    && false !== strpos((string)($first->path ?? ''), '&lt;i&gt;')
);
$t->check(
    'the list writes nothing',
    0 === count($writes)
);

list($out) = runImageCase('denied:page');
$t->check(
    'without image.view the page renders no Images card',
    false !== strpos($out, 'id="dataTable"')
    && false === strpos($out, 'syncpath-images')
);
$t->check(
    'the Snapins card still renders',
    false !== strpos($out, 'id="syncpath-snapins"')
);
list($out) = runImageCase('allowed:page');
$t->check(
    'with image.view the page renders the Images card',
    false !== strpos($out, 'id="syncpath-images"')
    && false !== strpos($out, 'id="dataTable"')
    && false !== strpos($out, 'id="syncpath-snapins"')
);
$t->check(
    'the Images card carries its help line, which does not call it read-only, and its columns',
    false !== strpos(
        $out,
        'The Storage Sync service copies these images. A user who may edit images can change Enabled and Replicate here.'
    )
    && 1 === preg_match('/<th[^>]*>\s*Path\s*<\/th>/', $out)
);
list($out) = runImageCase('imageonly:page');
$t->check(
    'without snapin.view the page renders the Images card and no Snapins card',
    false !== strpos($out, 'id="syncpath-images"')
    && false === strpos($out, 'syncpath-snapins')
);

$t->finish();
