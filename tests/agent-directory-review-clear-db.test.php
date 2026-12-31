<?php
/**
 * A host whose directory operation may have changed the computer or its
 * account cannot be deleted until an operator clears the review. This runs the
 * delete guard that Route::deletemass() calls, and DirectoryRejoin::clearReview(),
 * against a real server.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/agent-directory-review-clear-db.test.php
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP directory review clear DB: FOG_TEST_DSN not set\n";
    exit(0);
}

/** A directory with no computer account, so a planned rebind would create one. */
class ReviewClearFakeLdap
{
    public function connect($uri, $bind, $password, $ca = '') { return true; }
    public function domainContext($domain)
    {
        return ['status' => 'found', 'base_dn' => 'DC=corp,DC=example', 'dc' => 'dc1.corp.example'];
    }
    public function computerRecord($base, $account) { return ['status' => 'absent']; }
    public function close() { }
}
class_alias(ReviewClearFakeLdap::class, 'FOG\\Net\\FOGLdap', false);

$directoryDbName = 'agent-directory-review-clear-db';
require __DIR__ . '/lib/directory-db.php';
$pdo = $GLOBALS['pdo']; // left by directory-db.php
directoryTestBindPdodb($pdo);
$t = new FogChecks();

$guard = new \ReflectionMethod('FOG\Router\RouteEntityDelete', '_assertNoDirectoryReview');
$guard->setAccessible(true);
/** The code the delete guard refuses with, or 0 when it allows the delete. */
$refusal = static function ($class, array $ids) use ($guard) {
    try {
        $guard->invoke(null, $class, $ids);
    } catch (\Exception $e) {
        return $e->getCode();
    }
    return 0;
};

$attempt = str_repeat('d', 32);
$put = static function ($hostID, $state) use ($pdo) {
    $pdo->prepare('DELETE FROM hostDirectory WHERE hdHostID=?')->execute([$hostID]);
    $pdo->prepare('DELETE FROM hosts WHERE hostID=?')->execute([$hostID]);
    $pdo->prepare('INSERT INTO hosts (hostID,hostName,hostUseAD,hostADDomain) VALUES (?,?,1,?)')
        ->execute([$hostID, 'RV' . $hostID, 'corp.example']);
    $pdo->prepare('INSERT INTO hostDirectory (hdHostID,hdRejoinConfig,hdRejoinState) VALUES (?,?,?)')
        ->execute([$hostID, json_encode(['version' => 1, 'protocol' => 2, 'retry_authorized' => true]), $state]);
};
$state = static function ($phase, $extra = []) use ($attempt) {
    return json_encode($extra + [
        'version' => 1, 'protocol' => 2, 'phase' => $phase, 'attempt_id' => $attempt,
        'last_deploy_task_id' => 5, 'trigger_task_id' => 5
    ]);
};

$cases = [
    'failed' => $state('failed'),
    'unknown' => $state('unknown'),
    'started' => $state('started'),
    'awaiting_reboot' => $state('awaiting_reboot'),
    'undecodable' => '{bad'
];
$hostID = 40;
foreach ($cases as $label => $raw) {
    $put(++$hostID, $raw);
    $t->check(
        'B2 ' . $label . ' state refuses the host delete with 409',
        409 === $refusal('host', [$hostID])
    );
    $t->check(
        'B2 ' . $label . ' state refuses the hostdirectory row delete with 409',
        409 === $refusal(
            'hostdirectory',
            [(int)$pdo->query('SELECT hdID FROM hostDirectory WHERE hdHostID=' . $hostID)->fetchColumn()]
        )
    );
}
$put(60, $state('verified'));
$t->check('a verified state does not block the delete', 0 === $refusal('host', [60]));
$t->check('a class other than host does not run the guard', 0 === $refusal('image', [41]));

// Clearing a review: the wrong attempt is refused, the right one unblocks the
// delete and moves the deploy counters forward, never back.
$put(70, $state('failed'));
// A deploy task that COMPLETED ten minutes ago: the state DirectoryTask treats
// as eligible when it is newer than the host's deploy high-water mark.
$taskEnd = (new \DateTimeImmutable('now', FOG\Base\FOGBase::storageTimeZone()))->sub(new \DateInterval('PT10M'));
$pdo->prepare('INSERT INTO tasks (taskID,taskHostID,taskTypeID,taskStateID,taskStateChangedTime) VALUES (900,70,?,4,?)')
    ->execute([FOG\Items\TaskType::DEPLOY, $taskEnd->format('Y-m-d H:i:s')]);
$host = (new FOG\Items\Host())->set('id', 70)->set('name', 'RV70')->set('useAD', 1)
    ->set('ADDomain', 'corp.example')->set('agentFingerprint', '');
