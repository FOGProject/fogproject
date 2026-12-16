<?php
/**
 * Every tag on an iPXE menu edit input names the column the input writes
 * (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time. For the
 * tab form of the iPXE menu edit page, on two fixtures (a submenu that is the
 * default, has a hotkey and is limited to a network, and a top level entry
 * with none of those):
 *
 * - the form as rendered is posted: it writes nothing, to the row, to the
 *   sibling entry or to any other table;
 * - for each element that carries data-fog-field, the form is posted with that
 *   one element changed, and the raw SQL of the edited row must show that
 *   exactly the tagged column changed;
 * - for each element that carries data-fog-no-field, the same, and the edited
 *   row must not change at all. The menu password and the networks write
 *   their own tables (the password store, the scope links).
 *
 * Making an entry the default clears the default of every other entry. That
 * is a write to the SIBLING row, not to the edited row, so the edited row is
 * checked on its own and the sibling write is asserted apart.
 *
 * Two inputs are built by the page script, not by the server: clearpassword
 * (Remove password) and keeplegacypassword (the box that keeps a password check
 * in the script). Each is posted here as the script posts it. Neither writes a
 * column: the first removes the stored password, and the second lets a script
 * that holds a password check be saved.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_ipxe_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-ipxe-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\PxeMenuPassword;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field ipxe DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
// The menu password is read by FOGBase::rawRequestParam(), which lives in
// FOG\Base: the fixture the shared library loads answers for FOG\Pages only.
require_once __DIR__ . '/lib/filter-input-fixture.php';
$pdo = efdBoot('ipxe');
$t = new FogChecks();

/**
 * The real iPXE menu page, stubbed as EfdPageStub says.
 */
class EfxPage extends \FOG\Pages\IpxeManagement
{
    use EfdPageStub;
}

// The model key each input name must declare.
const EFX_KEY = [
    'ipxe' => 'name',
    'description' => 'description',
    'params' => 'params',
    'options' => 'args',
    'regmenu' => 'regMenu',
    'default' => 'default',
    'hotkey' => 'hotkey',
    'keysequence' => 'keysequence',
    'displayorder' => 'order',
    'submenu' => 'submenu',
    'parentmenu' => 'parent',
    'winpe' => 'winpeID',
];
// The opt-outs: input name => the keys a change to the entry row may write.
// The password writes the password store, the networks write the scope links.
const EFX_OPTOUT = [
    'menupassword' => [],
    'networks[]' => [],
];
// The sibling tables an iPXE edit may write, apart from the pxeMenu table: the
// audit rows of a write, and for the opt-outs their own stores.
const EFX_SIBLINGS = ['history', 'auditLog', 'auditChange'];
const EFX_OPTOUT_SIBLINGS = ['history', 'auditLog', 'auditChange', 'pxeMenuPasswords', 'pxeMenuScopes'];

/**
 * The fixtures: two networks, a submenu (so the parent select has an option),
 * a top level entry that may be the default, and the edited entry. The page
 * refuses a submenu or a child entry that is the default, so the edited entry
 * is a top level entry in both fixtures.
 *
 * @param \PDO $pdo     the connection
 * @param bool $checked true: the entry is the default, has a hotkey, and is
 *                      limited to network 1; the top level sibling (id 3) is
 *                      not the default. false: the entry is none of those,
 *                      and the sibling is the default.
 *
 * @return void
 */
