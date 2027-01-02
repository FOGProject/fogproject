<?php
/**
 * A sign-in counts for the account that signed in, whatever name was typed.
 *
 * A directory plugin answers USER_LOGGING_IN with an account. That account can
 * have another name than the typed one: the directory renamed the person, and
 * the plugin knows them by their ID. The typed name can also be the name of a
 * different FOG account. Every check after the sign-in must then use the
 * account from the plugin.
 *
 * The rig has two accounts. A hook signs the typed name "alice" in to account
 * 10, whose name is "robert". Account 11 has the name "alice". Each case gives
 * the two accounts opposite rights and runs both ways round, on:
 *
 *  - the login form (session, audit row, LoginSuccess, API-only, network);
 *  - an API password (permission, "allow API", audit row);
 *  - a full registration that joins a domain;
 *  - a full registration that deploys (task type, task creator);
 *  - each task of the network boot menu: the creator, and from it the mail
 *    address and the account in the task list.
 *
 * Replace Existing Host records that account too. A registration counts each
 * refused login toward the lockout of the address, once.
 *
 * Nobody signs in: a quick registration still deploys, and the creator is the
 * server.
 *
 * A local account that signs in with other upper and lower case still works.
 *
 * Each case is a real POST in a php-cgi child against a real scratch database
 * (tests/lib/api-write-safety-db.php).
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/sign-in-keeps-account-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Host 1, which prints who creates its task and creates none.
 *
 * @return \FOG\Items\Host
 */
function signInHost()
{
    return new class (1) extends \FOG\Items\Host {
        public function createImagePackage(
            $TaskType,
            $taskName = '',
            $shutdown = false,
            $debug = false,
            $deploySnapins = false,
            $isGroupTask = false,
            $username = '',
            $passreset = '',
            $sessionjoin = false,
            $wol = false,
            $bypassbitlocker = false,
            $snapinAbortOnFailure = false,
            $sessExpected = 0,
            $sessMaxwait = 0,
            $cancelSnapins = false,
            $family = \FOG\Items\NodeAddress::FAMILY_AUTO,
            $imageID = 0,
            $taskImageID = 0,
            $diskSelect = false,
            $firmwareFirst = false,
            ?int $archiveGeneration = null,
            ?callable $guard = null,
            ?int $biosProfileRevisionID = null
        ) {
            echo 'CREATOR=' . $username . "\n";
            return 'created';
        }
    };
}

/**
 * One request to the network boot menu, from a host with a record or without.
 *
 * The constructor builds the whole menu, so it does not run: the posted login
 * goes to verifyCreds(), as the constructor does.
 *
 * @param string $path menu, menu-new (no record), or pin (no record and no
 *                     sign-in: account 10 requested the PIN)
 *
 * @return void
 */
