<?php
/**
 * Shared parts of the per-page edit-field database tests (#2748 slices 3a, 3b).
 *
 * tests/edit-field-host-db.test.php, edit-field-printer-db.test.php,
 * edit-field-image-db.test.php, edit-field-snapin-db.test.php,
 * edit-field-storagenode-db.test.php and edit-field-ipxe-db.test.php, and in
 * slice 4a edit-field-{bundle,module,site,storagegroup,syncpath,usergroup}-db
 * and in slice 4b edit-field-{group,regprofile,software}-db, and in slice 4c
 * edit-field-{role,user}-db
 * (through efdGeneralChecks() and efdStaleConflict() below), prove,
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

    $pdo = efdConnect($database);
    register_shutdown_function(static function () use ($pdo, $database) {
        $pdo->exec("DROP DATABASE IF EXISTS `$database`");
    });
    // The manifest tables carry no foreign key, so they go in any order.
    $manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
    foreach ($manifest['tables'] as $spec) {
        if (!empty($spec['create'])) {
            $pdo->exec(portableCreate($pdo, $spec['create']));
        }
    }
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'field-tester', 'x')");
    efdBind($pdo, $database);
    return $pdo;
}

/**
 * Connect to a scratch database that exists. A child process that shares the
 * parent's database calls it, then efdBind().
 *
 * @param string $database the scratch database's name
 *
 * @return \PDO
 */
function efdConnect($database)
{
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    return new \PDO(
        rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . $database
            // As in PDODB. Without it the server default counts the bytes of a
            // UTF-8 text on some servers, and refuses a full column.
            . ';charset=utf8',
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            // Unbuffered, as FOG's own link: a test sees what FOG sees.
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
        ]
    );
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
 * The POST a form sends as rendered. A name that ends in [] is a list, as a
 * browser sends it: every posting element adds its value.
 *
 * @param array $rows the result of efdElements()
 *
 * @return array name => value, or name => list of values for a [] name
 */
