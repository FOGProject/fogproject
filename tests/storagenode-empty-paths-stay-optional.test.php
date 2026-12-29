<?php
/**
 * A storage node with an empty path can still be edited (#4237).
 *
 * THE RISK. The General tab required the snapin path, the SSL path and the web
 * root, but the model does not. A node that has none of them could not be
 * renamed: the browser said "Field is required" and sent nothing.
 *
 * A stored value still makes its input required, so nobody empties it by
 * accident.
 *
 * Usage: php tests/storagenode-empty-paths-stay-optional.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Pages\StorageNodeManagement;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('storagenode-empty-paths');
FogTestHarness::fakeDb();
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', (new User())->set('id', 1)->set('name', 'fog'));
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t = new FogChecks();

/**
 * The edit page of a node that is not in a database.
 */
class SepNodePage extends StorageNodeManagement
{
    public function __construct(StorageNode $node)
    {
        $this->obj = $node;
    }
    public static function checkAuthAndCSRF()
    {
    }
}

const SEP_OPTIONAL = [
    'webroot' => '/fog/',
    'snapinpath' => '/opt/fog/snapins',
    'sslpath' => '/opt/fog/pki/client'
];
const SEP_MODEL_REQUIRED = [
    'ip' => '192.0.2.10',
    'path' => '/images',
    'ftppath' => '/images',
    'user' => 'fogproject'
];

/**
 * Which inputs of the General tab are required.
 *
 * @param array $fields the stored values of the node
 *
 * @return array input name => bool, null when the input is not there
 */
function sepRequired(array $fields): array
{
    $node = new StorageNode();
    foreach ($fields + ['id' => 7, 'name' => 'node', 'storagegroupID' => 1, 'pass' => 'x'] as $name => $value) {
        $node->set($name, $value);
    }
    ob_start();
    try {
        (new SepNodePage($node))->storagenodeGeneral();
    } finally {
        $html = (string)ob_get_clean();
    }
    $required = [];
    foreach (array_keys(SEP_OPTIONAL + SEP_MODEL_REQUIRED) as $name) {
        $required[$name] = 1 === preg_match('/<input [^>]*name="' . $name . '"[^>]*>/', $html, $m)
            ? 1 === preg_match('/\srequired\s/', $m[0])
            : null;
    }
    return $required;
}

$empty = sepRequired(SEP_MODEL_REQUIRED + array_fill_keys(array_keys(SEP_OPTIONAL), ''));
$full = sepRequired(SEP_MODEL_REQUIRED + SEP_OPTIONAL);
foreach (array_keys(SEP_OPTIONAL) as $name) {
    $t->check("$name: an empty stored value does not stop the save", false === $empty[$name]);
    $t->check("$name: a stored value cannot be emptied by accident", true === $full[$name]);
}
foreach (array_keys(SEP_MODEL_REQUIRED) as $name) {
    $t->check("$name: the model requires it, so the form does too", true === $empty[$name]);
}

$t->finish();
