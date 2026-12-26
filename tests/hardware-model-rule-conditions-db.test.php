<?php
/**
 * A hardware model rule with several conditions (#3828), on a real scratch
 * database: the save, the pages, the matching of a host and the recycle bin.
 *
 * THE RISK. A model can deploy an image and hold a firmware approval, and its
 * rules choose the machines. A rule that loses a condition matches machines
 * that nobody meant. So:
 *  - a list that cannot be read must stop the rule, not shorten it, for a match
 *    and for a save;
 *  - "A and B" and "B and A" must be one rule, or the same rule is there twice;
 *  - a delete and a restore must bring every condition back, and the check for
 *    an equal rule must read all of them;
 *  - a page that posts no list must not remove one.
 *
 * WHAT THIS PINS: each of these, the limits, the grids and the dialogs.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-rule-conditions-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model rule conditions db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Exception\DuplicateKey;
use FOG\Items\HardwareModelRule;
use FOG\Items\RecycleBin;
use FOG\Router\Route;
use FOG\Util\HardwareModelAssignment;
use FOG\Util\HardwareModelMatcher;

$pdo = efdBoot('hwmcond');
$t = new FogChecks();

/**
 * The real pages, stubbed as EfdPageStub says.
 */
class RuleConditionsPage extends \FOG\Pages\HardwareModelManagement
{
    use EfdPageStub;
}
class RuleConditionsMakerPage extends \FOG\Pages\HardwareManufacturerManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'DELL INC.')");
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'Sale'), (2, 'Plain')");
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$is = static function ($source, $mode, $pattern) {
    return ['source' => $source, 'mode' => $mode, 'pattern' => $pattern];
};
$clear = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `hardwareModelRules`');
};
$stored = static function ($id) use ($pdo) {
    return $pdo->query('SELECT * FROM `hardwareModelRules` WHERE `hwrID` = ' . (int)$id)->fetch(\PDO::FETCH_ASSOC);
};
$count = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `hardwareModelRules`')->fetchColumn();
};
// Creates a rule of these conditions, the first one first. Returns its id, or
// the refusal: the code, or 'duplicate' with the fields.
$create = static function (array $conditions, $maker = 1, $model = 1) {
    $rule = (new HardwareModelRule())->plainInsert()
        ->set('modelID', $model)->set('manufacturerID', $maker);
    foreach (array_shift($conditions) as $field => $value) {
        $rule->set($field, $value);
    }
    try {
        $rule->set('conditions', $conditions)->save();
    } catch (DuplicateKey $e) {
        return 'duplicate ' . implode(',', $e->fields());
    } catch (\InvalidArgumentException $e) {
        return $e->getCode();
    }

    return (int)$rule->get('id');
};
const SAME = 'duplicate manufacturerID,source,mode,pattern,conditions';

// --- one spelling ------------------------------------------------------------------
$product = $is('sysproduct', 'exact', 'optiplex  7090');
$tag = $is('caseasset', 'prefix', 'sale');
$clear();
$id = $create([$tag, $product]);
$row = $stored($id);
$text = '[{"source":"caseasset","mode":"prefix","pattern":"SALE"}]';
$t->check(
    'the first condition by the order of the sources is in the old columns, normalized, got ' . json_encode($row),
    ['sysproduct', 'exact', 'OPTIPLEX 7090'] === [$row['hwrSource'], $row['hwrMode'], $row['hwrPattern']]
);
$t->check(
    'the others are JSON text, and the key is its SHA-256',
    $text === $row['hwrConditions'] && hash('sha256', $text) === $row['hwrConditionsKey']
);
$t->check('the same rule in the other order is a duplicate, got ' . json_encode($got = $create([$product, $tag])), SAME === $got);
$t->check('and on another model too, got ' . json_encode($got = $create([$product, $tag], 1, 2)), SAME === $got);
$one = $create([$product]);
$row = $stored($one);
$t->check('one condition is stored as before, with NULL and an empty key', is_int($one) && null === $row['hwrConditions'] && '' === $row['hwrConditionsKey']);
$t->check('one condition twice is a duplicate, got ' . json_encode($got = $create([$product])), SAME === $got);
$t->check('the same first condition with another second one is a rule of its own', is_int($create([$product, $is('caseasset', 'prefix', 'LEASE')])));
$t->check('three rules are there', 3 === $count());
foreach (['0' => 0, 'null' => null] as $label => $any) {
    $clear();
    $first = $create([$product, $tag], $any);
    $t->check(
        "any manufacturer ($label): the same rule in the other order is a duplicate",
        is_int($first) && SAME === $create([$tag, $product], $any)
    );
    $t->check(
        "any manufacturer ($label): other extras are allowed, none too, and the named one",
        is_int($create([$product, $is('sysserial', 'exact', 'S1')], $any)) && is_int($create([$product], $any))
            && is_int($create([$product, $tag], 1)) && 4 === $count()
    );
}
$clear();
$same = $create([$is('sysproduct', 'exact', '10'), $is('sysproduct', 'prefix', '10AB')]);
$t->check('two conditions on one source are allowed', is_int($same));

