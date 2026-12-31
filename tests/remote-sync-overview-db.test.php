<?php
/**
 * Exercise the read-only remote overview against the current FOG schema.
 */

use FOG\Auth\Authorization;
use FOG\Pages\SyncPathManagement;
use FOG\Util\BackgroundOperationOverview;
use FOG\Util\ImageIntegrity;
use FOG\Util\RemoteSyncOverview;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP remote sync overview DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('remote_overview');
$t = new FogChecks();
$t->check('No configured sources', [] === RemoteSyncOverview::rows());

$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'Default'), (2, 'Archive')");
$db->exec(
    "INSERT INTO remoteServers (rsID, rsName, rsURL, rsTokenCipher, rsStorageGroupID,"
    . " rsEnabled, rsUnreachableSince, rsLastError, rsPullAllError) VALUES"
    . " (1, 'Source A', 'https://a.example.test', 'secret-cipher', 1, 1, NULL, '', 'the refusal'),"
    . " (2, 'Source B', 'https://b.example.test', 'secret-cipher', 2, 0, '2026-12-17 01:00:00', 'raw-curl-error', 'another refusal'),"
    . " (3, 'Source C', 'https://c.example.test', NULL, NULL, 1, NULL, '', '')"
);
$fixtures = [
    ['Queued workstation', 1, 'new', 1, '', 'queued'],
    ['Waiting workstation', 1, 'pulling', 1, 'Waiting: a task uses this image', 'paused'],
    ['Unconfirmed workstation', 1, 'pulling', 1, '', 'pulling'],
    ['Interrupted workstation', 1, 'pulling', 1, 'Paused: raw-exception', 'paused'],
    // A translated daemon message: the status cannot depend on its English prefix.
    ['Translated pause workstation', 1, 'pulling', 1, 'En pausa: sin red', 'paused'],
    ['Staged move', 1, 'moving', 1, '', 'moving'],
    ['Completed workstation', 2, 'idle', 0, '', 'idle'],
    ['Failed workstation', 2, 'failed', 0, 'raw-exception', 'failed'],
    ['Conflicting workstation', 2, 'conflict', 1, '<img src=x onerror=alert(1)>', 'conflict'],
    ['Missing workstation', 2, 'gone', 0, '', 'gone']
];
$imageInsert = $db->prepare(
    'INSERT INTO images (imageID, imageName, imagePath, imageGeneration, imageTypeID, imagePartitionTypeID, imageOSID)'
    . ' VALUES (?, ?, ?, ?, 1, 1, 1)'
);
$linkInsert = $db->prepare(
    'INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID, riState, riMessage,'
    . ' riPullRequested, riAuto, riRemoteGeneration, riPullGeneration, riLastAttempt, riLastSuccess)'
    . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
foreach ($fixtures as $i => [$name, $server, $state, $requested, $message]) {
    $imageID = $i + 1;
    $imageInsert->execute([$imageID, $name, 'fixture-' . $imageID, $i]);
    $linkInsert->execute([
        $server, $imageID, $imageID, $state, $message, $requested, $server - 1,
        $i ? 10 : null, $i ? 12 : null,
        $i ? '2026-12-17 01:00:00' : null,
        'idle' === $state ? '2026-12-17 01:01:00' : null
    ]);
}

// An orphaned link: its local image was deleted, so the link must still list.
$orphanID = count($fixtures) + 1;
$db->exec('SET FOREIGN_KEY_CHECKS = 0');
$linkInsert->execute([1, $orphanID, $orphanID, 'idle', '', 0, 0, 3, 3, null, null]);
$db->exec('SET FOREIGN_KEY_CHECKS = 1');

$rows = RemoteSyncOverview::rows();
$images = array_column($rows, null, 'image');
foreach ($fixtures as [$name, $server, , $requested, , $expected]) {
    $t->check("$name has its recorded status and source", $images[$name]['status'] === $expected
        && $images[$name]['requested'] === (bool)$requested
        && $images[$name]['source'] === (1 === $server ? 'Source A' : 'Source B'));
}
$done = $images['Completed workstation'];
$t->check('A successful pull reports generations, timestamps and automatic mode', $done['automatic']
    && 12 === (int)$done['sourceGeneration'] && 6 === (int)$done['targetGeneration']
    && $done['lastAttempt'] === ImageIntegrity::_time('2026-12-17 01:00:00')
    && $done['lastAttempt__display'] === ImageIntegrity::timeDisplay('2026-12-17 01:00:00')
    && $done['lastSuccess'] === ImageIntegrity::_time('2026-12-17 01:01:00')
    && $done['lastSuccess__display'] === ImageIntegrity::timeDisplay('2026-12-17 01:01:00'));
$t->check('An unattempted pull has no source generation or clocks', null === $images['Queued workstation']['sourceGeneration']
    && '' === $images['Queued workstation']['lastAttempt'] && '' === $images['Queued workstation']['lastSuccess']);
$t->check('Disabled and recorded unreachable are independent of the last image status', !$done['enabled']
    && ImageIntegrity::timeDisplay('2026-12-17 01:00:00') === $done['unreachableSince'] && 'Archive' === $done['group']);
$t->check('A source without links is included without an invented image', 'unlinked' === $images['']['status']
    && 'Source C' === $images['']['source'] && null === $images['']['requested']);
$t->check('The stored message and source error are returned raw', 'raw-exception' === $images['Failed workstation']['message']
    && 'Paused: raw-exception' === $images['Interrupted workstation']['message']
    && '<img src=x onerror=alert(1)>' === $images['Conflicting workstation']['message']
    && 'raw-curl-error' === $done['sourceError'] && '' === $images['']['sourceError']);
$t->check('With no error of the source, the refusal of "Pull all images" shows (#3089)',
    'the refusal' === $images['Queued workstation']['sourceError']);
$json = json_encode($rows);
$t->check('Credentials and addresses never leave the projection', false === strpos($json, 'secret-cipher')
    && false === strpos($json, '.example.test'));
$t->check('A link whose image was deleted is listed as such', isset($images[_('Image deleted')])
    && 'idle' === $images[_('Image deleted')]['status'] && 'Source A' === $images[_('Image deleted')]['source']);

$permissions = ['syncpath.view', 'remoteserver.view', 'image.view', 'storagegroup.view'];
$page = new class extends SyncPathManagement {
    public function __construct()
    {
    }

    protected static function jsonSend($code, $body)
    {
        throw new \RuntimeException($body, $code);
    }
};
$get = function () use ($page) {
    try {
        $page->getOverviewBackgroundOperations();
    } catch (\RuntimeException $e) {
        return [$e->getCode(), json_decode($e->getMessage(), true)];
    }
};
$t->check('GET dispatch needs Storage Sync view', 'syncpath.view' === Authorization::resolvePagePermission(
    'syncpath',
    'getOverviewBackgroundOperations',
    false
));
foreach ($permissions as $missing) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => array_diff($permissions, [$missing])]);
    $t->check("Direct refresh denies a user missing $missing", [403, []] === $get());
}

