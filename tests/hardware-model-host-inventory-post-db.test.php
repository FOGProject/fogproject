<?php
/**
 * The Hardware model select on the host Inventory tab (#2651, ADR 0056 D6,
 * D9), through the real HostManagement page against a real scratch database.
 *
 * THE RISK. One select writes two columns, the model id and the Manual flag.
 * Without the right pair:
 *  - Automatic leaves Manual at 1, so a person's old choice pins the host for
 *    ever and the rules never apply to it;
 *  - None writes Manual 0, so the next inventory gives the host a model the
 *    person just removed;
 *  - a model writes Manual 0, so the next inventory overwrites it;
 *  - a user who may not edit hosts sees the select, or changes the model.
 *
 * The map under test:
 *  - Automatic: id NULL, Manual 0
 *  - None:      id NULL, Manual 1
 *  - a model:   its id,  Manual 1
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-host-inventory-post-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model host inventory post db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

// The child: one inventory POST through the real FOGPageManager::render() and
// its permission gate, as user HMI_CHILD, against the PARENT's database
// (named in HMI_DB). A refusal ends the request, so it cannot run in-process.
$hmiChild = (string)getenv('HMI_CHILD');
if ('' !== $hmiChild) {
    FogTestHarness::boot('edit-field-hwminv-child-db');
    $hmiDsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    efdBind(
        new \PDO(
            $hmiDsn . ';dbname=' . getenv('HMI_DB'),
            false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
            false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        ),
        (string)getenv('HMI_DB')
    );
    $hmiPerms = 'edit' === getenv('HMI_PERMS') ? ['host.view', 'host.edit'] : ['host.view'];
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => $hmiPerms]);
    $hmiUser = new \FOG\Items\User((int)$hmiChild);
    foreach (['FOGBase', 'Authorization'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $hmiUser);
    }
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    FogTestHarness::setStatic('FOGBase', 'post', true);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $hmiFields = [
        'confirminventoryadd' => '1', 'pu' => '', 'other1' => '', 'other2' => '',
        'hardwaremodel' => '2', '_csrf' => 'hmi-token',
    ];
    $hmiFields = array_merge($hmiFields, (array)json_decode((string)getenv('HMI_FIELDS'), true));
    efdRequest('host', 'host-inventory', $hmiFields);
    $GLOBALS['id'] = (int)getenv('HMI_HOST');
    $GLOBALS['sub'] = 'edit';
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'hmi-token';
    register_shutdown_function(function () {
        echo 'MARKER ' . http_response_code() . "\n";
    });
    ob_start();
    // The handler ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    (new \FOG\Base\FOGPageManager())->render();
    FogTestHarness::verdict(0);
}

$pdo = efdBoot('hwminv');
$t = new FogChecks();

/**
 * The real host page, stubbed as EfdPageStub says.
 */
class HmiHostPage extends HostManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580'), (2, 'Yoga A')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'hmihost01')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:55', 1)");
$pdo->exec("INSERT INTO `inventory` (`iHostID`) VALUES (1)");

$state = static function () use ($pdo) {
    $r = $pdo->query('SELECT `hostHardwareModelID`, `hostHardwareModelManual` FROM `hosts` WHERE `hostID` = 1')
        ->fetch(\PDO::FETCH_NUM);

    return [null === $r[0] ? null : (int)$r[0], (int)$r[1]];
};
$post = static function ($choice) {
    $fields = ['confirminventoryadd' => '1', 'pu' => '', 'other1' => '', 'other2' => ''];
    if (null !== $choice) {
        $fields['hardwaremodel'] = $choice;
    }
    $_POST = $fields;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $fields;

    return efdPost(HmiHostPage::class, 'host', 'host-inventory', $fields);
};

list($status) = $post('2');
$t->check('a model: its id and Manual 1, got ' . json_encode($state()) . " status $status", [2, 1] === $state());

list($status) = $post('auto');
$t->check('Automatic: no id and Manual 0, got ' . json_encode($state()) . " status $status", [null, 0] === $state());

list($status) = $post('none');
$t->check('None: no id and Manual 1, got ' . json_encode($state()) . " status $status", [null, 1] === $state());

$post('1');
$post(null);
$t->check('a form that sends no choice leaves the model alone, got ' . json_encode($state()), [1, 1] === $state());

list($status) = $post('0');
$t->check('a model id of 0 is refused (400), got status ' . $status, 400 === $status && [1, 1] === $state());
list($status) = $post('abc');
$t->check('a model id that is no number is refused (400), got status ' . $status, 400 === $status && [1, 1] === $state());

