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

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/edit-field-db.php';

// Child modes. SNAP_CHILD=1 is one real router request in a php-cgi child (the
// parent's wsafeRequest()). EFT_UI_CHILD=<database> is one UI delete in a CLI
// child at production depth (see eftUiDelete() below).
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (false !== getenv('EFT_UI_CHILD')) {
    eftUiChild();
    exit(0);
}

/**
 * One UI delete of the site page at production depth: Route::$_rethrowDepth
 * stays 0, as in a real request.
 *
 * At that depth Route::sendResponse() ends the request itself, inside
 * Site::destroy() -> Route::deletemass() -> RouteProblem::caught() -> breakHead()
 * (echo, exit). FOGPage::delete()'s own catch never runs for a router
 * refusal, so what the browser reads is the router's problem document, and
 * the status is the router's. This child captures exactly that: stdout is the
 * body, and a shutdown function (which runs after that exit) prints the status
 * the CLI recorded.
 *
 * Environment: EFT_UI_CHILD the scratch database, EFT_UI_PATH ui-single,
 * ui-mass, os-cascade or os-hook-refusal (a DELETE /os/7 with a
 * DELETEMASS_API listener; see the branch below), EFT_UI_IDS the site ids (comma list), EFT_UI_PERMS the caller's
 * permissions (comma list, '*' is unrestricted).
 *
 * @return void
 */
