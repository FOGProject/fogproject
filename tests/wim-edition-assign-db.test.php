<?php
/**
 * Several images from one WIM file: who may give an edition to a host
 * (#3571).
 *
 * THE RISK. A deploy schedule that exists runs with no scope check, so the
 * moment a host gets its image is the last one where a person is checked. An
 * edition holds the files of its owner, so that person needs both images in
 * scope. A refusal is the one that an image out of scope gets there, and it
 * writes no host. The image that a host has already is not checked again.
 *
 *  1. The API: a host, a group, an image with its hosts, a registration
 *     profile and the quick registration setting.
 *  2. The pages: the same writers, and the mass edit.
 *  3. A host import, and a restore from Recently Deleted.
 *  4. A full registration: the account of the FOG login is the person.
 *
 * Each writer runs with both images in scope, with the edition only and with
 * the owner only. User 1 does not hold `*`, because no plugin limits a user
 * who does.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid(). A
 * child process gets the name from its parent.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-edition-assign-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';

/** What user 1 holds. */
const WEA_PERMS = ['host.*', 'group.*', 'image.*', 'regprofile.*', 'settings.*'];

/**
 * Gives a request in a child process the scope listener.
 *
 * @return void
 */
function apiRouteRigHook()
{
    wedRig();
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM edition assignment: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

use FOG\Boot\Registration;
use FOG\Items\RecycleBin;
use FOG\Pages\FOGConfigurationPage;
use FOG\Pages\HostManagement;
use FOG\Pages\ImageManagement;
use FOG\Pages\RegProfileManagement;
use FOG\Router\Route;

/**
 * One post to one page method. A refusal ends the request, so it runs in a
 * child process.
 *
 * @param string $database the scratch database
 * @param array  $case     node, method, tab, id, post
 *
 * @return void prints 'WEA:' and the answer as JSON
 */
function weaPage($database, array $case)
{
    FogTestHarness::boot('wim-edition-assign-page');
    error_reporting(E_ERROR | E_PARSE);
    $pdo = wsafePdo($database);
    $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $database);
    wedRig();
    wedCan(...WEA_PERMS);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host());
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wea-token';
    // The page stubs, after the boot: their parents need the autoloader.
    $pages = [
        'host' => static function () {
            return new class extends HostManagement {
                use EfdPageStub;
            };
        },
        'image' => static function () {
            return new class extends ImageManagement {
                use EfdPageStub;
            };
        },
        'regprofile' => static function () {
            return new class extends RegProfileManagement {
                use EfdPageStub;
            };
        },
        'about' => static function () {
            return new class extends FOGConfigurationPage {
                use EfdPageStub;
            };
        },
    ];
    efdRequest($case['node'], $case['tab'] ?? '', $case['post']);
    $GLOBALS['filter_input_array_fixture'] = $case['post'];
    // The router calls <sub>Post() for a POST.
    $GLOBALS['sub'] = (string)preg_replace('/Post$/', '', $case['method']);
    $GLOBALS['id'] = $case['id'] ?? 0;
    if ($GLOBALS['id'] < 1) {
        unset($GLOBALS['id']);
    }
    $page = $pages[$case['node']]();
    ob_start();
    register_shutdown_function(static function () {
        $out = (string)ob_get_clean();
        echo 'WEA:' . json_encode(['status' => (int)http_response_code(), 'body' => $out]);
    });
    try {
        $page->{$case['method']}();
    } catch (EfdSent $e) {
        http_response_code((int)$e->status);
        echo json_encode($e->body);
    }
}

if ('--page' === ($argv[1] ?? '')) {
    weaPage($argv[2], (array)json_decode($argv[3], true));
    exit(0);
}

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
$pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
FogTestHarness::boot('wim-edition-assign-db');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $database);
wedRig();
// The boot classes read the request of this process.
require_once __DIR__ . '/lib/boot-filter-input-fixture.php';
$root = wedRoot();
$pdo->exec("SET SESSION sql_mode = ''");
wedLookups($pdo);

