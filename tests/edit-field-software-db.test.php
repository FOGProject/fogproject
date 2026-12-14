<?php
/**
 * Every tag on a software edit input names the column the input writes
 * (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time, with
 * the three boxes checked and unchecked:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column. The
 *   version policy select AND the pinned version text both declare `version`
 *   and each writes exactly it;
 * - under the pinned policy both inputs are visible, so a page finds TWO
 *   declared inputs for `version` and names none (the safe fallback). Under
 *   latest or any, the text sits in a d-none section and the select is the
 *   one declared input. This test asserts both shapes of the markup, and
 *   what each policy writes;
 * - a stale baseline is refused with a 409 that writes nothing.
 *
 * Software has no opt-out, and the page reads no write before save() on its
 * General tab.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_software_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-software-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field software DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('software');
$t = new FogChecks();

/**
 * The real software page, stubbed as EfdPageStub says.
 */
class EfsPage extends \FOG\Pages\SoftwareManagement
{
    use EfdPageStub;
}

/**
 * Seed software 1.
 *
 * @param \PDO   $pdo     the connection
 * @param bool   $checked the three boxes
 * @param string $version the stored version column
 * @param bool   $nulls   store swDetectValue and swReturnCodes as NULL, the
 *                        state of a row from before #2804
 *
 * @return void
 */
function efsSeed(\PDO $pdo, $checked, $version, $nulls = false)
{
    efdClear($pdo, ['software', 'snapins']);
    // Two snapins, so the install and uninstall selects have an option to
    // move to. They are enabled, so the page offers them.
    foreach ([1, 2] as $sid) {
        $pdo->exec(
            'INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sEnabled`)'
            . " VALUES ($sid, 'efsnapin$sid', 'a$sid.sh', 1)"
        );
    }
    // swDetectValue is stored as '' (the column default is NULL): the page
    // posts '' for an empty rule, so a NULL would read as a write (#2804).
    $q = $pdo->prepare(
        'INSERT INTO `software` (`swID`, `swName`, `swDesc`, `swBackend`, `swPackage`, `swVersion`, `swState`,'
        . ' `swSource`, `swArgs`, `swTimeout`, `swReturnCodes`, `swEnabled`, `swStopSnapins`, `swCache`,'
        . ' `swDetectValue`)'
        . " VALUES (1, 'efsoft', 'original description', 'choco', 'efpackage', ?, 'present', 'efsource',"
        . " 'efargs', 600, '0=success', ?, ?, ?, '')"
    );
    $q->execute([$version, (int)$checked, (int)$checked, (int)$checked]);
    if ($nulls) {
        $pdo->exec('UPDATE `software` SET `swDetectValue` = NULL, `swReturnCodes` = NULL WHERE `swID` = 1');
    }
}

$cfg = [
    'label' => 'software',
    'class' => EfsPage::class,
    'node' => 'software',
    'tab' => 'software-general',
    'model' => 'Software',
    'optClass' => 'Software',
    'table' => 'software',
    'idCol' => 'swID',
    'names' => [
        'software', 'description', 'backend', 'package', 'versionPolicy', 'version', 'state',
        'source', 'args', 'timeout', 'returnCodes', 'isEnabled', 'stopSnapins', 'cache',
        // The snapin backend inputs (#2804).
        'installSnapin', 'uninstallSnapin', 'detectType', 'detectValue', 'revision'
    ],
    // The backend must take a pin; the timeout and the revision are numbers.
    'known' => [
        'backend' => 'winget',
        'timeout' => function ($current) {
            return (string)((int)$current + 1);
        },
        'revision' => function ($current) {
            return (string)((int)$current + 1);
        }
    ],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    // Both states pin a version, so the pinned text is posted and writes.
    'seed' => function (\PDO $pdo, $checked) {
        efsSeed($pdo, $checked, $checked ? '1.2.3' : '2.0');
    }
];
efdGeneralChecks($t, $pdo, $cfg);

/**
 * The version tags of the rendered form: the elements that carry
 * data-fog-field="version", and the version text's section.
 *
 * @param array $cfg the page's config
 *
 * @return array [tagged element names, the pinned section is hidden]
 */
function efsVersionShape(array $cfg)
{
    $form = efdGeneralForm($cfg);
    $names = [];
    foreach (efdElements($form) as $r) {
        if ('version' === $r['el']->getAttribute('data-fog-field')) {
            $names[] = $r['name'];
        }
    }
    sort($names);
    // Hidden means the `version` text input itself sits inside the
    // d-none pinned section, not only that such a section exists.
    $hidden = false;
    foreach ($form->getElementsByTagName('div') as $div) {
        $class = ' ' . $div->getAttribute('class') . ' ';
        if (false === strpos($class, ' softwareversion-pinned ')
            || false === strpos($class, ' d-none ')
        ) {
            continue;
        }
        foreach ($div->getElementsByTagName('input') as $in) {
            if ('version' === $in->getAttribute('name')) {
                $hidden = true;
            }
        }
    }
    return [$names, $hidden];
}

