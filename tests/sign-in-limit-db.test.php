<?php
/**
 * Wrong passwords are limited on the web sign-in form, the boot menu and the
 * advanced menu (#3633).
 *
 * THE RISK. ProcessLogin::loginPost(), IpxeBootMenu::verifyCreds() and
 * service/ipxe/advanced.php tested a password without any limit, so a password
 * could be guessed without end.
 *
 * WHAT THIS PINS.
 *  - The form uses the failed sign-in limit of the API, on the bucket of basic
 *    auth: the tries of an address and a user name are shared, a variant of the
 *    name or another domain gives no new ones, and a blocked request gets 429
 *    even with the right password, asks no plugin and writes at most one audit
 *    row a minute. It fails open, and the switch or a limit of 0 turns it off.
 *  - The boot menu and the advanced menu share the lockout of registration.
 *  - The schema step changes three descriptions and no value.
 *
 * Each case is a real POST in a php-cgi child against a real scratch database
 * (tests/lib/api-write-safety-db.php). The children keep the lockout files in
 * a directory of this run.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/sign-in-limit-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Runs in the child, after the database is bound and before the router.
 *
 * @return void
 */
function apiRouteRigHook()
{
    $hooks = (new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager'));
    $hooks->setAccessible(true);
    $hooks = $hooks->getValue();
    // Each header says that a plugin was asked.
    foreach (['LOGIN_PAGE_DOMAINS', 'USER_TYPE_HOOK', 'LoginFail'] as $event) {
        $hooks->register($event, static function () use ($event) {
            header('X-Asked-' . $event . ': 1');
        });
    }
    $hooks->register('USER_LOGGING_IN', static function () {
        header('X-Asked-USER_LOGGING_IN: 1');
        if ('exception' === getenv('SIGNIN_THROW')) {
            throw new \Exception('a plugin failed');
        }
        if ('error' === getenv('SIGNIN_THROW')) {
            throw new \Error('a plugin broke');
        }
    });
    $path = (string)getenv('SIGNIN_PATH');
    if ('' === $path) {
        return;
    }
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '192.168.102.20');
    FogTestHarness::setStatic('Authorization', '_permCache', []);
    if ('form' === $path) {
        register_shutdown_function(static function () {
            echo "\nSESSION=" . (int)($_SESSION['FOG_USER'] ?? 0) . "\n";
        });
        \FOG\Pages\ProcessLogin::loginPost();
        exit(0);
    }
    if ('menu' === $path) {
        FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host(0));
        FogTestHarness::setStatic('FOGBase', 'requestMacs', ['aa:bb:cc:dd:ee:ff']);
        (new \ReflectionClass(\FOG\Boot\IpxeBootMenu::class))
            ->newInstanceWithoutConstructor()
            ->verifyCreds();
        exit(0);
    }
    if ('advanced' === $path) {
        // The real file, without its boot lines: this child has booted.
        define('FOG_MACHINE_REQUEST', true);
        FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host(0));
        eval(str_replace(
            ['<?php', "define('FOG_MACHINE_REQUEST', true);", "require '../../commons/base.inc.php';"],
            '',
            (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/ipxe/advanced.php')
        ));
        exit(0);
    }
    if ('register' === $path) {
        $run = new \ReflectionMethod(\FOG\Boot\Registration::class, '_registrantMayJoinDomain');
        $run->setAccessible(true);
        echo 'JOIN=' . var_export($run->invoke(null), true) . "\n";
        exit(0);
    }
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP sign-in limit: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$count = static function ($sql) use ($pdo) {
    return (int)$pdo->query($sql)->fetchColumn();
};
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rDesc`) VALUES (1, 'everything', '')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*')");
$user = $pdo->prepare('INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`) VALUES (?, ?, ?, 1)');
foreach ([11 => 'alice', 12 => 'robert'] as $id => $name) {
    $user->execute([$id, $name, password_hash('right', PASSWORD_BCRYPT, ['cost' => 4])]);
    $pdo->exec("INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, $id)");
}
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES "
    . "('FOG_ADVANCED_MENU_LOGIN', '', '1', 'Login'), ('FOG_PXE_ADVANCED', '', 'echo THE-ADVANCED-MENU', 'Boot')"
);
$setting = $pdo->prepare('UPDATE `globalSettings` SET `settingValue` = ? WHERE `settingKey` = ?');
$work = sys_get_temp_dir() . '/' . $db;
mkdir($work, 0700);
register_shutdown_function(static function () use ($work) {
    array_map('unlink', (array)glob("$work/*"));
    @rmdir($work);
});
$reset = static function ($limit = 3, $window = 3600, $enabled = 1) use ($pdo, $setting, $work) {
    $pdo->exec('DELETE FROM `apiRateLimits`');
    $pdo->exec('DELETE FROM `auditLog`');
    $setting->execute([(string)$enabled, 'FOG_API_RATE_LIMIT_ENABLED']);
    $setting->execute([(string)$limit, 'FOG_API_AUTH_FAIL_LIMIT']);
    $setting->execute([(string)$window, 'FOG_API_AUTH_FAIL_WINDOW']);
    array_map('unlink', (array)glob("$work/fog_auth_ratelimit_*"));
    // A window rolls over at a multiple of its length: never straddle one.
    $left = $window - (time() % $window);
    if ($left < 90) {
        sleep($left + 1);
    }
};
$post = static function ($path, $body, array $env = []) use ($db, $work) {
    return wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/',
        is_array($body) ? http_build_query($body) : $body,
        $env + ['TMPDIR' => $work, 'SIGNIN_PATH' => $path, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        false
    );
};
$form = static function ($name, $pass, array $env = [], array $more = []) use ($post) {
    return $post('form', ['uname' => $name, 'upass' => $pass] + $more, $env);
};
$api = static function ($name, $pass) use ($db) {
    return wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v1/os', '', [
        'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
        'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode($name . ':' . $pass),
    ], false)['status'];
};
$same = static function ($what, $want, $got) use ($t) {
    $t->check($what . ' (got: ' . json_encode($got) . ')', $want === $got);
};
$say = static function ($r) {
    $body = json_decode(strtok($r['body'], "\n"), true);
    return [$r['status'], $body['error'] ?? null, $body['title'] ?? null];
};
$in = static function ($r) {
    return false !== strpos($r['body'], 'SESSION=11') || false !== strpos($r['body'], 'SESSION=12');
};
$failed = static function () use ($count) {
    return $count("SELECT COALESCE(SUM(`rlCount`), 0) FROM `apiRateLimits` WHERE `rlKey` LIKE 'f:%'");
};
$refused = [403, 'Invalid Login', 'Login Failed'];
$blocked = static function ($r) use ($say) {
    list($status, $error, $title) = $say($r);
    return 429 === $status && 'Login Failed' === $title
        && 1 === preg_match('/^Too many failed sign-ins\. Try again in (\d+ minutes|1 minute)\.$/', (string)$error);
};

