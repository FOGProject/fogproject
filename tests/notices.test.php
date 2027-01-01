<?php
/**
 * The notices above every page (#3974): who sees them, what hides them, what
 * a plugin may add, and what the session keeps.
 *
 * THE RULE. Notices::visible() answers from the session for five minutes, and
 * reads the permission and the hide choice of the user on every call. Anything
 * but a valid choice with the same stamp shows the notice.
 *
 * The checks themselves run against a real database in
 * tests/notices-db.test.php. Here the session already holds their answers, so
 * a check that runs shows as a statement in the log of the fake database.
 *
 * Usage: php tests/notices.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\User;
use FOG\Managers\UserPrefManager;
use FOG\Util\Notices;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('notices');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
// logFault() writes here: this run has no fault folder.
$log = FOG_LOG_DIR . '/notices.log';
ini_set('error_log', $log);

$t->check('FOG\Util\Notices exists', class_exists(Notices::class));
if (!class_exists(Notices::class)) {
    $t->finish();
}

$now = 2000000000;
/** @var array<int, array<string, string>> $prefs */
$prefs = [];
$db->responder = static function ($sql, $params) use (&$prefs) {
    if (false === strpos($sql, 'FROM `userPrefs`') || 0 !== strpos($sql, 'SELECT')) {
        return null;
    }
    $rows = [];
    foreach ($prefs[$params[':uid']] ?? [] as $key => $value) {
        $rows[] = ['upKey' => $key, 'upValue' => $value];
    }
    return $rows;
};

// No image waits for a storage pool: tests/image-copy-wait-db.test.php has the
// waits.
$db->pdo->rowCount = 0;

/**
 * Signs in a user with these permissions.
 */
$as = static function (int $id, array $perms) {
    $user = (new User())->set('id', $id)->set('name', 'user' . $id);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [$id => $perms]);
};
/**
 * A session in which each check found its problem for this user.
 */
$found = static function (int $id, int $at): array {
    $facts = [
        'plugin-update' => ['stamp' => 'p1', 'level' => 'warning', 'count' => 2],
        'login-retention' => ['stamp' => '1', 'level' => 'warning'],
        'stored-key' => ['stamp' => '1', 'level' => 'danger'],
        'https-certificate' => ['stamp' => 'warning:9', 'level' => 'warning', 'days' => 20]
    ];
    $kept = [];
    foreach ($facts as $key => $fact) {
        $kept[$key] = ['ts' => $at, 'fact' => $fact];
    }
    return [Notices::SESSION_KEY => [$id => $kept]];
};
$keys = static function (array $session, int $at) use ($db): array {
    $db->log = [];
    $db->pdo->log = [];
    return array_column(Notices::visible(false, $at, $session), 'key');
};
$all = ['stored-key', 'plugin-update', 'login-retention', 'https-certificate'];

// ------------------------------------------------------------ order and text
$as(3, ['*']);
$session = $found(3, $now);
$list = Notices::visible(false, $now, $session);
$t->check('danger comes first, then the order of the table', $all === array_column($list, 'key'));
$byKey = array_column($list, null, 'key');
$t->check(
    'each notice has exactly the fields',
    ['key', 'stamp', 'level', 'title', 'names', 'more', 'text', 'link'] === array_keys($list[0])
);
$t->check(
    'these four name nothing',
    [[], [], [], []] === array_column($list, 'names') && ['', '', '', ''] === array_column($list, 'more')
);
$t->check('the title carries the count', '2 plugins need a database update' === $byKey['plugin-update']['title']);
$t->check(
    'the plugin notice links to the Plugins page',
    ['url' => '?node=plugin', 'text' => 'Open Plugins'] === $byKey['plugin-update']['link']
    && 'Apply the update on the Plugins page.' === $byKey['plugin-update']['text']
);
$t->check(
    'the login records notice links to its setting',
    '?node=about&sub=settings&search=FOG_USERTRACKING_RETENTION_DAYS' === $byKey['login-retention']['link']['url']
    && 'Choose a window' === $byKey['login-retention']['link']['text']
);
$t->check(
    'the other two have no link',
    null === $byKey['stored-key']['link'] && null === $byKey['https-certificate']['link']
);
$t->check(
    'the certificate title carries the days',
    'The HTTPS certificate expires in 20 days' === $byKey['https-certificate']['title']
);

