<?php
/**
 * An association tab repaints its info-card count after an add or a remove
 * (#2213 Part 1).
 *
 * The info card at the top of an edit page shows counts such as a group's
 * "Members". They were drawn once by the server, so the number went stale
 * until reload. Now:
 *
 * - getItemsList() merges an $extra array into the JSON it echoes.
 * - assocItemsList() sends recordsAssociated through that array.
 * - A note declared ['assoc' => '<slug>'] carries data-note-assoc="<slug>".
 * - registerAssociationTab() writes the number into that note on xhr.dt.
 * - Each wired page computes the note and the recordsAssociated with the SAME
 *   expression, so the card and the tab cannot disagree.
 * - The group's one-click Deploy / Multi-Cast confirmation shows the live
 *   count too (section 5): renderQuickTaskActions() takes a $live array,
 *   builds the target from the translated format, and emits data-count-*
 *   attributes. The click handler rebuilds the target from them, count
 *   before name, and writes it with .text().
 *
 * Usage: php tests/assoc-live-count.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$web = $root . '/packages/web';
$fails = [];

/**
 * Read a file, or stop.
 *
 * @param string $path absolute path
 *
 * @return string
 */
function alcRead($path)
{
    $src = file_get_contents($path);
    if (false === $src) {
        echo "FAIL: cannot read $path\n";
        exit(1);
    }
    return $src;
}

/**
 * The text of one method, from its signature to the next method's docblock.
 *
 * @param string $src  file contents
 * @param string $name method name
 *
 * @return string
 */
function alcMethod($src, $name)
{
    $start = strpos($src, 'function ' . $name . '(');
    if (false === $start) {
        return '';
    }
    $end = strpos($src, "\n    /**", $start);
    return false === $end ? substr($src, $start) : substr($src, $start, $end - $start);
}

// 1. getItemsList() merges $extra into the echoed JSON.
$ctl = alcRead($web . '/src/Base/FOGController.php');
$gil = alcMethod($ctl, 'getItemsList');
if (!preg_match('#array \$extra = \[\],\s*bool \$hostAssets = false\s*\)#', $gil)) {
    $fails[] = 'getItemsList() does not preserve the optional array $extra parameter before the asset flag';
}
if (!preg_match('#echo json_encode\(\s*FOGManagerController::complex\(.*?\)\s*\+ \$extra\s*\)#s', $gil)) {
    $fails[] = 'getItemsList() does not merge $extra into the echoed JSON';
}

// 2. assocItemsList() sends recordsAssociated; noteSourceAttrs() emits the attr.
$render = alcRead($web . '/src/Base/FOGPageRender.php');
$ail = alcMethod($render, 'assocItemsList');
if (!preg_match("#\\\$extra\\['recordsAssociated'\\] = \\(int\\)\\\$assocCount#", $ail)) {
    $fails[] = 'assocItemsList() does not set recordsAssociated from $assocCount';
}
if (!preg_match('#\$extra,\s*\x27host\x27 === \$itemType\s*\)\s*;#', $ail)) {
    $fails[] = 'assocItemsList() does not hand $extra to getItemsList()';
}
$nsa = alcMethod($render, 'noteSourceAttrs');
if (!preg_match("#' data-note-assoc=\"' \\. \\\\Initiator::e\\(\\\$source\\['assoc'\\]\\)#", $nsa)) {
    $fails[] = 'noteSourceAttrs() does not emit data-note-assoc from the assoc key';
}
if (!preg_match("#\\\$source\\['assoc'\\] \\?\\? ''\\) && !\\(\\\$source\\['sel'\\] \\?\\? ''#", $nsa)) {
    $fails[] = "noteSourceAttrs() does not accept 'assoc' without 'sel'";
}
if (!preg_match('#data-note-src="#', $nsa)) {
    $fails[] = 'noteSourceAttrs() lost data-note-src';
}
$ac = alcMethod($render, 'assocCount');
if (!preg_match("#count\\(\\(array\\)\\\$this->obj->get\\(\\\$field\\)\\)#", $ac)) {
    $fails[] = 'assocCount() is not count((array)$this->obj->get($field))';
}

// 3. The JS handler: namespaced, number only, via .text().
$js = alcRead($web . '/management/js/fog/fog.common.js');
$start = strpos($js, '$.registerAssociationTab = function(opts) {');
$end = false === $start ? false : strpos($js, "\n};\n", $start);
if (false === $start || false === $end) {
    echo "FAIL: \$.registerAssociationTab not found\n";
    exit(1);
}
$fn = substr($js, $start, $end - $start);
if (!preg_match("#table\\.off\\('xhr\\.dt\\.fogassoccount'\\)\\.on\\('xhr\\.dt\\.fogassoccount'#", $fn)) {
    $fails[] = 'the xhr.dt handler is not namespaced and cleared before binding';
}
if (!preg_match("#typeof json\\.recordsAssociated !== 'number'#", $fn)) {
    $fails[] = 'the handler does not require recordsAssociated to be a number';
}
if (!preg_match(
    "#\\\$\\('\\#edit-info-card \\[data-note-assoc=\"' \\+ slug \\+ '\"\\]'\\)\\s*\\.text\\(String\\(json\\.recordsAssociated\\)\\)#",
    $fn
)) {
    $fails[] = 'the handler does not write the number with .text() into the slug\'s note';
}

