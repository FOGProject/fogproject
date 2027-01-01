<?php
/**
 * The script history of the editor, through its real handlers (#2322 phase 2).
 *
 * The handlers of PostDownloadManagement read filter_input() and end in
 * exit, so each request runs in its own php-cgi child (the method of
 * tests/api-bad-request-statuses.test.php): a real GET or POST, the real CSRF
 * check, the real handler, the real StorageScripts rule (requireGroup), the
 * real StorageScriptRevisionManager, the real Audit::record(). Only the outside
 * world is replaced:
 *
 *   - the SFTP object is an in-memory file map;
 *   - the database is the harness fake with an in-memory revision table
 *     (tests/lib/revision-store.php) and the sync path rows of the picker test;
 *   - StorageScripts::sourceNode() returns a fixed node. It is the one method
 *     replaced, in a copy of the shipped source loaded before the autoloader
 *     can; it needs the node lookup (Route::listem) of a live database.
 *
 * What it pins: every save, create and delete records a revision; the first
 * save of an unrecorded script records the file as it was; the newest 50 are
 * kept; a refused write records nothing; history reads and restores follow
 * the group rule (a version of group A through group B is 403, a refused
 * group is 403, an unknown id is 404); a restore writes the stored content
 * with the posted hash (409 on a stale one) and records a restore row; a
 * purge deletes only what it names, writes its audit row first, is refused
 * when that row cannot be written, and keeps content out of the row.
 *
 * Usage: php tests/postdownload-history-endpoints.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/assoc-where.php';
require_once __DIR__ . '/lib/revision-store.php';

/**
 * The script store of the child, a temp folder. The map keys are the old
 * share paths the cases use; this maps each to a file of group 2's set
 * (group 2 is the primary of the sync path, so it is the group that is
 * written).
 */
class PdhStore
{
    const MAP = [
        '/srv/ftp/postdownloadscripts/' => 'postdownload',
        '/srv/ftp/dev/postinitscripts/' => 'postinit',
    ];

    /**
     * Writes the map into a fresh store, with the group folders of 1 to 4.
     *
     * @param string $root  The store.
     * @param array  $files path => content
     *
     * @return void
     */
    public static function load($root, array $files)
    {
        foreach ([1, 2, 3, 4] as $g) {
            foreach (['postinit', 'postdownload'] as $tree) {
                mkdir($root . '/' . $g . '/' . $tree, 0777, true);
            }
        }
        foreach ($files as $path => $content) {
            foreach (self::MAP as $prefix => $tree) {
                if (0 === strpos($path, $prefix)) {
                    $dest = $root . '/2/' . $tree . '/' . substr($path, strlen($prefix));
                    @mkdir(dirname($dest), 0777, true);
                    file_put_contents($dest, $content);
                }
            }
        }
    }

    /**
     * Reads group 2's set back as a map, and removes the store.
     *
     * @param string $root The store.
     *
     * @return array path => content
     */
    public static function dump($root)
    {
        $out = [];
        foreach (self::MAP as $prefix => $tree) {
            $base = $root . '/2/' . $tree;
            if (!is_dir($base)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $out[$prefix . substr($f->getPathname(), strlen($base) + 1)]
                        = (string)file_get_contents($f->getPathname());
                }
            }
        }
        return $out;
    }

    /**
     * Removes a folder tree.
     *
     * @param string $p The folder.
     *
     * @return void
     */
    public static function rm($p)
    {
        if (is_link($p) || is_file($p)) {
            @unlink($p);
            return;
        }
        if (!is_dir($p)) {
            return;
        }
        foreach (scandir($p) ?: [] as $n) {
            if ('.' !== $n && '..' !== $n) {
                self::rm($p . '/' . $n);
            }
        }
        @rmdir($p);
    }
}

/**
 * The child: one request, then the end state to a file.
 *
 * @return void
 */