function efdDefaults(array $rows)
{
    $post = [];
    foreach ($rows as $r) {
        if (null === $r['value']) {
            continue;
        }
        if ('[]' === substr($r['name'], -2)) {
            $post[$r['name']][] = $r['value'];
        } else {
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
    // A [] checkbox is one entry of a list: flip its value in the list.
    if ('[]' === substr($name, -2) && 'checkbox' === $r['type'] && !isset($known[$name])) {
        $value = $r['el']->hasAttribute('value') ? $r['el']->getAttribute('value') : 'on';
        $list = (array)$current;
        $list = in_array($value, $list, true)
            ? array_values(array_diff($list, [$value]))
            : array_merge($list, [$value]);
        if ($list) {
            $post[$name] = $list;
        } else {
            unset($post[$name]);
        }
        return $post;
    }
    // A [] select posts a list too; the one value changes as a scalar does.
    if (is_array($current)) {
        $current = $current[0] ?? null;
    }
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
        // Slashes and unicode as they are, so a check for a secret that
        // holds a '/' sees it; efdConflictChecks() also looks for the
        // escaped form.
        $GLOBALS['efd_last_body'] = json_encode($sent->body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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

// ---------------------------------------------------------------------------
// The one-General-tab pages of slice 4a (Bundle, Module, Site, StorageGroup,
// SyncPath, UserGroup). Each test file names its own fixtures; these run the
// same element-by-element checks over them.
// ---------------------------------------------------------------------------
require_once __DIR__ . '/edit-field-optouts.php';

/**
 * Empty a list of tables, for a seed.
 *
 * @param \PDO  $pdo    the connection
 * @param array $tables the table names (literals from the test)
 *
 * @return void
 */
function efdClear(\PDO $pdo, array $tables)
{
    foreach ($tables as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
}

/**
 * The field names a 409 body lists in conflicts[].
 *
 * @param string $body the whole response body (JSON)
 *
 * @return array the conflicts[].field values, in order
 */
function efdConflictFields($body)
{
    $decoded = (array)json_decode((string)$body, true);
    return array_column((array)($decoded['conflicts'] ?? []), 'field');
}

/**
 * One post and what it changed: the edited row before, the other tables
 * before, the post, then the changed columns of the row and the changed other
 * tables.
 *
 * @param \PDO     $pdo      the connection
 * @param string   $table    the edited table
 * @param string   $idCol    the edited table's id column
 * @param callable $send     sends the post and returns [status, error]
 * @param bool     $siblings false skips the other-table checksum (it is the
 *                           costly part); the last element is then null
 *
 * @return array [status, error, changed columns of the edited row, changed
 *               other tables or null]
 */
function efdRun(\PDO $pdo, $table, $idCol, callable $send, $siblings = true)
{
    $before = efdRow($pdo, $table, $idCol);
    $sibBefore = $siblings ? efdSiblings($pdo, $table) : null;
    list($status, $error) = $send();
    return [
        $status,
        $error,
        efdChangedColumns($before, efdRow($pdo, $table, $idCol)),
        $siblings ? efdSiblingDiff($sibBefore, efdSiblings($pdo, $table)) : null
    ];
}

/**
 * What a post of an opt-out input may write, from the pinned allowlist.
 *
 * @param string $class the page class name in RATCHET_OPTOUTS, such as Site
 * @param string $name  the input name
 * @param array  $map   the model's $databaseFields (key => column)
 *
 * @return array|null ['columns' => raw column names, sorted, 'tables' => other
 *                    tables, sorted], or null when the input is not listed
 */
function efdOptOut($class, $name, array $map)
{
    $entry = RATCHET_OPTOUTS[$class][$name] ?? null;
    if (null === $entry) {
        return null;
    }
    $writes = efoParseWrites($entry[1]);
    if (null === $writes) {
        return null;
    }
    $columns = [];
    foreach ($writes['columns'] as $column) {
        $columns[] = $map[$column] ?? $column;
    }
    sort($columns);
    return ['columns' => $columns, 'tables' => $writes['tables']];
}

/**
 * The checks for one opt-out input after a post of it: it is on the allowlist
 * with a writes value, and the post wrote exactly the allowlisted columns of
 * the edited row and exactly the allowlisted tables besides the audit rows.
 *
 * @param FogChecks $t       the checks
 * @param string    $what    the label of the post, such as "state: changing x"
 * @param string    $class   the page class name in RATCHET_OPTOUTS
 * @param string    $name    the input name
 * @param array     $map     the model's $databaseFields (key => column)
 * @param array     $run     the result of efdRun(); a null sibling list skips
 *                           the tables check
 * @param array     $audit   the tables an edit always writes (the audit row)
 *
 * @return void
 */
function efdOptOutChecks(FogChecks $t, $what, $class, $name, array $map, array $run, array $audit)
{
    list($status, $error, $changed, $sib) = $run;
    $writes = efdOptOut($class, $name, $map);
    $t->check("$what: the opt-out is on the allowlist with a writes value", null !== $writes);
    $writes = $writes ?? ['columns' => [], 'tables' => []];
    $t->check(
        "$what (opt-out) writes exactly its allowlisted columns ["
        . implode(',', $writes['columns']) . '] [' . implode(',', $changed) . ('' !== $error ? ", $status $error" : '') . ']',
        202 === $status && $writes['columns'] === $changed
    );
    if (null !== $sib) {
        $t->check(
            "$what (opt-out) writes exactly its allowlisted tables ["
            . implode(',', $writes['tables']) . '] besides the audit row'
            . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
            $writes['tables'] === array_values(array_diff($sib, $audit))
        );
    }
}

/**
 * The General tab form of the page, as rendered for the seeded row.
 *
 * @param array $cfg the page's config (class, node, tab)
 *
 * @return \DOMElement|null
 */
function efdGeneralForm(array $cfg)
{
    foreach (efdForms(efdParse(efdRender($cfg['class'], $cfg['node'])), $cfg['node']) as list($tab, $form)) {
        if ($tab === $cfg['tab']) {
            return $form;
        }
    }
    return null;
}

/**
 * Seed the fixture, run one post, and read what changed.
 *
 * @param \PDO  $pdo     the connection
 * @param array $cfg     the page's config
 * @param bool  $checked which fixture
 * @param array $post    the POST fields
 *
 * @return array [status, error, changed columns of the edited row, changed
 *               other tables]
 */
function efdSeededPost(\PDO $pdo, array $cfg, $checked, array $post)
{
    ($cfg['seed'])($pdo, $checked);
    return efdRun($pdo, $cfg['table'], $cfg['idCol'], function () use ($cfg, $post) {
        return efdPost($cfg['class'], $cfg['node'], $cfg['tab'], efdBrowserPost($post));
    });
}

/**
 * Every element of the General form, in each fixture state: the form as
 * rendered writes nothing, each declared element writes exactly its column,
 * and each opt-out writes exactly what RATCHET_OPTOUTS says.
 *
 * Config keys: label, class (the stubbed page), node, tab, model, optClass,
 * table, idCol, seed (fn(\PDO, bool $checked)), names (the input names the
 * form posts), known (name => value or fn($current), as efdChanged()),
 * siblings (tables an edit may also write, default ['history']), states
 * (list of $checked values, default [true, false]), alsoWrites (model key =>
 * ['columns' => raw columns, 'tables' => tables] that saving a DECLARED input
 * also writes, besides its own column).
 *
 * @param FogChecks $t   the checks
 * @param \PDO      $pdo the connection
 * @param array     $cfg the page's config
 *
 * @return void
 */
function efdGeneralChecks(FogChecks $t, \PDO $pdo, array $cfg)
{
    $map = efdKeys($cfg['model']);
    $audit = $cfg['siblings'] ?? ['history'];
    $label = $cfg['label'];
    // One throwaway post first: the first request after the tables are made
    // writes the hook event registry, and that is not an edit's doing.
    ($cfg['seed'])($pdo, true);
    $form = efdGeneralForm($cfg);
    if (null !== $form) {
        efdSeededPost($pdo, $cfg, true, efdDefaults(efdElements($form)));
    }
    foreach ($cfg['states'] ?? [true, false] as $checked) {
        $state = $label . ($checked ? ' (checked)' : ' (unchecked)');
        ($cfg['seed'])($pdo, $checked);
        $form = efdGeneralForm($cfg);
        $t->check("$state: the page has a General form", null !== $form);
        if (null === $form) {
            continue;
        }
        $rows = efdElements($form);
        $names = array_values(array_unique(array_map(function ($r) {
            return $r['name'];
        }, $rows)));
        sort($names);
        $want = $cfg['names'];
        sort($want);
        $t->check("$state: the form posts exactly [" . implode(',', $want) . '] [' . implode(',', $names) . ']', $want === $names);

        list($status, $error, $changed, $sib) = efdSeededPost($pdo, $cfg, $checked, efdDefaults($rows));
        $t->check(
            "$state: the form as rendered saves (202) and writes nothing"
            . ($changed ? ' [wrote ' . implode(',', $changed) . ']' : '') . ('' !== $error ? " [$status $error]" : ''),
            202 === $status && [] === $changed
        );
        $t->check(
            "$state: the form as rendered writes no other table but the audit row" . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
            [] === array_diff($sib, $audit)
        );

        foreach ($rows as $i => $r) {
            $el = $r['el'];
            $tagged = $el->hasAttribute('data-fog-field') ? $el->getAttribute('data-fog-field') : null;
            $optout = $el->hasAttribute('data-fog-no-field');
            $what = "$state: changing " . $r['name'];
            if (null === $tagged && !$optout) {
                $t->check("$what: the element carries neither tag", false);
                continue;
            }
            $run = efdSeededPost(
                $pdo,
                $cfg,
                $checked,
                efdChanged($rows, $i, $cfg['known'] ?? [])
            );
            list($status, $error, $changed, $sib) = $run;
            $shown = ' [' . ($changed ? implode(',', $changed) : 'nothing') . ('' !== $error ? ", $status $error" : '') . ']';
            if (null !== $tagged) {
                // A declared input's own side effects, named by the page's
                // config: raw columns of the row and other tables its save
                // also writes (RegProfile's menu entry).
                $also = ($cfg['alsoWrites'] ?? [])[$tagged] ?? ['columns' => [], 'tables' => []];
                $columns = array_merge([$map[$tagged] ?? '?'], $also['columns']);
                sort($columns);
                $t->check(
                    "$what writes exactly the column of $tagged (" . implode(',', $columns) . ")$shown",
                    isset($map[$tagged]) && 202 === $status && $columns === $changed
                );
                $t->check(
                    "$what writes no other table but the audit row" . ($also['tables'] ? ' and ' . implode(',', $also['tables']) : '')
                    . ($sib ? ' [' . implode(',', $sib) . ']' : ''),
                    [] === array_diff($sib, $audit, $also['tables'])
                );
            } else {
                efdOptOutChecks($t, $what, $cfg['optClass'], $r['name'], $map, $run, $audit);
            }
        }
    }
}

/**
 * One stale-baseline post. The page loads, another admin then changes the
 * conflict column, and this user changes the same column to another value.
 *
 * Config keys besides those of efdGeneralChecks(): conflictKey (the model key
 * both admins change), conflictInput (its input name), and optionally
 * conflictOther and conflictMine (the two values, when the column validates),
 * and conflictChecked (the fixture state to seed, default false).
 *
 * @param \PDO  $pdo       the connection
 * @param array $cfg       the page's config
 * @param array $extraPost fields added to the post, such as a ticked box; a
 *                         null value removes the field (an unticked box)
 *
 * @return array status, error, body (the whole response), before (the edited
 *               row once the other admin has written), after (the row after
 *               the post), written (the other tables the post wrote)
 */
function efdStaleConflict(\PDO $pdo, array $cfg, array $extraPost = [])
{
    ($cfg['seed'])($pdo, $cfg['conflictChecked'] ?? false);
    $stale = efdBaseline($cfg['class'], $cfg['node']);
    $column = efdKeys($cfg['model'])[$cfg['conflictKey']];
    $pdo->prepare("UPDATE `{$cfg['table']}` SET `$column` = ? WHERE `{$cfg['idCol']}` = 1")
        ->execute([$cfg['conflictOther'] ?? 'changed by another admin']);
    $post = $extraPost + [$cfg['conflictInput'] => $cfg['conflictMine'] ?? 'changed by me']
        + efdDefaults(efdElements(efdGeneralForm($cfg)));
    // A null value in $extraPost removes the field, as an unticked box does.
    foreach ($extraPost as $name => $value) {
        if (null === $value) {
            unset($post[$name]);
        }
    }
    $post['fog_base'] = json_encode($stale);
    $before = efdRow($pdo, $cfg['table'], $cfg['idCol']);
    $siblings = efdSiblings($pdo, $cfg['table']);
    $GLOBALS['efd_last_body'] = '';
    list($status, $error) = efdPost($cfg['class'], $cfg['node'], $cfg['tab'], efdBrowserPost($post));
    return [
        'status' => $status,
        'error' => $error,
        'body' => (string)$GLOBALS['efd_last_body'],
        'before' => $before,
        'after' => efdRow($pdo, $cfg['table'], $cfg['idCol']),
        'written' => efdSiblingDiff($siblings, efdSiblings($pdo, $cfg['table']))
    ];
}

/**
 * The checks every page's stale-baseline post must pass: 409, the row as the
 * other admin left it, no other table written but the activity log and the
 * failure hook event, the conflict named, and no secret in the body.
 *
 * @param FogChecks $t       the checks
 * @param array     $cfg     the page's config
 * @param array     $r       the result of efdStaleConflict()
 * @param array     $secrets values that must not appear in the body
 *
 * @return void
 */
function efdConflictChecks(FogChecks $t, array $cfg, array $r, array $secrets = [])
{
    $label = $cfg['label'];
    $t->check("$label conflict: a stale baseline answers 409 [{$r['status']} {$r['error']}]", 409 === $r['status']);
    $t->check(
        "$label conflict: the row is as the other admin left it",
        [] === efdChangedColumns($r['before'], $r['after'])
    );
    $t->check(
        "$label conflict: no table is written but the activity log and the failure hook event [" . implode(',', $r['written']) . ']',
        [] === array_diff($r['written'], ['history', 'hookEvents'])
    );
    // conflicts[].field holds the key exactly (a substring match would pass on
    // a key that only appears inside a value).
    $fields = efdConflictFields($r['body']);
    $t->check(
        "$label conflict: conflicts[] names the conflicting key {$cfg['conflictKey']} [" . implode(',', $fields) . ']',
        in_array($cfg['conflictKey'], $fields, true)
    );
    // A secret is looked for as it is and as a JSON string holds it (a '/' is
    // '\/', a non-ASCII character is \uXXXX): the page's own encoder is not
    // the one that wrote $r['body'].
    foreach ($secrets as $secret) {
        $t->check("$label conflict: the response body does not hold the secret '$secret'", false === strpos($r['body'], $secret));
        $escaped = substr((string)json_encode((string)$secret), 1, -1);
        $t->check(
            "$label conflict: the response body does not hold the secret '$secret' as a JSON string",
            false === strpos($r['body'], $escaped)
        );
    }
    $t->check("$label conflict: the body is not empty", '' !== $r['body']);
}