function eftUiChild()
{
    FogTestHarness::boot('site-ui-child');
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    apiRouteBindRealDb((string)getenv('EFT_UI_CHILD'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    foreach (
        [
            '_initialized' => true,
            'requesturi' => '/fog/management/index.php?node=site&sub=delete',
            'reqmethod' => 'POST',
            'post' => true,
            'ajax' => true,
            'httpproto' => 'https',
            'httphost' => '192.168.1.100',
            'remoteaddr' => '192.168.102.20',
            'scriptname' => '/fog/management/index.php',
            'querystring' => 'node=site&sub=delete',
        ] as $property => $value
    ) {
        FogTestHarness::setStatic('FOGBase', $property, $value);
    }
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', (string)getenv('EFT_UI_PERMS'))]);
    require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
    $ids = array_map('intval', explode(',', (string)getenv('EFT_UI_IDS')));
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['_csrf_token'] = 'eft-token';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'eft-token';
    $GLOBALS['node'] = 'site';
    $GLOBALS['sub'] = 'delete';
    $GLOBALS['id'] = $ids[0];
    $GLOBALS['filter_input_array_fixture'] = ['remitems' => $ids];
    $_POST = ['remitems' => $ids];
    register_shutdown_function(static function () {
        echo "\nEFT-STATUS=" . (int)http_response_code() . "\n";
    });
    if (in_array(getenv('EFT_UI_PATH'), ['os-cascade', 'os-hook-refusal'], true)) {
        // DELETE /os/7 at production depth, with a DELETEMASS_API listener.
        // os-cascade: the listener adds the catch-all site to the cascade,
        // and the site gate refuses inside the delete's transaction.
        // os-hook-refusal: the listener refuses the delete itself, as a
        // plugin may: it writes the inline DENIED row and ends the request
        // with a 403 (exit) inside the transaction.
        $hookManager = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager');
        if (PHP_VERSION_ID < 80100) {
            $hookManager->setAccessible(true);
        }
        $refuse = 'os-hook-refusal' === getenv('EFT_UI_PATH');
        $hookManager->getValue()->register(
            'DELETEMASS_API',
            static function ($arguments) use ($refuse) {
                if ('os' !== $arguments['classname']) {
                    return;
                }
                if (!$refuse) {
                    $arguments['removeItems']['site'] = ['id' => [1]];
                } elseif (\FOG\Auth\Authorization::refuses('eftplugin.delete')) {
                    \FOG\Router\Route::setErrorMessage(
                        'A plugin refused the delete',
                        \FOG\Router\HTTPResponseCodes::HTTP_FORBIDDEN
                    );
                }
            }
        );
        // The router's gate row, written before the transaction opens.
        $gate = \FOG\Audit\Audit::record(['type' => 'eft.gate', 'permission' => 'os.delete', 'outcome' => 'allowed']);
        echo "\nEFT-GATE=" . ($gate ? (int)$gate->get('id') : 0) . "\n";
        \FOG\Router\Route::deletemass('os', ['id' => [7]]);
        echo "\nEFT-RETURNED\n";
        return;
    }
    // The session and CSRF gate is not under test; the router is.
    $page = new class extends \FOG\Pages\SiteManagement {
        public static function checkAuthAndCSRF()
        {
        }
    };
    if ('ui-mass' === getenv('EFT_UI_PATH')) {
        $page->deletemulti();
    } else {
        $page->delete();
    }
    echo "\nEFT-RETURNED\n";
}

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

// ---------------------------------------------------------------------------
// The catch-all gate: only an unrestricted user may set or clear the flag, a
// restricted site.edit holder gets 403 and a DENIED audit row, and every
// change by an unrestricted user writes one site.catchall ALLOWED row plus a
// change row for each site whose flag moved.
// ---------------------------------------------------------------------------

/**
 * Acts as a user holding exactly these permissions ('*' is unrestricted).
 *
 * @param array $perms the permissions
 *
 * @return void
 */
function eftAs(array $perms)
{
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
}

/**
 * Every name, description and flag of both sites.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function eftRows(\PDO $pdo)
{
    return $pdo->query(
        'SELECT `siteID`, `siteName`, `siteDesc`, `siteCatchAll` FROM `sites` ORDER BY `siteID`'
    )->fetchAll(\PDO::FETCH_ASSOC);
}

/**
 * The site.catchall audit headers.
 *
 * @param \PDO $pdo the connection
 *
 * @return array [outcome, subject id, label, permission, text], by id
 */
function eftHeaders(\PDO $pdo)
{
    return $pdo->query(
        "SELECT `alOutcome`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alText` FROM `auditLog` "
        . "WHERE `alType` = 'site.catchall' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_NUM);
}

/**
 * The catchall change rows.
 *
 * @param \PDO $pdo the connection
 *
 * @return array [subject id, label, old, new], by id
 */
function eftChanges(\PDO $pdo)
{
    return $pdo->query(
        "SELECT `acSubjectID`, `acSubjectLabel`, `acOldValue`, `acNewValue` FROM `auditChange` "
        . "WHERE `acField` = 'catchall' ORDER BY `acID`"
    )->fetchAll(\PDO::FETCH_NUM);
}

/**
 * Empties both audit tables so a case counts only its own rows.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function eftClearAudit(\PDO $pdo)
{
    $pdo->exec('DELETE FROM `auditLog`');
    $pdo->exec('DELETE FROM `auditChange`');
}

const EFT_REFUSAL = 'Only an unrestricted user can change the catch-all site';

// Unrestricted ticks: set, previous cleared, one ALLOWED header, two change rows.
($cfg['seed'])($pdo, false);
eftClearAudit($pdo);
eftAs(['*']);
list($status, $error) = eftPost($cfg, ['catchall' => '']);
$t->check("gate: unrestricted ticking saves (202) [$status $error]", 202 === $status);
$t->check('gate: unrestricted ticking sets site 1 and clears site 2 [' . json_encode(eftFlags($pdo)) . ']', [1 => 1, 2 => null] === eftFlags($pdo));
$t->check(
    'gate: unrestricted ticking writes one ALLOWED site.catchall header [' . json_encode(eftHeaders($pdo)) . ']',
    [['allowed', 1, 'efsite', 'site.edit', 'Set the catch-all site']] === eftHeaders($pdo)
);
$t->check(
    'gate: unrestricted ticking writes a change row for each site [' . json_encode(eftChanges($pdo)) . ']',
    [[1, 'efsite', '', '1'], [2, 'efother', '1', '']] === eftChanges($pdo)
);

// Unrestricted unticks: cleared, one ALLOWED header, one change row.
($cfg['seed'])($pdo, true);
eftClearAudit($pdo);
eftAs(['*']);
list($status, $error) = eftPost($cfg, ['catchall' => null]);
$t->check("gate: unrestricted unticking saves (202) [$status $error]", 202 === $status);
$t->check('gate: unrestricted unticking clears site 1 [' . json_encode(eftFlags($pdo)) . ']', [1 => null, 2 => null] === eftFlags($pdo));
$t->check(
    'gate: unrestricted unticking writes one ALLOWED header [' . json_encode(eftHeaders($pdo)) . ']',
    [['allowed', 1, 'efsite', 'site.edit', 'Cleared the catch-all site']] === eftHeaders($pdo)
);
$t->check(
    'gate: unrestricted unticking writes one change row [' . json_encode(eftChanges($pdo)) . ']',
    [[1, 'efsite', '1', '']] === eftChanges($pdo)
);

// Restricted ticks: 403, nothing written (name, description, flag), previous
// catch-all intact, one DENIED header and no change row.
foreach ([
    'ticking' => [false, ['catchall' => ''], 'Refused: tried to set the catch-all site'],
    'unticking the catch-all' => [true, ['catchall' => null], 'Refused: tried to clear the catch-all site']
] as $what => $case) {
    ($cfg['seed'])($pdo, $case[0]);
    eftClearAudit($pdo);
    $rowsBefore = eftRows($pdo);
    eftAs(['site.edit']);
    list($status, $error) = eftPost($cfg, $case[1] + ['site' => 'renamed by restricted', 'description' => 'edited by restricted']);
    $t->check("gate: restricted $what answers 403 [$status $error]", 403 === $status);
    $t->check("gate: restricted $what keeps the message [$error]", EFT_REFUSAL === $error);
    $t->check(
        "gate: restricted $what writes no column: name, description and both flags unchanged",
        $rowsBefore === eftRows($pdo)
    );
    $t->check(
        "gate: restricted $what writes one DENIED header naming the direction [" . json_encode(eftHeaders($pdo)) . ']',
        [['denied', 1, 'efsite', 'site.edit', $case[2]]] === eftHeaders($pdo)
    );
    $t->check("gate: restricted $what writes no change row", [] === eftChanges($pdo));
}

// Restricted, box unchanged, a description change: the catch-all site is
// refused (403, one DENIED site.catchall row), and a site the caller does not
// belong to is refused too (403, a site.manage row, so no site.catchall row).
// Nothing is written either way (#2748: the description follows the gate).
($cfg['seed'])($pdo, true);
eftClearAudit($pdo);
$rowsBefore = eftRows($pdo);
eftAs(['site.edit']);
list($status, $error) = eftPost($cfg, ['description' => 'saved by restricted, box ticked']);
$t->check("gate: restricted description change of the catch-all site, box still ticked, answers 403 [$status $error]", 403 === $status);
$t->check('gate: that save writes nothing', $rowsBefore === eftRows($pdo));
$t->check(
    'gate: that save writes one DENIED site.catchall header and no change row [' . json_encode(eftHeaders($pdo)) . ']',
    1 === count(eftHeaders($pdo)) && 'denied' === eftHeaders($pdo)[0][0] && [] === eftChanges($pdo)
);

($cfg['seed'])($pdo, false);
eftClearAudit($pdo);
$rowsBefore = eftRows($pdo);
eftAs(['site.edit']);
list($status, $error) = eftPost($cfg, ['description' => 'saved by restricted, box unticked']);
$t->check("gate: restricted description change of a site they do not belong to, box unticked, answers 403 [$status $error]", 403 === $status);
$t->check('gate: that save writes nothing', $rowsBefore === eftRows($pdo));
$t->check('gate: that save writes no site.catchall row', [] === eftHeaders($pdo) && [] === eftChanges($pdo));

// A refused save (409, stale baseline) by an unrestricted user: no flag change
// and no site.catchall row of any kind.
($cfg['seed'])($pdo, false);
eftClearAudit($pdo);
eftAs(['*']);
$result = efdStaleConflict($pdo, $cfg, ['catchall' => '']);
$t->check("gate: an unrestricted stale-baseline save answers 409 [{$result['status']}]", 409 === $result['status']);
$t->check('gate: the 409 leaves the flags alone [' . json_encode(eftFlags($pdo)) . ']', [1 => null, 2 => 1] === eftFlags($pdo));
$t->check('gate: the 409 writes no site.catchall row', [] === eftHeaders($pdo) && [] === eftChanges($pdo));

// REST. Route::edit() and Route::create() copy a body into a model through
// the databaseFields loops (RouteEntityWrite::_applyEditFields / _applyCreateFields).
// `catchall` is an additionalFields entry and `siteCatchAll` is a column no
// friendly key names, so neither loop reaches them. Driven here through those
// real appliers and the real Site::save(), as an unrestricted and a
// restricted caller: the column must not change either way.
$applyEdit = new \ReflectionMethod('FOG\Router\RouteEntityWrite', '_applyEditFields');
$applyCreate = new \ReflectionMethod('FOG\Router\RouteEntityWrite', '_applyCreateFields');
if (PHP_VERSION_ID < 80100) {
    $applyEdit->setAccessible(true);
    $applyCreate->setAccessible(true);
}
$classVars = function () {
    $m = new \ReflectionMethod(\FOG\Router\RouteRead::class, '_classVars');
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }
    return $m->invoke(null, 'Site');
};
foreach ([['unrestricted', ['*']], ['restricted', ['site.edit']]] as $caller) {
    foreach ([false, true] as $checked) {
        $state = $caller[0] . ', site 1 ' . ($checked ? 'is' : 'is not') . ' the catch-all';
        ($cfg['seed'])($pdo, $checked);
        eftAs($caller[1]);
        $before = eftRows($pdo);
        $site = new \FOG\Items\Site(1);
        // No `name` in the body: set() marks a key dirty even for the value
        // it already holds, and a restricted caller is refused a write to
        // the name of the catch-all (#2748). This case is about the flag.
        $body = (object)['catchall' => 1, 'siteCatchAll' => 1];
        $applyEdit->invoke(null, $site, 'site', $classVars(), $body);
        $site->save();
        $t->check("REST edit body with catchall=1 ($state): no column changed", $before === eftRows($pdo));
        $body = (object)['catchall' => null, 'siteCatchAll' => null];
        $site = new \FOG\Items\Site(1);
        $applyEdit->invoke(null, $site, 'site', $classVars(), $body);
        $site->save();
        $t->check("REST edit body with catchall=null ($state): no column changed", $before === eftRows($pdo));
    }
    // Create: a new site posted with catchall=1 is not the catch-all.
    ($cfg['seed'])($pdo, false);
    eftAs($caller[1]);
    $new = new \FOG\Items\Site();
    $applyCreate->invoke(null, $new, 'site', $classVars(), (object)['name' => 'efnew-' . $caller[0], 'catchall' => 1, 'siteCatchAll' => 1]);
    $new->save();
    $t->check(
        'REST create body with catchall=1 (' . $caller[0] . '): the new site is not the catch-all, site 2 still is ['
        . json_encode(eftFlags($pdo)) . ']',
        1 === (int)$pdo->query('SELECT COUNT(*) FROM `sites` WHERE `siteCatchAll` IS NOT NULL')->fetchColumn()
        && 1 === (int)$pdo->query('SELECT `siteCatchAll` FROM `sites` WHERE `siteID` = 2')->fetchColumn()
        && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `sites` WHERE `siteName` = 'efnew-" . $caller[0] . "'")->fetchColumn()
    );
}
eftAs(['*']);

// ---------------------------------------------------------------------------
// Deleting the catch-all site clears the flag, so only an unrestricted user may
// (Site::assertCatchAllDeletable(), called by Route::deletemass() for every
// site delete). A mass delete that includes it is refused whole.
//
// Route::$_rethrowDepth is raised so the router's response comes back as an
// exception, which the page handlers turn into their own answer, as the
// bundle scope tests do.
// ---------------------------------------------------------------------------
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$_SERVER['REQUEST_METHOD'] = 'POST';
// delete() and deletemulti() call FOGBase::checkAuthAndCSRF() itself, which
// the page stub does not reach, so a real token goes with the request.
$_SESSION['_csrf_token'] = 'eft-token';
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'eft-token';
const EFT_DELETE_REFUSAL = 'Only an unrestricted user can delete the catch-all site';

/**
 * The ids of the sites that still exist.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function eftSiteIDs(\PDO $pdo)
{
    return array_map('intval', $pdo->query('SELECT `siteID` FROM `sites` ORDER BY `siteID`')->fetchAll(\PDO::FETCH_COLUMN));
}

/**
 * One delete, by one path.
 *
 * @param string $path ui-single, ui-mass or rest
 * @param array  $ids  the site ids
 *
 * @return array [status, text of the answer]
 */
function eftDelete($path, array $ids)
{
    $status = 200;
    $text = '';
    try {
        if ('rest' === $path) {
            \FOG\Router\Route::delete('Site', $ids[0]);
        } else {
            efdRequest('site', '', []);
            $GLOBALS['sub'] = 'delete';
            $GLOBALS['id'] = $ids[0];
            $GLOBALS['filter_input_array_fixture'] = ['remitems' => $ids];
            $_POST = ['remitems' => $ids];
            $page = new EftPage();
            if ('ui-single' === $path) {
                $page->delete();
            } else {
                $page->deletemulti();
            }
        }
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $text = json_encode($sent->body);
    } catch (\RuntimeException $e) {
        $status = $e->getCode();
        $text = $e->getMessage();
    }
    return [$status, $text];
}

foreach (['ui-single' => [1], 'ui-mass' => [1, 2], 'rest' => [1]] as $path => $ids) {
    // Restricted: the catch-all is refused, nothing is deleted, one DENIED row.
    ($cfg['seed'])($pdo, true);
    eftClearAudit($pdo);
    eftAs(['site.delete']);
    list($status, $text) = eftDelete($path, $ids);
    $t->check("delete gate ($path): a restricted user deleting the catch-all answers 403 [$status]", 403 === $status);
    $t->check("delete gate ($path): the answer carries the message", false !== strpos($text, EFT_DELETE_REFUSAL));
    $t->check("delete gate ($path): no site was deleted [" . json_encode(eftSiteIDs($pdo)) . ']', [1, 2] === eftSiteIDs($pdo));
    $t->check(
        "delete gate ($path): one DENIED header [" . json_encode(eftHeaders($pdo)) . ']',
        [['denied', 1, 'efsite', 'site.delete', 'Refused: tried to delete the catch-all site']] === eftHeaders($pdo)
    );

    // Restricted, a site that is not the catch-all and that the user belongs
    // to: unchanged behavior. (A site the user does not belong to is refused;
    // tests/site-manage-gate-db.test.php.)
    ($cfg['seed'])($pdo, true);
    $pdo->exec('DELETE FROM `siteUserMembers`');
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
    // Another site remains: only full access may delete the last one.
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`) VALUES (3, 'efremains', '')");
    \FOG\Auth\SiteScope::forgetCaches();
    eftClearAudit($pdo);
    eftAs(['site.delete']);
    list($status, $text) = eftDelete($path, [2]);
    $t->check("delete gate ($path): a restricted user deleting another site answers 200 [$status $text]", 200 === $status);
    $t->check(
        "delete gate ($path): only that site is gone and the catch-all stays [" . json_encode(eftSiteIDs($pdo)) . ' ' . json_encode(eftFlags($pdo)) . ']',
        [1, 3] === eftSiteIDs($pdo) && 1 === eftFlags($pdo)[1]
    );
    $t->check("delete gate ($path): that delete writes no site.catchall row", [] === eftHeaders($pdo));

    // Unrestricted: the catch-all is deleted, one ALLOWED row.
    ($cfg['seed'])($pdo, true);
    eftClearAudit($pdo);
    eftAs(['*']);
    list($status, $text) = eftDelete($path, $ids);
    $t->check("delete gate ($path): an unrestricted user deleting the catch-all answers 200 [$status $text]", 200 === $status);
    $t->check(
        "delete gate ($path): the catch-all is gone [" . json_encode(eftSiteIDs($pdo)) . ']',
        !in_array(1, eftSiteIDs($pdo), true)
    );
    $t->check(
        "delete gate ($path): one ALLOWED header [" . json_encode(eftHeaders($pdo)) . ']',
        [['allowed', 1, 'efsite', 'site.delete', 'Cleared the catch-all site (site deleted)']] === eftHeaders($pdo)
    );
}

// ---------------------------------------------------------------------------
// The side rows leave the request's own gate row alone. The router writes a
// header at its authorization gate and hangs the request's change rows off it
// (Audit::current()). A site.catchall row is a second fact about the request,
// so it must not become the current header; and a refusal must read denied on
// the gate row too, because sendResponse() skips markOutcome() for a 403.
// ---------------------------------------------------------------------------
foreach (
    [
        'refused edit' => [['site.edit'], false, ['catchall' => ''], 'denied'],
        'allowed edit' => [['*'], false, ['catchall' => ''], 'allowed']
    ] as $what => $case
) {
    ($cfg['seed'])($pdo, $case[1]);
    eftClearAudit($pdo);
    eftAs($case[0]);
    $gate = \FOG\Audit\Audit::record(['type' => 'eft.gate', 'permission' => 'site.edit', 'outcome' => 'allowed']);
    $gateID = $gate ? (int)$gate->get('id') : 0;
    eftPost($cfg, $case[2]);
    $t->check("gate row ($what): the gate row is still the request's current header", \FOG\Audit\Audit::current() === $gate);
    $t->check(
        "gate row ($what): the gate row reads " . $case[3],
        $case[3] === $pdo->query("SELECT `alOutcome` FROM `auditLog` WHERE `alID` = $gateID")->fetchColumn()
    );
    FogTestHarness::setStatic('Audit', '_current', null);
}
foreach (['ui-single' => [1], 'rest' => [1]] as $path => $ids) {
    ($cfg['seed'])($pdo, true);
    eftClearAudit($pdo);
    eftAs(['site.delete']);
    $gate = \FOG\Audit\Audit::record(['type' => 'eft.gate', 'permission' => 'site.delete', 'outcome' => 'allowed']);
    $gateID = $gate ? (int)$gate->get('id') : 0;
    eftDelete($path, $ids);
    $t->check("gate row (delete $path): the gate row is still the request's current header", \FOG\Audit\Audit::current() === $gate);
    $t->check(
        "gate row (delete $path): a refused delete reads denied on the gate row too",
        'denied' === $pdo->query("SELECT `alOutcome` FROM `auditLog` WHERE `alID` = $gateID")->fetchColumn()
    );
    FogTestHarness::setStatic('Audit', '_current', null);
}

// ---------------------------------------------------------------------------
// Fails closed. If the catch-all lookup cannot answer, a caller who is not
// unrestricted is refused (403), for any site id, and nothing is deleted.
// SiteScope::catchAllID() answers 0 on a query error, and 0 would read as
// "none of these is the catch-all". The lookup is made to fail by renaming the
// column it reads; it is renamed back afterward.
// ---------------------------------------------------------------------------
foreach (['ui-single' => [1], 'rest' => [2], 'ui-mass' => [1, 2]] as $path => $ids) {
    ($cfg['seed'])($pdo, true);
    eftClearAudit($pdo);
    eftAs(['site.delete']);
    $pdo->exec('ALTER TABLE `sites` RENAME COLUMN `siteCatchAll` TO `siteCatchAllX`');
    try {
        list($status, $text) = eftDelete($path, $ids);
        $remaining = eftSiteIDs($pdo);
        $headers = eftHeaders($pdo);
    } finally {
        $pdo->exec('ALTER TABLE `sites` RENAME COLUMN `siteCatchAllX` TO `siteCatchAll`');
    }
    $t->check("fail closed ($path " . implode(',', $ids) . "): a lookup that fails answers 403 [$status $text]", 403 === $status);
    $t->check("fail closed ($path): nothing was deleted [" . json_encode($remaining) . ']', [1, 2] === $remaining);
    $t->check(
        "fail closed ($path): one DENIED site.catchall row says the check could not run [" . json_encode($headers) . ']',
        1 === count($headers) && 'denied' === $headers[0][0] && 'Refused: could not check for the catch-all site' === $headers[0][4]
    );
}
// An unrestricted caller is never refused by a failed lookup, but the delete
// may have cleared the flag, so it still writes an ALLOWED row that says the
// check failed. Run inside the same failing-lookup window.
($cfg['seed'])($pdo, true);
// The restricted cases above leave their DENIED rows; this case counts its own.
eftClearAudit($pdo);
eftAs(['*']);
$pdo->exec('ALTER TABLE `sites` RENAME COLUMN `siteCatchAll` TO `siteCatchAllX`');
try {
    list($status, $text) = eftDelete('rest', [2]);
    $remaining = eftSiteIDs($pdo);
    $headers = eftHeaders($pdo);
} finally {
    $pdo->exec('ALTER TABLE `sites` RENAME COLUMN `siteCatchAllX` TO `siteCatchAll`');
}
$t->check("fail closed: an unrestricted caller still deletes when the lookup fails [$status]", 200 === $status && [1] === $remaining);
$t->check(
    'fail closed: the unrestricted delete writes one ALLOWED site.catchall row saying the check failed [' . json_encode($headers) . ']',
    1 === count($headers) && 'allowed' === $headers[0][0]
    && false !== strpos((string)$headers[0][4], 'the catch-all check failed')
);
// With a working lookup, an unrestricted delete of an ordinary site writes no row.
($cfg['seed'])($pdo, true);
eftClearAudit($pdo);
eftAs(['*']);
list($status, $text) = eftDelete('rest', [2]);
$t->check("an unrestricted caller deletes an ordinary site with no catch-all row [$status]", 200 === $status && [1] === eftSiteIDs($pdo) && [] === eftHeaders($pdo));

// ---------------------------------------------------------------------------
// The gate runs at every depth. A plugin's DELETEMASS_API listener can add
// 'site' to the removeItems of ANOTHER class's delete; that cascade deletes
// sites through Route::deletemass() at depth 1. Driven through the real
// deletemass() and the real HookManager, with a listener that does exactly
// that when an `os` row is deleted.
// ---------------------------------------------------------------------------
$hookManager = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager');
if (PHP_VERSION_ID < 80100) {
    $hookManager->setAccessible(true);
}
// A closure is a listener the manager accepts with no Hook subclass.
$hookManager->getValue()->register(
    'DELETEMASS_API',
    static function ($arguments) {
        if ('os' === $arguments['classname']) {
            $arguments['removeItems']['site'] = ['id' => [1]];
        }
    }
);
foreach ([['site.delete', 403], ['*', 200]] as $case) {
    ($cfg['seed'])($pdo, true);
    $pdo->exec('DELETE FROM `os`');
    $pdo->exec("INSERT INTO `os` (`osID`, `osName`, `osDescription`) VALUES (7, 'efos', 'd')");
    eftClearAudit($pdo);
    eftAs([$case[0]]);
    // The router's gate row, written before the delete opens its
    // transaction, as the router writes it.
    $gate = \FOG\Audit\Audit::record(['type' => 'eft.gate', 'permission' => 'os.delete', 'outcome' => 'allowed']);
    $gateID = $gate ? (int)$gate->get('id') : 0;
    $status = 200;
    $text = '';
    try {
        \FOG\Router\Route::deletemass('os', ['id' => [7]]);
    } catch (\RuntimeException $e) {
        $status = $e->getCode();
        $text = $e->getMessage();
    }
    $gateOutcome = $pdo->query("SELECT `alOutcome` FROM `auditLog` WHERE `alID` = $gateID")->fetchColumn();
    FogTestHarness::setStatic('Audit', '_current', null);
    $label = '*' === $case[0] ? 'unrestricted' : 'restricted';
    $t->check("cascade depth ($label): a site added to the cascade answers {$case[1]} [$status $text]", $case[1] === $status);
    // The refusal marks the gate row denied inside the rolled-back
    // transaction, and sendResponse() skips markOutcome() for a 403.
    $t->check(
        "cascade depth ($label): the gate row reads " . (403 === $case[1] ? 'denied' : 'allowed') . " [$gateOutcome]",
        (403 === $case[1] ? 'denied' : 'allowed') === $gateOutcome
    );
    if (403 === $case[1]) {
        $t->check("cascade depth ($label): the catch-all survives [" . json_encode(eftSiteIDs($pdo)) . ']', [1, 2] === eftSiteIDs($pdo));
        $t->check(
            "cascade depth ($label): one DENIED header [" . json_encode(eftHeaders($pdo)) . ']',
            [['denied', 1, 'efsite', 'site.delete', 'Refused: tried to delete the catch-all site']] === eftHeaders($pdo)
        );
    } else {
        $t->check("cascade depth ($label): the catch-all is deleted [" . json_encode(eftSiteIDs($pdo)) . ']', [2] === eftSiteIDs($pdo));
        $t->check(
            "cascade depth ($label): one ALLOWED header [" . json_encode(eftHeaders($pdo)) . ']',
            [['allowed', 1, 'efsite', 'site.delete', 'Cleared the catch-all site (site deleted)']] === eftHeaders($pdo)
        );
    }
}
FogTestHarness::setStatic('Route', '_rethrowDepth', 0);
eftAs(['*']);

// A header written inside the transaction, then marked denied: the rollback
// takes the row itself, and the denial puts it back.
$txDB = FogTestHarness::getStatic('FOGBase', 'DB');
eftClearAudit($pdo);
$gate = null;
try {
    $txDB->transaction(static function () use (&$gate) {
        $gate = \FOG\Audit\Audit::record(['type' => 'eft.gate', 'permission' => 'os.delete', 'outcome' => 'allowed']);
        \FOG\Audit\Audit::markOutcome('denied', 'refused inside the transaction');
        throw new \RuntimeException('refused', 403);
    });
} catch (\RuntimeException $e) {
}
$gateID = $gate ? (int)$gate->get('id') : 0;
$row = $pdo->query("SELECT `alOutcome`, `alText` FROM `auditLog` WHERE `alID` = $gateID")->fetch(\PDO::FETCH_NUM);
$t->check(
    'a header written and marked denied inside a rolled-back transaction is back, denied [' . json_encode($row) . ']',
    ['denied', 'refused inside the transaction'] === $row
);
$t->check('and it is written once', 1 === (int)$pdo->query('SELECT COUNT(*) FROM `auditLog`')->fetchColumn());
FogTestHarness::setStatic('Audit', '_current', null);

// A DENIED header written inside the transaction is written again as a new
// row. The request's current header follows it, so nothing later writes to
// the id the rollback took.
eftClearAudit($pdo);
$gate = null;
try {
    $txDB->transaction(static function () use (&$gate) {
        $gate = \FOG\Audit\Audit::record(['type' => 'eft.gate', 'permission' => 'os.delete', 'outcome' => 'denied']);
        throw new \RuntimeException('refused', 403);
    });
} catch (\RuntimeException $e) {
}
$current = \FOG\Audit\Audit::current();
$ids = array_map('intval', $pdo->query("SELECT `alID` FROM `auditLog` WHERE `alType` = 'eft.gate'")->fetchAll(\PDO::FETCH_COLUMN));
$t->check(
    'after the replay the current header is the row that exists [' . json_encode($ids) . ' current '
    . ($current ? (int)$current->get('id') : 0) . ']',
    $current instanceof \FOG\Items\AuditLog && $current !== $gate && [(int)$current->get('id')] === $ids
);
\FOG\Audit\Audit::identify('os', 7, 'efos');
$t->check(
    'and a later identify() names that row, and writes no second one ['
    . json_encode($pdo->query("SELECT `alID`, `alSubjectID` FROM `auditLog` WHERE `alType` = 'eft.gate'")->fetchAll(\PDO::FETCH_NUM)) . ']',
    1 === (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'eft.gate' AND `alSubjectID` = 7")->fetchColumn()
    && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'eft.gate'")->fetchColumn()
);
FogTestHarness::setStatic('Audit', '_current', null);

// ---------------------------------------------------------------------------
// The real router, end to end (the model is api-duplicate-create-409-db). One
// php-cgi child per request, against a scratch database of its own, on both
// prefixes. User 1 holds the permissions SNAP_PERMS names ('*' by default).
// ---------------------------------------------------------------------------
$rdb = wsafeSetup();
$rpdo = wsafePdo($rdb);
$rseed = static function ($checked) use ($rpdo) {
    $rpdo->exec('DELETE FROM `sites`');
    $rpdo->exec('DELETE FROM `auditLog`');
    $rpdo->exec('DELETE FROM `auditChange`');
    $rpdo->exec(
        "INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`, `siteCatchAll`) VALUES"
        . " (1, 'efsite', 'original description', " . ($checked ? '1' : 'NULL') . '),'
        . " (2, 'efother', 'the other site', " . ($checked ? 'NULL' : '1') . ')'
    );
};
$rIDs = static function () use ($rpdo) {
    return array_map('intval', $rpdo->query('SELECT `siteID` FROM `sites` ORDER BY `siteID`')->fetchAll(\PDO::FETCH_COLUMN));
};
$rHeaders = static function () use ($rpdo) {
    $rows = $rpdo->query(
        "SELECT `alOutcome`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alText` FROM `auditLog` "
        . "WHERE `alType` = 'site.catchall' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_NUM);
    // The driver returns alSubjectID as an int on some servers and as a
    // string on others (MariaDB 11.8), so compare it as an int.
    return array_map(static function ($row) {
        $row[1] = (int)$row[1];
        return $row;
    }, $rows);
};
foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    // A restricted token user (site.delete, not '*'): 403 auth.forbidden.
    $rseed(true);
    $r = wsafeRequest(__FILE__, $rdb, 'DELETE', $prefix . '/site/1', '', ['SNAP_PERMS' => 'site.delete']);
    $body = json_decode($r['body'], true);
    $t->check("router $label: a restricted DELETE of the catch-all answers 403 [{$r['status']}]", 403 === $r['status']);
    $t->check("router $label: the problem code is auth.forbidden [" . ($body['code'] ?? '') . ']', 'auth.forbidden' === ($body['code'] ?? ''));
    $t->check(
        "router $label: the body carries the refusal [" . ($body['detail'] ?? $r['body']) . ']',
        false !== strpos((string)($body['detail'] ?? ''), EFT_DELETE_REFUSAL)
    );
    $t->check("router $label: nothing was deleted [" . json_encode($rIDs()) . ']', [1, 2] === $rIDs());
    $t->check(
        "router $label: one DENIED site.catchall row [" . json_encode($rHeaders()) . ']',
        [['denied', 1, 'efsite', 'site.delete', 'Refused: tried to delete the catch-all site']] === $rHeaders()
    );
    $denied = (int)$rpdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alOutcome` = 'denied'")->fetchColumn();
    $t->check(
        "router $label: the request's own gate row reads denied too, so two denied rows in all [$denied]",
        2 === $denied
    );

    // Restricted, another site the user belongs to: allowed, as before.
    $rseed(true);
    $rpdo->exec('DELETE FROM `siteUserMembers`');
    $rpdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
    // Another site remains: only full access may delete the last one.
    $rpdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`) VALUES (3, 'efremains', '')");
    $r = wsafeRequest(__FILE__, $rdb, 'DELETE', $prefix . '/site/2', '', ['SNAP_PERMS' => 'site.delete']);
    $t->check("router $label: a restricted DELETE of another site answers 200 [{$r['status']}]", 200 === $r['status'] && [1, 3] === $rIDs());

    // Unrestricted: the catch-all is deleted, one ALLOWED row.
    $rseed(true);
    $r = wsafeRequest(__FILE__, $rdb, 'DELETE', $prefix . '/site/1', '');
    $t->check("router $label: an unrestricted DELETE of the catch-all answers 200 [{$r['status']}]", 200 === $r['status']);
    $t->check("router $label: the catch-all is gone [" . json_encode($rIDs()) . ']', [2] === $rIDs());
    $t->check(
        "router $label: one ALLOWED site.catchall row [" . json_encode($rHeaders()) . ']',
        [['allowed', 1, 'efsite', 'site.delete', 'Cleared the catch-all site (site deleted)']] === $rHeaders()
    );
}