function pdhChild()
{
    $state = json_decode((string)file_get_contents((string)getenv('PDH_STATE')), true);
    $outFile = (string)getenv('PDH_OUT');
    FogTestHarness::boot('pdh-child');
    $db = FogTestHarness::fakeDb();

    // The real StorageScripts and FosScriptStore, over a temp store.
    $root = (string)getenv('PDH_ROOT');
    FOG\Util\FosScriptStore::useRoot($root);
    PdhStore::load($root, $state['files']);

    $store = new RevisionStore();
    $store->rows = $state['rows'];
    $store->nextId = $state['nextId'];
    $store->failInsert = !empty($state['failInsert']);
    $auditParams = [];
    $assoc = [
        ['id' => 1, 'path' => 7, 'group' => 3, 'primary' => 0],
        ['id' => 2, 'path' => 7, 'group' => 2, 'primary' => 1],
    ];
    $sqlLog = [];
    $store->install(
        $db,
        function ($sql, $params) use ($assoc, $state, &$auditParams, &$sqlLog) {
            if (!empty($state['unread']) && false !== strpos($sql, $state['unread'])) {
                // As PDODB answers for a failed read.
                FOG\Db\PDODB::$failedQueries++;
                return [];
            }
            if (false !== strpos($sql, 'syncPathGroupAssoc')) {
                if (0 !== strpos($sql, 'SELECT')) {
                    return null;
                }
                preg_match('/^SELECT\s+(.*?)\s+FROM/', $sql, $c);
                $out = [];
                foreach ($assoc as $row) {
                    if (!AssocWhere::matches($row, $sql, $params)) {
                        continue;
                    }
                    $one = [];
                    foreach (AssocWhere::COLS as $col => $k) {
                        if (false !== strpos($c[1], "`$col`")) {
                            $one[$col] = $row[$k];
                        }
                    }
                    $out[] = $one;
                }
                return $out;
            }
            if (false !== strpos($sql, '`syncPaths`')) {
                $paths = [7 => 'postdownloadscripts', 8 => 'dev/postinitscripts'];
                $row = function ($id) use ($paths) {
                    return [
                        'spID' => $id, 'spName' => 'item ' . $id,
                        'spPath' => $paths[$id], 'spIsEnabled' => 1,
                        'spToReplicate' => 1, 'spDeleteOnTarget' => 0,
                        'spCreatedTime' => '2026-12-02 00:00:00', 'spCreatedBy' => '',
                    ];
                };
                if (preg_match('/WHERE `spID`/', $sql)) {
                    $id = (int)reset($params);
                    return isset($paths[$id]) ? $row($id) : null;
                }
                $id = (int)array_search((string)reset($params), $paths, true);
                return $id ? [['spID' => $id]] : [];
            }
            if (false !== strpos($sql, '`nfsGroups`')) {
                if (preg_match('/WHERE `ngID`/', $sql)) {
                    $id = (int)reset($params);
                    return ($id >= 1 && $id <= 4)
                        ? ['ngID' => $id, 'ngName' => 'group ' . $id, 'ngDesc' => '', 'ngTrustedCIDRs' => '']
                        : null;
                }
                return [['ngID' => 1], ['ngID' => 2], ['ngID' => 3], ['ngID' => 4]];
            }
            if (false !== strpos($sql, '`auditLog`')) {
                $sqlLog[] = 'AUDIT';
                if (0 === strpos($sql, 'INSERT')) {
                    $auditParams[] = $params;
                }
            }
            return null;
        }
    );
    if (!empty($state['unreadHistory'])) {
        $answer = $db->responder;
        $db->responder = function ($sql, $params) use ($answer) {
            if (1 === preg_match('/^SELECT .* FROM `storageScriptRevisions`/s', $sql)) {
                // As PDODB answers for a failed read.
                FOG\Db\PDODB::$failedQueries++;
                return [];
            }
            return $answer($sql, $params);
        };
    }
    // The revision statements are logged by the fake in $db->log, in order.
    $db->nextInsertId = empty($state['failAudit']) ? 1 : 0;

    $admin = (new FOG\Items\User())->set('id', 1)->set('name', 'alice');
    foreach (['FOGBase', 'Authorization'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [1 => $state['perms'] ?? ['*']]
    );
    $_SESSION = [FOG\Auth\CSRF::SESSION_KEY => 'tok'];

    register_shutdown_function(function () use ($outFile, $root, $store, $db, &$auditParams) {
        $files = PdhStore::dump($root);
        PdhStore::rm($root);
        file_put_contents(
            $outFile,
            json_encode(
                [
                    'status' => http_response_code(),
                    'files' => $files,
                    'rows' => $store->rows,
                    'log' => array_map(function ($s) {
                        return substr((string)$s, 0, 90);
                    }, $db->log),
                    'audit' => $auditParams,
                ]
            )
        );
    });
    if (!empty($state['gate'])) {
        // The gate writes the audit header that the handler then marks.
        FOG\Auth\Authorization::requirePagePermission('postdownload', 'save');
    }
    $page = new FOG\Pages\PostDownloadManagement();
    $page->{(string)getenv('PDH_SUB')}();
}

if (false !== getenv('PDH_STATE') && '' !== (string)getenv('PDH_STATE')) {
    pdhChild();
    exit(0);
}

/**
 * Runs one request in a php-cgi child.
 *
 * @param string $method GET or POST
 * @param string $sub    the method of the page to call
 * @param array  $params the request values
 * @param array  $state  files, rows, nextId, failInsert, failAudit, gate,
 *                       unread (a table that cannot be read), unreadHistory
 *                       (no read of the revisions works)
 * @param bool   $csrf   send the token
 *
 * @return array status, body (decoded), files, rows, log, audit
 */
function pdhReq($method, $sub, array $params, array $state, $csrf = true)
{
    $state += ['files' => [], 'rows' => [], 'nextId' => 1];
    $stateFile = tempnam(sys_get_temp_dir(), 'pdh-in-');
    $outFile = tempnam(sys_get_temp_dir(), 'pdh-out-');
    // The child's script store: a fresh folder per request.
    $rootDir = tempnam(sys_get_temp_dir(), 'pdh-store-');
    unlink($rootDir);
    mkdir($rootDir, 0700);
    file_put_contents($stateFile, json_encode($state));
    $query = 'GET' === $method ? http_build_query($params) : '';
    $body = 'POST' === $method ? http_build_query($params) : '';
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $method,
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => $query,
        'PDH_STATE' => $stateFile,
        'PDH_OUT' => $outFile,
        'PDH_ROOT' => $rootDir,
        'PDH_SUB' => $sub,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    if ($csrf) {
        $env['HTTP_X_CSRF_TOKEN'] = 'tok';
    }
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'pdh-err-');
    $proc = proc_open(
        array_merge([trim((string)shell_exec('command -v php-cgi')), '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $stderr = (string)file_get_contents($errFile);
    @unlink($errFile);
    $end = json_decode((string)file_get_contents($outFile), true);
    @unlink($stateFile);
    @unlink($outFile);
    PdhStore::rm($rootDir);
    // php-cgi puts headers first; the body starts at the first '{'.
    $pos = strpos($stdout, '{');
    $json = false === $pos ? null : json_decode(substr($stdout, $pos), true);
    if (!is_array($end)) {
        return [
            'status' => 0, 'body' => $json, 'files' => [], 'rows' => [],
            'log' => [], 'audit' => [],
            'raw' => trim($stdout . ' ' . $stderr),
        ];
    }
    return ['body' => $json, 'raw' => trim($stdout)] + $end;
}

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the endpoint cases did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('pdh-parent');
$t = new FogChecks();

$dir = '/srv/ftp/postdownloadscripts';
$H = function ($c) {
    return hash('sha256', $c);
};
$row = function ($id, $name, $group, $action, $content, $root = 'postdownload') use ($H) {
    return [
        'ssrID' => $id, 'ssrRoot' => $root, 'ssrName' => $name,
        'ssrStorageGroupID' => $group, 'ssrAction' => $action,
        'ssrHash' => 'delete' === $action ? '' : $H($content),
        'ssrContent' => $content, 'ssrCreatedBy' => 'bob',
        'ssrCreatedTime' => '2026-12-01 10:00:0' . ($id % 10),
    ];
};
// The rows a child process left, read through the store's own filter.
$of = function ($res, $name, $group, $root = 'postdownload') {
    $store = new RevisionStore();
    $store->rows = $res['rows'];
    return $store->of($root, $name, $group);
};

// ---------------------------------------------------------------------------
// Recording.
// ---------------------------------------------------------------------------
$old = "#!/bin/bash\necho old\n";
$files = [$dir . '/a.sh' => $old, $dir . '/fog.postdownload' => "#!/bin/bash\n"];

// The group rule could not be read (#4530): no save, not even to a group that
// the rule allows.
$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => $H($old), 'content' => "echo new\n"], ['files' => $files, 'unread' => 'syncPathGroupAssoc']);
$t->check(
    'a save is 503 with an error, and writes nothing, when the group rule could not be read',
    503 === $res['status'] && !empty($res['body']['error'])
        && $old === ($res['files'][$dir . '/a.sh'] ?? null) && [] === $res['rows']
);

$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => $H($old), 'content' => "echo new\r\n"], ['files' => $files]);
$rows = $of($res, 'a.sh', 2);
$t->check('save answers 202 (' . ($res['raw'] ?? '') . ')', 202 === $res['status']);
$t->check(
    'the first save of a script with no history records the baseline, then the save',
    2 === count($rows) && 'baseline' === $rows[0]['ssrAction'] && 'save' === $rows[1]['ssrAction']
        && $old === $rows[0]['ssrContent'] && $H($old) === $rows[0]['ssrHash']
);
$t->check(
    'the save row holds the content as stored (line ends normalized), its hash, the user and the group',
    "echo new\n" === $rows[1]['ssrContent'] && $H("echo new\n") === $rows[1]['ssrHash']
        && 'alice' === $rows[1]['ssrCreatedBy'] && 2 === (int)$rows[1]['ssrStorageGroupID']
        && "echo new\n" === $res['files'][$dir . '/a.sh']
);