// The select is drawn only for a user who may edit hosts, and the sub that
// saves it is a host.edit POST.
$t->check(
    'the inventory POST is gated by host.edit',
    'host.edit' === Authorization::resolvePagePermission('host', 'edit', true)
);

// Driven: the same POST through the real dispatcher, as a user who holds
// host.view only, and as one who holds host.edit. The model of the host must
// change for the second and stay put for the first.
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'hmi-user', 'x')");
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 1, `hostHardwareModelManual` = 0 WHERE `hostID` = 1');
$run = static function ($perms, array $fields = [], $hostID = 1) {
    $out = '';
    $proc = proc_open(
        [PHP_BINARY, __FILE__],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), [
            'HMI_CHILD' => '2',
            'HMI_PERMS' => $perms,
            'HMI_FIELDS' => (string)json_encode((object)$fields),
            'HMI_HOST' => (string)$hostID,
            'HMI_DB' => 'fog_editfield_hwminv_' . getmypid(),
        ])
    );
    $out = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    proc_close($proc);

    return $out;
};
$out = $run('view');
$t->check(
    'host.view only: the inventory POST with a model is refused (403), got ' . substr(trim($out), 0, 200),
    false !== strpos($out, 'MARKER 403') && [1, 0] === $state()
);
$out = $run('edit');
$t->check(
    'host.edit (control): the same POST changes the model, got ' . json_encode($state()) . ' ' . substr(trim($out), 0, 200),
    [2, 1] === $state()
);

// The audit log of the tab (#4546). The page saved the inventory without a
// load, so each posted field was a change from nothing.
$pdo->exec("UPDATE `inventory` SET `iPrimaryUser` = 'A&amp;B', `iOtherTag` = 'tag', `iOtherTag1` = 'old' WHERE `iHostID` = 1");
$pdo->exec('DELETE FROM `auditChange`');
$out = $run('edit', ['pu' => 'A&B', 'other1' => 'tag', 'other2' => 'new']);
$changes = $pdo->query(
    "SELECT `acField`, `acOldValue`, `acNewValue` FROM `auditChange` WHERE `acSubjectType` = 'inventory'"
    . ' ORDER BY `acField`'
)->fetchAll(\PDO::FETCH_NUM);
$t->check(
    'only a changed field has an audit row, with its old value, got ' . json_encode($changes)
    . ' ' . substr(trim($out), 0, 200),
    [['other2', 'old', 'new'], ['primaryUser', 'A&amp;B', 'A&B']] === $changes
);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (2, 'hmihost02')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (2, '00:11:22:33:44:66', 1)");
$out = $run('edit', ['pu' => 'New user'], 2);
$rows = $pdo->query('SELECT `iHostID`, `iPrimaryUser` FROM `inventory` ORDER BY `iHostID`')->fetchAll(\PDO::FETCH_NUM);
$t->check(
    'a host with no inventory gets one, got ' . json_encode($rows) . ' ' . substr(trim($out), 0, 200),
    [['1', 'A&B'], ['2', 'New user']] === array_map(static function ($row) {
        return array_map('strval', $row);
    }, $rows)
);
efdRequest('host', '', []);
$view = static function (array $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    $page = new HmiHostPage();
    $GLOBALS['tab'] = 'host-inventory';
    ob_start();
    try {
        $page->hostInventory();
    } finally {
        $out = (string)ob_get_clean();
    }

    return $out;
};
$t->check(
    'a user with host.edit sees the select',
    false !== strpos($view(['host.view', 'host.edit']), 'id="hardwaremodel"')
);
$t->check(
    'a user with host.view alone does not see the select',
    false === strpos($view(['host.view']), 'id="hardwaremodel"')
);
// Automatic names what a rule of any manufacturer gives the host (#3584).
$pdo->exec("UPDATE `inventory` SET `iSysman` = 'Nobody', `iSysserial` = 'S-1', `iCaseasset` = 'T-1' WHERE `iHostID` = 1");
foreach (['sysserial' => 'S-1', 'caseasset' => 'T-1'] as $source => $pattern) {
    $pdo->exec('DELETE FROM `hardwareModelRules`');
    $pdo->exec(
        'INSERT INTO `hardwareModelRules` (`hwrModelID`, `hwrManufacturerID`, `hwrSource`, `hwrMode`, `hwrPattern`) '
        . "VALUES (2, NULL, '$source', 'exact', '$pattern')"
    );
    $t->check(
        "Automatic names the model a rule of any on $source gives",
        false !== strpos($view(['host.view', 'host.edit']), 'Automatic (now: Yoga A)')
    );
}

$t->finish();
