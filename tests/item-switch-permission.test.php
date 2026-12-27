<?php
/**
 * Who may use the buttons Enable, Disable, Replicate on and Replicate off, and
 * which page draws them (#3843).
 *
 * THE RISK. The request changes many items at once. The permission comes from
 * the naming rule, Authorization::_subToAction(), and not from an entry in
 * SUB_OVERRIDES, so a change of the rule could open it. And a page that has
 * only itemswitchPost() and no itemswitch() answers with its own list.
 *
 * WHAT THIS PINS.
 *  - a POST of itemswitch needs image.edit, snapin.edit or syncpath.edit, and
 *    those three pages are the only ones that have the sub;
 *  - through the real FOGPageManager::render() and the real permission and
 *    CSRF gates, in a php-cgi child per case: view alone, and the edit right
 *    of another page, are 403; no token and a wrong token are 403; a GET is
 *    405; one item out of scope refuses the whole request. None of them
 *    writes;
 *  - the image list and the snapin list draw the four buttons, off, after
 *    Delete selected, for a user whose post is accepted. The storage sync list
 *    draws them for its own items too (#3844), and it has no Delete selected;
 *  - Disable and Replicate off carry the question, the other two do not.
 *
 * tests/item-switch-db.test.php holds what the request does.
 *
 * DB-free. The dispatch cases need php-cgi.
 *
 * Usage: php tests/item-switch-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * Child: one request through the real dispatch.
 *
 * @param array $case node, sub, method, perms, hidden (an ID out of scope)
 *
 * @return void
 */
function ispChild(array $case)
{
    $isPost = 'POST' === $case['method'];
    FogTestHarness::boot('item-switch-permission-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $case['method']);
    FogTestHarness::setStatic('FOGBase', 'post', $isPost);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $user = (new User())->set('id', 3)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $case['perms']]);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) use ($case) {
            if ($case['hidden'] === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
    $GLOBALS['node'] = $case['node'];
    $GLOBALS['sub'] = $case['sub'];
    unset($GLOBALS['id'], $GLOBALS['groupid']);
    session_save_path(sys_get_temp_dir());
    @session_start();
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'isp-token';
    ob_start();
    register_shutdown_function(static function () use ($db) {
        $out = (string)ob_get_clean();
        $writes = preg_grep(
            '/^\s*(INSERT INTO|UPDATE|DELETE|REPLACE INTO)\b.*`(images|snapins|syncPaths)`/is',
            array_merge($db->log, $db->pdo->log)
        );
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 300),
            'writes' => count($writes)
        ]) . "\n";
        session_destroy();
    });
    (new \FOG\Base\FOGPageManager())->render();
}

if (isset($_GET['case'])) {
    ispChild((array)json_decode((string)base64_decode((string)$_GET['case']), true));
    exit(0);
}

/**
 * Runs one request under php-cgi.
 *
 * @param string $node   the page
 * @param array  $perms  the permissions of the user
 * @param string $body   the body of the POST
 * @param string $method GET or POST
 * @param string $sub    the sub
 * @param int    $hidden an ID that is out of scope, or 0
 *
 * @return array code, body, writes
 */
function ispRun($node, array $perms, $body, $method = 'POST', $sub = 'itemswitch', $hidden = 0)
{
    $case = compact('node', 'sub', 'method', 'perms', 'hidden');
    $raw = 'GET' === $method ? '' : $body;
    $pipes = [];
    $errFile = tempnam(sys_get_temp_dir(), 'isp-err-');
    $process = proc_open(
        array_merge(['php-cgi', '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => $method,
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => (string)strlen($raw),
            'QUERY_STRING' => 'case=' . rawurlencode(base64_encode((string)json_encode($case))),
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ]
    );
    if (!is_resource($process)) {
        @unlink($errFile);
        return ['code' => 0, 'body' => 'SPAWN FAILED', 'writes' => -1];
    }
    fwrite($pipes[0], $raw);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    if (preg_match('/^MARKER (.*)$/m', $out, $m)) {
        return (array)json_decode($m[1], true);
    }
    return ['code' => 0, 'body' => 'NO MARKER: ' . $out . ' ' . $err, 'writes' => -1];
}

FogTestHarness::boot('item-switch-permission');
FogTestHarness::fakeDb();
$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 8 => 'Multi-Cast']);
// The create form logs that no storage node answers.
ini_set('error_log', '/dev/null');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';
$nodes = ['image', 'snapin', 'syncpath'];

