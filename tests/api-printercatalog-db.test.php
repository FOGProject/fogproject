<?php
/** The printer catalog route, through the real v1 router, against a scratch FOG_TEST_DSN (#3089). */
require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * A plugin that hides the printer PCAT_HIDE from every user, or that allows
 * only the printer PCAT_ONLY: by the event that PCAT_EVENT names.
 */
function apiRouteRigHook($db): void
{
    if ('' === (string)getenv('PCAT_HIDE') . getenv('PCAT_ONLY')) {
        return;
    }
    $hook = new class {
        public function processEvent($event, $args = [])
        {
            if (getenv('PCAT_EVENT') === $event && 'printer' === $args['classname']) {
                if ('API_SCOPE_IDS' === $event) {
                    $args['ids'] = [(int)getenv('PCAT_ONLY')];
                } else {
                    $args['where'] = $args['idExpr'] . '=' . (int)getenv('PCAT_ONLY');
                }
            }
            if ('OBJECT_SCOPE_CHECK' === $event && 'printer' === $args['node']
                && (int)getenv('PCAT_HIDE') === (int)$args['id']
            ) {
                $args['allowed'] = false;
            }
            return $this;
        }

        public function hasListeners($event)
        {
            return in_array($event, ['OBJECT_SCOPE_CHECK', getenv('PCAT_EVENT')], true);
        }

        public function listenerCount($event): int
        {
            return (int)$this->hasListeners($event);
        }
    };
    FogTestHarness::setStatic('FOGBase', 'HookManager', $hook);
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
$server = str_repeat('a', 32);
$pdo->exec("INSERT INTO peerExportIdentity (peiSlot,peiServerID) VALUES (1,'$server')");
// 2 has a space after its type, 4 has a type that no FOG version knows.
$pdo->exec("INSERT INTO printers (pID,pAlias,pConfig,pDefFile,pConfigFile,pIP,pURI,pPort) VALUES
    (1,'Office','Network','DRIVER_CANARY','CONFIG_CANARY','ADDRESS_CANARY','URI_CANARY','PORT_CANARY'),
    (2,'Edge','Local ','','','','',''),(3,'Lower','cups','','','','',''),
    (4,'Strange','Fax','','','','',''),(5,'Last','iPrint','','','','','')");
$issued = $pdo->prepare('INSERT INTO apiTokens (atUserID,atName,atHash,atEnabled,atScopes) VALUES (1,?,?,1,?)');
$tokens = ['named' => '["printercatalog.export"]', 'wild' => '["*"]', 'node' => '["printercatalog.*"]', 'other' => '["imagetransfer.pull","printer.view"]'];
foreach ($tokens as $name => $scopes) {
    $issued->execute([$name, hash('sha256', 'fog_pcat_' . $name), $scopes]);
}
$request = static function (string $query = '', string $token = 'fog_pcat_named', array $env = [], string $prefix = '/fog/api/v1') use ($db): array {
    $reply = wsafeRequest(__FILE__, $db, 'GET', $prefix . '/printercatalog' . $query, '',
        $env + ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'SNAP_PERMS' => 'printercatalog.export,printer.view'], false);
    return [$reply['status'], json_decode($reply['body'], true), $reply['body'], $reply['headers']];
};
$ids = static function (array $answer): array {
    return array_column($answer[1]['data'] ?? [], 'id');
};

// What the source lists.
$answer = $request();
$t->check('the catalog lists each printer of a known type, and no file or address: ' . $answer[2],
    200 === $answer[0] && $server === ($answer[1]['serverId'] ?? '') && [1, 2, 3, 5] === $ids($answer)
    && ['id' => 1, 'name' => 'Office', 'type' => 'Network', 'hasDriver' => true, 'hasConfig' => true] === $answer[1]['data'][0]
    && false === strpos($answer[2], 'CANARY'));
$t->check('a type with a space after it, or in lower case, is listed as the type itself',
    ['Network', 'Local', 'Cups', 'iPrint'] === array_column($answer[1]['data'] ?? [], 'type'));
$t->check('the printer of an unknown type is not there by its ID', 200 === $request('?printer=4')[0] && [] === $ids($request('?printer=4')));
$t->check('one printer by its ID', [3] === $ids($request('?printer=3')));
$t->check('a page ends at the limit and names the next cursor',
    [[1, 2], 2] === [$ids($request('?limit=2')), $request('?limit=2')[1]['next'] ?? 0]
    && [[3, 5], null] === [$ids($request('?limit=2&after=2')), $request('?limit=2&after=2')[1]['next'] ?? null]);
$t->check('a printer that the owner of the token may not see is not listed',
    [1, 2, 5] === $ids($request('', 'fog_pcat_named', ['PCAT_HIDE' => '3']))
    && [] === $ids($request('?printer=3', 'fog_pcat_named', ['PCAT_HIDE' => '3'])));
foreach (['API_SCOPE_WHERE', 'API_SCOPE_IDS'] as $event) {
    $limit = ['PCAT_ONLY' => '3', 'PCAT_EVENT' => $event];
    $t->check("a plugin that limits the printers by $event limits the catalog",
        [3] === $ids($request('', 'fog_pcat_named', $limit)) && [] === $ids($request('?printer=1', 'fog_pcat_named', $limit)));
}

// The query.
foreach (['printer=1&after=1', 'printer=0', 'printer=x', 'printer[]=1', 'after=0', 'after=2147483648', 'limit=0', 'limit=101'] as $bad) {
    $answer = $request('?' . $bad);
    $t->check("$bad is refused", 400 === $answer[0] && 'request.invalid' === ($answer[1]['code'] ?? ''));
}

// The transport and the kind of credential.
$pdo->exec("INSERT INTO globalSettings (settingKey,settingDesc,settingValue,settingCategory) VALUES ('FOG_API_ALLOW_HTTP','','1','API System')");
$answer = $request('', 'fog_pcat_named', ['HTTPS' => '']);
$t->check('plain HTTP is refused, also where FOG_API_ALLOW_HTTP is on', 403 === $answer[0] && 'auth.tls_required' === ($answer[1]['code'] ?? ''));
$pair = wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v1/printercatalog', '', ['HTTPS' => 'on']);
$t->check('a token pair instead of a Bearer token is refused', 401 === $pair['status']
    && 'auth.bearer_required' === (json_decode($pair['body'], true)['code'] ?? '')
    && 'Bearer' === ($pair['headers']['www-authenticate'] ?? ''));
$t->check('the unversioned prefix has no such route', 404 === $request('', 'fog_pcat_named', [], '/fog')[0]);

// The scope and the owner. Each line takes one thing away.
foreach ([
    'a token with no scope list' => [WSAFE_BEARER, '*'],
    'a token with the scope *' => ['fog_pcat_wild', '*'],
    'a token with the scope printercatalog.*' => ['fog_pcat_node', '*'],
    'a token with other scopes' => ['fog_pcat_other', '*'],
    'an owner without printercatalog.export' => ['fog_pcat_named', 'printer.view'],
    'an owner without printer.view' => ['fog_pcat_named', 'printercatalog.export'],
] as $what => [$token, $perms]) {
    $answer = $request('', $token, ['SNAP_PERMS' => $perms]);
    $t->check("$what is refused", 403 === $answer[0] && false === strpos($answer[2], 'Office'));
}
foreach (['*', 'printercatalog.export,printer.*'] as $perms) {
    $t->check("an owner with $perms may export", 200 === $request('', 'fog_pcat_named', ['SNAP_PERMS' => $perms])[0]);
}

// A source with no identity is not ready yet: the receiver may try again.
$pdo->exec('DELETE FROM peerExportIdentity');
$answer = $request();
$t->check('a source with no export identity answers 503 server.unavailable: ' . $answer[2],
    503 === $answer[0] && 'server.unavailable' === ($answer[1]['code'] ?? ''));
$t->finish();
