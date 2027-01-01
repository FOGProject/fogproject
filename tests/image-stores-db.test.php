<?php
/**
 * The image stores as a user sees them, and their names (#4248, ADR 0076).
 *
 * THE RISK. Two storage nodes can lead to one store, and a user can be kept from
 * one of them. Then nothing may tell that user that the other node is there: not
 * the automatic name, not the list, not an error and not the HTML. And a client
 * that sends back what it read must not store the automatic name, which can hold
 * a node that another user cannot see.
 *
 * The requests run in php-cgi children, through the real router and sign-in. The
 * page and ImageStores run in this process, on the same database. It checks:
 *  1. who sees which store, folder and name, in the API and on the page;
 *  2. one 404 for a hidden store, an unused one and one that is not there;
 *  3. a rename: trimmed, one audit row, nothing for the same name, '' clears;
 *  4. each text and each minimum that is refused, with no change, and the
 *     minimum of free space on the page and in the API;
 *  5. the automatic name that comes back is not stored;
 *  6. who may read and who may rename;
 *  7. that the ID in the folder is in no answer, no HTML and no document;
 *  8. a name with HTML in it is text on the page;
 *  9. the three OpenAPI documents, and the routes of v2.
 *
 * A store that loses its last folder during a rename is in
 * image-stores-race-db.test.php. The script of the page is in
 * server-list-tables.test.sh, and the menu in about-split-sidebar-visibility.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-stores-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/** A plugin that hides the storage nodes of $GLOBALS['isdHidden'] (ISD_HIDDEN in a child). */
function apiRouteRigHook()
{
    $GLOBALS['isdHidden'] = (string)getenv('ISD_HIDDEN');
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
        if ('storagenode' === $arguments['node'] && in_array((string)$arguments['id'], explode(',', $GLOBALS['isdHidden']), true)) {
            $arguments['allowed'] = false;
        }
    });
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image stores DB: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the image store routes were not tested');
    echo "SKIP image stores DB: no php-cgi binary\n";
    exit(0);
}

// rawRequestParam() reads filter_input(), which the CLI answers with null.
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Pages\ImageStoreManagement;
use FOG\Router\OpenAPI;
use FOG\Router\V2OpenAPI;
use FOG\Util\ImageStores;

// A GET of sub=rename. The answer ends the process, so it has one of its own.
if ('--get-rename' === ($argv[1] ?? '')) {
    FogTestHarness::boot('image-stores-db');
    efdBind(efdConnect($argv[2]), $argv[2]);
    FogTestHarness::markVerdict();
    (new ImageStoreManagement())->rename();
    exit(0);
}

$pdo = efdBoot('image_stores');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
$is = static function (string $label, $want, $got) use ($t): void {
    $t->check($label . ($want === $got ? '' : ': got ' . json_encode($got) . ', want ' . json_encode($want)), $want === $got);
};
$pdo->exec('DELETE FROM users');
wsafeSeed($pdo);
apiRouteRigHook();
FogTestHarness::setStatic('FOGPage', 'showhtml', true);

/** What no user may see: the ID in the folder, and when FOG found the store. */
const SECRETS = ['5ec7e7', '2001-02-03'];
const BOTH = 5;
const ONLY_71 = 6;
const UNUSED = 7;
const DISABLED = 8;
const MISSING = 999;
const VIEW = 'storagenode.view';
const EDIT = 'storagenode.edit';

