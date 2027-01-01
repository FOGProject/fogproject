<?php
/**
 * What the real entry points do when the list of plugins cannot be read
 * (#3909), and that the schema page opens on a database with no tables.
 *
 * A plugin can limit what a person sees. FOGCore::setEnv() reads the list
 * once per request, and a failed read gave no plugins, so the request went on
 * without the limits. Now a request that needs a sign-in answers 503. A
 * server before its first schema step has no table to read: that still means
 * no plugins, or nobody could install or upgrade.
 *
 * Every case runs the shipped file in a php-cgi child, from a copy of the web
 * tree's entry points with its own throwaway configuration. The fault is
 * real: the server refuses the value of FOG_PLUGINSYS_ENABLED, after it has
 * sent the rows before it (wsafeBreakSetting()).
 *
 * Usage: FOG_TEST_DSN=... php tests/plugin-read-fault-entry-points-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP plugin read fault at the entry points: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('plugin read fault at the entry points');
    echo "SKIP plugin read fault at the entry points: no php-cgi\n";
    exit(0);
}

FogTestHarness::boot('plugin-read-fault-entry-points');
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$tree = dirname(FOG_CACHE_DIR) . '/web';
$base = dirname(FOG_CACHE_DIR) . '/base';
foreach ([$tree, $base, $base . '/sessions', $base . '/log', $base . '/cache', $base . '/plugins'] as $dir) {
    mkdir($dir, 0700);
}

/**
 * Lays out one directory of the web tree: a link per entry, and a real copy
 * of each file that includes another by a relative path.
 *
 * @param string   $from  The shipped directory.
 * @param string   $to    The directory to make.
 * @param string[] $files The files to copy.
 *
 * @return void
 */
$lay = static function ($from, $to, array $files) {
    is_dir($to) || mkdir($to, 0700);
    foreach (scandir($from) ?: [] as $entry) {
        if ('.' === $entry || '..' === $entry || file_exists($to . '/' . $entry)) {
            continue;
        }
        in_array($entry, $files, true)
            ? copy($from . '/' . $entry, $to . '/' . $entry)
            : symlink($from . '/' . $entry, $to . '/' . $entry);
    }
};
$lay($web . '/commons', $tree . '/commons', ['init.php', 'base.inc.php', 'text.php']);
$lay($web . '/management', $tree . '/management', ['index.php', 'login.php']);
$lay($web . '/api', $tree . '/api', ['index.php']);
$lay($web . '/service', $tree . '/service', ['getversion.php', 'checkcredentials.php']);
$lay($web . '/status', $tree . '/status', ['freespace.php']);
$lay($web, $tree, []);

$name = wsafeSetup();
$pdo = wsafePdo($name);
$empty = $name . '_none';
$pdo->exec("CREATE DATABASE `$empty`");
$creator = getmypid();
register_shutdown_function(static function () use ($pdo, $empty, $creator) {
    if (getmypid() === $creator) {
        $pdo->exec("DROP DATABASE IF EXISTS `$empty`");
    }
});

// The first generated file that init.php reads. It also fills in what php-cgi
// leaves out, as tests/lib/problem-server-shim.php does for the router alone:
// filter_input(INPUT_SERVER) is null there.
$paths = '<?php namespace { define("FOG_BASE_DIR", ' . var_export($base, true) . '); }';
foreach (['Base', 'Db', 'Items', 'Pages', 'Router'] as $part) {
    $paths .= ' namespace FOG\\' . $part . ' { function filter_input($type, $name, $filter = FILTER_DEFAULT, $options = 0) {'
        . ' return INPUT_SERVER === $type ? ($_SERVER[$name] ?? null) : \\filter_input($type, $name, $filter, $options); } }';
}
// A fault while the HTML page is built: one of its texts cannot be translated.
$paths .= ' namespace FOG\\Base { function _($text) { if ("Try again" === $text && getenv("PROBE_NO_PAGE")) {'
    . ' throw new \\RuntimeException("no page"); } return \\_($text); } }';
