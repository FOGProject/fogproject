<?php
/**
 * An agent's exit code is folded into the signed range the columns hold.
 *
 * Forum 18340: fog-agent reports a Windows exit code as an unsigned DWORD,
 * 4294967295 for -1 or 2147944003 for HRESULT 0x80070643. `sstReturnCode`
 * and `stReturnCode` are signed int(11), so under strict sql_mode (GH-1245)
 * the save failed, FOGController::save() logged and returned false, and
 * SoftwareSet::report() answered 200 for a row it never wrote. The cases:
 *
 *   Snapins::exitCode()         -> a DWORD folds to its signed value
 *   Snapins::parseReturnCodes() -> 4294967295=success and -1=success are one key
 *   SoftwareSet::report()       -> exit_code 4294967295 is written as -1
 *   SoftwareSet::report()       -> a refused write throws, code 500
 *   Snapins::close()            -> a refused task write throws, code 500
 *   Snapins::close()            -> a refused retry or reboot_rerun requeue throws, code 500
 *   RouteAgent::_agentErrorCode()    -> 500 stays 500 on the wire
 *
 * It runs against a fake database that answers the few reads report() makes
 * and records every write's bound values.
 *
 * Usage: php tests/agent-exit-code-dword.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Agent\SoftwareSet;
use FOG\Agent\Snapins;
use FOG\Items\Host;
use FOG\Items\SnapinTask;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('agent-exit-code-dword');
$db = FogTestHarness::fakeDb();
// Fatals only: the fixture rows are thinner than a real database's.
error_reporting(E_ERROR | E_PARSE);

$t = new FogChecks();

/**
 * Equality with the actual value in the label.
 *
 * @param string $label what is being asserted
 * @param mixed  $want  the expected value
 * @param mixed  $got   the value under test
 *
 * @return bool
 */
$eq = function ($label, $want, $got) use ($t) {
    return $t->check(
        $label . ' [want ' . var_export($want, true)
            . ', got ' . var_export($got, true) . ']',
        $want === $got
    );
};

/*
 * 1. The fold.
 */
$eq('4294967295 is -1', -1, Snapins::exitCode(4294967295));
$eq('"4294967295" (a string) is -1', -1, Snapins::exitCode('4294967295'));
$eq('2147944003 is HRESULT 0x80070643 as a signed int', -2147023293, Snapins::exitCode(2147944003));
$eq('0 stays 0', 0, Snapins::exitCode(0));
$eq('3010 stays 3010', 3010, Snapins::exitCode(3010));
$eq('-1 stays -1', -1, Snapins::exitCode(-1));
$eq('2147483647 (the signed maximum) stays', 2147483647, Snapins::exitCode(2147483647));
$eq('2147483648 (the first DWORD past it) folds', -2147483648, Snapins::exitCode(2147483648));

/*
 * 2. A return-code table keyed on either spelling.
 */
$defaults = [0 => 'success'];
$eq(
    'a table typed 4294967295=success has the key -1',
    [-1 => 'success'],
    Snapins::parseReturnCodes('4294967295=success', $defaults)
);
$eq(
    'a table typed -1=success has the key -1',
    [-1 => 'success'],
    Snapins::parseReturnCodes('-1=success', $defaults)
);

/*
 * 3. SoftwareSet::report() against a fake database.
 */
$writes = [];
/**
 * Whether the fake database refuses the next softwareStatus write. An
 * object, so the responder sees a change made after it was built.
 */
class ExitCodeWriteMode
{
    /** @var bool */
    public $refuse = false;
}

$mode = new ExitCodeWriteMode();
$db->responder = function ($sql, $params) use ($db, &$writes, $mode) {
    if (preg_match('#^\s*INSERT INTO\s+`softwareStatus`#i', $sql)) {
        $writes[] = $params;
        // PDODB records a refused statement on ->error and returns.
        $db->error = $mode->refuse ? 'Out of range value for column' : false;
        $db->nextInsertId = 77;
        return [];
    }
    if (false !== strpos($sql, 'FROM `softwareAssoc`')) {
        return [['swaHostID' => 12, 'swaSoftwareID' => 5, 'swaState' => null]];
    }
    if (false !== strpos($sql, 'FROM `software`')) {
        $row = [
            'swID' => 5,
            'swName' => 'Lab tool',
            'swBackend' => 'winget',
            'swPackage' => 'Lab.Tool',
            'swEnabled' => 1,
            'swState' => 'present',
            'swReturnCodes' => ''
        ];
        // The resolver reads a list of rows; a model's load() reads one.
        return false !== strpos($sql, '`software`.*') ? $row : [$row];
    }
    // The locked reads of a live snapin job and snapin task (#3447).
    if (preg_match('/^SELECT `(sjID|stID)` FROM .* FOR UPDATE$/', $sql, $m)) {
        return [[$m[1] => (int)$params[':id']]];
    }
    return null;
};