// --------------------------------------------------------------- permissions
$as(3, ['host.view']);
$t->check(
    'a user without the permissions gets only the two notices that need none',
    ['stored-key', 'https-certificate'] === $keys($found(3, $now), $now)
);
$as(3, ['audit.manage']);
$t->check(
    'audit.manage shows the login records notice, and not the plugin notice',
    ['stored-key', 'login-retention', 'https-certificate'] === $keys($found(3, $now), $now)
);
$as(3, ['plugin.view']);
$t->check('plugin.view alone does not show the plugin notice', !in_array('plugin-update', $keys($found(3, $now), $now), true));
$as(3, ['plugin.edit']);
$t->check('plugin.edit shows the plugin notice', in_array('plugin-update', $keys($found(3, $now), $now), true));
$as(0, ['*']);
$t->check('no signed-in user: nothing', [] === $keys($found(0, $now), $now));

// --------------------------------------------------------------- the session
$as(3, ['*']);
/**
 * Whether a check read anything: a setting, the plugins or the login records.
 */
$checked = static function () use ($db): bool {
    return [] !== preg_grep('/globalSettings|plugins|userTracking/', array_merge($db->log, $db->pdo->log));
};
$t->check(
    'a load inside five minutes runs no check',
    $all === $keys($found(3, $now), $now + 299) && !$checked()
);
// The certificate keeps its own hour, so no check here opens a connection.
$certificate = ['cert_expiry' => ['ts' => time(), 'validTo' => time() + 86400 * 300]];
$keys($certificate + $found(3, $now), $now + 300);
$t->check('a load after five minutes checks again', $checked());
$keys($certificate + $found(3, $now + 100), $now);
$t->check('an answer from the future is not trusted', $checked());
$keys($certificate + $found(4, $now), $now);
$t->check('the answers of another user in this session are not read', $checked());
$db->log = $db->pdo->log = [];
$session = $certificate + $found(3, $now);
Notices::visible(true, $now, $session);
$t->check('fresh checks again', $checked());
$t->check(
    'the session keeps no translated text',
    false === strpos((string)json_encode($session[Notices::SESSION_KEY]), 'database update')
);

// The notice that names an image runs its check on each load (#4190).
$kept = $found(3, $now);
$kept[Notices::SESSION_KEY][3]['pool-copy-wait'] = ['ts' => $now, 'fact' => [
    'stamp' => 'x', 'level' => 'warning', 'count' => 1,
    'longest' => ['image' => 5, 'node' => 1, 'reason' => 'pin', 'imageName' => 'secret', 'nodeName' => 'n']
]];
$t->check(
    'a wait in the session is not read, and the waits are asked for',
    $all === $keys($kept, $now) && [] !== preg_grep('/imageCopyWaits/', $db->pdo->log)
);
$as(3, ['host.view']);
$keys($found(3, $now), $now);
$t->check('a user without image.view asks for none', [] === preg_grep('/imageCopyWaits/', array_merge($db->log, $db->pdo->log)));
$as(3, ['*']);

