<?php
/**
 * The deploy form does not offer "Update firmware first" for a WIM image
 * (#3674).
 *
 * THE FAILURE. The box showed on a WIM deploy form. A ticked box was then
 * refused with "WIM tasks do not support firmware-first deploys." by
 * ImagingEngine::taskRefusal().
 *
 * THE RULE. The form follows the image it deploys to every host when it
 * knows one. Else it hides the box only when every host has a WIM image. A
 * form that was not sent every host keeps the box, and the server refuses.
 *
 * Drives the real HostManagement::deploy(), HostManagement::deployMulti() and
 * GroupManagement::deploy() in a child process each, against a fake database.
 *
 * Usage: php tests/firmware-first-wim-form.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\User;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

const WIMFORM_WIM = 7;
const WIMFORM_WIM_TWO = 8;
const WIMFORM_PARTCLONE = 9;

FogTestHarness::boot('firmware-first-wim-form');
$db = FogTestHarness::fakeDb();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';

/**
 * One database row: every column of the table, '' unless named.
 *
 * @param array  $manifest the schema manifest
 * @param string $table    the table
 * @param array  $values   the columns to set
 *
 * @return array
 */
function wimFormRow(array $manifest, $table, array $values)
{
    $row = array_fill_keys(array_keys($manifest['tables'][$table]['columns']), '');
    return array_merge($row, $values);
}

// --- child mode: one form ---------------------------------------------------

if (isset($argv[1])) {
    $case = json_decode($argv[1], true);
    // hosts: id => [image id, pending]
    $hosts = $case['hosts'];
    $db->responder = function ($sql, $params) use ($manifest, $hosts) {
        if (!preg_match('/^\s*SELECT\b.*?\bFROM `(\w+)`/is', $sql, $m)) {
            return null;
        }
        $table = $m[1];
        $wanted = array_map('intval', array_filter((array)$params, 'is_numeric'));
        $rows = [];
        if ('hosts' === $table) {
            foreach ($hosts as $id => list($image, $pending)) {
                if (($wanted && !in_array($id, $wanted, true))
                    || ($pending && false !== strpos($sql, '`hostPending`'
                        . ' IN'))
                ) {
                    continue;
                }
                $rows[] = wimFormRow($manifest, 'hosts', [
                    'hostID' => $id, 'hostName' => 'h' . $id,
                    'hostImage' => $image, 'hostPending' => (int)$pending,
                ]);
            }
        } elseif ('images' === $table) {
            foreach ([WIMFORM_WIM => 'wim', WIMFORM_WIM_TWO => 'wim',
                WIMFORM_PARTCLONE => 'partclone'] as $id => $engine) {
                if ($wanted && !in_array($id, $wanted, true)) {
                    continue;
                }
                $rows[] = wimFormRow($manifest, 'images', [
                    'imageID' => $id, 'imageName' => $engine . $id,
                    'imageEnabled' => 1, 'imageEngine' => $engine,
                    'imagePath' => 'p' . $id, 'imageTypeID' => 1,
                    'imagePartitionTypeID' => 1, 'imageOSID' => 9,
                ]);
            }
        } elseif ('taskTypes' === $table) {
            $rows[] = wimFormRow($manifest, 'taskTypes', [
                'ttID' => 1, 'ttName' => 'Deploy', 'ttType' => 'fog',
                'ttIsAccess' => 'both', 'ttIsAdvanced' => 0, 'ttIcon' => 'list',
            ]);
        } elseif ('groupMembers' === $table) {
            foreach (array_keys($hosts) as $id) {
                $rows[] = ['gmID' => $id, 'gmHostID' => $id, 'gmGroupID' => 3];
            }
        } else {
            return null;
        }
        if (false !== stripos($sql, 'SELECT COUNT')) {
            $n = count($rows);
            return [['total' => $n, 'cnt' => $n, 0 => $n]];
        }
        return false !== strpos($sql, '=:id') ? ($rows[0] ?? []) : $rows;
    };
    // Route::getList() reads through prepare(). The one host list the forms
    // ask for is GroupManagement::sharedMemberImageID()'s, of approved hosts.
    $approved = array_values(array_filter($hosts, static function ($host) {
        return !$host[1];
    }));
    $db->pdo->rowCount = $db->pdo->countValue = count($approved);
    $db->pdo->rowFactory = static function ($columns, $n) use ($approved) {
        $row = FogFakePdo::defaultRow($columns, $n);
        if (array_key_exists('hostImage', $row)) {
            $row['hostImage'] = $approved[$n - 1][0];
        }
        return $row;
    };
    $user = (new User())->set('id', 3)->set('name', 'admin');
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    FogTestHarness::setStatic('Authorization', 'FOGUser', $user);
    $GLOBALS['currentUser'] = $user;
    FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy', 30 => 'Firmware Update']);
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [
        'FOG_FIRMWARE_WITH_DEPLOY' => ['value' => $case['setting'], 'ts' => time()],
    ]);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    $GLOBALS['type'] = 1;
    $GLOBALS['id'] = 3;
    $_SERVER['REQUEST_METHOD'] = 'GET';

    ob_start();
    register_shutdown_function(function () {
        $json = json_decode((string)ob_get_clean(), true);
        echo 'MARKER ' . json_encode([
            'msg' => $json['msg'] ?? '',
            'error' => $json['error'] ?? '',
        ]) . "\n";
    });
    FogTestHarness::markVerdict();
    $obj = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $obj->setAccessible(true);
    if ('host' === $case['form']) {
        $page = (new \ReflectionClass(HostManagement::class))
            ->newInstanceWithoutConstructor();
        $host = (new Host())->set('id', 12)->set('name', 'h12')
            ->set('pending', 0)->set('imageID', $hosts[12][0])
            ->set('imagename', new \FOG\Items\Image($hosts[12][0]));
        $obj->setValue($page, $host);
        $page->deploy();
    } elseif ('multi' === $case['form']) {
        $GLOBALS['filter_input_fixture'] = [INPUT_GET => [
            'count' => (string)$case['count'],
            'hosts' => array_keys($hosts),
        ]];
        (new \ReflectionClass(HostManagement::class))
            ->newInstanceWithoutConstructor()->deployMulti();
    } else {
        $page = (new \ReflectionClass(GroupManagement::class))
            ->newInstanceWithoutConstructor();
        $group = (new Group())->set('id', 3)->set('name', 'g')
            ->set('hosts', array_keys($hosts));
        $obj->setValue($page, $group);
        $page->deploy();
    }
    FogTestHarness::verdict(0);
}

