<?php
/**
 * A logout ends the sign-in for every session ID the browser had (#3771).
 *
 * User::isLoggedIn() changes the session ID after FOG_REGENERATE_TIMEOUT and
 * leaves a signed-in copy under the old ID, for the requests that still send
 * it. logout() deletes one copy only. So the copies share the number of their
 * sign-in, and User::sessionUserID() refuses a number that a logout ended.
 *
 * Everything runs over HTTP against php -S with several workers, so the
 * cookies, strict mode and the parallel requests are the real ones. This file
 * is the router of that server too.
 *
 * Usage: php tests/logout-ends-every-session-id.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;

$dir = (string)getenv('SESSION_ID_TEST_DIR');
if ('' !== $dir) {
    // The server side: one request.
    ob_start();
    define('FOG_SESSION_DIR', $dir);
    define('FOG_WANTS_SESSION', true);
    require_once __DIR__ . '/lib/fog-test-harness.php';
    FogTestHarness::boot('logout-ends-every-session-id-server');
    // The Beta line reads the stored account at a sign-in.
    FogTestHarness::fakeDb()->responder = static function ($sql) {
        $columns = ['uPass', 'uCreateDate', 'uCreateBy', 'uType', 'uDisplay', 'uAllowAPI', 'uAPIToken', 'uAuthSource', 'uDisabled', 'uAPIOnly', 'uAPIOffBy'];
        return false !== strpos($sql, 'FROM `users`') ? ['uId' => 5, 'uName' => 'somebody'] + array_fill_keys($columns, 0) : null;
    };
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [
        'FOG_ALWAYS_LOGGED_IN' => ['value' => '1'],
        'FOG_INACTIVITY_TIMEOUT' => ['value' => '1'],
        'FOG_REGENERATE_TIMEOUT' => ['value' => '1'],
    ]);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    $user = new User();
    $user->set('id', User::sessionUserID())->set('name', 'somebody');
    switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
        case '/login':
            $user->set('id', 5);
            FogTestHarness::setStatic('FOGBase', 'FOGUser', new User());
            $user->establishSession();
            break;
        case '/provider':
            // The OIDC and Kerberos plugins empty the session first.
            $_SESSION = [];
            $user->set('id', 5);
            FogTestHarness::setStatic('FOGBase', 'FOGUser', new User());
            $user->establishSession('oidc');
            break;
        case '/mask':
            $_SESSION['FOG_IMPERSONATE'] = 9;
            $_SESSION['_csrf_token'] = 'known';
            $_SESSION['FOG_MESSAGES'] = ['x'];
            break;
        case '/old':
            // The next request of this session is over the time limit.
            $_SESSION['sessioncreated'] = time() - 7200;
            break;
        case '/legacy':
            // A session from before the check has no number.
            unset($_SESSION['FOG_SIGNIN']);
            break;
        case '/remember':
            // The remember-me cookie, checked by ProcessLogin.
            $user->set('id', 5);
            $user->isLoggedIn(true);
            break;
        case '/slow':
            // A request that waits for another server without its session.
            session_write_close();
            touch($dir . '/slow');
            for ($i = 0; $i < 200 && is_file($dir . '/slow'); $i++) {
                usleep(50000);
                clearstatcache();
            }
            session_start();
            $user->isLoggedIn();
            $user->isLoggedIn();
            break;
        case '/page':
            // Page and the page shell both ask.
            $user->isLoggedIn();
            $user->isLoggedIn();
            $_SESSION['pages'] = 1 + ($_SESSION['pages'] ?? 0);
            break;
        case '/logout':
            $user->logout();
            break;
    }
    $answer = json_encode([
        'id' => session_id(),
        'user' => (int)($_SESSION['FOG_USER'] ?? 0),
        'keep' => $_SESSION['FOG_AUTH_SOURCE'] ?? '',
        'pages' => $_SESSION['pages'] ?? 0,
        'keys' => array_keys($_SESSION),
    ]);
    ob_end_clean();
    echo $answer;
    return;
}

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('logout-ends-every-session-id');
$t = new FogChecks();
$dir = sys_get_temp_dir() . '/fog-session-id-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$log = $dir . '.log';
$address = '';
$addresses = [];
/** @var resource[] $servers */
$servers = [];
// A server and its workers get their own process group, because PHP 7.4
// does not end the workers with the server.
$stop = static function ($server): void {
    posix_kill(-proc_get_status($server)['pid'], 9);
    proc_close($server);
};
register_shutdown_function(static function () use ($stop, &$servers, $dir, $log): void {
    array_map($stop, $servers);
    array_map('unlink', (array)glob($dir . '/*'));
    @rmdir($dir);
    @unlink($log);
});

