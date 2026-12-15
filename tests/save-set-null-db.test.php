<?php
/**
 * set(NULL) on a nullable column stores NULL, not '' (#2760).
 *
 * save() read each value with get(), which answers '' for a NULL, and bound
 * that '' for a nullable string column. A caller that set() NULL got '' in the
 * row: the host General tab (sbEnrollViaResolve() and sbEnrollCertResolve()
 * answer NULL for an empty post) turned NULL into '' and put a change line in
 * the audit. This reads every row back RAW, NEVER through get(), because get()
 * answers '' for a NULL and would pass whatever was stored.
 *
 * - a General-tab save with sbenrollvia and sbenrollcert empty over NULL and
 *   the description changed: both are still NULL, neither has an audit row,
 *   the description is written;
 * - the same page with sbenrollvia stored 'db' and posted empty: the row is
 *   NULL, not '', with an audit row;
 * - at the model: set(NULL) over 'x' stores NULL; set('') over 'x' stores '';
 *   set('') over NULL still writes '' (6b1c9f6f9d: NULL and '' are a change);
 * - a NOT NULL string column set(NULL) is unchanged: it stores '';
 * - a new row: set(NULL) on a nullable string column stores NULL, and one the
 *   caller did not set keeps what it got before this change.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it. It
 * makes its own scratch database, fog_setnull_<pid>, and drops it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/save-set-null-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Audit\Audit;
use FOG\Db\PDODB;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\User;
use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP save set null DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
FogTestHarness::boot('save-set-null-db');

$database = 'fog_setnull_' . getmypid();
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

$manifest = require __DIR__ . '/../packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $spec) {
    if (!empty($spec['create'])) {
        $pdo->exec(portableCreate($pdo, $spec['create']));
    }
}

FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());

$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'null-tester', 'x')");
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$_SESSION = [];

$t = new FogChecks();

class SnSent extends \Exception
{
    public $status;
    public $body;
}
/**
 * The real host page, with the auth gate stubbed and the terminal response
 * captured instead of exiting.
 */
class SnHostPage extends HostManagement
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new SnSent('sent');
        $sent->status = $code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
}

/**
 * One host whose nullable text columns are NULL (or the given values).
 *
 * @param \PDO  $pdo  the connection
 * @param array $cols column => value for the hosts table
 *
 * @return void
 */