// --- parent -----------------------------------------------------------------

$t = new FogChecks();

/**
 * Whether the form offers the box. A form that did not render fails the test.
 *
 * @param FogChecks $t       the checks
 * @param string    $label   the case
 * @param string    $form    host, multi or group
 * @param array     $hosts   id => [image id, pending]
 * @param bool      $offered whether the box is expected
 * @param string    $setting FOG_FIRMWARE_WITH_DEPLOY
 * @param int|null  $count   the selection size sent to the multi-host form
 *
 * @return void
 */
function wimFormCheck($t, $label, $form, array $hosts, $offered, $setting = 'never', $count = null)
{
    $case = json_encode([
        'form' => $form, 'hosts' => $hosts, 'setting' => $setting,
        'count' => $count ?? count($hosts),
    ]);
    $out = (string)shell_exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' '
        . escapeshellarg($case) . ' 2>&1'
    );
    preg_match('/^MARKER (.*)$/m', $out, $m);
    $result = json_decode($m[1] ?? '', true);
    $msg = (string)($result['msg'] ?? '');
    // "wol" is on every deploy form: it proves the options rendered.
    $rendered = false !== strpos($msg, 'name="wol"');
    $has = false !== strpos($msg, 'name="firmwarefirst"');
    $t->check(
        "$label: the box is " . ($offered ? 'offered' : 'not offered')
        . ($rendered ? '' : ' -- the form did not render: ' . substr($out, 0, 600)),
        $rendered && $has === $offered
    );
}

$wim = [WIMFORM_WIM, 0];
$wimTwo = [WIMFORM_WIM_TWO, 0];
$pc = [WIMFORM_PARTCLONE, 0];
$none = [0, 0];

wimFormCheck($t, 'host, WIM image', 'host', [12 => $wim], false);
wimFormCheck($t, 'host, WIM image, before every deploy', 'host', [12 => $wim], false, 'before');
wimFormCheck($t, 'host, Partclone image', 'host', [12 => $pc], true);
wimFormCheck($t, 'host, Partclone image, before every deploy', 'host', [12 => $pc], true, 'before');

wimFormCheck($t, 'group, one shared WIM image', 'group', [12 => $wim, 13 => $wim], false);
wimFormCheck($t, 'group, two different WIM images', 'group', [12 => $wim, 13 => $wimTwo], false);
wimFormCheck($t, 'group, WIM and Partclone', 'group', [12 => $wim, 13 => $pc], true);
wimFormCheck($t, 'group, WIM and no image', 'group', [12 => $wim, 13 => $none], true);
// The form preselects the image of the approved hosts, so it follows it.
wimFormCheck($t, 'group, WIM preselected over a pending Partclone host', 'group', [12 => $wim, 13 => [WIMFORM_PARTCLONE, 1]], false);
wimFormCheck($t, 'group, Partclone preselected', 'group', [12 => $pc, 13 => $pc], true);

wimFormCheck($t, 'host list, every selected host has a WIM image', 'multi', [12 => $wim, 13 => $wimTwo], false);
wimFormCheck($t, 'host list, WIM and Partclone', 'multi', [12 => $wim, 13 => $pc], true);
wimFormCheck($t, 'host list, a sample of the selection', 'multi', [12 => $wim, 13 => $wim], true, 'never', 500);

$t->finish();
