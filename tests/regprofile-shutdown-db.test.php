<?php
/**
 * "Shutdown after deployment" of a registration profile (#4609).
 *
 * What has to hold:
 *
 *   - the schema step adds the column as the manifest says, and a second run
 *     changes nothing;
 *   - only the task that a profile with the box makes has the shutdown. A
 *     profile without the box, a profile that does not deploy, a registration
 *     with no profile, a full registration and a later task of the same host
 *     stay as they were (host-replace-db.test.php has Replace Existing Host);
 *   - the field is there on each version of the API, and a v2 PUT from before
 *     the field keeps the stored value.
 *
 * Each case is a real request in a php-cgi child on a scratch database.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/regprofile-shutdown-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
if ('1' === (string)getenv('REG_SHUT_CHILD')) {
    FogTestHarness::boot('regprofile-shutdown-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/auto.register.php');
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP registration profile shutdown: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the shutdown of a registration profile did not run');
    echo "SKIP registration profile shutdown: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('regprofile-shutdown');
apiRouteBindRealDb($db);

// 1. The schema step. --------------------------------------------------------
$create = static function () use ($pdo): string {
    return (string)$pdo->query('SHOW CREATE TABLE regProfiles')->fetch(\PDO::FETCH_NUM)[1];
};
$step = array_column(\FOG\Items\Schema::namedSteps(), 'run', 'id')['gh4609-regprofile-shutdown'];
$run = static function () use ($step): bool {
    foreach ($step() as $statement) {
        if (true !== $statement()) {
            return false;
        }
    }
    return true;
};
$manifest = $create();
$t->check('1. the manifest has the column', false !== strpos($manifest, '`rpShutdown`'));
$pdo->exec('ALTER TABLE regProfiles DROP COLUMN rpShutdown');
$pdo->exec("INSERT INTO regProfiles (rpName, rpSlug, rpMask, rpDeploy) VALUES ('Old', 'old', 'OLD-***', 1)");
$t->check('1. the step adds the column as the manifest has it', $run() && $manifest === preg_replace('/ AUTO_INCREMENT=\d+/', '', $create()));
$old = $pdo->query("SELECT rpShutdown FROM regProfiles WHERE rpSlug = 'old'");
$t->check('1. a profile from before is off', 0 === (int)$old->fetchColumn());
$pdo->exec("UPDATE regProfiles SET rpShutdown = 1 WHERE rpSlug = 'old'");
$before = $create();
$t->check('1. a second run changes nothing', $run() && $before === $create());
$old = $pdo->query("SELECT rpShutdown FROM regProfiles WHERE rpSlug = 'old'");
$t->check('1. a second run keeps the value of a profile', 1 === (int)$old->fetchColumn());
$pdo->exec('DELETE FROM regProfiles');

// 2. The task that a registration makes. -------------------------------------
$setting = $pdo->prepare(
    'INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) '
    . "VALUES (?, '', ?, 'test') ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);
foreach (
    [
        'FOG_REGISTRATION_ENABLED' => '1', 'FOG_QUICKREG_AUTOPOP' => '1', 'FOG_QUICKREG_SYS_NAME' => 'MAC',
        'FOG_QUICKREG_IMG_WHEN_REG' => '1', 'FOG_QUICKREG_IMG_ID' => '3', 'FOG_QUICKREG_PROD_KEY_BIOS' => '0',
        'FOG_QUICKREG_GROUP_ASSOC' => '', 'FOG_WEB_HOST' => '192.0.2.1', 'FOG_TFTP_HOST' => '192.0.2.1',
        'FOG_HOST_IDENTIFY_SMBIOS' => 'off',
    ] as $key => $value
) {
    $setting->execute([$key, $value]);
}
$pdo->exec("INSERT IGNORE INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', '', 1, 'x'), (4, 'Complete', '', 4, 'x')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (1, 'Deploy', 'x', 'fog', 'type=down')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmMaxClients, ngmUser, ngmPass) VALUES (1, 'node', 1, 1, 1, '192.0.2.1', '/images', '/images', 10, 'x', 'x')");
$pdo->exec("INSERT INTO images (imageID, imageName, imageDesc, imagePath, imageDateTime, imageCreateBy, imageBuilding, imageSize, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled) VALUES (3, 'lab-image', '', 'labimage', NOW(), 'x', 0, '', 1, 1, 9, '1')");
$pdo->exec("INSERT IGNORE INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (3, 1, '1')");
$pdo->exec(
    'INSERT INTO regProfiles (rpName, rpSlug, rpMask, rpImageID, rpManageMenu, rpDeploy, rpShutdown) VALUES '
    . "('On', 'on', 'ON-***', 3, 0, 1, 1), ('Off', 'off', 'OFF-***', 3, 0, 1, 0), ('No deploy', 'nodeploy', 'NO-***', 3, 0, 0, 1)"
);
/**
 * Registers a computer.
 *
 * @param string $end  the last byte of its MAC
 * @param array  $more the other fields of the request
 *
 * @return array the answer, the ID of the newest host, and its tasks as
 *               state => shutdown
 */
