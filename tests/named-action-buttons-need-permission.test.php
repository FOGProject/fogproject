<?php
/**
 * A button that posts to its own sub shows only to a user whom that post
 * accepts: Delete on an edit page, Create New on an association tab, the FOS
 * secret buttons, Add rule, Request PIN and the pending host and MAC lists.
 * The controls that a page draws once, and the data attributes that tell a
 * script which row controls to draw, are in the table at the end. The scripts
 * themselves are in row-controls-need-permission.test.sh.
 *
 * Usage: php tests/named-action-buttons-need-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Base\FOGPage;
use FOG\Items\Image;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('named-action-buttons-need-permission');
$db = FogTestHarness::fakeDb();
// These queries go to the PDO handle, so the responder does not see them, and
// the default row has the wrong shape for them. The SSH key queries use
// aliases, so the fake keeps each alias in the name of its column.
$db->pdo->rowFactory = static function (array $columns, $n) {
    return preg_match('/\biaGeneration\b|\bniSshHostKeys\b|\bnskNewTime\b/', implode(' ', $columns))
        ? null
        : FogFakePdo::defaultRow($columns, $n);
};
// A PHP warning fails the test. PHP 7.4 calls some of them notices, and
// init.php hides notices, so this looks at E_WARNING to see an "@".
$warnings = [];
set_error_handler(static function ($level, $message, $file, $line) use (&$warnings) {
    if (error_reporting() & E_WARNING) {
        $warnings["$message in $file:$line"] = true;
    }
    return false;
}, E_WARNING | E_NOTICE);
// The kernel page picks its default FOS channel from the version.
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.9.0-test');
}

$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy']);

$as = static function ($node, $sub, array $perms) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
};
$page = static function ($class, $method) {
    $page = (new \ReflectionClass('FOG\\Pages\\' . $class))
        ->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(FOGPage::class, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, (new Image())->set('id', 7));
    ob_start();
    $page->$method();
    return ob_get_clean();
};
$has = static function ($html, $id) {
    return false !== strpos($html, "id=\"$id\"");
};

$t = new FogChecks();

// Delete on an edit page takes the delete right, not the edit right.
foreach (['image', 'storagenode', 'host'] as $node) {
    foreach (
        [
            'view and edit' => [["$node.view", "$node.edit"], true],
            'view and delete' => [["$node.view", "$node.delete"], false],
            'full access' => [['*'], false]
        ] as $label => list($perms, $hidden)
    ) {
        $as($node, 'edit', $perms);
        $html = FOGPage::makeButton('general-delete', 'x', 'btn');
        $t->check(
            "$node, $label: Delete",
            $hidden === (false !== strpos($html, 'd-none'))
        );
    }
}

// Create New X also needs the edit of the page that holds the tab.
foreach (
    [
        'create only' => [['host.view', 'group.create'], false],
        'edit only' => [['host.view', 'host.edit'], false],
        'edit and create' => [['host.view', 'host.edit', 'group.create'], true]
    ] as $label => list($perms, $shown)
) {
    $as('host', 'edit', $perms);
    $buttons = '';
    $modal = FOGPage::renderAssocCreate('host-group', 'group', $buttons, 7);
    $t->check("Create New, $label: button", $shown === $has($buttons, 'host-group-create'));
    $t->check("Create New, $label: modal", $shown === ('' !== $modal));
}

// FOS secrets: Add secret takes create, Replace value takes edit.
foreach (
    [
        [['fossecret.view'], false, false, false],
        [['fossecret.view', 'fossecret.create'], true, false, true],
        [['fossecret.view', 'fossecret.edit'], false, true, true],
        [['*'], true, true, true]
    ] as list($perms, $add, $replace, $form)
) {
    $as('fossecret', 'list', $perms);
    $html = $page('FosSecretManagement', 'index');
    $label = implode(' ', $perms);
    $t->check("$label: Add secret", $add === $has($html, 'fossecret-add'));
    $t->check("$label: Replace value", $replace === $has($html, 'fossecret-replace'));
    $t->check("$label: the form", $form === $has($html, 'fossecret-value'));
}

// Add rule posts to addrule, which takes create.
foreach (
    [
        [['hardwaremodel.view', 'hardwaremodel.edit'], false],
        [['hardwaremodel.view', 'hardwaremodel.create'], true]
    ] as list($perms, $shown)
) {
    $as('hardwaremodel', 'edit', $perms);
    $html = $page('HardwareModelManagement', 'hardwaremodelRules');
    $t->check(
        implode(' ', $perms) . ': Add rule',
        $shown === $has($html, 'hardwaremodel-rule-add')
    );
}

// Request PIN also needs the Deploy task type.
foreach (
    [
        [['image.view', 'task.task'], false],
        [['image.view', 'tasktype.1'], false],
        [['image.view', 'task.task', 'tasktype.1'], true]
    ] as list($perms, $shown)
) {
    $as('image', 'edit', $perms);
    $html = $page('ImageManagement', 'imageBootPin');
    $t->check(
        implode(' ', $perms) . ': Request PIN',
        $shown === $has($html, 'image-request-pin')
    );
}

// Pending hosts and pending MACs.
foreach (
    [
        [['host.view'], false, false],
        [['host.view', 'host.edit'], true, false],
        [['host.view', 'host.delete'], false, true],
        [['*'], true, true]
    ] as list($perms, $edit, $delete)
) {
    $label = implode(' ', $perms);
    $as('host', 'pending', $perms);
    $html = $page('HostManagement', 'pending');
    $t->check("$label: approve hosts", $edit === $has($html, 'approve'));
    $t->check("$label: delete hosts", $delete === $has($html, 'delete'));
    $as('host', 'pendingMacs', $perms);
    $html = $page('HostManagement', 'pendingMacs');
    foreach (['approve', 'approveAll', 'delete'] as $id) {
        $t->check("$label: MAC $id", $edit === $has($html, $id));
    }
}

/** Draws one method, public or not, with the page state its caller sets. */
$render = static function ($class, $method, array $args = [], array $props = []) {
    $ref = new \ReflectionClass('FOG\\Pages\\' . $class);
    $page = $ref->newInstanceWithoutConstructor();
    $props += ['obj' => (new Image())->set('id', 7)];
    foreach ($props as $name => $value) {
        $prop = $ref->getProperty($name);
        $prop->setAccessible(true);
        $prop->setValue($page, $value);
    }
    $call = $ref->getMethod($method);
    $call->setAccessible(true);
    ob_start();
    $out = $call->invokeArgs($page, $args);
    return ob_get_clean() . (is_string($out) ? $out : '');
};
FogTestHarness::setStatic('FOGPage', 'showhtml', true);
FogTestHarness::setStatic(
    'Authorization',
    '_taskTypes',
    [1 => 'Deploy', 2 => 'Capture', 4 => 'Memtest', 8 => 'Multi-Cast', 17 => 'Deploy - No Snapins']
);