// --- the limits ----------------------------------------------------------------------
$clear();
$five = [
    $product, $is('sysversion', 'contains', 'GEN 3'), $is('mbproductname', 'exact', '0ABC12'),
    $is('sysserial', 'suffix', '-LAB'), $tag
];
$t->check('five conditions are stored', is_int($create($five)));
$bad = [
    'six conditions' => array_merge($five, [$is('sysproduct', 'contains', '7090')]),
    'the same condition twice' => [$product, $tag, $tag],
    'the same condition twice after the clean-up' => [$product, $is('sysproduct', 'exact', ' OptiPlex 7090 ')],
    'a second pattern under 4 characters' => [$product, $is('caseasset', 'prefix', 'SAL')],
    'a second pattern that is empty' => [$product, $is('caseasset', 'exact', ' ')],
    'a second source that does not exist' => [$product, $is('sysuuid', 'exact', 'X')],
    'a second mode that does not exist' => [$product, $is('caseasset', 'regex', 'SALE')],
    'a second pattern of 251 characters' => [$product, $is('caseasset', 'exact', str_repeat('A', 251))],
    'a second pattern that is no UTF-8' => [$product, $is('caseasset', 'exact', "AB\xff")],
    // The columns are utf8mb3. Refused in each place, so the sort decides nothing.
    'an emoji in the second pattern' => [$product, $is('caseasset', 'exact', "\u{1F600}")],
    'an emoji in the first pattern' => [$is('sysproduct', 'exact', "\u{1F600}"), $tag],
    'an emoji in the only pattern' => [$is('sysproduct', 'exact', "\u{1F600}")],
    'the same condition twice, escaped twice' => [$is('sysproduct', 'exact', '&amp;amp;LT'), $is('sysproduct', 'exact', '&amp;LT')],
    'a key that no condition has' => [$product, $tag + ['not' => true]],
    'a condition with no mode' => [$product, ['source' => 'caseasset', 'pattern' => 'SALE']],
    'a pattern that is a number' => [$product, $is('caseasset', 'exact', 1234)],
    'a condition that is text' => [$product, 'SALE']
];
foreach ($bad as $label => $conditions) {
    $got = $create($conditions);
    $t->check("$label is refused with 400 and stores nothing, got " . json_encode($got), 400 === $got && 1 === $count());
}
// "&amp;amp;amp;" loses one "amp;" in each round. Without a bound this text takes
// minutes, and an edit holds the lock of the row for that long.
$start = microtime(true);
$got = [$create([$is('sysproduct', 'exact', '&' . str_repeat('amp;', 50000))]), $create([$product, $is('caseasset', 'exact', '&' . str_repeat('amp;', 50000))])];
$took = microtime(true) - $start;
$t->check(sprintf('a long pattern of entities is refused at once, got %s in %.1f s', json_encode($got), $took), [400, 400] === $got && $took < 5);
$t->check('a pattern of 180 rounds is stored as the text that stays', is_int($got = $create([$is('sysproduct', 'exact', '&' . str_repeat('amp;', 180) . 'x')])) && '&X' === $stored($got)['hwrPattern']);
$pdo->exec('DELETE FROM `hardwareModelRules` WHERE `hwrID` = ' . (int)$got);
$start = microtime(true);
$got = $create(array_fill(0, 20000, $is('sysproduct', 'exact', '&' . str_repeat('amp;', 180))));
$took = microtime(true) - $start;
$t->check(sprintf('a list of 20000 conditions is refused at once, got %s in %.1f s', json_encode($got), $took), 400 === $got && $took < 5);
foreach (['text' => 'SALE', 'JSON text' => $text, 'true' => true, 'a number' => 5, 'one condition and no list' => $tag] as $label => $value) {
    $code = 0;
    try {
        (new HardwareModelRule())->plainInsert()->set('modelID', 1)->set('manufacturerID', 1)
            ->set('source', 'sysproduct')->set('mode', 'exact')->set('pattern', 'X')
            ->set('conditions', $value)->save();
    } catch (\InvalidArgumentException $e) {
        $code = $e->getCode();
    }
    $t->check("a list that is $label is refused with 400, got $code", 400 === $code && 1 === $count());
}
$clear();
$face = $create([$product, $is('caseasset', 'exact', "caf\u{e9} \u{20AC}/\"x\\")]);
$list = json_decode((string)$stored($face)['hwrConditions'], true);
$t->check(
    'every other character of a second pattern is stored, got ' . json_encode($list),
    [$is('caseasset', 'exact', "CAF\u{e9} \u{20AC}/\"X\\")] === $list
);
$face = $create([$is('sysproduct', 'exact', 'A'), $is('caseasset', 'exact', 'a&amp;amp;lt;b')]);
$before = $stored($face);
(new HardwareModelRule($face))->set('pattern', 'B')->save();
$t->check(
    'an edit of the first pattern does not rewrite an escaped second one, got ' . json_encode([$before['hwrConditions'], $stored($face)['hwrConditions']]),
    'B' === $stored($face)['hwrPattern'] && $before['hwrConditions'] === $stored($face)['hwrConditions']
);

