<?php
/**
 * The Fix buttons of Remote FOG Servers Test, against a scratch database
 * (#3043, slices B and C).
 *
 * The REAL page (FOG\Pages\RemoteServerManagement) and the REAL database. Test
 * names a Fix for a local prerequisite: image replication off, the master
 * node not serving images over HTTPS, Chunk index off while an image pulls
 * each new generation. Each Fix is a write, so each one is held to two
 * permissions, and writes nothing without both.
 *
 * THE RISK. A Fix is a button on a page that needs only remoteserver.edit. A
 * holder of remoteserver.edit without settings.edit would turn a global
 * switch on, and one without storagenode.edit would change a node. Also a
 * Fix that wrote a node named in the request would reach any node. This pins:
 *
 *  - the sub map: the three fix subs need remoteserver.edit on both verbs, and
 *    a GET of each answers 405 and writes nothing;
 *  - Test names an action only for a user who holds remoteserver.edit AND the
 *    permission of the write, and keeps the text and the link for everyone;
 *  - fixreplication: both keys 0 -> 1, the flush marker the daemons read is
 *    raised, a missing row is not written, a second click writes nothing;
 *  - without settings.edit: 403, both keys stay 0, one DENIED audit row;
 *  - fixservehttps: only the local master of the server's group goes 0 -> 1,
 *    a posted node id changes nothing, no local master is 409, without
 *    storagenode.edit is 403;
 *  - Test shows the Serve images over HTTPS line, warn at 0 and ok at 1;
 *  - chunk index: a warning with the action only while a link of the server
 *    is Auto and the setting is off; fixchunkindex sets 1; a missing row is
 *    409 and writes nothing.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: php tests/remote-server-fix-db.test.php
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

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP remote server fix DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/remote-pull-fixture.php';

use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Pages\RemoteServerManagement;

$ctx = rpfBoot('rsfix');
require_once __DIR__ . '/lib/remote-server-page-classes.php';
$t = new FogChecks();
$pdo = $ctx['pdo'];
$root = $ctx['root'];
$pdo->exec("SET SESSION sql_mode = ''");

// The world: group 1 with a master on this machine and a second node, group 2
// with a master elsewhere. Every node starts with serveHttps 0.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$member = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, '
    . '`ngmHostname`, `ngmIsEnabled`, `ngmUser`, `ngmPass`, `ngmServeHttps`) VALUES (?, ?, ?, ?, ?, ?, \'1\', \'u\', \'p\', 0)'
);
$member->execute(['master1', '1', 1, $root, $root, '10.254.254.1']);
$member->execute(['other1', '0', 1, '/o', '/o', '10.254.254.5']);
$member->execute(['master2', '1', 2, '/elsewhere', '/elsewhere', '10.254.254.99']);
FogTestHarness::setStatic('FOGBase', 'ips', ['10.254.254.1']);
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
$pdo->exec(
    "INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`, `rsStorageGroupID`) "
    . "VALUES (1, 'src', 'https://src.example.test/fog', 1)"
);
$nodeID = function (string $name) use ($pdo): int {
    $st = $pdo->prepare('SELECT ngmID FROM nfsGroupMembers WHERE ngmMemberName = ?');
    $st->execute([$name]);
    return (int)$st->fetchColumn();
};
$master1 = $nodeID('master1');
$other1 = $nodeID('other1');
$master2 = $nodeID('master2');

$setting = $pdo->prepare(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) "
    . "VALUES (?, '', ?, 'Test')"
);
// Sets a setting in the database, and drops this process's cached copy.
$putSetting = function (string $key, ?string $value) use ($pdo, $setting) {
    $pdo->prepare('DELETE FROM `globalSettings` WHERE `settingKey` = ?')->execute([$key]);
    if (null !== $value) {
        $setting->execute([$key, $value]);
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
};
$valueOf = function (string $key) use ($pdo) {
    $st = $pdo->prepare('SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = ?');
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return false === $v ? null : (string)$v;
};
$resetSettings = function () use ($putSetting) {
    foreach (['SYNCREPLICATORGLOBALENABLED', 'SYNCREPLICATORIMAGESENABLED', 'IMAGECHUNKINDEX', 'IMAGEVERIFYGLOBALENABLED'] as $key) {
        $putSetting($key, '0');
    }
};
$resetSettings();
$serve = function (int $id) use ($pdo): int {
    return (int)$pdo->query("SELECT ngmServeHttps FROM nfsGroupMembers WHERE ngmID = $id")->fetchColumn();
};

$setPerms = function (array $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $perms]);
};
$actAs = function (int $id) {
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($id));
};
$call = function (string $method, array $post = [], array $get = []) {
    efdRequest('remoteserver', '', $post);
    $_GET = $get;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    $GLOBALS['filter_input_fixture'][INPUT_GET] = $get;
    ob_start();
    try {
        (new RspPage())->{$method}();
        ob_end_clean();
        return [0, []];
    } catch (RspSent $sent) {
        ob_end_clean();
        return [$sent->status, $sent->body];
    }
};
$deniedRows = function (string $perm) use ($pdo): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM `auditLog` WHERE `alPermission` = ? AND `alOutcome` = 'denied'");
    $st->execute([$perm]);
    return (int)$st->fetchColumn();
};
$flush = FOG_CACHE_DIR . DS . '.settings_cache_flush';
$checkOf = function (array $body, string $needle): ?array {
    foreach ((array)($body['data'] ?? []) as $c) {
        if (false !== strpos((string)$c['message'], $needle)) {
            return $c;
        }
    }
    return null;
};
$ok = function ($status): bool {
    return in_array($status, [200, 202], true);
};

// 1. The sub map, and a GET writes nothing.
$overrides = (array)(new \ReflectionClass(Authorization::class))->getConstant('SUB_OVERRIDES');
$map = (array)($overrides['remoteserver'] ?? []);
$wrong = [];
foreach (['fixreplication', 'fixservehttps', 'fixchunkindex'] as $sub) {
    foreach ([false, true] as $isPost) {
        if ('remoteserver.edit' !== Authorization::resolvePagePermission('remoteserver', $sub, $isPost)
            || 'remoteserver.edit' !== ($map[$sub] ?? '')
        ) {
            $wrong[] = $sub . ($isPost ? ' POST' : ' GET');
        }
    }
}
$t->check('the three fix subs need remoteserver.edit on both verbs: ' . implode(',', $wrong), [] === $wrong);

$actAs(2);
$setPerms(['remoteserver.view', 'remoteserver.edit', 'settings.edit', 'storagenode.edit']);
// The GET anchor answers through FOGPagePost::methodNotAllowed(), which calls
// the base jsonSend() and exits, so a call here would end the test. Read the
// anchor's own source instead: it is one line, and it is that call.
$bad = [];
foreach (['fixreplication', 'fixservehttps', 'fixchunkindex', 'replicationtoken'] as $method) {
    $ref = new \ReflectionMethod(RemoteServerManagement::class, $method);
    $lines = array_slice(
        (array)file($ref->getFileName()),
        $ref->getStartLine() - 1,
        $ref->getEndLine() - $ref->getStartLine() + 1
    );
    $src = preg_replace('/\s+/', ' ', implode('', $lines));
    if (!$ref->isPublic()
        || 1 !== preg_match('/\{ self::methodNotAllowed\(\); \}$/', trim((string)$src))
    ) {
        $bad[] = $method;
    }
}
$t->check('the GET anchor of each new sub only calls methodNotAllowed(): ' . implode(',', $bad), [] === $bad);

// 2. Test names the action only for a user who may make the write.
$setPerms(['remoteserver.view', 'remoteserver.edit', 'settings.edit']);
list($status, $body) = $call('testServer', [], ['id' => 1]);
$off = $checkOf($body, 'Image replication is off');
$t->check(
    'test: replication off, with remoteserver.edit + settings.edit: action is replication',
    200 === $status && null !== $off && 'replication' === $off['action']
);
$t->check(
    'test: the fix text and the link stay beside the action',
    null !== $off && '' !== $off['fix'] && false !== strpos($off['link'], 'search=SYNCREPLICATORGLOBALENABLED')
);
$setPerms(['remoteserver.view', 'remoteserver.edit']);
list(, $body) = $call('testServer', [], ['id' => 1]);
$off = $checkOf($body, 'Image replication is off');
$t->check(
    'test: without settings.edit the action is empty and the link stays',
    null !== $off && '' === $off['action'] && false !== strpos($off['link'], 'search=SYNCREPLICATORGLOBALENABLED')
);
$setPerms(['remoteserver.view', 'settings.edit']);
list(, $body) = $call('testServer', [], ['id' => 1]);
$off = $checkOf($body, 'Image replication is off');
$t->check('test: without remoteserver.edit the action is empty', null !== $off && '' === $off['action']);

// 3. fixreplication.
$setPerms(['remoteserver.edit', 'settings.edit']);
@unlink($flush);
list($status, $body) = $call('fixreplicationPost', ['id' => 1]);
$t->check(
    'fixreplication: both keys go 0 -> 1: ' . json_encode([$status, $body]),
    $ok($status) && '1' === $valueOf('SYNCREPLICATORGLOBALENABLED') && '1' === $valueOf('SYNCREPLICATORIMAGESENABLED')
);
$t->check('fixreplication: the flush marker the daemons read was raised', is_file($flush));
@unlink($flush);
list($status, $body) = $call('fixreplicationPost', ['id' => 1]);
$t->check(
    'fixreplication: a second click writes nothing and raises no marker',
    $ok($status) && !is_file($flush) && false !== strpos((string)($body['msg'] ?? ''), 'already')
);
list($status) = $call('fixreplicationPost', ['id' => 999]);
$t->check('fixreplication: a server that does not exist is 404', 404 === $status);

$resetSettings();
$setPerms(['remoteserver.edit']);
$before = $deniedRows('settings.edit');
list($status) = $call('fixreplicationPost', ['id' => 1]);
$t->check(
    'fixreplication: without settings.edit the answer is 403 and both keys stay 0',
    403 === $status && '0' === $valueOf('SYNCREPLICATORGLOBALENABLED') && '0' === $valueOf('SYNCREPLICATORIMAGESENABLED')
);
$t->check('fixreplication: and one DENIED row names settings.edit', $before + 1 === $deniedRows('settings.edit'));

// A missing row counts as on: it is skipped, never created. A value of 1 or
// more counts as on and is left alone.
$setPerms(['remoteserver.edit', 'settings.edit']);
$putSetting('SYNCREPLICATORIMAGESENABLED', null);
$putSetting('SYNCREPLICATORGLOBALENABLED', '0');
$call('fixreplicationPost', ['id' => 1]);
$t->check(
    'fixreplication: a missing row is not written',
    '1' === $valueOf('SYNCREPLICATORGLOBALENABLED') && null === $valueOf('SYNCREPLICATORIMAGESENABLED')
);
$putSetting('SYNCREPLICATORGLOBALENABLED', '2');
$putSetting('SYNCREPLICATORIMAGESENABLED', '1');
$call('fixreplicationPost', ['id' => 1]);
$t->check(
    'fixreplication: values 2 and 1 are left as they are',
    '2' === $valueOf('SYNCREPLICATORGLOBALENABLED') && '1' === $valueOf('SYNCREPLICATORIMAGESENABLED')
);
$resetSettings();

// 4. The Serve images over HTTPS line, and fixservehttps.
$setPerms(['remoteserver.view', 'remoteserver.edit', 'storagenode.edit']);
list($status, $body) = $call('testServer', [], ['id' => 1]);
$line = $checkOf($body, 'does not serve images over HTTPS');
$t->check(
    'test: the master at 0 shows the warn line with the servehttps action: ' . json_encode($line),
    200 === $status && null !== $line && 'warn' === $line['level'] && 'servehttps' === $line['action']
    && false !== strpos($line['link'], 'node=storagenode&sub=edit&id=' . $master1)
);
$setPerms(['remoteserver.view', 'remoteserver.edit']);
list(, $body) = $call('testServer', [], ['id' => 1]);
$line = $checkOf($body, 'does not serve images over HTTPS');
$t->check('test: without storagenode.edit the servehttps action is empty', null !== $line && '' === $line['action']);

$setPerms(['remoteserver.edit']);
list($status) = $call('fixservehttpsPost', ['id' => 1]);
$t->check('fixservehttps: without storagenode.edit the answer is 403 and the node stays 0', 403 === $status && 0 === $serve($master1));

$setPerms(['remoteserver.edit', 'storagenode.edit']);
list($status, $body) = $call('fixservehttpsPost', ['id' => 1, 'nodeid' => $master2, 'node' => $master2]);
$t->check(
    'fixservehttps: the local master goes 0 -> 1: ' . json_encode([$status, $body]),
    $ok($status) && 1 === $serve($master1)
);
$t->check(
    'fixservehttps: the other node of the group and the node of another group stay 0, whatever node id was posted',
    0 === $serve($other1) && 0 === $serve($master2)
);
list($status, $body) = $call('fixservehttpsPost', ['id' => 1]);
$t->check(
    'fixservehttps: a second click says it is on already',
    $ok($status) && false !== strpos((string)($body['msg'] ?? ''), 'already')
);
$setPerms(['remoteserver.view']);
list(, $body) = $call('testServer', [], ['id' => 1]);
$line = $checkOf($body, 'The master node serves images over HTTPS.');
$t->check('test: the master at 1 shows the ok line', null !== $line && 'ok' === $line['level'] && '' === $line['action']);

$pdo->exec('UPDATE nfsGroupMembers SET ngmServeHttps = 0');
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = $master1");
$setPerms(['remoteserver.edit', 'storagenode.edit']);
list($status) = $call('fixservehttpsPost', ['id' => 1]);
$t->check(
    'fixservehttps: with no local master (a disabled master is not local) the answer is 409 and nothing is written',
    409 === $status && 0 === $serve($master1) && 0 === $serve($master2)
);
$pdo->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '1' WHERE ngmID = $master1");
list($status) = $call('fixservehttpsPost', ['id' => 999]);
$t->check('fixservehttps: a server that does not exist is 404', 404 === $status);
// A plugin hides the storage group of the server, or its master node (#4174).
$manager = FogTestHarness::getStatic('FOGBase', 'HookManager');
$listeners = $manager->data;
$hiding = '';
$manager->register('OBJECT_SCOPE_CHECK', static function ($arguments) use (&$hiding) {
    /** @var string $hiding */
    if ($hiding === $arguments['node'] . ':' . $arguments['id']) {
        $arguments['allowed'] = false;
    }
});
$setPerms(['remoteserver.view', 'remoteserver.edit', 'storagenode.edit']);
$pdo->exec('UPDATE remoteServers SET rsStorageGroupID = NULL WHERE rsID = 1');
$missing = [$call('testServer', [], ['id' => 1]), $call('fixservehttpsPost', ['id' => 1])];
$pdo->exec('UPDATE remoteServers SET rsStorageGroupID = 1 WHERE rsID = 1');
foreach (['storagegroup:1', "storagenode:$master1"] as $hiding) {
    $got = $call('testServer', [], ['id' => 1]);
    if ('storagegroup:1' !== $hiding) {
        // The user can see this group, so its link stays.
        $got = json_decode(str_replace('node=storagegroup&sub=edit&id=1"', 'node=storagegroup&sub=edit&id=0"', json_encode($got, JSON_UNESCAPED_SLASHES)), true);
    }
    $t->check("test: hidden $hiding: the lines of a server with no group: " . json_encode($got), $got === $missing[0]
        && null !== $checkOf($got[1], 'is not on this machine') && false === strpos(json_encode($got), basename($root)));
    $got = $call('fixservehttpsPost', ['id' => 1]);
    $t->check("fixservehttps: hidden $hiding: the answer of a server with no group, and the node stays 0", 409 === $got[0]
        && $got === $missing[1] && 0 === $serve($master1));
}
$manager->data = $listeners;