function snSeed(\PDO $pdo, array $cols = [])
{
    foreach (['hostMAC', 'inventory', 'hosts', 'images', 'architectures',
        'imageTypes', 'imagePartitionTypes', 'os'] as $table) {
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
    $pdo->exec(
        "INSERT INTO `architectures` (`archID`, `archName`, `archIsAccess`) VALUES (1, 'x86_64', 'both')"
    );
    $pdo->exec(
        "INSERT INTO `images` (`imageID`, `imageName`, `imageDesc`, `imagePath`, `imageTypeID`,"
        . " `imagePartitionTypeID`, `imageOSID`) VALUES (1, 'img-a', 'old desc', 'img-a', 1, 1, 1)"
    );
    $pdo->exec(
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostDesc`, `hostImage`, `hostArchID`)"
        . " VALUES (1, 'snhost01', 'original description', 1, 1)"
    );
    foreach ($cols as $col => $val) {
        $q = $pdo->prepare("UPDATE `hosts` SET `$col` = ? WHERE `hostID` = 1");
        $q->execute([$val]);
    }
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:55', 1)");
    $pdo->exec("INSERT INTO `inventory` (`iHostID`) VALUES (1)");
}

/**
 * The raw state of the host columns: IS NULL flags and the stored text.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function snRaw(\PDO $pdo)
{
    return $pdo->query(
        'SELECT `hostSbEnrollVia` IS NULL AS v, `hostSbEnrollCert` IS NULL AS c,'
        . ' `hostSbEnrollVia` AS vv, `hostSbEnrollCert` AS cv, `hostDesc` AS d'
        . ' FROM `hosts` WHERE `hostID` = 1'
    )->fetch(\PDO::FETCH_ASSOC);
}

/**
 * The raw state of one image column: [IS NULL, the stored text].
 *
 * @param \PDO   $pdo    the connection
 * @param string $column the images column
 * @param string $where  the WHERE clause
 *
 * @return array
 */
function snImg(\PDO $pdo, $column, $where = '`imageID` = 1')
{
    $row = $pdo->query(
        "SELECT `$column` IS NULL AS n, `$column` AS v FROM `images` WHERE $where"
    )->fetch(\PDO::FETCH_ASSOC);

    return false === $row ? [null, null] : [(string)$row['n'], $row['v']];
}

/**
 * @param string $tab  the tab id
 * @param array  $post the POST fields
 *
 * @return void
 */
function snRequest($tab, array $post)
{
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'edit';
    $GLOBALS['id'] = 1;
    $GLOBALS['tab'] = $tab;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    $_POST = $post;
}

/**
 * The General tab form's own defaults, as a browser would post them.
 *
 * @return array name => value
 */
function snGeneralDefaults()
{
    snRequest('', []);
    $page = new SnHostPage();
    ob_start();
    try {
        $page->edit();
    } finally {
        $html = ob_get_clean();
    }
    $doc = new \DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    foreach ($doc->getElementsByTagName('form') as $form) {
        $q = [];
        parse_str((string)parse_url(html_entity_decode($form->getAttribute('action')), PHP_URL_QUERY), $q);
        if ('host-general' !== ($q['tab'] ?? '')) {
            continue;
        }
        $post = [];
        foreach (['input', 'select', 'textarea'] as $tag) {
            foreach ($form->getElementsByTagName($tag) as $el) {
                $name = $el->getAttribute('name');
                $type = strtolower($el->getAttribute('type'));
                if ('' === $name || 'fog_base' === $name || $el->hasAttribute('disabled')
                    || ('input' === $tag && in_array($type, ['submit', 'button', 'file'], true))
                ) {
                    continue;
                }
                if ('select' === $tag) {
                    $value = null;
                    foreach ($el->getElementsByTagName('option') as $opt) {
                        $v = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                        if (null === $value) {
                            $value = $v;
                        }
                        if ($opt->hasAttribute('selected')) {
                            $value = $v;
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
                if (null !== $value) {
                    $post[$name] = $value;
                }
            }
        }
        return $post;
    }
    return [];
}

/**
 * One real General-tab editPost.
 *
 * @param array $post the POST fields
 *
 * @return int the HTTP status
 */
function snPost(array $post)
{
    snRequest('host-general', $post);
    $page = new SnHostPage();
    $status = 0;
    try {
        $page->editPost();
    } catch (SnSent $sent) {
        $status = $sent->status;
    }

    return $status;
}

/**
 * The lowercased acField names in auditChange.
 *
 * @param \PDO $pdo the connection
 *
 * @return array
 */
function snAuditFields(\PDO $pdo)
{
    return array_map(
        'strtolower',
        $pdo->query('SELECT `acField` FROM `auditChange`')->fetchAll(\PDO::FETCH_COLUMN)
    );
}

// ---------------------------------------------------------------------------
// 1. General tab, both SB columns empty over NULL, the description changed.
// ---------------------------------------------------------------------------
snSeed($pdo);
$raw = snRaw($pdo);
$t->check('premise: both SB columns are NULL in the row', '1' === (string)$raw['v'] && '1' === (string)$raw['c']);
$defaults = snGeneralDefaults();
$t->check(
    'premise: the form posts both fields empty',
    '' === ($defaults['sbenrollvia'] ?? 'ABSENT') && '' === ($defaults['sbenrollcert'] ?? 'ABSENT')
);
$audit = Audit::record(['type' => 'test', 'subjectType' => 'host', 'subjectID' => 1]);
$t->check('premise: an audit header exists', (bool)$audit);
$pdo->exec('DELETE FROM `auditChange`');

$post = $defaults;
$post['description'] = 'changed description';
$status = snPost($post);
$raw = snRaw($pdo);
$fields = snAuditFields($pdo);
$t->check("the save succeeds (202) [status $status]", 202 === $status);
$t->check('the description is written', 'changed description' === $raw['d']);
$t->check('hostSbEnrollVia is still NULL (raw IS NULL)', '1' === (string)$raw['v']);
$t->check('hostSbEnrollCert is still NULL (raw IS NULL)', '1' === (string)$raw['c']);
$t->check('the description has an audit row (the audit is live)', in_array('description', $fields, true));
$t->check(
    'neither SB column has an audit row [' . implode(',', $fields) . ']',
    [] === array_intersect(['sbenrollvia', 'sbenrollcert'], $fields)
);

// ---------------------------------------------------------------------------
// 2. sbenrollvia stored 'db', posted empty: the resolver asks for NULL.
// ---------------------------------------------------------------------------
snSeed($pdo, ['hostSbEnrollVia' => 'db']);
$defaults = snGeneralDefaults();
$t->check('premise: the form shows db', 'db' === ($defaults['sbenrollvia'] ?? 'ABSENT'));
$pdo->exec('DELETE FROM `auditChange`');
$post = $defaults;
$post['sbenrollvia'] = '';
$status = snPost($post);
$raw = snRaw($pdo);
$fields = snAuditFields($pdo);
$t->check("the save succeeds (202) [status $status]", 202 === $status);
$t->check(
    'hostSbEnrollVia is NULL, not the empty string (raw IS NULL) [' . var_export($raw['vv'], true) . ']',
    '1' === (string)$raw['v']
);
$t->check(
    'and has an audit row [' . implode(',', $fields) . ']',
    in_array('sbenrollvia', $fields, true)
);
// The audit row stores the new NULL as '', not NULL: a NULL value there
// means "redacted" to the audit page and the edit conflict history.
$ac = $pdo->query(
    "SELECT `acOldValue`, `acNewValue`, `acNewValue` IS NULL AS `n`, `acRedacted`"
    . " FROM `auditChange` WHERE `acField` = 'sbenrollvia'"
)->fetch(\PDO::FETCH_ASSOC) ?: [];
$t->check(
    'and the audit row is db to the empty string, unredacted ['
        . var_export($ac, true) . ']',
    'db' === ($ac['acOldValue'] ?? null) && '0' === (string)($ac['n'] ?? '')
        && '' === $ac['acNewValue'] && '0' === (string)$ac['acRedacted']
);

// ---------------------------------------------------------------------------
// 3. The model: NULL and '' are two values (6b1c9f6f9d), set(NULL) stores NULL.
// ---------------------------------------------------------------------------
snSeed($pdo);
$pdo->exec("UPDATE `images` SET `imageFormat` = 'x' WHERE `imageID` = 1");
$img = new Image(1);
$img->set('format', null);
$t->check('set(format, null) over x saves', false !== $img->save());
list($isNull, $val) = snImg($pdo, 'imageFormat');
$t->check('and the row is NULL (raw IS NULL)', '1' === $isNull);

$pdo->exec("UPDATE `images` SET `imageFormat` = 'x' WHERE `imageID` = 1");
$img = new Image(1);
$img->set('format', '');
$t->check('set(format, "") over x saves', false !== $img->save());
list($isNull, $val) = snImg($pdo, 'imageFormat');
$t->check('and the row is the empty string, not NULL (raw)', '0' === $isNull && '' === $val);

$pdo->exec('UPDATE `images` SET `imageFormat` = NULL WHERE `imageID` = 1');
$img = new Image(1);
$img->set('format', '');
$t->check('set(format, "") over NULL saves', false !== $img->save());
list($isNull, $val) = snImg($pdo, 'imageFormat');
$t->check(
    'and still writes the empty string over NULL: an UPDATE (6b1c9f6f9d, raw)',
    '0' === $isNull && '' === $val
);

$pdo->exec('UPDATE `images` SET `imageFormat` = NULL WHERE `imageID` = 1');
$img = new Image(1);
$img->set('format', null);
$t->check('set(format, null) over NULL saves', false !== $img->save());
list($isNull, $val) = snImg($pdo, 'imageFormat');
$t->check('and stays NULL (raw)', '1' === $isNull);

// A NOT NULL string column set(NULL): unchanged, it stores ''.
$img = new Image(1);
$img->set('description', null);
$t->check('set(description, null) on a NOT NULL column saves', false !== $img->save());
list($isNull, $val) = snImg($pdo, 'imageDesc');
$t->check(
    'and stores the empty string, as before (raw) [' . var_export($val, true) . ']',
    '0' === $isNull && '' === $val
);

// ---------------------------------------------------------------------------
// 4. A new row.
// ---------------------------------------------------------------------------
snSeed($pdo);
$img = new Image();
$img->set('name', 'new-null')->set('path', 'new-null')->set('imageTypeID', 1)
    ->set('imagePartitionTypeID', 1)->set('osID', 1)->set('format', null);
$t->check('a new row with set(format, null) saves', false !== $img->save());
list($isNull, $val) = snImg($pdo, 'imageFormat', "`imageName` = 'new-null'");
$t->check('and imageFormat is NULL (raw IS NULL)', '1' === $isNull);

$img = new Image();
$img->set('name', 'new-unset')->set('path', 'new-unset')->set('imageTypeID', 1)
    ->set('imagePartitionTypeID', 1)->set('osID', 1);
$t->check('a new row with format never set saves', false !== $img->save());
list($isNull, $val) = snImg($pdo, 'imageFormat', "`imageName` = 'new-unset'");
$t->check(
    'and imageFormat is the empty string, as before this change (raw) [' . var_export($val, true) . ']',
    '0' === $isNull && '' === $val
);

$t->finish();
