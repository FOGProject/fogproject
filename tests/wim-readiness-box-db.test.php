<?php
/**
 * The box "WIM imaging readiness", against a scratch database (#3670).
 *
 * The REAL pages (WinPE Boot Media and Image) and the REAL database.
 * tests/wim-readiness.test.php holds the checks of one node, and
 * tests/wim-readiness-button-db.test.php the button and the new task.
 *
 * THE RISK. The box says Ready and the boot refuses the task, or the box tells
 * a user about storage nodes that the storage node list hides. This pins:
 *
 *  - the server lines, and that the boot guard gives the same answer;
 *  - the nodes: the enabled ones, those of the groups of the image, and the
 *    rules of a deploy and of a capture against the real StorageGroup and
 *    Image;
 *  - a user without storagenode.view, and a user whose plugin hides a node:
 *    no name, no number, and the sentence that others are not shown;
 *  - HTML in a node name is text;
 *  - a read that fails is "Could not check", never Ready;
 *  - an edition (#3571) has the storage nodes of the image that holds its file
 *    and no capture line, and no box for a user who may not see that image;
 *  - the edit pages draw the box empty and outside a form, and a Partclone
 *    image has none;
 *  - the WinPE Boot Media Overview (#3842) asks with no ID, also when there is
 *    no media at all. The answer, the button and the scope of the user are the
 *    same as with an ID.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_wimbox_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-readiness-box-db.test.php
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

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Boot\WinpeConfig;
use FOG\Items\Image;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Pages\WinpeManagement;
use FOG\Util\ImagingEngine;
use FOG\Util\UploadLimit;
use FOG\Util\WimEdition;
use FOG\Util\WimReadiness;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM readiness box DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/wim-readiness-world.php';

$pdo = wrwBoot('wimbox');
$t = new FogChecks();
$state = static function (array $checks): array {
    return array_column($checks, 'state', 'key');
};
$box = static function (string $node = 'winpe', int $id = 1): array {
    return wrwAsk($node, 'getWimReadiness', $id);
};
$others = 'Other storage nodes are not shown';

// ------------------------------------------------------------- 1. the server

wrwSeed($pdo);
wrwUser();
/** The answer of the boot guard for the ready node 5, with this web address. */
$guard = static function (): string {
    list($web, $arg) = FosTlsPin::kernelWeb(WinpeConfig::requestWeb());
    return ImagingEngine::wimTransportRefusal(
        (new Task())->set('id', 9)->set('storagenodeID', 5),
        new TaskType(2),
        new Image(3),
        new StorageNode(5),
        (string)$web,
        WinpeConfig::barePin((string)$arg)
    );
};
$ready = ['web' => 'ready', 'media' => 'ready', 'upload' => 'info'];
$server = WimReadiness::server();
$t->check('server: ready, and the guard admits: ' . json_encode($server), $ready === $state($server) && '' === $guard());
$t->check(
    'the PHP upload limit is the one that the upload fields name: ' . $server[2]['text'],
    $server[2]['text'] === (UploadLimit::maxFileSize() ?: 'No limit')
);
foreach ([
    'the web host has no pin' => "UPDATE `nfsGroupMembers` SET `ngmTlsPin` = '' WHERE `ngmID` = 1",
    'two nodes at that address have two pins' => "UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.254.254.1' WHERE `ngmID` = 2",
    'no web host is set' => "UPDATE `globalSettings` SET `settingValue` = '' WHERE `settingKey` = 'FOG_WEB_HOST'",
] as $what => $sql) {
    wrwSeed($pdo);
    $pdo->exec($sql);
    $server = WimReadiness::server();
    $t->check(
        "server: $what: missing, with the text of the guard",
        ['web' => 'missing'] + $ready === $state($server) && '' !== $guard() && $guard() === $server[0]['text']
    );
}
wrwSeed($pdo);
// The boot has no user, so a plugin that hides the node from this user does
// not change the answer.
wrwUser(['storagenode.view']);
$GLOBALS['wrw_hidden'] = ['storagenode' => [1]];
$t->check('server: a node that the user may not see still gives its pin', $ready === $state(WimReadiness::server()));
wrwUser();
foreach ([
    'the switch is off' => 'UPDATE `winpeMedia` SET `wpmWimImaging` = 0',
    'a file is missing' => "UPDATE `winpeMedia` SET `wpmWimSHA256` = '', `wpmWimSize` = 0",
    'there is no media' => 'DELETE FROM `winpeMedia`',
] as $what => $sql) {
    wrwSeed($pdo);
    $pdo->exec($sql);
    $t->check("server: $what: the media is missing", ['web' => 'ready', 'media' => 'missing', 'upload' => 'info'] === $state(WimReadiness::server()));
}
wrwSeed($pdo);
$pdo->exec('RENAME TABLE `winpeMedia` TO `winpeMedia_gone`');
$server = WimReadiness::server();
$pdo->exec('RENAME TABLE `winpeMedia_gone` TO `winpeMedia`');
$t->check('server: a media read that fails is Could not check', 'unknown' === $server[1]['state'] && 'Could not check' === $server[1]['text']);
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_WEB_HOST'");
FOGBase::clearSettingsCache();
$server = WimReadiness::server();
$t->check('server: a web host that could not be read is Could not check: ' . json_encode($server[0]), 'unknown' === $server[0]['state']);

