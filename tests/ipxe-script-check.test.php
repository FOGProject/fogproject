<?php
/**
 * The label and goto check for an iPXE menu item script (#2254).
 *
 * IpxeScriptCheck::check() reads text and nothing else, so this loads the
 * real class by itself and calls it. No server, no database.
 *
 * Two halves:
 *
 *  - The rules, one scenario each: a duplicate label is an error that names
 *    both lines, a goto with no label is a warning, a runtime target and a
 *    known label are quiet, a forward reference is quiet, comments and blank
 *    lines are skipped, and line numbers count the blank lines.
 *  - The seed data. Every pxeParams value that schema.php ships as a static
 *    string goes through check() with the labels the boot menu builder
 *    defines. A seed that fails would block the first save of a stock item.
 *    schema.php cannot be required standalone (it runs inside a loader
 *    method), so its string literals are read with the PHP tokenizer and
 *    evaluated one by one. A value schema.php builds in code (the loops in
 *    the later steps) is not covered here.
 *
 * Usage: php tests/ipxe-script-check.test.php [path/to/IpxeScriptCheck.php]
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
$classFile = $argv[1] ?? $root . '/packages/web/src/Boot/IpxeScriptCheck.php';
require_once $classFile;

use FOG\Boot\IpxeScriptCheck;

$t = new FogChecks();

/**
 * Collects the line numbers of a result's entries.
 *
 * @param array $entries errors or warnings from check()
 *
 * @return int[]
 */
$lines = function (array $entries) {
    return array_column($entries, 'line');
};

// The labels the boot menu builder defines around an item.
$builder = IpxeScriptCheck::BUILDER_LABELS;

// A duplicate label: an error on the second line, naming both.
$r = IpxeScriptCheck::check(":one\necho hi\n:one\necho again");
$t->check(
    'duplicate label is one error',
    count($r['errors']) === 1 && count($r['warnings']) === 0
);
$t->check(
    'duplicate label error is on the second definition',
    $lines($r['errors']) === [3]
);
$t->check(
    'duplicate label message names both lines',
    ($r['errors'][0]['message'] ?? '')
        === 'Line 3: label :one is already defined on line 1.'
);
// The editor marks the first definition too, so the error carries its line.
$t->check(
    'duplicate label error carries the first definition line',
    ($r['errors'][0]['first'] ?? null) === 1
);

// A label's text ends at the first whitespace.
$r = IpxeScriptCheck::check(":one first\n:one second");
$t->check(
    'label text after the first space is not part of the label',
    $lines($r['errors']) === [2]
);

// A goto with no label: a warning, not an error.
$r = IpxeScriptCheck::check("echo hi\ngoto nowhere");
$t->check(
    'missing goto target is a warning, not an error',
    count($r['errors']) === 0 && $lines($r['warnings']) === [2]
);
$t->check(
    'missing goto warning message',
    ($r['warnings'][0]['message'] ?? '')
        === 'Line 2: goto nowhere has no matching label in this item. '
        . 'It works only if the boot menu defines nowhere.'
);

// A runtime target is not checked.
$r = IpxeScriptCheck::check('goto ${pinchoice}');
$t->check(
    'goto ${pinchoice} gives nothing',
    $r === ['errors' => [], 'warnings' => []]
);

// A goto after || with a known label.
$r = IpxeScriptCheck::check(
    'isset ${net1/mac} && param x y || goto bootme',
    $builder
);
$t->check(
    'goto after || to a known label gives nothing',
    $r === ['errors' => [], 'warnings' => []]
);

// The same line without the known label is a warning.
$r = IpxeScriptCheck::check('isset ${net1/mac} && param x y || goto bootme');
$t->check(
    'goto after || to an unknown label is a warning',
    $lines($r['warnings']) === [1]
);

// A label used before it is defined.
$r = IpxeScriptCheck::check("goto later\necho skipped\n:later\necho here");
$t->check(
    'a label referenced before its definition gives nothing',
    $r === ['errors' => [], 'warnings' => []]
);

