<?php
/**
 * The page "Agent/Client Settings" (#4043) against a scratch database: one
 * page on two nodes, with the settings and the hosts of each client module.
 *
 * Each request runs in a php-cgi child through the REAL dispatch, with the
 * REAL permission, scope and CSRF gates.
 *
 * THE RISK. The gate checks only the permission of the node in the URL, and
 * the page carries the data of both nodes.
 *
 *  - A user with only service.view reads hosts or counts them, or a user with
 *    only module.view reads settings, in the page, the pane or the list.
 *  - A request to node=module creates, renames or deletes a module, or changes
 *    hosts or settings with a permission that is too small.
 *  - A user of one site counts, adds or removes the host of another site.
 *  - Remove deletes the "off" of a host, or the grid ticks a host that is off.
 *  - A renamed module loses its settings.
 *  - The number on the left is not the number of hosts that get the module.
 *  - The sidebar has no entry, two entries, or an entry the user cannot open.
 *  - The REST import of modules, which uses the same class, stops.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi. It skips
 * without them. It makes its own scratch database, fog_editfield_cms_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/client-settings-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Auth\CSRF;
use FOG\Base\FOGPage;
use FOG\Items\User;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP client settings page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// One request, in a php-cgi child: ?case=<base64 JSON>.
if (isset($_GET['case'])) {
    $case = (array)json_decode((string)base64_decode((string)$_GET['case']), true);
    $post = 'POST' === $_SERVER['REQUEST_METHOD'];
    FogTestHarness::boot('client-settings-page-db-child');
    $pdo = efdConnect($case['database']);
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $case['database']);
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $post ? 'POST' : 'GET');
    FogTestHarness::setStatic('FOGBase', 'post', $post);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    FogTestHarness::setStatic('FOGBase', 'showhtml', true);
    // The settings of the scratch database, not a cache file of this machine.
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User($case['user']));
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [$case['user'] => $case['perms']]);
    // What a plugin hears: the name of the event, and the keys it gets.
    $heard = static function ($event) use ($pdo) {
        return static function ($arguments) use ($event, $pdo) {
            // The hook manager adds the name of the event itself.
            $text = $event . ' ' . implode(',', array_diff(array_keys($arguments), ['event']));
            if ('ASSOCIATION_UPDATED' === $event) {
                $text .= ' ' . json_encode([
                    $arguments['association'], (int)$arguments['owner']->get('id'),
                    $arguments['item'], $arguments['added'], $arguments['removed']
                ]);
            }
            $pdo->prepare('INSERT INTO `cmsHeard` (`event`) VALUES (?)')->execute([$text]);
        };
    };
    $hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
    foreach (
        ['ASSOCIATION_UPDATED', 'MODULE_SNAPINCLIENT_FIELDS', 'MODULE_SNAPINCLIENT_POST',
            'SERVICE_EDIT_POST', 'SERVICE_EDIT_SUCCESS', 'SERVICE_EDIT_FAIL'] as $event
    ) {
        $hooks->register($event, $heard($event));
    }
    unset($_GET['case'], $GLOBALS['id'], $GLOBALS['tab']);
    foreach ($case['route'] as $name => $value) {
        $_GET[$name] = $GLOBALS[$name] = (string)$value;
    }
    $GLOBALS['sub'] = $case['route']['sub'] ?? '';
    // edit-field-db.php answers filter_input() for the pages from this.
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => $_POST, INPUT_GET => $_GET];
    session_save_path(sys_get_temp_dir());
    @session_start();
    $_SESSION[CSRF::SESSION_KEY] = 'cms-token';
    register_shutdown_function('session_destroy');
    FogTestHarness::markVerdict();
    (new \FOG\Base\FOGPageManager())->render();
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the page requests did not run');
    echo "SKIP client settings page DB: no php-cgi binary\n";
    exit(0);
}

$pdo = efdBoot('cms');
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");
ini_set('error_log', '/dev/null');
$database = 'fog_editfield_cms_' . getmypid();
$t = new FogChecks();

const CMS_ALL = ['service.view', 'service.edit', 'module.view', 'module.edit'];
const CMS_SHORT = [
    1 => 'autologout', 'hostnamechanger', 'hostregister', 'powermanagement',
    'printermanager', 'snapinclient', 'software', 'taskreboot', 'usertracker', 'certificates'
];
const CMS_SETTINGS = [
    'AUTOLOGOFF', 'HOSTNAMECHANGER', 'HOSTREGISTER', 'POWERMANAGEMENT',
    'PRINTERMANAGER', 'SNAPIN', 'SOFTWARE', 'TASKREBOOT', 'USERTRACKER', 'CERTIFICATES'
];
// On by default, and off by default.
const CMS_SNAPIN = 6;
const CMS_REBOOT = 8;
// A module of a plugin, for which the page has no settings.
const CMS_PLUGIN = 11;

$pdo->exec('CREATE TABLE `cmsHeard` (`id` INT AUTO_INCREMENT PRIMARY KEY, `event` TEXT NOT NULL)');
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'one-site', 'x')");
/** Puts the world back. User 1 has both sites, user 2 has site 1: the hosts 1 and 2. */
$seed = static function () use ($pdo) {
    efdClear($pdo, [
        'modules', 'moduleStatusByHost', 'groupModuleAssoc', 'groupMembers', 'groups', 'hosts',
        'sites', 'siteUserMembers', 'siteHostMembers', 'globalSettings', 'cmsHeard'
    ]);
    $module = $pdo->prepare('INSERT INTO `modules` (`id`, `name`, `short_name`, `description`, `default`) VALUES (?, ?, ?, ?, ?)');
    foreach (CMS_SHORT as $id => $short) {
        $module->execute([$id, "Name <b> $short", $short, "About <i> $short", CMS_SNAPIN === $id ? 1 : 0]);
    }
    // Its short name with "service" in front is the name of a method.
    $module->execute([CMS_PLUGIN, 'Of a plugin', 'autologoutpost', 'About a plugin', 0]);
    $setting = $pdo->prepare('INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)');
    foreach (CMS_SETTINGS as $name) {
        $setting->execute(["FOG_CLIENT_{$name}_ENABLED", '1']);
    }
    foreach (['FOG_CLIENT_AUTOLOGOFF_MIN' => '4711', 'FOG_CLIENT_AUTOLOGOFF_WARN' => '60'] as $name => $value) {
        $setting->execute([$name, $value]);
    }
    // 5 waits for approval, 6 is a temporary maintenance host.
    $pdo->exec(
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`, `hostMaintenanceOnly`) VALUES
        (1, 'cmshost1', '0', 0), (2, 'cmshost2', '0', 0), (3, 'cmshost3', '0', 0),
        (4, 'cmshost4', '0', 0), (5, 'cmshost5', '1', 0), (6, 'cmshost6', '0', 1)"
    );
    // Snapins (on by default): 1 is on, 2 is off, 3 and 4 have no setting.
    // Task reboot (off by default): 1 is on, 2 gets it from a group.
    $pdo->exec('INSERT INTO `moduleStatusByHost` (`msHostID`, `msModuleID`, `msState`) VALUES (1, 6, 1), (2, 6, 0), (5, 6, 1), (6, 6, 1), (1, 8, 1)');
    $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g')");
    $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (2, 1)');
    $pdo->exec('INSERT INTO `groupModuleAssoc` (`gmaGroupID`, `gmaModuleID`) VALUES (1, 8)');
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'one'), (2, 'two')");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1, 2), (1, 1), (2, 1)');
    $pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (1, 1), (1, 2), (2, 3), (2, 4), (2, 5), (2, 6)');
};
/**
 * Sends one request.
 *
 * @param array      $route  node, sub, id, tab
 * @param array      $perms  what the user may do
 * @param array|null $fields the fields of a POST, null for a GET
 * @param int        $user   1 = both sites, 2 = site 1
 *
 * @return array status, body, json, log
 */
$ask = static function (array $route, array $perms, ?array $fields = null, $user = 1) use ($database) {
    $case = base64_encode((string)json_encode(compact('database', 'route', 'perms', 'user')));
    $env = [
        'QUERY_STRING' => http_build_query(['case' => $case] + $route),
        'REQUEST_METHOD' => null === $fields ? 'GET' : 'POST',
        'REQUEST_URI' => '/fog/management/index.php?' . http_build_query($route),
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'
    ];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    $r = problemCgi(
        __FILE__,
        '',
        $env,
        null === $fields ? '' : http_build_query($fields + ['_csrf' => 'cms-token'])
    );
    $r['json'] = json_decode($r['body'], true);
    return $r;
};
$has = static function ($r, $text) {
    return false !== strpos($r['body'], $text);
};
$short = static function ($r) {
    return $r['status'] . ' ' . substr((string)preg_replace('/\s+/', ' ', $r['body'] . ' ' . $r['log']), 0, 300);
};
/** Everything that a request could change. */
$world = static function () use ($pdo) {
    $out = [];
    foreach (
        [
            'SELECT * FROM `modules` ORDER BY `id`',
            'SELECT `settingKey`, `settingValue` FROM `globalSettings` ORDER BY `settingKey`',
            'SELECT `msHostID`, `msModuleID`, `msState` FROM `moduleStatusByHost` ORDER BY `msModuleID`, `msHostID`'
        ] as $sql
    ) {
        $out[] = $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM);
    }
    return json_encode($out);
};
/** The own setting of each host for the snapin module: host => 1 or 0. */
$states = static function () use ($pdo) {
    return array_map('intval', $pdo->query(
        'SELECT `msHostID`, `msState` FROM `moduleStatusByHost` WHERE `msModuleID` = 6 AND `msHostID` < 5 ORDER BY `msHostID`'
    )->fetchAll(\PDO::FETCH_KEY_PAIR));
};
$heard = static function () use ($pdo) {
    $events = $pdo->query('SELECT `event` FROM `cmsHeard` ORDER BY `id`')->fetchAll(\PDO::FETCH_COLUMN);
    $pdo->exec('DELETE FROM `cmsHeard`');
    return $events;
};

// ----- the page and the parts that each permission gets

$seed();
$urls = [
    'no sub' => [],
    'list' => ['sub' => 'list'],
    'edit' => ['sub' => 'edit', 'id' => CMS_SNAPIN],
    'overview' => ['sub' => 'overview', 'id' => CMS_SNAPIN],
];
$sets = [
    'service.view only' => [['service.view'], ['service']],
    'module.view only' => [['module.view'], ['module']],
    'both view' => [['service.view', 'module.view'], ['service', 'module']],
    'all four' => [CMS_ALL, ['service', 'module']],
];
foreach ($sets as $who => list($perms, $nodes)) {
    foreach ($nodes as $node) {
        $settings = in_array('service.view', $perms, true);
        $hosts = in_array('module.view', $perms, true);
        $edits = in_array('service.edit', $perms, true);
        foreach ($urls as $name => $route) {
            $r = $ask(['node' => $node] + $route, $perms);
            $selected = isset($route['id']) ? CMS_SNAPIN : 0;
            $t->check(
                "$who, node=$node, $name: the page, with module $selected selected: " . $short($r),
                200 === $r['status'] && $has($r, 'id="modules-overview"')
                && $has($r, 'data-node="' . $node . '"') && $has($r, 'data-selected="' . $selected . '"')
                && $has($r, 'href="../management/index.php?node=client"')
            );
            $t->check(
                "$who, node=$node, $name: the page itself names no host and no setting",
                !$has($r, 'cmshost') && !$has($r, 'FOG_CLIENT_') && !$has($r, 'isEnabled')
            );
        }
        $r = $ask(['node' => $node, 'sub' => 'overviewPane', 'id' => 1], $perms);
        $t->check(
            "$who, node=$node: the pane has the name and the description as text: " . $short($r),
            200 === $r['status'] && $has($r, 'Name &lt;b&gt; autologout') && $has($r, 'About &lt;i&gt; autologout')
        );
        $t->check(
            "$who, node=$node: the pane has " . ($settings ? 'the' : 'no') . ' settings',
            $settings === $has($r, 'id="autologoutupdate-form"') && $settings === $has($r, '4711')
            && $settings === $has($r, 'name="isEnabled"') && $settings === $has($r, 'name="isDefault"')
        );
        $t->check(
            "$who, node=$node: the pane has " . ($hosts ? 'the' : 'no') . ' hosts card',
            $hosts === $has($r, 'id="module-host-table"')
            && $hosts === $has($r, 'The number on the left also counts hosts that get this module from a group or from the default.')
        );
        $t->check(
            "$who, node=$node: Update, Add and Remove are " . ($edits ? '' : 'not ') . 'drawn',
            $edits === $has($r, 'id="autologout-update"')
            && $edits === $has($r, 'id="module-host-send"') && $edits === $has($r, 'id="module-host-remove"')
        );
        $r = $ask(['node' => $node, 'sub' => 'getOverviewModules'], $perms);
        $list = array_column((array)($r['json']['modules'] ?? []), null, 'id');
        $t->check("$who, node=$node: the list has every module: " . $short($r), 200 === $r['status'] && 11 === count($list));
        if ($hosts) {
            $t->check(
                "$who, node=$node: the list has the counts, a 0 too: " . json_encode($list),
                3 === ($list[CMS_SNAPIN]['hosts'] ?? null) && 2 === ($list[CMS_REBOOT]['hosts'] ?? null)
                && 0 === ($list[1]['hosts'] ?? null)
            );
        } else {
            $t->check(
                "$who, node=$node: the list has no count, and says so to the script",
                !$has($r, '"hosts"')
                && ['text-bg-secondary'] === array_values(array_unique(array_column($list, 'badgeClass')))
            );
        }
    }
}
// One of the two edit permissions gives the buttons of its own part only.
$r = $ask(['node' => 'service', 'sub' => 'overviewPane', 'id' => 1], ['service.view', 'service.edit', 'module.view']);
$t->check(
    'service.edit without module.edit: Update, no Add, no Remove',
    $has($r, 'id="autologout-update"') && !$has($r, 'module-host-send')
    && !$has($r, 'module-host-remove') && $has($r, 'module-host-table')
);
$r = $ask(['node' => 'module', 'sub' => 'overviewPane', 'id' => 1], ['service.view', 'module.edit', 'module.view']);
$t->check(
    'module.edit without service.edit: Add and Remove, no Update',
    !$has($r, 'autologout-update') && $has($r, 'module-host-send') && $has($r, 'module-host-remove')
);
foreach ([['service', ['module.view']], ['module', ['service.view']]] as list($node, $perms)) {
    foreach (['', 'overviewPane', 'getOverviewModules'] as $sub) {
        $r = $ask(['node' => $node, 'sub' => $sub, 'id' => 1], $perms);
        $t->check("node=$node, sub=$sub without its own view permission is refused: " . $short($r), 403 === $r['status']);
    }
}
foreach (['service', 'module'] as $node) {
    foreach (['edit', 'overview', 'overviewPane'] as $sub) {
        $r = $ask(['node' => $node, 'sub' => $sub, 'id' => 999], CMS_ALL);
        $t->check("node=$node, sub=$sub with an unknown ID is 404: " . $short($r), 404 === $r['status']);
    }
}
$r = $ask(['node' => 'service', 'sub' => 'getOverviewModules', 'search' => 'REBOOT'], CMS_ALL);
$t->check('the search of the list: ' . $short($r), [CMS_REBOOT] === array_column((array)($r['json']['modules'] ?? []), 'id'));
$r = $ask(['node' => 'service', 'sub' => 'overviewPane', 'id' => CMS_PLUGIN], CMS_ALL);
$t->check(
    'a module with no settings page says so, and has its hosts card: ' . $short($r),
    200 === $r['status'] && $has($r, 'This module has no settings to configure.') && $has($r, 'id="module-host-table"')
);

// ----- one site

foreach (['service', 'module'] as $node) {
    $r = $ask(['node' => $node, 'sub' => 'getOverviewModules'], CMS_ALL, null, 2);
    $list = array_column((array)($r['json']['modules'] ?? []), 'hosts', 'id');
    $t->check(
        "node=$node: a user of site 1 gets the count of its two hosts: " . json_encode($list),
        1 === ($list[CMS_SNAPIN] ?? null) && 2 === ($list[CMS_REBOOT] ?? null)
    );
}

// ----- the settings: each module shows, saves, and shows again

foreach (['service', 'module'] as $node) {
    $seed();
    $pdo->exec("UPDATE `modules` SET `name` = 'Something else' WHERE `id` = " . CMS_SNAPIN);
    foreach (CMS_SHORT as $id => $name) {
        $pane = ['node' => $node, 'sub' => 'overviewPane', 'id' => $id];
        $r = $ask($pane, CMS_ALL);
        // The address that the pane gives, not one that this test makes.
        preg_match('/<form[^>]*id="' . $name . 'update-form"[^>]*>/', $r['body'], $form);
        preg_match('/action="([^"]*)"/', $form[0] ?? '', $action);
        parse_str((string)parse_url(html_entity_decode($action[1] ?? ''), PHP_URL_QUERY), $route);
        $t->check(
            "node=$node, $name: the form posts to its own tab: " . json_encode($route),
            ['node' => 'service', 'sub' => 'edit', 'tab' => 'service-' . $name] === $route
        );
        $t->check(
            "node=$node, $name: Module Enabled is on in the form",
            1 === preg_match('/<input[^>]*name="isEnabled"[^>]*\schecked/', $r['body'])
        );
        // Turns the module off, and turns its default around.
        $default = CMS_SNAPIN === $id;
        $fields = ['update' => ''] + ($default ? [] : ['isDefault' => 'on']);
        $fields += 'autologout' === $name ? ['tme' => '30', 'warn' => '9'] : [];
        $r = $ask($route, CMS_ALL, $fields);
        $t->check("node=$node, $name: the save works: " . $short($r), 202 === $r['status']);
        $r = $ask($pane, CMS_ALL);
        $t->check(
            "node=$node, $name: the pane shows what was saved",
            $has($r, 'name="isEnabled"')
            && 0 === preg_match('/<input[^>]*name="isEnabled"[^>]*\schecked/', $r['body'])
            && ($default ? 0 : 1) === preg_match('/<input[^>]*name="isDefault"[^>]*\schecked/', $r['body'])
        );
        if ('autologout' === $name) {
            preg_match('/<input[^>]*name="tme"[^>]*>/', $r['body'], $tme);
            $t->check("node=$node, $name: and its own field: " . json_encode($tme), false !== strpos($tme[0] ?? '', 'value="30"'));
        }
    }
    $t->check(
        "node=$node: no save changed a name",
        'Something else' === $pdo->query('SELECT `name` FROM `modules` WHERE `id` = ' . CMS_SNAPIN)->fetchColumn()
    );
    $events = $heard();
    sort($events);
    $t->check(
        "node=$node: a plugin hears the same events with the same keys: " . json_encode(array_count_values($events)),
        array_merge(
            array_fill(0, 2, 'MODULE_SNAPINCLIENT_FIELDS fields,buttons,Module'),
            ['MODULE_SNAPINCLIENT_POST '],
            array_fill(0, 10, 'SERVICE_EDIT_POST '),
            array_fill(0, 10, 'SERVICE_EDIT_SUCCESS hook,code,msg')
        ) === $events
    );
}

// ----- the grid

$seed();
$grid = ['node' => 'module', 'sub' => 'getHostsList', 'id' => CMS_SNAPIN];
$ticks = static function ($r) {
    $out = [];
    foreach ((array)($r['json']['data'] ?? []) as $row) {
        $out[(int)$row['id']] = $row['association'];
    }
    ksort($out);
    return $out;
};
// The browser sends a POST for the rows.
$r = $ask($grid, ['module.view'], ['draw' => '1']);
$t->check(
    'the grid ticks a host that is on, not one that is off, and not one with no setting: ' . $short($r),
    [1 => 'associated', 2 => 'dissociated', 3 => 'dissociated', 4 => 'dissociated']
    === array_intersect_key($ticks($r), [1 => 1, 2 => 1, 3 => 1, 4 => 1])
);
$r = $ask($grid, CMS_ALL, ['draw' => '1'], 2);
$t->check('a user of site 1 gets its two hosts: ' . $short($r), [1 => 'associated', 2 => 'dissociated'] === $ticks($r));
$r = $ask(['node' => 'service'] + $grid, ['service.view']);
$t->check('node=service has no hosts grid: ' . $short($r), !$has($r, 'cmshost') && !$has($r, 'associated'));

// ----- Add and Remove

$save = ['node' => 'module', 'sub' => 'edit', 'id' => CMS_SNAPIN, 'tab' => 'module-host'];
$add = static function (array $ids) {
    return ['confirmadd' => '1', 'additems' => $ids];
};
$remove = static function (array $ids) {
    return ['confirmdel' => '1', 'remitems' => $ids];
};
$event = static function (array $added, array $removed) {
    return ['ModuleAssociation', CMS_SNAPIN, 'host', $added, $removed];
};
foreach (
    [
        ['Add a host that is on', $add([1]), [1 => 1, 2 => 0], []],
        ['Add a host that is off: it is on', $add([2]), [1 => 1, 2 => 1], [$event([2], [])]],
        ['Add a host with no setting: it is on', $add([3]), [1 => 1, 2 => 0, 3 => 1], [$event([3], [])]],
        ['Add all three, one twice', $add([1, 2, 3, 3]), [1 => 1, 2 => 1, 3 => 1], [$event([2, 3], [])]],
        ['Remove a host that is on', $remove([1]), [2 => 0], [$event([], [1])]],
        ['Remove a host that is off: it stays off', $remove([2]), [1 => 1, 2 => 0], []],
        ['Remove a host with no setting', $remove([3]), [1 => 1, 2 => 0], []],
        ['Remove all three', $remove([1, 2, 3]), [2 => 0], [$event([], [1])]],
        ['IDs without the button change nothing', ['additems' => [3], 'remitems' => [1]], [1 => 1, 2 => 0], []],
    ] as list($what, $fields, $want, $events)
) {
    $seed();
    $r = $ask($save, CMS_ALL, $fields);
    $t->check("$what: " . json_encode($states()) . ' ' . $short($r), 202 === $r['status'] && $want === $states());
    $t->check(
        "$what: the other module keeps its row",
        '1' === (string)$pdo->query('SELECT COUNT(*) FROM `moduleStatusByHost` WHERE `msModuleID` = 8 AND `msState` = 1')->fetchColumn()
    );
    $got = array_map(static function ($text) {
        return json_decode((string)strstr($text, '['), true);
    }, $heard());
    $t->check("$what: a plugin hears of the hosts that changed: " . json_encode($got), $events === $got);
}

$seed();
$before = $world();
foreach (['Add' => $add([2, 3]), 'Remove' => $remove([1, 3])] as $what => $fields) {
    $r = $ask($save, CMS_ALL, $fields, 2);
    $t->check(
        "$what with one host of another site is 404 and changes no row: " . $short($r),
        404 === $r['status'] && $before === $world()
    );
}
$r = $ask($save, CMS_ALL, $add([2]), 2);
$t->check('Add with the own host of the site works: ' . $short($r), 202 === $r['status'] && [1 => 1, 2 => 1] === $states());

// ----- what is refused

$seed();
$before = $world();
$form = ['module' => 'Renamed', 'description' => 'x', 'shortname' => 'renamed', 'isDefault' => 'on', 'isEnabled' => 'on', 'update' => ''];
$view = ['service.view', 'module.view'];
$refused = [
    // node, sub, the rest of the route, permissions, fields, status
    ['service', 'edit', ['tab' => 'service-snapinclient'], $view, ['update' => ''], 403],
    ['service', 'edit', ['tab' => 'service-snapinclient'], ['service.view', 'module.view', 'module.edit'], ['update' => ''], 403],
    ['service', 'list', ['tab' => 'service-snapinclient'], $view, ['update' => ''], 403],
    ['module', 'edit', ['id' => 6, 'tab' => 'module-host'], $view, $add([3]), 403],
    ['module', 'edit', ['id' => 6, 'tab' => 'module-host'], ['service.view', 'service.edit', 'module.view'], $add([3]), 403],
    ['module', 'edit', ['id' => 6, 'tab' => 'module-general'], ['*'], $form, 404],
    ['module', 'edit', ['id' => 6], ['*'], $form, 404],
    ['module', 'edit', ['id' => 6, 'tab' => 'service-snapinclient'], ['*'], ['update' => ''], 404],
    ['module', 'add', [], ['*'], null, 404],
    ['module', 'add', [], ['*'], $form, 404],
    ['module', 'addModal', [], ['*'], null, 404],
    ['module', 'addPost', [], ['*'], $form, 404],
    ['module', 'delete', ['id' => 6], ['*'], ['id' => 6], 404],
    ['module', 'deletemulti', [], ['*'], ['remitems' => [6]], 404],
    ['module', 'import', [], ['*'], null, 404],
    ['module', 'import', [], ['*'], $form, 404],
    ['module', 'importPost', [], ['*'], $form, 404],
    ['module', 'export', [], ['*'], null, 404],
    ['module', 'exportAll', [], ['*'], null, 404],
    ['module', 'getExportList', [], ['*'], null, 404],
];
foreach ($refused as list($node, $sub, $route, $perms, $fields, $status)) {
    $r = $ask(['node' => $node, 'sub' => $sub] + $route, $perms, $fields);
    $t->check(
        (null === $fields ? 'GET' : 'POST') . " node=$node, sub=$sub " . json_encode($route) . ' with '
        . implode('+', $perms) . " is $status, as JSON, and changes nothing: " . $short($r),
        $status === $r['status'] && isset($r['json']['error']) && $before === $world()
    );
}
// No one status, but none of them changes anything.
$silent = [
    ['module', 'list', [], ['module.view'], $form + $add([3])],
    ['module', '', [], ['module.view'], $form + $add([3])],
    ['module', 'serviceAutologoutPost', [], ['module.view', 'module.edit'], ['update' => '', 'tme' => '30']],
    ['module', 'moduleHostPost', ['id' => 6], ['module.view', 'module.edit'], $remove([1])],
    ['module', 'moduleGeneralPost', ['id' => 6], ['module.view', 'module.edit'], $form],
    ['service', 'edit', ['id' => 6, 'tab' => 'module-host'], ['*'], $add([3])],
    ['service', 'moduleHostPost', ['id' => 6], ['service.view', 'service.edit'], $add([3])],
];
foreach ($silent as list($node, $sub, $route, $perms, $fields)) {
    $r = $ask(['node' => $node, 'sub' => $sub] + $route, $perms, $fields);
    $t->check(
        "POST node=$node, sub=$sub " . json_encode($route) . ' changes nothing: ' . $short($r),
        $r['status'] > 0 && $r['status'] < 500 && $before === $world()
    );
}

// ----- the sidebar

FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$entries = static function (array $perms, $at) {
    $GLOBALS['node'] = $at;
    $GLOBALS['sub'] = '';
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    $main = $hook = [];
    $html = (string)FOGPage::buildMainMenuItems($main, $hook);
    preg_match_all('/<a [^>]*node=(?:service|module)\b[^>]*>.*?<\/a>/s', $html, $m);
    return $m[0];
};
$cases = [
    'both' => [['service.view', 'module.view'], 'service', ['service', 'module', 'home']],
    'service.view only' => [['service.view'], 'service', ['service', 'home']],
    'module.view only' => [['module.view'], 'module', ['module', 'home']],
    'neither' => [['host.view'], null, ['home']],
];
foreach ($cases as $who => list($perms, $want, $nodes)) {
    foreach ($nodes as $at) {
        $found = $entries($perms, $at);
        $one = (string)reset($found);
        $t->check(
            "$who, at node=$at: " . ($want ? "one entry, to node=$want" : 'no entry') . ': ' . json_encode($found),
            null === $want ? [] === $found : 1 === count($found)
                && false !== strpos($one, "index.php?node=$want\"") && false !== strpos($one, 'Agent/Client Settings')
                && ('home' !== $at) === (1 === preg_match('/class="[^"]*\bactive\b/', $one))
        );
    }
}
foreach (['service', 'module'] as $node) {
    $t->check(
        "node=$node has no submenu",
        [] === array_filter(FogTestHarness::callStatic('FOGPage', '_buildSubMenuItems', [$node]))
    );
}

// ----- the script: each address that draws the page loads it

$scripts = new \ReflectionProperty(\FOG\Base\Page::class, 'javascripts');
$scripts->setAccessible(true);
$cwd = (string)getcwd();
// Page looks for the files from the folder of index.php.
chdir(dirname(__DIR__) . '/packages/web/management');
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
foreach (['service', 'module'] as $at) {
    foreach (['', 'list', 'edit', 'overview'] as $sub) {
        $GLOBALS['node'] = $at;
        $GLOBALS['sub'] = $sub;
        $files = array_values((array)preg_grep('#^js/fog/(?:service|module)/#', $scripts->getValue(new \FOG\Base\Page())));
        $t->check(
            "node=$at, sub=$sub loads the script of the page: " . json_encode($files),
            ['js/fog/service/fog.service.overview.js'] === $files
        );
    }
}
chdir($cwd);

// ----- the REST import, which uses ModuleManagement

$seed();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$page = \FOG\Router\Route::importExportPage('module', 'import');
$t->check('the REST import has the page class of the modules', $page instanceof \FOG\Pages\ModuleManagement);
$answer = $page->importText("imported name,importedshort,imported description,1\n", false);
$row = $pdo->query("SELECT `name`, `description` FROM `modules` WHERE `short_name` = 'importedshort'")->fetch(\PDO::FETCH_NUM);
$t->check('the REST import still writes a module: ' . json_encode([$row, $answer]), ['imported name', 'imported description'] === $row);

$t->finish();