/** Node 71 is the one that is hidden. Nodes 71 and 72 lead to store 5. */
$reset = static function () use ($pdo): void {
    foreach (['nfsGroupMembers', 'storageNodePaths', 'imageStores', 'imageStorePlaces', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $node = $pdo->prepare('INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsEnabled, ngmRootPath, ngmFTPPath,'
        . " ngmSnapinPath, ngmSSLPath, ngmHostname, ngmUser, ngmPass) VALUES (?, ?, 1, ?, '/x', '/x', '/x', '/x', '192.0.2.1', 'u', 'p')");
    foreach ([[71, 'node1', '1'], [72, 'node2', '1'], [73, 'node3', '0']] as $row) {
        $node->execute($row);
    }
    $store = $pdo->prepare("INSERT INTO imageStores (istID, istName, istStoreID, istCreatedTime) VALUES (?, '', ?, '2001-02-03 04:05:06')");
    foreach ([BOTH, ONLY_71, UNUSED, DISABLED] as $id) {
        $store->execute([$id, '5ec7e7' . str_repeat((string)$id, 26)]);
    }
    $place = $pdo->prepare('INSERT INTO imageStorePlaces (ispID, ispNodeID, ispPath, ispPathDigest, ispStoreID, ispCheckedTime, ispAttachedStoreID)'
        . " VALUES (?, ?, ?, ?, ?, '2001-02-03 04:05:06', ?)");
    foreach ([
        [1, 72, '/mnt/nas/images', BOTH], [2, 71, '/images', BOTH], [3, 71, '/alone', ONLY_71],
        [4, 73, '/old', DISABLED], [5, 72, '/not/attached', null]
    ] as list($id, $nodeID, $path, $storeID)) {
        $place->execute([$id, $nodeID, $path, hash('sha256', $path), '5ec7e7' . str_repeat('f', 26), $storeID]);
    }
};
/** Everything that a rename could change. */
$all = static function () use ($pdo): array {
    return [
        $pdo->query('SELECT * FROM imageStores ORDER BY istID')->fetchAll(\PDO::FETCH_NUM),
        $pdo->query('SELECT * FROM imageStorePlaces ORDER BY ispID')->fetchAll(\PDO::FETCH_NUM),
        $pdo->query("SELECT alText FROM auditLog WHERE alType LIKE 'imagestore%'")->fetchAll(\PDO::FETCH_COLUMN)
    ];
};
$nameOf = static function (int $id) use ($pdo): string {
    return (string)$pdo->query("SELECT istName FROM imageStores WHERE istID = $id")->fetchColumn();
};
$audits = static function () use ($pdo): array {
    return $pdo->query(
        "SELECT CONCAT_WS('|', alSubjectType, alSubjectID, alSubjectLabel, alPermission, alOutcome, alText) FROM auditLog"
        . " WHERE alType = 'imagestore.renamed' ORDER BY alID"
    )->fetchAll(\PDO::FETCH_COLUMN);
};

/** All that the user got, to look for a secret in it. */
$seen = [];
/**
 * A request as a user with these permissions: [status, body].
 *
 * @param mixed $body A text is sent as it is.
 */
$ask = static function (string $method, string $path, $body = null, array $perms = [VIEW, EDIT], string $hidden = '', string $api = '') use ($database, &$seen): array {
    $raw = null === $body ? '' : (is_string($body) ? $body : (string)json_encode($body));
    $r = wsafeRequest(__FILE__, $database, $method, "/fog$api/imagestore$path", $raw, [
        'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'SNAP_PERMS' => implode(',', $perms), 'ISD_HIDDEN' => $hidden
    ], false);
    $seen["$method $api$path hidden=$hidden"] = str_replace('\\/', '/', $r['body']);
    $answer = (array)json_decode($r['body'], true);
    // It has the ID of the request.
    unset($answer['instance']);
    return [$r['status'], $answer];
};
/** Signs in a user in this process. */
$signIn = static function (array $perms = [VIEW, EDIT], string $hidden = ''): void {
    $GLOBALS['isdHidden'] = $hidden;
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(1));
    }
};
$newPage = static function (): ImageStoreManagement {
    return new class extends ImageStoreManagement {
        use EfdPageStub;
    };
};
/** The HTML of the page. */
$html = static function (array $perms = [VIEW, EDIT], string $hidden = '') use ($newPage, $signIn, &$seen): string {
    $signIn($perms, $hidden);
    efdRequest('imagestores', '', []);
    $GLOBALS['sub'] = 'list';
    ob_start();
    try {
        $newPage()->index();
    } finally {
        $html = (string)ob_get_clean();
    }
    return $seen['page hidden=' . $hidden] = $html;
};
/** A post of the page: [status, body]. */
$post = static function (string $method, array $fields, array $perms = [VIEW, EDIT], string $hidden = '') use ($newPage, $signIn, &$seen): array {
    $signIn($perms, $hidden);
    efdRequest('imagestores', '', $fields);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    ob_start();
    try {
        $newPage()->$method();
    } catch (EfdSent $sent) {
        $seen["post $method hidden=$hidden"] = (string)json_encode($sent->body, JSON_UNESCAPED_SLASHES);
        return [(int)$sent->status, $sent->body];
    } finally {
        ob_end_clean();
    }
    return [0, []];
};
/** The code of the refusal of a call, or 0. */
$refusal = static function (callable $call): int {
    try {
        $call();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$folder = static function (int $nodeID, string $node, string $path, bool $isEnabled = true): array {
    return ['nodeID' => $nodeID, 'nodeName' => $node, 'nodeEnabled' => $isEnabled, 'path' => $path];
};
$first = $folder(71, 'node1', '/images');
$second = $folder(72, 'node2', '/mnt/nas/images');
$whole = ['id' => BOTH, 'name' => 'node1: /images', 'named' => false, 'minFree' => 0, 'folders' => [$first, $second]];
$part = ['id' => BOTH, 'name' => 'node2: /mnt/nas/images', 'named' => false, 'minFree' => 0, 'folders' => [$second]];
$alone = ['id' => ONLY_71, 'name' => 'node1: /alone', 'named' => false, 'minFree' => 0, 'folders' => [$folder(71, 'node1', '/alone')]];
$old = ['id' => DISABLED, 'name' => 'node3: /old', 'named' => false, 'minFree' => 0, 'folders' => [$folder(73, 'node3', '/old', false)]];

// ==== 1. Who sees what.
$reset();
foreach (['', '/api/v1'] as $api) {
    $is("GET $api/imagestore: the stores by name, each with its folders", [200, ['stores' => [$alone, $whole, $old]]], $ask('GET', '', null, [VIEW], '', $api));
    $is("GET $api/imagestore without node 71: its store is not there, and the other has one folder", [200, ['stores' => [$part, $old]]], $ask('GET', '', null, [VIEW], '71', $api));
    $is("GET $api/imagestore/5", [200, $whole], $ask('GET', '/5', null, [VIEW], '', $api));
    $is("GET $api/imagestore/5 without node 71", [200, $part], $ask('GET', '/5', null, [VIEW], '71', $api));
}
$is('a user with full access sees the same', [200, ['stores' => [$alone, $whole, $old]]], $ask('GET', '', null, ['*']));
$is('with no store in sight the list is empty', [200, ['stores' => []]], $ask('GET', '', null, [VIEW], '71,72,73'));

$page = $html();
foreach (['node1: /images', 'node2</a> /mnt/nas/images', 'sub=edit&id=71', 'node3</a> <span class="badge text-bg-secondary">Disabled</span> /old', 'node1: /alone'] as $text) {
    $t->check("the page has: $text", false !== strpos($page, $text));
}
$is('one row for each store', 3, substr_count($page, '<tr data-id='));
$page = $html([VIEW, EDIT], '71');
$t->check('without node 71 the page has the other name', false !== strpos($page, 'node2: /mnt/nas/images') && 2 === substr_count($page, '<tr data-id='));
$t->check('with no store the page says so, and has no list', false !== strpos($html([VIEW], '71,72,73'), 'FOG has not found an image store yet.')
    && false === strpos($html([VIEW], '71,72,73'), '<table'));

// Two folders of one node, and two nodes: by node name, then path, then record.
$pdo->exec("INSERT INTO imageStorePlaces (ispID, ispNodeID, ispPath, ispPathDigest, ispStoreID, ispCheckedTime, ispAttachedStoreID) VALUES"
    . " (9, 71, '/a', 'a', '', NOW(), 5), (10, 0, '/orphan', 'b', '', NOW(), 5), (11, 4040, '/gone', 'c', '', NOW(), 5)");
$is('the folders are in the order of node and path, with none of a node that is gone', ['/a', '/images', '/mnt/nas/images'],
    array_column($ask('GET', '/5')[1]['folders'] ?? [], 'path'));

// ==== 2. One 404 for the three.
$reset();
$before = $all();
$missing = $ask('GET', '/' . MISSING);
$is('a store that is not there: 404, with its code', [404, 'image_store.not_found'], [$missing[0], $missing[1]['code'] ?? '']);
foreach (['', '/api/v1'] as $api) {
    foreach (['hidden' => ONLY_71, 'unused' => UNUSED, 'missing' => MISSING] as $label => $id) {
        $is("GET $api, a store that is $label", $missing, $ask('GET', "/$id", null, [VIEW, EDIT], '71', $api));
        $is("PATCH $api, a store that is $label", $missing, $ask('PATCH', "/$id", ['name' => 'x'], [VIEW, EDIT], '71', $api));
    }
}
foreach ([ONLY_71, UNUSED, MISSING] as $id) {
    $is("the page, store $id", [404, ['error' => 'This image store was not found.', 'title' => 'Image Store Update Fail']],
        $post('renamePost', ['id' => (string)$id, 'name' => 'x'], [VIEW, EDIT], '71'));
}
$is('and nothing changed', $before, $all());

// ==== 3. A rename.
$reset();
$places = $all()[1];
$named = array_replace($whole, ['name' => 'Main NAS', 'named' => true]);
$is('PATCH: the answer has the trimmed name', [200, $named], $ask('PATCH', '/5', ['name' => "  Main NAS \n"]));
$is('and it is stored', 'Main NAS', $nameOf(BOTH));
$is('and read back', [200, $named], $ask('GET', '/5'));
$is('another user reads it too, with only their folder', [200, array_replace($part, ['name' => 'Main NAS', 'named' => true])], $ask('GET', '/5', null, [VIEW], '71'));
$row = 'storagenode|71|node1|storagenode.edit|allowed|image store 5: name "" -> "Main NAS"';
$is('one audit row, about the first node that the user sees', [$row], $audits());
$is('the same name again', [200, $named], $ask('PATCH', '/5', ['name' => 'Main NAS ']));
$is('writes no audit row', [$row], $audits());
$is('PATCH on v1, by a user who cannot see node 71', [200, array_replace($part, ['name' => 'Büro "1"', 'named' => true])],
    $ask('PATCH', '/5', ['name' => 'Büro "1"'], [VIEW, EDIT], '71', '/api/v1'));
$is('its audit row is about a node that this user sees', 'storagenode|72|node2|storagenode.edit|allowed|image store 5: name "Main NAS" -> "Büro "1""', $audits()[1] ?? '');
$is('an empty name brings the automatic one back', [200, $whole], $ask('PATCH', '/5', ['name' => '  ']));
$is('with an audit row', [3, ''], [count($audits()), $nameOf(BOTH)]);
$is('two stores can have one name', [200, 200], [$ask('PATCH', '/5', ['name' => 'one'])[0], $ask('PATCH', '/6', ['name' => 'one'])[0]]);
$is('a rename changes no folder', $places, $all()[1]);
$long = str_repeat('ü', 250);
$is('250 characters fit', [200, $long], [$ask('PATCH', '/5', ['name' => $long])[0], $nameOf(BOTH)]);

$reset();
[$status, $body] = $post('renamePost', ['id' => '5', 'name' => ' Main NAS ']);
$is('the page: a rename', [202, 'Main NAS', 1, 'The image store is saved.'], [$status, $nameOf(BOTH), count($audits()), $body['msg'] ?? '']);
$t->check('its answer has the new list, and not the card around it', 0 === strpos($body['list'] ?? '', '<table') && false !== strpos($body['list'], '>Main NAS</td>')
    && false !== strpos($body['list'], 'id="imagestore-rename"') && false !== strpos($html(), $body['list']));
$t->check('a dialog starts with the name that a person set', false !== strpos($body['list'] ?? '', 'data-id="5" data-name="Main NAS" data-automatic="node1: /images"'));
$t->check('and with none for an automatic name', false !== strpos($body['list'] ?? '', 'data-id="6" data-name="" data-automatic="node1: /alone"'));

// ==== 4. Each text that is refused, for a store and for one that is not there.
$reset();
$ask('PATCH', '/5', ['name' => 'kept']);
$before = $all();
$texts = ['251 characters' => str_repeat('a', 251), 'a line break' => "a\nb", 'a tab' => "a\tb", 'DEL' => "a\x7Fb", 'an emoji' => "a \u{1F600}"];
$bodies = array_map(static function (string $text): array {
    return ['name' => $text];
}, $texts) + [
    'no name' => '{}', 'a number' => ['name' => 5], 'null' => ['name' => null], 'a list' => ['name' => ['x']],
    'an unknown key' => ['name' => 'x', 'id' => 5], 'only an unknown key' => ['label' => 'x'],
    'a minimum below 0' => ['minFree' => -1], 'a part of a byte' => ['minFree' => 1.5], 'a minimum as a text' => ['minFree' => '5'],
    'no minimum as null' => ['name' => 'x', 'minFree' => null], 'a good name with a bad minimum' => ['name' => 'x', 'minFree' => -1]
];
foreach ($bodies as $label => $body) {
    $answers = [];
    foreach ([BOTH, MISSING] as $id) {
        $answers[] = $ask('PATCH', "/$id", $body);
    }
    $is("$label: 400", [400, 'image_store.invalid'], [$answers[0][0], $answers[0][1]['code'] ?? '']);
    $is("$label: the same for a store that is not there", $answers[0], $answers[1]);
}
// The router itself refuses these.
foreach (['no body' => null, 'a list as the body' => '["x"]', 'invalid UTF-8' => "{\"name\": \"a\xFF\"}"] as $label => $body) {
    $is("$label: 400", [400, 400], [$ask('PATCH', '/5', $body)[0], $ask('PATCH', '/' . MISSING, $body)[0]]);
}
$signIn();
foreach ($texts + ['invalid UTF-8' => "a\xFFb"] as $label => $text) {
    foreach ([BOTH, MISSING] as $id) {
        $is("ImageStores, store $id: $label", 400, $refusal(static function () use ($id, $text) {
            ImageStores::edit($id, ['name' => $text]);
        }));
    }
    $is("the page: $label", 400, $post('renamePost', ['id' => '5', 'name' => $text])[0]);
}
$is('the page: no name and no minimum', 400, $post('renamePost', ['id' => '5'])[0]);
$is('the page: a minimum that is no number', 400, $post('renamePost', ['id' => '5', 'minfree' => 'many', 'unit' => 'GB'])[0]);
$is('and nothing changed', $before, $all());

// ==== 4b. The minimum of free space. Who may set it is in store-minimum-db.
$reset();
$minimums = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT snpMinFree FROM storageNodePaths ORDER BY snpID')->fetchAll(\PDO::FETCH_COLUMN));
};
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpMinFree) VALUES (1, 71, '/images', '/images', 7),"
    . " (2, 72, '/mnt/nas/images', '/mnt/nas/images', 7), (3, 71, '/alone', '/alone', 9)");
