<?php
/**
 * Every tag on a snapin edit input names the column the input writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time. For
 * each tab form of the snapin edit page, on two fixtures (a Windows snapin
 * with every box checked that reboots, and a snapin pack with every box
 * unchecked that runs on any OS):
 *
 * - the form as rendered is posted: it writes nothing, to the row or to any
 *   other table;
 * - for each element that carries data-fog-field, the form is posted with
 *   that one element changed, and the raw SQL of the edited row must show
 *   that exactly the tagged column changed. The one exception is the file
 *   select: a different file also resets the stored hash and size, so the
 *   page's post writes exactly file, hash and size;
 * - for each element that carries data-fog-no-field, the same, and nothing
 *   may change but the columns the page's allowlist names.
 *
 * The file upload input (type=file) is never posted here: an upload needs
 * the master storage node's SSH. It is checked only for its opt-out tag.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_snapin_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-snapin-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field snapin DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('snapin');
$t = new FogChecks();

/**
 * The real snapin page, stubbed as EfdPageStub says.
 */
class EfsPage extends \FOG\Pages\SnapinManagement
{
    use EfdPageStub;
}

// The master node answers with a list of snapin files, as a live node does.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MASTER_STORAGE_NODE',
    function ($arguments) {
        // isValid() wants every required field, so set every field.
        $node = new \FOG\Items\StorageNode();
        $prop = new \ReflectionProperty($node, 'databaseFields');
        $prop->setAccessible(true);
        foreach (array_keys((array)$prop->getValue($node)) as $key) {
            $node->set($key, 1);
        }
        $node->set('snapinfiles', ['a.sh', 'b.sh']);
        $arguments['StorageNode'] = $node;
    }
);

// The model key each input name must declare.
const EFS_KEY = [
    'snapin' => 'name',
    'description' => 'description',
    'packtype' => 'packtype',
    'rw' => 'runWith',
    'rwa' => 'runWithArgs',
    'snapinfileexist' => 'file',
    'args' => 'args',
    'protected' => 'protected',
    'isEnabled' => 'isEnabled',
    'toReplicate' => 'toReplicate',
    'isHidden' => 'hide',
    'beforeSoftware' => 'beforeSoftware',
    'os' => 'os',
    'timeout' => 'timeout',
    'returnCodes' => 'returnCodes',
    'rerunLimit' => 'rerunLimit',
];
// A tag whose post also writes more keys: the file select resets the hash and
// size of a file that is not the stored one.
const EFS_ALSO = ['file' => ['hash', 'size']];
// The opt-outs: input name => the keys a change may write.
const EFS_OPTOUT = [
    // The action radios set two columns.
    'action' => ['reboot', 'shutdown'],
    // The template picker only pre-fills fields in the browser.
    'argTypes' => [],
    // A read-only display of the built command.
    'snapincmd' => [],
    // The delete confirm box is posted to sub=delete.
    'andFile' => [],
    // An upload: the post turns it into file, hash and size. Never posted here.
    'snapinfile' => ['file', 'hash', 'size'],
];
// The sibling tables a snapin edit may write, apart from the snapins row: the
// audit row of a write. Nothing else.
const EFS_SIBLINGS = ['history'];

/**
 * The fixtures: one snapin, with a stored hash and size so a different file
 * visibly resets them.
 *
 * @param \PDO $pdo     the connection
 * @param bool $checked true: Windows, every box checked, reboots;
 *                      false: a pack for any OS, every box unchecked
 *
 * @return void
 */
function efsSeed(\PDO $pdo, $checked)
{
    $pdo->exec('DELETE FROM `snapins`');
    $q = $pdo->prepare(
        'INSERT INTO `snapins` (`sID`, `sName`, `sDesc`, `sFilePath`, `sArgs`, `sReboot`, `sRunWith`,'
        . ' `sRunWithArgs`, `snapinProtect`, `sEnabled`, `sReplicate`, `sShutdown`, `sHideLog`,'
        . ' `sTimeout`, `sPackType`, `sHash`, `sSize`, `sReturnCodes`, `sRerunLimit`,'
        . ' `sBeforeSoftware`, `sOS`) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $q->execute([
        // sReboot holds '0' for "no reboot", as the page itself stores it (a
        // legacy row holding '' is rewritten to '0' by any save).
        'efsnapin', 'original description', 'a.sh', 'args-orig', $checked ? '1' : '0', '/bin/bash',
        '-x', $checked ? 1 : 0, $checked ? 1 : 0, $checked ? 1 : 0, 0, $checked ? 1 : 0,
        30, $checked ? 0 : 1, 'stored-hash-abc', 4096, '0=success', 3,
        $checked ? 1 : 0, $checked ? 'windows' : ''
    ]);
}

/**
 * Run one post on a fresh fixture and read what changed.
 *
 * @param \PDO   $pdo     the connection
 * @param bool   $checked the fixture
 * @param string $tab     the tab id
 * @param array  $post    the POST fields
 *
 * @return array [status, error, changed columns, changed sibling tables]
 */
function efsPost(\PDO $pdo, $checked, $tab, array $post)
{
    efsSeed($pdo, $checked);
    $before = efdRow($pdo, 'snapins', 'sID');
    $siblings = efdSiblings($pdo, 'snapins');
    list($status, $error) = efdPost(EfsPage::class, 'snapin', $tab, $post);
    return [
        $status,
        $error,
        efdChangedColumns($before, efdRow($pdo, 'snapins', 'sID')),
        efdSiblingDiff($siblings, efdSiblings($pdo, 'snapins'))
    ];
}

