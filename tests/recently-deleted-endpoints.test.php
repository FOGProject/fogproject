<?php
/**
 * The Deleted Menu Items page endpoints answer with the right HTTP status
 * (#2445).
 *
 * IpxeManagement::recentlydeletedpurgePost() and
 * recentlydeletedrestorePost() decide the status the grid's toast reads: a
 * request that did nothing must be a 400, not a 200 that reads as done.
 * tests/recycle-bin.test.php drives RecycleBin; this drives the REAL page
 * methods in a php-cgi child, because they read the POST body and end in
 * exit. The child reports the HTTP status, the body and what is left in its
 * fake bin and menu table; the parent owns the verdict.
 *
 * The request is a real POST with the session's CSRF token in the header, so
 * checkAuthAndCSRF() runs its real path.
 *
 * The shared page, RecycleBinManagement, takes one ID in a post. The type of
 * that one entry decides the permission, so its two endpoints and the
 * permission check each refuse a post with two IDs.
 *
 * DB-free: the harness fake database answers a small in-memory bin and menu.
 * Skips when there is no php-cgi binary.
 *
 * Usage: php tests/recently-deleted-endpoints.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * The bin the child starts with: doID => [pxeID, name].
 *   1 "Fresh" restores. 2 "Taken" clashes with the live item 20.
 *   3 "Other" restores.
 */
$binRows = [
    1 => [31, 'Fresh'],
    2 => [32, 'Taken'],
    3 => [33, 'Other'],
];

foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if ('--child' === $arg) {
        $_GET['child'] = '1';
    }
}
if (isset($_GET['child'])) {
    FogTestHarness::boot('recently-deleted-endpoints-child');
    $db = FogTestHarness::fakeDb();
    $admin = (new User())->set('id', 1)->set('name', 'fog');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    $_SESSION['_csrf_token'] = 'tok';

    $bin = [];
    foreach ($binRows as $doID => $r) {
        $bin[$doID] = [
            'doID' => $doID,
            'doObjectID' => $r[0],
            'doName' => $r[1],
            'doSnapshot' => json_encode(
                [
                    'row' => [
                        'pxeID' => (string)$r[0],
                        'pxeName' => $r[1],
                        'pxeParentID' => null,
                        'pxeDefault' => '0'
                    ],
                    'scopes' => [],
                    'password' => null
                ]
            )
        ];
    }
    // The live menu: item 20 holds the name "Taken".
    $menu = [20 => ['pxeID' => 20, 'pxeName' => 'Taken']];
    $db->responder = function ($sql, $p) use (&$bin, &$menu, $db) {
        $p = (array)$p;
        $flat = preg_replace('/\s+/', ' ', trim($sql));
        $db->error = false;
        $db->errorCode = false;
        if (0 === strpos($flat, 'SELECT `doObjectID`,`doName`,`doSnapshot` FROM')
            || 0 === strpos($flat, 'SELECT `doObjectID`,`doSnapshot` FROM')
            || 0 === strpos($flat, 'SELECT `doObjectID`,`doName` FROM')
        ) {
            $r = $bin[(int)$p[':id']] ?? null;
            return null === $r ? [] : [$r];
        }
        if (0 === strpos($flat, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeName`')) {
            foreach ($menu as $r) {
                if ($r['pxeName'] === $p[':name']) {
                    return [['pxeID' => $r['pxeID']]];
                }
            }
            return [];
        }
        if (0 === strpos($flat, 'SELECT `pxeID` FROM `pxeMenu` WHERE `pxeID` = :id')) {
            return isset($menu[(int)$p[':id']])
                ? [['pxeID' => (int)$p[':id']]]
                : [];
        }
        if (0 === strpos($flat, 'INSERT INTO `pxeMenu` (')) {
            preg_match('/^INSERT INTO `pxeMenu` \((.*?)\) VALUES/', $flat, $m);
            $cols = array_map(function ($c) {
                return trim($c, '`');
            }, explode(',', $m[1]));
            $row = [];
            foreach ($cols as $n => $col) {
                $row[$col] = $p[':p' . $n];
            }
            $menu[(int)$row['pxeID']] = $row;
            return [];
        }
        if (0 === strpos($flat, 'DELETE FROM `deletedObjects`')) {
            if ((int)$p[':id'] === (int)($_GET['refuse'] ?? 0)) {
                $db->error = 'the test refuses this delete';
                $db->errorCode = 1205;
                return false;
            }
            unset($bin[(int)$p[':id']]);
            return [];
        }
        // The permission check reads one flat row.
        if (0 === strpos($flat, 'SELECT `doType` FROM `deletedObjects`')) {
            return ['doType' => 'image'];
        }
        return null;
    };
    register_shutdown_function(function () use (&$bin, &$menu) {
        // A leading newline: the handler's JSON body has none.
        echo "\nRESULT code=" . http_response_code()
            . ' bin=' . implode(',', array_keys($bin))
            . ' menu=' . implode(',', array_keys($menu)) . "\n";
    });
    $shared = ['sharedpurge' => 'recyclebinpurge', 'sharedrestore' => 'recyclebinrestore'];
    if (isset($shared[$_GET['do'] ?? ''])) {
        $sub = $shared[$_GET['do']];
        echo 'permission=' . \FOG\Auth\Authorization::resolvePagePermission('recyclebin', $sub) . ' ';
        $page = (new \ReflectionClass(\FOG\Pages\RecycleBinManagement::class))
            ->newInstanceWithoutConstructor();
        $page->{$sub . 'Post'}();
        exit;
    }
    $page = (new \ReflectionClass(\FOG\Pages\IpxeManagement::class))
        ->newInstanceWithoutConstructor();
    if ('purge' === ($_GET['do'] ?? '')) {
        $page->recentlydeletedpurgePost();
    }
    $page->recentlydeletedrestorePost();
    exit;
}