// Comments and blank lines are ignored.
$r = IpxeScriptCheck::check("# goto nowhere\n\n   \n# :dup\n# :dup");
$t->check(
    'comments and blank lines are ignored',
    $r === ['errors' => [], 'warnings' => []]
);

// Line numbers count the blank and comment lines, and a CRLF script.
$r = IpxeScriptCheck::check("\n\n# note\r\n:a\r\n\r\ngoto missing\r\n");
$t->check(
    'line numbers count blank lines and CRLF endings',
    $lines($r['warnings']) === [6]
);

// A word that merely contains goto is not a goto.
$r = IpxeScriptCheck::check('echo gotox nowhere');
$t->check(
    'only the exact word goto is a goto',
    $r === ['errors' => [], 'warnings' => []]
);

// The one name-to-label rule the menu builder and the check share.
$t->check(
    'menuLabel turns each whitespace run into one underscore',
    IpxeScriptCheck::menuLabel("My  Menu\tItem") === 'My_Menu_Item'
);
$t->check(
    'menuLabel leaves a name with no whitespace alone',
    IpxeScriptCheck::menuLabel('fog.local') === 'fog.local'
);
$t->check(
    'a goto to a label made by menuLabel is known',
    IpxeScriptCheck::check(
        'goto My_Menu_Item',
        [IpxeScriptCheck::menuLabel('My  Menu Item')]
    ) === ['errors' => [], 'warnings' => []]
);

// The seed data. Read every static pxeParams value out of schema.php.
$schemaFile = $root . '/packages/web/commons/schema.php';
$tokens = token_get_all((string)file_get_contents($schemaFile));
$strings = [];
$current = null;
foreach ($tokens as $token) {
    if (is_array($token)) {
        if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
            // The literal is repo source, evaluated to apply its escapes.
            $value = eval('return ' . $token[1] . ';');
            $current = ($current ?? '') . $value;
            continue;
        }
        if ($token[0] === T_WHITESPACE || $token[0] === T_COMMENT) {
            continue;
        }
    } elseif ($token === '.' && $current !== null) {
        continue;
    }
    if ($current !== null) {
        $strings[] = $current;
        $current = null;
    }
}
$seeds = [];
$names = [];
foreach ($strings as $s) {
    if (preg_match(
        "/^UPDATE `pxeMenu` SET `pxeParams`='(.*)' WHERE `pxeName`='([^']+)'/s",
        $s,
        $m
    )) {
        $seeds[$m[2] . '#' . count($seeds)] = $m[1];
    }
    if (strpos($s, 'INSERT IGNORE INTO `pxeMenu`') === 0) {
        preg_match_all("/\(\d+, '([^']+)'/", $s, $n);
        $names = array_merge($names, $n[1]);
    }
}
$known = array_merge($builder, $names);
$t->check('found the seeded pxeParams values in schema.php', count($seeds) > 0);
$t->check('found the seeded menu names in schema.php', count($names) > 0);
foreach ($seeds as $label => $params) {
    $r = IpxeScriptCheck::check($params, $known);
    $t->check(
        "seed $label has no errors",
        count($r['errors']) === 0
    );
}

// Submenus (#2254): a menu screen holds only the items with the same parent,
// so only those labels are known. fog.local sits on the top menu; tools is a
// submenu (id 7) holding memtest and wipe disk.
$items = [
    ['name' => 'fog.local', 'parent' => null],
    ['name' => 'tools', 'parent' => null],
    ['name' => 'memtest', 'parent' => 7],
    ['name' => 'wipe disk', 'parent' => 7],
];
$top = IpxeScriptCheck::labelsOnScreen($items, 0);
$inTools = IpxeScriptCheck::labelsOnScreen($items, 7);
$t->check('the top menu knows its own items and not a submenu\'s',
    in_array('fog.local', $top, true) && !in_array('memtest', $top, true));
$t->check('a submenu knows its own items, named as labels',
    in_array('memtest', $inTools, true) && in_array('wipe_disk', $inTools, true));
$t->check('a submenu does not know the top menu\'s items',
    !in_array('fog.local', $inTools, true));
