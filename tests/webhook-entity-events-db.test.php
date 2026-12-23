<?php
/**
 * The host, image and snapin webhook events, through the REST API (#3216).
 *
 * THE RISK. The nine events (host, image and snapin: created, updated,
 * deleted) are written beside the change, in the same request. Four ways to
 * get it wrong: an event for a change that did not happen, no event for one
 * that did, a second event that collides on UNIQUE (wevTaskID, wevWireName)
 * because every entity event has the same task id, and an event for the
 * server's own bookkeeping (a ping, a check-in) that floods an endpoint.
 *
 * Every case runs through the REAL router in a php-cgi child, against a real
 * scratch database (tests/lib/api-write-safety-db.php). A case that needs
 * the model or the manager, not a route, runs in the same child with
 * EV_ACTION set.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/webhook-entity-events-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Base\FOGCore;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Snapin;
use FOG\Items\User;
use FOG\Managers\HostManager;
use FOG\Webhook\Outbox;

// A child that seals: the key directory, before boot, so init.php's own
// default does not take the name (#3156).
if ('' !== (string)getenv('EV_KEY_ROOT')) {
    define('FOG_PKI_DIR', (string)getenv('EV_KEY_ROOT'));
}

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === getenv('SNAP_CHILD')) {
    $action = (string)getenv('EV_ACTION');
    if ('' === $action) {
        apiRouteChild();
        exit;
    }
    FogTestHarness::boot('webhook-entity-events-db');
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    $ids = array_map('intval', explode(',', (string)getenv('EV_IDS')));
    switch ($action) {
        case 'bulk-image':
            // A bulk update of a user field: one host.updated per host.
            (new HostManager())->update(['id' => $ids], '', ['imageID' => 1]);
            break;
        case 'bulk-two':
            // Two user fields at once: each event names only what changed on its row.
            (new HostManager())->update(
                ['id' => $ids],
                '',
                ['imageID' => 1, 'description' => 'bulk-two']
            );
            break;
        case 'bulk-case':
            // A case-only change of a description under a _ci collation.
            (new HostManager())->update(['id' => $ids], '', ['description' => 'CaseOnly']);
            break;
        case 'bulk-adpass':
            // A sealed field (#3156): the same password, sealed again.
            (new HostManager())->update(['id' => $ids], '', ['ADPass' => 'same-secret']);
            break;
        case 'hw-model-destroy':
            // The UI path: HardwareModel::destroy().
            (new \FOG\Items\HardwareModel($ids[0]))->destroy();
            break;
        case 'release-cleared':
            // The model held by every host is gone; the first host was pinned.
            \FOG\Items\HardwareModel::releaseHosts([$ids[0]], $ids);
            break;
        case 'bulk-bookkeeping':
            // Only the server's own columns: no event.
            (new HostManager())->update(
                ['id' => $ids],
                '',
                ['pingstatus' => 1, 'lastcheckin' => '2026-01-01 00:00:00']
            );
            break;
        case 'save-bookkeeping':
            $host = new Host($ids[0]);
            $host->set('pingstatus', 1);
            $host->set('lastcheckin', '2026-01-01 00:00:00');
            $host->save();
            break;
        case 'host-destroy':
            // The model route: Host::destroy() deletes through Route too.
            (new Host($ids[0]))->destroy();
            break;
        case 'release-hosts':
            // A person deleted a hardware model: its pinned hosts go back to automatic.
            \FOG\Items\HardwareModel::releaseHosts($ids);
            break;
        case 'fanout':
            \FOG\Service\WebhookSender::fanOut();
            break;
        case 'model-destroy':
            // Image::destroy() deletes through Route::deletemass() and then
            // calls the parent: one event, not two.
            (new Image($ids[0]))->destroy();
            break;
        case 'task-event':
            $rows = new \ReflectionMethod(Outbox::class, '_insertRows');
            $rows->setAccessible(true);
            $rows->invoke(null, 'task.failed', [[7, 3, 1, 5]]);
            $rows->invoke(null, 'task.failed', [[7, 3, 1, 5]]);
            break;
        default:
            http_response_code(500);
    }
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP webhook entity events: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the webhook entity event cases did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec('SET SESSION sql_mode = ""');
// An image reads back only with its type rows.
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`) VALUES (1, 'Everything')");
$req =static function ($method, $uri, $body = '') use ($db) {
    return wsafeRequest(__FILE__, $db, $method, $uri, $body);
};
$child = static function ($action, array $ids, array $env = []) use ($db) {
    return wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/host',
        '',
        ['EV_ACTION' => $action, 'EV_IDS' => implode(',', $ids)] + $env,
        false
    );
};
/** The rows of webhookEvents: [wire, task id, decoded data, decoded payload]. */
$rows = static function () use ($pdo) {
    $out = [];
    $q = $pdo->query('SELECT `wevWireName`, `wevTaskID`, `wevPayload` FROM `webhookEvents` ORDER BY `wevID`');
    foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $payload = json_decode($row['wevPayload'], true);
        $out[] = [
            $row['wevWireName'],
            null === $row['wevTaskID'] ? null : (int)$row['wevTaskID'],
            $payload['data'] ?? null,
            $payload
        ];
    }
    return $out;
};
$count = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `webhookEvents`')->fetchColumn();
};
$idOf = static function ($r) {
    return (int)(json_decode($r['body'], true)['id'] ?? 0);
};
$last = static function () use ($rows) {
    $all = $rows();
    return $all ? $all[count($all) - 1] : ['', null, [], []];
};

