<?php
/**
 * A boot from USB gets the task of its own host only (#4645).
 *
 * THE BUG THIS GUARDS. A boot from USB has no boot menu. FOS asked for the key
 * and the settings with the MACs of its network cards, so a computer on a
 * shared adapter got the task of the adapter's owner.
 *
 * What has to hold, when FOS sends the identity of the computer:
 *
 *   - enforce and register: the rule of the boot menu. A computer that is not
 *     the owner of the MAC gets no key and no settings of the owner;
 *   - another host is named only with a MAC the caller sent, or the MAC that
 *     register mode computes from the sent values;
 *   - off and log, and a FOS with no identity fields: the MAC decides;
 *   - a made-up identity gets nothing that the sent MAC does not get, and
 *     FOG_HOSTKEY_ALLOWED_SOURCES still decides first.
 *
 * Each case is a real request in a php-cgi child on a scratch database.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The database is fog_wsafe_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/usb-boot-identity-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

// ---------------------------------------------------------------- child mode
$file = (string)getenv('USB_IDENTITY_CHILD');
if ('' !== $file) {
    FogTestHarness::boot('usb-boot-identity-child');
    error_reporting(E_ERROR | E_PARSE);
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    // As LoadGlobals does it.
    \FOG\Base\SmbiosIdentity::ignoreFrom(static function () {
        return (string)\FOG\Base\FOGBase::getSetting('FOG_HOST_IDENTIFY_SMBIOS_IGNORE');
    });
    if ('' !== (string)getenv('USB_IDENTITY_FAIL')) {
        // Only the n-th read fails, as a real query error. Without the cache,
        // each setting is a read of its own.
        FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
        FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
        $args = new \ReflectionProperty(ApiRouteSlowPdo::class, '_connArgs');
        $args->setAccessible(true);
        $link = new \ReflectionProperty(\FOG\Db\PDODB::class, '_link');
        $link->setAccessible(true);
        $link->setValue(null, new class(...$args->getValue($link->getValue())) extends ApiRouteSlowPdo {
            private $_seen = 0;

            #[\ReturnTypeWillChange]
            public function prepare($statement, $options = [])
            {
                if (preg_match('/^\s*SELECT/i', (string)$statement) && ++$this->_seen === (int)getenv('USB_IDENTITY_FAIL')) {
                    $statement = 'SELECT 1 FROM `zz_failed_read`';
                }
                return parent::prepare($statement, $options);
            }
        });
    }
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/' . $file);
    eval('?>' . preg_replace("#^\h*require '(\.\./)+commons/base\.inc\.php';#m", '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP usb boot identity: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the USB boot identity cases did not run');
    echo "SKIP usb boot identity: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$set = $pdo->prepare(
    'INSERT INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) '
    . "VALUES (?, '', ?, 'test') ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)"
);
$setting = static function (string $key, string $value) use ($set): void {
    $set->execute([$key, $value]);
};
foreach (['FOG_WEB_HOST' => '192.0.2.1', 'FOG_TFTP_HOST' => '192.0.2.1'] as $key => $value) {
    $setting($key, $value);
}
$pdo->exec("INSERT IGNORE INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', '', 1, 'x')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES (10, 'Inventory', 'x', 'fog', '')");
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec("INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmMaxClients, ngmUser, ngmPass) VALUES (1, 'node', 1, 1, 1, '192.0.2.1', '/images', '/images', 10, 'x', 'x')");

const ADAPTER = '02:46:45:00:00:01';
const ONBOARD = '02:46:45:00:00:02';
const EXTRA = '02:46:45:00:00:03';
const OWN = '4c4c4544-0031-4a10-8052-b4c04f4a3101';
const OTHER = '4c4c4544-0031-4a10-8052-b4c04f4a3202';
const NOBODY = '4c4c4544-0031-4a10-8052-b4c04f4a3303';

// Host 1 owns the adapter. Host 2 is the computer that boots from USB.
// $second is the MAC that host 2 has besides its primary one.
$reset = static function (string $second = '') use ($pdo): void {
    foreach (['auditLog', 'tasks', 'inventory', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'zzowner'), (2, 'zzlaptop')");
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (1, '" . ADAPTER . "', '1', '0'), (2, '" . ONBOARD . "', '1', '0')");
    if ('' !== $second) {
        $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (2, '$second', '0', '0')");
    }
    $pdo->exec("INSERT INTO inventory (iHostID, iSystemUUID) VALUES (1, '" . OWN . "'), (2, '" . OTHER . "')");
    $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID) VALUES (81, 'zz-owner', 1, 1, 10), (82, 'zz-laptop', 2, 1, 10)");
};
// What usbIdentity() of FOS sends. A network boot and an older FOS: nothing.
$identity = static function (?string $uuid): array {
    if (null === $uuid) {
        return [];
    }
    return [
        'sysuuid' => base64_encode("$uuid\n"),
        'sysserial' => base64_encode("\n"),
        'mbserial' => base64_encode("\n"),
        'caseasset' => base64_encode("\n"),
        'memserials' => '',
    ];
};
$send = static function (string $file, array $post, string $from = '192.0.2.10', array $env = []) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, $env + [
        'USB_IDENTITY_CHILD' => $file,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'QUERY_STRING' => '',
        'REMOTE_ADDR' => $from,
    ]), http_build_query($post));
};
$key = static function (string $macs, ?string $uuid, string $from = '192.0.2.10') use ($send, $identity): array {
    return $send('status/hostgetkey.php', ['mac' => base64_encode($macs)] + $identity($uuid), $from);
};
$info = static function (string $macs, ?string $uuid, string $token) use ($send, $identity): array {
    return $send('service/hostinfo.php', ['mac' => $macs, 'hosttoken' => $token] + $identity($uuid));
};
/** The host that got a key, 0 for none. */
$locked = static function () use ($pdo): int {
    return (int)$pdo->query("SELECT hostID FROM hosts WHERE hostInfoKey <> ''")->fetchColumn();
};
$isKey = static function (array $r): bool {
    return 1 === preg_match('/^[0-9a-f]{128}$/', trim($r['body']));
};
$mac = static function (array $r): string {
    return $r['headers']['x-fog-host-mac'] ?? '';
};
$show = static function (array $r) use ($locked): string {
    return ' [' . $locked() . ' ' . json_encode($r['headers']['x-fog-host-mac'] ?? null) . ' ' . substr($r['body'], 0, 200) . ' | ' . substr($r['log'], -300) . ']';
};
const REFUSAL = 'does not match the host of its network card';

