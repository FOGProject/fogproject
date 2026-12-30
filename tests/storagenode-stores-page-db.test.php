<?php
/**
 * The "Image stores" card of the storage node page, and its button "Use as a
 * new image store" (#4177).
 *
 * THE RISK. The button changes which image store FOG expects in a folder. When
 * the record gets the ID of the local folder below a share that is off, a later
 * delete takes that folder for a mounted store and removes files that another
 * node needs. So the record may only get the ID that the page showed, or the one
 * that this click made, and only while the folder still shows it.
 *
 * The REAL page, database, sshd and files (tests/lib/store-pass-rig.php). It
 * checks:
 *  - each state of a store, and which of them have the button;
 *  - the line about a store of another storage group, which says "copy" only when
 *    both folders show the ID at that moment;
 *  - who gets the card, the button and each of the two subs;
 *  - that the list writes nothing;
 *  - the click: the new record, the audit row, a page that is out of date, a
 *    failed write, and a share that comes back or goes at each call of it.
 *
 * Needs FOG_TEST_DSN, sshd and ext-ssh2; skips without them.
 *
 * Usage: php tests/storagenode-stores-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage node stores page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// rawRequestParam() reads filter_input(), which the CLI answers with null.
require_once __DIR__ . '/lib/filter-input-fixture.php';
[
    'pdo' => $pdo, 't' => $t,'disk' => $disk, 'mark' => $mark, 'text' => $text,
    'copied' => $copied, 'addPool' => $addPool, 'setNode' => $setNode, 'reset' => $reset, 'records' => $records,
    'record' => $record, 'copy' => $copy, 'isClean' => $isClean
] = require __DIR__ . '/lib/store-pass-rig.php';

use FOG\Items\User;
use FOG\Pages\StorageNodeManagement;
use FOG\Util\StoreNodes;
use FOG\Util\StorePlaces;
use FOG\Util\StoreStates;

const THIRD = 'cccccccccccccccccccccccccccccccc';
const CHANGED = 'The folder changed since the page loaded. Refresh the list.';
const DISK = 'The disk of this folder changed. Nothing was changed. Refresh the list.';
const NOT_WRITTEN = 'FOG could not write a new ID in this folder, so it keeps the old record. Check that the right disk is mounted, and that the user of the storage node can write in this folder. Then refresh the list.';
const BUTTON = 'id="storagenode-stores-new"';

FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    // The web server of a node: none answers here, and nothing waits for it.
    public function isAvailable($urls, $timeout = 1, $port = -1)
    {
        return [false];
    }
});
$newPage = static function (): StorageNodeManagement {
    return new class extends StorageNodeManagement {
        use EfdPageStub;
    };
};
$signIn = static function (?array $perms = null): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => (array)$perms]);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(null === $perms ? 1 : 2));
    }
};
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
/** Another request: it has no answers and no sessions. */
$request = static function () use ($signIn): void {
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
    StoreNodes::clear();
    StoreIdSsh::forget();
    StoreIdSsh::$refuse = [];
    StoreIdSsh::$onCall = StoreIdSsh::$onProbe = StoreIdSsh::$before = null;
    $signIn();
};
$start = static function () use ($reset, $request, $pdo): void {
    $reset();
    $pdo->exec('DELETE FROM `auditLog`');
    $request();
};
/** Posts to a sub of a node. Returns [status, body]. */
$post = static function (string $sub, array $fields = [], int $id = 3) use ($newPage): array {
    efdRequest('storagenode', '', $fields);
    // The page reads it. So a loop that posts must not use a variable $id.
    $GLOBALS['id'] = $id;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    ob_start();
    try {
        $newPage()->{$sub . 'Post'}();
    } catch (EfdSent $sent) {
        return [(int)$sent->status, $sent->body];
    } finally {
        ob_end_clean();
    }
    return [0, []];
};
/** The rows as listing() gives them: 'color label' and the sentences, and whether there is a button. */
$states = static function (int $id = 3) use ($disk, $request): array {
    $request();
    $rows = [];
    foreach (StoreStates::listing($id) as $row) {
        $rows[str_replace("$disk/", '', $row['folder'])] = [
            "$row[color] $row[label]", str_replace("$disk/", '', implode(' ', $row['texts'])), $row['canRenew']
        ];
    }
    return $rows;
};
$is = static function (string $label, $want, $got) use ($t): void {
    $t->check($label . ($want === $got ? '' : ': got ' . json_encode($got) . ', want ' . json_encode($want)), $want === $got);
};
/** Clicks the button of a folder, with what the page showed. */
$click = static function (string $record, string $live, string $folder = 'apart', int $id = 3) use ($post, $disk): array {
    [$status, $body] = $post('storenew', ['folder' => "$disk/$folder", 'record' => $record, 'live' => $live], $id);
    return [$status, $body['error'] ?? null];
};
$audits = static function () use ($pdo, $disk): array {
    return str_replace("$disk/", '', $pdo->query(
        "SELECT CONCAT_WS('|', `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alOutcome`, `alText`)"
        . " FROM `auditLog` WHERE `alType` = 'storagenode.store.renewed'"
    )->fetchAll(\PDO::FETCH_COLUMN));
};
/** All the ID files: [the ID file, its copy] of a folder. */
$files = static function (string $folder = 'apart') use ($text, $copied): array {
    return [$text($folder), $copied($folder)];
};

