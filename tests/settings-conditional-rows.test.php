<?php
/**
 * FOG Settings hides a setting that has no effect (#3385).
 *
 * The rules are the 'when' map of FOGConfigurationPage::_settingsMeta(). The
 * REAL page renders its body against a fake database. Then:
 *
 *  - every key and every controller of the map is a real setting, and every
 *    controller is a control on the page whose id is the setting key;
 *  - a setting that some code reads while its feature is off has no rule;
 *  - tests/lib/settings-conditional-rows.js loads the markup into jsdom with
 *    the real page scripts and drives it. It skips when node or jsdom is
 *    missing, and fails then when CI is set.
 *
 * Usage: php tests/settings-conditional-rows.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('settings-conditional-rows');
$db = FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$t = new FogChecks();

$page = (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))
    ->newInstanceWithoutConstructor();
$metaMethod = new \ReflectionMethod($page, '_settingsMeta');
$metaMethod->setAccessible(true);
$render = new \ReflectionMethod($page, '_renderSettings');
$render->setAccessible(true);

// The settings the page renders, and what each holds.
$GLOBALS['cr_rows'] = [];
$db->responder = function ($sql) {
    return false === strpos($sql, 'settingCategory') ? null : $GLOBALS['cr_rows'];
};

$renderAs = function (array $perms) use ($render, $page) {
    $user = (new \FOG\Items\User())->set('id', 7)->set('name', 'viewer');
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
    return (string)$render->invoke($page);
};
$renderAs(['*']);
$when = $metaMethod->invoke($page)['when'];

// The rules as they are meant to be, written out, so that a lost rule, a wrong
// controller or a missing link of a chain fails here.
$expected = [
    'FOG_PROXY_PORT' => ['FOG_PROXY_IP' => ['not' => ['']]],
    'FOG_PROXY_USERNAME' => ['FOG_PROXY_IP' => ['not' => ['']]],
    'FOG_PROXY_PASSWORD' => [
        'FOG_PROXY_IP' => ['not' => ['']],
        'FOG_PROXY_USERNAME' => ['not' => ['']]
    ],
    'FOG_PXE_HIDDENMENU_TIMEOUT' => ['FOG_PXE_MENU_HIDDEN' => ['checked']],
    'FOG_KEY_SEQUENCE' => ['FOG_PXE_MENU_HIDDEN' => ['checked']],
    'FOG_REGISTRATION_SB_SETUP' => ['FOG_REGISTRATION_ENABLED' => ['checked']],
    'FOG_QUICKREG_AUTOPOP' => ['FOG_REGISTRATION_ENABLED' => ['checked']],
    'FOG_QUICKREG_PROD_KEY_BIOS' => ['FOG_REGISTRATION_ENABLED' => ['checked']]
];
foreach ([
    'FOG_QUICKREG_IMG_ID', 'FOG_QUICKREG_OS_ID', 'FOG_QUICKREG_IMG_WHEN_REG',
    'FOG_QUICKREG_GROUP_ASSOC', 'FOG_QUICKREG_SYS_NAME',
    'FOG_QUICKREG_SYS_NUMBER'
] as $key) {
    $expected[$key] = [
        'FOG_REGISTRATION_ENABLED' => ['checked'],
        'FOG_QUICKREG_AUTOPOP' => ['checked']
    ];
}
foreach ([
    'FOG_API_RATE_LIMIT_ENABLED' => [
        'FOG_API_RATE_LIMIT_PER_MINUTE', 'FOG_API_RATE_LIMIT_ANON_PER_MINUTE',
        'FOG_API_AUTH_FAIL_LIMIT', 'FOG_API_AUTH_FAIL_WINDOW'
    ],
    'PINGHOSTGLOBALENABLED' => [
        'PINGHOSTPORT', 'PINGHOSTTIMEOUT', 'PINGHOSTUSEICMP'
    ],
    'IMAGEVERIFYGLOBALENABLED' => [
        'IMAGEVERIFYSCHEDULE', 'IMAGEVERIFYMAXJOBS', 'IMAGEVERIFYREADLIMIT'
    ],
    'SYNCREPLICATORGLOBALENABLED' => [
        'SYNCREPLICATORSNAPINSENABLED', 'SYNCREPLICATORSYNCPATHSENABLED'
    ],
    'RETENTIONGLOBALENABLED' => [
        'FOG_AUDIT_RETENTION_DAYS', 'FOG_HISTORY_RETENTION_DAYS',
        'FOG_TASKLOG_RETENTION_DAYS', 'FOG_HOSTUSERSESSION_RETENTION_DAYS',
        'FOG_STORAGESCRIPT_HISTORY_RETENTION_DAYS',
        'FOG_DISKHEALTH_RETENTION_DAYS',
        'FOG_NETDISCOVERY_HISTORY_RETENTION_DAYS', 'FOG_WEBHOOK_RETENTION_DAYS'
    ],
    'AGENTRELEASESYNCGLOBALENABLED' => ['FOG_AGENT_KEEP_VERSIONS'],
    'MULTICASTGLOBALENABLED' => [
        'FOG_MULTICAST_ADDRESS', 'FOG_MULTICAST_DUPLEX',
        'FOG_MULTICAST_BUDGET_ADMISSION'
    ]
] as $controller => $ruled) {
    foreach ($ruled as $key) {
        $expected[$key] = [$controller => ['checked']];
    }
}
$got = $when;
ksort($got);
ksort($expected);
$different = array_keys(
    array_filter(
        $expected + $got,
        function ($rule, $key) use ($expected, $got) {
            return ($expected[$key] ?? null) !== ($got[$key] ?? null);
        },
        ARRAY_FILTER_USE_BOTH
    )
);
$t->check(
    'the page has exactly the expected rules: ' . implode(', ', $different),
    $expected === $got
);

$controllers = [];
foreach ($when as $rule) {
    $controllers += $rule;
}

/*
 * Every key and every controller is a real setting.
 */
