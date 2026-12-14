<?php
/**
 * Every tag on a user group edit input names the column the input writes
 * (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column;
 * - a stale baseline is refused with a 409 that writes nothing.
 *
 * The General tab holds no opt-out. The Site tab's `site` select is a
 * separate form, listed in RATCHET_OPTOUTS (UserGroup) and not in this
 * form. The page reads no write before save().
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_usergroup_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-usergroup-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field usergroup DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('usergroup');
$t = new FogChecks();

/**
 * The real user group page, stubbed as EfdPageStub says.
 */
class EfuPage extends \FOG\Pages\UserGroupManagement
{
    use EfdPageStub;
}

$cfg = [
    'label' => 'usergroup',
    'class' => EfuPage::class,
    'node' => 'usergroup',
    'tab' => 'usergroup-general',
    'model' => 'UserGroup',
    'optClass' => 'UserGroup',
    'table' => 'userGroups',
    'idCol' => 'ugID',
    'names' => ['usergroup', 'description'],
    'states' => [true],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    'seed' => function (\PDO $pdo) {
        $pdo->exec('DELETE FROM `userGroups`');
        $pdo->exec(
            "INSERT INTO `userGroups` (`ugID`, `ugName`, `ugDesc`) VALUES (1, 'efusergroup', 'original description')"
        );
    }
];

efdGeneralChecks($t, $pdo, $cfg);

// A stale baseline: another admin changes the description, this user changes
// it too. The save is refused and nothing is written. The user group form
// holds no secret.
efdConflictChecks($t, $cfg, efdStaleConflict($pdo, $cfg));

$t->finish();
