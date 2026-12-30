<?php
/** Real v1 router, named upgrade, and peer-grant checks against a scratch FOG_TEST_DSN. */
require_once __DIR__ . '/lib/api-write-safety-db.php';

use FOG\Items\Snapin;
use FOG\Items\User;
use FOG\Net\ContentEndpoint;
use FOG\Net\NodeReportOps;
use FOG\Net\SnapinTransfer;

/**
 * A site or a plugin that hides every object of one class.
 *
 * @param string $node The class: snapin or storagenode.
 *
 * @return void
 */
function snapinTransferDeny(string $node): void
{
    $hook = new class {
        /** @var string */
        public $node = '';

        public function processEvent($event, $args = [])
        {
            if ('OBJECT_SCOPE_CHECK' === $event && $this->node === $args['node']) {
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
    };
    $hook->node = $node;
    FogTestHarness::setStatic('FOGBase', 'HookManager', $hook);
}

function apiRouteRigHook($db): void
{
    if ('' !== (string)getenv('SNAPIN_SCOPE_DENY')) {
        snapinTransferDeny((string)getenv('SNAPIN_SCOPE_DENY'));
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
$t->check(
    'the step adds the three foreign keys of a grant, each ON DELETE CASCADE',
    ['fk_snapinTransfers_sptAPITokenID' => 'CASCADE', 'fk_snapinTransfers_sptNodeID' => 'CASCADE', 'fk_snapinTransfers_sptSnapinID' => 'CASCADE']
        === $pdo->query(
            'SELECT CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . " WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'snapinTransfers' ORDER BY CONSTRAINT_NAME"
        )->fetchAll(\PDO::FETCH_KEY_PAIR)
);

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
    return [$reply['status'], json_decode($reply['body'], true), $reply['body'], $reply['headers']];
};
[$status, $catalog, $body] = $request('GET', '', $api);
$summary = ['id' => 1, 'name' => 'Shared', 'size' => 7, 'sha512' => $sha, 'hasArguments' => true];
$t->check('dedicated scope alone lists only the shared hashed row: ' . $body, 200 === $status
    && [$summary + ['transferable' => true]] === ($catalog['data'] ?? null));
foreach (['/2', '/3', '/500'] as $suffix) {
    $t->check('unavailable snapins have the same 404', 404 === $request('POST', $suffix, $api)[0]);
}
[$scopeStatus, $scoped, $scopeBody] = $request('GET', '', $api, ['SNAPIN_SCOPE_DENY' => 'snapin']);
$t->check('site/plugin object refusal removes the row from the catalog: ' . $scopeBody,
    200 === $scopeStatus && [] === ($scoped['data'] ?? null));
[$scopeStatus] = $request('POST', '/1', $api, ['SNAPIN_SCOPE_DENY' => 'snapin']);
$t->check('site/plugin object refusal denies the grant: ' . $scopeStatus, 404 === $scopeStatus);
$t->check('legacy unrestricted token needs explicit opt-in', 403 === $request('GET', '', WSAFE_BEARER, ['SNAP_PERMS' => '*'])[0]);
$t->check('explicit scope without the owner role refuses', 403 === $request('GET', '', $api, ['SNAP_PERMS' => 'snapin.view'])[0]);

// The transport and the kind of credential.
$pdo->exec("INSERT INTO globalSettings (settingKey,settingDesc,settingValue,settingCategory) VALUES
    ('FOG_API_ALLOW_HTTP','','1','API System'),('FOG_API_TRUSTED_PROXIES','','192.0.2.10','API System')");
foreach (['GET' => '', 'POST' => '/1'] as $method => $suffix) {
    [$status, $answer] = $request($method, $suffix, $api, ['HTTPS' => '']);
    $t->check("$method over plain HTTP is refused, also where FOG_API_ALLOW_HTTP is on",
        403 === $status && 'auth.tls_required' === ($answer['code'] ?? ''));
    $t->check("$method behind a trusted proxy that ended the TLS is served",
        in_array($request($method, $suffix, $api, ['HTTPS' => '', 'HTTP_X_FORWARDED_PROTO' => 'https'])[0], [200, 201], true));
    $pair = wsafeRequest(__FILE__, $db, $method, '/fog/api/v1/snapintransfer' . $suffix, '', ['HTTPS' => 'on', 'SNAP_PERMS' => '*']);
    $t->check("$method with a token pair instead of a Bearer token is refused",
        401 === $pair['status'] && 'auth.bearer_required' === (json_decode($pair['body'], true)['code'] ?? ''));
}
$pdo->exec("DELETE FROM globalSettings WHERE settingKey IN ('FOG_API_ALLOW_HTTP','FOG_API_TRUSTED_PROXIES')");

// More shared snapins. 10 has no storage group. 11 has only the arguments of
// its Run With program, and 12 has none.
$pdo->prepare("INSERT INTO snapins (sID,sName,sFilePath,sArgs,sRunWithArgs,sReplicate,sHash,sSize,sAllowRemotePull) VALUES
    (10,'No node','a.bin','','',1,:h1,7,1),(11,'Run with','b.bin','','ONLY_PACK_ARGUMENT',1,:h2,7,1),
    (12,'Plain','c.bin','','',1,:h3,7,1)")->execute([':h1' => $sha, ':h2' => $sha, ':h3' => $sha]);
$pdo->exec('INSERT INTO snapinGroupAssoc (sgaSnapinID,sgaStorageGroupID,sgaPrimary) VALUES (11,9,1),(12,9,1)');
$rows = array_column($request('GET', '', $api)[1]['data'] ?? [], null, 'id');
$t->check('transferable is false only for the snapin that no node serves',
    [1 => true, 10 => false, 11 => true, 12 => true] === array_column($rows, 'transferable', 'id'));
$t->check('hasArguments counts the Run With arguments, and sends none',
    true === ($rows[11]['hasArguments'] ?? null) && false === ($rows[12]['hasArguments'] ?? null)
    && false === strpos($request('GET', '', $api)[2], 'ONLY_PACK_ARGUMENT'));
foreach (['storagenode', 'storagegroup'] as $class) {
    $t->check("a $class out of the scope makes the snapin not transferable",
        [false] === array_values(array_unique(array_column(
            $request('GET', '', $api, ['SNAPIN_SCOPE_DENY' => $class])[1]['data'] ?? [],
            'transferable'
        ))));
    $t->check("a $class out of the scope gives no grant", 409 === $request('POST', '/1', $api, ['SNAPIN_SCOPE_DENY' => $class])[0]);
}
[$status, $answer] = $request('POST', '/10', $api);
$t->check('a grant that no node can serve is 409 snapintransfer.no_serving_node',
    409 === $status && 'snapintransfer.no_serving_node' === ($answer['code'] ?? ''));

// An nginx that has no $is_args$args sends no QUERY_STRING (RouteRequest::queryParam()).
foreach (['with' => [], 'without' => ['QUERY_STRING' => '']] as $what => $env) {
    $seen = [];
    $after = '';
    $pages = 0;
    do {
        $page = $request('GET', '?limit=2' . $after, $api, $env)[1];
        $seen = array_merge($seen, array_column($page['data'] ?? [], 'id'));
        $after = '&after=' . ($page['next'] ?? '');
    } while (null !== ($page['next'] ?? null) && ++$pages < 5);
    $t->check("paging ends and lists each snapin once $what a QUERY_STRING: " . json_encode($seen), [1, 10, 11, 12] === $seen);
    foreach (['after=0', 'after=-1', 'after=abc', 'after=1.5', 'after=', 'after=2147483648', 'after[]=1', 'limit=0', 'limit=101', 'limit=1e1'] as $bad) {
        [$status, $answer] = $request('GET', '?' . $bad, $api, $env);
        $t->check("$bad is refused $what a QUERY_STRING", 400 === $status && 'request.invalid' === ($answer['code'] ?? ''));
    }
}

[$status, $grant, $body, $headers] = $request('POST', '/1', $api);
$t->check('a grant contains only the snapin summary and native HTTPS credentials: ' . preg_replace('/fogsnapin_[a-f0-9]+/', '[token]', $body),
    201 === $status && $summary === ($grant['snapin'] ?? null)
    && array_keys($grant) === ['snapin', 'url', 'pin', 'token', 'expires']
    && (bool)preg_match('~^https://[^/]+/fog/service/content.php\?kind=peer-snapin$~', $grant['url']));
$t->check('the grant is not stored by a cache', 'no-store' === ($headers['cache-control'] ?? ''));
$token = $grant['token'] ?? str_repeat('0', 64);
$perms = static function (array $names): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $names]);
};
$perms(['snapintransfer.pull']);
$allowed = static function (int $node = 9) use ($token): ?array {
    return NodeReportOps::run(['op' => 'snapinTransferCheck', 'token' => $token], [$node])['grant'] ?? null;
};
$checked = (array)$allowed();
$slot = (string)($checked['slot'] ?? '');
unset($checked['slot']);
$t->check('the signed node operation accepts only the granted node', ['node' => 9, 'file' => 'sample.bin', 'sha512' => $sha, 'size' => 7] === $checked
    && 1 === preg_match('/\A[0-9a-f]{32}\z/', $slot) && null === $allowed(10));

// Each change revokes a grant that is already out, and its undo gives it back.
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$sql = static function (string $statement) use ($pdo): callable {
    return static function () use ($pdo, $statement): void {
        $pdo->exec($statement);
    };
};
$deny = static function (string $node): callable {
    return static function () use ($node): void {
        snapinTransferDeny($node);
    };
};
$allow = static function () use ($hooks): void {
    FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
};
foreach ([
    'sharing is turned off' => [$sql('UPDATE snapins SET sAllowRemotePull=0 WHERE sID=1'), $sql('UPDATE snapins SET sAllowRemotePull=1 WHERE sID=1')],
    'the recorded hash changes' => [$sql("UPDATE snapins SET sHash=REPEAT('f',128) WHERE sID=1"), $sql("UPDATE snapins SET sHash='$sha' WHERE sID=1")],
    'the recorded size changes' => [$sql('UPDATE snapins SET sSize=8 WHERE sID=1'), $sql('UPDATE snapins SET sSize=7 WHERE sID=1')],
    'the API token is turned off' => [$sql("UPDATE apiTokens SET atEnabled=0 WHERE atID=$apiID"), $sql("UPDATE apiTokens SET atEnabled=1 WHERE atID=$apiID")],
    'the API token loses the scope' => [
        $sql("UPDATE apiTokens SET atScopes='[\"snapin.view\"]' WHERE atID=$apiID"),
        $sql("UPDATE apiTokens SET atScopes='[\"snapintransfer.pull\"]' WHERE atID=$apiID")
    ],
    'the API token has only * and not the name' => [
        $sql("UPDATE apiTokens SET atScopes='[\"*\"]' WHERE atID=$apiID"),
        $sql("UPDATE apiTokens SET atScopes='[\"snapintransfer.pull\"]' WHERE atID=$apiID")
    ],
    'the owner loses the permission' => [
        static function () use ($perms): void {
            $perms(['snapin.view']);
        },
        static function () use ($perms): void {
            $perms(['snapintransfer.pull']);
        }
    ],
    'the owner is disabled' => [$sql('UPDATE users SET uDisabled=1 WHERE uId=1'), $sql('UPDATE users SET uDisabled=0 WHERE uId=1')],
    'the owner is deleted' => [$sql('UPDATE users SET uId=901 WHERE uId=1'), $sql('UPDATE users SET uId=1 WHERE uId=901')],
    'the snapin leaves the owner\'s site' => [$deny('snapin'), $allow],
    'the storage node leaves the owner\'s site' => [$deny('storagenode'), $allow],
    'the node is disabled' => [$sql('UPDATE nfsGroupMembers SET ngmIsEnabled=0 WHERE ngmID=9'), $sql('UPDATE nfsGroupMembers SET ngmIsEnabled=1 WHERE ngmID=9')],
    'the node stops serving HTTPS' => [$sql('UPDATE nfsGroupMembers SET ngmServeHttps=0 WHERE ngmID=9'), $sql('UPDATE nfsGroupMembers SET ngmServeHttps=1 WHERE ngmID=9')],
    'the node is no longer the master' => [$sql('UPDATE nfsGroupMembers SET ngmIsMasterNode=0 WHERE ngmID=9'), $sql('UPDATE nfsGroupMembers SET ngmIsMasterNode=1 WHERE ngmID=9')],
    'the grant expires' => [
        $sql("UPDATE snapinTransfers SET sptExpires='2001-01-01 00:00:00'"),
        $sql("UPDATE snapinTransfers SET sptExpires='2099-01-01 00:00:00'")
    ],
] as $what => [$change, $undo]) {
    $change();
    $t->check("the grant ends when $what", null === $allowed());
    $undo();
    $t->check("the undo of that gives the grant back ($what)", null !== $allowed());
}

// The check has no request user. The bound token scope is what keeps the site
// boundary for an owner with the permission *.
$perms(['*']);
$t->check('an owner with * keeps the grant', null !== $allowed());
foreach (['snapin', 'storagenode'] as $node) {
    snapinTransferDeny($node);
    $t->check("the grant of an owner with * ends when the $node leaves the owner's site", null === $allowed());
    $allow();
}
$perms(['snapintransfer.pull']);

// From the grant to the bytes: the real check, on a file of this machine.
$folder = (string)tempnam(sys_get_temp_dir(), 'snapin-e2e-');
unlink($folder);
mkdir($folder, 0700);
register_shutdown_function(static function () use ($folder): void {
    @unlink($folder . '/sample.bin');
    @rmdir($folder);
});
file_put_contents($folder . '/sample.bin', 'fixture');
$pdo->prepare("UPDATE nfsGroupMembers SET ngmHostname='127.0.0.1', ngmSnapinPath=? WHERE ngmID=9")->execute([$folder]);
$_SERVER['HTTPS'] = 'on';
$bytes = null;
$download = static function () use ($token, &$bytes): int {
    $bytes = null;
    return ContentEndpoint::handle($token, ['kind' => 'peer-snapin'], [
        'method' => static function (): string {
            return 'GET';
        },
        'sendSnapin' => static function ($file) use (&$bytes): bool {
            $bytes = stream_get_contents($file);
            fclose($file);
            return true;
        },
    ])['status'];
};
$t->check('a granted download gets the bytes', 200 === $download() && 'fixture' === $bytes);
$t->check('and a second one after it, so the first gave its lock back', 200 === $download());
$pdo->exec('UPDATE snapins SET sAllowRemotePull=0 WHERE sID=1');
$t->check('sharing turned off after the grant: no bytes', 401 === $download() && null === $bytes);
$pdo->exec('UPDATE snapins SET sAllowRemotePull=1 WHERE sID=1');
file_put_contents($folder . '/sample.bin', 'FIXTURE');
$t->check('the file changed after the grant: no bytes', 409 === $download() && null === $bytes);
$pdo->prepare('UPDATE snapins SET sHash=? WHERE sID=1')->execute([hash('sha512', 'FIXTURE')]);
$t->check('the new file was hashed after the grant: no bytes', 401 === $download() && null === $bytes);
$pdo->prepare('UPDATE snapins SET sHash=? WHERE sID=1')->execute([$sha]);
file_put_contents($folder . '/sample.bin', 'fixture');

// The download limits. A lock belongs to a connection, so each download here
// has its own, as each request does.
// Lock names are server-wide, so the names are random: a run beside this one
// must not hold them.
$one = ['slot' => $slot];
$other = ['slot' => bin2hex(random_bytes(16))];
$tokens = [];
foreach (['a', 'b', 'c'] as $letter) {
    $tokens[$letter] = SnapinTransfer::PREFIX . bin2hex(random_bytes(32));
}
// A PDODB clears the shared link when it goes, so the old ones stay.
$bound = [];
$connect = static function () use ($db, &$bound): void {
    $bound[] = FogTestHarness::getStatic('FOGBase', 'DB');
    apiRouteBindRealDb($db);
};
$take = static function (string $name, array $grant) use ($connect, $tokens): ?callable {
    $connect();
    return SnapinTransfer::slot($tokens[$name], $grant);
};
$first = $take('a', $one);
$t->check('the first download of a grant starts', null !== $first);
$t->check('a second one of the same grant waits', null === $take('a', $one));
$second = $take('b', $one);
$t->check('a second grant of the API token starts', null !== $second);
$t->check('a third one of the same API token waits', null === $take('c', $one));
$foreign = $take('c', $other);
$t->check('another API token is not held up, and the refused one kept no lock', null !== $foreign);
if (null !== $foreign) {
    $foreign();
}
if (null !== $first) {
    $first();
}
$t->check('a download that ends makes room', null !== $take('c', $one));
$t->check('a grant without the name of its API token does not start', null === $take('c', []));
$held = $pdo->prepare('SELECT GET_LOCK(?,0)');
$held->execute(['fog_snapin_pull_' . md5($token)]);
$held->closeCursor();
$connect();
$t->check('a download over the limit answers 429 and sends nothing', 429 === $download() && null === $bytes);
$pdo->query('SELECT RELEASE_ALL_LOCKS()')->fetchAll();

// Sharing needs snapin.edit in the model too, for a caller that is no route.
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$shared = static function (string $name) use ($pdo): int {
    return (int)$pdo->query('SELECT sAllowRemotePull FROM snapins WHERE sName=' . $pdo->quote($name))->fetchColumn();
};
$share = static function (int $value): int {
    try {
        (new Snapin(3))->set('allowRemotePull', $value)->save();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$perms(['snapin.create', 'snapin.view']);
$t->check('a user without snapin.edit cannot share a snapin', 403 === $share(1) && 0 === $shared('Private'));
$perms(['snapin.edit']);
$t->check('a user with snapin.edit can', 0 === $share(1) && 1 === $shared('Private'));
$perms(['snapin.create', 'snapin.view']);
$t->check('and only that user can stop it', 403 === $share(0) && 1 === $shared('Private'));
$perms(['*']);
foreach (['one' => 1, 'part' => '0.6'] as $name => $value) {
    (new Snapin())->set('name', 'new-' . $name)->set('file', $name . '.bin')->set('allowRemotePull', $value)->save();
    $t->check("a new snapin is saved not shared ($name)",
        1 === (int)$pdo->query("SELECT COUNT(*) FROM snapins WHERE sName='new-$name'")->fetchColumn() && 0 === $shared('new-' . $name));
}
// The API says so, and does not drop the field in silence.
$full = ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
// v2 takes only a boolean, and answers any other type with its own 422.
$on = [1, '1', true, 'yes', 0.6, [1]];
foreach (['/fog/snapin/create' => [$on, 0], '/fog/api/v1/snapin/create' => [$on, 0], '/fog/api/v2/snapins' => [[true], false]] as $uri => [$values, $off]) {
    $i = md5($uri);
    foreach ($values as $value) {
        $reply = wsafeRequest(__FILE__, $db, 'POST', $uri, (string)json_encode(['name' => "api-$i", 'file' => 'd.bin', 'allowRemotePull' => $value]), $full, false);
        $answer = json_decode($reply['body'], true);
        $t->check("POST $uri with allowRemotePull " . json_encode($value) . ' is a 400 that names the edit (' . $reply['status'] . ')',
            400 === $reply['status'] && false !== strpos($reply['body'], 'in an edit') && 'request.invalid' === ($answer['code'] ?? 'request.invalid')
            && 0 === (int)$pdo->query("SELECT COUNT(*) FROM snapins WHERE sName='api-$i'")->fetchColumn());
    }
    $reply = wsafeRequest(__FILE__, $db, 'POST', $uri, (string)json_encode(['name' => "api-$i", 'file' => 'd.bin', 'allowRemotePull' => $off]), $full, false);
    $t->check("POST $uri with allowRemotePull off creates it (" . $reply['status'] . ' ' . substr($reply['body'], 0, 300) . ')',
        in_array($reply['status'], [200, 201], true) && 1 === (int)$pdo->query("SELECT COUNT(*) FROM snapins WHERE sName='api-$i'")->fetchColumn());
}

// An import makes the snapin, not shared, and says so for a row that asks.
$import = static function (string $kind, array $row, bool $json): string {
    if ($json) {
        $text = (string)json_encode([$row]);
    } else {
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, array_keys($row), ',', '"', '');
        fputcsv($fh, array_values($row), ',', '"', '');
        rewind($fh);
        $text = (string)stream_get_contents($fh);
    }
    return (string)json_encode(\FOG\Router\Route::importExportPage($kind, 'import')->importText($text, $json));
};
foreach (['CSV' => false, 'JSON' => true] as $what => $json) {
    foreach (['1' => true, 'yes' => true, '0' => false, '' => false] as $value => $asks) {
        $name = 'import-' . $what . '-' . $value;
        $body = $import('snapin', ['name' => $name, 'file' => $name . '.bin', 'allowRemotePull' => (string)$value], $json);
        $t->check(
            "$what import with allowRemotePull '$value': the row is there, not shared, and " . ($asks ? 'a' : 'no') . " warning says so: $body",
            1 === (int)$pdo->query('SELECT COUNT(*) FROM snapins WHERE sName=' . $pdo->quote($name))->fetchColumn()
            && 0 === $shared($name)
            && $asks === (false !== strpos($body, 'Row #') && false !== strpos($body, 'The snapin is not shared with other FOG servers.'))
        );
    }
}

$pdo->exec("DELETE FROM apiTokens WHERE atID=$apiID");
$t->check('a deleted API token takes its grants with it', 0 === (int)$pdo->query('SELECT COUNT(*) FROM snapinTransfers')->fetchColumn());
$t->finish();