// ---- each state, in the order of the list ------------------------------------------------
$start();
$record(3, 'apart', OLD);
$setNode(3, 'ngmIsEnabled', '0');
$is('a node that is disabled', ['apart' => ['secondary Disabled', 'This storage node is disabled. FOG does not check its image stores.', false]], $states());
$is('and FOG asks it nothing', [], StoreIdSsh::$greetings);

$start();
$request();
StoreIdSsh::$refuse = ['10.9.0.3'];
$is('a node that is off', [['secondary', 'Not checked', ['The storage node does not answer, or FOG cannot sign in to it.'], false]], array_map(static function (array $row): array {
    return [$row['color'], $row['label'], $row['texts'], $row['canRenew']];
}, StoreStates::listing(3)));
$start();
chmod("$disk/apart", 0);
$is('a folder that cannot be read', ['apart' => ['secondary Not checked', 'FOG cannot read this folder. Check that the user of the storage node can read it.', false]], $states());
chmod("$disk/apart", 0700);

$no = 'This folder has no .mntcheck file. Check that its disk is mounted. If this is a new disk, run the FOG installer on the node, or make an empty file .mntcheck in this folder. Then refresh.';
foreach (['no .mntcheck and no ID' => null, 'no .mntcheck, but the ID on record' => OLD, 'no .mntcheck, but another ID' => OTHER] as $label => $id) {
    $start();
    $mark('apart', $id);
    unlink("$disk/apart/.mntcheck");
    $record(3, 'apart', OLD);
    $is($label, ['apart' => ['danger No .mntcheck file', $no, false]], $states());
}
$setNode(3, 'ngmIsExternal', '1');
$is('a NAS node runs no installer', 'This folder has no .mntcheck file. Check that its disk is mounted. If this is a new disk, make an empty file .mntcheck in this folder. Then refresh.', $states()['apart'][1]);
$start();
unlink("$disk/apart/.mntcheck");
mkdir("$disk/apart/.mntcheck");
$is('a folder with the name .mntcheck', ['danger No .mntcheck file', $no, false], $states()['apart']);

$start();
$record(3, 'apart', OLD);
mkdir("$disk/apart/.fog-store-id");
$is('a folder with the name .fog-store-id', ['danger No ID', 'FOG cannot write .fog-store-id. Check the rights, and that it is no folder.', false], $states()['apart']);

