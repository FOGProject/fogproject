<?php
/**
 * The button "Turn on for WIM imaging" and the warning of a new WIM task,
 * against a scratch database (#3670).
 *
 * The REAL pages (WinPE Boot Media, Image, Host and Group), the REAL audit log
 * and the REAL database. tests/winpe-permission-gate.test.php holds the CSRF
 * gate and the permission of the page, through the real dispatch.
 *
 * THE RISK. The button writes a setting of a storage node from a page that is
 * not the storage node page. A holder of winpe.edit alone, or a user whose
 * plugin hides a node, could change a node that the storage node page refuses.
 * This pins the four inputs that get around such a guard:
 *
 *  - who asks: without storagenode.edit, without storagenode.view, and with a
 *    node out of scope posted by hand;
 *  - two at once: a node that changed after the dialog, and a second click;
 *  - an error: a node that cannot be saved does not stop the others, and the
 *    answer and the audit log say which;
 *  - edge input: a plan that is empty, an array, repeated, in another order
 *    or made up, and a node with no pin.
 *
 * And: acceptUpload changes only on a node that takes captures, nothing is
 * turned off, no other column changes, and each node gets one audit row that
 * names the setting.
 *
 * The new task: it is created as before, and the answer has the warning only
 * when a check of the nodes that it can use is missing.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_wimbutton_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-readiness-button-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Util\WimReadiness;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM readiness button DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/wim-readiness-world.php';

$pdo = wrwBoot('wimbutton');
$t = new FogChecks();
$press = static function ($plan, string $node = 'winpe', int $id = 1): array {
    return wrwAsk($node, 'wimturnonPost', $id, null === $plan ? [] : ['plan' => $plan]);
};
$plan = static function (string $node = 'winpe', int $id = 1): string {
    return (string)wrwAsk($node, 'getWimReadiness', $id)[1]['plan'];
};
/** Every column of the nodes except the two switches. */
$rest = static function () use ($pdo): array {
    return array_map(static function (array $row): array {
        unset($row['ngmServeHttps'], $row['ngmAcceptUpload']);
        return $row;
    }, $pdo->query('SELECT * FROM `nfsGroupMembers` ORDER BY `ngmID`')->fetchAll(\PDO::FETCH_ASSOC));
};
$now = static function () use ($pdo, $rest): array {
    return [wrwSwitches($pdo), $rest()];
};
const WRB_ROWS = "FROM `auditLog` WHERE `alType` = 'storagenode.wim.turnedon'";
/** Asserts that a post was refused and changed nothing. */
$refused = static function (string $what, int $code, $posted) use ($t, $pdo, $press, $now) {
    $before = $now();
    $got = $press($posted);
    $t->check("button, $what: $code (got " . json_encode($got) . ')', $code === $got[0] && '' !== (string)($got[1]['error'] ?? ''));
    $t->check(
        "button, $what: nothing changed",
        $before === $now() && '0' === wrwOne($pdo, 'SELECT COUNT(*) ' . WRB_ROWS)
    );
};
$denied = static function () use ($pdo): string {
    return wrwOne($pdo, "SELECT CONCAT(`alPermission`, ':', `alSubjectID`) FROM `auditLog` WHERE `alOutcome` = 'denied' ORDER BY `alID`");
};
$editor = ['winpe.view', 'winpe.edit', 'storagenode.view', 'storagenode.edit'];

// --------------------------------------------------------------- 1. who asks

