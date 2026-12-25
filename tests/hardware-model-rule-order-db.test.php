<?php
/**
 * The order of the hardware model rules (#3829), through the real page class
 * and the real rule model against a real scratch database.
 *
 * THE RISK. The first rule that matches gives a machine its model, and a model
 * can deploy an image with no login. So:
 *  - a save from an old page must not write an order for a list that has
 *    changed since;
 *  - a save must not leave half an order, or two rules with one number;
 *  - a caller who may not give a model images or bundles must not put its rule
 *    above a rule of another model;
 *  - a new and a restored rule must not land above the others.
 *
 * WHAT THIS PINS: Save order (the ids it takes, 400, 403 and 409, one audit
 * row), two savers at once, the page for an editor and for a viewer, `order`
 * on a create and an edit of one rule, and the numbers after a delete and
 * after a restore from the recycle bin.
 *
 * The world: model 1 holds an image, model 2 holds a bundle, models 3 and 4
 * hold nothing. Rules 11 and 15 are of model 1, 12 of 3, 13 of 2, 14 of 4.
 *
 * FOG_TEST_SERIAL: the race cases hold row locks between two connections and
 * read the server's process list.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-rule-order-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model rule order db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Items\HardwareModelRule;
use FOG\Items\RecycleBin;
use FOG\Router\Route;
use FOG\Util\HardwareModelAssignment;

// The second saver of the race cases: another process, another connection.
if (getenv('RULE_ORDER_DB')) {
    FogTestHarness::boot('hardware-model-rule-order-child');
    $database = (string)getenv('RULE_ORDER_DB');
    efdBind(efdConnect($database), $database);
    try {
        HardwareModelRule::saveOrder(explode(',', (string)getenv('RULE_ORDER_IDS')));
        echo "\nRESULT saved";
    } catch (\Throwable $e) {
        echo "\nRESULT " . $e->getCode() . ' ' . get_class($e);
    }
    exit(0);
}

$pdo = efdBoot('hwmorder');
$t = new FogChecks();

/**
 * The real page, stubbed as EfdPageStub says.
 */
class RuleOrderPage extends \FOG\Pages\HardwareModelManagement
{
    use EfdPageStub;
}

const EDIT = ['hardwaremodel.view', 'hardwaremodel.edit'];

$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'Image'), (2, 'Bundle'), (3, 'Plain'), (4, 'Other')");
$pdo->exec('INSERT INTO `hardwareModelImageAssoc` (`hmiaModelID`, `hmiaImageID`) VALUES (1, 900)');
$pdo->exec('INSERT INTO `hardwareModelBundleAssoc` (`hmbaModelID`, `hmbaBundleID`) VALUES (2, 800)');
$seed = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `hardwareModelRules`');
    $pdo->exec(
        'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`, `hwrOrder`) VALUES '
        . "(11, 1, 1, 'sysproduct', 'exact', 'P11', 1), (12, 3, NULL, 'sysserial', 'prefix', 'P12-', 2), "
        . "(13, 2, 1, 'sysproduct', 'exact', 'P13', 3), (14, 4, 1, 'sysproduct', 'exact', 'P14', 4), "
        . "(15, 1, 1, 'sysproduct', 'exact', 'P15', 5)"
    );
};
// The stored numbers, id => number, in list order.
$stored = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `hwrID`, `hwrOrder` FROM `hardwareModelRules` ORDER BY ' . HardwareModelRule::LIST_ORDER
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};
// The list is these ids, numbered 1, 2, 3 with no gap.
$is = static function (array $ids) use ($stored) {
    return array_combine($ids, range(1, count($ids))) === array_map('intval', $stored());
};
$audits = static function () use ($pdo) {
    return $pdo->query(
        "SELECT `alText`, `alAffectedCount` FROM `auditLog` WHERE `alType` = 'hardwaremodelrule.order' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_NUM);
};
$perms = static function (array $held) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $held]);
};
/**
 * Runs a page method. Returns [status, body, markup].
 */
$run = static function ($method, array $post = [], array $held = ['*'], $id = null) use ($perms) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'order-token';
    efdRequest('hardwaremodel', '', $post + ['_csrf' => 'order-token']);
    $GLOBALS['sub'] = 'ruleorder';
    unset($GLOBALS['id']);
    if (null !== $id) {
        $GLOBALS['id'] = $id;
        $GLOBALS['sub'] = 'edit';
    }
    $perms($held);
    $page = new RuleOrderPage();
    ob_start();
    try {
        $page->$method();
    } catch (EfdSent $sent) {
        ob_end_clean();

        return [$sent->status, $sent->body, ''];
    }

    return [0, [], (string)ob_get_clean()];
};
$save = static function ($ids, array $held = ['*']) use ($run) {
    return $run('saveruleorderPost', ['ids' => $ids], $held);
};

