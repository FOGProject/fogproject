<?php
/**
 * The Permissions and Task Types tabs of a role, as the page draws them.
 *
 * The real page class draws both tabs with the real registry, and with one
 * plugin area that the page does not know.
 *
 *  - Each permission of registry() except tasktype has exactly one box, with
 *    the ID and the value that the save reads.
 *  - Each core area is in the list of the groups. An unknown one is in Plugins.
 *  - The Maintainer button gives exactly the list below. This decides who may
 *    do what, so the test writes the list out again.
 *  - Each help text shows here and in the Custom grid of a token.
 *  - The allowed task types are hidden inputs, and the two buttons show only
 *    to a user who may edit the role.
 *
 * role-edit-tabs-js.test.sh runs the page's script on this HTML: with the
 * argument "html" this file prints it.
 *
 * DB-free. Usage: php tests/role-permission-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\Role;
use FOG\Items\User;
use FOG\Util\TokenIssueForm;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('role-permission-page');
$db = FogTestHarness::fakeDb();
// Task types 1, 2, 3 and 14. No type 9.
/** @var bool $unread Whether the task types cannot be read. */
$unread = false;
$db->responder = static function ($sql) use ($db, &$unread) {
    $db->error = false;
    if (false === strpos($sql, 'FROM `taskTypes`')) {
        return null;
    }
    if ($unread) {
        $db->error = 'the read failed';
        return false;
    }
    $rows = [];
    foreach ([1 => 'Deploy', 2 => 'Capture', 3 => 'Debug <b>', 14 => 'Wake-Up'] as $id => $name) {
        $rows[] = ['ttID' => $id, 'ttName' => $name];
    }
    return $rows;
};
$viewer = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $viewer);
}
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'PERMISSION_REGISTRY_DATA',
    static function ($arguments) {
        $arguments['registry']['madeup'] = ['view', 'edit', 'launch'];
    }
);
Authorization::resetCache();
$GLOBALS['node'] = 'role';
$GLOBALS['sub'] = 'edit';

/** Draws one tab of a role that holds $held, for a user who holds $mine. */
$draw = static function ($method, array $held, array $mine = ['*']) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $mine]);
    $ref = new \ReflectionClass('FOG\\Pages\\RoleManagement');
    $page = $ref->newInstanceWithoutConstructor();
    $obj = $ref->getProperty('obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, (new Role())->set('id', 7)->set('name', 'x')->set('permissions', $held));
    ob_start();
    $page->$method();
    return (string)ob_get_clean();
};
$xpath = static function ($html) {
    $dom = new \DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    return new \DOMXPath($dom);
};

/**
 * The elements that an XPath query finds.
 *
 * @param \DOMXPath     $x     the page
 * @param string        $query the query
 * @param \DOMNode|null $in    where to start
 *
 * @return \DOMElement[]
 */
function rolePageFind(\DOMXPath $x, $query, ?\DOMNode $in = null)
{
    $out = [];
    foreach ($x->query($query, $in) as $node) {
        if ($node instanceof \DOMElement) {
            $out[] = $node;
        }
    }
    return $out;
}

if ('html' === ($argv[1] ?? '')) {
    $out = [];
    foreach ([
        'some' => ['host.view', 'host.edit', 'image.delete', 'location.view', 'tasktype.1', 'tasktype.3'],
        'none' => [],
        'full' => ['*'],
        'alltypes' => ['host.view', 'tasktype.*'],
        'gone' => ['tasktype.1', 'tasktype.9']
    ] as $name => $held) {
        $out[$name] = $draw('rolePermission', $held) . $draw('roleTaskType', $held);
    }
    $out['viewer'] = $draw('roleTaskType', ['tasktype.1'], ['role.view']);
    // The task types cannot be read (#4504).
    $unread = true;
    Authorization::resetCache();
    $out['unread'] = $draw('rolePermission', ['tasktype.*']) . $draw('roleTaskType', ['tasktype.*']);
    echo json_encode($out);
    FogTestHarness::markVerdict();
    exit(0);
}

$t = new FogChecks();