$settingsCache = [FOG\Agent\State::FACTS_SETTING => ['value' => '1']];
foreach ([
    'FOG_DIRECTORY_LDAP_URI' => 'ldaps://dc1.corp.example',
    'FOG_DIRECTORY_BIND_DN' => 'CN=fixture',
    'FOG_DIRECTORY_BIND_PASSWORD' => 'fixture-only',
    'FOG_DIRECTORY_BASE_DN' => 'DC=corp,DC=example',
    'FOG_DIRECTORY_CA_CERT' => ''
] as $key => $value) {
    $settingsCache[$key] = ['value' => $value];
}
FogTestHarness::setStatic('FOGBase', '_settingsCache', $settingsCache);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$reason = '';
try {
    FOG\Agent\DirectoryRejoin::clearReview($host, str_repeat('e', 32), 'operator');
} catch (\RuntimeException $e) {
    $reason = $e->getMessage();
}
$t->check('B2 a wrong expected attempt is refused as rejoin_review_changed', 'rejoin_review_changed' === $reason);
$t->check('the refused clear left the review in place', 409 === $refusal('host', [70]));

FOG\Agent\DirectoryRejoin::clearReview($host, $attempt, 'operator');
$t->check('B2 after clearReview the delete is allowed', 0 === $refusal('host', [70]));
$cleared = FOG\Agent\DirectoryRejoin::settings($host);
$t->check(
    'the cleared state keeps the evidence and the actor',
    'operator_cleared' === ($cleared['state']['reason'] ?? null)
    && $attempt === ($cleared['state']['cleared_attempt'] ?? null)
    && 'failed' === ($cleared['state']['cleared_phase'] ?? null)
    && 'operator' === ($cleared['state']['cleared_by'] ?? null)
);
// The clear consumes the cleared attempt's own trigger (5), not Deploy 900.
// Deploy 900 is newer than the attempt, so it reimaged the disk, and it stays
// eligible for the next poll (forum 18325).
$t->check(
    'the deploy highwater stops at the cleared attempt trigger, not a newer Deploy',
    5 === ($cleared['state']['last_deploy_task_id'] ?? null)
);
$dc = 'dc1.corp.example';
$bootStarted = $taskEnd->add(new \DateInterval('PT5M'))->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM);
// The first poll with the feature initializes the config (a new revision); the
// agent then observes against that revision, as directory_check tells it to.
FOG\Agent\DirectoryOperation::observe($host, []);
$observation = [
    'revision' => FOG\Agent\DirectoryOperation::revision($host, FOG\Agent\DirectoryRejoin::settings($host)['config'], ''),
    'current_name' => 'RV70', 'pending_name' => 'RV70', 'domain' => 'corp.example', 'netbios' => 'CORP',
    'role' => 'workstation', 'secure_channel' => 'true', 'dc' => $dc, 'dc_reachable' => true,
    'boot' => ['marker' => 'review-clear-boot', 'started' => $bootStarted]
];
FOG\Agent\DirectoryOperation::observe($host, ['directory_observation' => $observation]);
$afterObserve = FOG\Agent\DirectoryRejoin::settings($host)['state'];
$t->check(
    'after the clear, the newer Deploy is eligible for the next plan',
    ['status' => 'eligible', 'task_id' => 900] === FOG\Agent\DirectoryTask::read($host, $afterObserve, $observation)
);

// The other side: the cleared attempt's trigger IS the latest Deploy. The
// disk was not replaced, so the clear consumes it and plan() binds nothing.
$put(71, $state('failed', ['last_deploy_task_id' => 910, 'trigger_task_id' => 910]));
$pdo->prepare('INSERT INTO tasks (taskID,taskHostID,taskTypeID,taskStateID,taskStateChangedTime) VALUES (910,71,?,4,?)')
    ->execute([FOG\Items\TaskType::DEPLOY, $taskEnd->format('Y-m-d H:i:s')]);
$same = (new FOG\Items\Host())->set('id', 71)->set('name', 'RV71')->set('useAD', 1)
    ->set('ADDomain', 'corp.example')->set('agentFingerprint', '');
FOG\Agent\DirectoryRejoin::clearReview($same, $attempt, 'operator');
FOG\Agent\DirectoryOperation::observe($same, []);
$sameObservation = ['revision' => FOG\Agent\DirectoryOperation::revision(
    $same,
    FOG\Agent\DirectoryRejoin::settings($same)['config'],
    ''
), 'current_name' => 'RV71', 'pending_name' => 'RV71'] + $observation;
FOG\Agent\DirectoryOperation::observe($same, ['directory_observation' => $sameObservation]);
$beforePlan = FOG\Agent\DirectoryRejoin::settings($same)['state'];
$planned = FOG\Agent\DirectoryRejoin::plan($same);
$afterPlan = FOG\Agent\DirectoryRejoin::settings($same)['state'];
$t->check(
    'with no newer Deploy, plan() on the cleared state binds no new attempt',
    910 === ($beforePlan['last_deploy_task_id'] ?? null)
        && null === $planned && empty($afterPlan['attempt_id']) && $beforePlan === $afterPlan
);

