<?php
/**
 * The cache of nodeCreds on a storage node, and the node database name (#2998,
 * ADR 0062). No database.
 *
 *   - the cache file is 0600 and its directory 0700;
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

$tmp = sys_get_temp_dir() . '/fog-credscache-' . getmypid();
mkdir($tmp, 0700, true);
define('FOG_PKI_DIR', $tmp);
register_shutdown_function(static function () use ($tmp) {
    foreach ((array)glob($tmp . '/*/*') as $f) {
        @unlink($f);
    }
    foreach ((array)glob($tmp . '/*') as $d) {
        @rmdir($d);
    }
    @rmdir($tmp);
});
require_once dirname(__DIR__) . '/packages/web/src/Db/NodeReadSchema.php';
require_once dirname(__DIR__) . '/packages/web/src/Service/NodeCredsCache.php';

use FOG\Db\NodeReadSchema;
use FOG\Service\NodeCredsCache;

$fails = [];
$file = NodeCredsCache::file();
if (0 !== strpos($file, $tmp . '/node-creds/')) {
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
if (0600 !== (fileperms($file) & 0777)) {
    $fails[] = 'the cache file is not 0600: ' . decoct(fileperms($file) & 0777);
}
if (0700 !== (fileperms(dirname($file)) & 0777)) {
    $fails[] = 'the cache directory is not 0700: ' . decoct(fileperms(dirname($file)) & 0777);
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
echo "ok: the credential cache is 0600, reads only what was stored, and reads as empty when missing or damaged\n";
exit(0);
