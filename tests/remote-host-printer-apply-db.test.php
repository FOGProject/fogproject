<?php

use FOG\Auth\Authorization;
use FOG\Db\DatabaseManager;
use FOG\Items\Host;
use FOG\Items\PrinterAssociation;
use FOG\Service\NodeWrites;
use FOG\Service\RemoteHostPrinterApply;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('hostprinterapply');
$t = new FogChecks();
$db->exec("INSERT INTO roles (rID,rName) VALUES (1,'Printer operator')");
$db->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
$db->exec('INSERT INTO roleUserAssoc (ruaRoleID,ruaUserID) VALUES (1,1)');
$server = str_repeat('a', 32);
$pin = base64_encode(hash('sha256', 'fixture public key', true));
$peerLock = static fn (): string => $pin;
$db->prepare('INSERT INTO peerExportIdentity (peiSlot,peiServerID) VALUES (1,?)')->execute([str_repeat('b', 32)]);
$db->prepare('INSERT INTO remoteApplyPeers (rapServerID,rapRemoteID,rapPin) VALUES (?,1,?)')->execute([$server, $pin]);
$db->exec("INSERT INTO remoteServers (rsID,rsName,rsURL) VALUES (1,'Source','https://source.example.test/fog')");
$db->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin,hostPrinterLevel) VALUES (9,'Bound fixture','imported','2')");
$db->prepare("INSERT INTO remoteApplyObjects (raoServerID,raoType,raoSourceID,raoLocalID,raoSeen,raoApplied)
    VALUES (?,'host',77,9,'{}','{}')")->execute([$server]);
$db->exec("INSERT INTO printers (pID,pAlias,pConfig) VALUES (11,'Local default','Network'),(12,'Mapped','Cups'),(13,'Replacement','Network')");
$db->exec("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault,paError) VALUES (9,11,1,'local status')");
$link = $db->prepare('INSERT INTO remotePrinters (rprPeerID,rprSourceServer,rprSourceID,rprLocalID) VALUES (1,?,?,?)');
$link->execute([$server, 31, 12]);
$link->execute([$server, 32, 11]);
$link->execute([$server, 33, 12]);
$link->execute([str_repeat('c', 32), 34, 13]);

$all = [31, 32, 33, 34, 35];
$catalog = [];
foreach ($all as $id) {
    $catalog[$id] = ['name' => 'Source ' . $id, 'type' => 'Cups'];
}
$take = static function (array $ids, string $review = '', ?array $entries = null, ?callable $lock = null) use ($server, $peerLock, $catalog): array {
    return RemoteHostPrinterApply::take(1, $server, 77, [
        'origin' => ['type' => 'host', 'serverId' => $server, 'id' => 77], 'assignments' => $ids,
    ], $entries ?? $catalog, $lock ?? $peerLock, $review);
};
$refusal = static function (callable $action): int {
    try {
        $action();
    } catch (\Exception $error) {
        return (int)$error->getCode();
    }
    return 0;
};
$ids = static function () use ($db): array {
    return array_map('intval', $db->query('SELECT paPrinterID FROM printerAssoc ORDER BY paID')->fetchAll(\PDO::FETCH_COLUMN));
};
$audits = static fn (): int => (int)$db->query("SELECT COUNT(*) FROM auditLog WHERE alType='remote.printer.assignment'")->fetchColumn();

$db->exec('ALTER TABLE printerAssoc DROP COLUMN paRemoteApplied');
DatabaseManager::forgetTableColumns();
$t->check('a pre-upgrade receiver refuses preview', 503 === $refusal(static fn () => $take($all)));
$before = (new PrinterAssociation())->set('hostID', 9)->set('printerID', 13);
$t->check('a pre-upgrade receiver still saves an assignment', (bool)$before->save() && [11, 13] === $ids());
$db->exec('DELETE FROM printerAssoc WHERE paPrinterID=13');
$migration = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3089-host-printer-apply.php';
foreach ($migration['run']() as $sql) {
    $db->exec($sql);
}
DatabaseManager::forgetTableColumns();
$t->check('the named migration is additive and idempotent', [] === $migration['run']() && [11] === $ids());
$preview = $take($all);
$t->check('preview deduplicates targets, preserves an existing local link, and checks pairing identity',
    ['Mapped'] === array_column($preview['changes'], 'name') && [34, 35] === array_column($preview['pending'], 'source')
    && [11] === $ids() && 0 === $audits());

$db->exec("UPDATE remotePrinters SET rprLocalID=13 WHERE rprSourceID=31");
$t->check('a concurrent remap invalidates the preview', 409 === $refusal(static fn () => $take($all, $preview['review'])) && [11] === $ids());
$db->exec("UPDATE remotePrinters SET rprLocalID=12 WHERE rprSourceID=31");
$changed = $catalog;
$changed[31]['name'] = 'Renamed source';
$t->check('a changed source catalog invalidates the preview', 409 === $refusal(static fn () => $take($all, $preview['review'], $changed)));
$t->check('a new local association invalidates an earlier preview', 409 === $refusal(static function () use ($db, $take, $all, $preview): void {
    $db->exec('INSERT INTO printerAssoc (paHostID,paPrinterID) VALUES (9,13)');
    $take($all, $preview['review']);
}));
$db->exec('DELETE FROM printerAssoc WHERE paPrinterID=13');
$t->check('a source with a changed pin cannot apply', 409 === $refusal(static fn () => $take($all, '', null, static fn (): string => 'changed')));

NodeWrites::useForTest(null, true);
try {
    $t->check('storage nodes cannot apply', 403 === $refusal(static fn () => $take($all, $preview['review'])));
} finally {
    NodeWrites::useForTest();
}
$db->exec("DELETE FROM rolePermissions WHERE rpName='*'");
$t->check('current permissions are required again at apply', 403 === $refusal(static fn () => $take($all, $preview['review'])));
$db->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'remoteserver.edit'),(1,'host.edit'),(1,'printer.view')");
$db->exec("INSERT INTO sites (siteID,siteName) VALUES (101,'Operator site'),(102,'Other site')");
$db->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (101,1)');
$db->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (102,9)');
$t->check('a host outside the operator site cannot be previewed or modified',
    404 === $refusal(static fn () => $take($all)) && 404 === $refusal(static fn () => $take($all, $preview['review'])));
