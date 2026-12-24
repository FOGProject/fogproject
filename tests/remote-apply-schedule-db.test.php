<?php
/**
 * Scheduled Apply on an isolated database, with a synthetic v2 peer.
 *
 * @category Tests
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGCore;
use FOG\Db\DatabaseManager;
use FOG\Items\User;
use FOG\Router\V2PeerExport;
use FOG\Service\RemoteApply;
use FOG\Service\RemoteApplySchedule;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP scheduled Apply: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/api-write-safety-db.php';
FogTestHarness::boot('remote-apply-schedule-db');
$db = wsafeSetup();
$pdo = wsafePdo($db);
apiRouteBindRealDb($db);
DatabaseManager::getLink()->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
$t = new FogChecks();
$pdo->exec("INSERT INTO roles (rID,rName) VALUES (1,'Operator')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID,ruaUserID) VALUES (1,1)');
$operator = new User(1);
FogTestHarness::setStatic('FOGBase', 'FOGUser', $operator);
$source = str_repeat('b', 32);
$pdo->prepare('INSERT INTO peerExportIdentity VALUES (1,?)')->execute([str_repeat('a', 32)]);
$pdo->exec("INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher,rsEnabled)
    VALUES (3,'Example peer','https://source.example.test/fog','fixture-pin','fixture-cipher',1)");
$peer = $pdo->query('SELECT * FROM remoteServers WHERE rsID=3')->fetch(\PDO::FETCH_ASSOC);
$wire = [
    V2PeerExport::pathOf('host') => [['id' => 11, 'name' => 'chosen'], ['id' => 12, 'name' => 'excluded']],
    V2PeerExport::pathOf('group') => [['id' => 21, 'name' => 'chosen-group'], ['id' => 22, 'name' => 'excluded-group']],
    V2PeerExport::pathOf('macaddressassociation') => [
        ['id' => 31, 'hostId' => 11, 'mac' => '02:00:00:00:12:01', 'primary' => true, 'pending' => false],
        ['id' => 32, 'hostId' => 12, 'mac' => '02:00:00:00:12:02', 'primary' => true, 'pending' => false],
    ],
    V2PeerExport::pathOf('inventory') => [],
    V2PeerExport::pathOf('groupassociation') => [
        ['id' => 51, 'ownerServerId' => $source, 'group' => ['serverId' => $source, 'type' => 'group', 'id' => 21],
            'host' => ['serverId' => $source, 'type' => 'host', 'id' => 11]],
    ],
];
$read = static function (string $path) use (&$wire, $source): string {
    $collection = explode('?', substr($path, strlen('/api/v2')), 2)[0];
    $rows = $wire[$collection];
    return (string)json_encode(['version' => 1, 'serverId' => $source, 'data' => $rows,
        'page' => ['returned' => count($rows), 'total' => count($rows), 'nextCursor' => null]]);
};
$reader = static fn (array $unused, string $path): string => $read($path);
$config = ['interval' => 15, 'site' => 0, 'hosts' => true, 'groups' => true, 'groupIds' => [21, 21]];
$status = static fn (): array => RemoteApplySchedule::status(3);
$due = static fn () => $pdo->exec('UPDATE remoteApplySchedules SET rasNext=0 WHERE rasRemoteID=3');
$audit = static fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alType='remote.schedule.apply'")->fetchColumn();
$t->check('default is off, 15 minutes and requires manual Apply',
    !$status()['enabled'] && !$status()['ready'] && $status()['interval'] === 15 && !RemoteApplySchedule::hasDue());
try {
    RemoteApplySchedule::configure(3, true, $config);
    $t->check('cannot enable a new pairing', false);
} catch (\RuntimeException $error) {
    $t->check('cannot enable a new pairing', $error->getCode() === 409);
}
foreach ([4, 1441] as $minutes) {
    try {
        RemoteApplySchedule::configure(3, false, ['interval' => $minutes] + $config);
        $t->check("reject interval $minutes", false);
    } catch (\RuntimeException $error) {
        $t->check("reject interval $minutes", $error->getCode() === 400);
    }
}
RemoteApplySchedule::withPeer(3, static function (callable $held) use ($read, $peer): array {
    return RemoteApply::apply(3, RemoteApply::fetch($read, ''), 0, static function () use ($held, $peer): string {
        $held();
        return $peer['rsPin'];
    }, '', null, static function (array $unused, string $server) use ($peer): void {
        RemoteApplySchedule::recordManual(3, $peer, $server);
    });
});
RemoteApplySchedule::configure(3, true, $config);
$t->check('same pairing is eligible with normalized group selection and a future due time',
    $status()['ready'] && $status()['enabled'] && $status()['groupIds'] === [21] && !RemoteApplySchedule::hasDue());
$wire[V2PeerExport::pathOf('host')][0]['name'] = 'chosen-update';
$wire[V2PeerExport::pathOf('host')][1]['name'] = 'excluded-update';
array_pop($wire[V2PeerExport::pathOf('group')]);
$due();
$lock = 'fog-apply:' . sha1($db . '/peer:3');
$pdo->prepare('SELECT GET_LOCK(?,0)')->execute([$lock]);
RemoteApplySchedule::runDue($reader);
$t->check('a shared peer lock skips the scheduled read', $status()['attempt'] === 0 && RemoteApplySchedule::hasDue());
$pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
RemoteApplySchedule::runDue($reader);
$t->check('selective execution changes only selected data and does not mark missing',
    $status()['status'] === 'success' && !RemoteApplySchedule::hasDue()
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM hosts WHERE hostName='chosen-update'")->fetchColumn()
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM hosts WHERE hostName='excluded'")->fetchColumn()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM remoteApplyObjects WHERE raoMissing=1')->fetchColumn());
$t->check('changed run records the schedule and local operator',
    1 === $audit() && 1 === (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alType='remote.schedule.apply'
        AND alAuthSource='schedule' AND alCreatedBy='snapshot'")->fetchColumn());
$due();
RemoteApplySchedule::runDue($reader);
$t->check('unchanged repeat stays quiet in audit', 1 === $audit() && $status()['summary']['updated'] === 0);
$due();
RemoteApplySchedule::runDue(static function (): string {
    throw new \RuntimeException('fixture outage', 503);
});
$t->check('transient transport error retries while keeping local data',
    $status()['enabled'] && $status()['status'] === 'retry' && !RemoteApplySchedule::hasDue() && $audit() === 1);
$due();
RemoteApplySchedule::runDue($reader);
$t->check('the same schedule recovers after the outage', $status()['status'] === 'success' && $audit() === 1);
$due();
$wire[V2PeerExport::pathOf('group')][0]['name'] = 'rollback-group';
$wire[V2PeerExport::pathOf('host')][0]['name'] = 'rollback-host';
$pdo->exec("DELETE FROM rolePermissions WHERE rpRoleID=1");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName)
    VALUES (1,'remoteserver.edit'),(1,'host.create'),(1,'host.view'),(1,'group.edit'),(1,'group.view')");
RemoteApplySchedule::runDue($reader);
$t->check('a late write denial rolls back earlier group changes and pauses the schedule',
    !$status()['enabled'] && $status()['status'] === 'permission' && $audit() === 1
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `groups` WHERE groupName='chosen-group'")->fetchColumn());
$pdo->exec('DELETE FROM rolePermissions WHERE rpRoleID=1');
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
Authorization::resetCache();
RemoteApplySchedule::configure(3, true, $config);
$due();
$changed = false;
RemoteApplySchedule::runDue(static function (array $row, string $path) use (&$changed, $reader, $config): string {
    if (!$changed) {
        $changed = true;
        RemoteApplySchedule::configure(3, false, $config);
    }
    return $reader($row, $path);
});
$t->check('editing a profile during the read fences the old worker out of Apply and status updates',
    $changed && !$status()['enabled'] && $status()['status'] === 'off' && $audit() === 1
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM hosts WHERE hostName='chosen-update'")->fetchColumn());
RemoteApplySchedule::configure(3, true, $config);
$due();
$pdo->exec("UPDATE rolePermissions SET rpName='remoteserver.edit' WHERE rpRoleID=1");
RemoteApplySchedule::runDue(static function (): string {
    throw new \LogicException('read must not run when permissions have been revoked');
});
$t->check('revoked permissions pause the schedule without data writes',
    !$status()['enabled'] && $status()['status'] === 'permission' && $audit() === 1);
$pdo->exec("UPDATE rolePermissions SET rpName='*' WHERE rpRoleID=1");
Authorization::resetCache();
RemoteApplySchedule::configure(3, true, $config);
$due();
$pdo->exec('UPDATE users SET uDisabled=1 WHERE uId=1');
RemoteApplySchedule::runDue(static function (): string {
    throw new \LogicException('read must not run for a disabled user');
});
$t->check('disabling the executing user pauses the schedule', !$status()['enabled'] && $status()['status'] === 'permission');
$pdo->exec('UPDATE users SET uDisabled=0 WHERE uId=1');
RemoteApplySchedule::configure(3, true, $config);
$due();
$pdo->exec("UPDATE remoteServers SET rsPendingPin='new-fixture-pin' WHERE rsID=3");
RemoteApplySchedule::runDue(static function (): string {
    throw new \LogicException('read must not run after a pending pin change');
});
$t->check('scheduled Apply cannot confirm a changed certificate', !$status()['enabled'] && !$status()['ready']
    && $status()['status'] === 'pairing' && $audit() === 1);
$t->finish();