$size = 1649267441664;
foreach (['' => $size, '/api/v1' => 8] as $api => $bytes) {
    $is("PATCH $api, the minimum: the answer has it", [200, array_replace($whole, ['minFree' => $bytes])], $ask('PATCH', '/5', ['minFree' => $bytes], [VIEW, EDIT], '', $api));
    $is('each pool of the store has it, and no other one', [$bytes, $bytes, 9], $minimums());
    $is('and it is read back', $bytes, $ask('GET', '/5', null, [VIEW], '', $api)[1]['minFree'] ?? null);
}
$is('with view alone: 403', 403, $ask('PATCH', '/5', ['minFree' => 5], [VIEW])[0]);
$is('a store that the user cannot see: 404', 404, $ask('PATCH', '/6', ['minFree' => 5], [VIEW, EDIT], '71')[0]);
// The same rule for the store and for the pool of the node that the user sees.
foreach (['' => '', '/api/v1' => '/api/v1'] as $api) {
    foreach (['the store' => '/imagestore/5', 'the pool' => '/storagenode/72/pools/2'] as $label => $path) {
        foreach ([5 => 403, 8 => 200] as $bytes => $status) {
            $r = wsafeRequest(__FILE__, $database, 'PATCH', "/fog$api$path", (string)json_encode(['minFree' => $bytes]), [
                'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'SNAP_PERMS' => VIEW . ',' . EDIT, 'ISD_HIDDEN' => '71'
            ], false);
            $seen["PATCH $api$path minimum $bytes hidden=71"] = str_replace('\\/', '/', $r['body']);
            $is("without node 71, $label on '$api': $bytes", [$status, 403 === $status], [$r['status'],
                false !== strpos($r['body'], 'This image store is also used by storage nodes that you cannot see. Ask an administrator')]);
        }
    }
}
$is('a store with no pool: 400, and the name is not changed', [400, ''], [$ask('PATCH', '/8', ['name' => 'x', 'minFree' => 5])[0], $nameOf(DISABLED)]);
$is('and nothing changed', [8, 8, 9], $minimums());
$is('the page: a minimum with its unit', [202, [$size, $size, 9]], [$post('renamePost', ['id' => '5', 'minfree' => '1.5', 'unit' => 'TB'])[0], $minimums()]);
$list = $html();
$t->check('the list has it, with the bytes to sort by', false !== strpos($list, '<td data-order="' . $size . '">1.50 TiB</td>') && false !== strpos($list, '<td data-order="0">None</td>'));
$t->check('the dialog starts with its number and its unit', false !== strpos($list, 'data-automatic="node1: /images" data-minfree="1.5" data-unit="TB"'));
$is('name and minimum at once, and an empty minimum is none', [202, 'Main NAS', [0, 0, 9]], [
    $post('renamePost', ['id' => '5', 'name' => 'Main NAS', 'minfree' => '', 'unit' => 'GB'])[0], $nameOf(BOTH), $minimums()
]);