// --- Save order ------------------------------------------------------------------
$seed();
list($status, $body) = $save('15,14,13,12,11');
$t->check("the whole list is saved (status $status, " . json_encode($body) . ')', 200 === $status && $is([15, 14, 13, 12, 11]));
$t->check(
    'one audit row says the new order, got ' . json_encode($audits()),
    1 === count($audits()) && ['rule order: 15, 14, 13, 12, 11', 4] === [$audits()[0][0], (int)$audits()[0][1]]
);
$t->check(
    'the matcher reads the rules in that order',
    ['P15', 'P14', 'P13', 'P12-', 'P11'] === array_column(HardwareModelAssignment::catalog()['rules'], 'pattern')
);
list($status) = $save('15,14,13,12,11');
$t->check("the same order again is a success with no audit row (status $status)", 200 === $status && 1 === count($audits()));

$seed();
$whole = [11, 12, 13, 14, 15];
foreach (
    [
        'a missing id' => ['11,12,13,14', 409],
        'an extra id' => ['11,12,13,14,15,99', 409],
        'another id in place of one' => ['15,14,13,12,99', 409],
        'no id' => ['', 409],
        'the same id twice' => ['15,14,13,12,12', 400],
        'the whole list and one id twice' => ['15,14,13,12,11,11', 400],
        'a word' => ['15,14,13,12,x', 400],
        'an empty place' => ['15,14,13,12,11,', 400],
        'SQL' => ['15,14,13,12,11) OR (1=1', 400],
        'a negative id' => ['15,14,13,12,-11', 400],
    ] as $label => list($ids, $want)
) {
    list($status, $body) = $save($ids);
    $t->check(
        "$label is $want and changes nothing (status $status, " . json_encode($body) . ')',
        $want === $status && $is($whole) && 1 === count($audits())
    );
    if (409 === $want) {
        $t->check(
            "$label: the text says why and what to do",
            false !== strpos((string)$body['error'], 'Somebody added or removed a rule')
                && false !== strpos((string)$body['error'], 'Reload the page')
        );
    }
}
$pdo->exec('DELETE FROM `hardwareModelRules`');
list($status) = $save('');
$t->check("no id for no rule is a success (status $status)", 200 === $status);

