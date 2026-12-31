<?php
/**
 * A deploy of a custom task type starts the domain rejoin (#3854).
 *
 * THE BUG. An administrator can make a task type with `type=down` in its
 * Kernel Arguments. Its deploy images the host, but DirectoryTask::read() and
 * DirectoryRejoin::clearReview() looked for the shipped type ids only. So the
 * host did not join its domain again.
 *
 * What this runs, on a real per-run database, through observe(), plan() and
 * claim() as a poll of the FOG Agent does:
 *  1. A finished custom deploy plans and claims a rejoin once, as a shipped
 *     type does.
 *  2. A custom capture that runs holds the plan. A custom type that is a
 *     capture, or no imaging type, is no deploy.
 *  3. A custom type that was deleted after the deploy starts no rejoin.
 *  4. A read of taskTypes, or of the time of the update, that fails refuses.
 *     It never answers "none".
 *  5. A custom deploy that starts while a claim runs, before and after the
 *     claim has the lock on the task rows.
 *  6. An operator clears an attempt that nobody can read.
 *  7. A custom deploy from before the update, on a host that is joined.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/agent-directory-custom-deploy-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Agent\DirectoryOperation;
use FOG\Agent\DirectoryRejoin;
use FOG\Agent\DirectoryTask;
use FOG\Agent\State;
use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP custom deploy rejoin DB: FOG_TEST_DSN not set\n";
    exit(0);
}

/** A directory that holds one account for each name it is asked for. */
class CustomDeployLdap
{
    const GUID = 'aaaaaaaa-1111-4222-8333-bbbbbbbbbbbb';

    public function connect($uri, $bind, $password, $ca = '')
    {
        return true;
    }

    public function domainContext($domain)
    {
        return ['status' => 'found', 'base_dn' => 'DC=corp,DC=example', 'dc' => 'dc1.corp.example'];
    }

    public function computerRecord($base, $account)
    {
        // Another account for each host, so no two claims overlap.
        $tail = substr(md5($account), 0, 12);
        return ['status' => 'found', 'record' => [
            'guid' => substr(self::GUID, 0, 24) . $tail,
            'sid' => 'S-1-5-21-1-2-3-' . hexdec(substr($tail, 0, 6)),
            'account' => $account . '$',
            'dn' => 'CN=' . $account . ',OU=PCs,DC=corp,DC=example'
        ]];
    }

    public function close()
    {
    }
}
class_alias(CustomDeployLdap::class, 'FOG\\Net\\FOGLdap', false);

/** The application's connection: it keeps each statement, and runs a hook once before the one that matches. */
class CustomDeployPdo extends \PDO
{
    /** @var string[] */
    public $log = [];

    /** @var array pattern => callable */
    public $before = [];

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        $this->log[] = (string)$query;
        foreach ($this->before as $pattern => $hook) {
            if (preg_match($pattern, (string)$query)) {
                unset($this->before[$pattern]);
                $hook();
            }
        }
        return parent::prepare($query, $options);
    }
}

$directoryDbName = 'agent-directory-custom-deploy-db';
require __DIR__ . '/lib/directory-db.php';
require_once __DIR__ . '/lib/named-schema-db.php';
$pdo = $GLOBALS['pdo']; // left by directory-db.php: the other connection here
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$app = new CustomDeployPdo(
    directoryTestDsn(),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]
);
directoryTestBindPdodb($app);
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
$t = new FogChecks();

// The update was 20 minutes ago. FOG's connection is at UTC, as PDODB sets it.
$app->exec("SET SESSION time_zone = '+00:00'");
$app->exec(Schema::NAMED_LEDGER_DDL);
const CUSTOM_STEP = 'gh3854-custom-deploys-count';
$app->exec("INSERT INTO `schemaNamedSteps` (`snsID`, `snsAppliedAt`) VALUES ('" . CUSTOM_STEP . "', NOW() - INTERVAL 20 MINUTE)");

$settings = [State::FACTS_SETTING => ['value' => '1']];
foreach ([
    'FOG_DIRECTORY_LDAP_URI' => 'ldaps://dc1.corp.example',
    'FOG_DIRECTORY_BIND_DN' => 'CN=fixture',
    'FOG_DIRECTORY_BIND_PASSWORD' => 'fixture-only',
    'FOG_DIRECTORY_BASE_DN' => 'DC=corp,DC=example',
    'FOG_DIRECTORY_CA_CERT' => ''
] as $key => $value) {
    $settings[$key] = ['value' => $value];
}
FogTestHarness::setStatic('FOGBase', '_settingsCache', $settings);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

