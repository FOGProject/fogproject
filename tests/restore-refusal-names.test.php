<?php
/**
 * A refused restore names the field, never the column or the table (#4384).
 *
 * "Not restored: user #4 (lab) already uses the saved uName." ended with a
 * column name. The two helpers of the three refusal messages give the name of
 * the field and the class of the table, and a plain word when there is none.
 * _checkPluginConflict() is driven to its message, with and without scope.
 *
 * Usage: php tests/restore-refusal-names.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\RowSnapshot;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('restore-refusal-names');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$is = static function ($label, $want, $got) use ($t) {
    $t->check("$label: want '$want', got '$got'", $want === $got);
};
$fields = static function ($table, array $columns) {
    return FogTestHarness::callStatic(RowSnapshot::class, '_refusalFields', [$table, $columns]);
};
$type = static function ($table) {
    return FogTestHarness::callStatic(RowSnapshot::class, '_refusalType', [$table]);
};

$is('the name of a user', 'name', $fields('users', ['uName']));
$is('the path of an image', 'path', $fields('images', ['imagePath']));
$is('the MAC of a host', 'MAC address', $fields('hostMAC', ['hmMAC']));
$is('a field with no word of its own', 'slug', $fields('regProfiles', ['rpSlug']));
$is('a column with no field', 'value', $fields('sites', ['siteCatchAll']));
$is('a key of two columns', 'name, value', $fields('users', ['uName', 'uNoField']));
$is('a table with no class', 'value', $fields('noSuchTable', ['nsName']));

$is('the type of a user', 'user', $type('users'));
$is('the type of a table with no class', 'a saved link', $type('noSuchTable'));
$is(
    'the notes of a restore that worked keep their type',
    'user noSuchTable',
    FogTestHarness::callStatic(RowSnapshot::class, '_label', ['users']) . ' '
        . FogTestHarness::callStatic(RowSnapshot::class, '_label', ['noSuchTable'])
);

// The message itself. The holder of the name is user 4.
$db->responder = static function ($sql) {
    return false === strpos($sql, 'FOR UPDATE') ? null : [['uId' => 4, 'uName' => 'lab']];
};
$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
// Puts every object outside the scope of a user without '*'.
FogTestHarness::setStatic('HookManager', 'knownEvents', ['OBJECT_SCOPE_CHECK' => true]);
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function (array $args) {
        $args['allowed'] = false;
    }
);
$refusal = static function (array $perms) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $keys = [['column' => 'uName', 'prefix' => null]];
    try {
        FogTestHarness::callStatic(
            RowSnapshot::class,
            '_checkPluginConflict',
            ['users', ['uId' => 9, 'uName' => 'lab'], null, $keys]
        );
    } catch (\RuntimeException $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
    return 'no refusal';
};
$is('a user who may see the holder', '409 Not restored: user #4 (lab) already uses the saved name.', $refusal(['*']));
$is('a user who may not', '409 A live record conflicts with this snapshot.', $refusal(['user.view']));

$t->finish();