$start();
$mark('apart', OLD . "\n");
$record(3, 'apart', OLD);
$copy('apart', OLD . "\n");
$is('the ID on record, and its copy', ['success OK', '', false], $states()['apart']);
$noCopy = 'FOG cannot write the second copy of the ID. Without it, FOG cannot write the ID again when the .fog-store-id file is lost. Check that the user of the storage node can write in this folder, and that .fog-store-id.copy is no folder.';
$copy('apart', OTHER . "\n");
$is('the wrong copy', ['warning No second copy', $noCopy, false], $states()['apart']);
unlink("$disk/apart/.fog-store-id.copy");
$is('no copy', ['warning No second copy', $noCopy, false], $states()['apart']);
$is('the list writes no copy', [OLD, null], $files());

$start();
$mark('apart', OTHER . "\n");
$record(3, 'apart', OLD);
$is('another ID than on record', ['warning Another ID', 'This folder had another ID. The share may not be mounted.', true], $states()['apart']);

$lost = 'This folder lost its ID. The share may not be mounted.';
foreach (['no ID file' => null, 'text that is no ID' => "hello\n"] as $label => $id) {
    $start();
    $mark('apart', $id);
    $record(3, 'apart', OLD);
    $is("$label, and an ID on record", ['warning ID lost', $lost, true], $states()['apart']);
}
// Another place on record holds the repair back.
$start();
$copy('nas/images', OLD . "\n");
$record(1, 'nas/images', OLD);
$record(2, 'mount/images', OLD);
$addPool(1, 'nas/images');
$setNode(1, 'ngmGroupID', 2);
$is('with the copy, and another place that shows the same folder', ['warning ID lost', $lost, true], $states(2)['mount/images']);
$request();
StoreIdSsh::$refuse = ['10.9.0.1'];
$says = implode(' ', StoreStates::listing(2)[0]['texts']);
$t->check("another place that is off: its node and what to do: $says", false !== strpos($says, "the image store $disk/nas/images on the storage node node1 had the same ID")
    && false !== strpos($says, 'If the storage node node1 is off, switch it on. If it is gone, delete it in FOG.'));
$request();
StoreIdSsh::$refuse = ['10.9.0.1'];
$signIn(['storagenode.edit']);
$says = implode(' ', StoreStates::listing(2)[0]['texts']);
$t->check("a user who cannot see that node gets no name: $says", false === strpos($says, 'node1') && false !== strpos($says, 'FOG cannot prove'));

$start();
$mark('apart', OLD . "\n");
$is('an ID that is not on record', ['secondary New', 'FOG records its ID in the next pass.', false], $states()['apart']);
$start();
file_put_contents("$disk/apart/.fog-store-id.copy", OLD . "\n");
chmod("$disk/apart/.fog-store-id.copy", 0);
$got = $states()['apart'];
$t->check('a copy that cannot be read: ' . json_encode($got), 'warning No ID' === $got[0] && !$got[2]
    && 0 === strpos($got[1], 'FOG cannot read the .fog-store-id.copy file of the image store apart on the storage node node3.'));
$start();
$copy('apart', OLD . "\n");
$record(1, 'nas', OLD);
$is('a copy with an ID on record', ['warning Copy', 'This looks like a copy of another image store.', true], $states()['apart']);
$copy('apart', OTHER . "\n");
$is('a copy with an ID on no record', ['secondary New', 'FOG gives it an ID in the next pass.', false], $states()['apart']);
$start();
$is('no ID, no record', ['secondary New', 'FOG gives it an ID in the next pass.', false], $states()['apart']);
$is('and no probe file is left', true, $isClean());
chmod("$disk/apart", 0500);
clearstatcache();
$t->check('control: the user of this test cannot write in a folder with the mode 0500, so it is not root', !is_writable("$disk/apart"));
$is('no ID, no record, and no right to write', ['danger No ID', 'FOG cannot write .fog-store-id. Check the rights, and that it is no folder.', false], $states()['apart']);
chmod("$disk/apart", 0700);
// A call that hangs says nothing about the rights.
$said = [];
$at = 0;
do {
    $start();
    $request();
    $calls = 0;
    $hasRun = false;
    StoreIdSsh::$onCall = static function () use ($at, &$calls, &$hasRun): ?string {
        $isNow = $calls++ === $at;
        $hasRun = $hasRun || $isNow;
        return $isNow ? 'hangs' : null;
    };
    $said[] = implode(' ', StoreStates::listing(3)[0]['texts']);
    $at++;
} while ($hasRun && $at < 50);
StoreIdSsh::$onCall = null;
$is("each of $at calls hangs: never that FOG cannot write", [], preg_grep('/cannot write/', $said));
$t->check('and the run with no fault says new', $at > 5 && $at < 50 && 'FOG gives it an ID in the next pass.' === end($said));
$start();
$setNode(1, 'ngmFTPPath', "$disk/nas/dev");
$record(1, 'nas/dev', OLD);
$is('the dev folder of a store', ['secondary Not checked', 'This is the dev folder of another image store, so it has no ID of its own.', false], $states(1)['nas/dev']);
$is('the lists wrote no ID', [null, null], $files('nas'));
$is('and changed no record', ['1 nas/dev' => OLD], $records());

