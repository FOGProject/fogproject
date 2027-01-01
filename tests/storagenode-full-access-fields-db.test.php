<?php
/**
 * Only a user with full access creates a storage node or changes its paths,
 * address, web root or sign-in fields. No one puts the snapin path in a
 * folder of FOG's own code.
 *
 * StorageNode::save() holds the rule, so the REST half here drives the real
 * router (create, edit, bulk edit) and the model half drives what the edit
 * page and the import call.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/storagenode-full-access-fields-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\FOGController;
use FOG\Items\StorageNode;
use FOG\Items\User;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage node full access fields: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$columns = [
    'ngmMemberName' => 'node',
    'ngmMemberDescription' => '',
    'ngmIsMasterNode' => '0',
    'ngmGroupID' => '1',
    'ngmIsEnabled' => '1',
    'ngmRootPath' => '/images',
    'ngmFTPPath' => '/images',
    'ngmSnapinPath' => '/opt/fog/snapins',
    'ngmSSLPath' => '/opt/fog/pki/client',
    'ngmHostname' => '192.0.2.1',
    'ngmMaxClients' => '10',
    'ngmUser' => 'fogproject',
    'ngmPass' => 'stored',
    'ngmKey' => 'nodekey',
    'ngmWebroot' => '/fog/',
    'ngmBandwidthLimit' => '0'
];
$insert = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `' . implode('`,`', array_keys($columns)) . '`) VALUES (?'
    . str_repeat(', ?', count($columns)) . ')'
);
$reset = static function () use ($pdo, $insert, $columns) {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $pdo->exec('DELETE FROM `auditLog`');
    $insert->execute(array_merge([1], array_values($columns)));
    $insert->execute(
        array_merge([2], array_values(array_merge($columns, ['ngmMemberName' => 'node2', 'ngmHostname' => '192.0.2.2'])))
    );
};
$rows = static function () use ($pdo) {
    return $pdo->query('SELECT * FROM `nfsGroupMembers` ORDER BY `ngmID`')->fetchAll(\PDO::FETCH_ASSOC);
};
$denied = static function () use ($pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'access.inline' AND `alPermission` = '*'"
    )->fetchColumn();
};
$limited = 'storagenode.view,storagenode.create,storagenode.edit';
$call = static function ($method, $path, $body, $perms) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, '/fog/' . $path, json_encode($body), ['SNAP_PERMS' => $perms]);
};

// --- the REST routes ---------------------------------------------------------
$new = [
    'name' => 'new', 'ip' => '192.0.2.9', 'path' => '/images', 'ftppath' => '/images',
    'snapinpath' => '/opt/fog/snapins', 'sslpath' => '/opt/fog/ssl', 'user' => 'u', 'pass' => 'p',
    'storagegroupID' => 1
];
$reset();
$before = $rows();
$r = $call('POST', 'storagenode', $new, $limited);
$t->check(
    'POST by a limited user is 403, stores nothing and is audited, got ' . $r['status'],
    403 === $r['status'] && $before === $rows() && 1 === $denied()
);
// 192.0.2.2 is the address of node 2. Only full access learns that it is used.
foreach ([$limited => 403, '*' => 400] as $perms => $status) {
    $r = $call('POST', 'storagenode', ['replicationIP' => '192.0.2.2'] + $new, $perms);
    $t->check(
        "POST with the address of another node by '$perms' is $status, got " . $r['status'],
        $status === $r['status'] && $before === $rows()
    );
}
// 192.0.2.2 is the address of node 2. Only full access learns that it is used
// (#4688).
foreach ([$limited => 403, '*' => 409] as $perms => $status) {
    foreach (['POST' => 'storagenode', 'PUT' => 'storagenode/1'] as $method => $path) {
        $body = 'POST' === $method ? ['ip' => '192.0.2.2'] + $new : ['ip' => '192.0.2.2', 'pass' => 'stored'];
        $r = $call($method, $path, $body, $perms);
        $t->check(
            "$method with the address of another node by '$perms' is $status, got " . $r['status'],
            $status === $r['status'] && $before === $rows()
        );
    }
}
// Another error in the body does not tell it either.
foreach (['192.0.2.2', '192.0.2.99'] as $ip) {
    $r = $call('POST', 'storagenode', ['name' => 'new', 'ip' => $ip], $limited);
    $t->check("POST of only a name and $ip by a limited user is 400, got " . $r['status'], 400 === $r['status']);
    $r = $call('PUT', 'storagenode/1', ['ip' => $ip, 'pass' => 'stored', 'tlsPin' => 'x'], $limited);
    $t->check("PUT of $ip and a field of the server by a limited user is 403, got " . $r['status'], 403 === $r['status']);
    $r = $call('POST', 'storagenode', ['name' => 'new', 'replicationIP' => $ip], $limited);
    $t->check("POST of only a name and the replication address $ip by a limited user tells nothing, got " . $r['status'], 400 === $r['status']
        && false === strpos($r['body'], 'already uses'));
    $r = $call('PUT', 'storagenode/1', ['replicationIP' => $ip, 'pass' => 'stored', 'tlsPin' => 'x'], $limited);
    $t->check("PUT of the replication address $ip and a field of the server by a limited user names that field only, got " . $r['status'],
        400 === $r['status'] && ['tlsPin'] === array_column(json_decode($r['body'], true)['errors'] ?? [], 'field'));
}
$r = $call('POST', 'storagenode', $new, '*');
$t->check(
    'POST with full access is stored, got ' . $r['status'] . ' ' . substr($r['body'], 0, 200),
    $r['status'] >= 200 && $r['status'] < 300 && 3 === count($rows())
);

$edits = [
    ['path' => '/other'],
    ['ftppath' => '/other'],
    ['snapinpath' => '/other'],
    ['sslpath' => '/other'],
    ['webroot' => '/other'],
    ['replicationIP' => '198.51.100.7'],
    ['ip' => '192.0.2.7', 'pass' => 'stored'],
    ['user' => 'root', 'pass' => 'stored'],
    ['pass' => 'other'],
    ['key' => 'other'],
];
foreach ($edits as $body) {
    $field = (string)key($body);
    $reset();
    $before = $rows();
    $r = $call('PUT', 'storagenode/1', $body, $limited);
    $t->check(
        "PUT $field by a limited user is 403, changes nothing and is audited, got " . $r['status'],
        403 === $r['status'] && $before === $rows() && 1 === $denied()
    );
    $r = $call('PUT', 'storagenode/1', $body, '*');
    $t->check(
        "PUT $field with full access is stored, got " . $r['status'],
        200 === $r['status'] && $before !== $rows()
    );
}
$reset();
$before = $rows();
$r = $call('PUT', 'storagenode/join', ['ids' => [1, 2], 'path' => '/other'], $limited);
$t->check(
    'the bulk edit of a path is 403, changes no node and keeps its audit row, got ' . $r['status'],
    403 === $r['status'] && $before === $rows() && 1 === $denied()
);
// The access answer goes before the one for an empty setting (#4571).
$reset();
$before = $rows();
$r = $call('PUT', 'storagenode/1', ['path' => '/other', 'ftppath' => ''], $limited);
$t->check(
    'a refused path beside an emptied setting is 403 and audited, got ' . $r['status'],
    403 === $r['status'] && $before === $rows() && 1 === $denied()
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPass` = '' WHERE `ngmID` = 1");
$r = $call('PUT', 'storagenode/1', ['description' => 'x'], $limited);
$t->check('a limited user cannot repair a broken node: 403, got ' . $r['status'], 403 === $r['status']);
$reset();
$free = [
    'name' => 'renamed', 'description' => 'text', 'bandwidth' => 5, 'maxClients' => 3,
    'isEnabled' => 0, 'isGraphEnabled' => 0
];
$r = $call('PUT', 'storagenode/1', $free, $limited);
$row = $rows()[0];
$t->check(
    'the other fields stay free for a limited user, got ' . $r['status'],
    200 === $r['status'] && 'renamed' === $row['ngmMemberName'] && '3' === (string)$row['ngmMaxClients']
);
$r = $call('PUT', 'storagenode/join', ['ids' => [1, 2], 'maxClients' => 7], $limited);
$t->check(
    'a bulk edit of a free field is stored, got ' . $r['status'],
    202 === $r['status'] && ['7', '7'] === array_map('strval', array_column($rows(), 'ngmMaxClients'))
);
$r = $call(
    'PUT',
    'storagenode/1',
    ['description' => 'again', 'path' => '/images/', 'ip' => '192.0.2.1', 'webroot' => '/fog', 'user' => 'fogproject'],
    $limited
);
$t->check('the values the client read, sent back, are no change, got ' . $r['status'], 200 === $r['status']);

// --- the snapin path, for a full-access caller too ---------------------------
$reset();
$before = $rows();
$r = $call('PUT', 'storagenode/1', ['snapinpath' => dirname(__DIR__) . '/packages/web/management'], '*');
$t->check(
    'a snapin path in the web folder is 400 with full access, got ' . $r['status'],
    400 === $r['status'] && $before === $rows()
);

// --- the model, as the page, the import and the services call it -------------
FogTestHarness::boot('storagenode-full-access-fields-db');
$bound = wsafePdo($db);
$bound->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$bound->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
efdBind($bound, $db);
$as = static function ($perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
};
$code = static function (callable $save) {
    try {
        $save();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$snapin = static function ($path) use ($code) {
    return $code(static function () use ($path) {
        (new StorageNode(1))->set('snapinpath', $path)->save();
    });
};
$as('*');
$link = sys_get_temp_dir() . '/fog-snapinlink-' . getmypid();
symlink(rtrim(BASEPATH, '/'), $link);
$web = rtrim(BASEPATH, '/');
foreach ([
    $web, $web . '/', $web . '/management/new', $web . '/../web/management', '/x/..' . $web, $link, $link . '/new',
    FOG_PLUGIN_DIR, FOG_BASE_DIR . '/service', FOG_BASE_DIR . '/utils/x', FOG_BASE_DIR . '//lib/', FOG_BASE_DIR . '/bin',
    dirname($web), FOG_BASE_DIR, '/', '//', FOG_SESSION_DIR, FOG_CACHE_DIR . '/plugin-staging', FOG_PKI_DIR . '/secrets',
    FOG_BASE_DIR . '/.fogvlans.d', FOG_BASE_DIR . '/agent/versions', FOG_BASE_DIR . '/customizations', FOG_BASE_DIR . '/firmware',
    FOG_BASE_DIR . '/fos-scripts', FOG_BASE_DIR . '/ipxe', FOG_BASE_DIR . '/log', FOG_BASE_DIR . '/nodecert-staging',
    FOG_BASE_DIR . '/pkiadmin-staging', FOG_BASE_DIR . '/reporting', FOG_BASE_DIR . '/secureboot',
    FOG_BASE_DIR . '/secureboot-staging', FOG_BASE_DIR . '/softwarecache', FOG_BASE_DIR . '/softwarecache-work', FOG_BASE_DIR . '/winpe/1'
] as $path) {
    $reset();
    $got = $snapin($path);
    $t->check("the snapin path $path is refused with 400, got $got", 400 === $got);
}
unlink($link);
foreach ([
    '/images', '/images/snapins', '/opt/fog/ssl', '/opt/fog/snapins/ssl', FOG_BASE_DIR . '/snapins2',
    FOG_BASE_DIR . '/service2', FOG_BASE_DIR . '/packages', '/srv/snapins', $web . '-snapins', ''
] as $path) {
    $reset();
    $got = $snapin($path);
    $t->check("the snapin path '$path' is stored, got $got", 0 === $got);
}
// The import adds nodes through save() too.
$rowsIn = [['name' => 'in', 'ip' => '192.0.2.60', 'path' => '/a', 'ftppath' => '/a', 'user' => 'u', 'pass' => 'p', 'storagegroupID' => 1]];
$import = static function () use ($rowsIn) {
    list(, $body) = \FOG\Router\Route::importExportPage('storagenode', 'import')->importText(
        json_encode(['format' => 'fog-export', 'version' => 1, 'type' => 'storagenode', 'rows' => $rowsIn]),
        true
    );
    return json_encode($body);
};
$reset();
$before = $rows();
$as($limited);
$got = $import();
$t->check("an import by a limited user adds no node and is audited, got $got", $before === $rows() && 1 === $denied() && false !== strpos($got, 'Only a user with full access'));
$as('*');
$got = $import();
$t->check("an import with full access adds the node, got $got", 3 === count($rows()));
// A row that already holds such a path still saves its other fields.
$reset();
$pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmSnapinPath` = ? WHERE `ngmID` = 1')->execute([$web]);
$got = $code(static function () {
    (new StorageNode(1))->set('description', 'kept')->save();
});
$t->check("a stored path is not refused again, got $got", 0 === $got && 'kept' === $rows()[0]['ngmMemberDescription']);

// A page that still shows an older path does not count as a change of it.
$as($limited);
$reset();
$node = new StorageNode(1);
$shown = static function ($model, array $fields) {
    $model->setEditBaseline(array_map([FOGController::class, 'editHash'], $fields));
};
$shown($node, ['path' => '/older']);
$got = $code(static function () use ($node) {
    $node->set('path', '/older')->set('description', 'mine')->save();
});
$t->check(
    "a path the user did not touch is no change, got $got",
    0 === $got && '/images' === $rows()[0]['ngmRootPath'] && 'mine' === $rows()[0]['ngmMemberDescription']
);
// '', '0' and NULL are one value.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmKey` = '' WHERE `ngmID` = 1");
foreach (['0', null, ''] as $empty) {
    $got = $code(static function () use ($empty) {
        (new StorageNode(1))->set('key', $empty)->save();
    });
    $t->check('an empty key spelled ' . json_encode($empty) . " is no change, got $got", 0 === $got);
}
// An id that names no row is a create, not an edit.
$before = $rows();
$got = $code(static function () {
    (new StorageNode())->set('id', 77)->set('name', 'x')->set('ip', '192.0.2.77')
        ->set('path', '/a')->set('ftppath', '/a')->set('user', 'u')->set('pass', 'p')->save();
});
$t->check("an unknown id is refused as a create, got $got", 403 === $got && $before === $rows());

// A service or a node registration has no signed-in user.
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
$got = $code(static function () {
    (new StorageNode(1))->set('ip', '192.0.2.50')->save();
});
$t->check("a run with no user still moves a node, got $got", 0 === $got && '192.0.2.50' === $rows()[0]['ngmHostname']);

$t->finish();