// ---- the form, at the default limit -----------------------------------------
$reset(20, 3600);
$answers = [];
for ($i = 1; $i <= 19; $i++) {
    $answers[] = $say($form('alice', 'wrong'));
}
$same('19 wrong passwords are answered as before', array_fill(0, 19, $refused), $answers);
$same('the 20th too', $refused, $say($form('alice', 'wrong')));
$r = $form('alice', 'right');
$t->check('the 21st gets 429, with the right password (got: ' . $r['status'] . ' ' . $r['body'] . ')', $blocked($r) && !$in($r));
$retry = (int)($r['headers']['retry-after'] ?? 0);
$t->check('with Retry-After, the seconds to the end of the window: ' . $retry, $retry >= 1 && $retry <= 3600);
$same('and the minutes rounded up', 'Too many failed sign-ins. Try again in ' . (int)ceil($retry / 60) . ' minutes.', $say($r)[1]);
$same('it asks no plugin', [], array_values(preg_grep('/^x-asked-/', array_keys($r['headers']))));
$same('a blocked request does not count', 20, $failed());
$t->check('another name still signs in', $in($form('robert', 'right')));
$t->check('another address still signs in', $in($form('alice', 'right', ['REMOTE_ADDR' => '192.0.2.99'])));
foreach (['ALICE', 'alice  '] as $variant) {
    $t->check('the same bucket: ' . json_encode($variant), $blocked($form($variant, 'right')));
}
if (class_exists('Normalizer')) {
    $t->check('the same bucket: an accent', $blocked($form("al\u{ED}ce", 'right')));
}
$t->check('another domain gives no new tries', $blocked($form('alice', 'right', [], ['domain' => 'example1'])));
foreach ([' alice', "al\tice", "alice\n", "al\u{AD}ice", "al\u{200B}ice", 'al  ice', 'alice@corp.example', 'alice@other.example'] as $variant) {
    $t->check('the same bucket: ' . json_encode($variant), $blocked($form($variant, 'right')));
}
if (class_exists('Normalizer')) {
    $t->check('the same bucket: full-width letters', $blocked($form("\u{FF41}\u{FF4C}\u{FF49}\u{FF43}\u{FF45}", 'right')));
} else {
    echo "SKIP full-width letters: intl is not installed\n";
}
$t->check(
    'an allowed sign-in does ask the plugins',
    isset($form('robert', 'right')['headers']['x-asked-user_logging_in'])
);