$commons = dirname(__DIR__) . '/packages/web/commons/';
$schema = '';
foreach (array_merge(
    [$commons . 'schema.php', $commons . 'schema-named.php'],
    glob($commons . 'schema-named/*.php')
) as $file) {
    $schema .= file_get_contents($file);
}
$unknown = [];
foreach (array_keys($when + $controllers) as $key) {
    if (false === strpos($schema, "'" . $key . "'")) {
        $unknown[] = $key;
    }
}
$t->check(
    'every key and controller is a setting of the schema: ' . implode(', ', $unknown),
    count($when) > 0 && [] === $unknown
);

/*
 * A setting that code reads while its feature is off stays on the screen.
 * conditional-fields-audit.md names each reader.
 */
$kept = [
    'FOG_AGENT_DESIRED_VERSION', 'FOG_AGENT_UPDATE_RINGS', 'FOG_EMAIL_ADDRESS',
    'FOG_FROM_EMAIL', 'FOG_PXE_MENU_TIMEOUT', 'FOG_API_TOKEN',
    'FOG_API_ALLOW_HTTP', 'FOG_API_TRUSTED_PROXIES',
    'FOG_API_REFUSE_LEGACY_AUTH', 'FOG_PLUGIN_UI_INSTALL_ENABLED',
    'PLUGINRUNNERGLOBALENABLED', 'FOG_HOST_IDENTIFY_SMBIOS_IGNORE',
    'FOG_DIRECTORY_LDAP_URI', 'FOG_DIRECTORY_BIND_DN',
    'FOG_DIRECTORY_BIND_PASSWORD', 'FOG_DIRECTORY_CA_CERT',
    'FOG_DIRECTORY_BASE_DN', 'IMAGECHUNKINDEX', 'SYNCREPLICATORIMAGESENABLED',
    'FOG_USERTRACKING_RETENTION_DAYS', 'FOG_RECYCLEBIN_RETENTION_DAYS',
    'FOG_TFTP_PXE_KERNEL', 'FOG_TFTP_PXE_KERNEL_32', 'FOG_TFTP_PXE_KERNEL_ARM',
    'FOG_PXE_BOOT_IMAGE', 'FOG_PXE_BOOT_IMAGE_32', 'FOG_PXE_BOOT_IMAGE_ARM',
    'FOG_MEMTEST_KERNEL', 'FOG_REGISTRATION_SB_CONFIRM_REBOOT',
    'IMAGEVERIFYREPAIR', 'IMAGEVERIFYVALIDDAYS'
];
$t->check(
    'a setting with a reader while its feature is off has no rule: '
    . implode(', ', array_intersect($kept, array_keys($when))),
    [] === array_intersect($kept, array_keys($when))
);

/*
 * The fixtures. The rows go in two categories so that a badge count is per
 * category, plus the email category, which also draws the test email rows, and
 * a Ping Host category in which every row has a rule.
 */
