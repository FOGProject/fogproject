<?php
/**
 * The create forms do not change when their edit form declares its columns
 * (#2748 slices 3a and 3b).
 *
 * Printer, Image, Snapin and Ipxe build their create form and their edit
 * form from the same helpers. The edit form passes an $extra (a
 * data-fog-field or data-fog-no-field attribute) to each. The create form
 * passes none, and an empty $extra must give the markup it gave before.
 * This test renders each create page (add and addModal) and compares its
 * output with a hash pinned from dev-branch before the slice (the Ipxe and
 * StorageNode pins were taken before slice 3b; StorageNode's create form
 * shares no helper with its edit form, and is pinned so that stays true).
 * A create page that grows a data-fog attribute, or any other byte, fails
 * here.
 *
 * To pin again after a change to a create page on purpose, run
 *   php tests/edit-field-add-pages.test.php --print
 * and copy the hashes into PINNED.
 *
 * The iPXE pages render as a signed-in user who holds every permission,
 * because the create form draws the menu password field only for ipxe.edit.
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
 * @param bool   $admin  sign in a user who may do anything: the iPXE create
 *                       form draws its password field only for ipxe.edit
 *
 * @return string
 */
function eapRender($class, $node, $method, $admin = false)
{
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $method;
    if ($admin) {
        $was = [
            FogTestHarness::getStatic('FOGBase', 'FOGUser'),
            FogTestHarness::getStatic('Authorization', 'FOGUser'),
            FogTestHarness::getStatic('Authorization', '_registry'),
            FogTestHarness::getStatic('Authorization', '_permCache')
        ];
        $user = (new \FOG\Items\User())->set('id', 3)->set('name', 'add-pages');
        FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
        FogTestHarness::setStatic('Authorization', 'FOGUser', $user);
        FogTestHarness::setStatic('Authorization', '_registry', null);
        FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
    }
    $page = new $class();
    ob_start();
    try {
        $page->$method();
    } finally {
        $out = ob_get_clean();
        if ($admin) {
            FogTestHarness::setStatic('FOGBase', 'FOGUser', $was[0]);
            FogTestHarness::setStatic('Authorization', 'FOGUser', $was[1]);
            FogTestHarness::setStatic('Authorization', '_registry', $was[2]);
            FogTestHarness::setStatic('Authorization', '_permCache', $was[3]);
        }
    }
    return sha1($out) . ':' . strlen($out) . ':' . (int)(false !== strpos($out, 'data-fog-'));
}

// Hashes pinned from dev-branch before slice 3a (Ipxe and StorageNode: before
// slice 3b). Each is sha1:length:has-a-data-fog-attribute.
const PINNED = [
    'printer add' => '5b2f582a5ba6be3944d3b1b629bab32aa6443be7:6294:0',
    'printer addModal' => 'dea669cf8d75bad64fc4216e9016f5631131722f:5959:0',
    // The two image pages are re-pinned for the Allow remote pull box (ADR
    // 0055, D2), the only change: a checkbox, unticked, with its help text.
    'image add' => '16cc72dceb15ffedb40c2f274127383951a94ece:6215:0',
    'image addModal' => '8d7ad5e182fb8baf24792e9a550df40fce9c8eb2:5886:0',
    'snapin add' => '6b4df449cecc0e8ffa3cfbb43f0d9e57c562218f:10910:0',
    'snapin addModal' => '03774a0ea01a646dd2dc1b8fe1d225bce0f620e3:10578:0',
    'ipxe add' => 'af69e628d55ad47d7342174d3bf62313e78a6704:5521:0',
    'ipxe addModal' => '9a04ce09bb387fbbde81b01df2937c63274f3ef2:5190:0',
    'storagenode add' => 'fab88b1cd73c1b9d94628bc0653279c94f1104ca:7905:0',
    'storagenode addModal' => '0088fce9f0302ec0d186e59e17c74282bfd3b98f:7557:0',
];
$pages = [
    'printer add' => ['FOG\\Pages\\PrinterManagement', 'printer', 'add'],
    'printer addModal' => ['FOG\\Pages\\PrinterManagement', 'printer', 'addModal'],
    'image add' => ['FOG\\Pages\\ImageManagement', 'image', 'add'],
    'image addModal' => ['FOG\\Pages\\ImageManagement', 'image', 'addModal'],
    'snapin add' => ['FOG\\Pages\\SnapinManagement', 'snapin', 'add'],
    'snapin addModal' => ['FOG\\Pages\\SnapinManagement', 'snapin', 'addModal'],
    'ipxe add' => ['FOG\\Pages\\IpxeManagement', 'ipxe', 'add', true],
    'ipxe addModal' => ['FOG\\Pages\\IpxeManagement', 'ipxe', 'addModal', true],
    'storagenode add' => ['FOG\\Pages\\StorageNodeManagement', 'storagenode', 'add'],
    'storagenode addModal' => ['FOG\\Pages\\StorageNodeManagement', 'storagenode', 'addModal'],
];
$got = [];
foreach ($pages as $label => $spec) {
    list($class, $node, $method) = $spec;
    try {
        $got[$label] = eapRender($class, $node, $method, $spec[3] ?? false);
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