function signInMenu($path)
{
    FogTestHarness::setStatic('FOGBase', 'Host', 'menu' === $path ? signInHost() : new \FOG\Items\Host(0));
    FogTestHarness::setStatic('FOGBase', 'requestMacs', ['aa:bb:cc:dd:ee:ff']);
    $menu = (new \ReflectionClass(\FOG\Boot\IpxeBootMenu::class))->newInstanceWithoutConstructor();
    if ('pin' === $path) {
        $menu->multijoin(1, 'robert', 10);
        return;
    }
    $menu->verifyCreds();
}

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
    $hooks->register('USER_LOGGING_IN', static function ($arguments) {
        if ('alice' !== $arguments['username']) {
            return;
        }
        $arguments['user'] = new \FOG\Items\User(10);
        $arguments['authenticated'] = true;
    });
    $hooks->register('LoginSuccess', static function ($arguments) {
        header('X-Login-Success: ' . $arguments['username']);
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
    if (in_array($path, ['menu', 'menu-new', 'pin'], true)) {
        signInMenu($path);
        exit(0);
    }
    if ('replace' === $path) {
        $class = new \ReflectionClass(\FOG\Boot\HostReplace::class);
        $replace = $class->newInstanceWithoutConstructor();
        $sign = $class->getMethod('_authenticate');
        $sign->setAccessible(true);
        $sign->invoke($replace);
        foreach (['_uid', '_username'] as $name) {
            $property = $class->getProperty($name);
            $property->setAccessible(true);
            echo $name . '=' . $property->getValue($replace) . "\n";
        }
        exit(0);
    }
    if ('list' === $path) {
        (new \ReflectionClass(\FOG\Pages\TaskManagement::class))->newInstanceWithoutConstructor()->getActiveTasks();
        exit(0);
    }
    if ('mail' === $path) {
        FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host(1));
        $class = new \ReflectionClass(\FOG\TaskHandling\TaskQueue::class);
        $queue = $class->newInstanceWithoutConstructor();
        foreach (['Task' => new \FOG\Items\Task((int)getenv('SIGNIN_TASK')), 'StorageNode' => new \FOG\Items\StorageNode(1)] as $name => $value) {
            $property = $class->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($queue, $value);
        }
        $email = $class->getMethod('_email');
        $email->setAccessible(true);
        $email->invoke($queue);
        exit(0);
    }
    $call = static function ($method, ...$arguments) {
        $run = new \ReflectionMethod(\FOG\Boot\Registration::class, $method);
        $run->setAccessible(true);
        return $run->invoke(null, ...$arguments);
    };
    if ('join' === $path || 'join-deploy' === $path) {
        echo 'JOIN=' . var_export($call('_registrantMayJoinDomain'), true) . "\n";
    }
    if ('join' === $path) {
        exit(0);
    }
    FogTestHarness::setStatic('FOGBase', 'Host', signInHost());
    try {
        $call('_deployHost', 'quick' === $path);
    } catch (\Exception $e) {
        echo 'ANSWER=' . $e->getMessage() . "\n";
    }
    exit(0);
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP sign-in keeps the account: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttDescription`, `ttIcon`) VALUES (1, 'Deploy', '', 'x'), (8, 'Multi-Cast', '', 'x'), (29, 'Inventory', '', 'x')");
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`, `tsDescription`, `tsOrder`, `tsIcon`) VALUES (1, 'Queued', '', 1, 'x')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'n', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'all', 'all')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES (1, 'i', 'i', 1, 1, 1)");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)');
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostInfoKey`) VALUES (1, 'h', 1, 'x')");
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`, `rDesc`) VALUES (1, 'everything', ''), (2, 'nothing', '')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (1, '*'), (2, 'about.view')");
$user = $pdo->prepare(
    'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`, `uAuthSource`) VALUES (?, ?, ?, 1, ?, ?)'
);
$user->execute([10, 'robert', '', 'token10', 'ldap']);
$user->execute([11, 'alice', password_hash('other', PASSWORD_BCRYPT), 'token11', '']);
$user->execute([12, 'Local.Person', password_hash('secret', PASSWORD_BCRYPT), 'token12', '']);

/**
 * Gives the two accounts opposite rights.
 *
 * @param bool $signedIn Whether account 10, the one that signs in, has the
 *                       right. Account 11 gets the opposite.
 */
