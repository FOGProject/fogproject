<?php
/**
 * Isolated web endpoint for exercising the real HostManagement AD renderer
 * and POST handler with a scratch MariaDB only. Never use against production.
 */

use FOG\Auth\CSRF;
use FOG\Base\HookManager;
use FOG\Items\Host;
use FOG\Items\User;
use FOG\Pages\HostManagement;

error_reporting(E_ALL & ~E_DEPRECATED);
require_once dirname(__DIR__, 2) . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('directory-operation-ui');
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$fake = FogTestHarness::fakeDb();
// The scratch database tests/host-ad-ui-save.test.php built; FOG_TEST_DSN is
// inherited from it, as is FOG_DIRECTORY_TEST_DB (the per-run name, #2532).
require_once dirname(__DIR__) . '/lib/directory-db-connect.php';
$dsn = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
$pdo = new \PDO(
    rtrim($dsn, ';') . ';dbname=' . directoryTestDatabase(),
    false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
if (isset($_GET['reset']) && '1' === (string)$_GET['reset']) {
    $pdo->exec('UPDATE hostDirectory SET hdRejoinConfig=NULL,hdRejoinState=NULL WHERE hdHostID=701');
}
$fake->pdo = $pdo;
$user = (new User())->set('id', 1)->set('name', 'ui-scratch-operator');
$GLOBALS['currentUser'] = $user;
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
$knownEvents = new \ReflectionProperty(HookManager::class, 'knownEvents');
$knownEvents->setAccessible(true);
$knownEvents->setValue(null, ['HOST_EDIT_AD_FIELDS' => true]);

$host = (new Host())
    ->set('id', 701)
    ->set('name', 'UI-SCRATCH')
    ->set('useAD', 1)
    ->set('ADDomain', 'corp.example')
    ->set('ADOU', 'OU=Computers,DC=corp,DC=example')
    ->set('ADUser', 'join-user')
    ->set('ADPass', '')
    // A loaded host carries its stored key; the AD tab must not blank it (#2754).
    ->set('productKey', (string)$pdo->query('SELECT hostProductKey FROM hosts WHERE hostID=701')->fetchColumn());
$page = (new \ReflectionClass(HostManagement::class))->newInstanceWithoutConstructor();
foreach ([
    'obj' => $host,
    'childClass' => 'Host'
] as $property => $value) {
    $reflection = new \ReflectionProperty(FOG\Base\FOGPage::class, $property);
    $reflection->setAccessible(true);
    $reflection->setValue($page, $value);
}
$GLOBALS['node'] = 'host';

if ('POST' === strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET')) {
    header('Content-Type: text/html; charset=UTF-8');
    $handler = new \ReflectionMethod(HostManagement::class, 'hostADPost');
    try {
        $handler->invoke($page);
    } catch (\Throwable $e) {
        // handleEditPost() would answer the page's JSON error; this fixture
        // prints the refusal so the test reads it whatever php.ini says.
        echo '<p id="refused">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
    }
    // What the page's save() would persist for the key after the AD tab ran.
    echo '<p id="product-key">' . htmlspecialchars((string)$host->get('productKey'), ENT_QUOTES, 'UTF-8') . '</p>';
    $saved = FOG\Agent\DirectoryRejoin::settings($host);
    echo '<p id="saved-config">' . htmlspecialchars(
        json_encode($saved['config'], JSON_UNESCAPED_UNICODE),
        ENT_QUOTES,
        'UTF-8'
    ) . '</p>';
}

$render = new \ReflectionMethod(HostManagement::class, 'hostAD');
$render->setAccessible(true);
ob_start();
$render->invoke($page);
$form = ob_get_clean();
$form = preg_replace_callback(
    '/(<form\b[^>]*\baction=")[^"]*(")/i',
    static function ($matches) {
        return $matches[1] . '/tests/fixtures/directory-operation-ui.php'
            . $matches[2];
    },
    $form,
    1
);
$csrf = htmlspecialchars(CSRF::token(), ENT_QUOTES, 'UTF-8');
$form = str_replace('</form>', '<input type="hidden" name="_csrf" value="'
    . $csrf . '"></form>', $form);
if (!headers_sent()) { header('Content-Type: text/html; charset=UTF-8'); }
$workspace = dirname(__DIR__, 2);
$css = [];
foreach (['bootstrap5.min.css', 'adminlte4.min.css', 'fog-default-ui.min.css'] as $file) {
    $path = realpath($workspace . '/packages/web/management/css/' . $file);
    if (false === $path || 0 !== strpos($path, $workspace . DIRECTORY_SEPARATOR)) {
        http_response_code(500);
        exit('workspace stylesheet missing');
    }
    $css[] = '<link rel="stylesheet" href="/packages/web/management/css/'
        . rawurlencode($file) . '">';
}
echo '<!doctype html><html lang="en"><head><meta charset="UTF-8">'
    . '<meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>Host AD UI scratch</title>' . implode('', $css)
    . '</head><body class="p-4"><main class="container-fluid">'
    . '<h1>Host AD UI scratch</h1>' . $form . '</main>'
    . '<script src="/packages/web/management/js/jquery.min.js"></script>'
    . '<script>window.Common=window.Common||{};Common.iCheck=function(match){'
    . 'match=match||"input";$(match).filter(":checkbox, :radio")'
    . '.addClass("form-check-input");};'
    . '$(function(){Common.iCheck("#active-directory-form input");});</script>'
    . '</body></html>';
