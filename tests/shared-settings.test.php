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
$t->finish();
