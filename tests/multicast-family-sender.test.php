<?php
/**
 * The multicast daemon picks each session's sender by the session's family.
 *
 * #2152. MulticastTask::sessionInterface() runs once per queued session.
 * Auto (0) keeps the interface the node gets today, unchanged. IPv6 sends
 * from the node's IPv6 literal (udp-sender's --interface takes an address,
 * and getCMD() reads the session family from it). IPv4 looks the device up
 * by the IPv4 literal; when that finds nothing, the nodeAddresses row the
 * literal came from names the device, and after that the node's Interface
 * field. When the node has no address in the family, the session does not
 * start, and the log says so once per session, not on every pass.
 *
 * MulticastTask::senderIP() is the address the early-start probe
 * (startIfAllConnected(), called from MulticastManager) sends CMD_GO to. It
 * must be the session's family too: an IPv4 probe cannot reach an IPv6
 * sender, nor the other way round, and the session then waits for maxwait.
 *
 * Drives the real methods against the real FOGBase::nodeAddressForFamily(),
 * with the nodeAddresses rows from the fake database.
 *
 * Usage: php tests/multicast-family-sender.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-family-sender');
$db = FogTestHarness::fakeDb();

/**
 * The daemon class, with a log file outall() can write to.
 */
class SenderProbe extends \FOG\Service\MulticastTask
{
    /** @var string */
    public static $log = '';
}

SenderProbe::$log = sys_get_temp_dir() . '/fog-mcfamily-' . getmypid() . '.log';
register_shutdown_function(
    function () {
        @unlink(SenderProbe::$log);
    }
);

$t = new FogChecks();

/**
 * Answers the nodeAddresses reads of node 5 from $rows.
 *
 * Two reads happen: the address of one family (parameters: node, family)
 * and the interface of one address (parameters: node, address).
 *
 * @param array $rows [address, family, interface] rows
 *
 * @return callable
 */
function nodeRows(array $rows)
{
    return function ($sql, $params) use ($rows) {
        if (false === strpos($sql, 'nodeAddresses')) {
            return null;
        }
        $values = array_values((array)$params);
        $byInterface = false !== strpos($sql, 'naInterface');
        $out = [];
        foreach ($rows as $row) {
            if ($byInterface && $row[0] === ($values[1] ?? null)) {
                $out[] = ['naInterface' => $row[2] ?? null];
            } elseif (!$byInterface && $row[1] == ($values[1] ?? null)) {
                $out[] = ['naAddress' => $row[0]];
            }
        }
        return $out;
    };
}

/**
 * The interface for a session of this family on node 5.
 *
 * @param int    $sessionID the session id
 * @param int    $family    the session's msFamily
 * @param array  $rows      the node's nodeAddresses rows
 * @param string $primary   the node's primary address
 *
 * @return string|null
 */
function senderInterface($sessionID, $family, array $rows, $primary = '192.0.2.5')
{
    global $db;
    $db->responder = nodeRows($rows);
    $Task = (object)[
        'id' => $sessionID,
        'name' => 'session' . $sessionID,
        'family' => $family,
    ];
    $res = FogTestHarness::callStatic(
        'SenderProbe',
        'sessionInterface',
        [$Task, (int)$family, 5, 'node5', $primary, 'eno1-auto', 'eno2']
    );
    $db->responder = null;
    return $res;
}

/**
 * The early-start probe address of a session of this family on node 5.
 *
 * @param int    $family  the session's msFamily
 * @param array  $rows    the node's nodeAddresses rows
 * @param string $primary the node's primary address
 *
 * @return string
 */
function probeAddress($family, array $rows, $primary)
{
    global $db;
    $task = (new \ReflectionClass('SenderProbe'))->newInstanceWithoutConstructor();
    foreach (['_intFamily' => $family, '_intNodeID' => 5] as $name => $value) {
        $prop = new \ReflectionProperty('FOG\Service\MulticastTask', $name);
        $prop->setAccessible(true);
        $prop->setValue($task, $value);
    }
    $db->responder = nodeRows($rows);
    $res = $task->senderIP($primary);
    $db->responder = null;
    return $res;
}

/**
 * The log lines written so far that name a session not started.
 *
 * @return int
 */
function notStartedLines()
{
    $log = (string)@file_get_contents(SenderProbe::$log);
    return substr_count($log, 'not started: storage node node5 has no IPv6 address');
}

$both = [['fd00::2', 6, null], ['192.0.2.7', 4, 'eth7']];

$t->check('Auto: the interface the node gets today', 'eno1-auto' === senderInterface(1, 0, $both));
$t->check('IPv6: the node\'s IPv6 literal', 'fd00::2' === senderInterface(2, 6, $both));
$t->check(
    'IPv4 primary, no device found: the node\'s Interface field',
    'eno2' === senderInterface(3, 4, $both)
);
$t->check(
    'IPv4 from a row, no device found: the row\'s interface',
    'eth7' === senderInterface(3, 4, $both, 'fd00::9')
);
$t->check(
    'IPv4 from a row with no interface: the node\'s Interface field',
    'eno2' === senderInterface(3, 4, [['192.0.2.7', 4, null]], 'fd00::9')
);
$t->check('IPv6 with no IPv6 address: the session does not start', null === senderInterface(4, 6, []));
$t->check('the refusal is logged', 1 === notStartedLines());
senderInterface(4, 6, []);
senderInterface(4, 6, []);
$t->check('the refusal is logged once per session, not every pass', 1 === notStartedLines());
senderInterface(5, 6, []);
$t->check('another session gets its own line', 2 === notStartedLines());

// The early-start probe, in both directions.
$t->check(
    'probe: an IPv6 session on an IPv4 node targets the IPv6 literal',
    'fd00::2' === probeAddress(6, $both, '192.0.2.5')
);
$t->check(
    'probe: an IPv4 session on an IPv6 node targets the IPv4 literal',
    '192.0.2.7' === probeAddress(4, $both, 'fd00::9')
);
$t->check(
    'probe: an Auto session targets the primary, as before',
    '192.0.2.5' === probeAddress(0, $both, '192.0.2.5')
);
$t->check(
    'probe: no address in the family gives no probe',
    '' === probeAddress(6, [], '192.0.2.5')
);
// MulticastManager's loop cannot run here (it forks and sleeps), so the
// call site is pinned: the probe address comes from senderIP().
$manager = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Service/MulticastManager.php'
);
$t->check(
    'MulticastManager probes the session\'s senderIP(), not the primary',
    1 === preg_match(
        '/startIfAllConnected\([^;]*\$runningTask->senderIP\(\$StorageNode->ip\)/s',
        $manager
    )
);

$t->finish();