// --- an edit -------------------------------------------------------------------------
$clear();
$id = $create([$product, $tag]);
$rule = new HardwareModelRule($id);
$rule->set('pattern', 'optiplex 7080')->save();
$row = $stored($id);
$t->check(
    'an edit of the first pattern keeps the others, got ' . json_encode($row),
    'OPTIPLEX 7080' === $row['hwrPattern'] && $text === $row['hwrConditions']
);
$rule->save();
$rule->set('pattern', 'optiplex 7090')->save();
$t->check('the same object saves again', 'OPTIPLEX 7090' === $stored($id)['hwrPattern'] && $text === $stored($id)['hwrConditions']);
(new HardwareModelRule($id))->set('source', 'caseasset')->set('pattern', 'Z9')->save();
$row = $stored($id);
$t->check(
    'an edit that changes the order of the conditions stores the sorted rule, got ' . json_encode($row),
    ['caseasset', 'exact', 'Z9'] === [$row['hwrSource'], $row['hwrMode'], $row['hwrPattern']] && $text === $row['hwrConditions']
);
(new HardwareModelRule($id))->set('conditions', [])->save();
$row = $stored($id);
$t->check('an empty list removes the others', null === $row['hwrConditions'] && '' === $row['hwrConditionsKey'] && 'Z9' === $row['hwrPattern']);
// Another request changes the rule between the load and the save of this one.
$clear();
$id = $create([$product, $tag]);
$late = new HardwareModelRule($id);
$version = $is('sysversion', 'contains', 'GEN 3');
(new HardwareModelRule($id))->set('conditions', [$tag, $version])->save();
$late->set('source', 'sysserial')->set('pattern', 'S1')->save();
$t->check(
    'a late edit of the first condition drops no condition that somebody added, got ' . json_encode($stored($id)),
    [$version, $is('sysserial', 'exact', 'S1'), $is('caseasset', 'prefix', 'SALE')] === HardwareModelRule::shown($stored($id))['conditions']
);
$late = new HardwareModelRule($id);
(new HardwareModelRule($id))->set('conditions', [])->save();
$late->set('manufacturerID', 0)->save();
$row = $stored($id);
$t->check(
    'a late edit of another field brings none back, got ' . json_encode($row),
    null === $row['hwrConditions'] && '' === $row['hwrConditionsKey'] && null === $row['hwrManufacturerID'] && 'sysversion' === $row['hwrSource']
);