// -------------------------------------------------------------- 2. the nodes

wrwSeed($pdo);
/** Each ID, with a * for a node that takes captures. */
$nodes = static function (?int $imageID = null): string {
    $all = WimReadiness::nodes(null === $imageID ? null : new Image($imageID));
    ksort($all);
    $out = [];
    foreach ($all as $id => $node) {
        $out[] = $id . ($node['capture'] ? '*' : '');
    }
    return implode(',', $out);
};
/** The IDs that a deploy, or a capture, of an image can use. */
$usable = static function (string $use, int $imageID): string {
    $ids = array_keys(array_filter(WimReadiness::nodes(new Image($imageID)), static function (array $node) use ($use): bool {
        return $node[$use];
    }));
    sort($ids);
    return implode(',', $ids);
};
$t->check('nodes: every enabled node, and the master of each group: ' . $nodes(), '1*,2,3,5*' === $nodes());
$t->check('nodes: an image in one group: ' . $nodes(2), '1*,2,3' === $nodes(2));
$t->check('nodes: an image in two groups is captured to its primary one: ' . $nodes(3), '1*,2,3,5' === $nodes(3));
// An edition is in no storage group. FOG deploys the file of its owner.
$t->check('nodes: an edition has those of its owner, and takes no captures: ' . $nodes(4), '1,2,3' === $nodes(4));
$owner = WimEdition::forTask(new Image(4))['image'];
$t->check(
    'nodes: a deploy of an edition uses the ones that a deploy of its owner uses',
    2 === (int)$owner->get('id') && '1,2,3' === $usable('deploy', 4) && $usable('deploy', 2) === $usable('deploy', 4)
);
// A node whose group is gone. No image can use it, so it takes no captures.
const WRX_LOST = "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, "
    . "`ngmHostname`, `ngmTlsPin`, `ngmRootPath`, `ngmFTPPath`, `ngmMaxClients`) "
    . "VALUES (6, 'node-lost', 0, '1', '1', '10.254.254.6', 'x', '/images', '/images', 10)";