// One settings row, so the settings page has a panel to draw.
$db->responder = static function ($sql) {
    return false === strpos($sql, '`settingDesc`') ? null : [[
        'settingID' => 1,
        'settingKey' => 'FOG_API_TOKEN',
        'settingDesc' => '',
        'settingValue' => 'x',
        'settingCategory' => 'API System'
    ]];
};
foreach (
    [
        '_modules' => [(object)['id' => 1, 'name' => 'Snapinclient', 'shortName' => 'snapinclient', 'isDefault' => 1]],
        '_moduleName' => ['snapinclient' => 1],
        '_modNames' => ['snapinclient' => 'x']
    ] as $name => $value
) {
    $prop = new \ReflectionProperty(FOG\Pages\ServiceConfigurationPage::class, $name);
    $prop->setAccessible(true);
    $prop->setValue(null, $value);
}

// [node, sub, class, method, arguments, the mark in the page, the
// permissions that show it, the permissions that do not].
$rows = [
    ['hardwaremodel', 'edit', 'HardwareModelManagement', 'hardwaremodelRules', [], 'id="hardwaremodel-rule-remove"', ['hardwaremodel.delete'], ['hardwaremodel.edit', 'hardwaremodel.create']],
    ['hardwaremodel', 'edit', 'HardwareModelManagement', 'hardwaremodelRules', [], 'id="hardwaremodel-rule-edit"', ['hardwaremodel.edit'], ['hardwaremodel.view', 'hardwaremodel.create', 'hardwaremodel.delete']],
    ['hardwaremodel', 'edit', 'HardwareModelManagement', 'hardwaremodelRules', [], 'id="hardwaremodel-rule-modal"', ['hardwaremodel.edit'], ['hardwaremodel.view', 'hardwaremodel.delete']],
    ['hardwaremodel', 'edit', 'HardwareModelManagement', 'hardwaremodelRules', [], 'id="hardwaremodel-apply"', ['hardwaremodel.edit', 'host.edit'], ['hardwaremodel.edit', 'hardwaremodel.create']],
    ['hardwaremanufacturer', 'edit', 'HardwareManufacturerManagement', 'hardwaremanufacturerAliases', [], 'id="hardwaremanufacturer-alias-add"', ['hardwaremodel.view', 'hardwaremodel.create'], ['hardwaremodel.view', 'hardwaremodel.edit', 'hardwaremodel.delete']],
    ['hardwaremanufacturer', 'edit', 'HardwareManufacturerManagement', 'hardwaremanufacturerAliases', [], 'id="hardwaremanufacturer-alias-modal"', ['hardwaremodel.view', 'hardwaremodel.create'], ['hardwaremodel.view', 'hardwaremodel.edit', 'hardwaremodel.delete']],
    ['hardwaremanufacturer', 'edit', 'HardwareManufacturerManagement', 'hardwaremanufacturerAliases', [], 'id="hardwaremanufacturer-alias-remove"', ['hardwaremodel.view', 'hardwaremodel.delete'], ['hardwaremodel.view', 'hardwaremodel.create', 'hardwaremodel.edit']],
    ['hardwaremodel', 'unassigned', 'HardwareModelManagement', 'unassigned', [], 'id="hardwaremodel-create-rule"', ['host.view', 'hardwaremodel.create'], ['host.view', 'hardwaremodel.edit']],
    ['hardwaremodel', 'unassigned', 'HardwareModelManagement', 'unassigned', [], 'id="hardwaremodel-unassigned-modal"', ['host.view', 'hardwaremodel.create'], ['host.view', 'hardwaremodel.edit']],
    ['firmware', 'list', 'FirmwareManagement', 'index', [], 'id="firmware-fetch-approved"', ['firmware.approve'], ['firmware.view']],
    ['firmware', 'list', 'FirmwareManagement', 'index', [], 'id="firmware-approve"', ['firmware.approve'], ['firmware.view']],
    ['firmware', 'list', 'FirmwareManagement', 'index', [], 'id="firmware-exclude"', ['firmware.approve'], ['firmware.view']],
    ['firmware', 'list', 'FirmwareManagement', 'index', [], 'id="firmware-clear"', ['firmware.approve'], ['firmware.view']],
    ['host', 'pendingAgents', 'HostManagement', 'pendingAgents', [], 'id="approve"', ['host.edit'], ['host.create', 'host.delete']],
    ['host', 'pendingAgents', 'HostManagement', 'pendingAgents', [], 'id="deny"', ['host.edit'], ['host.create', 'host.delete']],
    ['host', 'agentTokens', 'HostManagement', 'agentTokens', [], 'id="mint"', ['host.create'], ['host.edit', 'host.delete']],
    ['host', 'agentTokens', 'HostManagement', 'agentTokens', [], 'id="revoke"', ['host.delete'], ['host.edit', 'host.create']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'id="remoteserver-add"', ['remoteserver.create'], ['remoteserver.edit', 'remoteserver.delete']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'data-may-edit="1"', ['remoteserver.edit'], ['remoteserver.create', 'remoteserver.delete']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'data-may-delete="1"', ['remoteserver.delete'], ['remoteserver.create', 'remoteserver.edit']],
    // Pull makes an image and Pull group makes a group and hosts, so each also
    // needs those create rights.
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'data-may-pull="1"', ['remoteserver.edit', 'image.create'], ['remoteserver.edit', 'group.create', 'host.create']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'data-may-pull="1"', ['remoteserver.edit', 'image.create'], ['image.create']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'data-may-pull-group="1"', ['remoteserver.edit', 'group.create', 'host.create'], ['remoteserver.edit', 'image.create', 'group.create']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'data-may-pull-group="1"', ['remoteserver.edit', 'group.create', 'host.create'], ['remoteserver.edit', 'image.create', 'host.create']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'data-may-pull-group="1"', ['remoteserver.edit', 'group.create', 'host.create'], ['group.create', 'host.create']],
    // The dialogs of the source lists follow the same rights as their buttons.
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'id="remoteserver-unlink-modal"', ['remoteserver.edit'], ['remoteserver.create', 'remoteserver.delete']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'id="remoteserver-accept-modal"', ['remoteserver.edit'], ['remoteserver.create', 'remoteserver.delete']],
    ['remoteserver', 'list', 'RemoteServerManagement', 'index', [], 'id="remoteserver-pull-group-site"', ['remoteserver.edit', 'group.create', 'host.create'], ['remoteserver.edit', 'image.create', 'group.create']],
    ['plugin', 'list', 'PluginManagement', 'index', [], 'id="plugin-upload"', ['*'], ['plugin.install', 'plugin.edit']],
    ['plugin', 'list', 'PluginManagement', 'index', [], 'id="activate"', ['plugin.edit'], ['plugin.view', 'plugin.install']],
    ['plugin', 'list', 'PluginManagement', 'index', [], 'id="install"', ['plugin.edit'], ['plugin.view', 'plugin.install']],
    ['image', 'architectures', 'ImageManagement', 'architectures', [], 'id="architectures-send"', ['image.edit'], ['image.view', 'image.create']],
    ['image', 'multicast', 'ImageManagement', 'multicast', [], 'id="session-create"', ['image.task', 'tasktype.8'], ['image.task', 'tasktype.1']],
    ['kernels', 'kernel', 'KernelManagement', '_downloadView', ['kernel'], 'id="download-send"', ['settings.edit'], ['settings.view']],
    ['kernels', 'initrd', 'KernelManagement', '_downloadView', ['initrd'], 'id="download-send"', ['settings.edit'], ['settings.view']],
    ['about', 'maclist', 'FOGConfigurationPage', 'maclist', [], 'id="updatemacs"', ['settings.edit'], ['settings.view']],
    ['about', 'maclist', 'FOGConfigurationPage', 'maclist', [], 'id="deletemacs"', ['settings.edit'], ['settings.view']],
    ['about', 'settings', 'FOGConfigurationPage', 'settings', [], 'id="settings-cache-flush"', ['settings.edit'], ['settings.view']],
    ['about', 'settings', 'FOGConfigurationPage', 'settings', [], 'id="settings-cache-refresh"', ['settings.edit'], ['settings.view']],
    ['about', 'settings', 'FOGConfigurationPage', 'settings', [], '<fieldset>', ['settings.edit'], ['settings.view']],
    ['service', 'list', 'ServiceConfigurationPage', '_renderModuleTab', ['snapinclient', 'sc', 'X'], 'id="snapinclient-update"', ['service.edit'], ['service.view']],
    ['network', 'netsettings', 'NetworkManagement', '_netSettingsView', [['DHCP_enabled' => 'yes', 'DHCP_engine' => 'kea'], [], [], ''], '<button type="submit"', ['settings.edit'], ['settings.view']],
    ['host', 'edit', 'HostManagement', '_legacyClientVouchPanel', [], 'id="approve-client"', ['host.edit'], ['host.view', 'host.create']],
];
foreach (
    [
        'active' => 'active',
        'activemulticast' => 'multicast',
        'activesnapins' => 'snapins',
        'activescheduled' => 'scheduled',
        'activescheduleddels' => 'deletions'
    ] as $sub => $suffix
) {
    $rows[] = ['task', $sub, 'TaskManagement', '_paneButtons', [$sub, $suffix], 'id="cancel-selected-' . $suffix . '"', ['task.task'], ['task.view']];
}
// Pause is in the toolbar of each list, and it needs no right. The page holds
// its words. The tabs are a list, and the first one is open.
$as('task', 'active', ['task.view']);
$html = $render('TaskManagement', '_tabbed', ['active']);
$t->check('a viewer can pause', 1 === substr_count($html, 'data-pause="Pause" data-continue="Continue"'));
$t->check(
    'the tasks are a list with Active Tasks open',
    false === strpos($html, 'nav-tabs')
    && 1 === preg_match('/<a class="list-group-item[^"]* active" href="#active"[^>]*aria-selected="true"/', $html)
    && 1 === substr_count($html, 'aria-selected="true"')
);
// The shutdown buttons change deploy and capture tasks, so one of those types
// is enough to show them.
foreach (['no', 'yes'] as $answer) {
    foreach ([1, 2, 8, 17] as $type) {
        $rows[] = ['task', 'active', 'TaskManagement', '_paneButtons', ['active', 'active'], "id=\"shutdown-$answer-selected-active\"", ['task.task', "tasktype.$type"], ['task.task', 'tasktype.4']];
    }
    $rows[] = ['task', 'active', 'TaskManagement', '_paneButtons', ['active', 'active'], "id=\"shutdown-$answer-selected-active\"", ['task.task', 'tasktype.1'], ['tasktype.1']];
}
// Force start takes a deploy or a capture, and Request PIN a multicast.
foreach ([1, 2, 17] as $type) {
    foreach ([4, 8] as $other) {
        $rows[] = ['task', 'active', 'TaskManagement', '_paneButtons', ['active', 'active'], 'id="force-start-selected-active"', ['task.task', "tasktype.$type"], ['task.task', "tasktype.$other"]];
    }
    $rows[] = ['task', 'activemulticast', 'TaskManagement', '_paneButtons', ['activemulticast', 'multicast'], 'id="request-pin-multicast"', ['task.task', 'tasktype.8'], ['task.task', "tasktype.$type"]];
}
$rows[] = ['task', 'active', 'TaskManagement', '_paneButtons', ['active', 'active'], 'id="force-start-selected-active"', ['task.task', 'tasktype.1'], ['tasktype.1']];
$rows[] = ['task', 'activemulticast', 'TaskManagement', '_paneButtons', ['activemulticast', 'multicast'], 'id="request-pin-multicast"', ['task.task', 'tasktype.8'], ['tasktype.8']];
$client = (new \FOG\Items\Host())->set('id', 7)->set('sec_tok', 'x')->set('sec_vouched', 0);
foreach ($rows as list($node, $sub, $class, $method, $args, $mark, $shown, $hidden)) {
    $props = '_legacyClientVouchPanel' === $method ? ['obj' => $client] : [];
    $cases = [[$shown, true], [$hidden, false], [['*'], true]];
    // The Multicast Image page sends a '*' user to the Tasks tab, which ends
    // the request: tests/multicast-session-entry.test.php. Its buttons are
    // for a user who keeps the page.
    if ('multicast' === $method) {
        array_pop($cases);
        $as($node, $sub, ['*']);
        $t->check(
            'image multicast, *: the Tasks tab replaces the page',
            \FOG\Pages\ImageManagement::tasksTabReplacesPage()
        );
    }
    foreach ($cases as list($perms, $want)) {
        $as($node, $sub, array_merge(["$node.view"], $perms));
        $html = $render($class, $method, $args, $props);
        $t->check(
            "$node $sub, " . implode(' ', $perms) . ": $mark",
            // A viewer has no button at all below a task list.
            ('' !== $html || '_paneButtons' === $method)
            && $want === (false !== strpos($html, $mark))
        );
    }
}