// ==== 5. The automatic name comes back.
$reset();
$before = $all();
$read = $ask('GET', '/5')[1];
$is('the automatic name that the user read is not stored', [200, $whole], $ask('PATCH', '/5', ['name' => $read['name']]));
$is('the same on the page', 202, $post('renamePost', ['id' => '5', 'name' => $read['name'] . ' '])[0]);
$is('no name, and no audit row', $before, $all());
$is('the user who cannot see node 71 reads the name of node 72', [200, $part], $ask('GET', '/5', null, [VIEW], '71'));
$ask('PATCH', '/5', ['name' => 'Main NAS']);
$is('over a name that a person set, it takes that name away', [200, $whole], $ask('PATCH', '/5', ['name' => $read['name']]));
$is('with an audit row', ['', 'storagenode|71|node1|storagenode.edit|allowed|image store 5: name "Main NAS" -> ""'], [$nameOf(BOTH), $audits()[1] ?? '']);

// ==== 6. Who may.
$reset();
$before = $all();
$rename = ['name' => 'x'];
foreach (['', '/api/v1'] as $api) {
    foreach (['view alone' => [[VIEW], 200, 403], 'edit without view' => [[EDIT], 403, 403], 'another permission' => [['host.view', 'host.edit'], 403, 403]] as $label => list($perms, $read, $write)) {
        $got = [$ask('GET', '', null, $perms, '', $api)[0], $ask('GET', '/5', null, $perms, '', $api)[0], $ask('PATCH', '/5', $rename, $perms, '', $api)[0]];
        $is("$label on '$api': list, read, rename", [$read, $read, $write], $got);
    }
}
foreach (['view alone' => [VIEW], 'edit without view' => [EDIT], 'another permission' => ['host.edit']] as $label => $perms) {
    $is("the page with $label: a rename is refused", 403, $post('renamePost', ['id' => '5', 'name' => 'x'], $perms)[0]);
    // The text and the store are judged after the permission.
    $is("ImageStores with $label", [403, 403], [$refusal(static function () {
        ImageStores::edit(MISSING, ['name' => 'x']);
    }), $refusal(static function () {
        ImageStores::edit(BOTH, ['name' => "a\nb"]);
    })]);
}
$is('without the right to view, ImageStores answers nothing', [403, 403], [$refusal(static function () {
    ImageStores::listing();
}), $refusal(static function () {
    ImageStores::one(BOTH);
})]);
$is('and nothing changed', $before, $all());
$t->check('the page without the right to view shows no store', false === strpos($html(['host.view']), 'node1') && false === strpos($html([EDIT]), 'node1'));
$viewer = $html([VIEW]);
$t->check('the page with view alone has the list, and no button, dialog or data', false !== strpos($viewer, 'node1: /images')
    && false === strpos($viewer, 'imagestore-rename') && false === strpos($viewer, 'data-automatic'));