// ------------------------------------------------------------------- hiding
$hidden = static function ($value) use (&$prefs, $keys, $found, $now): bool {
    $prefs = [3 => ['notice.stored-key' => is_string($value) ? $value : json_encode($value)]];
    return !in_array('stored-key', $keys($found(3, $now), $now), true);
};
$cases = [
    'a permanent choice hides' => [['stamp' => '1', 'until' => null], true],
    'a future time hides' => [['stamp' => '1', 'until' => $now + 1], true],
    'the time itself shows again' => [['stamp' => '1', 'until' => $now], false],
    'a past time shows' => [['stamp' => '1', 'until' => $now - 1], false],
    'another stamp shows' => [['stamp' => '2', 'until' => null], false],
    'a stamp of another type shows' => [['stamp' => 1, 'until' => null], false],
    'no stamp shows' => [['until' => null], false],
    'no until shows' => [['stamp' => '1'], false],
    'a text as until shows' => [['stamp' => '1', 'until' => (string)($now + 100)], false],
    'a negative until shows' => [['stamp' => '1', 'until' => -5], false],
    'true as until shows' => [['stamp' => '1', 'until' => true], false],
    'a value that is not JSON shows' => ['{broken', false],
    'a JSON text shows' => ['"x"', false],
    'JSON null shows' => ['null', false],
];
foreach ($cases as $label => list($value, $want)) {
    $t->check($label, $want === $hidden($value));
}
$prefs = [4 => ['notice.stored-key' => json_encode(['stamp' => '1', 'until' => null])]];
$t->check('the choice of another user hides nothing', in_array('stored-key', $keys($found(3, $now), $now), true));
$prefs = [3 => ['notice.https-certificate' => json_encode(['stamp' => 'warning:9', 'until' => null])]];
$expired = $found(3, $now);
$expired[Notices::SESSION_KEY][3]['https-certificate']['fact'] = ['stamp' => 'danger:9', 'level' => 'danger', 'days' => 0];
$t->check(
    'a certificate hidden while it expires shows again when it has expired',
    in_array('https-certificate', $keys($expired, $now), true)
    && !in_array('https-certificate', $keys($found(3, $now), $now), true)
);
$prefs = [];
$db->fetchError = 'the read failed';
$t->check('a preference read that fails shows each notice', $all === $keys($found(3, $now), $now));
$db->fetchError = false;
$db->error = false;
$db->log = [];
(new UserPrefManager())->fetchPrefix(3, 'notice.');
$t->check('the preferences are read by prefix, not all of them', false !== strpos(implode(' ', $db->log), '`upKey` LIKE :prefix'));

// ------------------------------------------------------------------ plugins
/** @var array<int|string, array> $added */
$added = [];
/** @var bool $boom */
$boom = false;
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register(
    'NOTICES_DATA',
    static function ($arguments) use (&$added, &$boom) {
        foreach ($added as $plugin => $list) {
            $arguments['notices'][$plugin] = $list;
        }
        if ($boom) {
            throw new \RuntimeException('plugin failed');
        }
    }
);
$notice = ['key' => 'expired', 'stamp' => 's', 'level' => 'danger', 'title' => 'T', 'text' => 'B'];
$fromPlugin = static function ($list) use (&$added, $found, $now): array {
    $added = ['demo' => $list];
    $session = $found(3, $now);
    return array_values(array_filter(
        Notices::visible(false, $now, $session),
        static function ($n) {
            return 0 === strpos($n['key'], 'plugin.');
        }
    ));
};
/** @var array<int, array> $got */
$got = $fromPlugin([$notice]);
$t->check('a plugin adds a notice, and its key gets the prefix', 'plugin.demo.expired' === ($got[0]['key'] ?? null));
$t->check('and its link is null when it has none', array_key_exists('link', $got[0] ?? []) && null === $got[0]['link']);
$t->check(
    'a danger notice of a plugin comes after the danger notices of the table',
    ['stored-key', 'plugin.demo.expired', 'plugin-update', 'login-retention', 'https-certificate']
    === $keys($found(3, $now), $now)
);
$got = $fromPlugin([['title' => '<script>alert(1)</script>'] + $notice]);
$t->check('a title with markup arrives as it is, for the page to show as text', '<script>alert(1)</script>' === ($got[0]['title'] ?? null));
$got = $fromPlugin([['names' => [['text' => 'N', 'url' => 'javascript:alert(1)']], 'more' => 'and 2 more'] + $notice]);
$t->check(
    'names and more of a plugin are ignored, and its notice shows',
    1 === count($got) && [] === $got[0]['names'] && '' === $got[0]['more'] && 'B' === $got[0]['text']
);
$prefs = [3 => ['notice.plugin.demo.expired' => json_encode(['stamp' => 's', 'until' => null])]];
$t->check('the choice of the user hides the notice of a plugin', [] === $fromPlugin([$notice]));
$prefs = [];