$register = static function (string $end, array $more) use ($db, $pdo): array {
    $r = problemCgi(__FILE__, '', wsafeEnv($db, [
        'REG_SHUT_CHILD' => '1',
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
    ]), http_build_query(['mac' => base64_encode('02:46:09:00:00:' . $end)] + $more));
    $host = (int)$pdo->query('SELECT MAX(hostID) FROM hosts')->fetchColumn();
    $tasks = $pdo->query("SELECT taskShutdown FROM tasks WHERE taskHostID = $host ORDER BY taskID")->fetchAll(\PDO::FETCH_COLUMN);
    return [trim($r['body']), $host, array_map('intval', $tasks)];
};
$show = static function (array $r): string {
    return ' [' . json_encode($r) . ']';
};
$r = $register('01', ['regprofile' => 'on']);
$onHost = $r[1];
$t->check('2. a profile with the box: one task, with shutdown' . $show($r), 'Done, with imaging' === $r[0] && [1] === $r[2]);
$r = $register('02', ['regprofile' => 'off']);
$t->check('2. a profile without the box: one task, no shutdown' . $show($r), 'Done, with imaging' === $r[0] && [0] === $r[2]);
$r = $register('03', ['regprofile' => 'nodeploy']);
$t->check('2. a profile that does not deploy: no task' . $show($r), 'Done, without imaging!' === $r[0] && [] === $r[2]);
$r = $register('04', []);
$t->check('2. no profile: one task, no shutdown' . $show($r), 'Done, with imaging' === $r[0] && [0] === $r[2]);
// Full registration deploys as the account that signs in. It reads no profile.
$login = bin2hex(random_bytes(8));
$pdo->prepare('UPDATE users SET uPass = ? WHERE uId = 2')->execute([password_hash($login, PASSWORD_DEFAULT)]);
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (90, 'deploys')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (90, 'tasktype.1')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (90, 2)');
$r = $register('05', ['regprofile' => 'on'] + array_map('base64_encode', [
    'advanced' => '1', 'host' => 'full-reg', 'imageid' => '3', 'doimage' => '1',
    'username' => 'second', 'password' => $login,
]));
$name = $pdo->query("SELECT hostName FROM hosts WHERE hostID = $r[1]")->fetchColumn();
$t->check('2. a full registration: one task, no shutdown' . $show($r), 'Done, with imaging' === $r[0] && 'full-reg' === $name && [0] === $r[2]);

// 3. The API. ----------------------------------------------------------------
$pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (1, ?, ?, 1)')
    ->execute(['shutdown', hash('sha256', 'fog_shutdown_v2')]);
$call = static function (string $method, string $path, ?array $body = null) use ($db): array {
    $v2 = 0 === strpos($path, 'api/v2/');
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        '/fog/' . $path,
        null === $body ? '' : (string)json_encode($body),
        $v2 ? ['HTTP_AUTHORIZATION' => 'Bearer fog_shutdown_v2', 'HTTPS' => 'on'] : [],
        !$v2
    );
    $r['json'] = (array)json_decode($r['body'], true);
    return $r;
};
$ok = static function (array $r): bool {
    return $r['status'] >= 200 && $r['status'] < 300;
};
$said = static function (array $r): string {
    return ' [' . $r['status'] . ' ' . substr($r['body'], 0, 300) . ']';
};
$stored = static function (string $slug) use ($pdo): ?int {
    $q = $pdo->prepare('SELECT rpShutdown FROM regProfiles WHERE rpSlug = ?');
    $q->execute([$slug]);
    $value = $q->fetchColumn();
    return false === $value ? null : (int)$value;
};