$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => $H($old), 'content' => "echo two\n"], ['files' => $files, 'rows' => [$row(1, 'a.sh', 2, 'save', $old)], 'nextId' => 2]);
$rows = $of($res, 'a.sh', 2);
$t->check(
    'a save of a script that has history records one row and no baseline',
    2 === count($rows) && 'save' === $rows[1]['ssrAction'] && 'save' === $rows[0]['ssrAction']
);

$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => str_repeat('0', 64), 'content' => "x\n"], ['files' => $files]);
$t->check(
    'a stale hash is refused with 409 and records nothing, not even a baseline',
    409 === $res['status'] && [] === $res['rows'] && $old === $res['files'][$dir . '/a.sh']
);
$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '3', 'hash' => $H($old), 'content' => "x\n"], ['files' => $files]);
$t->check(
    'a refused group is 403 and records nothing',
    403 === $res['status'] && [] === $res['rows'] && $old === $res['files'][$dir . '/a.sh']
);
$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => $H($old), 'content' => "echo kept\n"], ['files' => $files, 'failInsert' => true]);
$t->check(
    'a revision that cannot be stored does not turn a written save into an error',
    202 === $res['status'] && "echo kept\n" === $res['files'][$dir . '/a.sh']
);
// read() refuses a file one byte over the limit; write() compares its hash
// and saves over it, so the version before the save is in no history.
$big = str_repeat('#', FOG\Util\StorageScripts::MAX_BYTES + 1);
$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => $H($big), 'content' => "echo small\n"], ['files' => [$dir . '/a.sh' => $big], 'gate' => true]);
$rows = $of($res, 'a.sh', 2);
$t->check(
    'a save whose baseline could not be read is written, with the save row only',
    202 === $res['status'] && "echo small\n" === $res['files'][$dir . '/a.sh']
        && 1 === count($rows) && 'save' === $rows[0]['ssrAction']
);
$t->check(
    'and its audit row says that the history was not recorded',
    false !== strpos((string)json_encode($res['audit']), 'history not recorded')
);
$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => $H($old), 'content' => "echo new\n"], ['files' => $files, 'gate' => true]);
$auditText = (string)json_encode($res['audit']);
$t->check(
    'the audit row of a save with its baseline names the save and has no such note',
    202 === $res['status'] && false !== strpos($auditText, 'a.sh: sha256')
        && false === strpos($auditText, 'history not recorded')
);

