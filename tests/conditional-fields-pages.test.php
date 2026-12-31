<?php
/**
 * The conditional fields of the pages themselves (#3385).
 *
 * The REAL page classes render their markup against a fake database. Then:
 *
 *  - tests/lib/conditional-fields-pages.js loads that markup into jsdom with
 *    jQuery and the real scripts, and drives it with real events. It skips
 *    when node or jsdom is missing, and fails then when CI is set.
 *  - The Network Settings rules of each field are compared here.
 *  - The server still refuses what the screen still shows: a default choice or
 *    WinPE media on a submenu, and a new user with no password confirmation.
 *
 * Usage: php tests/conditional-fields-pages.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';

use FOG\Items\PXEMenuOptions;

FogTestHarness::boot('conditional-fields-pages');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'cf-pages')
    ->set('password', 'x');
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
FogTestHarness::setStatic('Authorization', 'FOGUser', $user);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
define('FOG_VERSION', 'test');
define('FOG_BCACHE_VER', 'test');

// A storage group answers "who is your master" through this event; the snapin
// edit form lists that node's files.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MASTER_STORAGE_NODE',
    function ($arguments) {
        $node = new \FOG\Items\StorageNode();
        $prop = new \ReflectionProperty($node, 'databaseFields');
        $prop->setAccessible(true);
        foreach (array_keys((array)$prop->getValue($node)) as $key) {
            $node->set($key, 1);
        }
        $node->set('snapinfiles', ['a.sh', 'b.sh']);
        $arguments['StorageNode'] = $node;
    }
);

// Menu items 5 (the default choice) and 6 (WinPE media 1), and what was
// written.
$GLOBALS['cf_writes'] = [];
$db->responder = function ($sql, $p) {
    $p = (array)$p;
    if (preg_match('#^(INSERT|UPDATE|DELETE)#', $sql)) {
        $GLOBALS['cf_writes'][] = $sql;
        return [];
    }
    if (0 === strpos($sql, 'SELECT `pxeMenu`.* FROM `pxeMenu`')) {
        $id = (int)($p[':id'] ?? 0);
        return [
            'pxeID' => $id,
            'pxeName' => 'item' . $id,
            'pxeDesc' => '',
            'pxeParams' => '',
            'pxeRegOnly' => 2,
            'pxeArgs' => '',
            'pxeDefault' => 5 === $id ? 1 : 0,
            'pxeHotKeyEnable' => 0,
            'pxeKeySequence' => '',
            'pxeOrder' => null,
            'pxeSubmenu' => 0,
            'pxeParentID' => null,
            'pxeWinpeID' => 6 === $id ? 1 : null
        ];
    }
    if (0 === strpos($sql, 'SELECT `winpeMedia`.*')) {
        $row = ['wpmID' => 1, 'wpmName' => 'media'];
        foreach (['Description', 'BcdSHA256', 'BcdSize', 'SdiSHA256', 'SdiSize',
            'WimSHA256', 'WimSize', 'CreatedTime', 'CreatedBy', 'WimImaging'
        ] as $column) {
            $row['wpm' . $column] = '';
        }
        return $row;
    }
    if (false !== strpos($sql, 'globalSettings') && false !== strpos($sql, 'IN (:')) {
        return array_fill(0, count($p), ['settingValue' => '1', 'settingKey' => 'x']);
    }
    return null;
};

$page = function ($class, $node, $obj = null) {
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'add';
    $page = new $class();
    if ($obj) {
        $prop = new \ReflectionProperty($page, 'obj');
        $prop->setAccessible(true);
        $prop->setValue($page, $obj);
    }
    return $page;
};

/*
 * The child that posts a new user: addPost() answers and exits.
 */
if ('adduser' === ($argv[1] ?? '')) {
    $GLOBALS['filter_input_fixture'][INPUT_POST] = [
        'user' => 'newperson',
        'password' => 'Str0ng!Passw0rd#1',
        'password_name' => (string)($argv[2] ?? '')
    ];
    register_shutdown_function(function () {
        echo "\n" . json_encode([
            'code' => http_response_code(),
            'inserted' => (bool)preg_grep('#^INSERT INTO `users`#', $GLOBALS['cf_writes'])
        ]);
        FogTestHarness::markVerdict();
    });
    $page(\FOG\Pages\UserManagement::class, 'user')->addPost();
    exit;
}

$t = new FogChecks();

/**
 * What a page method prints or returns.
 *
 * @param callable $render the call
 *
 * @return string
 */
$capture = function (callable $render) {
    ob_start();
    try {
        $ret = $render();
    } finally {
        $out = ob_get_clean();
    }
    return $out . (is_string($ret) ? $ret : '');
};
$call = function ($object, $method, ...$args) {
    $m = new \ReflectionMethod($object, $method);
    $m->setAccessible(true);
    return $m->invoke($object, ...$args);
};

/*
 * Network Settings: the rules of each field.
 */
