<?php
/**
 * The BIOS password is write-only, local and bound to a registered host.
 * The fixture generates its own key and password.
 *
 * PHP version 7.4+
 */

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\SchemaReconciler;
use FOG\Items\Host;
use FOG\Items\User;
use FOG\Pages\HostManagement;
use FOG\Router\RouteRequest;
use FOG\Router\V2Routes;
use FOG\Router\V2Service;
use FOG\Service\NodeWrites;
use FOG\Util\BiosCredential;
use FOG\Util\StoredSecret;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP BIOS credential DB: FOG_TEST_DSN not set\n";
    exit(0);
}

$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-bios-credential-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/stored.key';
mkdir($keyDir, 0700, true);
register_shutdown_function(static function () use ($keyFile, $keyDir, $keyRoot) {
    @unlink($keyFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
});

require __DIR__ . '/lib/node-report-rig.php';
$pdo = nodeReportRigOpen('bioscredential');
$t = new FogChecks();
$t->check('host deletion constraint installs', true === SchemaReconciler::applyConstraints(47));
$pdo->exec("INSERT INTO hosts (hostName, hostPending, hostMaintenanceOnly) "
    . "VALUES ('eligible', 0, 0), ('pending', 1, 0), ('maintenance', 0, 1), ('other-site', 0, 0)");
$pdo->exec("INSERT INTO users (uId, uName, uPass) VALUES (10, 'manager', 'x'), (11, 'user', 'x'), (12, 'editor', 'x')");
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (10, 'manager'), (11, 'use only'), (12, 'edit only')");
$pdo->exec("INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (10, 10), (11, 11), (12, 12)");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES "
    . "(10, 'host.edit'), (10, 'bioscredential.manage'), (11, 'host.edit'), "
    . "(11, 'bioscredential.use'), (12, 'bioscredential.manage')");