// 5. Chunk index.
$resetSettings();
$setPerms(['remoteserver.view', 'remoteserver.edit', 'settings.edit']);
list(, $body) = $call('testServer', [], ['id' => 1]);
$t->check('chunk: a server with no Auto link gets no chunk index line', null === $checkOf($body, 'Chunk index'));
$pdo->exec(
    "INSERT INTO `remoteImages` (`riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`, `riState`, `riAuto`) "
    . "VALUES (1, 41, 5, 'idle', 0)"
);
list(, $body) = $call('testServer', [], ['id' => 1]);
$t->check('chunk: a link with Auto off gets no chunk index line', null === $checkOf($body, 'Chunk index'));
$pdo->exec('UPDATE remoteImages SET riAuto = 1');
list($status, $body) = $call('testServer', [], ['id' => 1]);
$line = $checkOf($body, 'no chunk index is built here');
$t->check(
    'chunk: an Auto link with the setting off shows the warn line with the chunkindex action: ' . json_encode($line),
    200 === $status && null !== $line && 'warn' === $line['level'] && 'chunkindex' === $line['action']
    && false !== strpos($line['link'], 'search=IMAGECHUNKINDEX')
    && false !== strpos($line['fix'], 'Turn on IMAGECHUNKINDEX, IMAGEVERIFYGLOBALENABLED here.')
);
$t->check(
    'chunk: the message names the count in the singular',
    null !== $line && false !== strpos($line['message'], '1 image of this server pulls')
);
$setPerms(['remoteserver.view', 'remoteserver.edit']);
list(, $body) = $call('testServer', [], ['id' => 1]);
$line = $checkOf($body, 'no chunk index is built here');
$t->check('chunk: without settings.edit the action is empty', null !== $line && '' === $line['action']);

