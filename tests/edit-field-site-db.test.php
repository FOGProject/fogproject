<?php
/**
 * Every tag on a site edit input names the column the input writes (#2748).
 *
 * The ratchet (edit-field-ratchet.test.php) proves each edit input carries a
 * declaration. It cannot prove a declaration is TRUE. This test proves it
 * against a real server, through the real page, one ELEMENT at a time, with
 * the site the catch-all and not:
 *
 * - the General form as rendered writes nothing;
 * - each declared element, changed alone, writes exactly its column;
 * - the catch-all box opts out and writes exactly siteCatchAll (RATCHET_OPTOUTS);
 * - the other-row writes of the box are asserted on their own: ticking it
 *   clears the previous catch-all site, and unticking it on the catch-all
 *   site clears only this one;
 * - a stale baseline is refused with a 409, and that 409 leaves the catch-all
 *   alone on BOTH sites. SiteManagement::siteGeneralPost() used to call
 *   makeCatchAll() before save(), so a refused or failed save still moved
 *   the flag and cleared the previous catch-all site (GH-1830).
 *
 * The catch-all box is rendered with value="", so a browser posts "catchall="
 * for a ticked box. Every post here sends exactly what the rendered form
 * posts (an empty string for a ticked box, nothing for an unticked one), so
 * the browser path is the one tested.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does. It makes its own scratch database,
 * fog_editfield_site_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-site-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field site DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('site');
$t = new FogChecks();

/**
 * The real site page, stubbed as EfdPageStub says.
 */
class EftPage extends \FOG\Pages\SiteManagement
{
    use EfdPageStub;
}

$cfg = [
    'label' => 'site',
    'class' => EftPage::class,
    'node' => 'site',
    'tab' => 'site-general',
    'model' => 'Site',
    'optClass' => 'Site',
    'table' => 'sites',
    'idCol' => 'siteID',
    'names' => ['site', 'description', 'catchall'],
    'conflictKey' => 'description',
    'conflictInput' => 'description',
    // Site 1 is the one edited. true: site 1 is the catch-all. false: site 2
    // is, and ticking the box on site 1 must take it from site 2.
    'seed' => function (\PDO $pdo, $checked) {
        $pdo->exec('DELETE FROM `sites`');
        $pdo->exec(
            "INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES"
            . " (1, 'efsite', 'original description', " . ($checked ? '1' : 'NULL') . '),'
            . " (2, 'efother', 'the other site', " . ($checked ? 'NULL' : '1') . ')'
        );
    }
];

/**
 * The catch-all flag of both sites.
 *
 * @param \PDO $pdo the connection
 *
 * @return array site id => siteCatchAll (null or 1)
 */
function eftFlags(\PDO $pdo)
{
    $out = [];
    foreach ($pdo->query('SELECT `siteID`, `siteCatchAll` FROM `sites` ORDER BY `siteID`') as $row) {
        $out[(int)$row['siteID']] = null === $row['siteCatchAll'] ? null : (int)$row['siteCatchAll'];
    }
    return $out;
}

/**
 * Post the General form of site 1 with changes.
 *
 * @param array $cfg     the page's config
 * @param array $changes name => value; null removes the field
 *
 * @return array [status, error]
 */
function eftPost(array $cfg, array $changes)
{
    $post = efdDefaults(efdElements(efdGeneralForm($cfg)));
    foreach ($changes as $name => $value) {
        if (null === $value) {
            unset($post[$name]);
        } else {
            $post[$name] = $value;
        }
    }
    return efdPost(EftPage::class, 'site', 'site-general', efdBrowserPost($post));
}

efdGeneralChecks($t, $pdo, $cfg);

// ---------------------------------------------------------------------------
// The other-row writes of the catch-all box, asserted on their own.
// ---------------------------------------------------------------------------
// Ticking the box on a site that is not the catch-all takes the flag from the
// site that was.
($cfg['seed'])($pdo, false);
list($status, $error) = eftPost($cfg, ['catchall' => '']);
$t->check("catch-all: ticking the box on site 1 saves (202) [$status $error]", 202 === $status);
$t->check(
    'catch-all: ticking the box makes site 1 the catch-all and clears site 2 [' . json_encode(eftFlags($pdo)) . ']',
    [1 => 1, 2 => null] === eftFlags($pdo)
);