// ---------------------------------------------------------------------------
// A Bearer token whose owner holds '*' but whose scope list is narrower is not
// unrestricted: the real token path binds the scope, and the gate reads the
// narrowed permissions. The same token deletes a site the owner belongs to.
// ---------------------------------------------------------------------------
$rpdo->prepare(
    'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`, `atExpires`) VALUES (1, ?, ?, 1, ?, NULL)'
)->execute(['scoped', hash('sha256', 'fog_site_scoped_token'), '["site.delete"]']);
$bearer = static function ($token, $method, $uri, $body = '') use ($rdb) {
    return wsafeRequest(__FILE__, $rdb, $method, $uri, $body, ['HTTP_AUTHORIZATION' => 'Bearer ' . $token], false);
};
foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    $rseed(true);
    $r = $bearer('fog_site_scoped_token', 'DELETE', $prefix . '/site/1');
    $body = json_decode($r['body'], true);
    $t->check("router $label: a narrowly scoped token of a '*' owner deleting the catch-all answers 403 [{$r['status']}]", 403 === $r['status']);
    $t->check("router $label: scoped token: the problem code is auth.forbidden [" . ($body['code'] ?? '') . ']', 'auth.forbidden' === ($body['code'] ?? ''));
    $t->check("router $label: scoped token: nothing was deleted [" . json_encode($rIDs()) . ']', [1, 2] === $rIDs());
    $t->check(
        "router $label: scoped token: one DENIED site.catchall row [" . json_encode($rHeaders()) . ']',
        [['denied', 1, 'efsite', 'site.delete', 'Refused: tried to delete the catch-all site']] === $rHeaders()
    );
    // The token's own scope still lets it delete a site its owner belongs to.
    $rseed(true);
    $rpdo->exec('DELETE FROM `siteUserMembers`');
    $rpdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
    // Another site remains: only full access may delete the last one.
    $rpdo->exec("INSERT INTO `sites` (`siteID`, `siteName`, `siteDesc`) VALUES (3, 'efremains', '')");
    $r = $bearer('fog_site_scoped_token', 'DELETE', $prefix . '/site/2');
    $t->check("router $label: the scoped token deleting a site its owner belongs to answers 200 [{$r['status']}]", 200 === $r['status'] && [1, 3] === $rIDs());
    // And the same '*' owner through the unscoped token may delete the catch-all.
    $rseed(true);
    $r = $bearer(WSAFE_BEARER, 'DELETE', $prefix . '/site/1');
    $t->check("router $label: an unscoped token of a '*' owner deleting the catch-all answers 200 [{$r['status']}]", 200 === $r['status'] && [2] === $rIDs());
}