// ---- a name that fails PATTERN -----------------------------------------------
foreach (['a trailing space' => 'alice ', 'a final newline' => "alice\n"] as $label => $typed) {
    $reset();
    $r = $form($typed, 'right');
    $t->check("$label is refused (got: " . $r['body'] . ')', $refused === $say($r) && !$in($r));
    $t->check(
        "$label: no plugin sees it, and LoginFail fires",
        !isset($r['headers']['x-asked-user_logging_in']) && isset($r['headers']['x-asked-loginfail'])
    );
    $same("$label: it counts", 1, $failed());
    $same("$label: one failed login is audited", 1, $count("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'auth.login.failed'"));
}

// ---- one audit row -----------------------------------------------------------
$reset();
foreach ([1, 2, 3] as $i) {
    $form('alice', 'wrong');
}
$pdo->exec('DELETE FROM `auditLog`');
// One row a minute: the two blocked requests must be in the same minute.
if (time() % 60 > 40) {
    sleep(61 - time() % 60);
}
$form('alice', 'secret-guess');
$form('alice', 'secret-guess');
$form('robert', 'right');
$rows = $pdo->query("SELECT * FROM `auditLog` WHERE `alOutcome` = 'denied'")->fetchAll(\PDO::FETCH_ASSOC);
$same('two blocked requests of one minute write one row', 1, count($rows));
$same(
    'a failed login of the typed name',
    ['auth.login.failed','alice', 'alice', 'too many failed sign-ins'],
    [$rows[0]['alType'] ?? null, $rows[0]['alSubjectLabel'] ?? null, $rows[0]['alCreatedBy'] ?? null, $rows[0]['alText'] ?? null]
);
$t->check('without the password', false === strpos((string)json_encode($rows), 'secret-guess'));

// ---- an unknown name, an empty name, a throw --------------------------------
$reset();
$known = [];
$unknown = [];
foreach (range(1, 4) as $i) {
    $known[] = $say($form('alice', 'wrong'));
    $unknown[] = $say($form('nobody', 'wrong'));
}
$same('an unknown name gets the identical answers', $known, $unknown);

$reset();
$post('form', ['upass' => 'x']);
$post('form', 'uname%5B%5D=alice&upass=x');
$form('', 'x');
$same('a missing name, an array and an empty name count', 3, $failed());
$t->check('in one bucket, which then blocks', $blocked($post('form', ['upass' => 'x'])));
$t->check('and it blocks no real name', $in($form('alice', 'right')));

foreach (['exception', 'error'] as $kind) {
    $reset();
    foreach ([1, 2, 3] as $i) {
        $form('alice', 'right', ['SIGNIN_THROW' => $kind]);
    }
    $same("a sign-in that throws an $kind counts", 3, $failed());
    $t->check("and then blocks ($kind)", $blocked($form('alice', 'right')));
}

// ---- shared with the API, the window, success, off, fail open ---------------
$reset();
$same('three API failures', [401, 401, 401], [$api('alice', 'x'), $api('alice', 'x'), $api('alice', 'x')]);
$t->check('block the form', $blocked($form('alice', 'right')));
$reset();
foreach ([1, 2, 3] as $i) {
    $form('alice', 'wrong');
}
$same('three form failures block the API', 429, $api('alice', 'right'));
$pdo->exec('UPDATE `apiRateLimits` SET `rlWindow` = `rlWindow` - 3600');
$t->check('the next window lets in', $in($form('alice', 'right')));

$reset();
$form('alice', 'wrong');
$form('alice', 'wrong');
foreach ([1, 2, 3, 4] as $i) {
    $good = $in($form('alice', 'right'));
}
$same('success does not count, and clears nothing', [true, 2], [$good, $failed()]);

foreach (['the switch off' => [1, 3600, 0], 'a limit of 0' => [0, 3600, 1]] as $label => $args) {
    $reset(...$args);
    foreach ([1, 2, 3] as $i) {
        $form('alice', 'wrong');
    }
    $t->check("$label: no limit", $in($form('alice', 'right')) && 0 === $failed());
}

$reset(1);
$pdo->exec('RENAME TABLE `apiRateLimits` TO `apiRateLimits_away`');
$wrong = $form('alice', 'wrong');
$right = $form('alice', 'right');
$pdo->exec('RENAME TABLE `apiRateLimits_away` TO `apiRateLimits`');
$t->check(
    'a limiter that fails lets the sign-in go on, and logs',
    $refused === $say($wrong) && $in($right) && false !== strpos($right['log'], 'rate limiter unavailable')
);

