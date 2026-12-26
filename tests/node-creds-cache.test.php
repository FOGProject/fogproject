<?php
/**
 * The cache of nodeCreds on a storage node, and the node database name (#2998,
 * ADR 0063). No database.
 *
 *   - the cache file is 0640 and its directory 0750, in the group of the web
 *     tree (the web server reads it through the group);
 *   - ownKeys(), contentKey() and target() read what write() stored;
 *   - a missing or damaged file reads as empty, never as an error;
 *   - NodeReadSchema::nodeDb() and mainDb() are inverse, and the node name is
 *     not a main name.
 *
 * Usage: php tests/node-creds-cache.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$tmp = (string)tempnam(sys_get_temp_dir(), 'fog-credscache-');
unlink($tmp);
mkdir($tmp . '/web', 0700, true);
mkdir($tmp . '/code', 0700);
define('FOG_PKI_DIR', $tmp . '/pki');
// The web tree: the cache takes its group, not the group of the code folder.
define('FOG_WEB_DIR', $tmp . '/web');
define('BASEPATH', $tmp . '/code/');
// Removes a directory with everything under it.
$removeTree = static function (string $dir) use (&$removeTree): void {
    foreach ((array)scandir($dir) as $name) {
        if ('.' === $name || '..' === $name) {
            continue;
        }
        is_dir($dir . '/' . $name) && !is_link($dir . '/' . $name)
            ? $removeTree($dir . '/' . $name)
            : @unlink($dir . '/' . $name);
    }
    @rmdir($dir);
};
register_shutdown_function(static function () use ($tmp, $removeTree) {
    $removeTree($tmp);
});
// A group other than the primary one, when this user has one: the file must
// take the group of the web tree.
$otherGroup = null;
foreach ((array)posix_getgroups() as $g) {
    if ((int)$g !== (int)posix_getgid()) {
        $otherGroup = (int)$g;
        break;
    }
}
if (null !== $otherGroup) {
    chgrp($tmp . '/web', $otherGroup);
}
require_once dirname(__DIR__) . '/packages/web/src/Db/NodeReadSchema.php';
require_once dirname(__DIR__) . '/packages/web/src/Service/NodeCredsCache.php';

use FOG\Db\NodeReadSchema;
use FOG\Service\NodeCredsCache;

$fails = [];
$file = NodeCredsCache::file();
if (0 !== strpos($file, $tmp . '/pki/node-creds/')) {
    $fails[] = "the cache file is outside FOG_PKI_DIR/node-creds: $file";
}
if ([] !== NodeCredsCache::ownKeys($file) || '' !== NodeCredsCache::contentKey(1, $file) || null !== NodeCredsCache::target(2, $file)) {
    $fails[] = 'a missing file does not read as empty';
}
$creds = [
    'nodes' => ['1' => ['key' => 'k1', 'contentKey' => 'c1']],
    'targets' => ['2' => ['user' => 'u2', 'pass' => 'p2']],
];
if (true !== NodeCredsCache::write($creds, 1000, $file)) {
    $fails[] = 'write failed';
}
clearstatcache();
if (0640 !== (fileperms($file) & 0777)) {
    $fails[] = 'the cache file is not 0640: ' . decoct(fileperms($file) & 0777);
}
if (0750 !== (fileperms(dirname($file)) & 0777)) {
    $fails[] = 'the cache directory is not 0750: ' . decoct(fileperms(dirname($file)) & 0777);
}
if (null !== $otherGroup
    && ((int)filegroup($file) !== $otherGroup || (int)filegroup(dirname($file)) !== $otherGroup)
) {
    $fails[] = 'the cache file and directory do not take the group of the web tree';
}
// The group reads it, as the web server does; nobody else does.
if (!is_readable($file) || 0 !== (fileperms($file) & 0007)) {
    $fails[] = 'the file is readable by others, or not by its group';
}
if (['k1'] !== array_values(NodeCredsCache::ownKeys($file))) {
    $fails[] = 'ownKeys() does not return the stored key';
}
if ('c1' !== NodeCredsCache::contentKey(1, $file) || '' !== NodeCredsCache::contentKey(9, $file)) {
    $fails[] = 'contentKey() is not the key of that record alone';
}
$target = NodeCredsCache::target(2, $file);
if (!is_array($target) || 'u2' !== $target['user'] || 'p2' !== $target['pass'] || null !== NodeCredsCache::target(3, $file)) {
    $fails[] = 'target() is not the login of that record alone';
}
file_put_contents($file, '{not json');
if ([] !== NodeCredsCache::ownKeys($file)) {
    $fails[] = 'a damaged file does not read as empty';
}

foreach (['fog', 'fog_other'] as $name) {
    $nodeName = NodeReadSchema::nodeDb($name);
    if ($nodeName === $name || $name !== NodeReadSchema::mainDb($nodeName) || $name !== NodeReadSchema::mainDb($name)) {
        $fails[] = "nodeDb() and mainDb() are not inverse for $name";
    }
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: the credential cache is 0640 in the web group, reads only what was stored, and reads as empty when missing or damaged\n";
exit(0);
