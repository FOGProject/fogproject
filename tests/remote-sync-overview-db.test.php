<?php
/**
 * Exercise the read-only remote overview against the current FOG schema.
 */

use FOG\Auth\Authorization;
use FOG\Managers\RemoteSyncOverview;
use FOG\Pages\SyncPathManagement;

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
    . " rsEnabled, rsUnreachableSince, rsLastError) VALUES"
    . " (1, 'Source A', 'https://a.example.test', 'secret-cipher', 1, 1, NULL, ''),"
    . " (2, 'Source B', 'https://b.example.test', 'secret-cipher', 2, 0, '2026-12-17 01:00:00', 'secret-curl-error'),"
    . " (3, 'Source C', 'https://c.example.test', NULL, NULL, 1, NULL, '')"
);
$fixtures = [
    ['Queued workstation', 1, 'new', 1, '', 'queued'],
    ['Waiting workstation', 1, 'pulling', 1, 'Waiting: a task uses this image', 'waiting'],
    ['Unconfirmed workstation', 1, 'pulling', 1, '', 'pulling'],
    ['Interrupted workstation', 1, 'pulling', 1, 'Paused: secret-exception', 'paused'],
    ['Staged move', 1, 'moving', 1, '', 'moving'],
    ['Completed workstation', 2, 'idle', 0, '', 'idle'],
    ['Failed workstation', 2, 'failed', 0, 'secret-exception', 'failed'],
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

$rows = RemoteSyncOverview::rows();
$images = array_column($rows, null, 'image');
foreach ($fixtures as [$name, $server, , $requested, , $expected]) {
    $t->check("$name has its recorded status and source", $images[$name]['status'] === $expected
        && $images[$name]['requested'] === (bool)$requested
        && $images[$name]['source'] === (1 === $server ? 'Source A' : 'Source B'));
}
$done = $images['Completed workstation'];
$t->check('A successful pull reports generations, timestamps and automatic mode', $done['automatic']
    && 12 === (int)$done['sourceGeneration'] && 5 === (int)$done['targetGeneration']
    && $done['lastAttempt'] === '2026-12-17 01:00:00' && $done['lastSuccess'] === '2026-12-17 01:01:00');
$t->check('An unattempted pull has no source generation or clocks', null === $images['Queued workstation']['sourceGeneration']
    && '' === $images['Queued workstation']['lastAttempt'] && '' === $images['Queued workstation']['lastSuccess']);
$t->check('Disabled and recorded unreachable are independent of the last image status', !$done['enabled']
    && '2026-12-17 01:00:00' === $done['unreachableSince'] && 'Archive' === $done['group']);
$t->check('A source without links is included without an invented image', 'unlinked' === $images['']['status']
    && 'Source C' === $images['']['source'] && null === $images['']['requested']);
$json = json_encode($rows);
$t->check('Diagnostics contain fixed text only', '' !== $images['Failed workstation']['detail']
    && '' !== $images['Conflicting workstation']['detail'] && '' !== $done['sourceError']
    && false === strpos($json, 'secret-') && false === strpos($json, 'onerror') && false === strpos($json, '.example.test'));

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
        $page->getOverviewRemoteImages();
    } catch (\RuntimeException $e) {
        return [$e->getCode(), json_decode($e->getMessage(), true)];
    }
};
$t->check('GET dispatch needs Storage Sync view', 'syncpath.view' === Authorization::resolvePagePermission(
    'syncpath',
    'getOverviewRemoteImages',
    false
));
foreach ($permissions as $missing) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => array_diff($permissions, [$missing])]);
    $t->check("Direct refresh denies a user missing $missing", [403, []] === $get());
}

FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
$hooks = new class {
    public function processEvent($event, $args = [])
    {
        if ('API_SCOPE_WHERE' === $event && 'storagegroup' === $args['classname']) {
            $args['where'] = $args['idExpr'] . ' <> 2';
        }
        if ('OBJECT_SCOPE_CHECK' === $event
            && (('image' === $args['node'] && 2 === $args['id'])
                || ('remoteserver' === $args['node'] && 3 === $args['id']))
        ) {
            $args['allowed'] = false;
        }
    }
};
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
[$code, $data] = $get();
$t->check('The endpoint excludes out-of-scope groups, sources and images', 200 === $code && [
    'Interrupted workstation', 'Queued workstation', 'Staged move', 'Unconfirmed workstation'
] === array_column($data['rows'], 'image'));
$t->finish();
