<?php
/**
 * A full FOS registration without an AD join reads no undefined variable
 * (#2955).
 *
 * THE BUG THIS GUARDS. Registration::_fullReg() set $enforce, $useAD,
 * $ADDomain, $ADOU, $ADUser and $ADPass only inside the AD branch. A client
 * that did not post `doad` reached the host build with all six undefined:
 * PHP logged an "Undefined variable" warning for each, on every such
 * registration, and the host got null for each value. They now start at the
 * no-AD values, the ones a quick registration stores: enforce 0, AD fields
 * empty.
 *
 * This runs the real private method in process, through reflection, against
 * a real scratch database (tests/lib/api-write-safety-db.php). An error
 * handler records every warning the call raises.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/fullreg-no-ad-defaults-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP full registration without AD: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('fullreg-no-ad-defaults-db');
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-snapshot');
}
if (!defined('FOG_CHANNEL')) {
    define('FOG_CHANNEL', 'snapshot');
}
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$reg = (new \ReflectionClass(\FOG\Boot\Registration::class))->newInstanceWithoutConstructor();
foreach (
    [
        'PriMAC' => '52:54:00:29:55:01',
        'MACs' => [],
        'macsimple' => '525400295501',
        'description' => 'test',
    ] as $prop => $value
) {
    $p = new \ReflectionProperty($reg, $prop);
    $p->setAccessible(true);
    $p->setValue($reg, $value);
}
// FOS posts these base64-encoded; no doad, so no AD join is asked for.
$_POST = array_map(
    'base64_encode',
    ['host' => 'noad-host', 'primaryuser' => 'P&U', 'other1' => 'O&1', 'other2' => 'O<2>']
);
$run = new \ReflectionMethod($reg, '_fullReg');
$run->setAccessible(true);

$undefined = [];
set_error_handler(static function ($no, $msg) use (&$undefined) {
    if (false !== stripos($msg, 'undefined variable')) {
        $undefined[] = $msg;
    }
    return false;
});
ob_start();
try {
    $run->invoke($reg);
} catch (\Throwable $e) {
    echo 'THREW: ' . $e->getMessage();
}
$out = (string)ob_get_clean();
restore_error_handler();

$t->check('the registration answers Done (got: ' . $out . ')', 0 === strpos($out, 'Done'));
$t->check(
    'no undefined variable is read (got: ' . implode('; ', $undefined) . ')',
    [] === $undefined
);
$row = $pdo->query(
    "SELECT `hostEnforce`, `hostUseAD`, `hostADDomain`, `hostADOU`, `hostADUser`, `hostADPass`"
    . " FROM `hosts` WHERE `hostName` = 'noad-host'"
)->fetch(\PDO::FETCH_ASSOC);
$t->check('the host is stored', is_array($row));
$t->check(
    'the host stores the no-AD values (got: ' . json_encode($row) . ')',
    is_array($row)
    && '0' === (string)$row['hostEnforce']
    && in_array((string)$row['hostUseAD'], ['', '0'], true)
    && '' === $row['hostADDomain'] . $row['hostADOU'] . $row['hostADUser'] . $row['hostADPass']
);
$tags = $pdo->query('SELECT `iPrimaryUser`, `iOtherTag`, `iOtherTag1` FROM `inventory`')->fetchAll(\PDO::FETCH_NUM);
$t->check(
    'the user and the tags are stored plain (#4546) (got: ' . json_encode($tags) . ')',
    [['P&U', 'O&1', 'O<2>']] === $tags
);

$t->finish();
