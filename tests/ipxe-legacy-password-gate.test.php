<?php
/**
 * Who learns whether an iPXE menu item has a password (#2260).
 *
 * The script check warns about a password check left in an item's script
 * when the menu password is on. The check is reachable with ipxe.view, but
 * the page shows an item's password state only to ipxe.edit holders. So
 * IpxeManagement::_passwordOn() must answer false for anyone else, even for
 * an item that has a password. This pins that gate, and that a stored or a
 * new password turns the warning on for an editor.
 *
 * Usage: php tests/ipxe-legacy-password-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('ipxe-legacy-password-gate');
$db = FogTestHarness::fakeDb();

use FOG\Items\User;

$t = new FogChecks();

// Item 5 has a password; item 6 does not.
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'pxeMenuPasswords')) {
        return [['pmpMenuID' => 5]];
    }
    return null;
};

$user = (new User())->set('id', 7)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}

/**
 * Ask _passwordOn() as user 7 holding the given permissions.
 *
 * @param array $perms       the permissions user 7 holds
 * @param int   $ownID       the item
 * @param bool  $newPassword whether the form carries a new password
 *
 * @return bool
 */
function passwordOn(array $perms, $ownID, $newPassword)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
    return FogTestHarness::callStatic(
        'IpxeManagement',
        '_passwordOn',
        [$ownID, $newPassword]
    );
}

$t->check(
    'a viewer is not told that an item has a password',
    false === passwordOn(['ipxe.view'], 5, false)
);
$t->check(
    'a viewer who posts the new-password flag still gets no answer',
    false === passwordOn(['ipxe.view', 'ipxe.create'], 0, true)
);
$t->check(
    'an editor gets the stored password state',
    true === passwordOn(['ipxe.view', 'ipxe.edit'], 5, false)
);
$t->check(
    'an editor gets false for an item with no password',
    false === passwordOn(['ipxe.view', 'ipxe.edit'], 6, false)
);
$t->check(
    'a new password turns it on for an editor, on a new item too',
    true === passwordOn(['ipxe.edit'], 0, true)
);

$t->finish();