$type = $pdo->prepare("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttDescription`, `ttIcon`, `ttKernelArgs`, `ttInitrd`) VALUES (?, ?, '', 'bug', ?, '')");
foreach ([
    [1, 'Deploy', 'type=down'],
    [2, 'Capture', 'type=up'],
    [101, 'My deploy', 'type=down my=arg'],
    [102, 'My capture', 'type=up my=arg'],
    [103, 'My tool', 'mode=tool imgPartitionType=1'],
    [104, 'My multicast', 'type=down mc=yes my=arg'],
    [105, 'My old deploy', 'type=down']
] as $one) {
    $type->execute($one);
}

// A deploy ends ten minutes ago, and the PC boots five minutes later.
$end = (new \DateTimeImmutable('now', FOGBase::storageTimeZone()))->sub(new \DateInterval('PT10M'));
$boot = $end->add(new \DateInterval('PT5M'))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);

$task = static function ($id, $hostID, $typeID, $stateID = 4, $minutesAgo = 15) use ($pdo, $end) {
    $pdo->prepare(
        'INSERT INTO tasks (taskID,taskName,taskHostID,taskStateID,taskTypeID,taskStateChangedTime,taskCreateTime)'
        . ' VALUES (?,?,?,?,?,?,FROM_UNIXTIME(?))'
    )->execute([$id, "t$id", $hostID, $stateID, $typeID, $end->format('Y-m-d H:i:s'), time() - 60 * $minutesAgo]);
};
/** One PC that is in the domain, with the state that FOG has of it. */
$pc = static function ($id, $state = ['last_deploy_task_id' => 0]) use ($pdo) {
    $pdo->prepare('INSERT INTO hosts (hostID,hostName,hostUseAD,hostADDomain) VALUES (?,?,1,?)')
        ->execute([$id, 'PC' . $id, 'corp.example']);
    directorySeat($pdo, $id, hash('sha256', 'pc' . $id));
    $pdo->prepare('INSERT INTO hostDirectory (hdHostID,hdRejoinState) VALUES (?,?)')
        ->execute([$id, is_array($state) ? json_encode($state + ['version' => 1, 'protocol' => 2]) : $state]);
    return (new Host())->set('id', $id)->set('name', 'PC' . $id)->set('useAD', 1)->set('ADDomain', 'corp.example');
};
/** A poll: the agent reports what it sees, and the server answers the plan, or the reason it has none. */
$poll = static function (Host $host, $secureChannel = 'false') use ($boot) {
    $body = ['directory_attempt' => ['phase' => 'none']];
    if (2 !== (DirectoryRejoin::settings($host)['config']['protocol'] ?? 1)) {
        DirectoryOperation::observe($host, $body);
    }
    $saved = DirectoryRejoin::settings($host);
    $name = (string)$host->get('name');
    $body['directory_observation'] = [
        'revision' => DirectoryOperation::revision($host, $saved['config'], $saved['state']['check_dc'] ?? ''),
        'current_name' => $name, 'pending_name' => $name, 'domain' => 'corp.example', 'netbios' => 'CORP',
        'role' => 'workstation', 'secure_channel' => $secureChannel, 'dc' => 'dc1.corp.example', 'dc_reachable' => true,
        'boot' => ['marker' => 'boot-' . $name, 'started' => $boot]
    ];
    DirectoryOperation::observe($host, $body);
    try {
        return DirectoryRejoin::plan($host, $body);
    } catch (\RuntimeException $e) {
        return ['phase' => 'refused', 'reason' => $e->getMessage()];
    }
};
/** The agent starts the plan: '' when the server lets it, else the reason. */
$claim = static function (Host $host, $plan) {
    try {
        DirectoryOperation::claim($host, DirectoryRejoin::settings($host), [
            'attempt_id' => $plan['attempt_id'] ?? '', 'config_revision' => $plan['config_revision'] ?? '',
            'operation' => $plan['operation'] ?? '', 'task_id' => $plan['task_id'] ?? 0,
            'target_guid' => $plan['target']['guid'] ?? null
        ]);
        return '';
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
};
$state = static function (Host $host) {
    return DirectoryRejoin::settings($host)['state'];
};
$status = static function (Host $host) use ($state) {
    $s = $state($host);
    return DirectoryTask::read($host, $s, $s['observation'] ?? [])['status'];
};
$isPlan = static function ($plan, $taskID) {
    return is_array($plan) && 'ready' === ($plan['phase'] ?? '') && 'rebind' === ($plan['operation'] ?? '')
        && $taskID === ($plan['task_id'] ?? null);
};
// What a joined PC with a broken secure channel gets when no deploy counts.
$noDeploy = ['phase' => 'refused', 'reason' => 'directory_recovery_confirmation_required'];

// ------------------------------------------------- 1. The deploy starts it

foreach ([1 => 'Deploy', 101 => 'a custom type=down', 104 => 'a custom multicast'] as $typeID => $what) {
    $id = 1000 + $typeID;
    $host = $pc($id);
    $task($id, $id, $typeID);
    $plan = $poll($host);
    $t->check("$what plans a rejoin: " . json_encode($plan), $isPlan($plan, $id));
    $got = $claim($host, $plan);
    $s = $state($host);
    $t->check(
        "the agent may start the rejoin of $what: " . json_encode([$got, $s['phase'] ?? '', $s['last_deploy_task_id'] ?? null]),
        '' === $got && 'started' === ($s['phase'] ?? '') && $id === ($s['last_deploy_task_id'] ?? null)
    );
    $got = $status($host);
    $t->check("$what starts one rejoin only: $got", 'consumed' === $got);
}

// ------------------------------------------------------- 2. The other kinds

foreach ([2 => 'Capture', 102 => 'a custom type=up', 1 => 'Deploy', 101 => 'a custom type=down'] as $typeID => $what) {
    $id = 1200 + $typeID;
    $host = $pc($id);
    $task($id, $id, 1);
    $task($id + 5000, $id, $typeID, 3);
    $plan = $poll($host);
    $t->check(
        "$what that runs holds the rejoin of the deploy before it: " . json_encode($plan),
        ['phase' => 'blocked', 'reason' => 'directory_task_in_progress'] === $plan
    );
}
foreach ([2 => 'Capture', 102 => 'a custom type=up', 103 => 'a custom type that is no imaging type'] as $typeID => $what) {
    $id = 1400 + $typeID;
    $host = $pc($id);
    $task($id, $id, $typeID);
    $plan = $poll($host);
    $t->check("$what starts no rejoin: " . json_encode($plan), $noDeploy === $plan);
    $t->check("and its answer is none", 'none' === $status($host));
}
$host = $pc(1500);
$task(1500, 1500, 1);
$task(6500, 1500, 103, 3);
$plan = $poll($host);
$t->check('a type that is no imaging type holds nothing: ' . json_encode($plan), $isPlan($plan, 1500));

// ------------------------------------------------------- 3. A deleted type

$planned = $pc(1601);
$task(1601, 1601, 105);
$plan = $poll($planned);
$t->check('a deploy plans a rejoin while its type is there: ' . json_encode($plan), $isPlan($plan, 1601));
$host = $pc(1600);
$task(1600, 1600, 105);
$pdo->exec('DELETE FROM `taskTypes` WHERE `ttID` = 105');
$got = $poll($host);
$t->check('a deploy whose type is deleted starts no rejoin: ' . json_encode($got), $noDeploy === $got);
$got = $claim($planned, $plan);
$t->check("nor may the agent start the one that was planned: $got", 'directory_task_claim_changed' === $got);
$got = $poll($planned);
$t->check('and the plan goes away: ' . json_encode($got), $noDeploy === $got && empty($state($planned)['attempt_id']));

// --------------------------------------------- 4. The types cannot be read

$ready = [];
foreach ([1701 => 1, 1706 => 101, 1707 => 1, 1708 => 101] as $id => $typeID) {
    $host = $pc($id);
    $task($id, $id, $typeID);
    $ready[$id] = [$host, $poll($host)];
}
// #4504: a plan with no Deploy (a rename), with the name and the account that
// it expects. Those two are lost when FOG drops the plan.
$renaming = $pc(1709);
$poll($renaming, 'true');
$renamePlan = [
    'operation' => 'rename', 'mode' => 'reuse', 'phase' => 'ready', 'attempt_id' => str_repeat('a', 32),
    'host_id' => 1709, 'name' => 'PC1709', 'domain' => 'corp.example', 'dc' => 'dc1.corp.example',
    'fingerprint' => hash('sha256', 'pc1709'), 'trigger_task_id' => 0,
    'target' => ['guid' => '11111111-2222-3333-4444-555555555555', 'sid' => 'S-1-5-21-10-20-30', 'account' => 'OLD$']
];
$pdo->prepare('UPDATE hostDirectory SET hdRejoinState = ? WHERE hdHostID = 1709')->execute([json_encode($renamePlan + $state($renaming))]);
$shipped = $pc(1702);
$task(1702, 1702, 1);
$custom = $pc(1703);
$task(1703, 1703, 101);
$empty = $pc(1704, []);
$unreadable = $pc(1705, '{bad');
$task(1705, 1705, 101);
$pdo->exec('RENAME TABLE `taskTypes` TO `taskTypesAway`');
foreach ([[$shipped, 'a deploy'], [$custom, 'a custom deploy'], [$empty, 'no deploy']] as list($host, $what)) {
    $got = $poll($host, 'true');
    $t->check(
        "with no answer from taskTypes, a host with $what gets no plan: " . json_encode($got),
        ['phase' => 'blocked', 'reason' => 'directory_task_unknown'] === $got
    );
    $s = $state($host);
    $t->check('and FOG holds its OU placement', true === ($s['placement_hold'] ?? null));
    $t->check("and the answer is not none: " . $status($host), 'unknown' === $status($host));
}
$t->check('and FOG stores no baseline from it', !array_key_exists('last_deploy_task_id', $state($empty)));
foreach ([1701 => 'a deploy', 1706 => 'a custom deploy'] as $id => $what) {
    $got = $claim(...$ready[$id]);
    $s = $state($ready[$id][0]);
    $t->check(
        "and the agent may not start the plan it has from $what: $got",
        'directory_task_claim_changed' === $got && 'ready' === ($s['phase'] ?? '') && 0 === ($s['last_deploy_task_id'] ?? null)
    );
}
// observe() stores what the agent sees now. The plan itself must not change.
$planOf = static function (Host $host) use ($state) {
    return array_diff_key($state($host), ['observation' => 0, 'observed_at' => 0, 'placement_hold' => 0, 'workgroup' => 0]);
};
$holds = [1707 => [$ready[1707][0], 'a deploy'], 1708 => [$ready[1708][0], 'a custom deploy'], 1709 => [$renaming, 'a rename']];
$held = [];
foreach ($holds as $id => list($host, $what)) {
    $held[$id] = $planOf($host);
    $got = $poll($host, 1709 === $id ? 'true' : 'false');
    $t->check(
        "and a poll holds the plan of $what: " . json_encode($got),
        ['phase' => 'blocked', 'reason' => 'directory_task_unknown'] === $got
    );
    $t->check(
        "and changes nothing of it (#4504): " . json_encode($planOf($host)),
        $held[$id] === $planOf($host) && 'ready' === ($held[$id]['phase'] ?? '') && '' !== ($held[$id]['attempt_id'] ?? '')
    );
}
$got = '';
try {
    DirectoryRejoin::clearReview($unreadable, '', 'operator');
} catch (\RuntimeException $e) {
    $got = $e->getMessage();
}
$t->check(
    "and an operator cannot clear an attempt that nobody can read: $got",
    'task_types_unreadable' === $got && !$app->inTransaction()
    && '{bad' === $pdo->query('SELECT hdRejoinState FROM hostDirectory WHERE hdHostID=1705')->fetchColumn()
);
$pdo->exec('RENAME TABLE `taskTypesAway` TO `taskTypes`');
$got = $poll($renaming, 'true');
$t->check(
    'when the types are back, the rename has the same plan: ' . json_encode($got),
    is_array($got) && 'ready' === ($got['phase'] ?? '') && $renamePlan['attempt_id'] === ($got['attempt_id'] ?? '')
    && $held[1709] === $planOf($renaming)
);
foreach ([1702 => $shipped, 1703 => $custom] + array_map('current', $ready) as $id => $host) {
    $got = $poll($host);
    $t->check("the next poll plans the rejoin of deploy $id again: " . json_encode($got), $isPlan($got, $id));
}

// The time of the update cannot be read, or is not there.
foreach ([
    ['RENAME TABLE `schemaNamedSteps` TO `stepsAway`', 'RENAME TABLE `stepsAway` TO `schemaNamedSteps`'],
    ["UPDATE `schemaNamedSteps` SET `snsID` = 'away'", "UPDATE `schemaNamedSteps` SET `snsID` = '" . CUSTOM_STEP . "'"],
    [
        "UPDATE `schemaNamedSteps` SET `snsAppliedAt` = '1969-01-01 00:00:00'",
        'UPDATE `schemaNamedSteps` SET `snsAppliedAt` = UTC_TIMESTAMP() - INTERVAL 20 MINUTE'
    ]
] as list($break, $repair)) {
    $pdo->exec($break);
    $got = $status($custom);
    $pdo->exec($repair);
    $t->check("with no time of the update, the answer is not none: $got", 'unknown' === $got && 'eligible' === $status($custom));
}

// ------------------------------------------------------- 5. Two at once

$tasksLock = '/FROM tasks WHERE.*FOR UPDATE$/';
foreach ([1 => 'Deploy', 101 => 'a custom type=down'] as $typeID => $what) {
    // It starts after the claim has begun, before the claim locks the tasks.
    $id = 1800 + $typeID;
    $host = $pc($id);
    $task($id, $id, 1);
    $plan = $poll($host);
    $started = 0;
    $app->before[$tasksLock] = static function () use ($task, $id, $typeID, &$started) {
        $task($id + 5000, $id, $typeID, 1);
        $started++;
    };
    $got = $claim($host, $plan);
    $s = $state($host);
    // MariaDB with snapshot isolation refuses the changed read itself.
    $t->check(
        "$what that starts during a claim stops it: " . json_encode([$got, $s['phase'] ?? '']),
        in_array($got, ['directory_task_claim_changed', 'rejoin_plan_changed'], true)
        && 1 === $started && 'ready' === ($s['phase'] ?? '') && 0 === ($s['last_deploy_task_id'] ?? null)
    );

    // It starts while the claim has the lock: it waits for the claim.
    $id = 2000 + $typeID;
    $host = $pc($id);
    $task($id, $id, 1);
    $plan = $poll($host);
    $code = 0;
    $app->log = [];
    $app->before['/^UPDATE hostDirectory SET hdRejoinConfig/'] = static function () use ($task, $id, $typeID, &$code) {
        try {
            $task($id + 5000, $id, $typeID, 1);
        } catch (\PDOException $e) {
            $code = (int)($e->errorInfo[1] ?? -1);
        }
    };
    $got = $claim($host, $plan);
    $t->check("$what waits for a claim that has the lock: " . json_encode([$got, $code]), '' === $got && 1205 === $code);
    $types = array_keys(preg_grep('/FROM `taskTypes`/', $app->log));
    $locks = array_keys(preg_grep($tasksLock, $app->log));
    $t->check(
        'the claim reads the types before it locks the tasks: ' . json_encode([$types, $locks]),
        [] !== $types && [] !== $locks && max($types) < min($locks)
    );
    $task($id + 5000, $id, $typeID, 1);
    $t->check('and after the claim the deploy is seen as running', 'in_progress' === $status($host));
}

// -------------------------------- 6. An attempt that nobody can read

foreach ([1 => 'Deploy', 101 => 'a custom type=down', 102 => 'a custom type=up', 103 => 'a tool'] as $typeID => $what) {
    $id = 2200 + $typeID;
    $host = $pc($id, '{bad');
    $task($id, $id, $typeID);
    DirectoryRejoin::clearReview($host, '', 'operator');
    $want = in_array($typeID, [1, 101], true) ? $id : 0;
    $got = $state($host)['last_deploy_task_id'] ?? null;
    $t->check("a clear uses up the latest deploy, and $what " . ($want ? 'is' : 'is not') . " one: $got", $want === $got);
    $plan = $poll($host);
    $t->check('and no rejoin starts after it: ' . json_encode($plan), $noDeploy === $plan);
}

// ------------------------------------- 7. A deploy from before the update

// It was created 25 minutes ago. The PC booted after it, so only the time of
// the update stands between it and a rejoin.
$hosts = [];
foreach ([
    3000 => ['with a mark', ['last_deploy_task_id' => 0, 'phase' => 'verified', 'attempt_id' => str_repeat('a', 32)]],
    3001 => ['with no mark', []],
    3002 => ['with no state', null],
    3003 => ['with no directory row', null]
] as $id => list($what, $stored)) {
    $hosts[$id] = [$pc($id, $stored), $what];
    $task($id, $id, 101, 4, 25);
}
$pdo->exec('DELETE FROM hostDirectory WHERE hdHostID = 3003');
foreach ($hosts as $id => list($host, $what)) {
    $plan = $poll($host, 'true');
    $s = $state($host);
    $t->check(
        "a joined host $what gets no rejoin from an old custom deploy: " . json_encode([$plan, $status($host)]),
        null === $plan && 'consumed' === $status($host)
    );
    $t->check('and its OU placement is not held', false === ($s['placement_hold'] ?? null));
    $task($id + 5000, $id, 101);
    $plan = $poll($host, 'true');
    $t->check('and its next custom deploy counts: ' . json_encode($plan), $isPlan($plan, $id + 5000));
}
$host = $pc(3010);
$task(3010, 3010, 101, 4, 25);
$plan = $poll($host);
$t->check('a host with a broken channel still asks the operator: ' . json_encode($plan), $noDeploy === $plan);
$host = $pc(3011);
$task(3011, 3011, 101, 3, 25);
$plan = $poll($host);
$t->check('a custom deploy that runs during the update holds the host: ' . json_encode($plan), 'directory_task_in_progress' === ($plan['reason'] ?? ''));
$pdo->exec('UPDATE tasks SET taskStateID = 4 WHERE taskID = 3011');
$plan = $poll($host);
$t->check('and it starts no rejoin when it ends within 26 hours: ' . json_encode($plan), $noDeploy === $plan);
$host = $pc(3014);
$task(3014, 3014, 101, 4, 30 * 60);
$applied = $pdo->query('SELECT `snsAppliedAt` FROM `schemaNamedSteps`')->fetchColumn();
$app->exec('UPDATE `schemaNamedSteps` SET `snsAppliedAt` = NOW() - INTERVAL 28 HOUR');
$plan = $poll($host);
$t->check('one that waited in the queue and ended later counts: ' . json_encode($plan), $isPlan($plan, 3014));
$pdo->prepare('UPDATE `schemaNamedSteps` SET `snsAppliedAt` = ?')->execute([$applied]);
foreach ([3012 => ['last_deploy_task_id' => 0], 3013 => []] as $id => $stored) {
    $host = $pc($id, $stored);
    $task($id, $id, 101, 4, 25);
    $task($id + 5000, $id, 1, 4, 25);
    $plan = $poll($host);
    $t->check('a shipped deploy from before the update counts as before: ' . json_encode($plan), $isPlan($plan, $id + 5000));
}

// The updater runs the shipped step and records it. On a new install, and on
// an update that runs step 396 too, its connection has the zone of the server.
$step = array_column(Schema::namedSteps(), null, 'id')[CUSTOM_STEP] ?? null;
$t->check('the step is shipped', null !== $step);
foreach (['+09:00', '-08:00'] as $n => $zone) {
    $old = $pc(3020 + $n);
    $task(3020 + $n, 3020 + $n, 101, 4, 1);
    $new = $pc(3030 + $n);
    $task(3030 + $n, 3030 + $n, 101, 4, -1);
    $pdo->exec('DELETE FROM `schemaNamedSteps`');
    $app->exec("SET SESSION time_zone = '$zone'");
    $run = namedExecutor(new NamedErrorSink());
    $ran = true;
    foreach ($step ? $step['run']() : [] as $statement) {
        $ran = $run($statement, CUSTOM_STEP, []) && $ran;
    }
    $t->check("the updater runs and records the step, on a server at $zone", $ran && null === Schema::recordNamed(CUSTOM_STEP));
    $app->exec("SET SESSION time_zone = '+00:00'");
    $got = [$poll($old, 'true'), $status($old)];
    $t->check('a deploy from one minute before it is used up: ' . json_encode($got), [null, 'consumed'] === $got);
    $plan = $poll($new);
    $t->check('and one from a minute after it counts: ' . json_encode($plan), $isPlan($plan, 3030 + $n));
}

$t->finish();
