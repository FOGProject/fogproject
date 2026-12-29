<?php
/**
 * Every tag on a host edit input names the column the input writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE: a host input tagged with
 * the wrong key passes the ratchet and sends a 409 conflict to the wrong
 * field. This test proves it against a real server, through the real page.
 *
 * For each tab form of the host edit page:
 *
 * - the page is rendered by its own edit() and parsed, and the form's own
 *   defaults are collected, as a browser would post them;
 * - posting those defaults alone writes nothing (the fixture host round-trips
 *   stable, and a tab that blanks a column it does not show, such as the AD
 *   tab and the product key in #2754, fails here);
 * - for each input that carries data-fog-field, the defaults are posted with
 *   that one input changed, through the real editPost() with the tab of the
 *   form's own action, and the set of columns the model wrote must be exactly
 *   the tag;
 * - for each input that carries data-fog-no-field, the same, and the written
 *   set must not be a single key that is some input's tag (an opt-out that
 *   writes one tagged column is a tag that was left off);
 * - the printer level and the software level radios sit outside any form and
 *   are posted by script, so each is posted directly.
 *
 * The scratch database, the form scraper and the post helpers are the shared
 * ones in tests/lib/edit-field-db.php. The checks are per control NAME here
 * (a radio set is one control), and read the model keys the page wrote, not
 * raw SQL columns.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does (the CI suite job has no database, so this one
 * is run by hand). It makes its own scratch database, fog_editfield_host_<pid>,
 * and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-host-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Agent\SoftwareSet;
use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field host DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('host');
$t = new FogChecks();

/**
 * The real host page, stubbed as EfdPageStub says. The real constructor runs,
 * so the two exit type selectors it builds are the ones a browser gets.
 */
class EfhHostPage extends HostManagement
{
    use EfdPageStub;
    /**
     * @return \FOG\Items\Host the page's own object
     */
    public function hostObj()
    {
        return $this->obj;
    }
}

// ---------------------------------------------------------------------------
// The fixture: one host, every column set to a value its own form round-trips.
// ---------------------------------------------------------------------------
/**
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function efhSeed(\PDO $pdo)
{
    // Parents before children.
    foreach (['hostMAC', 'inventory', 'hostDirectory', 'hosts', 'networkScopes', 'images',
        'architectures', 'imageTypes', 'imagePartitionTypes', 'os'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Linux')");
    $pdo->exec(
        "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`)"
        . " VALUES (1, 'Single Disk', 'n')"
    );
    $pdo->exec(
        "INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`,"
        . " `imagePartitionTypeValue`) VALUES (1, 'Everything', 'all')"
    );
    // Two architectures and two images, so a select has something to change to.
    $pdo->exec(
        "INSERT INTO `architectures` (`archID`, `archName`, `archIsAccess`) VALUES"
        . " (1, 'x86_64', 'both'), (2, 'arm64', 'both')"
    );
    $pdo->exec(
        "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`,"
        . " `imagePartitionTypeID`, `imageOSID`) VALUES"
        . " (1, 'img-a', 'img-a', 1, 1, 1), (2, 'img-b', 'img-b', 1, 1, 1)"
    );
    // Two network scopes, so the site scope select has something to change
    // to (#2959). The host holds none.
    $pdo->exec(
        "INSERT INTO `networkScopes` (`nsID`, `nsName`, `nsKind`, `nsNetwork`, `nsPrefix`,"
        . " `nsRangeStart`, `nsRangeEnd`, `nsEnabled`) VALUES"
        . " (1, 'scope-a', 'site', '10.21.0.0', 24, '', '', 0),"
        . " (2, 'scope-b', 'site', '10.22.0.0', 24, '', '', 0)"
    );
    // A stored product key that is not blank: a tab that blanks it is caught.
    // Every column a form round-trips holds the value that form shows.
    $pdo->exec(
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostDesc`, `hostImage`, `hostUseAD`,"
        . " `hostADDomain`, `hostADOU`, `hostADUser`, `hostADPass`, `hostProductKey`,"
        . " `hostKernelArgs`, `hostKernel`, `hostDevice`, `hostInit`, `hostExitBios`,"
        . " `hostExitEfi`, `hostEnforce`, `hostInfoKey`, `hostInfoLock`, `hostArchID`,"
        . " `hostPrinterLevel`, `hostSoftwareLevel`, `hostSbEnrollVia`,"
        . " `hostSbEnrollCert`) VALUES"
        // The OU is one the page offers, so its select shows it. The
        // enrollment via and certificate are NULL: the page posts them empty
        // and the resolvers answer NULL, which save() now stores as NULL
        // (#2760). hostSbEnrolled stays NULL (a date column is bound as NULL).
        . " (1, 'efhost01', 'original description', 1, '1', 'corp.example.com',"
        . " 'ou=one,dc=example,dc=com', 'joiner', '',"
        . " 'ABCDE-FGHIJ-KLMNO-PQRST-UVWXY', 'quiet', 'bzImage-orig', '/dev/sda',"
        . " 'init-orig.xz', 'sanboot', 'refind_efi', 0, 'efh-token', 0, 1, '', '',"
        . " NULL, NULL)"
    );
    $pdo->exec(
        "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES"
        . " (1, '00:11:22:33:44:55', 1)"
    );
    $pdo->exec("INSERT INTO `inventory` (`iHostID`) VALUES (1)");
}
efhSeed($pdo);
// Two OUs, so the AD tab draws the OU as a select; efhSetOUs() flips it.
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES"
    . " ('FOG_AD_DEFAULT_OU', 'ou=one,dc=example,dc=com|ou=two,dc=example,dc=com')"
);
/**
 * @param \PDO   $pdo the connection
 * @param string $ous the FOG_AD_DEFAULT_OU value
 *
 * @return void
 */
