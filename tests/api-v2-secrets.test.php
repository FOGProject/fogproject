<?php
/**
 * The v2 routes that answer a secret, and the agent sign-up routes, through
 * the REAL router on a REAL database (ADR 0050).
 *
 * WHAT IS PINNED:
 *
 *  - Parity. Each v2 operation and its v1 route get the same request from the
 *    same caller, and must give the same outcome and the same change of the
 *    stored rows: with no permission, with each permission alone, with a site
 *    boundary and a hidden object, with a plugin that hides an object, with a
 *    scoped token, with a webhook of another owner, over plain HTTP and from a
 *    network the role does not allow. An id in a body is a 422 on v2 and a 404
 *    on v1, because v1 has it in the path.
 *  - The audit rows are the ones v1 writes.
 *  - A secret is in one answer. The whole database, the log and every later
 *    read are searched for its text.
 *  - An Idempotency-Key on such a request gives the same secret again, to the
 *    same caller only, and the stored answer is encrypted.
 *  - The lists: no secret column, the rules of every v2 list, the site
 *    boundary and the total.
 *
 * FOG_TEST_SERIAL: holds a server-wide GET_LOCK
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/api-v2-secrets.test.php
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

require_once __DIR__ . '/lib/api-route-cgi.php';
require_once __DIR__ . '/lib/openapi-contract-fixture.php';
require_once __DIR__ . '/lib/openapi-contract-runner.php';
require_once __DIR__ . '/lib/api-v2-fixture.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    define('FOG_PKI_DIR', (string)getenv('CFW_PKI'));
    define('FOG_BASE_DIR', (string)getenv('CFW_BASE'));
    if (getenv('CFW_MEMORY')) {
        ini_set('memory_limit', (string)getenv('CFW_MEMORY'));
    }
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api v2 secrets: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the v2 secret routes were not tested');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

FogTestHarness::boot('api-v2-secrets');
$t = new FogChecks();
// The directories a child reads: a webhook key, and a base with no network
// file.
$work = sys_get_temp_dir() . '/fog-cfw-v2-secrets-' . bin2hex(random_bytes(8));
mkdir($work . '/pki/secrets', 0700, true);
mkdir($work . '/base', 0700, true);
file_put_contents($work . '/pki/secrets/webhook.key', str_repeat('ab', 32));
register_shutdown_function(static function () use ($work) {
    cfwRemove($work);
});

$db = cfxBuild();
$pdo = wsafePdo($db);
$one = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchColumn();
};
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_RATE_LIMIT_PER_MINUTE'");
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '100000' WHERE `settingKey` = 'FOG_API_AUTH_FAIL_LIMIT'");

/** One request on a version. The Bearer token of user 1 unless $env says. */
$call = static function ($version, $method, $path, $body = null, array $env = []) use ($db, $work) {
    $r = wsafeRequest(
        __FILE__,
        $db,
        $method,
        // The agent routes of v1 have no prefix.
        ('v1' === $version && 0 === strpos($path, '/agent/') ? '/fog' : '/fog/api/' . $version) . $path,
        null === $body ? '' : json_encode($body),
        $env + ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'CFW_PKI' => $work . '/pki', 'CFW_BASE' => $work . '/base'],
        false
    );
    $r['json'] = json_decode($r['body'], true);
    $r['code'] = (string)($r['json']['code'] ?? '');

    return $r;
};
$v2 = static function ($method, $path, $body = null, array $env = []) use ($call) {
    return $call('v2', $method, $path, $body, $env);
};
/** The rows of a page by id. A list that did not answer has none. */
$byId = static function ($r) {
    return array_column((array)($r['json']['data'] ?? []), null, 'id');
};
$refused = static function ($label, $r, $status, $code, $field = null) use ($t) {
    $t->check(
        "$label: $status $code, got " . $r['status'] . ' ' . $r['body'],
        $status === $r['status'] && $code === $r['code']
        && (null === $field || $field === ($r['json']['errors'][0]['field'] ?? ''))
    );
};
$perms = static function ($list) {
    return ['SNAP_PERMS' => $list];
};

// ---- the rows. User 1 is in site 901 with host 1 and host 912; host 2 is in
// no site of theirs.
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (901, 'v2 site')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (901, 1)');
$pdo->exec('DELETE FROM `siteHostMembers`');
$group = (int)$one('SELECT MIN(`ngID`) FROM `nfsGroups`');
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (912, 'own-b')");
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (901, 1), (901, 912)');
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (2, '00:11:22:33:55:02', '0'), (912, '00:11:22:33:55:12', '1')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES (950, 'im', 'im', 1, 1, 1, '1'), (951, 'off', 'off', 1, 1, 1, '0')");
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`) VALUES (8, 'Multi-Cast', 'x', 'fog')");
$pdo->exec(
    'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msClients`, `msInterface`, `msState`, `msNFSGroupID`) '
    . "VALUES (920, 'theirs', 51000, 950, 2, 'lo', 1, $group), (921, 'ours', 51002, 950, 2, 'lo', 1, $group)"
);
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskMulticastSessionID`) VALUES '
    . "(9030, 'e', 2, 8, 1, 920), (9031, 'f', 1, 8, 1, 921)");
$pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msaID`, `msID`, `tID`) VALUES (9060, 920, 9030), (9061, 921, 9031)');
/** Puts back the rows the operations change. */
$reset = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `webhookEndpoints`');
    $pdo->exec("INSERT INTO `webhookEndpoints` (`wepID`, `wepOwnerID`, `wepName`, `wepURL`, `wepEvents`, `wepSecretHash`, `wepSecretEnc`) VALUES"
        . " (801, 1, 'mine', 'https://192.0.2.50/a', '[]', 'canary-whash', 'canary-wenc'), (802, 2, 'other', 'https://192.0.2.50/b', '[]', 'canary-whash', 'canary-wenc')");
    $pdo->exec('DELETE FROM `agentEnrollment`');
    $macs = json_encode(['macs' => ['00:11:22:33:55:02', '00:11:22:33:55:12']]);
    $insert = $pdo->prepare('INSERT INTO `agentEnrollment` (`aeID`, `aeHostID`, `aeFingerprint`, `aeCSR`, `aeCert`, `aeIdentity`, `aeHostname`, `aeOS`, `aeReason`, `aeState`, `aeCreated`, `aeUpdated`) '
        . "VALUES (?, ?, ?, 'canary-csr', 'canary-cert', ?, ?, 'linux', ?, ?, '2026-12-01 10:00:00', '2026-12-01 10:00:00')");
    foreach (
        [
            [701, 1, '{"serial":"s1"}', 'own', 'approval_required', 'pending'], [702, 2, '{}', 'theirs', 'approval_required', 'pending'],
            // 703 has no host, and a MAC of host 912. 707 has one of host 2 too.
            [703, null, '{"macs":["00:11:22:33:55:12"]}', 'nobody', 'unknown_host', 'pending'], [704, 1, '{}', 'done', 'approval_required', 'denied'],
            [705, 1, $macs, 'clash', \FOG\Agent\Enrollment::REASON_CONFLICT, 'pending'],
            [707, null, $macs, 'both', \FOG\Agent\Enrollment::REASON_CONFLICT, 'pending'],
        ] as list($id, $host, $identity, $name, $reason, $state)
    ) {
        $insert->execute([$id, $host, 'fp-' . $id, $identity, $name, $reason, $state]);
    }
    $pdo->exec('DELETE FROM `agentEnrollToken`');
    $pdo->exec("INSERT INTO `agentEnrollToken` (`atID`, `atName`, `atHash`, `atUses`, `atExpires`, `atCreatedBy`, `atCreated`) VALUES"
        . " (601, 'once', 'canary-h1', 1, '2099-01-01 00:00:00', 'fog', '2026-12-01 10:00:00'),"
        . " (602, 'many', 'canary-h2', -1, '2099-01-01 00:00:00', 'fog', '2026-12-01 10:00:00'),"
        . " (603, 'used', 'canary-h3', 0, '2099-01-01 00:00:00', 'fog', '2026-12-01 10:00:00'),"
        . " (604, 'late', 'canary-h4', 5, '2026-12-02 00:00:00', 'fog', '2026-12-01 10:00:00')");
    $pdo->exec('DELETE FROM `hostAgents`');
    $pdo->exec("INSERT INTO `hostAgents` (`haHostID`, `haOS`, `haFingerprint`) VALUES (1, 'linux', 'fpa'), (1, '', 'fpb'), (2, 'linux', 'fpc')");
    $pdo->exec('DELETE FROM `bootPins`');
    $pdo->exec("INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpCreatedBy`, `bpExpires`, `bpRevoked`) VALUES"
        . " (501, 'canary-p1', 'session', 921, 1, '2099-01-01 00:00:00', 0), (502, 'canary-p2', 'session', 920, 1, '2099-01-01 00:00:00', 0),"
        . " (503, 'canary-p3', 'image', 950, 1, '2099-01-01 00:00:00', 0), (504, 'canary-p4', 'image', 950, 1, '2099-01-01 00:00:00', 1)");
};
$future = gmdate('Y-m-d H:i:s', time() + 7200);
$url = ['url' => 'https://192.0.2.50/hook'];