foreach (['off', 'log', 'enforce', 'register'] as $mode) {
    $setting('FOG_HOST_IDENTIFY_SMBIOS', $mode);
    $decides = 'enforce' === $mode || 'register' === $mode;

    // Another computer, and it sends only the MAC of the adapter.
    $reset();
    $r = $key(ADAPTER, OTHER);
    if ($decides) {
        $t->check("$mode: another computer on the adapter gets no key" . $show($r), !$isKey($r) && 0 === $locked() && '' === $mac($r) && false !== strpos($r['body'], REFUSAL));
        $t->check("$mode: the refusal is logged with no identity value", false !== strpos($r['log'], 'no key and no task') && false === stripos($r['log'], OTHER));
    } else {
        $t->check("$mode: the MAC decides, as before" . $show($r), $isKey($r) && 1 === $locked() && '' === $mac($r));
    }

    // It also sends a MAC of its own host.
    $reset(EXTRA);
    $r = $key(ADAPTER . '|' . EXTRA, OTHER);
    if ($decides) {
        $t->check("$mode: with a MAC of its own, it gets its own host" . $show($r), $isKey($r) && 2 === $locked() && EXTRA === $mac($r));
        $token = trim($r['body']);
        $r = $info(EXTRA, OTHER, $token);
        $t->check("$mode: and the settings of its own host" . $show($r), false !== strpos($r['body'], 'zzlaptop') && false === strpos($r['body'], 'zzowner'));
    } else {
        $t->check("$mode: the owner of the adapter, as before" . $show($r), $isKey($r) && 1 === $locked() && '' === $mac($r));
    }

    // The owner itself.
    $reset();
    $r = $key(ADAPTER, OWN);
    $t->check("$mode: the owner of the adapter gets its key" . $show($r), $isKey($r) && 1 === $locked() && '' === $mac($r));
    $r = $info(ADAPTER, OWN, trim($r['body']));
    $t->check("$mode: the owner gets its settings" . $show($r), false !== strpos($r['body'], 'zzowner'));

    // A network boot and an older FOS send no identity.
    $reset();
    $r = $key(ADAPTER, null);
    $t->check("$mode: with no identity the MAC decides" . $show($r), $isKey($r) && 1 === $locked() && '' === $mac($r));

    // A computer that no host names.
    $reset();
    $r = $key(ADAPTER, NOBODY);
    if ('register' === $mode) {
        $t->check('register: a computer that no host names gets no key of the owner' . $show($r), !$isKey($r) && 0 === $locked() && false !== strpos($r['body'], REFUSAL));
    } else {
        $t->check("$mode: a computer that no host names, the MAC decides" . $show($r), $isKey($r) && 1 === $locked());
    }

    // Made-up values and an unknown MAC get nothing.
    $reset();
    $r = $key('02:46:45:00:00:09', OTHER);
    $t->check("$mode: an unknown MAC with the identity of a host gets no key" . $show($r), !$isKey($r) && 0 === $locked() && '' === $mac($r) && 'Invalid Host' === trim($r['body']));
}