// The newest 50 stay.
$many = [];
for ($i = 1; $i <= 50; $i++) {
    $many[] = $row($i, 'a.sh', 2, 'save', "v$i\n");
}
$res = pdhReq('POST', 'savePost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => $H($old), 'content' => "v51\n"], ['files' => $files, 'rows' => $many, 'nextId' => 51]);
$rows = $of($res, 'a.sh', 2);
$t->check(
    'a save over 50 revisions keeps 50: the oldest goes and the new one is the newest',
    50 === count($rows) && "v2\n" === $rows[0]['ssrContent'] && "v51\n" === $rows[49]['ssrContent']
);

$res = pdhReq('POST', 'newscriptPost', ['root' => 'postdownload', 'name' => 'n.sh', 'group' => '2'], ['files' => $files]);
$rows = $of($res, 'n.sh', 2);
$t->check(
    'create records a create row with the shell header',
    202 === $res['status'] && 1 === count($rows) && 'create' === $rows[0]['ssrAction']
        && "#!/bin/bash\n" === $rows[0]['ssrContent']
);

$res = pdhReq('POST', 'removescriptPost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'hash' => $H($old)], ['files' => $files]);
$rows = $of($res, 'a.sh', 2);
$t->check(
    'delete records a delete row with no content and no hash, and removes the file',
    202 === $res['status'] && 1 === count($rows) && 'delete' === $rows[0]['ssrAction']
        && '' === $rows[0]['ssrContent'] && '' === $rows[0]['ssrHash']
        && !isset($res['files'][$dir . '/a.sh'])
);

// ---------------------------------------------------------------------------
// gethistory and getrevision.
// ---------------------------------------------------------------------------
$hist = [
    $row(1, 'a.sh', 2, 'save', "one\n"),
    $row(2, 'a.sh', 2, 'save', "two\n"),
    $row(3, 'a.sh', 4, 'save', "other group\n"),
    $row(4, 'b.sh', 2, 'save', "other name\n"),
    $row(5, 'a.sh', 2, 'save', "inint\n", 'postinit'),
    $row(6, 'a.sh', 3, 'save', "refused group\n"),
];
$res = pdhReq('GET', 'gethistory', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2'], ['rows' => $hist, 'nextId' => 7]);
$list = $res['body']['revisions'] ?? [];
$t->check(
    'gethistory lists only that script in that group, newest first, with a 12-character hash and no content',
    200 === $res['status'] && [2, 1] === array_column($list, 'id')
        && 12 === strlen($list[0]['hash']) && !isset($list[0]['content'])
        && 'bob' === $list[0]['user'] && 'save' === $list[0]['action']
);
$res = pdhReq('GET', 'gethistory', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '3'], ['rows' => $hist]);
$t->check('gethistory of a refused group is 403 and lists nothing', 403 === $res['status'] && !isset($res['body']['revisions']));
$res = pdhReq('GET', 'gethistory', ['root' => 'postdownload', 'name' => '../x', 'group' => '2'], ['rows' => $hist]);
$t->check('gethistory with a bad name is 400', 400 === $res['status']);

$res = pdhReq('GET', 'getrevision', ['id' => '2', 'group' => '2'], ['rows' => $hist]);
$t->check(
    'getrevision answers the content, hash, root, name, action and user',
    200 === $res['status'] && "two\n" === $res['body']['content']
        && $H("two\n") === $res['body']['hash'] && 'postdownload' === $res['body']['root']
        && 'a.sh' === $res['body']['name'] && 'save' === $res['body']['action']
);
$res = pdhReq('GET', 'getrevision', ['id' => '3', 'group' => '2'], ['rows' => $hist]);
$t->check('a version of group 4 requested as group 2 is 403, with no content', 403 === $res['status'] && !isset($res['body']['content']));
$res = pdhReq('GET', 'getrevision', ['id' => '6', 'group' => '3'], ['rows' => $hist]);
$t->check('a version of a group the rule refuses is 403 even when asked for by its own group', 403 === $res['status'] && !isset($res['body']['content']));
$res = pdhReq('GET', 'getrevision', ['id' => '999', 'group' => '2'], ['rows' => $hist]);
$t->check('an unknown id is 404', 404 === $res['status']);
$res = pdhReq('GET', 'getrevision', ['id' => 'x', 'group' => '2'], ['rows' => $hist]);
$t->check('a malformed id is 400', 400 === $res['status']);

// ---------------------------------------------------------------------------
// restorescript.
// ---------------------------------------------------------------------------
$cur = "current\n";
$rfiles = [$dir . '/a.sh' => $cur];
$rrows = [
    $row(1, 'a.sh', 2, 'save', "one\n"),
    $row(2, 'a.sh', 2, 'delete', ''),
    $row(3, 'a.sh', 4, 'save', "other group\n"),
];
$res = pdhReq('POST', 'restorescriptPost', ['id' => '1', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $rrows, 'nextId' => 4]);
$rows = $of($res, 'a.sh', 2);
$t->check(
    'restore writes the stored content, answers 202 with the new hash, and records a restore row',
    202 === $res['status'] && "one\n" === $res['files'][$dir . '/a.sh']
        && $H("one\n") === $res['body']['hash']
        && 3 === count($rows) && 'restore' === end($rows)['ssrAction']
        && "one\n" === end($rows)['ssrContent'] && 'alice' === end($rows)['ssrCreatedBy']
);
$wide = "#!/bin/bash\n# \xF0\x9F\x98\x80 4-byte character\n";
$wrows = [$row(1, 'a.sh', 2, 'save', $wide)];
$res = pdhReq('POST', 'restorescriptPost', ['id' => '1', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $wrows, 'nextId' => 2]);
$t->check(
    'a version with a 4-byte character restores whole, with a matching hash',
    202 === $res['status'] && $wide === $res['files'][$dir . '/a.sh'] && $H($wide) === $res['body']['hash']
);
// A baseline keeps the file's own bytes, CRLF line ends included. write()
// stores the normalized (LF) text, so the restore row must hold that same
// text: its hash is the hash of what was written, and a restore row whose
// content does not match its hash is refused as damaged on the next restore.
$crlf = "#!/bin/bash\r\necho one\r\n";
$crows = [$row(1, 'a.sh', 2, 'baseline', $crlf)];
$res = pdhReq('POST', 'restorescriptPost', ['id' => '1', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $crows, 'nextId' => 2]);
$crRows = $of($res, 'a.sh', 2);
$crLast = end($crRows);
$t->check(
    'a CRLF baseline restores, and the restore row content matches its own hash',
    202 === $res['status'] && 'restore' === $crLast['ssrAction']
        && $crLast['ssrHash'] === $res['body']['hash']
        && $H($crLast['ssrContent']) === $crLast['ssrHash']
);
$res = pdhReq('POST', 'restorescriptPost', ['id' => '2', 'group' => '2', 'hash' => $res['body']['hash'] ?? ''], ['files' => $res['files'], 'rows' => $res['rows'], 'nextId' => 3]);
$t->check(
    'the restore row of a CRLF baseline can itself be restored',
    202 === $res['status']
);
$res = pdhReq('POST', 'restorescriptPost', ['id' => '1', 'group' => '2', 'hash' => str_repeat('0', 64)], ['files' => $rfiles, 'rows' => $rrows, 'nextId' => 4]);
$t->check(
    'a stale hash is 409, the file is unchanged and no revision is recorded',
    409 === $res['status'] && $cur === $res['files'][$dir . '/a.sh'] && 3 === count($res['rows'])
);
$res = pdhReq('POST', 'restorescriptPost', ['id' => '2', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $rrows, 'nextId' => 4]);
$t->check(
    'a delete version is 400, nothing is written',
    400 === $res['status'] && $cur === $res['files'][$dir . '/a.sh'] && 3 === count($res['rows'])
);
$res = pdhReq('POST', 'restorescriptPost', ['id' => '3', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $rrows, 'nextId' => 4]);
$t->check(
    'a version of another group is 403, nothing is written',
    403 === $res['status'] && $cur === $res['files'][$dir . '/a.sh'] && 3 === count($res['rows'])
);
$res = pdhReq('POST', 'restorescriptPost', ['id' => '1', 'group' => '3', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $rrows, 'nextId' => 4]);
$t->check('a refused group is 403, nothing is written', 403 === $res['status'] && $cur === $res['files'][$dir . '/a.sh']);
$res = pdhReq('POST', 'restorescriptPost', ['id' => '99', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $rrows, 'nextId' => 4]);
$t->check('an unknown id is 404', 404 === $res['status']);
$damaged = $rrows;
$damaged[0]['ssrContent'] = "one\n# cut";
$res = pdhReq('POST', 'restorescriptPost', ['id' => '1', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $damaged, 'nextId' => 4]);
$t->check(
    'a stored copy that no longer matches its hash is 400 and is never written',
    400 === $res['status'] && $cur === $res['files'][$dir . '/a.sh']
);
$res = pdhReq('POST', 'restorescriptPost', ['id' => '1', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $rrows, 'nextId' => 4], false);
$t->check(
    'a restore without the CSRF token is 403 and writes nothing',
    403 === $res['status'] && $cur === $res['files'][$dir . '/a.sh']
);
$res = pdhReq('GET', 'restorescript', ['id' => '1', 'group' => '2', 'hash' => $H($cur)], ['files' => $rfiles, 'rows' => $rrows, 'nextId' => 4]);
$t->check('restorescript by GET is 405', 405 === $res['status'] && $cur === $res['files'][$dir . '/a.sh']);

// ---------------------------------------------------------------------------
// purgehistory.
// ---------------------------------------------------------------------------
$secret = 'API_TOKEN=hunter2-never-in-the-audit';
$prows = [
    $row(1, 'a.sh', 2, 'save', "one\n$secret\n"),
    $row(2, 'a.sh', 2, 'save', "two\n"),
    $row(3, 'a.sh', 4, 'save', "other group\n"),
    $row(4, 'b.sh', 2, 'save', "other name\n"),
    $row(5, 'a.sh', 3, 'save', "refused group\n"),
];
$ids = function ($res) {
    return array_map('intval', array_column($res['rows'], 'ssrID'));
};

$res = pdhReq('POST', 'purgehistoryPost', ['id' => '1', 'group' => '2'], ['rows' => $prows, 'nextId' => 6]);
$t->check(
    'purge of one version deletes only that row',
    202 === $res['status'] && [2, 3, 4, 5] === $ids($res) && 1 === $res['body']['count']
);
$auditText = json_encode($res['audit']);
$t->check(
    'the audit row names the revision id and its short hash and carries no content',
    1 === count($res['audit'])
        && false !== strpos($auditText, '1:' . substr(hash('sha256', "one\n$secret\n"), 0, 12))
        && false === strpos($auditText, 'hunter2') && false === strpos($auditText, 'one\\n')
);
$at = array_search('AUDIT', array_map(function ($s) {
    return false !== strpos($s, 'auditLog') ? 'AUDIT' : '';
}, $res['log']), true);
$del = null;
foreach ($res['log'] as $i => $s) {
    if (0 === strpos($s, 'DELETE FROM `storageScriptRevisions`')) {
        $del = $i;
    }
}
$t->check(
    'the audit row is written before the delete runs',
    false !== $at && null !== $del && $at < $del
);

$res = pdhReq('POST', 'purgehistoryPost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2', 'all' => '1'], ['rows' => $prows, 'nextId' => 6]);
$t->check(
    'purge all deletes every version of that script in that group, and nothing else',
    202 === $res['status'] && [3, 4, 5] === $ids($res) && 2 === $res['body']['count']
);
$res = pdhReq('POST', 'purgehistoryPost', ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '3', 'all' => '1'], ['rows' => $prows, 'nextId' => 6]);
$t->check('purge all in a refused group is 403 and deletes nothing', 403 === $res['status'] && 5 === count($res['rows']));
$res = pdhReq('POST', 'purgehistoryPost', ['id' => '3', 'group' => '2'], ['rows' => $prows, 'nextId' => 6]);
$t->check('purge of a version through another group is 403 and deletes nothing', 403 === $res['status'] && 5 === count($res['rows']));
$res = pdhReq('POST', 'purgehistoryPost', ['id' => '5', 'group' => '3'], ['rows' => $prows, 'nextId' => 6]);
$t->check('purge of a version in a refused group is 403 and deletes nothing', 403 === $res['status'] && 5 === count($res['rows']));
$res = pdhReq('POST', 'purgehistoryPost', ['id' => '99', 'group' => '2'], ['rows' => $prows, 'nextId' => 6]);
$t->check('purge of an unknown id is 404 and deletes nothing', 404 === $res['status'] && 5 === count($res['rows']));
$res = pdhReq('POST', 'purgehistoryPost', ['group' => '2'], ['rows' => $prows, 'nextId' => 6]);
$t->check('purge naming neither a version nor all is 400 and deletes nothing', 400 === $res['status'] && 5 === count($res['rows']));
$res = pdhReq('POST', 'purgehistoryPost', ['id' => '1', 'group' => '2'], ['rows' => $prows, 'nextId' => 6, 'failAudit' => true]);
$t->check(
    'when the audit row cannot be written nothing is deleted and the answer is an error',
    400 === $res['status'] && 5 === count($res['rows'])
);
$res = pdhReq('POST', 'purgehistoryPost', ['id' => '1', 'group' => '2'], ['rows' => $prows, 'nextId' => 6], false);
$t->check('purge without the CSRF token is 403 and deletes nothing', 403 === $res['status'] && 5 === count($res['rows']));
$res = pdhReq('GET', 'purgehistory', ['id' => '1', 'group' => '2'], ['rows' => $prows, 'nextId' => 6]);
$t->check('purgehistory by GET is 405 and deletes nothing', 405 === $res['status'] && 5 === count($res['rows']));