// ---------------------------------------------------------------------------
// Permissions: one box for each permission.
// ---------------------------------------------------------------------------
$registry = Authorization::registry();
unset($registry['tasktype']);
$want = [];
foreach ($registry as $area => $actions) {
    foreach ($actions as $action) {
        $want["perm-$area-$action"] = "$area.$action";
    }
}
$page = $draw('rolePermission', ['host.*', 'image.view']);
$x = $xpath($page);
$got = [];
$checked = [];
$unlabeled = [];
$fills = ['view' => [], 'maintainer' => [], 'all' => []];
$boxes = rolePageFind($x, "//table[@id='role-perm-table']//input");
foreach ($boxes as $box) {
    $value = $box->getAttribute('value');
    $got[$box->getAttribute('id')] = $value;
    if ('permission[]' !== $box->getAttribute('name')
        || 'checkbox' !== $box->getAttribute('type')
        || false === strpos($box->getAttribute('class'), 'role-perm-box')
        || !$box->hasAttribute('data-fog-no-field')
        || !preg_match('/^.+: .+$/', $box->getAttribute('aria-label'))
    ) {
        $unlabeled[] = $value;
    }
    if ($box->hasAttribute('checked')) {
        $checked[] = $value;
    }
    foreach (explode(' ', $box->getAttribute('data-perm-fills')) as $fill) {
        $fills[$fill][] = $value;
    }
}
$count = count($boxes);
ksort($want);
ksort($got);
$t->check('the plugin area is in the registry', isset($want['perm-madeup-launch']));
$t->check(
    "one box for each of the " . count($want) . " permissions, got $count",
    count($want) === $count && $want === $got
);
$t->check('each box has its name, class and label [' . implode(', ', $unlabeled) . ']', [] === $unlabeled);
sort($checked);
$t->check(
    'host.* and image.view tick six boxes [' . implode(', ', $checked) . ']',
    ['host.create', 'host.delete', 'host.edit', 'host.task', 'host.view', 'image.view'] === $checked
);
$t->check(
    'a label has the area and the action',
    'Hosts: Task' === $x->evaluate("string(//input[@id='perm-host-task']/@aria-label)")
);

// The columns. An action with no column has its box, with a label, in Other.
$head = [];
foreach ($x->query("//table[@id='role-perm-table']/thead//th") as $th) {
    $head[] = trim($th->textContent);
}
$t->check(
    'seven columns: ' . implode(', ', $head),
    ['Area', 'View', 'Create', 'Edit', 'Delete', 'Task', 'Other'] === $head
);
$misplaced = [];
foreach ($boxes as $box) {
    list(, $action) = explode('.', $box->getAttribute('value'), 2);
    $at = array_search($action, ['', 'view', 'create', 'edit', 'delete', 'task'], true) ?: 6;
    $cell = rolePageFind($x, 'ancestor::td', $box)[0];
    $before = (int)$x->evaluate('count(preceding-sibling::td)', $cell);
    $label = rolePageFind($x, "following-sibling::label[@for='" . $box->getAttribute('id') . "']", $box);
    if ($before !== $at || (6 === $at) !== (1 === count($label))) {
        $misplaced[] = $box->getAttribute('value');
    }
}
$t->check('each box is in its column [' . implode(', ', $misplaced) . ']', [] === $misplaced);