$start();
$addPool(3, 'nas');
$addPool(3, 'apart');
$is('a node with a pool: one row for each folder', ['apart', 'nas'], array_keys($states()));
FogTestHarness::setStatic(StoreStates::class, '_seconds', 0);
$is('no time left: not checked', ['secondary Not checked', 'The other folders took too long, so FOG did not read this one. Refresh the list to read it.', false], $states()['apart']);
$is('and nothing is asked', [], StoreIdSsh::$greetings);
FogTestHarness::setStatic(StoreStates::class, '_seconds', 30);

// ---- the same ID in another storage group ------------------------------------------------
$same = 'The image store mount/images of the storage node node2 in the storage group g2 has the same ID.';
$one = 'Both groups use one folder, and a delete in one removes the images of the other.';
$two = 'It is a copy. To make it a store of its own, delete .fog-store-id and .fog-store-id.copy in this folder. Then refresh the list, select this folder, and click "Use as a new image store".';
$unknown = 'FOG cannot tell whether this is one folder or a copy. Check that both disks are mounted.';
$pair = static function (string $folder) use ($start, $mark, $copy, $record, $setNode, $disk): void {
    $start();
    foreach (array_unique(['nas/images', $folder]) as $store) {
        $mark($store, OLD . "\n");
        $copy($store, OLD . "\n");
    }
    $record(2, 'mount/images', OLD);
    $record(3, $folder, OLD);
    $setNode(3, 'ngmFTPPath', "$disk/$folder");
};
$pair('nas/images');
$is('one folder in two groups: an amber badge and a line below it', ['warning Shared by two groups', "$same $one", false], $states()['nas/images']);
$is('no probe file is left', true, $isClean());
$setNode(2, 'ngmGroupID', 3);
$is('control: in one group the badge is green, with no line', ['success OK', '', false], $states()['nas/images']);
$pair('nas/images');
unlink("$disk/nas/images/.fog-store-id.copy");
$is('one folder in two groups, and a warning of its own: that badge stays', ['warning No second copy', "$noCopy $same $one", false], $states()['nas/images']);
$pair('nas/images');
$setNode(2, 'ngmFTPPath', "$disk/apart");
$is('the other node left the folder, and its record is still there: no line', ['success OK', '', false], $states()['nas/images']);
$pair('apart');
$is('a copy: both show the ID now', ['success OK', "$same $two", false], $states()['apart']);
unlink("$disk/nas/images/.fog-store-id");
$is('the other folder shows no ID now: nobody can tell', "$same $unknown", $states()['apart'][1]);
$pair('apart');
unlink("$disk/apart/.fog-store-id");
$t->check('this folder shows no ID now: nobody can tell', false !== strpos($states()['apart'][1], "$same $unknown"));
$pair('apart');
StoreIdSsh::$refuse = ['10.9.0.2'];
$request();
StoreIdSsh::$refuse = ['10.9.0.2'];
$is('the other node is off: nobody can tell', ["$same $unknown"], [str_replace("$disk/", '', implode(' ', StoreStates::listing(3)[0]['texts']))]);
// The ID goes while FOG looks at the pair.
foreach (['apart', 'nas/images'] as $folder) {
    $pair('apart');
    $request();
    StoreIdSsh::$onProbe = static function () use ($disk, $folder): void {
        unlink("$disk/$folder/.fog-store-id");
    };
    $is("the ID of $folder goes during the look: nobody can tell", ["$same $unknown"], [str_replace("$disk/", '', implode(' ', StoreStates::listing(3)[0]['texts']))]);
}
$pair('nas/images');
$request();
$signIn(['storagenode.edit']);
$is('no names for a user who cannot see the other node', ["An image store in another storage group has the same ID.", $one], StoreStates::listing(3)[0]['texts']);