// ---------------------------------------------------------------------------
// A failed read of the history is 503. "No history" would tell an admin that
// a stored secret is gone.
// ---------------------------------------------------------------------------
$script = ['root' => 'postdownload', 'name' => 'a.sh', 'group' => '2'];
foreach ([
    'gethistory' => ['GET', $script],
    'getrevision' => ['GET', ['id' => '1', 'group' => '2']],
    'restorescriptPost' => ['POST', ['id' => '1', 'group' => '2', 'hash' => $H($old)]],
    'purgehistoryPost' => ['POST', $script + ['all' => '1']],
    'savePost' => ['POST', $script + ['hash' => $H($old), 'content' => "echo new\n"]],
] as $sub => [$method, $params]) {
    $res = pdhReq(
        $method,
        $sub,
        $params,
        ['files' => $files, 'rows' => $prows, 'nextId' => 6, 'unreadHistory' => true]
    );
    $t->check(
        "$sub is 503 with an error, and changes nothing, when the history could not be read",
        503 === $res['status'] && !empty($res['body']['error']) && !isset($res['body']['revisions'])
            && $prows === $res['rows'] && $old === ($res['files'][$dir . '/a.sh'] ?? null)
    );
}

// ---------------------------------------------------------------------------
// The page: the History card for every viewer, the write buttons for edit only.
// ---------------------------------------------------------------------------
$res = pdhReq('GET', 'index', [], ['files' => $files, 'perms' => ['*']]);
$html = $res['raw'];
$t->check(
    'the editor page has a History button (disabled until a script opens) and a hidden History card',
    false !== strpos($html, 'postdownload-history-open') && false !== strpos($html, 'disabled>History')
        && 1 === preg_match('/class="card postdownload-history d-none/', $html)
);
$t->check(
    'an editor gets Restore this version, Delete this version and Delete all history',
    false !== strpos($html, 'postdownload-restore') && false !== strpos($html, 'postdownload-purge-one')
        && false !== strpos($html, 'postdownload-purge-all')
);
$t->check(
    'Restore is the primary button on the right, the delete buttons are danger on the left, Close is outline on the left',
    1 === preg_match('/btn btn-primary float-end postdownload-restore/', $html)
        && 1 === preg_match('/btn btn-danger float-start postdownload-purge-one/', $html)
        && 1 === preg_match('/btn btn-danger float-start postdownload-purge-all/', $html)
        && 1 === preg_match('/btn btn-outline-secondary float-start postdownload-history-close/', $html)
);
$res = pdhReq('GET', 'index', [], ['files' => $files, 'perms' => ['postdownload.view']]);
$html = $res['raw'];
$t->check(
    'a viewer gets the History button and card and none of the restore or delete buttons',
    false !== strpos($html, 'postdownload-history-open')
        && false !== strpos($html, 'postdownload-history d-none')
        && false === strpos($html, 'postdownload-restore')
        && false === strpos($html, 'postdownload-purge-one')
        && false === strpos($html, 'postdownload-purge-all')
        && false === strpos($html, 'postdownload-save')
);

$t->finish();
