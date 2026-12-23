<?php
/**
 * Remote FOG export through the real v2 router on a scratch database.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP peer export: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$serverId = bin2hex(random_bytes(16));
$pdo->prepare('INSERT INTO `peerExportIdentity` VALUES (1, ?)')->execute([$serverId]);
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostExportOrigin`) VALUES"
    . " (11, 'local-1', 'local'), (12, 'other-site', 'local'),"
    . " (13, 'historical', 'unknown'), (14, 'pulled', 'imported'), (15, 'local-2', 'local')"
);
$pdo->exec(
    "UPDATE `hosts` SET `hostADUser` = 'ad-user-example', `hostADPass` = 'ad-password-example',"
    . " `hostSecToken` = 'client-token-example', `hostPubKey` = 'public-key-example',"
    . " `hostAgentFingerprint` = 'agent-credential-example' WHERE `hostID` = 11"
);
$pdo->exec(
    "INSERT INTO `groups` (`groupID`, `groupName`, `groupExportOrigin`) VALUES"
    . " (21, 'local-group', 'local'), (22, 'other-site', 'local'),"
    . " (23, 'historical', 'unknown'), (24, 'pulled', 'imported')"
);
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES"
    . " (31, 11, '02:00:00:00:00:01', 1, 0), (32, 11, '02:00:00:00:00:02', 0, 0),"
    . " (33, 11, '02:00:00:00:00:03', 0, 1), (34, 12, '02:00:00:00:00:04', 1, 0),"
    . " (35, 13, '02:00:00:00:00:05', 1, 0), (36, 14, '02:00:00:00:00:06', 1, 0)"
);
$pdo->exec(
    "INSERT INTO `inventory` (`iID`, `iHostID`, `iOtherTag`, `iSysserial`, `iObservedAt`) VALUES"
    . " (41, 11, 'sample tag', 'sample serial', '2026-01-02 03:04:05'),"
    . " (42, 12, 'offsite tag', '', NOW()), (43, 13, 'old tag', '', NOW()), (44, 14, 'imported tag', '', NOW())"
);
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'A'), (2, 'B')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1, 1), (2, 2)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (1, 11), (2, 12), (1, 13), (1, 14), (1, 15)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (1, 21), (2, 22), (1, 23), (1, 24)');
$tokens = $pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (?, ?, ?, 1, ?)'
);
foreach ([
    [1, 'site-a', ['host.view', 'group.view']],
    [2, 'site-b', ['host.view', 'group.view']],
    [1, 'host-only', ['host.view']],
] as [$owner, $name, $scopes]) {
    $tokens->execute([$owner, $name, hash('sha256', 'fog_export_' . $name), json_encode($scopes)]);
}

$read = static function (
    string $path,
    string $token = 'site-a',
    string $permissions = 'host.view,group.view',
    string $method = 'GET'
) use ($db): array {
    $response = wsafeRequest(__FILE__, $db, $method, '/fog/api/v2/remote-export/v1/' . $path, '', [
        'HTTPS' => 'on',
        'HTTP_AUTHORIZATION' => '' === $token ? '' : 'Bearer fog_export_' . $token,
        'SNAP_PERMS' => $permissions,
    ], false);
    $response['json'] = json_decode($response['body'], true);
    return $response;
};

$checksum = static function () use ($pdo): array {
    return $pdo->query('CHECKSUM TABLE `hosts`, `groups`, `hostMAC`, `inventory`, `peerExportIdentity`')
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$baseline = $checksum();
$first = $read('hosts?limit=1');
$one = $first['json'];
$t->check('host page answers with correct envelope: ' . $first['body'], 200 === $first['status']
    && 1 === ($one['version'] ?? null) && $serverId === ($one['serverId'] ?? null)
    && [['id' => 11, 'name' => 'local-1']] === ($one['data'] ?? null));
$t->check('only scoped local hosts count, and the page offers a cursor', 2 === ($one['page']['total'] ?? null)
    && is_string($one['page']['nextCursor'] ?? null) && 'no-store' === ($first['headers']['cache-control'] ?? null));
$two = $read('hosts?limit=1&cursor=' . rawurlencode($one['page']['nextCursor'] ?? ''))['json'];
$t->check('ID-ordered next page skips off-site, old, and imported rows',
    [['id' => 15, 'name' => 'local-2']] === ($two['data'] ?? null) && null === ($two['page']['nextCursor'] ?? null));
$back = $read('hosts?limit=1&cursor=' . rawurlencode($two['page']['prevCursor'] ?? ''))['json'];
$t->check('previous cursor returns to the first row', ($one['data'] ?? null) === ($back['data'] ?? false));

$macs = $read('mac-addresses')['json'];
$t->check('every in-scope MAC, including additional and pending, appears once',
    [31, 32, 33] === array_column($macs['data'] ?? [], 'id') && 3 === ($macs['page']['total'] ?? null)
    && [11, 11, 11] === array_column($macs['data'] ?? [], 'hostId')
    && [true, false, false] === array_column($macs['data'] ?? [], 'primary')
    && [false, false, true] === array_column($macs['data'] ?? [], 'pending'));
$inventory = $read('inventories')['json'];
$item = $inventory['data'][0] ?? [];
$t->check('inventory has only the local scoped observation and includes its collection time',
    [41] === array_column($inventory['data'] ?? [], 'id') && 1 === ($inventory['page']['total'] ?? null)
    && 11 === ($item['hostId'] ?? null) && 'sample tag' === ($item['other1'] ?? null)
    && 'sample serial' === ($item['sysserial'] ?? null) && '2026-01-02T03:04:05Z' === ($item['collectedAt'] ?? null));
$groups = $read('groups')['json'];
$t->check('group metadata carries neither imported records nor membership',
    [['id' => 21, 'name' => 'local-group']] === ($groups['data'] ?? null) && 1 === ($groups['page']['total'] ?? null));
$otherSite = $read('hosts', 'site-b')['json'];
$t->check('an identical token scope at another site sees only its local rows',
    [['id' => 12, 'name' => 'other-site']] === ($otherSite['data'] ?? null) && 1 === ($otherSite['page']['total'] ?? null));
$t->check('a missing token, a narrow token and a narrow owner are refused',
    401 === $read('hosts', '')['status'] && 403 === $read('groups', 'host-only')['status']
    && 403 === $read('groups', 'site-a', 'host.view')['status']);
$t->check('invalid paging and write requests are refused', 422 === $read('hosts?limit=0')['status']
    && 422 === $read('hosts?cursor=invalid')['status'] && 405 === $read('hosts', 'site-a', 'host.view', 'POST')['status']);
$t->check('export requests did not change source data', $baseline === $checksum());

$pdo->exec("UPDATE `hosts` SET `hostName` = 'renamed' WHERE `hostID` = 11");
$renamed = $read('hosts?limit=1')['json'];
$t->check('server and object IDs persist across a rename and a fresh CGI process',
    $serverId === ($renamed['serverId'] ?? null) && [['id' => 11, 'name' => 'renamed']] === ($renamed['data'] ?? null));

$create = static function (string $collection, array $data) use ($db): array {
    return wsafeRequest(__FILE__, $db, 'POST', '/fog/api/v2/' . $collection, json_encode($data), [
        'HTTPS' => 'on',
        'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
    ], false);
};
$newHost = $create('hosts', ['name' => 'native-host', 'macs' => ['02:00:00:00:00:42']]);
$newGroup = $create('groups', ['name' => 'native-group']);
$hostId = json_decode($newHost['body'], true)['id'] ?? 0;
$newInventory = $create('inventories', ['hostId' => $hostId]);
$t->check('native host and group creation marks new identities local',
    201 === $newHost['status'] && 201 === $newGroup['status']
    && 'local' === $pdo->query("SELECT `hostExportOrigin` FROM `hosts` WHERE `hostName` = 'native-host'")->fetchColumn()
    && 'local' === $pdo->query("SELECT `groupExportOrigin` FROM `groups` WHERE `groupName` = 'native-group'")->fetchColumn());
$t->check('native inventory creation stores an observation time: ' . $newInventory['body'],
    201 === $newInventory['status'] && is_string($pdo->query(
        'SELECT `iObservedAt` FROM `inventory` WHERE `iHostID` = ' . (int)$hostId
    )->fetchColumn()));
$t->finish();