// Hosts 1 and 2 are in group 1. Both have the image $stored, as the profile
// and the quick registration setting do.
$seed = static function ($stored = null) use ($pdo, $root) {
    wedSeed($pdo, $root);
    $image = null === $stored ? 'NULL' : (string)$stored;
    foreach ([
        'DELETE FROM `regProfiles`',
        "DELETE FROM `pxeMenu` WHERE `pxeName` LIKE 'fog.reg.%'",
        "DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_QUICKREG_IMG_ID'",
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostDesc`, `hostImage`, `hostPending`) VALUES (1, 'h1', 'd', $image, '0'), (2, 'h2', 'd', $image, '0')",
        "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '02:00:00:00:93:01', '1'), (2, '02:00:00:00:93:02', '1')",
        "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g')",
        'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1)',
        'INSERT INTO `regProfiles` (`rpID`, `rpName`, `rpSlug`, `rpDesc`, `rpMask`, `rpNextNumber`, `rpImageID`)'
            . " VALUES (1, 'p', 'p', 'd', 'P-**', 1, $image)",
        'INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
            . " VALUES (90001, 'FOG_QUICKREG_IMG_ID', '', '" . (string)$stored . "', 'x')",
    ] as $sql) {
        $pdo->exec($sql);
    }
};
$one = static function ($sql) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN)));
};
// Every row that a refusal must not write. The page of a host makes its info
// key when it opens, so that column is not compared.
$world = static function () use ($pdo) {
    $all = [];
    foreach (['hosts', 'hostMAC', 'groups', 'groupMembers', 'images', 'regProfiles', 'pxeMenu', 'globalSettings'] as $table) {
        $all[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY 1, 2")->fetchAll(\PDO::FETCH_ASSOC);
    }
    foreach (array_keys($all['hosts']) as $i) {
        unset($all['hosts'][$i]['hostInfoKey']);
    }
    return $all;
};
// IMG in a request stands for the image.
$fill = static function (array $body, $image) {
    array_walk_recursive($body, static function (&$value) use ($image) {
        $value = 'IMG' === $value ? $image : $value;
    });
    return $body;
};
$answer = static function ($body) {
    $body = json_decode($body, true) ?: ['raw' => $body];
    unset($body['instance']);
    return $body;
};

$both = 'SELECT COALESCE(`hostImage`, 0) FROM `hosts` WHERE `hostID` IN (1, 2) ORDER BY `hostID`';
$first = 'SELECT COALESCE(`hostImage`, 0) FROM `hosts` WHERE `hostID` = 1';
$newHost = 'SELECT COALESCE(`hostImage`, 0) FROM `hosts` WHERE `hostID` > 2';
$profile = 'SELECT COALESCE(`rpImageID`, 0) FROM `regProfiles` WHERE `rpID` = 1';
$newProfile = 'SELECT COALESCE(`rpImageID`, 0) FROM `regProfiles` WHERE `rpID` > 1';
$setting = 'SELECT `settingValue` FROM `globalSettings` WHERE `settingID` = 90001';

/**
 * The checks of one writer: $send(image, images out of scope) answers
 * [status, body]. $leaves is what an accepted write leaves in $sql.
 *
 * $wall is false when the writer opens the image itself. An edition out of
 * scope then has the answer of that door, and not of a reference.
 */
$writer = static function ($what, callable $send, $sql, $leaves, $wall = true) use ($t, $seed, $one, $world, $answer) {
    $wants = static function ($image) use ($leaves) {
        return str_replace('IMG', (string)$image, $leaves);
    };
    $seed();
    list($status, $body) = $send(2, []);
    $t->check("$what: both images in scope: $status '{$one($sql)}' " . substr($body, 0, 300), $status < 300 && $status > 199 && $wants(2) === $one($sql));
    $refusals = [];
    foreach (['the edition only' => [1], 'the owner only' => [2], 'neither' => [1, 2]] as $scope => $deny) {
        $seed();
        $before = $world();
        list($status, $body) = $send(2, $deny);
        $refusals[$scope] = [$status, $answer($body)];
        $t->check("$what: $scope in scope is refused, and nothing is written: $status " . substr($body, 0, 300), $status >= 400 && $status < 500 && $before === $world());
        $t->check("$what: $scope in scope: the answer does not name the owner", false === strpos($body, 'Win11 Home') && false === strpos($body, 'WIM'));
    }
    if ($wall) {
        $t->check("$what: the refusal is that of an image out of scope: " . json_encode($refusals), $refusals['the edition only'] === $refusals['the owner only']);
    }
    // An image that is not an edition is as before, also the owner itself.
    foreach ([3 => [1, 2], 1 => [2]] as $image => $deny) {
        $seed();
        list($status, $body) = $send($image, $deny);
        $t->check("$what: image $image, which is no edition, is accepted: $status " . substr($body, 0, 300), $status < 300 && $status > 199 && $wants($image) === $one($sql));
    }
};

// ------------------------------------------------------------- 1. the API

$http = static function ($method, $uri, array $body, array $deny) use ($database) {
    $r = wsafeRequest(__FILE__, $database, $method, $uri, (string)json_encode($body), [
        'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER,
        'SNAP_PERMS' => implode(',', WEA_PERMS), 'WED_DENY' => implode(',', $deny)
    ], false);
    return [(int)$r['status'], $r['body']];
};
$mac = '02:00:00:00:93:aa';
$doors = [];
foreach (['unversioned' => ['/fog', 'PUT'], 'v1' => ['/fog/api/v1', 'PATCH']] as $api => list($base, $edit)) {
    $doors += [
        "$api, host create" => ['POST', "$base/host", ['name' => 'new', 'macs' => [$mac], 'imageID' => 'IMG'], $newHost, 'IMG'],
        "$api, host edit" => [$edit, "$base/host/1", ['imageID' => 'IMG'], $first, 'IMG'],
        "$api, host join" => ['PUT', "$base/host/join", ['ids' => [1, 2], 'imageID' => 'IMG'], $both, 'IMG,IMG'],
        "$api, group create" => ['POST', "$base/group", ['name' => 'new', 'hosts' => [1, 2], 'imageID' => 'IMG'], $both, 'IMG,IMG'],
        "$api, group edit" => [$edit, "$base/group/1", ['imageID' => 'IMG'], $both, 'IMG,IMG'],
        "$api, group join" => ['PUT', "$base/group/join", ['ids' => [1], 'imageID' => 'IMG'], $both, 'IMG,IMG'],
        "$api, profile create" => ['POST', "$base/regprofile", ['name' => 'q', 'slug' => 'q', 'mask' => 'Q-**', 'imageID' => 'IMG'], $newProfile, 'IMG'],
        "$api, profile edit" => [$edit, "$base/regprofile/1", ['imageID' => 'IMG'], $profile, 'IMG'],
        "$api, quick registration setting" => [$edit, "$base/setting/90001", ['value' => 'IMG'], $setting, 'IMG'],
    ];
}
$doors += [
    'v2, host create' => ['POST', '/fog/api/v2/hosts', ['name' => 'new', 'imageId' => 'IMG'], $newHost, 'IMG'],
    'v2, host edit' => ['PATCH', '/fog/api/v2/hosts/1', ['imageId' => 'IMG'], $first, 'IMG'],
    'v2, profile edit' => ['PATCH', '/fog/api/v2/registration-profiles/1', ['imageId' => 'IMG'], $profile, 'IMG'],
];
foreach ($doors as $what => list($method, $uri, $body, $sql, $leaves)) {
    $writer($what, static function ($image, array $deny) use ($http, $fill, $method, $uri, $body) {
        return $http($method, $uri, $fill($body, $image), $deny);
    }, $sql, $leaves);
}
// The hosts of an image. The image is in the path, or in the list of a join.
foreach (['/fog' => 'PUT', '/fog/api/v1' => 'PATCH'] as $base => $edit) {
    $writer("$edit $base/image/{id} with hosts", static function ($image, array $deny) use ($http, $base, $edit) {
        return $http($edit, "$base/image/$image", ['hosts' => [1, 2]], $deny);
    }, $both, 'IMG,IMG', false);
    $writer("PUT $base/image/join with hosts", static function ($image, array $deny) use ($http, $base) {
        return $http('PUT', "$base/image/join", ['ids' => [$image], 'hosts' => [1, 2]], $deny);
    }, $both, 'IMG,IMG', false);
    // A host that has the image, and one that does not.
    $seed(2);
    $pdo->exec('UPDATE `hosts` SET `hostImage` = 3 WHERE `hostID` = 2');
    list($status, $body) = $http($edit, "$base/image/2", ['hosts' => [1, 2]], [1]);
    $t->check("$edit $base/image/2: new to one host only is refused: $status", $status >= 400 && '2,3' === $one($both));
    // The list that is stored, a shorter one, and an edit without a list.
    foreach ([[[1, 2], '2,2'], [[1], '2,0']] as list($list, $leaves)) {
        $seed(2);
        list($status, $body) = $http($edit, "$base/image/2", ['hosts' => $list, 'description' => 'mine'], [1]);
        $t->check(
            "$edit $base/image/2 with the hosts " . json_encode($list) . " that have it is accepted: $status '{$one($both)}' " . substr($body, 0, 200),
            200 === $status && $leaves === $one($both) && 'mine' === $one('SELECT `imageDesc` FROM `images` WHERE `imageID` = 2')
        );
    }
    $seed();
    list($status) = $http($edit, "$base/image/2", ['description' => 'mine'], [1]);
    $t->check("$edit $base/image/2 with no hosts is accepted: $status", 200 === $status);
}
// The stored image sent back, with the edition only in scope.
foreach ([
    'unversioned, host edit' => ['PUT', '/fog/host/1', ['imageID' => 2, 'description' => 'changed'], 'SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1'],
    'v1, host edit' => ['PATCH', '/fog/api/v1/host/1', ['imageID' => 2, 'description' => 'changed'], 'SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1'],
    'v2, host edit' => ['PATCH', '/fog/api/v2/hosts/1', ['imageId' => 2, 'description' => 'changed'], 'SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1'],
    'unversioned, host join' => ['PUT', '/fog/host/join', ['ids' => [1, 2], 'imageID' => 2, 'description' => 'changed'], 'SELECT DISTINCT `hostDesc` FROM `hosts`'],
    'unversioned, group edit' => ['PUT', '/fog/group/1', ['imageID' => 2, 'description' => 'changed'], 'SELECT `groupDesc` FROM `groups`'],
    'unversioned, group join' => ['PUT', '/fog/group/join', ['ids' => [1], 'imageID' => 2, 'description' => 'changed'], 'SELECT `groupDesc` FROM `groups`'],
    'unversioned, profile edit' => ['PUT', '/fog/regprofile/1', ['imageID' => 2, 'description' => 'changed'], 'SELECT `rpDesc` FROM `regProfiles`'],
] as $what => list($method, $uri, $body, $sql)) {
    $seed(2);
    list($status, $text) = $http($method, $uri, $body, [1]);
    $t->check("$what: the stored image sent back is accepted: $status '{$one($sql)}' " . substr($text, 0, 300), $status < 300 && 'changed' === $one($sql));
}
// One host of the group, or of the list, has another image.
foreach (['/fog/group/1' => ['imageID' => 2], '/fog/host/join' => ['ids' => [1, 2], 'imageID' => 2]] as $uri => $body) {
    $seed(2);
    $pdo->exec('UPDATE `hosts` SET `hostImage` = 3 WHERE `hostID` = 2');
    list($status) = $http('PUT', $uri, $body, [1]);
    $t->check("PUT $uri: an edition that is new to one host changes none: $status '{$one($both)}'", $status >= 400 && '2,3' === $one($both));
}

// ------------------------------------------------------------ 2. the pages

$post = static function (array $case, array $deny) use ($database) {
    $errors = (string)tempnam(sys_get_temp_dir(), 'wea');
    $env = getenv();
    $env['WED_DENY'] = implode(',', $deny);
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--page', $database, (string)json_encode($case)],
        [1 => ['pipe', 'w'], 2 => ['file', $errors, 'w']],
        $pipes,
        null,
        $env
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);
    $error = (string)file_get_contents($errors);
    unlink($errors);
    $answer = json_decode((string)substr((string)strstr($out, 'WEA:'), 4), true);
    // No status: the page ended on its own, so show what it printed.
    return empty($answer['status']) ? [0, substr($out . $error, -600)] : [(int)$answer['status'], (string)$answer['body']];
};
$general = ['host' => 'h1', 'description' => 'changed', 'image' => 'IMG'];
$mass = ['hosts' => ['1', '2'], 'action' => ['image' => 'set'], 'value' => ['image' => 'IMG']];
$form = [
    'regprofile' => 'p', 'slug' => 'p', 'description' => 'changed', 'mask' => 'P-**', 'nextnumber' => '1', 'nextnumbershown' => '1',
    'imageID' => 'IMG', 'enabled' => 'on'
];
$pages = [
    'host create' => [['node' => 'host', 'method' => 'addPost', 'post' => ['host' => 'new', 'mac' => $mac, 'image' => 'IMG']], $newHost, 'IMG'],
    'host General' => [['node' => 'host', 'method' => 'editPost', 'tab' => 'host-general', 'id' => 1, 'post' => $general], $first, 'IMG'],
    'mass edit' => [['node' => 'host', 'method' => 'massEditPost', 'post' => $mass], $both, 'IMG,IMG'],
    'profile create' => [['node' => 'regprofile', 'method' => 'addPost', 'post' => ['regprofile' => 'q', 'slug' => 'q'] + $form], $newProfile, 'IMG'],
    'profile edit' => [['node' => 'regprofile', 'method' => 'editPost', 'tab' => 'regprofile-general', 'id' => 1, 'post' => $form], $profile, 'IMG'],
    'quick registration setting' => [['node' => 'about', 'method' => 'settingsPost', 'post' => ['90001' => 'IMG']], $setting, 'IMG'],
];
foreach ($pages as $what => list($case, $sql, $leaves)) {
    $writer("page, $what", static function ($image, array $deny) use ($post, $fill, $case) {
        return $post($fill($case, (string)$image), $deny);
    }, $sql, $leaves);
}
$hostsTab = static function ($image, $action, $list, array $ids) {
    return ['node' => 'image', 'method' => 'editPost', 'tab' => 'image-host', 'id' => $image, 'post' => [$action => '1', $list => $ids]];
};
$writer('page, Hosts tab of the image', static function ($image, array $deny) use ($post, $hostsTab) {
    // The dispatcher refuses an image out of scope, before this method.
    return in_array($image, $deny, true) ? [403, ''] : $post($hostsTab($image, 'confirmadd', 'additems', ['1', '2']), $deny);
}, $both, 'IMG,IMG', false);
$seed(2);
$pdo->exec('UPDATE `hosts` SET `hostImage` = 3 WHERE `hostID` = 2');
list($status) = $post($hostsTab(2, 'confirmadd', 'additems', ['1', '2']), [1]);
$t->check("page, Hosts tab: new to one host only is refused: $status '{$one($both)}'", 403 === $status && '2,3' === $one($both));
$seed(2);
list($status, $body) = $post($hostsTab(2, 'confirmadd', 'additems', ['1', '2']), [1]);
$t->check("page, Hosts tab: hosts that have it are accepted: $status " . substr($body, 0, 200), $status < 300 && $status > 199 && '2,2' === $one($both));
$seed(2);
list($status, $body) = $post($hostsTab(2, 'confirmdel', 'remitems', ['1']), [1]);
$t->check("page, Hosts tab: a remove is not checked: $status '{$one($both)}' " . substr($body, 0, 200), $status < 300 && $status > 199 && '0,2' === $one($both));

$mass['action']['description'] = 'set';
$mass['value']['description'] = 'changed';
foreach ([
    'host General' => [$pages['host General'][0], 'SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1'],
    'mass edit' => [['node' => 'host', 'method' => 'massEditPost', 'post' => $mass], 'SELECT DISTINCT `hostDesc` FROM `hosts`'],
    'profile edit' => [$pages['profile edit'][0], 'SELECT `rpDesc` FROM `regProfiles`'],
] as $what => list($case, $sql)) {
    $seed(2);
    list($status, $body) = $post($fill($case, '2'), [1]);
    $t->check("page, $what: the stored image sent back is accepted: $status '{$one($sql)}' " . substr($body, 0, 300), $status < 300 && $status > 199 && 'changed' === $one($sql));
}
$seed(2);
list($status) = $post($fill($pages['quick registration setting'][0], '2'), [1]);
$t->check("page, quick registration setting: the stored image is accepted: $status", $status < 300 && $status > 199 && '2' === $one($setting));
$seed(2);
$pdo->exec('UPDATE `hosts` SET `hostImage` = 3 WHERE `hostID` = 2');
list($status) = $post($fill($pages['mass edit'][0], '2'), [1]);
$t->check("page, mass edit: an edition that is new to one host changes none: $status '{$one($both)}'", 403 === $status && '2,3' === $one($both));

// ------------------------------------------------ 3. an import and a restore

$names = [1 => 'Win11 Home', 2 => 'Win11 Pro', 3 => 'Linux'];
$imports = [
    'page, CSV' => static function ($name, array $deny) use ($mac) {
        wedDeny($deny);
        wedCan(...WEA_PERMS);
        return [200, json_encode(Route::importExportPage('host', 'import')->importText("primac,name,imageID\n$mac,new,$name\n", false))];
    },
    'page, JSON' => static function ($name, array $deny) use ($mac) {
        wedDeny($deny);
        wedCan(...WEA_PERMS);
        return [200, json_encode(Route::importExportPage('host', 'import')->importText(json_encode([['primac' => $mac, 'name' => 'new', 'imageID' => $name]]), true))];
    },
];
foreach (['/fog', '/fog/api/v1'] as $base) {
    foreach (['text/csv' => "primac,name,imageID\n$mac,new,%s\n", 'application/json' => '[{"primac": "' . $mac . '", "name": "new", "imageID": "%s"}]'] as $type => $format) {
        $imports["POST $base/host/import, $type"] = static function ($name, array $deny) use ($database, $base, $type, $format) {
            $r = wsafeRequest(__FILE__, $database, 'POST', "$base/host/import", sprintf($format, $name), [
                'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'CONTENT_TYPE' => $type,
                'SNAP_PERMS' => implode(',', WEA_PERMS), 'WED_DENY' => implode(',', $deny)
            ], false);
            return [(int)$r['status'], $r['body']];
        };
    }
}
foreach ($imports as $what => $import) {
    foreach ([
        'both images in scope' => [2, [], '2'], 'the edition only' => [2, [1], '0'], 'the owner only' => [2, [2], '0'],
        'an image that is no edition' => [3, [1, 2], '3'],
    ] as $scope => list($image, $deny, $leaves)) {
        $seed();
        list($status, $body) = $import($names[$image], $deny);
        $t->check(
            "import, $what, $scope: $status '{$one($newHost)}' " . substr((string)$body, 0, 300),
            $leaves === $one($newHost) && ('0' === $leaves) === (false !== strpos((string)$body, 'did not match any Image'))
        );
    }
}

FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$restore = static function ($class, $id, array $deny) use ($one) {
    wedDeny([]);
    wedCan('*');
    Route::deletemass($class, ['id' => [$id]]);
    $entry = (int)$one('SELECT MAX(`doID`) FROM `deletedObjects`');
    wedDeny($deny);
    wedCan('host.*', 'image.*', 'regprofile.*');
    return wedAsk(static function () use ($entry) {
        return RecycleBin::changeObject($entry, true);
    });
};
foreach ([
    'both images in scope' => [2, [], '2,2'], 'the edition only' => [2, [1], '0,2'], 'the owner only' => [2, [2], '0,2'],
    'an image that is no edition' => [3, [1, 2], '3,3'],
] as $scope => list($image, $deny, $leaves)) {
    $seed($image);
    $report = $restore('host', 1, $deny);
    $skipped = array_values(array_filter((array)($report['skipped'] ?? []), static function ($line) {
        return 'image' === $line['type'];
    }));
    $t->check(
        "restore of a host, $scope: '{$one($both)}' " . json_encode($report),
        $leaves === $one($both) && ('0,2' === $leaves ? [['type' => 'image', 'id' => 2, 'reason' => 'scope']] : []) === $skipped
    );
    $seed($image);
    $report = $restore('regprofile', 1, $deny);
    $t->check("restore of a profile, $scope: '{$one($profile)}' " . json_encode($report), $leaves[0] === $one($profile));
}

// -------------------------------------------------- 4. a full registration

$login = bin2hex(random_bytes(8));
$pdo->prepare('UPDATE `users` SET `uPass` = ? WHERE `uId` = 1')->execute([password_hash($login, PASSWORD_DEFAULT)]);
$account = $one('SELECT `uName` FROM `users` WHERE `uId` = 1');
$ip = '198.18.' . mt_rand(0, 255) . '.' . mt_rand(1, 254);
register_shutdown_function(static function () use ($ip) {
    @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fog_auth_ratelimit_' . md5($ip));
});
foreach (['FOG_VERSION' => '1.6.0-snapshot', 'FOG_CHANNEL' => 'snapshot'] as $name => $value) {
    defined($name) || define($name, $value);
}
$register = static function ($image, array $more, array $deny) use ($ip, $mac) {
    wedDeny($deny);
    wedCan(...WEA_PERMS);
    $registration = (new \ReflectionClass(Registration::class))->newInstanceWithoutConstructor();
    foreach (['PriMAC' => $mac, 'MACs' => [], 'macsimple' => str_replace(':', '', $mac), 'description' => 'test'] as $name => $value) {
        $property = new \ReflectionProperty($registration, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($registration, $value);
    }
    // FOS posts these base64-encoded.
    $_POST = array_map('base64_encode', ['host' => 'new', 'imageid' => (string)$image] + $more);
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => $_POST, INPUT_GET => [], INPUT_SERVER => ['REMOTE_ADDR' => $ip]];
    FogTestHarness::setStatic(Registration::class, '_registrant', null);
    $run = new \ReflectionMethod($registration, '_fullReg');
    if (PHP_VERSION_ID < 80100) {
        $run->setAccessible(true);
    }
    ob_start();
    try {
        $run->invoke($registration);
    } finally {
        $out = (string)ob_get_clean();
    }
    return $out;
};
$text = 'Image skipped: it needs a FOG login that may use this image and the image that holds its WIM file. Done, without imaging!';
$good = ['username' => $account, 'password' => $login];
foreach ([
    'no login' => [2, [], [], '0', $text],
    'a wrong password' => [2, ['password' => 'x' . $login] + $good, [], '0', $text],
    'a login with both images in scope' => [2, $good, [], '2', 'Done, without imaging!'],
    'a login with the edition only' => [2, $good, [1], '0', $text],
    'a login with the owner only' => [2, $good, [2], '0', $text],
    'no login, an image that is no edition' => [3, [], [], '3', 'Done, without imaging!'],
    'no login, the owner itself' => [1, [], [], '1', 'Done, without imaging!'],
    'no login, no image' => ['', [], [], '0', 'Done, without imaging!'],
] as $who => list($image, $more, $deny, $leaves, $want)) {
    $seed();
    $out = $register($image, $more, $deny);
    $t->check("full registration, $who: '{$one($newHost)}' $out", $leaves === $one($newHost) && $want === $out);
}

$t->finish();
