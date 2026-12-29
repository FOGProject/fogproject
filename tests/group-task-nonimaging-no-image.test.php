<?php
/**
 * A group task of a non-imaging type needs no host with an image (#2755).
 *
 * GroupManagement::deployPost() refused every task type except a deploy with
 * "No hosts are assigned an image" when no member had an image, Wake-Up and
 * Inventory included. Only an imaging type needs one, as in
 * HostManagement::deployPost().
 *
 * Rules pinned, each through the real deployPost() on a group of two members
 * (hosts 1 and 2) with the database faked, signed in as an admin:
 *
 *   - Wake-Up (14), instant or scheduled, members with no image: not refused
 *     for want of an image;
 *   - Inventory (10), members with no image: the same;
 *   - a deploy type (1) with no image picked and members with no image: still
 *     refused, with the "Select an image to deploy" message it always gave;
 *   - a capture type (2) with no image on any member: still refused with
 *     "No hosts are assigned an image" (the imaging arm keeps its check).
 *
 * deployPost() answers through jsonSend(), which exits, so each case runs in a
 * child of this file.
 *
 * Usage: php tests/group-task-nonimaging-no-image.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Group;
use FOG\Items\User;
use FOG\Pages\GroupManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

const NOIMG_MSG = 'No hosts are assigned an image';

FogTestHarness::boot('group-task-nonimaging-no-image');
$db = FogTestHarness::fakeDb();
$db->responder = function ($sql, $params) {
    $bare = [];
    foreach ($params as $name => $value) {
        $bare[ltrim((string)$name, ':')] = $value;
    }
    // The host list's group names, asked for by Route::getList('host').
    if (0 === strpos($sql, 'SELECT `groupID`,`groupName` FROM `groups`')) {
        return [['groupID' => 9, 'groupName' => 'lab']];
    }
    // The members that exist and are not pending, none with an image.
    if (false !== strpos($sql, 'FROM `hosts`')) {
        $out = [];
        foreach ($bare as $name => $value) {
            if (0 === strpos($name, 'where_0_')) {
                $out[] = [
                    'hostID' => (int)$value, 'hostName' => 'h' . $value,
                    'hostImage' => 0
                ];
            }
        }
        return $out;
    }
    // The task type a query names: its first bound number.
    if (false !== strpos($sql, 'FROM `taskTypes`')) {
        $id = 4;
        foreach (['where_0', 'id', 'where_0_0'] as $key) {
            if (isset($bare[$key]) && is_numeric($bare[$key])) {
                $id = (int)$bare[$key];
                break;
            }
        }
        if (0 === strpos($sql, 'SELECT `ttID` FROM `taskTypes`')) {
            return [['ttID' => $id]];
        }
        return [
            'ttID' => $id, 'ttName' => 'type' . $id,
            'ttDescription' => '', 'ttIcon' => 'list',
            'ttKernel' => '', 'ttKernelArgs' => '', 'ttType' => 'fog',
            'ttIsAdvanced' => 0, 'ttIsAccess' => 'both', 'ttInitrd' => ''
        ];
    }
    if (false !== strpos($sql, 'FROM `groupMembers`')) {
        return [
            ['gmHostID' => 1, 'gmGroupID' => 9],
            ['gmHostID' => 2, 'gmGroupID' => 9]
        ];
    }
    if (false !== strpos($sql, 'FROM `groups`')) {
        return [
            'groupID' => 9, 'groupName' => 'lab', 'groupBuilding' => 0,
            'groupCreateBy' => '', 'groupDateTime' => '', 'groupDesc' => '',
            'groupExpectedHosts' => 0, 'groupAutoSpeedSplit' => 0,
            'groupInit' => '', 'groupKernel' => '', 'groupKernelArgs' => '',
            'groupOrder' => '', 'groupPrimaryDisk' => ''
        ];
    }
    return null;
};
$db->pdo->countValue = 0;
// Route::getList('host') reads through prepare(), not the responder: two
// member rows, each with no image.
$db->pdo->rowCount = 2;
$db->pdo->rowFactory = function ($columns, $n) {
    $row = FogFakePdo::defaultRow($columns, $n);
    if (array_key_exists('hostImage', $row)) {
        $row['hostImage'] = 0;
    }
    return $row;
};

// An admin: the '*' permission, so no boundary and no task type refusal.
$user = new User();
$user->set('id', 3)->set('name', 'admin');
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
FogTestHarness::setStatic('Authorization', 'FOGUser', $user);
$GLOBALS['currentUser'] = $user;
FogTestHarness::setStatic(
    'Authorization',
    '_taskTypes',
    [1 => 'Deploy', 2 => 'Capture', 10 => 'Inventory', 14 => 'Wake-Up']
);
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);

// --- child mode: GroupManagement::deployPost() -----------------------------

// argv[2] is the task type id, argv[3] the scheduleType. The child prints the
// status code and the body at shutdown.
if ('deploy' === ($argv[1] ?? '')) {
    global $type;
    $type = (int)$argv[2];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $post = [
        'scheduleType' => (string)$argv[3],
        'scheduleSingleTime' => date('Y-m-d H:i', time() + 86400)
    ];
    $_POST = $post;
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => $post];
    $page = new GroupManagement();
    $p = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $p->setAccessible(true);
    $group = new Group();
    $group->set('id', 9)->set('name', 'lab')->set('hosts', [1, 2]);
    $p->setValue($page, $group);
    register_shutdown_function(function () {
        echo "\nCODE=" . http_response_code() . "\n";
    });
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->deployPost();
    FogTestHarness::verdict(0);
}

/**
 * Runs the real deployPost() in a child process.
 *
 * @param int    $typeID the task type id
 * @param string $kind   the scheduleType: instant or single
 *
 * @return array [HTTP status, raw output]
 */
function nonImagingDeploy($typeID, $kind)
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' deploy ' . (int)$typeID . ' ' . escapeshellarg($kind) . ' 2>&1';
    $out = (string)shell_exec($cmd);
    preg_match('/CODE=(\d+)/', $out, $code);
    return [isset($code[1]) ? (int)$code[1] : -1, $out];
}

$t = new FogChecks();

foreach ([[14, 'instant', 'Wake-Up instant'],
    [14, 'single', 'Wake-Up scheduled'],
    [10, 'instant', 'Inventory instant'],
    [10, 'single', 'Inventory scheduled']] as list($id, $kind, $label)) {
    list($status, $raw) = nonImagingDeploy($id, $kind);
    $ok = $t->check(
        "$label with no member image is not refused for want of an image",
        false === strpos($raw, NOIMG_MSG) && 201 === $status
    );
    if (!$ok) {
        fwrite(STDERR, "$label answered $status: " . substr($raw, 0, 400) . "\n");
    }
}

list(, $raw) = nonImagingDeploy(1, 'instant');
$t->check(
    'deploy with no image picked is still refused (Select an image)',
    false !== strpos($raw, 'Select an image to deploy')
    && false === strpos($raw, NOIMG_MSG)
);

list(, $raw) = nonImagingDeploy(2, 'instant');
$t->check(
    'capture with no member image is still refused for want of an image',
    false !== strpos($raw, NOIMG_MSG)
);

$t->finish();