// ---- the boot menu and the advanced menu ------------------------------------
$menu = static function ($name, $pass) use ($post) {
    return $post('menu', ['username' => $name, 'password' => $pass, 'keyreg' => '1']);
};
$advanced = static function ($name, $pass) use ($post) {
    return $post('advanced', ['username' => $name, 'password' => $pass]);
};
$register = static function ($name, $pass) use ($post) {
    return $post('register', ['username' => base64_encode($name), 'password' => base64_encode($pass)]);
};
$passed = [
    'boot menu' => static function ($r) {
        // The product key prompt of fog.keyreg.
        return false !== strpos($r['body'], 'param key ${key}');
    },
    'advanced menu' => static function ($r) {
        return false !== strpos($r['body'], 'THE-ADVANCED-MENU');
    },
];
$locks = static function () use ($work) {
    $all = 0;
    foreach ((array)glob("$work/fog_auth_ratelimit_*") as $file) {
        $all += (int)(json_decode((string)file_get_contents($file), true)['attempts'] ?? 0);
    }
    return $all;
};
foreach (['boot menu' => $menu, 'advanced menu' => $advanced] as $label => $sign) {
    $ok = $passed[$label];
    $reset();
    $r = $sign('alice', 'right');
    $t->check("$label: the right password passes (got: " . $r['body'] . substr($r['log'], -600) . ')', $ok($r));
    $t->check("$label: and it is tested", isset($r['headers']['x-asked-user_logging_in']));
    $first = $sign('alice', 'wrong');
    $t->check("$label: a wrong password is refused", false !== strpos($first['body'], 'Invalid login!') && !$ok($first));
    foreach (range(2, 5) as $i) {
        $sign('alice', 'wrong');
    }
    $r = $sign('alice', 'right');
    $t->check("$label: after 5 wrong ones the right password is refused", !$ok($r));
    $same("$label: with the answer of a wrong password", $first['body'], $r['body']);
    $t->check("$label: and no password is tested", !isset($r['headers']['x-asked-user_logging_in']));
    $same("$label: a locked request does not count", 5, $locks());
    $t->check("$label: registration is locked too", false !== strpos($register('alice', 'right')['body'], 'JOIN=false'));

    $reset();
    foreach (range(1, 5) as $i) {
        $register('alice', 'wrong');
    }
    $t->check("$label: locked by registration", !$ok($sign('alice', 'right')));

    $reset();
    foreach (range(1, 4) as $i) {
        $sign('alice', 'wrong');
    }
    $sign('alice', 'right');
    $same("$label: a right password clears", 0, $locks());

    $reset();
    foreach (range(1, 4) as $i) {
        $sign('alice', 'wrong');
    }
    $sign('robert', 'right');
    $sign('alice', 'wrong');
    $t->check("$label: a right password of another name clears nothing", !$ok($sign('alice', 'right')));

    $reset();
    foreach (range(1, 6) as $i) {
        $sign('', '');
    }
    $same("$label: a request without credentials does not count", 0, $locks());

    $reset();
    $post(
        'boot menu' === $label ? 'menu' : 'advanced',
        ['username' => 'alice', 'password' => 'right', 'keyreg' => '1'],
        ['SIGNIN_THROW' => 'exception']
    );
    $same("$label: a test that throws counts", 1, $locks());
}

// ---- the settings text -------------------------------------------------------
$step = dirname(__DIR__) . '/packages/web/commons/schema-named/gh3633-sign-in-limit-text.php';
$keys = "'FOG_API_RATE_LIMIT_ENABLED', 'FOG_API_AUTH_FAIL_LIMIT', 'FOG_API_AUTH_FAIL_WINDOW'";
$read = static function () use ($pdo, $keys) {
    return $pdo->query(
        "SELECT `settingKey`, `settingValue`, `settingDesc` FROM `globalSettings` WHERE `settingKey` IN ($keys) ORDER BY `settingKey`"
    )->fetchAll(\PDO::FETCH_ASSOC);
};
$reset(7, 111, 1);
$before = $read();
$t->check('the schema step exists', is_file($step));
if (is_file($step)) {
    $definition = require $step;
    foreach ([1, 2] as $run) {
        foreach ($definition['run']() as $sql) {
            $pdo->exec($sql);
        }
    }
    $after = $read();
    $same('the step changes no value', array_column($before, 'settingValue'), array_column($after, 'settingValue'));
    $t->check(
        'and each description names the web sign-in form or the web interface',
        3 === count(preg_grep('/web sign-in form|failed sign-ins/', array_column($after, 'settingDesc')))
    );
}

$t->finish();