// ---------------------------------------------------------------------------
// The groups.
// ---------------------------------------------------------------------------
$groups = [];
$group = '';
foreach ($x->query("//table[@id='role-perm-table']/tbody/tr") as $tr) {
    $name = $x->query("th[@scope='rowgroup']", $tr)->item(0);
    if ($name) {
        $group = trim($name->textContent);
        continue;
    }
    $box = rolePageFind($x, './/input', $tr)[0] ?? null;
    $groups[$group][] = explode('.', $box ? $box->getAttribute('value') : '?')[0];
}
$wantGroups = [
    'Inventory' => ['host', 'group', 'task', 'regprofile', 'hardwaremodel'],
    'Imaging' => ['image', 'postdownload', 'fossecret', 'ipxe', 'winpe', 'bootpin'],
    'Infrastructure' => [
        'storagegroup', 'storagenode', 'nodeshare', 'syncpath',
        'remoteserver', 'imagetransfer', 'snapintransfer', 'printercatalog', 'agentpeer', 'network'
    ],
    'Agent' => ['service', 'module', 'bundle', 'software', 'snapin', 'printer', 'certificate', 'agent'],
    'Reports' => ['report', 'firmware', 'activity', 'audit', 'logviewer', 'agentactivity', 'usertracking'],
    'Administration' => [
        'settings', 'system', 'user', 'usergroup', 'role', 'site', 'apitoken',
        'oauthclient', 'webhook', 'savedfilter', 'impersonate', 'plugin'
    ],
    'Plugins' => ['madeup']
];
foreach ($wantGroups as $name => $areas) {
    $t->check(
        "$name holds " . implode(', ', $areas) . "\n      got " . implode(', ', $groups[$name] ?? []),
        $areas === ($groups[$name] ?? null)
    );
}
$t->check(
    'the groups are in the order of the menu: ' . implode(', ', array_keys($groups)),
    array_keys($wantGroups) === array_keys($groups)
);
// A new core area needs a place in RoleManagement::AREA_GROUPS.
$core = Authorization::coreRegistry();
unset($core['tasktype']);
$listed = array_merge(...array_values(array_diff_key($groups, ['Plugins' => 1])));
$missing = array_diff(array_keys($core), $listed);
$t->check('each core area is in a group [' . implode(', ', $missing) . ']', [] === $missing);

// ---------------------------------------------------------------------------
// What each button ticks.
// ---------------------------------------------------------------------------
$maintainer = [
    'host.view', 'host.create', 'host.edit', 'host.task',
    'group.view', 'group.create', 'group.edit', 'group.task',
    'image.view', 'image.create', 'image.edit', 'image.task',
    'snapin.view', 'snapin.create', 'snapin.edit',
    'software.view', 'software.create', 'software.edit',
    'bundle.view', 'bundle.create', 'bundle.edit',
    'printer.view', 'printer.create', 'printer.edit',
    'regprofile.view', 'regprofile.create', 'regprofile.edit',
    'hardwaremodel.view', 'hardwaremodel.create', 'hardwaremodel.edit',
    'task.view', 'task.task',
    'module.view', 'storagenode.view', 'storagegroup.view',
    'ipxe.view', 'service.view', 'report.view'
];
$diff = static function (array $want, array $got) {
    return ' [missing ' . implode(', ', array_diff($want, $got))
        . '; extra ' . implode(', ', array_diff($got, $want)) . ']';
};
$same = static function (array $want, array $got) {
    sort($want);
    sort($got);
    return $want === $got;
};
$t->check(
    'Maintainer ticks exactly its list' . $diff($maintainer, $fills['maintainer']),
    $same($maintainer, $fills['maintainer'])
);
$views = preg_grep('/\.view$/', array_values($want));
$views = array_diff($views, ['system.metrics.view']);
$t->check('View only ticks the View column' . $diff($views, $fills['view']), $same($views, $fills['view']));
$t->check('All ticks each box', $same(array_values($want), $fills['all']));
$buttons = [];
foreach (rolePageFind($x, '//*[@data-perm-fill]') as $button) {
    $buttons[] = $button->getAttribute('data-perm-fill') . '=' . trim($button->textContent)
        . ('button' === $button->getAttribute('type')
            && false !== strpos($button->getAttribute('class'), 'btn-secondary') ? '' : ' (wrong)');
}
$t->check(
    'four gray buttons that send no form: ' . implode(', ', $buttons),
    ['none=None', 'view=View only', 'maintainer=Maintainer', 'all=All'] === $buttons
);