wrwSeed($pdo);
wrwUser(['winpe.view', 'winpe.edit', 'storagenode.view']);
$refused('without storagenode.edit', 403, WRW_PLAN);
$t->check(
    'button, without storagenode.edit: one DENIED row: ' . $denied(),
    0 === strpos($denied(), 'storagenode.edit:') && false === strpos($denied(), ',')
);
wrwSeed($pdo);
wrwUser(['winpe.view', 'winpe.edit', 'storagenode.edit']);
$refused('without storagenode.view, so with no list', 409, WRW_PLAN);
foreach ([
    'a node out of scope, posted by hand' => '2:serveHttps',
    'a node out of scope beside one in scope' => WRW_PLAN,
    'a node out of scope with made up settings' => '1:serveHttps+acceptUpload,2:x',
] as $what => $posted) {
    wrwSeed($pdo);
    wrwUser($editor);
    $GLOBALS['wrw_hidden'] = ['storagenode' => [2]];
    $refused($what, 403, $posted);
    $t->check("button, $what: one DENIED row for that node: " . $denied(), 'storagenode.edit:2' === $denied());
}
// A deleted node gets the answer of a hidden one: such a user must not learn
// which IDs exist.
wrwSeed($pdo);
$GLOBALS['wrw_hidden'] = ['storagenode' => [2]];
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3');
$t->check('button, for a scoped user a hidden node and a deleted one give one answer', $press('2:serveHttps') === $press('3:serveHttps'));
wrwSeed($pdo);
$GLOBALS['wrw_hidden'] = ['storagenode' => [2]];
$got = $press($plan());
$t->check('button: a scoped user changes the nodes in scope: ' . json_encode($got), 202 === $got[0] && '11,00,00,00,11' === wrwSwitches($pdo));

// A plugin that refuses one object, and hides it from no list.
$GLOBALS['wrw_refused'] = [2];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) {
        if ('storagenode' === $arguments['node'] && in_array((int)$arguments['id'], $GLOBALS['wrw_refused'], true)) {
            $arguments['allowed'] = false;
        }
    }
);
wrwSeed($pdo);
wrwUser($editor);
$t->check('button: a node that a plugin refuses is not in the plan: ' . $plan(), '1:serveHttps+acceptUpload' === $plan());
$refused('a node that a plugin refuses, posted by hand', 403, WRW_PLAN);
$GLOBALS['wrw_refused'] = [];

// ------------------------------------------------------------- 2. edge input

wrwUser();
foreach ([
    'an empty plan' => '',
    'no plan' => null,
    'an array' => ['1:serveHttps+acceptUpload', '2:serveHttps'],
    'the same node twice' => WRW_PLAN . ',2:serveHttps',
    'a node left out' => '1:serveHttps+acceptUpload',
    'the other order' => '2:serveHttps,1:serveHttps+acceptUpload',
    'a node with no pin too' => WRW_PLAN . ',3:serveHttps',
    'only a node with no pin' => '3:serveHttps',
    'a disabled node' => WRW_PLAN . ',4:serveHttps',
    'acceptUpload on a node that takes no captures' => '1:serveHttps+acceptUpload,2:serveHttps+acceptUpload',
    'another setting' => '1:serveHttps+acceptUpload+tlsPin,2:serveHttps',
    'a node that is not there' => WRW_PLAN . ',99:serveHttps',
    'text' => "1' OR 1=1",
] as $what => $posted) {
    wrwSeed($pdo);
    $refused($what, 409, $posted);
}

// ------------------------------------------------------------ 3. two at once

foreach ([
    'a node was turned on' => 'UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 1 WHERE `ngmID` = 2',
    'a pin was removed' => "UPDATE `nfsGroupMembers` SET `ngmTlsPin` = '' WHERE `ngmID` = 2",
    'a pin was set' => "UPDATE `nfsGroupMembers` SET `ngmTlsPin` = '" . wrwPin('C') . "' WHERE `ngmID` = 3",
    'a node was enabled' => "UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 4",
    'a node was disabled' => "UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2",
    'a node was deleted' => 'DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 2',
    'the master moved' => "UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = IF(`ngmID` = 2, '1', '0') WHERE `ngmGroupID` = 1",
] as $what => $sql) {
    wrwSeed($pdo);
    $shown = $plan();
    $pdo->exec($sql);
    $refused("after the dialog $what", 409, $shown);
}

// --------------------------------------------------------------- 4. it works