$t->check('every screen knows the builder\'s own labels',
    [] === array_diff(IpxeScriptCheck::BUILDER_LABELS, $inTools)
    && [] === array_diff(IpxeScriptCheck::BUILDER_LABELS, $top));
$t->check('only a submenu knows fog.back: the top menu has no Back',
    in_array('fog.back', $inTools, true) && !in_array('fog.back', $top, true));
$r = IpxeScriptCheck::check('goto fog.back', $top);
$t->check('a goto fog.back on the top menu warns',
    1 === count($r['warnings']));
$r = IpxeScriptCheck::check('goto fog.local', $inTools);
$t->check('a goto from a submenu to a top-menu item warns',
    1 === count($r['warnings']));
$r = IpxeScriptCheck::check('goto memtest', $inTools);
$t->check('a goto to an item on the same submenu does not warn',
    0 === count($r['warnings']));

// One screen is one script: a label another item there defines is known to a
// goto, and defining it again collides. A clone of an item with a label is
// the common case. The item being saved skips its own stored params.
$withLabels = [
    ['id' => 1, 'name' => 'memtest', 'parent' => 7,
        'params' => ":retry\necho again\ngoto retry"],
    ['id' => 2, 'name' => 'memtest_copy', 'parent' => 7,
        'params' => ":retry\necho again\ngoto retry"],
    ['id' => 3, 'name' => 'fog.local', 'parent' => null,
        'params' => ":topretry"],
];
$copyScreen = IpxeScriptCheck::labelsOnScreen($withLabels, 7, 2);
$r = IpxeScriptCheck::check(":retry\necho again\ngoto retry", $copyScreen);
$t->check('a label another item on the screen defines warns, on its line',
    $lines($r['warnings']) === [1] && 0 === count($r['errors']));
$t->check('a goto to a label another item on the screen defines is known',
    0 === count(IpxeScriptCheck::check('goto retry', $copyScreen)['warnings']));
$t->check('the item being saved does not collide with its own stored params',
    !in_array('retry',
        IpxeScriptCheck::labelsOnScreen([$withLabels[0]], 7, 1), true));
$t->check('a label on another screen does not count',
    !in_array('topretry', $copyScreen, true));
$r = IpxeScriptCheck::check(":MENU\necho x", $builder);
$t->check('a label the boot menu writes, defined again, warns',
    $lines($r['warnings']) === [1]);

// changeWarnings() (#2254): the menu as it will be after a save. The changed
// item gets all its warnings; any other item gets only the new ones.
$menu = [
    ['id' => 1, 'name' => 'tools', 'parent' => null, 'submenu' => 1,
        'params' => ':neveremitted'],
    ['id' => 2, 'name' => 'memtest', 'parent' => null, 'params' => 'echo m'],
    ['id' => 3, 'name' => 'chooser', 'parent' => null,
        'params' => "goto memtest\ngoto oldbroken"],
];
$moved = $menu;
$moved[1]['parent'] = 1;
$w = IpxeScriptCheck::changeWarnings($menu, $moved, 2);
$t->check('a move that breaks another item\'s goto warns, named by that item',
    1 === count($w) && 0 === strpos($w[0], 'Item chooser: ')
    && false !== strpos($w[0], 'goto memtest'));
$t->check('a warning the other item already had is not repeated',
    false === strpos(implode(' ', $w), 'oldbroken'));
$renamed = $menu;
$renamed[1]['name'] = 'memtest86';
$w = IpxeScriptCheck::changeWarnings($menu, $renamed, 2);
$t->check('a rename that breaks another item\'s goto warns',
    1 === count($w) && false !== strpos($w[0], 'goto memtest '));
$own = $menu;
$own[] = ['id' => 0, 'name' => 'new', 'parent' => null,
    'params' => 'goto nowhere'];
$w = IpxeScriptCheck::changeWarnings($menu, $own, 0);
$t->check('a new item gets its own warnings, not named',
    1 === count($w) && 0 === strpos($w[0], 'Line 1: goto nowhere'));
$collide = $menu;
$collide[] = ['id' => 4, 'name' => 'other', 'parent' => null,
    'params' => ":shared\necho a"];