// ---- the card, and who gets what ----------------------------------------------------------
$render = static function (int $id = 3) use ($newPage): string {
    efdRequest('storagenode', '', []);
    $GLOBALS['id'] = $id;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    try {
        $newPage()->edit();
    } finally {
        $html = (string)ob_get_clean();
    }
    return (string)preg_replace('/<div[^>]*class="[^"]*tab-pane.*/s', '', (string)strstr($html, 'id="storagenode-pools"'));
};
$hasIn = static function (string $html, string ...$parts): array {
    return array_map(static function (string $part) use ($html): bool {
        return false !== strpos($html, $part);
    }, $parts);
};
$start();
$mark('apart', OTHER . "\n");
$record(3, 'apart', OLD);
$parts = ['id="storagenode-stores-card"', 'id="storagenode-stores-refresh"', 'id="storagenode-store-modal"', 'Only a user who can edit this storage node sees the state of its image stores.'];
$is('full access: the card, Refresh and the dialog', [true, true, true, false], $hasIn($render(), ...$parts));
$is('and one button for the rows that a click selects', [true, true], $hasIn($render(), BUTTON, 'data-fog-list data-fog-select'));
$is('the page itself asks no node', [], StoreIdSsh::$greetings);
$setNode(3, 'ngmIsExternal', '1');
$is('a NAS node has the card too', [true, true, true, false, true], $hasIn($render(), ...array_merge($parts, ['A NAS node keeps one image folder.'])));
$setNode(3, 'ngmIsExternal', '0');
$signIn(['storagenode.view', 'storagenode.edit']);
$is('storagenode.edit: no dialog, no button and no selection', [true, true, false, false, false, false], $hasIn($render(), ...array_merge($parts, [BUTTON, 'data-fog-select'])));
$signIn(['storagenode.view']);
$is('view only: one sentence', [true, false, false, true], $hasIn($render(), ...$parts));

$request();
[$status, $body] = $post('storestate');
$rows = (string)($body['rows'] ?? '');
$is('storestate: the row, with what the page shows, and no button', [200, [true, true, false]], [
    $status, $hasIn(
        $rows,
        'text-bg-warning">Another ID<',
        "<tr data-folder=\"$disk/apart\" data-record=\"" . OLD . '" data-live="' . OTHER . '" data-state="Another ID" data-can-renew="1">',
        '<button'
    )
]);
$request();
$signIn(['storagenode.edit']);
[$status, $body] = $post('storestate');
$is('storagenode.edit: the row, and no data for the button', [200, [true, false]], [$status, $hasIn((string)$body['rows'], 'Another ID', 'data-folder')]);
$request();
$signIn(['storagenode.edit']);
$is('storagenode.edit: the click is refused, and FOG asks nothing', [403, [], ['3 apart' => OLD]], [$click(OLD, OTHER)[0], StoreIdSsh::$greetings, $records()]);
$signIn(['storagenode.view']);
$is('view only: both are refused', [403, 403], [$post('storestate')[0], $click(OLD, OTHER)[0]]);
$request();
$hidden = new \ArrayObject([3]);
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) use ($hidden) {
    if ('storagenode' === $arguments['node'] && in_array((int)$arguments['id'], (array)$hidden, true)) {
        $arguments['allowed'] = false;
    }
});
$signIn(['storagenode.edit']);
$is('a hidden node is not found', [404, []], [$post('storestate')[0], StoreIdSsh::$greetings]);
$hidden->exchangeArray([]);
$start();
rename("$disk/apart", "$disk/<b>apart");
$setNode(3, 'ngmFTPPath', "$disk/<b>apart");
$is('a folder with a tag is text', [false, true], $hasIn((string)$post('storestate')[1]['rows'], '<b>', '&lt;b&gt;apart'));