// --- Save order: who may --------------------------------------------------------
$t->check(
    'the list needs hardwaremodel.view, Save order hardwaremodel.edit',
    ['hardwaremodel.view', 'hardwaremodel.edit'] === [
        \FOG\Auth\Authorization::resolvePagePermission('hardwaremodel', 'ruleorder', false),
        \FOG\Auth\Authorization::resolvePagePermission('hardwaremodel', 'saveruleorder', true)
    ]
);
// Each case starts from the order that the one before it left.
$seed();
$now = $whole;
foreach (
    [
        ['a model with nothing passes one with an image', [12, 11, 13, 14, 15], EDIT, 200],
        ['a model with an image passes one with nothing', [11, 12, 13, 14, 15], EDIT, 403],
        ['the same with image.edit', [11, 12, 13, 14, 15], array_merge(EDIT, ['image.edit']), 200],
        ['a model with a bundle passes one with nothing', [11, 13, 12, 14, 15], array_merge(EDIT, ['image.edit']), 403],
        ['the same with bundle.edit', [11, 13, 12, 14, 15], array_merge(EDIT, ['bundle.edit']), 200],
        ['the last rule of a model with an image goes up', [11, 15, 13, 12, 14], EDIT, 403],
        ['the same as an administrator', [11, 15, 13, 12, 14], ['*'], 200],
        ['two rules of one model change places', [15, 11, 13, 12, 14], EDIT, 200],
        ['a rule goes down, so a model with a bundle passes it', [15, 13, 12, 14, 11], EDIT, 403],
        ['the same order again needs no right', [15, 11, 13, 12, 14], EDIT, 200],
    ] as list($label, $ids, $held, $want)
) {
    $denied = (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alOutcome` = 'denied'")->fetchColumn();
    list($status, $body) = $save(implode(',', $ids), $held);
    $refused = 403 === $want;
    $now = $refused ? $now : $ids;
    $after = (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alOutcome` = 'denied'")->fetchColumn();
    // A refusal is in the audit log, and only a refusal.
    $t->check(
        "$label: $want (status $status, " . json_encode($body) . ', stored ' . json_encode($stored())
            . ', denied rows ' . ($after - $denied) . ')',
        [$want, true, $refused] === [$status, $is($now), $after > $denied]
    );
}

// --- two savers at once ----------------------------------------------------------
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
/**
 * Holds the list as a first saver does, starts a second one, does $work when
 * the second one waits, and commits. Returns what the second one answered.
 */
$race = static function (array $ids, callable $work) use ($pdo, $database) {
    $first = efdConnect($database);
    $first->beginTransaction();
    $first->query('SELECT `hwrID` FROM `hardwareModelRules` FOR UPDATE')->fetchAll();
    $pipes = [];
    $child = proc_open(
        [PHP_BINARY, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        getenv() + ['RULE_ORDER_DB' => $database, 'RULE_ORDER_IDS' => implode(',', $ids)]
    );
    // PROCESSLIST and not INNODB_TRX, as in site-delete-catchall-race-db.
    $until = microtime(true) + 30;
    do {
        $waits = (int)$pdo->query(
            'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE `DB` = DATABASE() AND `ID` != CONNECTION_ID()'
            . " AND `COMMAND` IN ('Query', 'Execute') AND `INFO` LIKE '%`hardwareModelRules`%FOR UPDATE'"
        )->fetchColumn();
        usleep(20000);
    } while (!$waits && microtime(true) < $until && proc_get_status($child)['running']);
    $work($first);
    $first->commit();
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($child);

    return ($waits ? 'waited, ' : 'did not wait, ') . trim((string)strstr($out, 'RESULT'));
};
$seed();
$said = $race([15, 14, 13, 12, 11], static function (\PDO $first) {
    foreach ([13, 12, 11, 15, 14] as $i => $id) {
        $first->exec('UPDATE `hardwareModelRules` SET `hwrOrder` = ' . ($i + 1) . " WHERE `hwrID` = $id");
    }
});
$t->check(
    "two savers: the second waits for the first, then its whole list stands ($said, " . json_encode($stored()) . ')',
    'waited, RESULT saved' === $said && $is([15, 14, 13, 12, 11])
);
$seed();
$said = $race([15, 14, 13, 12, 11], static function (\PDO $first) {
    $first->exec(
        'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`, `hwrOrder`)'
        . " VALUES (16, 4, 1, 'sysproduct', 'exact', 'P16', 6)"
    );
});
$t->check(
    "a rule is added while a save waits: the save is 409 and changes nothing ($said, " . json_encode($stored()) . ')',
    'waited, RESULT 409 InvalidArgumentException' === $said && $is([11, 12, 13, 14, 15, 16])
);

// --- the page --------------------------------------------------------------------
$seed();
$pdo->exec("UPDATE `hardwareModelRules` SET `hwrOrder` = 9 - `hwrOrder`");
$pdo->exec("UPDATE `hardwareModels` SET `hwmName` = '\"><script>x</script>' WHERE `hwmID` = 4");
$pdo->exec(
    'INSERT INTO `hardwareModelRules` (`hwrID`, `hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`)'
    . " VALUES (10, 1, 1, 'sysproduct', 'exact', 'BY SQL')"
);
$rows = static function ($html) {
    return 1 === preg_match('/data-rows="([^"]*)"/', $html, $m)
        ? (array)json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true)
        : [];
};
list(, , $html) = $run('ruleorder', [], EDIT);
$t->check(
    'the page has every rule in list order, one with no number last, got ' . json_encode(array_column($rows($html), 'id', 'position')),
    [1 => 15, 14, 13, 12, 11, 10] === array_column($rows($html), 'id', 'position')
);
$row = array_column($rows($html), null, 'id')[12] ?? [];
$t->check(
    'a row has the model, the manufacturer, the source, the mode and the pattern in words, got ' . json_encode($row),
    ['Plain', 'Any manufacturer', 'Serial number', 'Starts with', 'P12-']
        === [$row['model'], $row['manufacturer'], $row['source'], $row['mode'], $row['pattern']]
);
$t->check('a model name cannot leave the attribute', false === strpos($html, '<script>'));
$t->check(
    'an editor gets the Move column, Save order and the status line',
    7 === preg_match_all('/<th>[^<]+<\/th>/', $html) && false !== strpos($html, '<th>Move</th>')
        && 1 === preg_match('/<button id="hardwaremodel-order-save" class="btn btn-primary float-end"/', $html)
        && false !== strpos($html, 'id="hardwaremodel-order-status"')
);
list(, , $view) = $run('ruleorder', [], ['hardwaremodel.view']);
$t->check(
    'a viewer gets the same list and no control',
    $rows($html) === $rows($view) && 6 === preg_match_all('/<th>[^<]+<\/th>/', $view)
        && false === strpos($view, '<button') && false === strpos($view, 'Move</th>') && false === strpos($view, 'Save order')
);
$sentence = 'FOG tries the rules from the top and stops at the first match.';
list(, , $tab) = $run('hardwaremodelRules', [], EDIT, 1);
$t->check(
    'the page and the Rules tab say how FOG uses the list, and the tab links to it',
    false !== strpos($html, $sentence) && false !== strpos($view, $sentence) && false !== strpos($tab, $sentence)
        && false !== strpos($tab, 'node=hardwaremodel&sub=ruleorder"')
);
list(, $body) = $run('getRuleList', [], EDIT, 1);
$t->check(
    'the Rules tab has the positions in the list of all rules, got ' . json_encode(array_column($body['data'], 'position', 'id')),
    [15 => 1, 11 => 5, 10 => 6] === array_column($body['data'], 'position', 'id')
);

// --- one rule: a create and an edit ------------------------------------------------
$seed();
$new = static function ($pattern, array $more = []) {
    $rule = (new HardwareModelRule())->plainInsert();
    foreach ($more + ['modelID' => 4, 'manufacturerID' => 1, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => $pattern] as $key => $value) {
        $rule->set($key, $value);
    }

    return $rule->save() ? (int)$rule->get('id') : 0;
};
list($status) = $run('addrulePost', ['modelID' => 4, 'manufacturerID' => '1', 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'end']);
$end = (int)$pdo->query("SELECT `hwrID` FROM `hardwareModelRules` WHERE `hwrPattern` = 'END'")->fetchColumn();
$t->check("Add rule puts the rule at the end (status $status, " . json_encode($stored()) . ')', 201 === $status && $is(array_merge($whole, [$end])));
$top = $new('top', ['order' => 1]);
$t->check('a create with order 1 goes to the top, and the others move down', $is(array_merge([$top], $whole, [$end])));
$far = $new('far', ['order' => 999]);
$t->check('a create past the end goes to the end', $is(array_merge([$top], $whole, [$end, $far])));
$pdo->exec("UPDATE `hardwareModelRules` SET `hwrOrder` = NULL WHERE `hwrID` IN ($end, $far)");
$last = $new('last');
$t->check(
    'a create numbers the rules that had no number, and goes after them, got ' . json_encode($stored()),
    $is(array_merge([$top], $whole, [$end, $far, $last]))
);
$t->check(
    'a create that is refused moves nothing',
    409 === $run('addrulePost', ['modelID' => 4, 'manufacturerID' => '1', 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'P11'])[0]
        && $is(array_merge([$top], $whole, [$end, $far, $last]))
);

$seed();
$edit = static function ($id, array $fields, array $held = ['*']) use ($perms) {
    $perms($held);
    $rule = new HardwareModelRule($id);
    foreach ($fields as $key => $value) {
        $rule->set($key, $value);
    }
    try {
        return $rule->save() ? 'saved' : 'failed';
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
};
foreach (
    [
        ['up', 14, 2, 'saved', [11, 14, 12, 13, 15]],
        ['down', 14, 4, 'saved', [11, 12, 13, 14, 15]],
        ['to the end with null', 11, null, 'saved', [12, 13, 14, 15, 11]],
        ['to the top, as text', 11, '1', 'saved', [11, 12, 13, 14, 15]],
        ['past the end', 11, 77, 'saved', [12, 13, 14, 15, 11]],
        ['past the end, for the last one', 11, 77, 'saved', [12, 13, 14, 15, 11]],
        ['to its own place', 13, 2, 'saved', [12, 13, 14, 15, 11]],
        ['to 0', 13, 0, 400, [12, 13, 14, 15, 11]],
        ['to -1', 13, -1, 400, [12, 13, 14, 15, 11]],
        ['to a fraction', 13, 1.5, 400, [12, 13, 14, 15, 11]],
        ['to true', 13, true, 400, [12, 13, 14, 15, 11]],
        ['to a word', 13, 'top', 400, [12, 13, 14, 15, 11]],
        ['to a list', 13, [1], 400, [12, 13, 14, 15, 11]],
    ] as list($label, $id, $order, $want, $ids)
) {
    $got = $edit($id, ['order' => $order]);
    $t->check("an edit moves a rule $label, got " . json_encode([$got, $stored()]), $want === $got && $is($ids));
}
$seed();
$t->check('an edit without order keeps the place', 'saved' === $edit(12, ['pattern' => 'P12-B']) && $is($whole));
foreach (
    [
        ['a rule of a model with an image goes up', 15, 1, EDIT, 403],
        ['a rule goes down below one of a model with a bundle', 12, 3, EDIT, 403],
        ['the same with bundle.edit', 12, 3, array_merge(EDIT, ['bundle.edit']), 'saved'],
        ['a rule goes up past one of a model with a bundle', 12, 2, EDIT, 'saved'],
    ] as list($label, $id, $order, $held, $want)
) {
    $before = $stored();
    $got = $edit($id, ['order' => $order], $held);
    $t->check(
        "an edit of order: $label, got " . json_encode([$got, $stored()]),
        $want === $got && ('saved' === $want ? $before !== $stored() : $before === $stored())
    );
}

// save() shifts the other rules before it stores its own row.
$perms(['*']);
$seed();
$pdo->exec(
    'CREATE TRIGGER `hwr_refuse` BEFORE UPDATE ON `hardwareModelRules` FOR EACH ROW '
    . "IF NEW.`hwrPattern` = 'REFUSED' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF"
);
$got = $edit(15, ['order' => 1, 'pattern' => 'REFUSED']);
$t->check(
    'an edit that the database refuses moves no rule, got ' . json_encode([$got, $stored()]),
    'saved' !== $got && $is($whole)
);
$pdo->exec('DROP TRIGGER `hwr_refuse`');
// The third row of the save fails, after two were written.
$pdo->exec(
    'CREATE TRIGGER `hwr_refuse` BEFORE UPDATE ON `hardwareModelRules` FOR EACH ROW '
    . "IF NEW.`hwrID` = 13 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF"
);
$rows = count($audits());
list($status) = $save('12,13,11,15,14');
$t->check(
    "a save that the database refuses half way writes nothing (status $status, " . json_encode($stored()) . ')',
    500 === $status && $is($whole) && $rows === count($audits())
);
$pdo->exec('DROP TRIGGER `hwr_refuse`');

// --- a delete closes the gap, a restore goes to the end ------------------------------
$perms(['*']);
$seed();
list($status) = $run('deleterulePost', [], ['*'], 3);
$t->check("a delete that is refused keeps the numbers (status $status)", 404 === $status && $is($whole));
Route::deletemass('hardwaremodelrule', ['id' => [12]]);
$t->check('a deleted rule leaves no gap, got ' . json_encode($stored()), $is([11, 13, 14, 15]));
// The copy of a deleted model holds the rows of the keys a server has.
$pdo->exec(
    'ALTER TABLE `hardwareModelRules` ADD CONSTRAINT `fk_hardwareModelRules_hwrModelID` FOREIGN KEY (`hwrModelID`)'
    . ' REFERENCES `hardwareModels` (`hwmID`) ON DELETE CASCADE'
);
Route::deletemass('hardwaremodel', ['id' => [1]]);
$t->check('nor does a deleted model with its rules, got ' . json_encode($stored()), $is([13, 14]));
$entry = (int)$pdo->query("SELECT MAX(`doID`) FROM `deletedObjects` WHERE `doType` = 'hardwaremodel'")->fetchColumn();
$report = RecycleBin::changeObject($entry, true);
$t->check(
    'the model comes back with its rules at the end, in the order they had, got ' . json_encode([$stored(), $report['skipped']]),
    $is([13, 14, 11, 15])
);

// The numbers come after the COMMIT of the restore. Without them the rules are
// still last, and not at the top where they were.
HardwareModelRule::saveOrder([11, 15, 13, 14]);
Route::deletemass('hardwaremodel', ['id' => [1]]);
$entry = (int)$pdo->query("SELECT MAX(`doID`) FROM `deletedObjects` WHERE `doType` = 'hardwaremodel'")->fetchColumn();
$pdo->exec(
    'CREATE TRIGGER `hwr_refuse` BEFORE UPDATE ON `hardwareModelRules` FOR EACH ROW '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
);
RecycleBin::changeObject($entry, true);
$t->check(
    'a restore that cannot number its rules leaves them last, got ' . json_encode($stored()),
    [13 => 1, 14 => 2, 11 => null, 15 => null] === $stored()
);
$pdo->exec('DROP TRIGGER `hwr_refuse`');
HardwareModelRule::settleOrder();
$t->check('and the next write numbers them, got ' . json_encode($stored()), $is([13, 14, 11, 15]));

$t->finish();
