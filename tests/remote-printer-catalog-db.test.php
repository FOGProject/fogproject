<?php

use FOG\Auth\Authorization;
use FOG\Auth\TokenScope;
use FOG\Items\APIToken;
use FOG\Items\Schema;
use FOG\Service\RemotePrinterCatalog;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP printer catalog: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/named-schema-db.php';

$db = efdBoot('remoteprinter');
$t = new FogChecks();
$server = str_repeat('a', 32);
$db->prepare('INSERT INTO peerExportIdentity (peiSlot,peiServerID) VALUES (1,?)')->execute([$server]);
$db->exec("INSERT INTO roles (rID,rName) VALUES (1,'Printer operator')");
$db->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
$db->exec('INSERT INTO roleUserAssoc (ruaRoleID,ruaUserID) VALUES (1,1)');
$db->exec("INSERT INTO remoteServers (rsID,rsName,rsURL,rsEnabled) VALUES (1,'Peer','https://peer.example.test/fog',1)");
$db->exec("INSERT INTO apiTokens (atID,atUserID,atName,atHash,atEnabled,atScopes) VALUES
    (1,1,'legacy',REPEAT('a',64),1,NULL),(2,1,'wild',REPEAT('b',64),1,'[\"*\"]'),
    (3,1,'catalog',REPEAT('c',64),1,'[\"printercatalog.export\"]')");
$before = $db->query('SELECT atScopes FROM apiTokens ORDER BY atID')->fetchAll(\PDO::FETCH_COLUMN);
$db->exec('DROP TABLE remotePrinters');
$steps = array_column(Schema::namedSteps(), null, 'id');
$step = $steps['gh3089-remote-printer-catalog'];
$sink = new NamedErrorSink();
$execute = namedExecutor($sink);
$migrate = static function () use ($step, $execute): bool {
    $actions = $step['run']();
    foreach ($actions as $action) {
        if (!$execute($action, $step['id'], $actions)) {
            return false;
        }
    }
    return true;
};
$t->check('additive migration runs on an existing pair', $migrate());
$t->check('the migration can be replayed', $migrate());
$t->check('replay preserves the existing pairing and token scopes',
    $before === $db->query('SELECT atScopes FROM apiTokens ORDER BY atID')->fetchAll(\PDO::FETCH_COLUMN)
    && (int)$db->query('SELECT COUNT(*) FROM remoteServers')->fetchColumn() === 1);
$t->check('existing unscoped and wildcard tokens do not opt in',
    !RemotePrinterCatalog::mayExport(new APIToken(1)) && !RemotePrinterCatalog::mayExport(new APIToken(2)));
TokenScope::bind(1, [RemotePrinterCatalog::PERMISSION]);
$t->check('explicit scope authorizes the catalog without the full printer API scope',
    RemotePrinterCatalog::mayExport(new APIToken(3)) && !Authorization::can('printer.view'));
$db->exec("UPDATE rolePermissions SET rpName='printercatalog.export' WHERE rpRoleID=1");
Authorization::resetCache();
$t->check('the token owner must also be allowed to view printers', !RemotePrinterCatalog::mayExport(new APIToken(3)));
$db->exec("UPDATE rolePermissions SET rpName='printer.view' WHERE rpRoleID=1");
Authorization::resetCache();
$t->check('the token owner must hold the catalog permission', !RemotePrinterCatalog::mayExport(new APIToken(3)));
$db->exec("UPDATE rolePermissions SET rpName='*' WHERE rpRoleID=1");
Authorization::resetCache();
TokenScope::clear();

$db->exec("INSERT INTO printers (pID,pAlias,pConfig,pDefFile,pConfigFile,pIP,pURI,pPort)
    VALUES (5,'Shared name','Network','DRIVER_CANARY','CONFIG_CANARY','ADDRESS_CANARY','URI_CANARY','PORT_CANARY'),
           (9,'Other','Cups','','','','','')");
$page = RemotePrinterCatalog::export(RemotePrinterCatalog::serverId(), 0, 1);
$data = $page['data'][0];
$t->check('the export has only data and presence flags', $page['serverId'] === $server
    && $data === ['id'=>5,'name'=>'Shared name','type'=>'Network','hasDriver'=>true,'hasConfig'=>true]
    && strpos(json_encode($page), 'CANARY') === false);
$withExtraFields = $page;
$withExtraFields['data'][0]['driverFile'] = 'DRIVER_CANARY';
$t->check('the receiver projects only the public fields of a peer response',
    RemotePrinterCatalog::decode((string)json_encode($withExtraFields)) === $page);
$t->check('pagination and exact selection use immutable IDs', $page['next'] === 5
    && RemotePrinterCatalog::export($server, 5, 1)['data'][0]['id'] === 9
    && RemotePrinterCatalog::export($server, 0, 100, 9)['data'][0]['hasDriver'] === false
    && RemotePrinterCatalog::export($server, 0, 100, 6)['data'] === []);
$t->check('a shared name creates no implicit mapping', RemotePrinterCatalog::links(1, $server, $page['data']) === []);
$lock = static function (): void {};
$mapped = RemotePrinterCatalog::map(1, $server, 5, 0, 9, null, $lock);
$t->check('explicit mapping may use a different local ID and name', $mapped['localId'] === 9
    && RemotePrinterCatalog::links(1, $server, $page['data']) === [5=>9]);
$t->check('same remote ID at a different source identity does not inherit the mapping',
    RemotePrinterCatalog::links(1, str_repeat('b', 32), $page['data']) === []);

$refused = static function (callable $call, int $code): bool {
    try {
        $call();
        return false;
    } catch (\Exception $error) {
        return $error->getCode() === $code;
    }
};
$t->check('a stale preview cannot replace a mapping',
    $refused(static fn () => RemotePrinterCatalog::map(1, $server, 5, 0, 5, null, $lock), 409)
    && RemotePrinterCatalog::links(1, $server, $page['data']) === [5=>9]);
$t->check('a map with no source printer, no target or a bad server ID is refused',
    $refused(static fn () => RemotePrinterCatalog::map(1, $server, 0, 0, 9, null, $lock), 400)
    && $refused(static fn () => RemotePrinterCatalog::map(1, $server, 6, 0, 0, null, $lock), 400)
    && $refused(static fn () => RemotePrinterCatalog::map(1, 'x', 6, 0, 9, null, $lock), 400));
$t->check('a missing local target is refused',
    $refused(static fn () => RemotePrinterCatalog::map(1, $server, 6, 0, 100, null, $lock), 404));
$t->check('local creation never overwrites a same-name record',
    $refused(static fn () => RemotePrinterCatalog::map(1, $server, 6, 0, 0, ['name'=>'Shared name','config'=>'Network'], $lock), 409));
$t->check('rechecking permissions inside the write prevents a revoked edit',
    $refused(static fn () => RemotePrinterCatalog::map(1, $server, 6, 0, 5, null, static function () use ($db): void {
        $db->exec('DELETE FROM rolePermissions');
    }), 403));
Authorization::resetCache();
$local = RemotePrinterCatalog::map(1, $server, 6, 0, 0,
    ['name'=>'Created locally','config'=>'Network','file'=>'local-driver','configFile'=>'local-settings'], $lock)['localId'];
$created = $db->query("SELECT pDefFile,pConfigFile,pIP FROM printers WHERE pID=$local")->fetch(\PDO::FETCH_NUM);
$t->check('a new printer uses only local settings', $created === ['local-driver','local-settings','']);
$t->check('mapping creates neither assignments nor jobs', 0 === (int)$db->query(
    'SELECT (SELECT COUNT(*) FROM printerAssoc)+(SELECT COUNT(*) FROM groupPrinterAssoc)+(SELECT COUNT(*) FROM tasks)'
)->fetchColumn());
$db->exec("DELETE FROM printers WHERE pID=$local");
$t->check('deleting a local printer cascades only its mapping', 1 === (int)$db->query('SELECT COUNT(*) FROM remotePrinters')->fetchColumn()
    && 'DRIVER_CANARY' === $db->query('SELECT pDefFile FROM printers WHERE pID=5')->fetchColumn());
$db->exec('DELETE FROM remoteServers WHERE rsID=1');
$t->check('deleting a pairing removes its mappings and preserves local printers',
    0 === (int)$db->query('SELECT COUNT(*) FROM remotePrinters')->fetchColumn()
    && 2 === (int)$db->query('SELECT COUNT(*) FROM printers')->fetchColumn());
$t->finish();
