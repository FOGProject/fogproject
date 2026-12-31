<?php
/**
 * The BIOS line on the Firmware tab of a host (#4478).
 *
 * The version that fwupd reports can be a raw number, so the tab also shows
 * the BIOS vendor, version and date of the inventory. The risks: an empty
 * value leaves a stray comma, a date that is not a date is cut into pieces,
 * and markup in a value from a computer on the network runs in the page.
 *
 * This runs FirmwareApproval::biosLine(), and hostFirmware() of the real host
 * page on a real Inventory item.
 *
 * Needs no database.
 *
 * Usage: php tests/firmware-host-bios-line.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Host;
use FOG\Items\Inventory;
use FOG\Pages\HostManagement;
use FOG\Util\FirmwareApproval;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('firmware-host-bios-line');
FogTestHarness::fakeDb();
$t = new FogChecks();

$none = 'BIOS in the inventory: none yet. Run the Hardware Inventory task.';
foreach ([
    'all three values' => [['LENOVO', 'DJCN24WW', '03/14/2022'], 'BIOS in the inventory: LENOVO, DJCN24WW, 2022-03-14'],
    'no vendor' => [['', 'DJCN24WW', '03/14/2022'], 'BIOS in the inventory: DJCN24WW, 2022-03-14'],
    'no version' => [['LENOVO', '', '03/14/2022'], 'BIOS in the inventory: LENOVO, 2022-03-14'],
    'no date' => [['LENOVO', 'DJCN24WW', ''], 'BIOS in the inventory: LENOVO, DJCN24WW'],
    'all empty' => [['', '', ''], $none],
    'only spaces' => [[' ', '  ', ' '], $none],
    'spaces around each value' => [
        [' LENOVO ', ' DJCN24WW ', ' 03/14/2022 '],
        'BIOS in the inventory: LENOVO, DJCN24WW, 2022-03-14'
    ],
    'the version 0' => [['', '0', ''], 'BIOS in the inventory: 0'],
    'a date that is a word' => [['LENOVO', 'DJCN24WW', 'unknown'], 'BIOS in the inventory: LENOVO, DJCN24WW, unknown'],
    'a month 13' => [['', '', '13/14/2022'], 'BIOS in the inventory: 13/14/2022'],
    'a day 32' => [['', '', '12/32/2022'], 'BIOS in the inventory: 12/32/2022'],
    'a short year' => [['', '', '03/14/22'], 'BIOS in the inventory: 03/14/22'],
    'text after the date' => [['', '', '03/14/2022 x'], 'BIOS in the inventory: 03/14/2022 x'],
    'markup, not escaped yet' => [['', '<b>F1</b>', ''], 'BIOS in the inventory: <b>F1</b>'],
    'a percent sign' => [['', '100%s', ''], 'BIOS in the inventory: 100%s'],
] as $name => [$values, $expected]) {
    $line = FirmwareApproval::biosLine(...$values);
    $t->check("$name: $expected", $expected === $line);
}

/** The host page, without the grid below the lines. */
class FhbPage extends HostManagement
{
    protected function renderHistoryTab(
        array $headerData,
        array $attributes,
        $title,
        $tableId,
        bool $assets = false,
        string $buttons = ''
    ) {
        echo '<table></table>';
    }
}
$tab = static function (array $values): string {
    $inventory = new Inventory();
    foreach ($values as $key => $value) {
        $inventory->set($key, $value);
    }
    $page = (new \ReflectionClass(FhbPage::class))->newInstanceWithoutConstructor();
    $obj = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    $obj->setAccessible(true);
    $obj->setValue($page, (new Host())->set('id', 7)->set('inventory', $inventory));
    ob_start();
    $page->hostFirmware();
    return (string)ob_get_clean();
};
$full = $tab(['biosvendor' => 'LENOVO', 'biosversion' => '<b>F1</b>', 'biosdate' => '03/14/2022']);
$t->check(
    'the tab shows the line directly after the policy, with markup as text',
    1 === preg_match(
        '#<p id="host-firmware-policy">[^<]*</p><p id="host-firmware-bios">([^<]*)</p>#',
        $full,
        $found
    ) && 'BIOS in the inventory: LENOVO, &lt;b&gt;F1&lt;/b&gt;, 2022-03-14' === $found[1]
);
$t->check(
    'the catalog label and scoped history link follow the BIOS line before the grid',
    1 === preg_match('#</p><p>[^<]+<a href="\?node=firmware&amp;historyHost=7\#firmware-tab-history">[^<]+</a></p><table>#', $full)
);
$t->check(
    'a host without an inventory shows the second text',
    false !== strpos($tab([]), '<p id="host-firmware-bios">' . $none . '</p>')
);

$t->finish();
