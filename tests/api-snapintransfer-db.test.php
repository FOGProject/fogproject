<?php
/** Real v1 router, named upgrade, and peer-grant checks against a scratch FOG_TEST_DSN. */
require_once __DIR__ . '/lib/api-write-safety-db.php';

use FOG\Net\NodeReportOps;
use FOG\Net\SnapinTransfer;

function apiRouteRigHook($db): void
{
    if ('1' === getenv('SNAPIN_SCOPE_DENY')) {
        FogTestHarness::setStatic('FOGBase', 'HookManager', new class {
            public function processEvent($event, $args = [])
            {
                if ('OBJECT_SCOPE_CHECK' === $event && 'snapin' === $args['node']) {
                    $args['allowed'] = false;
                }
                return $this;
            }

            public function hasListeners($event)
            {
                return 'OBJECT_SCOPE_CHECK' === $event;
            }

            public function listenerCount($event): int
            {
                return (int)$this->hasListeners($event);
            }
        });
    }
}
if ('1' === getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec('ALTER TABLE snapins DROP COLUMN sAllowRemotePull');
$pdo->exec('DROP TABLE snapinTransfers');
$pdo->exec("INSERT INTO snapins (sID,sName,sFilePath,sArgs,sRunWithArgs,sReplicate) VALUES
    (1,'Shared','sample.bin','PRIVATE_TEST_ARGUMENT','PRIVATE_PACK_ARGUMENT',1),
    (2,'No SHA512','nohash.bin','','',1),(3,'Private','private.bin','','',1)");

// wsafeSetup() already initialized the test harness.
apiRouteBindRealDb($db);
$step = require __DIR__ . '/../packages/web/commons/schema-named/gh3089-snapin-transfer.php';
$migrate = \Closure::bind($step['run'], null, \FOG\Items\Schema::class);
foreach ([1, 2] as $run) {
    foreach ($migrate() as $statement) {
        $ok = is_string($statement) ? false !== $pdo->exec($statement) : true === $statement();
        $t->check('named migration succeeds on run ' . $run, $ok);
    }
}
$t->check('existing snapins are not shared by migration', 0 === (int)$pdo->query('SELECT SUM(sAllowRemotePull) FROM snapins')->fetchColumn());

$sha = hash('sha512', 'fixture');
$pdo->prepare('UPDATE snapins SET sHash=?,sSize=7 WHERE sID IN (1,3)')->execute([$sha]);
$pdo->exec('UPDATE snapins SET sAllowRemotePull=1 WHERE sID IN (1,2)');
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (9,'Fixture Storage')");
$pdo->prepare("INSERT INTO nfsGroupMembers (ngmID,ngmMemberName,ngmIsMasterNode,ngmGroupID,ngmHostname,ngmIsEnabled,
    ngmServeHttps,ngmTlsPin,ngmSnapinPath,ngmRootPath,ngmFTPPath,ngmUser,ngmPass) VALUES (9,'Fixture node',1,9,'192.0.2.40',1,1,?,'/scratch/snapins','/images','/images','fixture','fixture')")
    ->execute([base64_encode(hash('sha256', 'fixture-pin', true))]);
$pdo->exec('INSERT INTO snapinGroupAssoc (sgaSnapinID,sgaStorageGroupID,sgaPrimary) VALUES (1,9,1)');
$issued = $pdo->prepare('INSERT INTO apiTokens (atUserID,atName,atHash,atEnabled,atScopes) VALUES (1,?,?,1,?)');
$api = 'fog_snapin_fixture';
$issued->execute(['snapin-only', hash('sha256', $api), '["snapintransfer.pull"]']);
$apiID = (int)$pdo->lastInsertId();

$request = static function (string $method, string $suffix, string $token, array $env = []) use ($db): array {
    $reply = wsafeRequest(__FILE__, $db, $method, '/fog/api/v1/snapintransfer' . $suffix, '',
        $env + ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'SNAP_PERMS' => 'snapintransfer.pull'], false);
    return [$reply['status'], json_decode($reply['body'], true), $reply['body']];
};
[$status, $catalog, $body] = $request('GET', '', $api);
$t->check('dedicated scope alone lists only the shared hashed row: ' . $body, 200 === $status
    && [['id' => 1, 'name' => 'Shared', 'size' => 7, 'sha512' => $sha, 'hasArguments' => true]] === ($catalog['data'] ?? null));
foreach (['/2', '/3', '/500'] as $suffix) {
    $t->check('unavailable snapins have the same 404', 404 === $request('POST', $suffix, $api)[0]);
}
[$scopeStatus, $scoped, $scopeBody] = $request('GET', '', $api, ['SNAPIN_SCOPE_DENY' => '1']);
$t->check('site/plugin object refusal removes the row from the catalog: ' . $scopeBody,
    200 === $scopeStatus && [] === ($scoped['data'] ?? null));
[$scopeStatus] = $request('POST', '/1', $api, ['SNAPIN_SCOPE_DENY' => '1']);
$t->check('site/plugin object refusal denies the grant: ' . $scopeStatus, 404 === $scopeStatus);
$t->check('legacy unrestricted token needs explicit opt-in', 403 === $request('GET', '', WSAFE_BEARER, ['SNAP_PERMS' => '*'])[0]);
$t->check('explicit scope without the owner role refuses', 403 === $request('GET', '', $api, ['SNAP_PERMS' => 'snapin.view'])[0]);

[$status, $grant, $body] = $request('POST', '/1', $api);
$t->check('a grant contains only the snapin summary and native HTTPS credentials: ' . preg_replace('/fogsnapin_[a-f0-9]+/', '[token]', $body),
    201 === $status && ($catalog['data'][0] ?? null) === ($grant['snapin'] ?? null)
    && array_keys($grant) === ['snapin', 'url', 'pin', 'token', 'expires']
    && (bool)preg_match('~^https://[^/]+/fog/service/content.php\?kind=peer-snapin$~', $grant['url']));
$token = $grant['token'] ?? str_repeat('0', 64);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['snapintransfer.pull']]);
$allowed = static function (int $node = 9) use ($token): ?array {
    return NodeReportOps::run(['op' => 'snapinTransferCheck', 'token' => $token], [$node])['grant'] ?? null;
};
$t->check('the signed node operation accepts only the granted node', ['node' => 9, 'file' => 'sample.bin', 'sha512' => $sha, 'size' => 7] === $allowed()
    && null === $allowed(10));
$pdo->exec('UPDATE snapins SET sAllowRemotePull=0 WHERE sID=1');
$t->check('disabling sharing revokes the grant', null === $allowed());
$pdo->exec('UPDATE snapins SET sAllowRemotePull=1 WHERE sID=1');
$pdo->prepare('UPDATE snapins SET sHash=? WHERE sID=1')->execute([str_repeat('f', 128)]);
$t->check('recorded hash turnover revokes the grant', null === $allowed());
$pdo->prepare('UPDATE snapins SET sHash=? WHERE sID=1')->execute([$sha]);
$pdo->exec("UPDATE apiTokens SET atEnabled=0 WHERE atID=$apiID");
$t->check('revocation of the API token revokes the grant', null === $allowed());
$pdo->exec("UPDATE apiTokens SET atEnabled=1 WHERE atID=$apiID");
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['snapin.view']]);
$t->check('losing the pull permission revokes the grant', null === $allowed());
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['snapintransfer.pull']]);
$pdo->exec("UPDATE snapinTransfers SET sptExpires='2001-01-01 00:00:00'");
$t->check('the grant expires', null === $allowed());
$t->finish();