file_put_contents($tree . '/commons/fogpaths.php', $paths);
/**
 * Writes the configuration of the copied tree.
 *
 * @param string $database The database the entry points use.
 *
 * @return void
 */
$configure = static function ($database) use ($tree) {
    preg_match('/host=([^;]+)/', (string)getenv('FOG_TEST_DSN'), $host);
    preg_match('/port=(\d+)/', (string)getenv('FOG_TEST_DSN'), $port);
    $user = getenv('FOG_TEST_USER');
    $values = [
        'DATABASE_TYPE' => 'mysql',
        'DATABASE_HOST' => $host[1] . (isset($port[1]) ? ';port=' . $port[1] : ''),
        'DATABASE_NAME' => $database,
        'DATABASE_USERNAME' => false === $user ? 'root' : $user,
        'DATABASE_PASSWORD' => (string)getenv('FOG_TEST_PASS'),
        'FOG_SCHEMA_INSTALL_TOKEN' => 'throwaway',
    ];
    $code = '';
    foreach ($values as $key => $value) {
        $code .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ');';
    }
    file_put_contents(
        $tree . '/commons/config.class.php',
        '<?php class Config { public function __construct() { ' . $code . ' } }'
    );
};

/**
 * Runs one request through a shipped entry point.
 *
 * @param string $file  The entry point, from the web root.
 * @param string $query The query string.
 * @param array  $env   More CGI environment.
 * @param string $body  The form body, which makes it a POST.
 *
 * @return array As problemCgi().
 */
$request = static function ($file, $query = '', array $env = [], $body = '') use ($tree) {
    return problemCgi(
        $tree . '/' . $file,
        '',
        $env + [
            'QUERY_STRING' => $query,
            'SCRIPT_NAME' => '/fog/' . $file,
            'REQUEST_URI' => '/fog/' . $file . ('' === $query ? '' : '?' . $query),
            'REQUEST_METHOD' => '' === $body ? 'GET' : 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_HOST' => 'fog.example.test',
            'HTTPS' => 'on',
        ],
        $body
    );
};

// ---- No tables: a new server, before its first schema step.
$configure($empty);
$r = $request('management/index.php', 'node=schema');
$t->check('no tables: the schema page opens', 200 === $r['status']);
$isSchemaPage = static function ($r) {
    return 200 === $r['status'] && false !== strpos($r['body'], '<title>Database Schema Installer / Updater');
};
$t->check('and it is the schema page', $isSchemaPage($r));

