<?php

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Util\SharedSettings;
use FOG\Util\StoredSecret;

FogTestHarness::boot('shared-settings');
$t = new FogChecks();
$keys = [
    'FOG_OTHER_TAG_1_LABEL', 'FOG_OTHER_TAG_2_LABEL', 'FOG_WEB_BRAND_TEXT', 'FOG_TIME_FORMAT',
    'FOG_TABLE_SCROLL_MODE', 'FOG_VIEW_DEFAULT_SCREEN', 'FOG_DATA_RETURNED', 'FOG_USE_ANIMATION_EFFECTS',
];
$t->check('exactly the eight display settings are shareable', array_keys(SharedSettings::compare([], [])) === $keys);
$t->check('shareable keys do not include sealed settings', array_intersect($keys, StoredSecret::SETTINGS) === []);
foreach ([
    ['FOG_OTHER_TAG_1_LABEL', '', true],
    ['FOG_OTHER_TAG_1_LABEL', "Asset number 'A' <B>", true],
    ['FOG_OTHER_TAG_1_LABEL', "two\nlines", false],
    ['FOG_OTHER_TAG_1_LABEL', "line\u{2028}break", false],
    ['FOG_WEB_BRAND_TEXT', str_repeat('ä', 255), true],
    ['FOG_WEB_BRAND_TEXT', str_repeat('ä', 256), false],
    ['FOG_WEB_BRAND_TEXT', "\u{1F600}", false],
    ['FOG_USE_ANIMATION_EFFECTS', '0', true],
    ['FOG_USE_ANIMATION_EFFECTS', 'false', false],
    ['FOG_USE_ANIMATION_EFFECTS', true, false],
    ['FOG_DATA_RETURNED', '0', true],
    ['FOG_DATA_RETURNED', '1e3', false],
    ['FOG_DATA_RETURNED', '-1', false],
    ['FOG_DATA_RETURNED', '', false],
    ['FOG_TABLE_SCROLL_MODE', 'paged', true],
    ['FOG_TABLE_SCROLL_MODE', 'classic', false],
    ['FOG_VIEW_DEFAULT_SCREEN', '-1', true],
    ['FOG_VIEW_DEFAULT_SCREEN', '12', false],
    ['FOG_TIME_FORMAT', 'auto', true],
    ['FOG_TIME_FORMAT', null, false],
] as [$key, $value, $valid]) {
    $t->check(
        'validate ' . $key . ' ' . json_encode($value),
        SharedSettings::valid($key, $value) === $valid
    );
}

$document = static function (array $rows, int $format = 1): string {
    return (string)json_encode(['format' => $format, 'fogVersion' => '1.9-beta', 'settings' => $rows]);
};
$key = 'FOG_OTHER_TAG_1_LABEL';
$empty = ['key' => $key, 'type' => 'string', 'value' => ''];
$unknown = ['key' => 'FOG_NEW_LABEL', 'type' => 'string', 'value' => 'extra'];
$local = [$key => ['id' => 1, 'description' => 'Local label', 'value' => 'Before']];
$read = SharedSettings::decode($document([$empty, $unknown]));
$diff = SharedSettings::compare($local, $read);
$t->check(
    'an empty label is selectable, omitted rows have no value, and unknown keys are unsupported',
    $diff[$key]['selectable'] && $diff[$key]['source'] === ''
    && $diff['FOG_OTHER_TAG_2_LABEL']['source'] === null && $diff['FOG_OTHER_TAG_2_LABEL']['status'] === 'Not on source'
    && !$diff[$unknown['key']]['selectable']
);
$broken = SharedSettings::decode($document([['key' => $key, 'type' => 'string']]));
$brokenDiff = SharedSettings::compare($local, $broken);
$t->check(
    'a missing value is unsupported for the row and distinguishable from an empty string',
    !$brokenDiff[$key]['selectable'] && $brokenDiff[$key]['status'] === 'Unsupported: source value is invalid here.'
);
foreach ([
    'duplicate known keys' => [$document([$empty, $empty]), 502],
    'duplicate unknown keys' => [$document([$unknown, $unknown]), 502],
    'unsupported format' => [$document([$empty], 2), 409],
    'object in place of the list' => ['{"format":1,"fogVersion":"1.9","settings":{"0":{}}}', 502],
] as $case => [$body, $status]) {
    $refused = false;
    try {
        SharedSettings::decode($body);
    } catch (\RuntimeException $e) {
        $refused = $e->getCode() === $status;
    }
    $t->check('refuse ' . $case, $refused);
}