// --- a list that cannot be read ------------------------------------------------------
$broken = [
    'cut text' => substr($text, 0, 40),
    'text that is not the one of the key' => str_replace('SALE', 'SOLD', $text),
    'an empty text' => '',
    'spaces' => '  ',
    'JSON with no condition' => '[]',
    'JSON null' => 'null',
    'no text, with a key' => null
];
foreach ($broken as $label => $value) {
    $clear();
    $id = $create([$product, $tag]);
    $pdo->prepare('UPDATE `hardwareModelRules` SET `hwrConditions` = ? WHERE `hwrID` = ?')->execute([$value, $id]);
    $before = $stored($id);
    foreach (['pattern' => 'X9', 'manufacturerID' => 0, 'order' => 1] as $field => $new) {
        $code = 0;
        try {
            (new HardwareModelRule($id))->set($field, $new)->save();
        } catch (\InvalidArgumentException $e) {
            $code = $e->getCode();
        }
        $t->check("$label: an edit of $field is refused and drops no condition, got $code", 400 === $code && $before === $stored($id));
    }
    if ('text that is not the one of the key' !== $label) {
        // A client reads null for it, and can send that back.
        $code = 0;
        try {
            (new HardwareModelRule($id))->set('conditions', null)->set('pattern', 'X9')->save();
        } catch (\InvalidArgumentException $e) {
            $code = $e->getCode();
        }
        $t->check("$label: a null does not remove it, got $code", 400 === $code && $before === $stored($id));
        $rules = array_column(HardwareModelAssignment::catalog()['rules'], 'conditions');
        $t->check(
            "$label: the matcher gets a list that it cannot read, got " . json_encode($rules),
            1 === count($rules) && null === HardwareModelMatcher::conditionList($rules[0])
                && null === HardwareModelMatcher::match('DELL INC.', ['sysproduct' => 'OPTIPLEX 7090', 'caseasset' => 'SALE1'], HardwareModelAssignment::catalog())['modelID']
        );
    }
    (new HardwareModelRule($id))->set('conditions', [$tag])->save();
    $t->check("$label: a new list makes the rule whole again", $text === $stored($id)['hwrConditions']);
    $pdo->prepare('UPDATE `hardwareModelRules` SET `hwrConditions` = ? WHERE `hwrID` = ?')->execute([$value, $id]);
    (new HardwareModelRule($id))->set('conditions', [])->save();
    $t->check(
        "$label: an empty list removes it",
        null === $stored($id)['hwrConditions'] && '' === $stored($id)['hwrConditionsKey'] && 'OPTIPLEX 7090' === $stored($id)['hwrPattern']
    );
}

// --- a host ------------------------------------------------------------------------------
$clear();
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (71, 'cond71')");
$modelOf = static function (array $inventory) use ($pdo) {
    $pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = NULL WHERE `hostID` = 71');
    HardwareModelAssignment::forHost(71, $inventory + ['sysman' => 'Dell Inc.'], 'test');

    return $pdo->query('SELECT `hostHardwareModelID` FROM `hosts` WHERE `hostID` = 71')->fetchColumn();
};
$both = $create([$product, $tag], 1, 1);
$create([$product], 1, 2);
$sale = ['sysproduct' => 'OptiPlex 7090', 'caseasset' => 'SALE-3'];
$rest = ['sysproduct' => 'OptiPlex 7090', 'caseasset' => 'LAB-3'];
$got = [$modelOf($sale), $modelOf($rest), $modelOf(['caseasset' => 'SALE-3'])];
$t->check('a host with both strings gets the model of the upper rule, the others do not, got ' . json_encode($got), [1, 2, 0] === array_map('intval', $got));
$pdo->exec("UPDATE `hardwareModelRules` SET `hwrConditions` = '[{' WHERE `hwrID` = $both");
$got = [$modelOf($sale), $modelOf($rest)];
$t->check('the upper rule with a broken list matches no host, got ' . json_encode($got), [2, 2] === array_map('intval', $got));