/**
 * Each operation: v1 and v2 [method, path, body], the permissions it needs,
 * the token scope it needs too, the table it writes, and the same two requests
 * on an object the site or a plugin hides.
 */
$pairs = [
    'webhook create' => [
        ['POST', '/webhook', $url], ['POST', '/webhooks', $url], ['webhook.create'], null, 'webhookEndpoints', [],
    ],
    'webhook rotate' => [
        ['POST', '/webhook/801/rotate', null], ['POST', '/webhooks/801/actions/rotate-secret', null], ['webhook.edit'], null, 'webhookEndpoints',
        ['of another owner' => [[], ['POST', '/webhook/802/rotate', null], ['POST', '/webhooks/802/actions/rotate-secret', null]]],
    ],
    'image PIN' => [
        ['POST', '/image/950/pin', null], ['POST', '/boot-pins', ['imageId' => 950]], ['task.task', 'tasktype.1'], null, 'bootPins',
        [
            'a plugin hides' => [['SNAP_HIDE' => 'image:950'], ['POST', '/image/950/pin', null], ['POST', '/boot-pins', ['imageId' => 950]]],
            'that is off' => [[], ['POST', '/image/951/pin', null], ['POST', '/boot-pins', ['imageId' => 951]]],
        ],
    ],
    'session PIN' => [
        ['POST', '/multicastsession/921/pin', null], ['POST', '/boot-pins', ['multicastSessionId' => 921]], ['task.task', 'tasktype.8'], null, 'bootPins',
        [
            'on another site' => [[], ['POST', '/multicastsession/920/pin', null], ['POST', '/boot-pins', ['multicastSessionId' => 920]]],
            'a plugin hides' => [['SNAP_HIDE' => 'multicastsession:921'], ['POST', '/multicastsession/921/pin', null], ['POST', '/boot-pins', ['multicastSessionId' => 921]]],
        ],
    ],
    'PIN revoke' => [
        ['DELETE', '/bootpin/501', null], ['DELETE', '/boot-pins/501', null], ['task.task'], null, 'bootPins',
        [
            'of a session a plugin hides' => [['SNAP_HIDE' => 'multicastsession:920'], ['DELETE', '/bootpin/502', null], ['DELETE', '/boot-pins/502', null]],
            'of an image a plugin hides' => [['SNAP_HIDE' => 'image:950'], ['DELETE', '/bootpin/503', null], ['DELETE', '/boot-pins/503', null]],
            'that does not exist' => [[], ['DELETE', '/bootpin/999', null], ['DELETE', '/boot-pins/999', null]],
        ],
    ],
    'token list' => [
        ['GET', '/agent/tokens', null], ['GET', '/agent-tokens', null], ['host.view'], null, 'agentEnrollToken', [],
    ],
    'token mint' => [
        ['POST', '/agent/token', ['name' => 'n', 'expires' => $future]],
        ['POST', '/agent-tokens', ['name' => 'n', 'expiresTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200)]],
        ['host.create'], 'agent.enroll', 'agentEnrollToken', [],
    ],
    'token revoke' => [
        ['DELETE', '/agent/token/601', null], ['DELETE', '/agent-tokens/601', null], ['host.delete'], 'agent.revoke', 'agentEnrollToken',
        ['that does not exist' => [[], ['DELETE', '/agent/token/999', null], ['DELETE', '/agent-tokens/999', null]]],
    ],
    'enrollment list' => [
        ['GET', '/agent/enrollments', null], ['GET', '/agent-enrollments', null], ['host.view'], null, 'agentEnrollment', [],
    ],
    // No host, so an approval that passes every gate is a 409. A signed one
    // needs the helper of a real server.
    'enrollment approve' => [
        ['POST', '/agent/enrollment/703/approve', null], ['POST', '/agent-enrollments/703/actions/approve', null], ['host.edit'], 'agent.approve', 'agentEnrollment',
        [
            'on another site' => [[], ['POST', '/agent/enrollment/702/approve', null], ['POST', '/agent-enrollments/702/actions/approve', null]],
            'with no host and a MAC of another site' => [[], ['POST', '/agent/enrollment/707/approve', null], ['POST', '/agent-enrollments/707/actions/approve', null]],
            'on a host a plugin hides' => [['SNAP_HIDE' => 'host:1'], ['POST', '/agent/enrollment/701/approve', null], ['POST', '/agent-enrollments/701/actions/approve', null]],
        ],
    ],
    'enrollment deny' => [
        ['POST', '/agent/enrollment/701/deny', null], ['POST', '/agent-enrollments/701/actions/deny', null], ['host.edit'], 'agent.approve', 'agentEnrollment',
        [
            'on another site' => [[], ['POST', '/agent/enrollment/702/deny', null], ['POST', '/agent-enrollments/702/actions/deny', null]],
            'with no host and a MAC of another site' => [[], ['POST', '/agent/enrollment/707/deny', null], ['POST', '/agent-enrollments/707/actions/deny', null]],
            'on a host a plugin hides' => [['SNAP_HIDE' => 'host:1'], ['POST', '/agent/enrollment/701/deny', null], ['POST', '/agent-enrollments/701/actions/deny', null]],
            'that is decided' => [[], ['POST', '/agent/enrollment/704/deny', null], ['POST', '/agent-enrollments/704/actions/deny', null]],
            'that does not exist' => [[], ['POST', '/agent/enrollment/999/deny', null], ['POST', '/agent-enrollments/999/actions/deny', null]],
        ],
    ],
    'seat removal' => [
        ['POST', '/host/1/seat/remove', ['os' => 'linux']], ['POST', '/hosts/1/actions/remove-agent-seat', ['os' => 'linux']], ['host.edit'], 'agent.revoke', 'hostAgents',
        [
            'on another site' => [[], ['POST', '/host/2/seat/remove', ['os' => 'linux']], ['POST', '/hosts/2/actions/remove-agent-seat', ['os' => 'linux']]],
            'on a host a plugin hides' => [['SNAP_HIDE' => 'host:1'], ['POST', '/host/1/seat/remove', ['os' => 'linux']], ['POST', '/hosts/1/actions/remove-agent-seat', ['os' => 'linux']]],
        ],
    ],
];
/** What a request did: its outcome, and how many rows it left of each state. */
$did = static function ($version, array $request, array $env, $table) use ($call, $reset, $pdo) {
    $reset();
    $read = static function () use ($pdo, $table) {
        $drop = [
            'webhookEndpoints' => ['wepID', 'wepSecretHash', 'wepSecretEnc', 'wepPrevSecretExpires', 'wepCreatedTime', 'wepApiVersion'],
            'bootPins' => ['bpID', 'bpHash', 'bpCreatedTime', 'bpExpires', 'bpSecret'],
            'agentEnrollToken' => ['atID', 'atHash', 'atExpires', 'atCreated'],
            'agentEnrollment' => ['aeDecided', 'aeUpdated'],
        ][$table] ?? ['haID'];

        return array_map(static function (array $row) use ($drop) {
            // Random per decision. Only 32 hex characters read as equal.
            if (1 === preg_match('/^[a-f0-9]{32}$/D', (string)($row['aeDecisionVersion'] ?? ''))) {
                $row['aeDecisionVersion'] = '32 hex';
            }

            return array_diff_key($row, array_flip($drop));
        }, $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC));
    };
    $before = $read();
    list($method, $path, $body) = $request;
    $r = $call($version, $method, $path, $body, $env);
    $after = $read();
    // A route with no prefix says 403 where the versioned ones say 404.
    $status = 'auth.out_of_scope' === $r['code'] ? 404 : $r['status'];
    // The id is in the path on v1 and in the body on v2.
    $reference = 'v2' === $version && '/boot-pins' === $path && 422 === $status
        && in_array($r['json']['errors'][0]['field'] ?? '', ['imageId', 'multicastSessionId'], true);

    return [
        'did' => [
            $status < 300 ? 'ok' : ($reference ? 404 : $status),
            403 === $status ? $r['code'] . ' ' . ($r['headers']['www-authenticate'] ?? '') : '',
            $before === $after ? 'no change' : $after,
        ],
        'r' => $r,
    ];
};
$same = static function ($label, array $one, array $two, array $env, $table) use ($did, $t) {
    $a = $did('v1', $one, $env, $table);
    $b = $did('v2', $two, $env, $table);
    $t->check(
        "$label is the same on both: v1 " . $a['r']['status'] . ', v2 ' . $b['r']['status']
        . ($a['did'] === $b['did'] ? '' : ' ' . substr($a['r']['body'], 0, 200) . ' / ' . substr($b['r']['body'], 0, 300)),
        $a['did'] === $b['did']
    );

    return $b['did'];
};
$universe = [
    'webhook.view', 'webhook.create', 'webhook.edit', 'webhook.delete', 'host.view', 'host.create', 'host.edit', 'host.delete',
    'task.view', 'task.task', 'tasktype.1', 'tasktype.8', 'image.view', 'image.edit', 'bootpin.reveal',
    'agent.enroll', 'agent.approve', 'agent.revoke',
];
$token = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
$serial = 0;
foreach ($pairs as $name => list($one1, $two, $need, $scope, $table, $hidden)) {
    $full = $perms(implode(',', $need));
    $expected = 'enrollment approve' === $name ? 409 : 'ok';
    $t->check("$name: a caller with only " . implode(', ', $need) . ' passes', $expected === $same("$name with its permissions", $one1, $two, $full, $table)[0]);
    $admin = $same("$name as an administrator", $one1, $two, [], $table);
    $t->check("$name: an administrator passes", $expected === $admin[0]);
    if ('enrollment deny' === $name) {
        $versions = array_column((array)$admin[2], 'aeDecisionVersion', 'aeID');
        $t->check('a denial writes a version of 32 hex characters, on its row only: ' . json_encode($versions), '32 hex' === ($versions[701] ?? null) && '' === ($versions[704] ?? null));
    }
    $got = $same("$name with no permission", $one1, $two, $perms('about.view'), $table);
    $t->check("$name: no permission is a 403 and writes nothing", 403 === $got[0] && 'no change' === $got[2]);
    foreach ($universe as $alone) {
        $got = $same("$name with $alone alone", $one1, $two, $perms($alone), $table);
        $t->check("$name: $alone alone is enough only when it is all it needs", ($expected === $got[0]) === ([$alone] === $need));
    }
    foreach ($hidden as $what => list($env, $one2, $two2)) {
        $got = $same("$name $what", $one2, $two2, $env + $full, $table);
        $t->check("$name $what is refused and writes nothing: " . json_encode($got[0]), in_array($got[0], [404, 409], true) && 'no change' === $got[2]);
    }
    $scopes = [
        'the permissions alone' => [$need, null === $scope],
        'the permissions and the scope' => [array_merge($need, array_filter([$scope])), true],
        '*' => [['*'], null === $scope],
        'nothing that fits' => [['snapin.view'], false],
    ];
    foreach ($scopes as $what => list($list, $passes)) {
        $plain = 'fog_v2_secret_scope_' . (++$serial);
        $token->execute(['s' . $serial, hash('sha256', $plain), json_encode($list)]);
        $got = $same("$name by a token with $what", $one1, $two, ['HTTP_AUTHORIZATION' => 'Bearer ' . $plain], $table);
        $t->check("$name: a token with $what " . ($passes ? 'passes' : 'is refused'), ($expected === $got[0]) === $passes);
    }
    // The routes with no prefix take a credential over plain HTTP. v2 does not.
    $got = 0 === strpos($one1[1], '/agent/')
        ? $did('v2', $two, ['HTTPS' => ''], $table)['did']
        : $same("$name over plain HTTP", $one1, $two, ['HTTPS' => ''], $table);
    $t->check("$name: plain HTTP is a 403", 403 === $got[0] && 'no change' === $got[2]);
    $pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '203.0.113.0/24' WHERE `rName` = 'CFX Administrator'");
    $got = $same("$name from another network", $one1, $two, [], $table);
    $t->check("$name: another network is a 403", 403 === $got[0]);
    $pdo->exec("UPDATE `roles` SET `rAllowedNetworks` = '' WHERE `rName` = 'CFX Administrator'");
}

// ---- the audit rows are the ones v1 writes.
$audit = static function ($version, array $request) use ($call, $reset, $pdo) {
    $reset();
    $last = (int)$pdo->query('SELECT MAX(`alID`) FROM `auditLog`')->fetchColumn();
    $call($version, ...$request);
    $rows = $pdo->query("SELECT `alType`, `alSubjectType`, `alPermission`, `alOutcome`, `alText` FROM `auditLog` WHERE `alID` > $last ORDER BY `alID`")->fetchAll(\PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        // The gate row names the class of the route. v1 has none here.
        if ('access.api' === $row['alType']) {
            $row['alSubjectType'] = '';
        }
        $row['alText'] = preg_replace('/\d+/', 'N', (string)$row['alText']);
        $out[] = implode('|', $row);
    }

    return $out;
};
foreach ($pairs as $name => list($one1, $two)) {
    $a = $audit('v1', $one1);
    $b = $audit('v2', $two);
    $t->check("$name writes the audit rows of v1: " . json_encode([$a, $b]), $a === $b && ('GET' === $two[0] || count($a) > 0));
}

// ---- a secret is in one answer, and nowhere else.
$holds = static function ($plain) use ($pdo) {
    $found = [];
    $whole = '/(?<![0-9a-z])' . preg_quote($plain, '/') . '(?![0-9a-z])/i';
    foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $table) {
        foreach ($pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC) as $cells) {
            foreach ($cells as $column => $cell) {
                if (null !== $cell && 1 === preg_match($whole, (string)$cell)) {
                    $found["$table.$column"] = true;
                }
            }
        }
    }

    return array_keys($found);
};
$reset();
$rfc = gmdate('Y-m-d\TH:i:s\Z', time() + 86400);
$secrets = [
    'secret' => ['POST', '/webhooks', $url + ['name' => 'hook'], 201, 'webhookEndpoints', '/^[0-9a-f]{64}$/', ['/webhooks', '/webhooks/%d']],
    'secret of a rotation' => ['POST', '/webhooks/801/actions/rotate-secret', null, 200, 'webhookEndpoints', '/^[0-9a-f]{64}$/', ['/webhooks', '/webhooks/%d']],
    'pin' => ['POST', '/boot-pins', ['imageId' => 950, 'minutes' => 30, 'unattended' => true], 201, 'bootPins', '/^[0-9]{4,}$/', []],
    'token' => ['POST', '/agent-tokens', ['name' => 'site', 'expiresTime' => $rfc], 201, 'agentEnrollToken', '/^[0-9a-f]{48}$/', ['/agent-tokens']],
];
$made = [];
$token = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`, `atClientID`) VALUES (?, ?, ?, 1, ?, ?)');
$token->execute([1, 'scoped', hash('sha256', 'fog_v2_scoped'), '["*","agent.enroll"]', null]);
$token->execute([2, 'two', hash('sha256', 'fog_v2_two'), null, null]);
foreach ($secrets as $label => list($method, $path, $body, $status, $table, $form)) {
    $key = strtok($label, ' ');
    $state = json_encode($pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC));
    // No key file: the answer could not be sealed, so nothing runs.
    $keyed = ['HTTP_IDEMPOTENCY_KEY' => 'v2-secret-key'];
    $refused("$path with a blank key", $v2($method, $path, $body, ['HTTP_IDEMPOTENCY_KEY' => ' ']), 400, 'idempotency.key_invalid');
    $refused("$path with a key and no key file", $v2($method, $path, $body, $keyed + ['CFW_PKI' => $work . '/base']), 503, 'server.unavailable');
    $t->check(
        "$path wrote nothing for the two",
        $state === json_encode($pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC))
        && 0 === (int)$one('SELECT COUNT(*) FROM `apiIdempotencyKeys`')
    );
    // The same request with the same key is one run, and the same secret.
    $rows = (int)$one("SELECT COUNT(*) FROM `$table`");
    $first = $v2($method, $path, $body, $keyed);
    $again = $v2($method, $path, $body, $keyed);
    $plain = (string)($first['json'][$key] ?? '');
    $t->check("$path with a key answers $status: " . $first['status'] . ' ' . $first['code'], $status === $first['status'] && 1 === preg_match($form, $plain));
    $t->check(
        "$path again is the same answer: " . $again['status'] . ' ' . $again['code'],
        $status === $again['status'] && $first['body'] === $again['body']
        && !isset($first['headers']['idempotent-replayed']) && 'true' === ($again['headers']['idempotent-replayed'] ?? '')
        && 'no-store' === ($again['headers']['cache-control'] ?? '')
        && ($first['headers']['location'] ?? '') === ($again['headers']['location'] ?? '')
    );
    $t->check("$path ran once", $rows + (int)(201 === $status) === (int)$one("SELECT COUNT(*) FROM `$table`"));
    $stored = (string)$one('SELECT `ikBody` FROM `apiIdempotencyKeys`');
    $t->check("$path stores the answer encrypted", 1 === preg_match('/^[0-9a-f]{32}\|[0-9a-f]+$/', $stored) && [] === $holds($plain));
    // Another caller has the key and the request, and not the secret.
    $r = $v2($method, $path, $body, $keyed + ['HTTP_AUTHORIZATION' => 'Bearer fog_v2_scoped']);
    $refused("$path for a token of that user with other scopes", $r, 422, 'idempotency.key_reused');
    $refused("$path with another body", $v2($method, $path, ['x' => 1] + (array)$body, $keyed), 422, 'idempotency.key_reused');
    $r = $v2($method, $path, $body, $keyed + ['HTTP_AUTHORIZATION' => 'Bearer fog_v2_two']);
    $t->check("$path for another user never holds the secret: " . $r['status'], '' !== $plain && false === strpos($r['body'], $plain) && !isset($r['headers']['idempotent-replayed']));
    file_put_contents($work . '/pki/secrets/webhook.key', str_repeat('cd', 32));
    $r = $v2($method, $path, $body, $keyed);
    file_put_contents($work . '/pki/secrets/webhook.key', str_repeat('ab', 32));
    $refused("$path after the key file changed", $r, 503, 'server.unavailable');
    $pdo->exec('DELETE FROM `apiIdempotencyKeys`');
    $reset();
}
foreach ($secrets as $label => list($method, $path, $body, $status, $table, $form, $reads)) {
    $key = strtok($label, ' ');
    $r = $v2($method, $path, $body);
    $made[$label] = $r;
    $plain = (string)($r['json'][$key] ?? '');
    $t->check("$path answers $status and the $key: " . $r['status'] . ' ' . preg_replace('/"' . $key . '":"[^"]+"/', '"' . $key . '":"..."', $r['body']), $status === $r['status'] && 1 === preg_match($form, $plain));
    $t->check("$path is not stored by a cache", 'no-store' === ($r['headers']['cache-control'] ?? ''));
    $t->check("$path has no ETag", !isset($r['headers']['etag']));
    $id = (int)($r['json']['id'] ?? 0);
    $location = '/webhooks' === $path ? "/fog/api/v2/webhooks/$id" : '';
    $t->check("$path has " . ('' === $location ? 'no' : 'a') . ' Location', $location === ($r['headers']['location'] ?? ''));
    if ('' === $plain) {
        continue;
    }
    $t->check("the $label is not in the database: " . implode(', ', $holds($plain)), [] === $holds($plain));
    $t->check("the $label is not in the log", false === strpos($r['log'], $plain));
    foreach ($reads as $read) {
        $g = $v2('GET', sprintf($read, $id));
        $t->check("GET $read does not hold the $label", 200 === $g['status'] && false === strpos($g['body'], $plain) && !in_array($key, array_keys((array)$g['json']), true));
    }
    // A refusal that names the object does not hold it.
    $r = $v2($method, $path, ['nope' => $plain] + (array)$body);
    $t->check("a problem does not repeat a value sent to $path", 422 === $r['status'] && false === strpos($r['body'], $plain) && [] === $holds($plain));
}
// Two OAuth clients of one user share the row of a key, and no secret.
// A client runs as an API-only user, so user 2 is one here.
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 1 WHERE `uId` = 2');
foreach ([971, 972] as $client) {
    $pdo->exec("INSERT INTO `oauthClients` (`ocID`, `ocClientID`, `ocSecretHash`, `ocUserID`, `ocName`, `ocScopes`) VALUES ($client, 'c$client', 'x', 2, 'c$client', '[\"*\"]')");
    $token->execute([2, 'c' . $client, hash('sha256', 'fog_v2_c' . $client), '["task.*","tasktype.*"]', $client]);
    $token->execute([2, 'd' . $client, hash('sha256', 'fog_v2_d' . $client), '["task.*","tasktype.*"]', $client]);
}
$as = static function ($name) use ($v2) {
    return $v2('POST', '/boot-pins', ['imageId' => 950], ['HTTP_IDEMPOTENCY_KEY' => 'v2-clients', 'HTTP_AUTHORIZATION' => 'Bearer fog_v2_' . $name]);
};
$first = $as('c971');
$t->check('a client gets a PIN: ' . $first['status'] . ' ' . $first['code'], 201 === $first['status']);
$t->check('a new token of that client gets the same one', $first['body'] === $as('d971')['body']);
$refused('another client of the same user does not', $as('c972'), 422, 'idempotency.key_reused');
$pdo->exec('DELETE FROM `apiIdempotencyKeys`');
$pdo->exec('UPDATE `users` SET `uAPIOnly` = 0 WHERE `uId` = 2');

// Webhook 802 still has it, and 801 keeps it as the old secret.
$where = $holds('canary-wenc');
sort($where);
$t->check('the scan can find a value: ' . implode(', ', $where), ['webhookEndpoints.wepPrevSecretEnc', 'webhookEndpoints.wepSecretEnc'] === $where);

// ---- a webhook.
$hook = (array)$made['secret']['json'];
$t->check('a webhook made here gets v2 bodies', 'v2' === ($hook['apiVersion'] ?? null) && 'v2' === $one('SELECT `wepApiVersion` FROM `webhookEndpoints` WHERE `wepID` = ' . (int)($hook['id'] ?? 0)));
$get = $v2('GET', '/webhooks/' . (int)($hook['id'] ?? 0));
$t->check('the answer is the webhook and its secret', array_diff_key($hook, ['secret' => 1]) === $get['json']);
$t->check('no events is every event', [] === ($hook['events'] ?? null));
$r = $v2('POST', '/webhooks', $url + ['apiVersion' => 'v1']);
$t->check('apiVersion v1 is taken', 201 === $r['status'] && 'v1' === ($r['json']['apiVersion'] ?? null));
foreach (
    [
        [['name' => 'x'], 'validation.required', 'url'], [['url' => 'http://127.0.0.1/x'], 'validation.invalid', 'url'],
        [$url + ['apiVersion' => 'v3'], 'validation.invalid', 'apiVersion'], [$url + ['secret' => 'x'], 'validation.unknown_field', 'secret'],
        [$url + ['ownerId' => 2], 'validation.invalid', 'ownerId'], [$url + ['paused' => true], 'validation.unknown_field', 'paused'],
    ] as list($body, $code, $field)
) {
    $refused('a webhook with ' . json_encode($body), $v2('POST', '/webhooks', $body), 422, $code, $field);
}
$r = $v2('POST', '/webhooks/801/actions/rotate-secret');
$t->check('a rotation keeps the old secret for a day', null !== ($r['json']['prevSecretExpires'] ?? null) && !isset($r['json']['prevSecretEnc']));
// A stored secret is not sent again to a caller who lost the webhook since.
$key = ['HTTP_IDEMPOTENCY_KEY' => 'v2-lost-802'];
$first = $v2('POST', '/webhooks/802/actions/rotate-secret', null, $key);
$again = $v2('POST', '/webhooks/802/actions/rotate-secret', null, $key);
$t->check('a rotation is replayed while the caller sees the webhook', 200 === $first['status'] && $first['body'] === $again['body']);
$refused('and not after that', $v2('POST', '/webhooks/802/actions/rotate-secret', null, $key + $perms('webhook.edit')), 404, 'webhook.not_found');
$pdo->exec('DELETE FROM `apiIdempotencyKeys`');
// It takes no field, so each one is unknown (ADR 0050).
$rotate = '/webhooks/801/actions/rotate-secret';
$stored = $one('SELECT `wepSecretEnc` FROM `webhookEndpoints` WHERE `wepID` = 801');
$refused('a rotation with a field', $v2('POST', $rotate, ['secret' => 'mine']), 422, 'validation.unknown_field', 'secret');
$refused('a rotation with a list', $v2('POST', $rotate, [1]), 400, 'request.body_not_object');
// The lock name of a row, as ETag::_lockName() makes it.
$lock = static function ($table, $id) use ($db) {
    return 'fog_etag_' . md5("$db.$table.$id");
};
// Another connection has the lock of the webhook.
$pdo->query("SELECT GET_LOCK('{$lock('webhookEndpoints', 801)}', 5)")->fetchAll();
$r = $v2('POST', $rotate);
$refused('a rotation beside another one', $r, 503, 'server.busy');
$t->check('it says when to try again', '1' === ($r['headers']['retry-after'] ?? ''));
// The lock of a hidden webhook is held too. A wait for it would be a 503.
$pdo->query("SELECT GET_LOCK('{$lock('webhookEndpoints', 802)}', 5)")->fetchAll();
$hidden = $v2('POST', '/webhooks/802/actions/rotate-secret', null, $perms('webhook.edit'));
$gone = $v2('POST', '/webhooks/999/actions/rotate-secret', null, $perms('webhook.edit'));
$t->check('a hidden busy webhook reads as a missing one: ' . $hidden['status'] . ' ' . $hidden['body'], 404 === $hidden['status'] && $hidden['body'] === $gone['body']);
$pdo->query("SELECT GET_LOCK('{$lock('bootPins', 502)}', 5)")->fetchAll();
$pdo->exec("REPLACE INTO `inventory` (`iID`, `iHostID`, `iPrimaryUser`) VALUES (802, 2, 'canary-inv')");
$pdo->query("SELECT GET_LOCK('{$lock('inventory', 802)}', 5)")->fetchAll();
foreach (
    [
        ['DELETE', '/webhooks/', 802, null, $perms('webhook.view,webhook.edit,webhook.delete')],
        ['PATCH', '/webhooks/', 802, ['name' => 'x'], $perms('webhook.view,webhook.edit')],
        ['PUT', '/webhooks/', 802, ['name' => 'x', 'url' => 'https://192.0.2.50/x'], $perms('webhook.view,webhook.edit')],
        ['DELETE', '/boot-pins/', 502, null, ['SNAP_HIDE' => 'multicastsession:920'] + $perms('task.task')],
        // A row of the host of another site.
        ['DELETE', '/inventories/', 802, null, ['HTTP_IF_MATCH' => '"x"'] + $perms('host.view,host.edit,host.delete')],
        ['PATCH', '/inventories/', 802, new \stdClass(), $perms('host.view,host.edit')],
    ] as list($verb, $path, $id, $given, $env)
) {
    $hidden = $v2($verb, $path . $id, $given, $env);
    $gone = $v2($verb, $path . '999', $given, $env);
    $t->check("$verb $path$id, hidden and busy, reads as a missing one: " . $hidden['status'] . ' ' . $hidden['body'], 404 === $hidden['status'] && $hidden['body'] === $gone['body']);
}
$r = $v2('DELETE', '/webhooks/801');
$refused('a delete beside a rotation', $r, 503, 'server.busy');
$pdo->query("SELECT RELEASE_LOCK('{$lock('bootPins', 502)}')")->fetchAll();
$pdo->query("SELECT RELEASE_LOCK('{$lock('inventory', 802)}')")->fetchAll();
$pdo->query("SELECT RELEASE_LOCK('{$lock('webhookEndpoints', 802)}')")->fetchAll();
$t->check('no refusal changed the secret', $stored === $one('SELECT `wepSecretEnc` FROM `webhookEndpoints` WHERE `wepID` = 801'));
$pdo->query("SELECT RELEASE_LOCK('{$lock('webhookEndpoints', 801)}')")->fetchAll();
$r = $v2('POST', $rotate, new \stdClass(), ['HTTP_IF_MATCH' => '"any"']);
$t->check('an empty object and an If-Match rotate: ' . $r['status'], 200 === $r['status']);
$t->check('the secret of the answer is the stored one', hash('sha256', (string)($r['json']['secret'] ?? '')) === $one('SELECT `wepSecretHash` FROM `webhookEndpoints` WHERE `wepID` = 801'));
$t->check('and no lock is left', '1' === (string)$one("SELECT IS_FREE_LOCK('{$lock('webhookEndpoints', 801)}')"));

// ---- a boot PIN.
$pin = (array)$made['pin']['json'];
$t->check('a PIN answers three members', ['expiresTime', 'id', 'pin'] === (static function (array $keys) {
    sort($keys);

    return $keys;
})(array_keys($pin)));
$t->check('and its end with a zone: ' . json_encode($pin['expiresTime'] ?? null), 1 === preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string)($pin['expiresTime'] ?? '')) && abs(strtotime((string)$pin['expiresTime']) - time() - 1800) < 120);
$t->check('unattended is stored', '1' === (string)$one('SELECT `bpUnattended` FROM `bootPins` WHERE `bpID` = ' . (int)($pin['id'] ?? 0)));
$rows = (int)$one('SELECT COUNT(*) FROM `bootPins`');
foreach (
    [
        [[], 'validation.required', 'imageId'], [['imageId' => 950, 'multicastSessionId' => 921], 'validation.invalid', 'multicastSessionId'],
        [['multicastSessionId' => 921, 'unattended' => true], 'validation.invalid', 'unattended'],
        [['multicastSessionId' => 921, 'unattended' => false], 'validation.invalid', 'unattended'],
        [['imageId' => 950, 'unattended' => 1], 'validation.invalid', 'unattended'], [['imageId' => 950, 'minutes' => 0], 'validation.invalid', 'minutes'],
        [['imageId' => 950, 'minutes' => null], 'validation.invalid', 'minutes'], [['imageId' => 950, 'minutes' => '30'], 'validation.invalid', 'minutes'],
        [['imageId' => '950'], 'validation.invalid', 'imageId'], [['imageId' => 0], 'validation.invalid', 'imageId'],
        [['imageId' => 99999], 'validation.invalid', 'imageId'], [['multicastSessionId' => 99999], 'validation.invalid', 'multicastSessionId'],
        [['imageId' => 950, 'imageID' => 950], 'validation.unknown_field', 'imageID'],
    ] as list($body, $code, $field)
) {
    $refused('a PIN with ' . json_encode($body), $v2('POST', '/boot-pins', $body ?: new \stdClass()), 422, $code, $field);
}
$refused('a PIN for an image that is off', $v2('POST', '/boot-pins', ['imageId' => 951]), 409, 'request.conflict');
// A hidden image and a missing one read the same.
$hide = $v2('POST', '/boot-pins', ['imageId' => 950], ['SNAP_HIDE' => 'image:950'] + $perms('task.task,tasktype.1'));
$none = $v2('POST', '/boot-pins', ['imageId' => 959], $perms('task.task,tasktype.1'));
$t->check('a hidden image reads as a missing one', 422 === $hide['status'] && str_replace('959', '950', $none['body']) === $hide['body']);
$t->check('no refusal made a PIN', $rows === (int)$one('SELECT COUNT(*) FROM `bootPins`'));
$t->check('a revoke is 204', 204 === $v2('DELETE', '/boot-pins/503')['status'] && '1' === (string)$one('SELECT `bpRevoked` FROM `bootPins` WHERE `bpID` = 503'));
$t->check('and again', 204 === $v2('DELETE', '/boot-pins/503')['status']);
$refused('a missing PIN', $v2('DELETE', '/boot-pins/999'), 404, 'boot_pin.not_found');
foreach ([502, 999] as $pin) {
    $refused(
        "a tag does not tell a hidden PIN from a missing one: $pin",
        $v2('DELETE', '/boot-pins/' . $pin, null, ['HTTP_IF_MATCH' => '"x"', 'SNAP_HIDE' => 'multicastsession:920'] + $perms('task.task')),
        404,
        'boot_pin.not_found'
    );
}
foreach (['an administrator' => [], 'a caller who may ask for one' => $perms('task.task')] as $who => $env) {
    foreach (['/boot-pins' => 'POST', '/boot-pins/501' => 'DELETE'] as $path => $verb) {
        $r = $v2('GET', $path, null, $env);
        $refused("GET $path by $who", $r, 405, 'request.method_not_allowed');
        $t->check('Allow names the verb', $verb === ($r['headers']['allow'] ?? ''));
    }
}
$refused('GET /boot-pins with no permission', $v2('GET', '/boot-pins', null, $perms('about.view')), 403, 'auth.forbidden');
$refused('GET /agent-tokens/601', $v2('GET', '/agent-tokens/601', null, $perms('host.view')), 405, 'request.method_not_allowed');
$refused('no route reveals a PIN', $v2('POST', '/boot-pins/501/actions/reveal'), 404, 'route.not_found');

// ---- the enrollment tokens.
$minted = (array)$made['token']['json'];
$t->check('a token answers the object and the token', ['name' => 'site', 'uses' => 1, 'expiresTime' => $rfc, 'state' => 'active'] == array_intersect_key($minted, ['name' => 1, 'uses' => 1, 'expiresTime' => 1, 'state' => 1]));
$r = $v2('GET', '/agent-tokens');
$list = $byId($r);
$t->check('the list holds it without the token', array_diff_key($minted, ['token' => 1]) === ($list[$minted['id'] ?? 0] ?? null));
$t->check('the fields are the fixed ones', ['created', 'createdBy', 'expiresTime', 'id', 'name', 'state', 'uses'] === (static function (array $keys) {
    sort($keys);

    return $keys;
})(array_keys($list[601] ?? [])));
$t->check('no hash is in the list', false === strpos($r['body'], 'canary') && false === strpos($r['body'], 'hash'));
$t->check('unlimited is null', array_key_exists('uses', $list[602] ?? []) && null === $list[602]['uses']);
$t->check('the states: ' . json_encode(array_column($list, 'state', 'id')), ['active', 'active', 'spent', 'expired'] === array_slice(array_column($list, 'state'), 0, 4));
$v1rows = array_column((array)$call('v1', 'GET', '/agent/tokens')['json']['data'], 'state', 'id');
$t->check('as v1 says them', $v1rows === array_column($list, 'state', 'id'));
$r = $v2('POST', '/agent-tokens', ['name' => 'all', 'uses' => null, 'expiresTime' => '2099-06-01T12:00:00+02:00']);
$t->check('null uses is unlimited: ' . $r['status'], 201 === $r['status'] && null === $r['json']['uses'] && '-1' === (string)$one('SELECT `atUses` FROM `agentEnrollToken` WHERE `atID` = ' . (int)$r['json']['id']));
$t->check('a time with an offset is kept', '2099-06-01T10:00:00Z' === ($r['json']['expiresTime'] ?? ''));
// The time zone of PHP is no part of the end (#3410). tests/api-v2-agent-token-end-db.test.php
// has the check of the sign-up.
$zoneMinted = [];
foreach (['America/Chicago', 'Asia/Tokyo'] as $zone) {
    $ini = $work . '/ini-' . basename($zone);
    mkdir($ini, 0700);
    file_put_contents("$ini/zone.ini", "date.timezone=$zone\n");
    $inZone = ['PHP_INI_SCAN_DIR' => ':' . $ini];
    $in = static function ($seconds) {
        return gmdate('Y-m-d\TH:i:s\Z', time() + $seconds);
    };
    $refused("$zone: an end one hour ago", $v2('POST', '/agent-tokens', ['name' => 'x', 'expiresTime' => $in(-3600)], $inZone), 422, 'validation.invalid', 'expiresTime');
    $soon = $in(3600);
    $r = $v2('POST', '/agent-tokens', ['name' => 'soon', 'expiresTime' => $soon], $inZone);
    $id = (int)($r['json']['id'] ?? 0);
    $zoneMinted[] = $id;
    $t->check("$zone: an end in one hour is taken and answered: " . $r['status'] . ' ' . ($r['json']['expiresTime'] ?? ''), 201 === $r['status'] && $soon === $r['json']['expiresTime'] && 'active' === $r['json']['state']);
    $t->check("$zone: and stored in the storage zone", str_replace(['T', 'Z'], [' ', ''], $soon) === (string)$one("SELECT `atExpires` FROM `agentEnrollToken` WHERE `atID` = $id"));
    foreach (['active' => 3600, 'expired' => -3600] as $want => $seconds) {
        $pdo->exec("UPDATE `agentEnrollToken` SET `atExpires` = '" . gmdate('Y-m-d H:i:s', time() + $seconds) . "' WHERE `atID` = $id");
        $got = $byId($v2('GET', '/agent-tokens', null, $inZone))[$id]['state'] ?? null;
        $t->check("$zone: the list calls it $want, got $got", $want === $got);
        $got = array_column((array)$call('v1', 'GET', '/agent/tokens', null, $inZone)['json']['data'], 'state', 'id')[$id] ?? null;
        $t->check("$zone: so does v1, got $got", $want === $got);
    }
}
$t->check('each zone made its token', 2 === count(array_filter($zoneMinted)));
$rows = (int)$one('SELECT COUNT(*) FROM `agentEnrollToken`');
foreach (
    [
        [['expiresTime' => $rfc], 'validation.required', 'name'], [['name' => 'x'], 'validation.required', 'expiresTime'],
        [['name' => 'x', 'expiresTime' => $rfc, 'uses' => -1], 'validation.invalid', 'uses'],
        [['name' => 'x', 'expiresTime' => $rfc, 'uses' => 0], 'validation.invalid', 'uses'],
        [['name' => 'x', 'expiresTime' => $rfc, 'uses' => '2'], 'validation.invalid', 'uses'],
        [['name' => 'x', 'expiresTime' => '2099-06-01 12:00:00'], 'validation.invalid', 'expiresTime'],
        [['name' => 'x', 'expiresTime' => '2020-06-01T12:00:00Z'], 'validation.invalid', 'expiresTime'],
        [['name' => 'x', 'expires' => $rfc, 'expiresTime' => $rfc], 'validation.unknown_field', 'expires'],
        [['name' => str_repeat('x', 192), 'expiresTime' => $rfc], 'validation.invalid', 'name'],
        [['name' => 'x', 'expiresTime' => $rfc, 'hash' => 'x'], 'validation.unknown_field', 'hash'],
        [['name' => 'x', 'expiresTime' => $rfc, 'state' => 'active'], 'validation.invalid', 'state'],
    ] as list($body, $code, $field)
) {
    $refused('a token with ' . json_encode($body), $v2('POST', '/agent-tokens', $body), 422, $code, $field);
}
$t->check('no refusal made a token', $rows === (int)$one('SELECT COUNT(*) FROM `agentEnrollToken`'));
$refused('a missing token', $v2('DELETE', '/agent-tokens/999'), 404, 'agent_token.not_found');
// No operation gives the tag of these two, so no If-Match can be checked. `*`
// matched every object, and the delete went through.
// A missing one is a 404 before the tag is read (#3769).
foreach (['/agent-tokens/601' => null, '/boot-pins/501' => null, '/agent-tokens/999' => 'agent_token.not_found'] as $path => $missing) {
    // A blank one is a space: proc_open() drops an empty value.
    foreach (['"stale"', '*', ' '] as $tag) {
        $r = $v2('DELETE', $path, null, ['HTTP_IF_MATCH' => $tag]);
        $refused("$path with the If-Match '$tag'", $r, $missing ? 404 : 422, $missing ?: 'request.if_match_refused');
        $t->check("$path does not answer a tag for '$tag'", !isset($r['headers']['etag']));
    }
}
$t->check('it deleted nothing', '1' === (string)$one('SELECT COUNT(*) FROM `agentEnrollToken` WHERE `atID` = 601') && '0' === (string)$one('SELECT `bpRevoked` FROM `bootPins` WHERE `bpID` = 501'));

// ---- the lists follow the rules of every v2 list.
$reset();
$ids = static function ($r) {
    return array_column((array)($r['json']['data'] ?? []), 'id');
};
$r = $v2('GET', '/agent-tokens?limit=3&sort=-name');
$t->check('a sort and a limit: ' . json_encode($ids($r)), [603, 601, 602] === $ids($r) && 4 === ($r['json']['page']['total'] ?? 0));
$next = $v2('GET', '/agent-tokens' . strstr((string)($r['json']['links']['next'] ?? ''), '?'));
$t->check('the next page', [604] === $ids($next));
$t->check('a filter', [602] === $ids($v2('GET', '/agent-tokens?filter[name]=many')));
$t->check('a filter on a time', [604] === $ids($v2('GET', '/agent-tokens?filter[expiresTime][lt]=2098-01-01T00:00:00Z')));
$t->check('fields', [['id' => 601, 'name' => 'once']] === ($v2('GET', '/agent-tokens?fields=name&filter[id]=601')['json']['data'] ?? null));
foreach (
    [
        '/agent-tokens?filter[hash]=canary-h1' => 'filter', '/agent-tokens?filter[hash][like]=c*' => 'filter', '/agent-tokens?sort=hash' => 'sort',
        '/agent-tokens?fields=hash' => 'fields', '/agent-tokens?filter[uses]=1' => 'filter', '/agent-tokens?filter[state]=active' => 'filter',
        '/agent-enrollments?filter[csr][like]=*' => 'filter', '/agent-enrollments?filter[cert]=x' => 'filter', '/agent-enrollments?sort=csr' => 'sort',
        '/agent-enrollments?fields=cert' => 'fields', '/agent-enrollments?sort=decidedBy' => 'sort',
        '/agent-enrollments?filter[conflictHosts]=2' => 'filter', '/agent-enrollments?filter[identity][like]=*' => 'filter',
    ] as $path => $parameter
) {
    $refused($path, $v2('GET', $path), 422, 'validation.unknown_field', $parameter);
}
$refused('an unknown parameter', $v2('GET', '/agent-enrollments?start=1'), 422, 'validation.unknown_field', 'start');
$refused('another state', $v2('GET', '/agent-enrollments?filter[state]=issued'), 422, 'validation.invalid', 'filter');
$r = $v2('GET', '/agent-enrollments?filter[state]=denied');
$t->check('the denied view gives the denied rows only: ' . json_encode($ids($r)), [704] === $ids($r) && 1 === ($r['json']['page']['total'] ?? 0));

// ---- the pending enrollments.
$r = $v2('GET', '/agent-enrollments');
$t->check('an administrator sees every pending one: ' . json_encode($ids($r)), [701, 702, 703, 705, 707] === $ids($r) && 5 === ($r['json']['page']['total'] ?? 0));
$t->check('no request bytes and no certificate', false === strpos($r['body'], 'canary') && false === strpos($r['body'], '"csr"') && false === strpos($r['body'], '"cert"'));
$rows = $byId($r);
$t->check('the fields are the ones of v1 and the decision', ['agentVersion', 'arch', 'conflictHosts', 'created', 'decided', 'decisionVersion', 'fingerprint', 'hostId', 'hostname', 'id', 'identity', 'os', 'reason', 'remoteIp', 'state', 'updated'] === (static function (array $keys) {
    sort($keys);

    return $keys;
})(array_keys($rows[701] ?? [])));
$t->check('a pending one has no decision version', array_key_exists('decisionVersion', $rows[701] ?? []) && [null] === array_values(array_unique(array_column($rows, 'decisionVersion'))));
$t->check('the identity is an object', ['serial' => 's1'] === ($rows[701]['identity'] ?? null) && false !== strpos($r['body'], '"identity":{}'));
$t->check('no host is null', array_key_exists('hostId', $rows[703] ?? []) && null === $rows[703]['hostId']);
$t->check('a conflict names its hosts', [2, 912] === array_column($rows[705]['conflictHosts'] ?? [], 'id') && 'own-b' === $rows[705]['conflictHosts'][1]['name'] && [] === $rows[701]['conflictHosts']);
$bound = $perms('host.view');
$r = $v2('GET', '/agent-enrollments', null, $bound);
$t->check('a site caller does not see or count another site\'s: ' . json_encode($ids($r)), [701, 703, 705] === $ids($r) && 3 === ($r['json']['page']['total'] ?? 0));
$rows = $byId($r);
$v1 = $ids($call('v1', 'GET', '/agent/enrollments', null, $bound));
sort($v1);
$t->check('v1 shows the same ones: ' . json_encode($v1), [701, 703, 705] === $v1);
// Large rows, as many as one page may hold.
$pdo->exec("INSERT INTO `agentEnrollment` (`aeID`, `aeHostID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeReason`, `aeState`) "
    . "WITH RECURSIVE `n` AS (SELECT 1 AS `i` UNION ALL SELECT `i` + 1 FROM `n` WHERE `i` < 995) "
    . "SELECT 100000 + `i`, 1, CONCAT('big-', `i`), REPEAT('c', 60000), JSON_OBJECT('macs', JSON_ARRAY('00:11:22:33:55:12'), 'x', REPEAT('y', 60000)), "
    . $pdo->quote(\FOG\Agent\Enrollment::REASON_CONFLICT) . ", 'pending' FROM `n`");
// The default limit of PHP and of FOG_MEMORY_LIMIT (#4560).
$limit = ['CFW_MEMORY' => '128M'];
$json = static function ($body) {
    return json_encode(json_decode($body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
};
$big = $v2('GET', '/agent-enrollments?limit=1000', null, $limit + $bound);
$found = $byId($big);
// The answer is made in blocks, and is the text that one json_encode() writes.
$t->check('the page is the JSON of the whole list', ['data', 'page', 'links'] === array_keys((array)$big['json']) && $big['body'] === $json($big['body']));
$t->check('its counts', ['limit' => 1000, 'returned' => 998, 'total' => 998, 'nextCursor' => null, 'prevCursor' => null] === ($big['json']['page'] ?? null));
// The second block fails: an error, and not half a list.
$late = $v2('GET', '/agent-enrollments?limit=1000', null, [
    'SNAP_RACE_MATCH' => '/`aeIdentity` FROM `agentEnrollment` WHERE `aeID` IN/', 'SNAP_RACE_SKIP' => '1',
    'SNAP_RACE_SQL' => "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'this read fails'",
] + $limit + $bound);
$t->check(
    'a read that fails late: ' . $late['status'] . ' ' . substr($late['body'], 0, 200),
    500 === $late['status'] && 'server.database' === $late['code'] && false === strpos($late['body'], '"data"')
    && false === strpos($late['body'], 'this read fails')
);
$names = $v2('GET', '/agent-enrollments?limit=1000&fields=hostname', null, $limit + $bound);
$t->check('a page of names only: ' . $names['status'], 200 === $names['status'] && 998 === count($ids($names)) && ['id', 'hostname'] === array_keys($names['json']['data'][500] ?? []) && $names['body'] === $json($names['body']));
$t->check('a page of large rows: ' . $big['status'] . ', ' . strlen($big['body']) . ' bytes ' . substr($big['log'], -300), 200 === $big['status'] && 998 === count($found) && strlen($big['body']) < 40000000);
$t->check('the last large identity is cut, and the small one is whole', ['macs' => ['00:11:22:33:55:12']] === ($found[100995]['identity'] ?? null) && ['serial' => 's1'] === ($found[701]['identity'] ?? null));
// Many small arrays: the room for full identities ends in a later block, and
// the first block does not get it again for the next one.
$many = ['macs' => ['00:11:22:33:55:12'], 'x' => array_fill(0, 240, [1])];
$pdo->prepare('UPDATE `agentEnrollment` SET `aeIdentity` = ? WHERE `aeID` > 100000')->execute([json_encode($many)]);
$found = $byId($v2('GET', '/agent-enrollments?limit=1000', null, $limit + $bound));
$full = array_keys(array_column($found, 'identity', 'id'), $many, true);
$t->check(
    'the limit of full identities is one for the whole page, got ' . count($full) . ' of ' . count($found),
    998 === count($found) && count($full) > 200 && count($full) < 400 && range(100001, 100000 + count($full)) === $full
);
$pdo->exec('DELETE FROM `agentEnrollment` WHERE `aeID` > 100000');
$t->check('nor the hosts of a conflict', [912] === array_column($rows[705]['conflictHosts'] ?? [], 'id'));
$t->check('a filter does not find it', [] === $ids($v2('GET', '/agent-enrollments?filter[hostId]=2', null, $bound)));
$r = $v2('GET', '/agent-enrollments?limit=2', null, $bound);
$t->check('a page is full of rows the caller may see', [701, 703] === $ids($r) && [705] === $ids($v2('GET', '/agent-enrollments' . strstr((string)($r['json']['links']['next'] ?? ''), '?'), null, $bound)));
$r = $v2('GET', '/agent-enrollments', null, ['SNAP_HIDE' => 'host:912'] + $bound);
$t->check('a plugin boundary too', [] === ($byId($r)[705]['conflictHosts'] ?? null));

// ---- an action with no documented body, on a row it could change.
// tests/openapi-contract-v2.test.php sends the same to every such operation.
$state = json_encode($pdo->query('SELECT * FROM `agentEnrollment` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC));
$refused('a denial with a field', $v2('POST', '/agent-enrollments/701/actions/deny', ['reason' => 'x']), 422, 'validation.unknown_field', 'reason');
$refused('a denial with a list', $v2('POST', '/agent-enrollments/701/actions/deny', [1]), 400, 'request.body_not_object');
// PHP gives php://input no bytes of a form, so it looks like no body.
$form = wsafeRequest(
    __FILE__,
    $db,
    'POST',
    '/fog/api/v2/agent-enrollments/701/actions/deny',
    "--walk\r\nContent-Disposition: form-data; name=\"reason\"\r\n\r\nx\r\n--walk--\r\n",
    ['CONTENT_TYPE' => 'multipart/form-data; boundary=walk', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER, 'CFW_PKI' => $work . '/pki', 'CFW_BASE' => $work . '/base'],
    false
);
$form['code'] = (string)(json_decode($form['body'], true)['code'] ?? '');
$refused('a denial with a form', $form, 400, 'request.body_not_object');
$t->check('no refusal decided it', $state === json_encode($pdo->query('SELECT * FROM `agentEnrollment` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC)));

// ---- the decisions. They answer no secret, so they take the key.
$keyed = ['HTTP_IDEMPOTENCY_KEY' => 'v2-deny'];
$r = $v2('POST', '/agent-enrollments/701/actions/deny', null, $keyed);
$t->check('a denial answers the row: ' . $r['status'] . ' ' . $r['body'], 200 === $r['status'] && ['id' => 701, 'hostId' => 1, 'state' => 'denied'] === $r['json']);
$again = $v2('POST', '/agent-enrollments/701/actions/deny', null, $keyed);
$t->check('the key replays it', $r['body'] === $again['body'] && 'true' === ($again['headers']['idempotent-replayed'] ?? ''));
$refused('a second denial', $v2('POST', '/agent-enrollments/701/actions/deny'), 409, 'request.conflict');
$refused('an approval with no host', $v2('POST', '/agent-enrollments/703/actions/approve'), 409, 'request.conflict');
// A signer of this test in place of the installed one, which needs root: the
// first `sudo` of this PATH writes the certificate and runs nothing.
mkdir($work . '/bin', 0700);
mkdir($work . '/base/nodecert-staging', 0700);
file_put_contents($work . '/bin/sudo', "#!/bin/sh\nprintf canary-leaf > '$work/base/nodecert-staging/'\"\$4\".pem\n");
chmod($work . '/bin/sudo', 0700);
$r = $v2('POST', '/agent-enrollments/705/actions/approve', null, ['PATH' => $work . '/bin:' . getenv('PATH'), 'HTTP_IDEMPOTENCY_KEY' => 'v2-approve']);
$t->check('an approval answers the row: ' . $r['status'] . ' ' . $r['body'], 200 === $r['status'] && ['id' => 705, 'hostId' => 1, 'state' => 'issued'] === $r['json']);
$t->check('it signed', 'canary-leaf' === (string)$one('SELECT TRIM(`aeCert`) FROM `agentEnrollment` WHERE `aeID` = 705'));
$t->check('and the agent has its seat', 'fp-705' === (string)$one("SELECT `haFingerprint` FROM `hostAgents` WHERE `haHostID` = 1 AND `haOS` = 'linux'"));
$t->check('no store of a retry has the certificate', 0 === (int)$one("SELECT COUNT(*) FROM `apiIdempotencyKeys` WHERE `ikBody` LIKE '%canary-leaf%'"));
// The host of a request whose MACs tie (#4510). Host 2 is on another site.
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:66:01', '0'), (2, '00:11:22:33:66:02', '0'), (912, '00:11:22:33:66:12', '0')");
$pdo->prepare('INSERT INTO `agentEnrollment` (`aeID`, `aeFingerprint`, `aeCSR`, `aeIdentity`, `aeHostname`, `aeOS`, `aeReason`, `aeState`) '
    . "VALUES (706, 'fp-706', 'canary-csr', ?, 'tied', 'linux', ?, 'pending')")
    ->execute([json_encode(['macs' => ['00:11:22:33:66:01', '00:11:22:33:66:02', '00:11:22:33:66:12']]), \FOG\Agent\Enrollment::REASON_CONFLICT]);
$signer = ['PATH' => $work . '/bin:' . getenv('PATH')];
$select = static function ($body, array $env = []) use ($v2, $perms, $signer) {
    return $v2('POST', '/agent-enrollments/706/actions/approve', $body, $env + $signer + $perms('host.edit'));
};
$refused('a tie with a host of another site', $select(['hostId' => 912]), 404, 'agent_enrollment.not_found');
$pdo->exec("DELETE FROM `hostMAC` WHERE `hmMAC` = '00:11:22:33:66:02'");
$refused('an approval with the v1 name of the field', $select(['hostID' => 912]), 422, 'validation.unknown_field', 'hostID');
$refused('a host that is a text', $select(['hostId' => '912']), 422, 'validation.invalid', 'hostId');
$refused('a list as the body', $select([912]), 400, 'request.body_not_object');
$refused('an empty object selects no host', $select(new \stdClass()), 409, 'request.conflict');
$refused('no body selects no host', $select(null), 409, 'request.conflict');
$hidden = $select(['hostId' => 1], ['SNAP_HIDE_OBJECT' => 'host:1']);
$outside = $select(['hostId' => 4711]);
$refused('a tied host that a plugin hides', $hidden, 409, 'request.conflict');
unset($hidden['json']['instance'], $outside['json']['instance']);
$t->check('reads as one outside the tie', $hidden['json'] === $outside['json']);
$t->check('no refusal bound it', 'pending' === $one('SELECT `aeState` FROM `agentEnrollment` WHERE `aeID` = 706 AND `aeHostID` IS NULL'));
$r = $select(['hostId' => 912]);
$t->check('a tied host is approved: ' . $r['status'] . ' ' . $r['body'], 200 === $r['status'] && ['id' => 706, 'hostId' => 912, 'state' => 'issued'] === $r['json']);
$t->check('and the agent has the seat of it', 1 === $pdo->exec("DELETE FROM `hostAgents` WHERE `haHostID` = 912 AND `haFingerprint` = 'fp-706'"));
$hidden = $v2('POST', '/agent-enrollments/702/actions/deny', null, $perms('host.edit'));
$gone = $v2('POST', '/agent-enrollments/999/actions/deny', null, $perms('host.edit'));
$refused('a hidden enrollment', $hidden, 404, 'agent_enrollment.not_found');
$t->check('reads as a missing one', $hidden['body'] === $gone['body']);
$refused('another action', $v2('POST', '/agent-enrollments/702/actions/issue'), 404, 'route.not_found');

// ---- a seat.
foreach (
    [
        [[], 'validation.required'], [['os' => 1], 'validation.invalid'], [['os' => null], 'validation.invalid'], [['os' => 'plan9'], 'validation.invalid'],
    ] as list($body, $code)
) {
    $refused('a seat with ' . json_encode($body), $v2('POST', '/hosts/1/actions/remove-agent-seat', $body ?: new \stdClass()), 422, $code, 'os');
}
$refused('a seat with another field', $v2('POST', '/hosts/1/actions/remove-agent-seat', ['os' => 'linux', 'x' => 1]), 422, 'validation.unknown_field', 'x');
$t->check('three seats are left', 3 === (int)$one('SELECT COUNT(*) FROM `hostAgents`'));
$r = $v2('POST', '/hosts/1/actions/remove-agent-seat', ['os' => '']);
$t->check('an empty name is a seat: ' . $r['status'] . ' ' . $r['body'], 204 === $r['status'] && '' === $r['body'] && 0 === (int)$one("SELECT COUNT(*) FROM `hostAgents` WHERE `haHostID` = 1 AND `haOS` = ''"));
$refused('a seat of a hidden host', $v2('POST', '/hosts/2/actions/remove-agent-seat', ['os' => 'linux'], $perms('host.edit')), 404, 'host.not_found');

// ---- what stays on v1.
foreach (['/oauth/token', '/webhooks/801/rotate', '/images/950/pin'] as $path) {
    $t->check("$path is no v2 path", 404 === $v2('POST', $path)['status']);
}
$r = $call('v1', 'POST', '/webhook', $url);
$t->check('v1 still makes a v1 webhook', 'v1' === $one('SELECT `wepApiVersion` FROM `webhookEndpoints` WHERE `wepID` = ' . (int)($r['json']['id'] ?? 0)));
$t->finish();