$setPerms(['remoteserver.edit']);
list($status) = $call('fixchunkindexPost', ['id' => 1]);
$t->check('fixchunkindex: without settings.edit the answer is 403 and both keys stay 0', 403 === $status && '0' === $valueOf('IMAGECHUNKINDEX') && '0' === $valueOf('IMAGEVERIFYGLOBALENABLED'));
$setPerms(['remoteserver.edit', 'settings.edit']);
@unlink($flush);
list($status, $body) = $call('fixchunkindexPost', ['id' => 1]);
$t->check(
    'fixchunkindex: sets both keys to 1, names both and raises the flush marker: ' . json_encode([$status, $body]),
    $ok($status) && '1' === $valueOf('IMAGECHUNKINDEX') && '1' === $valueOf('IMAGEVERIFYGLOBALENABLED')
    && false !== strpos((string)($body['msg'] ?? ''), 'IMAGECHUNKINDEX, IMAGEVERIFYGLOBALENABLED') && is_file($flush)
);
$setPerms(['remoteserver.view']);
list(, $body) = $call('testServer', [], ['id' => 1]);
$line = $checkOf($body, 'Chunk index is on');
$t->check('chunk: with both settings on the line is ok', null !== $line && 'ok' === $line['level']);

// Image Verify builds the index, so its switch alone being off is a warning (#3602).
$putSetting('IMAGEVERIFYGLOBALENABLED', '0');
$setPerms(['remoteserver.view', 'remoteserver.edit', 'settings.edit']);
list(, $body) = $call('testServer', [], ['id' => 1]);
$line = $checkOf($body, 'no chunk index is built here');
$t->check(
    'chunk: IMAGECHUNKINDEX on and Image Verify off is a warning that names Image Verify: ' . json_encode($line),
    null !== $line && 'warn' === $line['level'] && 'chunkindex' === $line['action']
    && false !== strpos($line['link'], 'search=IMAGEVERIFYGLOBALENABLED')
    && false !== strpos($line['fix'], 'Turn on IMAGEVERIFYGLOBALENABLED here.')
);
list($status) = $call('fixchunkindexPost', ['id' => 1]);
$t->check('fixchunkindex: turns Image Verify on', $ok($status) && '1' === $valueOf('IMAGEVERIFYGLOBALENABLED'));
$putSetting('IMAGECHUNKINDEX', '0');
$putSetting('IMAGEVERIFYGLOBALENABLED', null);
list($status) = $call('fixchunkindexPost', ['id' => 1]);
$t->check('fixchunkindex: a missing Image Verify row is 409 and nothing is written', 409 === $status
    && '0' === $valueOf('IMAGECHUNKINDEX') && null === $valueOf('IMAGEVERIFYGLOBALENABLED'));
$putSetting('IMAGECHUNKINDEX', null);
$setPerms(['remoteserver.edit', 'settings.edit']);
list($status) = $call('fixchunkindexPost', ['id' => 1]);
$t->check('fixchunkindex: a missing row is 409 and no row is written', 409 === $status && null === $valueOf('IMAGECHUNKINDEX'));

$t->finish();