/**
 * The php-cgi binary, or false when there is not one.
 *
 * @return string|false
 */
function rdCgiBinary()
{
    $found = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    return ('' !== $found && is_executable($found)) ? $found : false;
}

/**
 * Runs one endpoint in a child with a POST body.
 *
 * @param string $action purge, restore, sharedpurge or sharedrestore
 * @param string $body   the form-encoded body
 * @param int    $refuse the doID whose delete the database refuses, 0 for none
 *
 * @return string the child's whole output, or a failure note
 */
function rdChild($action, $body, $refuse = 0)
{
    $bin = rdCgiBinary();
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'child=1&do=' . $action . '&refuse=' . (int)$refuse,
        'HTTP_X_CSRF_TOKEN' => 'tok',
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'rde-err-');
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return 'SPAWN FAILED';
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    if (false === strpos($out, 'RESULT code=')) {
        return 'NO MARKER: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err));
    }
    return trim(str_replace("\n", ' | ', $out));
}

FogTestHarness::boot('recently-deleted-endpoints');
FogTestHarness::fakeDb();
$t = new FogChecks();

if (false === rdCgiBinary()) {
    // run-all.sh prints "ok" for any exit 0, so a skip in CI would read as a
    // pass. CI must have php-cgi; only a local box without it may skip.
    if (false !== getenv('GITHUB_ACTIONS')) {
        fwrite(STDERR, "FAIL: no php-cgi binary in CI; the endpoints cannot be driven\n");
        exit(1);
    }
    $t->skip("no php-cgi binary; the endpoints cannot be driven");
}

// Purge: an id that is not in the bin did nothing, so it is a 400.
$out = rdChild('purge', 'remitems[]=99');
$t->check("purge of an id not in the bin answers 400 (got: $out)", false !== strpos($out, 'RESULT code=400'));
$t->check("purge of an id not in the bin says nothing was deleted (got: $out)", false !== strpos($out, 'Nothing was deleted'));
$t->check("purge of an id not in the bin leaves the bin alone (got: $out)", false !== strpos($out, 'bin=1,2,3'));