// The column takes NULL: the schema step and the manifest agree.
$col = $pdo->query(
    "SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND TABLE_NAME = 'webhookEvents' AND COLUMN_NAME = 'wevTaskID'"
)->fetchColumn();
$t->check('webhookEvents.wevTaskID is nullable', 'YES' === $col);

foreach (['/fog' => false, '/fog/api/v1' => true] as $prefix => $v1) {
    $label = $v1 ? 'v1' : 'unversioned';

    // ---- host ----
    $before = $count();
    $r = $req('POST', $prefix . '/host', json_encode(['name' => 'evh' . ($v1 ? 'v1' : 'u'), 'macs' => [$v1 ? '02:00:00:00:01:01' : '02:00:00:00:02:01']]));
    $hostID = $idOf($r);
    $t->check("$label: host create works, got " . $r['status'] . ' ' . substr($r['body'], 0, 200), $hostID > 0);
    $ev = $last();
    $t->check(
        "$label: a host create writes one host.created with a NULL task id and the host id",
        $before + 1 === $count() && 'host.created' === $ev[0] && null === $ev[1] && [ 'hostID' => $hostID ] === $ev[2]
    );
    $t->check(
        "$label: the payload has the envelope",
        'host.created' === $ev[3]['type'] && 36 === strlen($ev[3]['id']) && isset($ev[3]['occurredAt'])
    );

    $before = $count();
    $r = $req('PUT', $prefix . '/host/' . $hostID, json_encode(['description' => "first $label"]));
    $t->check("$label: host update works, got " . $r['status'] . ' ' . substr($r['body'], 0, 200), 200 === $r['status']);
    $ev = $last();
    $t->check(
        "$label: a host update writes one host.updated naming the property, never the value",
        $before + 1 === $count() && 'host.updated' === $ev[0] && null === $ev[1] && $hostID === $ev[2]['hostID']
        && in_array('description', $ev[2]['fields'], true) && false === strpos(json_encode($ev[3]), "first $label")
    );
    $sorted = $ev[2]['fields'];
    sort($sorted);
    $t->check("$label: fields are sorted", $sorted === $ev[2]['fields']);

    $before = $count();
    $r = $req('PUT', $prefix . '/host/' . $hostID, json_encode(['description' => "second $label"]));
    $t->check(
        "$label: a second update of one host writes a second row (no UNIQUE collision)",
        200 === $r['status'] && $before + 1 === $count()
    );
    $before = $count();
    $req('PUT', $prefix . '/host/' . $hostID, json_encode(['description' => "second $label"]));
    $t->check("$label: an update that changes nothing writes no row", $before === $count());

    $before = $count();
    $r = $child('save-bookkeeping', [$hostID]);
    $t->check("$label: a save of only lastcheckin and pingstatus writes no event, got " . $r['status'], $before === $count());
    $r = $child('bulk-bookkeeping', [$hostID]);
    $t->check("$label: a bulk update of only lastcheckin and pingstatus writes no event", $before === $count());

    // A second host, then a bulk update of both: one event per host.
    $r = $req('POST', $prefix . '/host', json_encode(['name' => 'evhb' . ($v1 ? 'v1' : 'u'), 'macs' => [$v1 ? '02:00:00:00:01:02' : '02:00:00:00:02:02']]));
    $hostB = $idOf($r);
    $before = $count();
    $r = $child('bulk-image', [$hostID, $hostB]);
    $new = array_slice($rows(), $before);
    $t->check(
        "$label: a HostManager bulk update of imageID writes one host.updated per host, got " . count($new),
        2 === count($new)
        && ['host.updated', 'host.updated'] === array_column($new, 0)
        && [null, null] === array_column($new, 1)
        && [[$hostID, $hostB]] === [array_values(array_unique(array_merge(array_column(array_column($new, 2), 'hostID'))))]
        && [['imageID'], ['imageID']] === array_column(array_column($new, 2), 'fields')
    );

    $before = $count();
    $r = $req('DELETE', $prefix . '/host/' . $hostID);
    $new = array_slice($rows(), $before);
    $t->check(
        "$label: a host delete writes one host.deleted, got " . $r['status'] . ' ' . count($new),
        1 === count($new) && 'host.deleted' === $new[0][0] && null === $new[0][1] && [ 'hostID' => $hostID ] === $new[0][2]
    );
    $req('DELETE', $prefix . '/host/' . $hostB);

    // ---- image ----
    $before = $count();
    $r = $req('POST', $prefix . '/image', json_encode(['name' => "evimg$label", 'path' => "evimg$label", 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'osID' => 1]));
    $imageID = $idOf($r);
    $t->check("$label: image create works, got " . $r['status'] . ' ' . substr($r['body'], 0, 200), $imageID > 0);
    $ev = $last();
    $t->check(
        "$label: an image create writes one image.created",
        $before + 1 === $count() && 'image.created' === $ev[0] && null === $ev[1] && [ 'imageID' => $imageID ] === $ev[2]
    );
    $before = $count();
    $r = $req('PUT', $prefix . '/image/' . $imageID, json_encode(['description' => "img $label"]));
    $ev = $last();
    $t->check(
        "$label: an image update writes one image.updated, got " . $r['status'],
        200 === $r['status'] && $before + 1 === $count() && 'image.updated' === $ev[0] && $imageID === $ev[2]['imageID'] && in_array('description', $ev[2]['fields'], true)
    );
    $before = $count();
    $r = $req('DELETE', $prefix . '/image/' . $imageID);
    $new = array_slice($rows(), $before);
    $t->check(
        "$label: an image delete writes one image.deleted, got " . $r['status'] . ' ' . count($new),
        1 === count($new) && 'image.deleted' === $new[0][0] && null === $new[0][1] && [ 'imageID' => $imageID ] === $new[0][2]
    );

    // ---- snapin ----
    $before = $count();
    $r = $req('POST', $prefix . '/snapin', json_encode(['name' => "evsnap$label", 'file' => "evsnap$label.sh"]));
    $snapinID = $idOf($r);
    $t->check("$label: snapin create works, got " . $r['status'] . ' ' . substr($r['body'], 0, 200), $snapinID > 0);
    $ev = $last();
    $t->check(
        "$label: a snapin create writes one snapin.created",
        $before + 1 === $count() && 'snapin.created' === $ev[0] && null === $ev[1] && [ 'snapinID' => $snapinID ] === $ev[2]
    );
    $before = $count();
    $r = $req('PUT', $prefix . '/snapin/' . $snapinID, json_encode(['description' => "snap $label"]));
    $ev = $last();
    $t->check(
        "$label: a snapin update writes one snapin.updated, got " . $r['status'],
        200 === $r['status'] && $before + 1 === $count() && 'snapin.updated' === $ev[0] && $snapinID === $ev[2]['snapinID'] && in_array('description', $ev[2]['fields'], true)
    );
    $before = $count();
    $r = $req('DELETE', $prefix . '/snapin/' . $snapinID);
    $new = array_slice($rows(), $before);
    $t->check(
        "$label: a snapin delete writes one snapin.deleted, got " . $r['status'] . ' ' . count($new),
        1 === count($new) && 'snapin.deleted' === $new[0][0] && null === $new[0][1] && [ 'snapinID' => $snapinID ] === $new[0][2]
    );
}

