<?php
/**
 * Two saves at the same time give a storage group one master node (#4703).
 *
 * StorageNode::save() locks the nodes before it asks for another master. Each
 * case here holds a row lock on a second connection, waits until both saves
 * wait for a lock, and lets go. So the two saves really overlap: one wins, the
 * other is refused with 409.
 *
 * The API saves run through the real router in php-cgi children. The web save
 * is the real node page in a PHP child.
 *
 * FOG_TEST_SERIAL: it forces a race between connections.
 *
 * Usage: FOG_TEST_DSN=... php tests/storage-group-one-master-race-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP one master for each storage group, parallel saves: FOG_TEST_DSN not set\n";
    exit(0);
}

// The web save: opens the page of node 1, turns the master box on and saves.
if ('' !== (string)getenv('RACE_WEB_DB')) {
    require_once __DIR__ . '/lib/edit-field-db.php';
    require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
    FogTestHarness::boot('one-master-race-web');
    $database = (string)getenv('RACE_WEB_DB');
    efdBind(efdConnect($database), $database);
    class RaceNodePage extends \FOG\Pages\StorageNodeManagement
    {
        use EfdPageStub;
    }
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class () {
        public function isAvailable($urls)
        {
            return array_fill(0, count((array)$urls), false);
        }
    });
    foreach (efdForms(efdParse(efdRender(RaceNodePage::class, 'storagenode')), 'storagenode') as list($tab, $form)) {
        if ('storagenode-general' === $tab) {
            $post = efdDefaults(efdElements($form));
        }
    }
    $post['fog_base'] = json_encode(efdBaseline(RaceNodePage::class, 'storagenode'));
    $post['isMaster'] = 'on';
    list($status) = efdPost(RaceNodePage::class, 'storagenode', 'storagenode-general', $post);
    echo "\nWEB $status\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'one'), (2, 'two'), (3, 'three')");
// The nodes of a case: ID => [group, master, enabled].
$seed = static function (array $nodes) use ($pdo) {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    foreach ($nodes as $id => list($group, $master, $enabled)) {
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`,'
            . ' `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
            . " VALUES ($id, 'node$id', $group, '$master', '$enabled', '/images', '/images', '127.0.0.$id', 'u', 'p', 10)"
        );
    }
};
$masters = static function ($group = 1) use ($pdo) {
    return $pdo->query(
        "SELECT `ngmMemberName` FROM `nfsGroupMembers` WHERE `ngmGroupID` = $group AND `ngmIsMasterNode` = "
        . "'1' AND `ngmIsEnabled` = '1' ORDER BY `ngmID`"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
// A child that runs now. $finish() waits for it and gives its output.
$start = static function (array $command, array $env, $body = '') {
    $err = tempnam(sys_get_temp_dir(), 'fog-race-err-');
    $pipes = [];
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $err, 'w']], $pipes, null, $env);
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    return [$proc, $pipes[1], $err];
};
$finish = static function (array $child) {
    $out = (string)stream_get_contents($child[1]);
    fclose($child[1]);
    proc_close($child[0]);
    $err = (string)file_get_contents($child[2]);
    @unlink($child[2]);
    return $out . $err;
};
// An API request as [method, URI, body, content type].
$api = static function (array $request) use ($db, $start) {
    list($method, $uri, $body, $type) = $request;
    $auth = 0 === strpos($uri, '/fog/api/v2/')
        ? ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER]
        : [
            'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
            'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken'),
        ];
    return $start(
        array_merge([problemCgiBinary(), '-q', '-d', 'display_errors=0'], problemCgiCacheOptions()),
        wsafeEnv($db) + $auth + [
            'SNAP_CHILD' => '1',
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => $method,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REQUEST_URI' => $uri,
            'CONTENT_TYPE' => $type,
            'CONTENT_LENGTH' => (string)strlen($body),
            // API v1 and v2 take a token over HTTPS only.
            'HTTPS' => 'on',
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ],
        $body
    );
};
$answer = static function ($out) {
    $parts = preg_split("/\r?\n\r?\n/", $out, 2);
    $status = preg_match('/^Status: (\d+)/mi', $parts[0], $m) ? (int)$m[1] : 200;
    return [$status, (string)($parts[1] ?? '')];
};
// A save waits for a row lock. v2 also locks the object it writes, so the
// second PATCH of one node waits for that lock instead.
$waiting = $pdo->prepare(
    'SELECT (SELECT COUNT(*) FROM information_schema.INNODB_TRX t JOIN information_schema.PROCESSLIST p'
    . " ON p.ID = t.trx_mysql_thread_id WHERE p.DB = :row AND t.trx_state = 'LOCK WAIT')"
    . " + (SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = :object AND STATE = 'User lock')"
);
/*
 * Holds the lock of $lock, starts each child when the one before it waits for
 * a lock, and lets go when all of them wait.
 */
