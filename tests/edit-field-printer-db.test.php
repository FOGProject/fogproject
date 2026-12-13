<?php
/**
 * Every tag on a printer edit input names the column the input writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time.
 *
 * The printer form holds four type sections (TCP/IP port, iPrint, Network,
 * CUPS) that repeat the names ip, port, configFile and inf. The page script
 * disables the sections the chosen type hides, so a browser posts the common
 * block and the one visible section. This test does the same: for each type,
 * it renders the edit page of a printer of that type, disables the other
 * sections, and then
 *
 * - posts the form as rendered: it writes nothing, to the row or to any
 *   other table (a Network printer holds no port, so a stored port would be
 *   blanked, and that is caught here);
 * - for each enabled element that carries data-fog-field, posts the form
 *   with that one element changed and asserts, by raw SQL on the edited row,
 *   that exactly the tagged column changed;
 * - for each enabled element that carries data-fog-no-field, does the same
 *   and asserts that nothing changed, or only the columns the page's
 *   allowlist names.
 *
 * The tags are also read across the whole page, before any section is
 * disabled: every copy of a name must carry the same key.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_printer_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-printer-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field printer DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('printer');
$t = new FogChecks();

/**
 * The real printer page, stubbed as EfdPageStub says.
 */
class EfpPage extends \FOG\Pages\PrinterManagement
{
    use EfdPageStub;
}

// The model key each input name must declare, in every section that holds it.
const EFP_KEY = [
    'printer' => 'name',
    'description' => 'description',
    'uri' => 'uri',
    'printertype' => 'config',
    'inf' => 'file',
    'port' => 'port',
    'ip' => 'ip',
    'model' => 'model',
    'configFile' => 'configFile',
];
// The opt-outs: input name => the columns a change may write.
const EFP_OPTOUT = [
    'printercopy' => [],
];
// The type fixtures: a printer holds only the fields its type's section shows.
const EFP_TYPES = [
    'Local' => ['pPort' => '9100', 'pDefFile' => 'C:\\drv\\a.inf', 'pIP' => '10.0.0.5',
        'pModel' => 'LJ4', 'pConfigFile' => 'cfg-l'],
    'iPrint' => ['pPort' => '631', 'pDefFile' => '', 'pIP' => '',
        'pModel' => '', 'pConfigFile' => 'cfg-i'],
    'Network' => ['pPort' => '', 'pDefFile' => '', 'pIP' => '',
        'pModel' => '', 'pConfigFile' => 'cfg-n'],
    'Cups' => ['pPort' => '', 'pDefFile' => 'c.inf', 'pIP' => 'cups.example',
        'pModel' => '', 'pConfigFile' => 'cfg-c'],
];
// The type to change to: never Local (which needs an IP), and never one that
// would also default the port (iPrint from a blank port).
const EFP_NEXT_TYPE = ['Local' => 'iPrint', 'iPrint' => 'Network', 'Network' => 'Cups', 'Cups' => 'Network'];

/**
 * One printer of a type, and a second one so the copy-from select has an
 * option.
 *
 * @param \PDO   $pdo  the connection
 * @param string $type the printer type
 *
 * @return void
 */
function efpSeed(\PDO $pdo, $type)
{
    $pdo->exec('DELETE FROM `printers`');
    $f = EFP_TYPES[$type];
    $q = $pdo->prepare(
        'INSERT INTO `printers` (`pID`, `pAlias`, `pDesc`, `pConfig`, `pPort`, `pDefFile`,'
        . ' `pIP`, `pModel`, `pConfigFile`, `pURI`) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $q->execute(['efprinter', 'original description', $type, $f['pPort'], $f['pDefFile'],
        $f['pIP'], $f['pModel'], $f['pConfigFile'], 'socket://seed']);
    $pdo->exec("INSERT INTO `printers` (`pID`, `pAlias`, `pConfig`) VALUES (2, 'other-printer', 'Network')");
}

// The sibling tables a printer edit may write, apart from the printers row:
// the audit row of a write. Nothing else.
const EFP_SIBLINGS = ['history'];

/**
 * Run one post on a fresh fixture and read what changed.
 *
 * @param \PDO   $pdo  the connection
 * @param string $type the printer type of the fixture
 * @param string $tab  the tab id
 * @param array  $post the POST fields
 *
 * @return array [status, error, changed columns, changed sibling tables]
 */