function efhSetOUs(\PDO $pdo, $ous)
{
    $q = $pdo->prepare("UPDATE `globalSettings` SET `settingValue` = ? WHERE `settingKey` = 'FOG_AD_DEFAULT_OU'");
    $q->execute([$ous]);
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
}

/**
 * The postable controls of a form, one per NAME: name => ['el' => the element,
 * 'value' => what the browser posts for it or null when it posts nothing,
 * 'type', 'tag', 'row' => its index in efdElements()]. A radio set is one
 * control, and the checked one wins.
 *
 * @param \DOMElement $form the form
 *
 * @return array
 */
function efhControls(\DOMElement $form)
{
    $controls = [];
    foreach (efdElements($form) as $i => $r) {
        if (!isset($controls[$r['name']]) || 'radio' !== $r['type'] || null !== $r['value']) {
            $controls[$r['name']] = [
                'el' => $r['el'], 'value' => $r['value'], 'type' => $r['type'], 'tag' => $r['tag'], 'row' => $i
            ];
        }
    }
    return $controls;
}

/**
 * The POST a form sends as rendered.
 *
 * @param array $controls the result of efhControls()
 *
 * @return array name => value
 */
function efhDefaults(array $controls)
{
    $rows = [];
    foreach ($controls as $name => $c) {
        $rows[] = ['name' => $name, 'value' => $c['value']];
    }
    return efdDefaults($rows);
}

/**
 * The POST of a form with one control changed, as a user would change it.
 *
 * A value the page accepts is known per name; a select and a checkbox are
 * changed as a user would, never to a known text value. Anything else gets a
 * suffix.
 *
 * @param \DOMElement $form the form
 * @param string      $name the control to change
 *
 * @return array name => value
 */