/** The row that the permission gate of a request writes. */
$gateRow = static function () use ($pdo): int {
    Audit::record(['type' => 'route.gate', 'permission' => 'winpe.edit']);
    return (int)wrwOne($pdo, "SELECT MAX(`alID`) FROM `auditLog` WHERE `alType` = 'route.gate'");
};
wrwSeed($pdo);
$before = $rest();
$header = $gateRow();
$shown = $plan();
$gates = WrwWinpePage::gates();
$got = $press($shown);
$t->check('button: the page asks the auth and CSRF gate itself', $gates + 1 === WrwWinpePage::gates());
$t->check('button: 202, and it names the nodes: ' . json_encode($got), 202 === $got[0] && 'Changed: node-one, node-two.' === ($got[1]['msg'] ?? ''));
$t->check('button: acceptUpload only on the node that takes captures: ' . wrwSwitches($pdo), '11,10,00,00,11' === wrwSwitches($pdo));
$t->check('button: no other column of a node changed', $before === $rest());
$rows = wrwOne(
    $pdo,
    "SELECT CONCAT_WS(':', `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alOutcome`, `alText`) " . WRB_ROWS . ' ORDER BY `alID`'
);
$t->check(
    "button: one audit row for each node, which names the settings: $rows",
    'storagenode:1:node-one:storagenode.edit:allowed:set serveHttps, acceptUpload to 1,'
    . 'storagenode:2:node-two:storagenode.edit:allowed:set serveHttps to 1' === $rows
);
$changes = wrwOne(
    $pdo,
    "SELECT CONCAT_WS(':', `alSubjectID`, `acSubjectID`, `acField`, `acOldValue`, `acNewValue`) FROM `auditChange` "
    . 'JOIN `auditLog` ON `alID` = `acAuditID` ORDER BY `alSubjectID`, `acField` DESC'
);
$t->check(
    "button: the changed fields are under the row of their node: $changes",
    '1:1:serveHttps:0:1,1:1:acceptUpload:0:1,2:2:serveHttps:0:1' === $changes
);
$t->check(
    'button: the row of the request says how many',
    'allowed:changed 2 of 2 storage nodes'
        === wrwOne($pdo, "SELECT CONCAT(`alOutcome`, ':', `alText`) FROM `auditLog` WHERE `alID` = $header")
);
$t->check(
    'button: the audit page shows the rows of the nodes',
    '1,1' === wrwOne($pdo, 'SELECT `alRenderable` ' . WRB_ROWS . ' ORDER BY `alID`')
);
// The second click, with the plan of the first dialog.
$count = wrwOne($pdo, 'SELECT COUNT(*) FROM `auditChange`');
$got = $press($shown);
$t->check(
    "button: a second click is 409 and changes nothing (got $got[0])",
    409 === $got[0] && '11,10,00,00,11' === wrwSwitches($pdo) && '2' === wrwOne($pdo, 'SELECT COUNT(*) ' . WRB_ROWS)
    && $count === wrwOne($pdo, 'SELECT COUNT(*) FROM `auditChange`')
);
$t->check('button: then nothing is left to turn on', '' === $plan());

// A node whose storage group is gone takes no captures.
wrwSeed($pdo);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmGroupID` = 0, `ngmIsMasterNode` = 1 WHERE `ngmID` = 2');
$shown = $plan();
$got = $press($shown);
$t->check(
    "button: a node in no storage group gets no acceptUpload: $shown " . wrwSwitches($pdo),
    WRW_PLAN === $shown && 202 === $got[0] && '11,10,00,00,11' === wrwSwitches($pdo)
);

// From the image page: only the nodes of the image. Nothing is turned off.
wrwSeed($pdo);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 0 WHERE `ngmID` = 5');
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmAcceptUpload` = 1 WHERE `ngmID` = 2');
wrwUser(['image.view', 'image.edit', 'storagenode.view', 'storagenode.edit']);
$got = $press($plan('image', 2), 'image', 2);
$t->check('button of an image: only its nodes, and nothing is turned off: ' . wrwSwitches($pdo), 202 === $got[0] && '11,11,00,00,01' === wrwSwitches($pdo));

// An edition: the nodes of its owner. FOG never captures it.
wrwSeed($pdo);
$got = $press($plan('image', 4), 'image', 4);
$t->check('button of an edition: serveHttps only: ' . wrwSwitches($pdo), 202 === $got[0] && '10,10,00,00,11' === wrwSwitches($pdo));

// --------------------------------------------------------------- 5. an error