// Unticking it on the catch-all site clears only that site.
($cfg['seed'])($pdo, true);
list($status, $error) = eftPost($cfg, ['catchall' => null]);
$t->check("catch-all: unticking the box on site 1 saves (202) [$status $error]", 202 === $status);
$t->check(
    'catch-all: unticking clears site 1 and leaves site 2 alone [' . json_encode(eftFlags($pdo)) . ']',
    [1 => null, 2 => null] === eftFlags($pdo)
);

// Saving the catch-all site's General tab with the box still ticked (the form
// posts catchall="" and a changed description) keeps it the catch-all.
($cfg['seed'])($pdo, true);
$rendered = efdDefaults(efdElements(efdGeneralForm($cfg)));
$t->check(
    'catch-all: the rendered box of the catch-all site posts an empty string',
    array_key_exists('catchall', $rendered) && '' === $rendered['catchall']
);
list($status, $error) = eftPost($cfg, ['description' => 'edited while ticked']);
$t->check("catch-all: saving the catch-all site with the box ticked saves (202) [$status $error]", 202 === $status);
$t->check(
    'catch-all: the catch-all site stays the catch-all after that save [' . json_encode(eftFlags($pdo)) . ']',
    [1 => 1, 2 => null] === eftFlags($pdo)
);

// A post of the form as rendered leaves both flags where they were.
foreach ([true, false] as $checked) {
    ($cfg['seed'])($pdo, $checked);
    $before = eftFlags($pdo);
    eftPost($cfg, []);
    $t->check(
        'catch-all: the form as rendered leaves both flags alone (site '
        . ($checked ? '1' : '2') . ' holds it) [' . json_encode(eftFlags($pdo)) . ']',
        $before === eftFlags($pdo)
    );
}

// ---------------------------------------------------------------------------
// A post the page refuses before save() leaves the flags alone: a rename onto
// the other site's name, with the box ticked.
// ---------------------------------------------------------------------------
($cfg['seed'])($pdo, false);
list($status, $error) = eftPost($cfg, ['catchall' => '', 'site' => 'efother']);
$t->check("refused: a rename onto an existing name answers 400 [$status $error]", 400 === $status);
$t->check(
    'refused: the flags are untouched, site 2 is still the catch-all [' . json_encode(eftFlags($pdo)) . ']',
    [1 => null, 2 => 1] === eftFlags($pdo)
);

// ---------------------------------------------------------------------------
// A stale baseline: another admin changes the description, this user changes
// it too AND ticks the catch-all box. The save is refused (409), and the
// catch-all stays where it was on both sites. The site form holds no secret.
// ---------------------------------------------------------------------------
($cfg['seed'])($pdo, false);
$flagsBefore = eftFlags($pdo);
$result = efdStaleConflict($pdo, $cfg, ['catchall' => '']);
efdConflictChecks($t, $cfg, $result);
$t->check(
    'conflict: with the box ticked, neither site\'s siteCatchAll changed ['
    . json_encode($flagsBefore) . ' -> ' . json_encode(eftFlags($pdo)) . ']',
    [1 => null, 2 => 1] === $flagsBefore && $flagsBefore === eftFlags($pdo)
);

// The same, unticking the box on the catch-all site: it stays the catch-all.
$cfgOn = ['label' => 'site (unticking)', 'conflictChecked' => true] + $cfg;
efdConflictChecks($t, $cfgOn, efdStaleConflict($pdo, $cfgOn, ['catchall' => null]));
$t->check(
    'conflict: unticking with a stale baseline leaves site 1 the catch-all [' . json_encode(eftFlags($pdo)) . ']',
    [1 => 1, 2 => null] === eftFlags($pdo)
);

$t->finish();
