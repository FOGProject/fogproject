<?php
/**
 * Shared parts of the per-page edit-field database tests (#2748 slices 3a, 3b).
 *
 * tests/edit-field-host-db.test.php, edit-field-printer-db.test.php,
 * edit-field-image-db.test.php, edit-field-snapin-db.test.php,
 * edit-field-storagenode-db.test.php and edit-field-ipxe-db.test.php prove,
 * against a real database and through the page's own edit() and editPost(),
 * that each data-fog-field tag on an edit input names the column the input
 * writes.
 *
 * The unit is one element, not one name: a name repeated across sections or
 * a radio set is posted once per element that a browser would post.
 *
 * A test that requires this file must name FOG_TEST_DSN in its own source
 * (the runner finds database tests by that name) and skip before requiring.
 */

use FOG\Db\PDODB;
use FOG\Items\User;

require_once __DIR__ . '/fog-test-harness.php';
require_once __DIR__ . '/pages-filter-input-fixture.php';

/**
 * What a page throws instead of sending its terminal response.
 */
class EfdSent extends \Exception
{
    public $status;
    public $body;
}

/**
 * The page stub: the auth gate is a no-op and the terminal response is
 * captured instead of exiting. A page class `use`s it.
 */
trait EfdPageStub
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        $sent = new EfdSent('sent');
        $sent->status = $code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
}

/**
 * Create the scratch database (one per pid), build every manifest table in
 * it, bind the framework to it and sign in a user who may do anything.
 *
 * @param string $label the test's own name, used in the database name
 *
 * @return \PDO
 */
function efdBoot($label)
{
    FogTestHarness::boot('edit-field-' . $label . '-db');
    $database = 'fog_editfield_' . $label . '_' . getmypid();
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
    // The manifest tables carry no foreign key, so they go in any order.
    $manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
    foreach ($manifest['tables'] as $spec) {
        if (!empty($spec['create'])) {
            $pdo->exec($spec['create']);
        }
    }
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'field-tester', 'x')");
    efdBind($pdo, $database);
    return $pdo;
}

/**
 * Bind the framework to a scratch database and sign in user 1, who may do
 * anything. User 1 must already be a row in that database.
 *
 * efdBoot() calls it after it builds the database. A child process that
 * shares the parent's database calls it after FogTestHarness::boot().
 *
 * @param \PDO   $pdo      the connection to the scratch database
 * @param string $database the scratch database's name
 *
 * @return void
 */
function efdBind(\PDO $pdo, $database)
{
    FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
    FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
    FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $_SESSION = [];
}

/**
 * Point the request globals at a page's edit.
 *
 * @param string $node the page's node
 * @param string $tab  the tab id
 * @param array  $post the POST fields
 *
 * @return void
 */
function efdRequest($node, $tab, array $post)
{
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'edit';
    $GLOBALS['id'] = 1;
    $GLOBALS['tab'] = $tab;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post;
    $_POST = $post;
    // A browser posts the multipart file part even when no file is chosen.
    $_FILES = [
        'snapinfile' => [
            'name' => '', 'type' => '', 'tmp_name' => '', 'error' => 4, 'size' => 0
        ]
    ];
}

/**
 * Render the whole edit page, as the browser gets it.
 *
 * @param string $class the stubbed page class
 * @param string $node  the page's node
 *
 * @return string the markup
 */
function efdRender($class, $node)
{
    efdRequest($node, '', []);
    $page = new $class();
    ob_start();
    try {
        $page->edit();
    } finally {
        $out = ob_get_clean();
    }
    return $out;
}

/**
 * Parse markup.
 *
 * @param string $html the markup
 *
 * @return \DOMDocument
 */
function efdParse($html)
{
    $doc = new \DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return $doc;
}

/**
 * The tab forms of a rendered page: the ones that post to this node's edit.
 *
 * @param \DOMDocument $doc  the parsed page
 * @param string       $node the page's node
 *
 * @return array list of [tab, \DOMElement form]
 */