$bad = [
    'a notice that is no array' => 'text',
    'no key' => array_diff_key($notice, ['key' => 1]),
    'a key with a slash' => ['key' => 'a/b'] + $notice,
    'a key with a capital, which the column does not tell apart' => ['key' => 'Expired'] + $notice,
    'a key with a line break at its end' => ['key' => "a\n"] + $notice,
    'a key that is too long to store' => ['key' => str_repeat('a', 190)] + $notice,
    'an unknown level' => ['level' => 'info'] + $notice,
    'no stamp' => array_diff_key($notice, ['stamp' => 1]),
    'a stamp that is a number' => ['stamp' => 5] + $notice,
    // JSON cannot carry it, so a stored choice would never match.
    'a stamp that is not UTF-8' => ['stamp' => "a\xff"] + $notice,
    'an empty title' => ['title' => ' '] + $notice,
    'a text that is an array' => ['text' => []] + $notice,
    'a link that is a text' => ['link' => '?node=x'] + $notice,
    'a link with no text' => ['link' => ['url' => '?node=x']] + $notice,
];
$logged = static function () use ($log): string {
    return (string)@file_get_contents($log);
};
foreach ($bad as $label => $value) {
    $before = strlen($logged());
    $got = $fromPlugin([$value, ['key' => 'good'] + $notice]);
    $t->check($label . ': left out, and the next one stays', ['plugin.demo.good'] === array_column($got, 'key'));
    $t->check($label . ': logged', false !== strpos(substr($logged(), $before), 'has a bad field'));
}
// A listener that forgets the name of its plugin.
$added = [$notice];
$t->check('a notice with no plugin name is left out', $all === $keys($found(3, $now), $now));

$links = [
    '?node=demo&sub=x' => true,
    '/fog/management/index.php?node=demo' => true,
    '../management/index.php?node=demo' => true,
    'javascript:alert(1)' => false,
    "java\tscript:alert(1)" => false,
    ' javascript:alert(1)' => false,
    'https://evil.example/' => false,
    '//evil.example/' => false,
    '/\\evil.example/' => false,
    "/\t/evil.example/" => false,
    'data:text/html,x' => false,
    'evil.example' => false,
    '' => false,
];
foreach ($links as $url => $ok) {
    $before = strlen($logged());
    $got = $fromPlugin([['link' => ['url' => $url, 'text' => 'Go']] + $notice]);
    $t->check(
        'the notice stays, and the link ' . json_encode($url) . ($ok ? ' stays' : ' is left out'),
        1 === count($got) && $ok === (null !== $got[0]['link'])
    );
    if (!$ok) {
        $t->check('and that is logged', false !== strpos(substr($logged(), $before), 'is not a path on this server'));
    }
}
$boom = true;
$t->check(
    'a listener that throws takes no other notice away',
    1 === count($fromPlugin([$notice])) && 5 === count($keys($found(3, $now), $now))
);

// --------------------------------------------------------------- the wiring
$shell = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/other/index.php');
$at = strpos($shell, 'id="fog-notices"');
$t->check('the page shell has one container', 1 === substr_count($shell, 'id="fog-notices"'));
$t->check(
    'above the page content, in the part for a signed-in user',
    $at > strpos($shell, '<div class="app-wrapper">')
    && $at < strpos($shell, '<div id="ajaxPageWrapper">')
    && strpos($shell, '<?php if ($isLoggedIn): ?>') < strpos($shell, '<div class="app-wrapper">')
);
$t->check(
    'the script is on each signed-in page and not on the login page',
    in_array('js/fog/fog.notices.js', FogTestHarness::getStatic('Page', 'commonJavascripts'), true)
    && !in_array('js/fog/fog.notices.js', FogTestHarness::getStatic('Page', 'loginJavascripts'), true)
);

$t->finish();