function efpPost(\PDO $pdo, $type, $tab, array $post)
{
    efpSeed($pdo, $type);
    $before = efdRow($pdo, 'printers', 'pID');
    $siblings = efdSiblings($pdo, 'printers');
    list($status, $error) = efdPost(EfpPage::class, 'printer', $tab, $post);
    return [
        $status,
        $error,
        efdChangedColumns($before, efdRow($pdo, 'printers', 'pID')),
        efdSiblingDiff($siblings, efdSiblings($pdo, 'printers'))
    ];
}

$keys = efdKeys('Printer');

// ---------------------------------------------------------------------------
// 1. Every copy of a name carries the same key, across the whole page.
// ---------------------------------------------------------------------------
efpSeed($pdo, 'Local');
$whole = efdParse(efdRender(EfpPage::class, 'printer'));
$seenKey = [];
foreach (['input', 'select', 'textarea'] as $tag) {
    foreach ($whole->getElementsByTagName($tag) as $el) {
        $name = $el->getAttribute('name');
        if ('' === $name || 'fog_base' === $name) {
            continue;
        }
        $form = $el->parentNode;
        while ($form && 'form' !== $form->nodeName) {
            $form = $form->parentNode;
        }
        if (!$form instanceof \DOMElement || false === strpos($form->getAttribute('action'), 'sub=edit')) {
            continue;
        }
        $seenKey[$name][] = $el->hasAttribute('data-fog-no-field')
            ? '(no field)'
            : ($el->hasAttribute('data-fog-field') ? $el->getAttribute('data-fog-field') : '(bare)');
    }
}
foreach (EFP_KEY as $name => $key) {
    $t->check(
        "every copy of $name declares $key"
        . (isset($seenKey[$name]) ? ' [' . implode(',', array_unique($seenKey[$name])) . ']' : ' [absent]'),
        isset($seenKey[$name]) && [$key] === array_values(array_unique($seenKey[$name]))
    );
}
$t->check(
    'the sections repeat configFile four times and port, inf and ip twice',
    4 === count($seenKey['configFile'] ?? []) && 2 === count($seenKey['port'] ?? [])
    && 2 === count($seenKey['inf'] ?? []) && 2 === count($seenKey['ip'] ?? [])
);
$t->check(
    'the opt-out copy-from select is the one named printercopy',
    ['(no field)'] === array_values(array_unique($seenKey['printercopy'] ?? []))
);
foreach ($seenKey as $name => $tags) {
    if (!isset(EFP_KEY[$name]) && !isset(EFP_OPTOUT[$name])) {
        $t->check("the edit form holds an input named $name that this test does not know", false);
    }
}