// --- a v2 PUT ------------------------------------------------------------------------
// Another writer can change a field between the read and the lock. So a write of
// one of the four fields has all of them that the client sent.
$with = new \ReflectionMethod(\FOG\Router\V2Handler::class, '_withSorted');
$with->setAccessible(true);
$whole = (object)($is('caseasset', 'exact', 'AAAA') + ['conditions' => [$version], 'order' => 3]);
$got = [
    (array)$with->invoke(null, 'hardwaremodelrule', $whole, (object)['pattern' => 'AAAA']),
    (array)$with->invoke(null, 'hardwaremodelrule', $whole, (object)['order' => 3]),
    (array)$with->invoke(null, 'hardwaremodelrule', (object)['pattern' => 'B', 'conditions' => null], (object)['pattern' => 'B']),
    (array)$with->invoke(null, 'host', $whole, (object)['pattern' => 'AAAA'])
];
$t->check(
    'a v2 write of one of the four fields has the others that were sent, and never a null list, got ' . json_encode($got),
    ['pattern' => 'AAAA', 'source' => 'caseasset', 'mode' => 'exact', 'conditions' => [$version]] === $got[0]
        && [['order' => 3], ['pattern' => 'B'], ['pattern' => 'AAAA']] === array_slice($got, 1)
);

// --- the pages -----------------------------------------------------------------------------
/**
 * Runs a page method. Returns [status, body, markup].
 */
$run = static function ($method, array $post = [], $id = 1, $class = RuleConditionsPage::class, $node = 'hardwaremodel') {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'cond-token';
    efdRequest($node, '', $post + ['_csrf' => 'cond-token']);
    $GLOBALS['sub'] = 'edit';
    $GLOBALS['id'] = $id;
    $page = new $class();
    ob_start();
    try {
        $page->$method();
    } catch (EfdSent $sent) {
        ob_end_clean();

        return [$sent->status, $sent->body, ''];
    }

    return [0, [], (string)ob_get_clean()];
};
$post = ['modelID' => 1, 'manufacturerID' => '1'] + $product;
$clear();
list($status, $body) = $run('addrulePost', $post + ['conditions' => json_encode([$tag])]);
// Not $id: the page reads the global of that name.
$ruleID = (int)$pdo->query('SELECT MAX(`hwrID`) FROM `hardwareModelRules`')->fetchColumn();
$t->check("addrule stores the posted conditions (status $status)", 201 === $status && $text === $stored($ruleID)['hwrConditions']);
list($status, $body) = $run('addrulePost', $tag + $post + ['conditions' => json_encode([$product])]);
$t->check("addrule: the same rule in the other order is 409 (status $status, " . json_encode($body) . ')', 409 === $status && 1 === $count());
$t->check(
    'the refusal says that the rule exists, and names no field (#3901), got ' . json_encode($body),
    'This rule already exists for this manufacturer' === ($body['error'] ?? '')
);
// false is what filter_input() gives for a field that was sent as an array.
foreach (['[', 'null', '"x"', '5', '', false, '{"source":"caseasset","mode":"prefix","pattern":"SALE"}'] as $sent) {
    list($status) = $run('addrulePost', ['pattern' => 'OTHER', 'conditions' => $sent] + $post);
    $t->check('addrule: conditions of ' . json_encode($sent) . " is 400 (status $status)", 400 === $status && 1 === $count());
}
$edit = ['ruleID' => $ruleID] + $post;
$three = [$is('sysversion', 'contains', 'GEN 3'), $tag];
list($status) = $run('editrulePost', $edit + ['conditions' => json_encode($three)]);
$t->check(
    "editrule stores three conditions (status $status)",
    200 === $status && 3 === count(HardwareModelRule::shown($stored($ruleID))['conditions'])
);
$whole = $stored($ruleID);
list($status) = $run('editrulePost', $edit);
$t->check("editrule with no list keeps the conditions (status $status)", 200 === $status && $whole === $stored($ruleID));
list($status) = $run('editrulePost', $edit + ['conditions' => json_encode(array_merge($three, $three))]);
$t->check("editrule: seven conditions is 400 and changes nothing (status $status)", 400 === $status && $whole === $stored($ruleID));