// The registration did not change the host: its next task is as always.
$pdo->exec("UPDATE tasks SET taskStateID = 4 WHERE taskHostID = $onHost");
$r = $call('POST', "host/$onHost/task", ['taskTypeID' => 1]);
$tasks = $pdo->query("SELECT taskShutdown FROM tasks WHERE taskHostID = $onHost ORDER BY taskID")->fetchAll(\PDO::FETCH_COLUMN);
$t->check('2. a later task of the same host has no shutdown' . $said($r) . json_encode($tasks), $ok($r) && [1, 0] === array_map('intval', $tasks));

$paths = ['' => 'regprofile', 'v1' => 'api/v1/regprofile', 'v2' => 'api/v2/registration-profiles'];
foreach ($paths as $version => $path) {
    $label = '' === $version ? 'unversioned' : $version;
    $on = '' === $version ? 1 : true;
    $off = '' === $version ? 0 : false;
    $new = static function (string $slug) use ($label): array {
        return ['name' => "$label $slug", 'slug' => "$label-$slug", 'mask' => 'API-***', 'manageMenu' => false];
    };
    // `new` with no hint that the field exists: a client from before it.
    $r = $call('POST', $path, $new('plain') + ('v2' === $version ? [] : ['deploy' => 1]));
    $t->check("3. $label: a create without the field is off" . $said($r), $ok($r) && 0 === $stored("$label-plain"));
    $r = $call('POST', $path, $new('set') + ['deploy' => $on, 'shutdown' => $on]);
    $t->check("3. $label: a create with the field is on" . $said($r), $ok($r) && 1 === $stored("$label-set"));
    $id = (int)$pdo->query("SELECT rpID FROM regProfiles WHERE rpSlug = '$label-set'")->fetchColumn();
    $r = $call('GET', "$path/$id");
    $read = $r['json']['shutdown'] ?? null;
    $t->check("3. $label: a read shows it" . $said($r), '' === $version ? null !== $read && 1 === (int)$read : true === $read);
    $edit = 'v2' === $version ? 'PATCH' : 'PUT';
    $r = $call($edit, "$path/$id", ['description' => 'other']);
    $t->check("3. $label: an edit of another field keeps it" . $said($r), $ok($r) && 1 === $stored("$label-set"));
    $r = $call($edit, "$path/$id", ['shutdown' => $off]);
    $t->check("3. $label: an edit turns it off" . $said($r), $ok($r) && 0 === $stored("$label-set"));
}
// A v2 PUT names every writable field. One from before #4609 has no shutdown.
$pdo->exec("UPDATE regProfiles SET rpShutdown = 1 WHERE rpSlug = 'v2-set'");
$id = (int)$pdo->query("SELECT rpID FROM regProfiles WHERE rpSlug = 'v2-set'")->fetchColumn();
$body = [
    'name' => 'v2 put', 'slug' => 'v2-set', 'description' => '', 'mask' => 'API-***', 'imageId' => null,
    'productKey' => false, 'deploy' => true, 'enabled' => true, 'manageMenu' => false,
];
$name = static function () use ($pdo, $id): string {
    return (string)$pdo->query("SELECT rpName FROM regProfiles WHERE rpID = $id")->fetchColumn();
};
$r = $call('PUT', $paths['v2'] . "/$id", $body);
$t->check('3. v2: a PUT from before the field works, and keeps the value' . $said($r), $ok($r) && 'v2 put' === $name() && 1 === $stored('v2-set'));
$r = $call('PUT', $paths['v2'] . "/$id", ['shutdown' => false] + $body);
$t->check('3. v2: a PUT with the field sets it' . $said($r), $ok($r) && 0 === $stored('v2-set'));
$short = $body;
unset($short['deploy']);
$r = $call('PUT', $paths['v2'] . "/$id", $short);
$t->check('3. v2: a PUT without a field that is not new is still refused' . $said($r), 422 === $r['status']);
$r = $call('PATCH', $paths['v2'] . "/$id", ['shutdown' => 5]);
$t->check('3. v2: a value that is not true or false is refused' . $said($r), 422 === $r['status'] && 0 === $stored('v2-set'));

$t->finish();