$pdo->exec("INSERT INTO sites (siteID, siteName) VALUES (10, 'first'), (11, 'second')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (10, 10), (10, 11), (10, 12)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (10, 1), (10, 2), (10, 3), (11, 4)');
SiteScope::forgetCaches();
$actor = static function (int $id): void {
    FogTestHarness::setStatic(FOGBase::class, 'FOGUser', new User($id));
};
$refuses = static function (int $code, callable $work): bool {
    try {
        $work();
    } catch (\Exception $e) {
        return $e->getCode() === $code;
    }
    return false;
};
$resetKey = static function (string $canary = ''): void {
    FogTestHarness::setStatic(StoredSecret::class, 'usable', false);
    FogTestHarness::setStatic(StoredSecret::class, 'opened', []);
    StoredSecret::useCanary($canary);
};
$host = new Host(1);
$actor(10);
$plain = 'synthetic-' . bin2hex(random_bytes(12)) . ' ';
$replacement = 'synthetic-' . bin2hex(random_bytes(12));
$stored = static function () use ($pdo): string {
    return (string)$pdo->query('SELECT hbcSealed FROM hostBiosCredentials WHERE hbcHostID = 1')->fetchColumn();
};

$_SERVER['HTTPS'] = 'off';
$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
$t->check('HTTP and untrusted forwarded HTTPS cannot save', $refuses(403, static function () use ($host, $plain) {
    BiosCredential::set($host, $plain);
}));
$_SERVER['HTTPS'] = 'on';
$t->check('missing key prevents saving plaintext', $refuses(503, static function () use ($host, $plain) {
    BiosCredential::set($host, $plain);
}) && '' === $stored());

$key = bin2hex(random_bytes(32)) . "\n";
file_put_contents($keyFile, $key);
$resetKey();
$canary = (string)StoredSecret::sealRequired(StoredSecret::CANARY_PLAIN);
$resetKey($canary);
$t->check('write has separate permission and sealed storage', !Authorization::can(BiosCredential::USE)
    && BiosCredential::set($host, $plain) && BiosCredential::configured($host));
$crypted = $stored();
$t->check('stored row opens to verbatim input but contains no encoded password', StoredSecret::isSealed($crypted)
    && $plain === StoredSecret::open($crypted)
    && false === strpos($crypted, $plain)
    && false === strpos($crypted, base64_encode($plain)));
$t->check('host in another site is outside the credential permission', $refuses(403, static function () use ($plain) {
    BiosCredential::set(new Host(4), $plain);
}));
NodeWrites::useForTest(null, true);
try {
    $t->check('HTTPS storage nodes cannot manage, check presence or change a BIOS credential', !BiosCredential::secureRequest()
        && !BiosCredential::canManage($host) && $refuses(403, static function () use ($host) {
            BiosCredential::configured($host);
        }) && $refuses(403, static function () use ($host) {
            BiosCredential::set($host, null);
        }) && $stored() === $crypted);
} finally {
    NodeWrites::useForTest();
}

$pageClass = new \ReflectionClass(HostManagement::class);
$page = $pageClass->newInstanceWithoutConstructor();
$object = $pageClass->getProperty('obj');
$render = $pageClass->getMethod('_biosCredentials');
if (PHP_VERSION_ID < 80100) {
    $object->setAccessible(true);
    $render->setAccessible(true);
}
$object->setValue($page, $host);
$node = 'host';
ob_start();
$render->invoke($page);
$html = (string)ob_get_clean();
$t->check('HTTPS form renders a blank write-only input with presence status', strpos($html, 'type="password"') !== false
    && strpos($html, 'password is stored') !== false
    && strpos($html, 'name="_csrf"') !== false
    && false === strpos($html, trim($plain)) && false === strpos($html, $crypted));
$_SERVER['HTTPS'] = 'off';
ob_start();
$render->invoke($page);
$html = (string)ob_get_clean();
$t->check('HTTP form shows a reason and offers no password input', strpos($html, 'requires HTTPS') !== false
    && false === strpos($html, 'type="password"'));
$_SERVER['HTTPS'] = 'on';

file_put_contents($keyFile, bin2hex(random_bytes(32)) . "\n");
$resetKey($canary);
$t->check('wrong key preserves the existing row', $refuses(503, static function () use ($host, $replacement) {
    BiosCredential::set($host, $replacement);
}) && $stored() === $crypted);
file_put_contents($keyFile, $key);
$resetKey($canary);

$actor(11);
$t->check('use permission does not allow admin reads or writes', Authorization::can(BiosCredential::USE)
    && $refuses(403, static function () use ($host) {
        BiosCredential::configured($host);
    })
    && $refuses(403, static function () use ($host) {
        BiosCredential::set($host, null);
    }));
$actor(12);
$t->check('manage permission also needs host edit', !BiosCredential::canManage($host));
$actor(10);
$t->check('pending and temporary hosts cannot have a credential', !BiosCredential::canManage(new Host(2))
    && !BiosCredential::canManage(new Host(3)));

FogTestHarness::setStatic(RouteRequest::class, '_body', json_encode(['password' => $replacement]));
$answer = V2Service::action('setBiosCredential', $host);
$t->check('V2 update replaces the value and returns no body', $answer === [204, null, ['Cache-Control: no-store']]
    && $crypted !== $stored() && $replacement === StoredSecret::open($stored()));
$routes = array_values(array_filter(V2Routes::all(), static function (array $route): bool {
    return strpos((string)$route['path'], 'bios-credential') !== false;
}));
$t->check('only a PUT route exists for the credential', count($routes) === 1 && 'PUT' === $routes[0]['method']);
$audit = json_encode($pdo->query("SELECT * FROM auditLog WHERE alType LIKE 'host.bioscredential.%'")->fetchAll(\PDO::FETCH_ASSOC));
$t->check('audit records the change without the password or stored value', substr_count((string)$audit, 'host.bioscredential.set') === 2
    && false === strpos((string)$audit, trim($plain))
    && false === strpos((string)$audit, $replacement)
    && false === strpos((string)$audit, $stored()));

FogTestHarness::setStatic(RouteRequest::class, '_body', '{"password":null}');
$t->check('explicit null removes a credential', 204 === V2Service::action('setBiosCredential', $host)[0]
    && !BiosCredential::configured($host));
$damaged = 'fogsec1:damaged-fixture';
$pdo->prepare('INSERT INTO hostBiosCredentials (hbcHostID, hbcSealed) VALUES (1, ?)')->execute([$damaged]);
$t->check('a damaged stored value exposes presence only and can be removed', BiosCredential::configured($host)
    && false === BiosCredential::set($host, null) && '' === $stored());
BiosCredential::set($host, $plain);
$pdo->exec('DELETE FROM hosts WHERE hostID = 1');
$t->check('deleting the host removes its sealed credential', '' === $stored());
$t->finish();
