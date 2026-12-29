<?php
/**
 * The image transfer routes and the transfer token check, through the real
 * router against a real scratch database (ADR 0055, slice 3a).
 *
 * Every request builds the REAL router in a php-cgi child, with a real Bearer
 * token (tests/lib/api-write-safety-db.php). It checks:
 *
 *  - a Bearer token scoped to imagetransfer.pull: GET /api/v1/imagetransfer
 *    answers 200 with a transferable flag, and POST /api/v1/imagetransfer/{id}
 *    answers 201 with the seven fields and Cache-Control: no-store, and
 *    stores a contentTransfers row that names the token's apiTokens id;
 *  - the same grant on the unversioned prefix is a 404 and stores no row;
 *  - the legacy fog-api-token pair is a 401 auth.bearer_required;
 *  - a token scoped to host.view is a 403 on both routes;
 *  - an image with no verified copy is a 409 imagetransfer.not_verified, and
 *    one verified only on a node with no serveHttps is a 409
 *    imagetransfer.no_serving_node;
 *  - a WIM image is listed and granted only for a caller whose `engines` names
 *    exactly `wim` (#3577); any other value is a 409
 *    imagetransfer.engine_unsupported with no contentTransfers row, and the
 *    box, the permission and the scope refuse it as they refuse any image;
 *  - an edition of a WIM file (#3571) is never listed or granted, and its owner
 *    is;
 *  - the default transferAllowed seam of content.php, run against the
 *    database: it holds for a live token, and it fails once the token is
 *    disabled, expired, narrowed or gone.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-imagetransfer-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// A child that runs the DEFAULT transferAllowed seam of ContentEndpoint
// against the scratch database, and prints the answer.
if ('1' === (string)getenv('TA_CHILD')) {
    FogTestHarness::boot('imagetransfer-allowed');
    $db = FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    // Owner 1 holds '*', as the router child gives it. TA_OWNER_PERMS (JSON)
    // replaces that: the owner's role then lost a permission.
    $ownerPerms = '' !== (string)getenv('TA_OWNER_PERMS')
        ? json_decode((string)getenv('TA_OWNER_PERMS'), true)
        : ['*'];
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $ownerPerms, 2 => ['*']]);
    // A listener that denies one image, as a plugin that scopes images does.
    if ('' !== (string)getenv('TA_DENY')) {
        $denied = (int)getenv('TA_DENY');
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            function ($arguments) use ($denied) {
                if ('image' === $arguments['node'] && $denied === (int)$arguments['id']) {
                    $arguments['allowed'] = false;
                }
            }
        );
    }
    $seam = \FOG\Net\ContentEndpoint::defaultIo()['transferAllowed'];
    echo 'RESULT:' . ($seam((int)getenv('TA_TOKEN'), (int)getenv('TA_IMAGE')) ? 'true' : 'false') . "\n";
    exit(0);
}
/**
 * The router child calls this before the request runs. The image definition
 * of a grant is the export row, which reads each storage group's master node,
 * and a node read asks FOGURLRequests whether the node is up. LoadGlobals
 * builds it on a live server; here a stand-in answers yes, so no test opens a
 * TCP connection.
 *
 * @param object $db The fake database of the harness.
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
        public function isAvailable($ip, $timeout = 1, $port = -1)
        {
            return [true];
        }
    });
    // A listener that denies one image to every user, as a plugin that
    // scopes images does (IT_DENY_IMAGE).
    if ('' !== (string)getenv('IT_DENY_IMAGE')) {
        $denied = (int)getenv('IT_DENY_IMAGE');
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            function ($arguments) use ($denied) {
                if ('image' === $arguments['node'] && $denied === (int)$arguments['id']) {
                    $arguments['allowed'] = false;
                }
            }
        );
    }
    // A listener that hides storage groups and nodes: class:ID, with commas.
    if ('' !== (string)getenv('IT_HIDE')) {
        $hidden = explode(',', (string)getenv('IT_HIDE'));
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            function ($arguments) use ($hidden) {
                if (in_array($arguments['node'] . ':' . $arguments['id'], $hidden, true)) {
                    $arguments['allowed'] = false;
                }
            }
        );
    }
}
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api imagetransfer db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$pin = base64_encode(hash('sha256', 'serving-node-key', true));
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'group1')");
// Node 5 serves HTTPS and is the master. Node 6 does not serve HTTPS. Neither
// address is this machine, so the pin is the stored one.
$node = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, '
    . '`ngmRootPath`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, '
    . '`ngmWebroot`, `ngmServeHttps`, `ngmTlsPin`) '
    . "VALUES (?, ?, ?, 1, '/images/', '/images/', '1', ?, 'u', 'p', 'fog', ?, ?)"
);
$node->execute([5, 'master', '1', '192.0.2.50', 1, $pin]);
$node->execute([6, 'second', '0', '192.0.2.51', 0, '']);
// Node 3 has the lowest id but is not the master, and it serves HTTPS too.
// The rule picks the primary group's master (node 5), not the lowest id.
$node->execute([3, 'lowid', '0', '192.0.2.53', 1, $pin]);
$image = $pdo->prepare(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, '
    . '`imageGeneration`, `imageAllowRemotePull`) VALUES (?, ?, ?, 1, 1, ?, ?)'
);
$image->execute([1, 'verified-img', 'img1', 2, 1]);
$image->execute([2, 'unverified-img', 'img2', 1, 1]);
$image->execute([3, 'nohttps-img', 'img3', 1, 1]);
// Image 4 is verified and servable, but its Allow remote pull box is off.
$image->execute([4, 'boxoff-img', 'img4', 1, 0]);
// Image 5 is verified on node 3 (lowest id) and on node 5 (the master).
$image->execute([5, 'order-img', 'img5', 1, 1]);
$pdo->exec("UPDATE images SET imageDateTime = '2025-03-04 05:06:07' WHERE imageID = 1");
$pdo->exec("UPDATE IGNORE images SET imageDateTime = '' WHERE imageID = 5");
$assoc = $pdo->prepare('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (?, 1, 1)');
foreach ([1, 2, 3, 4, 5] as $id) {
    $assoc->execute([$id]);
}
$verified = $pdo->prepare(
    'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`) VALUES (?, ?, ?, ?)'
);
$verified->execute([1, 5, 2, 'verified']);
$verified->execute([3, 6, 1, 'verified']);
$verified->execute([4, 5, 1, 'verified']);
$verified->execute([5, 3, 1, 'verified']);
$verified->execute([5, 5, 1, 'verified']);
$manifest = $pdo->prepare(
    'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`) '
    . "VALUES (?, ?, ?, ?, ?, '2026-12-14 08:00:00')"
);
$manifest->execute([1, 2, 'd1.img', 4000, str_repeat('a', 64)]);
$manifest->execute([1, 2, 'sub/p.img', 500, str_repeat('b', 64)]);
// An older generation of image 1, which the size must not count.
$manifest->execute([1, 1, 'old.img', 9, str_repeat('c', 64)]);
$manifest->execute([3, 1, 'd1.img', 7, str_repeat('d', 64)]);
$manifest->execute([4, 1, 'd1.img', 8, str_repeat('e', 64)]);
$manifest->execute([5, 1, 'd1.img', 9, str_repeat('f', 64)]);

$issue = $pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)'
);
$issue->execute(['pull', hash('sha256', 'fog_it_pull'), '["imagetransfer.pull"]']);
$pullID = (int)$pdo->lastInsertId();
$issue->execute(['hostview', hash('sha256', 'fog_it_hostview'), '["host.view"]']);
$hostViewID = (int)$pdo->lastInsertId();

$as = static function ($token, $method, $uri) use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        $method,
        $uri,
        '',
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        false
    );
};
$code = static function ($r) {
    $b = json_decode($r['body'], true);
    return is_array($b) ? (string)($b['code'] ?? '') : '';
};
$rows = static function () use ($pdo) {
    return $pdo->query('SELECT * FROM `contentTransfers` ORDER BY `ctID`')->fetchAll(\PDO::FETCH_ASSOC);
};

// The list.
$r = $as('fog_it_pull', 'GET', '/fog/api/v1/imagetransfer');
$list = json_decode($r['body'], true);
$byID = [];
foreach ((array)($list['data'] ?? []) as $row) {
    $byID[$row['id']] = $row;
}
$t->check('v1 list: 200, got ' . $r['status'], 200 === $r['status']);
$t->check(
    'v1 list: only a transferable image with a capture time includes it, without a grant',
    '2025-03-04 05:06:07' === ($byID[1]['createdTime'] ?? null)
    && !array_key_exists('createdTime', $byID[2]) && !array_key_exists('createdTime', $byID[5])
    && [] === $rows()
);
$t->check(
    'v1 list: only the images whose Allow remote pull box is ticked (4 is off), got '
    . implode(',', array_keys($byID)),
    [1, 2, 3, 5] === array_keys($byID)
);
$t->check(
    'v1 list: image 1 is transferable, at generation 2, size of generation 2 only',
    true === ($byID[1]['transferable'] ?? null) && 2 === ($byID[1]['generation'] ?? null) && 4500 === ($byID[1]['size'] ?? null)
);
$t->check(
    'v1 list: the unverified image and the no-HTTPS image are not transferable',
    false === ($byID[2]['transferable'] ?? null) && false === ($byID[3]['transferable'] ?? null) && 0 === ($byID[2]['size'] ?? null)
);
$r = $as('fog_it_pull', 'GET', '/fog/imagetransfer');
$t->check('unversioned list: 404, got ' . $r['status'], 404 === $r['status']);

// The grant.
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/1');
$grant = json_decode($r['body'], true);
$t->check('v1 grant: 201, got ' . $r['status'] . ' ' . substr($r['log'], 0, 600), 201 === $r['status']);
$t->check(
    'v1 grant: Cache-Control: no-store',
    'no-store' === strtolower(trim((string)($r['headers']['cache-control'] ?? '')))
);
$t->check(
    'v1 grant: all seven fields',
    is_array($grant)
    && [] === array_diff(['image', 'generation', 'manifest', 'url', 'pin', 'token', 'expires'], array_keys($grant))
);
$expected = hash(
    'sha256',
    json_encode(
        [
            'generation' => 2,
            'files' => [
                ['path' => 'd1.img', 'size' => 4000, 'sha256' => str_repeat('a', 64)],
                ['path' => 'sub/p.img', 'size' => 500, 'sha256' => str_repeat('b', 64)],
            ],
        ],
        JSON_UNESCAPED_SLASHES
    )
);
$t->check('v1 grant: generation 2', 2 === ($grant['generation'] ?? null));
$t->check('v1 grant: the manifest hash is the sha256 of the served body', $expected === ($grant['manifest'] ?? null));
$t->check(
    'v1 grant: the node url and pin',
    'https://192.0.2.50/fog/service/content.php' === ($grant['url'] ?? null) && $pin === ($grant['pin'] ?? null)
);
$t->check(
    'v1 grant: the token is 64 hex characters',
    1 === preg_match('/^[0-9a-f]{64}$/', (string)($grant['token'] ?? ''))
);
$t->check(
    'v1 grant: expires is RFC 3339 in UTC, about an hour out',
    1 === preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string)($grant['expires'] ?? ''))
    && abs(strtotime((string)$grant['expires']) - (time() + 3600)) < 300
);
$t->check(
    'v1 grant: the image definition names the image',
    'verified-img' === ($grant['image']['name'] ?? null)
);
$stored = $rows();
$t->check('v1 grant: one contentTransfers row', 1 === count($stored));
$row = $stored[0] ?? [];
$t->check(
    'the row holds the hash of the token, never the token',
    hash('sha256', (string)($grant['token'] ?? '')) === ($row['ctTokenHash'] ?? null)
    && false === strpos(json_encode($row), (string)($grant['token'] ?? 'x'))
);
$t->check(
    'the row names the image, the generation, the node and the minting API token',
    1 === (int)($row['ctImageID'] ?? 0) && 2 === (int)($row['ctGeneration'] ?? 0)
    && 5 === (int)($row['ctNodeID'] ?? 0) && $pullID === (int)($row['ctAPITokenID'] ?? 0)
);

// The unversioned prefix.
$r = $as('fog_it_pull', 'POST', '/fog/imagetransfer/1');
$t->check('unversioned grant: 404, got ' . $r['status'], 404 === $r['status']);
$t->check('unversioned grant: no row stored', 1 === count($rows()));

// A legacy credential cannot mint.
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/api/v1/imagetransfer/1', '', [], true);
$t->check('legacy token pair: 401, got ' . $r['status'], 401 === $r['status']);
$t->check('legacy token pair: auth.bearer_required, got ' . $code($r), 'auth.bearer_required' === $code($r));
$t->check(
    'legacy token pair: WWW-Authenticate: Bearer',
    'Bearer' === trim((string)($r['headers']['www-authenticate'] ?? ''))
);
$r = wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v1/imagetransfer', '', [], true);
$t->check('legacy token pair: the list is 401 too', 401 === $r['status'] && 'auth.bearer_required' === $code($r));
$t->check('legacy token pair: no row stored', 1 === count($rows()));

// A token without the permission.
$r = $as('fog_it_hostview', 'POST', '/fog/api/v1/imagetransfer/1');
$t->check('host.view token: grant is 403, got ' . $r['status'], 403 === $r['status']);
$r = $as('fog_it_hostview', 'GET', '/fog/api/v1/imagetransfer');
$t->check('host.view token: list is 403, got ' . $r['status'], 403 === $r['status']);

$versionPath = '/fog/api/v1/imagetransfer/versions';
$r = $as('fog_it_pull', 'GET', $versionPath);
$versions = json_decode((string)($r['body'] ?? ''), true);
$t->check(
    'the existing scoped pairing token can read versions without minting a transfer grant',
    200 === $r['status'] && is_string($versions['version'] ?? null)
    && is_string($versions['channel'] ?? null) && is_bool($versions['hasBuild'] ?? null)
    && is_array($versions['files'] ?? null) && 1 === count($rows())
);
$r = $as('fog_it_hostview', 'GET', $versionPath);
$t->check('an unrelated Bearer scope cannot read peer versions', 403 === $r['status']);
$r = wsafeRequest(__FILE__, $db, 'GET', $versionPath, '', [], true);
$t->check('legacy credentials cannot read peer versions', 401 === $r['status'] && $code($r) === 'auth.bearer_required');
$r = $as('fog_it_pull', 'GET', '/fog/imagetransfer/versions');
$t->check('the unversioned API does not expose peer versions', 404 === $r['status']);
$r = $as('fog_it_pull', 'POST', $versionPath);
$t->check('the peer versions endpoint rejects writes', 405 === $r['status']);
$t->check('host.view token: no row stored', 1 === count($rows()));

$settingsPath = '/fog/api/v1/imagetransfer/settings';
$install = $pdo->prepare(
    'INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)'
    . ' ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
);
$install->execute(['FOG_OTHER_TAG_1_LABEL', '']);
$install->execute(['FOG_OTHER_TAG_2_LABEL', 'Asset number']);
$install->execute(['FOG_SERVER_LABEL', 'synthetic identity']);
$install->execute(['FOG_AD_DEFAULT_PASSWORD', 'synthetic excluded value']);
$install->execute(['FOG_API_ALLOW_HTTP', '1']);
$pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_WEB_BRAND_TEXT'");
$r = $as('fog_it_pull', 'GET', $settingsPath);
$settings = json_decode($r['body'], true);
$values = array_column((array)($settings['settings'] ?? []), 'value', 'key');
$t->check(
    'peer settings preserve empty and omit absent rows and excluded keys',
    200 === $r['status'] && ($settings['format'] ?? null) === 1 && is_string($settings['fogVersion'] ?? null)
    && ($values['FOG_OTHER_TAG_1_LABEL'] ?? null) === '' && ($values['FOG_OTHER_TAG_2_LABEL'] ?? null) === 'Asset number'
    && !isset($values['FOG_WEB_BRAND_TEXT']) && !isset($values['FOG_SERVER_LABEL'])
    && !isset($values['FOG_AD_DEFAULT_PASSWORD'])
    && false === strpos($r['body'], 'synthetic excluded value')
    && [] === array_diff(array_keys($values), [
        'FOG_OTHER_TAG_1_LABEL', 'FOG_OTHER_TAG_2_LABEL', 'FOG_TIME_FORMAT', 'FOG_TABLE_SCROLL_MODE',
        'FOG_VIEW_DEFAULT_SCREEN', 'FOG_DATA_RETURNED', 'FOG_USE_ANIMATION_EFFECTS',
    ])
    && ($r['headers']['cache-control'] ?? '') === 'no-store'
);
$r = $as('fog_it_hostview', 'GET', $settingsPath);
$t->check('the settings route rejects an unrelated scope', 403 === $r['status']);
$r = wsafeRequest(__FILE__, $db, 'GET', $settingsPath, '', [], true);
$t->check('the settings route requires Bearer', 401 === $r['status'] && $code($r) === 'auth.bearer_required');
$r = $as('fog_it_pull', 'GET', '/fog/imagetransfer/settings');
$t->check('the unversioned API does not expose peer settings', 404 === $r['status']);
$r = wsafeRequest(
    __FILE__,
    $db,
    'GET',
    $settingsPath,
    '',
    ['HTTP_AUTHORIZATION' => 'Bearer fog_it_pull', 'HTTPS' => ''],
    false
);
$t->check('peer settings require TLS even with HTTP allowed for other API routes', 403 === $r['status'] && $code($r) === 'auth.tls_required');

// The two 409s and the 404.
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/2');
$t->check(
    'an unverified image: 409 imagetransfer.not_verified, got ' . $r['status'] . ' ' . $code($r),
    409 === $r['status'] && 'imagetransfer.not_verified' === $code($r)
);
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/3');
$t->check(
    'a verified image on a node with no serveHttps: 409 imagetransfer.no_serving_node, got ' . $r['status'] . ' ' . $code($r),
    409 === $r['status'] && 'imagetransfer.no_serving_node' === $code($r)
);
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/99');
$t->check('no such image: 404, got ' . $r['status'], 404 === $r['status']);
$t->check('the refusals stored no row', 1 === count($rows()));

// The Allow remote pull box: off is the same 404 as a missing image.
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/4');
$t->check('box off: grant is 404, got ' . $r['status'], 404 === $r['status']);
$missing = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/99');
$t->check('box off: the body is the body of a missing image', $r['body'] === $missing['body']);
$t->check('box off: no row stored', 1 === count($rows()));
$t->check(
    'v1 list: image 5 is transferable (the batched choice)',
    true === ($byID[5]['transferable'] ?? null)
);

// D3a: the primary group's master (node 5) is chosen, not the lowest id (node 3).
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/5');
$orderGrant = json_decode($r['body'], true);
$t->check('node order: grant is 201, got ' . $r['status'], 201 === $r['status']);
$t->check(
    'node order: the grant names the master (node 5), not the lowest id',
    'https://192.0.2.50/fog/service/content.php' === ($orderGrant['url'] ?? null)
    && 5 === (int)(($rows()[1] ?? [])['ctNodeID'] ?? 0)
);
$pdo->exec('DELETE FROM `contentTransfers` WHERE `ctImageID` = 5');

// An object-scope listener (a plugin that scopes images) that denies image 1:
// the token holds only imagetransfer.pull, so the grant answers 404.
$deny = wsafeRequest(
    __FILE__,
    $db,
    'POST',
    '/fog/api/v1/imagetransfer/1',
    '',
    ['HTTP_AUTHORIZATION' => 'Bearer fog_it_pull', 'IT_DENY_IMAGE' => '1'],
    false
);
$t->check('object scope: a denied image is a grant 404, got ' . $deny['status'], 404 === $deny['status']);
$t->check('object scope: no row stored', 1 === count($rows()));

// A plugin hides a node or its storage group from the owner of the token: that
// node serves nothing, as one that is not there (#4174).
$hide = static function (string $what, string $method, string $suffix) use ($db): array {
    $r = wsafeRequest(__FILE__, $db, $method, '/fog/api/v1/imagetransfer' . $suffix, '',
        ['HTTP_AUTHORIZATION' => 'Bearer fog_it_pull', 'IT_HIDE' => $what], false);
    return [$r['status'], (array)json_decode($r['body'], true), $r['body']];
};
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (7, 'group7')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 7, 0)');
list($status, $shown) = $hide('storagegroup:99', 'POST', '/1');
$t->check('hidden place: a grant names the groups that the caller can see: ' . json_encode($shown['image']['associations'] ?? null),
    201 === $status && 'storagegroups:group1|group7' === ($shown['image']['associations'] ?? null));
list($status, $shown, $body) = $hide('storagegroup:7', 'POST', '/1');
$t->check('hidden group of the image: the grant works and does not name it, got ' . $status,
    201 === $status && '' === ($shown['image']['associations'] ?? null) && false === strpos($body, 'group7'));
$pdo->exec('DELETE FROM `contentTransfers` WHERE `ctID` <> ' . (int)$row['ctID']);
foreach (['storagegroup:1', 'storagenode:5'] as $what) {
    list($status, $refusal, $body) = $hide($what, 'POST', '/1');
    $t->check("hidden $what: 409 imagetransfer.not_verified that names no node, got $status $body",
        409 === $status && 'imagetransfer.not_verified' === ($refusal['code'] ?? '') && false === strpos($body, '192.0.2.'));
    list($status, $hiddenList) = $hide($what, 'GET', '');
    $flags = array_column((array)($hiddenList['data'] ?? []), 'transferable', 'id');
    $t->check("hidden $what: the list says so: " . json_encode($flags),
        200 === $status && false === ($flags[1] ?? null) && ('storagenode:5' === $what) === ($flags[5] ?? null));
}
$t->check('hidden place: the refusals stored no row', 1 === count($rows()));
list($status, $other) = $hide('storagenode:5', 'POST', '/5');
$t->check('hidden master: the other verified node serves the image, got ' . $status,
    201 === $status && 'https://192.0.2.53/fog/service/content.php' === ($other['url'] ?? null));
$pdo->exec('DELETE FROM `contentTransfers` WHERE `ctImageID` = 5');
$pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` = 7');

// The default transferAllowed seam of content.php, against the database.
$allowed = static function ($tokenID, $imageID, array $more = []) use ($db) {
    $env = wsafeEnv($db, $more) + [
        'TA_CHILD' => '1',
        'TA_TOKEN' => (string)$tokenID,
        'TA_IMAGE' => (string)$imageID,
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $out = [];
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);
    return false !== strpos((string)$stdout, 'RESULT:true')
        ? true
        : (false !== strpos((string)$stdout, 'RESULT:false') ? false : null);
};
$t->check('transferAllowed: a live token scoped imagetransfer.pull', true === $allowed($pullID, 1));
$t->check('transferAllowed: a token whose scope no longer covers imagetransfer.pull', false === $allowed($hostViewID, 1));
$t->check('transferAllowed: a token that does not exist', false === $allowed(9999, 1));
$pdo->exec('UPDATE `apiTokens` SET `atEnabled` = 0 WHERE `atID` = ' . $pullID);
$t->check('transferAllowed: false after the API token is disabled', false === $allowed($pullID, 1));
$pdo->exec('UPDATE `apiTokens` SET `atEnabled` = 1, `atExpires` = \'2020-01-01 00:00:00\' WHERE `atID` = ' . $pullID);
$t->check('transferAllowed: false after the API token expired', false === $allowed($pullID, 1));
$pdo->exec('UPDATE `apiTokens` SET `atExpires` = NULL WHERE `atID` = ' . $pullID);
$t->check('transferAllowed: true again once the token is enabled and unexpired', true === $allowed($pullID, 1));
$pdo->exec('UPDATE `apiTokens` SET `atScopes` = \'["host.view"]\' WHERE `atID` = ' . $pullID);
$t->check('transferAllowed: false after the scope is narrowed', false === $allowed($pullID, 1));
$pdo->exec('UPDATE `apiTokens` SET `atScopes` = \'["imagetransfer.pull"]\' WHERE `atID` = ' . $pullID);
$pdo->exec('UPDATE `apiTokens` SET `atUserID` = 4242 WHERE `atID` = ' . $pullID);
$t->check('transferAllowed: false when the owner is gone', false === $allowed($pullID, 1));
$pdo->exec('UPDATE `apiTokens` SET `atUserID` = 1 WHERE `atID` = ' . $pullID);

// The object-scope check runs with the token's scope bound. The owner holds
// '*' and the token is scoped imagetransfer.pull, so a listener that denies
// image 1 is honored: without the binding a '*' owner is unrestricted and
// the listener never runs.
$t->check(
    'transferAllowed: false for an image a scope listener denies, though the owner holds *',
    false === $allowed($pullID, 1, ['TA_DENY' => '1'])
);
$t->check(
    'transferAllowed: a listener that denies image 1 does not touch image 5',
    true === $allowed($pullID, 5, ['TA_DENY' => '1'])
);
$t->check(
    'transferAllowed: false when the owner\'s role loses imagetransfer.pull',
    false === $allowed($pullID, 1, ['TA_OWNER_PERMS' => '["host.view"]'])
);

// The Allow remote pull box is read on every request.
$pdo->exec('UPDATE `images` SET `imageAllowRemotePull` = 0 WHERE `imageID` = 1');
$t->check('transferAllowed: false after the box is unticked', false === $allowed($pullID, 1));
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/1');
$t->check('box unticked: grant is 404, got ' . $r['status'], 404 === $r['status']);
$pdo->exec('UPDATE `images` SET `imageAllowRemotePull` = 1 WHERE `imageID` = 1');
$t->check('transferAllowed: true again once the box is ticked', true === $allowed($pullID, 1));
$before = count($rows());
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/1');
$t->check('box ticked: grant is 201, got ' . $r['status'], 201 === $r['status'] && $before + 1 === count($rows()));
$t->check('transferAllowed: a box-off image is false even for a live token', false === $allowed($pullID, 4));

// The INSERT of the grant fails: no token goes out (#4130).
$pdo->exec('RENAME TABLE `contentTransfers` TO `contentTransfersGone`');
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/1');
$pdo->exec('RENAME TABLE `contentTransfersGone` TO `contentTransfers`');
$t->check(
    'a grant that cannot be stored is a 500 with no token, got ' . $r['status'] . ' ' . $code($r),
    500 === $r['status'] && 'server.internal' === $code($r) && false === strpos($r['body'], '"token"')
);

// A WIM image (#3577): only a caller that names the engine `wim` gets it.
// Image 6 is an import: index 6, with an applied size above 32 bits.
$image->execute([6, 'wim-img', 'img6', 3, 1]);
// The rows an image joins to, so that the PUT below finds a valid image.
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) '
    . "VALUES (1, 'Everything', 'all')"
);
$pdo->exec(
    "UPDATE `images` SET `imageEngine` = 'wim', `imageWimCompress` = 'fast', `imageWimIndex` = 6, "
    . '`imageWimAppliedBytes` = 20000000000, `imageWimRecovery` = 1, `imageWimFastStartupOff` = 1, `imageCleanBootEntries` = 2, `imageOSID` = 1 WHERE `imageID` = 6'
);
$assoc->execute([6]);
$verified->execute([6, 5, 3, 'verified']);
$manifest->execute([6, 3, 'image.wim', 6000, str_repeat('9', 64)]);
$listed = static function ($query) use ($as) {
    $r = $as('fog_it_pull', 'GET', '/fog/api/v1/imagetransfer' . $query);
    $rows = json_decode($r['body'], true)['data'] ?? null;
    return [$r['status'], is_array($rows) ? array_column($rows, null, 'id') : null];
};
list(, $plain) = $listed('');
foreach (['', '?engines=', '?engines[]=wim', '?engines=WIM', '?engines=%20wim', '?engines=dism', '?engines=partclone'] as $query) {
    $before = count($rows());
    list($status, $got) = $listed($query);
    $t->check(
        "WIM list '$query': 200 and the WIM image is left out, got $status " . json_encode(array_keys((array)$got)),
        200 === $status && [1, 2, 3, 5] === array_keys((array)$got)
    );
    $r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/6' . $query);
    $t->check(
        "WIM grant '$query': 409 imagetransfer.engine_unsupported and no token row, got " . $r['status'] . ' ' . $code($r),
        409 === $r['status'] && 'imagetransfer.engine_unsupported' === $code($r) && $before === count($rows())
    );
}
$t->check(
    'WIM grant: the 409 says why',
    'This image uses an imaging engine that the pulling server did not name.' === (json_decode($r['body'], true)['detail'] ?? null)
);
foreach (['?engines=partclone,wim', '?engines=wim', '?engines=dism,wim'] as $query) {
    list($status, $got) = $listed($query);
    $t->check(
        "WIM list '$query': 200 and the WIM image is offered, got $status " . json_encode(array_keys((array)$got)),
        200 === $status && [1, 2, 3, 5, 6] === array_keys((array)$got) && true === $got[6]['transferable']
    );
    unset($got[6]);
    $t->check("WIM list '$query': the Partclone rows are the same as without the parameter", $plain === $got);
}
$before = count($rows());
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/6?engines=partclone,wim');
$wimGrant = json_decode($r['body'], true);
$t->check('WIM grant with wim: 201 and one token row, got ' . $r['status'], 201 === $r['status'] && $before + 1 === count($rows()));
$t->check(
    'WIM grant with wim: the image holds the engine, compression, index and applied size, got ' . json_encode($wimGrant['image'] ?? null),
    'wim' === ($wimGrant['image']['engine'] ?? null) && 'fast' === ($wimGrant['image']['wimCompress'] ?? null)
    && '6' === (string)($wimGrant['image']['wimIndex'] ?? '')
    && '20000000000' === (string)($wimGrant['image']['wimAppliedBytes'] ?? '')
);
$t->check(
    'WIM grant with wim: the image holds the deploy options that the pick copies (#3578, #3790, #3989)',
    1 === (int)($wimGrant['image']['wimRecovery'] ?? 0) && 1 === (int)($wimGrant['image']['wimFastStartupOff'] ?? 0)
    && 2 === (int)($wimGrant['image']['cleanBootEntries'] ?? 0)
);
$same = static function ($grant) {
    unset($grant['token'], $grant['expires']);
    return $grant;
};
$without = json_decode($as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/1')['body'], true);
$with = json_decode($as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/1?engines=partclone,wim')['body'], true);
$t->check(
    'Partclone grant: the same with and without the parameter',
    'verified-img' === ($with['image']['name'] ?? null) && $same($without) === $same($with)
);
$t->check('transferAllowed: a ticked WIM image, as any ticked image', true === $allowed($pullID, 6));

// The denials are the same for a WIM image, with the parameter present.
$before = count($rows());
$r = $as('fog_it_hostview', 'POST', '/fog/api/v1/imagetransfer/6?engines=partclone,wim');
$list = $as('fog_it_hostview', 'GET', '/fog/api/v1/imagetransfer?engines=partclone,wim');
$t->check('WIM: a token without imagetransfer.pull is 403 on both routes', 403 === $r['status'] && 403 === $list['status']);
foreach (['', '?engines=partclone,wim'] as $query) {
    $missing = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/99' . $query);
    $deny = wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/api/v1/imagetransfer/6' . $query,
        '',
        ['HTTP_AUTHORIZATION' => 'Bearer fog_it_pull', 'IT_DENY_IMAGE' => '6'],
        false
    );
    $t->check(
        "WIM out of scope '$query': the 404 of a missing image, got " . $deny['status'],
        404 === $deny['status'] && $missing['body'] === $deny['body']
    );
}
$put = static function ($box) use ($db, $pdo) {
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/api/v1/image/6', json_encode(['allowRemotePull' => $box]));
    return [$r['status'], (int)$pdo->query('SELECT `imageAllowRemotePull` FROM `images` WHERE `imageID` = 6')->fetchColumn()];
};
$t->check('WIM: the API turns the box off', [200, 0] === ($got = $put(0)));
foreach (['', '?engines=partclone,wim'] as $query) {
    $missing = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/99' . $query);
    $r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/6' . $query);
    $t->check(
        "WIM box off '$query': the 404 of a missing image, got " . $r['status'],
        404 === $r['status'] && $missing['body'] === $r['body']
    );
}
list(, $got) = $listed('?engines=partclone,wim');
$t->check('WIM box off: not listed', !isset($got[6]));
$t->check('WIM: no refusal stored a token row', $before === count($rows()));
$t->check('WIM: the API saves the image with the box on, got ' . json_encode($got = $put(1)), [200, 1] === $got);

// Image 7 is an edition of image 6 (#3571). Its row has all that an offered
// image has, which no code of FOG writes: it is still never offered.
$image->execute([7, 'wim-edition-img', 'wim-edition-00000000000000a7', 3, 1]);
$pdo->exec(
    "UPDATE `images` SET `imageEngine` = 'wim', `imageWimIndex` = 1, `imageWimAppliedBytes` = 1000, `imageOSID` = 1 WHERE `imageID` = 7"
);
$assoc->execute([7]);
$verified->execute([7, 5, 3, 'verified']);
$manifest->execute([7, 3, 'image.wim', 6000, str_repeat('9', 64)]);
list(, $got) = $listed('?engines=partclone,wim');
$t->check('WIM edition: the same row is offered when it has no owner', isset($got[7]) && true === $got[7]['transferable']);
$pdo->exec('UPDATE `images` SET `imageWimSourceID` = 6 WHERE `imageID` = 7');
list($status, $got) = $listed('?engines=partclone,wim');
$t->check(
    'WIM edition: the list has the owner and not its edition, got ' . json_encode(array_keys((array)$got)),
    200 === $status && [1, 2, 3, 5, 6] === array_keys((array)$got) && true === $got[6]['transferable']
);
$before = count($rows());
$missing = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/99?engines=partclone,wim');
$r = $as('fog_it_pull', 'POST', '/fog/api/v1/imagetransfer/7?engines=partclone,wim');
$t->check(
    'WIM edition: the grant is the 404 of a missing image and stores no token row, got ' . $r['status'],
    404 === $r['status'] && $missing['body'] === $r['body'] && $before === count($rows())
);

$t->finish();