// "Run this task again" on the Recent tab posts the host deploy, which takes
// host.task and the type of the row.
foreach (
    [
        [['host.task', 'tasktype.1'], '1'],
        [['task.task', 'tasktype.1'], ''],
        [['host.task'], ''],
        [['*'], '1,2,4,8,17']
    ] as list($perms, $types)
) {
    $as('task', 'recent', array_merge(['task.view'], $perms));
    $html = $render('TaskManagement', '_recentPane');
    $t->check(
        implode(' ', $perms) . ": Run again types '$types'",
        false !== strpos($html, 'id="recent-run-config" data-types="' . $types . '"')
    );
}

// Force start offers only the task types the user may start.
foreach (
    [
        [['task.task', 'tasktype.1'], '1'],
        [['task.task', 'tasktype.8'], ''],
        [['*'], '1,17,2']
    ] as list($perms, $types)
) {
    $as('task', 'active', $perms);
    $html = $render('TaskManagement', '_tabbed', ['active']);
    $t->check(
        implode(' ', $perms) . ": Force start types '$types'",
        false !== strpos($html, 'id="force-start-config" data-types="' . $types . '"')
    );
    // The Request PIN button and its modal need the Multi-Cast type, together.
    $pin = ['*'] === $perms || in_array('tasktype.8', $perms, true);
    $t->check(implode(' ', $perms) . ': Boot PIN modal', $pin === $has($html, 'boot-pin-modal'));
    $t->check(
        implode(' ', $perms) . ': Request PIN button',
        $pin === $has($html, 'request-pin-multicast')
    );
}

