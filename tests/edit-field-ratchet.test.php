<?php
/**
 * Edit inputs declare their column: the ratchet (#2748).
 *
 * A 409 of an edit save names each conflict by the model key. An input that
 * carries data-fog-field="<key>" lets the page find it directly; one with
 * data-fog-no-field is declared as not one model column. This test counts,
 * per page class, the named inputs that carry neither. The count may only go
 * down:
 *
 *   - a count above the record in RECORD fails: a new input needs a
 *     declaration;
 *   - a count below the record fails with "lower the record to N", so the
 *     record falls in the same pull request that converts a page;
 *   - a class at zero stays at zero, and a class recorded at zero fails if
 *     any of its tabs did not render.
 *
 * A RECORD row is [count, mechanism, unrendered tabs]. A change in the
 * mechanism ('edit', 'tabs' or 'scan') or in the set of tabs that did not
 * render fails too. The one allowed move is from scan to render, made by
 * editing the row in the pull request that makes the page render.
 *
 * The class set is derived, not listed: every class in src/Pages whose
 * editPost() calls $this->handleEditPost( (a token scan of the method body,
 * which ignores comments). Such a page applies the edit baseline to every
 * tab, so every tab counts. A class that gains the call is counted at once;
 * it prints "new class: record ..." and needs its row in RECORD.
 *
 * Each class is rendered through its own edit() (every tab pane) with the
 * test harness and no database. A page whose edit() cannot finish (one tab
 * calls exit) is rendered tab by tab; the tab list is printed before any tab
 * runs, so every tab that did not render is named. The states are a blank
 * model and a model with every field set, plus the extra states in
 * ratchetExtraStates() for the conditional branches a page has. The count is
 * the UNION of the distinct (form, name) pairs over the states that
 * rendered. It is a lower bound: a branch no state reaches is not counted.
 * A state that cannot render is printed, with the branches it did not
 * exercise.
 *
 * The markup is parsed with DOMDocument. A named input, select or textarea
 * inside a form counts unless the form's decoded action names another node,
 * or a sub other than edit; such a form is excluded and listed. A form with
 * an empty action is counted and listed. A named control outside any form is
 * listed per class and not counted. A class that cannot be rendered falls
 * back to a scan of its source file for input-emitting helper calls without
 * fogField( or fogNoField( .
 *
 * Server-rendered inputs only. A row that DataTables builds in the browser
 * is not in the markup and is not counted.
 *
 * Two more checks: every data-fog-field value is a key of the page model's
 * $databaseFields (the typo check), and fogField() escapes the key. The
 * scan, the typo check and the record comparison each have a literal
 * fixture below.
 *
 * The behavioral check (post a changed value for one input through the real
 * post handler, and assert the key the model recorded as written is the tag)
 * is per converted page, so it is added with each page slice. This slice
 * converts no page, so there is nothing for it to run on.
 *
 * Usage: php tests/edit-field-ratchet.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGPage;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('edit-field-ratchet');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * The starting rows: [count, mechanism, unrendered tabs].
 *
 * The count is the named inputs, on every tab, in a form that posts to
 * sub=edit, with neither data-fog-field nor data-fog-no-field. Lower a
 * number in the pull request that converts its page; never raise one.
 */
const RECORD = [
    'Bundle' => [2, 'edit', []],
    'Group' => [16, 'edit', []],
    'Host' => [46, 'edit', []],
    'Image' => [13, 'edit', []],
    'Ipxe' => [13, 'edit', []],
    'Module' => [4, 'edit', []],
    'Printer' => [10, 'edit', []],
    'RegProfile' => [11, 'edit', []],
    'Role' => [6, 'edit', []],
    'Site' => [3, 'edit', []],
    'Snapin' => [20, 'edit', []],
    'Software' => [14, 'edit', []],
    'StorageGroup' => [3, 'edit', []],
    'StorageNode' => [30, 'tabs', ['storagenode-info', 'storagenode-version']],
    'SyncPath' => [4, 'edit', []],
    'UserGroup' => [3, 'edit', []],
    'User' => [10, 'edit', []],
];

if (!extension_loaded('dom')) {
    fwrite(STDERR, "FAIL: ext-dom is not loaded; the ratchet cannot parse a form\n");
    exit(1);
}

