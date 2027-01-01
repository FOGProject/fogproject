<?php
/**
 * Every tag on a registration profile edit input names the column the input
 * writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time, with
 * the five boxes checked (and a stored menu entry) and unchecked:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column. Four
 *   saves also drive the profile's iPXE menu entry after save() (_syncMenu):
 *   name, slug and enabled write the menu row (pxeMenu), and manageMenu
 *   writes the menu row and rpMenuID. Those are listed, not hidden
 *   ('alsoWrites');
 * - nextnumber and nextnumbershown opt out. nextnumber writes rpNextNumber by
 *   compare-and-set SQL AFTER save(), outside save()'s conflict check;
 *   nextnumbershown is a guard and writes nothing;
 * - the documented partial save: when the counter moved since the page
 *   loaded, the other fields are saved, the counter is refused with a 400,
 *   and the message says so;
 * - a stale baseline is refused with a 409 that writes nothing, and a counter
 *   change posted with it never runs.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_regprofile_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-regprofile-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field regprofile DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('regprofile');
$t = new FogChecks();

/**
 * The real registration profile page, stubbed as EfdPageStub says.
 */
class EfrPage extends \FOG\Pages\RegProfileManagement
{
    use EfdPageStub;
}

$menuSide = ['columns' => [], 'tables' => ['pxeMenu']];
$cfg = [
    'label' => 'regprofile',
    'class' => EfrPage::class,
    'node' => 'regprofile',
    'tab' => 'regprofile-general',
    'model' => 'RegProfile',
    'optClass' => 'RegProfile',
    'table' => 'regProfiles',
    'idCol' => 'rpID',
    'names' => [
        'regprofile', 'slug', 'description', 'mask', 'nextnumber', 'nextnumbershown',
        'imageID', 'productKey', 'deploy', 'shutdown', 'enabled', 'manageMenu'
    ],
    // The mask needs its star, the slug its pattern, the counter a number.
    'known' => [
        'mask' => 'EF-**',
        'slug' => 'efprofile-changed',
        'nextnumber' => function ($current) {
            return (string)((int)$current + 10);
        },
        // The guard is posted as it was rendered: the counter has not moved.
        'nextnumbershown' => function ($current) {
            return $current;
        }
    ],
    // The save also drives the menu entry the profile owns.
    'alsoWrites' => [
        'name' => $menuSide,
        'slug' => $menuSide,
        'enabled' => $menuSide,
        'manageMenu' => ['columns' => ['rpMenuID'], 'tables' => ['pxeMenu']]
    ],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    // The profile owns its menu entry, so the conflict test can see it kept.
    'conflictChecked' => true,
    // true: the five boxes are ticked, image 1 is set and the profile owns its
    // menu entry (as a save leaves it). false: none of these.
    'seed' => function (\PDO $pdo, $checked) {
        efdClear($pdo, ['regProfiles', 'regProfileGroups', 'images', 'pxeMenu']);
        $pdo->exec(
            "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`) VALUES"
            . " (1, 'efimage1', 'efimage1', 1, 1), (2, 'efimage2', 'efimage2', 1, 1)"
        );
        $pdo->exec(
            'INSERT INTO `regProfiles` (`rpID`, `rpName`, `rpSlug`, `rpDesc`, `rpMask`, `rpNextNumber`,'
            . ' `rpImageID`, `rpProductKey`, `rpDeploy`, `rpShutdown`, `rpEnabled`, `rpManageMenu`, `rpMenuID`) VALUES'
            . " (1, 'efprofile', 'efprofile', 'original description', 'EF-***', 7, "
            . ($checked ? '1, 1, 1, 1, 1, 1, 1' : 'NULL, 0, 0, 0, 0, 0, NULL') . ')'
        );
        if ($checked) {
            // The entry a save would have made for this profile.
            $pdo->exec(
                "INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeParams`, `pxeArgs`, `pxeRegOnly`)"
                . " VALUES (1, 'fog.reg.efprofile', 'Register: efprofile', '',"
                . " 'mode=autoreg regprofile=efprofile', " . \FOG\Items\RegProfile::MENU_NOT_REGISTERED . ')'
            );
        }
    }
];

efdGeneralChecks($t, $pdo, $cfg);

/**
 * The counter of profile 1.
 *
 * @param \PDO $pdo the connection
 *
 * @return int
 */
function efrCounter(\PDO $pdo)
{
    return (int)$pdo->query('SELECT `rpNextNumber` FROM `regProfiles` WHERE `rpID` = 1')->fetchColumn();
}

// ---------------------------------------------------------------------------
// The counter by itself: a changed box moves rpNextNumber after save(), by
// compare-and-set against the value the page showed.
// ---------------------------------------------------------------------------
($cfg['seed'])($pdo, true);
$rendered = efdDefaults(efdElements(efdGeneralForm($cfg)));
$t->check(
    'nextnumber: the page shows the stored counter and its guard [' . ($rendered['nextnumber'] ?? '?') . '/' . ($rendered['nextnumbershown'] ?? '?') . ']',
    '7' === ($rendered['nextnumber'] ?? null) && '7' === ($rendered['nextnumbershown'] ?? null)
);
list($status, $error) = efdPost(EfrPage::class, 'regprofile', 'regprofile-general', efdBrowserPost(['nextnumber' => '40'] + $rendered));
$t->check("nextnumber: a changed box saves (202) [$status $error]", 202 === $status);
$t->check('nextnumber: the counter moved to 40 [' . efrCounter($pdo) . ']', 40 === efrCounter($pdo));

