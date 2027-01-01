<?php
/**
 * Replace Existing Host (#3049): the real service class against a real
 * scratch database.
 *
 * THE RISK. service/replacehost.php takes a FOG login from FOS and moves a
 * host record to the hardware of the machine that signed in. Every guard has
 * to fail closed: a bad login, a missing permission, a host outside the
 * account's sites, an active task, a MAC or firmware that another host owns,
 * a confirmation gone stale. A guard that fails open lets a technician take
 * over another host, or rewrite one outside their sites.
 *
 * This drives the real HostReplace::handle() in process, with the request in
 * FOG\Base, FOG\Boot and FOG\Auth stood in for filter_input(), and reads the
 * rows back from the database. The permissions are real role rows.
 *
 * WHAT THIS RUNS:
 *  (a) no or wrong credentials: #!il, nothing changes; the wrong one counts.
 *  (b) a 6th bad login: #!rl, and so after 5 bad logins written the way
 *      checkcredentials.php writes them (one shared lockout).
 *  (c) no host.edit: refused, and a denied audit row.
 *  (d) a host in another site, a pending host and a missing host all answer
 *      the same text.
 *  (e) an active task: refused.
 *  (f) a MAC another host owns, a pending one included: refused.
 *  (g) a UUID another host holds: refused. A shared asset tag alone and
 *      moved memory modules: allowed.
 *  (h) success: the record keeps its identity and associations, the MACs and
 *      firmware move, every key resets, the seats are gone, the audit header
 *      holds the old values, and the firmware finds the host by the new
 *      machine.
 *  (i) a stale expectmacs: refused, nothing changes.
 *  (j) a replay: #!ok, one header.
 *  (k) doimage without the Deploy task type: replaced, no task.
 *  (l) doimage with it: a deploy task created by the account.
 *  (m) a GET: refused.
 *
 * Needs FOG_TEST_DSN. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-replace-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Boot {
    /**
     * Stands in for filter_input() in Registration::smbiosFromRequest().
     *
     * @param int    $type    INPUT_POST
     * @param string $name    the field
     * @param mixed  ...$rest ignored
     *
     * @return string|null
     */
    function filter_input($type, $name, ...$rest)
    {
        return $GLOBALS['filter_input_fixture'][$type][$name] ?? null;
    }
}

namespace FOG\Auth {
    /**
     * Stands in for filter_input() in LoginRateLimit::remoteIP().
     *
     * @param int    $type    INPUT_SERVER
     * @param string $name    the field
     * @param mixed  ...$rest ignored
     *
     * @return string|null
     */
    function filter_input($type, $name, ...$rest)
    {
        return $GLOBALS['filter_input_fixture'][$type][$name] ?? null;
    }
}

