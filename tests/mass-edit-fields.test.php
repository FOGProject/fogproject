<?php
/**
 * The value controls of the host Mass Edit form (#3385).
 *
 * The REAL HostManagement::massEditFormPost() renders the form against a fake
 * database, with two boot files on disk and two fields that a plugin hook
 * adds. tests/lib/mass-edit-fields.js then loads it into jsdom with jQuery and
 * the real scripts, and drives it with real events. It skips when node or jsdom
 * is missing, and fails then when CI is set.
 *
 * Usage: php tests/mass-edit-fields.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

FogTestHarness::boot('mass-edit-fields');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'mass-edit')
    ->set('password', 'x');
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
define('FOG_VERSION', 'test');
define('FOG_BCACHE_VER', 'test');

/*
 * The child renders the form: massEditFormPost() answers and exits.
 */
if ('form' === ($argv[1] ?? '')) {
    // A boot directory with one kernel and one init, so both fields are
    // pickers. 'ARMd' at 0x38 is an arm64 kernel, 1f 8b a gzip init.
    $dir = sys_get_temp_dir() . '/fog-mass-edit-fields-' . getmypid();
    mkdir($dir);
    file_put_contents("$dir/Image", str_repeat("\0", 0x38) . 'ARMd' . str_repeat("\0", 64));
    file_put_contents("$dir/init.xz", "\x1f\x8b" . str_repeat("\0", 64));
    register_shutdown_function(function () use ($dir) {
        unlink("$dir/Image");
        unlink("$dir/init.xz");
        rmdir($dir);
        FogTestHarness::markVerdict();
    });
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [
        'FOG_TFTP_PXE_KERNEL_DIR' => ['value' => $dir, 'ts' => time()]
    ]);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    // What a plugin adds: one select, and one value made of two parts.
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'HOST_MASSEDIT_FIELDS',
        function ($arguments) {
            $arguments['fields']['location'] = [
                'label' => 'Host Location',
                'input' => '<select class="form-control" name="value[location]"'
                    . ' id="massedit-location"><option value="">-</option>'
                    . '<option value="4">lab</option></select>'
            ];
            $arguments['fields']['window'] = [
                'label' => 'Window',
                'input' => '<input type="text" name="value[window][from]" id="window-from">'
                    . '<input type="text" name="value[window][to]" id="window-to">'
            ];
        }
    );
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'massEditForm';
    $GLOBALS['filter_input_fixture'][INPUT_POST] = ['hosts' => ['12', '13']];
    (new \FOG\Pages\HostManagement())->massEditFormPost();
    exit;
}

$t = new FogChecks();
$out = (string)shell_exec(
    escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' form 2>/dev/null'
);
$answer = json_decode($out, true);
$t->check(
    'massEditFormPost() renders the form: '
    . (isset($answer['msg']) ? 'ok' : substr($out, 0, 400)),
    isset($answer['msg'])
);

$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    if (getenv('CI')) {
        $t->check('node is installed', false);
    } else {
        echo "SKIP: node is not installed; the page half did not run\n";
    }
    $t->finish();
}
$file = tempnam(sys_get_temp_dir(), 'massedit');
file_put_contents($file, json_encode(['form' => (string)($answer['msg'] ?? '')], JSON_INVALID_UTF8_SUBSTITUTE));
passthru(
    escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/lib/mass-edit-fields.js')
    . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(dirname(__DIR__)),
    $status
);
unlink($file);
$t->check('the page half passed in jsdom (see its FAIL lines)', 0 === $status);
$t->finish();
