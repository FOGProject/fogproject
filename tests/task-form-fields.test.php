<?php
/**
 * The schedule fields of the create-task form (#3385).
 *
 * The REAL HostManagement::deploy() and deployMulti() render the form against
 * a fake database. tests/lib/task-form-fields.js then loads each form into
 * jsdom with jQuery, the real scripts and the real cron plugin, and drives it
 * with real events. It skips when node or jsdom is missing, and fails then
 * when CI is set.
 *
 * Usage: php tests/task-form-fields.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

use FOG\Items\TaskType;

FogTestHarness::boot('task-form-fields');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'task-form')
    ->set('password', 'x');
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
define('FOG_VERSION', 'test');
define('FOG_BCACHE_VER', 'test');

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$row = function ($table, array $values) use ($manifest) {
    $blank = [];
    foreach ($manifest['tables'][$table]['columns'] as $column => $type) {
        $blank[$column] = '';
    }
    return array_merge($blank, $values);
};
$db->responder = function ($sql, $params) use ($row) {
    $params = (array)$params;
    if (false !== strpos($sql, 'FROM `taskTypes`')) {
        // The id asked for: the form's own type, or the Firmware Update
        // type that the permission check loads.
        $asked = reset($params);
        if (is_array($asked)) {
            $asked = reset($asked);
        }
        $id = (int)$asked ?: (int)($GLOBALS['type'] ?? 0);
        $type = function ($id) use ($row) {
            return $row('taskTypes', [
                'ttID' => $id, 'ttName' => 'type ' . $id, 'ttIcon' => 'arrow-down',
                'ttType' => 'fog', 'ttIsAdvanced' => '0', 'ttIsAccess' => 'both'
            ]);
        };
        // load() reads one row. A list query reads every type, which is
        // also what makes 'tasktype.<id>' a permission that exists.
        return 0 === strpos($sql, 'SELECT `taskTypes`.*')
            ? $type($id)
            : array_map($type, range(1, 32));
    }
    if (false !== strpos($sql, 'FROM `images`')) {
        $image = $row('images', [
            'imageID' => 10, 'imageName' => 'img', 'imagePath' => 'img',
            'imageEnabled' => '1', 'imageTypeID' => 1, 'imageOSID' => 1
        ]);
        // The image select asks for the IDs of the Partclone images.
        return 0 === strpos($sql, 'SELECT `imageID`') ? [$image] : $image;
    }
    return null;
};

/*
 * A child renders one form: deploy() and deployMulti() answer and exit.
 *
 * argv: form <method> <task type> <setting that is on, or ->
 */
if ('form' === ($argv[1] ?? '')) {
    $GLOBALS['type'] = (int)$argv[3];
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'add';
    $settings = [];
    foreach (['FOG_TASKING_ADV_DEBUG_ENABLED', 'FOG_TASKING_ADV_SHUTDOWN_ENABLED',
        'FOG_TASKING_ADV_WOL_ENABLED'
    ] as $key) {
        $settings[$key] = ['value' => $key === ($argv[4] ?? '') ? '1' : '0', 'ts' => time()];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $settings);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    $GLOBALS['filter_input_fixture'][INPUT_GET] = ['count' => '2'];
    $page = new \FOG\Pages\HostManagement();
    $host = (new \FOG\Items\Host())->set('id', 12)->set('name', 'h')
        ->set('imageID', 10)
        ->set('imagename', new \FOG\Items\Image(10));
    $prop = new \ReflectionProperty($page, 'obj');
    $prop->setAccessible(true);
    $prop->setValue($page, $host);
    register_shutdown_function(function () {
        FogTestHarness::markVerdict();
    });
    $page->{$argv[2]}();
    exit;
}

$t = new FogChecks();

$render = function ($method, $type, $setting = '-') use ($t) {
    $out = (string)shell_exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' form '
        . escapeshellarg($method) . ' ' . (int)$type . ' '
        . escapeshellarg($setting) . ' 2>/dev/null'
    );
    $answer = json_decode($out, true);
    $t->check(
        "$method renders the form of task type $type: "
        . (isset($answer['msg']) ? 'ok' : substr($out, 0, 400)),
        isset($answer['msg'])
    );
    return (string)($answer['msg'] ?? '');
};

$forms = [
    'deploy' => $render('deploy', TaskType::DEPLOY),
    'debugdefault' => $render(
        'deploy',
        TaskType::DEPLOY,
        'FOG_TASKING_ADV_DEBUG_ENABLED'
    ),
    // All Snapins starts no FOS, so it has no Debug Task box.
    'nodebug' => $render('deploy', TaskType::ALL_SNAPINS),
    'multicast' => $render('deploy', TaskType::MULTICAST),
    // The host list's form for several hosts has no schedule fields.
    'many' => $render('deployMulti', TaskType::DEPLOY),
    'manymulticast' => $render('deployMulti', TaskType::MULTICAST)
];

// The page half calls $.wireTaskSchedule() itself. Without the call in a real
// page, the cron widget never fills its five required inputs.
foreach ([
    'fog.common.js' => 'groupDeployForm',
    'host/fog.host.edit.js' => 'hostDeployForm',
    'task/fog.task.list.js' => 'hostDeployForm'
] as $script => $form) {
    $source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/js/fog/' . $script);
    $filled = strpos($source, "$('#task-form-holder').html(");
    $t->check(
        "$script wires the schedule of the form it puts in the task modal",
        false !== $filled && false !== strpos($source, "$.wireTaskSchedule($($form));", $filled)
    );
}

$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    if (getenv('CI')) {
        $t->check('node is installed', false);
    } else {
        echo "SKIP: node is not installed; the page half did not run\n";
    }
    $t->finish();
}
$file = tempnam(sys_get_temp_dir(), 'taskform');
file_put_contents($file, json_encode($forms, JSON_INVALID_UTF8_SUBSTITUTE));
passthru(
    escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/lib/task-form-fields.js')
    . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(dirname(__DIR__)),
    $status
);
unlink($file);
$t->check('the page half passed in jsdom (see its FAIL lines)', 0 === $status);
$t->finish();
