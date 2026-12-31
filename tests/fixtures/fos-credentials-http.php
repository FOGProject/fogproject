<?php

// Router for fos-credentials-http-db.test.php. A scratch base.inc.php binds
// the normal service entry points to the fixture database via this bootstrap.
require_once __DIR__ . '/../lib/api-write-safety-db.php';
require_once __DIR__ . '/../lib/directory-db-connect.php';

function fosCredentialsHttpBoot(): void
{
    $database = (string)getenv('FOG_CREDENTIALS_HTTP_DB');
    if (!preg_match('/^fog_wsafe_[0-9]+$/D', $database)) {
        throw new \RuntimeException('Expected a per-run write-safety database');
    }
    FogTestHarness::boot('fos-credentials-http');
    define('FOG_VERSION', '1.6.0-snapshot');
    define('FOG_CHANNEL', 'snapshot');
    putenv('FOG_DIRECTORY_TEST_DB=' . $database);
    $pdo = wsafePdo($database);
    $pdo->exec("SET SESSION sql_mode = ''");
    directoryTestBindPdodb($pdo);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
    $_SESSION = [];
    // Load the real initializer; other test fixtures declare stubs for it.
    (new \ReflectionMethod(Initiator::class, 'sanitizeItems'))->invoke(null);
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$services = [
    '/checkcredentials.php' => 'checkcredentials.php',
    '/auto.register.php' => 'auto.register.php',
    '/replacehost.php' => 'replacehost.php'
];
if (!is_string($path) || !isset($services[$path])) {
    http_response_code(404);
    return;
}
chdir(sys_get_temp_dir() . '/service');
require dirname(__DIR__, 2) . '/packages/web/service/' . $services[$path];
