<?php
/**
 * FOGPage::serverIdentity() builds the server label, color and host for the
 * header (#3044).
 *
 * The color goes into a style attribute, so an invalid value must give ''
 * and never be echoed. The text color follows the relative luminance of the
 * background.
 *
 * No database: the label and color are passed in.
 *
 * Usage: php tests/server-identity.test.php
 * Exit status 0 = pass, 1 = fail.
 */

define('DS', DIRECTORY_SEPARATOR);
define('FOG_CACHE_DIR', sys_get_temp_dir() . DS . 'fog-server-identity-test-' . getmypid());

$repo = dirname(__DIR__);
require $repo . '/packages/web/src/Base/FOGBase.php';
require $repo . '/packages/web/src/Base/FOGPageRender.php';
require $repo . '/packages/web/src/Base/FOGPagePost.php';
require $repo . '/packages/web/src/Base/FOGPage.php';

$fails = [];
$check = function ($name, $ok) use (&$fails) {
    if (!$ok) {
        $fails[] = $name;
    }
};

if (!method_exists('FOG\Base\FOGPage', 'serverIdentity')) {
    fwrite(STDERR, "FAIL: FOGPage::serverIdentity() does not exist\n");
    exit(1);
}
$id = function ($label, $color) {
    return \FOG\Base\FOGPage::serverIdentity($label, $color);
};

$check('color with # kept', $id('', '#FFAA00')['color'] === '#ffaa00');
$check('color without # gets one', $id('', 'ffaa00')['color'] === '#ffaa00');
foreach (['red', '#12345', 'expression(x)', '#1234567', '";x', '', '#gggggg'] as $bad) {
    $check('invalid color "' . $bad . '" gives empty', $id('', $bad)['color'] === '');
}
$check('yellow gets black text', $id('', '#ffff00')['textColor'] === '#000');
$check('navy gets white text', $id('', '#000080')['textColor'] === '#fff');
$check('label trimmed', $id("  Test  ", '')['label'] === 'Test');
$check('label capped at 32', $id(str_repeat('a', 50), '')['label'] === str_repeat('a', 32));
$check('host is set', $id('', '')['host'] === gethostname());
$check('ip is a string', is_string($id('', '')['ip']));

if ($fails) {
    foreach ($fails as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    exit(1);
}
echo "PASS: server-identity\n";
exit(0);