// ---------------------------------------------------------------------------
// The documented partial save. A registration moves the counter after the
// page loaded. This user changes the description AND the counter: the other
// fields are saved, the counter is refused (400), and the message says so.
// ---------------------------------------------------------------------------
($cfg['seed'])($pdo, true);
$stale = efdBaseline(EfrPage::class, 'regprofile');
$rendered = efdDefaults(efdElements(efdGeneralForm($cfg)));
$pdo->exec('UPDATE `regProfiles` SET `rpNextNumber` = 9 WHERE `rpID` = 1');
$post = ['description' => 'saved with the refused counter', 'nextnumber' => '50', 'fog_base' => json_encode($stale)] + $rendered;
list($status, $error) = efdPost(EfrPage::class, 'regprofile', 'regprofile-general', efdBrowserPost($post));
$t->check("split: the answer is 400, not 409 or 202 [$status $error]", 400 === $status);
$t->check(
    'split: the message says the other fields were saved and the number was not',
    false !== strpos($error, 'The other fields were saved. The next number was not.')
    && false !== strpos($error, 'It is now 9')
);
$t->check(
    'split: the description is saved',
    'saved with the refused counter' === $pdo->query('SELECT `rpDesc` FROM `regProfiles` WHERE `rpID` = 1')->fetchColumn()
);
$t->check('split: the counter is the value the registration left (9) [' . efrCounter($pdo) . ']', 9 === efrCounter($pdo));

// A hand-built guard that is not a number is refused before anything is saved.
($cfg['seed'])($pdo, true);
$rendered = efdDefaults(efdElements(efdGeneralForm($cfg)));
$before = efdRow($pdo, 'regProfiles', 'rpID');
list($status, $error) = efdPost(
    EfrPage::class,
    'regprofile',
    'regprofile-general',
    efdBrowserPost(['description' => 'must not be saved', 'nextnumbershown' => 'abc'] + $rendered)
);
$t->check("guard: a non-number guard answers 400 [$status $error]", 400 === $status);
$t->check(
    'guard: nothing is saved',
    [] === efdChangedColumns($before, efdRow($pdo, 'regProfiles', 'rpID'))
);

// ---------------------------------------------------------------------------
// A stale baseline: another admin changes the description, this user changes
// it too AND posts a new counter. The save is refused (409), and the counter
// change after save() never runs. The profile form holds no secret.
// ---------------------------------------------------------------------------
$result = efdStaleConflict($pdo, $cfg, ['nextnumber' => '99']);
efdConflictChecks($t, $cfg, $result);
$t->check(
    'conflict: the counter the other admin left is untouched [' . efrCounter($pdo) . ']',
    7 === efrCounter($pdo)
);
$t->check(
    'conflict: the menu entry is untouched',
    'fog.reg.efprofile' === $pdo->query('SELECT `pxeName` FROM `pxeMenu` WHERE `pxeID` = 1')->fetchColumn()
);

// ---------------------------------------------------------------------------
// A stale baseline on productKey, the one declared key whose name matches the
// credential pattern ("key"). Redaction exempts it for this class, because it
// is a 0/1 flag: the 409 entry must show yours and theirs, and carry no
// `secret` flag. A 0/1 flag cannot clash by itself: a save is refused only when
// the other admin's value differs from BOTH the page's and this user's, and a
// box has two values. So the other admin (the REST API takes any integer here)
// stores 2, while the page showed 0 and this user ticks the box (1).
// ---------------------------------------------------------------------------
$t->check(
    'productKey: Redaction exempts regprofile.productkey and does not treat it as sensitive',
    in_array('productkey', \FOG\Auth\Redaction::$patternExempt['regprofile'] ?? [], true)
    && !\FOG\Auth\Redaction::isSensitive('RegProfile', 'productKey')
);
$cfgKey = [
    'label' => 'regprofile productKey',
    'conflictKey' => 'productKey',
    'conflictInput' => 'productKey',
    'conflictOther' => '2',
    'conflictMine' => '1',
    'conflictChecked' => false
] + $cfg;
$result = efdStaleConflict($pdo, $cfgKey);
efdConflictChecks($t, $cfgKey, $result);
$entry = null;
foreach ((array)(json_decode($result['body'], true)['conflicts'] ?? []) as $c) {
    if ('productKey' === ($c['field'] ?? '')) {
        $entry = $c;
    }
}
$t->check('productKey conflict: the body carries a productKey entry', null !== $entry);
$t->check(
    'productKey conflict: the entry has no secret flag [' . json_encode($entry) . ']',
    null !== $entry && !array_key_exists('secret', $entry)
);
$t->check(
    "productKey conflict: yours is '1' and theirs is '2', both shown as plain values [" . json_encode($entry) . ']',
    null !== $entry && '1' === ($entry['yours'] ?? null) && '2' === ($entry['theirs'] ?? null)
);

$t->finish();
