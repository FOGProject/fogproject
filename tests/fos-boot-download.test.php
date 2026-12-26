<?php
/**
 * Incomplete kernel and initrd transfers cannot enter the install step.
 *
 * PHP version 7.4+
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

use FOG\Pages\KernelManagement;

FogTestHarness::boot('fos-boot-download');
FogTestHarness::fakeDb();

class FosDownloadReply extends \Error
{
}

class FosDownloadTestPage extends KernelManagement
{
    protected static function jsonSend($code, $body)
    {
        throw new FosDownloadReply((string)$body, $code);
    }
}

$page = (new \ReflectionClass(FosDownloadTestPage::class))->newInstanceWithoutConstructor();
$client = new class {
    public $body = '';
    public $http = 200;
    public $complete = true;

    public function process($url, $method, $data, $json, $auth, $callback, $file)
    {
        fwrite($file, $this->body);
        $callback($this->complete, $this->http);
        return [];
    }
};
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', $client);
// The fetch methods take only a POST with a CSRF token, from a user who may
// edit the settings (#3904).
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'fos-boot-download';
FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
FogTestHarness::setStatic('FOGBase', 'post', true);
FogTestHarness::setStatic('FOGBase', 'ajax', true);
$user = (new \FOG\Items\User())->set('id', 7)->set('name', 'probe');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [7 => ['settings.edit']]);
$t = new FogChecks();
$blob = str_repeat('x', 1049000);
foreach (['kernel' => 'kdl', 'initrd' => 'idl'] as $role => $flag) {
    $write = static function (string $step) use ($page, $role): int {
        $GLOBALS['filter_input_fixture'][INPUT_POST] = ['msg' => $step];
        try {
            $page->{$role . 'fetch'}();
        } catch (FosDownloadReply $e) {
            return (int)$e->getCode();
        }
        return 0;
    };
    $prefix = $role === 'kernel' ? 'MZ' : "\x1f\x8b";
    $cases = [
        ['interrupted after the size floor', 200, false, $prefix . $blob, 400],
        ['HTTP partial content', 206, true, $prefix . $blob, 400],
        ['HTTP failure', 404, true, $prefix . $blob, 400],
        ['below the size floor', 200, true, $prefix, 400],
        ['complete transfer', 200, true, $prefix . $blob, 200],
    ];
    if ($role === 'kernel') {
        $cases[] = ['complete response without the kernel header', 200, true, $blob, 400];
    }
    foreach ($cases as [$case, $client->http, $client->complete, $client->body, $expected]) {
        $file = FOG_CACHE_DIR . '/' . $role . '-' . bin2hex(random_bytes(6));
        $_SESSION = [
            \FOG\Auth\CSRF::SESSION_KEY => 'fos-boot-download',
            'allow_ajax_' . $flag => true,
            'dest-' . $role . '-file' => $role === 'kernel' ? 'bzImage' : 'init.xz',
            'tmp-' . $role . '-file' => $file,
            'dl-' . $role . '-file' => 'https://github.com/FOGProject/fos/releases/download/1.8.1/asset',
        ];
        $t->check("$role: $case", $write('dl') === $expected);
        $t->check(
            "$role: only a complete validated file reaches staging",
            is_file($file) === ($expected === 200) && !file_exists($file . '.part')
        );
        if ($expected === 400) {
            $t->check("$role: failed downloads cannot be installed", $write('tftp') === 400);
        }
    }
}
$t->finish();