// ---------------------------------------------------------------------------
// PUT /site/{id} with the members and the flag in the body, as a restricted
// user, through the router. The generic edit writes only the model's own
// columns: the member lists and the catch-all flag are not among them, so the
// request changes none of them, on the catch-all site and on another one.
// ---------------------------------------------------------------------------
$rHosts = static function () use ($rpdo) {
    return $rpdo->query('SELECT `shmSiteID`, `shmHostID` FROM `siteHostMembers` ORDER BY 1, 2')->fetchAll(\PDO::FETCH_NUM);
};
$rFlags = static function () use ($rpdo) {
    return $rpdo->query('SELECT `siteID`, `siteCatchAll` FROM `sites` ORDER BY 1')->fetchAll(\PDO::FETCH_NUM);
};
foreach (['/fog' => 'unversioned', '/fog/api/v1' => 'v1'] as $prefix => $label) {
    foreach ([1, 2] as $site) {
        $rseed(false);
        $rpdo->exec('DELETE FROM `siteUserMembers`');
        $rpdo->exec('DELETE FROM `siteHostMembers`');
        $rpdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (1, 1), (2, 1)');
        $flags = $rFlags();
        $r = wsafeRequest(
            __FILE__,
            $rdb,
            'PUT',
            $prefix . '/site/' . $site,
            '{"hosts":[7],"catchall":1}',
            ['SNAP_PERMS' => 'site.edit']
        );
        $t->check("router $label: restricted PUT /site/$site with hosts and catchall changes no member [" . json_encode($rHosts()) . "] ({$r['status']})", [] === $rHosts());
        $t->check("router $label: restricted PUT /site/$site with hosts and catchall changes no flag [" . json_encode($rFlags()) . ']', $flags === $rFlags());
    }
}

