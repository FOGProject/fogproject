<?php
/**
 * Legacy export ownership and scope-checked operator confirmation.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP peer export origin classification: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/named-schema-db.php';

if ('1' === getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

use FOG\Items\Schema;
use FOG\Items\User;
use FOG\Auth\Authorization;
use FOG\Service\NodeWrites;
use FOG\Util\PeerExportOrigin;

FogTestHarness::boot('peer-export-origins');
$database = wsafeSetup();
$pdo = wsafePdo($database);
apiRouteBindRealDb($database);
$t = new FogChecks();
$step = null;
foreach (Schema::namedSteps() as $candidate) {
    if ('gh3089-peer-export-origins' === $candidate['id']) {
        $step = $candidate;
    }
}
$t->check('legacy classification is a separate migration that requires the original one',
    null !== $step && ['gh3089-peer-export'] === $step['requires']);
$sink = new NamedErrorSink();
$exec = namedExecutor($sink);
$run = static function () use ($step, $sink, $exec): void {
    $statements = $step['run']();
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$exec($statement, $step['id'], $statements)) {
            throw new \RuntimeException((string)$sink->first());
        }
    }
};

$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_AUDIT_RETENTION_DAYS', '0')");
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (10, 'peer-host'), (11, 'own-host')");
$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (20, 'peer-group'), (21, 'own-group')");
$pdo->exec(
    "INSERT INTO auditLog (alID, alType, alSubjectType, alPermission) VALUES"
    . " (1, 'access.page', 'remoteserver', 'remoteserver.edit'),"
    . " (2, 'access.page', 'host', 'host.create')"
);
$pdo->exec(
    "INSERT INTO auditChange (acAuditID, acSubjectType, acSubjectID, acField, acOldValue, acNewValue) VALUES"
    . " (1, 'host', 10, 'name', '', 'peer-host'), (1, 'group', 20, 'name', '', 'peer-group'),"
    . " (1, 'host', 11, 'name', 'original-name', 'own-host'), (2, 'host', 11, 'name', '', 'original-name')"
);
$hostOrigins = static function () use ($pdo): array {
    return $pdo->query('SELECT hostID, hostExportOrigin FROM hosts ORDER BY hostID')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$groupOrigins = static function () use ($pdo): array {
    return $pdo->query('SELECT groupID, groupExportOrigin FROM `groups` ORDER BY groupID')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$pdo->exec("UPDATE globalSettings SET settingValue = '30' WHERE settingKey = 'FOG_AUDIT_RETENTION_DAYS'");
$run();
$t->check('active retention allows positive pull evidence without promoting other records',
    [10 => 'imported', 11 => 'unknown'] === $hostOrigins() && [20 => 'imported', 21 => 'unknown'] === $groupOrigins());
$pdo->exec("UPDATE globalSettings SET settingValue = '0' WHERE settingKey = 'FOG_AUDIT_RETENTION_DAYS'");
$run();
$t->check('complete audit marks pulls as imported and classifies other legacy records local',
    [10 => 'imported', 11 => 'local'] === $hostOrigins() && [20 => 'imported', 21 => 'local'] === $groupOrigins());
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (12, 'unclassified'), (13, 'offsite')");
$pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (22, 'unclassified')");
$pdo->exec('DELETE FROM auditLog WHERE alID = 2');
$run();
$t->check('with retention off, a deleted audit row still blocks automatic confirmation',
    'unknown' === $hostOrigins()[12] && 'unknown' === $groupOrigins()[22] && 'imported' === $hostOrigins()[10]);

$pdo->exec("INSERT INTO sites (siteID, siteName) VALUES (1, 'A'), (2, 'B')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (1, 1)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (1, 10), (1, 12), (2, 13)');
$pdo->exec('INSERT INTO siteGroupMembers (sgmSiteID, sgmGroupID) VALUES (1, 22)');
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$t->check('both confirmation routes have the bare anchors required by the dispatcher',
    in_array('confirmorigin', get_class_methods(FOG\Pages\HostManagement::class), true)
    && in_array('confirmorigin', get_class_methods(FOG\Pages\GroupManagement::class), true));
$t->check('the management write routes use the edit permissions of their own resource',
    'host.edit' === Authorization::resolvePagePermission('host', 'confirmorigin', true)
    && 'group.edit' === Authorization::resolvePagePermission('group', 'confirmorigin', true));
$refused = static function (string $type, array $ids, int $status): bool {
    try {
        PeerExportOrigin::confirm($type, $ids);
    } catch (\Exception $e) {
        return $status === $e->getCode();
    }
    return false;
};
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.view', 'group.view']]);
$t->check('a viewer cannot confirm ownership', $refused('host', [12], 403));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.edit', 'group.edit']]);
NodeWrites::useForTest(null, true);
$t->check('storage nodes cannot confirm origin', $refused('host', [12], 403) && 'unknown' === $hostOrigins()[12]);
NodeWrites::useForTest();
$t->check('mixed-site selections and imported records are refused atomically',
    $refused('host', [12, 13], 403) && $refused('host', [10, 12], 409) && 'unknown' === $hostOrigins()[12]);
$t->check('an editor can confirm scoped unknown hosts and groups, and repeat safely',
    1 === PeerExportOrigin::confirm('host', ['12', '12']) && 1 === PeerExportOrigin::confirm('group', [22])
    && 0 === PeerExportOrigin::confirm('host', [12]) && 'local' === $hostOrigins()[12] && 'local' === $groupOrigins()[22]
    && 'unknown' === $hostOrigins()[13]);
$file = wsafeRequest(__FILE__, $database, 'POST', '/fog/api/v1/host/import', (string)json_encode([
    'format' => 'fog-export',
    'version' => 1,
    'type' => 'host',
    'rows' => [['name' => 'from-file', 'primac' => '02:00:00:08:00:01']],
]), ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'CONTENT_TYPE' => 'application/json'], false);
$t->check('a file import reports why it is hidden and persists unknown origin: ' . $file['body'],
    202 === $file['status'] && false !== strpos($file['body'], 'until you confirm')
    && 'unknown' === $pdo->query("SELECT hostExportOrigin FROM hosts WHERE hostName = 'from-file'")->fetchColumn());
$t->finish();
