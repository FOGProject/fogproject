<?php
/**
 * A sensitive setting's value is shown nowhere in plain text (#2672).
 *
 * Two paths leaked it even though the settings input is masked:
 *
 *   1. The settings page put the first 200 characters of every value into the
 *      row's data-search attribute, which is readable page source.
 *   2. A Setting save under an active audit gave Redaction::values() only the
 *      field name 'value'. That name matches no credential pattern, so the
 *      old and new password went into auditChange.
 *
 * What is pinned:
 * - a sensitive setting's value is in no part of the rendered page;
 * - a non-sensitive setting's value is still in its data-search;
 * - Redaction::values() redacts the value of a sensitive Setting and keeps
 *   the old and new value of a non-sensitive one;
 * - the real path (Audit::changes) stores redacted=1 and no value for the
 *   sensitive setting, and the old/new values for the other.
 *
 * Fake database: no server, so it runs beside the other tests.
 *
 * Usage: php tests/sensitive-setting-not-leaked.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('sensitive-setting-not-leaked');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

$secret = 'hunter2-SECRETVALUE-9f3a';
$plain = 'plainvalue-visible-77b1';

// The settings page's one SELECT, answered with one sensitive setting and
// one ordinary setting in the same category.
$db->responder = function ($sql) use ($secret, $plain) {
    if (false === strpos($sql, 'settingCategory')) {
        return null;
    }
    return [
        [
            'settingID' => 1,
            'settingKey' => 'FOG_AD_DEFAULT_PASSWORD',
            'settingDesc' => 'test',
            'settingValue' => $secret,
            'settingCategory' => 'Directory'
        ],
        [
            'settingID' => 2,
            'settingKey' => 'FOG_SOME_PLAIN_SETTING',
            'settingDesc' => 'test',
            'settingValue' => $plain,
            'settingCategory' => 'Directory'
        ],
        [
            'settingID' => 3,
            'settingKey' => 'FOG_PROXY_PASSWORD',
            'settingDesc' => 'test',
            'settingValue' => 'proxy-PWVALUE-1a2b',
            'settingCategory' => 'Directory'
        ],
        [
            'settingID' => 4,
            'settingKey' => 'FOG_STORAGENODE_MYSQLPASS',
            'settingDesc' => 'test',
            'settingValue' => 'snmysql-PWVALUE-3c4d',
            'settingCategory' => 'Directory'
        ],
        [
            'settingID' => 5,
            'settingKey' => 'FOG_NODE_SECRET',
            'settingDesc' => 'test',
            'settingValue' => 'nodesecret-VALUE-5e6f',
            'settingCategory' => 'Directory'
        ],
        [
            'settingID' => 6,
            'settingKey' => 'FOG_API_TOKEN',
            'settingDesc' => 'test',
            'settingValue' => 'apitoken-VALUE-7a8b',
            'settingCategory' => 'Directory'
        ],
    ];
};

$page = (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))
    ->newInstanceWithoutConstructor();
$m = new \ReflectionMethod($page, '_renderSettings');
$m->setAccessible(true);

// Render as a user holding exactly these permissions.
$renderAs = function (array $perms) use ($m, $page) {
    $user = (new \FOG\Items\User())->set('id', 7)->set('name', 'viewer');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
    return (string)$m->invoke($page);
};
$html = $renderAs(['settings.view']);
$editorHtml = $renderAs(['settings.view', 'settings.edit']);

$t->check(
    'the page renders both settings',
    false !== strpos($html, 'FOG_AD_DEFAULT_PASSWORD')
        && false !== strpos($html, 'FOG_SOME_PLAIN_SETTING')
);
$t->check(
    'a sensitive setting value is nowhere in the page source',
    false === stripos($html, $secret)
);
$t->check(
    'a non-sensitive setting value is still in its data-search',
    1 === preg_match(
        '/data-search="[^"]*' . preg_quote(strtolower($plain), '/') . '[^"]*"/',
        $html
    )
);
foreach ([
    'proxy-PWVALUE-1a2b', 'snmysql-PWVALUE-3c4d',
    'nodesecret-VALUE-5e6f', 'apitoken-VALUE-7a8b',
    base64_encode('apitoken-VALUE-7a8b'),
] as $v) {
    $t->check(
        "view-only render never contains $v",
        false === stripos($html, $v)
    );
}
$t->check(
    'an editor still sees the storage node MySQL password (unchanged)',
    false !== strpos($editorHtml, 'snmysql-PWVALUE-3c4d')
);
$t->check(
    'the settings list tester endpoint no longer exists',
    !method_exists(\FOG\Pages\FOGConfigurationPage::class, 'getSettingsList')
);

// Redaction::values() on a Setting model.
$sensitive = (new \FOG\Items\Setting())
    ->set('name', 'FOG_AD_DEFAULT_PASSWORD');
$ordinary = (new \FOG\Items\Setting())
    ->set('name', 'FOG_SOME_PLAIN_SETTING');

$r = \FOG\Auth\Redaction::values($sensitive, 'value', 'old-secret', 'new-secret');
$t->check(
    'Redaction::values() redacts a sensitive setting value',
    1 === $r['redacted'] && null === $r['old'] && null === $r['new']
);
$r = \FOG\Auth\Redaction::values($ordinary, 'value', 'a', 'b');
$t->check(
    'Redaction::values() keeps a non-sensitive setting value',
    0 === $r['redacted'] && 'a' === $r['old'] && 'b' === $r['new']
);
$r = \FOG\Auth\Redaction::values($sensitive, 'description', 'a', 'b');
$t->check(
    'a sensitive setting still records its other fields',
    0 === $r['redacted'] && 'a' === $r['old'] && 'b' === $r['new']
);

// The real caller: Audit::changes(), with every bound value captured.
$bound = [];
$db->responder = function ($sql, $params) use (&$bound) {
    if (0 === strpos($sql, 'INSERT INTO `auditChange`')) {
        $bound[] = $params;
    }
    return null;
};
$header = (new \FOG\Items\AuditLog())->set('id', 5);
// The header's id makes it valid, so Audit::changes() passes its own guard
// and writes one row per change.
$stored = [];
foreach ([[$sensitive, 'old-secret', 'new-secret'], [$ordinary, 'a', 'b']] as $c) {
    $bound = [];
    \FOG\Audit\Audit::changes(
        $header,
        $c[0],
        7,
        ['value' => [$c[1], $c[2]]]
    );
    $stored[] = json_encode($bound);
}
$t->check(
    'Audit::changes() writes a row for each setting',
    '[]' !== $stored[0] && '[]' !== $stored[1]
);
$t->check(
    'a sensitive setting audit row carries no value and is marked redacted',
    false === strpos($stored[0], 'old-secret')
        && false === strpos($stored[0], 'new-secret')
        && false !== strpos($stored[0], ':acRedacted_insert":1')
);
$t->check(
    'a non-sensitive setting audit row carries old and new',
    false !== strpos($stored[1], '"a"') && false !== strpos($stored[1], '"b"')
);

$t->finish();
