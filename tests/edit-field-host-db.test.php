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
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it,
 * as every database test does (the CI suite job has no database, so this one
 * is run by hand). It makes its own scratch database, fog_editfield_host_<pid>,
 * and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/edit-field-host-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Agent\SoftwareSet;
use FOG\Db\PDODB;
use FOG\Items\User;
use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP edit field host DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
FogTestHarness::boot('edit-field-host-db');

$database = 'fog_editfield_host_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
$admin = new \PDO(
    $dsn,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$database`");
$admin->exec("CREATE DATABASE `$database`");
$admin = null;

$pdo = new \PDO(
    $dsn . ';dbname=' . $database,
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
    ]
);
register_shutdown_function(static function () use ($pdo, $database) {
    $pdo->exec("DROP DATABASE IF EXISTS `$database`");
});

// The manifest tables carry no foreign key, so they are created in any order.
// Foreign key checks stay on, and the fixture rows below go in parent first.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec($spec['create']);
    }
}

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'field-tester', 'x')");
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$_SESSION = [];

$t = new FogChecks();

class EfhSent extends \Exception
{
    public $status;
    public $body;
}
/**
 * The real host page, with the auth gate stubbed and the terminal response
 * captured instead of exiting. The real constructor runs, so the two exit
 * type selectors it builds are the ones a browser gets.
 */
class EfhHostPage extends HostManagement
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new EfhSent('sent');
        $sent->status = $code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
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
    foreach (['hostMAC', 'inventory', 'hostDirectory', 'hosts', 'images',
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
 * Point the request globals at the host edit page.
 *
 * @param string $tab  the tab id
 * @param array  $post the POST fields
 *
 * @return void
 */
function efhRequest($tab, array $post)
{
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'edit';
    $GLOBALS['id'] = 1;
    $GLOBALS['tab'] = $tab;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    $_POST = $post;
}

/**
 * Render the whole host edit page, as the browser gets it.
 *
 * @return string the markup
 */
function efhRenderPage()
{
    efhRequest('', []);
    $page = new EfhHostPage();
    ob_start();
    try {
        $page->edit();
    } finally {
        $out = ob_get_clean();
    }
    return $out;
}

/**
 * The tab forms of a rendered page: the ones that post to this page's edit.
 *
 * @param string $html the markup
 *
 * @return array list of [tab, \DOMElement form]
 */
function efhForms($html)
{
    $doc = new \DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $out = [];
    foreach ($doc->getElementsByTagName('form') as $form) {
        $q = [];
        parse_str((string)parse_url(html_entity_decode($form->getAttribute('action')), PHP_URL_QUERY), $q);
        if (($q['node'] ?? '') !== 'host' || ($q['sub'] ?? '') !== 'edit' || empty($q['tab'])) {
            continue;
        }
        $out[] = [$q['tab'], $form];
    }
    return $out;
}

/**
 * The postable controls of a form: name => ['el' => the element, 'value' =>
 * what the browser posts for it, or null when it posts nothing].
 *
 * @param \DOMElement $form the form
 *
 * @return array
 */
function efhControls(\DOMElement $form)
{
    $controls = [];
    foreach (['input', 'select', 'textarea'] as $tag) {
        foreach ($form->getElementsByTagName($tag) as $el) {
            $name = $el->getAttribute('name');
            $type = strtolower($el->getAttribute('type'));
            if ('' === $name || 'fog_base' === $name || $el->hasAttribute('disabled')
                || ('input' === $tag && in_array($type, ['submit', 'button', 'file'], true))
            ) {
                continue;
            }
            $value = null;
            if ('select' === $tag) {
                foreach ($el->getElementsByTagName('option') as $opt) {
                    if (null === $value) {
                        $value = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                    }
                    if ($opt->hasAttribute('selected')) {
                        $value = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                        break;
                    }
                }
            } elseif ('textarea' === $tag) {
                $value = $el->textContent;
            } elseif (in_array($type, ['checkbox', 'radio'], true)) {
                $value = $el->hasAttribute('checked')
                    ? ($el->hasAttribute('value') ? $el->getAttribute('value') : 'on')
                    : null;
            } else {
                $value = $el->getAttribute('value');
            }
            // A radio set is one control: the checked one wins.
            if (!isset($controls[$name]) || 'radio' !== $type || null !== $value) {
                $controls[$name] = ['el' => $el, 'value' => $value, 'type' => $type, 'tag' => $tag];
            }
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
    $post = [];
    foreach ($controls as $name => $c) {
        if (null !== $c['value']) {
            $post[$name] = $c['value'];
        }
    }
    return $post;
}

/**
 * The POST of a form with one control changed, as a user would change it.
 *
 * @param array  $controls the form's controls
 * @param string $name     the control to change
 *
 * @return array name => value
 */
function efhChanged(array $controls, $name)
{
    $post = efhDefaults($controls);
    $c = $controls[$name];
    // A value the page accepts, per name. Anything else gets a suffix.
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
    if ('select' === $c['tag']) {
        $current = $post[$name] ?? null;
        foreach ($c['el']->getElementsByTagName('option') as $opt) {
            $v = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
            if ('' !== $v && $v !== $current) {
                $post[$name] = $v;
                return $post;
            }
        }
        return $post;
    }
    if ('checkbox' === $c['type']) {
        if (isset($post[$name])) {
            unset($post[$name]);
        } else {
            $post[$name] = $c['el']->hasAttribute('value') ? $c['el']->getAttribute('value') : 'on';
        }
        return $post;
    }
    $post[$name] = $known[$name] ?? (($post[$name] ?? '') . 'x');
    return $post;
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
    efhRequest($tab, $post);
    $page = new EfhHostPage();
    $status = 0;
    $error = '';
    try {
        $page->editPost();
    } catch (EfhSent $sent) {
        $status = $sent->status;
        $error = (string)($sent->body['error'] ?? '');
    }
    $written = array_keys($page->hostObj()->editBaselineWritten()['fields']);
    sort($written);
    return [$status, $written, $error];
}

// ---------------------------------------------------------------------------
// 1. The pristine page: every tab round-trips, and nothing it posts is lost.
// ---------------------------------------------------------------------------
efhSeed($pdo);
$html = efhRenderPage();
$t->check('premise: the page rendered a general form', false !== strpos($html, 'host-general-form'));
$forms = efhForms($html);
$t->check('premise: the page has several tab forms', count($forms) >= 5);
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
    list(, $written, $error) = efhPost($pdo, $tab, efhChanged(efhControls($form), $name));
    $t->check(
        "$tab: changing $name writes exactly $tag"
        . ' [wrote ' . ($written ? implode(',', $written) : 'nothing') . ('' !== $error ? ", $error" : '') . ']',
        [$tag] === $written
    );
}

// 2a. The OU as a text input, when the setting offers at most one.
efhSetOUs($pdo, '');
$forms2 = efhForms(efhRenderPage());
$ouText = false;
foreach ($forms2 as list($tab, $form)) {
    $controls = efhControls($form);
    if (isset($controls['ou']) && 'input' === $controls['ou']['tag']) {
        $ouText = true;
        $t->check('the OU text input is tagged ADOU', 'ADOU' === $controls['ou']['el']->getAttribute('data-fog-field'));
        list(, $written) = efhPost($pdo, $tab, efhChanged($controls, 'ou'));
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
    list(, $written) = efhPost($pdo, $tab, efhChanged(efhControls($form), $name));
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