// The clear keeps the workgroup flag and the observation. The agent re-sends
// its membership only when it changes, so a dropped flag never came back.
$workgroupObservation = ['domain' => ''] + $observation;
$put(72, $state('awaiting_reboot', ['workgroup' => true, 'observation' => $workgroupObservation, 'observed_at' => 1000]));
$wg = (new FOG\Items\Host())->set('id', 72)->set('name', 'RV72');
FOG\Agent\DirectoryRejoin::clearReview($wg, $attempt, 'operator');
$wgState = FOG\Agent\DirectoryRejoin::settings($wg)['state'];
$t->check(
    'the cleared state keeps the workgroup flag and the observation',
    true === ($wgState['workgroup'] ?? null)
        && $workgroupObservation === ($wgState['observation'] ?? null)
        && 1000 === ($wgState['observed_at'] ?? null)
);
$again = '';
try {
    FOG\Agent\DirectoryRejoin::clearReview($host, $attempt, 'operator');
} catch (\RuntimeException $e) {
    $again = $e->getMessage();
}
$t->check('clearing a cleared state is refused', 'rejoin_review_not_required' === $again);

// An unreadable row can be cleared too, without an attempt to compare. With
// no trigger to go by, it consumes the latest Deploy.
$put(80, '{bad');
$pdo->prepare('INSERT INTO tasks (taskID,taskHostID,taskTypeID,taskStateID,taskStateChangedTime) VALUES (901,80,?,4,?)')
    ->execute([FOG\Items\TaskType::DEPLOY, $taskEnd->format('Y-m-d H:i:s')]);
$bad = (new FOG\Items\Host())->set('id', 80)->set('name', 'RV80');
FOG\Agent\DirectoryRejoin::clearReview($bad, '', 'operator');
$after = FOG\Agent\DirectoryRejoin::settings($bad);
$t->check(
    'an unreadable state is cleared and then reads as cleared',
    0 === $refusal('host', [80]) && 'unreadable' === ($after['state']['cleared_phase'] ?? null)
);
$t->check(
    'an unreadable state clear consumes the latest Deploy on the host',
    901 === ($after['state']['last_deploy_task_id'] ?? null)
);

// #4504: settings that cannot be read. No settings means that FOG may create a
// computer account, so a clear must not turn that back on.
$pdo->exec(portableCreate($pdo, $GLOBALS['manifest']['tables']['auditLog']['create']));
$auditText = static function ($hostID) use ($pdo) {
    $q = $pdo->prepare("SELECT alText FROM auditLog WHERE alType = 'host.directory.review_cleared' AND alSubjectID = ? ORDER BY alID DESC LIMIT 1");
    $q->execute([$hostID]);
    return (string)$q->fetchColumn();
};
foreach ([81 => $state('failed'), 82 => '{bad'] as $lostID => $raw) {
    $put($lostID, $raw);
    $pdo->prepare('UPDATE hostDirectory SET hdRejoinConfig=? WHERE hdHostID=?')
        ->execute(['{"version":1,"allow_create":false,"from_a_newer_fog":1}', $lostID]);
    $lost = (new FOG\Items\Host())->set('id', $lostID)->set('name', 'RV' . $lostID)->set('useAD', 1)
        ->set('ADDomain', 'corp.example')->set('agentFingerprint', '');
    FOG\Agent\DirectoryRejoin::clearReview($lost, 81 === $lostID ? $attempt : '', 'operator');
    $config = FOG\Agent\DirectoryRejoin::settings($lost)['config'];
    $t->check(
        "#4504 host $lostID: after a clear of unreadable settings, FOG creates no computer account",
        false === FOG\Agent\DirectoryRejoin::allowsCreate($config)
    );
    $t->check(
        "#4504 host $lostID: the audit text says so [" . $auditText($lostID) . ']',
        false !== strpos($auditText($lostID), 'creating a computer account is now off')
    );
    // The next poll fills in the other settings.
    FOG\Agent\DirectoryOperation::observe($lost, []);
    $config = FOG\Agent\DirectoryRejoin::settings($lost)['config'];
    $t->check(
        "#4504 host $lostID: it stays off after the next poll, which sets the rest as for a new host",
        false === FOG\Agent\DirectoryRejoin::allowsCreate($config)
            && 2 === ($config['protocol'] ?? null) && 'RV' . $lostID === ($config['name'] ?? null)
    );
}
$put(83, $state('failed'));
$fine = (new FOG\Items\Host())->set('id', 83)->set('name', 'RV83');
FOG\Agent\DirectoryRejoin::clearReview($fine, $attempt, 'operator');
$t->check(
    'a clear of settings that can be read leaves account creation as it was, and says nothing about it',
    true === FOG\Agent\DirectoryRejoin::allowsCreate(FOG\Agent\DirectoryRejoin::settings($fine)['config'])
        && 'cleared the directory review of attempt ' . $attempt === $auditText(83)
);

$t->finish();