$t->check(
    'the session page draws Start Now under the same test as its post',
    1 === preg_match(
        "/if \\(self::_mayTaskMulticast\\(\\)\\) \\{\\s+echo self::makeButton\\(\\s+'multicast-session-startnow'/",
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/TaskManagement.php')
    )
);

// One host is retried with a Deploy task and more with a Multi-Cast session.
$t->check(
    'the session page draws Retry incomplete hosts for either type its post takes',
    1 === preg_match(
        "/if \\(self::_mayTaskAny\\(\\[TaskType::MULTICAST, TaskType::DEPLOY\\]\\)\\) \\{\\s+echo self::makeButton\\(\\s+'multicast-session-retry'/",
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/TaskManagement.php')
    )
);
$mayTaskAny = (new \ReflectionClass(\FOG\Pages\TaskManagement::class))->hasMethod('_mayTaskAny');
$t->check('the test for either type exists', $mayTaskAny);
foreach (
    $mayTaskAny ? [
        [['task.view', 'task.task'], false],
        [['task.view', 'tasktype.1', 'tasktype.8'], false],
        [['task.view', 'task.task', 'tasktype.2'], false],
        [['task.view', 'task.task', 'tasktype.1'], true],
        [['task.view', 'task.task', 'tasktype.8'], true],
        [['*'], true]
    ] : [] as list($perms, $want)
) {
    $as('task', 'multicastsession', $perms);
    $t->check(
        implode(' ', $perms) . ': Retry incomplete hosts',
        $want === FogTestHarness::callStatic('FOG\\Pages\\TaskManagement', '_mayTaskAny', [[8, 1]])
    );
}