// --- the permission ------------------------------------------------------------
foreach ($nodes as $page) {
    foreach (['itemswitch', 'itemSwitch', 'itemswitchPost'] as $sub) {
        $t->check(
            "a POST of $sub on $page needs $page.edit",
            "$page.edit" === Authorization::resolvePagePermission($page, $sub, true)
        );
    }
}
$pages = [];
foreach (glob($web . '/src/Pages/*.php') ?: [] as $file) {
    $class = 'FOG\\Pages\\' . basename($file, '.php');
    if (class_exists($class) && method_exists($class, 'itemswitch')) {
        $pages[] = basename($file, '.php') . (method_exists($class, 'itemswitchPost') ? '' : ' without a post');
    }
}
$t->check(
    'only the three pages have the sub: ' . implode(', ', $pages),
    ['ImageManagement', 'SnapinManagement', 'SyncPathManagement'] === $pages
);

// --- the buttons of the lists -----------------------------------------------------
$draw = static function ($class, $page, array $perms) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $page;
    $GLOBALS['sub'] = 'list';
    unset($GLOBALS['id']);
    $class = 'FOG\\Pages\\' . $class;
    return (new $class())->process();
};
$both = 'No new copy starts. A copy that runs now can continue to its end. The files on the storage nodes stay.';
$deploy = ' FOG refuses a deploy of a disabled image.';
foreach (['image' => 'ImageManagement', 'snapin' => 'SnapinManagement'] as $page => $class) {
    foreach (
        [
            'view' => [["$page.view"], 0],
            'view and delete' => [["$page.view", "$page.delete"], 0],
            'view, and edit of the storage sync' => [["$page.view", 'syncpath.edit'], 0],
            'view and edit' => [["$page.view", "$page.edit"], 4],
            // Not full access: the create form of a snapin needs a storage node.
            'view, edit and delete' => [["$page.view", "$page.edit", "$page.delete"], 4]
        ] as $who => list($perms, $count)
    ) {
        $html = $draw($class, $page, $perms);
        $t->check("$page list, $who: $count buttons", $count === substr_count($html, 'item-switch'));
    }
    // Two split buttons. The items of a menu are links, which have no off
    // state, so the arrow that opens the menu is off as well.
    $split = '<div class="btn-group float-start">'
        . '<button type="button" class="btn btn-secondary item-switch" id="itemswitch-%1$s-1"[^>]* disabled>%2$s<\/button>'
        . '<button type="button" class="btn btn-secondary dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown" data-bs-reference="parent" disabled>'
        . '<span class="visually-hidden">Toggle Dropdown<\/span><\/button><ul class="dropdown-menu" role="menu">'
        . '<li><a class="dropdown-item item-switch" href="#" id="itemswitch-%1$s-0"[^>]*>%3$s<\/a><\/li><\/ul><\/div>';
    $t->check(
        "$page list: Enable with Disable in its menu, then Replicate on with Replicate off, all off until a row is selected",
        1 === preg_match(
            '/' . sprintf($split, 'isEnabled', 'Enable', 'Disable')
            . sprintf($split, 'toReplicate', 'Replicate on', 'Replicate off') . '/',
            $html
        )
    );
    preg_match_all('/<(?:button|a) [^>]*id="itemswitch-[^>]*>[^<]*/', $html, $found);
    $t->check(
        "$page list: after Delete selected",
        0 < strpos($html, 'id="deleteSelected"') && strpos($html, 'id="deleteSelected"') < strpos($html, 'itemswitch-')
    );
    $buttons = [];
    foreach ($found[0] as $button) {
        preg_match('/data-field="(\w+)" data-value="(\d)"(?: data-confirm="([^"]*)")?.*>(.*)$/', $button, $m);
        $buttons[$m[4] ?? '?'] = [$m[1] ?? '', $m[2] ?? '', $m[3] ?? ''];
    }
    $t->check(
        "$page list: what each button sends and asks: " . json_encode($buttons),
        [
            'Enable' => ['isEnabled', '1', ''],
            'Disable' => ['isEnabled', '0', $both . ('image' === $page ? $deploy : '')],
            'Replicate on' => ['toReplicate', '1', ''],
            'Replicate off' => ['toReplicate', '0', $both]
        ] === $buttons
    );
}
$t->check('syncpath list, view: 0 buttons', false === strpos($draw('SyncPathManagement', 'syncpath', ['syncpath.view']), 'item-switch'));
$html = $draw('SyncPathManagement', 'syncpath', ['*']);
$t->check(
    'syncpath list, full access: 4 buttons for its own page, and no Delete selected',
    4 === substr_count($html, 'item-switch') && 4 === substr_count($html, ' data-node="syncpath"')
    && false === strpos($html, 'deleteSelected')
);