// The table sorts by the stored time and shows the text (#4293).
$clocks = static function (array $row): array {
    return [$row['lastAttempt'], $row['lastAttempt__display'], $row['lastSuccess'], $row['lastSuccess__display']];
};
$sortable = '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/';
FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
// An older server can hold a zero date, which strict mode refuses.
$db->exec('SET @mode = @@SESSION.sql_mode, SESSION sql_mode = \'\'');
$db->exec("UPDATE remoteImages SET riLastAttempt = '0000-00-00 00:00:00' WHERE riState = 'gone'");
$db->exec('SET SESSION sql_mode = @mode');
$remote = array_column($get()[1]['rows'], null, 'image');
$t->check('The endpoint sends a sortable time and its text', 1 === preg_match($sortable, $remote['Completed workstation']['lastAttempt'])
    && $clocks($remote['Completed workstation']) === [
        ImageIntegrity::_time('2026-12-17 01:00:00'), ImageIntegrity::timeDisplay('2026-12-17 01:00:00'),
        ImageIntegrity::_time('2026-12-17 01:01:00'), ImageIntegrity::timeDisplay('2026-12-17 01:01:00')
    ]);
$t->check('An empty date and a zero date are null in each key',
    [null, null, null, null] === $clocks($remote['Queued workstation'])
    && [null, null, null, null] === $clocks($remote['Missing workstation']));

