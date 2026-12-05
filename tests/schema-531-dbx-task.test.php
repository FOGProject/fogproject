<?php
/**
 * Schema step 531 seeds the Secure Boot dbx Update task type and corrects the
 * Firmware Update description (#2489).
 *
 * THE RISK. Task type 32 exists only because this step inserts it, and the
 * boot line FOS reads (mode=fwdbx) comes from the row. A typo in the tuple
 * makes the task boot FOS with no mode, and nothing else fails. The second
 * statement rewrites the ttID 30 description only when the row still holds
 * the step 526 text, so an administrator's own edit stays. If the guard text
 * drifts from what step 526 seeds, the update never matches and the old, now
 * wrong, description stays for every install.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php and
 * packages/web/src/Base/System.php as text, and TaskType by reflection. No
 * database, never skipped:
 *   - the step exists, and holds an INSERT IGNORE of exactly the ttID 32 row.
 *   - it holds the UPDATE of the ttID 30 description to the new text, with
 *     `WHERE ttID = 30` and the guard on the old text.
 *   - the guard text equals the ttDescription that step 526 seeds, read from
 *     step 526 and not only written here.
 *   - TaskType::DBX_UPDATE is 32 and FOG_SCHEMA is at least 531.
 *
 * The texts hold no apostrophe: the exact-match checks above find the step
 * text only if it is the same, and tests/schema-executes.test.php refuses a
 * quote inside a data statement.
 *
 * Usage: php tests/schema-531-dbx-task.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskType;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-531-dbx-task');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$dbxText = 'Adds the revocations Microsoft publishes to the Secure Boot dbx of '
    . 'this host, so revoked boot programs can no longer start. Refused on a '
    . 'host with BitLocker, and when the update would revoke the boot program '
    . 'FOG serves for Secure Boot.';
$newText = 'Install the firmware updates fwupd offers for the devices of this '
    . 'host, including BIOS/UEFI capsule updates. Capsules are skipped on a '
    . 'host with BitLocker or no EFI system partition. Secure Boot dbx '
    . 'updates are a separate task.';
$oldText = 'Install the firmware updates fwupd offers for the devices of this '
    . 'host. BIOS/UEFI capsule and Secure Boot dbx updates are not included.';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 531);
$t->check('schema.php carries a step 531', '' !== $step);
$t->check(
    'the step holds an INSERT IGNORE into taskTypes',
    false !== strpos($step, 'INSERT IGNORE INTO `taskTypes`')
);
$t->check(
    'the step seeds task type 32, Secure Boot dbx Update, mode=fwdbx, advanced',
    false !== strpos(
        $step,
        "(32,'Secure Boot dbx Update','$dbxText',"
        . "'shield-halved','','mode=fwdbx','fog','1','both')"
    )
);
$t->check(
    'the step sets the ttID 30 description to the new text',
    false !== strpos($step, "UPDATE `taskTypes` SET `ttDescription` = '$newText' ")
);
$t->check(
    'the update touches only ttID 30, and only a row that holds the step 526 text',
    false !== strpos(
        $step,
        "WHERE `ttID` = 30 AND `ttDescription` = '$oldText'"
    )
);

// The guard must be the text step 526 really seeds.
$step526 = fogSchemaStepText($schema, 526);
$seeded = preg_match("/\(30,'Firmware Update','([^']*)'/", $step526, $m) ? $m[1] : null;
$t->check('step 526 seeds the ttID 30 row', null !== $seeded);
$t->check(
    'the guard text equals the description step 526 seeds',
    $oldText === $seeded
);
$t->check(
    'TaskType::DBX_UPDATE is 32',
    32 === ((new \ReflectionClass(TaskType::class))->getConstants()['DBX_UPDATE'] ?? null)
);
$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is at least 531',
    1 === preg_match("/define\('FOG_SCHEMA',\s*(\d+)\)/", $system, $m)
        && (int)$m[1] >= 531
);

$t->finish();
