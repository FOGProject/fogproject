<?php
/**
 * The Hardware Model page grids follow the shared grid pattern (#3203, the
 * grid consistency plan A6 to A8), against a real scratch database.
 *
 * WHAT THIS PINS, through the real page class:
 *
 *  - Rules tab: no Remove column. Remove selected (btn-danger float-start)
 *    and Add rule (btn-primary float-end) sit after the table. The Add form
 *    is a modal, not a card under the grid. deleterule removes the rows of
 *    the model of the URL only: a rule id of another model is refused (404)
 *    and kept, and a batch removes every owned row. editrule (#3827) changes
 *    one rule of the model of the URL, with the refusals of addrule. The
 *    apply button and the box in the dialog need canApply().
 *  - General tab (#4208): the firmware minimums are a card of their own below
 *    the form, with the grid and its buttons. The fields are in a dialog, after
 *    both forms, and none is a field of the model.
 *  - Bundles tab: the same. A caller who may not change a grant sees no
 *    buttons and no modals, and the sub still refuses it (403).
 *  - Model list: rows are selectable. Delete selected sits after the table,
 *    on the left, with Apply rules now next to it.
 *  - Hosts With No Model: no button column. Create rule from selected sits
 *    after the table on the right, and Apply rules now on the left.
 *
 * The world: models 1 and 2. Model 1 has rules 11, 12, 13 and grants 21, 22.
 * Model 2 has rule 14 and grant 23.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-tabs-page-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model tabs page db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
$pdo = efdBoot('hwmtabs');
$t = new FogChecks();

/**
 * The real page, stubbed as EfdPageStub says.
 */
class HmtPage extends \FOG\Pages\HardwareModelManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T1'), (2, 'T2')");
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) VALUES '
    . "(11, 1, 1, 'sysversion', 'exact', 'A'), (12, 1, 1, 'sysversion', 'exact', 'B'), "
    . "(13, 1, 1, 'sysversion', 'exact', 'C'), (14, 2, 1, 'sysversion', 'exact', 'D')"
);
$pdo->exec("INSERT INTO `bundles` (`bID`, `bName`) VALUES (61, 'b61'), (62, 'b62'), (63, 'b63')");
$pdo->exec(
    'INSERT INTO `hardwareModelBundleAssoc` (`hmbaID`, `hmbaModelID`, `hmbaBundleID`) VALUES '
    . '(21, 1, 61), (22, 1, 62), (23, 2, 63)'
);
$full = ['bundle.view', 'bundle.edit', 'hardwaremodel.view', 'hardwaremodel.create', 'hardwaremodel.edit', 'hardwaremodel.delete', 'host.view', 'host.edit'];

/**
 * Runs a page method for the model of the URL and returns what it sent, or
 * the markup it echoed.
 *
 * @param string $method the page method
 * @param int    $id     the model of the URL
 * @param array  $post   the POST fields
 * @param array  $perms  the caller's permissions
 * @param string $sub    the sub the request names
 *
 * @return array [int status, array body, string markup]
 */
$run = static function ($method, $id, array $post = [], ?array $perms = null, $sub = 'edit') {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'hmt-token';
    efdRequest('hardwaremodel', '', $post + ['_csrf' => 'hmt-token']);
    $GLOBALS['filter_input_array_fixture']['remitems'] = $post['remitems'] ?? null;
    $GLOBALS['sub'] = $sub;
    // A list page has no model in its URL. An id that names no row ends the
    // request in the constructor.
    if (null === $id) {
        unset($GLOBALS['id']);
    } else {
        $GLOBALS['id'] = $id;
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms ?? ['*']]);
    $page = new HmtPage();
    ob_start();
    try {
        $page->$method();
    } catch (EfdSent $sent) {
        ob_end_clean();

        return [$sent->status, $sent->body, ''];
    } catch (\Throwable $e) {
        ob_end_clean();
        fwrite(STDERR, $method . ': ' . $e . "\n");
        exit(1);
    }

    return [0, [], (string)ob_get_clean()];
};
$ids = static function ($table, $column) use ($pdo) {
    return array_map(
        'intval',
        $pdo->query("SELECT `$column` FROM `$table` ORDER BY `$column`")->fetchAll(\PDO::FETCH_COLUMN)
    );
};
// The header cells of the markup, and how many of them are empty.
$th = static function ($html) {
    return preg_match_all('/<th[\s>]/', $html);
};
$emptyTh = static function ($html) {
    return preg_match_all('/<th[^>]*>\s*<\/th>/', $html);
};
// $needle comes after the table's close in $html.
$after = static function ($html, $needle) {
    $end = strpos($html, '</table>');

    return false !== $end && false !== strpos($html, $needle, $end);
};
// $first comes before $second in $html.
$before = static function ($html, $first, $second) {
    $a = strpos($html, $first);
    $b = strpos($html, $second);

    return false !== $a && false !== $b && $a < $b;
};