$verificationPermissions = ['syncpath.view', 'image.view', 'storagegroup.view', 'storagenode.view'];
$bothPermissions = array_merge($permissions, ['storagenode.view']);
$setPermissions = function (array $grants) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $grants]);
};
$db->exec(
    "INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath,"
    . " ngmFTPPath, ngmHostname, ngmUser, ngmPass) VALUES"
    . " (1, 'Verify Node A', 1, '/images', '/images', 'verify-a.example.test', 'fixture', 'fixture-node-secret'),"
    . " (2, 'Verify Node B', 1, '/images', '/images', 'verify-b.example.test', 'fixture', 'fixture-node-secret'),"
    . " (3, 'Verify Node C', 2, '/images', '/images', 'verify-c.example.test', 'fixture', 'fixture-node-secret')"
);
$db->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, 1), (2, 1, 1), (7, 2, 1)');
$db->exec(
    "INSERT INTO imageVerifications (ivImageID, ivNodeID, ivState, ivGeneration, ivRequested, ivMessage) VALUES"
    . " (1, 1, 'pending', 0, 1, 'fixture-private-diagnostic'),"
    . " (1, 2, 'pending', 0, 3, ''),"
    . " (7, 3, 'verified', 5, 0, '')"
);
$db->exec("UPDATE imageVerifications SET ivLastAttempt = '2026-12-17 13:00:00', ivLastSuccess = '2026-12-17 05:00:00' WHERE ivNodeID = 3");

$setPermissions($permissions);
[$code, $data] = $get();
$t->check('Remote-only viewers see only remote metadata and rows', 200 === $code
    && ['remote-image-sync'] === array_keys(BackgroundOperationOverview::operations())
    && ['remote-image-sync'] === array_values(array_unique(array_column($data['rows'], 'operation'))));

$setPermissions($verificationPermissions);
[$code, $data] = $get();
$t->check('Image and storage viewers see the local provider catalog and its recorded data', 200 === $code
    && ['image-verification', 'chunk-index', 'image-archive', 'image-restore', 'storage-node-image-replication']
       === array_keys(BackgroundOperationOverview::operations())
    && ['image-verification', 'chunk-index'] === array_values(array_unique(array_column($data['rows'], 'operation'))));
$verificationRows = array_filter($data['rows'], function ($row) {
    return 'image-verification' === $row['operation'];
});
$nodeA = array_values(array_filter($verificationRows, function ($row) {
    return 'Verify Node A' === $row['destination'];
}));
$byImage = array_column($nodeA, null, 'image');
$pending = $byImage['Queued workstation'];
$unverified = $byImage['Waiting workstation'];
$t->check('Verification shows requested and unverified copies without a liveness or progress claim',
    ImageIntegrity::PENDING === $pending['status'] && true === $pending['requested']
    && 0 === $pending['sourceGeneration'] && null === $pending['progress']
    && null === $pending['source'] && null === $pending['nextRun']
    && ImageIntegrity::NOT_VERIFIED === $unverified['status'] && null === $unverified['sourceGeneration']);
// ivRequested 3 is SCHEDULED: automatic, so it is not an admin's request.
$scheduled = array_values(array_filter($verificationRows, function ($row) {
    return 'Verify Node B' === $row['destination'] && 'Queued workstation' === $row['image'];
}));
$t->check('A scheduled verification is not shown as requested',
    1 === count($scheduled) && false === $scheduled[0]['requested']);
$t->check('Native generation comparison detects stale verification',
    ImageIntegrity::STALE === array_column($verificationRows, 'status', 'destination')['Verify Node C']);
$t->check('A verification sends both forms of each time, and null for an empty one', [
    ImageIntegrity::_time('2026-12-17 13:00:00'), ImageIntegrity::timeDisplay('2026-12-17 13:00:00'),
    ImageIntegrity::_time('2026-12-17 05:00:00'), ImageIntegrity::timeDisplay('2026-12-17 05:00:00')
] === $clocks(array_column($verificationRows, null, 'destination')['Verify Node C'])
    && [null, null, null, null] === $clocks($pending) && [null, null, null, null] === $clocks($unverified));
$payload = json_encode($data);
$t->check('Verification rows omit credentials and file diagnostics',
    false === strpos($payload, 'fixture-node-secret') && false === strpos($payload, 'fixture-private-diagnostic')
    && false === strpos($payload, '.example.test'));