// ---------------------------------------------------------------------------
// The texts.
// ---------------------------------------------------------------------------
$help = Authorization::permNodeHelp();
$labels = Authorization::permNodeLabels();
$bracketed = preg_grep('/\(/', $labels);
$t->check('no name has a text in brackets [' . implode(', ', $bracketed) . ']', [] === $bracketed);
// Word for word what the names had in brackets.
$oldHelp = [
    'bundle' => 'named lists of software, snapins and printers',
    // New with the area, so never in brackets (#4440).
    'certificate' => 'make computers trust a certificate authority (CA), which can then read their encrypted traffic',
    'regprofile' => 'decide how a host that registers at boot is named, imaged and grouped',
    'hardwaremodel' => 'name the kinds of machine, and the rules that give a host its model from its inventory',
    'winpe' => 'upload the files a WinPE boot menu entry loads, and delete them',
    'apitoken' => 'issue, disable and delete the API credentials of users',
    'nodeshare' => 'turn on or off a share that was marked for the web page on the node',
    'syncpath' => 'decides which folders are copied to every node, and which storage groups receive the root-run scripts',
    'postdownload' => 'runs as root on every deploy',
    'fossecret' => 'values reach FOS for the root-run scripts',
    'remoteserver' => 'pull image bytes from another FOG server',
    'imagetransfer' => 'pull image bytes to an independent FOG server',
    'snapintransfer' => 'pull snapin bytes to an independent FOG server',
    'printercatalog' => 'list printer names and types for an independent FOG server',
    'firmware' => 'one approval flashes the whole fleet',
    'bootpin' => 'read an issued PIN again',
    'plugin' => 'uploading a plugin needs full access',
    'savedfilter' => "appear in every user's filter picker",
    'audit' => 'shows attempted usernames; Manage sets how long it is kept',
    'network' => 'VLAN interfaces, DNS and lease import on this server',
    'impersonate' => 'act as another user',
    'agent' => 'token scopes only; changes no session check',
    'system' => 'database export with every stored secret; trusted certificate authorities'
];
$t->check('the help texts are the ones that were in brackets', $oldHelp === $help);
$grid = $xpath(TokenIssueForm::scopeMatrix('g', 'g[]', TokenIssueForm::scopeChoices(), []));
foreach (['the role page' => $x, 'the Custom grid of a token' => $grid] as $where => $doc) {
    $shown = [];
    foreach ($doc->query('//table//td/small') as $small) {
        $shown[] = trim($small->textContent);
    }
    $lost = array_diff($oldHelp, $shown);
    $t->check("$where shows each help text below the name [" . implode(', ', array_keys($lost)) . ']', [] === $lost);
}
$t->check(
    'the export warning is on the row of System',
    false !== strpos(
        $x->evaluate("string(//input[@id='perm-system-export']/ancestor::tr)"),
        'System: Export downloads the whole database, with password hashes and tokens.'
    )
);
$stay = 'This role also holds permissions that FOG does not know now, for example of a plugin that is off: ';
$t->check('no sentence about unknown permissions for a role without one', false === strpos($page, $stay));
$noBoxPage = $draw('rolePermission', ['host.view', 'host.gone', 'location.view', 'a<b.view', 'tasktype.1']);
$t->check(
    'a held name with no box is named, and escaped',
    false !== strpos($noBoxPage, $stay . 'host.gone, location.view, a&lt;b.view. They stay.')
);
$posted = [];
foreach (rolePageFind($xpath($noBoxPage), "//form[@id='role-permission-form']//input[@name='nobox[]']") as $input) {
    $posted[] = $input->getAttribute('type') . ' ' . $input->getAttribute('value')
        . ($input->hasAttribute('data-fog-no-field') ? '' : ' no opt-out');
}
$t->check(
    'and the form posts it [' . implode(', ', $posted) . ']',
    ['hidden host.gone', 'hidden location.view', 'hidden a<b.view'] === $posted
);

// A translation can give two sections one name. Both keep their areas.
eval(
    'class RolePageGroups {'
    . ' const AREA_GROUPS = [["host"], ["image"]];'
    . ' static function _menuSections() { return ['
    . '["label" => "Same", "nodes" => ["host"]],'
    . '["label" => "Same", "nodes" => ["image"]],'
    . '["label" => "Same", "nodes" => null]]; }'
    . FogTestHarness::liftMethod(
        dirname(__DIR__) . '/packages/web/src/Pages/RoleManagement.php',
        '_areaGroups'
    ) . '}'
);
$got = \call_user_func(['RolePageGroups', '_areaGroups'], ['host', 'image', 'madeup']);
$t->check(
    'two sections with one name keep the areas of both: ' . json_encode($got),
    ['Same' => ['host', 'image', 'madeup']] === $got
);