$race = static function ($lock, array $children) use ($db, $waiting, $finish) {
    $holder = wsafePdo($db);
    $holder->beginTransaction();
    $holder->query($lock)->fetchAll();
    $running = [];
    $blocked = true;
    foreach ($children as $i => $child) {
        $running[$i] = $child();
        $until = microtime(true) + 30;
        do {
            // INNODB_TRX is a cache that the server fills again after 0.1 s.
            usleep(150000);
            $waiting->execute(['row' => $db, 'object' => $db]);
            $count = (int)$waiting->fetchColumn();
        } while ($count < $i + 1 && proc_get_status($running[$i][0])['running'] && microtime(true) < $until);
        $blocked = $blocked && $count >= $i + 1;
    }
    $holder->rollBack();
    return [$blocked, array_map($finish, $running)];
};
$all = 'SELECT * FROM `nfsGroupMembers` FOR UPDATE';
$refusal = 'is the master node of this storage group';

// Two API requests. One is done, the other gets 409.
$pair = static function ($what, array $requests, $group = 1) use ($t, $race, $all, $api, $answer, $masters, $refusal) {
    list($blocked, $outs) = $race($all, array_map(static function (array $request) use ($api) {
        return static function () use ($api, $request) {
            return $api($request);
        };
    }, $requests));
    $got = array_map($answer, $outs);
    $status = array_column($got, 0);
    sort($status);
    $loser = implode('', array_map(static function (array $one) {
        return 409 === $one[0] ? $one[1] : '';
    }, $got));
    $says = json_encode(array_map(static function (array $one) {
        return [$one[0], substr($one[1], 0, 200)];
    }, $got));
    $t->check("$what: both saves waited for a lock", $blocked);
    $t->check(
        "$what: one is done, one is 409: $says",
        $status[0] >= 200 && $status[0] < 300 && 409 === $status[1] && false !== strpos($loser, $refusal)
    );
    $t->check("$what: one master: " . implode(',', $masters($group)), 1 === count($masters($group)));
};
$put = static function ($uri, array $body) {
    return ['PUT', $uri, json_encode($body), 'application/json'];
};
$new = static function ($uri, $n) {
    return ['POST', $uri, json_encode([
        'name' => "new$n", 'ip' => "192.0.2.9$n", 'storagegroupID' => 1, 'path' => '/images', 'ftppath' => '/images',
        'user' => 'u', 'pass' => 'p', 'isEnabled' => 1, 'isMaster' => 1
    ]), 'application/json'];
};
$import = static function ($uri, $n) {
    return ['POST', $uri, "name,ip,storagegroupID,path,ftppath,user,pass,isEnabled,isMaster\n"
        . "imp$n,192.0.2.5$n,1,/images,/images,u,p,1,1\n", 'text/csv'];
};

foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $seed([1 => [1, 0, 1], 2 => [1, 0, 1]]);
    $pair("$prefix two nodes get the flag", [
        $put("$prefix/storagenode/1", ['isMaster' => 1]),
        $put("$prefix/storagenode/2", ['isMaster' => 1])
    ]);
    $seed([1 => [1, 1, 0], 2 => [1, 1, 0]]);
    $pair("$prefix two disabled masters are enabled", [
        $put("$prefix/storagenode/1", ['isEnabled' => 1]),
        $put("$prefix/storagenode/2", ['isEnabled' => 1])
    ]);
    $seed([1 => [2, 1, 1], 2 => [3, 1, 1]]);
    $pair("$prefix two masters move into one group", [
        $put("$prefix/storagenode/1", ['storagegroupID' => 1]),
        $put("$prefix/storagenode/2", ['storagegroupID' => 1])
    ]);
    $seed([1 => [1, 0, 1], 2 => [1, 0, 1]]);
    $pair("$prefix two bulk edits", [
        $put("$prefix/storagenode/join", ['ids' => [1], 'isMaster' => 1]),
        $put("$prefix/storagenode/join", ['ids' => [2], 'isMaster' => 1])
    ]);
    // Two requests change one node. Each one read it before the other saved,
    // and each one alone gives no group a second master. The first to start
    // gets the lock first.
    $move = $put("$prefix/storagenode/1", ['storagegroupID' => 2]);
    $flag = $put("$prefix/storagenode/1", ['isMaster' => 1]);
    $enable = $put("$prefix/storagenode/1", ['isEnabled' => 1]);
    foreach (['move, then flag' => [$move, $flag], 'flag, then move' => [$flag, $move]] as $order => $requests) {
        $seed([1 => [1, 0, 1], 2 => [2, 1, 1]]);
        $pair("$prefix one node: $order", $requests, 2);
    }
    foreach (['enable, then flag' => [$enable, $flag], 'flag, then enable' => [$flag, $enable]] as $order => $requests) {
        $seed([1 => [1, 0, 0], 2 => [1, 1, 1]]);
        $pair("$prefix one node: $order", $requests);
    }
    // With no node, both saves get the lock of the empty table, and their
    // inserts deadlock. The one that the server stops runs again.
    $seed([]);
    $pair("$prefix two creates with no node", [
        $new("$prefix/storagenode", 1),
        $new("$prefix/storagenode", 2)
    ]);
}