// --- General tab: the network driver of iPXE (#4477) -----------------------------
$pdo->exec('UPDATE `hardwareModels` SET `hwmIpxeDriver` = 1 WHERE `hwmID` = 2');
foreach ([1 => 0, 2 => 1] as $id => $on) {
    list(, , $html) = $run('hardwaremodelGeneral', $id);
    preg_match('/<input[^>]* name="ipxeDriver"[^>]*>/', $html, $box);
    $t->check(
        "the General tab shows the box with the stored value $on, got " . json_encode($box),
        1 === count($box) && $on === preg_match('/\schecked\b/', $box[0])
    );
}
// --- General tab: the firmware minimums (#4208) ----------------------------------
$pdo->exec(
    'INSERT INTO `hardwareModelFirmwareMinimums` (`hfmModelID`, `hfmGuid`, `hfmVersion`, `hfmVersionFormat`) VALUES '
    . "(1, '12345678-1111-2222-aaaa-123456789abc', '1.2.3', 'triplet'), (2, '22222222-1111-2222-aaaa-123456789abc', '9.9', 'pair')"
);
list(, , $html) = $run('hardwaremodelGeneral', 1);
$start = strpos($html, 'id="hardwaremodel-minimums"');
$dialog = strpos($html, 'id="hardwaremodel-minimum-modal"');
$t->check(
    'minimums: the card is after the General form, and the dialogs are after the card',
    false !== $start && $before($html, '</form>', 'id="hardwaremodel-minimums"') && $start < $dialog
        && $before($html, 'id="hardwaremodel-minimum-modal"', 'id="hardwaremodel-minimum-delete-modal"')
);
$card = substr($html, (int)$start, (int)$dialog - (int)$start);
$t->check(
    'minimums: the card has the four columns and no field',
    4 === $th($card) && 0 === preg_match('/<(input|select|textarea|form)\b/', $card)
        && false !== strpos($card, 'id="hardwaremodel-minimums-table"')
);
$t->check(
    'minimums: each named field of the dialog opts out of the model',
    3 === preg_match_all('/<(?:input|select)[^>]* name="firmwareMinimum(?:Guid|Version|Format)"[^>]*data-fog-no-field/', $html)
        && 3 === preg_match_all('/name="firmwareMinimum/', $html)
);
list($status, $body) = $run('getMinimumList', 1, [], ['hardwaremodel.view'], 'getMinimumList');
$t->check(
    'minimums: the list has the rows of this model, got ' . json_encode($body),
    200 === $status && ['data' => [[
        'id' => '12345678-1111-2222-aaaa-123456789abc', 'device' => '',
        'guid' => '12345678-1111-2222-aaaa-123456789abc', 'version' => '1.2.3', 'versionFormat' => 'triplet'
    ]]] === json_decode((string)json_encode($body), true)
);

