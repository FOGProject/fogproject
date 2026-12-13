<?php
/**
 * The create forms do not change when their edit form declares its columns
 * (#2748 slice 3a).
 *
 * Printer, Image and Snapin build their create form and their edit form from
 * the same helpers. The edit form passes an $extra (a data-fog-field or
 * data-fog-no-field attribute) to each. The create form passes none, and an
 * empty $extra must give the markup it gave before. This test renders each
 * create page (add and addModal) and compares its output with a hash pinned
 * from dev-branch before the slice. A create page that grows a data-fog
 * attribute, or any other byte, fails here.
 *
 * To pin again after a change to a create page on purpose, run
 *   php tests/edit-field-add-pages.test.php --print
 * and copy the hashes into PINNED.
 *
 * Usage: php tests/edit-field-add-pages.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('edit-field-add-pages');
FogTestHarness::fakeDb();
$t = new FogChecks();

// A storage group answers "who is your master" through this event. The fake
// database has no node, and the snapin create form asks.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MASTER_STORAGE_NODE',
    function ($arguments) {
        // isValid() wants every required field, so set every field.
        $node = new \FOG\Items\StorageNode();
        $prop = new \ReflectionProperty($node, 'databaseFields');
        $prop->setAccessible(true);
        foreach (array_keys((array)$prop->getValue($node)) as $key) {
            $node->set($key, 1);
        }
        $node->set('snapinfiles', ['a.sh']);
        $arguments['StorageNode'] = $node;
    }
);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

/**
 * The sha1 of what a create page prints.
 *
 * @param string $class  the page class
 * @param string $node   the page's node
 * @param string $method add or addModal
 *
 * @return string
 */
function eapRender($class, $node, $method)
{
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $method;
    $page = new $class();
    ob_start();
    try {
        $page->$method();
    } finally {
        $out = ob_get_clean();
    }
    return sha1($out) . ':' . strlen($out) . ':' . (int)(false !== strpos($out, 'data-fog-'));
}

// Hashes pinned from dev-branch before slice 3a: sha1:length:has-a-data-fog-attribute.
const PINNED = [
    'printer add' => '5b2f582a5ba6be3944d3b1b629bab32aa6443be7:6294:0',
    'printer addModal' => 'dea669cf8d75bad64fc4216e9016f5631131722f:5959:0',
    'image add' => '9a3c3b05d7e6cde777d9924878a2ef6b9e9089fc:5647:0',
    'image addModal' => '4ba3df2baec05b7f9fb3c51a9d817ea3ffa9259f:5318:0',
    'snapin add' => '6b4df449cecc0e8ffa3cfbb43f0d9e57c562218f:10910:0',
    'snapin addModal' => '03774a0ea01a646dd2dc1b8fe1d225bce0f620e3:10578:0',
];
$pages = [
    'printer add' => ['FOG\\Pages\\PrinterManagement', 'printer', 'add'],
    'printer addModal' => ['FOG\\Pages\\PrinterManagement', 'printer', 'addModal'],
    'image add' => ['FOG\\Pages\\ImageManagement', 'image', 'add'],
    'image addModal' => ['FOG\\Pages\\ImageManagement', 'image', 'addModal'],
    'snapin add' => ['FOG\\Pages\\SnapinManagement', 'snapin', 'add'],
    'snapin addModal' => ['FOG\\Pages\\SnapinManagement', 'snapin', 'addModal'],
];
$got = [];
foreach ($pages as $label => list($class, $node, $method)) {
    try {
        $got[$label] = eapRender($class, $node, $method);
    } catch (\Throwable $e) {
        $got[$label] = 'threw: ' . $e->getMessage();
    }
}
if (in_array('--print', $argv, true)) {
    foreach ($got as $label => $hash) {
        echo "    '$label' => '$hash',\n";
    }
    exit(0);
}
foreach ($pages as $label => $unused) {
    $t->check(
        "$label: the create page renders",
        0 !== strpos($got[$label], 'threw') && 0 === substr_count($got[$label], ' ')
    );
    $t->check(
        "$label: the create page carries no data-fog attribute [{$got[$label]}]",
        '0' === substr($got[$label], -1)
    );
    $t->check(
        "$label: the create page is byte-identical to dev-branch before the slice [{$got[$label]}]",
        PINNED[$label] === $got[$label]
    );
}

$t->finish();
