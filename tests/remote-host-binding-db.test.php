<?php
/**
 * Explicit Remote FOG host binding and release against a scratch database.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

use FOG\Audit\Audit;
use FOG\Items\User;
use FOG\Router\V2PeerExport;
use FOG\Service\RemoteApply;
use FOG\Util\PeerExportOrigin;

if (!getenv('FOG_TEST_DSN')) {
    exit(0);
}
require __DIR__ . '/lib/api-write-safety-db.php';
FogTestHarness::boot('remote-host-binding-db');
$db = wsafeSetup();
$pdo = wsafePdo($db);
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$actor = new User(1);
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $actor);
}
$permissions = static function (array $nodes): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $nodes]);
};
$permissions(['*']);
$t = new FogChecks();
$origin = str_repeat('b', 32);
$pin = str_repeat('A', 43) . '=';
$pair = static fn(): string => $pin;
$pdo->prepare('INSERT INTO peerExportIdentity VALUES (1,?)')->execute([str_repeat('a', 32)]);
$pdo->prepare('INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin) VALUES (9,?,?,?)')
    ->execute(['source', 'https://source.example.test/fog', $pin]);
$pdo->prepare('INSERT INTO remoteApplyPeers (rapRemoteID,rapServerID,rapPin) VALUES (9,?,?)')->execute([$origin,$pin]);
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostDesc,hostExportOrigin) VALUES
    (11,'existing','local settings','local'),(12,'second','other site','imported')");
$pdo->exec("INSERT INTO hostMAC (hmID,hmHostID,hmMAC,hmPrimary,hmPending) VALUES
    (21,11,'02:00:00:00:11:01',1,0),(22,11,'02:00:00:00:11:02',0,1),(23,12,'02:00:00:00:11:03',1,0)");
$pdo->exec("INSERT INTO inventory (iHostID,iSystemUUID,iSysserial) VALUES (11,'local-uuid','local-serial')");
$pdo->exec("INSERT INTO `groups` (groupName,groupExportOrigin) VALUES ('local-group','local')");
$pdo->exec('INSERT INTO groupMembers (gmHostID,gmGroupID) VALUES (11,1)');
$pdo->exec("INSERT INTO agentEnrollment (aeHostID,aeFingerprint,aeCSR,aeState)
    VALUES (11,REPEAT('b',64),'synthetic','approved')");
$ownership = static fn(): string => (string)$pdo->query('SELECT hostExportOrigin FROM hosts WHERE hostID=11')->fetchColumn();
$rows = static fn(): array => $pdo->query('CHECKSUM TABLE hostMAC, inventory, groupMembers, agentEnrollment')
    ->fetchAll(\PDO::FETCH_KEY_PAIR);
$before = $rows();
$inventory = array_flip(V2PeerExport::fields('inventory'));
$snapshot = ['serverId' => $origin, 'collections' => [
    'host' => [31 => ['name' => 'source-host']],
    'macaddressassociation' => [
        41 => ['hostId' => 31, 'mac' => '02:00:00:00:11:01', 'primary' => true, 'pending' => false],
        42 => ['hostId' => 31, 'mac' => '02:00:00:00:11:04', 'primary' => false, 'pending' => false],
    ],
    'inventory' => [51 => ['hostId' => 31, $inventory['iSystemUUID'] => 'source-uuid', $inventory['iSysserial'] => 'source-serial']],
]];
$bind = static function (string $review = '', bool $ack = false, int $host = 11) use (&$snapshot, $pair): array {
    return RemoteApply::existingHost(9, $snapshot, 31, $host, $pair, $review, $ack);
};
$rejects = static function (callable $action, int $code): bool {
    try {
        $action();
    } catch (\RuntimeException $error) {
        return $error->getCode() === $code;
    }
    return false;
};
$review = $bind();
$t->check('comparison includes both inventories and all MACs without binding', $review['warning']
    && $review['source']['uuid'] === 'source-uuid' && $review['local']['serial'] === 'local-serial'
    && count($review['source']['macs']) === 2 && count($review['local']['macs']) === 2
    && 'local' === $ownership() && $before === $rows());
// The same export from a source that sends observations. Host 31 of another server is another host.
$observations = static function (string $uuid, string $serial) use ($origin): array {
    $row = static fn (int $id, string $owner, array $hardware): array => ['id' => $id, 'observerServerId' => $origin,
        'host' => ['serverId' => $owner, 'type' => 'host', 'id' => 31], 'collectedAt' => '2026-01-02T03:04:05Z', 'hardware' => $hardware];
    $inventory = [
        $row(50, str_repeat('c', 32), ['sysUuid' => 'other-uuid', 'sysSerial' => 'other-serial']),
        $row(51, $origin, ['sysUuid' => $uuid, 'sysSerial' => $serial]),
    ];
    return RemoteApply::fetch(static function (string $path) use ($origin, $inventory): string {
        $rows = 0 === strpos($path, '/api/v2' . V2PeerExport::pathOf('inventory') . '?') ? $inventory : [];
        return (string)json_encode(['version' => 1, 'serverId' => $origin, 'inventoryObservations' => 1, 'data' => $rows,
            'page' => ['returned' => count($rows), 'total' => count($rows), 'nextCursor' => null]]);
    })['collections']['inventory'];
};
$oldShape = $snapshot['collections']['inventory'];
$snapshot['collections']['inventory'] = $observations('source-uuid', 'source-serial');
$observed = $bind();
$t->check('a comparison with observation rows shows the same evidence', $review['source'] === $observed['source'] && $observed['warning']);
$snapshot['collections']['inventory'] = $observations('LOCAL-UUID', 'local-serial');
$t->check('a comparison with observation rows does not warn when the hardware is the same', false === $bind()['warning']);
// Each server can hold the plain or the HTML-escaped form of one serial (#4567).
$stored = $pdo->prepare('UPDATE inventory SET iSysserial=? WHERE iHostID=11');
foreach ([
    'the source has the escaped form' => ['A&amp;1&lt;2&quot;', 'A&1<2"', false],
    'this server has the escaped form' => ['A&1<2"', 'A&amp;1&lt;2&quot;', false],
    'both have the escaped form' => ['A&amp;1', 'A&amp;1', false],
    'only the case is different' => ['a&1', 'A&amp;1', false],
    'the serials are different' => ['A&amp;1', 'A&2', true],
    'this server has no serial' => ['A&amp;1', '', true],
] as $what => [$sourceSerial, $localSerial, $warns]) {
    $stored->execute([$localSerial]);
    $snapshot['collections']['inventory'] = $observations('local-uuid', $sourceSerial);
    $t->check("$what: " . ($warns ? 'a warning' : 'no warning'), $warns === $bind()['warning']);
}
$stored->execute(['local-serial']);
$snapshot['collections']['inventory'] = $oldShape;
$t->check('an unacknowledged mismatch cannot bind', $rejects(static fn() => $bind($review['review']), 409));
$snapshot['collections']['host'][31]['name'] = 'renamed-source';
$t->check('stale comparison refuses confirmation', $rejects(static fn() => $bind($review['review'], true), 409));
$snapshot['collections']['macaddressassociation'][42]['mac'] = '02:00:00:00:11:03';
$t->check('a source MAC belonging to another host refuses the bind', $rejects($bind, 409));
$message = static function () use ($bind): string {
    try {
        $bind();
    } catch (\RuntimeException $error) {
        return $error->getMessage();
    }
    return '';
};
$t->check('the refusal names that host', false !== strpos($message(), 'second'));
$pdo->exec('UPDATE hosts SET hostMaintenanceOnly=1 WHERE hostID=12');
$t->check('a source MAC on a temporary firmware host refuses the bind, and does not name the host',
    $rejects($bind, 409) && 'A source MAC address belongs to another host.' === $message());
$pdo->exec('UPDATE hosts SET hostMaintenanceOnly=0 WHERE hostID=12');
$snapshot['collections']['macaddressassociation'][42]['mac'] = '02:00:00:00:11:04';
$pdo->exec('UPDATE hosts SET hostMaintenanceOnly=1 WHERE hostID=11');
$t->check('a temporary firmware host cannot be compared or bound', $rejects($bind, 404)
    && $rejects(static fn() => $bind($review['review'], true), 404) && 'local' === $ownership());
$pdo->exec('UPDATE hosts SET hostMaintenanceOnly=0 WHERE hostID=11');
$t->check('a different host with no shared MAC cannot be attached', $rejects(static fn() => $bind('', false, 12), 409));
foreach (['local', 'source'] as $side) {
    $snapshot['collections']['macaddressassociation'][41]['pending'] = 'source' === $side;
    $pdo->exec('UPDATE hostMAC SET hmPending=' . (int)('local' === $side) . ' WHERE hmID=21');
    $t->check("a shared MAC that is pending on the $side host is no evidence", $rejects($bind, 409));
}
$snapshot['collections']['macaddressassociation'][41]['pending'] = false;
$pdo->exec('UPDATE hosts SET hostPending=1 WHERE hostID=11');
$t->check('a pending host cannot be bound', $rejects($bind, 409));
$pdo->exec('UPDATE hosts SET hostPending=0 WHERE hostID=11');
$t->check('an approved host with an approved shared MAC can be compared', '' !== $bind()['review']);
$permissions(['host.edit']);
$t->check('host edit alone cannot bind', $rejects($bind, 403));
$permissions(['*']);
$t->check('a storage node cannot bind or release', (static function () use ($rejects, $bind, $pair): bool {
    \FOG\Service\NodeWrites::useForTest(null, true);
    try {
        return $rejects($bind, 400) && $rejects(static fn() => RemoteApply::releaseHost(9, 11, $pair), 400);
    } finally {
        \FOG\Service\NodeWrites::useForTest(null, null);
    }
})());
$t->check('a certificate that is not the recorded one cannot bind', $rejects(
    static fn() => RemoteApply::existingHost(9, $snapshot, 31, 11, static fn(): string => str_repeat('B', 43) . '='), 409)
    && $rejects(static fn() => RemoteApply::existingHost(9, $snapshot, 31, 11, static fn(): string => ''), 409)
    && $rejects(static fn() => RemoteApply::existingHost(8, $snapshot, 31, 11, $pair), 409));
$snapshot['refused']['macaddressassociation'] = [['row' => ['hostId' => 31]]];
$t->check('an invalid MAC record of the source host refuses the bind', $rejects($bind, 409));
unset($snapshot['refused']);
$snapshot['collections']['macaddressassociation'][43] = $snapshot['collections']['macaddressassociation'][41];
$t->check('a source MAC that appears twice refuses the bind', $rejects($bind, 409));
unset($snapshot['collections']['macaddressassociation'][43]);
$object = $pdo->prepare('INSERT INTO remoteApplyObjects (raoServerID,raoType,raoSourceID,raoLocalID,raoSeen,raoApplied) VALUES (?,?,?,?,"[]","[]")');
foreach ([
    'the source host is bound to another host' => [$origin, 'host', 31, 12],
    'the local host is bound to another source host' => [$origin, 'host', 32, 11],
    'the local host is bound to another server' => [str_repeat('c', 32), 'host', 31, 11],
] as $what => $values) {
    $object->execute($values);
    $t->check("no bind when $what", $rejects($bind, 409));
    $pdo->exec('DELETE FROM remoteApplyObjects');
}
foreach ([
    'the source MAC is bound to another row' => [$origin, 'macaddressassociation', 41, 23],
    'the local MAC is bound to another source row' => [$origin, 'macaddressassociation', 49, 21],
] as $what => $values) {
    $object->execute($values);
    $review = $bind();
    $t->check("no bind when $what", $rejects(static fn() => $bind($review['review'], true), 409) && 'local' === $ownership());
    $pdo->exec('DELETE FROM remoteApplyObjects');
}
$permissions(['remoteserver.edit']);
$t->check('remote edit alone cannot bind or release', $rejects($bind, 403)
    && $rejects(static fn() => RemoteApply::releaseHost(9, 11, $pair), 403));
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Site A'),(20,'Site B')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,11)');
\FOG\Auth\SiteScope::forgetCaches();
$permissions(['remoteserver.edit', 'host.view', 'host.edit']);
$t->check('host edit outside the destination site cannot bind or release', $rejects($bind, 403)
    && $rejects(static fn() => RemoteApply::releaseHost(9, 11, $pair), 403));
$pdo->exec('UPDATE siteHostMembers SET shmSiteID=10 WHERE shmHostID=11');
\FOG\Auth\SiteScope::forgetCaches();
$snapshot['collections']['macaddressassociation'][42]['mac'] = '02:00:00:00:11:03';
try {
    $bind();
    $t->check('a source MAC collision hides the other host outside scope', false);
} catch (\RuntimeException $error) {
    $t->check('a source MAC collision hides the other host outside scope',
        $error->getCode() === 409 && strpos($error->getMessage(), 'second') === false);
}
$snapshot['collections']['macaddressassociation'][42]['mac'] = '02:00:00:00:11:04';
$permissions(['*']);
// The page gate writes a header for every POST, before the handler runs.
$gate = Audit::record(['type' => 'access.page', 'subjectType' => 'remoteserver', 'permission' => 'remoteserver.edit']);
$named = static fn(): array => $pdo->query("SELECT CONCAT_WS(' ', alType, alSubjectType, alSubjectID, alSubjectLabel) FROM auditLog
    WHERE alType LIKE 'remote.host.%' ORDER BY alID")->fetchAll(\PDO::FETCH_COLUMN);
$review = $bind();
$t->check('a pair that is not bound says so', false === $review['bound'] && [] === PeerExportOrigin::sourceOf(11));
$pdo->exec("CREATE TRIGGER refuse_binding_audit BEFORE INSERT ON auditChange
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture audit failure'");
$t->check('audit failure rolls back host origin and MAC bindings',
    $rejects(static fn() => $bind($review['review'], true), 0) && 'local' === $ownership()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM remoteApplyObjects')->fetchColumn()
    && [] === $named());
$pdo->exec('DROP TRIGGER refuse_binding_audit');
$bind($review['review'], true);
$binding = static fn(): array => $pdo->query('SELECT raoType,raoLocalID FROM remoteApplyObjects ORDER BY raoType')
    ->fetchAll(\PDO::FETCH_KEY_PAIR);
$export = static fn(): int => (int)$pdo->query('SELECT COUNT(*) FROM hosts WHERE hostID=11 AND ' . V2PeerExport::OWNERSHIP['host'])->fetchColumn();
$t->check('bind changes ownership only and retains host, MAC and other rows',
    'imported' === $ownership() && $before === $rows() && 0 === $export()
    && array_map('intval', $binding()) === ['host' => 11, 'macaddressassociation' => 21]
    && 'local settings' === $pdo->query('SELECT hostDesc FROM hosts WHERE hostID=11')->fetchColumn());
$t->check('a bound pair says so when it is compared, and the host names its source',
    true === $bind()['bound'] && ['source', 31] === [PeerExportOrigin::sourceOf(11)['server'] ?? '', (int)(PeerExportOrigin::sourceOf(11)['id'] ?? 0)]);
$shared = $snapshot['collections']['macaddressassociation'][41]['mac'];
$snapshot['collections']['macaddressassociation'][41]['mac'] = '02:00:00:00:11:09';
$said = '';
try {
    $bind();
} catch (\RuntimeException $error) {
    $said = $error->getCode() . ' ' . $error->getMessage();
}
$t->check('a bound pair that shares no MAC any more is still said to be bound: ' . $said,
    0 === strpos($said, '409 These hosts are bound to each other already. The two hosts must share'));
$snapshot['collections']['macaddressassociation'][41]['mac'] = $shared;
$bind($review['review'], true);
$t->check('repeating binding preserves the existing association and values', $before === $rows() && count($binding()) === 2);
RemoteApply::releaseHost(9, 11, $pair);
$t->check('release restores local export eligibility without changing the related rows',
    'local' === $ownership() && [] === $binding() && 1 === $export() && $before === $rows());
$t->check('bind and release each write their own type with the host as the subject: ' . json_encode($named()),
    ['remote.host.bind host 11 existing', 'remote.host.release host 11 existing'] === $named());
$t->check('the change rows belong to those types, and the header of the request stays current',
    ['remote.host.bind', 'remote.host.bind', 'remote.host.release', 'remote.host.release'] === $pdo->query(
        'SELECT alType FROM auditChange JOIN auditLog ON alID=acAuditID WHERE acSubjectID=11 ORDER BY acID'
    )->fetchAll(\PDO::FETCH_COLUMN)
    && $gate === Audit::current());
$t->check('the audit names the host',
    2 === (int)$pdo->query("SELECT COUNT(*) FROM auditChange WHERE acSubjectID=11 AND acField='remoteBinding'
        AND acSubjectLabel='existing'")->fetchColumn());
$t->check('bind and release are audited against the existing host',
    2 === (int)$pdo->query("SELECT COUNT(*) FROM auditChange WHERE acSubjectID=11 AND acField='remoteBinding'")->fetchColumn());
$t->check('another release is rejected', $rejects(static fn() => RemoteApply::releaseHost(9, 11, $pair), 409));
$t->check('evidence from before release cannot bind the host again',
    $rejects(static fn() => $bind($review['review'], true), 409) && 'local' === $ownership());
$review = $bind();
$bind($review['review'], true);
$t->check('release takes the lock of the pairing', $rejects(static fn() => RemoteApply::releaseHost(9, 11, static function (): string {
    throw new \RuntimeException('changed', 409);
}), 409) && 'imported' === $ownership());
$pdo->exec("UPDATE hosts SET hostExportOrigin='local' WHERE hostID=11");
$t->check('a host that this server owns cannot be released', $rejects(static fn() => RemoteApply::releaseHost(9, 11, $pair), 409)
    && 2 === count($binding()));
$pdo->exec("UPDATE hosts SET hostExportOrigin='imported' WHERE hostID=11");
$t->check('release without a pairing cannot act on a currently paired binding',
    $rejects(static fn() => RemoteApply::releaseHost(0, 11), 409));
$pdo->exec('UPDATE remoteApplyPeers SET rapRemoteID=NULL WHERE rapRemoteID=9');
$pdo->exec('DELETE FROM remoteServers WHERE rsID=9');
$t->check('a bound host whose pairing was deleted has a source with no name',
    ['', 31] === [PeerExportOrigin::sourceOf(11)['server'] ?? null, (int)(PeerExportOrigin::sourceOf(11)['id'] ?? 0)]);
$permissions(['host.edit']);
$t->check('an orphaned binding still requires remote server edit', $rejects(static fn() => RemoteApply::releaseHost(0, 11), 403));
$permissions(['*']);
RemoteApply::releaseHost(0, 11);
$t->check('a host can be released and exported again after pairing deletion',
    'local' === $ownership() && [] === $binding() && 1 === $export() && $before === $rows()
    && 4 === (int)$pdo->query("SELECT COUNT(*) FROM auditChange WHERE acSubjectID=11 AND acField='remoteBinding'")->fetchColumn());
// A host that was deleted and registered again has a new ID, and so do its MACs.
$pdo->prepare('INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin) VALUES (9,?,?,?)')
    ->execute(['source', 'https://source.example.test/fog', $pin]);
$pdo->exec('UPDATE remoteApplyPeers SET rapRemoteID=9');
$bind($bind()['review'], true);
$snapshot['collections']['groupassociation'] = [
    81 => ['host' => ['serverId' => $origin, 'type' => 'host', 'id' => 31]],
    82 => ['host' => ['serverId' => $origin, 'type' => 'host', 'id' => 32]],
];
// Rows that Apply made for host 11, and one of another source host. Their local rows are gone.
foreach ([['macaddressassociation', 42, 901], ['inventory', 51, 902], ['groupassociation', 81, 903], ['groupassociation', 82, 904]] as $values) {
    $object->execute(array_merge([$origin], $values));
}
$sources = static fn(): array => array_map('intval', $pdo->query('SELECT raoSourceID FROM remoteApplyObjects ORDER BY raoSourceID')
    ->fetchAll(\PDO::FETCH_COLUMN));
$review = $bind();
$bind($review['review'], true);
$t->check('a bind of the same host keeps the record of a row that was removed here', [31, 41, 42, 51, 81, 82] === $sources());
$pdo->exec("UPDATE hosts SET hostExportOrigin='local' WHERE hostID=11");
$review = $bind();
$bind($review['review'], true);
$t->check('a new bind of a host that still exists keeps it too', [31, 41, 42, 51, 81, 82] === $sources());
$pdo->exec('DELETE FROM hosts WHERE hostID=11');
$pdo->exec('DELETE FROM hostMAC WHERE hmHostID=11');
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (14,'again','local')");
$pdo->exec("INSERT INTO hostMAC (hmID,hmHostID,hmMAC,hmPrimary,hmPending) VALUES (24,14,'02:00:00:00:11:01',1,0)");
$review = $bind('', false, 14);
$t->check('the comparison changes no binding', [31, 41, 42, 51, 81, 82] === $sources());
$bind($review['review'], true, 14);
$t->check('a host that was deleted and registered again can be bound, and the next Apply can add its other rows',
    [31, 41, 82] === $sources() && 14 === (int)$pdo->query("SELECT raoLocalID FROM remoteApplyObjects WHERE raoType='host'")->fetchColumn()
    && 24 === (int)$pdo->query("SELECT raoLocalID FROM remoteApplyObjects WHERE raoType='macaddressassociation'")->fetchColumn());
$pdo->exec('DELETE FROM remoteApplyObjects WHERE raoSourceID=82');
$pdo->exec('DELETE FROM hostMAC WHERE hmID=24');
$pdo->exec("INSERT INTO hostMAC (hmID,hmHostID,hmMAC,hmPrimary,hmPending) VALUES (25,14,'02:00:00:00:11:01',1,0)");
RemoteApply::releaseHost(9, 14, $pair);
$review = $bind('', false, 14);
$bind($review['review'], true, 14);
$t->check('a MAC that was deleted and added again can be bound',
    ['host' => 14, 'macaddressassociation' => 25] === array_map('intval', $binding()));
// The same again with observation rows: 50 is of a host of another server.
foreach ([['inventory', 50, 905], ['inventory', 51, 906]] as $values) {
    $object->execute(array_merge([$origin], $values));
}
$snapshot['collections']['inventory'] = $observations('source-uuid', 'source-serial');
$pdo->exec('DELETE FROM hosts WHERE hostID=14');
$pdo->exec('DELETE FROM hostMAC WHERE hmHostID=14');
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (15,'third','local')");
$pdo->exec("INSERT INTO hostMAC (hmID,hmHostID,hmMAC,hmPrimary,hmPending) VALUES (26,15,'02:00:00:00:11:01',1,0)");
$review = $bind('', false, 15);
$bind($review['review'], true, 15);
$t->check('a new bind of a deleted host forgets the inventory binding of its observation row only', [31, 41, 50] === $sources());
$t->finish();
