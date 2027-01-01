<?php
/**
 * The Tasks tab of a host and of a group is one table (#4217).
 *
 * Runs hostTasks() and groupTasks() with canned task types and reads the HTML:
 *
 *   - The rows, their categories and their order, on both tabs.
 *   - A role sees only the task types that it may start, on both tabs.
 *   - The hooks fire once each, and get the links and descriptions they
 *     always got. A row that a hook adds or changes keeps its HTML.
 *   - The name, the icon and the description of a core row are escaped.
 *   - The row shows the first sentence of the description.
 *   - The "Queue Task" dialogs of the lists still have their accordion, with
 *     Wake-Up under Advanced on the group list.
 *
 * Usage: php tests/task-table-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/task-table-page.php';

FogTestHarness::boot('task-table-page');

$t = new FogChecks();
$page = new TaskTablePage();

/**
 * The page as the browser reads it.
 */
$parse = static function (string $html): \DOMXPath {
    $dom = new \DOMDocument();
    // libxml does not know <template>, and an & in a link is as it always was.
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
    libxml_clear_errors();
    return new \DOMXPath($dom);
};
/**
 * An attribute, or '' when the element is not there.
 */
$attr = static function ($node, string $name): string {
    return $node instanceof \DOMElement ? $node->getAttribute($name) : '';
};
/**
 * Each row by its name. 'whole' is null when there is no button.
 */
$rows = static function (string $html, string $who) use ($parse, $attr): array {
    $x = $parse($html);
    $out = [];
    foreach ($x->query("//table[@id='$who-tasks-table']/tbody/tr") as $tr) {
        $cells = $x->query('td', $tr);
        if (3 !== $cells->length) {
            return [];
        }
        $about = $cells->item(2);
        $template = $x->query('template', $about)->item(0);
        $button = $x->query('button[@aria-expanded="false"]', $about)->item(0);
        if ((null === $template) !== (null === $button)) {
            return [];
        }
        $whole = null;
        if ($template) {
            $whole = '';
            foreach ($template->childNodes as $node) {
                $whole .= $template->ownerDocument->saveHTML($node);
            }
            $template->parentNode->removeChild($template);
        }
        $out[trim($cells->item(0)->textContent)] = [
            'category' => $attr($tr, 'data-category'),
            'label' => $cells->item(1)->textContent,
            'order' => $attr($cells->item(1), 'data-order'),
            'shown' => trim($about->textContent),
            'whole' => $whole,
            'button' => $attr($button, 'aria-label'),
            // DataTables decodes this value once more.
            'search' => $attr($about, 'data-search'),
            'link' => $x->query('td[1]/a', $tr)->item(0)
        ];
    }
    return $out;
};
/**
 * One value of one row, or a text that no check wants.
 */
$get = static function (array $rows, string $name, string $key) {
    return isset($rows[$name]) ? $rows[$name][$key] : '(no such row)';
};
$categories = static function (array $rows): array {
    return array_map(static function ($row) {
        return $row['category'];
    }, $rows);
};
$options = static function (string $html, string $who) use ($parse, $attr): array {
    $out = [];
    foreach ($parse($html)->query("//select[@id='$who-tasks-table-category']/option") as $option) {
        $out[$attr($option, 'value')] = $option->textContent;
    }
    return $out;
};

