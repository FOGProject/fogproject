<?php
/**
 * Quick registration by profile (#2201).
 *
 * A registration that names `regprofile=<slug>` uses that profile's mask,
 * counter, image and groups, and nothing else:
 *
 *  - the profile's number is claimed with one atomic UPDATE of
 *    regProfiles.rpNextNumber, through the same helper the global counter
 *    uses, and the global setting is not touched;
 *  - an unknown or a disabled slug is refused with a message FOS shows, and
 *    never falls back to the global settings;
 *  - an empty slug takes the global path, unchanged.
 *
 * DB-free: the harness's fake connection models both counters. The seams are
 * Registration::_quickRegMaskName() and _profileForSlug(); _quickRegAuto()
 * is driven only as far as its refusal, because the rest needs a live
 * request (MACs, the host save).
 *
 * Usage: php tests/regprofile-registration.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('regprofile-registration');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

$world = new class {
    /** @var int the profile's stored next number */
    public $profileCounter = 7;
    /** @var int the global stored next number */
    public $globalCounter = 5;
    /** @var int what LAST_INSERT_ID() answers */
    public $lastId = 0;
    /** @var string[] host names that already exist */
    public $taken = [];
    /** @var array slug => row, the profiles that exist */
    public $profiles = [];
    /** @var string[] every claiming UPDATE, in order */
    public $claims = [];
    /** @var int writes to the global counter setting */
    public $globalWrites = 0;
};

$db->responder = function ($sql, $params) use ($db, $world) {
    $db->error = false;
    if (false !== strpos($sql, 'UPDATE `regProfiles`')) {
        $world->claims[] = $sql;
        $world->lastId = ++$world->profileCounter;
        $db->affected = 1;
        return [];
    }
    if (false !== strpos($sql, 'UPDATE `globalSettings`')) {
        $world->claims[] = $sql;
        ++$world->globalWrites;
        $world->lastId = ++$world->globalCounter;
        $db->affected = 1;
        return [];
    }
    if (false !== strpos($sql, 'SELECT LAST_INSERT_ID()')) {
        return [['claimed' => (string) $world->lastId]];
    }
    if (false !== strpos($sql, 'COUNT(') && false !== strpos($sql, '`hosts`')) {
        return in_array($params['name'] ?? '', $world->taken, true)
            ? [['total' => 1]]
            : [];
    }
    if (false !== strpos($sql, 'FROM `regProfiles`')
        && false !== strpos($sql, '`rpSlug`')
    ) {
        foreach ($world->profiles as $slug => $row) {
            if (in_array($slug, array_map('strval', $params), true)) {
                // load() reads one flat row: the real fetch()->get() of a
                // single-row result is the row itself, not a list of rows.
                return $row;
            }
        }
        return [];
    }
    return null;
};

$world->profiles = [
    'lab-a' => [
        'rpID' => 7, 'rpName' => 'Lab A', 'rpSlug' => 'lab-a',
        'rpMask' => 'LAB-A-***', 'rpImageID' => 3, 'rpDeploy' => 1,
        'rpProductKey' => 0, 'rpEnabled' => 1, 'rpNextNumber' => 7,
        'rpDesc' => '', 'rpCreatedTime' => '2026-01-01 00:00:00',
        'rpCreatedBy' => 'test', 'rpManageMenu' => 1, 'rpMenuID' => null,
        'rpShutdown' => 0
    ],
    'lab-off' => [
        'rpID' => 8, 'rpName' => 'Lab Off', 'rpSlug' => 'lab-off',
        'rpMask' => 'OFF-***', 'rpImageID' => 3, 'rpDeploy' => 0,
        'rpProductKey' => 0, 'rpEnabled' => 0, 'rpNextNumber' => 1,
        'rpDesc' => '', 'rpCreatedTime' => '2026-01-01 00:00:00',
        'rpCreatedBy' => 'test', 'rpManageMenu' => 1, 'rpMenuID' => null,
        'rpShutdown' => 0
    ],
];