// --- Rules tab: markup -----------------------------------------------------------
list(, , $html) = $run('hardwaremodelRules', 1, [], $full);
$t->check('rules: the grid is drawn', false !== strpos($html, 'id="hardwaremodel-rules-table"'));
$t->check(
    'rules: no empty action column header, got ' . $emptyTh($html) . ' empty',
    0 === $emptyTh($html) && 3 === $th($html)
);
$t->check(
    'rules: Remove selected is btn-danger float-start after the rows',
    $after($html, 'id="hardwaremodel-rule-remove"')
        && 1 === preg_match('/<button[^>]*btn btn-danger float-start[^>]*id="hardwaremodel-rule-remove"|<button[^>]*id="hardwaremodel-rule-remove"[^>]*btn btn-danger float-start/', $html)
);
$t->check(
    'rules: Add rule is btn-primary float-end after the rows',
    $after($html, 'id="hardwaremodel-rule-add"')
        && 1 === preg_match('/<button[^>]*btn btn-primary float-end[^>]*id="hardwaremodel-rule-add"|<button[^>]*id="hardwaremodel-rule-add"[^>]*btn btn-primary float-end/', $html)
);
$t->check(
    'rules: the Add form is a modal with the rule fields and a Cancel and an Add rule button, not a card',
    false !== strpos($html, 'id="hardwaremodel-rule-modal"')
        && false !== strpos($html, 'id="hwm-rule-conditions"')
        && false !== strpos($html, 'id="hardwaremodel-rule-commit"')
        && false === strpos($html, 'id="hardwaremodel-rule-form"')
        && $before($html, 'id="hardwaremodel-rules-table"', 'id="hwm-rule-conditions"')
);
$t->check(
    'rules: Remove selected has its own confirm modal',
    false !== strpos($html, 'id="hardwaremodel-rule-delete-modal"')
        && false !== strpos($html, 'id="hardwaremodel-rule-delete-confirm"')
);