// A signed-in user who may do anything: some pages draw a control only for
// a permission.
$user = (new User())->set('id', 3)->set('name', 'ratchet');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);

// A storage group answers "who is your master" through this event. The fake
// database has no node, and the snapin form asks.
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'MASTER_STORAGE_NODE',
    function ($arguments) {
        // isValid() wants every required field, so set every field.
        $node = new \FOG\Items\StorageNode();
        $prop = new \ReflectionProperty($node, 'databaseFields');
        $prop->setAccessible(true);
        foreach (array_keys((array)$prop->getValue($node)) as $key) {
            $node->set($key, 1);
        }
        // The snapin form lists the node's files; give it a list so it
        // does not probe the node.
        $node->set('snapinfiles', ['ratchet.sh']);
        $arguments['StorageNode'] = $node;
    }
);
// The host form builds a MACAddress, which logs through FOGCore.
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// Child mode: render one page and print it between two markers. A page that
// calls exit, or dies, is then only a missing end marker in the parent,
// which falls back to the tab-by-tab render or the source scan, rather than
// the end of this test.
if ('--render' === ($argv[1] ?? '')) {
    echo "\n<!--RATCHET-BEGIN-->";
    echo ratchetRender(
        $argv[2],
        $argv[3],
        '1' === $argv[4],
        $argv[5],
        (array)json_decode($argv[6], true)
    );
    echo "<!--RATCHET-END-->\n";
    exit(0);
}

/**
 * The states beyond blank and full, per class: name => [overrides, the
 * branches the state exists to reach].
 *
 * @return array
 */
function ratchetExtraStates()
{
    return [
        'Host' => [
            // Power management rows are a DataTables grid the browser builds,
            // and inventory inputs sit outside any form (both are listed in
            // the scorecard), so this state can only reach the AD domain.
            'ad-domain' => [
                [
                    'useAD' => '1',
                    'ADDomain' => 'example.org'
                ],
                'Active Directory fields with a domain set'
            ]
        ],
        'Role' => [
            'permissions' => [
                ['permissions' => ['host.view', 'host.edit', '*']],
                'the permission matrix with granted permissions'
            ]
        ],
        'Group' => [
            'members' => [
                ['hosts' => [1, 2]],
                'a group with member hosts'
            ]
        ]
    ];
}

/**
 * The page classes whose $method() calls $this->$callee(, by a token scan of
 * the method body (comments are ignored).
 *
 * @param string $method the method to scan, such as editPost
 * @param string $callee the call to look for, such as handleEditPost
 *
 * @return array short class name (without Management) => the first argument
 *               of the call when it is a string, else ''
 */
function ratchetDerive($method = 'editPost', $callee = 'handleEditPost')
{
    $found = [];
    $files = glob(dirname(__DIR__) . '/packages/web/src/Pages/*Management.php');
    sort($files);
    foreach ($files as $file) {
        $class = basename($file, '.php');
        $ref = 'FOG\\Pages\\' . $class;
        if (!class_exists($ref) || !method_exists($ref, $method)) {
            continue;
        }
        $m = new \ReflectionMethod($ref, $method);
        if ($m->getFileName() !== $file) {
            continue;
        }
        $lines = array_slice(
            file($file),
            $m->getStartLine() - 1,
            $m->getEndLine() - $m->getStartLine() + 1
        );
        $tokens = array_values(array_filter(
            token_get_all('<?php ' . implode('', $lines)),
            function ($tok) {
                return !is_array($tok)
                    || !in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
            }
        ));
        for ($i = 0, $n = count($tokens); $i < $n - 5; $i++) {
            if (
                is_array($tokens[$i]) && '$this' === $tokens[$i][1]
                && is_array($tokens[$i + 1]) && T_OBJECT_OPERATOR === $tokens[$i + 1][0]
                && is_array($tokens[$i + 2]) && $callee === $tokens[$i + 2][1]
                && '(' === $tokens[$i + 3]
            ) {
                $model = is_array($tokens[$i + 4])
                    ? trim($tokens[$i + 4][1], '\'"')
                    : '';
                $found[substr($class, 0, -strlen('Management'))] = $model;
                break;
            }
        }
    }
    return $found;
}

