<?php
/**
 * The notices (#3974) say that plugins need a database update only to a user who
 * can apply the update.
 *
 * The update posts to node=plugin&sub=upgrade, so the notice asks the
 * resolver that the server check uses. A user it refuses gets no notice, and
 * no plugin is read for one.
 *
 * Usage: php tests/dashboard-plugin-update-notice.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;
use FOG\Util\Notices;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('dashboard-plugin-update-notice');
$db = FogTestHarness::fakeDb();
// No image waits for a storage pool (#4190): SELECT 1 finds no row.
$db->pdo->rowFactory = static function (array $columns, int $n): ?array {
    return ['1'] === $columns ? null : FogFakePdo::defaultRow($columns, $n);
};

$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}

$t = new FogChecks();
foreach (
    [
        'view only' => [['plugin.view'], false],
        'plugin edit' => [['plugin.view', 'plugin.edit'], true],
        'full access' => [['*'], true]
    ] as $label => list($perms, $reads)
) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $db->log = [];
    // The certificate comes from the session, so no connection opens.
    $session = ['cert_expiry' => ['ts' => time(), 'validTo' => null]];
    Notices::visible(true, time(), $session);
    $read = [] !== preg_grep('/`plugins`/', $db->log);
    $t->check("$label: the plugins are read for the notice", $reads === $read);
}

$t->finish();