// The model route: Image::destroy() runs the cascade and then the parent.
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (900, 'modelimg', 'modelimg')");
$before = $count();
$child('model-destroy', [900]);
$new = array_slice($rows(), $before);
$t->check(
    'Image::destroy() writes one image.deleted, not two, got ' . count($new),
    1 === count($new) && 'image.deleted' === $new[0][0] && 900 === $new[0][2]['imageID']
);

// ---- the audience of a delete (#3216) ----
// Owner 1 is unrestricted. Owner 3 reaches site 10, owner 4 site 11, owner 5
// the catch-all site 12. Every owner holds the view permissions and has one
// endpoint that takes every event.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (20, 'wev-admin'), (21, 'wev-viewer')");
$pdo->exec(
    "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (20, '*'), (21, 'webhook.view'), "
    . "(21, 'host.view'), (21, 'image.view'), (21, 'snapin.view')"
);
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (20, 1), (21, 3), (21, 4), (21, 5)');
$userIns = $pdo->prepare("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (?, ?, 'x')");
foreach ([[3, 'wev-site-a'], [4, 'wev-site-b'], [5, 'wev-catch-all']] as $u) {
    $userIns->execute($u);
}
$pdo->exec(
    "INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES "
    . "(10, 'wev-a', '', NULL), (11, 'wev-b', '', NULL), (12, 'wev-catch', '', 1)"
);
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 3), (11, 4), (12, 5)');
$epIns = $pdo->prepare(
    "INSERT INTO `webhookEndpoints` (`wepID`, `wepOwnerID`, `wepName`, `wepURL`, `wepEvents`, `wepSecretEnc`) "
    . "VALUES (?, ?, 'e', 'https://example.test/hook', '[]', '')"
);
foreach ([[101, 1], [103, 3], [104, 4], [105, 5]] as $e) {
    $epIns->execute($e);
}
$hostIns = $pdo->prepare('INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (?, ?)');
foreach ([[700, 'wev700'], [701, 'wev701'], [702, 'wev702'], [703, 'wev703'], [704, 'wev704'], [705, 'wev705'], [706, 'wev706']] as $h) {
    $hostIns->execute($h);
}
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 700), (11, 701), (10, 702)');
$audienceOf = static function ($wire, $objectID) use ($pdo) {
    $q = $pdo->prepare('SELECT `wevAudience`, `wevPayload`, `wevID` FROM `webhookEvents` WHERE `wevWireName` = ? ORDER BY `wevID` DESC');
    $q->execute([$wire]);
    foreach ($q->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $data = json_decode($row['wevPayload'], true)['data'] ?? [];
        if (($data[explode('.', $wire)[0] . 'ID'] ?? 0) === $objectID) {
            return $row;
        }
    }
    return null;
};
$deliveredTo = static function ($eventID) use ($pdo) {
    $q = $pdo->prepare('SELECT `wdlEndpointID` FROM `webhookDeliveries` WHERE `wdlEventID` = ? ORDER BY 1');
    $q->execute([$eventID]);
    return array_map('intval', $q->fetchAll(\PDO::FETCH_COLUMN));
};