// ---------------------------------------------------------------------------
// The two version inputs, per policy. Pinned: both visible and both declared,
// so a page finds two inputs for `version` and names none. Latest and any:
// the text is hidden and the select is the one visible declared input.
// ---------------------------------------------------------------------------
foreach (['pinned' => '1.2.3', 'latest' => 'latest', 'any' => ''] as $policy => $stored) {
    efsSeed($pdo, true, $stored);
    list($names, $hidden) = efsVersionShape($cfg);
    $t->check(
        "version $policy: both versionPolicy and version carry data-fog-field=\"version\" [" . implode(',', $names) . ']',
        ['version', 'versionPolicy'] === $names
    );
    $t->check(
        "version $policy: the pinned text is " . ('pinned' === $policy ? 'visible' : 'hidden (d-none)'),
        ('pinned' !== $policy) === $hidden
    );
}

// What each policy writes, posted as a browser posts it: the select, and the
// text the form holds.
$expect = ['latest' => 'latest', 'any' => '', 'pinned' => '9.9.9'];
foreach (['latest', 'any', 'pinned'] as $policy) {
    efsSeed($pdo, true, '1.2.3');
    $rendered = efdDefaults(efdElements(efdGeneralForm($cfg)));
    $post = ['versionPolicy' => 'any' === $policy ? '' : $policy, 'version' => '9.9.9'] + $rendered;
    $before = efdRow($pdo, 'software', 'swID');
    list($status, $error) = efdPost(EfsPage::class, 'software', 'software-general', efdBrowserPost($post));
    $after = efdRow($pdo, 'software', 'swID');
    $t->check("version policy $policy: the post saves (202) [$status $error]", 202 === $status);
    $t->check(
        "version policy $policy: writes exactly swVersion = '{$expect[$policy]}' ["
        . implode(',', efdChangedColumns($before, $after)) . ']',
        ['swVersion'] === efdChangedColumns($before, $after) && $expect[$policy] === $after['swVersion']
    );
}

// A pinned policy with no version is refused, and writes nothing.
efsSeed($pdo, true, '1.2.3');
$rendered = efdDefaults(efdElements(efdGeneralForm($cfg)));
$before = efdRow($pdo, 'software', 'swID');
list($status, $error) = efdPost(
    EfsPage::class,
    'software',
    'software-general',
    efdBrowserPost(['versionPolicy' => 'pinned', 'version' => ''] + $rendered)
);
$t->check("version pinned, empty: refused with 400 [$status $error]", 400 === $status);
$t->check(
    'version pinned, empty: nothing is written',
    [] === efdChangedColumns($before, efdRow($pdo, 'software', 'swID'))
);

// ---------------------------------------------------------------------------
// A stale baseline: another admin changes the description, this user changes
// it too. The save is refused and nothing is written. The form holds no
// secret.
// ---------------------------------------------------------------------------
efdConflictChecks($t, $cfg, efdStaleConflict($pdo, $cfg));

// A row from before #2804 holds NULL in swDetectValue and swReturnCodes. The
// page renders them empty, and a browser posts '' back with the baseline. The
// save must read '' against the NULL baseline as no change, so nothing is
// written and no 409 comes.
efsSeed($pdo, true, '1.2.3', true);
$rendered = efdDefaults(efdElements(efdGeneralForm($cfg)));
$rendered['fog_base'] = json_encode(efdBaseline(EfsPage::class, 'software'));
$before = efdRow($pdo, 'software', 'swID');
list($status, $error) = efdPost(EfsPage::class, 'software', 'software-general', efdBrowserPost($rendered));
$after = efdRow($pdo, 'software', 'swID');
$t->check(
    'NULL swDetectValue and swReturnCodes: the page as rendered saves with its baseline (202) ['
    . "$status $error]",
    202 === $status
);
$t->check(
    'NULL swDetectValue and swReturnCodes: nothing is written ['
    . implode(',', efdChangedColumns($before, $after)) . ']',
    [] === efdChangedColumns($before, $after)
    && null === $after['swDetectValue'] && null === $after['swReturnCodes']
);

// A stale `version` conflict with the policy at latest or any: the pinned text
// is hidden, so the select is the sole declared input. The other admin pins a
// version; this user moves the select to the other policy. 409, nothing written.
foreach (['latest' => ['latest', ''], 'any' => ['', 'latest']] as $policy => list($stored, $mine)) {
    $cfgVersion = [
        'label' => "software version ($policy)",
        'conflictKey' => 'version',
        'conflictInput' => 'versionPolicy',
        'conflictOther' => '7.7.7',
        'conflictMine' => $mine,
        'seed' => function (\PDO $pdo, $checked) use ($stored) {
            efsSeed($pdo, $checked, $stored);
        }
    ] + $cfg;
    ($cfgVersion['seed'])($pdo, true);
    list($names, $hidden) = efsVersionShape($cfgVersion);
    $t->check(
        "version $policy conflict: the pinned text is hidden, so the select is the sole visible declared input",
        $hidden && ['version', 'versionPolicy'] === $names
    );
    efdConflictChecks($t, $cfgVersion, efdStaleConflict($pdo, $cfgVersion));
}

$t->finish();