// ---- the click --------------------------------------------------------------------------
$start();
$mark('apart', OTHER . "\n");
$record(3, 'apart', OLD);
$is('another ID: it goes into the record, and the second copy is written', [[200, null], ['3 apart' => OTHER], [OTHER, OTHER]], [$click(OLD, OTHER), $records(), $files()]);
$is('with an audit row', ['storagenode|3|node3|*|allowed|apart: old ID ' . OLD . ', new ID ' . OTHER], $audits());
$is('then the state is OK', ['success OK', '', false], $states()['apart']);

foreach (['no ID' => [null, null], 'text that is no ID' => ["hello\n", null], 'no ID, and the copy of the old one' => [null, OLD . "\n"]] as $label => [$id, $second]) {
    $start();
    $mark('apart', $id);
    if (null !== $second) {
        $copy('apart', $second);
    }
    $record(3, 'apart', OLD);
    $answer = $click(OLD, '');
    $new = $records()['3 apart'];
    $is("$label: a new ID in the folder, in its copy and on record", [[200, null], [$new, $new], true], [$answer, $files(), !in_array($new, [OLD, OTHER], true)]);
    $is("$label: the audit row has it", ['storagenode|3|node3|*|allowed|apart: old ID ' . OLD . ", new ID $new"], $audits());
}
$start();
$copy('apart', OLD . "\n");
$record(1, 'nas', OLD);
$answer = $click('', '');
$new = $records()['3 apart'] ?? '';
$is('a copy with no record: a new ID, and the other record stays', [[200, null], [$new, $new], OLD, 1], [$answer, $files(), $records()['1 nas'], count($audits())]);

// The page is out of date.
$stale = static function (string $label, callable $change, string $live, string $error = CHANGED) use ($start, $mark, $record, $request, $click, $records, $audits, $is, $files): void {
    $start();
    $mark('apart', '' === $live ? null : $live . "\n");
    $record(3, 'apart', OLD);
    $change();
    $before = [$records(), $files()];
    $request();
    $is("$label: refused, and nothing changes", [[409, $error], $before, []], [$click(OLD, $live), [$records(), $files()], $audits()]);
};
foreach (['with an ID' => OTHER, 'with none' => ''] as $label => $live) {
    $stale("$label, another record now", static function () use ($record): void {
        $record(3, 'apart', THIRD);
    }, $live);
    $stale("$label, no record now", static function (): void {
        global $disk;
        StorePlaces::remove(3, "$disk/apart");
    }, $live);
    $stale("$label, another ID now", static function () use ($mark): void {
        $mark('apart', THIRD . "\n");
    }, $live);
    $stale("$label, the ID on record now", static function () use ($mark): void {
        $mark('apart', OLD . "\n");
    }, $live);
    $stale("$label, no .mntcheck", static function () use ($disk): void {
        unlink("$disk/apart/.mntcheck");
    }, $live);
    $stale("$label, a folder with the name .fog-store-id", static function () use ($disk): void {
        @unlink("$disk/apart/.fog-store-id");
        mkdir("$disk/apart/.fog-store-id");
    }, $live);
    $stale("$label, the node is disabled now", static function () use ($setNode): void {
        $setNode(3, 'ngmIsEnabled', '0');
    }, $live);
    $stale("$label, the node has another folder now", static function () use ($setNode, $disk): void {
        $setNode(3, 'ngmFTPPath', "$disk/nas");
    }, $live);
}
$stale('no ID any more', static function () use ($disk): void {
    unlink("$disk/apart/.fog-store-id");
}, OTHER);
$start();
$is('a store with no button: refused', [[409, CHANGED], [], [null, null]], [$click('', ''), $records(), $files()]);
$mark('apart', OLD . "\n");
$request();
$is('and one that the pass records itself', [[409, CHANGED], []], [$click('', OLD), $records()]);
$start();
$record(3, 'apart', OLD);
StoreIdSsh::$refuse = ['10.9.0.3'];
$is('a node that is off: refused', [[409, CHANGED], ['3 apart' => OLD]], [$click(OLD, ''), $records()]);

