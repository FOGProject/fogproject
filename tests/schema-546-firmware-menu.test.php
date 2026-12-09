<?php
/**
 * Schema step 546 adds the Firmware Inventory and Firmware Update menu items
 * (#2457, phase 5).
 *
 * THE RISK. pxeMenu is user-writable and its key is auto_increment. A step
 * that inserts a fixed pxeID silently adds nothing on a site whose next free
 * id is taken (steps 321 and 325 did that), and a step that inserts without a
 * guard adds a second row each time it runs. Either way the menu entry is
 * missing or doubled.
 *
 * WHAT THIS PINS, as a static read of commons/schema.php (it runs inside a
 * loader method and cannot be required alone):
 *   - the step exists and FOG_SCHEMA is not below it
 *   - it holds exactly two INSERT ... SELECT ... FROM DUAL statements for
 *     fog.fwinventory and fog.fwupdate
 *   - each is guarded by WHERE NOT EXISTS on its own pxeName (a second run
 *     adds nothing)
 *   - neither names pxeID (no fixed id: a taken id cannot stop it)
 *   - each row is registered-hosts-only (pxeRegOnly 1), and carries the login
 *     chain step 374 left on fog.deployimage with the fwTask flag and its
 *     own fwtype
 *   - the SQL holds no apostrophe in the text: it is a single-quoted literal
 *
 * A live run of the SQL (twice, and with the next free id taken) is the lab
 * run, not this test. The shape here is what makes that run come out right.
 *
 * Usage: php tests/schema-546-firmware-menu.test.php [path/to/schema.php]
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/schema-step-text.php';

$file = $argv[1] ?? dirname(__DIR__) . '/packages/web/commons/schema.php';
$system = dirname(__DIR__) . '/packages/web/src/Base/System.php';
if (!is_readable($file)) {
    fwrite(STDERR, "FAIL: cannot read $file\n");
    exit(1);
}
$schema = (string)file_get_contents($file);
$step = fogSchemaStepText($schema, 546);

$results = [];
$results[] = ['' !== $step, 'step 546 exists'];

// The comment lines name pxeID, so read the statements only.
$code = (string)preg_replace('/^\s*\/\/.*$/m', '', $step);
// PHP source to the SQL text the string literals make.
$sql = stripcslashes($code);

$results[] = [
    1 === preg_match('/define\(\'FOG_SCHEMA\', (\d+)\);/', (string)file_get_contents($system), $m)
        && (int)$m[1] >= 546,
    'FOG_SCHEMA is not below step 546',
];
$results[] = [
    2 === substr_count($code, '"INSERT INTO `pxeMenu` ')
        && 2 === substr_count($code, ' FROM DUAL '),
    'the step holds exactly two INSERT ... SELECT ... FROM DUAL statements, on pxeMenu',
];
$results[] = [
    false === strpos($code, 'pxeID') && false === stripos($code, 'INSERT IGNORE'),
    'no statement names pxeID or leans on INSERT IGNORE',
];
$results[] = [
    false === strpos($code, 'VALUES'),
    'no VALUES list: every row comes from the guarded SELECT',
];

/**
 * The login chain of fog.deployimage as step 374 leaves it, with this item's
 * own flag lines in place of qihost.
 *
 * @param string $flags the flag lines
 *
 * @return string
 */
function fwChain($flags)
{
    $chain = "login\nparams\nparam mac0 \${net0/mac}\nparam arch \${arch}\n"
        . "param username \${username}\nparam password \${password}\n"
        . $flags . "\n"
        . 'isset ${netX/mac} && param macboot ${netX/mac} ||';
    for ($nic = 1; $nic <= 7; $nic++) {
        $chain .= "\n" . sprintf(
            'isset ${net%1$d/mac} && param mac%1$d ${net%1$d/mac} || goto bootme',
            $nic
        );
    }
    return $chain;
}

$items = [
    'fog.fwinventory' => ['Firmware Inventory', 'inventory'],
    'fog.fwupdate' => ['Firmware Update', 'update'],
];
foreach ($items as $name => list($desc, $type)) {
    $one = 1 === preg_match(
        "/INSERT INTO `pxeMenu` \\((.*?)\\) SELECT '" . preg_quote($name, '/')
        . "','([^']*)','([^']*)',(\\d+),(NULL),(\\d+),'(\\d)','([^']*)' "
        . "FROM DUAL WHERE NOT EXISTS \\(SELECT 1 FROM `pxeMenu` "
        . "WHERE `pxeName`='" . preg_quote($name, '/') . "'\\)\"/s",
        $sql,
        $m
    );
    $results[] = [
        $one,
        "$name: one INSERT ... SELECT, guarded by NOT EXISTS on its own pxeName",
    ];
    if (!$one) {
        continue;
    }
    $results[] = [
        $desc === $m[2],
        "$name: the description is '$desc'",
    ];
    $results[] = [
        fwChain("param fwTask 1\nparam fwtype $type") === $m[3],
        "$name: pxeParams is the deployimage login chain with fwTask 1 and fwtype $type",
    ];
    $results[] = [
        '1' === $m[4] && '0' === $m[6],
        "$name: pxeRegOnly 1 (registered hosts only) and pxeDefault 0",
    ];
    $results[] = [
        false !== strpos($m[1], '`pxeHotKeyEnable`')
            && false !== strpos($m[1], '`pxeKeySequence`'),
        "$name: the two NOT NULL columns of the later ALTER are listed",
    ];
}

$failed = 0;
foreach ($results as $r) {
    if ($r[0]) {
        continue;
    }
    $failed++;
    echo 'FAIL: ' . $r[1] . "\n";
}
if ($failed) {
    echo "\n$failed of " . count($results) . " checks failed\n";
    exit(1);
}
echo 'ok  ' . count($results) . " checks passed\n";
exit(0);
