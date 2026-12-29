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
use FOG\Auth\SiteScope;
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
$pauses = static fn (string $why): int => (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alType='remote.schedule.pause'
    AND alAuthSource='schedule' AND alCreatedBy='snapshot' AND alText LIKE '%" . $why . "'")->fetchColumn();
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
$t->check('the changed fields attach to the row of the run', 1 === (int)$pdo->query("SELECT COUNT(*) FROM auditChange
    JOIN auditLog ON alID=acAuditID WHERE alType='remote.schedule.apply' AND alAffectedCount>0
    AND acSubjectType='host' AND acField='name'")->fetchColumn());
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
    $pauses('permission') === 2 && !$status()['enabled'] && $status()['status'] === 'permission' && $audit() === 1);
$pdo->exec("UPDATE rolePermissions SET rpName='*' WHERE rpRoleID=1");
Authorization::resetCache();
RemoteApplySchedule::configure(3, true, $config);
$due();
$pdo->exec('UPDATE users SET uDisabled=1 WHERE uId=1');
RemoteApplySchedule::runDue(static function (): string {
    throw new \LogicException('read must not run for a disabled user');
});
$t->check('disabling the executing user pauses the schedule', $pauses('permission') === 3 && !$status()['enabled'] && $status()['status'] === 'permission');
$pdo->exec('UPDATE users SET uDisabled=0 WHERE uId=1');
RemoteApplySchedule::configure(3, true, $config);
$due();
$pdo->exec("UPDATE remoteServers SET rsPendingPin='new-fixture-pin' WHERE rsID=3");
RemoteApplySchedule::runDue(static function (): string {
    throw new \LogicException('read must not run after a pending pin change');
});
$t->check('scheduled Apply cannot confirm a changed certificate', !$status()['enabled'] && !$status()['ready']
    && $status()['status'] === 'pairing' && $audit() === 1);
$t->check('the pause for the pairing is in the audit log', $pauses('pairing') === 1);
$t->check('the worker leaves no user behind', FogTestHarness::getStatic('FOGBase', 'FOGUser') === $operator);
$pdo->exec("UPDATE remoteServers SET rsPendingPin='' WHERE rsID=3");
$arm = static function (array $change = []) use ($config, $due): void {
    Authorization::resetCache();
    RemoteApplySchedule::configure(3, true, $change + $config);
    $due();
};
$fails = static function (\Throwable $error): callable {
    return static function () use ($error): string {
        throw $error;
    };
};
foreach (['HY000', '40001'] as $state) {
    $error = new \PDOException('fixture database error');
    $code = new \ReflectionProperty(\Exception::class, 'code');
    $code->setAccessible(true);
    $code->setValue($error, $state);
    $arm();
    RemoteApplySchedule::runDue($fails($error));
    $t->check("a database error ($state) is tried again", $status()['enabled'] && $status()['status'] === 'retry');
}
$arm();
RemoteApplySchedule::runDue($fails(new \TypeError('fixture')));
$t->check('a PHP error does not leave the schedule running', $status()['status'] === 'fault');
$arm();
for ($i = 1; $i <= 7; $i++) {
    $due();
    RemoteApplySchedule::runDue($fails(new \RuntimeException('fixture export', 502)));
    if (6 === $i) {
        $t->check('an export that changes during the read is tried again', $status()['enabled'] && !$pauses('export'));
    }
}
$t->check('a bad export pauses after 7 failures, with one audit row', !$status()['enabled']
    && $status()['status'] === 'export' && $pauses('export') === 1);
$arm();
for ($i = 0; $i < 9; $i++) {
    $due();
    RemoteApplySchedule::runDue($fails(new \RuntimeException('fixture outage', 503)));
}
$t->check('an outage never pauses', $status()['enabled'] && $status()['status'] === 'retry');
$due();
RemoteApplySchedule::runDue($fails(new \RuntimeException('fixture export', 502)));
$t->check('an outage does not count toward the pause of a bad export', $status()['enabled'] && $status()['status'] === 'fault');
$arm();
$pdo->exec('UPDATE remoteApplySchedules SET rasNext=' . (time() + 30 * 86400));
RemoteApplySchedule::runDue($reader);
$t->check('a clock that was ahead does not stop the schedule', $status()['status'] === 'success');
$pdo->exec('UPDATE remoteApplySchedules SET rasNext=' . (time() + 86400));
$t->check('a run one day away is not due', !RemoteApplySchedule::hasDue());
$group = $wire[V2PeerExport::pathOf('group')];
$wire[V2PeerExport::pathOf('group')] = [['name' => ' refused '] + $group[0]];
$arm();
RemoteApplySchedule::runDue($reader);
$t->check('a selected group that this server cannot store is a conflict, not a lost group',
    $status()['status'] === 'review' && $status()['summary']['conflicts'] > 0);
$wire[V2PeerExport::pathOf('group')] = [];
$wire[V2PeerExport::pathOf('groupassociation')] = [];
$arm();
RemoteApplySchedule::runDue($reader);
$t->check('a selected group that is gone pauses with its own reason', !$status()['enabled']
    && $status()['status'] === 'group' && $pauses('group') === 1);
$wire[V2PeerExport::pathOf('group')] = $group;
// Two peers that are due run in one look, one after the other.
$pdo->exec("INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher,rsEnabled)
    VALUES (4,'Second peer','https://second.example.test/fog','fixture-pin','fixture-cipher',1)");
$pdo->exec("INSERT INTO remoteApplyPeers (rapServerID,rapRemoteID,rapPin) VALUES ('" . str_repeat('c', 32) . "',4,'fixture-pin')");
$second = $pdo->query('SELECT * FROM remoteServers WHERE rsID=4')->fetch(\PDO::FETCH_ASSOC);
RemoteApplySchedule::recordManual(4, $second, str_repeat('c', 32));
RemoteApplySchedule::configure(4, true, ['groupIds' => []] + $config);
$arm();
$pdo->exec('UPDATE remoteApplySchedules SET rasNext=0');
$seen = [];
RemoteApplySchedule::runDue(static function (array $row) use (&$seen): string {
    $seen[(int)$row['rsID']] = true;
    throw new \RuntimeException('fixture outage', 503);
});
$t->check('one worker runs every due peer', [3, 4] === array_keys($seen) && !RemoteApplySchedule::hasDue());
$pdo->exec('DELETE FROM remoteApplySchedules WHERE rasRemoteID=4');
// The site of the schedule is checked with the current sites of its user.
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (7,'Example site')");
$arm(['site' => 7]);
$pdo->exec('DELETE FROM sites WHERE siteID=7');
RemoteApplySchedule::runDue($fails(new \LogicException('the read must not run')));
$t->check('a deleted site pauses the schedule', !$status()['enabled'] && $status()['status'] === 'permission');
$arm();
$rows = (int)$pdo->query('SELECT COUNT(*) FROM auditLog')->fetchColumn();
$pdo->exec("UPDATE rolePermissions SET rpName='remoteserver.edit' WHERE rpRoleID=1");
Authorization::resetCache();
$status();
$t->check('a page view writes no refusal', $rows === (int)$pdo->query('SELECT COUNT(*) FROM auditLog')->fetchColumn());
$pdo->exec("UPDATE rolePermissions SET rpName='*' WHERE rpRoleID=1");
// An operator who is limited to one site, and then loses it.
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (8,'Limited site')");
$pdo->exec("UPDATE rolePermissions SET rpName='remoteserver.edit' WHERE rpRoleID=1");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'host.create'),(1,'host.edit'),(1,'host.view'),
    (1,'group.create'),(1,'group.edit'),(1,'group.view')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (8,1)');
SiteScope::forgetCaches();
// The source collected the hardware of two hosts of this server. One is outside the site of the operator.
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (501,'outside','local'),(502,'inside','local')");
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (9,501),(8,502)');
$observed = array_map(static fn (int $id): array => ['id' => $id, 'observerServerId' => $source,
    'host' => ['serverId' => str_repeat('a', 32), 'type' => 'host', 'id' => $id], 'collectedAt' => '2026-01-02T03:04:05Z',
    'hardware' => ['sysSerial' => 'collected-by-the-source']], [501, 502]);
$arm(['site' => 8, 'groups' => false, 'groupIds' => []]);
RemoteApplySchedule::runDue(static function (array $unused, string $path) use ($observed, $source): string {
    $rows = 0 === strpos($path, '/api/v2' . V2PeerExport::pathOf('inventory') . '?') ? $observed : [];
    return (string)json_encode(['version' => 1, 'serverId' => $source, 'inventoryObservations' => 1, 'data' => $rows,
        'page' => ['returned' => count($rows), 'total' => count($rows), 'nextCursor' => null]]);
});
$t->check('an observation of a host outside the site does not pause the schedule, and the others are written: ' . $status()['status'],
    $status()['enabled'] && 'success' === $status()['status']
    && ['502'] === array_map('strval', $pdo->query("SELECT iHostID FROM inventory WHERE iSysserial='collected-by-the-source'")
        ->fetchAll(\PDO::FETCH_COLUMN)));
$arm(['site' => 8]);
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (9,1)');
SiteScope::forgetCaches();
$rows = (int)$pdo->query('SELECT COUNT(*) FROM auditLog')->fetchColumn();
$t->check('the page still opens for an operator who lost the site, and hides the counts',
    $status()['enabled'] && [] === $status()['summary']
    && $rows === (int)$pdo->query('SELECT COUNT(*) FROM auditLog')->fetchColumn());
RemoteApplySchedule::runDue($fails(new \LogicException('the read must not run')));
$t->check('a lost site pauses the schedule with one audit row', !$status()['enabled'] && $status()['status'] === 'permission'
    && $rows + 1 === (int)$pdo->query('SELECT COUNT(*) FROM auditLog')->fetchColumn());
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM rolePermissions');
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
SiteScope::forgetCaches();
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (90,'Image assignment fixture')");
$pdo->exec("INSERT INTO nfsGroupMembers
    (ngmID,ngmMemberName,ngmIsMasterNode,ngmGroupID,ngmRootPath,ngmFTPPath,ngmHostname,ngmIsEnabled,ngmUser,ngmPass)
    VALUES (90,'fixture-master',1,90,'/fixture','/fixture','127.0.0.1',1,'fixture','fixture')");
FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
$pdo->exec('UPDATE remoteServers SET rsStorageGroupID=90 WHERE rsID=3');
$pdo->exec("INSERT INTO images (imageID,imageName,imagePath,imageTypeID,imagePartitionTypeID,imageEnabled,imageGeneration)
    VALUES (404,'mapped fixture','mapped',1,1,1,34)");
$pdo->exec("INSERT INTO remoteImages (riRemoteServerID,riRemoteImageID,riLocalImageID,riState,riLastSuccess,
    riRemoteGeneration,riLocalGeneration,riManifestSha256) VALUES (3,17,404,'idle',NOW(),12,34,REPEAT('b',64))");
$pdo->exec("INSERT INTO imageVerifications (ivImageID,ivNodeID,ivGeneration,ivState) VALUES (404,90,34,'verified')");
$wire[V2PeerExport::pathOf('groupassociation')] = [
    ['id' => 51, 'ownerServerId' => $source, 'group' => ['serverId' => $source, 'type' => 'group', 'id' => 21],
        'host' => ['serverId' => $source, 'type' => 'host', 'id' => 11]],
];
$assignmentReader = static function (array $row, string $path) use ($reader): string {
    $result = json_decode($reader($row, $path), true);
    if (0 === strpos($path, '/api/v2' . V2PeerExport::pathOf('host') . '?')) {
        $result['imageAssignments'] = 1;
        if (false !== strpos($path, 'imageAssignments=1')) {
            $result['data'][0]['imageAssignment'] = ['id' => 17, 'generation' => 12];
            $result['data'][1]['imageAssignment'] = ['id' => 17, 'generation' => 12];
        }
    }
    return (string)json_encode($result);
};
$arm(['imageAssignments' => true]);
RemoteApplySchedule::runDue($reader);
$t->check('a source without image assignments is recorded and asks no review: ' . json_encode($status()),
    'success' === $status()['status'] && true === ($status()['summary']['imageAssignmentsUnsupported'] ?? null));
// Page one does not announce the capability, page two does: the images stay unrequested.
$paths = [];
$later = RemoteApply::fetch(static function (string $path) use (&$paths, $read): string {
    $result = json_decode($read($path), true);
    if (0 === strpos($path, '/api/v2' . V2PeerExport::pathOf('host') . '?')) {
        $paths[] = $path;
        $second = false !== strpos($path, 'cursor=');
        $result['data'] = [$result['data'][(int)$second]];
        $result['page'] = ['returned' => 1, 'total' => 2, 'nextCursor' => $second ? null : 'next'];
        $result += $second ? ['imageAssignments' => 1] : [];
    }
    return (string)json_encode($result);
}, '', RemoteApply::FETCH_SECONDS, true);
$t->check('a capability announced on a later page only is not accepted: ' . json_encode($paths),
    !isset($later['imageAssignments']) && 2 === count($paths) && !preg_grep('/imageAssignments=1/', $paths)
    && true === ($later['imageAssignmentsUnsupported'] ?? null));
$due();
RemoteApplySchedule::runDue($assignmentReader);
$t->check('a source with image assignments clears the line', false === ($status()['summary']['imageAssignmentsUnsupported'] ?? null));
$assigned = static fn (): array => $pdo->query("SELECT raoSourceID FROM remoteApplyObjects
    JOIN hosts ON hostID=raoLocalID WHERE raoType='host' AND hostImage=404 ORDER BY raoSourceID")->fetchAll(\PDO::FETCH_COLUMN);
$t->check('scheduled Apply assigns the verified image only to the selected host: ' . json_encode($status()),
    ['11'] === array_map('strval', $assigned()));
$beforeAudit = $audit();
$due();
RemoteApplySchedule::runDue($assignmentReader);
$t->check('a repeated scheduled image assignment does not write another change audit', $audit() === $beforeAudit);
$due();
RemoteApplySchedule::runDue(static function (array $row, string $path) use ($assignmentReader): string {
    $result = json_decode($assignmentReader($row, $path), true);
    if (0 === strpos($path, '/api/v2' . V2PeerExport::pathOf('host') . '?')) {
        unset($result['data'][0]['imageAssignment']);
    }
    return (string)json_encode($result);
});
$t->check('a left out image assignment is counted and asks no review: ' . json_encode($status()),
    'success' === $status()['status'] && 1 === ($status()['summary']['unshared'] ?? null)
    && 0 === $status()['summary']['conflicts'] && ['11'] === array_map('strval', $assigned()));
$due();
$pdo->exec('DELETE FROM rolePermissions');
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES
    (1,'remoteserver.edit'),(1,'host.view'),(1,'host.create'),(1,'host.edit'),
    (1,'group.view'),(1,'group.create'),(1,'group.edit')");
RemoteApplySchedule::runDue($fails(new \LogicException('the read must not run')));
$t->check('losing image view pauses an opted-in schedule and retains the assignment',
    !$status()['enabled'] && 'permission' === $status()['status'] && ['11'] === array_map('strval', $assigned()));
$pdo->exec('DELETE FROM rolePermissions');
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
// An operator who may create hosts loses host.edit, then, limited to a site, loses the site.
$limited = static function () use ($pdo): void {
    $pdo->exec('DELETE FROM rolePermissions');
    $pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES
        (1,'remoteserver.edit'),(1,'host.view'),(1,'host.create'),(1,'image.view')");
};
$arm(['imageAssignments' => true, 'groups' => false, 'groupIds' => []]);
$limited();
RemoteApplySchedule::runDue($fails(new \LogicException('the read must not run')));
$t->check('losing host edit pauses an opted-in schedule: ' . $status()['status'],
    !$status()['enabled'] && 'permission' === $status()['status']);
$limited();
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'host.edit')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (8,1)');
SiteScope::forgetCaches();
$arm(['imageAssignments' => true, 'site' => 8, 'groups' => false, 'groupIds' => []]);
$pdo->exec('UPDATE siteUserMembers SET sumSiteID=9 WHERE sumUserID=1');
SiteScope::forgetCaches();
RemoteApplySchedule::runDue($fails(new \LogicException('the read must not run')));
$t->check('losing the site pauses an opted-in schedule: ' . $status()['status'],
    !$status()['enabled'] && 'permission' === $status()['status']);
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('DELETE FROM rolePermissions');
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
SiteScope::forgetCaches();
// Host deployment settings (#3072).
$settingsReader = static function (array $row, string $path) use ($reader): string {
    $result = json_decode($reader($row, $path), true);
    if (0 === strpos($path, '/api/v2' . V2PeerExport::pathOf('host') . '?')) {
        $result['hostSettings'] = 1;
        if (false !== strpos($path, 'hostSettings=1')) {
            foreach ($result['data'] as &$record) {
                $record['settings'] = array_fill_keys(array_keys(V2PeerExport::hostSettingsFields()), '');
                $record['settings']['kernelArgs'] = 'from-the-source';
            }
            unset($record);
        }
    }
    return (string)json_encode($result);
};
$argued = static fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM hosts WHERE hostKernelArgs='from-the-source'")
    ->fetchColumn();
$refusal = static function (array $change) use ($config): int {
    Authorization::resetCache();
    try {
        RemoteApplySchedule::configure(3, true, $change + $config);
    } catch (\Exception $error) {
        // The site refusal is a plain Exception.
        return (int)$error->getCode();
    }
    return 0;
};
$stored = static fn (): string => (string)$pdo->query('SELECT rasConfig FROM remoteApplySchedules WHERE rasRemoteID=3')
    ->fetchColumn();
$arm();
RemoteApplySchedule::runDue($settingsReader);
$t->check('a schedule saved without the key stays off and takes no settings: ' . json_encode($status()),
    false === $status()['hostSettings'] && 0 === $argued());
$before = $stored();
$t->check('host settings need the hosts resource', 400 === $refusal(['hostSettings' => true, 'hosts' => false])
    && $before === $stored());
$limited();
$t->check('a user without host edit cannot turn host settings on',
    403 === $refusal(['hostSettings' => true, 'groups' => false, 'groupIds' => []]) && $before === $stored());
$pdo->exec('DELETE FROM rolePermissions');
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
$arm(['hostSettings' => true]);
RemoteApplySchedule::runDue($reader);
$t->check('a source without host settings is recorded and asks no review: ' . json_encode($status()),
    'success' === $status()['status'] && true === ($status()['summary']['hostSettingsUnsupported'] ?? null));
$due();
RemoteApplySchedule::runDue($settingsReader);
$t->check('a scheduled run takes the settings of the selected hosts: ' . json_encode($status()),
    true === $status()['hostSettings'] && false === ($status()['summary']['hostSettingsUnsupported'] ?? null)
    && 1 === $argued());
$pdo->exec("UPDATE hosts SET hostKernelArgs='' WHERE hostKernelArgs='from-the-source'");
$pdo->exec('DELETE FROM rolePermissions');
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES
    (1,'remoteserver.edit'),(1,'host.view'),(1,'host.create'),(1,'group.view'),(1,'group.create'),(1,'group.edit')");
Authorization::resetCache();
$due();
RemoteApplySchedule::runDue($fails(new \LogicException('the read must not run')));
$t->check('losing host edit pauses the schedule, and nothing is written: ' . $status()['status'],
    !$status()['enabled'] && 'permission' === $status()['status'] && 0 === $argued());
$pdo->exec('DELETE FROM rolePermissions');
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
Authorization::resetCache();
$arm();
$pdo->exec('DELETE FROM users WHERE uId=1');
RemoteApplySchedule::runDue($fails(new \LogicException('the read must not run')));
$t->check('a deleted user pauses the schedule, and the audit row has the user ID',
    'permission' === $pdo->query('SELECT rasStatus FROM remoteApplySchedules WHERE rasRemoteID=3')->fetchColumn()
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alType='remote.schedule.pause' AND alCreatedBy='user ID 1'")->fetchColumn());
$t->finish();