/**
 * Sends the same request $times times at once, each with the session cookie.
 *
 * @return resource[] the connections
 */
$open = static function (string $path, string $id, int $times = 1) use (&$address): array {
    $sockets = [];
    for ($i = 0; $i < $times; $i++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $error, 10);
        if (!$socket) {
            return [];
        }
        stream_set_timeout($socket, 30);
        fwrite($socket, "GET $path HTTP/1.0\r\nHost: localhost\r\n" . ('' === $id ? '' : 'Cookie: PHPSESSID=' . $id . "\r\n") . "\r\n");
        $sockets[] = $socket;
    }

    return $sockets;
};
/**
 * Reads the answers of open requests.
 *
 * @return array[] each with 'cookies', the session cookies that it sets
 */
$read = static function (array $sockets): array {
    $answers = [];
    foreach ($sockets as $socket) {
        $raw = (string)stream_get_contents($socket);
        fclose($socket);
        list($head, $body) = explode("\r\n\r\n", $raw, 2) + ['', ''];
        preg_match_all('/^Set-Cookie: PHPSESSID=([^;\r]+)/mi', $head, $cookies);
        $answers[] = (array)json_decode($body, true) + ['id' => '', 'user' => -1, 'keep' => '', 'pages' => -1, 'raw' => $body, 'cookies' => $cookies[1]];
    }

    return $answers;
};
$send = static function (string $path, string $id, int $times = 1) use ($open, $read): array {
    return $read($open($path, $id, $times));
};
$one = static function (string $path, string $id = '') use ($send): array {
    return $send($path, $id)[0];
};
// Two servers with the same sessions. The second one runs the slow request:
// on PHP 7.4 a request can wait for a busy worker while others are idle.
foreach (['slow', 'main'] as $which) {
    // Another process can take the free port before the server does: try again.
    for ($start = 0, $up = false; $start < 5 && !$up; $start++) {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string)stream_socket_get_name($probe, false);
        fclose($probe);
        $server = proc_open(
            ['setsid', PHP_BINARY, '-d', 'output_buffering=0', '-S', $address, __FILE__],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            ['SESSION_ID_TEST_DIR' => $dir, 'PHP_CLI_SERVER_WORKERS' => '6', 'PATH' => (string)getenv('PATH')]
        );
        for ($try = 0; $try < 200 && !$up && proc_get_status($server)['running']; $try++) {
            $answers = $send('/ping', '');
            $up = $answers && 0 === $answers[0]['user'];
            $up || usleep(100000);
        }
        if ($up) {
            $servers[$which] = $server;
        } else {
            $stop($server);
        }
    }
    if (!$up) {
        $t->check("the $which server starts: " . (string)file_get_contents($log), false);
        $t->finish();
    }
    $addresses[$which] = $address;
}

// A sign-in.
$before = $one('/page')['id'];
$login = $one('/login', $before);
$t->check('a sign-in gets a new session ID: ' . json_encode($login), 5 === $login['user']
    && $login['id'] !== $before && [$login['id']] === $login['cookies']);
$r = $one('/page', $before);
$t->check('the ID from before it is not signed in, and keeps its cookie: ' . json_encode($r), [0, $before, []] === [$r['user'], $r['id'], $r['cookies']]);
$r = $one('/remember', $before);
$t->check('a remember-me sign-in gets a new ID too: ' . json_encode($r), 5 === $r['user'] && $before !== $r['id'] && 0 === $one('/page', $before)['user']);

// The ID changes, and the old one still works for the requests that send it.
$change = static function () use ($one): array {
    $old = $one('/login')['id'];
    $one('/old', $old);

    return [$old, $one('/page', $old)];
};
list($old, $page) = $change();
$new = $page['id'];
$t->check('the page changes the ID and keeps the sign-in and its data: ' . json_encode($page), $new !== $old
    && [5, 'password', 1] === [$page['user'], $page['keep'], $page['pages']] && [$new] === $page['cookies']);
$t->check('both IDs work until the log out', [5, 5] === [$one('/ping', $old)['user'], $one('/ping', $new)['user']]);
$other = $one('/login')['id'];