// The rules above must agree with what FOGConfigurationPage accepts for the
// same keys, so a value that one side adds or drops fails here.
$page = (new \ReflectionClass(\FOG\Pages\FOGConfigurationPage::class))->newInstanceWithoutConstructor();
// _settingsMeta() needs the route and hook layers, so its literals are read as text.
$metaMethod = new \ReflectionMethod($page, '_settingsMeta');
$metaFile = file($metaMethod->getFileName());
$metaSource = implode('', array_slice($metaFile, $metaMethod->getStartLine() - 1, $metaMethod->getEndLine() - $metaMethod->getStartLine() + 1));
// A source pattern that does not match stops the test with its own message,
// so a moved line is not reported as a value mismatch.
$matchSource = static function (string $pattern, string $source, string $what): array {
    if (1 !== preg_match($pattern, $source, $found)) {
        throw new \RuntimeException('pattern not found: ' . $what);
    }
    return $found;
};
$viewvals = array_map('trim', explode(',', $matchSource('/\$viewvals = \[([^\]]*)\];/', $metaSource, 'the $viewvals list')[1]));
// The binding is pinned too: the list must be the one the default screen saves with.
$matchSource("/'FOG_VIEW_DEFAULT_SCREEN' => \['set' => \\\$viewvals\]/", $metaSource, 'the FOG_VIEW_DEFAULT_SCREEN binding to $viewvals');
$matchSource("/'FOG_USE_ANIMATION_EFFECTS' => true,/", $metaSource, 'the FOG_USE_ANIMATION_EFFECTS checkbox marker');
$matchSource("/'FOG_DATA_RETURNED' => true,/", $metaSource, 'the FOG_DATA_RETURNED numeric marker');
$sorted = static function (array $values): array {
    $values = array_map('strval', $values);
    sort($values);
    return $values;
};
$renderMethod = new \ReflectionMethod($page, '_renderSettingInput');
$renderMethod->setAccessible(true);
$rendered = static function (string $settingKey) use ($renderMethod, $sorted): array {
    $html = $renderMethod->invoke(
        null,
        ['settingID' => 1, 'settingKey' => $settingKey, 'settingValue' => '', 'settingDesc' => ''],
        [],
        [],
        true
    );
    preg_match_all('/<option value="([^"]*)"/', (string)$html, $found);
    return $sorted($found[1]);
};
$t->check(
    'scroll mode: the values the page offers are the values shared settings accepts',
    $rendered('FOG_TABLE_SCROLL_MODE') === $sorted(SharedSettings::KEYS['FOG_TABLE_SCROLL_MODE']['values'])
);
$t->check(
    'default screen: the values the page saves are the values shared settings accepts',
    $sorted($viewvals)
    === $sorted(SharedSettings::KEYS['FOG_VIEW_DEFAULT_SCREEN']['values'])
);
$t->check(
    'default screen: every value the page offers is accepted by shared settings',
    array_diff($rendered('FOG_VIEW_DEFAULT_SCREEN'), SharedSettings::KEYS['FOG_VIEW_DEFAULT_SCREEN']['values']) === []
);
// The page's save check reads auto and the TIME_FORMATS keys, so the page source is matched
// and the accepted set is compared with the same constants.
$pageSource = (string)file_get_contents($metaMethod->getFileName());
$timeFormats = array_merge([\FOG\Base\FOGBase::TIME_FORMAT_AUTO], array_keys(\FOG\Base\FOGBase::TIME_FORMATS));
$matchSource(
    '/TIME_FORMAT_AUTO !== \(\$set \?\? \'\'\)\s*&& !isset\(self::TIME_FORMATS\[\$set \?\? \'\'\]\)/',
    $pageSource,
    'the time format save check'
);
$t->check(
    'time format: shared settings accepts auto and every preset the page saves, and nothing else',
    array_filter($timeFormats, static function ($value) {
        return !SharedSettings::valid('FOG_TIME_FORMAT', $value);
    }) === []
    && !SharedSettings::valid('FOG_TIME_FORMAT', 'not-a-format')
);
$t->check(
    'bool: shared settings accepts only 0 and 1 for FOG_USE_ANIMATION_EFFECTS, which the page saves as a checkbox',
    SharedSettings::valid('FOG_USE_ANIMATION_EFFECTS', '0') && SharedSettings::valid('FOG_USE_ANIMATION_EFFECTS', '1')
    && !SharedSettings::valid('FOG_USE_ANIMATION_EFFECTS', '2')
);
$t->check(
    'int: the sample values 0 and 250 are accepted for FOG_DATA_RETURNED, which the page saves as a number, and are numeric',
    array_filter(['0', '250'], static function (string $value) {
        return !SharedSettings::valid('FOG_DATA_RETURNED', $value) || !is_numeric($value);
    }) === []
);
$t->finish();