// ---------------------------------------------------------------------------
// The UI delete at production depth (Route::$_rethrowDepth 0). The router ends
// the request itself, so the answer is captured from a CLI child (eftUiChild()).
// ---------------------------------------------------------------------------
/**
 * Runs one eftUiChild() request and returns what it printed.
 *
 * @param string $rdb   the scratch database
 * @param string $path  EFT_UI_PATH
 * @param string $ids   EFT_UI_IDS
 * @param string $perms EFT_UI_PERMS
 *
 * @return string the child's stdout
 */
function eftRunChild($rdb, $path, $ids, $perms)
{
    $env = [
        'EFT_UI_CHILD' => $rdb,
        'EFT_UI_PATH' => $path,
        'EFT_UI_IDS' => $ids,
        'EFT_UI_PERMS' => $perms,
        'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        'PATH' => (string)getenv('PATH')
    ];
    foreach (['FOG_TEST_USER', 'FOG_TEST_PASS'] as $key) {
        if (false !== getenv($key)) {
            $env[$key] = (string)getenv($key);
        }
    }
    // stderr goes to a file, not a second pipe: a child that fills the
    // stderr pipe while this reads stdout would block both forever.
    $errFile = tempnam(sys_get_temp_dir(), 'eft-ui-err');
    $pipes = [];
    $proc = proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);
    $out = (string)stream_get_contents($pipes[1]);
    proc_close($proc);
    unlink($errFile);
    return $out;
}

