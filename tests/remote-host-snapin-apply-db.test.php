<?php

use FOG\Service\NodeWrites;
use FOG\Service\RemoteHostSnapinApply;
use FOG\Router\V2PeerExport;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('hostsnapinapply');
$checks = new FogChecks();
$server = str_repeat('a', 32);
$localServer = str_repeat('b', 32);
$origin = ['serverId' => $server, 'type' => 'host', 'id' => 77];
$db->prepare('INSERT INTO peerExportIdentity (peiSlot,peiServerID) VALUES (1,?)')->execute([$localServer]);
$pin = base64_encode(hash('sha256', 'fixture public key', true));
$peerLock = static fn (): string => $pin;
$db->prepare('INSERT INTO remoteApplyPeers (rapServerID,rapRemoteID,rapPin) VALUES (?,1,?)')->execute([$server, $pin]);
$db->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (9,'Bound fixture','imported')");
$db->prepare("INSERT INTO remoteApplyObjects (raoServerID,raoType,raoSourceID,raoLocalID,raoSeen,raoApplied)
    VALUES (?,'host',77,9,'{}','{}')")->execute([$server]);
$hash = hash('sha512', 'synthetic');
$snapin = $db->prepare('INSERT INTO snapins (sID,sName,sFilePath,sHash,sEnabled) VALUES (?,?,?,?,?)');
foreach ([[11,'Local first',0],[12,'Local second',0],[21,'Disabled Pick',0],[22,'Enabled Pick',1],[23,'Local edit',0]] as [$id,$name,$enabled]) {
    $snapin->execute([$id, $name, "fixture-$id.bin", $hash, $enabled]);
}
$db->exec('INSERT INTO snapinAssoc (saHostID,saSnapinID,saSequence) VALUES (9,12,2),(9,11,1)');
$link = $db->prepare("INSERT INTO remoteSnapins
    (rspServerID,rspSourceID,rspLocalID,rspSourceName,rspHash,rspUserID,rspGroupID,rspState)
    VALUES (1,?,?,?,?,1,9,'complete')");
$link->execute([31,21,'Disabled source',$hash]);
$link->execute([32,22,'Enabled source',$hash]);
$link->execute([33,11,'Already local',$hash]);
$catalog = [
    31 => ['name'=>'Disabled source','sha512'=>$hash],
    32 => ['name'=>'Enabled source','sha512'=>$hash],
    33 => ['name'=>'Already local','sha512'=>$hash],
];
$order = static fn (): array => array_map('intval', $db->query(
    'SELECT saSnapinID FROM snapinAssoc WHERE saHostID=9 ORDER BY saSequence,saID'
)->fetchAll(\PDO::FETCH_COLUMN));
$take = static function (array $assignments, string $review = '', array $confirmed = [], ?array $entries = null) use ($server, $origin, $catalog, $peerLock): array {
    return RemoteHostSnapinApply::take(1, $server, 77, $origin, $assignments, $entries ?? $catalog, $peerLock, $review, $confirmed);
};
$refusal = static function (callable $call): int {
    try {
        $call();
    } catch (\RuntimeException $error) {
        return (int)$error->getCode();
    }
    return 0;
};

$preview = $take([32, 31, 33, 99]);
$checks->check('preview resolves independent IDs and defers the missing Pick', array_keys($preview['changes']) === ['add-22', 'add-21']
    && $preview['changes']['add-22']['confirm'] && !$preview['changes']['add-21']['confirm']
    && $preview['pending'] === [99] && $order() === [11,12]);
$checks->check('enabled additions require their own confirmation', $refusal(static fn () => $take([32,31,33,99], $preview['review'])) === 409
    && $order() === [11,12]);
NodeWrites::useForTest(null, true);
try {
    $checks->check('storage nodes cannot preview or apply host Snapin assignments',
        $refusal(static fn () => $take([32,31,33,99])) === 403
        && $refusal(static fn () => $take([32,31,33,99], $preview['review'], ['add-22'])) === 403
        && $order() === [11,12]);
} finally {
    NodeWrites::useForTest();
}
$take([32,31,33,99], $preview['review'], ['add-22']);
$checks->check('local order and ownership are preserved; remote assignments follow source order', $order() === [11,12,22,21]
    && (int)$db->query("SELECT COUNT(*) FROM snapinAssoc WHERE saRemoteOrigin=''")->fetchColumn() === 2);
$checks->check('repeated previews produce no writes', $take([32,31,33,99])['changes'] === []);
$changed = $catalog;
$changed[32]['sha512'] = hash('sha512', 'different');
$checks->check('changed remote bytes stay pending', $take([32,31,33], '', [], $changed)['pending'] === [32] && $order() === [11,12,22,21]);

$remove = $take([31]);
$checks->check('removal preview only contains imported assignments', isset($remove['changes']['remove-22'])
    && $remove['changes']['remove-22']['confirm'] && !isset($remove['changes']['remove-11']));
$checks->check('unconfirmed removals leave the state intact', $refusal(static fn () => $take([31], $remove['review'])) === 409
    && $order() === [11,12,22,21]);
$db->exec('INSERT INTO snapinAssoc (saHostID,saSnapinID,saSequence) VALUES (9,23,9)');
$checks->check('a parallel local edit requires another preview without any write',
    $refusal(static fn () => $take([31], $remove['review'], ['remove-22'])) === 409 && $order() === [11,12,22,21,23]);
$fresh = $take([31]);
$take([31], $fresh['review'], ['remove-22']);
$checks->check('confirmed source removal and order keep all local rows', $order() === [11,12,23,21]);
$checks->check('writes create no execution tasks', (int)$db->query('SELECT COUNT(*) FROM snapinTasks')->fetchColumn() === 0);

FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['remoteserver.edit','host.edit']]);
$checks->check('revoked Snapin permission is refused before preview or apply', $refusal(static fn () => $take([31])) === 403
    && $refusal(static fn () => $take([31], $fresh['review'], ['remove-22'])) === 403);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['remoteserver.edit','host.edit','snapin.view']]);

