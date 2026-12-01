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

use FOG\Items\PXEMenuOptions;
use FOG\Items\User;

$t = new FogChecks();

// Item 5 has a password; item 6 does not. $storedParams is item 5's
// stored script, for the read of the stored item.
$storedParams = '';
// Every pxeMenu column, from the model's own field list, so a load fills
// each field.
$fields = new \ReflectionProperty(PXEMenuOptions::class, 'databaseFields');
$fields->setAccessible(true);
$pxeColumns = array_fill_keys(array_values($fields->getValue(new PXEMenuOptions())), '');
$db->responder = function ($sql, $params) use (&$storedParams, $pxeColumns) {
    if (false !== strpos($sql, 'pxeMenuPasswords')) {
        return [['pmpMenuID' => 5]];
    }
    // FOGController::load() fetches one row, not a list of rows.
    if (false !== strpos($sql, 'pxeMenu')) {
        return array_merge(
            $pxeColumns,
            ['pxeID' => 5, 'pxeName' => 'item5', 'pxeParams' => $storedParams]
        );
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

/**
 * Run the save decision as an editor: the checks found, then the refusal.
 *
 * Item 5 has a password; item 6 does not. The stored-password flag and the
 * stored script are passed in here; storedDecision() below runs the store
 * read itself.
 *
 * @param string $script       the posted params
 * @param bool   $submenu      whether the item is a submenu
 * @param bool   $confirmed    whether the keep box is ticked
 * @param int    $ownID        the item, 0 for a new one
 * @param bool   $newPassword  whether the form carries a new password
 * @param string $storedScript the item's stored params (item 5 only)
 *
 * @return string the refusal, or '' to save
 */
function legacyRefusal(
    $script,
    $submenu,
    $confirmed,
    $ownID = 5,
    $newPassword = false,
    $storedScript = ''
) {
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => ['ipxe.edit']]);
    $found = FogTestHarness::callStatic(
        'IpxeManagement',
        '_legacyPasswordFound',
        [$ownID, $script, $submenu, $newPassword]
    );
    $undecided = FogTestHarness::callStatic(
        'IpxeManagement',
        '_newLegacyChecks',
        [$script, $found, 5 === $ownID, $storedScript]
    );
    return FogTestHarness::callStatic(
        'IpxeManagement',
        '_legacyPasswordRefusal',
        [$undecided, $confirmed]
    );
}

// Saving a kept password check is a decision, not a warning (#2260).
$legacy = "login && goto validate || goto return\n:validate\n"
    . 'iseq ${password} s3cret && goto MENU1 || goto return' . "\n";
$refused = legacyRefusal($legacy, false, false);
$t->check(
    'an unconfirmed password check in the script refuses the save',
    '' !== $refused
);
$t->check(
    'the refusal names lines 1 and 3, never the compared value',
    false !== strpos($refused, '1, 3') && false === strpos($refused, 's3cret')
);
$t->check(
    'the ticked box lets the save go on',
    '' === legacyRefusal($legacy, false, true)
);
$t->check(
    'a submenu is not refused: its params never run',
    '' === legacyRefusal($legacy, true, false)
);
$t->check(
    'an item with no password is not refused',
    '' === legacyRefusal($legacy, false, false, 6)
);
$t->check(
    'a new item with a new password is refused, unconfirmed',
    '' !== legacyRefusal($legacy, false, false, 0, true)
);
$t->check(
    'a new item with no password is not refused',
    '' === legacyRefusal($legacy, false, false, 0, false)
);
$t->check(
    'one line reads "on line 1", not "on lines 1"',
    false !== strpos(legacyRefusal('iseq ${password} x', false, false), 'on line 1,')
);
$t->check(
    'a line with both login and iseq is named once',
    false !== strpos(
        legacyRefusal('login && iseq ${password} x && goto a || goto b', false, false),
        'on line 1,'
    )
);
// The decision is asked once, when the conflict is new: the stored item is
// the record of the last decision.
$t->check(
    'a kept check saved again unchanged is not asked again',
    '' === legacyRefusal($legacy, false, false, 5, false, $legacy)
);
$t->check(
    'a kept check moved or indented is not new',
    '' === legacyRefusal("\n  " . $legacy, false, false, 5, false, $legacy)
);
$moreLegacy = $legacy . 'iseq ${password} other && goto MENU1' . "\n";
$addedRefusal = legacyRefusal($moreLegacy, false, false, 5, false, $legacy);
$t->check(
    'a check line added to a kept script is asked, and only it is named',
    false !== strpos($addedRefusal, 'on line 4,')
);
$t->check(
    'a check on an item with a password, but not in its stored script, is asked',
    '' !== legacyRefusal($legacy, false, false, 5, false, "goto MENU\n")
);
$t->check(
    'turning the password on asks, even when the script is unchanged',
    '' !== legacyRefusal($legacy, false, false, 6, true, $legacy)
);
/**
 * Run _undecidedLegacyPassword(), which reads the store, as an editor.
 *
 * @param int    $ownID  the item
 * @param string $script the posted params
 *
 * @return array the checks that need a decision
 */
function storedDecision($ownID, $script)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => ['ipxe.edit']]);
    $found = FogTestHarness::callStatic(
        'IpxeManagement',
        '_legacyPasswordFound',
        [$ownID, $script, false, false]
    );
    return FogTestHarness::callStatic(
        'IpxeManagement',
        '_undecidedLegacyPassword',
        [$ownID, $script, $found]
    );
}
$storedParams = $legacy;
$t->check(
    'the store read: item 5 already keeps this check, so nothing to decide',
    [] === storedDecision(5, $legacy)
);
$storedParams = "goto MENU\n";
$t->check(
    'the store read: item 5 does not keep it yet, so both lines need a decision',
    [1, 3] === array_column(storedDecision(5, $legacy), 'line')
);
$t->check(
    'a script with no password check is not refused',
    '' === legacyRefusal("goto MENU\n", false, false)
);

$t->finish();