// ------------------------------------------------------- the rows, per tab
$html = $drawn = $fired = [];
foreach (['host', 'group'] as $who) {
    $html[$who] = $page->tab($who);
    $drawn[$who] = $rows($html[$who], $who);
    $fired[$who] = $page->hooks->takeFired();
}
$t->check(
    'the host tab: Basic, Power, Advanced, and the task type ID inside each',
    [
        'Deploy' => 'basic',
        'Capture' => 'basic',
        'Shut Down' => 'power',
        'Restart' => 'power',
        'Wake-Up' => 'power',
        'Memtest' => 'advanced',
        '<b>x</b>' => 'advanced'
    ] === $categories($drawn['host'])
);
$t->check(
    'the group tab: Wake-Up is under Power, with no Shut Down and no Restart',
    [
        'Deploy' => 'basic',
        'Multi-Cast' => 'basic',
        'Wake-Up' => 'power',
        'Memtest' => 'advanced',
        '<b>x</b>' => 'advanced'
    ] === $categories($drawn['group'])
);
foreach (['host', 'group'] as $who) {
    $x = $parse($html[$who]);
    $heads = [];
    foreach ($x->query("//table[@id='$who-tasks-table']/thead/tr/th") as $th) {
        $heads[] = $th->textContent;
    }
    $t->check("$who: the columns", ['Task', 'Category', 'Description'] === $heads);
    $t->check(
        "$who: one card with one table, and nothing that collapses",
        1 === substr_count($html[$who], '<table')
        && 1 === $x->query("//div[@class='card'][.//table]")->length
        && false === strpos($html[$who], 'collapse')
        && false === stripos($html[$who], 'accord')
    );
    $t->check(
        "$who: the filter has each category",
        ['all' => 'All', 'basic' => 'Basic', 'power' => 'Power', 'advanced' => 'Advanced']
            === $options($html[$who], $who)
    );
    $t->check(
        "$who: the filter starts at All and has a label",
        1 === $x->query("//option[@value='all'][@selected]")->length
        && 'Category' === $x->evaluate("string(//label[@for='$who-tasks-table-category'])")
    );
    $order = array_values(array_unique(array_map(static function ($row) {
        return $row['category'] . $row['order'] . $row['label'];
    }, $drawn[$who])));
    $t->check(
        "$who: the category sorts by its place, not by letter",
        ['basic0Basic', 'power1Power', 'advanced2Advanced'] === $order
    );
    $link = $drawn[$who]['Deploy']['link'] ?? null;
    $t->check(
        "$who: a task keeps its address and its class",
        "?node=$who&sub=deploy&id=7&type=1" === $attr($link, 'href')
        && 'taskitem' === $attr($link, 'class')
    );
}
$power = [];
foreach (['Shut Down', 'Restart'] as $name) {
    $link = $drawn['host'][$name]['link'] ?? null;
    $power[] = $attr($link, 'class') . ' ' . $attr($link, 'data-power');
}
$t->check(
    'Shut Down and Restart carry their action',
    ['powertaskitem shutdown', 'powertaskitem reboot'] === $power
);

// ------------------------------------------------------------ the escaping
$t->check(
    'a name, an icon and a description with markup are text',
    'A <i>type</i> of a plugin.' === $get($drawn['host'], '<b>x</b>', 'shown')
    && null === $get($drawn['host'], '<b>x</b>', 'whole')
    && false === strpos($html['host'], '<b>x')
    && false === strpos($html['host'], 'a"b')
    && false === strpos($html['host'], '<img')
);