$r = $req('DELETE', '/fog/host/700');
$ev = $audienceOf('host.deleted', 700);
$t->check('audience: the REST delete of host 700 works, got ' . $r['status'], null !== $ev);
$t->check(
    'audience: host.deleted of a host in site 10 stores the owner of site 10 only: ' . json_encode($ev['wevAudience'] ?? null),
    '[3]' === ($ev['wevAudience'] ?? null)
);
$t->check(
    'audience: the audience is not in the payload',
    null !== $ev && false === strpos($ev['wevPayload'], 'udience') && false === strpos($ev['wevPayload'], '[3]')
);
$child('fanout', [0]);
$t->check(
    'audience: the site-limited owner of site 10, the catch-all owner and the unrestricted owner get a delivery, the owner of site 11 gets none: ' . json_encode($deliveredTo((int)$ev['wevID'])),
    [101, 103, 105] === $deliveredTo((int)$ev['wevID'])
);

// Host::destroy() is the second route to the same DELETE.
$child('host-destroy', [702]);
$ev = $audienceOf('host.deleted', 702);
$t->check('audience: Host::destroy() stores it too: ' . json_encode($ev['wevAudience'] ?? null), '[3]' === ($ev['wevAudience'] ?? null));

// A host in site 11 reaches the owner of site 11 and not the owner of site 10.
$req('DELETE', '/fog/host/701');
$ev = $audienceOf('host.deleted', 701);
$t->check('audience: a host of site 11 stores the owner of site 11: ' . json_encode($ev['wevAudience'] ?? null), '[4]' === ($ev['wevAudience'] ?? null));
$child('fanout', [0]);
$t->check('audience: so the owner of site 10 gets no delivery', [101, 104, 105] === $deliveredTo((int)$ev['wevID']));