function efhChanged(\DOMElement $form, $name)
{
    $known = [
        'host' => 'efhost02',
        'description' => 'changed description',
        'kernel' => 'bzImage-changed',
        'args' => 'changed=1',
        'init' => 'init-changed.xz',
        'dev' => '/dev/changed',
        'domainname' => 'changed.example.com',
        'ou' => 'ou=changed,dc=example,dc=com',
        'domainuser' => 'changeduser',
        'key' => 'BCDFG-HJKMP-QRTVW-XY234-6789B',
        'agentdesiredversion' => '1.2.3',
        'agentupdatering' => '2',
        'sbenrolled' => '2026-01-01 00:00:00',
        // The seeded row holds manual and the efh certificate.
        'sbenrollvia' => 'mok',
        'sbenrollcert' => implode(':', str_split(strtoupper(hash('sha256', 'efh-changed')), 2)),
        'newMac' => '00:aa:bb:cc:dd:ee',
        'pu' => 'changed user',
        'other1' => 'changed one',
        'other2' => 'changed two',
        'tme' => '30',
    ];
    $c = efhControls($form)[$name];
    $rows = efdElements($form);
    // A select and a checkbox are changed as a user changes them; a radio
    // gets the suffix, as it always did here.
    if ('select' === $c['tag'] || 'checkbox' === $c['type']) {
        $known = [];
    } elseif ('radio' === $c['type']) {
        $post = efdDefaults($rows);
        $post[$name] = $known[$name] ?? (($post[$name] ?? '') . 'x');
        return $post;
    }
    return efdChanged($rows, $c['row'], $known);
}

/**
 * One real edit POST of the host page, on a fresh fixture.
 *
 * @param \PDO   $pdo  the connection
 * @param string $tab  the tab id
 * @param array  $post the POST fields
 *
 * @return array [status, the model keys written, the error]
 */
function efhPost(\PDO $pdo, $tab, array $post)
{
    efhSeed($pdo);
    list($status, $error) = efdPost(EfhHostPage::class, 'host', $tab, $post, $page);
    $written = array_keys($page->hostObj()->editBaselineWritten()['fields']);
    sort($written);
    return [$status, $written, $error];
}

/**
 * The tab forms of the rendered host page.
 *
 * @return array list of [tab, \DOMElement form]
 */
function efhPageForms()
{
    return efdForms(efdParse(efdRender(EfhHostPage::class, 'host')), 'host');
}

// ---------------------------------------------------------------------------
// 1. The pristine page: every tab round-trips, and nothing it posts is lost.
// ---------------------------------------------------------------------------
efhSeed($pdo);
$html = efdRender(EfhHostPage::class, 'host');
$t->check('premise: the page rendered a general form', false !== strpos($html, 'host-general-form'));
$forms = efdForms(efdParse($html), 'host');
$t->check('premise: the page has several tab forms', count($forms) >= 5);
// The tab pane owns the ID. Nothing inside it repeats it (#3709).
foreach (['host-tasks', 'host-active-directory'] as $id) {
    $count = preg_match_all('/\bid="' . $id . '"/', $html);
    $t->check("one element has the ID $id [found $count]", 1 === $count);
}
$tabs = [];
foreach ($forms as $f) {
    $tabs[] = $f[0];
}
foreach (['host-general', 'host-active-directory', 'host-macaddress'] as $need) {
    $t->check("premise: the $need tab has a form", in_array($need, $tabs, true));
}

$tagged = [];
$optOut = [];
foreach ($forms as list($tab, $form)) {
    $controls = efhControls($form);
    $key = $tab . '|' . ($form->getAttribute('id'));
    foreach ($controls as $name => $c) {
        if ($c['el']->hasAttribute('data-fog-field')) {
            $tagged[$key . '|' . $name] = [$tab, $form, $name, $c['el']->getAttribute('data-fog-field')];
        } elseif ($c['el']->hasAttribute('data-fog-no-field')) {
            $optOut[$key . '|' . $name] = [$tab, $form, $name];
        } else {
            $t->check("$tab: $name carries neither tag", false);
        }
    }
}

$expected = [
    'name', 'description', 'archID', 'imageID', 'kernel', 'kernelArgs', 'init',
    'kernelDevice', 'biosexit', 'efiexit', 'ADDomain', 'ADOU', 'ADUser',
    // Declared in the slice 3a review round (each writes one host column).
    'useAD', 'enforce', 'agentDesiredVersion', 'agentUpdateRing',
    'sbenrolled', 'sbenrollvia', 'sbenrollcert',
    // The site scope pin (#2959).
    'siteScopeID',
];
$seen = array_values(array_unique(array_map(function ($row) {
    return $row[3];
}, $tagged)));
foreach ($expected as $tag) {
    $t->check("the page renders an input tagged $tag", in_array($tag, $seen, true));
}
$allTags = array_values(array_unique(array_merge($seen, ['printerLevel', 'softwareLevel'])));