// The Replicate column, after Enabled. The snapin list counts its columns by
// number, so the header and the script must agree.
$columns = static function ($class) {
    $class = 'FOG\\Pages\\' . $class;
    $page = new $class();
    return [$page->headerData, array_column($page->attributes, 'data-col'), count($page->attributes)];
};
$GLOBALS['sub'] = 'list';
unset($GLOBALS['id']);
foreach (['image' => 'ImageManagement', 'snapin' => 'SnapinManagement'] as $page => $class) {
    $GLOBALS['node'] = $page;
    list($headers, $keys, $count) = $columns($class);
    $at = array_search('Enabled', $headers, true);
    $t->check("$class: Replicate is after Enabled", 'Replicate' === ($headers[(int)$at + 1] ?? ''));
    $t->check("$class: each header has its attributes", count($headers) === $count);
    if ('image' === $page) {
        $t->check("$class: the column has its key", 'toReplicate' === ($keys[(int)$at + 1] ?? ''));
        continue;
    }
    $js = (string)file_get_contents("$web/management/js/fog/snapin/fog.snapin.list.js");
    preg_match_all("/\{data: '(\w+)'\}/", $js, $m);
    $t->check(
        "$class: the script has one column for each header, in that order",
        ['mainlink', 'protected', 'isEnabled', 'toReplicate', 'packtype'] === $m[1] && count($headers) === count($m[1])
    );
    preg_match_all('/targets: (\d)/', $js, $m);
    $t->check("$class: each column has its own render", ['0', '1', '2', '3', '4'] === $m[1]);
}

// --- through the dispatch ------------------------------------------------------------
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the item switch dispatch cases did not run');
    echo "SKIP: no php-cgi binary; the dispatch cases cannot be driven\n";
    $t->finish();
    exit(0);
}
$fields = 'items%5B%5D=7&items%5B%5D=9&field=isEnabled&value=0';
$token = '_csrf=isp-token&';
$is = static function ($what, array $got, $code) use ($t) {
    $t->check("$what: $code, and nothing is written (" . json_encode($got) . ')', $code === ($got['code'] ?? 0) && 0 === ($got['writes'] ?? -1));
};
foreach ($nodes as $page) {
    $edit = ["$page.view", "$page.edit"];
    // The control: it passes every gate, and the database has no such item.
    $got = ispRun($page, $edit, $token . $fields);
    $is("$page, view and edit", $got, 400);
    $t->check(
        "$page, view and edit: the request reaches the items",
        false !== strpos((string)($got['body'] ?? ''), 'Not changed: ID 7. It no longer exists.')
    );
    $is("$page, view alone", ispRun($page, ["$page.view"], $token . $fields), 403);
    $is("$page, view alone, the handler by its name", ispRun($page, ["$page.view"], $token . $fields, 'POST', 'itemswitchPost'), 403);
    $others = [];
    foreach (array_diff($nodes, [$page]) as $other) {
        $others[] = "$other.edit";
    }
    $is("$page, the edit right of the other pages", ispRun($page, array_merge(["$page.view"], $others), $token . $fields), 403);
    $is("$page, no token", ispRun($page, $edit, $fields), 403);
    $is("$page, a wrong token", ispRun($page, $edit, '_csrf=other&' . $fields), 403);
    $is("$page, a GET", ispRun($page, $edit, '', 'GET'), 405);
    $is("$page, a GET of the handler", ispRun($page, $edit, '', 'GET', 'itemswitchPost'), 405);
    $got = ispRun($page, $edit, $token . $fields, 'POST', 'itemswitch', 9);
    $is("$page, one item out of scope", $got, 403);
    $t->check("$page, one item out of scope: no item is named", false === strpos((string)($got['body'] ?? ''), 'ID 7'));
}

$t->finish();