$db->exec('UPDATE siteHostMembers SET shmSiteID=101 WHERE shmHostID=9');
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register('OBJECT_SCOPE_CHECK', static function ($args): void {
    if ($args['node'] === 'printer' && (int)$args['id'] === 12) {
        $args['allowed'] = false;
    }
});
$restricted = $take($all);
$t->check('a printer outside object scope is pending and makes the old preview stale',
    [] === $restricted['changes'] && [31, 33, 34, 35] === array_column($restricted['pending'], 'source')
    && 409 === $refusal(static fn () => $take($all, $preview['review'])) && [11] === $ids());
$db->exec('DELETE FROM rolePermissions WHERE rpRoleID=1');
$db->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
Authorization::resetCache();

$db->exec("CREATE TRIGGER reject_printer_audit BEFORE INSERT ON auditLog FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
$t->check('audit failure rolls the addition back', 500 === $refusal(static fn () => $take($all, $preview['review']))
    && [11] === $ids() && 0 === $audits());
$db->exec('DROP TRIGGER reject_printer_audit');
$t->check('apply adds a native non-default association', ['applied' => 1] === $take($all, $preview['review'])
    && [11, 12] === $ids() && 1 === $audits()
    && 1 === (int)$db->query('SELECT paRemoteApplied FROM printerAssoc WHERE paPrinterID=12 AND paIsDefault=0')->fetchColumn());
$t->check('the prior preview cannot be replayed after another writer applied it',
    409 === $refusal(static fn () => $take($all, $preview['review'])) && [11, 12] === $ids() && 1 === $audits());
$empty = $take([]);
$t->check('a removed source assignment never removes or rewrites a local row',
    ['applied' => 0] === $take([], $empty['review']) && [11, 12] === $ids() && 1 === $audits()
    && 'local status' === $db->query('SELECT paError FROM printerAssoc WHERE paPrinterID=11 AND paIsDefault=1 AND paRemoteApplied=0')->fetchColumn()
    && '2' === (string)$db->query('SELECT hostPrinterLevel FROM hosts WHERE hostID=9')->fetchColumn());

// A person's own writes of a received row.
$db->exec("INSERT INTO hosts (hostID,hostName) VALUES (10,'Second host')");
$rowID = static fn (): int => (int)$db->query('SELECT paID FROM printerAssoc WHERE paHostID=9 AND paPrinterID=12')->fetchColumn();
$mark = static function (int $host, int $printer) use ($db): int {
    return (int)$db->query("SELECT paRemoteApplied FROM printerAssoc WHERE paHostID=$host AND paPrinterID=$printer")->fetchColumn();
};
$received = static function () use ($db): void {
    $db->exec('DELETE FROM printerAssoc WHERE paHostID IN (9,10) AND paPrinterID<>11');
    $db->exec('INSERT INTO printerAssoc (paHostID,paPrinterID,paRemoteApplied) VALUES (9,12,1)');
};
$received();
(new PrinterAssociation($rowID()))->set('appliedAt', '2026-01-02 03:04:05')->set('error', 'agent report')->save();
(new PrinterAssociation($rowID()))->set('isDefault', 1)->save();
$t->check('the applied state or the default flag alone keeps the source', 1 === $mark(9, 12));
// The host page refuses a name with a space.
$db->exec("UPDATE printerAssoc SET paIsDefault=0 WHERE paPrinterID=12");
$db->exec("UPDATE hosts SET hostName='bound' WHERE hostID=9");
(new Host(9))->addPrinter([12])->save();
$t->check('adding an assigned printer again does not fail and keeps the row', [11, 12] === $ids() && 1 === $mark(9, 12));
$saved = (new PrinterAssociation())->set('hostID', 9)->set('printerID', 12)->save();
$t->check('an assignment that a person makes again belongs to this server',
    (bool)$saved && [11, 12] === $ids() && 0 === $mark(9, 12));
$received();
(new PrinterAssociation($rowID()))->set('hostID', 10)->save();
$t->check('an assignment moved to another host belongs to this server', [11, 12] === $ids() && 0 === $mark(10, 12));
$received();
(new PrinterAssociation($rowID()))->set('printerID', 13)->save();
$t->check('an assignment moved to another printer belongs to this server', [11, 13] === $ids() && 0 === $mark(9, 13));
$t->finish();