// ---------------------------------------------------------------------------
// 2. Per type: post only that type's section, one element at a time.
// ---------------------------------------------------------------------------
// One throwaway post first: the first request after the tables are created
// writes the hook event registry, and that is not an edit's doing.
efpPost($pdo, 'Local', 'printer-general', ['printer' => 'efprinter', 'printertype' => 'Local', 'ip' => '10.0.0.5']);
$known = [
    'printertype' => function ($current) {
        return EFP_NEXT_TYPE[$current] ?? 'Network';
    },
    'port' => function ($current) {
        return (string)((int)$current + 1);
    },
];
foreach (array_keys(EFP_TYPES) as $type) {
    efpSeed($pdo, $type);
    $doc = efdParse(efdRender(EfpPage::class, 'printer'));
    $forms = efdForms($doc, 'printer');
    $general = null;
    foreach ($forms as list($tab, $form)) {
        if ('printer-general' === $tab) {
            $general = $form;
        }
    }
    $t->check("$type: the page has a general form", null !== $general);
    if (null === $general) {
        continue;
    }
    // The page script: show the chosen type's section, disable the others.
    efdDisableSections($general, function (\DOMElement $div) use ($type) {
        $classes = preg_split('/\s+/', $div->getAttribute('class'));
        return in_array('printer-type-section', $classes, true)
            && !in_array(strtolower($type), $classes, true);
    });
    $rows = efdElements($general);
    $names = array_values(array_unique(array_map(function ($r) {
        return $r['name'];
    }, $rows)));
    sort($names);
    $want = ['configFile', 'description', 'ip', 'inf', 'model', 'port', 'printer', 'printercopy', 'printertype', 'uri'];
    $expectNames = array_values(array_filter($want, function ($n) use ($type) {
        $perType = [
            'Local' => ['port', 'inf', 'ip', 'model', 'configFile'],
            'iPrint' => ['port', 'configFile'],
            'Network' => ['configFile'],
            'Cups' => ['inf', 'ip', 'configFile'],
        ];
        return !in_array($n, ['port', 'inf', 'ip', 'model', 'configFile'], true)
            || in_array($n, $perType[$type], true);
    }));
    sort($expectNames);
    $t->check(
        "$type: a browser posts the common block and only this section [" . implode(',', $names) . ']',
        $expectNames === $names
    );

    // 2a. The form as rendered writes nothing, anywhere.
    list($status, $error, $changed, $sib) = efpPost($pdo, $type, 'printer-general', efdDefaults($rows));
    $t->check(
        "$type: the form as rendered saves (202) and writes nothing"
        . ($changed ? ' [wrote ' . implode(',', $changed) . ']' : '')
        . ('' !== $error ? " [$status $error]" : ''),
        202 === $status && [] === $changed
    );
    $t->check(
        "$type: the form as rendered writes no sibling table, and no audit row"
        . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
        [] === $sib
    );

    // 2b. Each element.
    foreach ($rows as $i => $r) {
        $el = $r['el'];
        $tagged = $el->hasAttribute('data-fog-field') ? $el->getAttribute('data-fog-field') : null;
        $optout = $el->hasAttribute('data-fog-no-field');
        $label = "$type: changing " . $r['name'];
        if (null === $tagged && !$optout) {
            $t->check("$label: the element carries neither tag", false);
            continue;
        }
        list($status, $error, $changed, $sib) = efpPost(
            $pdo,
            $type,
            'printer-general',
            efdChanged($rows, $i, $known)
        );
        $shown = ' [' . ($changed ? implode(',', $changed) : 'nothing') . ('' !== $error ? ", $status $error" : '') . ']';
        if (null !== $tagged) {
            $t->check(
                "$label writes exactly the column of $tagged ({$keys[$tagged]})$shown",
                202 === $status && [$keys[$tagged]] === $changed
            );
        } else {
            $allowed = EFP_OPTOUT[$r['name']] ?? null;
            $t->check(
                "$label (opt-out) writes nothing or only its allowlisted columns$shown",
                null !== $allowed && 202 === $status && [] === array_diff($changed, $allowed)
            );
        }
        $t->check(
            "$label writes no sibling table but the audit row" . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
            [] === array_diff($sib, EFP_SIBLINGS)
        );
    }
}

// ---------------------------------------------------------------------------
// 3. A side effect of the type: a blank port is defaulted. printertype is
// declared config, and moving a blank-port printer to iPrint or Local also
// writes port. The declaration names the chief column; this pins the other.
// ---------------------------------------------------------------------------
foreach (['iPrint', 'Local'] as $to) {
    efpSeed($pdo, 'Network');
    // Local needs an IP, and its section renders the stored one.
    if ('Local' === $to) {
        $pdo->exec("UPDATE `printers` SET `pIP` = '10.0.0.5' WHERE `pID` = 1");
    }
    $doc = efdParse(efdRender(EfpPage::class, 'printer'));
    $general = null;
    foreach (efdForms($doc, 'printer') as list($tab, $form)) {
        if ('printer-general' === $tab) {
            $general = $form;
        }
    }
    $t->check("blank port to $to: the page has a general form", null !== $general);
    if (null === $general) {
        continue;
    }
    efdDisableSections($general, function (\DOMElement $div) use ($to) {
        $classes = preg_split('/\s+/', $div->getAttribute('class'));
        return in_array('printer-type-section', $classes, true)
            && !in_array(strtolower($to), $classes, true);
    });
    $rows = efdElements($general);
    $post = efdDefaults($rows);
    $post['printertype'] = $to;
    $before = efdRow($pdo, 'printers', 'pID');
    list($status, $error) = efdPost(EfpPage::class, 'printer', 'printer-general', $post);
    $changed = efdChangedColumns($before, efdRow($pdo, 'printers', 'pID'));
    $want = [$keys['config'], $keys['port']];
    sort($want);
    sort($changed);
    $t->check(
        "a blank-port printer moved to $to writes exactly config and port"
        . ' [' . ($changed ? implode(',', $changed) : 'nothing') . ('' !== $error ? ", $status $error" : '') . ']',
        202 === $status && $want === $changed
    );
}

$t->finish();
