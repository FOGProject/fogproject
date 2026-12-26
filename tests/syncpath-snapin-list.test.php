<?php
/**
 * The Storage Sync page lists the snapins the service copies (#2336, #2386).
 *
 * Since #2386 the sync replicator copies snapins as well as sync items, so
 * the Storage Sync page shows them in a Snapins card. The card and its
 * endpoint, getSnapinList(), answer only to a user who holds snapin.view, the
 * permission of the snapin list. The switches of the card are in
 * tests/syncpath-overview-actions.test.php (#3844). This pins four things,
 * each run in its own process because the endpoint ends the request with exit:
 *
 *  - without snapin.view the endpoint answers 403 and reads no snapin;
 *  - with it, the rows carry the primary and the other storage groups, and
 *    the names are escaped;
 *  - without snapin.view the page renders no Snapins card;
 *  - with it, the page renders the card.
 *
 * Gate: remove the Authorization check from getSnapinList() and the first
 * check fails. Remove the can('snapin.view') test in index() and the third
 * fails.
 *
 * Usage: php tests/syncpath-snapin-list.test.php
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
 *                     holds syncpath.view only) or `allowed` (it holds
 *                     syncpath.view and snapin.view). Request: `list`
 *                     (getSnapinList() as an XHR) or `page` (index()).
 *
 * @return void
 */
function runChild($case)
{
    list($scenario, $request) = explode(':', $case);
    FogTestHarness::boot('syncpath-snapin-list-child');
    $db = FogTestHarness::fakeDb();
    $user = (new \FOG\Items\User())->set('id', 1)->set('name', 'viewer');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [1 => ('allowed' === $scenario
            ? ['syncpath.view', 'snapin.view']
            : ['syncpath.view'])]
    );
    // Snapin 1 is in groups 5 and 6, and 6 is flagged primary, so the flag
    // and the lowest id differ. Snapin 2 has groups 7 and 8 and no flag.
    // Snapin 3 has two flagged groups, 9 and 10. Group names hold markup.
    $assoc = [
        ['snapin' => 1, 'group' => 5, 'primary' => 0],
        ['snapin' => 1, 'group' => 6, 'primary' => 1],
        ['snapin' => 2, 'group' => 7, 'primary' => 0],
        ['snapin' => 2, 'group' => 8, 'primary' => 0],
        ['snapin' => 3, 'group' => 9, 'primary' => 1],
        ['snapin' => 3, 'group' => 10, 'primary' => 1],
    ];
    $db->responder = function ($sql, $params) use ($assoc) {
        // A storage group load: the id is the one bound value.
        if (0 === strpos($sql, 'SELECT') && false !== strpos($sql, 'nfsGroups')
            && false === strpos($sql, 'snapinGroupAssoc')
        ) {
            // A model load reads one row, not a list of rows.
            $gid = (int)reset($params);
            return ['ngID' => $gid, 'ngName' => '<u>group-' . $gid . '</u>'];
        }
        if (false === strpos($sql, 'snapinGroupAssoc')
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
                    'sgaSnapinID' => 'snapin',
                    'sgaStorageGroupID' => 'group',
                    'sgaPrimary' => 'primary',
                ]
            )) {
                continue;
            }
            $out[] = [
                'sgaID' => 1,
                'sgaSnapinID' => $row['snapin'],
                'sgaStorageGroupID' => $row['group'],
                'sgaPrimary' => $row['primary'],
            ];
        }
        return $out;
    };
    $db->pdo->rowCount = 3;
    $db->pdo->rowFactory = function ($columns, $n) {
        $row = FogFakePdo::defaultRow($columns, $n);
        foreach ($columns as $col) {
            if ('sName' === $col) {
                $row[$col] = '<b>snap' . $n . '</b>';
            }
            if ('sFilePath' === $col) {
                $row[$col] = '<i>file' . $n . '</i>.zip';
            }
            if ('ngName' === $col) {
                $row[$col] = '<u>group-' . $n . '</u>';
            }
        }
        return $row;
    };
    register_shutdown_function(function () use ($db) {
        // Only the snapin reads: the whole log would fill the stderr pipe
        // before the parent reads it.
        // Both logs: listem()'s SELECT goes to the PDO log, not the DB log.
        $all = array_merge($db->log, $db->pdo->log);
        $reads = array_values(array_filter($all, function ($sql) {
            return false !== stripos((string)$sql, 'FROM `snapins`');
        }));
        fwrite(STDERR, 'SQL:' . json_encode($reads) . "\n");
    });
    // The endpoint ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page = new \FOG\Pages\SyncPathManagement();
    if ('list' === $request) {
        FogTestHarness::setStatic('FOGBase', 'ajax', true);
        $page->getSnapinList();
        return;
    }
    $page->index();
}

/**
 * Runs one case.
 *
 * @param string $case the case
 *
 * @return array [stdout, the SQL the fake database saw]
 */
function runSnapinCase($case)
{
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'spsl-err-');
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
    return [$out, $log];
}

$t = new FogChecks();

list($out, $log) = runSnapinCase('denied:list');
$reads = array_filter($log, function ($sql) {
    return false !== stripos((string)$sql, 'FROM `snapins`');
});
$t->check(
    'without snapin.view the endpoint answers 403',
    isset(json_decode($out, true)['error'])
);
$t->check(
    'without snapin.view the endpoint reads no snapin',
    0 === count($reads)
);

list($out) = runSnapinCase('allowed:list');
$doc = json_decode($out);
$rows = is_object($doc) ? (array)$doc->data : [];
$t->check(
    'with snapin.view the endpoint answers the snapin rows',
    3 === count($rows)
);
$g = function ($id) {
    return '&lt;u&gt;group-' . $id . '&lt;/u&gt;';
};
$first = $rows ? $rows[0] : new \stdClass();
$t->check(
    'the flagged group is the primary, not the lowest id; the other is apart',
    $g(6) === ($first->primarygroup ?? null)
    && $g(5) === ($first->othergroups ?? null)
);
$second = isset($rows[1]) ? $rows[1] : new \stdClass();
$t->check(
    'a snapin with groups and no flag shows None, and all groups as other',
    'None' === ($second->primarygroup ?? null)
    && $g(7) . ', ' . $g(8) === ($second->othergroups ?? null)
);
$third = isset($rows[2]) ? $rows[2] : new \stdClass();
$t->check(
    'a snapin with two flagged groups shows both as primary',
    $g(9) . ', ' . $g(10) === ($third->primarygroup ?? null)
    && '' === ($third->othergroups ?? null)
);
$t->check(
    'the group names, the file and the name link are escaped',
    false === strpos($out, '<u>')
    && false === strpos((string)($first->file ?? ''), '<i>')
    && false === strpos((string)($first->mainlink ?? ''), '<b>')
    && false !== strpos((string)($first->file ?? ''), '&lt;i&gt;')
);

list($out) = runSnapinCase('denied:page');
$t->check(
    'without snapin.view the page renders the sync grid and no Snapins card',
    false !== strpos($out, 'id="dataTable"')
    && false === strpos($out, 'syncpath-snapins')
);
list($out) = runSnapinCase('allowed:page');
$t->check(
    'with snapin.view the page renders the Snapins card',
    false !== strpos($out, 'id="syncpath-snapins"')
    && false !== strpos($out, 'id="dataTable"')
);

$t->finish();