// ---------------------------------------------------------------------------
// Task Types.
// ---------------------------------------------------------------------------
$types = static function (array $held, array $mine = ['*']) use ($draw, $xpath) {
    $x = $xpath($draw('roleTaskType', $held, $mine));
    $out = ['inputs' => [], 'rows' => [], 'buttons' => []];
    foreach (rolePageFind($x, "//form[@id='role-tasktype-form']//*[@id='role-tasktype-list']/input") as $input) {
        $out['inputs'][] = $input->getAttribute('type') . ' ' . $input->getAttribute('name') . ' '
            . $input->getAttribute('value') . ($input->hasAttribute('disabled') ? ' off' : '')
            . ($input->hasAttribute('data-fog-no-field') ? '' : ' no opt-out');
    }
    foreach ($x->query("//table[@id='role-tasktype-table']/tbody/tr") as $tr) {
        $out['rows'][] = implode('|', array_map('trim', array_map(static function ($td) {
            return $td->textContent;
        }, rolePageFind($x, 'td', $tr))));
    }
    foreach (rolePageFind($x, "//button[starts-with(@id, 'tasktype-')]") as $button) {
        $out['buttons'][] = $button->getAttribute('id');
    }
    $out['state'] = trim($x->evaluate("string(//*[@id='role-tasktype-state'])"));
    $out['table inputs'] = $x->query("//table[@id='role-tasktype-table']//input")->length;
    return $out;
};
$both = ['tasktype-send', 'tasktype-allow', 'tasktype-deny'];
foreach ([
    'two types' => [['tasktype.1', 'tasktype.3'], ['*'], [
        'inputs' => ['hidden tasktype[] tasktype.1', 'hidden tasktype[] tasktype.3'],
        'rows' => ['Deploy|Yes|1', 'Capture|No|2', 'Debug <b>|Yes|3', 'Wake-Up|No|14'],
        'buttons' => $both,
        'state' => 'Allowed task types: 2 of 4'
    ]],
    'no type, for a user who may edit roles' => [['host.view'], ['role.view', 'role.edit'], [
        'inputs' => [],
        'rows' => ['Deploy|No|1', 'Capture|No|2', 'Debug <b>|No|3', 'Wake-Up|No|14'],
        'buttons' => $both,
        'state' => 'This role can start no task.'
    ]],
    'a type that is gone' => [['tasktype.9'], ['*'], [
        'inputs' => ['hidden tasktype[] tasktype.9'],
        'rows' => ['Deploy|No|1', 'Capture|No|2', 'Debug <b>|No|3', 'Removed task type|Yes|9', 'Wake-Up|No|14'],
        'buttons' => $both,
        'state' => 'This role can start no task.'
    ]],
    'all types' => [['tasktype.*'], ['*'], [
        'inputs' => [
            'hidden tasktype[] tasktype.1', 'hidden tasktype[] tasktype.2',
            'hidden tasktype[] tasktype.3', 'hidden tasktype[] tasktype.14'
        ],
        'rows' => ['Deploy|Yes|1', 'Capture|Yes|2', 'Debug <b>|Yes|3', 'Wake-Up|Yes|14'],
        'buttons' => $both,
        'state' => 'This role can start every task type.'
    ]],
    'full access' => [['*'], ['*'], [
        'inputs' => [
            'hidden tasktype[] tasktype.1 off', 'hidden tasktype[] tasktype.2 off',
            'hidden tasktype[] tasktype.3 off', 'hidden tasktype[] tasktype.14 off'
        ],
        'rows' => ['Deploy|Yes|1', 'Capture|Yes|2', 'Debug <b>|Yes|3', 'Wake-Up|Yes|14'],
        'buttons' => ['tasktype-send'],
        'state' => 'This role can start every task type.'
    ]],
    'a user who may not edit roles' => [['tasktype.1'], ['role.view'], [
        'inputs' => ['hidden tasktype[] tasktype.1'],
        'rows' => ['Deploy|Yes|1', 'Capture|No|2', 'Debug <b>|No|3', 'Wake-Up|No|14'],
        'buttons' => ['tasktype-send'],
        'state' => 'Allowed task types: 1 of 4'
    ]]
] as $what => list($held, $mine, $want)) {
    $got = $types($held, $mine);
    foreach ($want as $part => $value) {
        $t->check(
            "Task Types, $what: $part\n      want " . json_encode($value) . "\n      got  " . json_encode($got[$part]),
            $value === $got[$part]
        );
    }
    $t->check("Task Types, $what: no input in the table", 0 === $got['table inputs']);
}

$t->finish();