namespace {
    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP host replace DB: FOG_TEST_DSN not set\n";
        exit(0);
    }

    require_once __DIR__ . '/lib/edit-field-db.php';
    require_once __DIR__ . '/lib/filter-input-fixture.php';

    use FOG\Auth\LoginRateLimit;
    use FOG\Base\SmbiosIdentity;
    use FOG\Boot\HostReplace;
    use FOG\Managers\HostManager;

    $t = new FogChecks();
    $pdo = efdBoot('hostreplace');
    $pdo->exec("SET SESSION sql_mode = ''");
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    // One lockout file per run: an address no other run uses.
    $ip = '198.18.' . mt_rand(0, 255) . '.' . mt_rand(1, 254);
    $lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fog_auth_ratelimit_' . md5($ip);
    register_shutdown_function(static function () use ($lockFile) {
        @unlink($lockFile);
    });
    $_SERVER['REQUEST_METHOD'] = 'POST';

    $pass = 'Correct-Horse-1';
    $hash = password_hash($pass, PASSWORD_DEFAULT);
    // Users: 2 replaces and deploys, 3 only views, 4 replaces but may not deploy.
    $user = $pdo->prepare('INSERT INTO `users` (`uId`, `uName`, `uPass`, `uType`) VALUES (?, ?, ?, 0)');
    foreach ([[2, 'replacer'], [3, 'viewer'], [4, 'nodeploy']] as $u) {
        $user->execute([$u[0], $u[1], $hash]);
    }
    $pdo->exec(
        "INSERT INTO `roles` (`rID`, `rName`) VALUES (1, 'replace'), (2, 'view'), (3, 'edit-only')"
    );
    $pdo->exec(
        "INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES "
        . "(1, 'host.edit'), (1, 'tasktype.1'), (2, 'host.view'), (3, 'host.edit')"
    );
    $pdo->exec(
        "INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (1, 2), (2, 3), (3, 4)"
    );
    // Two sites and no catch-all: every user below sees only site 1.
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (1, 'A'), (2, 'B')");
    $pdo->exec(
        "INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1, 2), (1, 3), (1, 4)"
    );
    // What a deploy of the image needs, as tests/remote-pull-cut-db.test.php.
    $pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Linux')");
    $pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
    $pdo->exec(
        "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) "
        . "VALUES (1, 'Everything', 'all')"
    );
    $pdo->exec(
        "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, "
        . "`imageOSID`, `imageEnabled`) VALUES (10, 'lab-image', 'lab-image', 1, 1, 1, 1)"
    );
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
    $pdo->exec(
        "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmRootPath`, "
        . "`ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES "
        . "(7, 'master', '1', 1, '/images', '/images', '1', '127.0.0.1', 'fog', 'x')"
    );
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1)');
    $pdo->exec(
        "INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES "
        . "(1, 'Queued'), (2, 'Checked in'), (3, 'In-Progress'), (4, 'Complete'), (5, 'Canceled')"
    );
    $pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`) VALUES (1, 'Deploy', 'download', 'fog')");
    FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
    $pdo->exec(
        "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES "
        . "('FOG_REGISTRATION_ENABLED', '1'), ('FOG_HOST_IDENTIFY_SMBIOS', 'off')"
    );
    // The permissions come from the role rows above; drop efdBind()'s seed.
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    FogTestHarness::setStatic('Authorization', '_registry', null);

    $oldMacs = ['02:00:00:00:49:a1', '02:00:00:00:49:a2'];
    $newMacs = ['02:00:00:00:49:c1', '02:00:00:00:49:c2'];
    $otherMac = '02:00:00:00:49:b1';
    $pendMac = '02:00:00:00:49:d1';
    $oldUuid = 'a1b2c3d4-0001-4002-8003-0123456789ab';
    $newUuid = 'a1b2c3d4-0001-4002-8003-0123456789cd';
    $otherUuid = 'a1b2c3d4-0001-4002-8003-0123456789ef';
    $memOther = SmbiosIdentity::memoryFingerprint("OTHERMEM-1\nOTHERMEM-2");
    $memNew = "NEWMEM-1\nNEWMEM-2";

    /**
     * Seed the world: five hosts, one with everything a replace must reset.
     */
    $reset = static function () use (
        $pdo,
        $oldMacs,
        $otherMac,
        $pendMac,
        $oldUuid,
        $otherUuid,
        $memOther,
        $lockFile
    ) {
        foreach (
            [
                'hosts', 'hostMAC', 'inventory', 'tasks', 'hostAgents', 'agentEnrollment',
                'auditLog', 'auditChange', 'groupMembers', 'groups', 'snapinAssoc',
                'siteHostMembers', 'siteGroupMembers', 'hardwareModels', 'hostSoftware', 'hostFactState',
            ] as $table
        ) {
            $pdo->exec("TRUNCATE TABLE `$table`");
        }
        @unlink($lockFile);
        $pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580')");
        // Host 1: everything a replace must keep and everything it must reset.
        $pdo->exec(
            "INSERT INTO `hosts` (`hostID`, `hostName`, `hostDesc`, `hostImage`, `hostUseAD`, `hostADDomain`, "
            . "`hostADOU`, `hostProductKey`, `hostKernel`, `hostEnforce`, `hostSiteScopeID`, "
            . "`hostPubKey`, `hostSecToken`, `hostSecTokenPrev`, `hostSecTime`, `hostSecVouched`, "
            . "`hostInfoKey`, `hostInfoLock`, `hostInfoLockTime`, "
            . "`hostAuthFailSince`, `hostAuthFailCode`, `hostAuthFailCount`, `hostAuthFailIP`, "
            . "`hostSbState`, `hostSbStateTime`, `hostSbEnrolled`, `hostSbEnrollCert`, `hostSbEnrollVia`, "
            . "`hostSbRegistrationPending`, "
            . "`hostArchID`, `hostHardwareModelID`, `hostHardwareModelManual`, `hostAgentFingerprint`) VALUES "
            . "(1, 'replhost', 'the lab PC', 10, '1', 'corp.example', 'OU=Lab', 'KEY-1', 'bzImage', 1, NULL, "
            . "'PUBKEY', 'SECTOKEN', 'PREVTOKEN', NOW(), 1, "
            . "'INFOKEY', 1, 99, "
            . "NOW(), 'bad', 3, '10.0.0.9', "
            . "'enrolled', NOW(), NOW(), 'certfp', 'mok', 'old-registration-state', "
            . "1, 1, 1, '" . str_repeat('f', 64) . "')"
        );
        $pdo->exec(
            "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES "
            . "(1, '{$oldMacs[0]}', 1, 0), (1, '{$oldMacs[1]}', 0, 0)"
        );
        $pdo->exec(
            "INSERT INTO `inventory` (`iHostID`, `iPrimaryUser`, `iOtherTag`, `iSystemUUID`, `iSysserial`, `iMbserial`, "
            . "`iCaseasset`, `iMemSerials`, `iCpuman`, `iSysman`, `iMem`, `iHdmodel`) VALUES "
            . "(1, 'jdoe', 'tag-1', '$oldUuid', 'OLD-SER', 'OLD-MB', 'TAG-SHARED', '"
            . SmbiosIdentity::memoryFingerprint("OLDMEM-1\nOLDMEM-2") . "', 'OldCPU', 'OldMaker', '8GB', 'OldDisk')"
        );
        $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'lab-a'), (2, 'lab-b')");
        $pdo->exec("INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (1, 2)");
        $pdo->exec("INSERT INTO `snapinAssoc` (`saHostID`, `saSnapinID`) VALUES (1, 5), (1, 6)");
        $pdo->exec("INSERT INTO `siteGroupMembers` (`sgmSiteID`, `sgmGroupID`) VALUES (1, 1), (2, 2)");
        // Host 2: another registered host. It holds a shared asset tag.
        $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (2, 'otherhost', 10)");
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (2, '$otherMac', 1)");
        $pdo->exec(
            "INSERT INTO `inventory` (`iHostID`, `iSystemUUID`, `iSysserial`, `iCaseasset`, `iMemSerials`) VALUES "
            . "(2, '$otherUuid', 'OTHER-SER', 'TAG-SHARED', '$memOther')"
        );
        // Host 3: a pending host with a pending MAC and a UUID.
        $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (3, 'pendhost', 1)");
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (3, '$pendMac', 1, 1)");
        // Host 4: a host in site B. Host 5: a host with a queued task.
        $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (4, 'sitebhost', 10), (5, 'taskhost', 10)");
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (4, '02:00:00:00:49:e4', 1), (5, '02:00:00:00:49:e5', 1)");
        $pdo->exec(
            "INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (1, 1), (1, 2), (1, 3), (2, 4), (1, 5)"
        );
        $pdo->exec(
            "INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES ('queued', 5, 1, 1)"
        );
        // An agent seat of host 1, and its enrollment row.
        $pdo->exec(
            "INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES (1, 'windows', '"
            . str_repeat('f', 64) . "')"
        );
        $pdo->exec(
            "INSERT INTO `agentEnrollment` (`aeHostID`, `aeFingerprint`, `aeCSR`, `aeState`) VALUES (1, '"
            . str_repeat('f', 64) . "', 'csr', 'approved')"
        );
    };

    /**
     * Drive one request and return the whole body.
     *
     * @param array $fields the request fields; a value is sent base64
     *                      encoded, except action
     * @param array $plain  the names that are not encoded
     *
     * @return string
     */
    $request = static function (array $fields, array $plain = ['action']) use ($ip) {
        $post = [];
        foreach ($fields as $name => $value) {
            $post[$name] = in_array($name, $plain, true) ? (string)$value : base64_encode((string)$value);
        }
        $GLOBALS['filter_input_fixture'] = [
            INPUT_POST => $post,
            INPUT_GET => [],
            INPUT_SERVER => ['REMOTE_ADDR' => $ip],
        ];
        // Request caches a test must clear between requests.
        \FOG\Base\FOGBase::$requestMacs = [];
        ob_start();
        try {
            (new \ReflectionClass(HostReplace::class))->newInstanceWithoutConstructor()->handle();
        } finally {
            $body = (string)ob_get_clean();
        }
        return $body;
    };
    $base = static function (string $user = 'replacer', ?string $password = null) use ($pass, $newMacs, $newUuid, $memNew) {
        return [
            'username' => $user,
            'password' => $password ?? $pass,
            'host' => 'replhost',
            'mac' => implode('|', $newMacs),
            'sysuuid' => $newUuid,
            'sysserial' => 'NEW-SER',
            'mbserial' => 'NEW-MB',
            'caseasset' => 'TAG-SHARED',
            'memserials' => $memNew,
        ];
    };
    $preview = static function (array $f) use ($request) {
        return $request(['action' => 'preview'] + $f);
    };
    /** The macs= value of a preview body. */
    $macsOf = static function (string $body): string {
        return preg_match('/^macs=(.*)$/m', $body, $m) ? $m[1] : '';
    };
    $count = static function (string $sql) use ($pdo): int {
        return (int)$pdo->query($sql)->fetchColumn();
    };
    // Every value as text, null kept: the driver returns integer columns as ints.
    $rows = static function (string $sql) use ($pdo): array {
        return array_map(
            static function (array $r): array {
                return array_map(static function ($v) {
                    return null === $v ? null : (string)$v;
                }, $r);
            },
            $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC)
        );
    };
    /** A checksum of what a refused request must leave alone. */
    $state = static function (array $skip = []) use ($pdo): string {
        $sum = '';
        foreach (['hosts', 'hostMAC', 'inventory', 'tasks', 'hostAgents', 'agentEnrollment', 'groupMembers', 'snapinAssoc'] as $table) {
            if (in_array($table, $skip, true)) {
                continue;
            }
            $sum .= $table . '=' . $pdo->query("CHECKSUM TABLE `$table`")->fetch(\PDO::FETCH_ASSOC)['Checksum'] . ';';
        }
        return $sum;
    };
    $audits = static function (string $where = '1=1') use ($rows): array {
        return $rows("SELECT * FROM `auditLog` WHERE `alType` = 'host.replace' AND $where");
    };

    // (m) A GET.
    $reset();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $s = $state();
    $body = $preview($base());
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $t->check('(m) a GET is refused: ' . $body, '#!no POST only' === $body && $s === $state());

    // Control: the happy preview.
    $reset();
    $body = $preview($base());
    $t->check('control: a preview answers #!ok: ' . $body, 0 === strpos($body, "#!ok\n"));
    $t->check(
        'control: the preview names the host, image, groups, MACs, model and firmware',
        1 === preg_match('/^host=replhost$/m', $body)
        && 1 === preg_match('/^image=lab-image \(id 10\)$/m', $body)
        && 1 === preg_match('/^groups=lab-a \(\+1 outside your sites\)$/m', $body)
        && $macsOf($body) === implode(',', $oldMacs)
        && 1 === preg_match('/^model=T580$/m', $body)
        && 1 === preg_match('/^firmware=present$/m', $body)
        && 1 === preg_match('/^deploy=1$/m', $body)
    );
    $t->check('control: a preview writes no audit row', 0 === $count('SELECT COUNT(*) FROM `auditLog` WHERE `alType` = \'host.replace\''));

    // (a) No credentials, a wrong password.
    $reset();
    $s = $state();
    $body = $preview(['action' => 'preview'] + array_diff_key($base(), ['username' => 1, 'password' => 1]));
    $t->check('(a) no credentials: #!il: ' . $body, '#!il' === $body && $s === $state());
    $body = $preview($base('replacer', 'wrong'));
    $t->check('(a) a wrong password: #!il, nothing changes', '#!il' === $body && $s === $state());
    $body = $preview($base('nobody'));
    $t->check('(a) an unknown user: #!il', '#!il' === $body && $s === $state());
    $GLOBALS['filter_input_fixture'] = [];
    $t->check(
        '(a) a wrong password counts toward the lockout',
        is_file($lockFile) && 2 === (json_decode((string)file_get_contents($lockFile), true)['attempts'] ?? 0)
    );

    // (b) The lockout.
    $reset();
    for ($i = 0; $i < 5; $i++) {
        $preview($base('replacer', 'wrong'));
    }
    $body = $preview($base());
    $t->check('(b) the 6th login, with the right password, is #!rl: ' . $body, '#!rl' === $body);
    $reset();
    file_put_contents($lockFile, json_encode(['attempts' => 5, 'timestamp' => time()]));
    $body = $preview($base());
    $t->check('(b) 5 bad logins written the checkcredentials.php way lock this endpoint: ' . $body, '#!rl' === $body);
    @unlink($lockFile);
    $body = $preview($base());
    $t->check('(b) after the lockout file goes, the login works', 0 === strpos($body, '#!ok'));

    // (c) No host.edit.
    $reset();
    $s = $state();
    $body = $preview($base('viewer'));
    $t->check(
        '(c) an account without host.edit is refused: ' . $body,
        '#!no That FOG account may not edit hosts.' === $body && $s === $state()
    );
    $a = $audits("`alOutcome` = 'denied'");
    $t->check(
        '(c) a denied audit row names the account',
        1 === count($a) && 'viewer' === $a[0]['alCreatedBy'] && 'ipxe' === $a[0]['alAuthSource']
    );

    // (d) Another site, a pending host and a missing host.
    $reset();
    $s = $state();
    $texts = [];
    foreach (['sitebhost', 'pendhost', 'nosuchhost', 'way-too-long-a-hostname', '', 'bad name'] as $name) {
        $f = $base();
        $f['host'] = $name;
        $texts[$name] = $preview($f);
    }
    $same = true;
    foreach (['sitebhost', 'pendhost', 'nosuchhost'] as $name) {
        $same = $same && ('#!no No host named ' . $name . ' in your sites.') === $texts[$name];
    }
    $t->check(
        '(d) site B, pending and missing hosts answer the same text: ' . json_encode($texts),
        $same && $s === $state()
    );
    $t->check(
        '(d) a name that is too long, empty or unsafe is refused the same way',
        0 === strpos($texts['way-too-long-a-hostname'], '#!no No host named')
        && 0 === strpos($texts[''], '#!no No host named')
        && 0 === strpos($texts['bad name'], '#!no No host named')
    );
    $t->check('(d) each refusal writes a denied audit row with subject 0', 6 === count($audits("`alOutcome` = 'denied' AND `alSubjectID` = 0")));

    // (e) An active task.
    $reset();
    $f = $base();
    $f['host'] = 'taskhost';
    $s = $state();
    $body = $preview($f);
    $t->check('(e) an active task refuses: ' . $body, '#!no taskhost has an active task. Cancel it first.' === $body && $s === $state());

    // (f) A MAC another host owns, and a pending one.
    foreach (['another host' => $otherMac, 'a pending row' => $pendMac] as $what => $mac) {
        $reset();
        $f = $base();
        $f['mac'] = $newMacs[0] . '|' . $mac;
        $s = $state();
        $body = $preview($f);
        $t->check(
            "(f) a MAC owned by $what is refused, naming the MAC and not the host: $body",
            '#!no MAC ' . $mac . ' belongs to another host.' === $body && $s === $state()
        );
    }
    // Two MACs, each the primary MAC of another host: a tie (#4506).
    $reset();
    $tieMac = '02:00:00:00:49:b2';
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (4, '$tieMac', 1)");
    $f = $base();
    $f['mac'] = $otherMac . '|' . $tieMac;
    $s = $state();
    $body = $preview($f);
    $t->check(
        "(f) MACs that tie between two other hosts are refused, naming one of them: $body",
        1 === preg_match("/^#!no MAC ($otherMac|$tieMac) belongs to another host\.$/", $body) && $s === $state()
    );
    $pdo->exec("DELETE FROM `hostMAC` WHERE `hmMAC` = '$tieMac'");
    $reset();
    $f = $base();
    $f['mac'] = $oldMacs[0] . '|' . $newMacs[0];
    $body = $preview($f);
    $t->check('(f) a MAC the host already holds is allowed: ' . $body, 0 === strpos($body, '#!ok'));
    $f['mac'] = '';
    $body = $preview($f);
    $t->check('(f) no MAC at all is refused: ' . $body, '#!no No usable MAC address on this computer.' === $body);

    // (g) Firmware.
    $reset();
    $f = $base();
    $f['sysuuid'] = $otherUuid;
    $s = $state();
    $body = $preview($f);
    $t->check(
        '(g) a UUID another host holds is refused: ' . $body,
        "#!no This computer's firmware matches another host." === $body && $s === $state()
    );
    $f = $base();
    $f['sysuuid'] = '';
    $f['sysserial'] = '';
    $f['mbserial'] = '';
    $f['memserials'] = '';
    $f['caseasset'] = 'TAG-SHARED';
    $body = $preview($f);
    $t->check('(g) a shared asset tag alone is allowed: ' . $body, 0 === strpos($body, '#!ok'));
    $f = $base();
    $f['memserials'] = "OTHERMEM-1\nOTHERMEM-2";
    $body = $preview($f);
    $t->check('(g) moved memory modules (the serial differs) are allowed: ' . $body, 0 === strpos($body, '#!ok'));
    $f['sysserial'] = 'OTHER-SER';
    $body = $preview($f);
    $t->check(
        '(g) the same memory with the same system serial is refused: ' . $body,
        "#!no This computer's firmware matches another host." === $body
    );
    // A serial that an earlier version stored HTML-escaped (#4546).
    foreach (['A&amp;B-9' => true, 'A&B-9' => true, 'A&amp;amp;B-9' => false] as $stored => $refused) {
        $pdo->exec('UPDATE `inventory` SET `iSysserial` = ' . $pdo->quote($stored) . " WHERE `iSysserial` = 'OTHER-SER'");
        $f = $base();
        $f['sysserial'] = 'A&B-9';
        // The shared tag would find the row without the serial.
        $f['caseasset'] = '';
        $body = $preview($f);
        $t->check(
            "(g) the serial A&B-9, stored as $stored on another host: " . $body,
            $refused
                ? "#!no This computer's firmware matches another host." === $body
                : 0 === strpos($body, '#!ok')
        );
        $pdo->exec("UPDATE `inventory` SET `iSysserial` = 'OTHER-SER' WHERE `iSysserial` = " . $pdo->quote($stored));
    }
    $f = $base();
    $f['sysuuid'] = '';
    $f['sysserial'] = '';
    $f['mbserial'] = '';
    $f['caseasset'] = '';
    $f['memserials'] = '';
    $body = $preview($f);
    $t->check('(g) no firmware at all reports firmware=none: ' . $body, 1 === preg_match('/^firmware=none$/m', $body));
    // FOG_HOST_IDENTIFY_SMBIOS is off in this database, and the check ran anyway.
    $t->check(
        '(g) the firmware guard ignores FOG_HOST_IDENTIFY_SMBIOS',
        'off' === (string)$pdo->query("SELECT `settingValue` FROM `globalSettings` WHERE `settingKey` = 'FOG_HOST_IDENTIFY_SMBIOS'")->fetchColumn()
    );

    // (i) A stale confirmation.
    $reset();
    $f = $base();
    $s = $state();
    $body = $request(['action' => 'commit', 'expectmacs' => '02:00:00:00:49:ff'] + $f);
    $t->check(
        '(i) a stale expectmacs is refused and nothing changes: ' . $body,
        '#!no replhost changed since you confirmed it. Start again.' === $body && $s === $state()
    );
    $body = $request(['action' => 'commit'] + $f);
    $t->check('(i) a missing expectmacs is refused too', 0 === strpos($body, '#!no replhost changed') && $s === $state());

    // (h) Success.
    $reset();
    $hostColumns = 'hostID, hostName, hostDesc, hostImage, hostUseAD, hostADDomain, hostADOU, hostProductKey, '
        . 'hostKernel, hostEnforce, hostSiteScopeID';
    $keptHost = $rows("SELECT $hostColumns FROM `hosts` WHERE `hostID` = 1");
    $keptAssoc = [
        $rows('SELECT `gmGroupID` FROM `groupMembers` WHERE `gmHostID` = 1 ORDER BY 1'),
        $rows('SELECT `saSnapinID` FROM `snapinAssoc` WHERE `saHostID` = 1 ORDER BY 1'),
    ];
    // #3089: a pulled host stays a pulled host, and the time of the old
    // machine's report goes with its hardware.
    $pdo->exec("UPDATE `hosts` SET `hostExportOrigin` = 'imported' WHERE `hostID` = 1");
    $pdo->exec("UPDATE `inventory` SET `iObservedAt` = '2020-01-02 03:04:05' WHERE `iHostID` = 1");
    $f = $base();
    $macs = $macsOf($preview($f));
    $pdo->exec('TRUNCATE TABLE `webhookEvents`');
    $body = $request(['action' => 'commit', 'expectmacs' => $macs] + $f);
    $t->check('(h) the commit answers #!ok and says without imaging: ' . $body, "#!ok\nDone, without imaging" === $body);
    // #3216: the raw UPDATE announces the three fields it changed.
    $evs = $rows('SELECT `wevWireName`, `wevPayload` FROM `webhookEvents`');
    $evData = 1 === count($evs) ? json_decode($evs[0]['wevPayload'], true)['data'] : [];
    $t->check(
        '(h) the replace sends one host.updated naming archID, hardwareModelID and hardwareModelManual: ' . json_encode($evs),
        1 === count($evs) && 'host.updated' === $evs[0]['wevWireName'] && 1 === $evData['hostID']
        && ['archID', 'hardwareModelID', 'hardwareModelManual'] === $evData['fields']
    );
    $t->check(
        '(h) the record keeps its id, name, description, image, AD and kernel settings',
        $keptHost === $rows("SELECT $hostColumns FROM `hosts` WHERE `hostID` = 1")
    );
    $t->check(
        '(h) the groups and snapins are unchanged',
        $keptAssoc === [
            $rows('SELECT `gmGroupID` FROM `groupMembers` WHERE `gmHostID` = 1 ORDER BY 1'),
            $rows('SELECT `saSnapinID` FROM `snapinAssoc` WHERE `saHostID` = 1 ORDER BY 1'),
        ]
    );
    $now = $rows('SELECT `hmMAC`, `hmPrimary`, `hmPending` FROM `hostMAC` WHERE `hmHostID` = 1 ORDER BY `hmMAC`');
    $t->check(
        '(h) the MACs are the new ones, the first is primary, none is pending: ' . json_encode($now),
        [
            ['hmMAC' => $newMacs[0], 'hmPrimary' => '1', 'hmPending' => '0'],
            ['hmMAC' => $newMacs[1], 'hmPrimary' => '0', 'hmPending' => '0'],
        ] === $now
    );
    $inv = $rows('SELECT * FROM `inventory` WHERE `iHostID` = 1')[0];
    $t->check(
        '(h) the inventory identity is the new machine',
        $newUuid === $inv['iSystemUUID'] && 'NEW-SER' === $inv['iSysserial'] && 'NEW-MB' === $inv['iMbserial']
        && 'TAG-SHARED' === $inv['iCaseasset']
        && SmbiosIdentity::memoryFingerprint($memNew) === $inv['iMemSerials']
    );
    $t->check(
        '(h) the other hardware fields are blank and the tags stay',
        '' === $inv['iCpuman'] && '' === $inv['iSysman'] && '' === $inv['iMem'] && '' === $inv['iHdmodel']
        && 'jdoe' === $inv['iPrimaryUser'] && 'tag-1' === $inv['iOtherTag']
    );
    $h = $rows('SELECT * FROM `hosts` WHERE `hostID` = 1')[0];
    $t->check('(h) the collection time of the old hardware is cleared', null === $inv['iObservedAt']);
    $t->check('(h) the record keeps its origin', 'imported' === $h['hostExportOrigin']);
    $t->check(
        '(h) the legacy client key, info key, auth failures and Secure Boot state are reset: ' . json_encode($h),
        '' === $h['hostPubKey'] && '' === $h['hostSecToken'] && '' === $h['hostSecTokenPrev']
        && null === $h['hostSecTime'] && '0' === $h['hostSecVouched']
        && null === $h['hostInfoKey'] && '0' === $h['hostInfoLock'] && '0' === $h['hostInfoLockTime']
        && null === $h['hostAuthFailSince'] && '' === $h['hostAuthFailCode'] && '0' === $h['hostAuthFailCount']
        && '' === $h['hostAuthFailIP']
        && null === $h['hostSbState'] && null === $h['hostSbStateTime'] && null === $h['hostSbEnrolled']
        && null === $h['hostSbEnrollCert'] && null === $h['hostSbEnrollVia']
    );
    $t->check('(h) the replaced hardware has no pending Secure Boot registration', null === $h['hostSbRegistrationPending']);
    $t->check(
        '(h) the architecture and hardware model are reset, hostReplacedTime is set',
        null === $h['hostArchID'] && null === $h['hostHardwareModelID'] && '0' === $h['hostHardwareModelManual']
        && null !== $h['hostReplacedTime'] && abs(strtotime($h['hostReplacedTime'] . ' UTC') - time()) < 120
    );
    $t->check(
        '(h) the agent seat is gone and its enrollment waits for an administrator',
        0 === $count('SELECT COUNT(*) FROM `hostAgents` WHERE `haHostID` = 1')
        && [['aeState' => 'pending', 'aeReason' => 'seat-removed']]
            === $rows('SELECT `aeState`, `aeReason` FROM `agentEnrollment`')
        && '' === $h['hostAgentFingerprint']
    );
    $header = $audits("`alOutcome` = 'allowed'");
    $changes = [];
    foreach ($rows('SELECT * FROM `auditChange`') as $c) {
        $changes[$c['acField']] = $c;
    }
    $t->check(
        '(h) one audit header, by the account, from ipxe, for the host: ' . json_encode($header),
        1 === count($header) && 'replacer' === $header[0]['alCreatedBy'] && 'ipxe' === $header[0]['alAuthSource']
        && '1' === $header[0]['alSubjectID'] && 'replhost' === $header[0]['alSubjectLabel']
    );
    $t->check(
        '(h) the change rows hold the old MACs, firmware, model and seat: ' . implode(',', array_keys($changes)),
        isset($changes['macs']) && implode(',', $oldMacs) === $changes['macs']['acOldValue']
        && implode(',', $newMacs) === $changes['macs']['acNewValue']
        && isset($changes['sysuuid']) && $oldUuid === $changes['sysuuid']['acOldValue']
        && isset($changes['sysserial']) && 'OLD-SER' === $changes['sysserial']['acOldValue']
        && isset($changes['hardwareModel']) && 'T580 (id 1, manual 1)' === $changes['hardwareModel']['acOldValue']
        && isset($changes['agentSeats']) && 0 === strpos($changes['agentSeats']['acOldValue'], 'windows:ffffffffffffffff')
    );
    $perField = [];
    foreach ($rows('SELECT `acField` FROM `auditChange`') as $c) {
        $perField[$c['acField']] = ($perField[$c['acField']] ?? 0) + 1;
    }
    $t->check(
        '(h) each field has one change row on the header: ' . json_encode($perField),
        [] === array_filter($perField, static function ($n) {
            return 1 !== $n;
        }) && isset($perField['sysuuid'], $perField['sysserial'], $perField['mbserial'])
    );
    $t->check(
        '(h) archID and the model show empty, as the audit stores an unredacted NULL',
        '' === ($changes['archID']['acNewValue'] ?? null) && '1' === ($changes['archID']['acOldValue'] ?? '')
        && '(manual 0)' === ($changes['hardwareModel']['acNewValue'] ?? '')
    );
    $t->check(
        '(h) the keys are named in the audit but never written into it',
        isset($changes['legacyClientKey'])
        && false === strpos(json_encode($rows('SELECT * FROM `auditChange`')), 'PUBKEY')
        && false === strpos(json_encode($rows('SELECT * FROM `auditChange`')), 'SECTOKEN')
    );
    $t->check(
        '(h) the firmware no longer finds the host by the old machine, and finds it by the new one',
        null === HostManager::resolveHostBySmbios(['sysuuid' => $oldUuid, 'sysserial' => 'OLD-SER', 'mbserial' => 'OLD-MB'])
        && 1 === HostManager::resolveHostBySmbios(['sysuuid' => $newUuid, 'sysserial' => 'NEW-SER', 'mbserial' => 'NEW-MB'])
    );

    // (j) The replay: the same machine asks again.
    $s = $state();
    $body = $request(['action' => 'commit', 'expectmacs' => $macs] + $f);
    $t->check(
        '(j) a replay answers #!ok and writes nothing: ' . $body,
        "#!ok\nThis computer is already replhost." === $body && $s === $state()
    );
    $t->check('(j) there is still one audit header', 1 === count($audits("`alOutcome` = 'allowed'")));

    // (k) doimage without the Deploy task type.
    $reset();
    $f = $base('nodeploy');
    $macs = $macsOf($preview($f));
    $t->check('(k) the preview says deploy=0 for an account without Deploy', 1 === preg_match('/^deploy=0$/m', $preview($f)));
    $body = $request(['action' => 'commit', 'expectmacs' => $macs, 'doimage' => '1'] + $f);
    $t->check(
        '(k) replaced, with no task: ' . $body,
        "#!ok\nDone, without imaging: that account may not deploy." === $body
        && 0 === $count('SELECT COUNT(*) FROM `tasks` WHERE `taskHostID` = 1')
        && 0 === $count("SELECT COUNT(*) FROM `hostMAC` WHERE `hmHostID` = 1 AND `hmMAC` = '{$oldMacs[0]}'")
    );

    // (l) doimage with it.
    $reset();
    $f = $base();
    $macs = $macsOf($preview($f));
    $body = $request(['action' => 'commit', 'expectmacs' => $macs, 'doimage' => '1'] + $f);
    $task = $rows('SELECT `taskCreateBy`, `taskStateID`, `taskTypeID`, `taskName`, `taskShutdown` FROM `tasks` WHERE `taskHostID` = 1');
    $t->check(
        '(l) replaced and a deploy task made by the account: ' . $body,
        "#!ok\nDone, with imaging" === $body
        && 1 === count($task) && 'replacer' === $task[0]['taskCreateBy'] && '1' === $task[0]['taskTypeID']
    );
    $t->check('(l) the task has no shutdown (#4609)', 0 === (int)($task[0]['taskShutdown'] ?? 1));
    $t->check(
        '(l) the task is named Replace Host Deploy - replhost, not AutoRegTask: ' . ($task[0]['taskName'] ?? ''),
        0 === strpos((string)($task[0]['taskName'] ?? ''), 'Replace Host Deploy - replhost ')
    );
    // (l2) The same commit again, with its deploy task still queued.
    $body = $request(['action' => 'commit', 'expectmacs' => $macs, 'doimage' => '1'] + $f);
    $t->check(
        '(l2) a replay after a deploy is #!ok, with one task and one header: ' . $body,
        "#!ok\nThis computer is already replhost." === $body
        && 1 === $count('SELECT COUNT(*) FROM `tasks` WHERE `taskHostID` = 1')
        && 1 === count($audits("`alOutcome` = 'allowed'"))
    );

    // (n) A credential in the query string is not read.
    $reset();
    $s = $state();
    $f = $base();
    $post = [];
    foreach (['action' => 'preview'] + $f as $name => $value) {
        $post[$name] = 'action' === $name ? $value : base64_encode((string)$value);
    }
    $GLOBALS['filter_input_fixture'] = [
        INPUT_POST => array_diff_key($post, ['username' => 1, 'password' => 1]),
        INPUT_GET => ['username' => $post['username'], 'password' => $post['password']],
        INPUT_SERVER => ['REMOTE_ADDR' => $ip],
    ];
    ob_start();
    (new \ReflectionClass(HostReplace::class))->newInstanceWithoutConstructor()->handle();
    $body = (string)ob_get_clean();
    $t->check('(n) credentials in the query string answer #!il, nothing changes: ' . $body, '#!il' === $body && $s === $state());

    // (w) #3216: only the fields whose value the replace changed are sent.
    // Nothing to change in archID, the model and the manual flag: no event.
    $reset();
    $pdo->exec('UPDATE `hosts` SET `hostArchID` = NULL, `hostHardwareModelID` = NULL, `hostHardwareModelManual` = 0 WHERE `hostID` = 1');
    $pdo->exec('TRUNCATE TABLE `webhookEvents`');
    $f = $base();
    $macs = $macsOf($preview($f));
    $body = $request(['action' => 'commit', 'expectmacs' => $macs] + $f);
    $t->check(
        '(w) a replace that changes none of archID, model and manual flag sends no host.updated: ' . $body,
        0 === $count('SELECT COUNT(*) FROM `webhookEvents`')
    );
    // Only the architecture is set: only archID is named.
    $reset();
    $pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = NULL, `hostHardwareModelManual` = 0 WHERE `hostID` = 1');
    $pdo->exec('TRUNCATE TABLE `webhookEvents`');
    $f = $base();
    $macs = $macsOf($preview($f));
    $request(['action' => 'commit', 'expectmacs' => $macs] + $f);
    $evs = $rows('SELECT `wevPayload` FROM `webhookEvents`');
    $evData = 1 === count($evs) ? json_decode($evs[0]['wevPayload'], true)['data'] : [];
    $t->check(
        '(w) a replace that changes only archID names only archID: ' . json_encode($evs),
        1 === count($evs) && ['archID'] === ($evData['fields'] ?? null)
    );

    // A failure under the transaction leaves the hardware as it was.
    $reset();
    $f = $base();
    $macs = $macsOf($preview($f));
    // The host UPDATE fails inside the transaction. The seats were removed
    // before it, and stay removed; nothing else may change.
    $pdo->exec(
        "CREATE TRIGGER `hr_fail` BEFORE UPDATE ON `hosts` FOR EACH ROW "
        . "BEGIN IF NEW.`hostReplacedTime` IS NOT NULL THEN "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused for the test'; END IF; END"
    );
    $s = $state(['hosts', 'hostAgents', 'agentEnrollment']);
    $body = $request(['action' => 'commit', 'expectmacs' => $macs] + $f);
    $pdo->exec('DROP TRIGGER `hr_fail`');
    $t->check(
        '(rollback) a failing write refuses: ' . $body,
        '#!no Replace failed; nothing was changed.' === $body
    );
    $t->check(
        '(rollback) the MACs and the inventory are as they were',
        $s === $state(['hosts', 'hostAgents', 'agentEnrollment'])
        && 0 === $count("SELECT COUNT(*) FROM `hostMAC` WHERE `hmMAC` = '{$newMacs[0]}'")
        && 1 === $count("SELECT COUNT(*) FROM `hosts` WHERE `hostID` = 1 AND `hostPubKey` = 'PUBKEY' AND `hostReplacedTime` IS NULL")
    );
    $t->check(
        '(rollback) the failure is in the audit trail as failed, with its header',
        1 === count($audits("`alOutcome` = 'failed'"))
        && 0 === $count('SELECT COUNT(*) FROM `auditChange` WHERE `acField` = \'macs\'')
    );

    $t->finish();
}