$pdo->exec(WRX_LOST);
$t->check('nodes: a node in no storage group is listed, and takes no captures: ' . $nodes(), '1*,2,3,5*,6' === $nodes());
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 6');
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaPrimary` = 0 WHERE `igaImageID` = 3');
$t->check('nodes: with no primary group, the first one: ' . $nodes(3), '1*,2,3,5' === $nodes(3));
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 2');
$t->check('nodes: an image in no group has none', '' === $nodes(2));
$t->check('nodes: a deploy uses the primary group only: ' . $usable('deploy', 3), '1,2,3' === $usable('deploy', 3));
$scope = static function (int $nodeID) use ($pdo) {
    $pdo->exec('DELETE FROM `networkScopeNodes`');
    $pdo->exec(
        'REPLACE INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, `nsRangeStart`, `nsRangeEnd`, `nsEnabled`)'
        . " VALUES (1, 'site', 'v4', '10.9.0.0', 24, '10.9.0.10', '10.9.0.20', 0)"
    );
    $pdo->exec("INSERT INTO `networkScopeNodes` (`nsnScopeID`, `nsnNodeID`) VALUES (1, $nodeID)");
};
$scope(5);
$t->check('nodes: the master of a site takes captures too: ' . $nodes(3), '1*,2,3,5*' === $nodes(3));
$t->check('nodes: a deploy can use the node of a site: ' . $usable('deploy', 3), '1,2,3,5' === $usable('deploy', 3));
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmMaxClients` = 0 WHERE `ngmID` IN (2, 5)');
$t->check('nodes: a deploy uses no node with Max Clients 0: ' . $usable('deploy', 3), '1,3' === $usable('deploy', 3));
// A site that cannot be read could name one more node.
foreach (['networkScopes', 'networkScopeNodes'] as $table) {
    $pdo->exec("RENAME TABLE `$table` TO `{$table}_gone`");
    list(, $body) = $box('image', 3);
    $pdo->exec("RENAME TABLE `{$table}_gone` TO `$table`");
    $t->check(
        "box: $table cannot be read: Could not check, and no plan",
        false !== strpos((string)strstr((string)$body['content'], '</ul>'), 'Could not check') && '' === $body['plan']
    );
}
$t->check('box: a failed query throws only while the sites are read', false === \FOG\Db\PDODB::$throwOnQueryError);
$scope(2);
$t->check('nodes: a site node that is no master takes no captures: ' . $nodes(3), '1*,2,3,5' === $nodes(3));
$pdo->exec(WRX_LOST);
$scope(6);
$t->check('nodes: a site node in no storage group takes no captures: ' . $nodes(), '1*,2,3,5*,6' === $nodes());
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 6');

// The primary group against the real one, for each shape of two flags.
wrwSeed($pdo);
$wrong = [];
for ($bits = 0; $bits < 4; $bits++) {
    $pdo->exec("UPDATE `imageGroupAssoc` SET `igaPrimary` = IF(`igaStorageGroupID` = 1, $bits & 1, $bits >> 1) WHERE `igaImageID` = 3");
    $page = '5' === $usable('deploy', 3) ? 2 : 1;
    $both = $page . ':' . ('5' === $usable('capture', 3) ? 2 : 1);
    $real = (int)(new Image(3))->getPrimaryStorageGroup()->get('id');
    // This one can set the flag, so it runs last.
    $real = (int)(new Image(3))->getStorageGroup()->get('id') . ':' . $real;
    if ($real !== $both) {
        $wrong[] = sprintf('%02b: real %s, page %s', $bits, $real, $both);
    }
}
$t->check('nodes: 4 shapes of the primary group agree with the image: ' . implode('; ', $wrong), [] === $wrong);