// --- Rules: any manufacturer (#3584) ---------------------------------------------
$placeholder = '<option value="" selected>';
$t->check(
    'rules: Any manufacturer is a choice of its own, and the placeholder stays the default',
    1 === preg_match('/<select[^>]*id="hwm-rule-manufacturer".*?<\/select>/s', $html, $select)
        && false !== strpos($select[0], $placeholder)
        && false !== strpos($select[0], '<option value="0">Any manufacturer</option>')
);
$t->check(
    'rules: the form offers the serial number and the asset tag',
    false !== strpos($html, '<option value="sysserial">Serial number</option>')
        && false !== strpos($html, '<option value="caseasset">Asset tag</option>')
);
// What $.registerRuleConditions() reads (#3828): the most conditions, the
// placeholders of the firmware as the matcher compares them, the button, and a
// template with every part it looks for. The line is only in the template, so no
// id is there twice. Both rule forms have it.
$conditions = static function (string $page, string $prefix): bool {
    if (1 !== preg_match('/<div id="' . $prefix . '-conditions" [^>]*data-max="5" data-placeholders="([^"]*)"><\/div>/', $page, $m)
        || 1 !== preg_match('/<template id="' . $prefix . '-condition">(.*?)<\/template>/s', $page, $line)
        || 1 !== preg_match('/<button id="' . $prefix . '-condition-add" class="btn btn-secondary">Add condition \(AND\)<\/button>/', $page)
    ) {
        return false;
    }
    foreach (
        [
            '<div data-condition ', '<div data-and class="fw-bold mb-1">AND<',
            '<select class="form-control" data-field="source" aria-label="Source">',
            '<select class="form-control" data-field="mode" aria-label="Mode">',
            'class="form-control" data-field="pattern" aria-label="Pattern" maxlength="250"',
            '<button type="button" class="btn btn-secondary" data-remove title="Remove condition"',
            '<p class="form-text text-warning-emphasis d-none" data-placeholder>'
        ] as $part
    ) {
        if (1 !== substr_count($line[1], $part)) {
            return false;
        }
    }
    $values = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);

    return false === strpos($line[1], ' id="')
        && is_array($values)
        && count(\FOG\Base\SmbiosIdentity::PLACEHOLDERS) === count($values)
        && in_array('TO BE FILLED BY O.E.M.', $values, true)
        && in_array('N/A', $values, true);
};
$t->check('rules: the form carries what the script needs for the conditions', $conditions($html, 'hwm-rule'));
$t->check(
    'rules: the text above the grid says OR, AND and the first match',
    false !== strpos(
        $html,
        'Any one rule is enough (OR). All conditions of a rule must match (AND). '
        . 'FOG tries the rules from the top and stops at the first match.'
    )
);
$anyPost = ['modelID' => 1, 'manufacturerID' => '0', 'source' => 'sysserial', 'mode' => 'exact', 'pattern' => 'any 1'];
foreach (['an empty manufacturer' => ['manufacturerID' => ''], 'no manufacturer' => ['manufacturerID' => null]] as $label => $over) {
    $post = array_filter(array_merge($anyPost, $over), static function ($value) {
        return null !== $value;
    });
    list($status, $body) = $run('addrulePost', 1, $post, $full, 'addrule');
    $t->check("rules: $label is 400 and adds nothing (status $status, " . json_encode($body) . ')', 400 === $status && 4 === count($ids('hardwareModelRules', 'hwrID')));
}
list($status) = $run('addrulePost', 1, ['manufacturerID' => '999'] + $anyPost, $full, 'addrule');
$t->check("rules: a manufacturer that does not exist is 404 (status $status)", 404 === $status && 4 === count($ids('hardwareModelRules', 'hwrID')));
list($status, $body) = $run('addrulePost', 1, $anyPost, $full, 'addrule');
$t->check(
    "rules: Any manufacturer adds a rule with NULL (status $status, " . json_encode($body) . ')',
    201 === $status && 1 === (int)$pdo->query("SELECT COUNT(*) FROM `hardwareModelRules` WHERE `hwrManufacturerID` IS NULL AND `hwrPattern` = 'ANY 1'")->fetchColumn()
);
list($status, $body) = $run('addrulePost', 1, ['modelID' => 2] + $anyPost, $full, 'addrule');
$t->check("rules: the same rule of any on another model is 409 (status $status, " . json_encode($body) . ')', 409 === $status && 5 === count($ids('hardwareModelRules', 'hwrID')));
$t->check(
    'rules: the refusal says so in words (#3901), got ' . json_encode($body),
    'This rule already exists for any manufacturer' === ($body['error'] ?? '')
);
list($status, $body) = $run('getRuleList', 1, [], $full);
$listed = [];
foreach ((array)($body['data'] ?? []) as $one) {
    $listed[$one['conditions'][0]['pattern']] = $one;
}
$t->check(
    'rules: the grid keeps the rule and names Any manufacturer, got ' . json_encode($body),
    4 === count($listed) && null === $listed['ANY 1']['manufacturerID']
        && 'Any manufacturer' === $listed['ANY 1']['manufacturer']
        && 1 === $listed['A']['manufacturerID'] && 'LENOVO' === $listed['A']['manufacturer']
);
$pdo->exec("DELETE FROM `hardwareModelRules` WHERE `hwrPattern` = 'ANY 1'");

