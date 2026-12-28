<?php
/**
 * Agent/Client Settings shows its name once, and a schema step takes "on this
 * specific host" out of the built-in module descriptions (#4077).
 *
 * THE RISK. A title equal to the page name draws the same text twice. A step
 * with a wrong short name leaves that module's text as it was, and a step
 * without the LIKE guard rewrites a text that an administrator wrote.
 *
 * WHAT THIS PINS, by reading the page sources and loading the step file. No
 * database, never skipped. tests/client-settings-texts-db.test.php runs the
 * step.
 *
 * Usage: php tests/client-settings-title-and-texts.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('client-settings-title-and-texts');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$page = (string)file_get_contents($web . '/src/Base/ClientModulesPage.php');
preg_match_all('/\$this->title = (.*);/', $page, $titles);
$t->check(
    'the page sets one title, the subtitle text: ' . json_encode($titles[1]),
    ["_('Settings and hosts of each client module')"] === $titles[1]
);
foreach (['ServiceConfigurationPage', 'ModuleManagement'] as $class) {
    $source = (string)file_get_contents("$web/src/Pages/$class.php");
    $t->check(
        "$class keeps the name Agent/Client Settings",
        false !== strpos($source, "\$this->name = _('Agent/Client Settings');")
    );
}

$id = 'gh4077-module-description-text';
$file = "$web/commons/schema-named/$id.php";
$t->check('the schema step exists', is_file($file));
if (is_file($file)) {
    $step = require $file;
    $t->check('the step ID is the file name', $id === $step['id']);
    $t->check('the step requires no other step', [] === $step['requires']);
    $names = [
        'autologout', 'snapinclient', 'hostregister', 'hostnamechanger',
        'printermanager', 'taskreboot', 'usertracker', 'powermanagement',
        'software',
    ];
    $want = 'UPDATE `modules` SET `description` = '
        . "REPLACE(`description`, ' on this specific host', '') "
        . "WHERE `short_name` IN ('" . implode("','", $names) . "') "
        . "AND `description` LIKE 'This setting will enable or disable the % "
        . 'module on this specific host. If the module is globally disabled, '
        . "this setting is ignored.'";
    $sql = $step['run']();
    $t->check(
        'the step is one statement, for the stock text of the nine modules: ' . json_encode($sql),
        [$want] === $sql
    );
}

$t->finish();