// The end: every ID, and nobody else's.
$one('/logout', $new);
$t->check('a log out ends both IDs', [0, 0] === [$one('/page', $old)['user'], $one('/page', $new)['user']]);
$t->check('and stays so on the next request', 0 === $one('/page', $old)['user']);
$t->check('the same user in another browser stays signed in', 5 === $one('/page', $other)['user']);
$r = $one('/login', $old);
$t->check('the ended session can sign in again', 5 === $r['user'] && 5 === $one('/page', $r['id'])['user']);
list($old, $page) = $change();
$one('/logout', $old);
$t->check('a log out with the old ID ends the new one too', 0 === $one('/page', $page['id'])['user']);
list($old, $page) = $change();
$one('/login', $page['id']);
$t->check('a second sign-in ends the first one', [0, 0] === [$one('/page', $old)['user'], $one('/page', $page['id'])['user']]);

list($old, $page) = $change();
$r = $one('/provider', $page['id']);
$t->check('so does a sign-in of a provider that emptied the session: ' . json_encode($r), 5 === $one('/page', $r['id'])['user']
    && [0, 0] === [$one('/page', $old)['user'], $one('/page', $page['id'])['user']]);
$one('/mask', $r['id']);
$r = $one('/login', $r['id']);
$t->check('a sign-in keeps the messages, and no mask or form token: ' . json_encode($r), in_array('FOG_MESSAGES', $r['keys'], true)
    && [] === array_intersect(['FOG_IMPERSONATE', '_csrf_token'], $r['keys']));

// A session that was made before this check.
$id = $one('/login')['id'];
$one('/legacy', $id);
$t->check('a session from before the check stays signed in', 5 === $one('/old', $id)['user']);
$new = $one('/page', $id)['id'];
$one('/logout', $new);
$t->check('and its log out ends its copies', $new !== $id && 0 === $one('/page', $id)['user']);

// A log out while a request runs without its session.
$id = $one('/login')['id'];
$address = $addresses['slow'];
$slow = $open('/slow', $id);
$address = $addresses['main'];
for ($i = 0; $i < 200 && !is_file($dir . '/slow'); $i++) {
    usleep(50000);
    clearstatcache();
}
$one('/logout', $id);
unlink($dir . '/slow');
$r = $read($slow)[0];
$t->check('a request that was running does not sign in again: ' . json_encode($r), 0 === $r['user'] && 0 === $one('/page', $r['id'])['user']);

// Many requests at once with the old cookie, then a log out.
$wrong = [];
for ($round = 0; $round < 6; $round++) {
    $id = $one('/login')['id'];
    $one('/old', $id);
    $answers = $send('/page', $id, 12);
    if (12 !== count($answers) || [5] !== array_values(array_unique(array_column($answers, 'user')))) {
        $wrong[] = array_column($answers, 'user');
    }
    $one('/logout', $answers[0]['id']);
    foreach (array_unique(array_merge([$id], array_column($answers, 'id'))) as $each) {
        if (0 !== $one('/ping', $each)['user']) {
            $wrong[] = 'signed in after the log out';
        }
    }
}
$t->check('12 requests at once stay signed in, and the log out ends every ID: ' . json_encode($wrong), [] === $wrong);

// A log out at the same time as the change of the ID.
$left = [];
for ($round = 0; $round < 30; $round++) {
    $id = $one('/login')['id'];
    $one('/old', $id);
    $answers = $read(array_merge($open('/page', $id), $open('/logout', $id), $open('/page', $id)));
    foreach (array_merge([$id], array_column($answers, 'id')) as $each) {
        $left[] = $one('/ping', $each)['user'];
    }
}
$t->check('a log out at the same time as the change ends every ID: ' . json_encode(array_count_values($left)), [0] === array_values(array_unique($left)));

// The marks are named as sessions are, so PHP removes them.
$ended = (array)glob($dir . '/sess_ended*');
$t->check('a mark is a session file by name, and outlives the copies', count($ended) > 30 && filemtime($ended[0]) > time() + 3000);
$t->check('LoadGlobals takes the user from sessionUserID() only', false !== strpos((string)file_get_contents(__DIR__ . '/../packages/web/src/Base/LoadGlobals.php'), 'new User(User::sessionUserID())')
    && false === strpos((string)file_get_contents(__DIR__ . '/../packages/web/src/Base/LoadGlobals.php'), "= (int)\$_SESSION['FOG_USER']"));
$t->check('no PHP warning on the server', false === strpos((string)file_get_contents($log), 'Warning'));
if (preg_match_all('/^.*(?:Warning|Fatal).*$/m', (string)file_get_contents($log), $m)) {
    echo implode("\n", array_unique(array_map(static function ($l) { return substr($l, 27); }, $m[0]))), "\n";
}
$t->finish();
