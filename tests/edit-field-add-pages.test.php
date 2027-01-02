<?php
/**
 * The create forms do not change when their edit form declares its columns
 * (#2748 slices 3a, 3b, 4a and 4b).
 *
 * Slice 4a adds Bundle, Module, Site, StorageGroup, SyncPath and UserGroup;
 * their pins were taken before the slice. Slice 4b adds Group, RegProfile
 * and Software, and the Host power tab's newPMDisplay(false), which shares
 * a helper with the Group power tab.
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
function eapRender($class, $node, $method, $admin = false, array $args = [])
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
        // A method that returns its markup (newPMDisplay) is printed too.
        $ret = $page->$method(...$args);
        if (is_string($ret)) {
            echo $ret;
        }
    } finally {
        $out = ob_get_clean();
        if ($admin) {
            FogTestHarness::setStatic('FOGBase', 'FOGUser', $was[0]);
            FogTestHarness::setStatic('Authorization', 'FOGUser', $was[1]);
            FogTestHarness::setStatic('Authorization', '_registry', $was[2]);
            FogTestHarness::setStatic('Authorization', '_permCache', $was[3]);
        }
    }
    // The upload limit comes from this machine's php.ini, so it is masked.
    // With no limit the note is left out, so the whole note is masked.
    $out = preg_replace('#<br/>\(Max Size: \w+\)#', '', $out);
    return sha1($out) . ':' . strlen($out) . ':' . (int)(false !== strpos($out, 'data-fog-'));
}

// Hashes pinned from dev-branch before slice 3a (Ipxe and StorageNode: before
// slice 3b). Each is sha1:length:has-a-data-fog-attribute.
const PINNED = [
    // The printer, snapin, ipxe, software and user pages are re-pinned for the
    // conditional field rules: the data-*-when attributes, and on the snapin
    // pages a wrapper around each of the two template selects. The snapin pages
    // then lost the unread packtemplate classes, the iPXE default choice and
    // WinPE media stay shown while they hold a value, and the software version
    // is plainly required inside its section.
    'printer add' => 'a1289835e6693d44472bb95549659822ed293e78:6650:0',
    'printer addModal' => '75872085e4d92bd1b2446ac83491c876f791ee41:6315:0',
    // Both create views include the imaging engine row: Partclone or WIM
    // (WinPE) since WIM tasks can be created (#3029 U5), and the WIM
    // Compression row (#3384). Re-pinned for the data-show-when attribute of
    // the six fields that one engine uses (#3385), the only change; and again
    // for the cleanBootEntries checkbox row (#3567) and for the wimRecovery
    // checkbox row (#3578): with the new row cut out, both pages still give
    // the pins from before that row. Then again because the allowRemotePull
    // box lost that attribute: both engines have it (#3577). And for the
    // wimFastStartupOff checkbox row (#3790), checked the same way. The boot
    // entry cleanup row now has a third choice and updated help text (#3989).
    // It is also disabled for a WIM image, so that image stores Off. The
    // wimFastStartupOff box lost the data-show-when attribute, because both
    // engines have it, and its help text says more (#4014). Then for the
    // shorter label of the third cleanup choice, the only change (#4079).
    // Then for the folder before the image path (#4098): it is the one of the
    // master node in the database, and this database has none. With that span
    // put back, both pages gave the pins from before.
    // #4496 adds Detect at capture to the native operating system select.
    'image add' => 'd543c7f7f80feed1bb70675d4229edac3bc7a9b5:9485:0',
    'image addModal' => 'f793e2d9a3a85211bf0358dcd23a31f7c3a01f43:9156:0',
    'snapin add' => 'af6a3bd2e1b89620cede8fb5f74dfe27308f0c2e:11296:0',
    'snapin addModal' => '330e5abfcfa8d583504139f47390222267c519c7:10964:0',
    // The two ipxe pages are re-pinned for the WinPE media select (#2914),
    // the only change: a select with a (none) option and its help text; and
    // again for the ids and names in its options, which the fake rows did not
    // carry before (#3293). The add page once more for its title, which now
    // says iPXE (#4465).
    'ipxe add' => '55c2f03de16120888ca9ab90aa81d18ba1a233e3:6376:0',
    'ipxe addModal' => '8ace96e71300cec904bb4ad2f1bbb1eeb1318e8b:6045:0',
    // Both create views now include the External storage checkbox (#3257).
    'storagenode add' => '50d276e375361efa6992043c90040cd9b0ea60f5:8149:0',
    'storagenode addModal' => '706866154962870c040ca63557cb2bb9478ffb14:7801:0',
    // Taken from dev-branch before slice 4a.
    'bundle add' => 'd59f525d59768b715d9f93b84af9b803fee871fd:1080:0',
    'bundle addModal' => '05ce1a7350be9fe2f74f8dc0df991b32f7aa09bd:748:0',
    'site add' => 'c90330c28afa4408586949c751a9f5046cb22d68:1075:0',
    'site addModal' => '9333057723d0fc63b1949dbef319556edd70d844:749:0',
    'storagegroup add' => '85f6ef2c3ddde77f10210ac1e9e35b2f066c2918:1560:0',
    'storagegroup addModal' => '9283acdc98fd3fd70e0121e94aa70125f9ebd25c:1209:0',
    // Re-pinned for the note under Storage Groups, the only change: a dialog
    // opens no edit page after the create (#3844).
    'syncpath add' => 'eb1bab63cfd3eedbcffba31923af1fc3076c374c:2098:0',
    'syncpath addModal' => '489e7c4764b7b765bae213dce8e466c9657d0e2a:1751:0',
    'usergroup add' => 'bd0995c5da05044b48f8f5d3ea9ebffe5f852209:1125:0',
    'usergroup addModal' => '3ac85e49bb8f78fb9fb133b50687bbfcd005f078:783:0',
    // Taken from dev-branch (slice 4a's tree) before slice 4b. The Host
    // newPMDisplay(false) pin carries a data-fog attribute: its cron inputs
    // already opt out.
    'group add' => '515e930a9a0c82fc69d336a0b03e8d62061f30e2:1618:0',
    'group addModal' => '0873cd284e010bd1e446d844ff5aa3555d5ccc59:1289:0',
    // Re-pinned for the "Shutdown after deployment" row (#4609), the only change.
    'regprofile add' => '72c08bdcf33da87ce82f69ccdd948f125f9f891e:4333:0',
    'regprofile addModal' => 'd851706199fdd72a87044cc3ce21cd3f0bf2d49e:3979:0',
    // The software pins were retaken after #2804 added the snapin inputs
    // (install and uninstall snapin, detection type and value, revision).
    // Their create markup carries no data-fog attribute.
    'software add' => '9e8fcab1137d3a8f889ea7e0d4e6b902119e6d2b:8731:0',
    'software addModal' => 'acbcd3b8449a871a457ab2eba17fc95f135303a1:8393:0',
    // Taken from the slice 4b tree before slice 4c.
    'role add' => '1b61d1c06c35de6a73ac7bcb9c25d96c5c30c18e:1829:0',
    'role addModal' => '7e8ec1167d6764b72661cee77a5738844bf637ff:1503:0',
    'user add' => 'fa9a315e1d9484703d97808bd1526cf63dda8f67:3134:0',
    'user addModal' => '1d858bd6a55f2674db1dca40f816061aa37279bc:2808:0',
    'host newPMDisplay(false)' => 'f93e31414cf256d57127c6483222b630fed17c78:1677:1',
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
    'bundle add' => ['FOG\\Pages\\BundleManagement', 'bundle', 'add'],
    'bundle addModal' => ['FOG\\Pages\\BundleManagement', 'bundle', 'addModal'],
    'site add' => ['FOG\\Pages\\SiteManagement', 'site', 'add'],
    'site addModal' => ['FOG\\Pages\\SiteManagement', 'site', 'addModal'],
    'storagegroup add' => ['FOG\\Pages\\StorageGroupManagement', 'storagegroup', 'add'],
    'storagegroup addModal' => ['FOG\\Pages\\StorageGroupManagement', 'storagegroup', 'addModal'],
    'syncpath add' => ['FOG\\Pages\\SyncPathManagement', 'syncpath', 'add'],
    'syncpath addModal' => ['FOG\\Pages\\SyncPathManagement', 'syncpath', 'addModal'],
    'usergroup add' => ['FOG\\Pages\\UserGroupManagement', 'usergroup', 'add'],
    'usergroup addModal' => ['FOG\\Pages\\UserGroupManagement', 'usergroup', 'addModal'],
    // Slice 4b. The Host power tab draws newPMDisplay(false), which slice 4b
    // edits for the on-demand form only.
    'group add' => ['FOG\\Pages\\GroupManagement', 'group', 'add'],
    'group addModal' => ['FOG\\Pages\\GroupManagement', 'group', 'addModal'],
    'regprofile add' => ['FOG\\Pages\\RegProfileManagement', 'regprofile', 'add'],
    'regprofile addModal' => ['FOG\\Pages\\RegProfileManagement', 'regprofile', 'addModal'],
    'software add' => ['FOG\\Pages\\SoftwareManagement', 'software', 'add'],
    'software addModal' => ['FOG\\Pages\\SoftwareManagement', 'software', 'addModal'],
    // Slice 4c. Role's create form shares _networksInput() with its edit form.
    'role add' => ['FOG\\Pages\\RoleManagement', 'role', 'add'],
    'role addModal' => ['FOG\\Pages\\RoleManagement', 'role', 'addModal'],
    'user add' => ['FOG\\Pages\\UserManagement', 'user', 'add'],
    'user addModal' => ['FOG\\Pages\\UserManagement', 'user', 'addModal'],
    'host newPMDisplay(false)' => ['FOG\\Pages\\HostManagement', 'host', 'newPMDisplay', false, [false]],
];
$got = [];
foreach ($pages as $label => $spec) {
    list($class, $node, $method) = $spec;
    try {
        $got[$label] = eapRender($class, $node, $method, $spec[3] ?? false, $spec[4] ?? []);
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
$t = new FogChecks();

foreach ($pages as $label => $unused) {
    $t->check(
        "$label: the create page renders",
        0 !== strpos($got[$label], 'threw') && 0 === substr_count($got[$label], ' ')
    );
    $t->check(
        "$label: the create page carries no data-fog attribute [{$got[$label]}]",
        'host newPMDisplay(false)' === $label || '0' === substr($got[$label], -1)
    );
    $t->check(
        "$label: the create page is byte-identical to dev-branch before the slice [{$got[$label]}]",
        PINNED[$label] === $got[$label]
    );
}

$t->finish();