$network = $page(\FOG\Pages\NetworkManagement::class, 'network');
$config = ['DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq'];
$all = \FOG\Net\NetworkSettings::editableKeys($config);
$kea = \FOG\Net\NetworkSettings::editableKeys(['DHCP_engine' => 'kea'] + $config);
$rules = function ($key, array $keys) use ($call, $network) {
    preg_match_all(
        "/data-(show|require|enable)-when='([^']*)'/",
        $call($network, '_netSettingsWhen', $key, $keys),
        $m,
        PREG_SET_ORDER
    );
    $out = [];
    foreach ($m as $one) {
        $out[$one[1]] = json_decode($one[2], true);
    }
    return $out;
};
$set = ['not' => ['']];
$yes = ['yes'];
$slaac = ['ns-DHCP6_slaac' => $yes];
$boot = ['ns-DHCP6_boot_only' => $yes];
$want = [
    'DHCP6_range_start' => ['require' => [
        ['ns-DHCP6_range_end' => $set], $slaac, $boot
    ]],
    'DHCP6_range_end' => ['require' => [
        ['ns-DHCP6_range_start' => $set], $slaac, $boot
    ]],
    'DHCP6_ra' => [
        'show' => [
            ['ns-DHCP6_range_start' => $set, 'ns-DHCP6_range_end' => $set],
            ['ns-DHCP6_stateless' => $yes],
            ['ns-DHCP6_ra' => $set]
        ],
        'require' => [$slaac]
    ],
    'DHCP6_slaac' => ['show' => [
        [
            'ns-DHCP6_stateless' => [''],
            'ns-DHCP6_range_start' => $set,
            'ns-DHCP6_ra' => $set
        ],
        $slaac
    ]],
    'DHCP6_boot_only' => ['show' => [
        ['ns-DHCP6_stateless' => [''], 'ns-DHCP6_range_start' => $set],
        $boot
    ]],
    'DHCP6_stateless' => ['show' => [
        ['ns-DHCP6_range_start' => [''], 'ns-DHCP6_range_end' => ['']],
        ['ns-DHCP6_stateless' => $yes]
    ]],
    'DHCP_dnsmasq_domain' => ['show' => [
        ['ns-DHCP_dnsmasq_dns' => $yes],
        ['ns-DHCP_dnsmasq_domain' => $set]
    ]],
    'DHCP_router' => []
];
foreach ($want as $key => $expected) {
    $t->check("Network Settings rules of $key", $rules($key, $all) === $expected);
}
// Kea has no SLAAC, stateless or router advertisements: a field it lacks
// counts as empty.
$t->check(
    'Kea: a range end is required by the other end or by boot only',
    $rules('DHCP6_range_start', $kea) === ['require' => [
        ['ns-DHCP6_range_end' => $set], $boot
    ]]
);
$t->check(
    'Kea: boot only shows with a range',
    $rules('DHCP6_boot_only', $kea) === ['show' => [
        ['ns-DHCP6_range_start' => $set], $boot
    ]]
);

/*
 * The markup the jsdom half drives.
 */