// The capture rule against the real one, for each shape of two nodes.
wrwSeed($pdo);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` > 2');
$shape = $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = ?, `ngmIsEnabled` = ?, `ngmMaxClients` = ? WHERE `ngmID` = ?');
$wrong = [];
$wrongDeploy = [];
$real = 0;
for ($bits = 0; $bits < 64; $bits++) {
    foreach ([1 => $bits & 7, 2 => $bits >> 3] as $id => $b) {
        $shape->execute([$b & 1 ? '1' : '0', $b & 2 ? '1' : '0', $b & 4 ? 10 : 0, $id]);
    }
    try {
        $master = (new StorageGroup(1))->getMasterStorageNode();
        $masterID = 1 === (int)$master->get('isEnabled') ? (int)$master->get('id') : 0;
    } catch (\Exception $e) {
        $masterID = 0;
    }
    $real += (int)($masterID > 0);
    $optimal = (new StorageGroup(1))->getOptimalStorageNode();
    $optimalID = 1 === (int)$optimal->get('isEnabled') ? (int)$optimal->get('id') : 0;
    $capture = [];
    $serving = [];
    foreach (WimReadiness::nodes() as $id => $node) {
        if ($node['capture']) {
            $capture[] = $id;
        }
        if ($node['deploy']) {
            $serving[] = $id;
        }
    }
    // Two nodes that take clients: the load picks one of them.
    $most = 6 === ($bits & 6) && 48 === ($bits & 48) ? 2 : 1;
    if ($optimalID ? !in_array($optimalID, $serving, true) || count($serving) > $most : [] !== $serving) {
        $wrongDeploy[] = sprintf('%06b: real %d, page %s', $bits, $optimalID, implode('+', $serving));
    }
    // Two masters: each one can take a capture, the first when it answers.
    $most = 9 === ($bits & 9) ? 2 : 1;
    if ($masterID ? !in_array($masterID, $capture, true) || count($capture) > $most : [] !== $capture) {
        $wrong[] = sprintf('%06b: real %d, page %s', $bits, $masterID, implode('+', $capture));
    }
}
$t->check(
    "nodes: 64 shapes of a group agree with getMasterStorageNode(), $real with a node: " . implode('; ', $wrong),
    [] === $wrong && $real > 40
);
$t->check('nodes: the same shapes agree with getOptimalStorageNode(): ' . implode('; ', $wrongDeploy), [] === $wrongDeploy);

// ---------------------------------------------------------------- 3. the box

wrwSeed($pdo);
list($status, $body) = $box();
$t->check('box: 200', 200 === $status);
$t->check('box: each enabled node is there', wrwHas($body, 'node-one') && wrwHas($body, 'node-two') && wrwHas($body, 'node-nopin'));
$t->check('box: a disabled node is not', !wrwHas($body, 'node-off'));
$t->check('box: HTML in a node name is text', wrwHas($body, WRW_IMG) && false === stripos($body['content'] . $body['dialog'], '<img'));
$t->check('box: the plan has the switches that are off, on the nodes with a pin: ' . $body['plan'], WRW_PLAN === $body['plan']);
$t->check(
    'box: the dialog names each node and each setting',
    false !== strpos($body['dialog'], '<strong>node-one</strong>: Serve images over HTTPS, Accept captures over HTTPS<')
    && false !== strpos($body['dialog'], '<strong>node-two</strong>: Serve images over HTTPS<')
    && false === strpos($body['dialog'], 'node-nopin')
);
$t->check('box: a node with no pin says to set the pin first', 1 === substr_count($body['content'], 'Set the TLS pin of this storage node first.'));
$t->check('box: a missing line has a link to the node', false !== strpos($body['content'], 'href="?node=storagenode&amp;sub=edit&amp;id=2"'));
$t->check('box: nothing is hidden, so it does not say so', !wrwHas($body, $others));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmMemberName` = '" . WRW_IMG . "2', `ngmHostname` = '' WHERE `ngmID` = 2");
list(, $body) = $box();
$t->check(
    'box: HTML in a node name is text in a refusal and in the dialog too',
    wrwHas($body, 'on the storage node ' . WRW_IMG . '2.') && false === stripos($body['content'] . $body['dialog'], '<img')
);
$t->check(
    'box: a node with no address says to set the address first, and is not in the plan',
    1 === substr_count($body['content'], 'Set the IP address of this storage node first.') && '1:serveHttps+acceptUpload' === $body['plan']
);
// This machine cannot be a node here: the result would depend on the HTTPS of
// the machine that runs the test. So its lines are made with the seams.
$draw = new \ReflectionMethod(WinpeManagement::class, '_wimNodeHtml');
$draw->setAccessible(true);
$own = $draw->invoke(null, [
    'name' => 'own',
    'capture' => false,
    'checks' => WimReadiness::node(new StorageNode(3), false, [
        'isLocal' => static function (): bool {
            return true;
        },
        'livePin' => static function (): string {
            return '';
        }
    ])
]);
$t->check(
    'box: this server as a node with no pin says to set up HTTPS, not the pin that its page refuses',
    false !== strpos($own, 'Set up HTTPS for this server first.') && false === strpos($own, 'Set the TLS pin')
    && false !== strpos($own, 'href="?node=about&amp;sub=certificates"')
);
wrwSeed($pdo);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 0 WHERE `ngmID` = 5");
list(, $body) = $box();
$t->check('box: HTML in a node name is text in the dialog', false !== strpos($body['dialog'], wrwEscaped(WRW_IMG)) && false === stripos($body['dialog'], '<img'));
list(, $body) = $box('image', 2);
$t->check('box of an image: only the nodes of its groups', wrwHas($body, 'node-one') && !wrwHas($body, WRW_IMG));
list(, $body) = $box('image', 3);
$t->check('box of an image in two groups: the nodes of both', wrwHas($body, 'node-one') && wrwHas($body, WRW_IMG));
wrwSeed($pdo);
$box();
$t->check('box: it is a pure read', WRW_START === wrwSwitches($pdo) && '0' === wrwOne($pdo, 'SELECT COUNT(*) FROM `auditLog`'));