$collide2 = $collide;
$collide2[] = ['id' => 0, 'name' => 'newer', 'parent' => null,
    'params' => ":shared\necho b"];
$w = IpxeScriptCheck::changeWarnings($collide, $collide2, 0);
$t->check('a new label collision is reported once, by the changed item',
    1 === count($w) && 0 === strpos($w[0], 'Line 1: label :shared'));
// Several changed items at once, as a tree save moves them: each one gets
// all its own warnings, its label collision included.
$both = $collide;
$both[] = ['id' => 5, 'name' => 'mover', 'parent' => null,
    'params' => ":shared\ngoto lost"];
$both[] = ['id' => 6, 'name' => 'second', 'parent' => null,
    'params' => ":shared"];
// A label collision is reported only for an item on the list, so the
// second item's warning shows the list form works past its first id.
$w = IpxeScriptCheck::changeWarnings($collide, $both, [5, 6]);
$t->check('a list of changed items each get their own warnings, named',
    3 === count($w) && 0 === strpos($w[0], 'Item mover: Line 1: label :shared')
    && 0 === strpos($w[1], 'Item mover: Line 2: goto lost')
    && 0 === strpos($w[2], 'Item second: Line 1: label :shared'));
$t->check('a submenu\'s params are never emitted, so define no label',
    !in_array('neveremitted', IpxeScriptCheck::labelsOnScreen($menu, 0), true));
$t->check('a built-in item\'s inner label is reserved, not known',
    in_array('fog.memtest.efi', IpxeScriptCheck::reservedLabels(), true)
    && !in_array('fog.memtest.efi', IpxeScriptCheck::labelsOnScreen([], 1), true));

// A password check left in the script (#2260). The forum example: login,
// then iseq ${password} against a literal.
$legacy = "login && goto validate || goto return\n"
    . ":validate\n"
    . "iseq \${password} s3cret && goto MENU1 || goto return";
$r = IpxeScriptCheck::legacyPassword($legacy);
$t->check(
    'login and iseq ${password} are each found, on their own lines',
    $lines($r) === [1, 3]
);
$t->check(
    'a legacy password finding is a password warning',
    [] !== $r && ['password'] === array_values(array_unique(array_column($r, 'kind')))
);
$t->check(
    'no message carries the compared value',
    [] !== $r && false === strpos(implode(' ', array_column($r, 'message')), 's3cret')
);
$t->check(
    'a typed ${password:string} and a command after || are found',
    $lines(IpxeScriptCheck::legacyPassword(
        "echo x || iseq \${password:string} abc && goto ok"
    )) === [1]
);
$t->check(
    'login as an argument, iseq on another variable, a comment: none found',
    [] === IpxeScriptCheck::legacyPassword(
        "echo login\niseq \${username} admin && goto ok\n# login\n# iseq \${password} x"
    )
);