// ---------------------------------------------------------- the description
$t->check(
    'a description of one sentence has no button',
    'Sends an image to the computer.' === $get($drawn['host'], 'Deploy', 'shown')
    && null === $get($drawn['host'], 'Deploy', 'whole')
);
$t->check(
    'a longer one shows its first sentence and has a button that names the task',
    'Reads the whole disk of the computer.' === $get($drawn['host'], 'Capture', 'shown')
    && 'Show the whole description of Capture' === $get($drawn['host'], 'Capture', 'button')
);
$t->check(
    'the button holds the whole text, escaped',
    TaskTablePage::LONG === html_entity_decode($get($drawn['host'], 'Capture', 'whole'), ENT_QUOTES)
    && false === strpos($get($drawn['host'], 'Capture', 'whole'), '<')
);
// DataTables reads the search value as HTML.
$t->check(
    'the search value has the whole text, and is HTML without a tag',
    TaskTablePage::LONG === html_entity_decode($get($drawn['host'], 'Capture', 'search'), ENT_QUOTES)
    && false === strpos($get($drawn['host'], 'Capture', 'search'), '<')
);
$words = trim(str_repeat('größer ', 40));
foreach ([
    'a question ends a sentence' => ['Ready? Then go.', 'Ready?', true],
    'a call ends a sentence' => ['Stop! It erases. All of it.', 'Stop!', true],
    'a period inside a word does not' => ['Boots memtest.bin now', 'Boots memtest.bin now', false],
    'a new line after a sentence ends it' => ["One.\nTwo.", 'One.', true],
    'an empty description' => ['', '', false],
    'a long sentence is cut after a word' => [$words, trim(str_repeat('größer ', 23)) . '…', true],
    'a word that ends at the limit stays' => [
        str_repeat('a', 100) . ' ' . str_repeat('b', 59) . ' c',
        str_repeat('a', 100) . ' ' . str_repeat('b', 59) . '…',
        true
    ],
    'exactly 160 characters are not cut' => [str_repeat('ü', 160), str_repeat('ü', 160), false],
    'a long text without spaces' => [str_repeat('字', 200), str_repeat('字', 160) . '…', true]
] as $what => list($text, $shown, $button)) {
    $page->types([[1, 'Deploy', $text, 'x', 0, 'both']]);
    $row = $rows($page->tab('host'), 'host');
    $t->check(
        $what,
        $shown === $get($row, 'Deploy', 'shown')
        && $button === (null !== $get($row, 'Deploy', 'whole'))
    );
}

// --------------------------------------------------------------- the hooks
$page = new TaskTablePage();
$old = static function (string $who, int $type, string $icon, string $name): string {
    return "<a href=\"?node=$who&sub=deploy&id=7&type=$type\" class=\"taskitem\">"
        . "<i class=\"fas fa-$icon fa-2x\"></i><br/>$name</a>";
};
$second = [
    'host' => [$old('host', 2, 'circle-arrow-up', 'Capture') => TaskTablePage::LONG],
    'group' => [$old('group', 8, 'share-nodes', 'Multi-Cast') => 'Sends an image to many computers.']
];
foreach (['host', 'group'] as $who) {
    $upper = strtoupper($who);
    $t->check(
        "$who: each hook fires once",
        ["{$upper}_BASICTASKS_DATA", "{$upper}_ADVANCEDTASKS_DATA"] === array_column($fired[$who], 0)
    );
    $t->check(
        "$who: a hook gets the links it always got, with the plain description",
        [$old($who, 1, 'circle-arrow-down', 'Deploy') => 'Sends an image to the computer.'] + $second[$who]
            === ($fired[$who][0][1] ?? null)
    );
    $advanced = $fired[$who][1][1] ?? [];
    $t->check(
        "$who: Wake-Up is not in the data of the Advanced hook",
        2 === count($advanced) && false === strpos(implode('', array_keys($advanced)), 'Wake-Up')
    );

    $about = '<p>First <b>one</b>.</p><p>See <a href="https://fog.example">R&amp;D</a>.</p>';
    $page->hooks->on = [
        "{$upper}_BASICTASKS_DATA" => static function (array &$data) use ($about) {
            $data['<a href="?node=x&sub=y" class="taskitem"><i class="fas fa-gift fa-2x"></i><br/>Gift</a>'] = $about;
            $data['<a href="?node=x&sub=z" class="taskitem">Short</a>'] = 'See <a href="https://fog.example">this</a>.';
            $data['<a href="?node=x&sub=w" class="taskitem">Plain</a>'] = 'Only text.';
            $data[array_keys($data)[0]] = '<em>Changed</em>.';
        },
        "{$upper}_ADVANCEDTASKS_DATA" => static function (array &$data) {
            $data = [];
        }
    ];
    $changed = $page->tab($who);
    $row = $rows($changed, $who);
    $t->check(
        "$who: the rows of a hook follow the core rows of their category",
        ['Gift', 'Short', 'Plain'] === array_slice(array_keys($row), 2, 3)
        && 'basic' === $get($row, 'Gift', 'category')
    );
    $t->check(
        "$who: the first sentence of a hook is text, and the whole one keeps its HTML",
        'First one.' === $get($row, 'Gift', 'shown')
        && $about === $get($row, 'Gift', 'whole')
        && 'First one. See R&D.' === html_entity_decode($get($row, 'Gift', 'search'), ENT_QUOTES)
    );
    $t->check(
        "$who: a link in a short description is not lost, and plain text has no button",
        'See this.' === $get($row, 'Short', 'shown')
        && 'See <a href="https://fog.example">this</a>.' === $get($row, 'Short', 'whole')
        && 'Only text.' === $get($row, 'Plain', 'shown')
        && null === $get($row, 'Plain', 'whole')
    );
    $t->check(
        "$who: a description that a hook changed is the hook's",
        'Changed.' === $get($row, 'Deploy', 'shown')
        && '<em>Changed</em>.' === $get($row, 'Deploy', 'whole')
    );
    $t->check(
        "$who: a category that a hook emptied has no option",
        ['all' => 'All', 'basic' => 'Basic', 'power' => 'Power'] === $options($changed, $who)
    );
}