$rights = static function ($signedIn) use ($pdo) {
    $pdo->exec('DELETE FROM `roleUserAssoc`');
    $pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = ''");
    $pdo->exec('UPDATE `users` SET `uAllowAPI` = 1, `uAPIOnly` = 0');
    $pdo->prepare(
        "INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (?, 10), (?, 11), (1, 12)"
    )->execute($signedIn ? [1, 2] : [2, 1]);
};
$audit = static function () use ($pdo) {
    $row = $pdo->query('SELECT * FROM `auditLog` ORDER BY `alID` DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);

    return $row
        ? $row['alType'] . ' ' . $row['alOutcome'] . ' ' . $row['alSubjectLabel'] . ' by ' . $row['alCreatedBy']
        : '';
};
// The children keep their files here. One is the lockout of the address, which
// is the same for every test, so it must not be in the shared directory.
$work = sys_get_temp_dir() . '/' . $db;
mkdir($work, 0700);
register_shutdown_function(static function () use ($work) {
    array_map('unlink', (array)glob("$work/*"));
    @rmdir($work);
});
$post = static function ($path, array $fields, array $env = []) use ($db, $work) {
    return wsafeRequest(
        __FILE__,
        $db,
        'POST',
        '/fog/',
        http_build_query($fields),
        $env + ['TMPDIR' => $work, 'SIGNIN_PATH' => $path, 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        false
    );
};
$form = static function ($name, $pass) use ($post) {
    return $post('form', ['uname' => $name, 'upass' => $pass]);
};
$register = static function ($path) use ($post) {
    return $post($path, ['username' => base64_encode('alice'), 'password' => base64_encode('pw')]);
};
$api = static function () use ($db) {
    return wsafeRequest(__FILE__, $db, 'GET', '/fog/api/v1/os', '', [
        'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
        'HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('alice:pw'),
    ], false);
};
$is = static function ($what, $needle, array $r) use ($t) {
    $t->check(
        $what . ' (got: ' . $r['status'] . ' ' . substr($r['body'], 0, 300) . ' ' . substr($r['log'], -900) . ')',
        false !== strpos($r['raw'], $needle)
    );
};
$same = static function ($what, $want, $got) use ($t) {
    $t->check($what . ' (got: ' . $got . ')', $want === $got);
};

// ---- the login form ---------------------------------------------------------
$rights(true);
$r = $form('alice', 'pw');
$is('form: the session is for the account that signed in', 'SESSION=10', $r);
$is('form: LoginSuccess names that account', 'X-Login-Success: robert', $r);
$same('form: the audit row names that account', 'auth.login allowed robert by robert', $audit());

$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 10');
$is('form: an API-only account is refused', 'SESSION=0', $form('alice', 'pw'));
$pdo->exec('UPDATE `users` SET `uAPIOnly` = (`uId` = 11)');
$is('form: an API-only account that has the typed name changes nothing', 'SESSION=10', $form('alice', 'pw'));

$rights(true);
$pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '10.9.9.0/24' WHERE `rID` = 1");
$is('form: the network limit of the account applies', 'SESSION=0', $form('alice', 'pw'));
$rights(true);
$pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '10.9.9.0/24' WHERE `rID` = 2");
$is('form: the network limit of the typed name does not apply', 'SESSION=10', $form('alice', 'pw'));

$rights(true);
foreach (['Local.Person', 'local.person', 'LOCAL.PERSON'] as $typed) {
    $r = $form($typed, 'secret');
    $is('form: a local account signs in as ' . $typed, 'SESSION=12', $r);
    $same('form: ' . $typed . ' is recorded with its stored name', 'auth.login allowed Local.Person by Local.Person', $audit());
}
$is('form: a wrong password is refused', 'SESSION=0', $form('local.person', 'wrong'));
$same('form: a refused sign-in keeps the typed name', 'local.person', (string)$pdo->query(
    'SELECT `alSubjectLabel` FROM `auditLog` ORDER BY `alID` DESC LIMIT 1'
)->fetchColumn());

// ---- an API password --------------------------------------------------------
$rights(true);
$r = $api();
$t->check('api: the account that signed in may read (got: ' . $r['status'] . ' ' . $r['body'] . ')', 200 === (int)$r['status']);
$rights(false);
$r = $api();
$t->check('api: the rights of the typed name do not count (got: ' . $r['status'] . ')', 403 === (int)$r['status']);
$rights(true);
$pdo->exec('UPDATE `users` SET `uAllowAPI` = 0 WHERE `uId` = 10');
$r = $api();
$t->check('api: an account without API access is refused (got: ' . $r['status'] . ')', 401 === (int)$r['status']);
$same('api: the audit row names that account', 1, (int)$pdo->query(
    "SELECT COUNT(*) FROM `auditLog` WHERE `alSubjectID` = 10 AND `alOutcome` = 'denied'"
    . " AND `alAuthSource` = 'basic' AND `alSubjectLabel` = 'robert' AND `alCreatedBy` = 'robert'"
)->fetchColumn());

// ---- registration -----------------------------------------------------------
$rights(true);
$is('join: the account that signed in may join', 'JOIN=true', $register('join'));
$r = $register('deploy');
$is('deploy: the account that signed in may deploy', 'ANSWER=Done, with imaging', $r);
$is('deploy: that account is the creator of the task', 'CREATOR=robert', $r);
$rights(false);
$is('join: the rights of the typed name do not count', 'JOIN=false', $register('join'));
$r = $register('deploy');
$is('deploy: the rights of the typed name do not count', 'that account may not deploy', $r);

// A quick registration needs no sign-in, so it deploys with any answer to the
// login. Its creator is the account that signed in, or the server.
$is('quick registration: the account that signed in', 'CREATOR=robert', $register('quick'));
foreach (['a refused login' => ['username' => base64_encode('Local.Person'), 'password' => base64_encode('wrong')], 'no login' => []] as $how => $fields) {
    $r = $post('quick', $fields);
    $is("quick registration, $how: it deploys", 'ANSWER=Done, with imaging', $r);
    $is("quick registration, $how: the creator is the server", 'CREATOR=' . \FOG\Audit\Audit::MACHINE_ACTOR . "\n", $r);
}

// The lockout of the address.
$lockout = static function () use ($work) {
    return (array)glob("$work/fog_auth_ratelimit_*");
};
$attempts = static function () use ($lockout) {
    $files = $lockout();
    return $files ? (int)json_decode((string)file_get_contents($files[0]), true)['attempts'] : 0;
};
array_map('unlink', $lockout());
$post('quick', []);
$t->check('lockout: no login counts nothing', 0 === $attempts());
$wrong = ['username' => base64_encode('Local.Person'), 'password' => base64_encode('wrong')];
$post('join-deploy', $wrong);
$t->check('lockout: a refused login counts once, for a join and a deploy (got: ' . $attempts() . ')', 1 === $attempts());
$register('deploy');
$t->check('lockout: a sign-in keeps the failure of another name', 1 === $attempts());
for ($i = 0; $i < 5; $i++) {
    $post('join', $wrong);
}
$is('lockout: then the right login is refused too', 'Invalid Login', $register('deploy'));
$is('lockout: and joins no domain', 'JOIN=false', $register('join'));
$r = $register('quick');
$is('lockout: a quick registration still deploys', 'ANSWER=Done, with imaging', $r);
$is('lockout: and the creator is the server', 'CREATOR=' . \FOG\Audit\Audit::MACHINE_ACTOR . "\n", $r);
array_map('unlink', $lockout());

// ---- Replace Existing Host ---------------------------------------------------
$r = $register('replace');
$is('replace: the account that signed in', '_uid=10', $r);
$is('replace: and its name', '_username=robert', $r);

// ---- the network boot menu ---------------------------------------------------
$rights(true);
// IGNORE: the columns with no default that are not named here stay empty.
$pdo->exec("INSERT IGNORE INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmRootPath`, `ngmHostname`, `ngmMaxClients`, `ngmInterface`, `ngmFTPPath`, `ngmUser`, `ngmPass`) VALUES (1, 'n', 1, '1', '1', '/images', '127.0.0.1', 10, 'eth0', '/images', 'u', 'p')");
$pdo->exec("INSERT IGNORE INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msLogPath`, `msImage`, `msClients`, `msSessClients`, `msInterface`, `msState`, `msNFSGroupID`) VALUES (1, 'open', 9000, '', 1, 0, 2, 'eth0', 1, 1)");
$pdo->exec("INSERT IGNORE INTO `pxeMenu` (`pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`) VALUES ('fog.deployimage', '', '', 2), ('fog.multijoin', '', '', 2)");
$menu = static function ($path, array $fields) use ($post) {
    return $post($path, $fields + ('pin' === $path ? [] : ['username' => 'alice', 'password' => 'pw']));
};
$deploy = ['qihost' => '1', 'imageID' => '1'];
$join = ['sessionJoin' => '1', 'sessname' => 'open'];
foreach (
    [
        'deploy' => $deploy,
        'create a session' => ['sessionJoin' => '1', 'sessname' => 'new', 'sessclients' => '2', 'sessminutes' => '1'],
        'join a session' => $join,
        'firmware' => ['fwTask' => '1', 'fwtype' => 'inventory']
    ] as $label => $fields
) {
    $is("menu, $label: the creator is the account that signed in", "CREATOR=robert\n", $menu('menu', $fields));
}
foreach (['deploy' => ['menu-new', $deploy], 'join a session' => ['menu-new', $join], 'join by boot PIN' => ['pin', []]] as $label => list($path, $fields)) {
    $pdo->exec('DELETE FROM `tasks`');
    $r = $menu($path, $fields);
    $got = $pdo->query('SELECT `taskCreateBy` FROM `tasks`')->fetchAll(\PDO::FETCH_COLUMN);
    $t->check("menu, no record, $label: the creator is the account (got: " . json_encode($got) . ' ' . substr($r['log'], -900) . ')', ['robert'] === $got);
}

// What reads the creator: the list of tasks and the mail address.
$task = (int)$pdo->query('SELECT MAX(`taskID`) FROM `tasks`')->fetchColumn();
$r = $post('list', []);
$rows = json_decode($r['body'], true)['data'] ?? [];
$t->check(
    'the task list gives the account that signed in (got: ' . substr($r['body'], 0, 300) . substr($r['log'], -900) . ')',
    1 === count($rows) && 10 === (int)$rows[0]['userid'] && 'robert' === $rows[0]['username']
);
file_put_contents("$work/send", "#!/bin/sh\ncat > '$work/mail'\n");
chmod("$work/send", 0700);
file_put_contents("$work/mail.ini", "sendmail_path = $work/send\n");
$pdo->exec("INSERT IGNORE INTO `inventory` (`iHostID`) VALUES (1)");
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES ('FOG_EMAIL_ACTION', '', '1', ''), ('FOG_EMAIL_ADDRESS', '', '\${user-name}@example.com', ''), ('FOG_FROM_EMAIL', '', 'fog@example.com', '')");
// The empty part keeps the directories of this PHP.
$r = $post('mail', [], ['PHP_INI_SCAN_DIR' => ":$work", 'SIGNIN_TASK' => (string)$task]);
$mail = (string)@file_get_contents("$work/mail");
$t->check(
    'the mail goes to the account that signed in (got: ' . $mail . $r['body'] . substr($r['log'], -900) . ')',
    1 === preg_match('/^To: robert@example\.com\r?$/m', $mail)
);

// ---- what a directory plugin reads ------------------------------------------
$t->check(
    'the constant that a directory plugin reads exists',
    defined(\FOG\Items\User::class . '::SIGN_IN_KEEPS_ACCOUNT')
);
$check = file_get_contents(dirname(__DIR__) . '/packages/web/service/checkcredentials.php');
$t->check(
    'checkcredentials.php records the account, not the typed name',
    2 === preg_match_all("/'(?:subjectLabel|createdBy)' => \\\$account->get\\('name'\\)/", $check)
);

$t->finish();
