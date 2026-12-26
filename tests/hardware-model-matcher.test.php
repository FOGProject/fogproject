<?php
/**
 * HardwareModelMatcher finds the model of a machine from its SMBIOS strings
 * (#2651, ADR 0056 D3 to D5). The rules are one list, and the first that
 * matches wins (#3829).
 *
 * THE RISK. The model of a host is chosen by strings the machine reports. A
 * matcher that ranks one rule over another, that goes on after a match, that
 * treats `%` as a wildcard, or that reads another manufacturer's rules, gives
 * a host the wrong model without any error. Unit 2 hangs a firmware policy on
 * the model.
 *
 * WHAT THIS PINS, with no database:
 *  - normalize(): entities decoded, trimmed, one space, ASCII upper case, a
 *    multibyte character kept;
 *  - the manufacturer resolves by name or alias, and only its rules apply;
 *  - the first match wins, whatever the mode and the manufacturer of the
 *    rules below it;
 *  - each source, each mode, a blank read, `%` and `_` as literals;
 *  - a rule with several conditions matches only when all of them do, and one
 *    whose list cannot be read never does (#3828);
 *  - ruleRefusal(): unknown source or mode, an empty pattern, and a wildcard
 *    pattern under 4 characters.
 *
 * Usage: php tests/hardware-model-matcher.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Util\HardwareModelMatcher as M;

FogTestHarness::boot('hardware-model-matcher');
$t = new FogChecks();

// --- normalize ---------------------------------------------------------------
$t->check('normalize upper-cases ASCII', 'THINKPAD T580' === M::normalize('ThinkPad t580'));
$t->check('normalize trims', 'A B' === M::normalize("  a b \n"));
$t->check('normalize folds a run of white space to one space', 'A B C' === M::normalize("a \t  b\n c"));
$t->check('normalize decodes &amp;', 'AT&T LAPTOP' === M::normalize('AT&amp;T Laptop'));
$t->check('normalize decodes a quote entity', "O'BRIEN" === M::normalize('O&#039;Brien'));
$t->check('normalize keeps a multibyte character as it is', "\u{00e9}COLE" === M::normalize("\u{00e9}cole"));
$t->check('normalize folds the no-break space an entity gives', 'A B' === M::normalize('a&nbsp;b'));
$t->check('normalize of an empty string is empty', '' === M::normalize('   '));

// --- the catalog -------------------------------------------------------------
$catalog = [
    'manufacturers' => [
        1 => ['name' => 'LENOVO', 'aliases' => ['LENOVO GROUP LIMITED']],
        2 => ['name' => 'Dell Inc.', 'aliases' => []],
    ],
    'rules' => [
        // Model 10 T580 and model 11 T-series, both of Lenovo.
        ['model' => 10, 'manufacturer' => 1, 'source' => 'sysversion', 'mode' => 'exact', 'pattern' => 'ThinkPad T580'],
        ['model' => 11, 'manufacturer' => 1, 'source' => 'sysversion', 'mode' => 'prefix', 'pattern' => 'ThinkPad T'],
        ['model' => 12, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'prefix', 'pattern' => '20L9'],
        ['model' => 12, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'prefix', 'pattern' => '20L8'],
        ['model' => 13, 'manufacturer' => 1, 'source' => 'mbproductname', 'mode' => 'suffix', 'pattern' => 'T580 BOARD'],
        ['model' => 14, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'contains', 'pattern' => '100%_X'],
        // Two models match the same wildcard. The second has the lower id.
        ['model' => 21, 'manufacturer' => 1, 'source' => 'sysversion', 'mode' => 'contains', 'pattern' => 'YOGA'],
        ['model' => 20, 'manufacturer' => 1, 'source' => 'sysversion', 'mode' => 'contains', 'pattern' => 'YOGA 9'],
        // The same product text under another manufacturer.
        ['model' => 30, 'manufacturer' => 2, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => '20L9'],
        ['model' => 31, 'manufacturer' => 2, 'source' => 'sysversion', 'mode' => 'exact', 'pattern' => 'ThinkPad T580'],
    ],
];
$answer = function ($man, array $src) use ($catalog) {
    return M::match($man, $src, $catalog);
};

$r = $answer('LENOVO', ['sysversion' => 'ThinkPad T580']);
$t->check('the first of two rules that match wins', 10 === $r['modelID'] && M::MATCHED === $r['reason']);
$r = $answer('LENOVO', ['sysversion' => 'ThinkPad T490']);
$t->check('a rule lower in the list matches when none above it does', 11 === $r['modelID']);
$r = $answer('lenovo', ['sysversion' => '  thinkpad   t580 ']);
$t->check('case and white space do not matter', 10 === $r['modelID']);
$r = $answer('LENOVO GROUP LIMITED', ['sysversion' => 'ThinkPad T580']);
$t->check('an alias resolves the manufacturer', 10 === $r['modelID']);
$r = $answer('Lenovo Group Limited', ['sysversion' => 'ThinkPad T580']);
$t->check('an alias matches in any case', 10 === $r['modelID']);
$r = $answer('LENOVO', ['sysproduct' => '20L9CTO1WW']);
$t->check('the sysproduct source is read', 12 === $r['modelID']);
$r = $answer('LENOVO', ['sysproduct' => '20L8XYZ']);
$t->check('the second rule of a model gives the model too', 12 === $r['modelID']);
$r = $answer('LENOVO', ['mbproductname' => '20L9 T580 Board']);
$t->check('the mbproductname source is read, with a suffix rule', 13 === $r['modelID']);
$r = $answer('LENOVO', ['sysproduct' => 'A 100%_X B']);
$t->check('% and _ in a pattern are literal characters', 14 === $r['modelID']);
$r = $answer('LENOVO', ['sysproduct' => 'A 100ZZX B']);
$t->check('a % and an _ match no other character', null === $r['modelID'] && M::NO_RULE === $r['reason']);
$r = $answer('LENOVO', ['sysproduct' => '20l9x', 'sysversion' => 'ThinkPad T580']);
$t->check('a rule on another source does not read this source', 10 === $r['modelID']);
$r = $answer('LENOVO', ['sysversion' => 'Yoga 9i']);
$t->check('two models that match give the first, not none', ['modelID' => 21, 'reason' => M::MATCHED] === $r);
$r = $answer('Dell Inc.', ['sysproduct' => '20L9', 'sysversion' => 'ThinkPad T580']);
$t->check('another manufacturer applies only its own rules', 30 === $r['modelID']);

// The same rules in another order (#3829). Nothing but the order decides.
$list = static function (array $rules, array $src, $man = 'LENOVO') use ($catalog) {
    return M::match($man, $src, ['rules' => $rules] + $catalog);
};
$exact = ['model' => 1, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'T580'];
$product = ['sysproduct' => 'T580', 'sysserial' => 'LAB-7'];
foreach (['prefix', 'suffix', 'contains'] as $mode) {
    $wild = ['model' => 2, 'mode' => $mode] + $exact;
    $t->check("a $mode rule wins over an Equals rule below it", 2 === $list([$wild, $exact], $product)['modelID']);
    $t->check("an Equals rule wins over a $mode rule below it", 1 === $list([$exact, $wild], $product)['modelID']);
}
$anyMaker = ['model' => 3, 'manufacturer' => null] + $exact;
$t->check('a rule of any manufacturer wins over a named one below it', 3 === $list([$anyMaker, $exact], $product)['modelID']);
$t->check('a named rule wins over a rule of any manufacturer below it', 1 === $list([$exact, $anyMaker], $product)['modelID']);
$anyWild = ['mode' => 'prefix'] + $anyMaker;
$t->check('any manufacturer and a wildcard, on top of a named Equals rule', 3 === $list([$anyWild, $exact], $product)['modelID']);
$lab = ['model' => 4, 'manufacturer' => 1, 'source' => 'sysserial', 'mode' => 'prefix', 'pattern' => 'LAB-'];
$t->check(
    'a rule for lab machines above the general rule of the product takes them, and leaves the others',
    [4, 1] === [
        $list([$lab, $exact], $product)['modelID'],
        $list([$lab, $exact], ['sysproduct' => 'T580', 'sysserial' => 'X-1'])['modelID']
    ]
);
$other = ['model' => 5, 'manufacturer' => 2] + $exact;
$t->check('a rule of another manufacturer on top is passed over', 1 === $list([$other, $exact], $product)['modelID']);
$t->check('the keys of the list do not matter, only its order', 2 === $list([9 => ['model' => 2] + $exact, 1 => $exact], $product)['modelID']);
$r = $answer('Dell Inc.', ['sysproduct' => '20L9']);
$t->check('a Lenovo product string under Dell gives the Dell model', 30 === $r['modelID']);
$r = $answer('Acme Corp', ['sysproduct' => '20L9']);
$t->check('an unknown manufacturer gives no model', null === $r['modelID'] && M::NO_MANUFACTURER === $r['reason']);
$r = $answer('', ['sysproduct' => '20L9']);
$t->check('a blank sysman with other strings is an unknown manufacturer', M::NO_MANUFACTURER === $r['reason']);
$r = $answer('LENOVO', ['sysversion' => 'Something else']);
$t->check('no rule gives no model', null === $r['modelID'] && M::NO_RULE === $r['reason']);
$r = $answer('', []);
$t->check('four blank strings are blank', ['modelID' => null, 'reason' => M::BLANK] === $r);
$r = $answer('  ', ['sysproduct' => ' ', 'sysversion' => '&nbsp;', 'mbproductname' => "\t"]);
$t->check('white space and an empty entity are blank too', M::BLANK === $r['reason']);
$r = $answer('LENOVO', ['sysversion' => 'ThinkPad T580&amp;']);
$t->check('an entity in the value is decoded before the compare', 11 === $r['modelID']);
$withAmp = [
    'manufacturers' => [1 => ['name' => 'AT&T', 'aliases' => []]],
    'rules' => [['model' => 40, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'A&B']],
];
$r = M::match('AT&amp;T', ['sysproduct' => 'a&amp;b'], $withAmp);
$t->check('&amp; in the manufacturer and the value is decoded', 40 === $r['modelID']);
$r = M::match('AT&T', ['sysproduct' => 'A&B'], ['manufacturers' => [], 'rules' => []]);
$t->check('an empty catalog gives no manufacturer', M::NO_MANUFACTURER === $r['reason']);
$empty = [
    'manufacturers' => [1 => ['name' => 'X', 'aliases' => []]],
    'rules' => [['model' => 50, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'contains', 'pattern' => '']],
];
$r = M::match('X', ['sysproduct' => 'anything'], $empty);
$t->check('an empty pattern never matches', null === $r['modelID']);
$r = M::match('X', ['sysproduct' => ''], [
    'manufacturers' => [1 => ['name' => 'X', 'aliases' => []]],
    'rules' => [['model' => 51, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => '']],
]);
$t->check('an empty value never matches an empty pattern', null === $r['modelID']);
$r = M::match('X', ['sysproduct' => 'AB'], [
    'manufacturers' => [1 => ['name' => 'X', 'aliases' => []]],
    'rules' => [['model' => 52, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'suffix', 'pattern' => 'ABCD']],
]);
$t->check('a suffix longer than the value does not match', null === $r['modelID']);

// --- rules of any manufacturer, serial number and asset tag (#3584) ----------
$anyRule = static function ($model, $source, $mode, $pattern, $maker = null) {
    return ['model' => $model, 'manufacturer' => $maker, 'source' => $source, 'mode' => $mode, 'pattern' => $pattern];
};
$anyCatalog = [
    'manufacturers' => [1 => ['name' => 'LENOVO', 'aliases' => []]],
    'rules' => [
        $anyRule(60, 'sysproduct', 'prefix', 'OWNWILD', 1),
        $anyRule(61, 'sysproduct', 'exact', 'OWNWILD 1'),
        $anyRule(65, 'sysproduct', 'exact', 'ANY EXACT'),
        $anyRule(66, 'sysproduct', 'prefix', 'ANY '),
        $anyRule(67, 'sysversion', 'prefix', 'ANY '),
        $anyRule(68, 'sysserial', 'exact', 'SER-1'),
        $anyRule(69, 'caseasset', 'prefix', 'LAB-'),
        $anyRule(70, 'sysserial', 'exact', 'SER-2', 1),
        $anyRule(71, 'sysproduct', 'exact', 'STRAY ZERO', 0),
    ],
];
$any = static function ($man, array $src) use ($anyCatalog) {
    return M::match($man, $src, $anyCatalog);
};
$r = $any('LENOVO', ['sysproduct' => 'OWNWILD 1']);
$t->check('a rule of its own manufacturer wins when it is above a rule of any', 60 === $r['modelID']);
$r = $any('Acme', ['sysproduct' => 'OWNWILD 1']);
$t->check('an unknown manufacturer reaches a rule of any', 61 === $r['modelID'] && M::MATCHED === $r['reason']);
$r = $any('', ['sysproduct' => 'OWNWILD 1']);
$t->check('a blank manufacturer reaches a rule of any', 61 === $r['modelID']);
$r = $any('LENOVO', ['sysproduct' => 'any exact']);
$t->check('a known manufacturer with no rule that matches reaches a rule of any', 65 === $r['modelID']);
$r = $any('Acme', ['sysproduct' => 'ANY ONE', 'sysversion' => 'ANY TWO']);
$t->check('two rules of any that match give the first', 66 === $r['modelID']);
$t->check('no match for a manufacturer in the catalog is no rule', M::NO_RULE === $any('LENOVO', ['sysproduct' => 'ZZZ'])['reason']);
$t->check('no match for another manufacturer is no manufacturer', M::NO_MANUFACTURER === $any('Acme', ['sysproduct' => 'ZZZ'])['reason']);
$t->check('the serial number is matched', 68 === $any('Acme', ['sysproduct' => 'X', 'sysserial' => 'ser-1'])['modelID']);
$t->check('the asset tag is matched', 69 === $any('LENOVO', ['sysproduct' => 'X', 'caseasset' => 'Lab-0042'])['modelID']);
$t->check('a rule of the manufacturer reads the serial number too', 70 === $any('LENOVO', ['sysproduct' => 'X', 'sysserial' => 'SER-2'])['modelID']);
$t->check('that rule does not match another manufacturer', null === $any('Acme', ['sysproduct' => 'X', 'sysserial' => 'SER-2'])['modelID']);
$t->check(
    'blank model strings are blank with a serial number no rule matches',
    M::BLANK === $any('', ['sysserial' => 'SER-9', 'caseasset' => 'A'])['reason']
);
$t->check('a rule of any matches a serial number beside blank model strings', 68 === $any('', ['sysserial' => 'SER-1'])['modelID']);
$t->check('four blank strings and no serial number are blank', M::BLANK === $any('', [])['reason']);
$r = $any('Acme', ['sysproduct' => 'STRAY ZERO']);
$t->check('a stored manufacturer of 0 is not any manufacturer', null === $r['modelID'] && M::NO_MANUFACTURER === $r['reason']);

// --- several conditions in one rule (#3828) ------------------------------------
$is = static function ($source, $mode, $pattern) {
    return ['source' => $source, 'mode' => $mode, 'pattern' => $pattern];
};
$tag = $is('caseasset', 'prefix', 'SALE');
$two = ['model' => 6, 'conditions' => (string)json_encode([$tag])] + $exact;
$sale = $product + ['caseasset' => 'sale-17'];
$t->check('a rule matches when all of its conditions do', 6 === $list([$two], $sale)['modelID']);
foreach (
    [
        'only the first matches' => ['sysproduct' => 'T580', 'caseasset' => 'LAB-1'],
        'only the second matches' => ['sysproduct' => 'T490', 'caseasset' => 'SALE-1'],
        'none matches' => ['sysproduct' => 'T490', 'caseasset' => 'LAB-1'],
        'the machine has no value for the second' => ['sysproduct' => 'T580'],
        'the value for the second is blank' => ['sysproduct' => 'T580', 'caseasset' => ' ']
    ] as $label => $machine
) {
    $t->check("a rule with two conditions: $label, no match", M::NO_RULE === $list([$two], $machine)['reason']);
}
$t->check('two conditions above one: the upper rule wins', 6 === $list([$two, $exact], $sale)['modelID']);
$t->check('one condition above two: the upper rule wins', 1 === $list([$exact, $two], $sale)['modelID']);
$t->check('the machine that misses a condition gets the rule below', 1 === $list([$two, $exact], $product)['modelID']);
$t->check(
    'the list may be decoded already',
    6 === $list([['conditions' => [$tag]] + $two], $sale)['modelID']
        && null === $list([['conditions' => [$tag]] + $two], $product)['modelID']
);
$many = [
    'model' => 7,
    'conditions' => (string)json_encode([
        $is('sysproduct', 'suffix', '7090'), $is('sysversion', 'contains', 'GEN 3'),
        $is('mbproductname', 'exact', '0ABC12'), $tag
    ])
] + ['mode' => 'prefix', 'pattern' => 'OPTIPLEX'] + $exact;
$machine = [
    'sysproduct' => 'OptiPlex  7090', 'sysversion' => 'Rev Gen 3 b', 'mbproductname' => '0abc12', 'caseasset' => 'SALE 1'
];
$t->check('five conditions, two of them on one source', 7 === $list([$many], $machine)['modelID']);
foreach (
    ['sysproduct' => 'OptiPlex 7090 Ultra', 'sysversion' => 'Gen 4', 'mbproductname' => '0ABC123', 'caseasset' => 'X SALE'] as $source => $value
) {
    $t->check("five conditions: $source alone does not match", null === $list([$many], [$source => $value] + $machine)['modelID']);
}
foreach (
    [
        'text that is no JSON' => '[{"source":"caseasset"',
        'an empty text' => '',
        'the JSON null' => 'null',
        'an empty list' => '[]',
        'one object and no list' => (string)json_encode($tag),
        'a list of text' => '["SALE"]',
        'a condition with no pattern' => '[{"source":"caseasset","mode":"prefix"}]',
        'a pattern that is a number' => '[{"source":"caseasset","mode":"prefix","pattern":1234}]',
        'a key that this release does not know' => (string)json_encode([$tag + ['not' => true]]),
        'a source that this release does not know' => (string)json_encode([$is('sysuuid', 'prefix', 'SALE')]),
        'a mode that this release does not know' => (string)json_encode([$is('caseasset', 'regex', 'SALE')]),
        'an empty pattern' => (string)json_encode([$is('caseasset', 'prefix', '')]),
        'false' => false
    ] as $label => $broken
) {
    $t->check(
        "other conditions that are $label: the rule never matches, and the next one does",
        1 === $list([['conditions' => $broken] + $two, $exact], $sale)['modelID']
    );
}
$t->check('NULL is no other condition', 6 === $list([['conditions' => null] + $two], $product)['modelID']);
$ofDell = ['model' => 8, 'manufacturer' => 2] + $two;
$t->check('the manufacturer still decides which rules apply', null === $list([$ofDell], $sale)['modelID']);

// --- the list of conditions as a save has it ------------------------------------
$sorted = [
    $is('sysproduct', 'exact', 'X'), $is('sysproduct', 'prefix', '1E10'), $is('sysproduct', 'prefix', '1E9A'),
    $is('mbproductname', 'exact', 'A'), $is('caseasset', 'contains', 'AAAA')
];
$t->check('conditions sort by source, mode and pattern', $sorted === M::sortConditions(array_reverse($sorted)));
$numbers = [$is('sysproduct', 'exact', '10'), $is('sysproduct', 'exact', '1E1')];
$t->check('two patterns that are equal as numbers still have one order', $numbers === M::sortConditions(array_reverse($numbers)));
$t->check('five conditions are usable, two of them on one source', null === M::conditionsRefusal($sorted));
$t->check('six are refused', null !== M::conditionsRefusal(array_merge($sorted, [$is('sysserial', 'exact', 'S')])));
$t->check('the same condition twice is refused', null !== M::conditionsRefusal([$tag, $sorted[0], $tag]));
foreach (['an emoji' => "\u{1F600}", 'text that is no UTF-8' => "AB\xff"] as $label => $pattern) {
    $t->check(
        "$label is refused in each place",
        null !== M::conditionsRefusal([$is('sysproduct', 'exact', $pattern)])
            && null !== M::conditionsRefusal([$tag, $is('sysproduct', 'exact', $pattern)])
    );
}
$t->check('a short pattern is refused after the first condition too', null !== M::conditionsRefusal([$tag, $is('sysserial', 'suffix', 'ABC')]));
$t->check('the objects of a REST body are a list too', [$tag] === M::conditionList([(object)$tag]));
$t->check('the keys may come in any order', [$tag] === M::conditionList([array_reverse($tag, true)]));
$t->check('a list with keys of its own is no list', null === M::conditionList([1 => $tag]));

// --- the rule refusals --------------------------------------------------------
$t->check('a good exact rule is not refused', null === M::ruleRefusal('sysproduct', 'exact', 'X1'));
$t->check('an exact pattern under 4 characters is allowed', null === M::ruleRefusal('sysversion', 'exact', 'T4'));
$t->check('a 4 character prefix is allowed', null === M::ruleRefusal('sysproduct', 'prefix', '20L9'));
$t->check('a 3 character prefix is refused', null !== M::ruleRefusal('sysproduct', 'prefix', '20L'));
$t->check('a 3 character suffix is refused', null !== M::ruleRefusal('sysproduct', 'suffix', '580'));
$t->check('a 3 character contains is refused', null !== M::ruleRefusal('sysproduct', 'contains', 'T58'));
foreach (['prefix' => '20L', 'suffix' => '580', 'contains' => 'T58'] as $mode => $short) {
    $t->check(
        "the refusal of a short $mode uses the words of the dialog, and the API values (#3901)",
        'A pattern for Starts with (prefix), Ends with (suffix) or Contains needs at least 4 characters.'
            === M::ruleRefusal('sysproduct', $mode, $short)
    );
}
$t->check('an unknown source is refused', null !== M::ruleRefusal('sysuuid', 'exact', 'X1'));
$t->check(
    'the serial number and the asset tag are sources',
    null === M::ruleRefusal('sysserial', 'exact', 'X1') && null === M::ruleRefusal('caseasset', 'exact', 'X1')
);
$t->check('an unknown mode is refused', null !== M::ruleRefusal('sysproduct', 'regex', 'X1'));
$t->check('an empty pattern is refused', null !== M::ruleRefusal('sysproduct', 'exact', ''));
$t->check('a pattern over 250 characters is refused', null !== M::ruleRefusal('sysproduct', 'exact', str_repeat('A', 251)));

// --- the shared name check: trimmed, not empty, 250 characters ---------------
$euro = "\u{20ac}";
$t->check('a name is refused when empty', 'E' === M::nameRefusal('', 'E', 'L'));
$t->check('a name is refused when only white space', 'E' === M::nameRefusal("  \t", 'E', 'L'));
$t->check('a name of 100 three-byte characters (300 bytes) is accepted', null === M::nameRefusal(str_repeat($euro, 100), 'E', 'L'));
$t->check('a name of 250 characters is accepted', null === M::nameRefusal(str_repeat($euro, 250), 'E', 'L'));
$t->check('a name of 251 characters is refused', 'L' === M::nameRefusal(str_repeat($euro, 251), 'E', 'L'));
$t->check('the white space at the ends does not count', null === M::nameRefusal(' ' . str_repeat('a', 250) . ' ', 'E', 'L'));

// --- the id clean-up ---------------------------------------------------------
$t->check('positiveIDs keeps positive integers only', [3, 7] === M::positiveIDs(['3', 0, -2, 'x', 7.0]));

$t->finish();
