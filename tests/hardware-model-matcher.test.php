<?php
/**
 * HardwareModelMatcher finds the model of a machine from its SMBIOS strings
 * (#2651, ADR 0056 D3 to D5).
 *
 * THE RISK. The model of a host is chosen by strings the machine reports. A
 * matcher that depends on the order of the rules, that lets a wildcard beat
 * an exact rule, that treats `%` as a wildcard, or that reads another
 * manufacturer's rules, gives a host the wrong model without any error. Unit
 * 2 hangs a firmware policy on the model.
 *
 * WHAT THIS PINS, with no database:
 *  - normalize(): entities decoded, trimmed, one space, ASCII upper case, a
 *    multibyte character kept;
 *  - the manufacturer resolves by name or alias, and only its rules apply;
 *  - exact beats wildcard; ties across two models are ambiguous; the same
 *    model twice is not;
 *  - each source, each mode, a blank read, `%` and `_` as literals;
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
        // Two models match the same wildcard.
        ['model' => 20, 'manufacturer' => 1, 'source' => 'sysversion', 'mode' => 'contains', 'pattern' => 'YOGA'],
        ['model' => 21, 'manufacturer' => 1, 'source' => 'sysversion', 'mode' => 'contains', 'pattern' => 'YOGA 9'],
        // Two models match the same exact value.
        ['model' => 22, 'manufacturer' => 1, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => 'TWIN'],
        ['model' => 23, 'manufacturer' => 1, 'source' => 'sysversion', 'mode' => 'exact', 'pattern' => 'TWIN'],
        // The same product text under another manufacturer.
        ['model' => 30, 'manufacturer' => 2, 'source' => 'sysproduct', 'mode' => 'exact', 'pattern' => '20L9'],
        ['model' => 31, 'manufacturer' => 2, 'source' => 'sysversion', 'mode' => 'exact', 'pattern' => 'ThinkPad T580'],
    ],
];
$answer = function ($man, array $src) use ($catalog) {
    return M::match($man, $src, $catalog);
};

$r = $answer('LENOVO', ['sysversion' => 'ThinkPad T580']);
$t->check('an exact rule beats a prefix rule that also matches', 10 === $r['modelID'] && M::MATCHED === $r['reason']);
$r = $answer('LENOVO', ['sysversion' => 'ThinkPad T490']);
$t->check('a prefix rule matches when no exact rule does', 11 === $r['modelID']);
$r = $answer('lenovo', ['sysversion' => '  thinkpad   t580 ']);
$t->check('case and white space do not matter', 10 === $r['modelID']);
$r = $answer('LENOVO GROUP LIMITED', ['sysversion' => 'ThinkPad T580']);
$t->check('an alias resolves the manufacturer', 10 === $r['modelID']);
$r = $answer('Lenovo Group Limited', ['sysversion' => 'ThinkPad T580']);
$t->check('an alias matches in any case', 10 === $r['modelID']);
$r = $answer('LENOVO', ['sysproduct' => '20L9CTO1WW']);
$t->check('the sysproduct source is read', 12 === $r['modelID']);
$r = $answer('LENOVO', ['sysproduct' => '20L8XYZ']);
$t->check('two rules of the same model are not ambiguous', 12 === $r['modelID'] && [] === $r['candidates']);
$r = $answer('LENOVO', ['mbproductname' => '20L9 T580 Board']);
$t->check('the mbproductname source is read, with a suffix rule', 13 === $r['modelID']);
$r = $answer('LENOVO', ['sysproduct' => 'A 100%_X B']);
$t->check('% and _ in a pattern are literal characters', 14 === $r['modelID']);
$r = $answer('LENOVO', ['sysproduct' => 'A 100ZZX B']);
$t->check('a % and an _ match no other character', null === $r['modelID'] && M::NO_RULE === $r['reason']);
$r = $answer('LENOVO', ['sysproduct' => '20l9x', 'sysversion' => 'ThinkPad T580']);
$t->check('a rule on another source does not read this source', 10 === $r['modelID']);
$r = $answer('LENOVO', ['sysversion' => 'Yoga 9i']);
$t->check('two models on one wildcard tier are ambiguous', null === $r['modelID'] && M::AMBIGUOUS === $r['reason'] && [20, 21] === $r['candidates']);
$r = $answer('LENOVO', ['sysproduct' => 'TWIN', 'sysversion' => 'TWIN']);
$t->check('two models on one exact tier are ambiguous', null === $r['modelID'] && M::AMBIGUOUS === $r['reason'] && [22, 23] === $r['candidates']);
$r = $answer('Dell Inc.', ['sysproduct' => '20L9', 'sysversion' => 'ThinkPad T580']);
$t->check('another manufacturer applies only its own rules, and two exact models tie', M::AMBIGUOUS === $r['reason'] && [30, 31] === $r['candidates']);
$r = $answer('Dell Inc.', ['sysproduct' => '20L9']);
$t->check('a Lenovo product string under Dell gives the Dell model', 30 === $r['modelID']);
$r = $answer('Acme Corp', ['sysproduct' => '20L9']);
$t->check('an unknown manufacturer gives no model', null === $r['modelID'] && M::NO_MANUFACTURER === $r['reason']);
$r = $answer('', ['sysproduct' => '20L9']);
$t->check('a blank sysman with other strings is an unknown manufacturer', M::NO_MANUFACTURER === $r['reason']);
$r = $answer('LENOVO', ['sysversion' => 'Something else']);
$t->check('no rule gives no model', null === $r['modelID'] && M::NO_RULE === $r['reason']);
$r = $answer('', []);
$t->check('four blank strings are blank', M::BLANK === $r['reason'] && null === $r['modelID']);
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
        $anyRule(62, 'sysproduct', 'exact', 'TIE', 1),
        $anyRule(63, 'sysversion', 'exact', 'TIE', 1),
        $anyRule(64, 'sysproduct', 'exact', 'TIE'),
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
$t->check('a wildcard rule of its own manufacturer beats an exact rule of any', 60 === $r['modelID']);
$r = $any('Acme', ['sysproduct' => 'OWNWILD 1']);
$t->check('an unknown manufacturer reaches a rule of any', 61 === $r['modelID'] && M::MATCHED === $r['reason']);
$r = $any('', ['sysproduct' => 'OWNWILD 1']);
$t->check('a blank manufacturer reaches a rule of any', 61 === $r['modelID']);
$r = $any('LENOVO', ['sysproduct' => 'TIE', 'sysversion' => 'TIE']);
$t->check(
    'an ambiguous first try stays ambiguous, whatever a rule of any says',
    null === $r['modelID'] && M::AMBIGUOUS === $r['reason'] && [62, 63] === $r['candidates']
);
$r = $any('LENOVO', ['sysproduct' => 'any exact']);
$t->check('a known manufacturer with no rule that matches reaches a rule of any', 65 === $r['modelID']);
$t->check('an exact rule of any beats a wildcard rule of any', 65 === $any('Acme', ['sysproduct' => 'ANY EXACT'])['modelID']);
$r = $any('Acme', ['sysproduct' => 'ANY ONE', 'sysversion' => 'ANY TWO']);
$t->check('two models on one tier of any are ambiguous', null === $r['modelID'] && M::AMBIGUOUS === $r['reason'] && [66, 67] === $r['candidates']);
$t->check('no match in either try keeps the reason of the first: no rule', M::NO_RULE === $any('LENOVO', ['sysproduct' => 'ZZZ'])['reason']);
$t->check('no match in either try keeps the reason of the first: no manufacturer', M::NO_MANUFACTURER === $any('Acme', ['sysproduct' => 'ZZZ'])['reason']);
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

// --- the rule refusals --------------------------------------------------------
$t->check('a good exact rule is not refused', null === M::ruleRefusal('sysproduct', 'exact', 'X1'));
$t->check('an exact pattern under 4 characters is allowed', null === M::ruleRefusal('sysversion', 'exact', 'T4'));
$t->check('a 4 character prefix is allowed', null === M::ruleRefusal('sysproduct', 'prefix', '20L9'));
$t->check('a 3 character prefix is refused', null !== M::ruleRefusal('sysproduct', 'prefix', '20L'));
$t->check('a 3 character suffix is refused', null !== M::ruleRefusal('sysproduct', 'suffix', '580'));
$t->check('a 3 character contains is refused', null !== M::ruleRefusal('sysproduct', 'contains', 'T58'));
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