// Purge: a real snapshot is removed and the answer is a 200.
$out = rdChild('purge', 'remitems[]=1');
$t->check("purge of a real snapshot answers 200 (got: $out)", false !== strpos($out, 'RESULT code=200'));
$t->check("purge of a real snapshot removes it (got: $out)", false !== strpos($out, 'bin=2,3 '));

// Purge: a delete that the database refuses is a server error, not an item
// that was already gone (#4501).
$out = rdChild('purge', 'remitems[]=1', 1);
$t->check("purge that the database refuses answers 500 (got: $out)", false !== strpos($out, 'RESULT code=500'));
$t->check("purge that the database refuses does not say the item is gone (got: $out)", false === strpos($out, 'already be gone')
    && false !== strpos($out, 'could not delete 1 item(s)'));
$t->check("purge that the database refuses keeps the item (got: $out)", false !== strpos($out, 'bin=1,2,3'));
// One deleted, one refused: a warning that counts both.
$out = rdChild('purge', 'remitems[]=1&remitems[]=3', 3);
$t->check("purge with one success and one failure answers 200 (got: $out)", false !== strpos($out, 'RESULT code=200'));
$t->check("purge with one success and one failure removes only the first (got: $out)", false !== strpos($out, 'bin=2,3 '));
$t->check("purge with one success and one failure warns about the other (got: $out)", false !== strpos($out, '"warning"')
    && false !== strpos($out, '1 item(s) deleted permanently.')
    && false !== strpos($out, 'could not delete 1 item(s)'));

// Restore: every item refused (name clash) is a 400.
$out = rdChild('restore', 'remitems[]=2');
$t->check("restore where every item is refused answers 400 (got: $out)", false !== strpos($out, 'RESULT code=400'));
$t->check("restore where every item is refused keeps the snapshot (got: $out)", false !== strpos($out, 'bin=1,2,3'));

// Restore: one restored, one refused is a 200 with a warning.
$out = rdChild('restore', 'remitems[]=1&remitems[]=2');
$t->check("restore with one success and one refusal answers 200 (got: $out)", false !== strpos($out, 'RESULT code=200'));
$t->check("restore with one success and one refusal carries a warning (got: $out)", false !== strpos($out, 'warning'));
$t->check("restore with one success and one refusal brings the row back (got: $out)", false !== strpos($out, 'menu=20,31'));

// Restore: all succeed is a 200 with no warning.
$out = rdChild('restore', 'remitems[]=1&remitems[]=3');
$t->check("restore where all succeed answers 200 (got: $out)", false !== strpos($out, 'RESULT code=200'));
$t->check("restore where all succeed carries no warning (got: $out)", false === strpos($out, 'warning'));
$t->check("restore where all succeed brings both rows back (got: $out)", false !== strpos($out, 'menu=20,31,33'));

// The shared page: one ID in a post, or nothing happens.
foreach (['sharedpurge' => 'image.delete', 'sharedrestore' => 'image.create'] as $action => $permission) {
    $out = rdChild($action, 'remitems[]=1&remitems[]=3');
    $t->check("$action with two IDs answers 400 (got: $out)", false !== strpos($out, 'RESULT code=400')
        && false !== strpos($out, 'Select one deleted item.'));
    $t->check("$action with two IDs changes nothing (got: $out)", false !== strpos($out, 'bin=1,2,3 menu=20'));
    $t->check("$action with two IDs needs a permission that no role can hold (got: $out)", false !== strpos($out, 'permission=unmapped.recyclebin '));
    $out = rdChild($action, 'remitems[]=1');
    $t->check("$action with one ID needs the permission of its type (got: $out)", false !== strpos($out, "permission=$permission "));
    $t->check("$action with one ID passes the check of the count (got: $out)", false === strpos($out, 'Select one deleted item.'));
}

$t->finish();
