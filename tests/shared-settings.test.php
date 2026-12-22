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
preg_match('/\$viewvals = \[([^\]]*)\];/', $metaSource, $viewMatch);
$viewvals = array_map('trim', explode(',', $viewMatch[1] ?? ''));
$meta = [
    'checkbox' => ['FOG_USE_ANIMATION_EFFECTS' => 1 === preg_match("/'FOG_USE_ANIMATION_EFFECTS' => true,/", $metaSource)],
    'numeric' => ['FOG_DATA_RETURNED' => 1 === preg_match("/'FOG_DATA_RETURNED' => true,/", $metaSource) ? true : null],
];
$renderMethod = new \ReflectionMethod($page, '_renderSettingInput');
$renderMethod->setAccessible(true);
$rendered = static function (string $settingKey) use ($renderMethod): array {
    $html = $renderMethod->invoke(
        null,
        ['settingID' => 1, 'settingKey' => $settingKey, 'settingValue' => '', 'settingDesc' => ''],
        [],
        [],
        true
    );
    preg_match_all('/<option value="([^"]*)"/', (string)$html, $found);
    $values = array_map('strval', $found[1]);
    sort($values);
    return $values;
};
$sorted = static function (array $values): array {
    $values = array_map('strval', $values);
    sort($values);
    return $values;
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
$t->check(
    'time format: shared settings accepts auto and every preset the page saves, and nothing else',
    1 === preg_match('/TIME_FORMAT_AUTO !== \(\$set \?\? \'\'\)\s*&& !isset\(self::TIME_FORMATS\[\$set \?\? \'\'\]\)/', $pageSource)
    && array_filter($timeFormats, static function ($value) {
        return !SharedSettings::valid('FOG_TIME_FORMAT', $value);
    }) === []
    && !SharedSettings::valid('FOG_TIME_FORMAT', 'not-a-format')
);
$t->check(
    'bool: the page saves FOG_USE_ANIMATION_EFFECTS as a checkbox, and shared settings accepts only 0 and 1',
    $meta['checkbox']['FOG_USE_ANIMATION_EFFECTS']
    && SharedSettings::valid('FOG_USE_ANIMATION_EFFECTS', '0') && SharedSettings::valid('FOG_USE_ANIMATION_EFFECTS', '1')
    && !SharedSettings::valid('FOG_USE_ANIMATION_EFFECTS', '2')
);
$t->check(
    'int: the page saves FOG_DATA_RETURNED as a number, and every value shared settings accepts is numeric',
    ($meta['numeric']['FOG_DATA_RETURNED'] ?? null) === true
    && array_filter(explode(',', '0,250'), static function (string $value) {
        return !SharedSettings::valid('FOG_DATA_RETURNED', $value) || !is_numeric($value);
    }) === []
);
$t->finish();
