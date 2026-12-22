<?php
/**
 * Every tag on an image edit input names the column the input writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time. For
 * each tab form of the image edit page, on two fixtures (every box checked,
 * and every box unchecked with no architecture):
 *
 * - the form as rendered is posted: it writes nothing, to the row or to any
 *   other table;
 * - for each element that carries data-fog-field, the form is posted with
 *   that one element changed, and the raw SQL of the edited row must show
 *   that exactly the tagged column changed;
 * - for each element that carries data-fog-no-field, the same, and nothing
 *   may change but the columns the page's allowlist names (none today).
 *
 * The page is also read whole: the only inputs that carry data-fog-field are
 * the ones the table below lists, and the Boot PIN modal's value input
 * carries neither tag (it is read-only, has no name and posts nothing).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_image_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-image-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field image DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('image');
$t = new FogChecks();

/**
 * The real image page, stubbed as EfdPageStub says.
 */
class EfiPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

// The model key each input name must declare.
const EFI_KEY = [
    'image' => 'name',
    'description' => 'description',
    'path' => 'path',
    'compression' => 'compress',
    'os' => 'osID',
    'imagetype' => 'imageTypeID',
    'imagepartitiontype' => 'imagePartitionTypeID',
    'archID' => 'archID',
    'imagemanage' => 'format',
    'isProtected' => 'protected',
    'isEnabled' => 'isEnabled',
    'toReplicate' => 'toReplicate',
    'allowRemotePull' => 'allowRemotePull',
    'archiveKeep' => 'archiveKeep',
];
// The opt-outs: input name => the columns a change may write. The delete
// confirm box is posted to sub=delete, so an edit save ignores it.
const EFI_OPTOUT = [
    'andFile' => [],
];
// The sibling tables an image edit may write, apart from the images row: the
// audit row of a write, and its image.updated webhook event (#3216). Nothing else.
const EFI_SIBLINGS = ['history', 'webhookEvents'];

/**
 * The fixtures: one image, with two of every row a select can switch to.
 *
 * @param \PDO $pdo     the connection
 * @param bool $checked true: protected, enabled, replicated, arch 1;
 *                      false: none of those, no architecture
 *
 * @return void
 */
