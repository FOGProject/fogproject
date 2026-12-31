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

/** A plugin can hide a selected image, Snapin, or printer from the caller. */
function apiRouteRigHook($db)
{
    $unbuffered = '1' === getenv('SNAP_UNBUFFERED');
    if ($unbuffered) {
        FogTestHarness::getStatic('PDODB', '_link')->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    }
    $hidden = (int)getenv('SNAP_IMAGE_OUT_OF_SCOPE');
    $type = 'image';
    if ($hidden < 1) {
        $hidden = (int)getenv('SNAP_SNAPIN_OUT_OF_SCOPE');
        $type = 'snapin';
    }
    if ($hidden < 1) {
        $hidden = (int)getenv('SNAP_PRINTER_OUT_OF_SCOPE');
        $type = 'printer';
    }
    if ($hidden < 1 && !$unbuffered) {
        return;
    }
    FogTestHarness::setStatic('FOGBase', 'HookManager', new class ($hidden, $type, $unbuffered) {
        private $_hidden;
        private $_type;
        private $_unbuffered;

        public function __construct(int $hidden, string $type, bool $unbuffered)
        {
            $this->_hidden = $hidden;
            $this->_type = $type;
            $this->_unbuffered = $unbuffered;
        }

        public function processEvent($event, $arguments = [])
        {
            if ('OBJECT_SCOPE_CHECK' === $event && $this->_unbuffered && $arguments['node'] === 'snapin') {
                FogTestHarness::getStatic('PDODB', '_link')->query('SELECT 1')->closeCursor();
            }
            if ('OBJECT_SCOPE_CHECK' === $event && $this->_type === $arguments['node'] && $this->_hidden === $arguments['id']) {
                $arguments['allowed'] = false;
            }
            return $this;
        }

        public function hasListeners($event)
        {
            return 'OBJECT_SCOPE_CHECK' === $event;
        }

        public function listenerCount($event)
        {
            return (int)$this->hasListeners($event);
        }
    });
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP peer export: FOG_TEST_DSN not set\n";
    exit(0);
}

FogTestHarness::boot('api-v2-peer-export');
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
// A host that waits for approval, in the site of the reader.
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostExportOrigin`, `hostPending`) VALUES (16, 'waits', 'local', 1)"
);
// A temporary firmware host (#3146). It is never a host that this server owns.
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostExportOrigin`, `hostMaintenanceOnly`) VALUES (17, 'fw-temp', 'local', 1)"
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
    . " (35, 13, '02:00:00:00:00:05', 1, 0), (36, 14, '02:00:00:00:00:06', 1, 0),"
    . " (37, 16, '02:00:00:00:00:07', 1, 0), (38, 17, '02:00:00:00:00:08', 1, 0)"
);
$pdo->exec(
    "INSERT INTO `inventory` (`iID`, `iHostID`, `iOtherTag`, `iSysserial`, `iObservedAt`) VALUES"
    . " (41, 11, 'sample tag', 'sample serial', '2026-01-02 03:04:05'),"
    . " (42, 12, 'offsite tag', '', NOW()), (43, 13, 'old tag', '', NOW()), (44, 14, 'imported tag', '', NOW()),"
    . " (45, 16, 'pending tag', '', NOW()), (46, 17, 'temporary tag', '', NOW())"
);
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'A'), (2, 'B')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1, 1), (2, 2)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (1, 11), (2, 12), (1, 13), (1, 14), (1, 15), (1, 16), (1, 17)');
$pdo->exec('INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (1, 21), (2, 22), (1, 23), (1, 24)');
$pdo->exec('INSERT INTO groupMembers (gmID, gmGroupID, gmHostID) VALUES (51,21,11),(52,21,12),(53,21,16),(54,22,11),(55,21,15)');
$pdo->prepare("INSERT INTO remoteApplyObjects VALUES (?, 'groupassociation', 81, 55, '{}', '{}', 0)")
    ->execute([str_repeat('a', 32)]);
$tokens = $pdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (?, ?, ?, 1, ?)'
);
foreach ([
    [1, 'site-a', ['host.view', 'group.view']],
    [2, 'site-b', ['host.view', 'group.view']],
    [1, 'host-only', ['host.view']],
    [1, 'group-only', ['group.view']],
] as [$owner, $name, $scopes]) {
    $tokens->execute([$owner, $name, hash('sha256', 'fog_export_' . $name), json_encode($scopes)]);
}