// An image is not site-scoped, so every limited owner could see it.
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (710, 'wevimg', 'wevimg')");
$req('DELETE', '/fog/image/710');
$ev = $audienceOf('image.deleted', 710);
$t->check('audience: an image delete stores both limited owners: ' . json_encode($ev['wevAudience'] ?? null), '[3,4]' === ($ev['wevAudience'] ?? null));
$t->check(
    'audience: only a deleted row carries one',
    0 === (int)$pdo->query("SELECT COUNT(*) FROM `webhookEvents` WHERE `wevWireName` NOT LIKE '%.deleted' AND `wevAudience` IS NOT NULL")->fetchColumn()
);

// A bulk update sends one event for each row whose value differs.
$pdo->exec('UPDATE `hosts` SET `hostImage` = 1 WHERE `hostID` = 703');
$before = $count();
$child('bulk-image', [703, 704]);
$new = array_slice($rows(), $before);
$t->check(
    'a bulk update names only the row whose value changes, got ' . json_encode(array_column($new, 2)),
    1 === count($new) && 'host.updated' === $new[0][0] && 704 === $new[0][2]['hostID']
);
$before = $count();
$child('bulk-image', [703, 704]);
$t->check('a bulk update that changes no row sends nothing', $before === $count());

// A deleted hardware model returns its pinned hosts to automatic.
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelManual` = 1 WHERE `hostID` = 705');
$before = $count();
$child('release-hosts', [705, 706]);
$new = array_slice($rows(), $before);
$t->check(
    'releaseHosts sends one host.updated, for the pinned host only, got ' . json_encode(array_column($new, 2)),
    1 === count($new) && 'host.updated' === $new[0][0] && 705 === $new[0][2]['hostID']
    && ['hardwareModelManual'] === $new[0][2]['fields']
    && 0 === (int)$pdo->query('SELECT `hostHardwareModelManual` FROM `hosts` WHERE `hostID` = 705')->fetchColumn()
);

// A bulk update of two fields: a row where one already holds its new value
// names only the other field.
$pdo->exec("UPDATE `hosts` SET `hostImage` = 1, `hostDesc` = '' WHERE `hostID` IN (703, 704)");
$pdo->exec("UPDATE `hosts` SET `hostImage` = 2 WHERE `hostID` = 704");
$before = $count();
$child('bulk-two', [703, 704]);
$fieldsBy = [];
foreach (array_slice($rows(), $before) as $r) {
    $fieldsBy[$r[2]['hostID']] = $r[2]['fields'];
}
ksort($fieldsBy);
$t->check(
    'a bulk update of two fields names only the fields that changed on each row, got ' . json_encode($fieldsBy),
    [703 => ['description'], 704 => ['description', 'imageID']] === $fieldsBy
);

// The model delete: the foreign key cleared hardwareModelID on every host,
// and releaseHosts cleared hardwareModelManual on the pinned one.
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelManual` = 1, `hostHardwareModelID` = NULL WHERE `hostID` = 705');
$before = $count();
$child('release-cleared', [705, 706]);
$fieldsBy = [];
foreach (array_slice($rows(), $before) as $r) {
    $fieldsBy[$r[2]['hostID']] = $r[2]['fields'];
}
ksort($fieldsBy);
$t->check(
    'a model delete names hardwareModelID on every host it held, and the Manual flag on the pinned one, got ' . json_encode($fieldsBy),
    [705 => ['hardwareModelID', 'hardwareModelManual'], 706 => ['hardwareModelID']] === $fieldsBy
);

// A case-only change is a change: the UPDATE writes it, so it is announced.
$pdo->exec("UPDATE `hosts` SET `hostDesc` = 'caseonly' WHERE `hostID` = 703");
$before = $count();
$child('bulk-case', [703]);
$t->check('a bulk update that changes only letter case sends host.updated', $before + 1 === $count());
$before = $count();
$child('bulk-case', [703]);
$t->check('the same value again, same case, sends nothing', $before === $count());

