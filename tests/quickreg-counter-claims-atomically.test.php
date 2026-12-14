<?php
/**
 * Quick registration claims its host number atomically.
 *
 * Quick registration used to read FOG_QUICKREG_SYS_NUMBER, build a name,
 * save the host, and only then write the counter back. hostName has no
 * unique index, so 40 machines registering together read the same number and
 * created hosts with the same name. The number is now claimed with one
 * UPDATE ... LAST_INSERT_ID(expr), which no two requests can both win.
 *
 * DB-free: the harness's fake connection models the counter. The seam under
 * test is Registration::_quickRegMaskName(), the name-building loop that
 * _quickRegAuto() calls. _quickRegAuto() itself needs a live request (MACs,
 * POST, the registration constructor), so it is not driven here.
 *
 * Usage: php tests/quickreg-counter-claims-atomically.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('quickreg-counter-claims-atomically');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

$counter = 5;
$lastId = 0;
// An object, so static analysis does not freeze the list at its first value.
$hosts = new class {
    /** @var string[] host names that already exist */
    public $taken = [];
    /** @var string how the claiming UPDATE answers: ok, missing or error */
    public $mode = 'ok';
    /** @var string the last claiming UPDATE statement */
    public $claimSql = '';
};
$counterUpdates = 0;
$otherSettingWrites = 0;

// logFault() falls back to PHP's error_log() when it has no fault directory.
// Point that at a file so the fallback's log line can be read back.
$logFile = FOG_LOG_DIR . DIRECTORY_SEPARATOR . 'quickreg-fallback.log';
@mkdir(FOG_LOG_DIR, 0700, true);
ini_set('error_log', $logFile);

// Model the server: the UPDATE moves the stored value on and remembers it
// for LAST_INSERT_ID(); the host table answers exists() from $hosts->taken.
$db->responder = function ($sql, $params) use (
    $db,
    &$counter,
    &$lastId,
    $hosts,
    &$counterUpdates,
    &$otherSettingWrites
) {
    // A failed statement leaves its error on the connection until the next
    // one runs; clear it so only the claiming UPDATE can set it.
    $db->error = false;
    if (false !== strpos($sql, 'UPDATE `globalSettings`')) {
        if (false === strpos($sql, 'LAST_INSERT_ID(')) {
            ++$otherSettingWrites;
            return null;
        }
        ++$counterUpdates;
        $hosts->claimSql = $sql;
        if ('missing' === $hosts->mode) {
            $db->affected = 0;
            return [];
        }
        if ('error' === $hosts->mode) {
            $db->affected = 0;
            $db->error = 'Data truncated (1292)';
            return [];
        }
        $lastId = ++$counter;
        $db->affected = 1;
        return [];
    }
    if (false !== strpos($sql, 'SELECT LAST_INSERT_ID()')) {
        return [['claimed' => (string) $lastId]];
    }
    if (false !== strpos($sql, 'COUNT(') && false !== strpos($sql, '`hosts`')) {
        // The fake's get('total') returns a list, and a one-element list is
        // truthy even for [0]; so "free" is an empty answer, not a 0 row.
        return in_array($params['name'] ?? '', $hosts->taken, true)
            ? [['total' => 1]]
            : [];
    }
    return null;
};

$name = function () {
    return FogTestHarness::callStatic(
        'Registration',
        '_quickRegMaskName',
        ['PC-***', 3]
    );
};

$first = $name();
$t->check('the stored number 5 names the first host', 'PC-005' === $first);
$t->check('the counter now holds the next number', 6 === $counter);

$hosts->taken = ['PC-006'];
$second = $name();
$t->check(
    'a taken name claims a fresh number instead of reusing it',
    'PC-007' === $second
);
$t->check('both numbers were claimed, 006 and 007', 8 === $counter);

$hosts->taken = [];
$t->check(
    'a later request never gets a number already claimed',
    'PC-008' === $name()
);
$t->check(
    'every number came from the claiming UPDATE',
    4 === $counterUpdates
);
$t->check(
    'the counter setting is never written back with setSetting()',
    0 === $otherSettingWrites
);
$t->check(
    'the claim never casts free text (strict mode would reject it)',
    false === stripos($hosts->claimSql, 'CAST(')
        && false !== strpos($hosts->claimSql, 'REGEXP')
);

// A claim must drop the cached value, or the settings page shows a stale one.
$cacheKey = 'FOG_QUICKREG_SYS_NUMBER';
$primeCache = function () use ($cacheKey) {
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        [$cacheKey => ['value' => '5', 'ts' => time()]]
    );
};
// The primed '5' must be gone. A later read may cache what the database
// answers, including null for a missing row (#2782), so that is not stale.
$primedStillCached = function () use ($cacheKey) {
    $c = FogTestHarness::getStatic('FOGBase', '_settingsCache');
    return is_array($c) && isset($c[$cacheKey]) && '5' === $c[$cacheKey]['value'];
};
$primeCache();
$name();
$t->check('a claim drops the cached counter value', !$primedStillCached());

// The claim cannot be made: the row is missing, or the UPDATE errors.
foreach (['missing', 'error'] as $mode) {
    $hosts->mode = $mode;
    FogTestHarness::setStatic('Registration', '_sysNumberFloor', 0);
    $hosts->taken = ['PC-000', 'PC-001'];
    @unlink($logFile);
    $primeCache();
    $before = $counterUpdates;
    $seen = [$name(), $name()];
    $t->check(
        "$mode: the loop ends on the first free number",
        'PC-002' === $seen[0]
    );
    $t->check(
        "$mode: a later name in the request does not repeat",
        'PC-003' === $seen[1]
    );
    $t->check(
        "$mode: each claim attempt was one UPDATE",
        $counterUpdates - $before === 4
    );
    $t->check(
        "$mode: the fallback is logged",
        is_file($logFile)
            && false !== strpos((string) file_get_contents($logFile), 'atomically')
    );
    $t->check("$mode: the fallback drops the cached value", !$primedStillCached());
}

$t->finish();