$is('the gate of the page', [VIEW, VIEW, EDIT, EDIT], [
    Authorization::resolvePagePermission('imagestores', '', false), Authorization::resolvePagePermission('imagestores', 'list', false),
    Authorization::resolvePagePermission('imagestores', 'rename', true), Authorization::resolvePagePermission('imagestores', 'rename', false)
]);
$t->check('a GET of the rename is refused', false !== strpos(
    (string)shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __FILE__, '--get-rename', $database])) . ' 2>/dev/null'),
    'This endpoint accepts POST only.'
));
$is('the right to view is asked before the body', 403, $ask('PATCH', '/5', ['label' => 'x'], [EDIT])[0]);
$is('the gate of each route', [VIEW, VIEW, EDIT], array_map([Authorization::class, 'resolveApiPermission'], ['imagestores', 'imagestore', 'imagestorerename']));

// ==== 7 and 8. HTML in a name, a node and a folder.
$reset();
$evil = '<script>alert("1")</script>\'&';
$is('a name with HTML is stored as it is', [202, $evil], [$post('renamePost', ['id' => '5', 'name' => $evil])[0], $nameOf(BOTH)]);
$pdo->prepare('UPDATE nfsGroupMembers SET ngmMemberName = ? WHERE ngmID = 71')->execute(['n"<b>1</b>']);
$pdo->prepare('UPDATE imageStorePlaces SET ispPath = ? WHERE ispID = 2')->execute(['/i"<i>2</i>']);
$page = $html();
$t->check('and nothing of it is a tag on the page', false === strpos($page, '<script') && false === strpos($page, '<b>1') && false === strpos($page, '<i>2'));
$row = null;
foreach (efdParse($page)->getElementsByTagName('tr') as $tr) {
    $row = '5' === $tr->getAttribute('data-id') ? $tr : $row;
}
$is('the row has the texts', [$evil, $evil, 'n"<b>1</b>: /i"<i>2</i>'], null === $row ? [] : [
    $row->getElementsByTagName('td')->item(0)->textContent, $row->getAttribute('data-name'), $row->getAttribute('data-automatic')
]);