// ---- The cases that need a sign-in, and those that do not.
$configure($name);
$pdo->exec('DELETE FROM `schemaVersion`');
$pdo->exec('INSERT INTO `schemaVersion` (`vValue`) VALUES (99999)');
foreach (\FOG\Items\Schema::namedIds() as $id) {
    $pdo->prepare('INSERT INTO `schemaNamedSteps` (`snsID`) VALUES (?)')->execute([$id]);
}
$pdo->exec(
    'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) '
    . "VALUES ('FOG_PLUGINSYS_ENABLED', '', '1', 'Plugin System'), ('FOG_VIEW_DEFAULT_SCREEN', '', '10', 'FOG View Settings'), "
    // Without these a session ends when the clock moves on by one second.
    . "('FOG_INACTIVITY_TIMEOUT', '', '1', 'Login Settings'), ('FOG_REGENERATE_TIMEOUT', '', '1', 'Login Settings'), "
    . "('FOG_ALWAYS_LOGGED_IN', '', '1', 'Login Settings')"
);
// User 1 is a full administrator.
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rAllowedNetworks`) VALUES (1, 'admin', '')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')");
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 1)');
$sid = str_repeat('a', 32);
$session = $base . '/sessions/sess_' . $sid;
// The remember-me cookie of user 1.
$pdo->prepare(
    'INSERT INTO `userAuths` (`uaID`, `uaUserID`, `uaPasswordHash`, `uaSelectorHash`, `uaExpireDate`) VALUES (1, 1, ?, ?, ?)'
)->execute([password_hash('p', PASSWORD_BCRYPT), password_hash('s', PASSWORD_BCRYPT), date('Y-m-d H:i:s', time() + 172800)]);
$remember = ['HTTP_COOKIE' => 'foguserauthid=1; foguserauthsel=s; foguserauthpass=p'];
// service/checkcredentials.php counts the bad passwords of an address in a
// file here. php-cgi gives it no address, so the name is not known.
$lockout = $base . '/fog_auth_ratelimit_*';
$run = static function () use ($request, $session, $sid, $base, $remember, $lockout) {
    // The web tier shares its settings in a file. Each round reads its own.
    foreach (glob($base . '/cache/*') ?: [] as $file) {
        is_file($file) && unlink($file);
    }
    array_map('unlink', glob($lockout) ?: []);
    file_put_contents($session, 'FOG_USER|i:1;');
    $cookie = ['HTTP_COOKIE' => 'PHPSESSID=' . $sid];
    $bearer = ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
    $out = [
        'session' => $request('management/index.php', 'node=home', $cookie),
        'kept' => false !== strpos((string)file_get_contents($session), 'FOG_USER|i:1;'),
        'form' => $request('management/index.php'),
        'login' => $request('management/index.php', 'node=home&sub=login', [], 'login=1&uname=snapshot&upass=wrong'),
        'cookie' => $request('management/index.php', 'node=home', $remember),
        'fos' => $request(
            'service/checkcredentials.php',
            '',
            ['TMPDIR' => $base],
            http_build_query(['username' => base64_encode('snapshot'), 'password' => base64_encode('wrong')])
        ),
        'counted' => [] !== glob($lockout),
        'machine' => $request('service/getversion.php'),
        'token' => $request('api/index.php', '', ['REQUEST_URI' => '/fog/api/v1/os/1'] + $bearer),
        'tokenv2' => $request('api/index.php', '', ['REQUEST_URI' => '/fog/api/v2/hosts'] + $bearer),
        'apisession' => $request('api/index.php', '', ['REQUEST_URI' => '/fog/api/v1/os/1'] + $cookie),
        'public' => $request('api/index.php', '', ['REQUEST_URI' => '/fog/system/status']),
        'oauth' => $request(
            'api/index.php',
            '',
            ['REQUEST_URI' => '/fog/api/v1/oauth/token'],
            'grant_type=client_credentials&client_id=x&client_secret=y'
        ),
    ];
    return $out;
};

$good = $run();
$t->check('good read: a session gets its page', 200 === $good['session']['status']
    && false === strpos($good['session']['body'], 'loginForm'));
$t->check('good read: a wrong password is a 403', 403 === $good['login']['status']);
$t->check('good read: a token gets its answer', 200 === $good['token']['status']);
$t->check('good read: a token gets its v2 answer', 200 === $good['tokenv2']['status']);
$t->check('good read: a session reads the API', 200 === $good['apisession']['status']);
$t->check('good read: a wrong client is a 400', 400 === $good['oauth']['status']);
$t->check('good read: a remember-me cookie signs in', 200 === $good['cookie']['status']
    && false === strpos($good['cookie']['body'], 'loginForm'));
$t->check('good read: FOS counts a wrong password', '#!il' === trim($good['fos']['body']) && $good['counted']);

// An upgrade that has to make the plugins table: an admin who is signed in
// must reach the schema page. A missing table is no fault.
$pdo->exec('RENAME TABLE `plugins` TO `pluginsAway`');
$pdo->exec('UPDATE `schemaVersion` SET `vValue` = 1');
file_put_contents($session, 'FOG_USER|i:1;');
array_map('unlink', array_filter(glob($base . '/cache/*') ?: [], 'is_file'));
$upgrade = $request('management/index.php', 'node=schema', ['HTTP_COOKIE' => 'PHPSESSID=' . $sid]);
$t->check('no plugins table: the schema page opens for a session', $isSchemaPage($upgrade));
$pdo->exec('UPDATE `schemaVersion` SET `vValue` = 99999');
$pdo->exec('RENAME TABLE `pluginsAway` TO `plugins`');

// An update from an old database: it has only its oldest tables, so no
// roles, sites or audit log. A failed check stops a page (#4595), and none
// of this is a failed check: the schema page must open.
foreach (['users', 'globalSettings', 'schemaVersion'] as $table) {
    $pdo->exec("CREATE TABLE `$empty`.`$table` LIKE `$name`.`$table`");
    $pdo->exec("INSERT INTO `$empty`.`$table` SELECT * FROM `$name`.`$table`");
}
$pdo->exec("UPDATE `$empty`.`schemaVersion` SET `vValue` = 1");
$configure($empty);
foreach (['a session' => ['HTTP_COOKIE' => 'PHPSESSID=' . $sid], 'nobody' => []] as $who => $env) {
    file_put_contents($session, 'FOG_USER|i:1;');
    array_map('unlink', array_filter(glob($base . '/cache/*') ?: [], 'is_file'));
    $t->check(
        "an old database: the schema page opens for $who",
        $isSchemaPage($request('management/index.php', 'node=schema', $env))
    );
}
$configure($name);
array_map('unlink', array_filter(glob($base . '/cache/*') ?: [], 'is_file'));

wsafeBreakSetting($pdo, 'FOG_PLUGINSYS_ENABLED');
$bad = $run();
$t->check('failed read: a session gets a 503', 503 === $bad['session']['status']);
$t->check('and the session stays signed in', $bad['kept']);
$json = '{"error":"The list of plugins could not be read from the database. Try again.","title":"Service unavailable"}';
$t->check(
    'failed read: a password sign-in gets a 503 in JSON',
    503 === $bad['login']['status'] && $json === $bad['login']['body']
);

// ---- A person gets a page, a script gets JSON, and the way out works.
$cookie = ['HTTP_COOKIE' => 'PHPSESSID=' . $sid];
$signedIn = 'FOG_USER|i:1;';
// Each case starts signed in, and reads the audit rows that it adds.
$ask = static function (
    $query,
    array $env = [],
    $body = '',
    $file = 'management/index.php',
    $data = null
) use (
    $request,
    $session,
    $cookie,
    $signedIn,
    $pdo
) {
    file_put_contents($session, null === $data ? $signedIn : $data);
    $last = (int)$pdo->query('SELECT MAX(`alID`) FROM `auditLog`')->fetchColumn();
    $r = $request($file, $query, $env + $cookie, $body);
    $r['signedin'] = false !== strpos((string)@file_get_contents($session), $signedIn);
    $r['audit'] = $pdo->query(
        'SELECT `alType`, `alCreatedBy`, `alSubjectLabel` FROM `auditLog` WHERE `alID` > ' . $last
        . " AND `alType` IN ('auth.logout', 'impersonation.end') ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_NUM);
    return $r;
};
$isPage = static function ($r) {
    return 503 === $r['status']
        && 0 === strpos((string)($r['headers']['content-type'] ?? ''), 'text/html')
        && false !== strpos($r['body'], '<title>Service unavailable</title>')
        && false !== strpos($r['body'], 'The list of plugins could not be read from the database. Try again.')
        && false !== strpos($r['body'], '<a href="../management/index.php?node=logout">Sign out</a>');
};
$again = static function ($r) {
    return preg_match('#<a href="([^"]*)">Try again</a>#', $r['body'], $m) ? $m[1] : null;
};
$page = $ask('node=host&sub=list');
$t->check('failed read: a person gets a page', $isPage($page));
$t->check('and "Try again" is the same address', '/fog/management/index.php?node=host&amp;sub=list' === $again($page));
$t->check('and it loads no other file', 0 === preg_match('/<(script|link|img)|url\(|@import|src=/i', $page['body']));
foreach (['XMLHttpRequest', 'AjaxPageLink', '0'] as $with) {
    $r = $ask('node=host&sub=list', ['HTTP_X_REQUESTED_WITH' => $with]);
    $t->check(
        "failed read: X-Requested-With '$with' gets the JSON",
        503 === $r['status'] && $json === $r['body']
            && 'application/json' === ($r['headers']['content-type'] ?? '')
    );
}
$t->check('failed read: the local login page gives the page too', $isPage($ask('node=home', [], '', 'management/login.php')));
// A script that calls these with the user's cookie, and without the header.
foreach (['status/freespace.php', 'service/getversion.php'] as $file) {
    $r = $ask('', [], '', $file);
    $t->check(
        "failed read: $file gets the JSON without the header",
        503 === $r['status'] && $json === $r['body'] && $r['signedin']
    );
}
foreach (['//evil.example/x','/\\evil.example/x', 'https://evil.example/x', "/\t/evil.example", ''] as $uri) {
    $r = $ask('node=home', ['REQUEST_URI' => $uri]);
    $t->check(
        'an address that is not a path here is not in the page: ' . json_encode($uri),
        $isPage($r) && '../management/index.php' === $again($r)
    );
}
$r = $ask('node=home', ['REQUEST_URI' => '/fog/management/index.php?a="><b>\'']);
$t->check(
    'an address is escaped',
    $isPage($r) && '/fog/management/index.php?a=&quot;&gt;&lt;b&gt;&#039;' === $again($r)
);
$r = $ask('node=home', ['PROBE_NO_PAGE' => '1']);
$t->check('a fault while the page is built still gives the 503', 503 === $r['status'] && $json === $r['body']);
$t->check('and the log has the cause', false !== strpos($r['log'], 'FOG requirePlugins: no page'));

// Only a sign-out goes on without the plugins.
$refused = [
    'a node in capitals' => ['node=Logout'],
    'a node with a space' => ['node=%20logout'],
    'a node that is encoded twice' => ['node=logou%2574'],
    'a node that is an array' => ['node[]=logout'],
    'another node with logout in the body' => ['node=host', 'node=logout'],
    'a sub that a page answers' => ['node=logout&sub=requestClientInfo&configure=1'],
    'that sub in the body' => ['node=logout', 'sub=requestClientInfo&configure=1'],
    'that sub, encoded twice' => ['node=logout&sub=requestClientInf%256f&configure=1'],
    'any other sub' => ['node=logout&sub=list'],
    'a sign-in to the sign-out address' => ['node=logout', 'login=1&uname=snapshot&upass=wrong'],
    'another script' => ['node=logout', '', 'service/getversion.php'],
];
foreach ($refused as $what => $case) {
    $r = $ask($case[0], [], $case[1] ?? '', $case[2] ?? 'management/index.php');
    $t->check("failed read: $what is no sign-out", 503 === $r['status'] && $r['signedin'] && [] === $r['audit']);
}
$row = ['auth.logout', 'snapshot', 'snapshot'];
$isOut = static function ($r, array $rows) {
    return 308 === $r['status'] && '../management/index.php' === ($r['headers']['location'] ?? '')
        && !$r['signedin'] && $rows === $r['audit'];
};
$outs = [
    'by the link' => ['node=logout'],
    'from the local login page' => ['node=logout', [], '', 'management/login.php'],
    'by a POST' => ['', [], 'node=logout'],
    'by a script' => ['node=logout', ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']],
];
foreach ($outs as $what => $case) {
    $t->check("failed read: a sign-out $what works, and names the person", $isOut($ask(...$case), [$row]));
}
// The mask is user 2. Its end names both, and the sign-out the administrator.
$mask = $signedIn . 'FOG_IMPERSONATE|i:2;FOG_IMPERSONATE_SPAN|s:4:"span";';
$out = $ask('node=logout', [], '', 'management/index.php', $mask);
$t->check(
    'failed read: a sign-out ends an impersonation first',
    $isOut($out, [['impersonation.end', 'snapshot', 'second'], $row])
);
$r = $ask('node=home', [], '', 'management/index.php', $mask);
$t->check('and nothing else ends it', $isPage($r) && $r['signedin'] && [] === $r['audit']);
// The role is for another network now. The row still names the person.
$pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '198.51.100.0/24' WHERE `rID` = 1");
$t->check('failed read: a sign-out from any network names the person', $isOut($ask('node=logout'), [$row]));
$pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '' WHERE `rID` = 1");

// The API answers in its own form, for every way to sign in.
foreach (['token' => 'a token', 'tokenv2' => 'a token at v2', 'apisession' => 'a session at the API', 'oauth' => 'the token endpoint'] as $case => $who) {
    $t->check(
        "failed read: $who gets a 500 problem document",
        500 === $bad[$case]['status']
            && 'application/problem+json' === ($bad[$case]['headers']['content-type'] ?? '')
            && 'server.database' === (json_decode($bad[$case]['body'], true)['code'] ?? '')
    );
    $id = (string)strrchr((string)(json_decode($bad[$case]['body'], true)['instance'] ?? ''), ':');
    $t->check(
        "and the log of $who has the cause under the request ID",
        1 === preg_match('/FOG API ' . preg_quote(substr($id, 1), '/') . ' .*list of plugins could not be read/', $bad[$case]['log'])
            && strlen($id) > 1
    );
}
// Without the plugins nobody can judge a session or an impersonation, so an
// API request leaves both as they are. This session would lose both: its role
// is for another network, and user 99 is not there.
$pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '198.51.100.0/24' WHERE `rID` = 1");
$masked = 'FOG_USER|i:1;FOG_IMPERSONATE|i:99;FOG_IMPERSONATE_SPAN|s:4:"span";';
file_put_contents($session, $masked);
$request('api/index.php', '', ['REQUEST_URI' => '/fog/api/v1/os/1', 'HTTP_COOKIE' => 'PHPSESSID=' . $sid]);
$t->check(
    'failed read: an API request ends no session and no impersonation',
    0 === strpos((string)file_get_contents($session), $masked)
);
$pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '' WHERE `rID` = 1");
foreach (['form' => 'no cookie', 'cookie' => 'a remember-me cookie'] as $case => $who) {
    $t->check("failed read: $who gets the sign-in form", 200 === $bad[$case]['status']
        && false !== strpos($bad[$case]['body'], 'loginForm'));
}
$t->check('failed read: a FOS login is refused', '#!il' === trim($bad['fos']['body']));
$t->check('and does not count toward the lockout', !$bad['counted']);
foreach (['machine', 'public'] as $case) {
    $t->check(
        "failed read: $case, which needs no sign-in, answers as before",
        200 === $good[$case]['status'] && 200 === $bad[$case]['status']
    );
}
// An upgrade during the fault. A browser that remembers its person must still
// reach the schema page.
$pdo->exec('UPDATE `schemaVersion` SET `vValue` = 1');
$t->check(
    'failed read: the schema page opens for a remember-me cookie',
    $isSchemaPage($request('management/index.php', 'node=schema', $remember))
);
if ($t->failures) {
    foreach (['upgrade' => [$upgrade], 'good' => $good, 'bad' => $bad] as $round => $cases) {
        unset($cases['kept'], $cases['counted']);
        foreach ($cases as $case => $r) {
            fwrite(STDERR, "$round $case: {$r['status']} " . substr($r['body'], 0, 200) . "\n" . substr($r['log'], 0, 600) . "\n");
        }
    }
}

$t->finish();