$read = static function (
    string $path,
    string $token = 'site-a',
    string $permissions = 'host.view,group.view',
    string $method = 'GET',
    array $env = []
) use ($db): array {
    $response = wsafeRequest(__FILE__, $db, $method, '/fog/api/v2/remote-export/' . $path, '', $env + [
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
$members = $read('group-memberships?limit=1')['json'];
$t->check('membership export carries both stable origins and filters hidden, pending and imported edges before paging',
    1 === ($members['page']['total'] ?? null)
    && [[
        'id' => 51, 'ownerServerId' => $serverId,
        'group' => ['serverId' => $serverId, 'type' => 'group', 'id' => 21],
        'host' => ['serverId' => $serverId, 'type' => 'host', 'id' => 11],
    ]] === ($members['data'] ?? null));
$t->check('membership export requires host and group read scope', 403 === $read('group-memberships', 'group-only')['status']
    && 403 === $read('group-memberships', 'host-only')['status']);
$first = $read('hosts?limit=1');
$one = $first['json'];
$t->check('host page answers with correct envelope: ' . $first['body'], 200 === $first['status']
    && 1 === ($one['version'] ?? null) && $serverId === ($one['serverId'] ?? null)
    && [['id' => 11, 'name' => 'local-1']] === ($one['data'] ?? null));
$t->check('only scoped local hosts count, and the page offers a cursor', 2 === ($one['page']['total'] ?? null)
    && is_string($one['page']['nextCursor'] ?? null) && 'no-store' === ($first['headers']['cache-control'] ?? null));
$two = $read('hosts?limit=1&cursor=' . rawurlencode($one['page']['nextCursor'] ?? ''))['json'];
$t->check('ID-ordered next page skips off-site, old, imported and pending rows',
    [['id' => 15, 'name' => 'local-2']] === ($two['data'] ?? null) && null === ($two['page']['nextCursor'] ?? null));
$back = $read('hosts?limit=1&cursor=' . rawurlencode($two['page']['prevCursor'] ?? ''))['json'];
$t->check('previous cursor returns to the first row', ($one['data'] ?? null) === ($back['data'] ?? false));

$printerPermissions = ['host.view', 'printercatalog.export', 'printer.view'];
$tokens->execute([1, 'printer-assignments', hash('sha256', 'fog_export_printer-assignments'), json_encode(['host.view', 'printercatalog.export'])]);
$pdo->exec("INSERT INTO printers (pID,pAlias,pConfig,pDefFile,pConfigFile) VALUES
    (71,'Allowed','Cups','private-printer-driver','private-printer-config'),
    (72,'Received','Network','',''),(73,'Hidden','Network','','')");
$pdo->exec('INSERT INTO printerAssoc (paHostID,paPrinterID,paRemoteApplied) VALUES (11,71,0),(11,72,1),(11,73,0),(12,71,0)');
$readPrinters = static function (string $path, array $env = [], ?array $grants = null) use ($read, $printerPermissions): array {
    return $read($path, 'printer-assignments', implode(',', $grants ?? $printerPermissions), 'GET', $env);
};
$printers = $readPrinters('hosts?printerAssignments=1', ['SNAP_PRINTER_OUT_OF_SCOPE' => '73']);
$rowsById = array_column($printers['json']['data'] ?? [], null, 'id');
$t->check('host printer export has only scoped local direct references and their stable origin',
    200 === $printers['status'] && 1 === ($printers['json']['printerAssignments'] ?? null)
    && [71] === ($rowsById[11]['printerAssignmentIds'] ?? null)
    && ['serverId' => $serverId, 'type' => 'host', 'id' => 11] === ($rowsById[11]['printerHost'] ?? null)
    && !isset($rowsById[12]) && strpos($printers['body'], 'private-printer-') === false);
// A wildcard token whose owner may do all of it: only the named scope is missing.
$tokens->execute([1, 'printer-wildcard', hash('sha256', 'fog_export_printer-wildcard'), json_encode(['*'])]);
$full = implode(',', $printerPermissions);
// A refused request has no list either, so each case must answer with hosts.
foreach ([
    'no parameter' => $readPrinters('hosts'),
    'a token scoped to host.view' => $read('hosts?printerAssignments=1', 'host-only', $full),
    'a wildcard token' => $read('hosts?printerAssignments=1', 'printer-wildcard', $full),
    'an owner without printer.view' => $readPrinters('hosts?printerAssignments=1', [], ['host.view', 'printercatalog.export']),
] as $case => $answer) {
    $t->check("$case gets hosts and no printer list: " . $answer['body'],
        200 === $answer['status'] && !empty($answer['json']['data'])
        && [] === array_column($answer['json']['data'], 'printerAssignmentIds'));
}
// The API refuses a token without TLS, before it reads any host.
$t->check('a token without TLS is refused', 403 === $readPrinters('hosts?printerAssignments=1', ['HTTPS' => 'off'])['status']);
$t->check('an invalid printer assignment version is refused',422 === $readPrinters('hosts?printerAssignments=0')['status']);
$plainCursor = $readPrinters('hosts?limit=1')['json']['page']['nextCursor'] ?? '';
$printerCursor = $readPrinters('hosts?limit=1&printerAssignments=1')['json']['page']['nextCursor'] ?? '';
$t->check('a printer assignment cursor and a plain cursor are not exchanged',
    '' !== $plainCursor && '' !== $printerCursor
    && 200 === $readPrinters('hosts?limit=1&printerAssignments=1&cursor=' . rawurlencode($printerCursor))['status']
    && 422 === $readPrinters('hosts?limit=1&printerAssignments=1&cursor=' . rawurlencode($plainCursor))['status']
    && 422 === $readPrinters('hosts?limit=1&cursor=' . rawurlencode($printerCursor))['status']);

$snapinPermissions = ['host.view', 'snapintransfer.pull'];
$tokens->execute([1, 'snapin-assignments', hash('sha256', 'fog_export_snapin-assignments'), json_encode($snapinPermissions)]);
$pdo->prepare(
    'INSERT INTO snapins (sID, sName, sFilePath, sArgs, sHash, sAllowRemotePull) VALUES'
    . " (71, 'first-id', 'first.bin', 'private-argument-marker', ?, 1),"
    . " (72, 'first-in-order', 'second.bin', '', ?, 1), (73, 'unshared', 'third.bin', '', ?, 0)"
)->execute(array_fill(0, 3, str_repeat('a', 128)));
$pdo->exec('INSERT INTO snapinAssoc (saHostID, saSnapinID, saSequence) VALUES (11,71,2),(11,72,1),(12,73,1)');
$readSnapins = static function (string $path, array $env = []) use ($read, $snapinPermissions): array {
    return $read($path, 'snapin-assignments', implode(',', $snapinPermissions), 'GET', $env);
};
$withoutSnapins = $readSnapins('hosts')['json'];
$snapins = $readSnapins('hosts?snapinAssignments=1', ['SNAP_UNBUFFERED' => '1']);
$t->check('host export advertises Snapin assignments and includes only ordered IDs on request',
    1 === ($withoutSnapins['snapinAssignments'] ?? null)
    && !isset($withoutSnapins['data'][0]['snapinAssignmentIds'])
    && 200 === $snapins['status'] && $serverId === ($snapins['json']['serverId'] ?? null)
    && [
        ['id' => 11, 'name' => 'local-1', 'snapinHost' => ['serverId' => $serverId, 'type' => 'host', 'id' => 11],
            'snapinAssignmentIds' => [72, 71]],
        ['id' => 15, 'name' => 'local-2', 'snapinHost' => ['serverId' => $serverId, 'type' => 'host', 'id' => 15],
            'snapinAssignmentIds' => []],
    ] === ($snapins['json']['data'] ?? null));
$t->check('a host-only token and an invalid assignment query do not expose Snapin assignments',
    !isset($read('hosts?snapinAssignments=1', 'host-only')['json']['data'][0]['snapinAssignmentIds'])
    && 422 === $readSnapins('hosts?snapinAssignments=0')['status']);
$hiddenSnapin = $readSnapins('hosts?snapinAssignments=1', ['SNAP_SNAPIN_OUT_OF_SCOPE' => '71'])['json']['data'] ?? [];
$t->check('an out-of-scope Snapin leaves the host assignment list unavailable',
    !isset($hiddenSnapin[0]['snapinAssignmentIds']) && [] === ($hiddenSnapin[1]['snapinAssignmentIds'] ?? null));
$pdo->exec('INSERT INTO snapinAssoc (saHostID, saSnapinID, saSequence) VALUES (11,73,3)');
$incomplete = $readSnapins('hosts?snapinAssignments=1')['json']['data'] ?? [];
$t->check('an unshared assignment makes the list unavailable for that host only',
    !isset($incomplete[0]['snapinAssignmentIds']) && [] === ($incomplete[1]['snapinAssignmentIds'] ?? null));

$macs = $read('mac-address-associations')['json'];
$t->check('every in-scope MAC, including additional and pending, appears once, and none of a pending host',
    [31, 32, 33] === array_column($macs['data'] ?? [], 'id') && 3 === ($macs['page']['total'] ?? null)
    && [11, 11, 11] === array_column($macs['data'] ?? [], 'hostId')
    && [true, false, false] === array_column($macs['data'] ?? [], 'primary')
    && [false, false, true] === array_column($macs['data'] ?? [], 'pending'));
$inventory = $read('inventories')['json'];
$item = $inventory['data'][0] ?? [];
$t->check('inventory has only the local scoped observation and includes its collection time',
    [41] === array_column($inventory['data'] ?? [], 'id') && 1 === ($inventory['page']['total'] ?? null)
    && 11 === ($item['hostId'] ?? null) && 'sample tag' === ($item['other1'] ?? null)
    && 'sample serial' === ($item['sysSerial'] ?? null) && '2026-01-02T03:04:05Z' === ($item['collectedAt'] ?? null));
$groups = $read('groups')['json'];
$t->check('the export has only the major version of the API in its path',
    404 === $read('v1/hosts')['status'] && 404 === $read('mac-addresses')['status']);
// One name for one field: the v2 resource and the export agree. A line of the
// fixture is the class and the model key, then the v2 name.
$v2Names = [];
foreach (file(__DIR__ . '/fixtures/api-v2-names.txt', FILE_IGNORE_NEW_LINES) as $line) {
    list($key, $name) = explode(' ', $line);
    $v2Names[strstr($key, '.', true) . '.' . $name] = true;
}
$strangers = [];
foreach ([
    'host' => $one['data'][0] ?? [],
    'group' => $groups['data'][0] ?? [],
    'macaddressassociation' => $macs['data'][0] ?? [],
    'inventory' => $item,
] as $class => $sent) {
    foreach (array_keys($sent) as $name) {
        if ('collectedAt' !== $name && !isset($v2Names["$class.$name"])) {
            $strangers[] = "$class.$name";
        }
    }
}
$t->check('every field has its v2 name: ' . implode(', ', $strangers), [] === $strangers && [] !== $item);
$t->check('the primary user, an account name, is not sent', [] !== $item && !array_key_exists('primaryUser', $item));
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

$otherOrigin = str_repeat('b', 32);
$pdo->prepare("INSERT INTO remoteApplyObjects VALUES (?, 'host', 91, 14, '{}', '{}', 0)")->execute([$otherOrigin]);
$pdo->prepare('INSERT INTO snapinAssoc (saHostID,saSnapinID,saSequence,saRemoteOrigin,saRemoteSnapin)
    VALUES (14,71,1,?,90)')->execute([$otherOrigin]);
$pdo->exec('INSERT INTO snapinAssoc (saHostID,saSnapinID,saSequence) VALUES (14,72,2)');
$boundSnapins = array_column($readSnapins('hosts?snapinAssignments=1')['json']['data'] ?? [], null, 'id');
$t->check('local assignments of an imported host use its stable origin and received assignments never relay',
    ($boundSnapins[14]['snapinHost'] ?? null) === ['serverId'=>$otherOrigin, 'type'=>'host', 'id'=>91]
    && ($boundSnapins[14]['snapinAssignmentIds'] ?? null) === [72]);
$pdo->prepare("UPDATE inventory SET iObserverServerID=?, iObservation=? WHERE iID IN (41,42,44,45,46)")
    ->execute([$serverId, '{"sysSerial":"locally-collected"}']);
$pdo->prepare("INSERT INTO inventory (iID,iHostID,iObservedAt,iObserverServerID,iObservation) VALUES (47,15,NOW(),?,?)")
    ->execute([$otherOrigin, '{"sysSerial":"received"}']);
$obs = $read('inventories?limit=1&observations=1')['json'];
$obsNext = $read('inventories?limit=1&observations=1&cursor=' . rawurlencode($obs['page']['nextCursor'] ?? ''))['json'];
$t->check('observation paging keeps scope and gives the imported host its original reference',
    1 === ($one['inventoryObservations'] ?? null)
    && 1 === ($obs['inventoryObservations'] ?? null) && 2 === ($obs['page']['total'] ?? null)
    && 41 === ($obs['data'][0]['id'] ?? null)
    && 44 === ($obsNext['data'][0]['id'] ?? null)
    && $serverId === ($obsNext['data'][0]['observerServerId'] ?? null)
    && ['serverId' => $otherOrigin, 'type' => 'host', 'id' => 91] === ($obsNext['data'][0]['host'] ?? null)
    && ['sysSerial' => 'locally-collected'] === ($obsNext['data'][0]['hardware'] ?? null));
$t->check('neither legacy nor observation export shares another observer’s values',
    [] === ($read('inventories')['json']['data'] ?? null)
    && [42] === array_column($read('inventories?observations=1', 'site-b')['json']['data'] ?? [], 'id')
    && 403 === $read('inventories?observations=1', 'group-only')['status']);
foreach (['inventories?observations=2', 'inventories?observations=', 'hosts?observations=1'] as $path) {
    $refused = $read($path);
    $t->check("$path is refused: " . $refused['body'], 422 === $refused['status']
        && false !== strpos($refused['body'], 'observations=1'));
}

$pdo->exec("UPDATE `hosts` SET `hostName` = 'renamed' WHERE `hostID` = 11");
$renamed = $read('hosts?limit=1')['json'];
$t->check('server and object IDs persist across a rename and a fresh CGI process',
    $serverId === ($renamed['serverId'] ?? null) && [['id' => 11, 'name' => 'renamed']] === ($renamed['data'] ?? null));

// Host deployment settings (#3072), only on request.
$pdo->exec(
    "UPDATE `hosts` SET `hostKernel` = 'bzImage', `hostKernelArgs` = 'nomodeset', `hostDevice` = '/dev/sda',"
    . " `hostInit` = 'init.xz', `hostExitBios` = 'sanboot', `hostExitEfi` = 'refind_efi',"
    . " `hostADDomain` = 'example.test', `hostADOU` = 'OU=Lab', `hostProductKey` = 'product-key-example',"
    . " `hostUseAD` = '1' WHERE `hostID` IN (11, 14)"
);
$plain = $read('hosts');
$withSettings = $read('hosts?hostSettings=1');
$sent = array_column($withSettings['json']['data'] ?? [], null, 'id');
$expected = ['kernel' => 'bzImage', 'kernelArgs' => 'nomodeset', 'kernelDevice' => '/dev/sda', 'init' => 'init.xz',
    'biosExit' => 'sanboot', 'efiExit' => 'refind_efi', 'adDomain' => 'example.test', 'adOu' => 'OU=Lab'];
$t->check('hostSettings=1 sends the eight settings of each local host, and an unset one as an empty string: '
    . $withSettings['body'],
    200 === $withSettings['status'] && $expected === ($sent[11]['settings'] ?? null)
    && array_fill_keys(array_keys($expected), '') === ($sent[15]['settings'] ?? null) && !isset($sent[14]));
$pdo->exec("UPDATE `hosts` SET `hostKernelArgs` = 'other-site-argument' WHERE `hostID` = 12");
$siteA = $read('hosts?hostSettings=1');
$siteB = $read('hosts?hostSettings=1', 'site-b');
$t->check('a token that is limited to a site sees no host of another site, and none of its settings: ' . $siteA['body'],
    [11, 15] === array_column($siteA['json']['data'] ?? [], 'id') && false === strpos($siteA['body'], 'other-site-argument')
    && [12] === array_column($siteB['json']['data'] ?? [], 'id')
    && 'other-site-argument' === ($siteB['json']['data'][0]['settings']['kernelArgs'] ?? null)
    && false === strpos($siteB['body'], 'nomodeset'));
$t->check('no credential, join switch or product key is in the export',
    false === strpos($withSettings['body'], 'ad-user-example') && false === strpos($withSettings['body'], 'ad-password-example')
    && false === strpos($withSettings['body'], 'product-key-example') && false === strpos($withSettings['body'], 'useAd'));
$t->check('the host page advertises hostSettings with and without the parameter, and a plain record is unchanged: '
    . $plain['body'],
    1 === ($plain['json']['hostSettings'] ?? null) && 1 === ($withSettings['json']['hostSettings'] ?? null)
    && [['id' => 11, 'name' => 'renamed'], ['id' => 15, 'name' => 'local-2']] === ($plain['json']['data'] ?? null));
foreach (['hosts?hostSettings=0', 'hosts?hostSettings=', 'hosts?hostSettings=2', 'groups?hostSettings=1'] as $path) {
    $refused = $read($path);
    $t->check("$path is refused: " . $refused['body'], 422 === $refused['status']
        && false !== strpos($refused['body'], 'hostSettings=1'));
}
$plainCursor = $read('hosts?limit=1')['json']['page']['nextCursor'] ?? '';
$settingsCursor = $read('hosts?limit=1&hostSettings=1')['json']['page']['nextCursor'] ?? '';
$t->check('a cursor of one mode is refused in the other mode',
    '' !== $plainCursor && '' !== $settingsCursor
    && 200 === $read('hosts?limit=1&hostSettings=1&cursor=' . rawurlencode($settingsCursor))['status']
    && 422 === $read('hosts?limit=1&hostSettings=1&cursor=' . rawurlencode($plainCursor))['status']
    && 422 === $read('hosts?limit=1&cursor=' . rawurlencode($settingsCursor))['status']);
$both = array_column($readSnapins('hosts?snapinAssignments=1&hostSettings=1')['json']['data'] ?? [], null, 'id');
$t->check('a host that another server owns gets no settings, also on the page that holds it',
    isset($both[14]) && !isset($both[14]['settings']) && isset($both[11]['settings']));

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
$t->check('an API write of an inventory is no hardware report, so it has no time: ' . $newInventory['body'],
    201 === $newInventory['status'] && null === $pdo->query(
        'SELECT `iObservedAt` FROM `inventory` WHERE `iHostID` = ' . (int)$hostId
    )->fetchColumn());

// API v1, the versioned and the unversioned path.
$createV1 = static function (string $path, array $data) use ($db): array {
    return wsafeRequest(__FILE__, $db, 'POST', $path, json_encode($data));
};
$answers = [
    $createV1('/fog/api/v1/host', ['name' => 'v1-host', 'macs' => ['02:00:00:00:00:43']]),
    $createV1('/fog/host', ['name' => 'plain-host', 'macs' => ['02:00:00:00:00:44']]),
    $createV1('/fog/api/v1/group', ['name' => 'v1-group']),
];
$origins = $pdo->query(
    "SELECT `hostName`, `hostExportOrigin` FROM `hosts` WHERE `hostName` IN ('v1-host', 'plain-host')"
    . " UNION SELECT `groupName`, `groupExportOrigin` FROM `groups` WHERE `groupName` = 'v1-group'"
)->fetchAll(\PDO::FETCH_KEY_PAIR);
ksort($origins);
$t->check(
    'a create on API v1 marks the record local: ' . json_encode([$origins, array_column($answers, 'status')]),
    ['plain-host' => 'local', 'v1-group' => 'local', 'v1-host' => 'local'] === $origins
);

$pdo->exec("INSERT INTO images
    (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageEnabled,imageAllowRemotePull,imageGeneration)
    VALUES (17,'exportable image','exportable',1,1,1,1,12),(18,'hidden image','hidden',1,1,1,0,13)");
$pdo->exec('UPDATE hosts SET hostImage=17 WHERE hostID IN (11,12)');
// The exact permissions of the token that the replication card makes.
$card = ['group.view', 'host.view', 'imagetransfer.pull'];
$tokens->execute([1, 'assignments', hash('sha256', 'fog_export_assignments'), json_encode($card)]);
$tokens->execute([1, 'no-pull', hash('sha256', 'fog_export_no-pull'), json_encode(['host.view', 'image.view'])]);
$assignmentPermissions = implode(',', $card);
$hostPage = $read('hosts?imageAssignments=1', 'assignments', $assignmentPermissions)['json'];
$byID = array_column($hostPage['data'] ?? [], null, 'id');
$t->check('the replication card token gets references of the host site, with only source image ID and generation: '
    . json_encode($hostPage),
    1 === ($hostPage['imageAssignments'] ?? null) && !isset($byID[12], $byID[17])
    && ['id' => 17, 'generation' => 12] === ($byID[11]['imageAssignment'] ?? [])
    && array_key_exists('imageAssignment', $byID[15] ?? []) && null === $byID[15]['imageAssignment']);
$normal = $read('hosts', 'assignments', $assignmentPermissions)['json'];
$restricted = $read('hosts?imageAssignments=1', 'host-only', $assignmentPermissions)['json'];
$t->check('an old receiver or a token without the image scopes gets no assignment fields',
    !array_key_exists('imageAssignment', $normal['data'][0] ?? [])
    && !array_key_exists('imageAssignment', $restricted['data'][0] ?? []));
$pdo->exec('UPDATE hosts SET hostImage=18 WHERE hostID=11');
$hidden = $read('hosts?imageAssignments=1', 'assignments', $assignmentPermissions)['json'];
$t->check('a source image excluded from remote pull is omitted rather than exported as a removal',
    !array_key_exists('imageAssignment', $hidden['data'][0] ?? []));

// The scratch database has no foreign key, so it can hold the 0 of an old row.
$pdo->exec('UPDATE hosts SET hostImage=0 WHERE hostID=11');
$zero = $read('hosts?imageAssignments=1', 'assignments', $assignmentPermissions);
$row = $zero['json']['data'][0] ?? [];
$t->check('a host image of 0 is exported as no image: ' . $zero['body'], 11 === ($row['id'] ?? null)
    && array_key_exists('imageAssignment', $row) && null === $row['imageAssignment']);

// Each rule below leaves the host in the export, without the reference.
$pdo->exec('UPDATE hosts SET hostImage=17 WHERE hostID=11');
$unshared = static function (string $what, array $response) use ($t): void {
    $row = $response['json']['data'][0] ?? [];
    $t->check("$what gets the host with no image reference: " . $response['body'],
        200 === $response['status'] && 11 === ($row['id'] ?? null) && !array_key_exists('imageAssignment', $row));
};
$unshared('a token without imagetransfer.pull', $read(
    'hosts?imageAssignments=1', 'no-pull', 'host.view,image.view,imagetransfer.pull'
));
$unshared('an image outside the scope of the token', $read(
    'hosts?imageAssignments=1', 'assignments', $assignmentPermissions, 'GET', ['SNAP_IMAGE_OUT_OF_SCOPE' => '17']
));
$pdo->exec("INSERT INTO images
    (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageEnabled,imageAllowRemotePull,imageGeneration,imageWimSourceID)
    VALUES (19,'disabled image','disabled',1,1,0,1,14,NULL),(20,'edition image','exportable',1,1,1,1,15,17)");
foreach (['a disabled image' => 19, 'a WIM edition' => 20] as $what => $image) {
    $pdo->exec("UPDATE hosts SET hostImage=$image WHERE hostID=11");
    $unshared($what, $read('hosts?imageAssignments=1', 'assignments', $assignmentPermissions));
}

// Version 2 takes only a Bearer token, so the route cannot show the Bearer
// check of the references. Ask for them in this process.
$pdo->exec('UPDATE hosts SET hostImage=17 WHERE hostID=11');
apiRouteBindRealDb($db);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => $card]);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
$references = new \ReflectionMethod(\FOG\Router\V2PeerExport::class, 'imageAssignments');
$references->setAccessible(true);
$as = static function (int $token) use ($references): array {
    FogTestHarness::setStatic('RouteAuth', '_bearerTokenID', $token);
    return $references->invoke(null, [['id' => 11]]);
};
$bearer = $as(1);
$other = $as(0);
$t->check('a caller that is no Bearer token gets no image reference: ' . json_encode([$bearer, $other]),
    [11 => ['id' => 17, 'generation' => 12]] === $bearer && [] === $other);

// New code runs before its schema update. Creates must still work, last here
// because it takes the columns away.
$pdo->exec('ALTER TABLE `hosts` DROP COLUMN `hostExportOrigin`');
$pdo->exec('ALTER TABLE `groups` DROP COLUMN `groupExportOrigin`');
$pdo->exec('ALTER TABLE `inventory` DROP COLUMN `iObservedAt`');
$oldHost = $create('hosts', ['name' => 'old-schema', 'macs' => ['02:00:00:00:00:45']]);
$oldGroup = $create('groups', ['name' => 'old-schema']);
$oldInventory = $create('inventories', ['hostId' => json_decode($oldHost['body'], true)['id'] ?? 0]);
$t->check(
    'a host, a group and an inventory are created on a database without the new columns: '
    . $oldHost['body'] . $oldGroup['body'] . $oldInventory['body'],
    [201, 201, 201] === [$oldHost['status'], $oldGroup['status'], $oldInventory['status']]
);
$t->finish();