function efiSeed(\PDO $pdo, $checked)
{
    foreach (['images', 'architectures', 'imageTypes', 'imagePartitionTypes', 'os'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Linux'), (2, 'Windows')");
    $pdo->exec(
        "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`)"
        . " VALUES (1, 'Single Disk', 'n'), (2, 'Multiple Partition', 'mps')"
    );
    $pdo->exec(
        "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`,"
        . " `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all'), (2, 'Partition Table', 'mbr')"
    );
    $pdo->exec(
        "INSERT INTO `architectures` (`archID`, `archName`, `archIsAccess`) VALUES"
        . " (1, 'x86_64', 'both'), (2, 'arm64', 'both')"
    );
    $q = $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imageDesc`, `imagePath`, `imageProtect`,'
        . ' `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageFormat`, `imageCompress`,'
        . ' `imageEnabled`, `imageReplicate`, `imageArchID`) VALUES (1, ?, ?, ?, ?, 1, 1, 1, ?, 6, ?, ?, ?)'
    );
    $q->execute([
        'efimage', 'original description', 'efimage', $checked ? 1 : 0,
        $checked ? '0' : '3', $checked ? 1 : 0, $checked ? 1 : 0, $checked ? 1 : null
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
function efiPost(\PDO $pdo, $checked, $tab, array $post)
{
    efiSeed($pdo, $checked);
    $before = efdRow($pdo, 'images', 'imageID');
    $siblings = efdSiblings($pdo, 'images');
    list($status, $error) = efdPost(EfiPage::class, 'image', $tab, $post);
    return [
        $status,
        $error,
        efdChangedColumns($before, efdRow($pdo, 'images', 'imageID')),
        efdSiblingDiff($siblings, efdSiblings($pdo, 'images'))
    ];
}

$keys = efdKeys('Image');
// One throwaway post first, so the first request's own writes are not an
// edit's (see the printer test).
efiSeed($pdo, true);
foreach (efdForms(efdParse(efdRender(EfiPage::class, 'image')), 'image') as list($warmTab, $warmForm)) {
    if ('image-general' === $warmTab) {
        efiPost($pdo, true, $warmTab, efdDefaults(efdElements($warmForm)));
    }
}

$known = [
    'compression' => function ($current) {
        return (string)((int)$current + 1);
    },
    // A whole number 0 to 100; a changed value must pass Image::save().
    'archiveKeep' => function ($current) {
        return (string)((int)$current + 1);
    },
];
$expected = array_keys(EFI_KEY);

foreach ([true, false] as $checked) {
    $state = $checked ? 'checked' : 'unchecked';
    efiSeed($pdo, $checked);
    $doc = efdParse(efdRender(EfiPage::class, 'image'));

    // 1. The inputs that carry data-fog-field are the expected set, and the
    // Boot PIN modal's value input carries neither tag.
    $tagged = [];
    foreach ($doc->getElementsByTagName('*') as $el) {
        if ($el->hasAttribute('data-fog-field')) {
            $tagged[] = $el->getAttribute('name') . '=' . $el->getAttribute('data-fog-field');
        }
    }
    $want = [];
    foreach (EFI_KEY as $name => $key) {
        $want[] = "$name=$key";
    }
    sort($tagged);
    sort($want);
    $t->check(
        "$state: the only elements that carry data-fog-field are the expected ones"
        . ' [' . implode(',', array_diff($tagged, $want)) . ']',
        $want === $tagged
    );
    $pin = $doc->getElementById('image-boot-pin-value');
    $t->check(
        "$state: the Boot PIN value input exists and carries neither tag",
        null !== $pin && !$pin->hasAttribute('data-fog-field') && !$pin->hasAttribute('data-fog-no-field')
    );
    $t->check(
        "$state: the Boot PIN value input has no name",
        null !== $pin && '' === $pin->getAttribute('name')
    );

    $forms = efdForms($doc, 'image');
    $general = null;
    foreach ($forms as list($tab, $form)) {
        if ('image-general' === $tab) {
            $general = $form;
        }
    }
    $t->check("$state: the page has a general form", null !== $general);

    // 2. Every form as rendered writes nothing.
    foreach ($forms as list($tab, $form)) {
        $rows = efdElements($form);
        list($status, $error, $changed, $sib) = efiPost($pdo, $checked, $tab, efdDefaults($rows));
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
        $label = "$state: changing " . $r['name'];
        if (null === $tag && !$optout) {
            $t->check("$label: the element carries neither tag", false);
            continue;
        }
        list($status, $error, $changed, $sib) = efiPost($pdo, $checked, 'image-general', efdChanged($rows, $i, $known));
        $shown = ' [' . ($changed ? implode(',', $changed) : 'nothing') . ('' !== $error ? ", $status $error" : '') . ']';
        if (null !== $tag) {
            $t->check(
                "$label writes exactly the column of $tag ({$keys[$tag]})$shown",
                202 === $status && [$keys[$tag]] === $changed
            );
        } else {
            $allowed = EFI_OPTOUT[$r['name']] ?? null;
            $t->check(
                "$label (opt-out) writes nothing or only its allowlisted columns$shown",
                null !== $allowed && 202 === $status && [] === array_diff($changed, $allowed)
            );
        }
        $t->check(
            "$label writes no sibling table but the audit row" . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
            [] === array_diff($sib, EFI_SIBLINGS)
        );
    }
    foreach (array_merge($expected, array_keys(EFI_OPTOUT)) as $name) {
        $t->check("$state: the general form posts an element named $name", isset($seenNames[$name]));
    }
}

// The "Generations to keep" field through the real general-tab save (S5).
// The fixture holds 7. '' is NULL (inherit), 0 and 5 are stored as numbers,
// and 101 or text is refused and leaves the 7 as it was.
foreach ([
    ['', null, true], ['0', '0', true], ['5', '5', true],
    ['101', '7', false], ['abc', '7', false]
] as list($posted, $stored, $accepted)) {
    efiSeed($pdo, true);
    $pdo->exec('UPDATE `images` SET `imageArchiveKeep` = 7 WHERE `imageID` = 1');
    $rows = [];
    foreach (efdForms(efdParse(efdRender(EfiPage::class, 'image')), 'image') as list($tab, $form)) {
        if ('image-general' === $tab) {
            $rows = efdElements($form);
        }
    }
    $post = efdDefaults($rows);
    $post['archiveKeep'] = $posted;
    list($status, $error) = efdPost(EfiPage::class, 'image', 'image-general', $post);
    $now = $pdo->query('SELECT `imageArchiveKeep` FROM `images` WHERE `imageID` = 1')->fetchColumn();
    $now = null === $now || false === $now ? null : (string)$now;
    $t->check(
        "general save: archiveKeep '$posted' "
        . ($accepted ? 'stores ' . var_export($stored, true) :'is refused and leaves 7')
        . " (got status $status, stored " . var_export($now, true) . ", $error)",
        $stored === $now && $accepted === (202 === $status)
    );
}

// WIM Compression (#3384). The fixtures above are Partclone images, and step
// 1 proves their form has no such input. A WIM image has it, with the stored
// level selected, and a save writes only that column.
foreach ([['fast', 'fast', true], ['none', 'none', true], ['lzms', 'max', false]] as list($posted, $stored, $accepted)) {
    efiSeed($pdo, true);
    $pdo->exec("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageID` = 1");
    $before = efdRow($pdo, 'images', 'imageID');
    $rows = [];
    foreach (efdForms(efdParse(efdRender(EfiPage::class, 'image')), 'image') as list($tab, $form)) {
        if ('image-general' === $tab) {
            $rows = efdElements($form);
        }
    }
    $post = efdDefaults($rows);
    $t->check('a WIM image: the form selects the stored level max', 'max' === ($post['wimCompress'] ?? null));
    $tags = [];
    foreach ($rows as $r) {
        if ('wimCompress' === $r['name']) {
            $tags[] = $r['el']->getAttribute('data-fog-field');
        }
    }
    $t->check('a WIM image: the select names its column', ['wimCompress'] === $tags);
    $post['wimCompress'] = $posted;
    list($status, $error) = efdPost(EfiPage::class, 'image', 'image-general', $post);
    $after = efdRow($pdo, 'images', 'imageID');
    $t->check(
        "general save: wimCompress '$posted' " . ($accepted ? 'is stored' : 'is refused and leaves max')
        . " (got status $status, stored " . var_export($after['imageWimCompress'], true) . ", $error)",
        $stored === $after['imageWimCompress'] && $accepted === (202 === $status)
        && ($accepted ? ['imageWimCompress'] : []) === efdChangedColumns($before, $after)
    );
}

$t->finish();