foreach ($seen as $label => $text) {
    foreach (SECRETS as $secret) {
        $t->check("$label: has no $secret", false === strpos($text, $secret));
    }
    if (false !== strpos($label, 'hidden=71') && preg_match('~node1|\b71\b|(?<!nas)/images|/alone~', $text, $found)) {
        $t->check("$label: tells of node 71: $found[0]", false);
    }
}
$is('the answers to look at were there', [true, true, true], array_map(static function (string $label) use ($seen): bool {
    return '' !== ($seen[$label] ?? '');
}, ['GET /5 hidden=71', 'page hidden=71', 'PATCH /api/v1/5 hidden=71']));

// ==== 9. The documents.
foreach (['unversioned' => OpenAPI::document(), 'v1' => OpenAPI::document(true), 'v2' => V2OpenAPI::document()] as $label => $document) {
    $document = (string)json_encode($document, JSON_UNESCAPED_SLASHES);
    $t->check("$label: no ID of a folder", false === stripos($document, 'istStoreID'));
    $is("$label: the paths", 'v2' === $label ? 0 : 2, preg_match_all('~"[^"]*/imagestore(?:/\{id\})?":~', $document));
}
foreach (['', '/5'] as $path) {
    $is("GET /api/v2/imagestore$path: no such route", 404, $ask('GET', $path, null, ['*'], '', '/api/v2')[0]);
}
$t->finish();