foreach ([
    'the first node fails' => ['NEW.`ngmID` = 1', '00,10,00,00,11', 'Changed: node-two. Not changed: node-one.', 'partial', '1'],
    'the last node fails' => ['NEW.`ngmID` = 2', '11,00,00,00,11', 'Changed: node-one. Not changed: node-two.', 'partial', '2'],
    'every node fails' => ['1 = 1', WRW_START, 'Not changed: node-one, node-two.', 'failed', '1,2'],
] as $what => list($when, $want, $text, $outcome, $failed)) {
    wrwSeed($pdo);
    wrwUser();
    $header = $gateRow();
    $pdo->exec(
        "CREATE TRIGGER `refuse` BEFORE UPDATE ON `nfsGroupMembers` FOR EACH ROW IF $when "
        . "THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF"
    );
    $got = $press(WRW_PLAN);
    $t->check(
        "button, $what: 500, and it says which: " . json_encode([$got, wrwSwitches($pdo)]),
        500 === $got[0] && $text === ($got[1]['error'] ?? '') && $want === wrwSwitches($pdo)
    );
    $t->check(
        "button, $what: the audit rows say which",
        $failed === wrwOne($pdo, 'SELECT `alSubjectID` ' . WRB_ROWS . " AND `alOutcome` = 'failed' ORDER BY `alID`")
        && $outcome === wrwOne($pdo, "SELECT `alOutcome` FROM `auditLog` WHERE `alID` = $header")
    );
}
wrwSeed($pdo);

// ------------------------------------------------------------- 6. the routes

$wrong = [];
foreach (['winpe', 'image'] as $on) {
    foreach ([['getWimReadiness', false, 'view'], ['wimturnon', false, 'edit'], ['wimturnon', true, 'edit']] as list($route, $isPost, $verb)) {
        if ("$on.$verb" !== Authorization::resolvePagePermission($on, $route, $isPost)) {
            $wrong[] = "$on $route";
        }
    }
}
$t->check('the box needs view and the button needs edit: ' . implode(', ', $wrong), [] === $wrong);

// ----------------------------------------------------------- 7. the new task

// The names $node, $id, $type and $sub at this level are the globals that a
// page reads and writes, so no loop here uses them.
/** Creates a task as a page does: [status, body, host:type:image of each]. */
$deploy = static function (string $node, string $method, int $type, int $id, array $post) use ($pdo): array {
    $pdo->exec('DELETE FROM `tasks`');
    $GLOBALS['type'] = $type;
    $sent = wrwAsk($node, $method, $id, $post + ['scheduleType' => 'instant']);
    $sent[] = wrwOne($pdo, "SELECT CONCAT_WS(':', `taskHostID`, `taskTypeID`, `taskImageID`) FROM `tasks` ORDER BY `taskHostID`");
    return $sent;
};
$notReady = 'WIM imaging is not ready for this task. The computer can refuse it when it boots.';
$link = static function (int $id): array {
    return ['url' => "?node=image&sub=edit&id=$id#image-wimreadiness", 'text' => 'WIM imaging readiness'];
};
$warning = static function (array $imageIDs, bool $capture = false): array {
    return WimReadiness::taskWarning($imageIDs, $capture);
};
foreach ([
    'a host, Deploy' => ['host', 'deployPost', 1, 2, [], '2:1:2', 2],
    'a host, Capture' => ['host', 'deployPost', 2, 2, [], '2:2:2', 2],
    'the host list, Deploy' => ['host', 'deployMultiPost', 1, 0, ['hosts' => ['1', '2']], '1:1:1,2:1:2', 2],
    'a group, Deploy' => ['group', 'deployPost', 1, 1, ['image' => '3'], '1:1:3,2:1:3', 3],
    // The task of an edition names the image that holds the file, 2. The link
    // is for the image that the user picked.
    'a host with an edition, Deploy' => ['host', 'deployPost', 1, 4, [], '4:1:2', 4],
    'the host list with an edition, Deploy' => ['host', 'deployMultiPost', 1, 0, ['hosts' => ['4']], '4:1:2', 4],
    'a group, Deploy of an edition' => ['group', 'deployPost', 1, 1, ['image' => '4'], '1:1:2,2:1:2', 4],
] as $what => list($on, $method, $typeID, $objectID, $post, $tasks, $imageID)) {
    wrwSeed($pdo);
    $got = $deploy($on, $method, $typeID, $objectID, $post);
    $t->check(
        "task of $what: created, with the warning and the link: " . json_encode($got),
        201 === $got[0] && $tasks === $got[2] && $notReady === ($got[1]['warning'] ?? '') && $link($imageID) === ($got[1]['link'] ?? [])
    );
    wrwReady($pdo);
    $got = $deploy($on, $method, $typeID, $objectID, $post);
    $t->check(
        "task of $what, when all is ready: created, and no warning: " . json_encode($got),
        201 === $got[0] && $tasks === $got[2] && ['msg', 'title'] === array_keys($got[1])
    );
}
wrwSeed($pdo);
foreach (['a Partclone image' => [1, 1, '1:1:1'], 'a WIM host, Hardware Inventory' => [10, 2, '2:10']] as $what => list($typeID, $objectID, $tasks)) {
    $got = $deploy('host', 'deployPost', $typeID, $objectID, []);
    $t->check(
        "task of $what: created, and no warning: " . json_encode($got),
        201 === $got[0] && 0 === strpos($got[2], $tasks) && ['msg', 'title'] === array_keys($got[1])
    );
}

