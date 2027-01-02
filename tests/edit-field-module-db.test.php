<?php
/**
 * Each input on the form of a client module writes its own value and nothing
 * else (#2748, #4043).
 *
 * The General form of a module (name, description, short name, default) is
 * gone: "Agent/Client Settings" has one form for each module, and the default
 * is one of its two check boxes. This test drives the forms that the real page
 * draws, against a real server, with every module on and every module off:
 *
 * - the form as rendered writes nothing;
 * - "Module Enabled", changed alone, writes the setting of that module, and no
 *   other setting and no module;
 * - "Enabled by Default", changed alone, writes the default of that module,
 *   and no other column, module or setting;
 * - the fields of the old General form, sent to its old address, write nothing.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_module_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-module-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field module DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('module');
$t = new FogChecks();

/**
 * The real settings page, stubbed as EfdPageStub says.
 */
class EfmSettingsPage extends \FOG\Pages\ServiceConfigurationPage
{
    use EfdPageStub;
}
/**
 * The real module page, stubbed the same way.
 */
class EfmModulePage extends \FOG\Pages\ModuleManagement
{
    use EfdPageStub;
}

// Short name => the setting that turns the module on.
$modules = [
    'autologout' => 'FOG_CLIENT_AUTOLOGOFF_ENABLED',
    'certificates' => 'FOG_CLIENT_CERTIFICATES_ENABLED',
    'hostnamechanger' => 'FOG_CLIENT_HOSTNAMECHANGER_ENABLED',
    'hostregister' => 'FOG_CLIENT_HOSTREGISTER_ENABLED',
    'powermanagement' => 'FOG_CLIENT_POWERMANAGEMENT_ENABLED',
    'printermanager' => 'FOG_CLIENT_PRINTERMANAGER_ENABLED',
    'snapinclient' => 'FOG_CLIENT_SNAPIN_ENABLED',
    'software' => 'FOG_CLIENT_SOFTWARE_ENABLED',
    'taskreboot' => 'FOG_CLIENT_TASKREBOOT_ENABLED',
    'usertracker' => 'FOG_CLIENT_USERTRACKER_ENABLED',
];
// The other settings of the forms, at values that a save keeps as they are.
$others = [
    'FOG_CLIENT_AUTOLOGOFF_MIN' => '30',
    'FOG_CLIENT_AUTOLOGOFF_WARN' => '45',
    'FOG_SOFTWARE_DRIFT_INTERVAL' => '3600',
    'FOG_SOFTWARE_CHOCO_BOOTSTRAP_URL' => 'https://pkg.example/install.ps1',
    'FOG_SOFTWARE_CHOCO_NUPKG_URL' => 'https://pkg.example/choco.nupkg',
];
$seed = static function ($on) use ($pdo, $modules, $others) {
    efdClear($pdo, ['modules', 'globalSettings']);
    $module = $pdo->prepare('INSERT INTO `modules` (`id`, `name`, `short_name`, `description`, `default`) VALUES (?, ?, ?, ?, ?)');
    $setting = $pdo->prepare(
        'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES (?, ?, ?, ?)'
    );
    $id = 0;
    foreach ($modules as $short => $name) {
        // A display name that is not the short name: nothing may look it up.
        $module->execute([++$id, "Shown as $id", $short, 'original description', $on]);
        $setting->execute([$name, '', (string)$on, 'c']);
    }
    foreach ($others as $name => $value) {
        $setting->execute([$name, '', $value, 'c']);
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};
/** Every value a save could write, as "short.column" or the setting's name. */
$state = static function () use ($pdo, $modules) {
    $out = $pdo->query('SELECT `settingKey`, `settingValue` FROM `globalSettings`')->fetchAll(\PDO::FETCH_KEY_PAIR);
    $keys = array_keys($modules);
    foreach ($pdo->query('SELECT * FROM `modules` ORDER BY `id`')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $short = $keys[(int)$row['id'] - 1];
        foreach ($row as $column => $value) {
            $out["$short.$column"] = $value;
        }
    }
    return $out;
};
/** The fields that a browser posts for the form of a module, as drawn. */
$drawn = static function ($number, $short) {
    efdRequest('service', '', []);
    $GLOBALS['id'] = $number;
    ob_start();
    (new EfmSettingsPage())->overviewPane();
    $forms = efdForms(efdParse((string)ob_get_clean()), 'service');
    $fields = [];
    foreach ($forms as list($tab, $form)) {
        if ("service-$short" === $tab) {
            $fields = efdDefaults(efdElements($form));
        }
    }
    return $fields;
};
$save = static function ($short, array $fields) {
    return efdPost(EfmSettingsPage::class, 'service', "service-$short", $fields + ['update' => '']);
};

foreach ([1, 0] as $on) {
    // Not $id: that global is the ID of the request.
    $number = 0;
    foreach ($modules as $short => $setting) {
        $number++;
        $what = "$short, all " . ($on ? 'on' : 'off');
        $seed($on);
        $before = $state();
        $fields = $drawn($number, $short);
        $t->check(
            "$what: the form is drawn, with its two check boxes " . ($on ? 'ticked' : 'not ticked') . ': ' . json_encode($fields),
            count($fields) > 0 && (bool)$on === isset($fields['isEnabled']) && (bool)$on === isset($fields['isDefault'])
        );
        list($status, $error) = $save($short, $fields);
        $t->check(
            "$what: the form as rendered writes nothing: $status $error " . json_encode(array_diff_assoc($state(), $before)),
            202 === $status && $before === $state()
        );
        foreach (['isEnabled' => $setting, 'isDefault' => "$short.default"] as $input => $writes) {
            $seed($on);
            $changed = $fields;
            if ($on) {
                unset($changed[$input]);
            } else {
                $changed[$input] = 'on';
            }
            list($status, $error) = $save($short, $changed);
            $diff = array_diff_assoc($state(), $before);
            $t->check(
                "$what: $input, changed alone, writes only $writes: $status $error " . json_encode($diff),
                202 === $status && [$writes => (string)(1 - $on)] === array_map('strval', $diff)
            );
        }
    }
}

// The old General form, sent by an old browser tab or by a script.
$seed(1);
$before = $state();
foreach (['module-general', ''] as $tab) {
    list($status) = efdPost(EfmModulePage::class, 'module', $tab, [
        'module' => 'renamed', 'description' => 'changed', 'shortname' => 'changed', 'update' => ''
    ]);
    $t->check("the old General form, tab '$tab', is 404 and writes nothing, got $status", 404 === $status && $before === $state());
}

$t->finish();