$sentence = 'System product: Equals "OPTIPLEX 7090" AND System version: Contains "GEN 3" AND Asset tag: Starts with "SALE"';
list(, $body) = $run('getRuleList');
$t->check(
    'the Rules tab has one row for the rule, its conditions joined by AND, got ' . json_encode($body),
    [$sentence] === array_column($body['data'], 'text')
        && [
            $is('sysproduct', 'exact', 'OPTIPLEX 7090'), $is('sysversion', 'contains', 'GEN 3'), $is('caseasset', 'prefix', 'SALE')
        ] === $body['data'][0]['conditions']
);
list(, $body) = $run('getRuleList', [], 1, RuleConditionsMakerPage::class, 'hardwaremanufacturer');
$t->check('the page of the manufacturer has the same text, got ' . json_encode($body), [$sentence] === array_column($body['data'], 'text'));
$rowsOf = static function ($html) {
    return 1 === preg_match('/data-rows="([^"]*)"/', $html, $m)
        ? (array)json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true)
        : [];
};
list(, , $html) = $run('ruleorder');
$t->check('and so has the Rule order page', [$sentence] === array_column($rowsOf($html), 'text'));
$pdo->exec("UPDATE `hardwareModelRules` SET `hwrConditions` = '[{' WHERE `hwrID` = $ruleID");
list(, $body) = $run('getRuleList');
$t->check(
    'a list that cannot be read is named in the grid, got ' . json_encode($body['data'][0]['text']),
    'System product: Equals "OPTIPLEX 7090" AND conditions that FOG cannot read, so this rule matches no computer'
        === $body['data'][0]['text']
);
$others = array_slice($body['data'][0]['conditions'], 1);
list($status) = $run('editrulePost', $edit + ['conditions' => json_encode($others)]);
$t->check(
    "its dialog has an empty condition, which the save refuses (status $status, " . json_encode($others) . ')',
    400 === $status && '[{' === $stored($ruleID)['hwrConditions']
);

// --- a delete and a restore ------------------------------------------------------------------
$pdo->exec(
    'ALTER TABLE `hardwareModelRules` ADD CONSTRAINT `fk_hardwareModelRules_hwrModelID` FOREIGN KEY (`hwrModelID`)'
    . ' REFERENCES `hardwareModels` (`hwmID`) ON DELETE CASCADE'
);
$restore = static function ($type) use ($pdo) {
    $entry = (int)$pdo->query("SELECT MAX(`doID`) FROM `deletedObjects` WHERE `doType` = '$type'")->fetchColumn();

    return RecycleBin::changeObject($entry, true);
};
$columns = static function ($id) use ($stored) {
    $row = $stored($id);

    // A restored rule goes to the end of the list (#3829).
    return is_array($row) ? array_diff_key($row, ['hwrOrder' => 0]) : $row;
};
$clear();
$named = $create([$product, $tag], 1);
$any = $create([$product, $tag], 0);
$before = [$columns($named), $columns($any)];
Route::deletemass('hardwaremodel', ['id' => [1]]);
$t->check('the delete of the model takes its rules', 0 === $count());
$report = $restore('hardwaremodel');
$t->check(
    'a restored model has its rules with every condition, got ' . json_encode([$report['skipped'], $columns($named)]),
    [] === $report['skipped'] && $before === [$columns($named), $columns($any)]
);
Route::deletemass('hardwaremodel', ['id' => [1]]);
$create([$product, $is('caseasset', 'prefix', 'LEASE')], 0, 2);
$create([$product], 0, 2);
$report = $restore('hardwaremodel');
$t->check(
    'a rule of any with the same first condition and other extras does not stop the restore, got ' . json_encode($report['skipped']),
    [] === $report['skipped'] && $before === [$columns($named), $columns($any)]
);
Route::deletemass('hardwaremodel', ['id' => [1]]);
$create([$tag, $product], 0, 2);
$report = $restore('hardwaremodel');
$t->check(
    'a rule of any with the same conditions does, and only for that rule, got ' . json_encode($report['skipped']),
    ['duplicate'] === array_column($report['skipped'], 'reason') && [$any] === array_column($report['skipped'], 'id')
        && $before[0] === $columns($named) && false === $columns($any)
);

$t->finish();