// --- Rules: Edit selected and the ways to apply (#3827) --------------------------
$t->check(
    'rules: Edit selected is btn-secondary float-start after the rows, and Add rule is the one primary',
    $after($html, 'id="hardwaremodel-rule-edit"')
        && 1 === preg_match('/<button id="hardwaremodel-rule-edit" class="btn btn-secondary float-start"/', $html)
        && 1 === preg_match('/<div class="btn-actionbox"[^>]*>(.*?)<\/div>/s', $html, $box)
        && 1 === substr_count($box[1], 'btn-primary')
);
$t->check(
    'rules: Apply rules now is on the tab, between Remove selected and Edit selected, with the confirm text of the list page',
    $before($html, 'id="hardwaremodel-rule-remove"', 'id="hardwaremodel-apply"')
        && $before($html, 'id="hardwaremodel-apply"', 'id="hardwaremodel-rule-edit"')
        && false !== strpos($html, 'data-confirm-apply="Run the rules now over every host that is set to Automatic?"')
);
$t->check(
    'rules: the page carries the words of the edit dialog',
    false !== strpos($html, 'data-edit-title="Edit rule"') && false !== strpos($html, 'data-edit-commit="Update rule"')
);
$t->check(
    'rules: the dialog has the apply box, off, after the conditions',
    1 === preg_match('/<input[^>]*id="hwm-rule-apply"[^>]*>/', $html, $box)
        && false !== strpos($box[0], 'type="checkbox"') && false === strpos($box[0], 'checked')
        && $before($html, 'id="hwm-rule-condition-add"', 'id="hwm-rule-apply"')
);
foreach (
    [
        // permissions, Add, Edit, the dialog, the apply button and the box
        [['hardwaremodel.view'], false, false, false, false],
        [['hardwaremodel.view', 'hardwaremodel.create'], true, false, true, false],
        [['hardwaremodel.view', 'hardwaremodel.edit'], false, true, true, false],
        [['hardwaremodel.view', 'hardwaremodel.create', 'host.edit'], true, false, true, false],
        [['hardwaremodel.view', 'hardwaremodel.edit', 'host.edit'], false, true, true, true],
    ] as list($perms, $add, $edit, $dialog, $apply)
) {
    list(, , $drawn) = $run('hardwaremodelRules', 1, [], $perms);
    $got = [];
    foreach (['hardwaremodel-rule-add', 'hardwaremodel-rule-edit', 'hardwaremodel-rule-modal', 'hardwaremodel-apply', 'hwm-rule-apply'] as $id) {
        $got[] = false !== strpos($drawn, 'id="' . $id . '"');
    }
    $t->check(
        implode(' ', $perms) . ': Add, Edit, the dialog, Apply and the box, got ' . json_encode($got),
        [$add, $edit, $dialog, $apply, $apply] === $got
    );
}