// The storage node key buttons save `key`, a full access field. They stay in
// the page, because the script reads their texts.
foreach ([[['storagenode.view', 'storagenode.edit'], true], [['*'], false]] as list($perms, $locked)) {
    $as('storagenode', 'edit', $perms);
    $html = $render(
        'StorageNodeManagement',
        'storagenodeGeneral',
        [],
        ['obj' => (new \FOG\Items\StorageNode())->set('id', 7)->set('key', 'k')]
    );
    foreach (['clear-node-key', 'regenerate-node-key'] as $id) {
        $tag = preg_match('/<button[^>]*id="' . $id . '"[^>]*>/', $html, $m) ? $m[0] : '';
        $t->check(
            implode(' ', $perms) . ": $id",
            '' !== $tag && $locked === (false !== strpos($tag, 'd-none'))
        );
    }
}

// The sidebar offers nobody a new storage node: Add on the list does (#4219).
// The built menu keeps Import, so the import post answers with the real
// reason. With full access Import is a part of the joined entry (#4220).
foreach ([[['storagenode.view', 'storagenode.create'], false], [['*'], true]] as list($perms, $want)) {
    $as('storagenode', 'list', $perms);
    ob_start();
    FogTestHarness::callStatic('FOGPage', '_renderMenuNode', ['storagenode', ['Storage Nodes', 'fa']]);
    $html = ob_get_clean();
    $t->check(
        implode(' ', $perms) . ': no storage node menu add',
        false === strpos($html, 'node=storagenode&sub=add"')
    );
    $t->check(
        implode(' ', $perms) . ': storage node menu import, in the joined entry',
        false !== strpos($html, 'node=storagenode&sub=export"')
        && $want === (false !== strpos($html, '<p>Import & Export</p>'))
        && $want === (false === strpos($html, '<p>Export Storage Node</p>'))
        && false === strpos($html, 'node=storagenode&sub=import"')
    );
    $t->check(
        implode(' ', $perms) . ': the built menu keeps Import',
        isset(FogTestHarness::callStatic('FOGPage', '_buildSubMenuItems', ['storagenode'])['import'])
    );
}

$t->check(
    "no PHP warning:\n    " . implode("\n    ", array_keys($warnings)),
    [] === $warnings
);

$t->finish();