function efxSeed(\PDO $pdo, $checked)
{
    foreach (['pxeMenuPasswords', 'pxeMenuScopes', 'pxeMenu', 'networkScopes', 'winpeMedia'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    // Two WinPE media rows (#2914), so the WinPE select has an option to change to.
    $pdo->exec("INSERT INTO `winpeMedia` (`wpmID`, `wpmName`) VALUES (1, 'efpe1'), (2, 'efpe2')");
    $pdo->exec(
        "INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`, `nsRangeStart`,"
        . " `nsRangeEnd`) VALUES (1, 'efnet1', 'lan', '10.1.0.0', 24, '10.1.0.10', '10.1.0.20'),"
        . " (2, 'efnet2', 'lan', '10.2.0.0', 24, '10.2.0.10', '10.2.0.20')"
    );
    $on = $checked ? 1 : 0;
    $q = $pdo->prepare(
        'INSERT INTO `pxeMenu` (`pxeID`, `pxeName`, `pxeDesc`, `pxeParams`, `pxeRegOnly`, `pxeArgs`,'
        . ' `pxeDefault`, `pxeHotKeyEnable`, `pxeKeySequence`, `pxeOrder`, `pxeParentID`, `pxeSubmenu`)'
        . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $q->execute([1, 'efmenu', 'original description', 'echo hello', 0, 'debug', $on, $on, 'w', 5, null, 0]);
    // A submenu: the parent select offers it.
    $q->execute([2, 'efsubmenu', 'a submenu', 'echo sub', 0, '', 0, 0, '', 6, null, 1]);
    // A top level entry: the default when the edited entry is not.
    $q->execute([3, 'efsibling', 'sibling', 'echo sibling', 0, '', 1 - $on, 0, '', 7, null, 0]);
    if ($checked) {
        $pdo->exec('INSERT INTO `pxeMenuScopes` (`pmsMenuID`, `pmsScopeID`) VALUES (1, 1)');
    }
}

/**
 * The rows of the other entries, raw.
 *
 * @param \PDO $pdo the connection
 *
 * @return array id => row
 */
function efxSiblingRows(\PDO $pdo)
{
    $out = [];
    foreach ($pdo->query('SELECT * FROM `pxeMenu` WHERE `pxeID` > 1')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $out[(int)$row['pxeID']] = $row;
    }
    return $out;
}

/**
 * The columns that changed on the other entries, as id => columns. An entry
 * that did not change is left out.
 *
 * @param array $before efxSiblingRows() before
 * @param array $after  efxSiblingRows() after
 *
 * @return array
 */
function efxSiblingChanges(array $before, array $after)
{
    $out = [];
    foreach ($after as $id => $row) {
        $changed = efdChangedColumns($before[$id] ?? [], $row);
        if ($changed) {
            $out[$id] = $changed;
        }
    }
    return $out;
}

/**
 * Run one post on a fresh fixture and read what changed.
 *
 * @param \PDO   $pdo      the connection
 * @param bool   $checked  the fixture
 * @param array  $post     the POST fields
 * @param bool   $password true: the entry has a menu password first
 *
 * @return array [status, error, changed columns, changed sibling-entry
 *               columns, changed other tables]
 */
function efxPost(\PDO $pdo, $checked, array $post, $password = false)
{
    efxSeed($pdo, $checked);
    if ($password) {
        PxeMenuPassword::set(1, 'efpassword', 1);
    }
    $before = efdRow($pdo, 'pxeMenu', 'pxeID');
    $sibling = efxSiblingRows($pdo);
    $others = efdSiblings($pdo, 'pxeMenu');
    list($status, $error) = efdPost(EfxPage::class, 'ipxe', 'ipxe-general', efdBrowserPost($post));
    return [
        $status,
        $error,
        efdChangedColumns($before, efdRow($pdo, 'pxeMenu', 'pxeID')),
        efxSiblingChanges($sibling, efxSiblingRows($pdo)),
        efdSiblingDiff($others, efdSiblings($pdo, 'pxeMenu'))
    ];
}

/**
 * The general form of the rendered page.
 *
 * @param bool $password true: render with a menu password set
 *
 * @return \DOMElement|null
 */
function efxForm($password = false)
{
    if ($password) {
        PxeMenuPassword::set(1, 'efpassword', 1);
    }
    foreach (efdForms(efdParse(efdRender(EfxPage::class, 'ipxe')), 'ipxe') as list($tab, $form)) {
        if ('ipxe-general' === $tab) {
            return $form;
        }
    }
    return null;
}

$map = efdKeys('PXEMenuOptions');
// One throwaway post first, so the first request's own writes (a hook event
// row) are not an edit's.
efxSeed($pdo, true);
$warm = efxForm();
if (null !== $warm) {
    efxPost($pdo, true, efdDefaults(efdElements($warm)));
}
// And the default box turned on, which fires the make-sole-default event.
efxSeed($pdo, false);
$warm = efxForm();
if (null !== $warm) {
    efxPost($pdo, false, efdDefaults(efdElements($warm)) + ['default' => 'on']);
}

// A value the page accepts, per name.
$known = [
    'ipxe' => 'efmenu-changed',
    'description' => 'changed description',
    'params' => 'echo changed',
    'options' => 'debug changed',
    'keysequence' => 'x',
    'displayorder' => function ($current) {
        return (string)((int)$current + 1);
    },
    'menupassword' => 'efpassword2',
];

foreach ([true, false] as $checked) {
    $state = $checked ? 'default on' : 'default off';
    efxSeed($pdo, $checked);
    $form = efxForm();
    $t->check("$state: the page has a general form", null !== $form);
    if (null === $form) {
        continue;
    }
    $rows = efdElements($form);

    // 1. The form as rendered writes nothing, anywhere.
    list($status, $error, $changed, $sib, $other) = efxPost($pdo, $checked, efdDefaults($rows));
    $t->check(
        "$state: the form as rendered saves (202) and writes nothing"
        . ($changed ? ' [wrote ' . implode(',', $changed) . ']' : '')
        . ('' !== $error ? " [$status $error]" : ''),
        202 === $status && [] === $changed
    );
    $t->check(
        "$state: the form as rendered writes no sibling entry and no other table"
        . ($sib ? ' [sibling ' . json_encode($sib) . ']' : '')
        . ($other ? ' [' . implode(',', $other) . ']' : ''),
        [] === $sib && [] === array_diff($other, EFX_SIBLINGS)
    );

    // 2. Each element.
    $seenNames = [];
    foreach ($rows as $i => $r) {
        $el = $r['el'];
        $seenNames[$r['name']] = true;
        $tag = $el->hasAttribute('data-fog-field') ? $el->getAttribute('data-fog-field') : null;
        $optout = $el->hasAttribute('data-fog-no-field');
        $label = "$state: changing " . $r['name'];
        if (null === $tag && !$optout) {
            $t->check("$label: the element carries neither tag", false);
            continue;
        }
        $post = efdChanged($rows, $i, $known);
        list($status, $error, $changed, $sib, $other) = efxPost($pdo, $checked, $post);
        $shown = ' [' . ($changed ? implode(',', $changed) : 'nothing') . ('' !== $error ? ", $status $error" : '') . ']';
        if ($checked && in_array($r['name'], ['submenu', 'parentmenu'], true)) {
            // The page refuses a default entry that is a submenu or has a
            // parent, so the default fixture cannot prove these two. The
            // other fixture does. Here the refusal must write nothing.
            $t->check(
                "$label: the page refuses it while the entry is the default, and writes nothing$shown",
                400 === $status && [] === $changed && [] === $sib
            );
            continue;
        }
        if (null !== $tag) {
            $want = efdColumns([$tag], $map);
            $t->check("$label writes exactly " . implode(',', $want) . " ($tag)$shown", 202 === $status && $want === $changed);
            $t->check(
                "$label: the tag is the one this test expects for the name",
                (EFX_KEY[$r['name']] ?? null) === $tag
            );
        } else {
            $t->check(
                "$label (opt-out) leaves the entry row unchanged$shown",
                isset(EFX_OPTOUT[$r['name']]) && 202 === $status && [] === $changed
            );
        }
        // The sibling entry: only the default box, turned on, clears the
        // other default. Nothing else touches it.
        $wantSibling = ('default' === $r['name'] && !$checked) ? [3 => ['pxeDefault']] : [];
        $t->check(
            "$label: the sibling entry " . ($wantSibling ? 'loses its default flag, and only that' : 'is untouched')
            . ($sib ? ' [' . json_encode($sib) . ']' : ''),
            $wantSibling === $sib
        );
        $allowedOther = null === $tag ? EFX_OPTOUT_SIBLINGS : EFX_SIBLINGS;
        $t->check(
            "$label writes no other table but " . implode(',', $allowedOther) . ($other ? ' [' . implode(',', $other) . ']' : ''),
            [] === array_diff($other, $allowedOther)
        );
    }
    foreach (array_merge(array_keys(EFX_KEY), array_keys(EFX_OPTOUT)) as $name) {
        $t->check("$state: the general form posts an element named $name", isset($seenNames[$name]));
    }
}

// 3. The two opt-outs write the store they own, and nothing else.
efxSeed($pdo, true);
$defaults = efdDefaults(efdElements(efxForm()));
list($status, $error, $changed, , $other) = efxPost($pdo, true, ['menupassword' => 'efpassword2'] + $defaults);
$t->check(
    'menupassword: a typed password writes the password store, and no column'
    . ('' !== $error ? " [$status $error]" : '') . ($changed ? ' [' . implode(',', $changed) . ']' : ''),
    202 === $status && [] === $changed && in_array('pxeMenuPasswords', $other, true)
);
list($status, $error, $changed, , $other) = efxPost($pdo, true, ['networks[]' => ['2']] + $defaults);
$t->check(
    'networks: a changed network writes the scope links, and no column'
    . ('' !== $error ? " [$status $error]" : '') . ($changed ? ' [' . implode(',', $changed) . ']' : ''),
    202 === $status && [] === $changed && in_array('pxeMenuScopes', $other, true)
);

// 4. The inputs the page script builds, posted as the script posts them.
// Remove password: the stored password goes, and no column changes.
list($status, $error, $changed, , $other) = efxPost($pdo, true, $defaults + ['clearpassword' => '1'], true);
$left = (int)$pdo->query('SELECT COUNT(*) FROM `pxeMenuPasswords` WHERE `pmpMenuID` = 1')->fetchColumn();
$t->check(
    'clearpassword: removes the stored password and writes no column'
    . ('' !== $error ? " [$status $error]" : '') . ($changed ? ' [' . implode(',', $changed) . ']' : ''),
    202 === $status && 0 === $left && [] === $changed
);
$t->check(
    'clearpassword: writes no table but the password store and the audit row [' . implode(',', $other) . ']',
    [] === array_diff($other, EFX_OPTOUT_SIBLINGS)
);
// The keep box: with a password set, a script that checks a password itself
// is refused unless the box is ticked. The box writes no column of its own.
$legacy = $defaults;
$legacy['params'] = "echo hello\nlogin";
list($status, , $changed) = efxPost($pdo, true, $legacy, true);
$t->check(
    'keeplegacypassword: without the box a script with a password check is refused and nothing is written',
    202 !== $status && [] === $changed
);
list($status, $error, $changed, , $other) = efxPost($pdo, true, $legacy + ['keeplegacypassword' => '1'], true);
$t->check(
    'keeplegacypassword: with the box the save writes exactly pxeParams (the params tag), no more'
    . ('' !== $error ? " [$status $error]" : '') . ($changed ? ' [' . implode(',', $changed) . ']' : ''),
    202 === $status && ['pxeParams'] === $changed
);
$t->check(
    'keeplegacypassword: writes no table but the audit row [' . implode(',', $other) . ']',
    [] === array_diff($other, EFX_SIBLINGS)
);

// 5. With a menu password set, the form still round-trips and the password
// field still opts out.
efxSeed($pdo, true);
PxeMenuPassword::set(1, 'efpassword', 1);
$withPassword = efxForm();
$pwRows = null === $withPassword ? [] : efdElements($withPassword);
$t->check('password set: the page has a general form', null !== $withPassword);
list($status, $error, $changed) = efxPost($pdo, true, efdDefaults($pwRows), true);
$t->check(
    'password set: the form as rendered saves (202) and writes nothing'
    . ($changed ? ' [' . implode(',', $changed) . ']' : '') . ('' !== $error ? " [$status $error]" : ''),
    202 === $status && [] === $changed
);
$passwordOptOut = false;
foreach ($pwRows as $r) {
    if ('menupassword' === $r['name']) {
        $passwordOptOut = $r['el']->hasAttribute('data-fog-no-field') && !$r['el']->hasAttribute('data-fog-field');
    }
}
$t->check('password set: the menu password input carries the opt-out and no key', $passwordOptOut);

// 6. A refused save writes nothing else (the GH-1830 pattern). The page
// loads, another user changes the description, and this user changes it too
// and turns the default box on, adds a network and types a new menu password:
// the save is refused with a 409. The default, the password and the scope
// links are written only after a save that worked.
efxSeed($pdo, false);
PxeMenuPassword::set(1, 'efpassword', 1);
$staleBase = efdBaseline(EfxPage::class, 'ipxe');
$pdo->exec("UPDATE `pxeMenu` SET `pxeDesc` = 'changed by another user' WHERE `pxeID` = 1");
$conflictPost = [
    'description' => 'my description',
    'default' => 'on',
    'networks[]' => ['2'],
    'menupassword' => 'efpassword2',
    'fog_base' => json_encode($staleBase)
] + efdDefaults(efdElements(efxForm()));
$entryBefore = efdRow($pdo, 'pxeMenu', 'pxeID');
$siblingsBefore = efxSiblingRows($pdo);
$othersBefore = efdSiblings($pdo, 'pxeMenu');
$GLOBALS['efd_last_body'] = '';
list($status, $error) = efdPost(EfxPage::class, 'ipxe', 'ipxe-general', efdBrowserPost($conflictPost));
$body = (string)$GLOBALS['efd_last_body'];
$t->check("conflict: a stale baseline answers 409 [$status $error]", 409 === $status);
$t->check(
    'conflict: the entry row is unchanged',
    [] === efdChangedColumns($entryBefore, efdRow($pdo, 'pxeMenu', 'pxeID'))
);
$t->check(
    'conflict: the other entries, the default among them, are unchanged',
    [] === efxSiblingChanges($siblingsBefore, efxSiblingRows($pdo))
);
$othersWritten = efdSiblingDiff($othersBefore, efdSiblings($pdo, 'pxeMenu'));
$t->check(
    'conflict: the password store and the scope links are unchanged'
    . ' [' . implode(',', $othersWritten) . ']',
    !in_array('pxeMenuPasswords', $othersWritten, true) && !in_array('pxeMenuScopes', $othersWritten, true)
);
$t->check(
    'conflict: no table is written but the activity log and the failure hook event',
    [] === array_diff($othersWritten, ['history', 'hookEvents'])
);
foreach (['efpassword', 'efpassword2'] as $secret) {
    $t->check("conflict: the response body does not hold the password '$secret'", false === strpos($body, $secret));
}

$t->finish();