foreach ($verificationPermissions as $missing) {
    $setPermissions(array_diff($verificationPermissions, [$missing]));
    $t->check("Verification refresh denies a user missing $missing", [403, []] === $get());
}

$setPermissions($bothPermissions);
$hooks = new class {
    public function hasListeners($event)
    {
        return false;
    }

    public function processEvent($event, $args = [])
    {
        // The rows are bounded by the query, so scope arrives as SQL only.
        if ('API_SCOPE_WHERE' !== $event) {
            return;
        }
        $excluded = ['storagegroup' => 2, 'image' => 2, 'remoteserver' => 3, 'storagenode' => 2];
        if (isset($excluded[$args['classname']])) {
            $args['where'] = $args['idExpr'] . ' <> ' . $excluded[$args['classname']];
        }
    }
};
$db->exec('UPDATE nfsGroupMembers SET ngmIsMasterNode = ngmID IN (1, 3), ngmIsEnabled = 1');
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
[$code, $data] = $get();
$byOperation = [];
foreach ($data['rows'] as $row) {
    $byOperation[$row['operation']][] = $row;
}
$t->check('The endpoint excludes out-of-scope groups, sources and images', 200 === $code && [
    'Interrupted workstation', 'Queued workstation', 'Staged move',
    'Translated pause workstation', 'Unconfirmed workstation'
] === array_column($byOperation['remote-image-sync'], 'image'));
$t->check('The endpoint excludes verification outside node, group and image scopes', 200 === $code
    && ['Queued workstation'] === array_column($byOperation['image-verification'], 'image')
    && ['Verify Node A'] === array_column($byOperation['image-verification'], 'destination'));
$t->check('Both operations use the same normalized keys',
    array_keys($byOperation['remote-image-sync'][0]) === array_keys($byOperation['image-verification'][0]));
$t->check('P1-01: Remote links count explicit eligible requests and recorded activity only once',
    ['queued' => 1, 'running' => 2, 'completed' => 0, 'failed' => 0]
        === $data['summary']['remote-image-sync']['counts']);

// A plugin that answers OBJECT_SCOPE_CHECK alone gives no list (#4174).
$manager = new \FOG\Base\HookManager();
FogTestHarness::setStatic('FOGBase', 'HookManager', $manager);
$all = RemoteSyncOverview::rows();
$manager->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
    if ('storagegroup' === $arguments['node'] && 1 === (int)$arguments['id']) {
        $arguments['allowed'] = false;
    }
});
$kept = array_values(array_filter($all, static fn (array $row): bool => 'Default' !== $row['group']));
$t->check('A hidden storage group takes its rows with it, and a source with no group stays',
    $kept === RemoteSyncOverview::rows() && count($kept) < count($all) && in_array('Source C', array_column($kept, 'source'), true));
$t->check('The limit counts the rows that the user can see', array_slice($kept, 0, 2) === RemoteSyncOverview::rows(2));
// A stored message can name the folder of the master node.
$db->exec('UPDATE nfsGroupMembers SET ngmIsMasterNode = 1, ngmIsEnabled = 1 WHERE ngmID = 1');
$manager = new \FOG\Base\HookManager();
FogTestHarness::setStatic('FOGBase', 'HookManager', $manager);
$manager->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
    if ('storagenode' === $arguments['node'] && 1 === (int)$arguments['id']) {
        $arguments['allowed'] = false;
    }
});
$t->check('A hidden master node leaves out the messages of its group, and changes no status', $all !== RemoteSyncOverview::rows()
    && array_map(static fn (array $row): array => 'Default' === $row['group'] ? ['message' => ''] + $row : $row, $all) == RemoteSyncOverview::rows());
$t->check('P1-05: Per-object-only scope hides the master and all its links before aggregation',
    ['queued' => 0, 'running' => 0, 'completed' => 1, 'failed' => 1]
        === $get()[1]['summary']['remote-image-sync']['counts']);

FogTestHarness::setStatic('FOGBase', 'HookManager', new \FOG\Base\HookManager());
$capped = ImageIntegrity::overviewRows(1);
$t->check('An over-limit verification snapshot reports truncation', true === $capped['truncated']
    && 1 === count($capped['rows']));
$t->finish();