/**
 * Parse an HTML fragment.
 *
 * @param string $html the markup
 *
 * @return \DOMDocument
 */
function ratchetParse($html)
{
    $doc = new \DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML(
        '<?xml encoding="utf-8"?><body>' . $html . '</body>',
        LIBXML_NOERROR | LIBXML_NOWARNING
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return $doc;
}

/**
 * Is a node inside a form?
 *
 * @param \DOMNode $el the node
 *
 * @return bool
 */
function ratchetInForm(\DOMNode $el)
{
    for ($p = $el->parentNode; null !== $p; $p = $p->parentNode) {
        if ('form' === $p->nodeName) {
            return true;
        }
    }
    return false;
}

/**
 * The named form controls of a page, split by declaration.
 *
 * The unit is a distinct (form, name) pair: a radio set, or a name[] row
 * set, is one. A pair is untagged when any of its elements carries neither
 * attribute. A pair is keyed by the form's id and action, so the same pair
 * in two renders of a page is one pair.
 *
 * The filter fails closed. Only a form whose decoded action names a
 * different node, or a sub other than edit, is excluded. A form with an
 * empty or missing action is counted, and listed in 'noAction'.
 *
 * Excluded elements: submit and button inputs, and the fog_base baseline the
 * page script adds. A named control outside any form is listed in 'outside'.
 *
 * @param string $html the markup
 * @param string $node the page's own node
 *
 * @return array untagged (pair keys), declared (keys), optOut, noAction,
 *               excluded (form action => names) and outside (names)
 */
function ratchetScan($html, $node)
{
    $doc = ratchetParse($html);
    $untagged = [];
    $declared = [];
    $optOut = [];
    $noAction = [];
    $excluded = [];
    $outside = [];
    foreach ($doc->getElementsByTagName('form') as $form) {
        $action = html_entity_decode($form->getAttribute('action'));
        $q = [];
        parse_str((string)parse_url($action, PHP_URL_QUERY), $q);
        $elsewhere = (isset($q['node']) && $q['node'] !== $node)
            || (isset($q['sub']) && 'edit' !== $q['sub']);
        $formKey = $form->getAttribute('id') . '@' . $action;
        $pairs = [];
        foreach (['input', 'select', 'textarea'] as $tag) {
            foreach ($form->getElementsByTagName($tag) as $el) {
                $name = $el->getAttribute('name');
                if ('' === $name || 'fog_base' === $name) {
                    continue;
                }
                $type = strtolower($el->getAttribute('type'));
                if ('input' === $tag && in_array($type, ['submit', 'button'], true)) {
                    continue;
                }
                $kind = $el->hasAttribute('data-fog-no-field') ? 'no'
                    : ($el->hasAttribute('data-fog-field') ? 'yes' : 'none');
                // One bare element makes the pair untagged.
                if (!isset($pairs[$name]) || 'none' === $kind) {
                    $pairs[$name] = [$kind, $el->getAttribute('data-fog-field')];
                }
            }
        }
        if ($elsewhere) {
            $excluded[$action] = array_merge(
                $excluded[$action] ?? [],
                array_keys($pairs)
            );
            continue;
        }
        if ('' === trim($action)) {
            $noAction = array_merge($noAction, array_keys($pairs));
        }
        foreach ($pairs as $name => $p) {
            if ('no' === $p[0]) {
                $optOut[] = $name;
            } elseif ('yes' === $p[0]) {
                $declared[] = $p[1];
            } else {
                $untagged[] = $formKey . '|' . $name;
            }
        }
    }
    foreach (['input', 'select', 'textarea'] as $tag) {
        foreach ($doc->getElementsByTagName($tag) as $el) {
            $type = strtolower($el->getAttribute('type'));
            if ('' !== $el->getAttribute('name') && !ratchetInForm($el)
                && !('input' === $tag && in_array($type, ['submit', 'button'], true))
            ) {
                $outside[] = $el->getAttribute('name');
            }
        }
    }
    return [
        'untagged' => $untagged,
        'declared' => $declared,
        'optOut' => $optOut,
        'noAction' => $noAction,
        'excluded' => $excluded,
        'outside' => array_values(array_unique($outside))
    ];
}

/**
 * The declared keys that are not a key of the model.
 *
 * @param array $declared the data-fog-field values
 * @param array $keys     the model's $databaseFields
 *
 * @return array
 */
function ratchetTypoMisses(array $declared, array $keys)
{
    $misses = [];
    foreach (array_unique($declared) as $key) {
        if (!array_key_exists($key, $keys)) {
            $misses[] = $key;
        }
    }
    return $misses;
}

/**
 * Compare a class's measured row with its record.
 *
 * @param int    $count      the measured count
 * @param string $mechanism  'edit', 'tabs' or 'scan'
 * @param array  $unrendered the tab ids that did not render
 * @param array  $record     [count, mechanism, unrendered tabs]
 *
 * @return array the failure messages, empty when the row matches
 */
function ratchetVerdict($count, $mechanism, array $unrendered, array $record)
{
    $out = [];
    sort($unrendered);
    $want = $record[2];
    sort($want);
    if ($count > $record[0]) {
        $out[] = "$count edit input(s) without data-fog-field or"
            . " data-fog-no-field, the record is $record[0]";
    } elseif ($count < $record[0]) {
        $out[] = "lower the record to $count";
    }
    if ($mechanism !== $record[1]) {
        $out[] = "the mechanism is '$mechanism', the record says '$record[1]'";
    }
    if ($unrendered !== $want) {
        $out[] = 'the tabs that did not render are [' . implode(',', $unrendered)
            . '], the record says [' . implode(',', $want) . ']';
    }
    if (0 === $record[0] && ($unrendered || 'scan' === $mechanism)) {
        $out[] = 'a class at zero must render every tab';
    }
    return $out;
}

/**
 * Print the id list of the tabs first, then each tab pane, one marked block
 * per tab.
 *
 * A tab that throws is marked failed and the next one still renders: some
 * tabs read a live server, which the harness has not got. Printed as it
 * goes, so a tab that calls exit leaves the earlier tabs behind it, and the
 * list names the tabs that never ran.
 *
 * @param array $tabData the page's tab list, as renderEditTabs() takes it
 *
 * @return void
 */
function ratchetTabs(array $tabData)
{
    $flat = [];
    foreach ($tabData as $entry) {
        if (isset($entry['tabs']['tabData'])) {
            foreach ($entry['tabs']['tabData'] as $tab) {
                $flat[] = $tab;
            }
        } else {
            $flat[] = $entry;
        }
    }
    $ids = [];
    foreach ($flat as $tab) {
        $ids[] = $tab['id'];
    }
    echo '<!--RATCHET-TABS ' . implode(',', $ids) . '-->';
    foreach ($flat as $tab) {
        echo '<!--RATCHET-TAB ' . $tab['id'] . '-->';
        ob_start();
        try {
            if (is_callable($tab['generator'])) {
                $tab['generator']();
            }
            echo ob_get_clean();
            echo '<!--RATCHET-TABEND-->';
        } catch (\Throwable $e) {
            ob_end_clean();
            echo '<!--RATCHET-FAIL ' . $tab['id'] . ': '
                . str_replace('-->', '', $e->getMessage()) . '-->';
        }
    }
}

/**
 * Render one edit page, every tab.
 *
 * @param string $class     the short class name
 * @param string $model     the model name
 * @param bool   $full      set every model field before rendering
 * @param string $mode      'edit' or 'tabs'
 * @param array  $overrides key => value, set after the fields
 *
 * @return string the markup
 */
function ratchetRender($class, $model, $full, $mode = 'edit', array $overrides = [])
{
    $node = strtolower($class);
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'edit';
    // 'edit' runs the page's own edit(). 'tabs' replaces renderEditTabs()
    // with a tab-by-tab renderer, for a page whose edit() cannot finish.
    $pageClass = 'FOG\\Pages\\' . $class . 'Management';
    $sub = 'RatchetPage' . $class;
    if ('edit' === $mode) {
        $sub = $pageClass;
    } elseif (!class_exists($sub, false)) {
        eval(
            'class ' . $sub . ' extends \\' . $pageClass . ' {'
            . ' protected function renderEditTabs(array $tabData, $obj = -1)'
            . ' { ratchetTabs($tabData); } }'
        );
    }
    $page = (new \ReflectionClass($sub))->newInstanceWithoutConstructor();
    $obj = ratchetModel($model, $full, $overrides);
    $ref = new \ReflectionProperty('FOG\\Base\\FOGPage', 'obj');
    $ref->setAccessible(true);
    $ref->setValue($page, $obj);
    ob_start();
    try {
        $page->edit();
    } finally {
        $out = ob_get_clean();
    }
    return $out;
}

/**
 * Render one edit page in a child process.
 *
 * @param string $class     the short class name
 * @param string $model     the model name
 * @param bool   $full      set every model field before rendering
 * @param string $mode      'edit' or 'tabs'
 * @param array  $overrides key => value, set after the fields
 *
 * @throws \RuntimeException when the page did not finish rendering
 *
 * @return array html (the markup), done (tab ids), listed (every tab id, in
 *               tabs mode), failed (tab id => reason)
 */
function ratchetRenderChild($class, $model, $full, $mode, array $overrides = [])
{
    // stderr goes to a file, so a chatty child cannot fill a pipe while the
    // parent reads stdout.
    $errFile = tempnam(sys_get_temp_dir(), 'ratchet-err-');
    $proc = proc_open(
        [
            PHP_BINARY, __FILE__, '--render', $class, $model,
            $full ? '1' : '0', $mode, json_encode($overrides)
        ],
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        throw new \RuntimeException('cannot start a child php');
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    $last = trim((string)strrchr(trim($err), "\n"));
    if ('edit' === $mode) {
        $b = strpos($out, '<!--RATCHET-BEGIN-->');
        $e = strrpos($out, '<!--RATCHET-END-->');
        if (false === $b || false === $e) {
            throw new \RuntimeException(
                'edit() did not finish'
                . ('' !== $last ? ': ' . substr($last, 0, 100) : '')
            );
        }
        $b += strlen('<!--RATCHET-BEGIN-->');
        return [
            'html' => substr($out, $b, $e - $b),
            'done' => [],
            'listed' => [],
            'failed' => []
        ];
    }
    // Tabs that finished, tabs that threw, and a tab that began and never
    // ended (the page called exit, or died).
    $html = '';
    $done = [];
    $failed = [];
    $listed = [];
    if (preg_match('/<!--RATCHET-TABS ([^>]*)-->/', $out, $m)) {
        $listed = '' === $m[1] ? [] : explode(',', $m[1]);
    }
    preg_match_all(
        '/<!--RATCHET-TAB ([^ ]+)-->(.*?)<!--RATCHET-TABEND-->/s',
        $out,
        $m,
        PREG_SET_ORDER
    );
    foreach ($m as $tab) {
        $done[$tab[1]] = true;
        $html .= $tab[2];
    }
    preg_match_all('/<!--RATCHET-FAIL ([^ :]+): (.*?)-->/s', $out, $m, PREG_SET_ORDER);
    foreach ($m as $tab) {
        $failed[$tab[1]] = substr($tab[2], 0, 80);
    }
    if (!$done) {
        throw new \RuntimeException(
            'no tab finished rendering'
            . ('' !== $last ? ': ' . substr($last, 0, 100) : '')
        );
    }
    return [
        'html' => $html,
        'done' => array_keys($done),
        'listed' => $listed,
        'failed' => $failed
    ];
}

/**
 * The model a page edits.
 *
 * @param string $model     the model name
 * @param bool   $full      set every field to a non-empty value
 * @param array  $overrides key => value, set after the fields
 *
 * @return object
 */
function ratchetModel($model, $full, array $overrides = [])
{
    $cls = 'FOG\\Items\\' . $model;
    $obj = new $cls();
    // Every field holds a value, as on a loaded row: empty in the blank
    // state, set in the full one.
    foreach (ratchetKeys($model) as $key => $column) {
        if (!$full) {
            $obj->set($key, '');
        } else {
            // A date field the page formats must hold a real date.
            $obj->set(
                $key,
                preg_match('/date|time|seen|created|deploy|checkin|enrolled/i', $key . $column) ?
                '2026-01-01 00:00:00' :
                '1'
            );
        }
    }
    // A related object a page reads before any tab renders. A model with no
    // database row answers these with a string, and the page then calls a
    // method on a string.
    $related = [
        'Host' => ['imagename' => 'Image', 'inventory' => 'Inventory'],
        'Image' => [
            'os' => 'OS',
            'imagetype' => 'ImageType',
            'arch' => 'Architecture'
        ]
    ];
    foreach ($related[$model] ?? [] as $key => $name) {
        $relCls = 'FOG\\Items\\' . $name;
        $obj->set($key, new $relCls());
    }
    // An id, so the tab forms carry their real sub=edit action.
    $obj->set('id', 1);
    // A found object, as a real edit page has: the page then emits the edit
    // baseline (fog-edit-base).
    $found = new \ReflectionProperty('FOG\\Base\\FOGController', 'found');
    $found->setAccessible(true);
    $found->setValue($obj, true);
    // What a loaded row leaves behind: the baseline hashes these values.
    $data = new \ReflectionProperty('FOG\\Base\\FOGController', 'data');
    $data->setAccessible(true);
    $original = new \ReflectionProperty('FOG\\Base\\FOGController', 'original');
    $original->setAccessible(true);
    $original->setValue($obj, $data->getValue($obj));
    foreach ($overrides as $key => $value) {
        $obj->set($key, $value);
    }
    return $obj;
}

/**
 * The $databaseFields of a model.
 *
 * @param string $model the model name
 *
 * @return array friendly key => column
 */
function ratchetKeys($model)
{
    $cls = 'FOG\\Items\\' . $model;
    $prop = new \ReflectionProperty($cls, 'databaseFields');
    $prop->setAccessible(true);
    return (array)$prop->getValue(new $cls());
}

/**
 * The source-scan fallback: input-emitting calls in the page's file that
 * name neither fogField( nor fogNoField(.
 *
 * @param string $class the short class name
 *
 * @return int
 */
function ratchetSourceCount($class)
{
    $body = file_get_contents(
        (new \ReflectionClass('FOG\\Pages\\' . $class . 'Management'))
            ->getFileName()
    );
    $emit = preg_match_all(
        '/\b(?:makeInput|makeTextarea|selectForm|buildSelectBox|kernelFileSelect'
        . '|hostArchSelector)\s*\(|<(?:input|select|textarea)\b/',
        $body
    );
    $tagged = preg_match_all('/\bfog(?:No)?Field\s*\(|data-fog-(?:no-)?field/', $body);
    return max(0, $emit - $tagged);
}

// 1. fogField() escapes the key; fogNoField() is the bare attribute.
$t->check(
    'fogField escapes a quote and an ampersand in the key',
    ' data-fog-field="a&quot;b&amp;c"' === FOGPage::fogField('a"b&c')
);
$t->check(
    'fogField puts nothing but the attribute around a plain key',
    ' data-fog-field="imageID"' === FOGPage::fogField('imageID')
);
$t->check(
    'fogNoField is the bare opt-out attribute',
    ' data-fog-no-field' === FOGPage::fogNoField()
);

// 1b. Fixtures: the scan, the typo check and the record comparison, on
// literal input.
$fixture = '<form id="a" action="x.php?node=host&amp;sub=edit&amp;id=1&amp;tab=t1">'
    . '<input name="declared" data-fog-field="k">'
    . '<input name="optout" data-fog-no-field>'
    . '<input name="bare">'
    . '<input type="radio" name="radio" value="1">'
    . '<input type="radio" name="radio" value="2">'
    . '<input type="submit" name="send">'
    . '<input name="fog_base">'
    . '</form>'
    . '<form id="b" action="x.php?node=other&amp;sub=edit"><input name="foreign"></form>'
    . '<form id="c" action="x.php?node=host&amp;sub=task"><input name="task"></form>'
    . '<form id="d" action=""><input name="noact"></form>'
    . '<input name="loose">';
$scan = ratchetScan($fixture, 'host');
$t->check(
    'scan fixture: bare input and a radio set count once, an empty action counts',
    ['a@x.php?node=host&sub=edit&id=1&tab=t1|bare',
     'a@x.php?node=host&sub=edit&id=1&tab=t1|radio',
     'd@|noact'] === $scan['untagged']
);
$t->check('scan fixture: declared input is declared', ['k'] === $scan['declared']);
$t->check('scan fixture: opt-out input is an opt-out', ['optout'] === $scan['optOut']);
$t->check(
    'scan fixture: a foreign node and a task sub are excluded and listed',
    ['x.php?node=other&sub=edit' => ['foreign'],
     'x.php?node=host&sub=task' => ['task']] === $scan['excluded']
);
$t->check(
    'scan fixture: an empty-action form is listed',
    ['noact'] === $scan['noAction']
);
$t->check(
    'scan fixture: a named control outside any form is listed, not counted',
    ['loose'] === $scan['outside']
);
$t->check(
    'typo fixture: a made-up key is a miss, a real key is not',
    ['bogus'] === ratchetTypoMisses(['k', 'bogus'], ['k' => 'col'])
);
$t->check(
    'verdict fixture: a row that matches has no failure',
    [] === ratchetVerdict(3, 'edit', ['a'], [3, 'edit', ['a']])
);
$t->check(
    'verdict fixture: a higher count fails',
    1 === count(ratchetVerdict(4, 'edit', [], [3, 'edit', []]))
);
$t->check(
    'verdict fixture: a lower count says to lower the record',
    ['lower the record to 2'] === ratchetVerdict(2, 'edit', [], [3, 'edit', []])
);
$t->check(
    'verdict fixture: a mechanism change fails',
    1 === count(ratchetVerdict(3, 'tabs', [], [3, 'edit', []]))
);
$t->check(
    'verdict fixture: a change in the unrendered tabs fails',
    1 === count(ratchetVerdict(3, 'tabs', ['a', 'b'], [3, 'tabs', ['a']]))
);
$t->check(
    'verdict fixture: a class at zero fails when a tab did not render',
    0 < count(ratchetVerdict(0, 'tabs', ['a'], [0, 'tabs', ['a']]))
);

// 2. The derived class set, against the record.
$classes = ratchetDerive();
// The set is validated a second way: the classes whose edit() calls
// renderEditTabs(). A scan that silently finds nothing, or the wrong pages,
// cannot pass all of these.
$viaTabs = ratchetDerive('edit', 'renderEditTabs');
$t->check(
    'the class set (editPost calls handleEditPost) equals the set whose'
    . ' edit() calls renderEditTabs',
    array_keys($classes) === array_keys($viaTabs)
);
$t->check('the class set has at least 17 classes', count($classes) >= 17);
$t->check('the class set contains Host', array_key_exists('Host', $classes));
foreach (array_diff_key(RECORD, $classes) as $class => $n) {
    $t->check(
        "$class: has a record but its editPost() no longer calls handleEditPost()",
        false
    );
}

// 3. Every class: count, compare to the record, check the declared keys.
$viaEdit = [];
$extraStates = ratchetExtraStates();
foreach ($classes as $class => $model) {
    $why = '';
    $baseline = true;
    $results = [];
    // The page's own edit() first, for both base states. If either cannot
    // finish, both are rendered tab by tab, so one mechanism covers the
    // class.
    $mode = 'edit';
    foreach (['edit', 'tabs'] as $try) {
        $mode = $try;
        $results = [];
        // Only the failures of the mode that is kept are reported.
        $why = '';
        foreach ([false, true] as $full) {
            try {
                $results[$full ? 'full' : 'blank'] = ratchetRenderChild(
                    $class,
                    $model,
                    $full,
                    $try
                );
            } catch (\Throwable $e) {
                $why .= "[$try " . ($full ? 'full' : 'blank') . '] '
                    . $e->getMessage() . ' ';
            }
        }
        if (2 === count($results) || ('tabs' === $try && $results)) {
            break;
        }
        if ('tabs' === $try) {
            $results = [];
        }
    }
    // The extra states, in the class's mode. One that cannot render is
    // named, with the branches it did not exercise.
    $notExercised = [];
    foreach ($extraStates[$class] ?? [] as $name => $spec) {
        try {
            $results[$name] = ratchetRenderChild($class, $model, true, $mode, $spec[0]);
        } catch (\Throwable $e) {
            $notExercised[] = "state '$name' did not render ("
                . substr($e->getMessage(), 0, 60) . '): not exercised: ' . $spec[1];
        }
    }
    $declared = [];
    $optOut = [];
    $noAction = [];
    $excluded = [];
    $outside = [];
    $untagged = [];
    $missed = [];
    foreach ($results as $res) {
        if ('edit' === $mode) {
            $baseline = $baseline && false !== strpos($res['html'], 'id="fog-edit-base"');
        }
        $scan = ratchetScan($res['html'], strtolower($class));
        $untagged = array_merge($untagged, $scan['untagged']);
        $declared = array_merge($declared, $scan['declared']);
        $optOut = array_merge($optOut, $scan['optOut']);
        $noAction = array_merge($noAction, $scan['noAction']);
        $outside = array_merge($outside, $scan['outside']);
        foreach ($scan['excluded'] as $action => $names) {
            $excluded[$action] = array_values(array_unique(
                array_merge($excluded[$action] ?? [], $names)
            ));
        }
        // Per state: a tab listed but not finished in ANY state is named,
        // even when another state rendered it.
        $missed = array_merge($missed, array_diff($res['listed'], $res['done']));
    }
    // The union of the distinct pairs over every state that rendered.
    $count = count(array_unique($untagged));
    if (!$results) {
        $mechanism = 'scan';
        $count = ratchetSourceCount($class);
        $unrendered = [];
    } else {
        $mechanism = $mode;
        $unrendered = 'tabs' === $mode ? array_values(array_unique($missed)) : [];
    }
    sort($unrendered);
    $record = RECORD[$class] ?? null;
    echo str_pad($class, 13) . ' count=' . str_pad((string)$count, 3)
        . ' record=' . str_pad((null === $record ? '-' : (string)$record[0]), 3)
        . ' via ' . $mechanism
        . ('edit' === $mechanism ? ($baseline ? ', fog-edit-base emitted' : ', NO fog-edit-base') : '')
        . ' (' . count($results) . ' states)'
        . ('' !== $why && 'scan' === $mechanism ? ' cannot render: ' . trim($why) : '')
        . "\n";
    // A base state that failed while another rendered (tabs mode keeps one
    // result) is printed too, as the header promises.
    if ('' !== $why && 'scan' !== $mechanism) {
        echo '              STATE NOT RENDERED: ' . trim($why) . "\n";
    }
    if ('edit' === $mechanism && $baseline) {
        $viaEdit[] = $class;
    }
    if ($unrendered) {
        echo '              TABS NOT RENDERED, not counted: ' . implode(', ', $unrendered) . "\n";
    }
    foreach ($notExercised as $line) {
        echo "              $line\n";
    }
    if (null === $record) {
        $newRow = "'$class' => [$count, '$mechanism', ["
            . ($unrendered ? "'" . implode("', '", $unrendered) . "'" : '') . ']],';
        echo "              new class: record $newRow\n";
        $record = [$count, $mechanism, $unrendered];
    }
    if ($optOut) {
        echo '              opt-outs: ' . implode(', ', array_unique($optOut)) . "\n";
    }
    foreach ($excluded as $action => $names) {
        echo '              form posts elsewhere, not counted: ' . $action . ' ('
            . implode(', ', array_unique($names)) . ")\n";
    }
    if ($noAction) {
        echo '              forms with no action, counted: '
            . implode(', ', array_unique($noAction)) . "\n";
    }
    if ($outside) {
        echo '              named inputs outside any form, not counted: '
            . implode(', ', array_unique($outside)) . "\n";
    }
    $fails = ratchetVerdict($count, $mechanism, $unrendered, $record);
    if (!$fails) {
        $t->check("$class: the row matches the record", true);
    }
    foreach ($fails as $f) {
        $t->check("$class: $f", false);
    }
    $misses = ratchetTypoMisses($declared, ratchetKeys($model));
    foreach (array_unique($declared) as $key) {
        $t->check(
            "$class: data-fog-field=\"$key\" is a key of the model's"
            . ' $databaseFields',
            !in_array($key, $misses, true)
        );
    }
}

// 4. Rendering is the guard. Host and at least two more classes must render
// through their own edit() with a found object, so the page emits the edit
// baseline. A class that falls back to a scan or to tab-by-tab rendering is
// named above, and may move to render once, in the pull request that makes
// it render.
$t->check(
    'Host renders through edit() with fog-edit-base emitted',
    in_array('Host', $viaEdit, true)
);
$t->check(
    'at least three classes render through edit() with fog-edit-base emitted',
    count($viaEdit) >= 3
);

$t->finish();
