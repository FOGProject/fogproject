<?php
/**
 * The snapin pages open when the master storage node is offline.
 *
 * StorageNode::get('snapinfiles') answers '' for an offline node. Both menus
 * passed it to an array function, and PHP 8 ended the page with a TypeError.
 *
 * Usage: php tests/snapin-page-with-an-offline-node.test.php
 */
require __DIR__ . '/../packages/web/vendor/autoload.php';

$names = new \ReflectionMethod(\FOG\Pages\SnapinManagement::class, '_snapinFileNames');
if (PHP_VERSION_ID < 80100) {
    $names->setAccessible(true);
}
$fails = 0;
foreach (
    [
        'offline: the current file stays' => ['', 'app.msi', ['app.msi']],
        'offline, no file yet' => ['', '', []],
        'no answer at all' => [null, 'app.msi', ['app.msi']],
        'online: sorted, once each' => [['b.exe', 'A.msi', '', 'b.exe'], 'A.msi', ['A.msi', 'b.exe']],
        'online: a file that is gone is not offered' => [['b.exe'], 'app.msi', ['b.exe']],
        'online, no files' => [[], 'app.msi', []]
    ] as $label => list($files, $selected, $want)
) {
    if ($want !== $names->invoke(null, $files, $selected)) {
        echo "FAIL: $label\n";
        $fails++;
    }
}
// Both menus use it, and nothing else reads the node's list.
$source = (string)file_get_contents(__DIR__ . '/../packages/web/src/Pages/SnapinManagement.php');
if (2 !== substr_count($source, 'self::_snapinFileNames(')
    || 2 !== preg_match_all('/self::_snapinFileNames\(\s*\$[^,]*get\(\'snapinfiles\'\),/', $source)
    || 2 !== substr_count($source, "get('snapinfiles')")
) {
    echo "FAIL: a menu reads the node's file list directly\n";
    $fails++;
}
echo $fails ? "$fails failed\n" : "ok  7 checks passed\n";
exit($fails ? 1 : 0);
