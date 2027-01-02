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
    'cleanBootEntries' => 'cleanBootEntries',
    'wimFastStartupOff' => 'wimFastStartupOff',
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
            // The first alternative for the OS select is Detect at capture.
            $columns = 'os' === $r['name'] ? ['imageDetectOS'] : [$keys[$tag]];
            $t->check(
                "$label writes only " . implode(', ', $columns) . $shown,
                202 === $status && $columns === $changed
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

// A WIM image can be offered for remote pull (#3577). The form shows the box,
// and a save with it on writes only that column.
efiSeed($pdo, true);
$pdo->exec("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageID` = 1");
$before = efdRow($pdo, 'images', 'imageID');
$rows = [];
$box = null;
foreach (efdForms(efdParse(efdRender(EfiPage::class, 'image')), 'image') as list($tab, $form)) {
    if ('image-general' === $tab) {
        $rows = efdElements($form);
    }
}
foreach ($rows as $r) {
    if ('allowRemotePull' === $r['name']) {
        $box = $r['el'];
    }
}
$t->check('a WIM image: the box shows for every engine', null !== $box && !$box->hasAttribute('data-show-when'));
list($status, $error) = efdPost(EfiPage::class, 'image', 'image-general', ['allowRemotePull' => 'on'] + efdDefaults($rows));
$after = efdRow($pdo, 'images', 'imageID');
$t->check(
    "general save: a WIM image with Allow remote pull on is stored (got status $status, $error)",
    202 === $status && 1 === (int)$after['imageAllowRemotePull']
    && ['imageAllowRemotePull'] === efdChangedColumns($before, $after)
);

// The recovery partition box (#3578) and the Fast Startup box (#3790), on and
// off. A clear box posts nothing. Both engines have the Fast Startup box
// (#4014). The form of a Partclone image has no recovery partition box, and a
// post for it never stores one.
$wimBox = static function (string $field, string $column, string $engine, int $from, bool $on, string $stored) use ($pdo, $t): void {
    $shown = 'wim' === $engine || 'wimFastStartupOff' === $field;
    efiSeed($pdo, true);
    $pdo->exec("UPDATE `images` SET `imageEngine` = '$engine', `$column` = $from WHERE `imageID` = 1");
    $before = efdRow($pdo, 'images', 'imageID');
    $rows = [];
    foreach (efdForms(efdParse(efdRender(EfiPage::class, 'image')), 'image') as list($tab, $form)) {
        if ('image-general' === $tab) {
            $rows = efdElements($form);
        }
    }
    $boxes = [];
    foreach ($rows as $r) {
        if ($field === $r['name']) {
            $boxes[] = [$r['el']->getAttribute('data-fog-field'), $r['el']->hasAttribute('checked')];
        }
    }
    $t->check(
        "a $engine image with $column $from: the box " . ($shown ? 'shows it' : 'is not on the form')
        . ', got ' . json_encode($boxes),
        ($shown ? [[$field, 1 === $from]] : []) === $boxes
    );
    $post = efdDefaults($rows);
    unset($post[$field]);
    if ($on) {
        $post[$field] = '';
    }
    list($status, $error) = efdPost(EfiPage::class, 'image', 'image-general', $post);
    $after = efdRow($pdo, 'images', 'imageID');
    $t->check(
        "general save, $engine: $field " . ($on ? 'posted' : 'not posted') . " stores $stored"
        . ' (got ' . var_export($after[$column], true) . ", status $status, $error)",
        202 === $status && $stored === (string)$after[$column]
        && ((string)$from === $stored ? [] : [$column]) === efdChangedColumns($before, $after)
    );
};
foreach (['wimRecovery' => 'imageWimRecovery', 'wimFastStartupOff' => 'imageWimFastStartupOff'] as $field => $column) {
    $wimBox($field, $column, 'wim', 0, true, '1');
    $wimBox($field, $column, 'wim', 1, false, '0');
}
$wimBox('wimRecovery', 'imageWimRecovery', 'partclone', 0, true, '0');
$wimBox('wimRecovery', 'imageWimRecovery', 'partclone', 1, false, '1');
$wimBox('wimFastStartupOff', 'imageWimFastStartupOff', 'partclone', 0, true, '1');
$wimBox('wimFastStartupOff', 'imageWimFastStartupOff', 'partclone', 1, false, '0');

// A missing required field is a 400 that names the field, and nothing is
// written (#3495). The general tab first, then the create page. A name or a
// path is missing when it is absent or blank; a select also when it is 0.
$required = [
    'image' => ['An image name is required', [null, '', '  ']],
    'path' => ['An image path is required', [null, '', '  ']],
    'os' => ['An image operating system is required', [null, '', '0']],
    'imagetype' => ['An image type is required', [null, '', '0']],
    'imagepartitiontype' => ['An image partition type is required', [null, '', '0']],
];
efiSeed($pdo, true);
$rows = [];
foreach (efdForms(efdParse(efdRender(EfiPage::class, 'image')), 'image') as list($tab, $form)) {
    if ('image-general' === $tab) {
        $rows = efdElements($form);
    }
}
$full = efdDefaults($rows);
foreach ($required as $name => list($message, $values)) {
    foreach ($values as $value) {
        efiSeed($pdo, true);
        $before = efdRow($pdo, 'images', 'imageID');
        $post = $full;
        // A second change, so a partial write would show.
        $post['description'] = 'changed description';
        $post[$name] = $value;
        if (null === $value) {
            unset($post[$name]);
        }
        list($status, $error) = efdPost(EfiPage::class, 'image', 'image-general', $post);
        $t->check(
            "general save: $name " . var_export($value, true)
            . " is a 400 that names it and writes nothing (got status $status, $error)",
            400 === $status && $message === $error
            && $before === efdRow($pdo, 'images', 'imageID')
        );
    }
}
efiSeed($pdo, true);
$post = $full;
$post['description'] = 'changed description';
list($status, $error) = efdPost(EfiPage::class, 'image', 'image-general', $post);
$t->check(
    "general save: a complete post still saves (got status $status, $error)",
    202 === $status && 'changed description' === efdRow($pdo, 'images', 'imageID')['imageDesc']
);

// A path another image uses is refused on a change, as the create page does
// (#3500). An image that already shares its path still saves.
$other = "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`,"
    . " `imagePartitionTypeID`, `imageOSID`) VALUES (990, 'efother', '%s', 1, 1, 1)";
efiSeed($pdo, true);
$pdo->exec(sprintf($other, 'efotherpath'));
$post = $full;
$post['path'] = 'efotherpath';
list($status, $error) = efdPost(EfiPage::class, 'image', 'image-general', $post);
$t->check(
    "general save: a path another image uses is a 400 and writes nothing (got status $status, $error)",
    400 === $status && 'The path requested is already in use by another image!' === $error
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `images` WHERE `imagePath` = 'efotherpath'")->fetchColumn()
);
efiSeed($pdo, true);
$pdo->exec(sprintf($other, $full['path']));
$post = $full;
$post['description'] = 'changed description';
list($status, $error) = efdPost(EfiPage::class, 'image', 'image-general', $post);
$t->check(
    "general save: an image that already shares its path still saves (got status $status, $error)",
    202 === $status && 'changed description' === $pdo->query(
        "SELECT `imageDesc` FROM `images` WHERE `imageID` <> 990"
    )->fetchColumn()
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 990');

/**
 * One real create POST.
 *
 * @param array $post the POST fields
 *
 * @return array [status, error]
 */
function efiAdd(array $post)
{
    efdRequest('image', '', $post);
    $GLOBALS['sub'] = 'add';
    try {
        (new EfiPage())->addPost();
    } catch (EfdSent $sent) {
        return [$sent->status, (string)($sent->body['error'] ?? '')];
    }
    return [0, ''];
}

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$new = [
    'image' => 'efnew',
    'path' => 'efnew',
    'os' => '1',
    'imagetype' => '1',
    'imagepartitiontype' => '1',
    'storagegroup' => '1',
    'imagemanage' => '5',
    'compression' => '6',
];
$count = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `images`')->fetchColumn();
};
foreach ($required as $name => list($message, $values)) {
    foreach ($values as $value) {
        efiSeed($pdo, true);
        $post = $new;
        $post[$name] = $value;
        if (null === $value) {
            unset($post[$name]);
        }
        list($status, $error) = efiAdd($post);
        $t->check(
            "create: $name " . var_export($value, true)
            . " is a 400 that names it and adds no row (got status $status, $error)",
            400 === $status && $message === $error && 1 === $count()
        );
    }
}
efiSeed($pdo, true);
list($status, $error) = efiAdd($new);
$t->check(
    "create: a complete post still saves (got status $status, $error)",
    201 === $status && 2 === $count()
);
// The folder counts, not the text (#3629).
foreach (['efnew/', '//efnew'] as $path) {
    list($status, $error) = efiAdd(['image' => 'efsecond', 'path' => $path] + $new);
    $t->check(
        "create: $path, the folder of another image, is a 400 and adds no row (got status $status, $error)",
        400 === $status && 'The path requested is already in use by another image!' === $error && 2 === $count()
    );
}
foreach (['dev', 'dev/', '/postdownloadscripts'] as $path) {
    list($status, $error) = efiAdd(['image' => 'efsecond', 'path' => $path] + $new);
    $t->check(
        "create: $path, a reserved folder, is a 400 and adds no row (got status $status, $error)",
        400 === $status && 'Please choose a different filename/path as this is reserved' === $error && 2 === $count()
    );
}
efiSeed($pdo, true);
list($status, $error) = efiAdd(['engine' => 'wim', 'wimCompress' => 'max', 'allowRemotePull' => 'on'] + $new);
$t->check(
    "create: a WIM image with Allow remote pull on is stored (got status $status, $error)",
    201 === $status && ['wim', 1] === $pdo->query(
        "SELECT `imageEngine`, `imageAllowRemotePull` + 0 FROM `images` WHERE `imageName` = 'efnew'"
    )->fetch(\PDO::FETCH_NUM)
);

$t->finish();