// Without storagenode.view: the same answer with nodes and without.
wrwUser(['winpe.view', 'winpe.edit', 'storagenode.edit']);
list($status, $body) = $box();
$t->check('box without storagenode.view: the server lines', 200 === $status && wrwHas($body, 'Web address and TLS pin') && wrwHas($body, 'PHP upload limit'));
$t->check(
    'box without storagenode.view: no node, and the sentence',
    !wrwHas($body, 'node-') && !wrwHas($body, WRW_IMG) && wrwHas($body, $others) && '' === $body['plan'] && '' === $body['dialog']
);
/** The part of the box after the server lines. */
$nodesPart = static function (array $body): string {
    return (string)strstr((string)$body['content'], '</ul>');
};
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` <> 1');
list(, $fewer) = $box();
$pdo->exec('DELETE FROM `nfsGroupMembers`');
list(, $none) = $box();
$t->check(
    'box without storagenode.view: it does not tell how many nodes there are, or if there are any',
    '' !== $nodesPart($body) && $body === $fewer && $nodesPart($body) === $nodesPart($none)
);

// With storagenode.view, and a plugin that hides nodes.
wrwSeed($pdo);
wrwUser(['winpe.view', 'winpe.edit', 'storagenode.view', 'storagenode.edit']);
$GLOBALS['wrw_hidden'] = ['storagenode' => [2]];
list(, $body) = $box();
$t->check(
    'box: a node out of scope is not named, and the box says that others exist',
    wrwHas($body, 'node-one') && !wrwHas($body, 'node-two') && wrwHas($body, $others) && '1:serveHttps+acceptUpload' === $body['plan']
);
$GLOBALS['wrw_hidden'] = ['storagenode' => [1, 2, 3, 5]];
list(, $body) = $box();
$t->check('box: every node hidden: no name', !wrwHas($body, 'node-') && wrwHas($body, $others) && '' === $body['plan']);

// Who gets a plan, and who gets a link.
$GLOBALS['wrw_hidden'] = [];
foreach ([
    'without storagenode.edit' => ['winpe.view', 'winpe.edit', 'storagenode.view'],
    'without winpe.edit' => ['winpe.view', 'storagenode.view', 'storagenode.edit'],
] as $who => $perms) {
    wrwUser($perms);
    list(, $body) = $box();
    $t->check("box $who: the nodes, and no plan", wrwHas($body, 'node-one') && '' === $body['plan'] && '' === $body['dialog']);
}
$pdo->exec('UPDATE `winpeMedia` SET `wpmWimImaging` = 0');
wrwUser(['image.view', 'storagenode.view']);
list(, $body) = $box('image', 2);
$t->check('box: no link to a page that the user may not open', wrwHas($body, 'WinPE boot media') && false === strpos($body['content'], '?node=winpe'));
wrwUser(['image.view', 'storagenode.view', 'winpe.view']);
list(, $body) = $box('image', 2);
$t->check('box: a link to a page that the user may open', false !== strpos($body['content'], 'href="?node=winpe"'));

// A read that fails, and no node.
wrwSeed($pdo);
wrwUser();
$pdo->exec('RENAME TABLE `nfsGroupMembers` TO `nfsGroupMembers_gone`');
list($status, $body) = $box();
$pdo->exec('RENAME TABLE `nfsGroupMembers_gone` TO `nfsGroupMembers`');
$t->check(
    'box: nodes that cannot be read: Could not check, never Ready, and no plan',
    200 === $status && false !== strpos($nodesPart($body), 'Could not check')
    && false === strpos($nodesPart($body), 'Ready') && '' === $body['plan']
);
$pdo->exec('DELETE FROM `nfsGroupMembers`');
list(, $body) = $box();
$t->check('box: no node at all is missing', wrwHas($body, 'There is no enabled storage node.'));
list(, $body) = $box('image', 2);
$t->check('box of an image: its groups have no node', wrwHas($body, 'There is no enabled storage node for this image.'));

// An edition: the nodes of its owner, for a deploy only.
wrwSeed($pdo);
list($status, $body) = $box('image', 4);
$t->check(
    'box of an edition: the nodes of its owner, with no capture line and no acceptUpload in the plan: ' . $body['plan'],
    200 === $status && wrwHas($body, 'node-one') && !wrwHas($body, WRW_IMG) && !wrwHas($body, 'Accept captures over HTTPS')
    && !wrwHas($body, 'takes captures') && !wrwHas($body, 'Takes captures') && '1:serveHttps,2:serveHttps' === $body['plan']
);
$t->check('box of an edition: it does not name the image that holds the file', !wrwHas($body, 'w2'));
// A user who may not see the owner cannot deploy the edition.
wrwUser(['image.view', 'image.edit', 'storagenode.view', 'storagenode.edit']);
$GLOBALS['wrw_hidden'] = ['image' => [2]];
foreach (['getWimReadiness', 'wimturnonPost'] as $method) {
    list($status) = wrwAsk('image', $method, 4, ['plan' => '1:serveHttps,2:serveHttps']);
    $t->check("$method of an edition whose owner is hidden: 404 (got $status)", 404 === $status && WRW_START === wrwSwitches($pdo));
}
$GLOBALS['wrw_hidden'] = [];
list($status) = $box('image', 4);
$t->check("box of an edition whose owner is not hidden: 200 (got $status)", 200 === $status);
wrwUser();

// An image with no box, and an image page that names no image.
wrwSeed($pdo);
foreach ([
    'a Partclone image' => ['image', 1], 'no image' => ['image', 0]
] as $what => list($on, $objectID)) {
    foreach (['getWimReadiness', 'wimturnonPost'] as $method) {
        list($status) = wrwAsk($on, $method, $objectID, ['plan' => WRW_PLAN]);
        $t->check("$method of $what: 404 (got $status)", 404 === $status && WRW_START === wrwSwitches($pdo));
    }
}

// The Overview asks with no ID: the answer is about the server.
wrwSeed($pdo);
wrwUser();
list($status, $body) = $box('winpe', 0);
$t->check('box with no ID: the answer of a media: ' . json_encode($body), 200 === $status && $box() === [200, $body] && WRW_PLAN === $body['plan']);
$pdo->exec('DELETE FROM `winpeMedia`');
list($status, $body) = $box('winpe', 0);
$t->check(
    'box with no ID and no media at all: the nodes, and the media is missing',
    200 === $status && wrwHas($body, 'node-one') && wrwHas($body, 'No complete WinPE media is set to "Use for WIM imaging".')
);
$turnOn = static function (string $plan = WRW_PLAN): int {
    return wrwAsk('winpe', 'wimturnonPost', 0, ['plan' => $plan])[0];
};
wrwUser(['winpe.view', 'winpe.edit', 'storagenode.view']);
$status = $turnOn();
$t->check("button with no ID, without storagenode.edit: 403, nothing changed (got $status)", 403 === $status && WRW_START === wrwSwitches($pdo));
wrwUser(['winpe.view', 'winpe.edit', 'storagenode.view', 'storagenode.edit']);
$GLOBALS['wrw_hidden'] = ['storagenode' => [2]];
list(, $body) = $box('winpe', 0);
$t->check(
    'box with no ID: a node out of scope is not named and not in the plan',
    !wrwHas($body, 'node-two') && wrwHas($body, $others) && '1:serveHttps+acceptUpload' === $body['plan']
);
$status = $turnOn();
$t->check("button with no ID: a plan with a node out of scope is 403, nothing changed (got $status)", 403 === $status && WRW_START === wrwSwitches($pdo));
$status = $turnOn('1:serveHttps+acceptUpload');
$t->check(
    "button with no ID: the plan of the user changes only its node (got $status, " . wrwSwitches($pdo) . ')',
    202 === $status && '11,00,00,00,11' === wrwSwitches($pdo)
);
wrwSeed($pdo);
wrwUser();

// ---------------------------------------------------------- 4. the edit pages

/** The edit page as the browser gets it. */
$render = static function (string $node, int $id): \DOMDocument {
    efdRequest($node, '', []);
    $GLOBALS['id'] = $id;
    ob_start();
    try {
        wrwPage($node)->edit();
    } finally {
        $out = (string)ob_get_clean();
    }
    return efdParse($out);
};
// $node and $id at this level are globals that a page writes.
foreach (['winpe' => 1, 'image' => 2] as $on => $objectID) {
    wrwUser();
    $doc = $render($on, $objectID);
    $card = $doc->getElementById('wim-readiness');
    $t->check(
        "$on page: the box is there, with no result",
        null !== $card && false !== strpos($card->textContent, 'Loading') && false === strpos($card->textContent, 'node-')
    );
    $forms = 0;
    for ($el = $card; $el instanceof \DOMElement; $el = $el->parentNode) {
        $forms += (int)('form' === $el->tagName);
    }
    $t->check("$on page: the box is not in a form", 0 === $forms);
    $t->check(
        "$on page: the dialog and the button are there",
        null !== $doc->getElementById('wim-readiness-modal') && null !== $doc->getElementById('wim-readiness-open')
    );
    wrwUser(["$on.view", "$on.edit", 'storagenode.view']);
    $doc = $render($on, $objectID);
    $t->check(
        "$on page without storagenode.edit: the box, and no button",
        null !== $doc->getElementById('wim-readiness') && null === $doc->getElementById('wim-readiness-open')
        && null === $doc->getElementById('wim-readiness-modal')
    );
}
wrwUser();
$t->check('image page of a Partclone image: no box', null === $render('image', 1)->getElementById('wim-readiness'));
$t->check('image page of an edition: the box', null !== $render('image', 4)->getElementById('wim-readiness'));
wrwUser(['image.view', 'image.edit', 'storagenode.view', 'storagenode.edit']);
$GLOBALS['wrw_hidden'] = ['image' => [2]];
$doc = $render('image', 4);
$t->check(
    'image page of an edition whose owner is hidden: no box and no dialog',
    null === $doc->getElementById('wim-readiness') && null === $doc->getElementById('wim-readiness-modal')
);
wrwSeed($pdo);
wrwUser();
foreach (['winpe' => 1, 'image' => 2] as $on => $objectID) {
    $card = $render($on, $objectID)->getElementById('wim-readiness');
    $t->check(
        "$on page: the requests of the box name the object",
        "?node=$on&id=$objectID&sub=getWimReadiness" === $card->getAttribute('data-url')
        && "?node=$on&id=$objectID&sub=wimturnon" === $card->getAttribute('data-send')
    );
}

// ------------------------------------- 5. the Overview, against the real tables

// tests/winpe-overview-page.test.php holds its rules, on SQLite.
$pdo->exec("INSERT INTO `winpeMedia` (`wpmID`, `wpmName`, `wpmWimImaging`) VALUES (2, '50% done', 1), (3, '500 done', 0)");
$pdo->exec("DELETE FROM `pxeMenu`");
$pdo->exec("INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeWinpeID`) VALUES (21, 'fog.winpe.1', 1), (22, 'tools', 1), (23, 'other', NULL)");
$_GET = ['search' => '50%'];
list($status, $body) = wrwAsk('winpe', 'getOverviewMedia', 0);
$_GET = [];
$t->check(
    'Overview: a search with % is a literal match: ' . json_encode($body),
    200 === $status && false === $body['more']
    && [['id' => 2, 'name' => '50% done', 'missing' => 3, 'badgeClass' => 'text-bg-warning']] === $body['media']
);
list($status, $body) = wrwAsk('winpe', 'getOverview', 1);
$t->check(
    'Overview: the summary has the entries of the media, and says that a WIM task boots it: ' . json_encode($body),
    200 === $status && false !== strpos($body['content'], '<a href="?node=ipxe&sub=edit&id=21">fog.winpe.1</a>')
    && false !== strpos($body['content'], '<a href="?node=ipxe&sub=edit&id=22">tools</a>') && !wrwHas($body, 'other')
    && wrwHas($body, 'A WIM deploy or capture task boots this media now.')
);
list(, $body) = wrwAsk('winpe', 'getOverview', 2);
$t->check('Overview: a flagged media with no file boots no WIM task', wrwHas($body, 'A WIM deploy or capture task does not boot this media now.'));

$t->finish();