// A write that fails.
$start();
$record(3, 'apart', OLD);
chmod("$disk/apart", 0500);
$is('a folder that takes no file: refused, and the record stays', [[409, NOT_WRITTEN], ['3 apart' => OLD], []], [$click(OLD, ''), $records(), $audits()]);
chmod("$disk/apart", 0700);
foreach (['an ID' => OTHER, 'no ID' => ''] as $label => $live) {
    $start();
    $mark('apart', '' === $live ? null : "$live\n");
    $record(3, 'apart', OLD);
    $pdo->exec("CREATE TRIGGER no_audit BEFORE INSERT ON `auditLog` FOR EACH ROW BEGIN IF NEW.alType = 'storagenode.store.renewed'"
        . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no audit'; END IF; END");
    $answer = $click(OLD, $live);
    $pdo->exec('DROP TRIGGER no_audit');
    $is("$label, and no audit row can be written: the record stays, and there is no copy", [500, ['3 apart' => OLD], null], [$answer[0], $records(), $files()[1]]);
}
$start();
$copy('apart', OLD . "\n");
$record(1, 'nas', OLD);
$pdo->exec("CREATE TRIGGER no_audit BEFORE INSERT ON `auditLog` FOR EACH ROW BEGIN IF NEW.alType = 'storagenode.store.renewed'"
    . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no audit'; END IF; END");
$click('', '');
$pdo->exec('DROP TRIGGER no_audit');
$is('with no record before, there is none after', ['1 nas' => OLD], $records());

// ---- the disk changes at each call of the click -------------------------------------------
/**
 * Runs the click with a change of the disk just before its call number $at.
 * Returns [the answer, whether the change ran].
 */
$at = static function (int $at, callable $change, string $live) use ($request, $click): array {
    $request();
    $calls = 0;
    $hasRun = false;
    StoreIdSsh::$onCall = static function () use ($at, $change, &$calls, &$hasRun): ?string {
        if ($calls++ === $at) {
            $hasRun = true;
            $change();
        }
        return null;
    };
    $answer = $click(OLD, $live);
    StoreIdSsh::$onCall = null;
    return [$answer, $hasRun];
};
/** Swaps the folder of node 3 with the one that is kept as "away". */
$swap = static function () use ($disk): void {
    rename("$disk/apart", "$disk/tmp");
    rename("$disk/away", "$disk/apart");
    rename("$disk/tmp", "$disk/away");
};
// "share" has the old ID. "local" is the folder below it, and "new" a new disk.
foreach (['the local folder shows another ID' => OTHER, 'the local folder shows no ID' => ''] as $label => $live) {
    // [what the page saw first, what is there after the change]
    // (Not $id: the page reads the global of that name.)
    foreach (['the share comes back' => OLD, 'a disk with a third ID comes' => THIRD, 'an empty disk comes' => null] as $what => $there) {
        $number = 0;
        $wrong = [];
        $refused = 0;
        do {
            $start();
            $mark('apart', '' === $live ? null : "$live\n");
            $mark('away', null === $there ? null : "$there\n");
            if (null !== $there) {
                $copy('away', "$there\n");
            }
            $record(3, 'apart', OLD);
            [$answer, $hasRun] = $at($number, $swap, $live);
            $now = $records()['3 apart'] ?? null;
            // After a refusal the old record is there. Else it has the ID of the
            // folder that the person saw, and the change came after the last look.
            $can = [$text($hasRun ? 'away' : 'apart')];
            if (null === $there && '' === $live) {
                // Two folders with no ID look the same, and the new one is in one.
                $can[] = $text('apart');
            }
            $isRight = 409 === $answer[0]
                ? OLD === $now && [] === $audits()
                : 200 === $answer[0] && null !== $now && OLD !== $now && in_array($now, $can, true) && 1 === count($audits());
            // A disk of a person keeps its ID and its copy.
            $isKept = !$hasRun || null === $there || [$there, $there] === $files();
            if (!$isRight || !$isKept) {
                $wrong[$number] = [$answer, $now, $files(), $files('away')];
            }
            $refused += 409 === $answer[0] ? 1 : 0;
            $number++;
        } while ($hasRun && $number < 200);
        $is("$label, $what at each of $number calls", [], $wrong);
        $t->check("$label, $what: the last run had no change, and $refused were refused", 200 === $answer[0] && $number > 10 && $number < 200 && $refused > 5);
    }
}
// The disk changes while FOG waits: only the last look can see it.
foreach ([OTHER, ''] as $live) {
    $start();
    $mark('apart', '' === $live ? null : "$live\n");
    $mark('away', OLD . "\n");
    $record(3, 'apart', OLD);
    $stored = null;
    StoreIdSsh::$onCall = static function () use ($records, $swap, &$stored): ?string {
        if (null === $stored && OLD !== $records()['3 apart']) {
            $stored = $records()['3 apart'];
            $swap();
        }
        return null;
    };
    $answer = $click(OLD, $live);
    StoreIdSsh::$onCall = null;
    $is('the share comes back after the record was written: the old record is back', [[409, DISK], true, ['3 apart' => OLD], [OLD, null], []], [
        $answer, null !== $stored, $records(), $files(), $audits()
    ]);
    $is('and the local folder got no second copy', null, $copied('away'));
}
// Each call hangs or fails once.
foreach (['hangs', 'closed'] as $fault) {
    foreach ([OTHER, ''] as $live) {
        $number = 0;
        $wrong = [];
        do {
            $start();
            $mark('apart', '' === $live ? null : "$live\n");
            $record(3, 'apart', OLD);
            $calls = 0;
            $hasRun = false;
            StoreIdSsh::$onCall = static function () use ($number, $fault, &$calls, &$hasRun): ?string {
                $isNow = $calls++ === $number;
                $hasRun = $hasRun || $isNow;
                return $isNow ? $fault : null;
            };
            $answer = $click(OLD, $live);
            StoreIdSsh::$onCall = null;
            $now = $records()['3 apart'] ?? null;
            if (!(409 === $answer[0] ? OLD === $now && [] === $audits() : 200 === $answer[0] && $now === $files()[0] && 1 === count($audits()))) {
                $wrong[$number] = [$answer, $now, $files()];
            }
            $number++;
        } while ($hasRun && $number < 200);
        $is(('' === $live ? 'no ID' : 'an ID') . ": each of $number calls $fault", [], $wrong);
        $t->check('and the run with no fault is accepted', 200 === $answer[0] && $number > 5);
    }
}
// A pass at the same time gives the store its ID back, or finds the new one.
$start();
$mark('apart', null);
$copy('apart', OLD . "\n");
$record(3, 'apart', OLD);
StoreIdSsh::$before = static function () use ($disk): void {
    file_put_contents("$disk/apart/.fog-store-id", OLD . "\n");
};
$is('the old ID is back before the write: refused, and it stays', [[409, NOT_WRITTEN], ['3 apart' => OLD], [OLD, OLD]], [$click(OLD, ''), $records(), $files()]);

// A share that lost its ID file has only the second copy to show what it is.
$start();
$mark('away', null);
$copy('away', OLD . "\n");
$record(3, 'apart', OLD);
StoreIdSsh::$before = $swap;
$is('a damaged share comes back just before the write: refused, and it gets no new ID', [[409, NOT_WRITTEN], ['3 apart' => OLD], [null, OLD], [null, null]], [
    $click(OLD, ''), $records(), $files(), $files('away')
]);

$t->finish();
