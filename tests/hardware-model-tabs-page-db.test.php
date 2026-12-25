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
 *    and kept, and a batch removes every owned row.
 *  - Bundles tab: the same. A caller who may not change a grant sees no
 *    buttons and no modals, and the sub still refuses it (403).
 *  - Model list: rows are selectable. Delete selected sits after the table,
 *    on the left, with Apply rules now on the right.
 *  - Hosts With No Model: no button column. Create rule from selected sits
 *    after the table, rightmost, with Apply rules now next to it.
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

// --- Rules tab: markup -----------------------------------------------------------
list(, , $html) = $run('hardwaremodelRules', 1, [], $full);
$t->check('rules: the grid is drawn', false !== strpos($html, 'id="hardwaremodel-rules-table"'));
$t->check(
    'rules: no empty action column header, got ' . $emptyTh($html) . ' empty',
    0 === $emptyTh($html) && 4 === $th($html)
);
$t->check(
    'rules: Remove selected is btn-danger float-start after the rows',
    $after($html, 'id="hardwaremodel-rule-remove"')
        && 1 === preg_match('/<button[^>]*btn btn-danger float-start[^>]*id="hardwaremodel-rule-remove"|<button[^>]*id="hardwaremodel-rule-remove"[^>]*btn btn-danger float-start/', $html)
);
$t->check(
    'rules: Add rule is btn-primary float-end after the rows, emitted before Remove so it lands rightmost',
    $after($html, 'id="hardwaremodel-rule-add"')
        && 1 === preg_match('/<button[^>]*btn btn-primary float-end[^>]*id="hardwaremodel-rule-add"|<button[^>]*id="hardwaremodel-rule-add"[^>]*btn btn-primary float-end/', $html)
        && $before($html, 'id="hardwaremodel-rule-add"', 'id="hardwaremodel-rule-remove"')
);
$t->check(
    'rules: the Add form is a modal with the rule fields and a Cancel and an Add rule button, not a card',
    false !== strpos($html, 'id="hardwaremodel-rule-modal"')
        && false !== strpos($html, 'id="hwm-rule-pattern"')
        && false !== strpos($html, 'id="hardwaremodel-rule-commit"')
        && false === strpos($html, 'id="hardwaremodel-rule-form"')
        && $before($html, 'id="hardwaremodel-rules-table"', 'id="hwm-rule-pattern"')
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
        && false !== strpos($html, 'data-source-sysserial="Serial number"')
        && false !== strpos($html, 'data-source-caseasset="Asset tag"')
);
// The warning on a placeholder starts hidden and carries the whole list, as
// the matcher compares it. Both rule forms have it.
$warns = static function (string $page, string $prefix): bool {
    if (1 !== preg_match('/<p class="form-text text-warning-emphasis d-none" id="' . $prefix . '-placeholder" data-values="([^"]*)"/', $page, $m)) {
        return false;
    }
    $values = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);

    return is_array($values)
        && count(\FOG\Base\SmbiosIdentity::PLACEHOLDERS) === count($values)
        && in_array('TO BE FILLED BY O.E.M.', $values, true)
        && in_array('N/A', $values, true);
};
$t->check('rules: the form carries the placeholder warning, hidden', $warns($html, 'hwm-rule'));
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
list($status, $body) = $run('getRuleList', 1, [], $full);
$listed = array_column((array)($body['data'] ?? []), null, 'pattern');
$t->check(
    'rules: the grid keeps the rule and names Any manufacturer, got ' . json_encode($body),
    4 === count($listed) && null === $listed['ANY 1']['manufacturerID']
        && 'Any manufacturer' === $listed['ANY 1']['manufacturer']
        && 1 === $listed['A']['manufacturerID'] && 'LENOVO' === $listed['A']['manufacturer']
);
$pdo->exec("DELETE FROM `hardwareModelRules` WHERE `hwrPattern` = 'ANY 1'");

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
    'list: Apply rules now stays in the same actionbox on the right',
    1 === preg_match('/<div class="btn-actionbox">.*id="deleteSelected".*id="hardwaremodel-apply".*<\/div>/s', $html)
        && 1 === preg_match('/<button[^>]*btn btn-warning float-end[^>]*id="hardwaremodel-apply"|<button[^>]*id="hardwaremodel-apply"[^>]*btn btn-warning float-end/', $html)
);

// --- Hosts With No Model ---------------------------------------------------------
list(, , $html) = $run('unassigned', null, [], $full, 'unassigned');
$t->check(
    'unassigned: six columns and no empty action column header',
    0 === $emptyTh($html) && 6 === $th($html)
);
$t->check(
    'unassigned: Create rule from selected is btn-primary float-end after the rows, rightmost',
    $after($html, 'id="hardwaremodel-create-rule"')
        && 1 === preg_match('/<button[^>]*btn btn-primary float-end[^>]*id="hardwaremodel-create-rule"|<button[^>]*id="hardwaremodel-create-rule"[^>]*btn btn-primary float-end/', $html)
        && $before($html, 'id="hardwaremodel-create-rule"', 'id="hardwaremodel-apply"')
);
$t->check(
    'unassigned: the rule modal is still on the page',
    false !== strpos($html, 'id="hardwaremodel-unassigned-modal"') && false !== strpos($html, 'id="hwm-new-pattern"')
);
$t->check('unassigned: the rule modal carries the placeholder warning, hidden', $warns($html, 'hwm-new'));

$t->finish();
