<?php
/**
 * RegProfile::save() refuses a profile registration cannot use (#2201).
 *
 * The rules sit in the model, not only on the page, because the REST API sets
 * fields directly and never sees the page's checks:
 *
 *  - the slug is 1 to 64 of a-z, 0-9 and hyphen, and starts with a letter or
 *    a digit;
 *  - the slug is unique;
 *  - the mask holds a `*` number placeholder, counted by the same helper the
 *    registration uses, Registration::maskPaddingLength();
 *  - an image that is set exists; every group in the list exists.
 *
 * DB-free: the harness's fake connection answers the existence counts.
 *
 * Usage: php tests/regprofile-validation.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('regprofile-validation');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

// What the fake database holds. An object, so static analysis does not freeze
// the values at their first assignment.
$world = new class {
    /** @var string[] slugs a profile already uses */
    public $slugs = [];
    /** @var int[] image ids that exist */
    public $images = [1, 2];
    /** @var int[] group ids that exist */
    public $groups = [10, 11];
};

$db->responder = function ($sql, $params) use ($db, $world) {
    $db->error = false;
    if (false !== strpos($sql, 'COUNT(*) AS `total`')) {
        $ids = array_values($params);
        $known = false !== strpos($sql, '`images`')
            ? $world->images
            : $world->groups;
        return [['total' => count(array_intersect($ids, $known))]];
    }
    if (false !== strpos($sql, 'COUNT(') && false !== strpos($sql, '`regProfiles`')) {
        // exists(): "free" is an empty answer, not a 0 row.
        return in_array($params['slug'] ?? '', $world->slugs, true)
            ? [['total' => 1]]
            : [];
    }
    return null;
};

/**
 * The message save() refuses this profile with, or null when it accepts.
 *
 * @param array $fields friendly key => value
 *
 * @return string|null
 */
$refusal = function (array $fields) {
    $p = new FOG\Items\RegProfile();
    $base = ['name' => 'Lab A', 'slug' => 'lab-a', 'mask' => 'LAB-A-***'];
    foreach (array_merge($base, $fields) as $key => $value) {
        $p->set($key, $value);
    }
    try {
        $p->save();
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return null;
};

$t->check('a plain profile is accepted', null === $refusal([]));
$t->check('an image that exists is accepted', null === $refusal(['imageID' => 2]));
$t->check(
    'groups that exist are accepted',
    null === $refusal(['groups' => [10, 11]])
);

foreach (['-lab', 'Lab', 'lab_a', 'lab a', '', 'a.b', str_repeat('a', 65)] as $slug) {
    $t->check(
        'the slug ' . json_encode($slug) . ' is refused',
        null !== $refusal(['slug' => $slug])
    );
}
foreach (['a', '0', 'lab-a', '9-lab', str_repeat('a', 64)] as $slug) {
    $t->check(
        'the slug ' . json_encode($slug) . ' is accepted',
        null === $refusal(['slug' => $slug])
    );
}

$world->slugs = ['lab-a'];
$t->check('a slug another profile uses is refused', null !== $refusal([]));
$world->slugs = [];

$t->check('a mask with no * is refused', null !== $refusal(['mask' => 'LAB-A']));
$t->check('the MAC mask has no number and is refused', null !== $refusal(['mask' => 'MAC']));
$t->check('a mask with one * is accepted', null === $refusal(['mask' => 'LAB-*']));
$t->check(
    'the mask rule and the registration share one counter',
    3 === FOG\Boot\Registration::maskPaddingLength('PC-***')
        && 0 === FOG\Boot\Registration::maskPaddingLength('PC-{SYSSERIAL}')
);

$t->check('an image that does not exist is refused', null !== $refusal(['imageID' => 99]));
$t->check('a non-numeric image is refused', null !== $refusal(['imageID' => 'abc']));
$t->check(
    'a group that does not exist is refused',
    null !== $refusal(['groups' => [10, 99]])
);
$t->check('a negative next number is refused', null !== $refusal(['nextNumber' => '-1']));
$t->check('a text next number is refused', null !== $refusal(['nextNumber' => 'x']));
$t->check('next number 0 is accepted', null === $refusal(['nextNumber' => '0']));

$t->finish();