// ---------------------------------------------------------- a limited role
$page = new TaskTablePage();
$page->permit(['host.task', 'group.task', 'tasktype.1']);
$tab = $page->tab('host');
$t->check(
    'a role that may start only Deploy: the host tab',
    ['Deploy' => 'basic', 'Shut Down' => 'power', 'Restart' => 'power'] === $categories($rows($tab, 'host'))
    && ['all' => 'All', 'basic' => 'Basic', 'power' => 'Power'] === $options($tab, 'host')
);
$tab = $page->tab('group');
$t->check(
    'a role that may start only Deploy: the group tab',
    ['Deploy' => 'basic'] === $categories($rows($tab, 'group'))
    && ['all' => 'All', 'basic' => 'Basic'] === $options($tab, 'group')
);
$page->permit(['group.task']);
$tab = $page->tab('group');
$t->check(
    'a role that may start none: an empty table, with All',
    [] === $rows($tab, 'group')
    && false !== strpos($tab, 'id="group-tasks-table"')
    && ['all' => 'All'] === $options($tab, 'group')
);

// ------------------------------------------------- the "Queue Task" dialogs
$page = new TaskTablePage();
$panes = static function (string $html) use ($parse): array {
    $x = $parse($html);
    $out = [];
    foreach (['Basic', 'Power', 'Advanced'] as $pane) {
        foreach ($x->query("//div[@id='queueTaskAccordion$pane']//tr/th[1]/a") as $a) {
            $out[$pane][] = $a->textContent;
        }
    }
    return $out;
};
$t->check(
    'the dialog of the host list has its three panes',
    [
        'Basic' => ['Deploy', 'Capture', 'Multi-Cast'],
        'Power' => ['Shut Down', 'Restart', 'Wake-Up'],
        'Advanced' => ['Memtest', '<b>x</b>']
    ] === $panes($page->dialog('host'))
);
$page->hooks->takeFired();
$t->check(
    'the dialog of the group list has no Power pane, and Wake-Up under Advanced',
    [
        'Basic' => ['Deploy', 'Multi-Cast'],
        'Advanced' => ['Memtest', 'Wake-Up', '<b>x</b>']
    ] === $panes($page->dialog('group'))
);
$dialogFired = $page->hooks->takeFired();
$t->check(
    'and the Advanced hook of the group list gets Wake-Up',
    ['GROUP_BASICTASKS_DATA', 'GROUP_ADVANCEDTASKS_DATA'] === array_column($dialogFired, 0)
    && 3 === count($dialogFired[1][1])
);

$t->finish();
