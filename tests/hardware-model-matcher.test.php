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

// --- the rule refusals --------------------------------------------------------
$t->check('a good exact rule is not refused', null === M::ruleRefusal('sysproduct', 'exact', 'X1'));
$t->check('an exact pattern under 4 characters is allowed', null === M::ruleRefusal('sysversion', 'exact', 'T4'));
$t->check('a 4 character prefix is allowed', null === M::ruleRefusal('sysproduct', 'prefix', '20L9'));
$t->check('a 3 character prefix is refused', null !== M::ruleRefusal('sysproduct', 'prefix', '20L'));
$t->check('a 3 character suffix is refused', null !== M::ruleRefusal('sysproduct', 'suffix', '580'));
$t->check('a 3 character contains is refused', null !== M::ruleRefusal('sysproduct', 'contains', 'T58'));
$t->check('an unknown source is refused', null !== M::ruleRefusal('sysserial', 'exact', 'X1'));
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