// --- Rules: editrule -------------------------------------------------------------
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (2, 'DELL')");
$rule = static function ($id) use ($pdo) {
    $row = $pdo->query(
        'SELECT `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern` '
        . 'FROM `hardwareModelRules` WHERE `hwrID` = ' . (int)$id
    )->fetch(\PDO::FETCH_NUM);

    return $row ? implode('|', array_map(static function ($v) {
        return null === $v ? 'NULL' : (string)$v;
    }, $row)) : '';
};
$editPost = ['ruleID' => 11, 'manufacturerID' => '1', 'source' => 'sysversion', 'mode' => 'exact', 'pattern' => 'A'];
$editRule = static function (array $over) use ($run, $editPost) {
    return $run(
        'editrulePost',
        1,
        array_filter(array_merge($editPost, $over), static function ($value) {
            return null !== $value;
        }),
        // Model 1 holds bundles, so a change of its rules needs bundle.edit.
        ['hardwaremodel.view', 'hardwaremodel.edit', 'bundle.edit'],
        'editrule'
    );
};
// Each case starts from what the case before it stored.
foreach (
    [
        'the manufacturer' => [['manufacturerID' => '2'], '1|2|sysversion|exact|A'],
        'any manufacturer' => [['manufacturerID' => '0'], '1|NULL|sysversion|exact|A'],
        'any manufacturer to a named one' => [['manufacturerID' => '1'], '1|1|sysversion|exact|A'],
        'the source' => [['source' => 'sysproduct'], '1|1|sysproduct|exact|A'],
        'the mode and the pattern, normalized' => [['mode' => 'prefix', 'pattern' => ' think  pad '], '1|1|sysversion|prefix|THINK PAD'],
        'another model in the post is ignored' => [['modelID' => 2], '1|1|sysversion|exact|A'],
    ] as $label => list($over, $want)
) {
    list($status, $body) = $editRule($over);
    $t->check(
        "editrule: $label (status $status, " . json_encode($body) . ', stored ' . $rule(11) . ')',
        200 === $status && $want === $rule(11) && 4 === count($ids('hardwareModelRules', 'hwrID'))
    );
}
$t->check(
    'editrule: the message says that hosts keep their model, got ' . json_encode($body),
    'Rule updated! Hosts keep their model until the rules run again.' === ($body['msg'] ?? '')
);
list($status, $body) = $editRule(['apply' => '1']);
$t->check(
    'editrule: apply=1 from a caller who may not apply keeps the sentence, got ' . json_encode($body),
    200 === $status && false !== strpos((string)($body['msg'] ?? ''), 'Hosts keep their model')
);
list($status, $body) = $run('editrulePost', 1, ['apply' => '1'] + $editPost, null, 'editrule');
$t->check(
    'editrule: with the box ticked the message leaves the sentence out, got ' . json_encode($body),
    200 === $status && 'Rule updated!' === ($body['msg'] ?? '')
);
foreach (
    [
        'a rule of another model' => [['ruleID' => 14, 'pattern' => 'X'], 404],
        'a rule that does not exist' => [['ruleID' => 999], 404],
        'no rule id' => [['ruleID' => null], 404],
        'a rule id that is no number' => [['ruleID' => 'abc'], 404],
        'an empty manufacturer' => [['manufacturerID' => '', 'pattern' => 'X'], 400],
        'no manufacturer' => [['manufacturerID' => null, 'pattern' => 'X'], 400],
        'an unknown manufacturer' => [['manufacturerID' => '999', 'pattern' => 'X'], 404],
        'a manufacturer that is no number' => [['manufacturerID' => 'abc', 'pattern' => 'X'], 404],
        'a short pattern' => [['mode' => 'contains', 'pattern' => 'abc'], 400],
        'an empty pattern' => [['pattern' => ' '], 400],
        'an unknown source' => [['source' => 'nope'], 400],
        'an unknown mode' => [['mode' => 'nope'], 400],
        'the values of rule 12' => [['pattern' => 'b'], 409],
    ] as $label => list($over, $want)
) {
    list($status, $body) = $editRule($over);
    $t->check(
        "editrule: $label is $want and changes nothing (status $status, " . json_encode($body) . ')',
        $want === $status
            && ['1|1|sysversion|exact|A', '1|1|sysversion|exact|B', '1|1|sysversion|exact|C', '2|1|sysversion|exact|D']
                === array_map($rule, $ids('hardwareModelRules', 'hwrID'))
    );
}
// The last one is the duplicate.
$t->check(
    'editrule: a duplicate is refused in words, and names no field (#3901), got ' . json_encode($body),
    'This rule already exists for this manufacturer' === ($body['error'] ?? '')
);
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
    . "VALUES (15, 2, NULL, 'sysversion', 'exact', 'ANY')"
);
list($status, $body) = $editRule(['manufacturerID' => '0', 'pattern' => 'any']);
$t->check(
    "editrule: a duplicate of a rule of any manufacturer is 409 and changes neither (status $status, " . json_encode($body) . ')',
    409 === $status && '1|1|sysversion|exact|A' === $rule(11) && '2|NULL|sysversion|exact|ANY' === $rule(15)
);
$pdo->exec('DELETE FROM `hardwareModelRules` WHERE `hwrID` = 15');

// The history row of a save of the rule, and none for a save with no change.
$history = static function () use ($pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM `history` WHERE `hSubjectType` = 'hardwaremodelrule' AND `hSubjectID` = 11"
    )->fetchColumn();
};
$rows = $history();
list($status) = $editRule([]);
$t->check("editrule: a save with no change is a success and writes no history (status $status)", 200 === $status && $rows === $history());
$pdo->exec('UPDATE `hardwareModelRules` SET `hwrManufacturerID` = NULL WHERE `hwrID` = 11');
list($status) = $editRule(['manufacturerID' => '0']);
$t->check(
    "editrule: so is one of a rule of any manufacturer (status $status)",
    200 === $status && $rows === $history() && '1|NULL|sysversion|exact|A' === $rule(11)
);
list($status) = $editRule([]);
$t->check("editrule: a change writes one history row (status $status)", 200 === $status && $rows + 1 === $history());