function efdForms(\DOMDocument $doc, $node)
{
    $out = [];
    foreach ($doc->getElementsByTagName('form') as $form) {
        $q = [];
        parse_str((string)parse_url(html_entity_decode($form->getAttribute('action')), PHP_URL_QUERY), $q);
        if (($q['node'] ?? '') !== $node || ($q['sub'] ?? '') !== 'edit' || empty($q['tab'])) {
            continue;
        }
        $out[] = [$q['tab'], $form];
    }
    return $out;
}

/**
 * Disable every control inside the elements a selector names, as a page
 * script does for a section it hides.
 *
 * @param \DOMElement $form  the form
 * @param callable    $match fn(\DOMElement): bool, true for a section to disable
 *
 * @return void
 */
function efdDisableSections(\DOMElement $form, callable $match)
{
    foreach ($form->getElementsByTagName('div') as $div) {
        if (!$match($div)) {
            continue;
        }
        foreach (['input', 'select', 'textarea'] as $tag) {
            foreach ($div->getElementsByTagName($tag) as $el) {
                $el->setAttribute('disabled', 'disabled');
            }
        }
    }
}

/**
 * The postable ELEMENTS of a form, one row per element a browser would send:
 * disabled controls, buttons and files are left out. A radio set yields one
 * row per radio.
 *
 * @param \DOMElement $form the form
 *
 * @return array list of ['el', 'name', 'tag', 'type', 'value' (null when the
 *               element posts nothing as rendered)]
 */
function efdElements(\DOMElement $form)
{
    $rows = [];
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
                    // A multiple select with no option selected posts nothing.
                    if (null === $value && !$el->hasAttribute('multiple')) {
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
            $rows[] = ['el' => $el, 'name' => $name, 'tag' => $tag, 'type' => $type, 'value' => $value];
        }
    }
    return $rows;
}

/**
 * The POST a form sends as rendered.
 *
 * @param array $rows the result of efdElements()
 *
 * @return array name => value
 */
function efdDefaults(array $rows)
{
    $post = [];
    foreach ($rows as $r) {
        if (null !== $r['value']) {
            $post[$r['name']] = $r['value'];
        }
    }
    return $post;
}

/**
 * The POST of a form with ONE element changed, as a user would change it.
 *
 * @param array $rows  the form's elements
 * @param int   $index the element to change (an index of $rows)
 * @param array $known name => a value, or fn($current): the value to post
 *
 * @return array name => value
 */
function efdChanged(array $rows, $index, array $known = [])
{
    $post = efdDefaults($rows);
    $r = $rows[$index];
    $name = $r['name'];
    $current = $post[$name] ?? null;
    if (isset($known[$name])) {
        $post[$name] = is_callable($known[$name])
            ? $known[$name]((string)$current)
            : $known[$name];
        return $post;
    }
    if ('select' === $r['tag']) {
        foreach ($r['el']->getElementsByTagName('option') as $opt) {
            $v = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
            if ('' !== $v && $v !== $current) {
                $post[$name] = $v;
                return $post;
            }
        }
        return $post;
    }
    if ('checkbox' === $r['type']) {
        if (isset($post[$name])) {
            unset($post[$name]);
        } else {
            $post[$name] = $r['el']->hasAttribute('value') ? $r['el']->getAttribute('value') : 'on';
        }
        return $post;
    }
    if ('radio' === $r['type']) {
        // Pick this radio: the browser then posts its value for the set.
        $post[$name] = $r['el']->hasAttribute('value') ? $r['el']->getAttribute('value') : 'on';
        return $post;
    }
    $post[$name] = ($post[$name] ?? '') . 'x';
    return $post;
}

/**
 * A POST array as a browser sends it: a name that ends in [] arrives as an
 * array under the name without the brackets (a multiple select, a checkbox
 * list). Any other name is posted as it is.
 *
 * @param array $post name => value
 *
 * @return array
 */
function efdBrowserPost(array $post)
{
    $out = [];
    foreach ($post as $name => $value) {
        if ('[]' === substr($name, -2)) {
            $out[substr($name, 0, -2)] = (array)$value;
        } else {
            $out[$name] = $value;
        }
    }
    return $out;
}