/**
 * The columns of a list of model keys, sorted.
 *
 * @param array $keys the model keys
 * @param array $map  the model's $databaseFields
 *
 * @return array
 */
function efsColumns(array $keys, array $map)
{
    $out = [];
    foreach ($keys as $key) {
        $out[] = $map[$key];
    }
    sort($out);
    return $out;
}

/**
 * The tab forms of the rendered page, general form first.
 *
 * @return array list of [tab, \DOMElement form]
 */
function efsForms()
{
    return efdForms(efdParse(efdRender(EfsPage::class, 'snapin')), 'snapin');
}

$map = efdKeys('Snapin');
// One throwaway post first, so the first request's own writes are not an
// edit's (see the printer test).
efsSeed($pdo, true);
foreach (efsForms() as list($warmTab, $warmForm)) {
    if ('snapin-general' === $warmTab) {
        efsPost($pdo, true, $warmTab, efdDefaults(efdElements($warmForm)));
    }
}

$known = [
    'timeout' => function ($current) {
        return (string)((int)$current + 1);
    },
    'rerunLimit' => function ($current) {
        return '3' === $current ? '4' : '3';
    },
];

foreach ([true, false] as $checked) {
    $state = $checked ? 'checked' : 'unchecked';
    efsSeed($pdo, $checked);
    $doc = efdParse(efdRender(EfsPage::class, 'snapin'));

    // 1. The upload input opts out. It is a file, so the loop below skips it.
    $upload = $doc->getElementById('snapinfile');
    $t->check(
        "$state: the upload input carries the opt-out and no key",
        null !== $upload && $upload->hasAttribute('data-fog-no-field') && !$upload->hasAttribute('data-fog-field')
    );

    $forms = efdForms($doc, 'snapin');
    $general = null;
    foreach ($forms as list($tab, $form)) {
        if ('snapin-general' === $tab) {
            $general = $form;
        }
    }
    $t->check("$state: the page has a general form", null !== $general);

    // 2. Every form as rendered writes nothing.
    foreach ($forms as list($tab, $form)) {
        $rows = efdElements($form);
        list($status, $error, $changed, $sib) = efsPost($pdo, $checked, $tab, efdDefaults($rows));
        $t->check(
            "$state $tab (" . $form->getAttribute('id') . '): the form as rendered writes nothing'
            . ($changed ? ' [wrote ' . implode(',', $changed) . ']' : '')
            . ('' !== $error ? " [$status $error]" : ''),
            202 === $status && [] === $changed
        );
        $t->check(
            "$state $tab: the form as rendered writes no sibling table" . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
            [] === $sib
        );
    }
    if (null === $general) {
        continue;
    }

    // 3. Each element of the general form.
    $rows = efdElements($general);
    $seenNames = [];
    foreach ($rows as $i => $r) {
        $el = $r['el'];
        $seenNames[$r['name']] = true;
        $tag = $el->hasAttribute('data-fog-field') ? $el->getAttribute('data-fog-field') : null;
        $optout = $el->hasAttribute('data-fog-no-field');
        // A radio set has one element per option: name them by value.
        $label = "$state: changing " . $r['name']
            . ('radio' === $r['type'] ? '=' . $el->getAttribute('value') : '');
        if (null === $tag && !$optout) {
            $t->check("$label: the element carries neither tag", false);
            continue;
        }
        list($status, $error, $changed, $sib) = efsPost($pdo, $checked, 'snapin-general', efdChanged($rows, $i, $known));
        $shown = ' [' . ($changed ? implode(',', $changed) : 'nothing') . ('' !== $error ? ", $status $error" : '') . ']';
        if (null !== $tag) {
            $want = efsColumns(array_merge([$tag], EFS_ALSO[$tag] ?? []), $map);
            $t->check(
                "$label writes exactly " . implode(',', $want) . " ($tag)$shown",
                202 === $status && $want === $changed
            );
            $t->check(
                "$label: the tag is the one this test expects for the name",
                (EFS_KEY[$r['name']] ?? null) === $tag
            );
        } else {
            $allowed = isset(EFS_OPTOUT[$r['name']]) ? efsColumns(EFS_OPTOUT[$r['name']], $map) : null;
            $t->check(
                "$label (opt-out) writes nothing or only its allowlisted columns$shown",
                null !== $allowed && 202 === $status && [] === array_diff($changed, $allowed)
            );
        }
        $t->check(
            "$label writes no sibling table but the audit row" . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
            [] === array_diff($sib, EFS_SIBLINGS)
        );
    }
    foreach (array_merge(array_keys(EFS_KEY), ['action', 'argTypes', 'snapincmd', 'andFile']) as $name) {
        $t->check("$state: the general form posts an element named $name", isset($seenNames[$name]));
    }
}

// 4. The action radios are an opt-out because they write two columns: prove
// each one writes its own.
efsSeed($pdo, false);
$defaults = [];
foreach (efsForms() as list($tab, $form)) {
    if ('snapin-general' === $tab) {
        $defaults = efdDefaults(efdElements($form));
    }
}
foreach (['reboot', 'shutdown'] as $value) {
    list($status, , $changed) = efsPost($pdo, false, 'snapin-general', array_merge($defaults, ['action' => $value]));
    $t->check(
        "choosing the $value radio writes the $value column [" . implode(',', $changed) . ']',
        202 === $status && in_array($map[$value], $changed, true)
    );
}

$t->finish();