// A chain back to FOG over plain HTTP (#2445). The reporter's exact line.
$r = IpxeScriptCheck::check(
    "echo back\nchain http://\${fog-ip}/\${fog-webroot}/service/ipxe/boot.php?mac=\${net0/mac} ||"
);
$t->check(
    'the reporter\'s http chain is one http warning on its line',
    count($r['errors']) === 0 && $lines($r['warnings']) === [2]
    && ($r['warnings'][0]['kind'] ?? '') === 'http'
    && strpos($r['warnings'][0]['message'], 'Line 2: This command returns to FOG over plain HTTP.') === 0
);
// Each fix is copyable in the editor (#2445, follow-up): the whole line FOG
// writes, and an address that keeps the line's own query and handler.
$t->check(
    'the reporter\'s line suggests the full return command, then the address alone',
    ($r['warnings'][0]['fixes'] ?? null) === [
        ['kind' => 'line', 'text' => 'chain -ar ${boot-url}/service/ipxe/boot.php'],
        ['kind' => 'address', 'text' => '${boot-url}/service/ipxe/boot.php?mac=${net0/mac}'],
    ]
    && strpos($r['warnings'][0]['message'], 'chain -ar ${boot-url}/service/ipxe/boot.php') !== false
    && strpos($r['warnings'][0]['message'], '${boot-url}/service/ipxe/boot.php?mac=${net0/mac}') !== false
    && $r['warnings'][0]['brief'] === 'Line 2: This command returns to FOG over plain HTTP. On an HTTPS boot it moves the menu to HTTP, and password-protected items are then refused.'
);
$t->check(
    'the suggested return command passes the check itself',
    IpxeScriptCheck::check(IpxeScriptCheck::RETURN_COMMAND) === ['errors' => [], 'warnings' => []]
);
$r = IpxeScriptCheck::check('imgfetch http://10.0.0.1/fog/service/ipxe/bg.png');
$t->check(
    'a file that is not boot.php suggests only its address',
    ($r['warnings'][0]['fixes'] ?? null) === [
        ['kind' => 'address', 'text' => '${boot-url}/service/ipxe/bg.png'],
    ]
    && strpos($r['warnings'][0]['message'], 'chain -ar') === false
);
$r = IpxeScriptCheck::check('chain http://10.0.0.1/fog/service/ipxe/boot.phpx');
$t->check(
    'boot.phpx is not boot.php: no return command',
    array_column($r['warnings'][0]['fixes'] ?? [], 'kind') === ['address']
);
$r = IpxeScriptCheck::check('chain "http://10.0.0.1/fog/service/ipxe/boot.php"');
$t->check(
    'a quoted url keeps its quotes in the address fix',
    ($r['warnings'][0]['fixes'][1]['text'] ?? '') === '"${boot-url}/service/ipxe/boot.php"'
);
$none = ['errors' => [], 'warnings' => []];
$t->check(
    'chain -ar ${boot-url}/service/ipxe/boot.php gives nothing',
    IpxeScriptCheck::check('chain -ar ${boot-url}/service/ipxe/boot.php') === $none
);
$t->check(
    'an https chain to FOG gives nothing',
    IpxeScriptCheck::check('chain https://${fog-ip}/fog/service/ipxe/boot.php') === $none
);
$t->check(
    'an http chain outside /service/ipxe/ gives nothing',
    IpxeScriptCheck::check('chain http://example.com/isos/ubuntu.iso') === $none
);
$r = IpxeScriptCheck::check('isset ${x} || chain http://10.0.0.1/fog/service/ipxe/boot.php');
$t->check(
    'an http chain after || warns',
    $lines($r['warnings']) === [1] && $r['warnings'][0]['kind'] === 'http'
);
$r = IpxeScriptCheck::check('isset ${x} && imgexec -n a http://10.0.0.1/fog/service/ipxe/a.ipxe');
$t->check('imgexec after && warns', $lines($r['warnings']) === [1]);
$r = IpxeScriptCheck::check('imgfetch http://10.0.0.1/fog/service/ipxe/bg.png');
$t->check('imgfetch warns', $lines($r['warnings']) === [1]);
$r = IpxeScriptCheck::check('kernel http://10.0.0.1/fog/service/ipxe/bzImage');
$t->check('kernel warns', $lines($r['warnings']) === [1]);
$r = IpxeScriptCheck::check('chain "http://10.0.0.1/fog/service/ipxe/boot.php"');
$t->check('a quoted url warns', $lines($r['warnings']) === [1]);
$t->check(
    'a commented http chain gives nothing',
    IpxeScriptCheck::check('# chain http://10.0.0.1/fog/service/ipxe/boot.php') === $none
);
$r = IpxeScriptCheck::check('chain HTTP://10.0.0.1/fog/service/ipxe/boot.php');
$t->check('the scheme is case-insensitive', $lines($r['warnings']) === [1]);
$t->check(
    'an uppercase command is not an iPXE command: nothing',
    IpxeScriptCheck::check('CHAIN http://10.0.0.1/fog/service/ipxe/boot.php') === $none
);
$t->check(
    'the url as an echo argument gives nothing',
    IpxeScriptCheck::check('echo chain http://10.0.0.1/fog/service/ipxe/boot.php') === $none
);

$t->finish();
