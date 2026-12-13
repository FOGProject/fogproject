<?php
/**
 * The AD tab's OU control keeps what it is given (#2759).
 *
 * Runs the real FOGPage::adFieldsToDisplay() with FOG_AD_DEFAULT_OU set in the
 * settings cache and no database behind it:
 *
 *   - a stored OU that is not in the setting is an extra option, selected,
 *     so an AD-tab save posts it back instead of an empty OU;
 *   - an OU with `&`, `<` or a quote is escaped once, at output, so the value
 *     decodes to the raw OU (the ';' strip used to run after escaping and cut
 *     the entity, so `R&D` posted back as `R&ampD`);
 *   - a stored OU that is in the setting is selected once, with no extra
 *     option;
 *   - a ';' in the setting still marks the default OU when none is stored;
 *   - the text input (one OU or none) escapes the OU, the domain and the
 *     user once.
 *
 * Usage: php tests/host-ad-ou-select.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;
use FOG\Pages\HostManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('host-ad-ou-select');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * A page with no host behind it, so the arguments are the values shown.
 */
function adPage()
{
    $page = (new \ReflectionClass(HostManagement::class))
        ->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    // A no-op since PHP 8.1 and deprecated in 8.5, as in tests/lib/.
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, new class {
        public function isValid()
        {
            return false;
        }
    });
    return $page;
}

/**
 * Put FOG_AD_DEFAULT_OU in the settings cache, as a warm request has it.
 *
 * @param string $value the setting value
 */
function setOus($value)
{
    FogTestHarness::setStatic(
        FOGBase::class,
        '_settingsCache',
        ['FOG_AD_DEFAULT_OU' => ['value' => $value, 'ts' => time()]]
    );
    FogTestHarness::setStatic(FOGBase::class, '_settingsFileChecked', true);
}

/**
 * The OU control's HTML for a stored OU.
 *
 * @param string $ou     the stored OU
 * @param string $domain the stored domain
 * @param string $user   the stored user
 *
 * @return string
 */
function ouHtml($ou, $domain = '', $user = '')
{
    $fields = adPage()->adFieldsToDisplay(
        '',
        $domain,
        $ou,
        $user,
        '',
        false,
        true,
        false,
        true
    );
    return implode("\n", $fields);
}

/**
 * The select's options as [value (decoded), selected].
 *
 * @param string $html the control
 *
 * @return array
 */
function options($html)
{
    preg_match_all('/<option value="([^"]*)"( selected)?>/', $html, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $o) {
        $out[] = [html_entity_decode($o[1], ENT_QUOTES, 'UTF-8'), !empty($o[2])];
    }
    return $out;
}

$listed = 'ou=one,dc=example,dc=com|ou=two,dc=example,dc=com';
setOus($listed);

// A stored OU that is not in the list.
$outside = 'ou=lab,dc=example,dc=com';
$o = options(ouHtml($outside));
$t->check(
    'stored OU outside the list: first option after the placeholder, selected',
    isset($o[1]) && [$outside, true] === $o[1]
);
$t->check(
    'stored OU outside the list: it is the only selected option',
    1 === count(array_filter($o, static function ($x) { return $x[1]; }))
);
$t->check(
    'stored OU outside the list: the listed OUs stay, unselected',
    3 === count(array_filter($o, static function ($x) { return '' !== $x[0]; }))
);

// An OU with a metacharacter is escaped once.
$amp = 'ou=R&D,dc=example,dc=com';
$html = ouHtml($amp);
$t->check(
    'OU with &: the raw HTML holds &amp; once and never &amp;amp;',
    false !== strpos($html, 'value="ou=R&amp;D,dc=example,dc=com"')
    && false === strpos($html, '&amp;amp;')
);
$t->check(
    'OU with &: the option value decodes to the raw OU',
    in_array([$amp, true], options($html), true)
);
$quote = 'ou="Q"<x>,dc=example,dc=com';
$t->check(
    'OU with quote and <: the option value decodes to the raw OU',
    in_array([$quote, true], options(ouHtml($quote)), true)
);

// A listed OU with a metacharacter, stored: selected once, not duplicated.
setOus('ou=R&D,dc=example,dc=com|ou=two,dc=example,dc=com');
$o = options(ouHtml($amp));
$t->check(
    'stored OU in the list, with &: selected, and appears once',
    1 === count(array_filter($o, static function ($x) use ($amp) { return $x[0] === $amp; }))
    && in_array([$amp, true], $o, true)
);
setOus($listed);

// A stored OU in the list.
$inList = 'ou=two,dc=example,dc=com';
$o = options(ouHtml($inList));
$t->check(
    'stored OU in the list: selected, appears once, no extra option',
    in_array([$inList, true], $o, true)
    && 1 === count(array_filter($o, static function ($x) use ($inList) { return $x[0] === $inList; }))
    && 3 === count($o)
);

// No stored OU: no extra option, nothing selected.
$o = options(ouHtml(''));
$t->check(
    'no stored OU, no ; in the setting: nothing selected, no extra option',
    3 === count($o) && [] === array_filter($o, static function ($x) { return $x[1]; })
);

// The ; marks the default OU.
setOus('ou=one,dc=example,dc=com|ou=two,dc=example,dc=com;');
$o = options(ouHtml(''));
$t->check(
    'no stored OU, ; in the setting: the marked OU is selected, value without ;',
    in_array(['ou=two,dc=example,dc=com', true], $o, true)
);
// A stored OU wins over the ; default, and the listed one is not duplicated.
$o = options(ouHtml('ou=one,dc=example,dc=com'));
$t->check(
    'stored OU in the list beats the ; default',
    in_array(['ou=one,dc=example,dc=com', true], $o, true)
    && in_array(['ou=two,dc=example,dc=com', false], $o, true)
    && 3 === count($o)
);

// The text input: one OU or none.
foreach (['', 'ou=only,dc=example,dc=com'] as $setting) {
    setOus($setting);
    $html = ouHtml($amp, 'corp&co.example', 'a<b');
    $t->check(
        'text input (setting "' . $setting . '"): OU, domain and user escaped once',
        false !== strpos($html, 'value="ou=R&amp;D,dc=example,dc=com"')
        && false !== strpos($html, 'value="corp&amp;co.example"')
        && false !== strpos($html, 'value="a&lt;b"')
        && false === strpos($html, '&amp;amp;')
        && false === strpos($html, '&amp;lt;')
    );
}

$t->finish();