foreach (['ui-single' => '1', 'ui-mass' => '1,2'] as $path => $ids) {
    foreach ([['site.delete', 403], ['*', 200]] as $case) {
        $rseed(true);
        $out = eftRunChild($rdb, $path, $ids, $case[0]);
        $status = 1 === preg_match('/EFT-STATUS=(\d+)/', $out, $m) ? (int)$m[1] : 0;
        $who = '*' === $case[0] ? 'unrestricted' : 'restricted';
        $t->check("UI production depth ($path, $who): the emitted status is {$case[1]} [$status]", $case[1] === $status);
        if (403 === $case[1]) {
            $json = json_decode(trim(preg_replace('/\nEFT-STATUS=\d+\s*$/', '', $out)), true);
            // The single delete reaches the router through destroy(), which
            // hands the refusal back to the page (#3158): the page's body,
            // with the router's status and sentence. The mass delete calls
            // the router itself, which ends the request.
            $t->check(
                "UI production depth ($path): the emitted body carries the refusal [" . trim($out) . ']',
                is_array($json) && (
                    'ui-single' === $path
                    ? 'Delete Fail' === ($json['title'] ?? '')
                        && false !== strpos((string)($json['error'] ?? ''), EFT_DELETE_REFUSAL)
                    : 'auth.forbidden' === ($json['code'] ?? '')
                        && false !== strpos((string)($json['detail'] ?? ''), EFT_DELETE_REFUSAL)
                )
            );
            $t->check("UI production depth ($path): nothing was deleted [" . json_encode($rIDs()) . ']', [1, 2] === $rIDs());
            $t->check(
                "UI production depth ($path): one DENIED row [" . json_encode($rHeaders()) . ']',
                [['denied', 1, 'efsite', 'site.delete', 'Refused: tried to delete the catch-all site']] === $rHeaders()
            );
        } else {
            $t->check("UI production depth ($path): the catch-all is deleted [" . json_encode($rIDs()) . ']', !in_array(1, $rIDs(), true));
        }
    }
}