$Host = new Host();
$Host->set('id', 12);

/**
 * Runs one report and answers what it threw, if anything.
 *
 * @param Host  $Host the principal
 * @param array $body the agent's item
 *
 * @return \Throwable|null
 */
function reportThrown(Host $Host, array $body)
{
    try {
        SoftwareSet::report($Host, 5, $body);
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
}

$thrown = reportThrown($Host, ['status' => 'installed', 'exit_code' => 4294967295]);
$eq('a report with exit_code 4294967295 does not throw', null, $thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : null);
$eq('it writes one softwareStatus row', 1, count($writes));
$eq(
    'the row holds sstReturnCode -1, not 4294967295',
    -1,
    isset($writes[0][':sstReturnCode_insert']) ? (int)$writes[0][':sstReturnCode_insert'] : null
);

// The database refuses the write: save() answers false, so report() must
// not answer the agent with an outcome.
$mode->refuse = true;
$writes = [];
$thrown = reportThrown($Host, ['status' => 'installed', 'exit_code' => 0]);
$eq(
    'a refused write throws a RuntimeException',
    'RuntimeException',
    $thrown ? get_class($thrown) : null
);
$eq('the code is 500', 500, $thrown ? $thrown->getCode() : null);
$eq(
    'the message says the result was not stored',
    'the result could not be stored',
    $thrown ? $thrown->getMessage() : null
);
// Later writes (the hook-event lookups) must not inherit the refusal.
$mode->refuse = false;
$db->error = false;

/*
 * 4. Snapins::close(): a task row that will not save is not a result.
 */

/**
 * A snapin task that is open, belongs to nobody's database, and whose
 * save() fails the way FOGController::save() does.
 */
class FailingSnapinTask extends SnapinTask
{
    public function get($key = '')
    {
        $fixed = ['id' => 9, 'stateID' => 0, 'jobID' => 3, 'snapinID' => 4];
        return $fixed[$key] ?? parent::get($key);
    }

    public function getSnapin()
    {
        return new ExitCodeSnapin();
    }

    public function save()
    {
        return false;
    }
}

/**
 * A snapin with the default return-code table.
 */
class ExitCodeSnapin extends \FOG\Items\Snapin
{
    public function isValid()
    {
        return true;
    }

    public function get($key = '')
    {
        $fixed = ['id' => 4, 'name' => 'labsnapin', 'returnCodes' => ''];
        return $fixed[$key] ?? parent::get($key);
    }
}

/**
 * A host with a job, for close() to read.
 */
class ExitCodeHost extends Host
{
    public function get($key = '')
    {
        $fixed = ['id' => 12, 'name' => 'labhost'];
        return $fixed[$key] ?? parent::get($key);
    }
}

$closeThrown = null;
try {
    Snapins::close(new ExitCodeHost(), new FailingSnapinTask(), 4294967295, '');
} catch (\Throwable $e) {
    $closeThrown = $e;
}
$eq(
    'close() with a task that will not save throws a RuntimeException',
    'RuntimeException',
    $closeThrown ? get_class($closeThrown) : null
);
$eq('close()\'s code is 500', 500, $closeThrown ? $closeThrown->getCode() : null);

// 1618 is a retry by default: the task goes back to the queue, and that
// save must not fail silently either.
$retryThrown = null;
try {
    Snapins::close(new ExitCodeHost(), new FailingSnapinTask(), 1618, '');
} catch (\Throwable $e) {
    $retryThrown = $e;
}
$eq('close() on a retry whose save fails answers 500', 500, $retryThrown ? $retryThrown->getCode() : null);

/**
 * A task whose snapin maps 5 to reboot_rerun, and whose save() fails.
 */
class FailingRerunTask extends FailingSnapinTask
{
    public function getSnapin()
    {
        return new class extends ExitCodeSnapin {
            public function get($key = '')
            {
                return 'returnCodes' === $key ? '5=reboot_rerun' : parent::get($key);
            }
        };
    }
}

// A reboot_rerun goes back to the queue too: the same check applies.
$rerunThrown = null;
try {
    Snapins::close(new ExitCodeHost(), new FailingRerunTask(), 5, '');
} catch (\Throwable $e) {
    $rerunThrown = $e;
}
$eq('close() on a reboot_rerun whose save fails answers 500', 500, $rerunThrown ? $rerunThrown->getCode() : null);

/*
 * 5. The agent route turns that 500 into a 500, not a 400.
 */
$e500 = new \RuntimeException('the result could not be stored', 500);
$eq(
    'RouteAgent::_agentErrorCode() keeps 500',
    500,
    FogTestHarness::callStatic('RouteAgent', '_agentErrorCode', [$e500])
);
$eq(
    'RouteAgent::_agentErrorCode() still answers 400 for a code it does not name',
    400,
    FogTestHarness::callStatic('RouteAgent', '_agentErrorCode', [new \RuntimeException('x', 418)])
);

$t->finish();