// A sealed field (#3156) cannot be compared in SQL: each seal has its own
// nonce. Writing the same AD password twice sends one event, not two.
$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-wev-key-');
unlink($keyRoot);
mkdir($keyRoot . '/secrets', 0700, true);
file_put_contents($keyRoot . '/secrets/stored.key', bin2hex(random_bytes(32)) . "\n");
register_shutdown_function(function () use ($keyRoot) {
    @unlink($keyRoot . '/secrets/stored.key');
    @rmdir($keyRoot . '/secrets');
    @rmdir($keyRoot);
});
$before = $count();
$child('bulk-adpass', [703], ['EV_KEY_ROOT' => $keyRoot]);
$stored = (string)$pdo->query('SELECT `hostADPass` FROM `hosts` WHERE `hostID` = 703')->fetchColumn();
$first = $count() - $before;
$before = $count();
$child('bulk-adpass', [703], ['EV_KEY_ROOT' => $keyRoot]);
$t->check('a sealed field: the child sealed the value, got ' . substr($stored, 0, 12), \FOG\Util\StoredSecret::isSealed($stored));
$t->check(
    "a sealed field: the first write sends one event and the same value again sends none (got $first, then " . ($count() - $before) . ')',
    1 === $first && $before === $count()
);

// A real model delete, on both paths: the foreign key clears the id, and
// each host the model held gets host.updated.
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (800, 'WEV800'), (801, 'WEV801'), (802, 'WEV802')");
// Without the foreign key (the reconciler could not add it) the host keeps
// the dead id, so no field changed and no event goes out.
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 800, `hostHardwareModelManual` = 0 WHERE `hostID` = 703');
$before = $count();
$req('DELETE', '/fog/hardwaremodel/800');
$t->check(
    'without the foreign key a model delete sends no host.updated',
    $before === $count()
);
// The foreign key, as the reconciler declares it (schema-constraints.php, group 23).
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = NULL WHERE `hostID` = 703');
$pdo->exec(
    'ALTER TABLE `hosts` ADD CONSTRAINT `fk_hosts_hostHardwareModelID` '
    . 'FOREIGN KEY (`hostHardwareModelID`) REFERENCES `hardwareModels` (`hwmID`) '
    . 'ON DELETE SET NULL'
);
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 801, `hostHardwareModelManual` = 1 WHERE `hostID` = 705');
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 801, `hostHardwareModelManual` = 0 WHERE `hostID` = 706');
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 802, `hostHardwareModelManual` = 0 WHERE `hostID` = 704');
$modelEvents = static function ($before) use ($rows) {
    $fieldsBy = [];
    foreach (array_slice($rows(), $before) as $r) {
        if ('host.updated' === $r[0]) {
            $fieldsBy[$r[2]['hostID']] = $r[2]['fields'];
        }
    }
    ksort($fieldsBy);
    return $fieldsBy;
};
$before = $count();
$child('hw-model-destroy', [801]);
$got = $modelEvents($before);
$t->check(
    'HardwareModel::destroy() sends host.updated for each host of the model, got ' . json_encode($got),
    [705 => ['hardwareModelID', 'hardwareModelManual'], 706 => ['hardwareModelID']] === $got
);
$before = $count();
$r = $req('DELETE', '/fog/hardwaremodel/802');
$got = $modelEvents($before);
$t->check(
    'the REST delete of a model sends host.updated for its host, got ' . $r['status'] . ' ' . json_encode($got),
    [704 => ['hardwareModelID']] === $got
);

// A task event keeps its task id, and the same task and wire name is still one row.
$before = $count();
$child('task-event', [0]);
$new = array_slice($rows(), $before);
$taskRows = (int)$pdo->query("SELECT COUNT(*) FROM `webhookEvents` WHERE `wevWireName` = 'task.failed' AND `wevTaskID` = 7")->fetchColumn();
$t->check('a task event still writes its task id, once per task and wire name', 1 === $taskRows);

// Every event the cases above wrote has a v2 body with each of its keys, and
// a name for each property that changed.
FogTestHarness::boot('webhook-entity-events-db');
FogTestHarness::fakeDb();
$lost = $seen = [];
foreach ($pdo->query('SELECT `wevWireName`, `wevPayload` FROM `webhookEvents`')->fetchAll(\PDO::FETCH_NUM) as list($wire, $text)) {
    $v1 = json_decode($text, true)['data'];
    $v2 = json_decode(\FOG\Webhook\EventBody::of($text, 'v2'), true)['data'];
    $seen[$wire] = true;
    if (count($v1) !== count($v2) || count($v1['fields'] ?? []) !== count($v2['fields'] ?? [])) {
        $lost[] = $wire . ' ' . json_encode($v1);
    }
}
$t->check('no key of a written event is lost in v2: ' . implode(' ', $lost), [] === $lost && count($seen) > 5);

$t->finish();