$off = [];
foreach ($controllers as $key => $condition) {
    $off[$key] = isset($condition['min']) || ['checked'] === $condition ? '0' : '';
}
$on = [];
foreach ($controllers as $key => $condition) {
    $on[$key] = isset($condition['min']) || ['checked'] === $condition ? '1' : 'x';
}
$keys = array_merge(
    array_keys($when + $controllers),
    ['FOG_EMAIL_ACTION', 'FOG_EMAIL_ADDRESS', 'FOG_API_TOKEN']
);
$rowsFor = function (array $values) use ($keys) {
    $rows = [];
    foreach ($keys as $i => $key) {
        $category = $i % 2 ? 'Second' : 'First';
        if (0 === strpos($key, 'FOG_EMAIL_')) {
            $category = 'FOG Email Settings';
        } elseif (preg_match('/^PINGHOST(PORT|TIMEOUT|USEICMP)$/', $key)) {
            $category = 'Ping Host Settings';
        }
        $rows[] = [
            'settingID' => $i + 1,
            'settingKey' => $key,
            'settingDesc' => 'test',
            'settingValue' => $values[$key] ?? '',
            'settingCategory' => $category
        ];
    }
    return $rows;
};

$fragments = [];
$GLOBALS['cr_rows'] = $rowsFor($off);
$fragments['off'] = $renderAs(['*']);
$fragments['viewer'] = $renderAs(['about.view', 'settings.view', 'audit.manage']);
$fragments['noaudit'] = $renderAs(['about.view', 'settings.view', 'settings.edit']);
$GLOBALS['cr_rows'] = $rowsFor($on);
$fragments['on'] = $renderAs(['*']);

/*
 * Every controller is a control whose id is its setting key.
 */
$dom = new \DOMDocument();
@$dom->loadHTML($fragments['off']);
$notControls = [];
foreach (array_keys($controllers) as $key) {
    $el = $dom->getElementById($key);
    if (!$el || !in_array($el->nodeName, ['input', 'select', 'textarea'], true)) {
        $notControls[] = $key;
    }
}
$t->check(
    'every controller is a control with the id of its setting: '
    . implode(', ', $notControls),
    [] === $notControls
);
$notBoxes = [];
foreach ($controllers as $key => $condition) {
    $el = $dom->getElementById($key);
    if (['checked'] === $condition
        && (!$el || 'checkbox' !== $el->getAttribute('type'))
    ) {
        $notBoxes[] = $key;
    }
}
$t->check(
    'every controller with a "checked" rule is a checkbox: '
    . implode(', ', $notBoxes),
    [] === $notBoxes
);
$t->check(
    'the plugin task runner switch is a checkbox too',
    isset($metaMethod->invoke($page)['checkbox']['PLUGINRUNNERGLOBALENABLED'])
);

$t->check(
    'a user without audit.manage gets no retention row',
    false === strpos($fragments['noaudit'], '_RETENTION_DAYS')
);
$t->check(
    'a user with it gets the retention rows',
    false !== strpos($fragments['off'], 'FOG_AUDIT_RETENTION_DAYS')
);

// A plugin takes a controller off the page.
$hooks = new \FOG\Base\HookManager();
$hooks->register(
    'SETTINGS_HIDDEN',
    function (&$args) {
        $args['hidden']['FOG_PROXY_IP'] = true;
    }
);
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
$GLOBALS['cr_rows'] = $rowsFor($off);
$fragments['nocontroller'] = $renderAs(['*']);

$css = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/management/css/fog-default-ui.min.css'
);
$t->check(
    'the built CSS shows a hidden setting during a search',
    false !== strpos($css, '.settings-layout.searching .settings-when.d-none{display:block !important}')
);
$t->check(
    'and shows its note only then',
    false !== strpos($css, '.settings-when-note{display:none}')
    && false !== strpos($css, '.settings-layout.searching .settings-when.d-none .settings-when-note{display:block}')
);
$t->check(
    'and never shows the empty category line during a search',
    false !== strpos($css, '.settings-layout.searching .settings-empty-note{display:none !important}')
);

$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    if (getenv('CI')) {
        $t->check('node is installed', false);
    } else {
        echo "SKIP: node is not installed; the page half did not run\n";
    }
    $t->finish();
}
$file = tempnam(sys_get_temp_dir(), 'settingsrows');
file_put_contents(
    $file,
    json_encode(
        ['when' => $expected, 'fragments' => $fragments],
        JSON_INVALID_UTF8_SUBSTITUTE
    )
);
passthru(
    escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/lib/settings-conditional-rows.js')
    . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(dirname(__DIR__)),
    $status
);
unlink($file);
$t->check('the page half passed in jsdom (see its FAIL lines)', 0 === $status);
$t->finish();
