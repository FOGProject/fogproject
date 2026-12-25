<?php
/**
 * The forms that make a multicast offer no WIM image (#3730).
 *
 * FOG refuses a multicast of a WIM image. A form that offers one lets a
 * person fill in all of it first. This draws the real forms against a real
 * database:
 *
 *  1. The session form of the image pages.
 *  2. The Multi-Cast form of a selection of hosts.
 *  3. The Multi-Cast form of a group. Its Deploy form still offers each image.
 *  4. The Multi-Cast button of the image page.
 *
 * Each form runs with every image in scope, with a hidden Partclone image, and
 * with no Partclone image at all. tests/wim-dispatch-db.test.php and
 * tests/imaging-engine-db.test.php have the refusal of the server.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-multicast-form-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM multicast forms: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';
require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
$pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
FogTestHarness::boot('wim-multicast-form-db');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $database);
wedRig();
wedOnline();
$root = wedRoot();
$pdo->exec("SET SESSION sql_mode = ''");
wedLookups($pdo);
wedTaskLookups($pdo);

/** The real image page. Only the request around it is a stand-in. */
class WmfImagePage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

/** The real host page. */
class WmfHostPage extends \FOG\Pages\HostManagement
{
    use EfdPageStub;
}

/** The real group page. */
class WmfGroupPage extends \FOG\Pages\GroupManagement
{
    use EfdPageStub;
}

// Images 1, 2, 4 and 5 are WIM images, 3 is a Partclone image. Hosts 1 to 4
// have the images 3, 2, 5 and 1. Groups 5 and 6 have one host each.
$seed = static function () use ($pdo, $root) {
    wedTaskSeed($pdo, $root);
    $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (5, 'all owner'), (6, 'all edition')");
    $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (4, 5), (2, 6)');
};
// The values of a select, with a * at the one that is selected.
$offers = static function ($html) {
    $found = [];
    foreach (efdParse($html)->getElementsByTagName('select') as $select) {
        if ('image' !== $select->getAttribute('name')) {
            continue;
        }
        foreach ($select->getElementsByTagName('option') as $option) {
            if ('' !== $option->getAttribute('value')) {
                $found[] = $option->getAttribute('value') . ($option->hasAttribute('selected') ? '*' : '');
            }
        }
        sort($found);
        return implode(',', $found);
    }
    return 'no select: ' . substr(trim(strip_tags($html)), 0, 200);
};
// What a page method draws: its answer, or its output.
$draw = static function ($class, $node, $method, $id, $typeID, array $get = [], array $post = []) {
    efdRequest($node, '', $post);
    $GLOBALS['filter_input_fixture'][INPUT_GET] = $get;
    $GLOBALS['sub'] = strtolower($method);
    $GLOBALS['type'] = $typeID;
    $GLOBALS['id'] = $id;
    if ($id < 1) {
        unset($GLOBALS['id']);
    }
    ob_start();
    try {
        (new $class())->{$method}();
    } catch (EfdSent $sent) {
        ob_end_clean();
        return (string)($sent->body['msg'] ?? $sent->body['error'] ?? '');
    }
    return (string)ob_get_clean();
};
$session = static function ($imageID = '') use ($draw) {
    return $draw(WmfImagePage::class, 'image', 'sessionCreateModal', 0, 8, [], ['image' => $imageID]);
};
$hosts = static function (array $hostIDs) use ($draw) {
    return $draw(WmfHostPage::class, 'host', 'deployMulti', 0, 8, ['count' => count($hostIDs), 'hosts' => $hostIDs]);
};
$group = static function ($groupID, $typeID = 8) use ($draw) {
    return $draw(WmfGroupPage::class, 'group', 'deploy', $groupID, $typeID);
};

// ---------------------------------------------------- 1 to 3. the forms

foreach ([
    'the session form' => ['3', $session],
    'the session form, with a WIM image posted' => ['3', static function () use ($session) {
        return $session('1');
    }],
    'the session form, with a Partclone image posted' => ['3*', static function () use ($session) {
        return $session('3');
    }],
    'two hosts with other images' => ['3', static function () use ($hosts) {
        return $hosts([1, 2]);
    }],
    'the group with other images' => ['3', static function () use ($group) {
        return $group(1);
    }],
    'the group with one Partclone image' => ['3*', static function () use ($group) {
        return $group(2);
    }],
    // The image of the hosts is not selected: FOG would refuse it.
    'the group with one owner' => ['3', static function () use ($group) {
        return $group(5);
    }],
    'the group with one edition' => ['3', static function () use ($group) {
        return $group(6);
    }],
] as $what => list($want, $form)) {
    $seed();
    $got = $offers($form());
    $t->check("$what offers the Partclone image only: $got", $want === $got);
}
foreach ([[1, 1], [2, 2], [3, 5]] as list($image, $hostID)) {
    $seed();
    $pdo->exec("UPDATE `hosts` SET `hostImage` = $image");
    $got = $offers($hosts([1, 2]));
    $t->check("two hosts with image $image: $got", (3 === $image ? '3*' : '3') === $got);
}
$seed();
$got = $offers($group(5, 1));
$t->check("the Deploy form of a group offers each image, and selects that of its hosts: $got", '1*,2,3,4,5' === $got);

// A form with no image to offer says so. It does not offer every image.
$isEmpty = static function ($html) use ($offers) {
    return 0 === strpos($offers($html), 'no select: ') && false !== strpos($html, 'No items found')
        && false === strpos($html, 'Win11') && false === strpos($html, 'Linux');
};
// A user sees no more than before.
$seed();
wedDeny([3], true);
wedCan('host.*', 'group.*', 'image.*', 'task.*', 'tasktype.8');
foreach ([
    'the session form' => $session(),
    'two hosts with other images' => $hosts([1, 2]),
    'the group with other images' => $group(1),
    'the group with the hidden image' => $group(2),
] as $what => $html) {
    $t->check("$what offers no hidden image, and names none: " . $offers($html), $isEmpty($html));
}
// With no Partclone image, the list is empty. It is not every image.
$seed();
$pdo->exec("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageID` = 3");
foreach (['the session form' => $session(), 'two hosts' => $hosts([1, 2]), 'the group' => $group(1)] as $what => $html) {
    $t->check("$what offers nothing with no Partclone image: " . $offers($html), $isEmpty($html));
}
// A disabled Partclone image is not offered, as before.
$seed();
$pdo->exec("UPDATE `images` SET `imageEnabled` = '0' WHERE `imageID` = 3");
$html = $session();
$t->check('a disabled image is not offered: ' . $offers($html), $isEmpty($html));

// --------------------------------------------- 4. the button of the image

foreach ([1 => false, 2 => false, 4 => false, 3 => true] as $imageID => $want) {
    $seed();
    $html = $draw(WmfImagePage::class, 'image', 'edit', $imageID, 8);
    $t->check(
        "the page of image $imageID " . ($want ? 'has' : 'does not have') . ' the Multi-Cast button',
        $want === (false !== strpos($html, 'id="image-multicast"')) && false !== strpos($html, 'id="image-general-form"')
    );
}

$t->finish();