$rows = '';
foreach ($all as $key) {
    $rows .= $call(
        $network,
        '_netSettingsRow',
        $key,
        '',
        '',
        false,
        $call($network, '_netSettingsWhen', $key, $all)
    );
}
// An IPv6 site with no network, as the scopes table gets it.
$answer = $db->responder;
$db->responder = function ($sql, $p) use ($answer) {
    if (false === strpos($sql, 'FROM `networkScopes`')) {
        return $answer($sql, $p);
    }
    return [[
        'nsID' => 9, 'nsName' => 'Annex', 'nsDescription' => '', 'nsVLAN' => null, 'nsKind' => 'relay',
        'nsInterface' => '', 'nsNetwork' => null, 'nsPrefix' => null, 'nsRangeStart' => '', 'nsRangeEnd' => '',
        'nsRouter' => '', 'nsDNS' => '', 'nsLeaseTime' => null, 'nsEnabled' => 0, 'nsState' => 'pending',
        'nsMessage' => '', 'nsUpdatedAt' => null, 'nsRegProfileID' => null, 'nsFamily' => 'v6'
    ]];
};
$scopeRows = array_column($call($network, '_scopeRows'), null, 'id');
$scopeRow = $scopeRows[9] ?? [];
$db->responder = $answer;
$fragments = [
    'netsettings' => '<form>' . $rows . '</form>',
    'dns' => implode('', (array)$call($network, '_dnsRecordModals', true)),
    'scopes' => $call($network, '_scopeModals', ['NET_interface' => 'no-such-if'], [], [], false),
    'scopesSite' => $call($network, '_scopeModals', ['NET_interface' => 'no-such-if'], [], [], true),
    'scopesTable' => $call($network, '_scopesTable', true, false),
    'scopesSiteTable' => $call($network, '_scopesTable', true, true),
    'scopeRow' => $scopeRow
];
$fragments['autologout'] = $capture(function () use ($page) {
    $settings = $page(\FOG\Pages\ServiceConfigurationPage::class, 'service');
    // The page finds a module by its short name (#4043).
    FogTestHarness::setStatic(
        \FOG\Pages\ServiceConfigurationPage::class,
        '_modules',
        [(object)['id' => 1, 'name' => 'Any name', 'shortName' => 'autologout', 'isDefault' => 1]]
    );
    $settings->serviceAutologout();
});
$role = (new \FOG\Items\Role())->set('id', 2)->set('name', 'r');
$fragments['roleperm'] = $capture(function () use ($page, $role) {
    $page(\FOG\Pages\RoleManagement::class, 'role', $role)->rolePermission();
});
$fragments['roletask'] = $capture(function () use ($page, $role) {
    $page(\FOG\Pages\RoleManagement::class, 'role', $role)->roleTaskType();
});
$fragments['kernel'] = $capture(function () use ($page) {
    $page(\FOG\Pages\KernelManagement::class, 'about')->kernel();
});
$fragments['tokens'] = $capture(function () use ($page) {
    $page(\FOG\Pages\HostManagement::class, 'host')->agentTokens();
});
$fragments['snapin'] = $capture(function () use ($page) {
    $snapin = (new \FOG\Items\Snapin())->set('id', 1)->set('name', 's');
    $page(\FOG\Pages\SnapinManagement::class, 'snapin', $snapin)->snapinGeneral();
});
$fragments['ipxe'] = $capture(function () use ($page) {
    $page(\FOG\Pages\IpxeManagement::class, 'ipxe')->add();
});
$fragments['regprofileadd'] = $capture(function () use ($page) {
    $page(\FOG\Pages\RegProfileManagement::class, 'regprofile')->add();
});
$fragments['regprofileaddmodal'] = $capture(function () use ($page) {
    $page(\FOG\Pages\RegProfileManagement::class, 'regprofile')->addModal();
});
$fragments['regprofileedit'] = $capture(function () use ($page) {
    $profile = (new \FOG\Items\RegProfile())->set('id', 1)->set('name', 'p')
        ->set('deploy', 1)->set('shutdown', 1);
    $page(\FOG\Pages\RegProfileManagement::class, 'regprofile', $profile)->regprofileGeneral();
});
$fragments['useraddmodal'] = $capture(function () use ($page) {
    $page(\FOG\Pages\UserManagement::class, 'user')->addModal();
});

/*
 * The server refuses what the screen keeps showing, and writes nothing.
 */
$editAsSubmenu = function ($id, array $post) use ($page) {
    $item = new PXEMenuOptions($id);
    $p = $page(\FOG\Pages\IpxeManagement::class, 'ipxe', $item);
    $GLOBALS['filter_input_fixture'][INPUT_POST] = [
        'ipxe' => 'item' . $id,
        'submenu' => 'on'
    ] + $post;
    $_POST = $GLOBALS['filter_input_fixture'][INPUT_POST];
    $GLOBALS['cf_writes'] = [];
    $error = '';
    try {
        $p->ipxeGeneralPost();
        $item->save();
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
    $_POST = [];
    $GLOBALS['filter_input_fixture'] = [];
    return [$error, $GLOBALS['cf_writes']];
};
list($error, $writes) = $editAsSubmenu(5, ['default' => 'on']);
$t->check(
    'Submenu on the default item is refused with the old message: ' . $error,
    'A submenu cannot be the default item. It has no countdown, so the host would wait at the menu.' === $error
);
$t->check('and nothing is written', [] === $writes);
list($error, $writes) = $editAsSubmenu(6, ['winpe' => '1']);
$t->check(
    'Submenu on a WinPE item is refused with the old message: ' . $error,
    'A submenu cannot be a WinPE entry.' === $error
);
$t->check('and nothing is written', [] === $writes);

$addUser = function ($confirm) {
    $out = (string)shell_exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' adduser ' . escapeshellarg($confirm) . ' 2>/dev/null'
    );
    $lines = explode("\n", trim($out));
    $last = json_decode((string)array_pop($lines), true);
    return [implode("\n", $lines), (array)$last];
};
list($body, $result) = $addUser('');
$t->check(
    'a new user with an empty password confirmation is refused: ' . $body,
    false !== strpos($body, 'Confirm the password.')
    && 400 === ($result['code'] ?? 0)
    && false === ($result['inserted'] ?? null)
);
list($body, $result) = $addUser('Str0ng!Passw0rd#1');
$t->check(
    'and with it filled, that message is gone: ' . $body,
    '' !== $body && false === strpos($body, 'Confirm the password.')
);

/*
 * The jsdom half.
 */
$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    if (getenv('CI')) {
        $t->check('node is installed', false);
    } else {
        echo "SKIP: node is not installed; the page half did not run\n";
    }
    $t->finish();
}
$file = tempnam(sys_get_temp_dir(), 'cfpages');
file_put_contents($file, json_encode($fragments, JSON_INVALID_UTF8_SUBSTITUTE));
passthru(
    escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/lib/conditional-fields-pages.js')
    . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(dirname(__DIR__)),
    $status
);
unlink($file);
$t->check('the page half passed in jsdom (see its FAIL lines)', 0 === $status);
$t->finish();