// The settings are refused too, also with a key that FOG gave for the MAC.
$setting('FOG_HOST_IDENTIFY_SMBIOS', 'enforce');
$reset();
$token = trim($key(ADAPTER, null)['body']);
$r = $info(ADAPTER, OTHER, $token);
$t->check('hostinfo gives another computer no settings of the owner' . $show($r), false !== strpos($r['body'], REFUSAL) && false === strpos($r['body'], 'zzowner'));

// Register mode: the MAC it computed for a computer whose adapter was taken.
$setting('FOG_HOST_IDENTIFY_SMBIOS', 'register');
$synthetic = '02:' . implode(':', str_split(substr(md5(OTHER), 0, 10), 2));
$reset($synthetic);
$r = $key(ADAPTER, OTHER);
$t->check('register: the computed MAC names the host of the computer' . $show($r), $isKey($r) && 2 === $locked() && $synthetic === $mac($r));
$r = $info($synthetic, OTHER, trim($r['body']));
$t->check('register: and it gets the settings of that host' . $show($r), false !== strpos($r['body'], 'zzlaptop'));

// MACs that tie between hosts are settled as in the boot menu (#4506), once
// with two primary MACs and once with additional MACs only.
const TIE = 'FOG cannot tell which host this computer is';
foreach (['enforce', 'register'] as $mode) {
    $setting('FOG_HOST_IDENTIFY_SMBIOS', $mode);
    foreach (['1', '0'] as $primary) {
        foreach (
            [
                'a tied host' => [OTHER, ''],
                'no host' => [NOBODY, ''],
                'a tied host, with another serial' => [OTHER, 'COPY-7'],
                'a host outside the tie' => ['4c4c4544-0031-4a10-8052-b4c04f4a3404', ''],
            ] as $what => list($uuid, $serial)
        ) {
            $label = "$mode, two tied hosts (primary $primary), the hardware is $what";
            $reset();
            $pdo->exec("UPDATE hostMAC SET hmPrimary = $primary");
            $pdo->exec("UPDATE inventory SET iSysserial = 'SER-2' WHERE iHostID = 2");
            $pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (3, 'zzthird')");
            $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES (3, '" . EXTRA . "', '1', '0')");
            $pdo->exec("INSERT INTO inventory (iHostID, iSystemUUID) VALUES (3, '4c4c4544-0031-4a10-8052-b4c04f4a3404')");
            $r = $send('status/hostgetkey.php', ['mac' => base64_encode(ADAPTER . '|' . ONBOARD), 'sysserial' => base64_encode("$serial\n")] + $identity($uuid));
            if ('a tied host' !== $what) {
                $t->check("$label: one text for all" . $show($r), [false, 0, ''] === [$isKey($r), $locked(), $mac($r)] && 0 === strpos($r['body'], TIE));
                continue;
            }
            $t->check("$label: its key" . $show($r), [true, 2, ONBOARD] === [$isKey($r), $locked(), $mac($r)]);
        }
    }
}
// With no identity such a tie gets no key, as before.
$reset();
$r = $key(ADAPTER . '|' . ONBOARD, null);
$t->check('two tied hosts and no identity: no key' . $show($r), [false, 0] === [$isKey($r), $locked()]);

// FOG_HOSTKEY_ALLOWED_SOURCES decides first, with its own text.
$setting('FOG_HOSTKEY_ALLOWED_SOURCES', '198.51.100.0/24');
$reset(EXTRA);
$r = $key(ADAPTER . '|' . EXTRA, OTHER);
$t->check('a source that gets no key learns nothing from the identity' . $show($r), 'Invalid Tasking' === trim($r['body']) && '' === $mac($r) && 0 === $locked());

// Each read of a request fails once. No failed read gives another computer
// the key or the settings of the owner.
$setting('FOG_HOSTKEY_ALLOWED_SOURCES', '');
foreach (['enforce' => [OTHER], 'register' => [OTHER, NOBODY]] as $mode => $uuids) {
    $setting('FOG_HOST_IDENTIFY_SMBIOS', $mode);
    foreach ($uuids as $uuid) {
        foreach (['status/hostgetkey.php', 'service/hostinfo.php'] as $file) {
            $given = [];
            for ($n = 1; $n < 80; $n++) {
                $reset();
                $post = ['mac' => base64_encode(ADAPTER)];
                if ('service/hostinfo.php' === $file) {
                    $post = ['mac' => ADAPTER, 'hosttoken' => trim($key(ADAPTER, null)['body'])];
                }
                $r = $send($file, $post + $identity($uuid), '192.0.2.10', ['USB_IDENTITY_FAIL' => (string)$n]);
                if (false === strpos($r['log'], 'zz_failed_read')) {
                    break;
                }
                if ('service/hostinfo.php' === $file ? false !== strpos($r['body'], 'zzowner') : $isKey($r)) {
                    $given[] = $n;
                }
            }
            $t->check(
                "$mode, $file: no failed read gives the owner to another computer, " . ($n - 1) . ' reads, got ' . json_encode($given),
                [] === $given && $n > 3 && $n < 80
            );
        }
    }
}

$t->finish();
