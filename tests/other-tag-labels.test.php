<?php
/**
 * Other Tag display labels and the Hardware Report export headings (#3205).
 *
 * Usage: php tests/other-tag-labels.test.php
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Base\FOGBase;
use FOG\Base\FOGPage;
use FOG\Reports\Hardware_Report;

FogTestHarness::boot('other-tag-labels');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$setSettings = static function (array $settings) use ($db): void {
    $db->responder = static function (string $sql) use ($settings): ?array {
        if (strpos($sql, 'SELECT `settingKey`, `settingValue` FROM `globalSettings`') === false) {
            return null;
        }

        $rows = [];
        foreach ($settings as $key => $value) {
            if (strpos($sql, "'" . $key . "'") !== false) {
                $rows[] = ['settingKey' => $key, 'settingValue' => $value];
            }
        }
        return $rows;
    };
    FOGBase::clearSettingsCache();
};

$first = 'FOG_OTHER_TAG_1_LABEL';
$second = 'FOG_OTHER_TAG_2_LABEL';
$setSettings([]);
$t->check('missing settings use the existing labels', FOGPage::otherTagLabels() === [
    _('Other Tag #1'), _('Other Tag #2'),
]);

$setSettings([$first => ' Asset Number ', $second => "\t "]);
$t->check('the first tag can be configured independently', FOGPage::otherTagLabels() === [
    'Asset Number', _('Other Tag #2'),
]);

$setSettings([$first => '', $second => 'Inventarnummer']);
$t->check('clearing the first restores its default while the second stays configured', FOGPage::otherTagLabels() === [
    _('Other Tag #1'), 'Inventarnummer',
]);

$setSettings([$first => '0', $second => 'Inventár & "B" <b>Nord</b>']);
$t->check('zero is a label and configured text stays plain', FOGPage::otherTagLabels() === [
    '0', 'Inventár & "B" <b>Nord</b>',
]);

$report = (new \ReflectionClass(Hardware_Report::class))->newInstanceWithoutConstructor();
$renderReport = static function () use ($report): string {
    ob_start();
    try {
        $report->file();
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
};

$html = $renderReport();
$t->check('Hardware Report escapes configured headings', strpos(
    $html,
    '>Inventár &amp; &quot;B&quot; &lt;b&gt;Nord&lt;/b&gt;</th>'
) !== false && strpos($html, '>Inventár & "B" <b>Nord</b></th>') === false);
$t->check('Hardware Report retains the translated export headings', strpos(
    $html,
    'data-export-heading="' . _('Other Primary') . '"'
) !== false && strpos(
    $html,
    'data-export-heading="' . _('Other Secondary') . '"'
) !== false);

$setSettings([$first => '', $second => '']);
$html = $renderReport();
$t->check('Hardware Report restores both original headings when cleared', strpos(
    $html,
    '>' . _('Other Primary') . '</th>'
) !== false && strpos(
    $html,
    '>' . _('Other Secondary') . '</th>'
) !== false);

$t->finish();
