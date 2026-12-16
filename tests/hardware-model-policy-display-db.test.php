<?php
/**
 * The firmware policy words of the hardware model pages (#2651, ADR 0057).
 *
 * THE RISK. The model list and the General tab show a stored policy. A
 * stored policy that the global setting already beats has no effect, so the
 * page must not read as though the model set the rule.
 *
 * WHAT THIS DRIVES, through the real HardwareModelManagement against a real
 * database:
 *  - the list column of a model stored as off under global required says
 *    the global setting is stricter;
 *  - a model stored as '' shows the words for the global setting;
 *  - a model stored as none under global off shows the none words alone;
 *  - the "Effective:" help text of the General tab names the effective
 *    mode, not the stored one.
 *
 * Needs a MySQL server: FOG_TEST_DSN names it. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-policy-display-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\HardwareModelManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model policy display db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('hwmpolicy');
$t = new FogChecks();
\FOG\Base\FOGBase::$settingsCacheTTL = 0;

/**
 * The real page, stubbed as EfdPageStub says.
 */
class HmpPage extends HardwareModelManagement
{
    use EfdPageStub;
}

$pdo->exec(
    "INSERT INTO `hardwareModels` (`hwmID`, `hwmName`, `hwmFirmwarePolicy`) VALUES "
    . "(1, 'stricter-global', 'off'), (2, 'plain', ''), (3, 'none-model', 'none')"
);
$setMode = static function ($mode) use ($pdo) {
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_FIRMWARE_APPROVAL'");
    $pdo->exec(
        'INSERT INTO `globalSettings` (`settingKey`, `settingValue`) '
        . "VALUES ('FOG_FIRMWARE_APPROVAL', '$mode')"
    );
};
/**
 * The policy column of each model, by id.
 */
$column = static function () {
    efdRequest('hardwaremodel', '', []);
    $GLOBALS['sub'] = 'list';
    $page = new HmpPage();
    try {
        ob_start();
        $page->getModelList();
        ob_end_clean();
    } catch (EfdSent $sent) {
        ob_end_clean();
        $out = [];
        foreach ((array)($sent->body['data'] ?? []) as $row) {
            $out[(int)$row['id']] = $row['policy'];
        }

        return $out;
    }

    return [];
};

$setMode('required');
$col = $column();
$t->check(
    'list: off under global required says the global setting is stricter, got ' . json_encode($col[1] ?? null),
    'Flash any offered release (the global setting is stricter)' === ($col[1] ?? null)
);
$t->check(
    'list: a model stored as "" shows the global-setting words, got ' . json_encode($col[2] ?? null),
    'Use the global setting' === ($col[2] ?? null)
);
$setMode('off');
$col = $column();
$t->check(
    'list: none under global off shows the none words alone, got ' . json_encode($col[3] ?? null),
    'No firmware updates (inventory only)' === ($col[3] ?? null)
);
$t->check(
    'list: off under global off is equal, not beaten, so no suffix, got ' . json_encode($col[1] ?? null),
    'Flash any offered release' === ($col[1] ?? null)
);

// The General tab: the help text names the EFFECTIVE mode.
$setMode('required');
efdRequest('hardwaremodel', '', []);
$GLOBALS['id'] = 1;
$page = new HmpPage();
ob_start();
try {
    $page->edit();
} finally {
    $html = (string)ob_get_clean();
}
$t->check(
    'edit: the help text says Effective: Flash approved releases only for off under global required',
    false !== strpos($html, 'Effective: Flash approved releases only.')
);

$t->finish();