// An edit changes no host. The rules, run after it, change the automatic host
// and keep the model a person chose.
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostHardwareModelManual`) VALUES '
    . "(1, 'auto', NULL, 0), (2, 'by-hand', 2, 1)"
);
$pdo->exec(
    'INSERT INTO `inventory` (`iHostID`, `iSysman`, `iSysproduct`, `iSysversion`) VALUES '
    . "(1, 'LENOVO', 'x', 'EDITED'), (2, 'LENOVO', 'x', 'EDITED')"
);
$models = static function () use ($pdo) {
    return array_map(
        'strval',
        $pdo->query('SELECT COALESCE(`hostHardwareModelID`, 0) FROM `hosts` ORDER BY `hostID`')->fetchAll(\PDO::FETCH_COLUMN)
    );
};
list($status) = $run('editrulePost', 1, ['pattern' => 'edited', 'apply' => '1'] + $editPost, null, 'editrule');
$t->check(
    "editrule: the save itself changes no host (status $status), got " . json_encode($models()),
    200 === $status && ['0', '2'] === $models()
);
list($status, $body) = $run('applyrulesPost', 1, [], null, 'applyrules');
$t->check(
    "applyrules: the automatic host gets the model, the other keeps its own (status $status), got " . json_encode($models()),
    200 === $status && ['1', '2'] === $models()
);
$editRule([]);

// --- Rules: deleterule -----------------------------------------------------------
list($status, $body) = $run('deleterulePost', 1, ['remitems' => [14]], $full);
$t->check(
    "rules: a rule of another model is 404 and kept (status $status, " . json_encode($body) . ')',
    404 === $status && [11, 12, 13, 14] === $ids('hardwareModelRules', 'hwrID')
);
list($status, $body) = $run('deleterulePost', 1, ['remitems' => []], $full);
$t->check("rules: no ids is 404 (status $status)", 404 === $status && 4 === count($ids('hardwareModelRules', 'hwrID')));
list($status, $body) = $run('deleterulePost', 1, ['remitems' => [11, 12, 14]], $full);
$t->check(
    "rules: a batch removes the rules of this model and keeps the other model's (status $status, " . json_encode($body) . ')',
    200 === $status && [13, 14] === $ids('hardwareModelRules', 'hwrID')
);

// --- Bundles tab: markup ---------------------------------------------------------
list(, , $html) = $run('hardwaremodelBundles', 1, [], $full);
$t->check(
    'bundles: no empty action column header',
    0 === $emptyTh($html) && 2 === $th($html)
);
$t->check(
    'bundles: Remove selected is danger float-start and Grant bundle is primary float-end, both after the rows',
    $after($html, 'id="hardwaremodel-bundle-remove"') && $after($html, 'id="hardwaremodel-bundle-add"')
        && 1 === preg_match('/<button[^>]*btn btn-danger float-start[^>]*id="hardwaremodel-bundle-remove"|<button[^>]*id="hardwaremodel-bundle-remove"[^>]*btn btn-danger float-start/', $html)
        && 1 === preg_match('/<button[^>]*btn btn-primary float-end[^>]*id="hardwaremodel-bundle-add"|<button[^>]*id="hardwaremodel-bundle-add"[^>]*btn btn-primary float-end/', $html)
        && $before($html, 'id="hardwaremodel-bundle-add"', 'id="hardwaremodel-bundle-remove"')
);
$t->check(
    'bundles: the grant form is a modal, and there is no Grant a bundle card',
    false !== strpos($html, 'id="hardwaremodel-bundle-modal"')
        && false !== strpos($html, 'id="hwm-bundle-bundle"')
        && false !== strpos($html, 'id="hardwaremodel-bundle-delete-modal"')
        && false === strpos($html, 'id="hardwaremodel-bundle-form"')
);
list(, , $html) = $run('hardwaremodelBundles', 1, [], ['bundle.view', 'hardwaremodel.view']);
$t->check(
    'bundles: a caller who may not change a grant sees no buttons and no modals',
    false === strpos($html, 'hardwaremodel-bundle-add') && false === strpos($html, 'hardwaremodel-bundle-remove')
        && false === strpos($html, 'hardwaremodel-bundle-modal') && false !== strpos($html, 'id="hardwaremodel-bundles-table"')
);

// --- Bundles: deletebundle -------------------------------------------------------
list($status, $body) = $run('deletebundlePost', 1, ['remitems' => [21]], ['bundle.view', 'hardwaremodel.view', 'hardwaremodel.edit']);
$t->check("bundles: no bundle.edit is 403 and keeps the grant (status $status)", 403 === $status && [21, 22, 23] === $ids('hardwareModelBundleAssoc', 'hmbaID'));
list($status, $body) = $run('deletebundlePost', 1, ['remitems' => [23]], $full);
$t->check("bundles: a grant of another model is 404 and kept (status $status)", 404 === $status && [21, 22, 23] === $ids('hardwareModelBundleAssoc', 'hmbaID'));
list($status, $body) = $run('deletebundlePost', 1, ['remitems' => ['abc']], $full);
$t->check("bundles: an id that is not a whole number is 400 (status $status)", 400 === $status && 3 === count($ids('hardwareModelBundleAssoc', 'hmbaID')));
list($status, $body) = $run('deletebundlePost', 1, ['remitems' => [21, 22, 23]], $full);
$t->check(
    "bundles: a batch removes the grants of this model and keeps the other model's (status $status, " . json_encode($body) . ')',
    200 === $status && [23] === $ids('hardwareModelBundleAssoc', 'hmbaID')
);

// --- Model list ------------------------------------------------------------------
list(, , $html) = $run('index', null, [], $full, 'list');
$t->check(
    'list: rows are selectable, so Delete selected is btn-danger float-start after the rows',
    $after($html, 'id="deleteSelected"')
        && 1 === preg_match('/<button[^>]*btn btn-danger float-start[^>]*id="deleteSelected"|<button[^>]*id="deleteSelected"[^>]*btn btn-danger float-start/', $html)
);
$t->check('list: the shared confirm modal is on the page', false !== strpos($html, 'id="deleteModal"'));
$t->check(
    'list: Apply rules now stays in the same actionbox, on the left after Delete selected',
    1 === preg_match('/<div class="btn-actionbox"[^>]*>.*id="deleteSelected".*id="hardwaremodel-apply".*<\/div>/s', $html)
        && 1 === preg_match('/<button[^>]*btn btn-warning float-start[^>]*id="hardwaremodel-apply"|<button[^>]*id="hardwaremodel-apply"[^>]*btn btn-warning float-start/', $html)
);

// --- Hosts With No Model ---------------------------------------------------------
list(, , $html) = $run('unassigned', null, [], $full, 'unassigned');
$t->check(
    'unassigned: six columns and no empty action column header',
    0 === $emptyTh($html) && 6 === $th($html)
);
$t->check(
    'unassigned: Create rule from selected is btn-primary float-end after the rows, and Apply rules now comes first',
    $after($html, 'id="hardwaremodel-create-rule"')
        && 1 === preg_match('/<button[^>]*btn btn-primary float-end[^>]*id="hardwaremodel-create-rule"|<button[^>]*id="hardwaremodel-create-rule"[^>]*btn btn-primary float-end/', $html)
        && $before($html, 'id="hardwaremodel-apply"', 'id="hardwaremodel-create-rule"')
);
$t->check(
    'unassigned: the rule modal is still on the page',
    false !== strpos($html, 'id="hardwaremodel-unassigned-modal"') && false !== strpos($html, 'id="hwm-new-conditions"')
);
$t->check('unassigned: the rule modal carries what the script needs for the conditions', $conditions($html, 'hwm-new'));

$t->finish();