// v2 takes a bearer token, and changes a node with PATCH.
$patch = static function ($id, array $body) {
    return ['PATCH', "/fog/api/v2/storage-nodes/$id", json_encode($body), 'application/json'];
};
$created = static function ($n) {
    return ['POST', '/fog/api/v2/storage-nodes', json_encode([
        'name' => "new$n", 'ip' => "192.0.2.9$n", 'storageGroupId' => 1, 'path' => '/images', 'ftpPath' => '/images',
        'user' => 'u', 'pass' => 'p', 'isEnabled' => true, 'isMaster' => true
    ]), 'application/json'];
};
$seed([1 => [1, 0, 1], 2 => [1, 0, 1]]);
$pair('v2 two nodes get the flag', [$patch(1, ['isMaster' => true]), $patch(2, ['isMaster' => true])]);
$seed([1 => [1, 1, 0], 2 => [1, 1, 0]]);
$pair('v2 two disabled masters are enabled', [$patch(1, ['isEnabled' => true]), $patch(2, ['isEnabled' => true])]);
$seed([1 => [2, 1, 1], 2 => [3, 1, 1]]);
$pair('v2 two masters move into one group', [$patch(1, ['storageGroupId' => 1]), $patch(2, ['storageGroupId' => 1])]);
$move = $patch(1, ['storageGroupId' => 2]);
$flag = $patch(1, ['isMaster' => true]);
$enable = $patch(1, ['isEnabled' => true]);
foreach (['move, then flag' => [$move, $flag], 'flag, then move' => [$flag, $move]] as $order => $requests) {
    $seed([1 => [1, 0, 1], 2 => [2, 1, 1]]);
    $pair("v2 one node: $order", $requests, 2);
}
foreach (['enable, then flag' => [$enable, $flag], 'flag, then enable' => [$flag, $enable]] as $order => $requests) {
    $seed([1 => [1, 0, 0], 2 => [1, 1, 1]]);
    $pair("v2 one node: $order", $requests);
}
$seed([]);
$pair('v2 two creates with no node', [$created(1), $created(2)]);

// An import has no transaction of its own, so save() runs the row again.
$seed([]);
list($blocked, $outs) = $race($all, [
    static function () use ($api, $import) {
        return $api($import('/fog/storagenode/import', 1));
    },
    static function () use ($api, $import) {
        return $api($import('/fog/storagenode/import', 2));
    }
]);
$bodies = array_column(array_map($answer, $outs), 1);
$refused = count(array_filter($bodies, static function ($body) use ($refusal) {
    return false !== strpos($body, $refusal);
}));
$t->check('two imports with no node: both saves waited for a lock', $blocked);
$t->check('two imports with no node: one row is refused: ' . substr(implode(' ', $bodies), 0, 500), 1 === $refused);
$t->check('two imports with no node: one master: ' . implode(',', $masters()), 1 === count($masters()));

// The web page saves node 1 as the master while the API does it for node 2.
// The page holds node 1 and waits for node 2. The API save must wait for the
// page, and then sees its master.
$seed([1 => [1, 0, 1], 2 => [1, 0, 1]]);
list($blocked, $outs) = $race('SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = 2 FOR UPDATE', [
    static function () use ($start, $db) {
        return $start([PHP_BINARY, __FILE__], getenv() + ['RACE_WEB_DB' => $db]);
    },
    static function () use ($api, $put) {
        return $api($put('/fog/storagenode/2', ['isMaster' => 1]));
    }
]);
$got = $answer($outs[1]);
$t->check('a web save and an API save: both waited for a lock', $blocked);
$t->check('the web save is done: ' . substr($outs[0], -300), false !== strpos($outs[0], 'WEB 202'));
$t->check("the API save is 409: {$got[0]} " . substr($got[1], 0, 200), 409 === $got[0] && false !== strpos($got[1], $refusal));
$t->check('a web save and an API save: the page node is the only master: ' . implode(',', $masters()), ['node1'] === $masters());

$t->finish();