// 1a. The defaults alone write nothing, on every tab form. A settings form
// also saves (202). A create form (a new MAC, a new schedule) is empty as
// rendered and is refused, which is its job; it still writes nothing.
$createForms = ['macaddress-add-form', 'host-powermanagement-cron-form'];
foreach ($forms as list($tab, $form)) {
    $controls = efhControls($form);
    list($status, $written, $error) = efhPost($pdo, $tab, efhDefaults($controls));
    $isCreate = in_array($form->getAttribute('id'), $createForms, true);
    $t->check(
        "$tab (" . $form->getAttribute('id') . '): the form as rendered '
        . ($isCreate ? '' : 'saves (202) and ') . 'writes nothing'
        . ($written ? ' [wrote ' . implode(',', $written) . ']' : '')
        . ('' !== $error ? " [$status $error]" : ''),
        [] === $written && ($isCreate || 202 === $status)
    );
}

// ---------------------------------------------------------------------------
// 2. Each declaration names the column its input writes.
// ---------------------------------------------------------------------------
foreach ($tagged as $row) {
    list($tab, $form, $name, $tag) = $row;
    list(, $written, $error) = efhPost($pdo, $tab, efhChanged($form, $name));
    $t->check(
        "$tab: changing $name writes exactly $tag"
        . ' [wrote ' . ($written ? implode(',', $written) : 'nothing') . ('' !== $error ? ", $error" : '') . ']',
        [$tag] === $written
    );
}

// 2a. The OU as a text input, when the setting offers at most one.
efhSetOUs($pdo, '');
$ouText = false;
foreach (efhPageForms() as list($tab, $form)) {
    $controls = efhControls($form);
    if (isset($controls['ou']) && 'input' === $controls['ou']['tag']) {
        $ouText = true;
        $t->check('the OU text input is tagged ADOU', 'ADOU' === $controls['ou']['el']->getAttribute('data-fog-field'));
        list(, $written) = efhPost($pdo, $tab, efhChanged($form, 'ou'));
        $t->check(
            "$tab: changing the OU text input writes exactly ADOU [wrote " . implode(',', $written) . ']',
            ['ADOU'] === $written
        );
    }
}
$t->check('premise: with no OU list the OU is a text input', $ouText);

// ---------------------------------------------------------------------------
// 3. An opt-out never writes a single tagged column.
// ---------------------------------------------------------------------------
efhSetOUs($pdo, 'ou=one,dc=example,dc=com|ou=two,dc=example,dc=com');
foreach ($optOut as $row) {
    list($tab, $form, $name) = $row;
    list(, $written) = efhPost($pdo, $tab, efhChanged($form, $name));
    $single = 1 === count($written) && in_array($written[0], $allTags, true);
    $t->check(
        "$tab: opt-out $name does not write the single tagged column"
        . ($written ? ' [wrote ' . implode(',', $written) . ']' : ''),
        !$single
    );
}

// ---------------------------------------------------------------------------
// 4. The two radios that sit outside any form, posted by script.
// ---------------------------------------------------------------------------
list(, $written) = efhPost($pdo, 'host-printer', ['confirmlevelup' => '1', 'level' => '1']);
$t->check(
    'host-printer: the level post writes exactly printerLevel [wrote ' . implode(',', $written) . ']',
    ['printerLevel'] === $written
);
list(, $written) = efhPost(
    $pdo,
    'host-software',
    ['confirmlevel' => '1', 'softwarelevel' => SoftwareSet::LEVEL_EXCLUSIVE]
);
$t->check(
    'host-software: the level post writes exactly softwareLevel [wrote ' . implode(',', $written) . ']',
    ['softwareLevel'] === $written
);
// The page draws both radio sets with the tag the post above proves.
$t->check(
    'the printer level radios carry printerLevel',
    4 === preg_match_all('/name="level"[^>]*data-fog-field="printerLevel"/', $html)
);
$t->check(
    'the software level radios carry softwareLevel',
    2 === preg_match_all('/name="softwarelevel"[^>]*data-fog-field="softwareLevel"/', $html)
);

$t->finish();