$name = function ($mask, $pad, $profileID) {
    return FogTestHarness::callStatic(
        'Registration',
        '_quickRegMaskName',
        [$mask, $pad, $profileID]
    );
};

// The profile path: the number comes from rpNextNumber, atomically.
$first = $name('LAB-A-***', 3, 7);
$t->check('the profile counter 7 names the first host', 'LAB-A-007' === $first);
$t->check('the profile counter moved on to 8', 8 === $world->profileCounter);
$t->check(
    'the claim is one UPDATE of regProfiles.rpNextNumber by rpID',
    1 === count($world->claims)
        && false !== strpos($world->claims[0], 'UPDATE `regProfiles`')
        && false !== strpos($world->claims[0], 'LAST_INSERT_ID(`rpNextNumber` + 1)')
        && false !== strpos($world->claims[0], 'WHERE `rpID`=:id')
);
$t->check('the claim needs no REGEXP guard', false === strpos($world->claims[0], 'REGEXP'));

$world->taken = ['LAB-A-008'];
$t->check(
    'a taken name claims a fresh profile number instead of reusing it',
    'LAB-A-009' === $name('LAB-A-***', 3, 7)
);
$t->check('the profile counter holds 10', 10 === $world->profileCounter);
$t->check(
    'the profile path never touches the global counter',
    0 === $world->globalWrites && 5 === $world->globalCounter
);

// The global path, unchanged: an id of 0 claims the setting.
$world->taken = [];
$globalClaimAt = count($world->claims);
$t->check('profile id 0 names from the global counter', 'PC-005' === $name('PC-***', 3, 0));
$t->check(
    'the global claim is the globalSettings UPDATE, with its REGEXP guard',
    1 === $world->globalWrites
        && false !== strpos($world->claims[$globalClaimAt], 'UPDATE `globalSettings`')
        && false !== strpos($world->claims[$globalClaimAt], 'REGEXP')
);
$t->check('the global claim leaves the profile counter alone', 10 === $world->profileCounter);

// Which profile a slug names.
$lookup = function ($slug) {
    return FogTestHarness::callStatic('Registration', '_profileForSlug', [$slug]);
};
$found = $lookup('lab-a');
$t->check(
    'an enabled profile is found, with its mask and image',
    null !== $found
        && 'LAB-A-***' === $found->get('mask')
        && 3 === (int) $found->get('imageID')
);
$t->check('an unknown slug finds no profile', null === $lookup('nope'));
$t->check('a disabled profile finds no profile', null === $lookup('lab-off'));

// The refusal. _quickRegAuto() ends at it, before any host or counter.
$auto = function ($slug) use ($world) {
    $_POST = ['regprofile' => $slug];
    $ref = new \ReflectionClass(FOG\Boot\Registration::class);
    $reg = $ref->newInstanceWithoutConstructor();
    $m = $ref->getMethod('_quickRegAuto');
    $m->setAccessible(true);
    $before = count($world->claims);
    ob_start();
    $m->invoke($reg);
    $out = ob_get_clean();
    $_POST = [];
    return [$out, count($world->claims) - $before];
};
foreach (['nope' => 'unknown', 'lab-off' => 'disabled'] as $slug => $why) {
    list($out, $claims) = $auto($slug);
    $t->check(
        "$why slug: FOS is told the profile is refused",
        false !== strpos($out, 'does not exist or is disabled')
            && false !== strpos($out, $slug)
    );
    $t->check("$why slug: no counter is claimed, global or profile", $claims < 1);
}

// An empty slug is the global path: no refusal, and the global settings are
// read. The host save behind it is not asserted here (it needs a live request).
$settingReads = 0;
$prior = $db->responder;
$db->responder = function ($sql, $params) use ($prior, &$settingReads) {
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        ++$settingReads;
    }
    return $prior($sql, $params);
};
try {
    list($out) = $auto('');
} catch (\Throwable $e) {
    $out = '';
    ob_end_clean();
}
$t->check(
    'an empty slug is not refused as a profile',
    false === strpos($out, 'does not exist or is disabled')
);
$t->check('an empty slug reads the global quick registration settings', $settingReads > 0);

$t->finish();