// ---------------------------------------------------------------------------
// A top-level refusal inside a transaction. DELETE /os/7 at production depth,
// with a DELETEMASS_API listener. os-cascade: the listener adds the catch-all
// site to the cascade, and the site gate writes its DENIED row and marks the
// gate row denied inside the delete's transaction. os-hook-refusal: the
// listener writes the inline DENIED row and ends the request with a 403 (exit)
// inside the transaction; sendResponse() rolls it back through
// PDODB::rollBackOpen(). The router writes no row of its own for a 403, so
// each refusal must survive the rollback.
// ---------------------------------------------------------------------------
foreach (['os-cascade', 'os-hook-refusal'] as $path) {
    $rseed(true);
    $rpdo->exec('DELETE FROM `os`');
    $rpdo->exec("INSERT INTO `os` (`osID`, `osName`, `osDescription`) VALUES (7, 'efos', 'd')");
    $out = eftRunChild($rdb, $path, '7', 'os.delete,site.delete');
    // The CLI records no status for this path, so read the problem body's.
    $status = 1 === preg_match('/"status":(\d+)/', $out, $m) ? (int)$m[1] : 0;
    $gateID = 1 === preg_match('/EFT-GATE=(\d+)/', $out, $m) ? (int)$m[1] : 0;
    $osLeft = (int)$rpdo->query('SELECT COUNT(*) FROM `os` WHERE `osID` = 7')->fetchColumn();
    $t->check("top-level $path: a restricted delete answers 403 [$status " . trim($out) . ']', 403 === $status);
    $t->check(
        "top-level $path: nothing was deleted [" . json_encode($rIDs()) . " os $osLeft]",
        [1, 2] === $rIDs() && 1 === $osLeft
    );
    if ('os-cascade' === $path) {
        $t->check(
            "top-level $path: the DENIED site.catchall row survives the rollback [" . json_encode($rHeaders()) . ']',
            [['denied', 1, 'efsite', 'site.delete', 'Refused: tried to delete the catch-all site']] === $rHeaders()
        );
    } else {
        $inline = $rpdo->query(
            "SELECT `alOutcome`, `alPermission` FROM `auditLog` WHERE `alPermission` = 'eftplugin.delete'"
        )->fetchAll(\PDO::FETCH_NUM);
        $t->check(
            "top-level $path: the refusal's one DENIED row survives the rollback [" . json_encode($inline) . ']',
            [['denied', 'eftplugin.delete']] === $inline
        );
    }
    $gateOutcome = $rpdo->query("SELECT `alOutcome` FROM `auditLog` WHERE `alID` = $gateID")->fetchColumn();
    $t->check("top-level $path: the gate row is still there [$gateID $gateOutcome]", $gateID > 0 && false !== $gateOutcome);
    if ('os-cascade' === $path) {
        $t->check("top-level $path: the gate row reads denied [$gateOutcome]", 'denied' === $gateOutcome);
    }
}

$t->finish();
