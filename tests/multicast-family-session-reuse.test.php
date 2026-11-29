<?php
/**
 * A multicast deploy in one IP family joins only a session of that family.
 *
 * #2152. Host::createImagePackage() reuses a queued session for the same
 * image and storage group instead of creating one. The filter it uses comes
 * from Host::reuseSessionFilter(). With IPv4 or IPv6 asked for, the filter
 * also names the family, so a session of another family is not joined and
 * a new session is created in the asked family. Auto keeps the filter it
 * always had and joins any queued session. Group::createImagePackage()
 * always creates its own session, so it has no reuse to filter.
 *
 * Usage: php tests/multicast-family-session-reuse.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Items\Host;

FogTestHarness::boot('multicast-family-session-reuse');
FogTestHarness::fakeDb();

$t = new FogChecks();

$base = ['image' => 3, 'stateID' => [1, 2], 'storagegroupID' => 7];

$t->check(
    'Auto: the filter it always had, any family',
    $base === Host::reuseSessionFilter(3, [1, 2], 7, 0)
);
$t->check(
    'no family at all is Auto',
    $base === Host::reuseSessionFilter(3, [1, 2], 7, null)
);
$t->check(
    'IPv6: only an IPv6 session',
    $base + ['family' => 6] === Host::reuseSessionFilter(3, [1, 2], 7, '6')
);
$t->check(
    'IPv4: only an IPv4 session',
    $base + ['family' => 4] === Host::reuseSessionFilter(3, [1, 2], 7, 4)
);

// The family names a real column, so the filter reaches the SQL.
$fields = (new \ReflectionClass('FOG\Items\MulticastSession'))
    ->getDefaultProperties()['databaseFields'];
$t->check('family is a multicastsession field', 'msFamily' === ($fields['family'] ?? null));

// The reuse lookup in createImagePackage() is the one that uses it.
$src = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Items/Host.php'
);
$t->check(
    'createImagePackage() looks the reusable session up through the filter',
    1 === preg_match(
        "/Route::getList\(\s*'multicastsession',\s*self::reuseSessionFilter\(/",
        $src
    )
);

$t->finish();
