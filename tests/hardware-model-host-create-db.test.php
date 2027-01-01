<?php
/**
 * The hardware model and both Other Tags on the Host create form (#3205),
 * through the real HostManagement page against a real scratch database.
 *
 * THE RISK. Host create had neither field. Once it has them:
 *  - a model chosen at create must be a manual choice (Manual 1), or the next
 *    inventory overwrites the model the person just picked;
 *  - empty fields must leave today's behavior: no model, Manual 0, and no
 *    inventory row for the host;
 *  - a model id that names no model must refuse the create with a 400 and
 *    leave no host behind;
 *  - the form must draw the three fields, and only for a holder of
 *    host.create.
 *
 * The map under test (the same as Host edit -> Inventory):
 *  - Automatic or no field: id NULL, Manual 0
 *  - None:                  id NULL, Manual 1
 *  - a model:               its id,  Manual 1
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it. It makes its own scratch
 * database, fog_editfield_hwcreate_<pid>.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-host-create-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model host create db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

$pdo = efdBoot('hwcreate');
$t = new FogChecks();

/**
 * The real host page, stubbed as EfdPageStub says.
 */
class HmcHostPage extends HostManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T580'), (2, 'Yoga A')");

/**
 * One create POST. Returns [status, error].
 */
$create = static function ($name, $mac, array $extra) {
    $fields = ['host' => $name, 'mac' => $mac, 'description' => ''] + $extra;
    $_POST = $fields;
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $fields;
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'add';
    $page = new HmcHostPage();
    try {
        $page->addPost();
    } catch (EfdSent $sent) {
        return [$sent->status, (string)($sent->body['error'] ?? '')];
    }

    return [0, ''];
};
$row = static function ($name) use ($pdo) {
    $q = $pdo->prepare(
        'SELECT `hostID`, `hostHardwareModelID`, `hostHardwareModelManual` FROM `hosts` WHERE `hostName` = ?'
    );
    $q->execute([$name]);
    $r = $q->fetch(\PDO::FETCH_NUM);
    // The link is unbuffered: free it for the next read.
    $q->closeCursor();
    if (!$r) {
        return null;
    }
    $inv = $pdo->prepare('SELECT `iOtherTag`, `iOtherTag1` FROM `inventory` WHERE `iHostID` = ?');
    $inv->execute([$r[0]]);
    $i = $inv->fetch(\PDO::FETCH_NUM);

    return [
        'model' => null === $r[1] ? null : (int)$r[1],
        'manual' => (int)$r[2],
        'inv' => $i ? [$i[0], $i[1]] : null,
    ];
};

list($status) = $create('hmcmodel01', '00:11:22:33:44:01', ['hardwaremodel' => '2', 'other1' => 'AST-100', 'other2' => 'Room 4']);
$t->check(
    'a model and both tags: model 2, Manual 1 and the tags saved, got ' . json_encode($row('hmcmodel01')) . " status $status",
    201 === $status && ['model' => 2, 'manual' => 1, 'inv' => ['AST-100', 'Room 4']] === $row('hmcmodel01')
);
// #3089: a host an administrator adds belongs to this server. The tags of the
// form make an inventory row, and they are no hardware report.
$export = $pdo->query(
    'SELECT `hostExportOrigin`, `iObservedAt` FROM `hosts` JOIN `inventory` ON `iHostID` = `hostID`'
    . " WHERE `hostName` = 'hmcmodel01'"
)->fetch(\PDO::FETCH_NUM);
$t->check('the new host is local and its tags set no collection time, got ' . json_encode($export), ['local', null] === $export);

list($status) = $create('hmcempty01', '00:11:22:33:44:02', ['hardwaremodel' => 'auto', 'other1' => '', 'other2' => '']);
$t->check(
    'Automatic and empty tags: no model, Manual 0 and no inventory row, got ' . json_encode($row('hmcempty01')) . " status $status",
    201 === $status && ['model' => null, 'manual' => 0, 'inv' => null] === $row('hmcempty01')
);

list($status) = $create('hmcold0001', '00:11:22:33:44:03', []);
$t->check(
    'a form that sends none of the fields is today\'s create, got ' . json_encode($row('hmcold0001')) . " status $status",
    201 === $status && ['model' => null, 'manual' => 0, 'inv' => null] === $row('hmcold0001')
);

list($status) = $create('hmcnone001', '00:11:22:33:44:04', ['hardwaremodel' => 'none']);
$t->check(
    'None: no model and Manual 1, got ' . json_encode($row('hmcnone001')) . " status $status",
    201 === $status && ['model' => null, 'manual' => 1, 'inv' => null] === $row('hmcnone001')
);

list($status) = $create('hmctag0001', '00:11:22:33:44:05', ['other2' => 'only two']);
$t->check(
    'one tag alone saves its row and leaves the model alone, got ' . json_encode($row('hmctag0001')) . " status $status",
    201 === $status && ['model' => null, 'manual' => 0, 'inv' => ['', 'only two']] === $row('hmctag0001')
);

list($status, $err) = $create('hmcbad0001', '00:11:22:33:44:06', ['hardwaremodel' => '999']);
$t->check(
    "a model id that does not exist is refused (400) and no host is left, got $status '$err'",
    400 === $status && null === $row('hmcbad0001')
);
list($status) = $create('hmcbad0002', '00:11:22:33:44:07', ['hardwaremodel' => 'abc']);
$t->check(
    "a model id that is no number is refused (400) and no host is left, got $status",
    400 === $status && null === $row('hmcbad0002')
);

// A user without host.create cannot reach the form, and the post does not
// write a model for them either.
\FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.view']]);
list($status) = $create('hmcnoper01', '00:11:22:33:44:08', ['hardwaremodel' => '2', 'other1' => 'x']);
$t->check(
    'without host.create the model and tags are not written, got ' . json_encode($row('hmcnoper01')),
    ['model' => null, 'manual' => 0, 'inv' => null] === $row('hmcnoper01')
);
\FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// The form draws the three fields.
$GLOBALS['node'] = 'host';
$GLOBALS['sub'] = 'add';
$_POST = [];
$GLOBALS['filter_input_fixture'][INPUT_POST] = [];
$draw = static function () {
    $page = new HmcHostPage();
    $fields = (function () {
        return $this->_addFields();
    })->call($page);

    return implode('', array_keys($fields)) . implode('', $fields);
};
$html = $draw();
$t->check(
    'the create form draws the model select and both tags',
    false !== strpos($html, 'id="hardwaremodel"') && false !== strpos($html, 'id="other1"')
        && false !== strpos($html, 'id="other2"')
        && false !== strpos($html, 'Yoga A')
);
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`, `settingDesc`, `settingCategory`) VALUES "
    . "('FOG_OTHER_TAG_1_LABEL', 'Asset & <b>Number</b>', '', 'General Settings'), "
    . "('FOG_OTHER_TAG_2_LABEL', '', '', 'General Settings') "
    . "ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)"
);
\FOG\Base\FOGBase::clearSettingsCache();
$html = $draw();
$t->check(
    'the create form escapes a configured label and keeps the blank setting on its translated default',
    strpos($html, 'for="other1">Asset &amp; &lt;b&gt;Number&lt;/b&gt;</label>') !== false
    && strpos($html, 'for="other2">' . _('Other Tag #2') . '</label>') !== false
);
\FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.view']]);
$html = $draw();
$t->check(
    'without host.create the form draws none of them',
    false === strpos($html, 'hardwaremodel') && false === strpos($html, 'id="other1"')
);

$t->finish();
