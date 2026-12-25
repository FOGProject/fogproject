<?php
/**
 * The conditions in the rule dialogs (#3828): what the page draws and what the
 * scripts do with it, together.
 *
 * The REAL page class renders the Rules tab and Hosts With No Model, and
 * answers their grids, on a real scratch database. Then
 * tests/lib/hardware-model-rule-dialog-page.js loads that markup into jsdom
 * with jQuery and the shipped scripts and drives it with real events. Last,
 * what the scripts posted goes through addrule and editrule, and the rule is
 * read from the table.
 *
 * The page half skips when node or jsdom is missing, and fails then when CI is
 * set.
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/hardware-model-rule-dialog-page-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hardware model rule dialog page db: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

use FOG\Items\HardwareModelRule;

$pdo = efdBoot('hwmdialog');
$t = new FogChecks();

/**
 * The real page, stubbed as EfdPageStub says.
 */
class HmdPage extends \FOG\Pages\HardwareModelManagement
{
    use EfdPageStub;
}

$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (1, 'T1')");
$pdo->exec("INSERT INTO `hardwareManufacturers` (`hwfID`, `hwfName`) VALUES (1, 'LENOVO')");
$rule = static function (array $list) use ($t) {
    $first = array_shift($list);
    $rule = (new HardwareModelRule())->set('modelID', 1)->set('manufacturerID', 1)
        ->set('source', $first[0])->set('mode', $first[1])->set('pattern', $first[2])
        ->set('conditions', array_map(static function ($c) {
            return ['source' => $c[0], 'mode' => $c[1], 'pattern' => $c[2]];
        }, $list));
    $t->check('the rule on ' . $first[2] . ' is saved', (bool)$rule->save());

    return (int)$rule->get('id');
};
$three = $rule([
    ['sysproduct', 'exact', '<b>7090</b>'], ['sysversion', 'contains', 'GEN 3'], ['caseasset', 'prefix', 'SALE']
]);
$one = $rule([['sysserial', 'exact', 'N/A']]);
$broken = $rule([['sysproduct', 'exact', 'BROKEN'], ['caseasset', 'prefix', 'SALE']]);
$pdo->exec("UPDATE `hardwareModelRules` SET `hwrConditions` = '[{' WHERE `hwrID` = $broken");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (5, 'h5')");
$pdo->exec(
    'INSERT INTO `inventory` (`iHostID`, `iSysman`, `iSysproduct`, `iSysversion`, `iMbproductname`, `iSysserial`, `iCaseasset`) '
    . "VALUES (5, 'LENOVO', '21AB', 'ThinkPad X1', 'BOARD5', 'N/A', 'SALE0005')"
);

// Runs a page method and returns [int status, array body, string markup].
$run = static function ($method, $modelID, array $post = []) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'hmd-token';
    efdRequest('hardwaremodel', '', $post + ['_csrf' => 'hmd-token']);
    // A list page has no model in its URL. An edit page with none ends here.
    $GLOBALS['sub'] = null === $modelID ? 'list' : 'edit';
    if (null === $modelID) {
        unset($GLOBALS['id']);
    } else {
        $GLOBALS['id'] = $modelID;
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    $page = new HmdPage();
    ob_start();
    try {
        $page->$method();
    } catch (EfdSent $sent) {
        ob_end_clean();

        return [$sent->status, $sent->body, ''];
    }

    return [0, [], (string)ob_get_clean()];
};
$sent = [
    'ids' => ['three' => $three, 'one' => $one, 'broken' => $broken],
    'rules' => $run('hardwaremodelRules', 1)[2],
    'ruleRows' => $run('getRuleList', 1)[1]['data'],
    'unassigned' => $run('unassigned', null)[2],
    'hostRows' => $run('getUnassignedList', null, ['draw' => 1])[1]['data']
];
$t->check('the grids have their rows', [3, 1] === [count($sent['ruleRows']), count($sent['hostRows'])]);

$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    if (getenv('CI')) {
        $t->check('node is installed', false);
    } else {
        echo "SKIP: node is not installed; the page half did not run\n";
    }
    $t->finish();
}
$file = tempnam(sys_get_temp_dir(), 'hwmdialog');
file_put_contents($file, json_encode($sent));
exec(
    escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/lib/hardware-model-rule-dialog-page.js')
    . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(dirname(__DIR__)) . ' 2>&1',
    $lines,
    $rc
);
unlink($file);
$posts = null;
foreach ($lines as $i => $line) {
    if (0 === strpos($line, 'POSTS ')) {
        $posts = json_decode(substr($line, 6), true);
        unset($lines[$i]);
    }
}
$t->check('the page half passes', 0 === $rc);

// What the scripts posted, through the server.
if (null !== $posts) {
    $stored = static function ($id) use ($pdo) {
        $row = $pdo->query(
            "SELECT `hwrSource`, `hwrMode`, `hwrPattern`, `hwrConditions` FROM `hardwareModelRules` WHERE `hwrID` = $id"
        )->fetch(\PDO::FETCH_NUM);

        return [$row[0], $row[1], $row[2], json_decode((string)$row[3], true)];
    };
    list($status, $body) = $run('editrulePost', 1, $posts['edit']);
    $t->check(
        'the edit is saved as the dialog had it, got ' . json_encode([$status, $body, $stored($three)]),
        200 === $status
            && ['sysproduct', 'exact', '<B>7090</B>', [['source' => 'caseasset', 'mode' => 'prefix', 'pattern' => 'SALE']]]
                === $stored($three)
    );
    list($status, $body) = $run('addrulePost', null, $posts['create']);
    $new = (int)$pdo->query('SELECT MAX(`hwrID`) FROM `hardwareModelRules`')->fetchColumn();
    $t->check(
        'the rule from a host is saved with both conditions, got ' . json_encode([$status, $body, $stored($new)]),
        $status >= 200 && $status < 300 && $new > $broken
            && ['sysproduct', 'exact', '21AB', [['source' => 'caseasset', 'mode' => 'prefix', 'pattern' => 'SALE']]]
                === $stored($new)
    );
    $before = $stored($broken);
    list($status, $body) = $run('editrulePost', 1, $posts['broken']);
    $t->check(
        'a list that FOG cannot read is not lost by Update rule, got ' . json_encode([$status, $body]),
        400 === $status && $before === $stored($broken)
    );
}
// Not before: the page methods send headers.
echo implode("\n", $lines) . "\n";
$t->finish();