$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$scope = '';
$hooks->register('OBJECT_SCOPE_CHECK', static function (array $args) use (&$scope): void {
    if ($scope === $args['node']) {
        $args['allowed'] = false;
    }
});
$scope = 'host';
$checks->check('host outside the operator site cannot be previewed or modified',
    $refusal(static fn () => $take([31])) === 404 && $order() === [11,12,23,21]);
$scope = 'snapin';
$checks->check('an out-of-scope Snapin stays pending without a name or an action',
    $take([31])['pending'] === [31] && $take([31])['changes'] === []);
$scope = '';
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$pages = static function (string $path) use ($server, $origin): string {
    $requested = strpos($path, 'snapinAssignments=1') !== false;
    return json_encode(['version'=>V2PeerExport::VERSION,'serverId'=>$server,'snapinAssignments'=>1,
        'page'=>['total'=>2,'returned'=>2,'nextCursor'=>null],
        'data'=>[['id'=>77] + ($requested ? ['snapinHost'=>$origin,'snapinAssignmentIds'=>[32,31]] : []),['id'=>78]]],
        JSON_THROW_ON_ERROR);
};
$checks->check('export fetch distinguishes ordered assignments from withheld information',
    RemoteHostSnapinApply::fetch($pages, $server) === [77=>['origin'=>$origin,'assignments'=>[32,31]],78=>null]);
$checks->check('older producers cannot authorize removals', $refusal(static fn () =>
    RemoteHostSnapinApply::fetch(static fn (): string => '{"version":1}', $server)) === 409);

$localOrigin = ['serverId' => $localServer, 'type' => 'host', 'id' => 909];
$db->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (909,'Owned fixture','local')");
$owned = RemoteHostSnapinApply::take(1, $server, 567, $localOrigin, [31], $catalog, $peerLock);
RemoteHostSnapinApply::take(1, $server, 567, $localOrigin, [31], $catalog, $peerLock, $owned['review']);
$checks->check('an assignment exported by a peer resolves to a host owned here through canonical origin',
    (int)$db->query('SELECT saSnapinID FROM snapinAssoc WHERE saHostID=909')->fetchColumn() === 21);

$checks->finish();