// 4. Each wired page: the note entry, and the same expression on both sides.
// [class, label => slug, [method => note expression(s)],
//  [list method => count expression]]
$pages = [
    [
        'GroupManagement',
        ['_(\'Members\')' => 'group-host'],
        ['edit' => '$hostCount = (int)$this->obj->getHostCount();'],
        ['getHostsList' => '(int)$this->obj->getHostCount()'],
    ],
    [
        'SiteManagement',
        [
            '_(\'Hosts\')' => 'site-host',
            '_(\'Users\')' => 'site-user',
            '_(\'Groups\')' => 'site-group',
        ],
        [
            'edit' => [
                "_('Hosts') => (string)\$this->assocCount('hosts')",
                "_('Users') => (string)\$this->assocCount('users')",
                "_('Groups') => (string)\$this->assocCount('groups')",
            ],
        ],
        [
            'getHostsList' => "\$this->assocCount('hosts')",
            'getUsersList' => "\$this->assocCount('users')",
            'getGroupsList' => "\$this->assocCount('groups')",
        ],
    ],
    [
        'UserGroupManagement',
        [
            '_(\'Members\')' => 'usergroup-member',
            '_(\'Roles\')' => 'usergroup-role',
        ],
        [
            'edit' => [
                "_('Members') => (string)\$this->assocCount('users')",
                "_('Roles') => (string)\$this->assocCount('roles')",
            ],
        ],
        [
            'getUsersList' => "\$this->assocCount('users')",
            'getRolesList' => "\$this->assocCount('roles')",
        ],
    ],
];
foreach ($pages as $page) {
    list($class, $notes, $noteExpr, $listExpr) = $page;
    $src = alcRead($web . '/src/Pages/' . $class . '.php');
    foreach ($notes as $label => $slug) {
        $needle = $label . " => ['assoc' => '" . $slug . "']";
        if (false === strpos($src, $needle)) {
            $fails[] = "$class: noteSources lacks $needle";
        }
    }
    foreach ($noteExpr as $method => $exprs) {
        foreach ((array)$exprs as $expr) {
            if (false === strpos(alcMethod($src, $method), $expr)) {
                $fails[] = "$class::$method does not build its note with $expr";
            }
        }
    }
    foreach ($listExpr as $method => $expr) {
        $body = alcMethod($src, $method);
        if (false === strpos($body, 'assocItemsList(')
            || false === strpos($body, $expr)
        ) {
            $fails[] = "$class::$method does not pass $expr to assocItemsList()";
        }
    }
}

// 5. The quick-task confirmation follows the live count. The server sends the
// translated format, the name and the count; the click handler rebuilds the
// target part with the card's count.
if (false !== strpos($render, '_quickTaskCountToken')) {
    $fails[] = 'the count sentinel is back in FOGPageRender';
}
$rqa = alcMethod($render, 'renderQuickTaskActions');
if (!preg_match(
    '#data-count-note=.*?data-count=.*?data-count-format=.*?data-count-name=.*?data-count-target=#s',
    $rqa
)) {
    $fails[] = 'renderQuickTaskActions() does not emit the count attributes';
}
$group = alcRead($web . '/src/Pages/GroupManagement.php');
if (!preg_match(
    // The array lives in _quickTaskLive(), which the info card and the
    // Overview tab both call.
    "#function _quickTaskLive\\(.*?'note' => 'group-host',"
    . "\\s*'count' => \\(int\\)\\\$hostCount,"
    . "\\s*'format' => _\\('all %1\\\$d hosts in group \"%2\\\$s\"'\\),"
    . "\\s*'name' => \\\$this->obj->get\\('name'\\)#s",
    $group
)) {
    $fails[] = 'the group confirmation does not pass note, count, format and name as $live';
}
if (!preg_match('#\$target,\s*array \$live = \[\]\s*\)#', $render)) {
    $fails[] = 'renderQuickTaskActions() has no trailing array $live parameter';
}
if (!preg_match(
    "#\\\$target = sprintf\\(\\s*\\\$live\\['format'\\],\\s*\\(int\\)\\\$live\\['count'\\],\\s*\\\$live\\['name'\\]\\s*\\);#",
    $rqa
)) {
    $fails[] = 'renderQuickTaskActions() does not build the live target from the format';
}
if (!preg_match(
    "#\\\$\\('\\#edit-info-card \\[data-note-assoc=\"'\\s*\\+ countNote \\+ '\"\\]'\\)\\.text\\(\\), 10\\)#",
    $js
) || !preg_match("#\\\$\\('\\#quicktask-confirm-text'\\)\\.text\\(confirmText\\)#", $js)
) {
    $fails[] = 'the quick-task click does not read the live count into .text()';
}
// Count first, name second: a name holding a placeholder is never rewritten.
if (!preg_match(
    "#split\\('%1\\\$d'\\)\\.join\\(String\\(live\\)\\);\\s*rebuilt = rebuilt\\.split\\('%2\\\$s'\\)#",
    $js
)) {
    $fails[] = 'the confirmation does not substitute the count before the name';
}

if ($fails) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    exit(1);
}
echo "PASS: association tabs repaint their info-card count\n";
exit(0);
