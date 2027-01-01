<?php
/** Submit the Remote Snapin Pick form through CGI and the web page dispatcher. */

use FOG\Items\User;
use FOG\Service\ImagePull;
use FOG\Service\RemotePull;
use FOG\Util\RemoteSecret;

require_once __DIR__ . '/lib/web-page-form-cgi.php';
require_once __DIR__ . '/lib/edit-field-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}

$catalogItem = [
    'id' => 17,
    // FOG trims each posted value, so this last space is lost there (#4397).
    'name' => 'Source snapin ',
    'size' => 10,
    'sha512' => hash('sha512', 'test bytes'),
    'hasArguments' => true,
];
$pin = base64_encode(hash('sha256', 'fixture public key', true));

if (PHP_SAPI === 'cgi-fcgi') {
    $database = (string)getenv('SNAPIN_FORM_DB');
    if (!preg_match('/^fog_editfield_snapinform_[0-9]+$/D', $database)) {
        throw new \RuntimeException('Expected the parent snapin-form fixture database');
    }
    define('FOG_PKI_DIR', (string)getenv('SNAPIN_FORM_ROOT'));
    FogTestHarness::boot('snapin-form-child');
    efdBind(efdConnect($database), $database);
    FogTestHarness::setStatic('FOGBase', 'ips', ['192.0.2.9']);
    RemotePull::$resolver = static fn (): array => ['192.0.2.4'];
    ImagePull::$fetcher = static function ($url, $options, $receive) use ($catalogItem, $pin): array {
        if ($url !== 'https://source.example.test/fog/api/v1/snapintransfer/17') {
            return ['status' => 404, 'error' => 'unexpected fixture URL'];
        }
        $grant = [
            'snapin' => $catalogItem,
            'url' => 'https://storage.example.test/fog/service/content.php?kind=peer-snapin',
            'pin' => $pin,
            'token' => 'fogsnapin_' . str_repeat('a', 64),
        ];
        return ['status' => 201, 'error' => $receive(json_encode($grant), 201) ? '' : 'aborted'];
    };
    webPageFormDispatch(new User(1), ['remoteserver.view', 'remoteserver.edit', 'snapin.create', 'storagenode.view']);
    exit;
}

if (problemCgiBinary() === '') {
    FogTestHarness::failIfCiLacksCgi('remote snapin pick form');
    echo "SKIP: php-cgi not available\n";
    exit(0);
}

$root = tempnam(sys_get_temp_dir(), 'snapin-form-') . '.d';
unlink(substr($root, 0, -2));
mkdir($root . '/secrets', 0700, true);
mkdir($root . '/snapins', 0700);
define('FOG_PKI_DIR', $root);
file_put_contents($root . '/secrets/remote.key', str_repeat('0123456789abcdef', 4));
register_shutdown_function(static function () use ($root): void {
    unlink($root . '/secrets/remote.key');
    rmdir($root . '/secrets');
    rmdir($root . '/snapins');
    rmdir($root);
});

$pdo = efdBoot('snapinform');
$pdo->prepare("INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher)
    VALUES (1,'Source','https://source.example.test/fog',?,?)")
    ->execute([$pin, RemoteSecret::encrypt('test-pairing')]);
$pdo->exec("INSERT INTO nfsGroups (ngID,ngName) VALUES (9,'Fixture storage')");
$pdo->prepare("INSERT INTO nfsGroupMembers
    (ngmID,ngmGroupID,ngmMemberName,ngmIsMasterNode,ngmHostname,ngmIsEnabled,
        ngmRootPath,ngmFTPPath,ngmUser,ngmPass,ngmSnapinPath)
    VALUES (9,9,'Fixture master',1,'192.0.2.9',1,'/images','/images','fixture','fixture',?)")
    ->execute([$root . '/snapins']);

$form = [
    'id' => '1', 'source' => '17', 'sourceName' => $catalogItem['name'],
    'sourceHash' => $catalogItem['sha512'], 'name' => 'Local snapin',
    'file' => 'fixture.bin', 'group' => '9', 'type' => '0',
    'run' => 'fixture-program', 'noArgs' => '1',
];
$env = [
    'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
    'FOG_TEST_USER' => getenv('FOG_TEST_USER') === false ? 'root' : (string)getenv('FOG_TEST_USER'),
    'FOG_TEST_PASS' => (string)getenv('FOG_TEST_PASS'),
    'SNAPIN_FORM_DB' => (string)$pdo->query('SELECT DATABASE()')->fetchColumn(),
    'SNAPIN_FORM_ROOT' => $root,
];
$reply = webPageFormPost(__FILE__, ['node' => 'remoteserver', 'sub' => 'pickSnapin'], $form, $env);

$body = json_decode($reply['body'], true);
if ($reply['status'] >= 400) {
    fwrite(STDERR, $reply['body'] . "\n" . $reply['log'] . "\n");
}
$checks = new FogChecks();
$checks->check('the form POST returns HTTP 202 and the JSON queue result (HTTP ' . $reply['status'] . ')', $reply['status'] === 202
    && strpos($reply['headers']['content-type'] ?? '', 'application/json') === 0
    && ($body['state'] ?? '') === 'queued' && ($body['id'] ?? 0) > 0);
$jobs = $pdo->query('SELECT rspID,rspServerID,rspSourceID,rspUserID,rspGroupID,rspState FROM remoteSnapins')->fetchAll(\PDO::FETCH_ASSOC);
$checks->check('the JSON result identifies the only queued job for this pick', count($jobs) === 1
    && (int)$jobs[0]['rspID'] === ($body['id'] ?? 0)
    && (int)$jobs[0]['rspServerID'] === 1 && (int)$jobs[0]['rspSourceID'] === 17
    && (int)$jobs[0]['rspUserID'] === 1 && (int)$jobs[0]['rspGroupID'] === 9
    && $jobs[0]['rspState'] === 'queued');

// A database error keeps its type, so that sendFail() logs it (#4397).
$pdo->exec('DROP TABLE remoteSnapins');
$reply = webPageFormPost(__FILE__, ['node' => 'remoteserver', 'sub' => 'pickSnapin'], $form, $env);
$checks->check('a database error answers with the text that names the fault log: ' . $reply['body'], 500 === $reply['status']
    && 'The database reported an error. The fault log has the details.' === (json_decode($reply['body'], true)['error'] ?? ''));
// The answer has a reference, and the server log has the cause under it (#4630).
$sent = (array)json_decode($reply['body'], true);
$id = preg_match('/^urn:fog:request:([0-9a-f]{32})$/D', (string)($sent['instance'] ?? ''), $match) ? $match[1] : 'no reference';
$checks->check('the answer has the code and a reference, and nothing of the driver: ' . $reply['body'], 'server.internal' === ($sent['code'] ?? '')
    && 'no reference' !== $id && 0 === preg_match('/SQLSTATE|remoteSnapins|INSERT|SELECT/', $reply['body']));
$checks->check("the reference $id finds the cause: " . $reply['log'], 1 === preg_match(
    "/FOG API $id\\b.* sendFail: .*remoteSnapins/",
    $reply['log']
));
$checks->finish();