// Which nodes count.
wrwReady($pdo);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 0 WHERE `ngmID` = 2');
$t->check('warning: a deploy can use any node of its primary group', $notReady === ($warning([2])['warning'] ?? ''));
$t->check('warning: a capture uses the master only', [] === $warning([2], true));
wrwReady($pdo);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmAcceptUpload` = 0');
$t->check('warning: Accept captures over HTTPS is for a capture only', [] === $warning([2]) && $notReady === ($warning([2], true)['warning'] ?? ''));
wrwReady($pdo);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 0 WHERE `ngmID` = 5');
$t->check('warning: a node of another group does not count', [] === $warning([2]));
$t->check('warning: a deploy never uses a group that is not the primary one', [] === $warning([3]));
$pdo->exec("INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, `nsRangeStart`, `nsRangeEnd`, `nsEnabled`)"
    . " VALUES (1, 'site', 'v4', '10.9.0.0', 24, '10.9.0.10', '10.9.0.20', 1)");
$pdo->exec('INSERT INTO `networkScopeNodes` (`nsnScopeID`, `nsnNodeID`) VALUES (1, 5)');
$t->check('warning: but it can use the node of a site there', $notReady === ($warning([3])['warning'] ?? ''));
$pdo->exec('DELETE FROM `networkScopeNodes`');
$pdo->exec('DELETE FROM `networkScopes`');
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaPrimary` = (`igaStorageGroupID` = 2) WHERE `igaImageID` = 3');
$t->check('warning: each image of a list is checked, and the one that is not ready is linked', $link(3) === ($warning([1, 2, 3])['link'] ?? []));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 1, `ngmIsEnabled` = '0' WHERE `ngmID` = 5");
$t->check('warning: a primary group with only a disabled node is not ready', $notReady === ($warning([3])['warning'] ?? ''));
$t->check('warning: no image, and an image that is not there', [] === $warning([]) && [] === $warning([0, 99], true));
wrwReady($pdo);
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 2');
$t->check('warning: an image with no storage node is not ready', $notReady === ($warning([2])['warning'] ?? ''));
$pdo->exec('UPDATE `winpeMedia` SET `wpmWimImaging` = 0');
$t->check('warning: a missing item of the server counts', $notReady === ($warning([3])['warning'] ?? ''));

// Who gets the link. The warning names no node.
wrwUser(['host.view']);
$t->check('warning: without image.view there is no link', ['warning' => $notReady] === $warning([3]));
wrwUser(['image.view']);
$GLOBALS['wrw_hidden'] = ['image' => [3]];
$t->check('warning: an image out of scope has no link', ['warning' => $notReady] === $warning([3]));
$GLOBALS['wrw_hidden'] = ['image' => [2]];
$t->check('warning: an edition whose owner is hidden has no link, because it has no box', ['warning' => $notReady] === $warning([4]));
$GLOBALS['wrw_hidden'] = [];
$t->check('warning: an edition has a link', $link(4) === ($warning([4])['link'] ?? []));
$t->check('warning: with image.view there is a link', $link(3) === ($warning([3])['link'] ?? []));

// A failure is said and never thrown, because the task exists.
wrwSeed($pdo);
$pdo->exec('RENAME TABLE `nfsGroupMembers` TO `nfsGroupMembers_gone`');
$got = $warning([2]);
$pdo->exec('RENAME TABLE `nfsGroupMembers_gone` TO `nfsGroupMembers`');
$t->check('warning: a read that fails says so: ' . json_encode($got), ['warning' => 'FOG could not check if WIM imaging is ready for this task.'] === $got);

$t->finish();