/**
 * One real edit POST of a page.
 *
 * @param string $class the stubbed page class
 * @param string $node  the page's node
 * @param string $tab   the tab id
 * @param array  $post  the POST fields
 * @param object $page  set to the page that ran, for a test that reads its
 *                      model afterward
 * @param-out object $page
 *
 * @return array [status, error]
 */
function efdPost($class, $node, $tab, array $post, &$page = null)
{
    efdRequest($node, $tab, $post);
    $page = new $class();
    $status = 0;
    $error = '';
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        $status = $sent->status;
        $error = (string)($sent->body['error'] ?? '');
        // The whole response, for a test that checks what a 409 shows.
        $GLOBALS['efd_last_body'] = json_encode($sent->body);
    }
    return [$status, $error];
}

/**
 * The edit baseline the rendered page carries, as the browser posts it back
 * in fog_base: the hashes of the row as it loaded, under this session's key.
 *
 * @param string $class the stubbed page class
 * @param string $node  the page's node
 *
 * @return array the decoded baseline with the node and id the page names
 */
function efdBaseline($class, $node)
{
    $el = efdParse(efdRender($class, $node))->getElementById('fog-edit-base');
    if (null === $el) {
        throw new \RuntimeException('the edit page carries no baseline');
    }
    return ['node' => $node, 'id' => 1] + (array)json_decode($el->textContent, true);
}

/**
 * The columns of a list of model keys, sorted.
 *
 * @param array $keys the model keys
 * @param array $map  the model's $databaseFields
 *
 * @return array
 */
function efdColumns(array $keys, array $map)
{
    $out = [];
    foreach ($keys as $key) {
        $out[] = $map[$key];
    }
    sort($out);
    return $out;
}

/**
 * One row of a table, raw.
 *
 * @param \PDO   $pdo   the connection
 * @param string $table the table
 * @param string $idCol the id column
 *
 * @return array column => value, every value a string or null
 */
function efdRow(\PDO $pdo, $table, $idCol)
{
    $row = $pdo->query("SELECT * FROM `$table` WHERE `$idCol` = 1")->fetch(\PDO::FETCH_ASSOC);
    return false === $row ? [] : $row;
}

/**
 * The columns whose raw value differs between two rows.
 *
 * @param array $before the row before
 * @param array $after  the row after
 *
 * @return array sorted column names
 */
function efdChangedColumns(array $before, array $after)
{
    $changed = [];
    foreach ($after + $before as $col => $unused) {
        if (($before[$col] ?? null) !== ($after[$col] ?? null)) {
            $changed[] = $col;
        }
    }
    sort($changed);
    return $changed;
}

/**
 * A checksum of every table but one, for the sibling-write check.
 *
 * @param \PDO   $pdo    the connection
 * @param string $except the edited table
 *
 * @return array table => checksum
 */
function efdSiblings(\PDO $pdo, $except)
{
    $tables = [];
    foreach ($pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) as $name) {
        if ($name !== $except) {
            $tables[] = '`' . $name . '`';
        }
    }
    $out = [];
    foreach ($pdo->query('CHECKSUM TABLE ' . implode(',', $tables))->fetchAll(\PDO::FETCH_NUM) as $row) {
        $out[$row[0]] = $row[1];
    }
    return $out;
}

/**
 * The tables whose checksum differs.
 *
 * @param array $before efdSiblings() before
 * @param array $after  efdSiblings() after
 *
 * @return array sorted table names (the database prefix is part of the name)
 */
function efdSiblingDiff(array $before, array $after)
{
    $diff = [];
    foreach ($after as $table => $sum) {
        if (($before[$table] ?? null) !== $sum) {
            $diff[] = preg_replace('/^[^.]+\./', '', $table);
        }
    }
    sort($diff);
    return $diff;
}

/**
 * A model's $databaseFields (friendly key => column).
 *
 * @param string $model the model name
 *
 * @return array
 */
function efdKeys($model)
{
    $cls = 'FOG\\Items\\' . $model;
    $prop = new \ReflectionProperty($cls, 'databaseFields');
    $prop->setAccessible(true);
    return (array)$prop->getValue(new $cls());
}
