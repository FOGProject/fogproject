<?php
/**
 * FOS login and registration over HTTP, using PHP's actual POST/GET parser,
 * the service entry points, and a per-run database. The router replaces only
 * the installed-server bootstrap. No imaging client is started.
 *
 * Usage: FOG_TEST_DSN=... php tests/fos-credentials-http-db.test.php
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP FOS credential HTTP test: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/api-write-safety-db.php';

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
$pdo->exec("SET SESSION sql_mode = ''");

// The encoding of "fg>" starts with Zmc+, so this exercises the bare plus
// sent by FOS as well as an explicitly escaped plus and UTF-8 punctuation.
$password = "fg>aaP1&<\"'é";
$hash = password_hash($password, PASSWORD_DEFAULT);
$user = $pdo->prepare('INSERT INTO users (uId, uName, uPass, uType) VALUES (?, ?, ?, 0)');
$user->execute([3, 'technician', $hash]);
$user->execute([4, 'viewer', $hash]);
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (1, 'technician'), (2, 'viewer')");
$pdo->exec(
    "INSERT INTO rolePermissions (rpRoleID, rpName) VALUES "
    . "(1, 'host.create'), (1, 'host.edit'), (1, 'tasktype.1'), (2, 'host.view')"
);
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (1, 3), (2, 4)');
$pdo->exec("INSERT INTO sites (siteID, siteName) VALUES (1, 'Test')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (1, 3), (1, 4)');
$pdo->exec(
    "INSERT INTO globalSettings (settingKey, settingValue) VALUES "
    . "('FOG_REGISTRATION_ENABLED', '1'), ('FOG_HOST_IDENTIFY_SMBIOS', 'off'), "
    . "('FOG_QUICKREG_AUTOPOP', '0'), ('FOG_AD_DEFAULT_DOMAINNAME', 'example.test'), "
    . "('FOG_AD_DEFAULT_OU', 'OU=Test'), ('FOG_AD_DEFAULT_USER', 'join-test'), "
    . "('FOG_AD_DEFAULT_PASSWORD', 'synthetic'), ('FOG_ENFORCE_HOST_CHANGES', '0')"
);
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'replace-target')");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (1, '02:00:00:00:01:01', 1)");
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (1, 1)');
$pdo->exec("INSERT INTO os (osID, osName) VALUES (2, 'Test OS')");
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    "INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue) "
    . "VALUES (1, 'Everything', 'all')"
);
$pdo->exec(
    "INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled) "
    . "VALUES (10, 'test-image', 'test-image', 1, 1, 2, 1)"
);
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'Test')");
$pdo->exec(
    "INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmIsMasterNode, ngmGroupID, ngmRootPath, "
    . "ngmFTPPath, ngmIsEnabled, ngmHostname, ngmUser, ngmPass) "
    . "VALUES (7, 'test-node', '1', 1, '/images', '/images', '1', '127.0.0.1', 'test', 'synthetic')"
);
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 1, 1)');
$pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES (1, 'Queued')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType) VALUES (1, 'Deploy', 'download', 'fog')");

$dir = sys_get_temp_dir() . '/fog-credentials-http-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
});
mkdir($dir . '/service', 0700);
mkdir($dir . '/commons', 0700);
file_put_contents($dir . '/commons/base.inc.php', '<?php fosCredentialsHttpBoot();');

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (false === $socket) {
    throw new \RuntimeException('Cannot reserve a loopback port: ' . $error);
}
$address = (string)stream_socket_get_name($socket, false);
fclose($socket);
$port = (int)substr($address, strrpos($address, ':') + 1);
putenv('FOG_CREDENTIALS_HTTP_DB=' . $database);
$server = proc_open(
    [
        PHP_BINARY, '-d', 'sys_temp_dir=' . $dir, '-d', 'display_errors=0', '-d', 'log_errors=1',
        '-S', $address, __DIR__ . '/fixtures/fos-credentials-http.php'
    ],
    [['pipe', 'r'], ['file', $dir . '/server.log', 'a'], ['file', $dir . '/server.log', 'a']],
    $pipes,
    $dir
);
if (!is_resource($server)) {
    throw new \RuntimeException('Cannot start PHP HTTP server');
}
fclose($pipes[0]);

$send = static function (string $path, ?string $post = null, array $query = []) use ($address): array {
    $context = stream_context_create(['http' => [
        'method' => null === $post ? 'GET' : 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => $post ?? '',
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 15
    ]]);
    $body = file_get_contents('http://' . $address . $path . '?' . http_build_query($query), false, $context);
    return [substr($http_response_header[0] ?? '', 9, 3), $body];
};
$check = static function (string $label, string $expected, array $response) use ($t): void {
    $t->check(
        $label . ' (HTTP ' . $response[0] . ', ' . var_export($response[1], true) . ')',
        $response === ['200', $expected]
    );
};
$encode = static function (array $fields): string {
    return http_build_query(array_map('base64_encode', $fields));
};

try {
    for ($i = 0; $i < 50; $i++) {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
        if (false !== $connection) {
            fclose($connection);
            break;
        }
        usleep(100000);
    }
    if (false === $connection) {
        throw new \RuntimeException('PHP HTTP server did not start');
    }

    $login = '/checkcredentials.php';
    $replace = '/replacehost.php';
    $register = '/auto.register.php';
    $good = ['username' => base64_encode('technician'), 'password' => base64_encode($password)];
    $bad = ['username' => $good['username'], 'password' => base64_encode('incorrect')];
    $valid = http_build_query($good);
    $invalid = http_build_query($bad);
    $check('POST accepts escaping and Unicode', '#!ok', $send($login, $valid));
    $check('POST accepts the bare base64 plus sent by FOS', '#!ok', $send($login, str_replace('%2B', '+', $valid)));
    $check('valid POST takes precedence', '#!ok', $send($login, $valid, $bad));
    $check('invalid POST takes precedence', '#!il', $send($login, $invalid, $good));
    $check('GET credentials are ignored', '#!il', $send($login, null, $good));
    $check('no GET fallback for missing POST password', '#!il', $send($login, 'username=' . $good['username'], $good));
    $check('no GET fallback for missing POST username', '#!il', $send($login, 'password=' . urlencode($good['password']), $good));
    $check('successful POST clears the window', '#!ok', $send($login, $valid));
    $check('malformed base64 fails', '#!il', $send($login, 'username=' . $good['username'] . '&password=%40'));
    $corrupt = str_replace('password=Z', 'password=Z%00', $valid);
    $check('embedded NUL in base64 fails', '#!il', $send($login, $corrupt));
    $check('non-scalar POST fails', '#!il', $send($login, $valid . '&password%5B%5D=ignored', $good));
    $check('bad password fails', '#!il', $send($login, $invalid));
    $check('successful POST resets failed attempts', '#!ok', $send($login, $valid));

    $auditCount = static function (string $type, string $outcome, string $label) use ($pdo): int {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM auditLog WHERE alType = ? AND alOutcome = ? AND alSubjectLabel = ?');
        $stmt->execute([$type, $outcome, $label]);
        return (int)$stmt->fetchColumn();
    };
    $t->check('successful credential checks are audited as iPXE', 5 === (int)$pdo->query(
        "SELECT COUNT(*) FROM auditLog WHERE alType = 'auth.login' AND alOutcome = 'allowed' "
        . "AND alAuthSource = 'ipxe' AND alCreatedBy = 'technician'"
    )->fetchColumn());
    $t->check('invalid password is audited', $auditCount('auth.login.failed', 'denied', 'technician') > 0);

    $preview = 'action=preview&' . $encode(['host' => 'replace-target', 'mac' => '02:00:00:00:01:02']);
    $check('replacement refuses GET credentials', '#!il', $send($replace, $preview, $good));
    $reply = $send($replace, $preview . '&' . $valid);
    $t->check('valid POST reaches replacement preview: ' . var_export($reply, true), '200' === $reply[0]
        && is_string($reply[1]) && 0 === strpos($reply[1], "#!ok\n"));
    $viewer = http_build_query(['username' => base64_encode('viewer'), 'password' => $good['password']]);
    $check('replacement still requires host.edit', '#!no That FOG account may not edit hosts.', $send($replace, $preview . '&' . $viewer));
    $t->check('replacement permission denial is audited', 1 === $auditCount('host.replace', 'denied', 'replace-target'));

    // The requests above with no user name left failures that no good login
    // forgets (#3633). Count the lockout from a clean window.
    array_map('unlink', glob($dir . '/fog_auth_ratelimit_*') ?: []);
    for ($i = 0; $i < 4; $i++) {
        $check('credential failure below the limit', '#!il', $send($login, $invalid));
    }
    $check('replacement failure counts as the fifth attempt', '#!il', $send($replace, $preview . '&' . $invalid));
    $check('credential check sees the shared lock', '#!rl', $send($login, $valid));
    $check('replacement sees the shared lock', '#!rl', $send($replace, $preview . '&' . $valid));
    $locks = glob($dir . '/fog_auth_ratelimit_*') ?: [];
    if (1 !== count($locks)) {
        throw new \RuntimeException('Expected one shared lockout file');
    }
    file_put_contents($locks[0], json_encode(['attempts' => 5, 'timestamp' => time() - 301]));
    $check('credentials work after the shared window expires', '#!ok', $send($login, $valid));
    clearstatcache(true, $locks[0]);
    $t->check('success removes the shared lockout file', !file_exists($locks[0]));
    $check('replacement has a fresh window after reset', '#!il', $send($replace, $preview . '&' . $invalid));

    $full = static function (string $name, int $number, bool $deploy) use ($encode): string {
        return $encode([
            'advanced' => '1', 'host' => $name, 'mac' => sprintf('02:00:00:00:02:%02x', $number),
            'imageid' => '10', 'doimage' => $deploy ? '1' : '0'
        ]);
    };
    // Full registration shares the lockout (#3105). Start it from a clean
    // window: the replacement check above left one bad attempt.
    array_map('unlink', glob($dir . '/fog_auth_ratelimit_*') ?: []);
    // The server names the file from its own REMOTE_ADDR, so find it by glob.
    $attempts = static function () use ($dir): int {
        clearstatcache();
        $files = glob($dir . '/fog_auth_ratelimit_*') ?: [];
        $data = $files ? json_decode((string)file_get_contents($files[0]), true) : null;
        return is_array($data) ? (int)($data['attempts'] ?? 0) : 0;
    };
    $check('Full Registration needs no login without AD or deployment', 'Done, without imaging!', $send(
        $register, $full('full-plain', 1, false)
    ));
    $check('Quick Registration returns the existing FOS response', 'Done, without imaging!', $send(
        $register, $encode(['mac' => '02:00:00:00:02:02'])
    ));
    $t->check('Quick Registration stores the MAC-derived host',
        1 === (int)$pdo->query("SELECT COUNT(*) FROM hosts WHERE hostName = '020000000202'")->fetchColumn());
    $t->check('registration with no login leaves no lockout attempt', 0 === $attempts());
    $check('Registration with Deployment uses original POST', 'Done, with imaging', $send(
        $register, $full('full-deploy', 3, true) . '&' . str_replace('%2B', '+', $valid), $bad
    ));
    $check('registration rejects query-only deployment credentials', 'Done, without imaging: Invalid Login.', $send(
        $register, $full('full-query', 4, true), $good
    ));
    $check('registration rejects a missing POST password with a query value', 'Done, without imaging: Invalid Login.', $send(
        $register, $full('full-missing', 5, true) . '&username=' . $good['username'], $good
    ));
    $t->check('a bad full-registration login counts toward the lockout', 1 === $attempts());
    // Lock the address the server wrote, then send a valid login.
    $lockFile = (glob($dir . '/fog_auth_ratelimit_*') ?: [''])[0];
    if ('' !== $lockFile) {
        file_put_contents($lockFile, json_encode(['attempts' => 5, 'timestamp' => time()]));
        $check('a locked address gets Invalid Login from full registration', 'Done, without imaging: Invalid Login.', $send(
            $register, $full('full-locked', 10, true) . '&' . $valid
        ));
        unlink($lockFile);
    }
    $check('registration deployment still checks permissions', 'Done, without imaging: that account may not deploy.', $send(
        $register, $full('full-viewer', 6, true) . '&' . $viewer
    ));
    $domain = '&' . $encode(['doad' => '1']);
    $check('a POST login with host.create can apply domain defaults', 'Done, without imaging!', $send(
        $register, $full('full-domain', 7, false) . $domain . '&' . $valid
    ));
    foreach ([
        'domain-query' => [$full('domain-query', 8, false) . $domain, $good],
        'domain-viewer' => [$full('domain-viewer', 9, false) . $domain . '&' . $viewer, []]
    ] as $name => $request) {
        $check(
            'domain defaults refused for ' . $name,
            'Domain join skipped: it needs a FOG login that may create hosts. Done, without imaging!',
            $send($register, $request[0], $request[1])
        );
    }
    $t->check('only the authorized FOS POST stores the domain defaults', ['full-domain'] === $pdo->query(
        "SELECT hostName FROM hosts WHERE hostUseAD = '1' AND hostADDomain = 'example.test'"
    )->fetchAll(\PDO::FETCH_COLUMN));
    $t->check('only the authorized FOS POST queues a deploy task as the operator', [
        ['hostName' => 'full-deploy', 'taskCreateBy' => 'technician']
    ] === $pdo->query('SELECT hostName, taskCreateBy FROM tasks JOIN hosts ON hostID = taskHostID')->fetchAll(\PDO::FETCH_ASSOC));
    $t->check('the completed registration is audited', 1 === $auditCount('host.register', 'allowed', 'full-deploy'));
} finally {
    proc_terminate($server);
    proc_close($server);
}
$t->finish();
